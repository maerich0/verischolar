/* Scholarship form: cover photo cropper, category modal, and drag-to-reorder requirements */
(function () {
    'use strict';

    /* ---------- Cover photo cropper: fixed 3:2 frame, output always 1200x800 JPG ---------- */
    document.addEventListener('DOMContentLoaded', function () {
        var OUT_W = 1200, OUT_H = 800;
        var input = document.getElementById('cover'), modalEl = document.getElementById('cropModal'),
            frame = document.getElementById('crop-frame'), img = document.getElementById('crop-img'),
            zoom = document.getElementById('crop-zoom'), applyBtn = document.getElementById('crop-apply'),
            chosen = document.getElementById('cover-chosen'), thumb = document.getElementById('cover-thumb'),
            adjust = document.getElementById('cover-adjust');
        if (!input || !modalEl || typeof bootstrap === 'undefined') { return; }
        var modal = new bootstrap.Modal(modalEl);

        var fw = 0, fh = 0, minScale = 1, scale = 1, x = 0, y = 0;
        var srcUrl = null, shown = false, applied = false, hasCropped = false, thumbUrl = null;

        function clamp() {
            x = Math.min(0, Math.max(fw - img.naturalWidth * scale, x));
            y = Math.min(0, Math.max(fh - img.naturalHeight * scale, y));
        }
        function render() { clamp(); img.style.transform = 'translate(' + x + 'px,' + y + 'px) scale(' + scale + ')'; }
        function setScale(next) {
            var cx = (fw / 2 - x) / scale, cy = (fh / 2 - y) / scale;
            scale = next; x = fw / 2 - cx * scale; y = fh / 2 - cy * scale; render();
        }
        function layout() {
            if (!shown || !img.naturalWidth) { return; }
            var r = frame.getBoundingClientRect();
            fw = r.width; fh = r.height;
            minScale = Math.max(fw / img.naturalWidth, fh / img.naturalHeight);
            scale = minScale; zoom.value = 1;
            x = (fw - img.naturalWidth * scale) / 2;
            y = (fh - img.naturalHeight * scale) / 2;
            render();
        }
        function openCrop() {
            applied = false;
            img.onload = layout;
            img.src = srcUrl;
            modal.show();
        }

        modalEl.addEventListener('shown.bs.modal', function () { shown = true; if (img.complete) { layout(); } });
        modalEl.addEventListener('hidden.bs.modal', function () {
            shown = false;
            if (!applied && !hasCropped) { input.value = ''; chosen.classList.add('d-none'); }
        });

        input.addEventListener('change', function () {
            var f = input.files[0];
            hasCropped = false;
            chosen.classList.add('d-none');
            if (srcUrl) { URL.revokeObjectURL(srcUrl); srcUrl = null; }
            if (!f) { return; }
            if (!/^image\/(jpeg|png|webp)$/.test(f.type)) {
                alert('Please choose a JPG, PNG or WEBP image.'); input.value = ''; return;
            }
            srcUrl = URL.createObjectURL(f);
            openCrop();
        });
        adjust.addEventListener('click', function () { if (srcUrl) { openCrop(); } });
        zoom.addEventListener('input', function () { if (shown) { setScale(minScale * parseFloat(zoom.value)); } });

        var drag = null;
        frame.addEventListener('pointerdown', function (ev) {
            drag = { px: ev.clientX, py: ev.clientY, x: x, y: y };
            frame.setPointerCapture(ev.pointerId); frame.style.cursor = 'grabbing';
        });
        frame.addEventListener('pointermove', function (ev) {
            if (!drag) { return; }
            x = drag.x + (ev.clientX - drag.px); y = drag.y + (ev.clientY - drag.py); render();
        });
        function endDrag() { drag = null; frame.style.cursor = 'grab'; }
        frame.addEventListener('pointerup', endDrag);
        frame.addEventListener('pointercancel', endDrag);

        applyBtn.addEventListener('click', function () {
            var canvas = document.createElement('canvas');
            canvas.width = OUT_W; canvas.height = OUT_H;
            var ctx = canvas.getContext('2d');
            ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, OUT_W, OUT_H);
            ctx.drawImage(img, -x / scale, -y / scale, fw / scale, fh / scale, 0, 0, OUT_W, OUT_H);
            canvas.toBlob(function (blob) {
                if (!blob) { alert('Could not crop the image. Please try another photo.'); return; }
                var dt = new DataTransfer();
                dt.items.add(new File([blob], 'cover.jpg', { type: 'image/jpeg' }));
                input.files = dt.files;
                if (thumbUrl) { URL.revokeObjectURL(thumbUrl); }
                thumbUrl = URL.createObjectURL(blob);
                thumb.src = thumbUrl;
                chosen.classList.remove('d-none');
                applied = true; hasCropped = true;
                modal.hide();
            }, 'image/jpeg', 0.9);
        });
    });

    /* ---------- Add a new scholarship category ---------- */
    document.addEventListener('DOMContentLoaded', function () {
        var sel = document.getElementById('provider'), btn = document.getElementById('cat-add'),
            mEl = document.getElementById('catModal'), input = document.getElementById('cat-name'),
            err = document.getElementById('cat-error'), save = document.getElementById('cat-save');
        if (!sel || !btn || !mEl || typeof bootstrap === 'undefined') { return; }
        var modal = new bootstrap.Modal(mEl);

        btn.addEventListener('click', function () { input.value = ''; err.classList.add('d-none'); modal.show(); });
        mEl.addEventListener('shown.bs.modal', function () { input.focus(); });

        function add() {
            var name = input.value.replace(/\s+/g, ' ').trim();
            if (name === '') { err.textContent = 'Please type the category name.'; err.classList.remove('d-none'); return; }
            var found = null;
            Array.prototype.forEach.call(sel.options, function (o) { if (o.value.toLowerCase() === name.toLowerCase()) { found = o; } });
            if (!found) {
                found = document.createElement('option');
                found.value = name; found.textContent = name;
                sel.appendChild(found);
            }
            sel.value = found.value;
            modal.hide();
        }
        save.addEventListener('click', add);
        input.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); add(); } });
    });

    /* ---------- Drag a requirement row by its handle ---------- */
    document.addEventListener('DOMContentLoaded', function () {
        var list = document.getElementById('req-list');
        if (!list) { return; }
        var row = null, ph = null, offY = 0, handle = null, scrollTimer = null, lastY = 0;

        function renumber() {
            var n = 0;
            Array.prototype.forEach.call(list.children, function (c) {
                if (c === row) { return; }
                n++;
                var el = (c === ph ? row : c).querySelector('.req-num');
                if (el) { el.textContent = n; }
            });
        }
        function others() {
            return Array.prototype.filter.call(list.children, function (c) { return c !== row && c !== ph; });
        }
        function place(clientY) {
            var centre = clientY - offY + row.offsetHeight / 2, target = null;
            others().some(function (c) {
                var r = c.getBoundingClientRect();
                if (centre < r.top + r.height / 2) { target = c; return true; }
                return false;
            });
            if (target) { if (ph.nextElementSibling !== target) { list.insertBefore(ph, target); } }
            else if (list.lastElementChild !== ph) { list.appendChild(ph); }
            renumber();
        }
        function move(clientY) {
            lastY = clientY;
            row.style.top = (clientY - offY) + 'px';
            place(clientY);
        }
        function autoScroll() {
            scrollTimer = setInterval(function () {
                if (!row) { return; }
                var edge = 70, step = 0;
                if (lastY < edge + 80) { step = -12; }
                else if (lastY > window.innerHeight - edge) { step = 12; }
                if (step) { window.scrollBy(0, step); move(lastY); }
            }, 16);
        }

        list.addEventListener('pointerdown', function (ev) {
            handle = ev.target.closest('.req-handle');
            if (!handle) { return; }
            row = handle.closest('.req-row');
            var r = row.getBoundingClientRect();
            offY = ev.clientY - r.top;

            ph = document.createElement('div');
            ph.className = 'req-placeholder';
            ph.style.height = r.height + 'px';
            list.insertBefore(ph, row);

            row.style.width = r.width + 'px';
            row.style.left = r.left + 'px';
            row.style.top = r.top + 'px';
            row.classList.add('dragging');
            handle.setPointerCapture(ev.pointerId);
            ev.preventDefault();
            lastY = ev.clientY;
            autoScroll();
        });
        list.addEventListener('pointermove', function (ev) { if (row) { move(ev.clientY); } });

        function end() {
            if (!row) { return; }
            clearInterval(scrollTimer);
            var r = ph.getBoundingClientRect(), done = row;
            row = null;
            done.classList.add('settling');
            done.style.top = r.top + 'px'; done.style.left = r.left + 'px';
            done.style.transform = 'scale(1)'; done.style.boxShadow = 'none';
            setTimeout(function () {
                list.insertBefore(done, ph);
                ph.remove(); ph = null;
                done.classList.remove('dragging', 'settling');
                done.style.cssText = '';
                row = null;
                renumber();
            }, 170);
        }
        list.addEventListener('pointerup', end);
        list.addEventListener('pointercancel', end);
    });
})();
