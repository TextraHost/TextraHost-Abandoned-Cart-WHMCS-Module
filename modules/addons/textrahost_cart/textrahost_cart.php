<?php
/**
 * TextraHost Abandoned Cart - cart recovery for WHMCS.
 *
 * Upload this folder to: <whmcs>/modules/addons/textrahost_cart/
 * Then activate it under Configuration > System Settings > Addon Modules.
 *
 * @package   TextraHost Abandoned Cart
 * @author    TextraHost
 * @copyright (c) TextraHost. All rights reserved.
 * @link      https://textrahost.com
 * @support   https://my.textrahost.in/submitticket.php
 */

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

require_once __DIR__ . '/lib/bootstrap.php';

use TextraHost\AbandonedCart\Admin\Controller;
use TextraHost\AbandonedCart\Brand;
use TextraHost\AbandonedCart\Frontend;
use TextraHost\AbandonedCart\Installer;
use TextraHost\AbandonedCart\Settings;

function textrahost_cart_config()
{
    return [
        'name' => Brand::PRODUCT,
        'description' => Brand::PRODUCT . ' - ' . Brand::TAGLINE . ' by ' . Brand::COMPANY . '. '
            . 'Captures carts from clients and guests, sends up to 5 recovery emails with unique single-use promo codes, '
            . 'restores the cart in one click and reports recovered revenue. '
            . '<a href="' . Brand::KNOWLEDGEBASE . '" target="_blank">Documentation</a> | '
            . '<a href="' . Brand::SUPPORT . '" target="_blank">Support</a>',
        'author' => '<a href="' . Brand::WEBSITE . '" target="_blank" title="' . Brand::COMPANY . '">'
            . '<img src="../modules/addons/' . Settings::MODULE . '/' . Brand::LOGO_LOCAL . '" alt="' . Brand::COMPANY . '" style="height:22px;width:auto;"></a>',
        'language' => 'english',
        'version' => Settings::VERSION,
        'fields' => [
            'abandon_minutes' => [
                'FriendlyName' => 'Abandoned After',
                'Type' => 'dropdown',
                'Options' => ['15' => '15 minutes', '30' => '30 minutes', '60' => '1 hour', '120' => '2 hours', '240' => '4 hours', '1440' => '24 hours'],
                'Default' => '60',
                'Description' => 'How long a cart must be left untouched before it counts as abandoned.',
            ],
            'capture_guests' => [
                'FriendlyName' => 'Capture Guests',
                'Type' => 'yesno',
                'Default' => 'on',
                'Description' => 'Let visitors who are not logged in save their cart with their email address.',
            ],
            'gate_mode' => [
                'FriendlyName' => 'Ask Email on Order',
                'Type' => 'dropdown',
                'Options' => [
                    'off' => 'Off',
                    'optional' => 'Optional - ask once, with a "Skip" link (recommended)',
                    'required' => 'Required - guests must enter an email or log in to continue',
                ],
                'Default' => 'optional',
                'Description' => 'Ask guests for their email after they click Order Now. Shown once: never to logged-in clients, '
                    . 'never again after an email is given (remembered 30 days), and not again after Skip for the days below.',
            ],
            'gate_title' => ['FriendlyName' => 'Ask Email Title', 'Type' => 'text', 'Size' => '50', 'Default' => 'Where should we send your cart?'],
            'gate_text' => [
                'FriendlyName' => 'Ask Email Text',
                'Type' => 'textarea',
                'Rows' => '2',
                'Default' => 'Enter your email to continue. We will keep your cart safe so you can finish your order any time.',
            ],
            'gate_skip_days' => [
                'FriendlyName' => 'Do Not Ask Again After Skip',
                'Type' => 'text',
                'Size' => '5',
                'Default' => '7',
                'Description' => 'Days before a visitor who clicked Skip is asked again (Optional mode).',
            ],
            'capture_checkout_email' => [
                'FriendlyName' => 'Capture Checkout Email',
                'Type' => 'yesno',
                'Default' => 'on',
                'Description' => 'Save the cart as soon as a guest types their email on the checkout form. Turned off automatically when a GDPR statement is set.',
            ],
            'exit_modal' => [
                'FriendlyName' => 'Save-Cart Pop-up',
                'Type' => 'yesno',
                'Default' => 'on',
                'Description' => 'Show a "save your cart" pop-up when a guest is about to leave the cart, plus a small "Email me this cart" button.',
            ],
            'modal_title' => ['FriendlyName' => 'Pop-up Title', 'Type' => 'text', 'Size' => '50', 'Default' => 'Save your cart?'],
            'modal_text' => [
                'FriendlyName' => 'Pop-up Text',
                'Type' => 'textarea',
                'Rows' => '3',
                'Default' => 'Enter your email and we will send you a link to finish your order whenever you are ready.',
            ],
            'modal_button' => ['FriendlyName' => 'Pop-up Button', 'Type' => 'text', 'Size' => '30', 'Default' => 'Email me my cart'],
            'gdpr_text' => [
                'FriendlyName' => 'Consent Statement',
                'Type' => 'textarea',
                'Rows' => '2',
                'Description' => 'Optional. When set, guests must tick this statement in the pop-up, and checkout email capture is disabled.',
            ],
            'respect_marketing_optout' => [
                'FriendlyName' => 'Respect Marketing Opt-out',
                'Type' => 'yesno',
                'Description' => 'Do not send reminders to clients who have not opted in to marketing emails. Leave off if most clients never ticked the opt-in.',
            ],
            'exclude_groups' => [
                'FriendlyName' => 'Exclude Client Groups',
                'Type' => 'text',
                'Size' => '30',
                'Description' => 'Comma separated client group IDs that never receive reminders (e.g. resellers, staff).',
            ],
            'min_cart_value' => [
                'FriendlyName' => 'Minimum Cart Value',
                'Type' => 'text',
                'Size' => '10',
                'Default' => '0',
                'Description' => 'Only send reminders for carts worth at least this much (0 = all carts).',
            ],
            'promo_prefix' => [
                'FriendlyName' => 'Promo Code Prefix',
                'Type' => 'text',
                'Size' => '15',
                'Default' => 'COMEBACK',
                'Description' => 'Unique codes look like COMEBACK-4F9A2C.',
            ],
            'expire_days' => [
                'FriendlyName' => 'Expire After (days)',
                'Type' => 'text',
                'Size' => '5',
                'Default' => '7',
                'Description' => 'Days after the last reminder before an unrecovered cart is marked expired.',
            ],
            'cleanup_days' => [
                'FriendlyName' => 'Keep History (days)',
                'Type' => 'text',
                'Size' => '5',
                'Default' => '90',
                'Description' => 'Finished carts and their email history are deleted after this many days.',
            ],
            'disposable_domains' => [
                'FriendlyName' => 'Blocked Email Domains',
                'Type' => 'textarea',
                'Rows' => '2',
                'Description' => 'Extra throwaway email domains to reject (comma or line separated). Common ones are built in.',
            ],
            'sender_source' => [
                'FriendlyName' => 'Reminder Sender',
                'Type' => 'dropdown',
                'Options' => [
                    'general' => 'General tab: Company Name + Email Address (recommended)',
                    'mail' => 'Mail tab: System Emails From Name / Email (same as other WHMCS emails)',
                    'custom' => 'Custom: the name and email below',
                ],
                'Default' => 'general',
                'Description' => 'Who cart reminder emails come from, for clients and guests.',
            ],
            'sender_name' => ['FriendlyName' => 'Custom Sender Name', 'Type' => 'text', 'Size' => '40', 'Description' => 'Used with "Custom", e.g. TextraHost Sales.'],
            'sender_email' => [
                'FriendlyName' => 'Custom Sender Email',
                'Type' => 'text',
                'Size' => '40',
                'Description' => 'Used with "Custom". Use an address on a domain your mail server may send for (SPF/DKIM).',
            ],
            'admin_notify' => [
                'FriendlyName' => 'Notify Admins',
                'Type' => 'yesno',
                'Description' => 'Email admins (system notifications) when a cart is recovered.',
            ],
            'delete_on_deactivate' => [
                'FriendlyName' => 'Delete Data on Deactivate',
                'Type' => 'yesno',
                'Description' => 'Remove the module tables, its email templates and unused promo codes when deactivating.',
            ],
        ],
    ];
}

