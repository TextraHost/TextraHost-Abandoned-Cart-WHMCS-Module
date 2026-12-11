<?php
/**
 * TextraHost Abandoned Cart - schema, default flows and email templates.
 */

namespace TextraHost\AbandonedCart;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

class Installer
{
    const TEMPLATE_PREFIX = 'TextraHost Cart Recovery ';

    public static function activate()
    {
        self::ensureSchema();
        self::installTemplates();
        if (!Flow::all(false)) {
            Flow::save(Flow::defaults());
        }
    }

    public static function deactivate($purge)
    {
        if (!$purge) {
            return;
        }
        Promo::deleteUnused(true);
        Capsule::table('tblemailtemplates')->where('name', 'like', self::TEMPLATE_PREFIX . '%')->delete();
        $schema = Capsule::schema();
        foreach ([Settings::TABLE_MESSAGES, Settings::TABLE_CARTS, Settings::TABLE_OPTOUTS, Settings::TABLE_META] as $table) {
            $schema->dropIfExists($table);
        }
    }

    public static function ensureSchema()
    {
        $schema = Capsule::schema();

        if (!$schema->hasTable(Settings::TABLE_META)) {
            $schema->create(Settings::TABLE_META, function ($table) {
                $table->increments('id');
                $table->string('name', 100)->unique();
                $table->text('value')->nullable();
            });
        }

        if (!$schema->hasTable(Settings::TABLE_CARTS)) {
            $schema->create(Settings::TABLE_CARTS, function ($table) {
                $table->increments('id');
                $table->string('token', 64)->unique();
                $table->string('session_key', 64)->default('')->index();
                $table->unsignedInteger('userid')->default(0)->index();
                $table->string('type', 10)->default('guest');
                $table->string('email', 191)->default('')->index();
                $table->string('firstname', 100)->default('');
                $table->string('lastname', 100)->default('');
                $table->mediumText('cart_data')->nullable();
                $table->text('items_text')->nullable();
                $table->unsignedInteger('item_count')->default(0);
                $table->decimal('value', 16, 2)->default(0);
                $table->unsignedInteger('currency_id')->default(0);
                $table->string('status', 20)->default('active')->index();
                $table->unsignedTinyInteger('step')->default(0);
                $table->string('note', 191)->default('');
                $table->boolean('consent')->default(0);
                $table->string('source', 20)->default('');
                $table->string('ip', 45)->default('');
                $table->dateTime('last_seen')->nullable()->index();
                $table->dateTime('abandoned_at')->nullable();
                $table->dateTime('next_send_at')->nullable()->index();
                $table->dateTime('opened_at')->nullable();
                $table->dateTime('clicked_at')->nullable();
                $table->unsignedInteger('order_id')->default(0);
                $table->unsignedInteger('invoice_id')->default(0)->index();
                $table->decimal('recovered_amount', 16, 2)->default(0);
                $table->decimal('discount_amount', 16, 2)->default(0);
                $table->dateTime('recovered_at')->nullable();
                $table->dateTime('created_at')->nullable();
                $table->dateTime('updated_at')->nullable();
            });
        }

        if (!$schema->hasTable(Settings::TABLE_MESSAGES)) {
            $schema->create(Settings::TABLE_MESSAGES, function ($table) {
                $table->increments('id');
                $table->unsignedInteger('cart_id')->index();
                $table->unsignedTinyInteger('step')->default(0);
                $table->string('channel', 20)->default('email');
                $table->string('template', 191)->default('');
                $table->string('promo_code', 40)->default('');
                $table->string('status', 20)->default('sent');
                $table->text('error')->nullable();
                $table->dateTime('sent_at')->nullable();
                $table->dateTime('opened_at')->nullable();
                $table->dateTime('clicked_at')->nullable();
            });
        }

        if (!$schema->hasTable(Settings::TABLE_OPTOUTS)) {
            $schema->create(Settings::TABLE_OPTOUTS, function ($table) {
                $table->increments('id');
                $table->string('email', 191)->unique();
                $table->dateTime('created_at')->nullable();
            });
        }
    }

