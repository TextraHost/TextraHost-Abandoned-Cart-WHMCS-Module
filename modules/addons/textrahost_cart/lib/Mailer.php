<?php
/**
 * TextraHost Abandoned Cart - sends recovery emails.
 *
 * Clients: WHMCS's own SendEmail API with the chosen email template, so the
 * message uses your WHMCS mail settings and appears in the client's email log.
 *
 * Guests have no client record, so the same template is rendered here
 * ({$var} and {if $var}..{else}..{/if}), wrapped in the WHMCS global email
 * header/footer, and sent with the PHPMailer library bundled in WHMCS using
 * the WHMCS SMTP settings (falling back to PHP mail()).
 */

namespace TextraHost\AbandonedCart;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

class Mailer
{
    /**
     * @return string|true error message or true
     */
    public static function send($record, $templateName, array $vars)
    {
        $template = Capsule::table('tblemailtemplates')->where('name', $templateName)->where('language', '')->first();
        if (!$template) {
            return 'Email template "' . $templateName . '" was not found.';
        }
        if (!empty($template->disabled)) {
            return 'Email template "' . $templateName . '" is disabled.';
        }

        $template = self::applySender($template);

        if ((int) $record->userid > 0 && function_exists('localAPI')) {
            $result = localAPI('SendEmail', [
                'messagename' => $templateName,
                'id' => (int) $record->userid,
                'customvars' => base64_encode(serialize($vars)),
            ]);
            if (isset($result['result']) && $result['result'] === 'success') {
                return true;
            }
            return 'WHMCS SendEmail failed: ' . (isset($result['message']) ? $result['message'] : 'unknown error');
        }

        $vars += self::baseVars($record);
        $subject = self::render(self::decode($template->subject), $vars);
        $body = self::render(self::decode($template->message), $vars);
        return self::deliver((string) $record->email, trim($record->firstname . ' ' . $record->lastname), $subject, self::wrap($body, $vars), $template);
    }

    /**
     * Sender for cart reminders, from the "Reminder Sender" setting:
     *   general - General tab: Company Name + Email Address (default)
     *   mail    - Mail tab: System Emails From Name / Email
     *   custom  - the module's own name/email fields
     * Each falls back to the General tab when its values are empty.
     *
     * @return array [name, email]
     */
    public static function sender()
    {
        $generalName = trim(self::plain(Settings::whmcs('CompanyName')));
        $generalEmail = trim((string) Settings::whmcs('Email'));
        switch (Settings::get('sender_source')) {
            case 'mail':
                $name = trim(self::plain(Settings::whmcs('SystemEmailsFromName')));
                $email = trim((string) Settings::whmcs('SystemEmailsFromEmail'));
                break;
            case 'custom':
                $name = trim(self::plain(Settings::get('sender_name')));
                $email = trim((string) Settings::get('sender_email'));
                break;
            default:
                $name = $generalName;
                $email = $generalEmail;
        }
        return [
            $name !== '' ? $name : $generalName,
            filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : $generalEmail,
        ];
    }

    /**
     * Make WHMCS use the chosen sender for the module's own templates: WHMCS
     * sends client emails with a template's "From Name / From Email" when
     * they are set. In "mail" mode they are cleared so WHMCS uses its Mail tab.
     * Templates not created by this module are never changed.
     */
    public static function applySender($template)
    {
        if (strpos((string) $template->name, Installer::TEMPLATE_PREFIX) !== 0) {
            return $template;
        }
        list($name, $email) = Settings::get('sender_source') === 'mail' ? ['', ''] : self::sender();
        if ((string) $template->fromname !== $name || (string) $template->fromemail !== $email) {
            Capsule::table('tblemailtemplates')->where('id', $template->id)->update(['fromname' => $name, 'fromemail' => $email]);
            $template->fromname = $name;
            $template->fromemail = $email;
        }
        return $template;
    }

