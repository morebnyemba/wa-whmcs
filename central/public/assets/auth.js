// Sign-in screens: show/hide password, and the visitor's network name in the notice. No inline script (CSP); the toggle stays hidden without JavaScript.
(function () {
    'use strict';
    document.addEventListener('DOMContentLoaded', function () {
        Array.prototype.forEach.call(document.querySelectorAll('[data-toggle-password]'), function (btn) {
            var input = document.getElementById(btn.getAttribute('data-toggle-password'));
            var use = btn.querySelector('use');
            var svg = btn.querySelector('svg');
            if (!input) {
                return;
            }
            btn.hidden = false;
            btn.addEventListener('click', function () {
                var show = input.type === 'password';
                input.type = show ? 'text' : 'password';
                btn.setAttribute('aria-pressed', show ? 'true' : 'false');
                if (use) {
                    use.setAttribute('href', show ? '#i-eye-off' : '#i-eye');
                }
                if (svg) {
                    svg.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
                }
                input.focus();
            });
        });

        var row = document.querySelector('[data-network-url]');
        if (row && window.fetch) {
            var value = row.querySelector('dd');
            row.hidden = false;
            fetch(row.getAttribute('data-network-url'), { headers: { Accept: 'application/json' }, credentials: 'omit' })
                .then(function (res) {
                    if (!res.ok) {
                        throw new Error('network');
                    }
                    return res.json();
                })
                .then(function (data) {
                    value.textContent = data.network || 'Not named by your provider';
                })
                .catch(function () {
                    row.hidden = true;
                });
        }
    });
})();
