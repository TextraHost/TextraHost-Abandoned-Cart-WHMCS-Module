<?php
/**
 * TextraHost Abandoned Cart - unique, single-use promotion codes.
 *
 * Each recovery step with a discount gets its own code in WHMCS Promotions
 * (tblpromotions): one use, optional expiry, applied once per order. A unique
 * code per cart cannot be shared on coupon sites the way a fixed code can.
 */

namespace TextraHost\AbandonedCart;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

class Promo
{
    const NOTE = 'TextraHost Abandoned Cart';

    /**
     * @param string $type percent|fixed
     * @return string the new code, or '' when no discount is configured
     */
    public static function create($cartId, $type, $value, $validDays)
    {
        $value = round((float) $value, 2);
        if (!in_array($type, ['percent', 'fixed'], true) || $value <= 0) {
            return '';
        }
        $prefix = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) Settings::get('promo_prefix')));
        $prefix = substr($prefix !== '' ? $prefix : 'COMEBACK', 0, 12);
        do {
            $code = $prefix . '-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
        } while (Capsule::table('tblpromotions')->where('code', $code)->exists());

        $validDays = (int) $validDays;
        $row = [
            'code' => $code,
            'type' => $type === 'percent' ? 'Percentage' : 'Fixed Amount',
            'recurring' => 0,
            'value' => $value,
            'cycles' => '',
            'appliesto' => '',
            'requires' => '',
            'requiresexisting' => 0,
            'startdate' => date('Y-m-d'),
            'expirationdate' => $validDays > 0 ? date('Y-m-d', strtotime('+' . $validDays . ' days')) : '0000-00-00',
            'maxuses' => 1,
            'uses' => 0,
            'lifetimepromo' => 0,
            'applyonce' => 1,
            'newsignups' => 0,
            'existingclient' => 0,
            'onceperclient' => 0,
            'recurfor' => 0,
            'upgrades' => 0,
            'upgradeconfig' => '',
            'notes' => self::NOTE . ' - cart #' . (int) $cartId,
        ];
        $columns = Capsule::schema()->getColumnListing('tblpromotions');
        Capsule::table('tblpromotions')->insert(array_intersect_key($row, array_flip($columns)));
        return $code;
    }

    /** "10% off" or "₹100.00 off" */
    public static function describe($type, $value, $currency = null)
    {
        if ($type === 'percent') {
            return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.') . '% off';
        }
        if ($type === 'fixed') {
            return Currency::format($value, $currency, false) . ' off';
        }
        return '';
    }

    public static function isUsable($code)
    {
        $promo = Capsule::table('tblpromotions')->where('code', (string) $code)->first();
        if (!$promo) {
            return false;
        }
        if ((int) $promo->maxuses > 0 && (int) $promo->uses >= (int) $promo->maxuses) {
            return false;
        }
        $expires = (string) $promo->expirationdate;
        return $expires === '' || strpos($expires, '0000-00-00') === 0 || $expires >= date('Y-m-d');
    }

    /** Most recent still-usable code sent for a cart, or ''. */
    public static function latestValidForCart($cartId)
    {
        $rows = Capsule::table(Settings::TABLE_MESSAGES)->where('cart_id', (int) $cartId)->where('promo_code', '!=', '')
            ->orderBy('id', 'desc')->get(['promo_code']);
        foreach ($rows as $row) {
            if (self::isUsable($row->promo_code)) {
                return $row->promo_code;
            }
        }
        return '';
    }

    /**
     * Remove unused codes created by this module that have expired (or all
     * unused ones when $all is true, e.g. on uninstall).
     */
    public static function deleteUnused($all = false)
    {
        $q = Capsule::table('tblpromotions')->where('notes', 'like', self::NOTE . '%')->where('uses', 0);
        if (!$all) {
            $q->where('expirationdate', '<', date('Y-m-d'))->where('expirationdate', '!=', '0000-00-00');
        }
        return $q->delete();
    }
}
