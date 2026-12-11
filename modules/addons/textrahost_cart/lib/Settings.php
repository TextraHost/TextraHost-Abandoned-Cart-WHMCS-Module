<?php
/**
 * TextraHost Abandoned Cart - settings access.
 *
 * Admin options live in tbladdonmodules (managed by WHMCS); internal state
 * and the recovery flow definitions live in mod_thac_meta.
 */

namespace TextraHost\AbandonedCart;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

class Settings
{
    const MODULE = 'textrahost_cart';
    const VERSION = '1.1.1';

    const TABLE_CARTS = 'mod_thac_carts';
    const TABLE_MESSAGES = 'mod_thac_messages';
    const TABLE_OPTOUTS = 'mod_thac_optouts';
    const TABLE_META = 'mod_thac_meta';

    private static $config = null;
    private static $meta = null;

    private static $defaults = [
        'abandon_minutes' => '60',
        'capture_guests' => 'on',
        'gate_mode' => 'optional',
        'gate_title' => 'Where should we send your cart?',
        'gate_text' => 'Enter your email to continue. We will keep your cart safe so you can finish your order any time.',
        'gate_skip_days' => '7',
        'capture_checkout_email' => 'on',
        'exit_modal' => 'on',
        'modal_title' => 'Save your cart?',
        'modal_text' => 'Enter your email and we will send you a link to finish your order whenever you are ready.',
        'modal_button' => 'Email me my cart',
        'gdpr_text' => '',
        'respect_marketing_optout' => '',
        'exclude_groups' => '',
        'min_cart_value' => '0',
        'promo_prefix' => 'COMEBACK',
        'expire_days' => '7',
        'cleanup_days' => '90',
        'disposable_domains' => '',
        'admin_notify' => '',
        'sender_source' => 'general',
        'sender_name' => '',
        'sender_email' => '',
    ];

    public static function get($key, $default = null)
    {
        if (self::$config === null) {
            self::$config = [];
            try {
                foreach (Capsule::table('tbladdonmodules')->where('module', self::MODULE)->get(['setting', 'value']) as $row) {
                    self::$config[$row->setting] = $row->value;
                }
            } catch (\Exception $e) {
                // defaults only
            }
        }
        if (array_key_exists($key, self::$config) && self::$config[$key] !== null) {
            return self::$config[$key];
        }
        if ($default !== null) {
            return $default;
        }
        return isset(self::$defaults[$key]) ? self::$defaults[$key] : '';
    }

    public static function enabled($key)
    {
        $value = self::get($key);
        return $value === 'on' || $value === '1' || $value === 'yes' || $value === true;
    }

    public static function int($key, $min = 0)
    {
        return max($min, (int) self::get($key));
    }

    public static function isActive()
    {
        return self::get('version', '-') !== '-';
    }

    public static function flush()
    {
        self::$config = null;
        self::$meta = null;
    }

    /* ---------------------------------------------------------------- meta */

    public static function meta($key, $default = '')
    {
        if (self::$meta === null) {
            self::$meta = [];
            try {
                if (Capsule::schema()->hasTable(self::TABLE_META)) {
                    foreach (Capsule::table(self::TABLE_META)->get(['name', 'value']) as $row) {
                        self::$meta[$row->name] = $row->value;
                    }
                }
            } catch (\Exception $e) {
                // ignore
            }
        }
        return array_key_exists($key, self::$meta) ? self::$meta[$key] : $default;
    }

    public static function setMeta($key, $value)
    {
        $value = is_array($value) ? json_encode($value) : (string) $value;
        if (Capsule::table(self::TABLE_META)->where('name', $key)->exists()) {
            Capsule::table(self::TABLE_META)->where('name', $key)->update(['value' => $value]);
        } else {
            Capsule::table(self::TABLE_META)->insert(['name' => $key, 'value' => $value]);
        }
        if (self::$meta !== null) {
            self::$meta[$key] = $value;
        }
    }

    public static function metaArray($key)
    {
        $decoded = json_decode((string) self::meta($key, '[]'), true);
        return is_array($decoded) ? $decoded : [];
    }

    /* -------------------------------------------------------------- helpers */

    public static function whmcs($key)
    {
        if (!class_exists('\WHMCS\Config\Setting')) {
            return null;
        }
        try {
            return \WHMCS\Config\Setting::getValue($key);
        } catch (\Exception $e) {
            return null;
        } catch (\Error $e) {
            return null;
        }
    }

    public static function systemUrl()
    {
        return rtrim((string) self::whmcs('SystemURL'), '/') . '/';
    }

    public static function moduleDir()
    {
        return dirname(__DIR__);
    }

    /** Public URL of a client-area action of this module. */
    public static function actionUrl($action, array $params = [])
    {
        return self::systemUrl() . 'index.php?' . http_build_query(['m' => self::MODULE, 'a' => $action] + $params);
    }

    public static function now()
    {
        return date('Y-m-d H:i:s');
    }

    /** Client group ids that never receive recovery messages. */
    public static function excludedGroups()
    {
        $ids = preg_split('/[\s,]+/', (string) self::get('exclude_groups'), -1, PREG_SPLIT_NO_EMPTY);
        return array_values(array_filter(array_map('intval', $ids)));
    }
}