    private static function plain($value)
    {
        return html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * WHMCS stores email templates and the global header/footer HTML-escaped
     * ("&lt;p&gt;") and decodes them right before sending. Do the same, so the
     * guest email is real HTML instead of visible source code.
     */
    public static function decode($text)
    {
        $text = (string) $text;
        if (preg_match('/&lt;\s*\/?\s*[a-z!]/i', $text)) {
            return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return $text;
    }

    /** Variables WHMCS adds to client emails, recreated for guests. */
    public static function baseVars($record)
    {
        $first = trim((string) $record->firstname);
        $name = trim($record->firstname . ' ' . $record->lastname);
        return [
            'client_name' => $name !== '' ? $name : 'there',
            'client_first_name' => $first !== '' ? $first : 'there',
            'client_email' => (string) $record->email,
            'company_name' => (string) Settings::whmcs('CompanyName'),
            'company_domain' => (string) Settings::whmcs('Domain'),
            'company_logo_url' => (string) Settings::whmcs('LogoURL'),
            'whmcs_url' => Settings::systemUrl(),
            'whmcs_link' => '<a href="' . htmlspecialchars(Settings::systemUrl(), ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars(Settings::systemUrl(), ENT_QUOTES, 'UTF-8') . '</a>',
            'signature' => nl2br(htmlspecialchars(self::decode(Settings::whmcs('Signature')), ENT_QUOTES, 'UTF-8')),
        ];
    }

    /**
     * Minimal template renderer: {$var} and {if $var}...{else}...{/if}
     * (nesting allowed). Unknown variables render as empty text.
     */
    public static function render($text, array $vars)
    {
        $pattern = '/\{if\s+\$(\w+)\s*\}((?:(?!\{if\s).)*?)\{\/if\}/s';
        $guard = 0;
        while (preg_match($pattern, $text) && $guard++ < 50) {
            $text = preg_replace_callback($pattern, function ($m) use ($vars) {
                $parts = preg_split('/\{else\}/', $m[2], 2);
                $truthy = !empty($vars[$m[1]]);
                return $truthy ? $parts[0] : (isset($parts[1]) ? $parts[1] : '');
            }, $text);
        }
        return preg_replace_callback('/\{\$(\w+)\}/', function ($m) use ($vars) {
            return isset($vars[$m[1]]) && is_scalar($vars[$m[1]]) ? (string) $vars[$m[1]] : '';
        }, $text);
    }

    /**
     * Apply the WHMCS global email CSS, header and footer, like WHMCS does.
     *
     * - A template that is already a complete HTML document is sent as is.
     * - A global header that starts the HTML document itself (many custom
     *   email designs do) is used as the document start, not nested.
     */
    public static function wrap($body, array $vars = [])
    {
        if (preg_match('/<!DOCTYPE|<html[\s>]/i', $body)) {
            return $body;
        }
        $css = self::decode(Settings::whmcs('EmailCSS'));
        $header = self::render(self::decode(Settings::whmcs('EmailGlobalHeader')), $vars);
        $footer = self::render(self::decode(Settings::whmcs('EmailGlobalFooter')), $vars);
        if (preg_match('/<!DOCTYPE|<html[\s>]/i', $header)) {
            $html = $header . $body . $footer;
            if (trim($css) !== '' && stripos($html, '</head>') !== false) {
                $html = preg_replace('/<\/head>/i', '<style type="text/css">' . $css . '</style></head>', $html, 1);
            }
            return $html;
        }
        return '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">'
            . (trim($css) !== '' ? '<style type="text/css">' . $css . '</style>' : '') . '</head><body>'
            . $header . $body . $footer . '</body></html>';
    }

    /**
     * @return string|true
     */
    public static function deliver($to, $toName, $subject, $html, $template = null)
    {
        list($fromName, $fromEmail) = self::sender();
        // A template's own From Name / From Email (set in WHMCS) wins.
        if ($template && !empty($template->fromemail)) {
            $fromEmail = (string) $template->fromemail;
        }
        if ($template && !empty($template->fromname)) {
            $fromName = (string) $template->fromname;
        }
        if (!filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
            return 'No valid sender address is configured in WHMCS (General Settings > Mail).';
        }
        $text = trim(html_entity_decode(strip_tags(preg_replace('/<(br|\/p|\/li|\/div)[^>]*>/i', "\n", $html)), ENT_QUOTES, 'UTF-8'));

        if (class_exists('\PHPMailer\PHPMailer\PHPMailer')) {
            try {
                $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
                $mail->CharSet = 'UTF-8';
                $smtp = self::smtpConfig();
                if ($smtp) {
                    $mail->isSMTP();
                    $mail->Host = $smtp['host'];
                    $mail->Port = $smtp['port'];
                    if ($smtp['username'] !== '') {
                        $mail->SMTPAuth = true;
                        $mail->Username = $smtp['username'];
                        $mail->Password = $smtp['password'];
                    }
                    if ($smtp['secure'] !== '') {
                        $mail->SMTPSecure = $smtp['secure'];
                    }
                } else {
                    $mail->isMail();
                }
                $mail->setFrom($fromEmail, $fromName);
                $mail->addAddress($to, $toName);
                $mail->Subject = $subject;
                $mail->isHTML(true);
                $mail->Body = $html;
                $mail->AltBody = $text;
                $mail->send();
                return true;
            } catch (\Exception $e) {
                return 'Mail error: ' . $e->getMessage();
            }
        }

        $headers = 'MIME-Version: 1.0' . "\r\n" . 'Content-Type: text/html; charset=UTF-8' . "\r\n"
            . 'From: ' . mb_encode_mimeheader($fromName, 'UTF-8') . ' <' . $fromEmail . '>' . "\r\n";
        return @mail($to, mb_encode_mimeheader($subject, 'UTF-8'), $html, $headers) ? true : 'PHP mail() failed.';
    }

    /**
     * SMTP settings from WHMCS (8.x "MailConfig", or the 7.x SMTP* settings).
     *
     * @return array|null host, port, username, password, secure
     */
    public static function smtpConfig()
    {
        $raw = (string) Settings::whmcs('MailConfig');
        if ($raw !== '' && function_exists('decrypt')) {
            $config = json_decode((string) decrypt($raw), true);
            if (is_array($config) && isset($config['module']) && stripos((string) $config['module'], 'smtp') !== false) {
                $c = isset($config['configuration']) && is_array($config['configuration']) ? $config['configuration'] : [];
                if (!empty($c['host'])) {
                    return [
                        'host' => (string) $c['host'],
                        'port' => (int) (isset($c['port']) ? $c['port'] : 587),
                        'username' => (string) (isset($c['username']) ? $c['username'] : ''),
                        'password' => (string) (isset($c['password']) ? $c['password'] : ''),
                        'secure' => self::secure(isset($c['secure']) ? $c['secure'] : ''),
                    ];
                }
            }
            return null;
        }
        if (strtolower((string) Settings::whmcs('MailType')) === 'smtp' && Settings::whmcs('SMTPHost')) {
            $password = (string) Settings::whmcs('SMTPPassword');
            return [
                'host' => (string) Settings::whmcs('SMTPHost'),
                'port' => (int) (Settings::whmcs('SMTPPort') ?: 587),
                'username' => (string) Settings::whmcs('SMTPUsername'),
                'password' => function_exists('decrypt') ? (string) decrypt($password) : $password,
                'secure' => self::secure(Settings::whmcs('SMTPSSL')),
            ];
        }
        return null;
    }

    private static function secure($value)
    {
        $value = strtolower((string) $value);
        return in_array($value, ['ssl', 'tls'], true) ? $value : '';
    }
}
