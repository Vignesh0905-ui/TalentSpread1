</main>

<footer class="public-footer border-top mt-auto py-3">
    <div class="container-fluid px-3 px-md-4 px-xl-5 d-flex flex-column flex-md-row align-items-center justify-content-between gap-2 small text-on-surface-variant">
        <span class="d-inline-flex align-items-center gap-2">
            <img src="assets/logo.png" alt="TalentSpread logo" class="ts-brand-logo ts-brand-logo-sm">
            <span>&copy; <?= date('Y') ?> TalentSpread. All rights reserved.</span>
        </span>
        <nav class="d-flex flex-wrap justify-content-center gap-3" aria-label="Footer navigation">
            <a href="index.php" class="public-footer-link">Home</a>
            <a href="projects.php" class="public-footer-link">Explore Projects</a>
            <a href="talents.php" class="public-footer-link">Explore Talents</a>
            <?php if (public_is_logged_in()): ?>
                <a href="auth/logout.php" class="public-footer-link">Logout</a>
            <?php else: ?>
                <a href="auth/login.php" class="public-footer-link">Login</a>
                <a href="auth/signup.php" class="public-footer-link">Sign Up</a>
            <?php endif; ?>
        </nav>
    </div>
</footer>

<?php require __DIR__ . '/login_required_modal.php'; ?>

<script src="assets/js/bootstrap.bundle.min.js"></script>
<script src="https://unpkg.com/lucide@latest"></script>
<script src="assets/js/public.js?v=<?= (int) filemtime(__DIR__ . '/../assets/js/public.js') ?>"></script>
</body>
</html>
