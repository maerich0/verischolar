</main>

<footer class="footer-pup mt-5 py-3 text-center small">
    <div class="container">
        &copy; <?= date('Y') ?> <?= APP_NAME ?> · Polytechnic University of the Philippines – Sto. Tomas Campus ·
        Office of Student Affairs and Services (OSAS)
    </div>
</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?= url('assets/js/app.js') ?>?v=<?= filemtime(__DIR__ . '/../assets/js/app.js') ?>"></script>
<?php if (!empty($extraScripts)) echo $extraScripts; ?>
</body>
</html>
