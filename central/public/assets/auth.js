// Sign-in screens: show/hide password. No inline script (CSP); the toggle stays hidden without JavaScript.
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
    });
})();
