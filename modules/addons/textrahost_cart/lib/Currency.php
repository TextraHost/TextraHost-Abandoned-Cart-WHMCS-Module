<?php
/**
 * TextraHost Abandoned Cart - currency helpers (shared design with TextraHost GST).
 *
 * WHMCS bills each client in their own currency (tblclients.currency), so
 * an export invoice can be in USD while domestic ones are in INR. Amounts
 * are always shown in the invoice's own currency and never added across
 * currencies.
 */

namespace TextraHost\AbandonedCart;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

class Currency
{
    private static $all = null;
    private static $default = null;

    /** @return array id => object(id, code, prefix, suffix) */
    public static function all()
    {
        if (self::$all === null) {
            self::$all = [];
            try {
                foreach (Capsule::table('tblcurrencies')->get(['id', 'code', 'prefix', 'suffix', 'default']) as $row) {
                    self::$all[(int) $row->id] = self::make($row->code, $row->prefix, $row->suffix, $row->id, $row->default);
                }
            } catch (\Exception $e) {
                // fall through to the INR fallback
            }
        }
        return self::$all;
    }

    public static function defaultCurrency()
    {
        if (self::$default === null) {
            foreach (self::all() as $cur) {
                if ($cur->is_default) {
                    self::$default = $cur;
                    break;
                }
            }
            if (self::$default === null) {
                $all = self::all();
                self::$default = $all ? reset($all) : self::make('INR', '₹', '');
            }
        }
        return self::$default;
    }

    public static function byId($id)
    {
        $all = self::all();
        return isset($all[(int) $id]) ? $all[(int) $id] : self::defaultCurrency();
    }

    public static function forClient($userId)
    {
        $id = (int) Capsule::table('tblclients')->where('id', (int) $userId)->value('currency');
        return self::byId($id);
    }

    /**
     * Currency of a report row selected with Report::CURRENCY_COLUMNS.
     */
    public static function fromRow($row)
    {
        $row = (object) $row;
        if (!empty($row->currency_code)) {
            return self::make($row->currency_code, isset($row->currency_prefix) ? $row->currency_prefix : '', isset($row->currency_suffix) ? $row->currency_suffix : '');
        }
        return self::defaultCurrency();
    }

    public static function isInr($cur)
    {
        return strtoupper((string) $cur->code) === 'INR';
    }

    /**
     * "₹1,200.00" for INR, "$1,200.00 USD" for others (the code removes any
     * doubt between dollar currencies).
     */
    public static function format($value, $cur = null, $html = true)
    {
        $cur = $cur ?: self::defaultCurrency();
        $number = number_format((float) $value, 2);
        if (self::isInr($cur)) {
            return ($html ? '&#8377;' : 'Rs. ') . $number;
        }
        $prefix = trim((string) $cur->prefix);
        $text = ($prefix !== '' ? $prefix . $number : $number) . ' ' . strtoupper((string) $cur->code);
        return $html ? htmlspecialchars($text, ENT_QUOTES, 'UTF-8') : $text;
    }

    private static function make($code, $prefix, $suffix, $id = 0, $isDefault = 0)
    {
        return (object) [
            'id' => (int) $id,
            'code' => strtoupper(trim((string) $code)) ?: 'INR',
            'prefix' => html_entity_decode((string) $prefix, ENT_QUOTES, 'UTF-8'),
            'suffix' => html_entity_decode((string) $suffix, ENT_QUOTES, 'UTF-8'),
            'is_default' => (bool) $isDefault,
        ];
    }
}
