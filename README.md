# TextraHost Abandoned Cart — Cart Recovery for WHMCS

By **[TextraHost](https://textrahost.com)** · [Documentation](https://my.textrahost.in/index.php?rp=/knowledgebase) · [Support](https://my.textrahost.in/submitticket.php) · [Client Area](https://my.textrahost.in/)

Win back customers who leave without ordering. WHMCS 8.x (PHP 7.2 – 8.3).

## Features

- **Asks guests for their email after "Order Now"** (Off / Optional / Required), shown once and never repeated.
- **Captures carts from clients and guests.** Logged-in carts are saved automatically. Guests can save their
  cart with a **"Save your cart?" pop-up** (desktop exit intent) or the **"Email me this cart"** button, or simply
  by typing their email on the checkout form.
- **Two recovery flows** (clients and guests) of **up to 5 emails**. Each step has its own delay, email template
  and optional discount.
- **Unique, single-use promo codes** per customer (`COMEBACK-4F9A2C`), percentage or fixed, with expiry. They are
  created in WHMCS Promotions, so they can't be shared on coupon sites the way a fixed code can.
- **One-click restore link**: refills the cart (with the promo applied) on any device and goes straight to checkout.
- **Recovered = paid.** A cart only counts as recovered when its invoice is paid. Revenue and discount are recorded.
- **Tracking**: emails sent, opened (pixel), clicked (restore link) and failed, per cart and in total.
- **Dashboard**: recovered revenue (per currency), recovered orders, recovery rate, carts captured, open and click
  rates, discounts given, guests who became clients, and the live recovery pipeline.
- **Cart list and detail view**: search and filter, item list, reminder history with errors, "Send next reminder
  now", "Stop reminders", delete.
- **Protection**: throwaway-email blocking (built-in list plus your own), bot honeypot, per-session rate limit,
  CSRF tokens, optional GDPR consent tick-box, unsubscribe link and opt-out list, client group exclusions,
  minimum cart value, optional respect for the marketing opt-out.
- **Uses WHMCS email templates** (`TextraHost Cart Recovery 1-5`). Client emails go through WHMCS's own mailer and
  appear in the client's email log. Guest emails use your WHMCS SMTP settings.
- Automatic cleanup of old carts and unused, expired promo codes.

## Ask email on order (new in 1.1)

After a guest clicks **Order Now**, a pop-up asks for their email so the cart can be recovered even if they leave
right away. Choose the mode under the module settings, **Ask Email on Order**:

| Mode | Behaviour |
|---|---|
| **Off** | Never asks. |
| **Optional** (default) | Asks once, with a close button and a **"Skip, continue to my cart"** link. |
| **Required** | Guests must enter an email or **Log in** to continue. If the server fails to save twice, the pop-up unlocks, so a fault never blocks an order. |

It is designed **not to annoy repeat visitors**:

- **Logged-in clients** never see it.
- It only appears on the configure / cart pages, **never on checkout**, which already has an email field.
- **Once an email is given**, the browser remembers it for **30 days**. Later carts are linked silently, with no pop-up.
- **After Skip**, the visitor is not asked again for the number of days you set (default 7). The exit-intent pop-up
  also stays quiet for that visit.
- Only one pop-up per visit.

## Installation

1. Download this repository and upload the `modules` folder into your WHMCS root, so the module ends up in
   `<whmcs>/modules/addons/textrahost_cart/`.
2. Configuration → System Settings → **Addon Modules** → activate **TextraHost Abandoned Cart** and give your admin
   role access.
3. Make sure the **WHMCS cron runs every 5 minutes**. Reminders are sent from the cron.
4. Addons → TextraHost Abandoned Cart → **Recovery Flows**: review the default 3-step flow:
   1 hour (no discount), then 23 hours later (5% off, valid 3 days), then 48 hours later (10% off, valid 2 days).
5. Configuration → Email Templates → General Messages: adjust the wording of `TextraHost Cart Recovery 1-5`.
6. **Tools → Send test email** to check delivery. Reminders come from your **General** tab Company Name and Email
   Address by default. Change this with the **Reminder Sender** setting (General tab, Mail tab, or a custom name and email).

## Template variables

| Variable | Contents |
|---|---|
| `{$client_name}` | customer name (works for guests too) |
| `{$thac_cart_items}` | HTML list of the cart lines |
| `{$thac_cart_total}` | cart value in the customer's currency |
| `{$thac_restore_url}` | one-click restore link |
| `{$thac_promo_code}`, `{$thac_promo_text}`, `{$thac_promo_expiry}` | the step's unique code, e.g. "10% off", expiry date |
| `{$thac_unsubscribe_url}` | stop cart reminders |
| `{$thac_tracking_pixel}` | open-tracking image (keep it in the template) |
| `{$thac_step}` | step number |

Client emails are rendered by WHMCS (full Smarty). Guest emails support `{$var}` and
`{if $var}...{else}...{/if}`, which is all the default templates use.

## How it works

1. Every cart page view saves a copy of the WHMCS session cart (`mod_thac_carts`).
2. A cart left untouched for the configured time (default 1 hour) with an email address is marked **abandoned**.
3. The cron sends each step when it is due. Coming back to the cart pauses reminders. Placing an order, or any
   order by the same client, stops them.
4. At checkout the cart is marked **ordered**. When the invoice is paid it becomes **recovered** (if a reminder was
   sent) or **converted** (if they came back by themselves).

## Database

| Table | Purpose |
|---|---|
| `mod_thac_carts` | saved carts, contact, status, values |
| `mod_thac_messages` | every reminder: step, template, promo, status, opened/clicked |
| `mod_thac_optouts` | addresses that stopped cart reminders |
| `mod_thac_meta` | recovery flows and internal state |

## Notes

- The cart value is the exact cart total when the customer reached the cart summary. Otherwise it's an estimate
  from your price tables (configurable options excluded).
- The cart is restored exactly as WHMCS stored it in the session. Test on a staging copy after major WHMCS upgrades.
- Version 1 sends email. WhatsApp and SMS steps are planned.

## License

**Free to use, no modification. © 2026 TextraHost. All rights reserved.**

- ✅ **Free** to download, install and use on any number of WHMCS installations, including commercially.
- ✅ You can change the module's settings, edit its email templates in WHMCS, add language files and restyle the
  pop-up from your own theme.
- ❌ You may **not modify the module's files**, create derivative works, or remove the TextraHost branding.
- ❌ You may **not sell or redistribute** it. Link to this repository instead.

The source code is visible, but this is not an open-source licence. See [LICENSE](LICENSE) for the full terms.
To ask for permission to modify or redistribute, contact [textrahost.com](https://textrahost.com) · support@textrahost.com
