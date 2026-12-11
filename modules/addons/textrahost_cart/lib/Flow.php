<?php
/**
 * TextraHost Abandoned Cart - recovery flows and the cron worker.
 *
 * Two flows (logged-in clients and guests) of up to 5 steps. Each step has
 * a delay (hours after the previous step; step 1 counts from the moment the
 * cart is marked abandoned), an email template and an optional discount
 * that becomes a unique single-use promo code.
 */

namespace TextraHost\AbandonedCart;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

class Flow
{
    const MAX_STEPS = 5;
    const TYPES = ['client', 'guest'];
    const BATCH = 50;
    const MAX_FAILURES = 3;

    /* ------------------------------------------------------ configuration */

    public static function defaults()
    {
        $steps = [];
        $plan = [
            [1, 1, 'none', 0, 0],
            [1, 23, 'percent', 5, 3],
            [1, 48, 'percent', 10, 2],
            [0, 72, 'none', 0, 0],
            [0, 96, 'none', 0, 0],
        ];
        foreach ($plan as $i => $p) {
            $steps[] = [
                'enabled' => $p[0],
                'delay' => $p[1],
                'template' => Installer::TEMPLATE_PREFIX . ($i + 1),
                'discount_type' => $p[2],
                'discount_value' => $p[3],
                'valid_days' => $p[4],
            ];
        }
        return ['client' => $steps, 'guest' => $steps];
    }

    public static function all($withDefaults = true)
    {
        $flows = Settings::metaArray('flows');
        if (!$flows && $withDefaults) {
            return self::defaults();
        }
        return $flows;
    }

    public static function save(array $flows)
    {
        $clean = [];
        foreach (self::TYPES as $type) {
            for ($i = 0; $i < self::MAX_STEPS; $i++) {
                $s = isset($flows[$type][$i]) && is_array($flows[$type][$i]) ? $flows[$type][$i] : [];
                $discount = isset($s['discount_type']) && in_array($s['discount_type'], ['none', 'percent', 'fixed'], true) ? $s['discount_type'] : 'none';
                $value = max(0, round((float) (isset($s['discount_value']) ? $s['discount_value'] : 0), 2));
                if ($discount === 'percent') {
                    $value = min(100, $value);
                }
                $clean[$type][$i] = [
                    'enabled' => !empty($s['enabled']) ? 1 : 0,
                    'delay' => max(0, min(8760, (int) (isset($s['delay']) ? $s['delay'] : 0))),
                    'template' => substr(trim((string) (isset($s['template']) ? $s['template'] : '')), 0, 191),
                    'discount_type' => $discount,
                    'discount_value' => $value,
                    'valid_days' => max(0, min(365, (int) (isset($s['valid_days']) ? $s['valid_days'] : 0))),
                ];
            }
        }
        Settings::setMeta('flows', $clean);
        return $clean;
    }

    /**
     * Next enabled step after $current (1-based slot numbers).
     *
     * @return array|null [slot number, step config]
     */
    public static function nextStep($type, $current)
    {
        $flows = self::all();
        $steps = isset($flows[$type]) ? $flows[$type] : [];
        for ($i = (int) $current; $i < self::MAX_STEPS; $i++) {
            if (!empty($steps[$i]['enabled']) && !empty($steps[$i]['template'])) {
                return [$i + 1, $steps[$i]];
            }
        }
        return null;
    }

    private static function hoursFrom($base, $hours)
    {
        return date('Y-m-d H:i:s', strtotime($base) + max(0, (int) $hours) * 3600);
    }

    /* --------------------------------------------------------------- cron */

    /**
     * Run from WHMCS's cron (AfterCronJob, every 5 minutes) or from Tools.
     *
     * @return array counts of what happened
     */
    public static function run($force = false)
    {
        $stats = ['abandoned' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'expired' => 0, 'cleaned' => 0];
        $lock = (int) Settings::meta('cron_lock', 0);
        if (!$force && $lock > time() - 600) {
            return $stats; // another run is still busy
        }
        Settings::setMeta('cron_lock', time());
        try {
            self::detectAbandoned($stats);
            self::sendDue($stats);
            self::expire($stats);
            if ($force || (int) Settings::meta('last_cleanup', 0) < time() - 86400) {
                $stats['cleaned'] = self::cleanup();
                Settings::setMeta('last_cleanup', time());
            }
            Settings::setMeta('last_run', time());
        } finally {
            Settings::setMeta('cron_lock', 0);
        }
        return $stats;
    }

