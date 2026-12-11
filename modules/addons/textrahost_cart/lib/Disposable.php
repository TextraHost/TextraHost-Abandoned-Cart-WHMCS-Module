<?php
/**
 * TextraHost Abandoned Cart - throwaway email domain filter.
 */

namespace TextraHost\AbandonedCart;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

class Disposable
{
    /** Common disposable / temporary mailbox providers. Admins can add more in the settings. */
    const DOMAINS = [
        '10minutemail.com', '10minutemail.net', '20minutemail.com', 'discard.email', 'dispostable.com', 'emailondeck.com',
        'fakeinbox.com', 'getairmail.com', 'getnada.com', 'guerrillamail.com', 'guerrillamail.net', 'guerrillamail.org',
        'guerrillamailblock.com', 'mailcatch.com', 'maildrop.cc', 'mailinator.com', 'mailinator.net', 'mailnesia.com',
        'mintemail.com', 'moakt.com', 'mohmal.com', 'mytemp.email', 'nada.email', 'sharklasers.com', 'spam4.me',
        'spamgourmet.com', 'temp-mail.io', 'temp-mail.org', 'tempail.com', 'tempinbox.com', 'tempmail.com', 'tempmail.net',
        'tempmailo.com', 'tempr.email', 'throwawaymail.com', 'trashmail.com', 'trashmail.de', 'yopmail.com', 'yopmail.fr',
        'yopmail.net', 'emailfake.com', 'burnermail.io', 'inboxkitten.com', 'mail.tm', 'minuteinbox.com',
    ];

    public static function isDisposable($email)
    {
        $at = strrpos((string) $email, '@');
        if ($at === false) {
            return false;
        }
        $domain = strtolower(substr($email, $at + 1));
        $extra = preg_split('/[\s,]+/', strtolower((string) Settings::get('disposable_domains')), -1, PREG_SPLIT_NO_EMPTY);
        foreach (array_merge(self::DOMAINS, $extra) as $blocked) {
            $blocked = ltrim($blocked, '@.');
            if ($domain === $blocked || substr($domain, -strlen('.' . $blocked)) === '.' . $blocked) {
                return true;
            }
        }
        return false;
    }
}
