/*
 * TextraHost Abandoned Cart - guest cart saving (WHMCS cart pages).
 * (c) TextraHost - https://textrahost.com
 *
 * - "Ask email on order": after Order Now, asks a guest for their email once
 *   (Optional mode has Skip; Required mode must be answered or logged in).
 * - Never repeats: a given email is remembered on this browser for 30 days
 *   and silently linked to new carts; Skip is remembered for the set days.
 * - Saves the cart when a guest types their email on the checkout form.
 * - "Save your cart?" pop-up on desktop exit intent + "Email me this cart" button.
 * Configuration comes from window.THAC (printed by the module's footer hook).
 */
(function () {
    'use strict';
    var cfg = window.THAC;
    if (!cfg || !cfg.endpoint || !window.fetch || !window.FormData) {
        return;
    }
    var L = cfg.lang || {};
    var DAY = 86400000;
    var REMEMBER_DAYS = 30;
    var GATE_PAGES = ['confproduct', 'confdomains', 'view', 'add'];
    var saved = !!cfg.hasEmail;
    var lastSent = '';
    var fab = null;

    /* ---------- storage helpers (fail safely in private mode) ---------- */
    function lsGet(key) {
        try { return JSON.parse(window.localStorage.getItem(key)); } catch (e) { return null; }
    }
    function lsSet(key, value) {
        try { window.localStorage.setItem(key, JSON.stringify(value)); } catch (e) { /* ignore */ }
    }
    function lsDel(key) {
        try { window.localStorage.removeItem(key); } catch (e) { /* ignore */ }
    }
    function ssGet(key) {
        try { return window.sessionStorage.getItem(key) === '1'; } catch (e) { return false; }
    }
    function ssSet(key) {
        try { window.sessionStorage.setItem(key, '1'); } catch (e) { /* ignore */ }
    }

    function validEmail(v) {
        return /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(v);
    }
    function remember(email, first, consent) {
        lsSet('thac_contact', { email: email, first: first || '', consent: !!consent, exp: Date.now() + REMEMBER_DAYS * DAY });
    }
    function skippedRecently() {
        var until = lsGet('thac_gate_skip');
        return !!cfg.gateSkipped || (typeof until === 'number' && until > Date.now());
    }

    function post(url, data) {
        var body = new FormData();
        body.append('token', cfg.token || '');
        Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
        return fetch(url, { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (r) {
                return r.json().then(function (j) { j.status = r.status; return j; })
                    .catch(function () { return { ok: false, message: L.error, status: r.status }; });
            })
            .catch(function () { return { ok: false, message: L.error, status: 0 }; });
    }
    function capture(data) {
        return post(cfg.endpoint, data);
    }

    function onSaved(email, first, consent) {
        saved = true;
        lastSent = email;
        remember(email, first, consent);
        if (fab) { fab.style.display = 'none'; }
    }

    /* ---------- 1. remembered email: link this cart silently ---------- */
    var remembered = lsGet('thac_contact');
    if (!saved && remembered && remembered.email && remembered.exp > Date.now() && (!cfg.gdpr || remembered.consent)) {
        saved = true; // optimistic: no pop-ups while we link the cart
        capture({ email: remembered.email, firstname: remembered.first || '', consent: remembered.consent ? '1' : '', source: 'remembered', website: '' })
            .then(function (res) {
                if (res && res.ok) {
                    onSaved(remembered.email, remembered.first, remembered.consent);
                } else {
                    saved = false;
                    lsDel('thac_contact');
                    start();
                }
            });
    } else if (remembered && remembered.exp <= Date.now()) {
        lsDel('thac_contact');
    }

    /* ---------- 2. checkout email field ---------- */
    if (cfg.captureCheckout) {
        document.addEventListener('focusout', function (e) {
            var el = e.target;
            if (!el || el.tagName !== 'INPUT') { return; }
            var name = (el.name || '') + ' ' + (el.id || '');
            if (!/(^|\s)(email|inputEmail|loginemail)(\s|$)/i.test(name) && el.type !== 'email') { return; }
            if (el.closest && el.closest('.thac-overlay')) { return; }
            var value = (el.value || '').trim();
            if (!validEmail(value) || value === lastSent) { return; }
            lastSent = value;
            var first = document.querySelector('input[name="firstname"], #inputFirstName');
            capture({ email: value, firstname: first ? first.value : '', source: 'checkout', website: '' })
                .then(function (res) { if (res && res.ok) { onSaved(value, first ? first.value : '', false); } });
        }, true);
    }

    /* ---------- pop-up builder ---------- */
    function el(tag, attrs, text) {
        var node = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (k) { node.setAttribute(k, attrs[k]); });
        if (text) { node.textContent = text; }
        return node;
    }

    /**
     * kind: 'gate' (ask email on order) or 'save' (save-your-cart pop-up).
     */
    function buildModal(kind) {
        var isGate = kind === 'gate';
        var required = isGate && cfg.gate === 'required';
        var failures = 0;
        var overlay = el('div', { 'class': 'thac-overlay' + (isGate ? ' thac-gate' : ''), role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'thac-title-' + kind });
        var box = el('div', { 'class': 'thac-modal' });
        var form = el('form', { 'class': 'thac-form', novalidate: 'novalidate' });
        var close = el('button', { type: 'button', 'class': 'thac-close', 'aria-label': L.noThanks || 'Close' }, '×');

        if (isGate) {
            var head = el('div', { 'class': 'thac-gate-head' });
            head.appendChild(el('span', { 'class': 'thac-gate-icon', 'aria-hidden': 'true' }, '🛒'));
            head.appendChild(el('h3', { id: 'thac-title-' + kind }, cfg.gateTitle));
            form.appendChild(head);
            if (cfg.gateText) { form.appendChild(el('p', { 'class': 'thac-text' }, cfg.gateText)); }
        } else {
            form.appendChild(el('h3', { id: 'thac-title-' + kind }, cfg.title));
            if (cfg.text) { form.appendChild(el('p', { 'class': 'thac-text' }, cfg.text)); }
        }

        var first = isGate ? null : el('input', { type: 'text', name: 'firstname', autocomplete: 'given-name', placeholder: L.firstName || 'First name' });
        var email = el('input', { type: 'email', name: 'email', autocomplete: 'email', required: 'required', placeholder: L.email || 'Email address' });
        var trap = el('input', { type: 'text', name: 'website', tabindex: '-1', autocomplete: 'off', 'class': 'thac-hp', 'aria-hidden': 'true' });
        var submit = el('button', { type: 'submit', 'class': 'thac-btn' }, isGate ? (L['continue'] || 'Continue') : (cfg.button || 'Save'));
        if (first) { form.appendChild(first); }
        if (isGate) {
            var row = el('div', { 'class': 'thac-row' });
            row.appendChild(email);
            row.appendChild(submit);
            form.appendChild(row);
        } else {
            form.appendChild(email);
        }
        form.appendChild(trap);

        var consent = null;
        if (cfg.gdpr) {
            var label = el('label', { 'class': 'thac-consent' });
            consent = el('input', { type: 'checkbox', name: 'consent', value: '1' });
            label.appendChild(consent);
            label.appendChild(document.createTextNode(' ' + cfg.gdpr));
            form.appendChild(label);
        }
        var msg = el('div', { 'class': 'thac-msg', role: 'status', 'aria-live': 'polite' });
        form.appendChild(msg);
        if (!isGate) { form.appendChild(submit); }

        var skip = null;
        if (!required) {
            skip = el('button', { type: 'button', 'class': 'thac-skip' }, isGate ? (L.skip || 'Skip') : (L.noThanks || 'No thanks'));
            form.appendChild(skip);
        }
        if (isGate && cfg.loginUrl) {
            var login = el('p', { 'class': 'thac-login' }, (L.existing || 'Existing customer?') + ' ');
            login.appendChild(el('a', { href: cfg.loginUrl }, L.login || 'Log in'));
            form.appendChild(login);
        }
        if (!required) { box.appendChild(close); }
        box.appendChild(form);
        overlay.appendChild(box);
        document.body.appendChild(overlay);

        function hide() {
            overlay.classList.remove('thac-open');
            document.documentElement.classList.remove('thac-locked');
        }
        function dismiss() {
            if (required) { return; }
            if (isGate) {
                // Remember the choice so we do not ask again for a while.
                lsSet('thac_gate_skip', Date.now() + Math.max(0, cfg.gateSkipDays || 0) * DAY);
                post(cfg.skipEndpoint, {});
            }
            ssSet('thac_popup_shown'); // no exit pop-up after a "no" in this visit
            hide();
        }
        close.addEventListener('click', dismiss);
        if (skip) { skip.addEventListener('click', dismiss); }
        overlay.addEventListener('click', function (e) { if (e.target === overlay) { dismiss(); } });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && overlay.classList.contains('thac-open')) { dismiss(); }
        });

        form.addEventListener('submit', function (e) {
            e.preventDefault();
            msg.className = 'thac-msg';
            var value = email.value.trim();
            if (!validEmail(value)) { msg.textContent = L.invalid || ''; msg.className = 'thac-msg thac-err'; email.focus(); return; }
            if (consent && !consent.checked) { msg.textContent = L.consent || ''; msg.className = 'thac-msg thac-err'; return; }
            submit.disabled = true;
            var firstName = first ? first.value : '';
            capture({ email: value, firstname: firstName, consent: consent && consent.checked ? '1' : '', website: trap.value, source: kind === 'gate' ? 'gate' : 'popup' })
                .then(function (res) {
                    submit.disabled = false;
                    msg.textContent = (res && res.message) || L.error || '';
                    msg.className = 'thac-msg ' + (res && res.ok ? 'thac-ok' : 'thac-err');
                    if (res && res.ok) {
                        onSaved(value, firstName, consent && consent.checked);
                        [first, email, submit, skip, consent ? consent.parentNode : null].forEach(function (n) { if (n) { n.style.display = 'none'; } });
                        setTimeout(hide, isGate ? 1200 : 2500);
                    } else if (required && (!res || res.status === 0 || res.status >= 500 || res.status === 403)) {
                        // Never trap a customer behind a server problem.
                        if (++failures >= 2) { required = false; box.insertBefore(close, form); close.addEventListener('click', hide); }
                    }
                });
        });

        return {
            show: function () {
                overlay.classList.add('thac-open');
                if (required) { document.documentElement.classList.add('thac-locked'); }
                setTimeout(function () { email.focus(); }, 50);
            }
        };
    }

    /* ---------- 3. ask email on order + save-cart pop-up ---------- */
    var gateModal = null;
    var saveModal = null;

    function start() {
        if (saved) { return; }
        var gateApplies = cfg.gate && cfg.gate !== 'off' && GATE_PAGES.indexOf(cfg.page) !== -1;
        if (gateApplies && (cfg.gate === 'required' || !skippedRecently())) {
            gateModal = gateModal || buildModal('gate');
            ssSet('thac_popup_shown'); // one pop-up per visit is enough
            gateModal.show();
        }
        if (cfg.modal && !fab) {
            fab = el('button', { type: 'button', 'class': 'thac-fab' }, cfg.button || 'Email me this cart');
            fab.addEventListener('click', function () {
                saveModal = saveModal || buildModal('save');
                saveModal.show();
            });
            document.body.appendChild(fab);
        }
    }

    if (cfg.modal) {
        // Desktop exit intent: pointer leaves through the top of the window.
        document.addEventListener('mouseout', function (e) {
            if (saved || ssGet('thac_popup_shown') || skippedRecently() || e.relatedTarget || e.clientY > 0) { return; }
            ssSet('thac_popup_shown');
            saveModal = saveModal || buildModal('save');
            saveModal.show();
        });
    }

    start();
})();
