/* =========================================================================
   Asterisk Panel — front-end behaviour
   Vanilla JS, no dependencies. Handles: sidebar, dropdowns, flash dismissal,
   modal open/close, confirm-on-delete, copy-to-clipboard, dynamic form rows,
   and live search filtering.
   ========================================================================= */
(function () {
    'use strict';

    // ---- Sidebar toggle (mobile) ----------------------------------------
    var shell = document.querySelector('.app-shell');
    var toggle = document.getElementById('sidebarToggle');
    if (toggle && shell) {
        toggle.addEventListener('click', function () {
            shell.classList.toggle('sidebar-open');
        });
        // Close the drawer when clicking the main area on small screens.
        document.addEventListener('click', function (e) {
            if (!shell.classList.contains('sidebar-open')) return;
            var sidebar = document.getElementById('sidebar');
            if ((sidebar && sidebar.contains(e.target)) || toggle.contains(e.target)) return;
            shell.classList.remove('sidebar-open');
        });
    }

    // ---- User dropdown ---------------------------------------------------
    var userBtn = document.getElementById('userMenuBtn');
    var userMenu = document.getElementById('userMenu');
    if (userBtn && userMenu) {
        userBtn.addEventListener('click', function (e) {
            e.stopPropagation();
            var open = !userMenu.hidden;
            userMenu.hidden = open;
            userBtn.setAttribute('aria-expanded', String(!open));
        });
        document.addEventListener('click', function (e) {
            if (userMenu.hidden) return;
            if (userMenu.contains(e.target) || userBtn.contains(e.target)) return;
            userMenu.hidden = true;
            userBtn.setAttribute('aria-expanded', 'false');
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && !userMenu.hidden) {
                userMenu.hidden = true;
                userBtn.setAttribute('aria-expanded', 'false');
            }
        });
    }

    // ---- Flash auto-dismiss ----------------------------------------------
    document.querySelectorAll('[data-flash]').forEach(function (el) {
        var close = el.querySelector('.flash-close');
        if (close) {
            close.addEventListener('click', function () { el.remove(); });
        }
        // Errors stay put; success/info fade after a few seconds.
        if (el.classList.contains('flash-success') || el.classList.contains('flash-info')) {
            setTimeout(function () {
                el.style.transition = 'opacity .35s, transform .35s';
                el.style.opacity = '0';
                el.style.transform = 'translateY(-6px)';
                setTimeout(function () { el.remove(); }, 380);
            }, 4200);
        }
    });

    // ---- Confirm dangerous actions ---------------------------------------
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!(form instanceof HTMLFormElement)) return;
        if (form.dataset.confirm) {
            if (!window.confirm(form.dataset.confirm)) {
                e.preventDefault();
            }
        }
    });

    // Also support data-confirm on plain buttons that submit a form.
    document.querySelectorAll('[data-confirm-btn]').forEach(function (btn) {
        btn.addEventListener('click', function (e) {
            if (!window.confirm(btn.getAttribute('data-confirm-btn'))) {
                e.preventDefault();
            }
        });
    });

    // ---- Bulk-select rows (checkbox column + select-all) ------------------
    var bulkSync = function () {
        var boxes = document.querySelectorAll('.cdr-check');
        var submit = document.querySelector('[data-bulk-submit]');
        if (!boxes.length || !submit) return;
        var checked = document.querySelectorAll('.cdr-check:checked').length;
        submit.disabled = checked === 0;
        submit.textContent = checked ? 'Delete selected (' + checked + ')' : 'Delete selected';
        var master = document.querySelector('[data-select-all]');
        if (master) {
            master.checked = checked === boxes.length;
            master.indeterminate = checked > 0 && checked < boxes.length;
        }
    };
    document.addEventListener('change', function (e) {
        if (e.target && e.target.matches && e.target.matches('[data-select-all]')) {
            document.querySelectorAll('.cdr-check').forEach(function (cb) { cb.checked = e.target.checked; });
        }
        if (e.target && e.target.matches && e.target.matches('.cdr-check, [data-select-all]')) bulkSync();
    });
    bulkSync();

    // ---- Copy to clipboard ------------------------------------------------
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-copy]');
        if (!btn) return;
        e.preventDefault();

        var value = btn.getAttribute('data-copy');
        if (!value) {
            var src = document.getElementById(btn.getAttribute('data-copy-target') || '');
            value = src ? src.value : '';
        }

        var done = function () {
            var original = btn.innerHTML;
            btn.innerHTML = '✓ Copied';
            btn.classList.add('is-copied');
            setTimeout(function () {
                btn.innerHTML = original;
                btn.classList.remove('is-copied');
            }, 1600);
        };

        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(value).then(done).catch(fallback);
        } else {
            fallback();
        }

        function fallback() {
            var ta = document.createElement('textarea');
            ta.value = value;
            ta.style.position = 'fixed';
            ta.style.opacity = '0';
            document.body.appendChild(ta);
            ta.select();
            try { document.execCommand('copy'); done(); } catch (err) { /* no-op */ }
            document.body.removeChild(ta);
        }
    });

    // ---- Authenticated on-demand credential reveal -----------------------
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-secret-reveal], [data-password-toggle]');
        if (!btn) return;
        e.preventDefault();
        var target = document.getElementById(btn.getAttribute('data-secret-target') || '');
        if (!target) return;
        if (btn.dataset.secretLoaded === '1') {
            var showing = target.type === 'text';
            target.type = showing ? 'password' : 'text';
            btn.setAttribute('aria-label', showing ? 'Show password' : 'Hide password');
            btn.title = showing ? 'Show password' : 'Hide password';
            return;
        }
        var revealUrl = btn.getAttribute('data-secret-reveal');
        if (!revealUrl) {
            var showing = target.type === 'text';
            target.type = showing ? 'password' : 'text';
            btn.setAttribute('aria-label', showing ? 'Show password' : 'Hide password');
            btn.title = showing ? 'Show password' : 'Hide password';
            return;
        }
        var form = btn.closest('form');
        var token = form && form.querySelector('input[name="_token"]');
        btn.disabled = true;
        fetch(revealUrl, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'
            },
            cache: 'no-store',
            body: '_token=' + encodeURIComponent(token ? token.value : '')
        }).then(function (response) {
            return response.json().then(function (data) {
                if (!response.ok) throw new Error(data.error || 'Password could not be revealed.');
                return data;
            });
        }).then(function (data) {
            var autoLoad = btn.dataset.secretAutoload === '1';
            target.value = String(data.secret || '');
            target.type = autoLoad ? 'password' : 'text';
            btn.dataset.secretLoaded = '1';
            btn.setAttribute('aria-label', autoLoad ? 'Show password' : 'Hide password');
            btn.title = autoLoad ? 'Show password' : 'Hide password';
            delete btn.dataset.secretAutoload;
        }).catch(function (error) {
            window.alert(error.message || 'Password could not be revealed.');
        }).then(function () {
            btn.disabled = false;
        });
    });
    document.querySelectorAll('[data-secret-autoload]').forEach(function (button) { button.click(); });

    // ---- Live table filtering ---------------------------------------------
    var search = document.getElementById('globalSearch');
    if (search) {
        var searchResults = document.getElementById('globalSearchResults');
        var searchTimer = null;
        var searchRequest = null;
        var searchIndex = -1;
        var closeSearch = function () {
            if (!searchResults) return;
            searchResults.hidden = true;
            search.setAttribute('aria-expanded', 'false');
            searchIndex = -1;
        };
        var selectSearchResult = function (index) {
            if (!searchResults) return;
            var links = Array.from(searchResults.querySelectorAll('a'));
            if (!links.length) { searchIndex = -1; return; }
            searchIndex = (index + links.length) % links.length;
            links.forEach(function (link, i) {
                link.classList.toggle('is-active', i === searchIndex);
                link.setAttribute('aria-selected', String(i === searchIndex));
            });
            links[searchIndex].scrollIntoView({block: 'nearest'});
        };
        var renderSearch = function (rows) {
            if (!searchResults) return;
            searchResults.replaceChildren();
            if (!rows.length) {
                var empty = document.createElement('div'); empty.className = 'global-search-empty'; empty.textContent = 'No matching extensions, contacts, devices, trunks or settings';
                searchResults.appendChild(empty);
            } else {
                rows.forEach(function (row) {
                    var link = document.createElement('a'); link.href = String(row.url || '#'); link.setAttribute('role', 'option'); link.setAttribute('aria-selected', 'false');
                    var kind = document.createElement('span'); kind.textContent = String(row.kind || 'Result');
                    var text = document.createElement('div');
                    var title = document.createElement('strong'); title.textContent = String(row.title || '');
                    var meta = document.createElement('small'); meta.textContent = String(row.meta || '');
                    text.append(title, meta); link.append(kind, text); searchResults.appendChild(link);
                });
            }
            searchResults.hidden = false;
            search.setAttribute('aria-expanded', 'true');
            searchIndex = -1;
        };
        search.addEventListener('input', function () {
            window.clearTimeout(searchTimer);
            var q = search.value.trim();
            if (!q) { if (searchRequest) searchRequest.abort(); closeSearch(); return; }
            searchTimer = window.setTimeout(function () {
                if (searchRequest) searchRequest.abort();
                searchRequest = new AbortController();
                fetch('/search?q=' + encodeURIComponent(q), {headers: {Accept: 'application/json'}, cache: 'no-store', signal: searchRequest.signal})
                    .then(function (response) { if (!response.ok) throw new Error('Search failed'); return response.json(); })
                    .then(function (data) { if (search.value.trim() === q) renderSearch(Array.isArray(data.results) ? data.results : []); })
                    .catch(function (error) { if (error.name !== 'AbortError') closeSearch(); });
            }, 180);
        });
        search.addEventListener('keydown', function (e) {
            if (!searchResults || searchResults.hidden) return;
            var links = searchResults.querySelectorAll('a');
            if (e.key === 'ArrowDown') { e.preventDefault(); selectSearchResult(searchIndex + 1); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); selectSearchResult(searchIndex - 1); }
            else if (e.key === 'Enter' && links.length) { e.preventDefault(); (links[searchIndex >= 0 ? searchIndex : 0]).click(); }
            else if (e.key === 'Escape') { closeSearch(); }
        });
        document.addEventListener('click', function (e) {
            if (searchResults && !searchResults.contains(e.target) && e.target !== search) closeSearch();
        });
    }

    // Filter the current page's table as you type in an in-card search box.
    document.querySelectorAll('[data-filter-input]').forEach(function (input) {
        var targetSel = input.getAttribute('data-filter-input');
        input.addEventListener('input', function () {
            var term = input.value.toLowerCase().trim();
            document.querySelectorAll(targetSel + ' tbody tr').forEach(function (row) {
                row.style.display = row.textContent.toLowerCase().indexOf(term) !== -1 ? '' : 'none';
            });
        });
    });

    // ---- SIP transport state ----------------------------------------------
    document.querySelectorAll('[data-transport-toggle]').forEach(function (toggle) {
        var target = document.getElementById(toggle.getAttribute('data-transport-toggle'));
        if (!target) return;
        var field = target.closest('.field');
        var syncTransport = function () {
            var disabled = toggle.value === '0';
            target.disabled = disabled;
            target.setAttribute('aria-disabled', String(disabled));
            if (field) field.classList.toggle('transport-disabled', disabled);
        };
        toggle.addEventListener('change', syncTransport);
        syncTransport();

        // Disabled controls are not submitted by browsers. Re-enable the port
        // at submit time so switching a transport Off preserves its port -
        // except where the form wants Off to clear it (data-transport-clear).
        var form = toggle.closest('form');
        if (form) form.addEventListener('submit', function () {
            if (toggle.getAttribute('data-transport-clear') !== '1') target.disabled = false;
        });
    });

    // ---- Form instructions as accessible info tooltips ---------------------
    // Existing field hints remain in the DOM for translation and no-JS
    // fallback, but are presented beside their labels when JavaScript runs.
    var helpPopover = document.createElement('div');
    helpPopover.className = 'form-help-popover';
    helpPopover.id = 'formHelpPopover';
    helpPopover.setAttribute('role', 'tooltip');
    helpPopover.hidden = true;
    document.body.appendChild(helpPopover);
    var activeHelp = null;
    var helpPinned = false;

    function hideFieldHelp() {
        helpPopover.hidden = true;
        helpPopover.replaceChildren();
        if (activeHelp) activeHelp.setAttribute('aria-expanded', 'false');
        activeHelp = null;
        helpPinned = false;
    }

    function showFieldHelp(button, pinned) {
        var source = button._helpSource;
        if (!source) return;
        if (activeHelp && activeHelp !== button) activeHelp.setAttribute('aria-expanded', 'false');
        activeHelp = button;
        helpPinned = Boolean(pinned);
        helpPopover.replaceChildren();
        var copy = source.cloneNode(true);
        copy.hidden = false;
        copy.removeAttribute('id');
        while (copy.firstChild) helpPopover.appendChild(copy.firstChild);
        helpPopover.hidden = false;
        button.setAttribute('aria-expanded', 'true');

        var anchor = button.getBoundingClientRect();
        var box = helpPopover.getBoundingClientRect();
        var left = Math.max(12, Math.min(anchor.left + anchor.width / 2 - box.width / 2, window.innerWidth - box.width - 12));
        var top = anchor.top - box.height - 10;
        var below = top < 10;
        if (below) top = anchor.bottom + 10;
        helpPopover.classList.toggle('is-below', below);
        helpPopover.style.left = Math.round(left) + 'px';
        helpPopover.style.top = Math.round(top) + 'px';
    }

    function makeHelpButton(source) {
        source.dataset.helpReady = '1';
        source.hidden = true;
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'field-help-button';
        button.textContent = 'i';
        button.setAttribute('aria-label', 'Show field instructions');
        button.setAttribute('aria-describedby', helpPopover.id);
        button.setAttribute('aria-expanded', 'false');
        button._helpSource = source;
        button.addEventListener('mouseenter', function () { showFieldHelp(button, false); });
        button.addEventListener('mouseleave', function () { if (!helpPinned && document.activeElement !== button) hideFieldHelp(); });
        button.addEventListener('focus', function () { showFieldHelp(button, false); });
        button.addEventListener('blur', function () { if (!helpPinned) hideFieldHelp(); });
        button.addEventListener('click', function (event) {
            event.preventDefault();
            event.stopPropagation();
            if (activeHelp === button && helpPinned) hideFieldHelp();
            else showFieldHelp(button, true);
        });
        return button;
    }

    function enhanceFieldHelp(root) {
        var fields = [];
        if (root instanceof Element && root.matches('.field')) fields.push(root);
        if (root.querySelectorAll) fields = fields.concat(Array.from(root.querySelectorAll('.field')));
        fields.forEach(function (field) {
            if (field.dataset.helpEnhanced) return;
            var label = Array.from(field.children).find(function (child) { return child.tagName === 'LABEL'; });
            if (!label) return;
            var control = field.querySelector('input:not([type="hidden"]), select, textarea');
            var hint = Array.from(field.children).find(function (child) { return child.classList && child.classList.contains('hint'); });
            if (hint && (hint.id === 'announcementAudioStatus' || hint.matches('[role="status"], [aria-live]'))) hint = null;
            if (!hint && !(control && control.required)) return;

            var row = document.createElement('div');
            row.className = 'field-label-row';
            field.insertBefore(row, label);
            if (control && control.required) {
                var required = document.createElement('span');
                required.className = 'required-mark';
                required.textContent = '*';
                required.setAttribute('aria-hidden', 'true');
                row.appendChild(required);
            }
            row.appendChild(label);

            if (hint) {
                row.appendChild(makeHelpButton(hint));
            }
            field.dataset.helpEnhanced = '1';
        });
    }

    function enhanceCheckHelp(root) {
        var checks = [];
        if (root instanceof Element && root.matches('.check')) checks.push(root);
        if (root.querySelectorAll) checks = checks.concat(Array.from(root.querySelectorAll('.check')));
        checks.forEach(function (check) {
            if (check.dataset.helpEnhanced) return;
            var body = check.querySelector(':scope > .check-body');
            var title = body && body.querySelector(':scope > strong');
            var description = body && body.querySelector(':scope > span');
            if (!title || !description) return;
            var row = document.createElement('span');
            row.className = 'check-title-row';
            body.insertBefore(row, title);
            row.append(title, makeHelpButton(description));
            check.dataset.helpEnhanced = '1';
        });
    }

    enhanceFieldHelp(document);
    enhanceCheckHelp(document);
    new MutationObserver(function (mutations) {
        mutations.forEach(function (mutation) {
            mutation.addedNodes.forEach(function (node) {
                if (node.nodeType === Node.ELEMENT_NODE) {
                    enhanceFieldHelp(node);
                    enhanceCheckHelp(node);
                }
            });
        });
    }).observe(document.body, { childList: true, subtree: true });
    document.addEventListener('click', function (event) {
        if (helpPinned && !event.target.closest('.field-help-button') && !event.target.closest('.form-help-popover')) hideFieldHelp();
    });
    document.addEventListener('keydown', function (event) { if (event.key === 'Escape') hideFieldHelp(); });
    window.addEventListener('resize', hideFieldHelp);
    window.addEventListener('scroll', hideFieldHelp, true);
    document.addEventListener('panel:language', function () { if (activeHelp) showFieldHelp(activeHelp, helpPinned); });

    // ---- Modal open/close --------------------------------------------------
    document.addEventListener('click', function (e) {
        var opener = e.target.closest('[data-modal-open]');
        if (opener) {
            e.preventDefault();
            var m = document.getElementById(opener.getAttribute('data-modal-open'));
            if (m) { m.hidden = false; document.body.style.overflow = 'hidden'; }
            return;
        }

        // Close button or overlay click.
        var closer = e.target.closest('[data-modal-close]');
        if (closer) {
            var overlay = closer.closest('.modal-overlay');
            if (overlay) { overlay.hidden = true; document.body.style.overflow = ''; }
            return;
        }

        if (e.target.classList && e.target.classList.contains('modal-overlay')) {
            e.target.hidden = true;
            document.body.style.overflow = '';
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        document.querySelectorAll('.modal-overlay:not([hidden])').forEach(function (m) {
            m.hidden = true;
            document.body.style.overflow = '';
        });
    });

    // ---- Generate a random secret inline -----------------------------------
    document.querySelectorAll('[data-random-target]').forEach(function (btn) {
        btn.addEventListener('click', function (e) {
            e.preventDefault();
            var target = document.getElementById(btn.getAttribute('data-random-target'));
            if (!target) return;
            var len = parseInt(btn.getAttribute('data-random-length') || '14', 10);
            var alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
            var out = '';
            var buf = new Uint32Array(len);
            (window.crypto || window.msCrypto).getRandomValues(buf);
            for (var i = 0; i < len; i++) { out += alphabet[buf[i] % alphabet.length]; }
            target.value = out;
            target.dispatchEvent(new Event('input'));
        });
    });

    document.querySelectorAll('[data-random-pin]').forEach(function (btn) {
        btn.addEventListener('click', function (e) {
            e.preventDefault();
            var target = document.getElementById(btn.getAttribute('data-random-pin'));
            if (!target) return;
            var len = parseInt(btn.getAttribute('data-random-length') || '6', 10);
            var out = '';
            var buf = new Uint32Array(len);
            (window.crypto || window.msCrypto).getRandomValues(buf);
            for (var i = 0; i < len; i++) { out += String(buf[i] % 10); }
            target.value = out;
        });
    });

    // ---- Repeating form rows (IVR keys, ring group members) ----------------
    document.addEventListener('click', function (e) {
        var add = e.target.closest('[data-repeat-add]');
        if (!add) return;
        e.preventDefault();

        var list = document.querySelector(add.getAttribute('data-repeat-add'));
        if (!list) return;

        var template = list.getAttribute('data-repeat-template') || add.getAttribute('data-repeat-template');
        if (!template) return;

        var count = list.querySelectorAll('.repeat-row').length;
        var html = template.replace(/__INDEX__/g, String(count));

        var wrap = document.createElement('div');
        wrap.innerHTML = html.trim();
        var node = wrap.firstElementChild;

        // Provide a remove control for the freshly added row.
        node.querySelectorAll('[data-repeat-remove]').forEach(function (rm) {
            rm.addEventListener('click', function (ev) {
                ev.preventDefault();
                node.remove();
            });
        });

        list.appendChild(node);
        var firstInput = node.querySelector('input, select');
        if (firstInput) firstInput.focus();
    });

    // Wire up remove buttons already present on page load.
    document.querySelectorAll('[data-repeat-remove]').forEach(function (rm) {
        rm.addEventListener('click', function (e) {
            e.preventDefault();
            var row = rm.closest('.repeat-row');
            if (row) row.remove();
        });
    });

    // ---- Destination type -> option list swap --------------------------------
    // When a destination <select> changes type, hide irrelevant option groups.
    document.querySelectorAll('[data-dest-select]').forEach(function (sel) {
        var sync = function () {
            var type = sel.getAttribute('data-dest-type') || '';
            sel.querySelectorAll('optgroup').forEach(function (g) {
                g.hidden = g.getAttribute('data-type') !== type;
            });
        };
        sync();
        // The paired type <select> drives the refresh.
        var typeSel = document.getElementById(sel.getAttribute('data-dest-type-for') || '');
        if (typeSel) {
            typeSel.addEventListener('change', function () {
                sel.setAttribute('data-dest-type', typeSel.value);
                sync();
                // Clear the selection when switching categories.
                sel.selectedIndex = 0;
            });
        }
    });

    // ---- Permission group "select all" toggles ------------------------------
    document.addEventListener('change', function (event) {
        var toggle = event.target.closest ? event.target.closest('[data-select-all]') : null;
        if (!toggle) return;
        var group = toggle.closest('.permission-group');
        if (!group) return;
        group.querySelectorAll('input[type="checkbox"][name="permissions[]"]').forEach(function (box) {
            box.checked = toggle.checked;
        });
    });

    // ---- Topbar clock --------------------------------------------------------
    var topbarClock = document.getElementById('topbarClock');
    if (topbarClock) {
        var clockTz = topbarClock.getAttribute('data-tz') || '';
        var clockFormatter = null;
        try {
            clockFormatter = new Intl.DateTimeFormat([], {
                hour: 'numeric', minute: '2-digit', second: '2-digit', hour12: true,
                timeZone: clockTz || undefined
            });
        } catch (err) { clockFormatter = null; }
        var tickClock = function () {
            topbarClock.textContent = clockFormatter
                ? clockFormatter.format(new Date())
                : new Date().toLocaleTimeString();
        };
        tickClock();
        setInterval(tickClock, 1000);
    }

    // ---- Theme toggle (persisted) -------------------------------------------
    var themeBtn = document.getElementById('themeToggle');
    var saved = null;
    try { saved = localStorage.getItem('panel-theme'); } catch (err) { /* no-op */ }
    if (saved) {
        document.documentElement.setAttribute('data-theme', saved);
    } else if (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) {
        document.documentElement.setAttribute('data-theme', 'dark');
    }
    var syncThemeButton = function () {
        if (!themeBtn) return;
        var dark = document.documentElement.getAttribute('data-theme') === 'dark';
        var icon = themeBtn.querySelector('.theme-icon');
        if (icon) icon.textContent = dark ? '☀' : '☾';
        var label = dark ? 'Use light mode' : 'Use dark mode';
        if (window.PanelI18n) label = window.PanelI18n.translate(label);
        themeBtn.setAttribute('aria-label', label);
        themeBtn.setAttribute('title', label);
    };
    syncThemeButton();
    if (themeBtn) {
        themeBtn.addEventListener('click', function () {
            var cur = document.documentElement.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
            document.documentElement.setAttribute('data-theme', cur);
            try { localStorage.setItem('panel-theme', cur); } catch (err) { /* no-op */ }
            syncThemeButton();
        });
        document.addEventListener('panel:language', syncThemeButton);
    }

    // ---- Auto-submit selects (filters) ---------------------------------------
    document.querySelectorAll('[data-auto-submit]').forEach(function (el) {
        el.addEventListener('change', function () {
            var form = el.form || el.closest('form');
            if (form) form.submit();
        });
    });

    // ---- Password visibility toggle ------------------------------------------
    document.querySelectorAll('[data-toggle-pw]').forEach(function (btn) {
        btn.addEventListener('click', function (e) {
            e.preventDefault();
            var target = document.getElementById(btn.getAttribute('data-toggle-pw'));
            if (!target) return;
            target.type = target.type === 'password' ? 'text' : 'password';
            btn.textContent = target.type === 'password' ? 'Show' : 'Hide';
        });
    });
})();
