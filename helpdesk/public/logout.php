<?php
/**
 * Logga ut. Kräver POST med CSRF-token, så att en annan webbplats inte kan logga ut någon.
 * Ett vanligt GET-anrop (gamla bokmärken) visar bara en knapp för att logga ut.
 */
require __DIR__ . '/../src/bootstrap.php';

if (is_post()) {
    csrf_check();

    Auth::logout();
    flash('success', t('Du är utloggad.'));
    redirect('login.php');
}

if (!Auth::check()) {
    redirect('login.php');
}

layout_header(t('Logga ut'));
?>

<div class="login-box card">
    <h1><?= t('Logga ut') ?></h1>
    <form method="post" class="form">
        <?= csrf_field() ?>
        <button type="submit" class="btn btn-primary btn-block"><?= t('Logga ut') ?></button>
    </form>
    <p class="center"><a href="<?= h(url('index.php')) ?>"><?= t('Tillbaka') ?></a></p>
</div>

<?php
layout_footer();
