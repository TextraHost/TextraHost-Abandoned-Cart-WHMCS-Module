<?php
/**
 * TextraHost Abandoned Cart - class loader.
 */

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

if (!defined('TEXTRAHOST_CART_LOADED')) {
    define('TEXTRAHOST_CART_LOADED', true);

    foreach (['Brand', 'Settings', 'Currency', 'Lang', 'Disposable', 'Promo', 'Mailer', 'Cart', 'Flow', 'Installer', 'Frontend'] as $class) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . $class . '.php';
    }
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'Admin' . DIRECTORY_SEPARATOR . 'Controller.php';
}
