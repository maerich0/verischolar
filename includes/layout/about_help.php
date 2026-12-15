<?php
/* Floating "About VeriScholar" button + glass modal (public & student pages). */
?>
<?php if (isset($area) && in_array($area, ['public', 'student'], true)): ?>
<!-- Floating About button + glass modal (loads about.php?embed=1) -->
<style>
/* Floating button: matte, flat maroon with a thin gold ring */
.about-fab { position: fixed; right: 1.5rem; bottom: 1.5rem; z-index: 2000; width: 56px; height: 56px; border-radius: 50%; border: 2px solid #c4a35a; background: #5a2328; color: #fff; font-size: 1.45rem; display: grid; place-items: center; cursor: pointer; box-shadow: 0 6px 18px rgba(40, 20, 20, .25); transition: transform .18s ease, box-shadow .18s ease, background-color .18s ease; }
.about-fab:hover { transform: translateY(-2px); background: #44191d; box-shadow: 0 10px 24px rgba(40, 20, 20, .3); }
.about-fab:focus-visible { outline: 3px solid #c4a35a; outline-offset: 3px; }
.about-fab-label { position: absolute; right: 68px; top: 50%; transform: translateY(-50%) translateX(6px); white-space: nowrap; background: #fff; color: #44191d; font-size: .85rem; font-weight: 600; padding: .4rem .75rem; border-radius: 6px; box-shadow: 0 4px 12px rgba(0, 0, 0, .15); opacity: 0; pointer-events: none; transition: opacity .18s ease, transform .18s ease; }
.about-fab:hover .about-fab-label, .about-fab:focus-visible .about-fab-label { opacity: 1; transform: translateY(-50%); }

/* Modal: blurred, glass-like backdrop */
.about-modal { position: fixed; inset: 0; display: flex; align-items: center; justify-content: center; padding: 1.25rem; z-index: 2100; background: rgba(34, 26, 26, .34); -webkit-backdrop-filter: blur(12px) saturate(130%); backdrop-filter: blur(12px) saturate(130%); opacity: 0; visibility: hidden; transition: opacity .22s ease, visibility .22s ease; }
.about-modal.is-open { opacity: 1; visibility: visible; }
.about-modal-panel { position: relative; width: 100%; max-width: 1040px; max-height: 90vh; display: flex; flex-direction: column; border-radius: 18px; border: 1px solid rgba(255, 255, 255, .6); background: rgba(250, 247, 241, .72); -webkit-backdrop-filter: blur(18px) saturate(150%); backdrop-filter: blur(18px) saturate(150%); box-shadow: 0 24px 60px rgba(20, 10, 10, .32); opacity: 0; transform: translate(var(--tx, 0px), var(--ty, 0px)) scale(.2); transition: transform .5s cubic-bezier(.22, 1, .36, 1), opacity .28s ease; overflow: hidden; }
.about-modal.is-open .about-modal-panel { opacity: 1; transform: none; }
.about-modal-close { position: absolute; top: .75rem; right: .75rem; z-index: 3; width: 38px; height: 38px; border-radius: 50%; border: 1px solid rgba(0, 0, 0, .08); background: rgba(255, 255, 255, .9); color: #44191d; font-size: 1.1rem; display: grid; place-items: center; cursor: pointer; transition: background-color .15s ease; }
.about-modal-close:hover { background: #fff; }
.about-modal-close:focus-visible { outline: 3px solid #c4a35a; outline-offset: 2px; }
.about-modal-body { flex: 1 1 auto; min-height: 0; overflow-y: auto; overscroll-behavior: contain; margin: .6rem .4rem .6rem 0; padding: 0 .65rem 0 .75rem; scrollbar-width: thin; scrollbar-color: rgba(90, 35, 40, .35) transparent; }
.about-modal-body::-webkit-scrollbar { width: 8px; }
.about-modal-body::-webkit-scrollbar-track { background: transparent; margin: 10px 0; }
.about-modal-body::-webkit-scrollbar-thumb { background: rgba(90, 35, 40, .3); border-radius: 8px; border: 2px solid transparent; background-clip: padding-box; }
.about-modal-body::-webkit-scrollbar-thumb:hover { background: rgba(90, 35, 40, .55); background-clip: padding-box; border: 2px solid transparent; }
.about-modal-body .about-wrap { margin-bottom: 1.5rem; }
.about-modal-loading, .about-modal-error { padding: 3rem 1.5rem; text-align: center; color: var(--muted, #666); }
.about-lock { overflow: hidden; }

/* Attention animation: the chat icon shakes a little (and a soft ring pulses) every few seconds */
.about-fab::after { content: ""; position: absolute; inset: -2px; border-radius: 50%; border: 2px solid #c4a35a; opacity: 0; pointer-events: none; animation: aboutRing 5s ease-out 2.5s infinite; }
.about-fab i { display: inline-block; transform-origin: 50% 90%; animation: aboutWiggle 5s ease-in-out 2.5s infinite; }
.about-fab:hover i, .about-fab:focus-visible i { animation-play-state: paused; }
.about-fab:hover::after { animation-play-state: paused; }
.about-fab:active { transform: scale(.93); }
@keyframes aboutWiggle {
    0%, 58%, 100% { transform: rotate(0) scale(1); }
    62% { transform: rotate(-16deg) scale(1.12); }
    67% { transform: rotate(14deg) scale(1.12); }
    72% { transform: rotate(-10deg) scale(1.06); }
    77% { transform: rotate(7deg); }
    82% { transform: rotate(-3deg); }
    88% { transform: rotate(0) scale(1); }
}
@keyframes aboutRing {
    0%, 58% { opacity: 0; transform: scale(1); }
    62% { opacity: .75; }
    100% { opacity: 0; transform: scale(1.7); }
}

/* Opening animation: backdrop fades in, panel grows out of the button, then the sections rise in one by one */
.about-modal.is-open .about-modal-body .about-wrap > * { animation: aboutRise .55s cubic-bezier(.22, 1, .36, 1) both; }
.about-modal.is-open .about-modal-body .about-wrap > :nth-child(1) { animation-delay: .22s; }
.about-modal.is-open .about-modal-body .about-wrap > :nth-child(2) { animation-delay: .32s; }
.about-modal.is-open .about-modal-body .about-wrap > :nth-child(3) { animation-delay: .42s; }
.about-modal.is-open .about-modal-body .about-wrap > :nth-child(4) { animation-delay: .52s; }
@keyframes aboutRise { from { opacity: 0; transform: translateY(18px); } to { opacity: 1; transform: none; } }

@media (prefers-reduced-motion: reduce) {
    .about-fab::after, .about-fab i, .about-modal.is-open .about-modal-body .about-wrap > * { animation: none; }
    .about-modal-panel { transform: none; }
}

/* Browsers without backdrop-filter get a more solid backdrop */
@supports not ((backdrop-filter: blur(1px)) or (-webkit-backdrop-filter: blur(1px))) {
    .about-modal { background: rgba(34, 26, 26, .78); }
    .about-modal-panel { background: rgba(250, 247, 240, .97); }
}
@media (max-width: 575.98px) {
    .about-fab { right: 1rem; bottom: 1rem; }
    .about-modal { padding: .6rem; }
    .about-modal-panel { max-height: 94vh; border-radius: 14px; }
    .about-fab-label { display: none; }
}
@media (prefers-reduced-motion: reduce) {
    .about-fab, .about-modal, .about-modal-panel, .about-fab-label { transition: none; }
}
</style>

<button type="button" class="about-fab" id="aboutFab" aria-haspopup="dialog" aria-controls="aboutModal" aria-label="About VeriScholar">
    <i class="bi bi-info-circle-fill" aria-hidden="true"></i>
    <span class="about-fab-label">About VeriScholar</span>
</button>

<div class="about-modal" id="aboutModal" role="dialog" aria-modal="true" aria-label="About VeriScholar" aria-hidden="true">
    <div class="about-modal-panel">
        <button type="button" class="about-modal-close" id="aboutModalClose" aria-label="Close"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
        <div class="about-modal-body" id="aboutModalBody">
            <div class="about-modal-loading">Loading…</div>
        </div>
    </div>
</div>

<script>
(function () {
    var aboutUrl = <?= json_encode(url('about.php') . '?embed=1') ?>;
    var pageUrl  = <?= json_encode(url('about.php')) ?>;
    var fab = document.getElementById('aboutFab');
    var modal = document.getElementById('aboutModal');
    var body = document.getElementById('aboutModalBody');
    var closeBtn = document.getElementById('aboutModalClose');
    var loaded = false, lastFocus = null;

    function load() {
        fetch(aboutUrl, { credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.text(); })
            .then(function (html) { body.innerHTML = html; loaded = true; })
            .catch(function () {
                body.innerHTML = '<div class="about-modal-error">The About page could not be loaded. <a href="' + pageUrl + '">Open it in a new page</a>.</div>';
            });
    }
    function openModal() {
        lastFocus = document.activeElement;
        var r = fab.getBoundingClientRect();
        modal.style.setProperty('--tx', (r.left + r.width / 2 - window.innerWidth / 2) + 'px');
        modal.style.setProperty('--ty', (r.top + r.height / 2 - window.innerHeight / 2) + 'px');
        modal.classList.add('is-open');
        modal.setAttribute('aria-hidden', 'false');
        document.documentElement.classList.add('about-lock');
        closeBtn.focus();
        if (!loaded) load();
    }
    function closeModal() {
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
        document.documentElement.classList.remove('about-lock');
        if (lastFocus) lastFocus.focus();
    }

    fab.addEventListener('click', openModal);
    closeBtn.addEventListener('click', closeModal);
    modal.addEventListener('click', function (e) { if (e.target === modal) closeModal(); });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && modal.classList.contains('is-open')) closeModal();
    });
})();
</script>
<?php endif; ?>