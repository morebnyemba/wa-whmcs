/*
 * Customer information panel (T-19, FR-12). Loaded with `defer`; the CSP forbids inline scripts.
 * Fetches GET /conversations/{id}/customer as JSON into <details id="customer-panel" data-url>, and again
 * with ?refresh=1 from the Refresh button. All text is set with textContent; nothing is parsed as HTML.
 * Without JavaScript the panel keeps its link to the server-rendered page.
 */
(function () {
    'use strict';

    var root = document.getElementById('customer-panel');
    if (!root || !root.getAttribute('data-url')) {
        return;
    }
    var url = root.getAttribute('data-url');
    var content = root.querySelector('[data-panel-content]');
    var refreshButton = root.querySelector('[data-panel-refresh]');
    var loading = false;

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined && text !== null) {
            node.textContent = String(text);
        }
        return node;
    }

    /** True for a path on this site (relative, or absolute with this origin); never another host. */
    function sameOrigin(u) {
        if (typeof u !== 'string' || u === '') {
            return false;
        }
        if (u.charAt(0) === '/' && u.charAt(1) !== '/') {
            return true;
        }
        return u.indexOf(window.location.origin + '/') === 0;
    }

    function muted(text) {
        return el('span', 'muted', ' ' + text);
    }

    function list(title, rows, empty, render) {
        var frag = document.createDocumentFragment();
        frag.appendChild(el('h4', null, title));
        if (!rows || rows.length === 0) {
            frag.appendChild(el('p', 'muted', empty));
            return frag;
        }
        var ul = el('ul', 'cp-list');
        rows.forEach(function (row) {
            var li = el('li');
            render(li, row);
            ul.appendChild(li);
        });
        frag.appendChild(ul);
        return frag;
    }

    function fact(dl, label, value) {
        dl.appendChild(el('dt', null, label));
        dl.appendChild(el('dd', null, value === null || value === undefined || value === '' ? '-' : value));
    }

    function client(c) {
        var art = el('article', 'cp-client');
        var h = el('h3', null, c.name || ('Client #' + c.whmcs_client_id));
        if (c.company) {
            h.appendChild(muted('(' + c.company + ')'));
        }
        art.appendChild(h);

        var dl = el('dl', 'cp-facts');
        fact(dl, 'Installation', c.installation.name);
        fact(dl, 'Client ID', c.whmcs_client_id);
        fact(dl, 'Email', c.email);
        fact(dl, 'Phone', c.phone);
        dl.appendChild(el('dt', null, 'Status'));
        var statusDd = el('dd');
        var tone = /^active$/i.test(c.status || '') ? 'success' : (/^(closed|fraud|inactive)$/i.test(c.status || '') ? 'danger' : 'neutral');
        statusDd.appendChild(el('span', 'pill pill-' + tone, c.status || '-'));
        dl.appendChild(statusDd);
        art.appendChild(dl);

        var actions = el('div', 'cp-actions');
        if (sameOrigin(c.sync_url)) {
            var sync = el('button', 'secondary btn-sm', 'Sync now');
            sync.type = 'button';
            sync.title = 'Read the latest details from WHMCS';
            sync.addEventListener('click', function () { syncClient(c.sync_url, sync); });
            actions.appendChild(sync);
        }
        if (sameOrigin(c.contact_url)) {
            var full = el('a', 'btn btn-ghost btn-sm', 'Full profile');
            full.href = c.contact_url;
            actions.appendChild(full);
        }
        if (c.profile_url && /^https?:\/\//i.test(c.profile_url)) {
            var a = el('a', 'btn btn-ghost btn-sm cp-profile', 'Open in WHMCS');
            a.href = c.profile_url;
            a.target = '_blank';
            a.rel = 'noopener noreferrer';
            actions.appendChild(a);
        }
        art.appendChild(actions);
        if (c.synced_at) {
            art.appendChild(el('p', 'muted small', 'Details synced ' + new Date(c.synced_at).toLocaleString() + '.'));
        }

        var w = c.whmcs;
        if (w && !w.available) {
            var down = el('p', 'notice cp-down', w.notice);
            down.setAttribute('role', 'status');
            art.appendChild(down);
        } else if (w) {
            art.appendChild(list('Services', w.services, 'No services.', function (li, s) {
                li.textContent = s.product;
                if (s.domain) { li.appendChild(muted(s.domain)); }
                if (s.status) { li.appendChild(document.createTextNode(' ')); li.appendChild(el('span', 'tag', s.status)); }
                if (s.next_due_date) { li.appendChild(muted('due ' + s.next_due_date)); }
            }));
            art.appendChild(list('Domains', w.domains, 'No domains.', function (li, d) {
                li.textContent = d.domain;
                if (d.status) { li.appendChild(document.createTextNode(' ')); li.appendChild(el('span', 'tag', d.status)); }
                if (d.expiry_date) { li.appendChild(muted('expires ' + d.expiry_date)); }
            }));
            art.appendChild(list('Unpaid invoices', w.invoices, 'No unpaid invoices.', function (li, inv) {
                li.textContent = '#' + inv.number + (inv.total ? ' ' + inv.total.formatted : '');
                if (inv.due_date) { li.appendChild(muted('due ' + inv.due_date)); }
            }));
            if (w.unpaid_totals && w.unpaid_totals.length) {
                var total = el('p');
                total.appendChild(el('strong', null, 'Total unpaid: '));
                total.appendChild(document.createTextNode(w.unpaid_totals.map(function (t) { return t.formatted; }).join(', ')));
                art.appendChild(total);
            }
            art.appendChild(el('p', 'muted small', 'From WHMCS at ' + w.fetched_at + (w.cached ? ' (cached)' : '') + '.'));
        }
        return art;
    }

    var syncNote = null;

    function syncClient(syncUrl, button) {
        button.disabled = true;
        button.textContent = 'Syncing\u2026';
        var meta = document.querySelector('meta[name="csrf-token"]');
        fetch(syncUrl, {
            method: 'POST',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': meta ? meta.getAttribute('content') : '' },
            credentials: 'same-origin'
        }).then(function (res) {
            return res.json().catch(function () { return { ok: false, message: 'Sync failed (HTTP ' + res.status + ').' }; });
        }).then(function (data) {
            syncNote = { ok: !!data.ok, text: data.message || (data.ok ? 'Synced.' : 'Sync failed.') };
        }).catch(function () {
            syncNote = { ok: false, text: 'Sync failed: the dashboard could not be reached.' };
        }).then(function () {
            loading = false;
            load(false);
        });
    }

    function render(data) {
        content.textContent = '';
        if (syncNote) {
            var sn = el('p', 'cp-sync-status' + (syncNote.ok ? '' : ' is-bad'), syncNote.text);
            sn.setAttribute('role', 'status');
            content.appendChild(sn);
            syncNote = null;
        }
        if (data.notice) {
            var n = el('p', 'callout', data.notice);
            n.setAttribute('role', 'status');
            content.appendChild(n);
        }
        (data.clients || []).forEach(function (c) {
            content.appendChild(client(c));
        });
    }

    function load(refresh) {
        if (loading) {
            return;
        }
        loading = true;
        if (refreshButton) { refreshButton.disabled = true; }
        root.setAttribute('aria-busy', 'true');
        fetch(url + (refresh ? (url.indexOf('?') === -1 ? '?' : '&') + 'refresh=1' : ''), {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin'
        }).then(function (res) {
            if (!res.ok) {
                throw new Error('HTTP ' + res.status);
            }
            return res.json();
        }).then(render).catch(function () {
            content.textContent = '';
            content.appendChild(el('p', 'notice cp-down', 'Could not load the customer panel. Try Refresh.'));
        }).then(function () {
            loading = false;
            if (refreshButton) { refreshButton.disabled = false; }
            root.removeAttribute('aria-busy');
        });
    }

    if (refreshButton) {
        refreshButton.hidden = false;
        refreshButton.addEventListener('click', function (e) {
            e.preventDefault();
            load(true);
        });
    }

    if (root.open) {
        load(false);
    } else {
        root.addEventListener('toggle', function once() {
            if (root.open) {
                root.removeEventListener('toggle', once);
                load(false);
            }
        });
    }
})();
