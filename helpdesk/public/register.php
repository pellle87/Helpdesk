<?php
/**
 * Skapa konto själv. Bara adresser på tillåtna domäner (Administration -> Registrering).
 * Kontot aktiveras via en länk i mail, så adressen måste tillhöra den som registrerar sig.
 */
require __DIR__ . '/../src/bootstrap.php';

if (Auth::check()) {
    redirect('index.php');
}

// Kontot aktiveras via mail, så det kräver fungerande utskick
if (!Registration::enabled() || !Mailer::configured()) {
    redirect('login.php');
}

$sent    = false;
$error   = '';
$email   = '';
$name    = '';
$domains = Registration::domains();

if (is_post()) {
    csrf_check();

    $email = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
    $name  = trim((string) ($_POST['name'] ?? ''));

    // Max 3 registreringar per 15 minuter och session
    $requests = array_filter($_SESSION['register_requests'] ?? [], fn ($t) => $t > time() - 900);

    if (count($requests) >= 3 || LoginThrottle::mailBlocked($email)) {
        $error = t('För många försök. Vänta en stund och försök igen.');
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = t('Ange en giltig e-postadress.');
    } elseif (!Registration::domainAllowed($email)) {
        $error = t('Den adressen kan inte registrera sig här. Använd din adress på ')
            . implode(', ', array_map(fn ($d) => str_starts_with($d, '*.') ? substr($d, 2) . t(' (även underdomäner)') : '@' . $d, $domains)) . '.';
    } elseif ($name === '') {
        $error = t('Ange ditt namn.');
    } else {
        $requests[] = time();
        $_SESSION['register_requests'] = $requests;
        LoginThrottle::mailSent($email);

        Registration::register($email, $name);
        $sent = true;
    }
}

layout_header(t('Skapa konto'));
?>

<div class="login-box card">
    <?= Branding::loginLogo() ?>
    <h1><?= t('Skapa konto') ?></h1>

    <?php if ($sent): ?>
        <div class="alert alert-success">
            <?= t('Vi har skickat ett mail till') ?> <strong><?= h($email) ?></strong> <?= t('med en länk där du väljer lösenord.
            Kolla även skräpposten. Har du redan ett konto får du en länk för att välja nytt lösenord.') ?>
        </div>
        <a href="<?= h(url('login.php')) ?>" class="btn btn-block"><?= t('Tillbaka till inloggningen') ?></a>
    <?php else: ?>
        <p class="muted">
            <?= t('Använd din adress på') ?>
            <?= h(implode(', ', array_map(fn ($d) => str_starts_with($d, '*.') ? t('en underdomän till ') . substr($d, 2) : '@' . $d, $domains))) ?><?= t('.
            Du får ett mail med en länk där du väljer lösenord.') ?>
        </p>

        <?php if ($error): ?>
            <div class="alert alert-error"><?= h($error) ?></div>
        <?php endif; ?>

        <form method="post" class="form">
            <?= csrf_field() ?>

            <label for="name"><?= t('För- och efternamn') ?></label>
            <input type="text" id="name" name="name" value="<?= h($name) ?>" required maxlength="255" autocomplete="name" autofocus>

            <label for="email"><?= t('E-post') ?></label>
            <input type="email" id="email" name="email" value="<?= h($email) ?>" required autocomplete="email">

            <button type="submit" class="btn btn-primary btn-block"><?= t('Skicka länk') ?></button>
        </form>

        <p class="small" style="margin-top: 16px;">
            <a href="<?= h(url('login.php')) ?>"><?= t('&larr; Tillbaka till inloggningen') ?></a>
        </p>
    <?php endif; ?>
</div>

<?php layout_footer(); ?>
