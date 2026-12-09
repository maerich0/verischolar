</main>

<footer class="footer-pup mt-5 py-3 text-center small">
    <div class="container">
        &copy; <?= date('Y') ?> <?= APP_NAME ?> · Polytechnic University of the Philippines – Sto. Tomas Campus ·
        Office of Student Affairs and Services (OSAS)
    </div>
</footer>

<script src="<?= url('assets/vendor/bootstrap/js/bootstrap.bundle.min.js') ?>"></script>
<script src="<?= url('assets/js/app.js') ?>?v=<?= APP_ASSET_VERSION ?>"></script>
<?php if (!empty($extraScripts)) echo $extraScripts; ?>
</body>
</html>
