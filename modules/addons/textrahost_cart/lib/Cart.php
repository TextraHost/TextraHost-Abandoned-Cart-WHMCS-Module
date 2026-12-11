<?php
/**
 * TextraHost Abandoned Cart - cart capture, description, valuation and restore.
 *
 * WHMCS keeps the shopping cart in $_SESSION['cart']. A copy of it is saved
 * (with the client or guest contact details) whenever a cart page is viewed,
 * and written back into the session when a recovery link is opened.
 */

namespace TextraHost\AbandonedCart;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

class Cart
{
    const STATUS_ACTIVE = 'active';
    const STATUS_ABANDONED = 'abandoned';
    const STATUS_ORDERED = 'ordered';
    const STATUS_RECOVERED = 'recovered';
    const STATUS_CONVERTED = 'converted';
    const STATUS_EXPIRED = 'expired';
    const STATUS_SKIPPED = 'skipped';
    const STATUS_UNSUBSCRIBED = 'unsubscribed';

    const OPEN = ['active', 'abandoned'];

    const CYCLES = [
        'monthly' => ['monthly', 'msetupfee'],
        'quarterly' => ['quarterly', 'qsetupfee'],
        'semiannually' => ['semiannually', 'ssetupfee'],
        'annually' => ['annually', 'asetupfee'],
        'biennially' => ['biennially', 'bsetupfee'],
        'triennially' => ['triennially', 'tsetupfee'],
        'onetime' => ['monthly', 'msetupfee'],
    ];

    /** Domain price columns in tblpricing for 1..10 years. */
    const DOMAIN_YEARS = [1 => 'msetupfee', 2 => 'qsetupfee', 3 => 'ssetupfee', 4 => 'asetupfee', 5 => 'bsetupfee',
        6 => 'monthly', 7 => 'quarterly', 8 => 'semiannually', 9 => 'annually', 10 => 'biennially'];

    /* ------------------------------------------------------------- session */

    public static function sessionKey()
    {
        if (empty($_SESSION['thac_key']) || !preg_match('/^[a-f0-9]{32}$/', (string) $_SESSION['thac_key'])) {
            $_SESSION['thac_key'] = bin2hex(random_bytes(16));
        }
        return $_SESSION['thac_key'];
    }

    public static function sessionCart()
    {
        return (isset($_SESSION['cart']) && is_array($_SESSION['cart'])) ? $_SESSION['cart'] : [];
    }

    public static function hasItems(array $cart)
    {
        foreach (['products', 'domains', 'addons', 'renewals'] as $key) {
            if (!empty($cart[$key]) && is_array($cart[$key])) {
                return true;
            }
        }
        return false;
    }

    public static function loggedInClientId()
    {
        return isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
    }

    /** The open cart record belonging to this browser session, if any. */
    public static function current()
    {
        if (!empty($_SESSION['thac_cart_id'])) {
            $row = Capsule::table(Settings::TABLE_CARTS)->where('id', (int) $_SESSION['thac_cart_id'])->whereIn('status', self::OPEN)->first();
            if ($row) {
                return $row;
            }
        }
        return Capsule::table(Settings::TABLE_CARTS)->where('session_key', self::sessionKey())
            ->whereIn('status', self::OPEN)->orderBy('id', 'desc')->first();
    }

    public static function find($id)
    {
        return Capsule::table(Settings::TABLE_CARTS)->where('id', (int) $id)->first();
    }

    public static function findByToken($token)
    {
        $token = (string) $token;
        if (!preg_match('/^[a-f0-9]{48}$/', $token)) {
            return null;
        }
        return Capsule::table(Settings::TABLE_CARTS)->where('token', $token)->first();
    }

    /* ------------------------------------------------------------- capture */

