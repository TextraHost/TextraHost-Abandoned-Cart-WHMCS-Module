<?php
/**
 * TextraHost Abandoned Cart - WHMCS hooks.
 *
 * - Saves the shopping cart on every cart page view
 * - Adds the save-cart pop-up and checkout email capture for guests
 * - Marks carts as ordered at checkout and recovered when the invoice is paid
 * - Runs the recovery flows from the WHMCS cron
 */

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

require_once __DIR__ . '/lib/bootstrap.php';

use TextraHost\AbandonedCart\Cart;
use TextraHost\AbandonedCart\Flow;
use TextraHost\AbandonedCart\Lang;
use TextraHost\AbandonedCart\Settings;
use WHMCS\Database\Capsule;

if (!function_exists('textrahost_cart_safely')) {
    function textrahost_cart_safely($label, callable $fn, $fallback = null)
    {
        try {
            return $fn();
        } catch (\Exception $e) {
            $message = $e->getMessage();
        } catch (\Error $e) {
            $message = $e->getMessage();
        }
        if (function_exists('logActivity')) {
            logActivity('TextraHost Abandoned Cart: ' . $label . ' failed - ' . $message);
        }
        return $fallback;
    }
}

/* ------------------------------------------------------------ capture */

add_hook('ClientAreaPage', 1, function ($vars) {
    if (!isset($vars['filename']) || $vars['filename'] !== 'cart') {
        return [];
    }
    textrahost_cart_safely('cart capture', function () use ($vars) {
        $action = isset($_REQUEST['a']) ? (string) $_REQUEST['a'] : '';
        if ($action === 'complete') {
            return;
        }
        $rawTotal = (isset($vars['rawtotal']) && is_numeric($vars['rawtotal'])) ? (float) $vars['rawtotal'] : null;
        Cart::snapshot($rawTotal);
    });
    return [];
});

add_hook('ClientAreaFooterOutput', 1, function ($vars) {
    if (!isset($vars['filename']) || $vars['filename'] !== 'cart') {
        return '';
    }
    return textrahost_cart_safely('cart script', function () {
        if (Cart::loggedInClientId() > 0 || !Settings::enabled('capture_guests') || !Cart::hasItems(Cart::sessionCart())) {
            return '';
        }
        $record = Cart::current();
        $gate = in_array(Settings::get('gate_mode'), ['off', 'optional', 'required'], true) ? Settings::get('gate_mode') : 'optional';
        $config = [
            'endpoint' => Settings::systemUrl() . 'index.php?m=' . Settings::MODULE . '&a=capture',
            'skipEndpoint' => Settings::systemUrl() . 'index.php?m=' . Settings::MODULE . '&a=skip',
            'page' => isset($_REQUEST['a']) ? preg_replace('/[^a-z]/', '', strtolower((string) $_REQUEST['a'])) : '',
            'gate' => $gate,
            'gateTitle' => (string) Settings::get('gate_title'),
            'gateText' => (string) Settings::get('gate_text'),
            'gateSkipDays' => max(0, Settings::int('gate_skip_days')),
            'gateSkipped' => !empty($_SESSION['thac_gate_skipped']),
            'loginUrl' => Settings::systemUrl() . 'login.php',
            'token' => function_exists('generate_token') ? generate_token('plain') : '',
            'hasEmail' => $record && $record->email !== '',
            'captureCheckout' => Settings::enabled('capture_checkout_email') && trim((string) Settings::get('gdpr_text')) === '',
            'modal' => Settings::enabled('exit_modal'),
            'title' => (string) Settings::get('modal_title'),
            'text' => (string) Settings::get('modal_text'),
            'button' => (string) Settings::get('modal_button'),
            'gdpr' => trim((string) Settings::get('gdpr_text')),
            'lang' => [
                'firstName' => Lang::get('first_name'),
                'email' => Lang::get('email'),
                'noThanks' => Lang::get('no_thanks'),
                'saved' => Lang::get('saved'),
                'error' => Lang::get('error'),
                'consent' => Lang::get('consent_required'),
                'invalid' => Lang::get('invalid_email'),
                'continue' => Lang::get('gate_continue'),
                'skip' => Lang::get('gate_skip'),
                'existing' => Lang::get('gate_existing'),
                'login' => Lang::get('gate_login'),
            ],
        ];
        $base = Settings::systemUrl() . 'modules/addons/' . Settings::MODULE . '/assets/';
        return '<link rel="stylesheet" href="' . $base . 'cart.css?v=' . Settings::VERSION . '">'
            . '<script>window.THAC=' . json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>'
            . '<script src="' . $base . 'cart.js?v=' . Settings::VERSION . '" defer></script>';
    }, '');
});

/* ------------------------------------------------------------ outcome */

add_hook('AfterShoppingCartCheckout', 1, function ($vars) {
    textrahost_cart_safely('checkout', function () use ($vars) {
        $orderId = isset($vars['OrderID']) ? (int) $vars['OrderID'] : 0;
        $invoiceId = isset($vars['InvoiceID']) ? (int) $vars['InvoiceID'] : 0;
        $cartId = !empty($_SESSION['thac_cart_id']) ? (int) $_SESSION['thac_cart_id'] : 0;
        $row = $cartId ? Capsule::table(Settings::TABLE_CARTS)->where('id', $cartId)->whereIn('status', Cart::OPEN)->first() : null;
        if (!$row && Cart::loggedInClientId() > 0) {
            $row = Capsule::table(Settings::TABLE_CARTS)->where('userid', Cart::loggedInClientId())
                ->whereIn('status', Cart::OPEN)->orderBy('id', 'desc')->first();
        }
        if ($row) {
            // A guest who registered at checkout becomes a client.
            $userId = $orderId ? (int) Capsule::table('tblorders')->where('id', $orderId)->value('userid') : 0;
            if ($userId > 0 && (int) $row->userid === 0) {
                Capsule::table(Settings::TABLE_CARTS)->where('id', $row->id)->update(['userid' => $userId]);
            }
            Flow::markOrdered($row->id, $orderId, $invoiceId);
        }
        unset($_SESSION['thac_cart_id'], $_SESSION['thac_email']);
    });
});

add_hook('InvoicePaid', 1, function ($vars) {
    textrahost_cart_safely('invoice paid', function () use ($vars) {
        Flow::invoicePaid(isset($vars['invoiceid']) ? (int) $vars['invoiceid'] : 0);
    });
});

/* --------------------------------------------------------------- cron */

add_hook('AfterCronJob', 1, function ($vars) {
    textrahost_cart_safely('cron', function () {
        if (Capsule::schema()->hasTable(Settings::TABLE_CARTS)) {
            Flow::run();
        }
    });
});