    private static function detectAbandoned(array &$stats)
    {
        $threshold = date('Y-m-d H:i:s', time() - max(5, Settings::int('abandon_minutes', 5)) * 60);
        $rows = Capsule::table(Settings::TABLE_CARTS)->where('status', Cart::STATUS_ACTIVE)
            ->where('last_seen', '<', $threshold)->where('item_count', '>', 0)->limit(500)->get();
        foreach ($rows as $row) {
            if ($row->email === '') {
                // A guest who never left an email cannot be contacted; forget it after two days.
                if (strtotime((string) $row->last_seen) < time() - 2 * 86400) {
                    Capsule::table(Settings::TABLE_CARTS)->where('id', $row->id)->delete();
                }
                continue;
            }
            $reason = self::ineligible($row);
            if ($reason !== '') {
                Cart::setStatus($row->id, $reason === 'ordered' ? Cart::STATUS_CONVERTED : Cart::STATUS_SKIPPED, ['note' => substr($reason, 0, 191)]);
                $stats['skipped']++;
                continue;
            }
            $next = self::nextStep($row->type, $row->step);
            if (!$next) {
                Cart::setStatus($row->id, Cart::STATUS_EXPIRED, ['note' => 'No recovery steps left']);
                $stats['expired']++;
                continue;
            }
            $now = Settings::now();
            Cart::setStatus($row->id, Cart::STATUS_ABANDONED, [
                'abandoned_at' => $now,
                'next_send_at' => self::hoursFrom($now, $next[1]['delay']),
            ]);
            $stats['abandoned']++;
        }
    }

    private static function sendDue(array &$stats)
    {
        $rows = Capsule::table(Settings::TABLE_CARTS)->where('status', Cart::STATUS_ABANDONED)
            ->whereNotNull('next_send_at')->where('next_send_at', '<=', Settings::now())
            ->orderBy('next_send_at')->limit(self::BATCH)->get();
        foreach ($rows as $row) {
            $reason = self::ineligible($row);
            if ($reason !== '') {
                Cart::setStatus($row->id, $reason === 'ordered' ? Cart::STATUS_CONVERTED : Cart::STATUS_SKIPPED,
                    ['note' => substr($reason, 0, 191), 'next_send_at' => null]);
                $stats['skipped']++;
                continue;
            }
            $result = self::sendStep($row);
            $result === true ? $stats['sent']++ : $stats['failed']++;
        }
    }

