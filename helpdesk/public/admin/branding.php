<?php
/**
 * Administration: utseende (namn, logga, färg och bakgrundsbilder).
 */
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/admin_nav.php';

Auth::requireAdmin();

// Bilder från före 0.51 krymps en gång, så att sidorna laddar snabbare
if (!is_post()) {
    try {
        Branding::optimizeExisting();
    } catch (Throwable $e) {
        error_log('Helpdesk branding: ' . $e->getMessage());
    }
}

if (is_post()) {
    csrf_check();

    try {
        // Ta bort en bild
        if (!empty($_POST['remove']) && isset(Branding::IMAGES[$_POST['remove']])) {
            Branding::remove((string) $_POST['remove']);
            flash('success', t('Bilden är borttagen.'));
            redirect('admin/branding.php');
        }

        // Namn
        $name = trim((string) ($_POST['app_name'] ?? ''));

        if ($name !== '') {
            AppSettings::save(['app.name' => mb_substr($name, 0, 60)]);
        }

        // Färg: tom = standard
        $color = strtolower(trim((string) ($_POST['color'] ?? '')));

        if (!empty($_POST['default_color'])) {
            $color = '';
        }

        DB::setSetting('brand_color', preg_match('/^#[0-9a-f]{6}$/', $color) ? $color : '');
        DB::setSetting('brand_dim', (string) max(0, min(90, (int) ($_POST['dim'] ?? 60))));
        DB::setSetting('brand_logo_menu', !empty($_POST['logo_menu']) ? '1' : '0');

        // Nya bilder
        foreach (array_keys(Branding::IMAGES) as $key) {
            if (!empty($_FILES[$key]['name'])) {
                Branding::upload($key, $_FILES[$key]);
            }
        }

        flash('success', t('Utseendet är sparat.'));
    } catch (InvalidArgumentException | RuntimeException $e) {
        flash('error', $e->getMessage());
    }

    redirect('admin/branding.php');
}

$images = [
    'logo'     => [t('Logga'), t('Visas i inloggningsrutan och, om du vill, i menyn. PNG med genomskinlig bakgrund blir snyggast.')],
    'login_bg' => [t('Bakgrund för inloggningen'), t('Visas bakom inloggningsrutan. Saknas den används bakgrunden för sidorna.')],
    'app_bg'   => [t('Bakgrund för sidorna'), t('Visas bakom ärendelistan och övriga sidor när man är inloggad.')],
];

layout_header(t('Utseende'), 'admin');
admin_nav('branding');
?>

<div class="page-head">
    <div>
        <h1><?= t('Utseende') ?></h1>
        <p class="muted"><?= t('Namn, logga, färg och bakgrundsbilder. Ändringarna syns direkt för alla.') ?></p>
    </div>
</div>

<form method="post" enctype="multipart/form-data" class="branding-form">
    <?= csrf_field() ?>
    <!-- Enter i ett fält ska spara, inte ta bort en bild -->
    <button type="submit" class="default-submit" tabindex="-1" aria-hidden="true"><?= t('Spara') ?></button>

    <div class="grid-2">
        <div class="card form">
            <h3><?= t('Namn och färg') ?></h3>

            <label for="app_name"><?= t('Namn') ?></label>
            <input type="text" id="app_name" name="app_name" maxlength="60" value="<?= h(config('app.name', 'Helpdesk')) ?>">
            <p class="hint"><?= t('Visas i menyn, i fliken i webbläsaren och i mailen.') ?></p>

            <label for="color"><?= t('Huvudfärg') ?></label>
            <div class="inline-row">
                <input type="color" id="color" name="color" value="<?= h(Branding::color() ?? '#2563eb') ?>">
                <label class="checkbox">
                    <input type="checkbox" name="default_color" value="1" <?= Branding::color() ? '' : 'checked' ?>>
                    <?= t('Standardfärg') ?>
                </label>
            </div>
            <p class="hint"><?= t('Används för knappar, länkar och markeringar.') ?></p>

            <label for="dim"><?= t('Tona ner bakgrundsbilden') ?> <span class="muted">(<span class="dim-value"><?= Branding::dim() ?></span> %)</span></label>
            <input type="range" id="dim" name="dim" min="0" max="90" step="5" value="<?= Branding::dim() ?>">
            <p class="hint"><?= t('Lägger temats bakgrundsfärg ovanpå bilden så att texten går att läsa. 0 = bilden syns fullt ut.') ?></p>

            <label class="checkbox">
                <input type="checkbox" name="logo_menu" value="1" <?= Branding::logoInMenu() ? 'checked' : '' ?>>
                <?= t('Visa loggan i menyn i stället för ikonen och namnet') ?>
            </label>
        </div>

        <div class="card form">
            <h3><?= t('Bilder') ?></h3>

            <?php foreach ($images as $key => [$label, $hint]): ?>
                <?php $url = Branding::imageUrl($key); ?>
                <div class="brand-image">
                    <label for="<?= h($key) ?>"><?= h($label) ?></label>
                    <div class="brand-image-row">
                        <div class="brand-preview <?= $key === 'logo' ? 'is-logo' : '' ?>">
                            <?php if ($url): ?>
                                <img src="<?= h($url) ?>" alt="">
                            <?php else: ?>
                                <span class="muted small"><?= t('Ingen bild') ?></span>
                            <?php endif; ?>
                        </div>
                        <div class="brand-image-actions">
                            <input type="file" id="<?= h($key) ?>" name="<?= h($key) ?>" accept="image/png,image/jpeg,image/webp,image/gif">
                            <?php if ($url): ?>
                                <button type="submit" name="remove" value="<?= h($key) ?>" class="btn btn-small" formnovalidate
                                        data-confirm="<?= t('Ta bort bilden?') ?>"><?= t('Ta bort') ?></button>
                            <?php endif; ?>
                        </div>
                    </div>
                    <p class="hint"><?= h($hint) ?></p>
                </div>
            <?php endforeach; ?>

            <p class="hint"><?= t('PNG, JPG, WebP eller GIF, högst {size}. Bakgrunder krymps automatiskt så att sidorna laddar snabbt.', ['size' => format_megabytes(image_upload_limit())]) ?></p>
        </div>
    </div>

    <div class="form-actions">
        <button type="submit" class="btn btn-primary"><?= t('Spara') ?></button>
    </div>
</form>

<?php layout_footer(); ?>
