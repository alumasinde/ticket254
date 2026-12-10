/* Theme: applied before first paint (loaded synchronously in <head>), toggled
   from the workspace topbar. Persists to localStorage; falls back to the OS
   preference. CSP forbids inline scripts, so this file is the mechanism.
   Public pages (marketing, auth, requester views) are always light. */
(function () {
    var STORAGE_KEY = 'hd-theme';
    var themed = document.documentElement.hasAttribute('data-themable');

    function preferred() {
        try {
            return localStorage.getItem(STORAGE_KEY)
                || (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
        } catch (e) {
            return 'light';
        }
    }

    document.documentElement.dataset.theme = themed ? preferred() : 'light';

    document.addEventListener('click', function (event) {
        var toggle = event.target.closest('[data-theme-toggle]');
        if (!toggle) {
            return;
        }

        var next = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
        document.documentElement.dataset.theme = next;

        try {
            localStorage.setItem(STORAGE_KEY, next);
        } catch (e) {}
    });
})();
