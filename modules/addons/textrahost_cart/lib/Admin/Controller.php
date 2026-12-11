<?php
/**
 * TextraHost Abandoned Cart - admin area pages (Addons > TextraHost Abandoned Cart).
 */

namespace TextraHost\AbandonedCart\Admin;

use TextraHost\AbandonedCart\Brand;
use TextraHost\AbandonedCart\Cart;
use TextraHost\AbandonedCart\Currency;
use TextraHost\AbandonedCart\Flow;
use TextraHost\AbandonedCart\Installer;
use TextraHost\AbandonedCart\Mailer;
use TextraHost\AbandonedCart\Settings;
use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

class Controller
{
    const PER_PAGE = 50;

    private $link;
    private $messages = [];

    private static $tabs = [
        'dashboard' => ['Dashboard', 'fa-tachometer-alt'],
        'carts' => ['Carts', 'fa-shopping-cart'],
        'flows' => ['Recovery Flows', 'fa-stream'],
        'optouts' => ['Opt-outs', 'fa-user-slash'],
        'tools' => ['Tools', 'fa-tools'],
    ];

    private static $statusClass = [
        'active' => 'info', 'abandoned' => 'warning', 'ordered' => 'primary', 'recovered' => 'success',
        'converted' => 'success', 'expired' => 'default', 'skipped' => 'default', 'unsubscribed' => 'danger',
    ];

    public function __construct(array $vars)
    {
        $this->link = $vars['modulelink'];
    }

    public function dispatch()
    {
        Installer::ensureSchema();
        $action = isset($_REQUEST['action']) ? (string) $_REQUEST['action'] : 'dashboard';
        if (!isset(self::$tabs[$action])) {
            $action = 'dashboard';
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            check_token('WHMCS.admin.default');
            $this->handlePost($action);
        }

        echo '<link rel="stylesheet" href="../modules/addons/' . Settings::MODULE . '/assets/admin.css?v=' . Settings::VERSION . '">';
        echo '<div class="thac" style="--thac-primary:' . Brand::COLOR_PRIMARY . ';--thac-dark:' . Brand::COLOR_PRIMARY_DARK . ';--thac-accent:' . Brand::COLOR_ACCENT . ';">';
        $this->renderHeader();
        $this->renderTabs($action);
        foreach ($this->messages as $m) {
            echo '<div class="alert alert-' . $m[0] . '">' . $m[1] . '</div>';
        }
        $method = 'page' . ucfirst($action);
        $this->$method();
        $this->renderFooter();
        echo '</div>';
    }

    /* =============================================================== POST */

