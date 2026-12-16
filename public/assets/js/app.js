/* Gemeinsame Funktionen: Theme-Umschaltung, Bestätigungen, Farbfelder. */
(function () {
    'use strict';

    var STORAGE_KEY = 'intranet.theme';
    var COOKIE_NAME = 'intranet_theme';
    var MODES = ['auto', 'light', 'dark'];
    var LABELS = {
        auto: 'Design: automatisch',
        light: 'Design: hell',
        dark: 'Design: dunkel'
    };
    var ANNOUNCEMENT_STORAGE_KEY = 'intranet.announcement.dismissed';

    function readMode() {
        try {
            var stored = window.localStorage.getItem(STORAGE_KEY);
            return MODES.indexOf(stored) === -1 ? 'light' : stored;
        } catch (error) {
            return 'light';
        }
    }

    function applyMode(mode) {
        document.documentElement.setAttribute('data-theme', mode);
        storeCookie(mode);

        var toggles = document.querySelectorAll('[data-theme-toggle]');
        for (var i = 0; i < toggles.length; i++) {
            var label = toggles[i].querySelector('.theme-toggle__label');
            if (label) {
                label.textContent = LABELS[mode];
            }
            toggles[i].setAttribute('title', LABELS[mode]);
        }
    }

    // KLINQ ist ein eigenes Dokument ohne data-theme und liest das Design
    // deshalb als Cookie (siehe /klinq-design.css).
    function storeCookie(mode) {
        try {
            var secure = window.location.protocol === 'https:' ? '; Secure' : '';
            document.cookie = COOKIE_NAME + '=' + encodeURIComponent(mode)
                + '; path=/; max-age=31536000; SameSite=Lax' + secure;
        } catch (error) {
            /* Ohne Cookie gilt in KLINQ das helle Standarddesign. */
        }
    }

    function storeMode(mode) {
        try {
            window.localStorage.setItem(STORAGE_KEY, mode);
        } catch (error) {
            /* Speichern ist optional. */
        }
    }

    function initTheme() {
        var mode = readMode();
        applyMode(mode);

        document.addEventListener('click', function (event) {
            var toggle = event.target.closest('[data-theme-toggle]');
            if (!toggle) {
                return;
            }

            var next = MODES[(MODES.indexOf(readMode()) + 1) % MODES.length];
            storeMode(next);
            applyMode(next);
        });
    }

    function initConfirmations() {
        document.addEventListener('submit', function (event) {
            var form = event.target;
            if (!(form instanceof HTMLFormElement)) {
                return;
            }

            var message = form.getAttribute('data-confirm');
            if (message && !window.confirm(message)) {
                event.preventDefault();
            }
        });
    }

    function initColorFields() {
        var pickers = document.querySelectorAll('input[type="color"][data-color-sync]');

        Array.prototype.forEach.call(pickers, function (picker) {
            var mirror = document.getElementById(picker.getAttribute('data-color-sync'));
            if (!mirror) {
                return;
            }

            picker.addEventListener('input', function () {
                mirror.value = picker.value;
            });

            mirror.addEventListener('input', function () {
                if (/^#[0-9a-fA-F]{6}$/.test(mirror.value)) {
                    picker.value = mirror.value;
                }
            });
        });
    }

    // Kopiert einen Text (z. B. eine E-Mail-Adresse der wichtigen Links).
    // Ohne Clipboard-API (Intranet ueber http) uebernimmt das ein Hilfsfeld.
    function copyText(text, onDone, onFailed) {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(onDone, function () {
                legacyCopyText(text, onDone, onFailed);
            });
            return;
        }

        legacyCopyText(text, onDone, onFailed);
    }

    function legacyCopyText(text, onDone, onFailed) {
        var field = document.createElement('textarea');
        field.value = text;
        field.setAttribute('readonly', 'readonly');
        field.style.position = 'fixed';
        field.style.top = '-1000px';
        field.style.opacity = '0';
        document.body.appendChild(field);

        var copied = false;
        try {
            field.select();
            field.setSelectionRange(0, text.length);
            copied = document.execCommand('copy');
        } catch (error) {
            copied = false;
        }

        document.body.removeChild(field);

        if (copied) {
            onDone();
        } else if (onFailed) {
            onFailed();
        }
    }

    function initCopyButtons() {
        var buttons = document.querySelectorAll('[data-copy-text]');

        Array.prototype.forEach.call(buttons, function (button) {
            var text = button.getAttribute('data-copy-text') || '';
            if (text === '') {
                return;
            }

            var label = button.getAttribute('aria-label') || 'Kopieren';
            var title = button.getAttribute('title') || label;
            var timer = null;

            function reset() {
                timer = null;
                button.classList.remove('is-copied', 'is-copy-failed');
                button.setAttribute('aria-label', label);
                button.setAttribute('title', title);
            }

            function show(state, message) {
                if (timer !== null) {
                    window.clearTimeout(timer);
                }

                button.classList.remove('is-copied', 'is-copy-failed');
                button.classList.add(state);
                button.setAttribute('aria-label', message);
                button.setAttribute('title', message);
                timer = window.setTimeout(reset, 2000);
            }

            // Ohne JavaScript bleibt die Schaltflaeche verborgen.
            button.hidden = false;

            button.addEventListener('click', function () {
                copyText(text, function () {
                    show('is-copied', 'Kopiert');
                }, function () {
                    show('is-copy-failed', 'Kopieren nicht möglich');
                });
            });
        });
    }

    function announcementStore() {
        try {
            return window.localStorage;
        } catch (error) {
            return null;
        }
    }

    function announcementDismissedTokens() {
        var store = announcementStore();
        if (!store) {
            return {};
        }

        var raw = store.getItem(ANNOUNCEMENT_STORAGE_KEY);
        if (!raw) {
            return {};
        }

        // Neues Format: JSON-Array von Token. Altes Format: einzelnes Token.
        if (raw.charAt(0) === '[') {
            try {
                var tokens = JSON.parse(raw);
                var map = {};
                if (Array.isArray(tokens)) {
                    tokens.forEach(function (token) {
                        map[token] = true;
                    });
                }
                return map;
            } catch (error) {
                return {};
            }
        }

        var legacy = {};
        legacy[raw] = true;
        return legacy;
    }

    function announcementStoreDismissed(token) {
        var store = announcementStore();
        if (!store) {
            return;
        }

        var tokens = Object.keys(announcementDismissedTokens());
        if (tokens.indexOf(token) === -1) {
            tokens.push(token);
        }

        try {
            store.setItem(ANNOUNCEMENT_STORAGE_KEY, JSON.stringify(tokens));
        } catch (error) {
            /* Speichern ist optional. */
        }
    }

    function initAnnouncements() {
        var overlay = document.querySelector('[data-announcement-overlay]');
        if (!overlay) {
            return;
        }

        var contentBox = overlay.querySelector('[data-announcement-content]');
        var dismissButton = overlay.querySelector('[data-announcement-dismiss]');
        var templates = document.querySelectorAll('.announcement-template');
        var menuItems = document.querySelectorAll('[data-announcement-open]');
        var lastTrigger = null;

        function templateFor(id) {
            for (var i = 0; i < templates.length; i++) {
                if (templates[i].getAttribute('data-announcement-id') === String(id)) {
                    return templates[i];
                }
            }
            return null;
        }

        function open(id, version) {
            var template = templateFor(id);
            if (!template || !contentBox) {
                return;
            }

            contentBox.textContent = '';
            var clone = template.content.cloneNode(true);
            var title = clone.querySelector('.announcement-overlay__title');
            if (title) {
                title.id = 'announcement-overlay-title';
            }
            contentBox.appendChild(clone);

            overlay.setAttribute('data-announcement-id', String(id));
            overlay.setAttribute('data-announcement-version', version || '');
            overlay.hidden = false;
            document.body.classList.add('has-announcement-overlay');

            if (dismissButton) {
                dismissButton.focus();
            }
        }

        function close() {
            overlay.hidden = true;
            document.body.classList.remove('has-announcement-overlay');
            if (lastTrigger) {
                lastTrigger.focus();
                lastTrigger = null;
            }
        }

        if (dismissButton) {
            dismissButton.addEventListener('click', function () {
                var id = overlay.getAttribute('data-announcement-id') || '';
                var version = overlay.getAttribute('data-announcement-version') || '';
                if (id !== '') {
                    announcementStoreDismissed(id + ':' + version);
                }
                close();
            });
        }

        Array.prototype.forEach.call(menuItems, function (item) {
            item.addEventListener('click', function () {
                var id = item.getAttribute('data-announcement-id');
                var template = templateFor(id);
                var version = template ? (template.getAttribute('data-announcement-version') || '') : '';
                lastTrigger = item;
                open(id, version);
            });
        });

        // Aktive Mitteilung beim Oeffnen der Landingpage als Overlay anzeigen.
        if (document.body.getAttribute('data-page') === 'home') {
            for (var i = 0; i < menuItems.length; i++) {
                var id = menuItems[i].getAttribute('data-announcement-id');
                var template = templateFor(id);
                var version = template ? (template.getAttribute('data-announcement-version') || '') : '';
                var token = id + ':' + version;

                if (!announcementDismissedTokens()[token]) {
                    open(id, version);
                    break;
                }
            }
        }
    }

    function initAnnouncementMenu() {
        var menus = document.querySelectorAll('[data-announcement-menu]');
        if (menus.length === 0) {
            return;
        }

        function closeAll() {
            Array.prototype.forEach.call(menus, function (menu) {
                menu.removeAttribute('open');
            });
        }

        // ESC klappt das aufgeklappte Mitteilungen-Menü ein.
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' || event.key === 'Esc') {
                closeAll();
            }
        });

        // Klick in einen freien Bereich klappt das Menü ein.
        document.addEventListener('click', function (event) {
            for (var i = 0; i < menus.length; i++) {
                if (menus[i].contains(event.target)) {
                    return;
                }
            }
            closeAll();
        });
    }

    // Burgermenü der Kopfzeile (nur unterhalb von 1100px sichtbar).
    function initNavToggle() {
        var toggle = document.querySelector('[data-nav-toggle]');
        var nav = document.querySelector('[data-site-nav]');
        if (!toggle || !nav) {
            return;
        }

        function setOpen(open) {
            nav.classList.toggle('is-open', open);
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        }

        toggle.addEventListener('click', function () {
            setOpen(!nav.classList.contains('is-open'));
        });

        document.addEventListener('keydown', function (event) {
            if ((event.key === 'Escape' || event.key === 'Esc') && nav.classList.contains('is-open')) {
                setOpen(false);
                toggle.focus();
            }
        });

        document.addEventListener('click', function (event) {
            if (!nav.contains(event.target) && !toggle.contains(event.target)) {
                setOpen(false);
            }
        });

        if (window.matchMedia) {
            var desktop = window.matchMedia('(min-width: 1100px)');
            var onChange = function (event) {
                if (event.matches) {
                    setOpen(false);
                }
            };
            if (desktop.addEventListener) {
                desktop.addEventListener('change', onChange);
            } else if (desktop.addListener) {
                desktop.addListener(onChange);
            }
        }
    }

    function initAdLogin() {
        var overlay = document.querySelector('[data-ad-login-overlay]');
        if (!overlay) {
            return;
        }

        var triggers = document.querySelectorAll('[data-ad-login-open]');
        var form = overlay.querySelector('[data-ad-login-form]');
        var sourceSelect = overlay.querySelector('#ad-login-source');
        var usernameInput = overlay.querySelector('#ad-login-username');
        var passwordInput = overlay.querySelector('#ad-login-password');
        var errorEl = overlay.querySelector('[data-ad-login-error]');
        var submitBtn = overlay.querySelector('[data-ad-login-submit]');
        var logoutBtn = overlay.querySelector('[data-ad-login-logout]');
        var cancelBtns = overlay.querySelectorAll('[data-ad-login-cancel]');
        var csrfMeta = document.querySelector('meta[name="csrf-token"]');
        var lastTrigger = null;
        var busy = false;
        var defaultSubmitLabel = submitBtn ? submitBtn.textContent : 'Anmelden';

        function csrfToken() {
            return csrfMeta ? (csrfMeta.getAttribute('content') || '') : '';
        }

        function setError(message) {
            if (!errorEl) {
                return;
            }
            if (message) {
                errorEl.textContent = message;
                errorEl.hidden = false;
            } else {
                errorEl.textContent = '';
                errorEl.hidden = true;
            }
        }

        function setBusy(state, submitLabel) {
            busy = state;
            if (submitBtn) {
                submitBtn.disabled = state;
                submitBtn.textContent = state && submitLabel ? submitLabel : defaultSubmitLabel;
            }
            if (logoutBtn) {
                logoutBtn.disabled = state;
            }
            Array.prototype.forEach.call(cancelBtns, function (btn) {
                btn.disabled = state;
            });
        }

        function open(trigger) {
            lastTrigger = trigger || null;
            setError('');
            if (passwordInput) {
                passwordInput.value = '';
            }
            overlay.hidden = false;
            document.body.classList.add('has-announcement-overlay');
            if (usernameInput) {
                usernameInput.focus();
            } else if (cancelBtns.length > 0) {
                cancelBtns[0].focus();
            }
        }

        function close() {
            if (busy) {
                return;
            }
            overlay.hidden = true;
            document.body.classList.remove('has-announcement-overlay');
            setError('');
            if (passwordInput) {
                passwordInput.value = '';
            }
            if (lastTrigger) {
                lastTrigger.focus();
                lastTrigger = null;
            }
        }

        Array.prototype.forEach.call(triggers, function (trigger) {
            trigger.addEventListener('click', function (event) {
                event.preventDefault();
                open(trigger);
            });
        });

        Array.prototype.forEach.call(cancelBtns, function (btn) {
            btn.addEventListener('click', function () {
                close();
            });
        });

        overlay.addEventListener('click', function (event) {
            if (event.target === overlay) {
                close();
            }
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && !overlay.hidden) {
                event.preventDefault();
                close();
            }
        });

        if (form) {
            form.addEventListener('submit', function (event) {
                event.preventDefault();
                if (busy) {
                    return;
                }

                var username = usernameInput ? usernameInput.value.trim() : '';
                var password = passwordInput ? passwordInput.value : '';
                if (!username || !password) {
                    setError('Bitte Benutzername und Passwort eingeben.');
                    if (!username && usernameInput) {
                        usernameInput.focus();
                    } else if (passwordInput) {
                        passwordInput.focus();
                    }
                    return;
                }

                setError('');
                setBusy(true, 'Anmelden …');

                var body = new URLSearchParams();
                body.set('_token', csrfToken());
                body.set('source_id', sourceSelect ? sourceSelect.value : '0');
                body.set('username', username);
                body.set('password', password);

                fetch('/api/sso/anmelden', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: body.toString()
                })
                    .then(function (response) {
                        return response.json().catch(function () {
                            return {};
                        }).then(function (data) {
                            return { ok: response.ok, data: data };
                        });
                    })
                    .then(function (result) {
                        if (result.ok && result.data && result.data.status === 'success') {
                            window.location.assign('/');
                            return;
                        }
                        setBusy(false);
                        setError((result.data && result.data.message) || 'Anmeldung fehlgeschlagen.');
                        if (passwordInput) {
                            passwordInput.value = '';
                            passwordInput.focus();
                        }
                    })
                    .catch(function () {
                        setBusy(false);
                        setError('Die Anmeldung konnte nicht durchgeführt werden. Bitte erneut versuchen.');
                    });
            });
        }

        if (logoutBtn) {
            logoutBtn.addEventListener('click', function () {
                if (busy) {
                    return;
                }

                setError('');
                setBusy(true);

                var body = new URLSearchParams();
                body.set('_token', csrfToken());

                fetch('/api/sso/abmelden', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: body.toString()
                })
                    .then(function (response) {
                        return response.json().catch(function () {
                            return {};
                        }).then(function (data) {
                            return { ok: response.ok, data: data };
                        });
                    })
                    .then(function (result) {
                        if (result.ok && result.data && result.data.status === 'success') {
                            window.location.assign('/');
                            return;
                        }
                        setBusy(false);
                        setError((result.data && result.data.message) || 'Abmeldung fehlgeschlagen.');
                    })
                    .catch(function () {
                        setBusy(false);
                        setError('Die Abmeldung konnte nicht durchgeführt werden. Bitte erneut versuchen.');
                    });
            });
        }
    }

    // Theme sofort setzen, damit es keinen Farbsprung gibt.
    applyMode(readMode());

    document.addEventListener('DOMContentLoaded', function () {
        initTheme();
        initConfirmations();
        initColorFields();
        initCopyButtons();
        initAnnouncements();
        initAnnouncementMenu();
        initNavToggle();
        initAdLogin();
    });
})();