    /**
     * Send the next step for a cart now.
     *
     * @return string|true error message or true
     */
    public static function sendStep($row)
    {
        $next = self::nextStep($row->type, $row->step);
        if (!$next) {
            Cart::setStatus($row->id, Cart::STATUS_EXPIRED, ['next_send_at' => null, 'note' => 'No recovery steps left']);
            return 'No recovery steps left for this cart.';
        }
        list($slot, $cfg) = $next;
        $currency = Currency::byId($row->currency_id);

        $promo = '';
        if ($cfg['discount_type'] !== 'none' && (float) $cfg['discount_value'] > 0) {
            // Reuse a still-valid code from an earlier failed attempt of this step.
            $previous = Capsule::table(Settings::TABLE_MESSAGES)->where('cart_id', $row->id)->where('step', $slot)
                ->where('promo_code', '!=', '')->orderBy('id', 'desc')->value('promo_code');
            $promo = ($previous && Promo::isUsable($previous)) ? $previous
                : Promo::create($row->id, $cfg['discount_type'], $cfg['discount_value'], $cfg['valid_days']);
        }

        $messageId = (int) Capsule::table(Settings::TABLE_MESSAGES)->insertGetId([
            'cart_id' => $row->id, 'step' => $slot, 'channel' => 'email', 'template' => $cfg['template'],
            'promo_code' => $promo, 'status' => 'sending', 'error' => null, 'sent_at' => Settings::now(),
            'opened_at' => null, 'clicked_at' => null,
        ]);

        $vars = [
            'thac_step' => $slot,
            'thac_cart_items' => Cart::itemsHtml($row),
            'thac_cart_total' => Currency::format($row->value, $currency),
            'thac_restore_url' => Settings::actionUrl('restore', ['t' => $row->token, 'msg' => $messageId]),
            'thac_unsubscribe_url' => Settings::actionUrl('unsubscribe', ['t' => $row->token]),
            'thac_tracking_pixel' => '<img src="' . htmlspecialchars(Settings::actionUrl('open', ['t' => $row->token, 'msg' => $messageId]), ENT_QUOTES, 'UTF-8')
                . '" width="1" height="1" alt="" style="display:block;width:1px;height:1px;border:0;">',
            'thac_promo_code' => $promo,
            'thac_promo_text' => $promo !== '' ? Promo::describe($cfg['discount_type'], $cfg['discount_value'], $currency) : '',
            'thac_promo_expiry' => $promo !== '' ? ((int) $cfg['valid_days'] > 0 ? date('d M Y', strtotime('+' . (int) $cfg['valid_days'] . ' days')) : 'further notice') : '',
        ];

        $result = Mailer::send($row, $cfg['template'], $vars);
        if ($result === true) {
            Capsule::table(Settings::TABLE_MESSAGES)->where('id', $messageId)->update(['status' => 'sent']);
            $following = self::nextStep($row->type, $slot);
            Capsule::table(Settings::TABLE_CARTS)->where('id', $row->id)->update([
                'step' => $slot,
                'next_send_at' => $following ? self::hoursFrom(Settings::now(), $following[1]['delay']) : null,
                'note' => '',
                'updated_at' => Settings::now(),
            ]);
            return true;
        }

        Capsule::table(Settings::TABLE_MESSAGES)->where('id', $messageId)->update(['status' => 'failed', 'error' => substr((string) $result, 0, 2000)]);
        $failures = Capsule::table(Settings::TABLE_MESSAGES)->where('cart_id', $row->id)->where('step', $slot)->where('status', 'failed')->count();
        if ($failures >= self::MAX_FAILURES) {
            // Give up on this step and move on to the next one.
            $following = self::nextStep($row->type, $slot);
            Capsule::table(Settings::TABLE_CARTS)->where('id', $row->id)->update([
                'step' => $slot,
                'next_send_at' => $following ? self::hoursFrom(Settings::now(), $following[1]['delay']) : null,
                'note' => substr('Step ' . $slot . ' failed: ' . $result, 0, 191),
                'updated_at' => Settings::now(),
            ]);
        } else {
            Capsule::table(Settings::TABLE_CARTS)->where('id', $row->id)->update([
                'next_send_at' => self::hoursFrom(Settings::now(), 1),
                'note' => substr('Retrying step ' . $slot . ': ' . $result, 0, 191),
                'updated_at' => Settings::now(),
            ]);
        }
        return (string) $result;
    }

    /**
     * Why a cart must not receive messages ('' when it may).
     * Returns 'ordered' when the customer has placed an order since.
     */
    public static function ineligible($row)
    {
        $email = strtolower((string) $row->email);
        if (Capsule::table(Settings::TABLE_OPTOUTS)->where('email', $email)->exists()) {
            return 'Unsubscribed from cart reminders';
        }
        if ((float) Settings::get('min_cart_value') > 0 && (float) $row->value < (float) Settings::get('min_cart_value')) {
            return 'Cart value below the minimum';
        }
        $since = (string) ($row->created_at ?: $row->last_seen);
        $clientId = (int) $row->userid;
        if ($clientId <= 0) {
            $clientId = (int) Capsule::table('tblclients')->where('email', $email)->value('id');
        }
        if ($clientId > 0) {
            if (Capsule::table('tblorders')->where('userid', $clientId)->where('date', '>=', $since)->exists()) {
                return 'ordered';
            }
            $client = Capsule::table('tblclients')->where('id', $clientId)->first();
            if ($client) {
                if (in_array((int) $client->groupid, Settings::excludedGroups(), true)) {
                    return 'Client group excluded';
                }
                if (isset($client->status) && $client->status === 'Closed') {
                    return 'Client account closed';
                }
                if (Settings::enabled('respect_marketing_optout')) {
                    if ((isset($client->emailoptout) && (int) $client->emailoptout === 1)
                        || (isset($client->marketing_emails_opt_in) && (int) $client->marketing_emails_opt_in === 0)) {
                        return 'Client opted out of marketing emails';
                    }
                }
            }
        }
        return '';
    }