    /**
     * Save the current session cart. Called on every cart page view.
     *
     * @param float|null $rawTotal cart total from the cart page, when WHMCS provides it
     * @return object|null the cart record
     */
    public static function snapshot($rawTotal = null)
    {
        $cart = self::sessionCart();
        if (!self::hasItems($cart)) {
            return null;
        }
        $record = self::current();
        $uid = self::loggedInClientId();

        $contact = ['type' => 'guest', 'userid' => 0];
        if ($uid > 0) {
            $client = Capsule::table('tblclients')->where('id', $uid)->first(['email', 'firstname', 'lastname', 'currency']);
            if ($client) {
                $contact = ['type' => 'client', 'userid' => $uid, 'email' => strtolower((string) $client->email),
                    'firstname' => (string) $client->firstname, 'lastname' => (string) $client->lastname];
            }
        } elseif ($record) {
            $contact = []; // logged out mid-session: keep the contact already on the record
        } elseif (!empty($_SESSION['thac_email'])) {
            $contact['email'] = (string) $_SESSION['thac_email'];
        }

        $currencyId = self::currencyId($uid);
        $description = self::describe($cart);
        $value = ($rawTotal !== null && is_numeric($rawTotal)) ? (float) $rawTotal : self::estimate($cart, $currencyId);

        $data = $contact + [
            'session_key' => self::sessionKey(),
            'cart_data' => json_encode($cart),
            'items_text' => json_encode($description),
            'item_count' => count($description),
            'value' => round($value, 2),
            'currency_id' => $currencyId,
            'last_seen' => Settings::now(),
            'updated_at' => Settings::now(),
            'ip' => substr(isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '', 0, 45),
        ];

        if ($record) {
            if ($record->status === self::STATUS_ABANDONED) {
                // Back in the cart: pause reminders until they leave again.
                $data['status'] = self::STATUS_ACTIVE;
                $data['next_send_at'] = null;
            }
            Capsule::table(Settings::TABLE_CARTS)->where('id', $record->id)->update($data);
            $id = (int) $record->id;
        } else {
            $data += [
                'token' => bin2hex(random_bytes(24)), 'status' => self::STATUS_ACTIVE, 'step' => 0, 'note' => '',
                'type' => 'guest', 'userid' => 0, 'email' => '', 'firstname' => '', 'lastname' => '',
                'consent' => 0, 'source' => '', 'order_id' => 0, 'invoice_id' => 0, 'created_at' => Settings::now(),
                'abandoned_at' => null, 'next_send_at' => null, 'opened_at' => null, 'clicked_at' => null, 'recovered_at' => null,
                'recovered_amount' => 0, 'discount_amount' => 0,
            ];
            $id = (int) Capsule::table(Settings::TABLE_CARTS)->insertGetId($data);
        }
        $_SESSION['thac_cart_id'] = $id;
        return self::find($id);
    }