    /* ------------------------------------------------------ email templates */

    /**
     * Create the recovery templates (type "general") if they do not exist.
     * Admins edit them under Configuration > Email Templates.
     */
    public static function installTemplates()
    {
        $columns = Capsule::schema()->getColumnListing('tblemailtemplates');
        foreach (self::defaultTemplates() as $i => $tpl) {
            $name = self::TEMPLATE_PREFIX . ($i + 1);
            if (Capsule::table('tblemailtemplates')->where('name', $name)->where('language', '')->exists()) {
                continue;
            }
            $row = [
                'type' => 'general',
                'name' => $name,
                'subject' => $tpl[0],
                'message' => $tpl[1],
                'attachments' => '',
                'fromname' => '',
                'fromemail' => '',
                'disabled' => 0,
                'custom' => 1,
                'language' => '',
                'copyto' => '',
                'blind_copy_to' => '',
                'plaintext' => 0,
                'created_at' => Settings::now(),
                'updated_at' => Settings::now(),
            ];
            Capsule::table('tblemailtemplates')->insert(array_intersect_key($row, array_flip($columns)));
        }
    }

    public static function templateNames()
    {
        $names = [];
        foreach (Capsule::table('tblemailtemplates')->where('type', 'general')->where('language', '')->orderBy('name')->get(['name']) as $row) {
            $names[] = $row->name;
        }
        return $names;
    }

    /**
     * Default subjects and bodies. Only {$var} and {if $var}..{else}..{/if}
     * are used so the same text works in WHMCS (Smarty) and in the guest mailer.
     */
    public static function defaultTemplates()
    {
        $button = '<p style="margin:24px 0;"><a href="{$thac_restore_url}" style="background:#306abf;color:#ffffff;padding:12px 22px;'
            . 'border-radius:6px;text-decoration:none;font-weight:bold;display:inline-block;">Complete my order</a></p>';
        $items = '<div style="border:1px solid #e2e8f0;border-radius:6px;padding:12px 16px;margin:16px 0;">{$thac_cart_items}'
            . '<p style="margin:10px 0 0;"><strong>Estimated total:</strong> {$thac_cart_total}</p></div>';
        $promo = '{if $thac_promo_code}<p style="background:#e8f0fb;border-radius:6px;padding:12px 16px;">'
            . 'Use code <strong style="font-size:16px;letter-spacing:1px;">{$thac_promo_code}</strong> at checkout for '
            . '<strong>{$thac_promo_text}</strong>. It can be used once and is valid until {$thac_promo_expiry}.</p>{/if}';
        $footer = '<p>Questions about your order? Just reply to this email and we will help.</p>'
            . '<p style="font-size:11px;color:#888888;">You received this because you started an order with {$company_name}. '
            . '<a href="{$thac_unsubscribe_url}" style="color:#888888;">Stop cart reminders</a>.</p>{$thac_tracking_pixel}';

        return [
            ['You left something in your cart',
                '<p>Hi {$client_name},</p><p>You were about to order the following from {$company_name}, but did not finish checking out:</p>'
                . $items . $promo . '<p>Your cart is saved. Pick up right where you left off:</p>' . $button . $footer],
            ['Still thinking it over? {if $thac_promo_text}Here is {$thac_promo_text}{else}Your cart is waiting{/if}',
                '<p>Hi {$client_name},</p><p>Your cart at {$company_name} is still saved. If something held you back, we would love to help.</p>'
                . $items . $promo . $button . $footer],
            ['Last chance: your cart{if $thac_promo_code} and discount{/if} will expire soon',
                '<p>Hi {$client_name},</p><p>This is a final reminder about the items waiting in your cart.</p>'
                . $items . $promo . $button . $footer],
            ['Your cart at {$company_name} is waiting',
                '<p>Hi {$client_name},</p><p>You still have items saved in your cart.</p>' . $items . $promo . $button . $footer],
            ['Come back and finish your order',
                '<p>Hi {$client_name},</p><p>Your saved cart is ready whenever you are.</p>' . $items . $promo . $button . $footer],
        ];
    }
}