    private static function expire(array &$stats)
    {
        $cutoff = date('Y-m-d H:i:s', time() - max(1, Settings::int('expire_days', 1)) * 86400);
        $stats['expired'] += Capsule::table(Settings::TABLE_CARTS)->where('status', Cart::STATUS_ABANDONED)
            ->whereNull('next_send_at')->where('updated_at', '<', $cutoff)
            ->update(['status' => Cart::STATUS_EXPIRED, 'note' => 'All steps sent', 'updated_at' => Settings::now()]);
    }

    /** Delete old finished carts, their messages and expired unused promo codes. */
    public static function cleanup()
    {
        $cutoff = date('Y-m-d H:i:s', time() - max(7, Settings::int('cleanup_days', 7)) * 86400);
        $ids = Capsule::table(Settings::TABLE_CARTS)
            ->whereIn('status', [Cart::STATUS_EXPIRED, Cart::STATUS_SKIPPED, Cart::STATUS_UNSUBSCRIBED, Cart::STATUS_CONVERTED, Cart::STATUS_RECOVERED])
            ->where('updated_at', '<', $cutoff)->pluck('id');
        $ids = is_object($ids) && method_exists($ids, 'all') ? $ids->all() : (array) $ids;
        $count = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            Capsule::table(Settings::TABLE_MESSAGES)->whereIn('cart_id', $chunk)->delete();
            $count += Capsule::table(Settings::TABLE_CARTS)->whereIn('id', $chunk)->delete();
        }
        Promo::deleteUnused();
        return $count;
    }

    /* ----------------------------------------------------------- outcome */

    /** Order placed from a tracked cart. */
    public static function markOrdered($cartId, $orderId, $invoiceId)
    {
        Cart::setStatus($cartId, Cart::STATUS_ORDERED, [
            'order_id' => (int) $orderId, 'invoice_id' => (int) $invoiceId, 'next_send_at' => null,
        ]);
        $paid = $invoiceId <= 0 || Capsule::table('tblinvoices')->where('id', (int) $invoiceId)->where('status', 'Paid')->exists();
        if ($paid) {
            self::finalize(Cart::find($cartId));
        }
    }

    /** Invoice paid: the cart counts as recovered if a reminder was sent before the order. */
    public static function invoicePaid($invoiceId)
    {
        $row = Capsule::table(Settings::TABLE_CARTS)->where('invoice_id', (int) $invoiceId)->where('status', Cart::STATUS_ORDERED)->first();
        if ($row) {
            self::finalize($row);
        }
    }

    private static function finalize($row)
    {
        if (!$row) {
            return;
        }
        $amount = (float) $row->value;
        $discount = 0.0;
        if ((int) $row->invoice_id > 0) {
            $invoice = Capsule::table('tblinvoices')->where('id', (int) $row->invoice_id)->first(['total']);
            $amount = $invoice ? (float) $invoice->total : $amount;
            $discount = abs((float) Capsule::table('tblinvoiceitems')->where('invoiceid', (int) $row->invoice_id)
                ->where('type', 'like', 'Promo%')->sum('amount'));
        }
        $recovered = (int) $row->step > 0;
        Cart::setStatus($row->id, $recovered ? Cart::STATUS_RECOVERED : Cart::STATUS_CONVERTED, [
            'recovered_amount' => $amount,
            'discount_amount' => $discount,
            'recovered_at' => Settings::now(),
        ]);
        if ($recovered && Settings::enabled('admin_notify') && function_exists('localAPI')) {
            localAPI('SendAdminEmail', [
                'customsubject' => 'Cart recovered: ' . Currency::format($amount, Currency::byId($row->currency_id), false),
                'custommessage' => '<p>An abandoned cart was recovered by ' . Brand::PRODUCT . '.</p><p>Customer: '
                    . htmlspecialchars(trim($row->firstname . ' ' . $row->lastname) . ' <' . $row->email . '>', ENT_QUOTES, 'UTF-8')
                    . '<br>Order #' . (int) $row->order_id . ', invoice #' . (int) $row->invoice_id . '<br>After reminder step ' . (int) $row->step . '</p>',
                'type' => 'system',
            ]);
        }
        if ($recovered && function_exists('logActivity')) {
            logActivity(Brand::PRODUCT . ': cart #' . (int) $row->id . ' recovered (order #' . (int) $row->order_id . ')');
        }
    }
}