    private function handlePost($action)
    {
        $tool = isset($_POST['tool']) ? (string) $_POST['tool'] : '';
        if ($action === 'flows' && $tool === 'save_flows') {
            Flow::save(isset($_POST['flows']) && is_array($_POST['flows']) ? $_POST['flows'] : []);
            $this->flash('success', 'Recovery flows saved.');
            return;
        }
        switch ($tool) {
            case 'send_now':
                $cart = Cart::find(isset($_POST['id']) ? (int) $_POST['id'] : 0);
                if (!$cart || $cart->email === '') {
                    $this->flash('danger', 'This cart has no email address.');
                } elseif (!in_array($cart->status, Cart::OPEN, true)) {
                    $this->flash('warning', 'Reminders can only be sent for active or abandoned carts.');
                } else {
                    if ($cart->status === Cart::STATUS_ACTIVE) {
                        Cart::setStatus($cart->id, Cart::STATUS_ABANDONED, ['abandoned_at' => Settings::now()]);
                        $cart = Cart::find($cart->id);
                    }
                    $result = Flow::sendStep($cart);
                    $this->flash($result === true ? 'success' : 'danger', $result === true ? 'The next reminder was sent.' : 'Sending failed: ' . self::e($result));
                }
                break;
            case 'expire':
                Cart::setStatus(isset($_POST['id']) ? (int) $_POST['id'] : 0, Cart::STATUS_EXPIRED, ['next_send_at' => null, 'note' => 'Stopped by admin']);
                $this->flash('success', 'Reminders for this cart were stopped.');
                break;
            case 'delete':
                $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
                Capsule::table(Settings::TABLE_MESSAGES)->where('cart_id', $id)->delete();
                Capsule::table(Settings::TABLE_CARTS)->where('id', $id)->delete();
                $this->flash('success', 'The cart record was deleted.');
                unset($_GET['id']);
                break;
            case 'run':
                $s = Flow::run(true);
                $this->flash('success', 'Recovery run finished: ' . $s['abandoned'] . ' newly abandoned, ' . $s['sent'] . ' sent, '
                    . $s['failed'] . ' failed, ' . $s['skipped'] . ' skipped, ' . $s['expired'] . ' expired, ' . $s['cleaned'] . ' old records cleaned up.');
                break;
            case 'test_email':
                $this->sendTestEmail();
                break;
            case 'templates':
                Installer::installTemplates();
                $this->flash('success', 'Missing recovery email templates were re-created.');
                break;
            case 'optout_add':
                $email = strtolower(trim(isset($_POST['email']) ? (string) $_POST['email'] : ''));
                if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    if (!Capsule::table(Settings::TABLE_OPTOUTS)->where('email', $email)->exists()) {
                        Capsule::table(Settings::TABLE_OPTOUTS)->insert(['email' => $email, 'created_at' => Settings::now()]);
                    }
                    $this->flash('success', self::e($email) . ' will not receive cart reminders.');
                } else {
                    $this->flash('danger', 'Please enter a valid email address.');
                }
                break;
            case 'optout_remove':
                Capsule::table(Settings::TABLE_OPTOUTS)->where('id', isset($_POST['id']) ? (int) $_POST['id'] : 0)->delete();
                $this->flash('success', 'The address was removed from the opt-out list.');
                break;
        }
    }

    private function sendTestEmail()
    {
        $to = trim(isset($_POST['to']) ? (string) $_POST['to'] : '');
        $templateName = isset($_POST['template']) ? (string) $_POST['template'] : '';
        $template = Capsule::table('tblemailtemplates')->where('name', $templateName)->where('language', '')->first();
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || !$template) {
            $this->flash('danger', 'Choose a template and enter a valid email address.');
            return;
        }
        $currency = Currency::defaultCurrency();
        $record = (object) ['firstname' => 'Test', 'lastname' => 'Customer', 'email' => $to];
        $vars = Mailer::baseVars($record) + [
            'thac_step' => 1,
            'thac_cart_items' => '<ul style="margin:0;padding-left:18px;"><li>Business Hosting - example.com (Annually)</li><li>Domain registration - example.com (1 year)</li></ul>',
            'thac_cart_total' => Currency::format(4999, $currency),
            'thac_restore_url' => Settings::systemUrl() . 'cart.php?a=view',
            'thac_unsubscribe_url' => Settings::systemUrl(),
            'thac_tracking_pixel' => '',
            'thac_promo_code' => 'COMEBACK-TEST01',
            'thac_promo_text' => '10% off',
            'thac_promo_expiry' => date('d M Y', strtotime('+3 days')),
        ];
        // Same decoding and global header/footer as a real guest reminder.
        $subject = '[TEST] ' . Mailer::render(Mailer::decode($template->subject), $vars);
        $body = Mailer::render(Mailer::decode($template->message), $vars);
        $template = Mailer::applySender($template);
        $result = Mailer::deliver($to, 'Test Customer', $subject, Mailer::wrap($body, $vars), $template);
        list($fromName, $fromEmail) = Mailer::sender();
        $this->flash($result === true ? 'success' : 'danger', $result === true
            ? 'Test email sent to ' . self::e($to) . ' from "' . self::e($template->fromname ?: $fromName) . '" &lt;' . self::e($template->fromemail ?: $fromEmail) . '&gt; '
                . 'using the guest mail path (' . (Mailer::smtpConfig() ? 'WHMCS SMTP settings' : 'PHP mail') . ').'
            : 'Test email failed: ' . self::e($result));
    }

    /* ========================================================== dashboard */

    private function pageDashboard()
    {
        $days = isset($_GET['days']) && in_array((int) $_GET['days'], [7, 30, 90, 365], true) ? (int) $_GET['days'] : 30;
        $since = date('Y-m-d H:i:s', time() - $days * 86400);

        echo '<div class="thac-period">';
        foreach ([7, 30, 90, 365] as $d) {
            echo '<a class="btn btn-sm ' . ($d === $days ? 'btn-primary' : 'btn-default') . '" href="' . self::e($this->link . '&days=' . $d) . '">Last ' . $d . ' days</a> ';
        }
        echo '</div>';

        $carts = Capsule::table(Settings::TABLE_CARTS)->where('created_at', '>=', $since);
        $captured = (clone $carts)->count();
        $withEmail = (clone $carts)->where('email', '!=', '')->count();
        $reminded = (clone $carts)->where('step', '>', 0)->count();
        $recoveredQ = Capsule::table(Settings::TABLE_CARTS)->where('status', Cart::STATUS_RECOVERED)->where('recovered_at', '>=', $since);
        $recovered = (clone $recoveredQ)->count();
        $guestsConverted = (clone $recoveredQ)->where('type', 'guest')->where('userid', '>', 0)->count();
        $revenue = $this->buckets((clone $recoveredQ), 'recovered_amount');
        $discounts = $this->buckets((clone $recoveredQ), 'discount_amount');

        $msgs = Capsule::table(Settings::TABLE_MESSAGES)->where('sent_at', '>=', $since);
        $sent = (clone $msgs)->where('status', 'sent')->count();
        $opened = (clone $msgs)->where('status', 'sent')->whereNotNull('opened_at')->count();
        $clicked = (clone $msgs)->where('status', 'sent')->whereNotNull('clicked_at')->count();
        $failed = (clone $msgs)->where('status', 'failed')->count();
        $pct = function ($a, $b) {
            return $b > 0 ? round($a / $b * 100, 1) . '%' : '-';
        };

        echo '<div class="row thac-summary">'
            . $this->tile('Recovered revenue', $revenue, true)
            . $this->tile('Recovered orders', number_format($recovered))
            . $this->tile('Recovery rate', $pct($recovered, $reminded), false, 'of carts that got a reminder')
            . $this->tile('Carts captured', number_format($captured), false, number_format($withEmail) . ' with an email')
            . $this->tile('Emails sent', number_format($sent), false, 'open ' . $pct($opened, $sent) . ' / click ' . $pct($clicked, $sent))
            . $this->tile('Discounts given', $discounts, true, $guestsConverted . ' guest(s) became clients')
            . '</div>';
        if ($failed > 0) {
            echo '<div class="alert alert-warning">' . $failed . ' email(s) failed in this period. Open a cart to see the error, or use Tools &gt; Send test email.</div>';
        }

        echo '<div class="row"><div class="col-md-6">';
        // Pipeline: carts waiting for each step.
        echo '<div class="panel panel-default"><div class="panel-heading"><strong>Recovery pipeline</strong> <small class="text-muted">open carts right now</small></div>'
            . '<table class="table table-condensed thac-table"><thead><tr><th>Stage</th><th class="text-right">Carts</th><th class="text-right">Value</th></tr></thead><tbody>';
        $stages = [
            ['Active (still shopping)', Capsule::table(Settings::TABLE_CARTS)->where('status', Cart::STATUS_ACTIVE)->where('email', '!=', '')],
            ['Abandoned, waiting for step 1', Capsule::table(Settings::TABLE_CARTS)->where('status', Cart::STATUS_ABANDONED)->where('step', 0)],
        ];
        for ($i = 1; $i < Flow::MAX_STEPS; $i++) {
            $stages[] = ['Reminder ' . $i . ' sent', Capsule::table(Settings::TABLE_CARTS)->where('status', Cart::STATUS_ABANDONED)->where('step', $i)];
        }
        $stages[] = ['Ordered, awaiting payment', Capsule::table(Settings::TABLE_CARTS)->where('status', Cart::STATUS_ORDERED)];
        foreach ($stages as $s) {
            $count = (clone $s[1])->count();
            echo '<tr><td>' . self::e($s[0]) . '</td><td class="text-right">' . $count . '</td><td class="text-right">'
                . ($count ? $this->buckets($s[1], 'value') : '-') . '</td></tr>';
        }
        echo '</tbody></table></div></div><div class="col-md-6">';

        echo '<div class="panel panel-default"><div class="panel-heading"><strong>Setup checklist</strong></div><ul class="list-group">';
        foreach ($this->healthChecks() as $c) {
            $icon = $c[0] === 'ok' ? 'fa-check-circle text-success' : ($c[0] === 'warn' ? 'fa-exclamation-triangle text-warning' : 'fa-times-circle text-danger');
            echo '<li class="list-group-item"><i class="fas ' . $icon . '"></i> ' . $c[1] . '</li>';
        }
        echo '</ul></div></div></div>';
    }

    private function healthChecks()
    {
        $checks = [];
        $last = (int) Settings::meta('last_run', 0);
        if ($last === 0) {
            $checks[] = ['warn', 'The recovery worker has not run yet. It runs with the WHMCS cron (every 5 minutes); you can also use Tools &gt; Run recovery now.'];
        } elseif ($last < time() - 3600) {
            $checks[] = ['bad', 'The recovery worker last ran ' . self::e(date('d M Y H:i', $last)) . '. Check that the WHMCS cron job runs every 5 minutes.'];
        } else {
            $checks[] = ['ok', 'Recovery worker last ran ' . self::e(date('H:i', $last)) . '.'];
        }

        foreach (Flow::TYPES as $type) {
            $enabled = 0;
            $missing = [];
            foreach (Flow::all()[$type] as $i => $s) {
                if (!empty($s['enabled'])) {
                    $enabled++;
                    if (!Capsule::table('tblemailtemplates')->where('name', $s['template'])->where('language', '')->exists()) {
                        $missing[] = 'step ' . ($i + 1);
                    }
                }
            }
            $label = $type === 'client' ? 'Client flow' : 'Guest flow';
            if ($enabled === 0) {
                $checks[] = ['warn', $label . ' has no enabled steps.'];
            } elseif ($missing) {
                $checks[] = ['bad', $label . ': the email template for ' . implode(', ', $missing) . ' is missing. Use Tools &gt; Re-create email templates or pick another template.'];
            } else {
                $checks[] = ['ok', $label . ': ' . $enabled . ' reminder step(s) enabled.'];
            }
        }

        if (Settings::enabled('capture_guests')) {
            $checks[] = [Mailer::smtpConfig() ? 'ok' : 'warn', 'Guest emails are sent with ' . (Mailer::smtpConfig() ? 'your WHMCS SMTP settings.' : 'PHP mail(). Configure SMTP in WHMCS for better delivery, then send a test from Tools.')];
        } else {
            $checks[] = ['warn', 'Guest capture is off, so only logged-in clients are tracked.'];
        }
        if (!class_exists('\PHPMailer\PHPMailer\PHPMailer')) {
            $checks[] = ['warn', 'The PHPMailer library was not found; guest emails fall back to PHP mail().'];
        }
        return $checks;
    }

    /* ============================================================== carts */

    private function pageCarts()
    {
        if (!empty($_GET['id'])) {
            $cart = Cart::find((int) $_GET['id']);
            if ($cart) {
                $this->cartDetail($cart);
                return;
            }
        }
        $status = isset($_GET['status']) && isset(self::$statusClass[$_GET['status']]) ? (string) $_GET['status'] : '';
        $type = isset($_GET['type']) && in_array($_GET['type'], Flow::TYPES, true) ? (string) $_GET['type'] : '';
        $q = substr(trim(isset($_GET['q']) ? (string) $_GET['q'] : ''), 0, 100);
        $page = max(1, isset($_GET['page']) ? (int) $_GET['page'] : 1);

        $query = Capsule::table(Settings::TABLE_CARTS);
        if ($status !== '') {
            $query->where('status', $status);
        }
        if ($type !== '') {
            $query->where('type', $type);
        }
        if ($q !== '') {
            $term = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $query->where(function ($w) use ($term, $q) {
                if (ctype_digit($q)) {
                    $w->orWhere('id', (int) $q);
                }
                $w->orWhere('email', 'like', $term)->orWhere('firstname', 'like', $term)->orWhere('lastname', 'like', $term);
            });
        }
        $total = (clone $query)->count();
        $rows = $query->orderBy('id', 'desc')->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE)->get();

        $statusOptions = ['' => 'Any status'];
        foreach (array_keys(self::$statusClass) as $s) {
            $statusOptions[$s] = ucfirst($s);
        }
        echo '<form method="get" action="addonmodules.php" class="well well-sm form-inline thac-filters">'
            . '<input type="hidden" name="module" value="' . Settings::MODULE . '"><input type="hidden" name="action" value="carts">'
            . $this->select('status', $statusOptions, $status) . ' '
            . $this->select('type', ['' => 'Clients and guests', 'client' => 'Clients', 'guest' => 'Guests'], $type) . ' '
            . '<input type="text" name="q" class="form-control input-sm" placeholder="Email, name or cart #" value="' . self::e($q) . '"> '
            . '<button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-search"></i> Filter</button> '
            . '<a href="' . self::e($this->link . '&action=carts') . '" class="btn btn-default btn-sm">Reset</a></form>';

        echo '<div class="table-responsive"><table class="table table-striped table-condensed table-hover thac-table"><thead><tr>'
            . '<th>#</th><th>Customer</th><th>Type</th><th>Items</th><th class="text-right">Value</th><th>Status</th><th>Step</th>'
            . '<th>Last seen</th><th>Next reminder</th><th>Engagement</th><th></th></tr></thead><tbody>';
        if (count($rows) === 0) {
            echo '<tr><td colspan="11" class="text-center text-muted">No carts found.</td></tr>';
        }
        foreach ($rows as $r) {
            $url = $this->link . '&action=carts&id=' . (int) $r->id;
            echo '<tr><td><a href="' . self::e($url) . '">' . (int) $r->id . '</a></td>'
                . '<td>' . $this->customer($r) . '</td>'
                . '<td>' . ($r->type === 'client' ? '<span class="label label-primary">Client</span>' : '<span class="label label-default">Guest</span>') . '</td>'
                . '<td>' . (int) $r->item_count . '</td>'
                . '<td class="text-right">' . self::money($r->value, Currency::byId($r->currency_id)) . '</td>'
                . '<td>' . self::statusBadge($r->status) . '</td>'
                . '<td>' . (int) $r->step . '</td>'
                . '<td>' . self::e(self::date($r->last_seen)) . '</td>'
                . '<td>' . self::e(self::date($r->next_send_at)) . '</td>'
                . '<td>' . ($r->opened_at ? '<i class="fas fa-envelope-open text-info" title="Opened"></i> ' : '')
                . ($r->clicked_at ? '<i class="fas fa-mouse-pointer text-success" title="Clicked"></i>' : '') . '</td>'
                . '<td><a class="btn btn-default btn-xs" href="' . self::e($url) . '">View</a></td></tr>';
        }
        echo '</tbody></table></div>';
        $this->pagination($total, $page, ['action' => 'carts', 'status' => $status, 'type' => $type, 'q' => $q]);
    }

    private function cartDetail($cart)
    {
        $currency = Currency::byId($cart->currency_id);
        $items = json_decode((string) $cart->items_text, true);
        $back = $this->link . '&action=carts';
        echo '<p><a href="' . self::e($back) . '">&laquo; All carts</a></p>';
        echo '<div class="row"><div class="col-md-5"><div class="panel panel-default"><div class="panel-heading"><strong>Cart #' . (int) $cart->id . '</strong> '
            . self::statusBadge($cart->status) . '</div><table class="table table-condensed">'
            . '<tr><td width="40%">Customer</td><td>' . $this->customer($cart) . '</td></tr>'
            . '<tr><td>Type</td><td>' . self::e(ucfirst($cart->type)) . ($cart->source ? ' <small class="text-muted">(' . self::e($cart->source) . ')</small>' : '') . '</td></tr>'
            . '<tr><td>Value</td><td>' . self::money($cart->value, $currency) . '</td></tr>'
            . '<tr><td>Created</td><td>' . self::e(self::date($cart->created_at)) . '</td></tr>'
            . '<tr><td>Last seen</td><td>' . self::e(self::date($cart->last_seen)) . '</td></tr>'
            . '<tr><td>Abandoned</td><td>' . self::e(self::date($cart->abandoned_at)) . '</td></tr>'
            . '<tr><td>Reminders sent</td><td>' . (int) $cart->step . '</td></tr>'
            . '<tr><td>Next reminder</td><td>' . self::e(self::date($cart->next_send_at)) . '</td></tr>'
            . ($cart->order_id ? '<tr><td>Order</td><td><a href="orders.php?action=view&id=' . (int) $cart->order_id . '">#' . (int) $cart->order_id . '</a>'
                . ($cart->invoice_id ? ' / <a href="invoices.php?action=edit&id=' . (int) $cart->invoice_id . '">invoice #' . (int) $cart->invoice_id . '</a>' : '') . '</td></tr>' : '')
            . ((float) $cart->recovered_amount > 0 ? '<tr><td>Recovered</td><td><strong>' . self::money($cart->recovered_amount, $currency) . '</strong>'
                . ((float) $cart->discount_amount > 0 ? ' <small class="text-muted">(discount ' . self::money($cart->discount_amount, $currency) . ')</small>' : '') . '</td></tr>' : '')
            . ($cart->consent ? '<tr><td>Consent</td><td>Given</td></tr>' : '')
            . ($cart->note !== '' ? '<tr><td>Note</td><td>' . self::e($cart->note) . '</td></tr>' : '')
            . '</table></div>';

        if (in_array($cart->status, Cart::OPEN, true)) {
            echo '<form method="post" action="' . self::e($back . '&id=' . (int) $cart->id) . '" class="thac-inline">' . self::csrf()
                . '<input type="hidden" name="id" value="' . (int) $cart->id . '"><button name="tool" value="send_now" class="btn btn-primary btn-sm"' . ($cart->email === '' ? ' disabled' : '') . '>'
                . '<i class="fas fa-paper-plane"></i> Send next reminder now</button> '
                . '<button name="tool" value="expire" class="btn btn-default btn-sm">Stop reminders</button></form> ';
        }
        echo '<form method="post" action="' . self::e($back) . '" class="thac-inline" onsubmit="return confirm(\'Delete this cart record?\');">' . self::csrf()
            . '<input type="hidden" name="id" value="' . (int) $cart->id . '"><button name="tool" value="delete" class="btn btn-danger btn-sm"><i class="fas fa-trash"></i> Delete</button></form>';
        echo '<p class="small text-muted thac-restore">Restore link: <code>' . self::e(Settings::actionUrl('restore', ['t' => $cart->token])) . '</code></p>';
        echo '</div><div class="col-md-7">';

        echo '<div class="panel panel-default"><div class="panel-heading"><strong>Items</strong></div><ul class="list-group">';
        if (!is_array($items) || !$items) {
            echo '<li class="list-group-item text-muted">No items recorded.</li>';
        } else {
            foreach ($items as $line) {
                echo '<li class="list-group-item">' . self::e($line) . '</li>';
            }
        }
        echo '</ul></div>';

        $messages = Capsule::table(Settings::TABLE_MESSAGES)->where('cart_id', $cart->id)->orderBy('id')->get();
        echo '<div class="panel panel-default"><div class="panel-heading"><strong>Reminder history</strong></div>'
            . '<table class="table table-condensed thac-table"><thead><tr><th>Step</th><th>Template</th><th>Promo code</th><th>Status</th><th>Sent</th><th>Opened</th><th>Clicked</th></tr></thead><tbody>';
        if (count($messages) === 0) {
            echo '<tr><td colspan="7" class="text-muted text-center">No reminders sent yet.</td></tr>';
        }
        foreach ($messages as $m) {
            echo '<tr><td>' . (int) $m->step . '</td><td>' . self::e($m->template) . '</td><td>' . ($m->promo_code ? '<code>' . self::e($m->promo_code) . '</code>' : '-') . '</td>'
                . '<td>' . ($m->status === 'sent' ? '<span class="label label-success">sent</span>' : '<span class="label label-danger" title="' . self::e($m->error) . '">' . self::e($m->status) . '</span>') . '</td>'
                . '<td>' . self::e(self::date($m->sent_at)) . '</td><td>' . self::e(self::date($m->opened_at)) . '</td><td>' . self::e(self::date($m->clicked_at)) . '</td></tr>';
            if ($m->status === 'failed' && $m->error) {
                echo '<tr class="danger"><td></td><td colspan="6" class="small">' . self::e($m->error) . '</td></tr>';
            }
        }
        echo '</tbody></table></div></div></div>';
    }

    /* ============================================================== flows */

    private function pageFlows()
    {
        $flows = Flow::all();
        $templates = Installer::templateNames();
        echo '<p class="text-muted">Each step waits the given number of hours after the previous one (step 1 counts from the moment the cart is marked abandoned). '
            . 'A discount creates a unique, single-use promo code for that customer. Edit the email wording under '
            . '<a href="configemailtemplates.php">Configuration &gt; Email Templates</a> (General Messages: "' . self::e(Installer::TEMPLATE_PREFIX) . '1-5").</p>'
            . '<p class="small text-muted">Template variables: <code>{$client_name}</code> <code>{$thac_cart_items}</code> <code>{$thac_cart_total}</code> '
            . '<code>{$thac_restore_url}</code> <code>{$thac_promo_code}</code> <code>{$thac_promo_text}</code> <code>{$thac_promo_expiry}</code> '
            . '<code>{$thac_unsubscribe_url}</code> <code>{$thac_tracking_pixel}</code> <code>{$thac_step}</code>. For guests only <code>{$var}</code> and '
            . '<code>{if $var}...{else}...{/if}</code> are supported.</p>';
        echo '<form method="post" action="' . self::e($this->link . '&action=flows') . '">' . self::csrf() . '<input type="hidden" name="tool" value="save_flows">';
        foreach (Flow::TYPES as $type) {
            $title = $type === 'client' ? 'Logged-in clients' : 'Guests (saved with their email)';
            echo '<div class="panel panel-default"><div class="panel-heading"><strong>' . $title . '</strong></div>'
                . '<table class="table table-condensed thac-table thac-flow"><thead><tr><th>Step</th><th>On</th><th>Wait (hours)</th><th>Email template</th>'
                . '<th>Discount</th><th>Amount</th><th>Valid (days)</th></tr></thead><tbody>';
            for ($i = 0; $i < Flow::MAX_STEPS; $i++) {
                $s = $flows[$type][$i];
                $n = 'flows[' . $type . '][' . $i . ']';
                $opts = ['' => '- choose -'];
                foreach ($templates as $t) {
                    $opts[$t] = $t;
                }
                if ($s['template'] !== '' && !isset($opts[$s['template']])) {
                    $opts[$s['template']] = $s['template'] . ' (missing)';
                }
                echo '<tr><td><strong>' . ($i + 1) . '</strong></td>'
                    . '<td><input type="checkbox" name="' . $n . '[enabled]" value="1"' . (!empty($s['enabled']) ? ' checked' : '') . '></td>'
                    . '<td><input type="number" min="0" max="8760" name="' . $n . '[delay]" value="' . (int) $s['delay'] . '" class="form-control input-sm thac-num"></td>'
                    . '<td>' . $this->select($n . '[template]', $opts, $s['template']) . '</td>'
                    . '<td>' . $this->select($n . '[discount_type]', ['none' => 'No discount', 'percent' => 'Percent off', 'fixed' => 'Fixed amount off'], $s['discount_type']) . '</td>'
                    . '<td><input type="number" min="0" step="0.01" name="' . $n . '[discount_value]" value="' . self::e($s['discount_value']) . '" class="form-control input-sm thac-num"></td>'
                    . '<td><input type="number" min="0" max="365" name="' . $n . '[valid_days]" value="' . (int) $s['valid_days'] . '" class="form-control input-sm thac-num" title="0 = no expiry"></td></tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '<div class="text-center"><button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Save flows</button></div></form>';
    }

    /* ============================================================ opt-outs */

    private function pageOptouts()
    {
        $rows = Capsule::table(Settings::TABLE_OPTOUTS)->orderBy('id', 'desc')->limit(500)->get();
        echo '<div class="row"><div class="col-md-7"><table class="table table-condensed table-striped thac-table"><thead><tr><th>Email</th><th>Since</th><th></th></tr></thead><tbody>';
        if (count($rows) === 0) {
            echo '<tr><td colspan="3" class="text-muted text-center">Nobody has unsubscribed from cart reminders.</td></tr>';
        }
        foreach ($rows as $r) {
            echo '<tr><td>' . self::e($r->email) . '</td><td>' . self::e(self::date($r->created_at)) . '</td><td class="text-right">'
                . '<form method="post" action="' . self::e($this->link . '&action=optouts') . '" class="thac-inline">' . self::csrf()
                . '<input type="hidden" name="id" value="' . (int) $r->id . '"><button name="tool" value="optout_remove" class="btn btn-default btn-xs">Remove</button></form></td></tr>';
        }
        echo '</tbody></table></div><div class="col-md-5"><div class="panel panel-default"><div class="panel-body">'
            . '<form method="post" action="' . self::e($this->link . '&action=optouts') . '">' . self::csrf()
            . '<label>Block an email address</label><div class="input-group"><input type="email" name="email" class="form-control" required>'
            . '<span class="input-group-btn"><button name="tool" value="optout_add" class="btn btn-default">Add</button></span></div></form>'
            . '<p class="small text-muted" style="margin-top:10px;">Customers are added here automatically when they click "Stop cart reminders" in an email.</p></div></div></div></div>';
    }

    /* ============================================================== tools */

    private function pageTools()
    {
        $form = function ($tool, $label, $btn, $help, $extra = '') {
            return '<div class="panel panel-default"><div class="panel-body"><form method="post" action="' . self::e($this->link . '&action=tools') . '">'
                . self::csrf() . '<input type="hidden" name="tool" value="' . $tool . '"><h4>' . $label . '</h4><p class="text-muted">' . $help . '</p>'
                . $extra . '<button type="submit" class="btn ' . $btn . ' btn-sm">' . $label . '</button></form></div></div>';
        };
        $opts = '';
        foreach (Installer::templateNames() as $t) {
            $opts .= '<option value="' . self::e($t) . '"' . (strpos($t, Installer::TEMPLATE_PREFIX) === 0 ? '' : '') . '>' . self::e($t) . '</option>';
        }
        echo '<div class="row"><div class="col-md-6">';
        echo $form('run', 'Run recovery now', 'btn-primary', 'Marks idle carts as abandoned and sends any reminders that are due, without waiting for the next cron run.');
        echo $form('test_email', 'Send test email', 'btn-default', 'Sends a template with sample data through the guest mail path, so you can check wording and delivery.',
            '<div class="form-group"><select name="template" class="form-control input-sm">' . $opts . '</select></div>'
            . '<div class="form-group"><input type="email" name="to" class="form-control input-sm" placeholder="you@example.com" required></div>');
        echo '</div><div class="col-md-6">';
        echo $form('templates', 'Re-create email templates', 'btn-default', 'Adds back any of the "' . self::e(Installer::TEMPLATE_PREFIX) . '1-5" templates that were deleted. Existing ones are not changed.');
        $last = (int) Settings::meta('last_run', 0);
        echo '<div class="panel panel-default"><div class="panel-body small text-muted">Last recovery run: <strong>' . ($last ? self::e(date('d M Y H:i:s', $last)) : 'never') . '</strong><br>'
            . 'Abandoned after: <strong>' . (int) Settings::get('abandon_minutes') . ' minutes</strong> &middot; '
            . '<a href="configaddonmods.php#' . Settings::MODULE . '">Change settings</a></div></div>';
        echo '</div></div>';
    }

    /* ============================================================ helpers */

    /** Sum a money column per currency: "₹4,999.00<br>$59.00 USD". */
    private function buckets($query, $column)
    {
        $rows = (clone $query)->selectRaw('currency_id, SUM(' . $column . ') AS total')->groupBy('currency_id')->get();
        $parts = [];
        foreach ($rows as $r) {
            if ((float) $r->total != 0) {
                $parts[] = self::money($r->total, Currency::byId($r->currency_id));
            }
        }
        return $parts ? implode('<br>', $parts) : self::money(0);
    }

    private function customer($r)
    {
        $name = trim($r->firstname . ' ' . $r->lastname);
        $html = $r->email !== '' ? self::e($r->email) : '<span class="text-muted">no email yet</span>';
        if ((int) $r->userid > 0) {
            $html = '<a href="clientssummary.php?userid=' . (int) $r->userid . '" target="_blank">' . $html . '</a>';
        }
        return $html . ($name !== '' ? '<br><small class="text-muted">' . self::e($name) . '</small>' : '');
    }

    private function pagination($total, $page, array $params)
    {
        $pages = (int) ceil($total / self::PER_PAGE);
        $first = $total ? ($page - 1) * self::PER_PAGE + 1 : 0;
        echo '<div class="clearfix"><div class="pull-left text-muted">Showing ' . $first . ' to ' . min($total, $page * self::PER_PAGE) . ' of ' . $total . '</div>';
        if ($pages > 1) {
            $params = array_filter($params, function ($v) {
                return $v !== '';
            });
            echo '<ul class="pagination pagination-sm pull-right thac-pagination">';
            for ($p = max(1, $page - 3); $p <= min($pages, $page + 3); $p++) {
                echo '<li' . ($p === $page ? ' class="active"' : '') . '><a href="' . self::e($this->link . '&' . http_build_query($params + ['page' => $p])) . '">' . $p . '</a></li>';
            }
            echo '</ul>';
        }
        echo '</div>';
    }

    private function renderHeader()
    {
        $links = '';
        foreach (Brand::links() as $l) {
            $links .= '<a href="' . self::e($l[1]) . '" target="_blank" rel="noopener"><i class="fas ' . $l[2] . '"></i> ' . self::e($l[0]) . '</a>';
        }
        echo '<div class="thac-header"><div class="thac-brand">' . Brand::logoHtml(40)
            . '<div class="thac-brand-text"><strong>' . self::e(Brand::PRODUCT) . '</strong><span>' . self::e(Brand::TAGLINE) . '</span></div>'
            . '<span class="thac-version">v' . self::e(Settings::VERSION) . '</span></div><nav class="thac-links">' . $links . '</nav></div>';
    }

    private function renderFooter()
    {
        $links = [];
        foreach (Brand::links() as $l) {
            $links[] = '<a href="' . self::e($l[1]) . '" target="_blank" rel="noopener">' . self::e($l[0]) . '</a>';
        }
        echo '<div class="thac-footer"><span>' . self::e(Brand::PRODUCT) . ' v' . self::e(Settings::VERSION) . ' &middot; &copy; ' . date('Y')
            . ' <a href="' . self::e(Brand::WEBSITE) . '" target="_blank" rel="noopener">' . self::e(Brand::COMPANY) . '</a>. All rights reserved.</span>'
            . '<span>' . implode(' &middot; ', $links) . '</span></div>';
    }

    private function renderTabs($active)
    {
        echo '<ul class="nav nav-tabs thac-tabs">';
        foreach (self::$tabs as $action => $tab) {
            $href = $action === 'dashboard' ? $this->link : $this->link . '&action=' . $action;
            echo '<li' . ($action === $active ? ' class="active"' : '') . '><a href="' . self::e($href) . '"><i class="fas ' . $tab[1] . '"></i> ' . $tab[0] . '</a></li>';
        }
        echo '</ul>';
    }

    private function tile($label, $value, $raw = false, $sub = '')
    {
        return '<div class="col-sm-4 col-md-2 col-xs-6"><div class="thac-tile"><span>' . self::e($label) . '</span><strong>' . ($raw ? $value : self::e($value)) . '</strong>'
            . ($sub !== '' ? '<em>' . self::e($sub) . '</em>' : '') . '</div></div>';
    }

    private function select($name, array $options, $selected)
    {
        $html = '<select name="' . self::e($name) . '" class="form-control input-sm">';
        foreach ($options as $value => $text) {
            $html .= '<option value="' . self::e($value) . '"' . ((string) $value === (string) $selected ? ' selected' : '') . '>' . self::e($text) . '</option>';
        }
        return $html . '</select>';
    }

    private function flash($type, $html)
    {
        $this->messages[] = [$type, $html];
    }

    private static function statusBadge($status)
    {
        $cls = isset(self::$statusClass[$status]) ? self::$statusClass[$status] : 'default';
        return '<span class="label label-' . $cls . '">' . self::e(ucfirst($status)) . '</span>';
    }

    private static function date($value)
    {
        if (empty($value) || strpos((string) $value, '0000-00-00') === 0) {
            return '-';
        }
        return date('d M Y H:i', strtotime((string) $value));
    }

    public static function e($value)
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    public static function money($value, $cur = null)
    {
        return Currency::format($value, $cur);
    }

    private static function csrf()
    {
        return '<input type="hidden" name="token" value="' . self::e(generate_token('plain')) . '">';
    }
}
