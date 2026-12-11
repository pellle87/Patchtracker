<?php
declare(strict_types=1);

final class Layout
{
    public static function header(string $title, string $active = ''): void
    {
        $u = current_user();
        $v = rawurlencode(APP_VERSION);
        $config = [
            'base' => base_path(),
            'csrf' => $u ? csrf_token() : '',
            'lang' => Lang::current(),
            'strings' => Lang::jsStrings(),
        ];
        ?>
<!DOCTYPE html>
<html lang="<?= e(Lang::current()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> – <?= e(APP_NAME) ?></title>
<link rel="icon" href="<?= e(url('assets/favicon.svg')) ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= $v ?>">
<script type="application/json" id="pt-config"><?= json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
<script src="<?= e(url('assets/vendor/jquery-3.6.1.min.js')) ?>"></script>
<script src="<?= e(url('assets/js/app.js')) ?>?v=<?= $v ?>"></script>
</head>
<body>
<?php if ($u): ?>
<header class="topbar">
  <a class="brand" href="<?= e(url('index.php')) ?>"><span class="logo">◆</span> <?= e(APP_NAME) ?></a>
  <button class="nav-toggle" type="button" aria-label="Menu">☰</button>
  <nav class="mainnav">
    <?= self::link('index.php', t('Översikt'), $active) ?>
    <?= self::link('servers.php', t('Servrar'), $active) ?>
    <?= self::link('services.php', t('Tjänster'), $active) ?>
    <?= self::link('schedules.php', t('Patchscheman'), $active) ?>
    <?= self::link('checklists.php', t('Checklistor'), $active) ?>
    <?= self::link('history.php', t('Historik'), $active) ?>
    <?php if (has_role('admin')): ?>
    <div class="dropdown">
      <button type="button" class="dropdown-toggle <?= in_array($active, ['users.php', 'settings.php', 'update.php', 'audit.php'], true) ? 'active' : '' ?>">
        <?= e(t('Admin')) ?><?php if (Updater::updateAvailable()): ?> <span class="badge badge-warn">1</span><?php endif; ?> ▾
      </button>
      <div class="dropdown-menu">
        <?= self::link('users.php', t('Användare'), $active) ?>
        <?= self::link('settings.php', t('Inställningar'), $active) ?>
        <?= self::link('update.php', t('Uppdatering'), $active) ?>
        <?= self::link('audit.php', t('Händelselogg'), $active) ?>
      </div>
    </div>
    <?php endif; ?>
  </nav>
  <div class="dropdown usermenu">
    <button type="button" class="dropdown-toggle"><?= e($u['display_name'] ?: $u['username']) ?> ▾</button>
    <div class="dropdown-menu right">
      <span class="dropdown-info"><?= e(role_label($u['role'])) ?></span>
      <?= self::link('profile.php', t('Min profil'), $active) ?>
      <a href="<?= e(url('logout.php')) ?>"><?= e(t('Logga ut')) ?></a>
      <span class="dropdown-info small"><?= e(APP_NAME) ?> v<?= e(APP_VERSION) ?></span>
    </div>
  </div>
</header>
<?php endif; ?>
<main class="<?= $u ? 'container' : 'container narrow' ?>">
<?php foreach (take_flashes() as $f): ?>
  <div class="alert alert-<?= e($f['type']) ?>"><?= e($f['msg']) ?></div>
<?php endforeach; ?>
        <?php
    }

    private static function link(string $file, string $label, string $active): string
    {
        $cls = $file === $active ? ' class="active"' : '';
        return '<a href="' . e(url($file)) . '"' . $cls . '>' . e($label) . '</a>';
    }

    public static function footer(): void
    {
        ?>
</main>
<div id="toast" class="toast" hidden></div>
</body>
</html>
        <?php
    }
}
