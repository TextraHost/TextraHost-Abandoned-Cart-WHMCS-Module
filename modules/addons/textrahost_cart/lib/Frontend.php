<?php
/**
 * TextraHost Abandoned Cart - public endpoints (index.php?m=textrahost_cart&a=...).
 *
 *   a=capture      POST: save a guest's email for the current cart (JSON)
 *   a=open         1x1 tracking image for email opens
 *   a=restore      restore a saved cart from a recovery email and go to checkout
 *   a=unsubscribe  stop cart reminders for that email address
 */

namespace TextraHost\AbandonedCart;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

class Frontend
{
    const MAX_CAPTURES_PER_SESSION = 10;

    /**
     * @return array WHMCS client area page definition (for the pages that render)
     */
    public static function handle()
    {
        $action = isset($_REQUEST['a']) ? (string) $_REQUEST['a'] : '';
        switch ($action) {
            case 'capture':
                self::capture();
                break;
            case 'skip':
                self::skip();
                break;
            case 'open':
                self::open();
                break;
            case 'restore':
                return self::restore();
            case 'unsubscribe':
                return self::unsubscribe();
        }
        header('Location: ' . Settings::systemUrl() . 'cart.php');
        exit;
    }

    private static function json(array $data, $status = 200)
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data);
        exit;
    }

    private static function capture()
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Settings::enabled('capture_guests')) {
            self::json(['ok' => false, 'message' => Lang::get('error')], 405);
        }
        $token = isset($_POST['token']) ? (string) $_POST['token'] : '';
        if (!function_exists('generate_token') || !hash_equals((string) generate_token('plain'), $token)) {
            self::json(['ok' => false, 'message' => Lang::get('error')], 403);
        }
        // Honeypot: real visitors never fill the hidden "website" field.
        if (!empty($_POST['website'])) {
            self::json(['ok' => true, 'message' => Lang::get('saved')]);
        }
        $_SESSION['thac_captures'] = (isset($_SESSION['thac_captures']) ? (int) $_SESSION['thac_captures'] : 0) + 1;
        if ($_SESSION['thac_captures'] > self::MAX_CAPTURES_PER_SESSION) {
            self::json(['ok' => false, 'message' => Lang::get('error')], 429);
        }
        $source = isset($_POST['source']) && in_array($_POST['source'], ['checkout', 'popup', 'gate', 'remembered'], true)
            ? (string) $_POST['source'] : 'popup';
        $consent = !empty($_POST['consent']);
        if ($source !== 'checkout' && trim((string) Settings::get('gdpr_text')) !== '' && !$consent) {
            self::json(['ok' => false, 'message' => Lang::get('consent_required')], 422);
        }
        $result = Cart::attachContact(
            isset($_POST['email']) ? $_POST['email'] : '',
            isset($_POST['firstname']) ? $_POST['firstname'] : '',
            '',
            $consent,
            $source
        );
        if ($result === true) {
            self::json(['ok' => true, 'message' => Lang::get('saved')]);
        }
        self::json(['ok' => false, 'message' => (string) $result], 422);
    }

    /**
     * Visitor clicked "Skip" on the ask-email pop-up: do not ask again this
     * session (the browser also remembers it for the configured days).
     */
    private static function skip()
    {
        $token = isset($_POST['token']) ? (string) $_POST['token'] : '';
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !function_exists('generate_token') || !hash_equals((string) generate_token('plain'), $token)) {
            self::json(['ok' => false], 403);
        }
        if (Settings::get('gate_mode') === 'required') {
            self::json(['ok' => false], 403); // skipping is not allowed in Required mode
        }
        $_SESSION['thac_gate_skipped'] = 1;
        self::json(['ok' => true]);
    }

    private static function open()
    {
        $cart = Cart::findByToken(isset($_GET['t']) ? $_GET['t'] : '');
        if ($cart) {
            $now = Settings::now();
            if (empty($cart->opened_at)) {
                Capsule::table(Settings::TABLE_CARTS)->where('id', $cart->id)->update(['opened_at' => $now]);
            }
            $msg = isset($_GET['msg']) ? (int) $_GET['msg'] : 0;
            if ($msg > 0) {
                Capsule::table(Settings::TABLE_MESSAGES)->where('id', $msg)->where('cart_id', $cart->id)
                    ->whereNull('opened_at')->update(['opened_at' => $now]);
            }
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: image/gif');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        echo base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
        exit;
    }

    private static function restore()
    {
        $cart = Cart::findByToken(isset($_GET['t']) ? $_GET['t'] : '');
        $restorable = $cart && in_array($cart->status, [Cart::STATUS_ACTIVE, Cart::STATUS_ABANDONED, Cart::STATUS_EXPIRED], true);
        if (!$restorable) {
            return self::page(Lang::get('link_invalid'), Lang::get('link_invalid_text'));
        }
        $now = Settings::now();
        $msg = isset($_GET['msg']) ? (int) $_GET['msg'] : 0;
        if ($msg > 0) {
            Capsule::table(Settings::TABLE_MESSAGES)->where('id', $msg)->where('cart_id', $cart->id)
                ->whereNull('clicked_at')->update(['clicked_at' => $now]);
            // A click proves the email was opened even if images were blocked.
            Capsule::table(Settings::TABLE_MESSAGES)->where('id', $msg)->whereNull('opened_at')->update(['opened_at' => $now]);
        }
        if (empty($cart->opened_at)) {
            Capsule::table(Settings::TABLE_CARTS)->where('id', $cart->id)->update(['opened_at' => $now]);
        }
        if (!Cart::restore($cart)) {
            return self::page(Lang::get('link_invalid'), Lang::get('link_invalid_text'));
        }
        if ($cart->status === Cart::STATUS_EXPIRED) {
            Cart::setStatus($cart->id, Cart::STATUS_ACTIVE, ['next_send_at' => null, 'last_seen' => $now]);
        }
        header('Location: ' . Settings::systemUrl() . 'cart.php?a=view');
        exit;
    }

    private static function unsubscribe()
    {
        $cart = Cart::findByToken(isset($_GET['t']) ? $_GET['t'] : '');
        if (!$cart || $cart->email === '') {
            return self::page(Lang::get('link_invalid'), Lang::get('link_invalid_text'));
        }
        $email = strtolower((string) $cart->email);
        if (!Capsule::table(Settings::TABLE_OPTOUTS)->where('email', $email)->exists()) {
            Capsule::table(Settings::TABLE_OPTOUTS)->insert(['email' => $email, 'created_at' => Settings::now()]);
        }
        Capsule::table(Settings::TABLE_CARTS)->where('email', $email)->whereIn('status', Cart::OPEN)
            ->update(['status' => Cart::STATUS_UNSUBSCRIBED, 'next_send_at' => null, 'updated_at' => Settings::now()]);
        return self::page(Lang::get('unsubscribe_title'), Lang::get('unsubscribe_text', ['email' => $email]));
    }

    private static function page($title, $text)
    {
        return [
            'pagetitle' => $title,
            'breadcrumb' => ['index.php?m=' . Settings::MODULE => $title],
            'templatefile' => 'message',
            'requirelogin' => false,
            'forcessl' => false,
            'vars' => [
                'thac_title' => $title,
                'thac_text' => $text,
                'thac_button' => Lang::get('browse_products'),
                'thac_button_url' => Settings::systemUrl() . 'cart.php',
            ],
        ];
    }
}
