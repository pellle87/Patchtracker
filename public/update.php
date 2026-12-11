<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

require_role('admin');

$log = [];
$error = '';
if (is_post()) {
    csrf_check();
    $action = post_str('action', 20);
    try {
        if ($action === 'check') {
            Updater::check();
            flash('success', t('Sökte efter uppdateringar.'));
            redirect('update.php');
        }
        if ($action === 'apply') {
            @set_time_limit(300);
            $log = Updater::apply();
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
        audit('update_failed', $error);
    }
}

$c = Updater::cached();
$available = Updater::updateAvailable();
$problems = Updater::canSelfUpdate();
$mldsa = ReleaseSignature::canVerifyMlDsa();

Layout::header(t('Uppdatering'), 'update.php');
?>
<h1><?= e(t('Uppdatering')) ?></h1>

<?php if ($error): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
<?php if ($log): ?>
  <div class="alert alert-success">
    <ul class="plain"><?php foreach ($log as $l): ?><li><?= e($l) ?></li><?php endforeach; ?></ul>
    <a class="btn btn-small mt" href="<?= e(url('index.php')) ?>"><?= e(t('Fortsätt')) ?></a>
  </div>
<?php endif; ?>

<div class="card">
  <div class="grid3">
    <div><span class="label"><?= e(t('Installerad version')) ?></span><strong>v<?= e(APP_VERSION) ?></strong></div>
    <div><span class="label"><?= e(t('Senaste version')) ?></span>
      <strong><?= $c && !empty($c['version']) ? 'v' . e($c['version']) : '–' ?></strong>
      <?php if ($available): ?><span class="pill pill-warn"><?= e(t('Ny version')) ?></span><?php elseif ($c && !empty($c['version'])): ?><span class="pill pill-ok"><?= e(t('Aktuell')) ?></span><?php endif; ?>
    </div>
    <div><span class="label"><?= e(t('Senast kontrollerad')) ?></span><?= $c ? e(date('Y-m-d H:i', (int) $c['checked'])) : '–' ?></div>
  </div>
  <p class="small muted mt">
    <?= e(t('Källa')) ?>: <a href="https://github.com/<?= e(APP_REPO) ?>/releases" rel="noopener" target="_blank">github.com/<?= e(APP_REPO) ?></a>
    · <?= e(t('Signaturkontroll')) ?>: Ed25519 + <?= $mldsa ? 'ML-DSA-65' : e(t('ML-DSA-65 (kräver OpenSSL 3.5, saknas på servern)')) ?>
  </p>
  <form method="post" class="inline">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="check">
    <button class="btn" type="submit"><?= e(t('Sök efter uppdateringar')) ?></button>
  </form>
  <?php if ($available && !$problems): ?>
  <form method="post" class="inline confirm-form" data-confirm="<?= e(t('Installera version {v} nu? En säkerhetskopia av koden sparas i data/backups.', ['v' => $c['version']])) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="apply">
    <button class="btn btn-primary" type="submit"><?= e(t('Installera v{v}', ['v' => $c['version']])) ?></button>
  </form>
  <?php endif; ?>
</div>

<?php if ($available && $problems): ?>
<div class="card">
  <h2><?= e(t('Så uppdaterar du')) ?></h2>
  <?php if (IS_DOCKER): ?>
    <p><?= e(t('Den här installationen körs i Docker. Hämta den nya imagen och starta om containern:')) ?></p>
    <pre>docker compose pull
docker compose up -d</pre>
    <p class="small muted"><?= e(t('Databasen migreras automatiskt när den nya containern startar.')) ?></p>
  <?php else: ?>
    <ul><?php foreach ($problems as $p): ?><li><?= e($p) ?></li><?php endforeach; ?></ul>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($c && !empty($c['notes'])): ?>
<div class="card">
  <h2><?= e(t('Ändringar i v{v}', ['v' => $c['version']])) ?></h2>
  <pre class="release-notes"><?= e($c['notes']) ?></pre>
</div>
<?php endif; ?>
<?php
Layout::footer();
