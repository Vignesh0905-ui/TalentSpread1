/* TalentSpread public pages — reusable Login Required popup and card effects */
(function () {
    'use strict';

    var MODAL_MESSAGES = {
        save: 'Saving projects is coming soon. This feature is not available yet.',
        apply: {
            talent: 'Applications are coming soon. This feature is not available yet.',
            company: 'Only talent accounts can apply for projects. Applications are coming soon.'
        },
        hire: {
            company: 'Hiring is coming soon. This feature is not available yet.',
            talent: 'Only company accounts can hire talent. Hiring is coming soon.'
        },
        contact: {
            company: 'Direct contact is coming soon. This feature is not available yet.',
            talent: 'Only company accounts can contact talent. Direct contact is coming soon.'
        }
    };

    var MODAL_REASON_BY_ACTION = {
        explore_projects: 'Sign up or log in to explore projects and discover talents.',
        explore_talents: 'Sign up or log in to explore projects and discover talents.',
        apply: 'Please login or create an account to apply for this project.',
        save: 'Please login or create an account to save this project.',
        hire: 'Please login or create an account to hire talent.',
        contact: 'Please login or create an account to contact this creator.'
    };

    var DEFAULT_MODAL_TITLE = 'Login Required';
    var DEFAULT_MODAL_REASON = 'Please login or create an account to continue.';

    function sanitizeNextPath(raw) {
        if (!raw || typeof raw !== 'string') {
            return '';
        }
        var trimmed = raw.trim();
        if (trimmed === '' || trimmed.length > 512) {
            return '';
        }
        if (/^(https?:)?\/\//i.test(trimmed) || trimmed.indexOf('..') !== -1 || trimmed.indexOf('\\') !== -1 || trimmed.indexOf(':') !== -1) {
            return '';
        }
        var parts = trimmed.split('?');
        var page = parts[0];
        var query = parts.length > 1 ? '?' + parts.slice(1).join('?') : '';
        var allowed = ['index.php', 'projects.php', 'project.php', 'talents.php', 'talent.php'];

        if (allowed.indexOf(page) === -1) {
            return '';
        }

        if ((page === 'project.php' || page === 'talent.php') && !/^\?id=[0-9]+$/.test(query)) {
            return page === 'project.php' ? 'projects.php' : 'talents.php';
        }

        return page + query;
    }

    function buildSafeReturnPath(trigger) {
        var explicit = trigger ? trigger.getAttribute('data-next') : '';
        if (explicit) {
            return sanitizeNextPath(explicit);
        }

        var path = (window.location.pathname || '').split('/').pop() || 'index.php';
        var search = window.location.search || '';
        return sanitizeNextPath(path + search);
    }

    function initIcons() {
        if (window.lucide && typeof window.lucide.createIcons === 'function') {
            window.lucide.createIcons();
        }
    }

    function initAuthAmbient() {
        var body = document.body;

        if (!body || !body.classList.contains('auth-body')) {
            return;
        }

        var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        var finePointer = window.matchMedia && window.matchMedia('(hover: hover) and (pointer: fine)').matches;

        if (reduced || !finePointer) {
            return;
        }

        var ambient = document.querySelector('.auth-ambient');

        if (!ambient) {
            ambient = document.createElement('div');
            ambient.className = 'auth-ambient';
            ambient.setAttribute('aria-hidden', 'true');
            body.insertBefore(ambient, body.firstChild);
        }

        var rafId = null;
        var targetX = window.innerWidth * 0.5;
        var targetY = window.innerHeight * 0.4;

        function applyPosition() {
            body.style.setProperty('--auth-x', targetX.toFixed(1) + 'px');
            body.style.setProperty('--auth-y', targetY.toFixed(1) + 'px');
            body.style.setProperty('--auth-glow-opacity', '1');
            rafId = null;
        }

        document.addEventListener('pointermove', function (event) {
            if (event.pointerType === 'touch') {
                return;
            }
            targetX = event.clientX;
            targetY = event.clientY;
            if (rafId === null) {
                rafId = window.requestAnimationFrame(applyPosition);
            }
        }, { passive: true });

        document.addEventListener('pointerleave', function () {
            body.style.setProperty('--auth-glow-opacity', '0');
        }, { passive: true });
    }

    function decorateLightCards() {
        var cards = document.querySelectorAll('.light-card');

        cards.forEach(function (card) {
            if (!card.querySelector(':scope > .light-glass-sheen')) {
                var sheen = document.createElement('span');
                sheen.className = 'light-glass-sheen';
                sheen.setAttribute('aria-hidden', 'true');
                card.appendChild(sheen);
            }

            if (!card.querySelector(':scope > .light-border-beam')) {
                var beam = document.createElement('span');
                beam.className = 'light-border-beam';
                beam.setAttribute('aria-hidden', 'true');
                card.appendChild(beam);
            }

            card.addEventListener('pointermove', function (event) {
                var rect = card.getBoundingClientRect();
                if (!rect.width || !rect.height) {
                    return;
                }
                card.style.setProperty('--spot-x', (event.clientX - rect.left) + 'px');
                card.style.setProperty('--spot-y', (event.clientY - rect.top) + 'px');
            }, { passive: true });

            card.addEventListener('pointerleave', function () {
                card.style.setProperty('--spot-x', '50%');
                card.style.setProperty('--spot-y', '50%');
            });
        });
    }

    function getActionMessage(action, role) {
        if (action === 'save') {
            return MODAL_MESSAGES.save;
        }

        var byRole = MODAL_MESSAGES[action];

        if (byRole && Object.prototype.hasOwnProperty.call(byRole, role)) {
            return byRole[role];
        }

        return 'This feature is not available yet.';
    }

    function showActionNotice(trigger) {
        var action = trigger.getAttribute('data-action') || '';
        var role = document.body.getAttribute('data-auth-role') || '';
        var message = getActionMessage(action, role);
        var scope = trigger.closest('[data-action-scope]') || trigger.parentElement;

        if (!scope) {
            return;
        }

        var notice = scope.querySelector('[data-action-notice]');

        if (!notice) {
            notice = document.createElement('div');
            notice.className = 'public-action-notice';
            notice.setAttribute('data-action-notice', '');
            notice.setAttribute('role', 'status');
            notice.setAttribute('aria-live', 'polite');
            notice.hidden = true;
            scope.appendChild(notice);
        }

        notice.textContent = message;
        notice.hidden = false;
    }

    function initModal() {
        var modal = document.getElementById('loginRequiredModal');

        if (!modal) {
            return;
        }

        var dialog = modal.querySelector('.public-modal-dialog');
        var title = modal.querySelector('#loginRequiredTitle');
        var desc = modal.querySelector('#loginRequiredDesc');
        var loginLink = modal.querySelector('a[href^="auth/login.php"]');
        var signupLink = modal.querySelector('a[href^="auth/signup.php"]');
        var actionsWrap = loginLink ? loginLink.parentElement : null;
        var lastFocused = null;

        function isOpen() {
            return !modal.hidden;
        }

        function getFocusable() {
            if (!dialog) {
                return [];
            }

            return Array.prototype.slice.call(
                dialog.querySelectorAll('a[href], button:not([disabled]), [tabindex]:not([tabindex="-1"])')
            ).filter(function (element) {
                return element.offsetParent !== null;
            });
        }

        function applyActionOrder(isExploreAction) {
            if (!loginLink || !signupLink || !actionsWrap) {
                return;
            }

            if (isExploreAction) {
                signupLink.classList.remove('btn-surface');
                signupLink.classList.add('btn-violet');
                loginLink.classList.remove('btn-violet');
                loginLink.classList.add('btn-surface');
                actionsWrap.insertBefore(signupLink, loginLink);
            } else {
                loginLink.classList.remove('btn-surface');
                loginLink.classList.add('btn-violet');
                signupLink.classList.remove('btn-violet');
                signupLink.classList.add('btn-surface');
                actionsWrap.insertBefore(loginLink, signupLink);
            }
        }

        function openModal(trigger) {
            lastFocused = trigger || document.activeElement;
            var action = trigger ? (trigger.getAttribute('data-action') || '') : '';
            var isExplore = action === 'explore_projects' || action === 'explore_talents';

            if (title) {
                title.textContent = isExplore ? 'Join TalentSpread' : DEFAULT_MODAL_TITLE;
            }
            if (desc) {
                desc.textContent = MODAL_REASON_BY_ACTION[action] || DEFAULT_MODAL_REASON;
            }

            applyActionOrder(isExplore);

            var nextPath = isExplore ? '' : buildSafeReturnPath(trigger);
            var nextQuery = nextPath ? '?next=' + encodeURIComponent(nextPath) : '';

            if (loginLink) {
                loginLink.setAttribute('href', 'auth/login.php' + nextQuery);
            }
            if (signupLink) {
                signupLink.setAttribute('href', 'auth/signup.php' + nextQuery);
            }

            modal.hidden = false;
            modal.setAttribute('aria-hidden', 'false');
            document.body.classList.add('public-modal-open');

            if (dialog) {
                dialog.focus({ preventScroll: true });
            }
        }

        function closeModal() {
            if (!isOpen()) {
                return;
            }

            modal.hidden = true;
            modal.setAttribute('aria-hidden', 'true');
            document.body.classList.remove('public-modal-open');

            if (lastFocused && typeof lastFocused.focus === 'function') {
                lastFocused.focus({ preventScroll: true });
            }

            lastFocused = null;
        }

        modal.addEventListener('click', function (event) {
            if (event.target.closest('[data-modal-close]')) {
                event.preventDefault();
                closeModal();
            }
        });

        document.addEventListener('keydown', function (event) {
            if (!isOpen()) {
                return;
            }

            if (event.key === 'Escape') {
                event.preventDefault();
                closeModal();
                return;
            }

            if (event.key === 'Tab') {
                var focusable = getFocusable();

                if (!focusable.length) {
                    event.preventDefault();
                    if (dialog) {
                        dialog.focus();
                    }
                    return;
                }

                var first = focusable[0];
                var last = focusable[focusable.length - 1];

                if (event.shiftKey) {
                    if (document.activeElement === first || document.activeElement === dialog) {
                        event.preventDefault();
                        last.focus();
                    }
                } else if (document.activeElement === last) {
                    event.preventDefault();
                    first.focus();
                }
            }
        });

        document.addEventListener('click', function (event) {
            var trigger = event.target.closest('[data-auth-required]');

            if (!trigger) {
                return;
            }

            var isAuthenticated = document.body.getAttribute('data-authenticated') === '1';

            if (!isAuthenticated) {
                event.preventDefault();
                openModal(trigger);
                return;
            }

            /* Authenticated: allow direct navigation for Explore links; show coming-soon notice for placeholder actions */
            if (trigger.getAttribute('data-auth-navigate') === '1') {
                return;
            }

            event.preventDefault();
            showActionNotice(trigger);
        });
    }

    var THEME_KEY = 'talentspread_theme';

    function getCurrentTheme() {
        var attr = document.documentElement.getAttribute('data-theme');
        if (attr === 'light' || attr === 'dark') {
            return attr;
        }
        try {
            var stored = window.localStorage.getItem(THEME_KEY);
            return (stored === 'light' || stored === 'dark') ? stored : 'dark';
        } catch (err) {
            return 'dark';
        }
    }

    function applyTheme(theme, persist) {
        var next = (theme === 'light') ? 'light' : 'dark';
        var root = document.documentElement;
        root.setAttribute('data-theme', next);
        root.setAttribute('data-bs-theme', next);

        var meta = document.querySelector('meta[name="theme-color"]');
        if (meta) {
            meta.setAttribute('content', next === 'light' ? '#ffffff' : '#07080a');
        }

        var label = next === 'light' ? 'Switch to dark mode' : 'Switch to light mode';
        var textLabel = next === 'light' ? 'Dark Mode' : 'Light Mode';
        document.querySelectorAll('[data-theme-toggle]').forEach(function (btn) {
            btn.setAttribute('aria-label', label);
            btn.setAttribute('title', label);
            btn.setAttribute('aria-pressed', next === 'light' ? 'true' : 'false');
            var span = btn.querySelector('.ts-theme-label');
            if (span) {
                span.textContent = textLabel;
            }
        });

        if (persist) {
            try {
                window.localStorage.setItem(THEME_KEY, next);
            } catch (err) {
                /* ignore storage errors */
            }
        }
    }

    function initThemeToggle() {
        applyTheme(getCurrentTheme(), false);

        document.querySelectorAll('[data-theme-toggle]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                applyTheme(getCurrentTheme() === 'light' ? 'dark' : 'light', true);
            });
        });

        window.addEventListener('storage', function (event) {
            if (event.key === THEME_KEY) {
                var val = (event.newValue === 'light') ? 'light' : 'dark';
                applyTheme(val, false);
            }
        });
    }

    function init() {
        initThemeToggle();
        initIcons();
        initAuthAmbient();
        decorateLightCards();
        initModal();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
