<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

if (isset($_GET['lang']) && isset(Lang::AVAILABLE[$_GET['lang']])) {
    $_SESSION['lang'] = $_GET['lang'];
    Lang::set($_GET['lang']);
}
if (current_user()) {
    redirect('index.php');
}
if (!Db::val('SELECT id FROM users LIMIT 1')) {
    redirect('install.php');
}

$error = '';
$step = Auth::pendingMfaUser() ? 'totp' : 'password';

$afterLogin = function (): never {
    $to = $_SESSION['after_login'] ?? '';
    unset($_SESSION['after_login']);
    // Only allow local paths.
    if (is_string($to) && str_starts_with($to, base_path() . '/') && preg_match('#^/[^/\\\\]#', $to)
        && !preg_match('/[\r\n]/', $to)) {
        header('Location: ' . $to);
        exit;
    }
    redirect('index.php');
};

if (is_post()) {
    csrf_check();
    $action = post_str('action', 20);

    if ($action === 'cancel') {
        unset($_SESSION['pending_mfa']);
        redirect('login.php');
    }

    if ($action === 'password') {
        $username = post_str('username', 190);
        $password = (string) ($_POST['password'] ?? '');
        if (Auth::isRateLimited($username)) {
            $error = t('För många misslyckade försök. Vänta en stund och försök igen.');
        } else {
            $user = Auth::checkPassword($username, $password);
            if (!$user) {
                Auth::recordFailure($username);
                audit('login_failed', $username);
                $error = t('Fel användarnamn eller lösenord.');
            } elseif ((int) $user['totp_enabled'] === 1) {
                Auth::startMfa((int) $user['id']);
                $step = 'totp';
            } else {
                Auth::completeLogin((int) $user['id'], 'password');
                $afterLogin();
            }
        }
    }

    if ($action === 'totp') {
        $pending = Auth::pendingMfaUser();
        if (!$pending) {
            $error = t('Inloggningen tog för lång tid, försök igen.');
            $step = 'password';
        } elseif (Auth::verifyPendingTotp(post_str('code', 10))) {
            $afterLogin();
        } else {
            Auth::recordFailure($pending['username']);
            audit('totp_failed', $pending['username']);
            $error = t('Felaktig kod.');
            $step = Auth::pendingMfaUser() ? 'totp' : 'password';
        }
    }
}

$entra = Entra::enabled();
$passkeysAllowed = Settings::get('passkeys_enabled', '1') === '1';
$localAllowed = Settings::get('local_login_enabled', '1') === '1' || isset($_GET['local']);

Layout::header(t('Logga in'));
?>
<div class="card login-card">
  <h1 class="center"><span class="logo">◆</span> <?= e(APP_NAME) ?></h1>
  <?php if (isset($_GET['installed'])): ?>
    <div class="alert alert-success"><?= e(t('Installationen är klar. Logga in med ditt administratörskonto.')) ?></div>
  <?php endif; ?>
  <?php if (isset($_GET['err']) && !empty($_SESSION['login_error'])): ?>
    <div class="alert alert-error"><?= e($_SESSION['login_error']) ?></div>
    <?php unset($_SESSION['login_error']); ?>
  <?php endif; ?>
  <?php if ($error): ?>
    <div class="alert alert-error"><?= e($error) ?></div>
  <?php endif; ?>

  <?php if ($step === 'totp'): ?>
    <form method="post" autocomplete="off">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="totp">
      <p><?= e(t('Ange den 6-siffriga koden från din autentiseringsapp.')) ?></p>
      <label><?= e(t('Kod')) ?>
        <input name="code" inputmode="numeric" pattern="[0-9 ]{6,7}" maxlength="7" autocomplete="one-time-code" autofocus required>
      </label>
      <button class="btn btn-primary btn-block" type="submit"><?= e(t('Verifiera')) ?></button>
    </form>
    <form method="post" class="mt">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="cancel">
      <button class="btn btn-link" type="submit"><?= e(t('Avbryt')) ?></button>
    </form>
  <?php else: ?>
    <?php if ($entra): ?>
      <a class="btn btn-entra btn-block" href="<?= e(url('entra_start.php')) ?>">
        <span class="ms-logo"><i></i><i></i><i></i><i></i></span> <?= e(t('Logga in med Microsoft')) ?>
      </a>
    <?php endif; ?>
    <?php if ($passkeysAllowed): ?>
      <button class="btn btn-block mt" type="button" id="passkey-login"
              data-options="<?= e(url('webauthn.php?a=login_options')) ?>"
              data-verify="<?= e(url('webauthn.php?a=login_verify')) ?>"
              data-csrf="<?= e(csrf_token()) ?>">
        🔑 <?= e(t('Logga in med passkey')) ?>
      </button>
      <div id="passkey-error" class="alert alert-error mt" hidden></div>
    <?php endif; ?>
    <?php if ($localAllowed): ?>
      <?php if ($entra || $passkeysAllowed): ?><div class="divider"><span><?= e(t('eller')) ?></span></div><?php endif; ?>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="password">
        <label><?= e(t('Användarnamn')) ?><input name="username" autocomplete="username webauthn" required></label>
        <label><?= e(t('Lösenord')) ?><input name="password" type="password" autocomplete="current-password" required></label>
        <button class="btn btn-primary btn-block" type="submit"><?= e(t('Logga in')) ?></button>
      </form>
    <?php endif; ?>
  <?php endif; ?>
  <p class="center muted small mt">
    <a href="?lang=sv">Svenska</a> · <a href="?lang=en">English</a>
  </p>
</div>
<?php
Layout::footer();
