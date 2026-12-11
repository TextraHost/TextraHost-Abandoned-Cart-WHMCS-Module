/*
 * TextraHost Abandoned Cart - guest cart saving (WHMCS cart pages).
 * (c) TextraHost - https://textrahost.com
 *
 * - Saves the cart when a guest types their email on the checkout form
 * - "Save your cart?" pop-up when the visitor is about to leave (desktop exit intent)
 * - Small "Email me this cart" button for mobile and anyone who wants it
 * Configuration comes from window.THAC (printed by the module's footer hook).
 */
(function () {
    'use strict';
    var cfg = window.THAC;
    if (!cfg || !cfg.endpoint || !window.fetch || !window.FormData) {
        return;
    }
    var L = cfg.lang || {};
    var saved = !!cfg.hasEmail;
    var lastSent = '';
    var storageKey = 'thac_popup_shown';

    function seen() {
        try { return window.sessionStorage.getItem(storageKey) === '1'; } catch (e) { return false; }
    }
    function markSeen() {
        try { window.sessionStorage.setItem(storageKey, '1'); } catch (e) { /* private mode */ }
    }
    function validEmail(v) {
        return /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(v);
    }

    function post(data) {
        var body = new FormData();
        body.append('token', cfg.token || '');
        Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
        return fetch(cfg.endpoint, { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (r) { return r.json().catch(function () { return { ok: false, message: L.error }; }); })
            .catch(function () { return { ok: false, message: L.error }; });
    }

    /* ---------- checkout email capture ---------- */
    if (cfg.captureCheckout) {
        document.addEventListener('focusout', function (e) {
            var el = e.target;
            if (!el || el.tagName !== 'INPUT') { return; }
            var name = (el.name || '') + ' ' + (el.id || '');
            if (!/(^|\s)(email|inputEmail|loginemail)(\s|$)/i.test(name) && el.type !== 'email') { return; }
            var value = (el.value || '').trim();
            if (!validEmail(value) || value === lastSent) { return; }
            lastSent = value;
            var first = document.querySelector('input[name="firstname"], #inputFirstName');
            post({ email: value, firstname: first ? first.value : '', source: 'checkout', website: '' })
                .then(function (res) { if (res && res.ok) { saved = true; hideFab(); } });
        }, true);
    }

    if (!cfg.modal) {
        return;
    }

    /* ---------- pop-up ---------- */
    var overlay = null;
    var fab = null;

    function el(tag, attrs, text) {
        var node = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (k) { node.setAttribute(k, attrs[k]); });
        if (text) { node.textContent = text; }
        return node;
    }

    function build() {
        overlay = el('div', { 'class': 'thac-overlay', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'thac-title' });
        var box = el('div', { 'class': 'thac-modal' });
        var close = el('button', { type: 'button', 'class': 'thac-close', 'aria-label': L.noThanks || 'Close' }, '×');
        var form = el('form', { 'class': 'thac-form', novalidate: 'novalidate' });
        form.appendChild(el('h3', { id: 'thac-title' }, cfg.title));
        if (cfg.text) { form.appendChild(el('p', { 'class': 'thac-text' }, cfg.text)); }

        var first = el('input', { type: 'text', name: 'firstname', autocomplete: 'given-name', placeholder: L.firstName || 'First name' });
        var email = el('input', { type: 'email', name: 'email', autocomplete: 'email', required: 'required', placeholder: L.email || 'Email address' });
        var trap = el('input', { type: 'text', name: 'website', tabindex: '-1', autocomplete: 'off', 'class': 'thac-hp', 'aria-hidden': 'true' });
        form.appendChild(first);
        form.appendChild(email);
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
        var submit = el('button', { type: 'submit', 'class': 'thac-btn' }, cfg.button || 'Save');
        var skip = el('button', { type: 'button', 'class': 'thac-skip' }, L.noThanks || 'No thanks');
        form.appendChild(msg);
        form.appendChild(submit);
        form.appendChild(skip);
        box.appendChild(close);
        box.appendChild(form);
        overlay.appendChild(box);
        document.body.appendChild(overlay);

        function hide() { overlay.classList.remove('thac-open'); }
        close.addEventListener('click', hide);
        skip.addEventListener('click', hide);
        overlay.addEventListener('click', function (e) { if (e.target === overlay) { hide(); } });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { hide(); } });

        form.addEventListener('submit', function (e) {
            e.preventDefault();
            msg.className = 'thac-msg';
            var value = email.value.trim();
            if (!validEmail(value)) { msg.textContent = L.invalid || ''; msg.className = 'thac-msg thac-err'; email.focus(); return; }
            if (consent && !consent.checked) { msg.textContent = L.consent || ''; msg.className = 'thac-msg thac-err'; return; }
            submit.disabled = true;
            post({ email: value, firstname: first.value, consent: consent && consent.checked ? '1' : '', website: trap.value, source: 'popup' })
                .then(function (res) {
                    submit.disabled = false;
                    msg.textContent = (res && res.message) || L.error || '';
                    msg.className = 'thac-msg ' + (res && res.ok ? 'thac-ok' : 'thac-err');
                    if (res && res.ok) {
                        saved = true;
                        lastSent = value;
                        hideFab();
                        [first, email, submit, consent ? consent.parentNode : null].forEach(function (n) { if (n) { n.style.display = 'none'; } });
                        skip.textContent = '✓';
                        setTimeout(hide, 2500);
                    }
                });
        });
        return email;
    }

    function show() {
        if (saved) { return; }
        var email = overlay ? overlay.querySelector('input[name="email"]') : build();
        markSeen();
        overlay.classList.add('thac-open');
        setTimeout(function () { email.focus(); }, 50);
    }

    function hideFab() {
        if (fab) { fab.style.display = 'none'; }
    }

    // Desktop exit intent: pointer leaves through the top of the window.
    document.addEventListener('mouseout', function (e) {
        if (!saved && !seen() && !e.relatedTarget && e.clientY <= 0) { show(); }
    });

    // Always-available button (mobile has no exit intent).
    if (!saved) {
        fab = el('button', { type: 'button', 'class': 'thac-fab' }, cfg.button || 'Email me this cart');
        fab.addEventListener('click', show);
        document.body.appendChild(fab);
    }
})();
