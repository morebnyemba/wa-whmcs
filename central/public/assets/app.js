/*
 * Dashboard behaviour (T-17, ADR-010). Loaded with `defer` from /assets: the CSP forbids inline scripts.
 *
 * - Visibility-aware polling of GET /dashboard/poll: every poll interval while the tab is visible, the
 *   slower hidden interval while it is hidden, paused after the idle limit without user activity; errors
 *   back off exponentially (capped at 5 minutes). A 401/419 stops polling (session ended).
 * - Inbox: updates rows in place, inserts new conversations on the first page, keeps the unread total.
 * - Conversation: appends new messages, updates delivery ticks and the customer service window countdown.
 * - Composer (T-18): forms marked data-reply are posted with fetch; 201 sent, 202 queued, 4xx shows the
 *   server's error (window_closed also closes the window box and opens the template picker).
 * - window.WAGW exposes the CSRF-aware fetch helper.
 *
 * All text is set with textContent; nothing from the server is parsed as HTML.
 */
(function () {
    'use strict';

    var body = document.body;
    // Only the inbox and conversation pages carry data-page (layouts/app no longer has a "dash" class).
    if (!body || !body.hasAttribute('data-page')) {
        return;
    }

    var csrfMeta = document.querySelector('meta[name="csrf-token"]');
    var csrf = csrfMeta ? csrfMeta.getAttribute('content') : '';

    function request(url, options) {
        options = options || {};
        var headers = options.headers || {};
        headers['Accept'] = 'application/json';
        headers['X-Requested-With'] = 'XMLHttpRequest';
        if (options.method && options.method !== 'GET') {
            headers['X-CSRF-TOKEN'] = csrf;
        }
        options.headers = headers;
        options.credentials = 'same-origin';
        return fetch(url, options);
    }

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

    function formatTime(iso) {
        if (!iso) {
            return '';
        }
        var d = new Date(iso);
        if (isNaN(d.getTime())) {
            return '';
        }
        function pad(n) { return n < 10 ? '0' + n : String(n); }
        return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + ' ' + pad(d.getHours()) + ':' + pad(d.getMinutes());
    }

    function clock(d) {
        function pad(n) { return n < 10 ? '0' + n : String(n); }
        return pad(d.getHours()) + ':' + pad(d.getMinutes());
    }

    /** 'today', 'yesterday' or '' for a date in the reader's own time zone. */
    function nearDay(d) {
        var day = new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime();
        var now = new Date();
        if (day === new Date(now.getFullYear(), now.getMonth(), now.getDate()).getTime()) { return 'today'; }
        return day === new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1).getTime() ? 'yesterday' : '';
    }

    var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    var DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

    /** Conversation list: 14:05 today, Yesterday, 17 Dec, 17 Dec 2025. Same format as conv-list-pane. */
    function formatListTime(iso) {
        var d = new Date(iso || '');
        if (isNaN(d.getTime())) { return ''; }
        var near = nearDay(d);
        if (near) { return near === 'today' ? clock(d) : 'Yesterday'; }
        return d.getDate() + ' ' + MONTHS[d.getMonth()] + (d.getFullYear() === new Date().getFullYear() ? '' : ' ' + d.getFullYear());
    }

    function intData(name, fallback) {
        var v = parseInt(body.getAttribute('data-' + name), 10);
        return isNaN(v) || v <= 0 ? fallback : v;
    }

    // ---- unread total -------------------------------------------------------------------------------

    function setUnreadTotal(total) {
        if (typeof total !== 'number') {
            return;
        }
        // #unread-total in the sidebar plus its copies (mobile tab bar), all marked data-unread-total.
        Array.prototype.forEach.call(document.querySelectorAll('[data-unread-total]'), function (badge) {
            badge.textContent = String(total);
            badge.setAttribute('data-count', String(total));
        });
        var base = document.title.replace(/^\(\d+\) /, '');
        document.title = total > 0 ? '(' + total + ') ' + base : base;
    }

    // ---- inbox ------------------------------------------------------------------------------------

    function matchesFilter(row) {
        var filter = body.getAttribute('data-filter') || 'all';
        var installation = body.getAttribute('data-installation') || '';
        if (installation !== '' && String(row.installation_id) !== installation) {
            return false;
        }
        if (filter === 'archived') {
            return row.archived;
        }
        if (row.archived) {
            return false;
        }
        if (filter === 'unread') {
            return row.unread_count > 0;
        }
        if (filter === 'read') {
            return row.unread_count === 0;
        }
        if (filter === 'unmatched') {
            return row.match_status === 'unmatched' || row.match_status === 'ambiguous';
        }
        return true;
    }

    function installationLabel(row) {
        if (row.installation) {
            return row.installation;
        }
        return row.match_status === 'unmatched' ? 'Unassigned' : 'Both installations';
    }

    /**
     * Appends text to node with WhatsApp's *bold* as <strong>, using text nodes only (no HTML parsing).
     * Mirrors Inbox::whatsappHtml() on the server.
     */
    function richText(node, text) {
        var re = /(^|[^\w*])\*(?=\S)([^*\n]*?\S)\*(?![\w*])/g;
        var s = String(text || '');
        var last = 0;
        var m;
        while ((m = re.exec(s)) !== null) {
            var start = m.index + m[1].length;
            node.appendChild(document.createTextNode(s.slice(last, start)));
            node.appendChild(el('strong', null, m[2]));
            last = start + m[2].length + 2;
        }
        node.appendChild(document.createTextNode(s.slice(last)));
        return node;
    }

    /** Up to two initials for the avatar; '#' for a name that is only a phone number. */
    function initials(name) {
        var words = String(name || '').replace(/[^\p{L}\s]/gu, ' ').trim().split(/\s+/).filter(Boolean);
        if (!words.length) {
            return '#';
        }
        return (words[0].charAt(0) + (words.length > 1 ? words[words.length - 1].charAt(0) : '')).toUpperCase();
    }

    function buildConversationRow(row) {
        var li = el('li', 'conv');
        li.setAttribute('data-id', String(row.id));
        var a = el('a');
        a.href = row.url;
        var top = el('span', 'conv-top');
        top.appendChild(el('span', 'conv-name'));
        var time = el('time', 'conv-time');
        top.appendChild(time);
        var mid = el('span', 'conv-mid');
        mid.appendChild(el('span', 'conv-phone muted'));
        mid.appendChild(el('span', 'tag tag-inst'));
        var bottom = el('span', 'conv-bottom');
        bottom.appendChild(el('span', 'conv-preview'));
        bottom.appendChild(el('span', 'badge conv-unread'));
        var avatar = el('span', 'avatar');
        avatar.setAttribute('aria-hidden', 'true');
        var main = el('span', 'conv-main');
        main.appendChild(top);
        main.appendChild(bottom);
        main.appendChild(mid);
        a.appendChild(avatar);
        a.appendChild(main);
        li.appendChild(a);
        return li;
    }

    function fillConversationRow(li, row) {
        li.setAttribute('data-last', row.last_message_at || '');
        li.classList.toggle('is-unread', row.unread_count > 0);
        li.querySelector('.conv-name').textContent = row.name;
        var avatar = li.querySelector('.avatar');
        if (avatar) {
            avatar.textContent = initials(row.name);
        }
        var time = li.querySelector('.conv-time');
        time.textContent = formatListTime(row.last_message_at);
        time.setAttribute('datetime', row.last_message_at || '');
        li.querySelector('.conv-phone').textContent = row.phone;
        li.querySelector('.tag-inst').textContent = installationLabel(row);
        li.querySelector('.conv-preview').textContent = row.preview || '';
        var badge = li.querySelector('.conv-unread');
        badge.textContent = String(row.unread_count);
        badge.hidden = row.unread_count === 0;
    }

    function applyInbox(data) {
        var list = document.getElementById('conversation-list');
        if (!list || !data.conversations) {
            return;
        }
        var canInsert = body.getAttribute('data-search') !== '1' && body.getAttribute('data-first-page') === '1';
        // Oldest change first, so the newest ends up on top.
        data.conversations.slice().reverse().forEach(function (row) {
            var li = list.querySelector('li.conv[data-id="' + row.id + '"]');
            if (!li) {
                if (!canInsert || !matchesFilter(row)) {
                    return;
                }
                li = buildConversationRow(row);
            }
            var moved = li.getAttribute('data-last') !== (row.last_message_at || '');
            fillConversationRow(li, row);
            if ((moved || !li.parentNode) && matchesFilter(row)) {
                list.insertBefore(li, list.firstChild);
            }
        });
        var empty = document.getElementById('conversation-empty');
        if (empty && list.querySelector('li.conv')) {
            empty.remove();
        }
    }

    // ---- conversation ------------------------------------------------------------------------------

    var countdownTimer = null;

    function renderWindow(state) {
        var box = document.getElementById('window');
        if (!box || !state) {
            return;
        }
        box.setAttribute('data-open', state.open ? '1' : '0');
        box.setAttribute('data-expires-at', state.expires_at || '');
        box.setAttribute('data-seconds-left', String(state.seconds_left || 0));
        startCountdown();
    }

    /**
     * Deadline in client time. The server's seconds_left is anchored to the moment it arrived, so a
     * skewed client clock cannot stretch or shrink the countdown; expires_at is only a fallback.
     */
    function windowDeadline(box) {
        var secondsLeft = parseInt(box.getAttribute('data-seconds-left'), 10);
        if (!isNaN(secondsLeft)) {
            return Date.now() + Math.max(secondsLeft, 0) * 1000;
        }
        return Date.parse(box.getAttribute('data-expires-at') || '');
    }

    function startCountdown() {
        var box = document.getElementById('window');
        if (!box) {
            return;
        }
        if (countdownTimer) {
            clearInterval(countdownTimer);
        }
        var expires = windowDeadline(box);
        function tick() {
            var left = isNaN(expires) ? 0 : Math.floor((expires - Date.now()) / 1000);
            var composer = document.getElementById('composer');
            if (left <= 0) {
                box.classList.remove('is-open');
                box.classList.add('is-closed');
                box.setAttribute('data-open', '0');
                box.textContent = '';
                box.appendChild(el('span', 'window-long', 'Customer service window closed.'));
                box.appendChild(document.createTextNode(' Only approved templates can be sent.'));
                if (composer) {
                    composer.setAttribute('data-window-open', '0');
                }
                clearInterval(countdownTimer);
                countdownTimer = null;
                return;
            }
            var h = Math.floor(left / 3600);
            var m = Math.floor((left % 3600) / 60);
            var s = left % 60;
            function pad(n) { return n < 10 ? '0' + n : String(n); }
            box.classList.remove('is-closed');
            box.classList.add('is-open');
            box.setAttribute('data-open', '1');
            box.textContent = '';
            box.appendChild(el('span', 'window-long', 'Customer service window open: closes in'));
            box.appendChild(el('span', 'window-short', 'Reply window closes in'));
            box.appendChild(document.createTextNode(' '));
            box.appendChild(el('span', 'countdown', pad(h) + ':' + pad(m) + ':' + pad(s)));
            if (composer) {
                composer.setAttribute('data-window-open', '1');
            }
        }
        tick();
        if (box.getAttribute('data-open') === '1') {
            countdownTimer = setInterval(tick, 1000);
        }
    }

    function setTick(span, msg) {
        span.setAttribute('data-tick', msg.tick);
        span.setAttribute('data-status', msg.status);
        span.title = msg.label;
        span.textContent = '';
        span.appendChild(el('span', 'sr-only', msg.label));
    }

    // ---- attachments (0.2.7): same markup as partials/msg-media.blade.php ---------------------------

    var SVG_NS = 'http://www.w3.org/2000/svg';

    function icon(name, label) {
        var svg = document.createElementNS(SVG_NS, 'svg');
        svg.setAttribute('class', 'icon');
        if (label) {
            svg.setAttribute('role', 'img');
            svg.setAttribute('aria-label', label);
        } else {
            svg.setAttribute('aria-hidden', 'true');
            svg.setAttribute('focusable', 'false');
        }
        var use = document.createElementNS(SVG_NS, 'use');
        use.setAttribute('href', '#i-' + name);
        svg.appendChild(use);
        return svg;
    }

    function safeUrl(url) {
        return typeof url === 'string' && url.charAt(0) === '/' && url.charAt(1) !== '/' ? url
            : (typeof url === 'string' && url.indexOf(window.location.origin + '/') === 0 ? url : null);
    }

    function cap(text) {
        return text ? text.charAt(0).toUpperCase() + text.slice(1) : '';
    }

    function buildMedia(media) {
        var box = el('div', 'msg-media media-' + media.kind);
        box.setAttribute('data-media-id', String(media.id));
        box.setAttribute('data-media-status', media.status || '');
        var url = safeUrl(media.url);
        var dl = safeUrl(media.download_url);
        if (url) {
            if (media.kind === 'image') {
                var a = el('a', 'media-image');
                a.href = url;
                a.target = '_blank';
                a.rel = 'noopener';
                a.title = 'Open full size';
                var img = el('img');
                img.src = url;
                img.alt = cap(media.label);
                img.loading = 'lazy';
                img.decoding = 'async';
                a.appendChild(img);
                box.appendChild(a);
            } else if (media.kind === 'audio' || media.kind === 'video') {
                var player = el(media.kind);
                player.controls = true;
                player.preload = 'metadata';
                player.src = url;
                player.setAttribute('aria-label', media.kind === 'audio' ? cap(media.label) : 'Video');
                box.appendChild(player);
            } else {
                var doc = el('a', 'media-doc');
                doc.href = dl || url;
                doc.setAttribute('download', '');
                var di = el('span', 'media-doc-icon');
                di.setAttribute('aria-hidden', 'true');
                di.appendChild(icon('file-text'));
                doc.appendChild(di);
                var dt = el('span', 'media-doc-text');
                dt.appendChild(el('span', 'media-doc-name', media.filename));
                dt.appendChild(el('span', 'media-doc-meta', media.type_label + (media.size ? ' \u00b7 ' + media.size : '')));
                doc.appendChild(dt);
                doc.appendChild(icon('download', 'Download'));
                box.appendChild(doc);
            }
            if (media.kind !== 'document' && dl) {
                var save = el('a', 'media-save');
                save.href = dl;
                save.setAttribute('download', '');
                save.appendChild(icon('download'));
                save.appendChild(document.createTextNode(' Download' + (media.size ? ' (' + media.size + ')' : '')));
                box.appendChild(save);
            } else if (media.kind === 'document' && media.mime_type === 'application/pdf') {
                var open = el('a', 'media-save');
                open.href = url;
                open.target = '_blank';
                open.rel = 'noopener';
                open.appendChild(icon('eye-view'));
                open.appendChild(document.createTextNode(' Open PDF'));
                box.appendChild(open);
            }
            return box;
        }
        var retry = safeUrl(media.retry_url);
        var pend = el('div', 'media-pending is-' + media.status);
        pend.appendChild(icon(media.status === 'pending' && !retry ? 'clock' : 'alert-triangle'));
        pend.appendChild(el('span', null, media.note || ''));
        if (retry) {
            var form = el('form', 'inline');
            form.method = 'POST';
            form.action = retry;
            form.setAttribute('data-media-retry', '');
            var token = el('input');
            token.type = 'hidden';
            token.name = '_token';
            token.value = csrf;
            form.appendChild(token);
            var btn = el('button', 'secondary btn-sm');
            btn.type = 'submit';
            btn.appendChild(icon('refresh'));
            btn.appendChild(document.createTextNode(' Try again'));
            form.appendChild(btn);
            pend.appendChild(form);
        }
        box.appendChild(pend);
        return box;
    }

    /** Swaps an attachment box when its status changed (never while the same file is already showing). */
    function updateMedia(li, media) {
        var old = li.querySelector('.msg-media[data-media-id="' + media.id + '"]');
        if (!old) {
            li.insertBefore(buildMedia(media), li.querySelector('.msg-meta'));
            return;
        }
        if (old.getAttribute('data-media-status') === media.status && !(media.retry_url && !old.querySelector('form'))) {
            return;
        }
        old.parentNode.replaceChild(buildMedia(media), old);
    }

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || !form.hasAttribute || !form.hasAttribute('data-media-retry')) {
            return;
        }
        e.preventDefault();
        var button = form.querySelector('button');
        if (button) { button.disabled = true; button.lastChild.textContent = ' Downloading\u2026'; }
        request(form.action, { method: 'POST' }).then(function (res) {
            return res.json().catch(function () { return {}; });
        }).then(function (data) {
            var box = form.closest('.msg-media');
            if (data && data.media && box && box.parentNode) {
                box.parentNode.replaceChild(buildMedia(data.media), box);
            } else if (button) {
                button.disabled = false;
                button.lastChild.textContent = ' Try again';
            }
        }).catch(function () {
            if (button) { button.disabled = false; button.lastChild.textContent = ' Try again'; }
        });
    });

    function buildMessage(msg) {
        var li = el('li', 'msg msg-' + msg.direction);
        li.setAttribute('data-id', String(msg.id));
        if (msg.body) {
            li.appendChild(richText(el('div', 'msg-body'), msg.body));
        } else if (msg.type !== 'text' && !(msg.media || []).length) {
            li.appendChild(el('div', 'msg-body muted', '[' + msg.type + ']'));
        }
        (msg.media || []).forEach(function (media) {
            li.appendChild(buildMedia(media));
        });
        var meta = el('div', 'msg-meta');
        if (msg.kind === 'notification') {
            meta.appendChild(el('span', 'msg-kind', 'Notification'));
        }
        var time = el('time', null, formatTime(msg.created_at));
        time.setAttribute('datetime', msg.created_at || '');
        meta.appendChild(time);
        if (msg.direction === 'out') {
            var tick = el('span', 'tick');
            setTick(tick, msg);
            meta.appendChild(tick);
        }
        if (msg.error_title) {
            meta.appendChild(el('span', 'msg-error', msg.error_title));
        }
        li.appendChild(meta);
        return li;
    }

    /**
     * Day headings, HH:MM times and grouping of back-to-back messages, in the reader's own time zone.
     * Runs on load (over the server's UTC version) and whenever messages were added.
     */
    function dressThread() {
        var thread = document.getElementById('thread');
        if (!thread) { return; }
        Array.prototype.forEach.call(thread.querySelectorAll('.thread-day'), function (n) { n.remove(); });
        var lastDay = '';
        var last = null;
        Array.prototype.forEach.call(thread.querySelectorAll('li.msg'), function (li) {
            var time = li.querySelector('.msg-meta time');
            var d = new Date((time && time.getAttribute('datetime')) || '');
            if (isNaN(d.getTime())) { last = null; return; }
            time.textContent = clock(d);
            time.title = formatTime(time.getAttribute('datetime'));
            var day = d.getFullYear() + '-' + d.getMonth() + '-' + d.getDate();
            var out = li.classList.contains('msg-out');
            if (day !== lastDay) {
                var near = nearDay(d);
                var label = near ? near.charAt(0).toUpperCase() + near.slice(1)
                    : DAYS[d.getDay()] + ', ' + d.getDate() + ' ' + MONTHS[d.getMonth()] + ' ' + d.getFullYear();
                var head = el('li', 'thread-day');
                head.appendChild(el('span', null, label));
                thread.insertBefore(head, li);
            }
            li.classList.toggle('is-grouped', day === lastDay && last !== null && last.out === out && d.getTime() - last.at < 300000);
            lastDay = day;
            last = { out: out, at: d.getTime() };
        });
    }

    function applyConversation(data) {
        var thread = document.getElementById('thread');
        if (!thread) {
            return;
        }
        (data.messages || []).forEach(function (msg) {
            var existing = thread.querySelector('li.msg[data-id="' + msg.id + '"]');
            if (existing) {
                var t = existing.querySelector('.tick');
                if (t) {
                    setTick(t, msg);
                }
                return;
            }
            thread.appendChild(buildMessage(msg));
            body.setAttribute('data-last-message-id', String(Math.max(msg.id, intData('last-message-id', 0))));
        });
        if ((data.messages || []).length) {
            dressThread();
            var empty = document.getElementById('thread-empty');
            if (empty) {
                empty.remove();
            }
        }
        (data.media || []).forEach(function (row) {
            var li = thread.querySelector('li.msg[data-id="' + row.id + '"]');
            if (li) {
                (row.media || []).forEach(function (media) { updateMedia(li, media); });
            }
        });
        (data.statuses || []).forEach(function (st) {
            var span = thread.querySelector('li.msg[data-id="' + st.id + '"] .tick');
            if (span) {
                setTick(span, st);
            }
        });
        if (data.conversation) {
            renderWindow(data.conversation.window);
        }
    }

    // ---- poller -------------------------------------------------------------------------------------

    var pollUrl = body.getAttribute('data-poll-url');
    var visibleMs = intData('poll-interval', 10000);
    var hiddenMs = intData('poll-hidden-interval', 60000);
    var idleMs = intData('poll-idle-ms', 1800000);
    var cursor = body.getAttribute('data-poll-cursor') || '';
    var lastActivity = Date.now();
    var failures = 0;
    var timer = null;
    var inFlight = false;
    var paused = false;
    var stopped = false;

    function pollState(text) {
        var node = document.getElementById('poll-state');
        if (node) {
            node.textContent = text;
        }
    }

    /** Next delay: visible or hidden interval, doubled per consecutive failure, at most 5 minutes. */
    function nextDelay() {
        var base = document.hidden ? hiddenMs : visibleMs;
        return Math.min(base * Math.pow(2, failures), 300000);
    }

    function schedule(delay) {
        if (timer) {
            clearTimeout(timer);
        }
        if (stopped) {
            return;
        }
        timer = setTimeout(poll, delay === undefined ? nextDelay() : delay);
    }

    function poll() {
        timer = null;
        if (stopped || inFlight) {
            return;
        }
        if (Date.now() - lastActivity > idleMs) {
            paused = true;
            pollState('Updates paused while you are away. Move the mouse or press a key to resume.');
            return;
        }
        var params = new URLSearchParams();
        if (cursor) {
            params.set('since', cursor);
        }
        var conversationId = body.getAttribute('data-conversation-id');
        if (conversationId && body.getAttribute('data-live') === '1') {
            params.set('conversation', conversationId);
            params.set('after', body.getAttribute('data-last-message-id') || '0');
        }
        inFlight = true;
        request(pollUrl + '?' + params.toString())
            .then(function (res) {
                if (res.status === 401 || res.status === 419) {
                    stopped = true;
                    pollState('Your session has ended. Reload the page to sign in again.');
                    return null;
                }
                if (!res.ok) {
                    throw new Error('poll ' + res.status);
                }
                return res.json();
            })
            .then(function (data) {
                if (!data) {
                    return;
                }
                failures = 0;
                cursor = data.cursor || cursor;
                setUnreadTotal(data.unread_total);
                applyInbox(data);
                applyConversation(data);
                pollState(data.more ? 'Many updates arrived: reload the page to see all of them.' : '');
            })
            .catch(function () {
                failures += 1;
                pollState('Connection problem; retrying.');
            })
            .then(function () {
                inFlight = false;
                schedule();
            });
    }

    function activity() {
        lastActivity = Date.now();
        if (paused && !document.hidden) {
            paused = false;
            pollState('');
            schedule(0);
        }
    }

    ['mousemove', 'keydown', 'touchstart', 'scroll', 'click'].forEach(function (name) {
        window.addEventListener(name, activity, { passive: true });
    });

    document.addEventListener('visibilitychange', function () {
        if (document.hidden) {
            schedule(); // slow down to the hidden interval
        } else {
            activity();
            if (!paused) {
                schedule(0); // catch up straight away when the tab comes back
            }
        }
    });

    // ---- composer (T-18) ---------------------------------------------------------------------------

    var statusTimer = null;

    function composerStatus(text, isError, fades) {
        var node = document.getElementById('composer-status');
        clearTimeout(statusTimer);
        if (node) {
            if (fades) { statusTimer = setTimeout(function () { composerStatus('', false); }, 4000); }
            node.textContent = text || '';
            node.classList.toggle('is-error', !!isError);
        }
    }

    function windowClosed() {
        var composer = document.getElementById('composer');
        if (composer) {
            composer.setAttribute('data-window-open', '0');
        }
        renderWindow({ open: false, expires_at: '', seconds_left: 0 });
    }

    function appendSent(row) {
        var thread = document.getElementById('thread');
        if (!thread || !row || body.getAttribute('data-live') !== '1') {
            return;
        }
        if (!thread.querySelector('li.msg[data-id="' + row.id + '"]')) {
            thread.appendChild(buildMessage(row));
            dressThread();
        }
        var empty = document.getElementById('thread-empty');
        if (empty) {
            empty.remove();
        }
    }

    function submitReply(event) {
        var form = event.target;
        if (!form || !form.hasAttribute || !form.hasAttribute('data-reply')) {
            return;
        }
        event.preventDefault();
        var button = form.querySelector('button[type="submit"]');
        if (button) {
            if (button.disabled) {
                return;
            }
            button.disabled = true;
            button.classList.add('is-busy');
            button.setAttribute('aria-busy', 'true');
        }
        composerStatus('Sending...', false);
        request(form.action, { method: 'POST', body: new FormData(form) })
            .then(function (res) {
                return res.json().catch(function () { return {}; }).then(function (data) {
                    return { status: res.status, data: data };
                });
            })
            .then(function (r) {
                if (r.status === 201 || r.status === 202) {
                    form.reset();
                    growReply();
                    closePops();
                    toLatest();
                    appendSent(r.data.message);
                    composerStatus(r.status === 201 ? 'Sent.' : 'Queued: it will be sent shortly.', false, true);
                    schedule(0);
                    return;
                }
                if (r.status === 401 || r.status === 419) {
                    composerStatus('Your session has ended. Reload the page to sign in again.', true);
                    return;
                }
                var error = (r.data && r.data.error) || {};
                if (error.code === 'window_closed') {
                    windowClosed();
                }
                if (r.data && r.data.message && r.data.message.id) {
                    appendSent(r.data.message);
                }
                composerStatus(error.message || ('The message could not be sent (' + r.status + ').'), true);
            })
            .catch(function () {
                composerStatus('Connection problem: the message may not have been sent. Check the thread before retrying.', true);
            })
            .then(function () {
                if (button) {
                    button.disabled = false;
                    button.classList.remove('is-busy');
                    button.removeAttribute('aria-busy');
                }
            });
    }

    document.addEventListener('submit', submitReply);

    // The reply box is one line and grows with the text (CSS caps the height, then it scrolls).
    var replyBox = document.getElementById('reply-text');

    function growReply() {
        if (!replyBox) { return; }
        replyBox.style.height = 'auto';
        replyBox.style.height = (replyBox.scrollHeight + replyBox.offsetHeight - replyBox.clientHeight) + 'px';
        if (stick && threadWrap) { threadWrap.scrollTop = threadWrap.scrollHeight; } // set further down, before any typing
    }

    if (replyBox) {
        replyBox.addEventListener('input', growReply);
        growReply();
    }

    // Template, attachment and header menus: one open at a time; Esc or a click elsewhere closes them.
    // Esc also closes the customer panel (CSS :target).
    var pops = Array.prototype.slice.call(document.querySelectorAll('[data-composer-pop], .conv-more'));

    function closePops(except) {
        pops.forEach(function (d) { if (d !== except) { d.open = false; } });
    }

    if (pops.length) {
        document.addEventListener('click', function (e) {
            closePops(pops.filter(function (d) { return d.contains(e.target); })[0]);
        });
        document.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape') { return; }
            var open = pops.filter(function (d) { return d.open; })[0];
            if (open) {
                open.open = false;
                open.querySelector('summary').focus();
                e.stopImmediatePropagation(); // Esc closed the menu; it should not leave full screen as well
            } else if (location.hash === '#customer') {
                location.hash = '#close-customer';
                e.stopImmediatePropagation();
            }
        });
    }

    // ---- full-screen (focus) mode --------------------------------------------------------------------
    // Hides the app chrome so the inbox fills the window (html.is-focus), and also asks the browser for real
    // full screen when the button is pressed. The choice is remembered on this device; Esc leaves it.

    var FOCUS_KEY = 'wagw.inboxFocus';
    var focusButtons = Array.prototype.slice.call(document.querySelectorAll('[data-focus-toggle]'));

    function setFocus(on, fromButton) {
        document.documentElement.classList.toggle('is-focus', on);
        focusButtons.forEach(function (b) {
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
            b.title = on ? 'Exit full screen' : 'Full screen';
            var svg = b.querySelector('svg');
            var use = b.querySelector('use');
            if (svg) { svg.setAttribute('aria-label', b.title); }
            if (use) { use.setAttribute('href', on ? '#i-minimize' : '#i-maximize'); }
        });
        try { localStorage.setItem(FOCUS_KEY, on ? '1' : '0'); } catch (e) { /* private mode */ }
        if (!fromButton) { return; }
        var el = document.documentElement;
        if (on && el.requestFullscreen && !document.fullscreenElement) {
            el.requestFullscreen().catch(function () { /* not allowed here: focus mode still applies */ });
        } else if (!on && document.fullscreenElement && document.exitFullscreen) {
            document.exitFullscreen().catch(function () {});
        }
    }

    if (focusButtons.length) {
        focusButtons.forEach(function (b) {
            b.hidden = false;
            b.addEventListener('click', function () {
                setFocus(!document.documentElement.classList.contains('is-focus'), true);
            });
        });
        var remembered = false;
        try { remembered = localStorage.getItem(FOCUS_KEY) === '1'; } catch (e) { /* ignore */ }
        // ?focus=1 opens straight in full-screen mode (a link can point there), ?focus=0 leaves it.
        var asked = new URLSearchParams(location.search).get('focus');
        if (asked === '1' || asked === '0') { remembered = asked === '1'; }
        setFocus(remembered, false);
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && document.documentElement.classList.contains('is-focus') && !document.fullscreenElement) {
                var t = e.target;
                if (t && (t.tagName === 'TEXTAREA' || t.tagName === 'INPUT') && t.value) { return; }
                setFocus(false, true);
            }
        });
        // Leaving browser full screen (Esc, F11) leaves focus mode too, so the two never disagree.
        document.addEventListener('fullscreenchange', function () {
            if (!document.fullscreenElement && document.documentElement.classList.contains('is-focus')) {
                setFocus(false, false);
            }
        });
    }

    // Keep the open conversation in view in the list pane.
    var current = document.querySelector('#conversation-list a[aria-current="page"]');
    if (current && current.scrollIntoView) { current.scrollIntoView({ block: 'nearest' }); }

    Array.prototype.forEach.call(document.querySelectorAll('.conv-time[datetime]'), function (t) {
        if (t.getAttribute('datetime')) { t.textContent = formatListTime(t.getAttribute('datetime')); }
    });
    dressThread();

    // Start the open thread at its latest message and keep it there while messages arrive, images load or the
    // reply box grows, unless the admin scrolled up to read history: then "Latest" appears with a count.
    var threadWrap = document.querySelector('.pane-chat .thread-wrap');
    var jump = document.querySelector('[data-jump-latest]');
    var stick = body.getAttribute('data-live') === '1';
    var missed = 0;

    function toLatest() {
        if (!threadWrap || body.getAttribute('data-live') !== '1') { return; }
        stick = true;
        missed = 0;
        threadWrap.scrollTop = threadWrap.scrollHeight;
        showJump();
    }

    function showJump() {
        if (!jump) { return; }
        jump.hidden = stick || body.getAttribute('data-live') !== '1';
        jump.classList.toggle('has-new', missed > 0);
        jump.querySelector('[data-jump-label]').textContent = missed > 0 ? missed + ' new' : 'Latest';
    }

    if (threadWrap && body.getAttribute('data-live') === '1') {
        toLatest();
        threadWrap.addEventListener('scroll', function () {
            stick = threadWrap.scrollHeight - threadWrap.scrollTop - threadWrap.clientHeight < 120;
            if (stick) { missed = 0; }
            showJump();
        }, { passive: true });
        if (jump) { jump.addEventListener('click', toLatest); }
        var threadList = document.getElementById('thread');
        if (threadList && window.MutationObserver) {
            new MutationObserver(function (records) {
                if (stick) { toLatest(); return; }
                records.forEach(function (r) {
                    Array.prototype.forEach.call(r.addedNodes, function (n) {
                        if (n.classList && n.classList.contains('msg-in')) { missed++; }
                    });
                });
                showJump();
            }).observe(threadList, { childList: true });
        }
        if (threadList && window.ResizeObserver) {
            var pin = new ResizeObserver(function () { if (stick) { threadWrap.scrollTop = threadWrap.scrollHeight; } });
            pin.observe(threadList);
            pin.observe(threadWrap);
        }
    }

    startCountdown();
    if (pollUrl) {
        schedule();
    }

    window.WAGW = {
        csrf: csrf,
        request: request,
        pollNow: function () { schedule(0); },
        intervals: { visible: visibleMs, hidden: hiddenMs, idle: idleMs }
    };
})();
