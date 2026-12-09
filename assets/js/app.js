/* VeriScholar front-end behaviour */
(function () {
    'use strict';

    var $ = function (id) { return document.getElementById(id); };
    var toggle = function (el, visible) { if (el) { el.classList.toggle('d-none', !visible); } };

    document.addEventListener('DOMContentLoaded', function () {
        initProviderGroups();
        initNotifBell();
        initCardBackgrounds();
        initScholarshipModal();
        initUploadInputs();
        initConfirm();
        initRequirementBuilder();
        initPreview();
    });

    /* ---------- Notification bell: mark everything as read when the dropdown opens ---------- */
    function initNotifBell() {
        var bell = $('notif-bell'), badge = $('bell-badge');
        if (!bell || !badge) { return; }
        bell.addEventListener('shown.bs.dropdown', function () {
            if (badge.classList.contains('d-none')) { return; }
            var meta = document.querySelector('meta[name="csrf-token"]');
            var headers = meta ? { 'X-CSRF-Token': meta.getAttribute('content') } : {};
            fetch(bell.dataset.readUrl, { method: 'POST', credentials: 'same-origin', headers: headers })
                .then(function (res) { if (res.ok) { badge.classList.add('d-none'); } })
                .catch(function () {});
        });
    }

    /* ---------- Scholarship cards: photo + glass behind the top part (status, title, description, slots, deadline) ---------- */
    function initCardBackgrounds() {
        document.querySelectorAll('.detail-card').forEach(function (card) {
            var src = card.dataset.image || '';
            // PHP already renders the cover + caption for cards that have an image (.sch-media).
            // Only the legacy path (no pre-rendered cover) needs the JS-inserted .sch-top.
            if (!src || card.querySelector('.sch-media')) { return; }
            var body = card.querySelector('.card-body');
            var title = card.querySelector('.card-title');
            if (!body || !title || body.querySelector('.sch-top')) { return; }

            var top = document.createElement('div');
            top.className = 'sch-top';
            top.style.setProperty('--card-img', 'url("' + src.replace(/"/g, '%22') + '")');
            top.style.setProperty('--img-pos', card.dataset.pos || '50% 50%');

            var glass = document.createElement('div');
            glass.className = 'sch-top-glass';
            top.appendChild(glass);

            // move the status flag and the title into the photo area; description and slots/deadline stay on the white body
            var nodes = [];
            for (var n = body.firstChild; n; n = n.nextSibling) {
                nodes.push(n);
                if (n === title) { break; }
            }
            body.insertBefore(top, body.firstChild);
            nodes.forEach(function (n) { glass.appendChild(n); });
        });
    }

    /* ---------- Side tabs: one per provider, shows only that provider's scholarships ---------- */
    function initProviderGroups() {
        var tabs  = document.querySelectorAll('.group-tab');
        var views = document.querySelectorAll('.group-view');
        if (!tabs.length || !views.length) { return; }

        function route() {
            var m  = (window.location.hash || '').match(/^#(g[a-z0-9]+)$/);
            var id = m ? m[1] : '';
            var exists = Array.prototype.some.call(views, function (v) { return v.id === 'group-' + id; });
            if (!exists) { id = views[0].id.replace('group-', ''); }   // default: first provider
            views.forEach(function (v) { toggle(v, v.id === 'group-' + id); });
            tabs.forEach(function (t) {
                var on = t.dataset.group === id;
                t.classList.toggle('active', on);
                if (on) { t.setAttribute('aria-current', 'page'); } else { t.removeAttribute('aria-current'); }
            });
        }

        tabs.forEach(function (t) {
            t.addEventListener('click', function (ev) {
                ev.preventDefault();
                history.replaceState(null, '', '#' + t.dataset.group);
                route();
            });
        });
        window.addEventListener('hashchange', route);
        route();
    }

    /* ---------- Scholarship cards + modal (Student Home and Staff Home) ---------- */
    function initScholarshipModal() {
        var cfg = window.VS;
        var modalEl = $('scholarshipModal');
        if (!cfg || !modalEl || typeof bootstrap === 'undefined') { return; }

        var modal = new bootstrap.Modal(modalEl);
        var authEl = $('authPromptModal');
        var authModal = authEl ? new bootstrap.Modal(authEl) : null;
        var current = null;

        function fill(s) {
            current = s;
            $('m-title').textContent = s.title;
            $('m-provider').textContent = s.provider || '';
            toggle($('m-provider-wrap'), !!s.provider);
            $('m-desc').textContent = s.description || '';
            toggle($('m-desc-wrap'), !!s.description);
            $('m-slots').textContent = s.slots;
            $('m-deadline').textContent = s.deadline;
            $('m-type').textContent = s.type_label;
            $('m-notes').textContent = s.notes || '';
            toggle($('m-notes-wrap'), !!s.notes);

            var list = $('m-reqs');
            list.innerHTML = '';
            s.requirements.forEach(function (r) {
                var li = document.createElement('li');
                li.appendChild(document.createTextNode(r.name));
                var small = document.createElement('span');
                small.className = 'text-muted small';
                small.textContent = ' – ' + r.format;
                li.appendChild(small);
                list.appendChild(li);
            });

            if (cfg.mode === 'student') {
                var btn = $('m-apply');
                btn.disabled = !s.accepting;
                btn.textContent = s.accepting ? 'APPLY NOW' : s.closed_reason;
            } else {
                $('m-edit').href = s.edit_url;
                $('m-toggle-id').value = s.id;
                $('m-toggle-btn').textContent = s.accepting ? 'Close Applications' : 'Reopen Applications';
            }
        }

        function open(card) {
            var s = cfg.scholarships[card.dataset.id];
            if (!s) { return; }
            fill(s);
            var imgSrc = s.cover_image || card.dataset.image || '';
            var mImg = $('m-image');
            if (imgSrc && mImg) {
                mImg.src = imgSrc;
                mImg.style.objectPosition = s.cover_pos || card.dataset.pos || '50% 50%';
                toggle($('m-cover-wrap'), true);
            } else {
                if (mImg) { mImg.removeAttribute('src'); }
                toggle($('m-cover-wrap'), false);
            }
            modal.show();
        }

        // The modal opens only from the "Apply Now!" bar or the "View full details" button of a scholarship.
        document.querySelectorAll('.detail-card').forEach(function (card) {
            card.querySelectorAll('.sch-overlay, .see-more').forEach(function (trigger) {
                trigger.addEventListener('click', function () { open(card); });
            });
        });

        var apply = $('m-apply');
        if (apply) {
            apply.addEventListener('click', function () {
                if (!current || !current.accepting) { return; }
                if (cfg.loggedIn) { window.location.href = current.apply_url; return; }
                // Not logged in: ask the visitor to log in or sign up first; the chosen scholarship is remembered.
                $('m-auth-signup').href = cfg.authUrl + '?tab=signup&apply=' + current.id;
                $('m-auth-login').href  = cfg.authUrl + '?tab=login&apply=' + current.id;
                modalEl.addEventListener('hidden.bs.modal', function () { authModal.show(); }, { once: true });
                modal.hide();
            });
        }
    }

    /* ---------- File inputs: show name, check size and format before submitting ---------- */
    function initUploadInputs() {
        document.querySelectorAll('input[type=file][data-max]').forEach(function (inp) {
            inp.addEventListener('change', function () {
                var row = inp.closest('.doc-row') || inp.closest('form');
                var err = row ? row.querySelector('.file-error') : null;
                var nameEl = row ? row.querySelector('.file-name') : null;
                var f = inp.files[0];
                var problem = '';

                if (f) {
                    var max = parseInt(inp.dataset.max, 10);
                    var ext = (f.name.split('.').pop() || '').toLowerCase();
                    var allowed = (inp.dataset.ext || '').split(',');
                    if (allowed.indexOf(ext) === -1) {
                        problem = 'Only ' + inp.dataset.label + ' files are accepted for this requirement.';
                    } else if (f.size > max) {
                        problem = 'That file is larger than ' + Math.round(max / 1048576) + ' MB. Please choose a smaller file.';
                    }
                }
                if (problem) { inp.value = ''; }
                if (err) { err.textContent = problem; toggle(err, !!problem); }
                if (nameEl) {
                    nameEl.textContent = (!problem && f) ? f.name : 'No file chosen';
                    nameEl.classList.toggle('text-success', !problem && !!f);
                }
            });
        });
    }

    /* ---------- Confirm dialogs ---------- */
    function initConfirm() {
        document.querySelectorAll('[data-confirm]').forEach(function (el) {
            el.addEventListener('click', function (ev) {
                if (!window.confirm(el.dataset.confirm)) { ev.preventDefault(); }
            });
        });
    }

    /* ---------- Scholarship form: dynamic requirement builder ---------- */
    function initRequirementBuilder() {
        var list = $('req-list'), tpl = $('req-template'), add = $('req-add');
        if (!list || !tpl || !add) { return; }

        function renumber() {
            list.querySelectorAll('.req-row').forEach(function (row, i) {
                row.querySelector('.req-num').textContent = i + 1;
            });
        }
        add.addEventListener('click', function () {
            var row = tpl.content.firstElementChild.cloneNode(true);
            list.appendChild(row);
            renumber();
            row.querySelector('input[type=text]').focus();
        });
        list.addEventListener('click', function (ev) {
            var btn = ev.target.closest('button[data-act]');
            if (!btn) { return; }
            var row = btn.closest('.req-row');
            var act = btn.dataset.act;
            if (act === 'remove') {
                row.remove();
            } else if (act === 'up' && row.previousElementSibling) {
                list.insertBefore(row, row.previousElementSibling);
            } else if (act === 'down' && row.nextElementSibling) {
                list.insertBefore(row.nextElementSibling, row);
            }
            renumber();
        });
        renumber();
    }

    /* ---------- Staff: document preview modal ---------- */
    function initPreview() {
        var modalEl = $('previewModal');
        if (!modalEl || typeof bootstrap === 'undefined') { return; }
        var modal = new bootstrap.Modal(modalEl);
        var img = $('pv-img'), pdf = $('pv-pdf');

        document.querySelectorAll('.js-preview').forEach(function (btn) {
            btn.addEventListener('click', function () {
                $('pv-title').textContent = btn.dataset.name;
                $('pv-dl').href = btn.dataset.url + '&dl=1';
                if (btn.dataset.kind === 'image') {
                    toggle(pdf, false); pdf.src = 'about:blank';
                    img.src = btn.dataset.url; toggle(img, true);
                } else {
                    toggle(img, false); img.removeAttribute('src');
                    pdf.src = btn.dataset.url; toggle(pdf, true);
                }
                modal.show();
            });
        });
        modalEl.addEventListener('hidden.bs.modal', function () {
            pdf.src = 'about:blank';
            img.removeAttribute('src');
        });
    }
})();