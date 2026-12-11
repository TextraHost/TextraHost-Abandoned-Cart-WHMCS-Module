<?php
/**
 * TextraHost Abandoned Cart - client-facing strings from lang/<language>.php.
 */

namespace TextraHost\AbandonedCart;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

class Lang
{
    private static $strings = null;

    public static function get($key, array $replace = [])
    {
        if (self::$strings === null) {
            self::$strings = self::load('english');
            $language = !empty($_SESSION['Language']) ? (string) $_SESSION['Language'] : (string) Settings::whmcs('Language');
            if ($language !== '' && strtolower($language) !== 'english') {
                self::$strings = array_merge(self::$strings, self::load($language));
            }
        }
        $text = isset(self::$strings[$key]) ? self::$strings[$key] : $key;
        foreach ($replace as $k => $v) {
            $text = str_replace(':' . $k, (string) $v, $text);
        }
        return $text;
    }

    public static function all()
    {
        self::get('_');
        return self::$strings;
    }

    private static function load($language)
    {
        $language = preg_replace('/[^a-z_-]/', '', strtolower((string) $language));
        $file = Settings::moduleDir() . DIRECTORY_SEPARATOR . 'lang' . DIRECTORY_SEPARATOR . $language . '.php';
        if ($language === '' || !is_file($file)) {
            return [];
        }
        $_ADDONLANG = [];
        include $file;
        return is_array($_ADDONLANG) ? $_ADDONLANG : [];
    }
}
