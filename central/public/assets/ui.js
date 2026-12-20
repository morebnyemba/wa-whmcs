/*
 * Loading feedback for every signed-in page (no network calls, no data): a thin progress bar while the next
 * page loads, and a spinner on the button that submitted a form (it is disabled to stop double submits).
 * Loaded with defer from layouts/app, except on pages that show one-time secrets (they load no script).
 * CSP: no inline script or style; state is expressed with classes and aria attributes only.
 * Developed by Slyker Tech Web Services (https://slykertech.net).
 */
(function () {
    'use strict';

    var root = document.documentElement;
    var main = document.getElementById('main');
    var progress = document.querySelector('.page-progress');
    var note = progress ? progress.querySelector('.page-progress-note') : null;
    var slowTimer = null;

    // The bar ships hidden and empty, so a page whose stylesheet failed to load never shows a stray
    // "Still working…" at the top. Unhide it here; the CSS keeps it invisible until a page is loading.
    if (progress) { progress.hidden = false; }

    function start() {
        root.classList.add('is-loading');
        if (main) { main.setAttribute('aria-busy', 'true'); }
        clearTimeout(slowTimer);
        // A request taking more than 8 s shows "Still working…" in the bar, so it never looks frozen.
        slowTimer = setTimeout(function () {
            if (note) { note.textContent = 'Still working\u2026'; }
            root.classList.add('is-loading-slow');
        }, 8000);
    }

    function stop() {
        clearTimeout(slowTimer);
        root.classList.remove('is-loading', 'is-loading-slow');
        if (main) { main.removeAttribute('aria-busy'); }
        document.querySelectorAll('.is-busy').forEach(function (b) {
            b.classList.remove('is-busy');
            b.disabled = false;
            b.removeAttribute('aria-busy');
        });
    }

    function isPlainNavigation(link, event) {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) { return false; }
        if (link.target && link.target !== '_self') { return false; }
        if (link.hasAttribute('download') || link.hasAttribute('data-no-loading')) { return false; }
        if (link.origin !== location.origin) { return false; }
        var href = link.getAttribute('href') || '';
        if (href === '' || href.charAt(0) === '#') { return false; }
        // Same page, only the hash changes: no navigation happens.
        return !(link.pathname === location.pathname && link.search === location.search && link.hash !== '');
    }

    document.addEventListener('click', function (event) {
        var link = event.target.closest && event.target.closest('a[href]');
        if (link && isPlainNavigation(link, event)) { start(); }
    });

    document.addEventListener('submit', function (event) {
        var form = event.target;
        var button = event.submitter || form.querySelector('button[type="submit"], button:not([type])');
        // Decide after every other submit handler has run: forms that app.js sends itself (the reply
        // composer) call preventDefault and manage their own busy state. Disabling here, after dispatch,
        // also keeps the button's name/value in the submitted data.
        setTimeout(function () {
            if (event.defaultPrevented || form.hasAttribute('data-no-loading') || form.target === '_blank') { return; }
            if (button && !button.hasAttribute('data-no-loading')) {
                button.classList.add('is-busy');
                button.setAttribute('aria-busy', 'true');
                button.disabled = true;
            }
            start();
        }, 0);
    });

    // Phones: tables become one card per row (CSS, max-width 640px). Each cell is labelled with its column
    // heading here, so the card reads "Status: delivered". Tables of one or two columns, and tables marked
    // data-no-stack, keep their normal layout. Pages that load no script label their tables in the Blade view.
    function stackTables() {
        document.querySelectorAll('table.grid').forEach(function (table) {
            if (table.classList.contains('stack') || table.hasAttribute('data-no-stack')) { return; }
            var head = table.tHead && table.tHead.rows[0];
            if (!head || head.cells.length < 3) { return; }
            var labels = Array.prototype.map.call(head.cells, function (th) {
                var copy = th.cloneNode(true);
                copy.querySelectorAll('.sr-only').forEach(function (s) { s.remove(); });
                return copy.textContent.replace(/\s+/g, ' ').trim();
            });
            Array.prototype.forEach.call(table.tBodies, function (body) {
                Array.prototype.forEach.call(body.rows, function (row) {
                    var col = 0;
                    Array.prototype.forEach.call(row.cells, function (cell) {
                        if (cell.tagName === 'TD' && cell.colSpan === 1 && labels[col]) {
                            cell.setAttribute('data-label', labels[col]);
                        }
                        col += cell.colSpan || 1;
                    });
                });
            });
            table.classList.add('stack');
            if (table.parentElement && table.parentElement.classList.contains('table-wrap')) {
                table.parentElement.classList.add('stack-wrap');
            }
        });
    }
    stackTables();

    // Back/forward cache restores the page as it was when leaving: clear the loading state.
    window.addEventListener('pageshow', stop);
})();
