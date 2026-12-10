/*
 * HudumaDesk workspace client.
 *
 * Pages stay server-rendered (Twig). This file makes them feel like an app:
 * links and forms inside /app are fetched in the background and only <main>
 * is swapped, so there are no full page reloads. Everything degrades to
 * normal links and forms when JavaScript is off or a request fails.
 *
 * Markup hooks (all optional):
 *   data-no-swap            on a link or form: always do a normal page load
 *   data-confirm="text"     on a form: ask before submitting
 *   data-confirm-ok="Label" button label for the confirm dialog
 *   data-confirm-tone="danger"
 *   data-autosubmit         on a form: submit when a field changes
 *                           (text/search fields submit after typing stops)
 *   data-dialog-open="id"   on a button: open <dialog id>
 *   data-dialog-close       on a button inside a dialog: close it
 *   data-tabs="key"         on a tab group; remembers the selected tab
 *   data-copy="text"        on a button: copy text to the clipboard
 *   data-dropzone           on a form with a file input: drag-and-drop upload
 *   data-row-link="url"     on a table row: the whole row opens url
 *   data-shortcut="n"       on a link/button: keyboard shortcut
 *   data-toggle-target="id" on a button: toggles [hidden] on #id
 */
(function () {
    'use strict';

    var body = document.body;
    var SWAP_PREFIX = body.getAttribute('data-swap-prefix') || '/app';
    var inflight = null;
    var progressTimer = null;

    /* ------------------------------------------------------------------ */
    /* Small helpers                                                       */
    /* ------------------------------------------------------------------ */

    function qs(selector, root) {
        return (root || document).querySelector(selector);
    }

    function qsa(selector, root) {
        return Array.prototype.slice.call((root || document).querySelectorAll(selector));
    }

    function sameOrigin(url) {
        return url.origin === window.location.origin;
    }

    function swappable(url) {
        return sameOrigin(url) && url.pathname.indexOf(SWAP_PREFIX) === 0;
    }

    /* ------------------------------------------------------------------ */
    /* Progress bar                                                        */
    /* ------------------------------------------------------------------ */

    var bar = document.createElement('div');
    bar.className = 'hd-progress';
    bar.setAttribute('aria-hidden', 'true');
    body.appendChild(bar);

    function startProgress() {
        clearTimeout(progressTimer);
        progressTimer = setTimeout(function () {
            bar.classList.remove('is-done');
            bar.classList.add('is-active');
        }, 120);
        body.classList.add('is-loading');
    }

    function stopProgress() {
        clearTimeout(progressTimer);
        body.classList.remove('is-loading');

        if (bar.classList.contains('is-active')) {
            bar.classList.add('is-done');
            setTimeout(function () {
                bar.classList.remove('is-active', 'is-done');
            }, 260);
        }
    }

    /* ------------------------------------------------------------------ */
    /* Toasts                                                              */
    /* ------------------------------------------------------------------ */

    var toastRegion = document.createElement('div');
    toastRegion.className = 'toast-region';
    toastRegion.setAttribute('role', 'status');
    toastRegion.setAttribute('aria-live', 'polite');
    body.appendChild(toastRegion);

    function toast(message, tone) {
        if (!message) {
            return;
        }

        var item = document.createElement('div');
        item.className = 'toast toast-' + (tone || 'success');

        var icon = document.createElement('span');
        icon.className = 'toast-icon';
        icon.setAttribute('aria-hidden', 'true');
        icon.textContent = tone === 'error' ? '!' : '✓';

        var text = document.createElement('span');
        text.className = 'toast-text';
        text.textContent = message;

        var close = document.createElement('button');
        close.type = 'button';
        close.className = 'toast-close';
        close.setAttribute('aria-label', 'Dismiss');
        close.textContent = '×';
        close.addEventListener('click', function () {
            dismiss();
        });

        item.appendChild(icon);
        item.appendChild(text);
        item.appendChild(close);
        toastRegion.appendChild(item);

        requestAnimationFrame(function () {
            item.classList.add('is-in');
        });

        var timer = setTimeout(dismiss, tone === 'error' ? 7000 : 3800);

        function dismiss() {
            clearTimeout(timer);
            item.classList.remove('is-in');
            setTimeout(function () {
                item.remove();
            }, 220);
        }
    }

    /* Server flashes are rendered as .flash paragraphs (they still work
       without JS). With JS they become toasts. */
    function flashesToToasts(root) {
        qsa('.flash', root).forEach(function (node) {
            toast(node.textContent.trim(), node.classList.contains('flash-error') ? 'error' : 'success');
            node.remove();
        });
    }

    /* ------------------------------------------------------------------ */
    /* Confirm dialog                                                      */
    /* ------------------------------------------------------------------ */

    var confirmDialog = document.createElement('dialog');
    confirmDialog.className = 'confirm-dialog';
    confirmDialog.innerHTML =
        '<form method="dialog" class="confirm-body">' +
        '<p class="confirm-title"></p>' +
        '<p class="confirm-text"></p>' +
        '<div class="confirm-actions">' +
        '<button class="button button-quiet" value="cancel" type="submit">Cancel</button>' +
        '<button class="button confirm-ok" value="ok" type="submit">Confirm</button>' +
        '</div></form>';
    body.appendChild(confirmDialog);

    function askConfirm(form) {
        return new Promise(function (resolve) {
            var text = form.getAttribute('data-confirm');
            var title = form.getAttribute('data-confirm-title') || 'Are you sure?';
            var ok = qs('.confirm-ok', confirmDialog);

            qs('.confirm-title', confirmDialog).textContent = title;
            qs('.confirm-text', confirmDialog).textContent = text;
            ok.textContent = form.getAttribute('data-confirm-ok') || 'Confirm';
            ok.classList.toggle('button-danger', form.getAttribute('data-confirm-tone') === 'danger');

            confirmDialog.returnValue = '';
            confirmDialog.addEventListener('close', function onClose() {
                confirmDialog.removeEventListener('close', onClose);
                resolve(confirmDialog.returnValue === 'ok');
            });
            confirmDialog.showModal();
            ok.focus();
        });
    }

    /* ------------------------------------------------------------------ */
    /* Page swapping                                                       */
    /* ------------------------------------------------------------------ */

    function rememberFocus() {
        var el = document.activeElement;

        if (!el || !el.id || !qs('main') || !qs('main').contains(el)) {
            return null;
        }

        var state = { id: el.id, start: null, end: null };

        try {
            state.start = el.selectionStart;
            state.end = el.selectionEnd;
        } catch (e) {
            /* not a text field */
        }

        return state;
    }

    function restoreFocus(state) {
        if (!state) {
            return;
        }

        var el = document.getElementById(state.id);

        if (!el) {
            return;
        }

        el.focus({ preventScroll: true });

        if (state.start !== null) {
            try {
                el.setSelectionRange(state.start, state.end);
            } catch (e) {
                /* ignore */
            }
        }
    }

    function closeDialogs() {
        qsa('dialog[open]').forEach(function (d) {
            if (d !== confirmDialog) {
                d.close();
            }
        });
    }

    /* Swap the parts of the page that change. Returns false when the new
       document is not a workspace page (login, error, platform), in which
       case the caller does a full load instead. */
    function swapDocument(html, options) {
        var doc = new DOMParser().parseFromString(html, 'text/html');
        var nextMain = qs('main.app-main', doc);
        var main = qs('main.app-main');

        if (!nextMain || !main) {
            return false;
        }

        var focus = options.keepFocus ? rememberFocus() : null;

        closeDialogs();
        main.innerHTML = nextMain.innerHTML;
        document.title = doc.title;

        var nav = qs('.sidebar-nav');
        var nextNav = qs('.sidebar-nav', doc);

        if (nav && nextNav) {
            nav.innerHTML = nextNav.innerHTML;
        }

        var search = qs('#top-search');
        var nextSearch = qs('#top-search', doc);

        if (search && nextSearch && document.activeElement !== search) {
            search.value = nextSearch.value;
        }

        body.classList.remove('nav-open');
        enhance(main);
        restoreFocus(focus);

        return true;
    }

    function fullLoad(url) {
        window.location.assign(url);
    }

    /* Render a non-workspace HTML response (e.g. a 403 page after a POST). */
    function replaceWholeDocument(html) {
        document.open();
        document.write(html);
        document.close();
    }

    /**
     * @param {string} url
     * @param {{method?: string, body?: FormData, history?: 'push'|'replace'|'none',
     *          keepScroll?: boolean, keepFocus?: boolean, button?: Element}} opts
     */
    function visit(url, opts) {
        opts = opts || {};

        if (inflight) {
            inflight.abort();
        }

        var controller = new AbortController();
        inflight = controller;
        var method = (opts.method || 'GET').toUpperCase();
        var fromPath = window.location.pathname;
        var scrollY = window.scrollY;

        startProgress();
        setBusy(opts.button, true);

        // Remember where we were before leaving this entry.
        if (window.history.state && opts.history !== 'none') {
            var current = window.history.state;
            current.scrollY = scrollY;
            window.history.replaceState(current, '', window.location.href);
        }

        return fetch(url, {
            method: method,
            body: method === 'GET' ? undefined : opts.body,
            credentials: 'same-origin',
            redirect: 'follow',
            signal: controller.signal,
            headers: { 'X-HD-Nav': '1', Accept: 'text/html' }
        }).then(function (response) {
            var finalUrl = new URL(response.url || url, window.location.href);
            var type = response.headers.get('Content-Type') || '';

            if (type.indexOf('text/html') === -1) {
                // A download or JSON: let the browser handle it.
                fullLoad(finalUrl.href);
                return;
            }

            return response.text().then(function (html) {
                if (!swappable(finalUrl)) {
                    if (method === 'GET' || response.ok) {
                        fullLoad(finalUrl.href);
                    } else {
                        replaceWholeDocument(html);
                    }
                    return;
                }

                var samePage = finalUrl.pathname === fromPath;
                var keepScroll = opts.keepScroll !== undefined ? opts.keepScroll : (method !== 'GET' && samePage);

                if (!swapDocument(html, { keepFocus: !!opts.keepFocus })) {
                    replaceWholeDocument(html);
                    return;
                }

                var mode = opts.history || 'push';
                var state = { hd: true, scrollY: 0 };

                if (mode === 'push' && finalUrl.href !== window.location.href) {
                    window.history.pushState(state, '', finalUrl.href);
                } else if (mode !== 'none') {
                    window.history.replaceState(state, '', finalUrl.href);
                }

                if (typeof opts.restoreScroll === 'number') {
                    window.scrollTo(0, opts.restoreScroll);
                } else if (keepScroll) {
                    window.scrollTo(0, scrollY);
                } else if (finalUrl.hash) {
                    var target = document.getElementById(finalUrl.hash.slice(1));
                    if (target) {
                        target.scrollIntoView();
                    }
                } else {
                    window.scrollTo(0, 0);
                }

                if (!keepScroll && !opts.keepFocus) {
                    var heading = qs('main h1');
                    if (heading) {
                        heading.setAttribute('tabindex', '-1');
                        heading.focus({ preventScroll: true });
                    }
                }
            });
        }).catch(function (error) {
            if (error && error.name === 'AbortError') {
                return;
            }

            if (method === 'GET') {
                fullLoad(url);
            } else {
                toast('Could not reach the server. Check your connection and try again.', 'error');
            }
        }).finally(function () {
            if (inflight === controller) {
                inflight = null;
                stopProgress();
            }
            setBusy(opts.button, false);
        });
    }

    function setBusy(button, busy) {
        if (!button || !button.isConnected) {
            return;
        }

        if (busy) {
            button.setAttribute('aria-busy', 'true');
            button.disabled = true;
        } else {
            button.removeAttribute('aria-busy');
            button.disabled = false;
        }
    }

    /* ------------------------------------------------------------------ */
    /* Links                                                               */
    /* ------------------------------------------------------------------ */

    document.addEventListener('click', function (event) {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }

        // Whole-row links in tables.
        var row = event.target.closest('[data-row-link]');
        if (row && !event.target.closest('a, button, input, select, textarea, label, form')) {
            event.preventDefault();
            visit(row.getAttribute('data-row-link'));
            return;
        }

        var link = event.target.closest('a[href]');

        if (!link || link.hasAttribute('download') || link.hasAttribute('data-no-swap')
            || (link.target && link.target !== '_self')) {
            return;
        }

        var url = new URL(link.href, window.location.href);

        if (!swappable(url)) {
            return;
        }

        // Same page, only the hash changes: let the browser scroll.
        if (url.pathname === window.location.pathname && url.search === window.location.search && url.hash) {
            return;
        }

        event.preventDefault();
        visit(url.href);
    });

    window.addEventListener('popstate', function (event) {
        var state = event.state || {};
        visit(window.location.href, {
            history: 'none',
            restoreScroll: typeof state.scrollY === 'number' ? state.scrollY : 0
        });
    });

    window.history.replaceState({ hd: true, scrollY: window.scrollY }, '', window.location.href);

    /* ------------------------------------------------------------------ */
    /* Forms                                                               */
    /* ------------------------------------------------------------------ */

    function submitForm(form, submitter, extra) {
        extra = extra || {};
        var action = new URL(form.getAttribute('action') || window.location.href, window.location.href);
        var method = (form.getAttribute('method') || 'GET').toUpperCase();

        if (!swappable(action) || form.hasAttribute('data-no-swap')) {
            if (submitter) {
                form.requestSubmit ? form.requestSubmit(submitter) : form.submit();
            } else {
                form.submit();
            }
            return;
        }

        var data;

        try {
            data = new FormData(form, submitter || undefined);
        } catch (e) {
            data = new FormData(form);
            if (submitter && submitter.name) {
                data.append(submitter.name, submitter.value);
            }
        }

        if (method === 'GET') {
            var params = new URLSearchParams();
            data.forEach(function (value, key) {
                if (value !== '') {
                    params.append(key, value);
                }
            });
            action.search = params.toString();
            visit(action.href, {
                history: extra.replace ? 'replace' : 'push',
                keepFocus: !!extra.keepFocus,
                keepScroll: !!extra.keepScroll,
                button: submitter
            });
            return;
        }

        visit(action.href, { method: 'POST', body: data, button: submitter || qs('[type=submit]', form) });
    }

    document.addEventListener('submit', function (event) {
        var form = event.target;

        if (event.defaultPrevented || form.method === 'dialog' || form.hasAttribute('data-no-swap')) {
            return;
        }

        var action = new URL(form.getAttribute('action') || window.location.href, window.location.href);

        if (!swappable(action) && !form.hasAttribute('data-confirm')) {
            return;
        }

        event.preventDefault();
        var submitter = event.submitter || null;

        if (form.hasAttribute('data-confirm') && !form.__confirmed) {
            askConfirm(form).then(function (ok) {
                if (!ok) {
                    return;
                }
                if (swappable(action)) {
                    submitForm(form, submitter);
                } else {
                    form.__confirmed = true;
                    form.submit();
                }
            });
            return;
        }

        submitForm(form, submitter);
    });

    /* Auto-submitting forms (filters, inline selects). */
    var typingTimer = null;

    document.addEventListener('change', function (event) {
        var form = event.target.form;

        if (!form || !form.hasAttribute('data-autosubmit')) {
            return;
        }

        if (event.target.matches('input[type=search], input[type=text]')) {
            return; // handled by the input listener
        }

        var isGet = (form.getAttribute('method') || 'GET').toUpperCase() === 'GET';
        submitForm(form, null, { replace: isGet, keepScroll: true });
    });

    document.addEventListener('input', function (event) {
        var field = event.target;
        var form = field.form;

        if (!form || !form.hasAttribute('data-autosubmit') || !field.matches('input[type=search], input[type=text]')) {
            return;
        }

        clearTimeout(typingTimer);
        typingTimer = setTimeout(function () {
            submitForm(form, null, { replace: true, keepFocus: true, keepScroll: true });
        }, 350);
    });

    /* Ctrl/Cmd + Enter sends the form a textarea belongs to. */
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Enter' && (event.ctrlKey || event.metaKey) && event.target.matches('textarea')) {
            var form = event.target.form;
            if (form) {
                event.preventDefault();
                var button = qs('[type=submit]:not([formaction])', form);
                form.requestSubmit ? form.requestSubmit(button || undefined) : form.submit();
            }
        }
    });

    /* ------------------------------------------------------------------ */
    /* Per-page enhancements (run on load and after each swap)             */
    /* ------------------------------------------------------------------ */

    function enhance(root) {
        flashesToToasts(root);

        // Tabs
        qsa('[data-tabs]', root).forEach(function (group) {
            var key = 'hd-tab:' + group.getAttribute('data-tabs');
            var tabs = qsa('[role=tab]', group);
            var saved = null;

            try {
                saved = window.sessionStorage.getItem(key);
            } catch (e) {
                /* storage blocked */
            }

            function select(tab, store) {
                tabs.forEach(function (t) {
                    var on = t === tab;
                    t.setAttribute('aria-selected', on ? 'true' : 'false');
                    t.tabIndex = on ? 0 : -1;
                    var panel = document.getElementById(t.getAttribute('aria-controls'));
                    if (panel) {
                        panel.hidden = !on;
                    }
                });
                if (store) {
                    try {
                        window.sessionStorage.setItem(key, tab.id);
                    } catch (e) {
                        /* ignore */
                    }
                }
                group.dispatchEvent(new CustomEvent('hd:tab', { detail: tab }));
            }

            tabs.forEach(function (tab, index) {
                tab.addEventListener('click', function () {
                    select(tab, true);
                });
                tab.addEventListener('keydown', function (event) {
                    var next = null;
                    if (event.key === 'ArrowRight') {
                        next = tabs[(index + 1) % tabs.length];
                    } else if (event.key === 'ArrowLeft') {
                        next = tabs[(index - 1 + tabs.length) % tabs.length];
                    }
                    if (next) {
                        event.preventDefault();
                        next.focus();
                        select(next, true);
                    }
                });
            });

            var initial = (saved && document.getElementById(saved) && group.contains(document.getElementById(saved)))
                ? document.getElementById(saved)
                : (qs('[role=tab][aria-selected=true]', group) || tabs[0]);

            if (initial) {
                select(initial, false);
            }
        });

        // Collapsible sidebar groups. The server opens the group for the active
        // section; an explicit user toggle is remembered in localStorage.
        qsa('[data-collapse-toggle]', root).forEach(function (btn) {
            var panel = document.getElementById(btn.getAttribute('data-collapse-toggle'));
            if (!panel) {
                return;
            }

            var key = 'hd-collapse:' + panel.id;
            var saved = null;
            try {
                saved = window.localStorage.getItem(key);
            } catch (e) {
                /* storage blocked */
            }

            if (saved === '1' && panel.hidden) {
                panel.hidden = false;
                btn.setAttribute('aria-expanded', 'true');
            } else if (saved === '0' && !panel.hidden) {
                panel.hidden = true;
                btn.setAttribute('aria-expanded', 'false');
            }

            btn.addEventListener('click', function () {
                panel.hidden = !panel.hidden;
                btn.setAttribute('aria-expanded', panel.hidden ? 'false' : 'true');
                try {
                    window.localStorage.setItem(key, panel.hidden ? '0' : '1');
                } catch (e) {
                    /* storage blocked */
                }
            });
        });

        // Highlight the sidebar subnav entry matching the current URL.
        qsa('.sidebar-subnav a', root).forEach(function (link) {
            if (link.pathname === window.location.pathname && link.search === window.location.search) {
                link.setAttribute('aria-current', 'page');
            }
        });

        // Drop zones: choosing or dropping a file uploads it immediately.
        qsa('[data-dropzone]', root).forEach(function (zone) {
            var input = qs('input[type=file]', zone);
            if (!input) {
                return;
            }
            var form = input.form;

            input.addEventListener('change', function () {
                if (input.files && input.files.length) {
                    zone.classList.add('is-uploading');
                    form.requestSubmit ? form.requestSubmit() : form.submit();
                }
            });

            ['dragenter', 'dragover'].forEach(function (name) {
                zone.addEventListener(name, function (event) {
                    event.preventDefault();
                    zone.classList.add('is-over');
                });
            });

            ['dragleave', 'dragend', 'drop'].forEach(function (name) {
                zone.addEventListener(name, function () {
                    zone.classList.remove('is-over');
                });
            });

            zone.addEventListener('drop', function (event) {
                event.preventDefault();
                if (event.dataTransfer && event.dataTransfer.files.length) {
                    input.files = event.dataTransfer.files;
                    input.dispatchEvent(new Event('change', { bubbles: true }));
                }
            });
        });

        // Composer mode switch (public reply / internal note).
        qsa('[data-composer]', root).forEach(function (composer) {
            var radios = qsa('input[name=visibility][type=radio]', composer);
            var button = qs('[data-composer-submit]', composer);
            var textarea = qs('textarea', composer);

            function sync() {
                var checked = qs('input[name=visibility]:checked', composer);
                var internal = checked && checked.value === 'internal';
                composer.classList.toggle('is-internal', !!internal);
                if (button) {
                    button.textContent = internal ? 'Add internal note' : 'Send reply';
                }
                if (textarea) {
                    textarea.placeholder = internal
                        ? 'Write a note only your team can see…'
                        : 'Write a reply — the requester gets it by email…';
                }
            }

            radios.forEach(function (r) {
                r.addEventListener('change', sync);
            });
            sync();
        });

        // Dialogs that should open straight away (e.g. after a validation error).
        qsa('dialog[data-open-on-load]', root).forEach(function (dialog) {
            if (!dialog.open) {
                dialog.showModal();
            }
        });
    }

    /* ------------------------------------------------------------------ */
    /* Delegated buttons: dialogs, copy, toggles                           */
    /* ------------------------------------------------------------------ */

    document.addEventListener('click', function (event) {
        var opener = event.target.closest('[data-dialog-open]');
        if (opener) {
            var dialog = document.getElementById(opener.getAttribute('data-dialog-open'));
            if (dialog) {
                event.preventDefault();
                dialog.showModal();
                var first = qs('input:not([type=hidden]), textarea, select', dialog);
                if (first) {
                    first.focus();
                }
            }
            return;
        }

        var closer = event.target.closest('[data-dialog-close]');
        if (closer) {
            var parent = closer.closest('dialog');
            if (parent) {
                event.preventDefault();
                parent.close();
            }
            return;
        }

        // Click on the dialog backdrop closes it.
        if (event.target.matches('dialog.sheet')) {
            var rect = event.target.getBoundingClientRect();
            var inside = event.clientX >= rect.left && event.clientX <= rect.right
                && event.clientY >= rect.top && event.clientY <= rect.bottom;
            if (!inside) {
                event.target.close();
            }
            return;
        }

        var copy = event.target.closest('[data-copy]');
        if (copy) {
            event.preventDefault();
            var text = copy.getAttribute('data-copy');
            var done = function () {
                toast(copy.getAttribute('data-copy-message') || 'Copied to clipboard');
            };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(done, function () {
                    fallbackCopy(text);
                    done();
                });
            } else {
                fallbackCopy(text);
                done();
            }
            return;
        }

        var toggle = event.target.closest('[data-toggle-target]');
        if (toggle) {
            var target = document.getElementById(toggle.getAttribute('data-toggle-target'));
            if (target) {
                event.preventDefault();
                target.hidden = !target.hidden;
                toggle.setAttribute('aria-expanded', target.hidden ? 'false' : 'true');
                if (!target.hidden) {
                    var field = qs('input:not([type=hidden]), select, textarea', target);
                    if (field) {
                        field.focus();
                    }
                }
            }
        }
    });

    function fallbackCopy(text) {
        var area = document.createElement('textarea');
        area.value = text;
        area.setAttribute('readonly', '');
        area.className = 'visually-hidden';
        body.appendChild(area);
        area.select();
        try {
            document.execCommand('copy');
        } catch (e) {
            /* ignore */
        }
        area.remove();
    }

    /* ------------------------------------------------------------------ */
    /* Shell: mobile navigation, user menu, keyboard shortcuts             */
    /* ------------------------------------------------------------------ */

    var navToggle = qs('[data-nav-toggle]');
    var scrim = qs('[data-nav-scrim]');
    var userMenu = qs('.user-menu');

    function setNav(open) {
        body.classList.toggle('nav-open', open);
        if (navToggle) {
            navToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
    }

    if (navToggle) {
        navToggle.addEventListener('click', function () {
            setNav(!body.classList.contains('nav-open'));
        });
    }

    if (scrim) {
        scrim.addEventListener('click', function () {
            setNav(false);
        });
    }

    document.addEventListener('click', function (event) {
        if (userMenu && userMenu.open && !userMenu.contains(event.target)) {
            userMenu.open = false;
        }
        if (event.target.closest('.user-menu-panel a')) {
            userMenu.open = false;
        }
    });

    function isTyping(el) {
        return el && (el.isContentEditable || el.matches('input, textarea, select'));
    }

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            setNav(false);
            if (userMenu) {
                userMenu.open = false;
            }
            return;
        }

        if (event.ctrlKey || event.metaKey || event.altKey || isTyping(document.activeElement) || qs('dialog[open]')) {
            return;
        }

        if (event.key === '/') {
            var search = qs('[data-search-shortcut]') || qs('#top-search');
            if (search) {
                event.preventDefault();
                search.focus();
                search.select();
            }
            return;
        }

        if (event.key === '?') {
            var help = document.getElementById('shortcut-help');
            if (help) {
                event.preventDefault();
                help.showModal();
            }
            return;
        }

        var target = qs('[data-shortcut="' + event.key.toLowerCase() + '"]');
        if (target) {
            event.preventDefault();
            target.click();
        }
    });

    enhance(document);
})();
