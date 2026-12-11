<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

$u = require_login();
$uid = (int) $u['id'];
$isLocal = $u['auth_source'] === 'local';

if (is_post()) {
    csrf_check();
    $action = post_str('action', 30);

    switch ($action) {
        case 'profile':
            $lang = post_str('lang', 5);
            Db::exec(
                'UPDATE users SET display_name = ?, email = ?, lang = ? WHERE id = ?',
                [
                    post_str('display_name', 190),
                    $isLocal ? post_str('email', 190) : $u['email'],
                    isset(Lang::AVAILABLE[$lang]) ? $lang : null,
                    $uid,
                ]
            );
            flash('success', t('Profilen sparades.'));
            break;

        case 'password':
            if (!$isLocal) {
                break;
            }
            $current = (string) ($_POST['current'] ?? '');
            $new = (string) ($_POST['new'] ?? '');
            if (!password_verify($current, (string) $u['password_hash'])) {
                flash('error', t('Nuvarande lösenord är fel.'));
            } elseif ($err = Auth::passwordPolicyError($new)) {
                flash('error', $err);
            } elseif ($new !== (string) ($_POST['new2'] ?? '')) {
                flash('error', t('Lösenorden matchar inte.'));
            } else {
                Db::exec('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $uid]);
                audit('password_changed');
                session_regenerate_id(true);
                flash('success', t('Lösenordet ändrades.'));
            }
            break;

        case 'totp_enable':
            $secret = $_SESSION['totp_setup'] ?? '';
            $step = $secret ? Totp::verify($secret, post_str('code', 10)) : null;
            if ($step === null) {
                flash('error', t('Felaktig kod, försök igen.'));
            } else {
                Db::exec(
                    'UPDATE users SET totp_secret_enc = ?, totp_enabled = 1, totp_last_step = ? WHERE id = ?',
                    [Crypto::encrypt($secret), $step, $uid]
                );
                unset($_SESSION['totp_setup']);
                audit('totp_enabled');
                flash('success', t('TOTP är aktiverat.'));
            }
            break;

        case 'totp_disable':
            $secret = Crypto::decrypt((string) $u['totp_secret_enc']);
            if ($secret === null || Totp::verify($secret, post_str('code', 10), (int) $u['totp_last_step']) === null) {
                flash('error', t('Felaktig kod.'));
            } elseif (Settings::get('require_mfa', '0') === '1'
                && (int) Db::val('SELECT COUNT(*) FROM passkeys WHERE user_id = ?', [$uid]) === 0) {
                flash('error', t('MFA krävs. Lägg till en passkey innan du stänger av TOTP.'));
            } else {
                Db::exec('UPDATE users SET totp_secret_enc = NULL, totp_enabled = 0 WHERE id = ?', [$uid]);
                audit('totp_disabled');
                flash('success', t('TOTP är avstängt.'));
            }
            break;

        case 'passkey_delete':
            $pkId = post_int('id');
            $left = (int) Db::val('SELECT COUNT(*) FROM passkeys WHERE user_id = ?', [$uid]);
            if (Settings::get('require_mfa', '0') === '1' && $isLocal && !(int) $u['totp_enabled'] && $left <= 1) {
                flash('error', t('MFA krävs. Du kan inte ta bort din sista passkey utan TOTP.'));
            } else {
                Db::exec('DELETE FROM passkeys WHERE id = ? AND user_id = ?', [$pkId, $uid]);
                audit('passkey_deleted', (string) $pkId);
                flash('success', t('Passkey borttagen.'));
            }
            break;
    }
    redirect('profile.php');
}

$u = Db::row('SELECT * FROM users WHERE id = ?', [$uid]);
$passkeys = Db::all('SELECT id, name, created_at, last_used FROM passkeys WHERE user_id = ? ORDER BY created_at', [$uid]);

$totpSetup = null;
if ($isLocal && !(int) $u['totp_enabled']) {
    if (empty($_SESSION['totp_setup']) || isset($_GET['newtotp'])) {
        $_SESSION['totp_setup'] = Totp::generateSecret();
    }
    $totpSetup = $_SESSION['totp_setup'];
}

Layout::header(t('Min profil'), 'profile.php');
?>
<h1><?= e(t('Min profil')) ?></h1>

<div class="grid2">
  <div class="card">
    <h2><?= e(t('Uppgifter')) ?></h2>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="profile">
      <label><?= e(t('Användarnamn')) ?><input value="<?= e($u['username']) ?>" disabled></label>
      <label><?= e(t('Namn')) ?><input name="display_name" value="<?= e($u['display_name']) ?>"></label>
      <label><?= e(t('E-post')) ?><input name="email" type="email" value="<?= e($u['email']) ?>" <?= $isLocal ? '' : 'disabled' ?>></label>
      <label><?= e(t('Språk')) ?>
        <select name="lang">
          <option value=""><?= e(t('Systemets standard')) ?></option>
          <?php foreach (Lang::AVAILABLE as $code => $label): ?>
            <option value="<?= e($code) ?>" <?= $u['lang'] === $code ? 'selected' : '' ?>><?= e($label) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <p class="muted small">
        <?= e(t('Roll')) ?>: <?= e(role_label($u['role'])) ?> ·
        <?= e(t('Inloggning')) ?>: <?= $isLocal ? e(t('Lokalt konto')) : 'Microsoft Entra ID' ?>
      </p>
      <button class="btn btn-primary" type="submit"><?= e(t('Spara')) ?></button>
    </form>
  </div>

  <?php if ($isLocal): ?>
  <div class="card">
    <h2><?= e(t('Byt lösenord')) ?></h2>
    <form method="post" autocomplete="off">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="password">
      <label><?= e(t('Nuvarande lösenord')) ?><input name="current" type="password" autocomplete="current-password" required></label>
      <label><?= e(t('Nytt lösenord (minst 12 tecken)')) ?><input name="new" type="password" minlength="12" autocomplete="new-password" required></label>
      <label><?= e(t('Upprepa nytt lösenord')) ?><input name="new2" type="password" minlength="12" autocomplete="new-password" required></label>
      <button class="btn" type="submit"><?= e(t('Byt lösenord')) ?></button>
    </form>
  </div>
  <?php endif; ?>
</div>

<div class="grid2">
  <?php if ($isLocal): ?>
  <div class="card">
    <h2><?= e(t('Tvåfaktor (TOTP)')) ?></h2>
    <?php if ((int) $u['totp_enabled']): ?>
      <p><span class="pill pill-ok"><?= e(t('Aktiverat')) ?></span></p>
      <form method="post" class="inline-form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="totp_disable">
        <input name="code" inputmode="numeric" maxlength="7" placeholder="123456" required>
        <button class="btn btn-danger" type="submit"><?= e(t('Stäng av TOTP')) ?></button>
      </form>
    <?php else: ?>
      <p><?= e(t('Skanna QR-koden med Microsoft Authenticator, Google Authenticator eller liknande och ange koden.')) ?></p>
      <div class="qr"><?= QrCode::svg(Totp::uri($totpSetup, $u['username'], Settings::get('totp_issuer', APP_NAME) ?: APP_NAME), 4) ?></div>
      <p class="small muted"><?= e(t('Eller ange nyckeln manuellt:')) ?> <code><?= e(chunk_split($totpSetup, 4, ' ')) ?></code></p>
      <form method="post" class="inline-form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="totp_enable">
        <input name="code" inputmode="numeric" maxlength="7" placeholder="123456" autocomplete="one-time-code" required>
        <button class="btn btn-primary" type="submit"><?= e(t('Aktivera')) ?></button>
      </form>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <?php if (Settings::get('passkeys_enabled', '1') === '1'): ?>
  <div class="card">
    <h2><?= e(t('Passkeys')) ?></h2>
    <p class="muted small"><?= e(t('En passkey loggar in dig utan lösenord, med Windows Hello, Touch ID, telefon eller säkerhetsnyckel.')) ?></p>
    <?php if ($passkeys): ?>
    <table class="table compact">
      <thead><tr><th><?= e(t('Namn')) ?></th><th><?= e(t('Skapad')) ?></th><th><?= e(t('Senast använd')) ?></th><th></th></tr></thead>
      <tbody>
      <?php foreach ($passkeys as $pk): ?>
        <tr>
          <td><?= e($pk['name']) ?></td>
          <td><?= e(fmt_date($pk['created_at'])) ?></td>
          <td><?= e(fmt_date($pk['last_used'], true)) ?></td>
          <td class="right">
            <form method="post" class="confirm-form">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="passkey_delete">
              <input type="hidden" name="id" value="<?= (int) $pk['id'] ?>">
              <button class="btn btn-small btn-danger" type="submit"><?= e(t('Ta bort')) ?></button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php else: ?>
      <p class="muted"><?= e(t('Inga passkeys registrerade.')) ?></p>
    <?php endif; ?>
    <button class="btn btn-primary" type="button" id="passkey-register"
            data-options="<?= e(url('webauthn.php?a=register_options')) ?>"
            data-verify="<?= e(url('webauthn.php?a=register_verify')) ?>">
      + <?= e(t('Lägg till passkey')) ?>
    </button>
  </div>
  <?php endif; ?>
</div>
<?php
Layout::footer();