    /**
     * Attach a guest's email (from the save-cart form or the checkout email field).
     *
     * @return string|true error message or true
     */
    public static function attachContact($email, $firstname, $lastname, $consent, $source)
    {
        $email = strtolower(trim((string) $email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 191) {
            return Lang::get('invalid_email');
        }
        if (Disposable::isDisposable($email)) {
            return Lang::get('disposable_email');
        }
        $_SESSION['thac_email'] = $email;
        $record = self::snapshot();
        if (!$record) {
            return Lang::get('cart_empty');
        }
        if ($record->type === 'client') {
            return true; // logged-in clients already have an address
        }
        $update = ['email' => $email, 'source' => substr((string) $source, 0, 20), 'updated_at' => Settings::now()];
        if (trim((string) $firstname) !== '') {
            $update['firstname'] = substr(trim(strip_tags((string) $firstname)), 0, 100);
        }
        if (trim((string) $lastname) !== '') {
            $update['lastname'] = substr(trim(strip_tags((string) $lastname)), 0, 100);
        }
        if ($consent) {
            $update['consent'] = 1;
        }
        Capsule::table(Settings::TABLE_CARTS)->where('id', $record->id)->update($update);
        return true;
    }

    /* ------------------------------------------------------------- restore */

    /**
     * Put a saved cart back into the visitor's session, with the latest
     * recovery promo code applied when it is still valid.
     */
    public static function restore($record)
    {
        $cart = json_decode((string) $record->cart_data, true);
        if (!is_array($cart) || !self::hasItems($cart)) {
            return false;
        }
        $promo = Promo::latestValidForCart($record->id);
        if ($promo !== '') {
            $cart['promo'] = $promo;
        }
        $_SESSION['cart'] = $cart;
        $_SESSION['thac_cart_id'] = (int) $record->id;
        $update = ['session_key' => self::sessionKey(), 'updated_at' => Settings::now()];
        if (empty($record->clicked_at)) {
            $update['clicked_at'] = Settings::now();
        }
        Capsule::table(Settings::TABLE_CARTS)->where('id', $record->id)->update($update);
        return true;
    }

    /* ------------------------------------------------------- description */

    /**
     * Human readable list of cart lines, e.g. "Business Hosting - example.com (Annually)".
     *
     * @return string[]
     */
    public static function describe(array $cart)
    {
        $lines = [];
        $productNames = self::names('tblproducts', self::collect($cart, 'products', 'pid'));
        $addonIds = self::collect($cart, 'addons', 'id');
        foreach ((isset($cart['products']) && is_array($cart['products'])) ? $cart['products'] : [] as $p) {
            foreach (isset($p['addons']) && is_array($p['addons']) ? $p['addons'] : [] as $a) {
                $addonIds[] = (int) (is_array($a) ? (isset($a['addonid']) ? $a['addonid'] : (isset($a['id']) ? $a['id'] : 0)) : $a);
            }
        }
        $addonNames = self::names('tbladdons', $addonIds);

        foreach ((isset($cart['products']) && is_array($cart['products'])) ? $cart['products'] : [] as $p) {
            $pid = isset($p['pid']) ? (int) $p['pid'] : 0;
            $line = isset($productNames[$pid]) ? $productNames[$pid] : 'Product #' . $pid;
            if (!empty($p['domain'])) {
                $line .= ' - ' . $p['domain'];
            }
            if (!empty($p['billingcycle'])) {
                $line .= ' (' . ucfirst((string) $p['billingcycle']) . ')';
            }
            $qty = isset($p['qty']) ? (int) $p['qty'] : 1;
            if ($qty > 1) {
                $line .= ' x ' . $qty;
            }
            $lines[] = $line;
            foreach (isset($p['addons']) && is_array($p['addons']) ? $p['addons'] : [] as $a) {
                $aid = (int) (is_array($a) ? (isset($a['addonid']) ? $a['addonid'] : (isset($a['id']) ? $a['id'] : 0)) : $a);
                if ($aid && isset($addonNames[$aid])) {
                    $lines[] = '+ ' . $addonNames[$aid];
                }
            }
        }
        foreach ((isset($cart['addons']) && is_array($cart['addons'])) ? $cart['addons'] : [] as $a) {
            $aid = isset($a['id']) ? (int) $a['id'] : 0;
            $lines[] = (isset($addonNames[$aid]) ? $addonNames[$aid] : 'Addon #' . $aid);
        }
        foreach ((isset($cart['domains']) && is_array($cart['domains'])) ? $cart['domains'] : [] as $d) {
            $years = isset($d['regperiod']) ? (int) $d['regperiod'] : 1;
            $type = (isset($d['type']) && $d['type'] === 'transfer') ? 'Domain transfer' : 'Domain registration';
            $lines[] = $type . ' - ' . (isset($d['domain']) ? $d['domain'] : '') . ' (' . $years . ' year' . ($years === 1 ? '' : 's') . ')';
        }
        if (!empty($cart['renewals']) && is_array($cart['renewals'])) {
            $names = [];
            foreach (Capsule::table('tbldomains')->whereIn('id', array_map('intval', array_keys($cart['renewals'])))->get(['domain']) as $d) {
                $names[] = $d->domain;
            }
            foreach ($names as $name) {
                $lines[] = 'Domain renewal - ' . $name;
            }
        }
        return $lines;
    }

    private static function collect(array $cart, $section, $key)
    {
        $ids = [];
        foreach ((isset($cart[$section]) && is_array($cart[$section])) ? $cart[$section] : [] as $row) {
            if (is_array($row) && isset($row[$key])) {
                $ids[] = (int) $row[$key];
            }
        }
        return $ids;
    }

    private static function names($table, array $ids)
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $out = [];
        if ($ids) {
            foreach (Capsule::table($table)->whereIn('id', $ids)->get(['id', 'name']) as $row) {
                $out[(int) $row->id] = (string) $row->name;
            }
        }
        return $out;
    }

