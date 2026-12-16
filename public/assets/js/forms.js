/* Public request and tracking pages: guard against double taps on slow
   connections, and copy the ticket reference. Works without this file too. */
(function () {
    'use strict';

    document.querySelectorAll('form[data-submit-once]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (form.dataset.submitting === '1') {
                event.preventDefault();
                return;
            }

            form.dataset.submitting = '1';
            form.querySelectorAll('button[type="submit"]').forEach(function (button) {
                button.setAttribute('aria-disabled', 'true');
                button.classList.add('is-busy');
                if (button.dataset.busyLabel) {
                    button.textContent = button.dataset.busyLabel;
                }
            });
        });
    });

    // Coming back with the Back button restores the page from cache; let the
    // form be sent again.
    window.addEventListener('pageshow', function () {
        document.querySelectorAll('form[data-submit-once]').forEach(function (form) {
            form.dataset.submitting = '';
            form.querySelectorAll('button[type="submit"]').forEach(function (button) {
                button.removeAttribute('aria-disabled');
                button.classList.remove('is-busy');
                if (button.dataset.label) {
                    button.textContent = button.dataset.label;
                }
            });
        });
    });

    document.querySelectorAll('[data-copy]').forEach(function (button) {
        if (!navigator.clipboard) {
            return;
        }

        button.hidden = false;
        button.addEventListener('click', function () {
            navigator.clipboard.writeText(button.dataset.copy).then(function () {
                var original = button.textContent;
                button.textContent = button.dataset.copied || original;
                window.setTimeout(function () {
                    button.textContent = original;
                }, 2000);
            });
        });
    });
})();