function textrahost_cart_activate()
{
    try {
        Installer::activate();
        return ['status' => 'success', 'description' => 'Thank you for choosing ' . Brand::PRODUCT . '! Recovery emails "'
            . Installer::TEMPLATE_PREFIX . '1-5" were added to your email templates and a 3-step flow is ready. '
            . 'Review it under Addons > ' . Brand::PRODUCT . ' > Recovery Flows. Need help? ' . Brand::SUPPORT];
    } catch (\Exception $e) {
        return ['status' => 'error', 'description' => 'Activation failed: ' . $e->getMessage()];
    }
}

function textrahost_cart_deactivate()
{
    try {
        Installer::deactivate(Settings::enabled('delete_on_deactivate'));
        return ['status' => 'success', 'description' => Brand::PRODUCT . ' has been deactivated.'];
    } catch (\Exception $e) {
        return ['status' => 'error', 'description' => 'Deactivation failed: ' . $e->getMessage()];
    }
}

function textrahost_cart_upgrade($vars)
{
    Installer::ensureSchema();
    Installer::installTemplates();
}

function textrahost_cart_output($vars)
{
    (new Controller($vars))->dispatch();
}

function textrahost_cart_clientarea($vars)
{
    return Frontend::handle();
}

function textrahost_cart_sidebar($vars)
{
    $link = $vars['modulelink'];
    $items = ['' => 'Dashboard', 'carts' => 'Carts', 'flows' => 'Recovery Flows', 'optouts' => 'Opt-outs', 'tools' => 'Tools'];
    $html = '<span class="header"><i class="fas fa-shopping-cart"></i> ' . Brand::PRODUCT . '</span><ul class="menu">';
    foreach ($items as $action => $label) {
        $href = $action === '' ? $link : $link . '&action=' . $action;
        $html .= '<li><a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">' . $label . '</a></li>';
    }
    $html .= '</ul><span class="header"><i class="fas fa-life-ring"></i> ' . Brand::COMPANY . '</span><ul class="menu">';
    foreach (Brand::links() as $l) {
        $html .= '<li><a href="' . htmlspecialchars($l[1], ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener">' . $l[0] . '</a></li>';
    }
    return $html . '</ul>';
}
