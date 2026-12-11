<?php
declare(strict_types=1);

define('PT_INSTALLER', true);
require __DIR__ . '/../src/bootstrap.php';

session_name('PTSESSID');
session_start();
send_security_headers();
Lang::set($_SESSION['lang'] ?? 'sv');
if (isset($_GET['lang'])) {
    $_SESSION['lang'] = $_GET['lang'] === 'en' ? 'en' : 'sv';
    Lang::set($_SESSION['lang']);
}

$cfg = app_config();
$needDb = $cfg === null;

// Installer is only available until the first user exists.
if (!$needDb) {
    try {
        Db::pdo();
        Migrator::run();
        if ((int) Db::val('SELECT COUNT(*) FROM users') > 0) {
            header('Location: ' . url('login.php'));
            exit;
        }
    } catch (Throwable $e) {
        $dbError = $e->getMessage();
    }
}

$errors = [];
$values = [
    'db_host' => 'localhost', 'db_port' => '3306', 'db_name' => 'patchtracker', 'db_user' => 'patchtracker',
    'username' => 'admin', 'display_name' => 'Administrator', 'email' => '',
];

if (is_post()) {
    csrf_check();
    foreach ($values as $k => $_) {
        $values[$k] = post_str($k, 190);
    }
    $password = (string) ($_POST['password'] ?? '');
    $password2 = (string) ($_POST['password2'] ?? '');

    if (!preg_match('/^[A-Za-z0-9._@\-]{3,190}$/', $values['username'])) {
        $errors[] = t('Ogiltigt användarnamn.');
    }
    if ($err = Auth::passwordPolicyError($password)) {
        $errors[] = $err;
    }
    if ($password !== $password2) {
        $errors[] = t('Lösenorden matchar inte.');
    }

    $newCfg = null;
    if ($needDb && !$errors) {
        $newCfg = [
            'db_host' => $values['db_host'],
            'db_port' => (int) $values['db_port'],
            'db_name' => $values['db_name'],
            'db_user' => $values['db_user'],
            'db_pass' => (string) ($_POST['db_pass'] ?? ''),
        ];
        try {
            $pdo = Db::connectWith($newCfg);
            Migrator::runFile(APP_ROOT . '/sql/schema.sql', $pdo);
        } catch (Throwable $e) {
            $errors[] = t('Kunde inte ansluta till databasen: {e}', ['e' => $e->getMessage()]);
        }
        if (!$errors) {
            $php = "<?php\nreturn " . var_export($newCfg, true) . ";\n";
            if (@file_put_contents(APP_ROOT . '/config/config.php', $php) === false) {
                $errors[] = t('Kunde inte skriva config/config.php. Kontrollera rättigheter.');
            } else {
                @chmod(APP_ROOT . '/config/config.php', 0640);
                app_config(true);
            }
        }
    }

    if (!$errors) {
        try {
            Migrator::run();
            if ((int) Db::val('SELECT COUNT(*) FROM users') > 0) {
                throw new RuntimeException('Already installed');
            }
            Db::exec(
                "INSERT INTO users (username, display_name, email, password_hash, role, auth_source) VALUES (?, ?, ?, ?, 'admin', 'local')",
                [$values['username'], $values['display_name'], $values['email'], password_hash($password, PASSWORD_DEFAULT)]
            );
            Settings::set('default_lang', Lang::current());
            Crypto::encrypt('init'); // creates data/app.key
            session_regenerate_id(true);
            $_SESSION = [];
            header('Location: ' . url('login.php?installed=1'));
            exit;
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        }
    }
}

$dataWritable = is_dir(DATA_DIR) ? is_writable(DATA_DIR) : is_writable(dirname(DATA_DIR));
$configWritable = !$needDb || is_writable(APP_ROOT . '/config');
?>
<!DOCTYPE html>
<html lang="<?= e(Lang::current()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(t('Installation')) ?> – <?= e(APP_NAME) ?></title>
<link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>">
</head>
<body>
<main class="container narrow">
  <div class="card">
    <h1><span class="logo">◆</span> <?= e(APP_NAME) ?> – <?= e(t('Installation')) ?></h1>
    <p class="muted">
      <a href="?lang=sv">Svenska</a> · <a href="?lang=en">English</a> · v<?= e(APP_VERSION) ?>
    </p>
    <?php if (!empty($dbError)): ?>
      <div class="alert alert-error"><?= e(t('Databasfel: {e}', ['e' => $dbError])) ?></div>
    <?php endif; ?>
    <?php if (!$dataWritable): ?>
      <div class="alert alert-error"><?= e(t('Mappen data/ måste vara skrivbar för webbservern.')) ?></div>
    <?php endif; ?>
    <?php if (!$configWritable): ?>
      <div class="alert alert-error"><?= e(t('Mappen config/ måste vara skrivbar under installationen.')) ?></div>
    <?php endif; ?>
    <?php foreach ($errors as $err): ?>
      <div class="alert alert-error"><?= e($err) ?></div>
    <?php endforeach; ?>

    <form method="post" autocomplete="off">
      <?= csrf_field() ?>
      <?php if ($needDb): ?>
      <h2><?= e(t('Databas (MariaDB)')) ?></h2>
      <div class="grid2">
        <label><?= e(t('Server')) ?><input name="db_host" value="<?= e($values['db_host']) ?>" required></label>
        <label><?= e(t('Port')) ?><input name="db_port" type="number" value="<?= e($values['db_port']) ?>" required></label>
        <label><?= e(t('Databasnamn')) ?><input name="db_name" value="<?= e($values['db_name']) ?>" required></label>
        <label><?= e(t('Databasanvändare')) ?><input name="db_user" value="<?= e($values['db_user']) ?>" required></label>
        <label><?= e(t('Databaslösenord')) ?><input name="db_pass" type="password"></label>
      </div>
      <?php endif; ?>
      <h2><?= e(t('Första administratören')) ?></h2>
      <div class="grid2">
        <label><?= e(t('Användarnamn')) ?><input name="username" value="<?= e($values['username']) ?>" required></label>
        <label><?= e(t('Namn')) ?><input name="display_name" value="<?= e($values['display_name']) ?>"></label>
        <label><?= e(t('E-post')) ?><input name="email" type="email" value="<?= e($values['email']) ?>"></label>
        <span></span>
        <label><?= e(t('Lösenord (minst 12 tecken)')) ?><input name="password" type="password" minlength="12" required></label>
        <label><?= e(t('Upprepa lösenord')) ?><input name="password2" type="password" minlength="12" required></label>
      </div>
      <button class="btn btn-primary" type="submit"><?= e(t('Installera')) ?></button>
    </form>
  </div>
</main>
</body>
</html>
