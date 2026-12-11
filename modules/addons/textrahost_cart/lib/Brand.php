<?php
/**
 * TextraHost Abandoned Cart - brand identity.
 *
 * @copyright TextraHost (https://textrahost.com)
 */

namespace TextraHost\AbandonedCart;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

class Brand
{
    const COMPANY = 'TextraHost';
    const PRODUCT = 'TextraHost Abandoned Cart';
    const TAGLINE = 'Cart Recovery for WHMCS';

    const WEBSITE = 'https://textrahost.com/';
    const CLIENT_AREA = 'https://my.textrahost.in/';
    const SUPPORT = 'https://my.textrahost.in/submitticket.php';
    const KNOWLEDGEBASE = 'https://my.textrahost.in/index.php?rp=/knowledgebase';

    const LOGO_URL = 'https://textrahost.com/assets/logo/textrahost-logo.png';
    const LOGO_LOCAL = 'assets/textrahost-logo.png';

    const COLOR_PRIMARY = '#306abf';
    const COLOR_PRIMARY_DARK = '#1d3f73';
    const COLOR_ACCENT = '#e8f0fb';

    public static function logoHtml($height = 40)
    {
        $local = '../modules/addons/' . Settings::MODULE . '/' . self::LOGO_LOCAL;
        return '<img src="' . htmlspecialchars($local, ENT_QUOTES, 'UTF-8') . '" alt="' . self::COMPANY . '" '
            . 'style="height:' . (int) $height . 'px;width:auto;" '
            . 'onerror="this.onerror=null;this.src=\'' . self::LOGO_URL . '\';">';
    }

    public static function links()
    {
        return [
            ['Documentation', self::KNOWLEDGEBASE, 'fa-book'],
            ['Support', self::SUPPORT, 'fa-life-ring'],
            ['Client Area', self::CLIENT_AREA, 'fa-user-circle'],
            ['Website', self::WEBSITE, 'fa-globe'],
        ];
    }
}