    /* ------------------------------------------------------------ value */

    public static function currencyId($uid = 0)
    {
        if ($uid > 0) {
            $id = (int) Capsule::table('tblclients')->where('id', $uid)->value('currency');
            if ($id > 0) {
                return $id;
            }
        }
        if (!empty($_SESSION['currency'])) {
            return (int) $_SESSION['currency'];
        }
        return (int) Currency::defaultCurrency()->id;
    }

    /**
     * Estimated cart value from the price tables (configurable options are
     * not included). The exact total is used instead when the cart page
     * provides one.
     */
    public static function estimate(array $cart, $currencyId)
    {
        $total = 0.0;
        $price = function ($type, $relid, $column, $setup = null) use ($currencyId) {
            $row = Capsule::table('tblpricing')->where('type', $type)->where('relid', (int) $relid)
                ->where('currency', (int) $currencyId)->first();
            if (!$row) {
                return 0.0;
            }
            $amount = isset($row->$column) ? (float) $row->$column : 0.0;
            if ($setup !== null && isset($row->$setup) && (float) $row->$setup > 0) {
                $amount += (float) $row->$setup;
            }
            return $amount > 0 ? $amount : 0.0;
        };

        foreach ((isset($cart['products']) && is_array($cart['products'])) ? $cart['products'] : [] as $p) {
            $cycle = isset($p['billingcycle']) ? strtolower((string) $p['billingcycle']) : 'monthly';
            if (!isset(self::CYCLES[$cycle])) {
                continue;
            }
            $qty = max(1, isset($p['qty']) ? (int) $p['qty'] : 1);
            $total += $qty * $price('product', isset($p['pid']) ? $p['pid'] : 0, self::CYCLES[$cycle][0], self::CYCLES[$cycle][1]);
            foreach (isset($p['addons']) && is_array($p['addons']) ? $p['addons'] : [] as $a) {
                $aid = (int) (is_array($a) ? (isset($a['addonid']) ? $a['addonid'] : (isset($a['id']) ? $a['id'] : 0)) : $a);
                $total += $price('addon', $aid, self::CYCLES[$cycle][0], self::CYCLES[$cycle][1]);
            }
        }
        foreach ((isset($cart['addons']) && is_array($cart['addons'])) ? $cart['addons'] : [] as $a) {
            $cycle = isset($a['billingcycle']) ? strtolower((string) $a['billingcycle']) : 'monthly';
            $cols = isset(self::CYCLES[$cycle]) ? self::CYCLES[$cycle] : self::CYCLES['monthly'];
            $total += $price('addon', isset($a['id']) ? $a['id'] : 0, $cols[0], $cols[1]);
        }
        foreach ((isset($cart['domains']) && is_array($cart['domains'])) ? $cart['domains'] : [] as $d) {
            $domain = isset($d['domain']) ? (string) $d['domain'] : '';
            $dot = strpos($domain, '.');
            if ($dot === false) {
                continue;
            }
            $tldId = (int) Capsule::table('tbldomainpricing')->where('extension', substr($domain, $dot))->value('id');
            $years = min(10, max(1, isset($d['regperiod']) ? (int) $d['regperiod'] : 1));
            $type = (isset($d['type']) && $d['type'] === 'transfer') ? 'domaintransfer' : 'domainregister';
            if ($tldId) {
                $total += $price($type, $tldId, self::DOMAIN_YEARS[$years]);
            }
        }
        return round($total, 2);
    }

    /** Cart lines as an HTML list for emails. */
    public static function itemsHtml($record)
    {
        $lines = json_decode((string) $record->items_text, true);
        if (!is_array($lines) || !$lines) {
            return '';
        }
        $html = '<ul style="margin:0;padding-left:18px;">';
        foreach ($lines as $line) {
            $html .= '<li style="margin:2px 0;">' . htmlspecialchars((string) $line, ENT_QUOTES, 'UTF-8') . '</li>';
        }
        return $html . '</ul>';
    }

    public static function setStatus($id, $status, array $extra = [])
    {
        Capsule::table(Settings::TABLE_CARTS)->where('id', (int) $id)
            ->update(['status' => $status, 'updated_at' => Settings::now()] + $extra);
    }
}
