<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

$me = require_role('admin');

$adminCount = fn(): int => (int) Db::val("SELECT COUNT(*) FROM users WHERE role = 'admin' AND active = 1");

if (is_post()) {
    csrf_check();
    $action = post_str('action', 20);
    $id = post_int('id');
    $target = $id ? Db::row('SELECT * FROM users WHERE id = ?', [$id]) : null;
    $role = post_str('role', 10);
    $role = isset(ROLE_LEVEL[$role]) ? $role : 'viewer';

    switch ($action) {
        case 'create':
            $username = post_str('username', 190);
            $pw = (string) ($_POST['password'] ?? '');
            if (!preg_match('/^[A-Za-z0-9._@\-]{3,190}$/', $username)) {
                flash('error', t('Ogiltigt användarnamn.'));
            } elseif (Db::val('SELECT COUNT(*) FROM users WHERE username = ?', [$username]) > 0) {
                flash('error', t('Användarnamnet finns redan.'));
            } elseif ($err = Auth::passwordPolicyError($pw)) {
                flash('error', $err);
            } else {
                Db::exec(
                    "INSERT INTO users (username, display_name, email, password_hash, role, auth_source) VALUES (?, ?, ?, ?, ?, 'local')",
                    [$username, post_str('display_name', 190), post_str('email', 190), password_hash($pw, PASSWORD_DEFAULT), $role]
                );
                audit('user_created', $username . ' (' . $role . ')');
                flash('success', t('Användaren skapades.'));
            }
            break;

        case 'update':
            if (!$target) {
                break;
            }
            $active = isset($_POST['active']) ? 1 : 0;
            $losesAdmin = $target['role'] === 'admin' && ($role !== 'admin' || !$active);
            if ($losesAdmin && $adminCount() <= 1) {
                flash('error', t('Det måste finnas minst en aktiv administratör.'));
                break;
            }
            Db::exec(
                'UPDATE users SET display_name = ?, email = ?, role = ?, active = ? WHERE id = ?',
                [post_str('display_name', 190), post_str('email', 190), $role, $active, $id]
            );
            $pw = (string) ($_POST['password'] ?? '');
            if ($pw !== '' && $target['auth_source'] === 'local') {
                if ($err = Auth::passwordPolicyError($pw)) {
                    flash('error', $err);
                    break;
                }
                Db::exec('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $id]);
                audit('password_reset', $target['username']);
            }
            audit('user_updated', $target['username'] . ' (' . $role . ($active ? '' : ', inactive') . ')');
            flash('success', t('Användaren sparades.'));
            break;

        case 'reset_mfa':
            if ($target) {
                Db::exec('UPDATE users SET totp_secret_enc = NULL, totp_enabled = 0 WHERE id = ?', [$id]);
                Db::exec('DELETE FROM passkeys WHERE user_id = ?', [$id]);
                audit('mfa_reset', $target['username']);
                flash('success', t('TOTP och passkeys är borttagna för {u}.', ['u' => $target['username']]));
            }
            break;

        case 'delete':
            if (!$target) {
                break;
            }
            if ((int) $target['id'] === (int) $me['id']) {
                flash('error', t('Du kan inte ta bort dig själv.'));
            } elseif ($target['role'] === 'admin' && $adminCount() <= 1) {
                flash('error', t('Det måste finnas minst en aktiv administratör.'));
            } else {
                Db::exec('DELETE FROM users WHERE id = ?', [$id]);
                audit('user_deleted', $target['username']);
                flash('success', t('Användaren togs bort.'));
            }
            break;
    }
    redirect('users.php');
}

$users = Db::all(
    'SELECT u.*, (SELECT COUNT(*) FROM passkeys p WHERE p.user_id = u.id) AS passkey_count FROM users u ORDER BY u.username'
);

Layout::header(t('Användare'), 'users.php');
?>
<div class="page-head">
  <h1><?= e(t('Användare')) ?></h1>
  <div class="actions">
    <button class="btn btn-primary" type="button" data-modal="#create-modal" data-reset="1">+ <?= e(t('Ny användare')) ?></button>
  </div>
</div>

<div class="card no-pad">
<table class="table">
  <thead>
    <tr>
      <th><?= e(t('Användarnamn')) ?></th>
      <th><?= e(t('Namn')) ?></th>
      <th><?= e(t('Roll')) ?></th>
      <th><?= e(t('Inloggning')) ?></th>
      <th><?= e(t('MFA')) ?></th>
      <th><?= e(t('Senast inloggad')) ?></th>
      <th></th>
    </tr>
  </thead>
  <tbody>
  <?php foreach ($users as $usr): ?>
    <tr class="<?= $usr['active'] ? '' : 'inactive' ?>">
      <td><strong><?= e($usr['username']) ?></strong><?php if (!$usr['active']): ?> <span class="pill"><?= e(t('Inaktiv')) ?></span><?php endif; ?></td>
      <td><?= e($usr['display_name']) ?><div class="small muted"><?= e($usr['email']) ?></div></td>
      <td><?= e(role_label($usr['role'])) ?></td>
      <td><?= $usr['auth_source'] === 'entra' ? 'Entra ID' : e(t('Lokal')) ?><?= $usr['auth_source'] === 'local' && $usr['entra_oid'] ? ' + Entra' : '' ?></td>
      <td class="small">
        <?php if ($usr['totp_enabled']): ?><span class="pill pill-ok">TOTP</span><?php endif; ?>
        <?php if ($usr['passkey_count']): ?><span class="pill pill-ok"><?= (int) $usr['passkey_count'] ?> passkey</span><?php endif; ?>
        <?php if ($usr['auth_source'] === 'entra'): ?><span class="pill">Entra</span><?php endif; ?>
      </td>
      <td class="small"><?= e(fmt_date($usr['last_login'], true)) ?></td>
      <td class="right">
        <button class="btn btn-small" type="button" data-modal="#edit-modal"
                data-fill='<?= e(json_encode([
                    'id' => (int) $usr['id'], 'username_label' => $usr['username'], 'display_name' => $usr['display_name'],
                    'email' => $usr['email'], 'role' => $usr['role'], 'active' => (bool) $usr['active'],
                    'is_local' => $usr['auth_source'] === 'local',
                ])) ?>'><?= e(t('Redigera')) ?></button>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>

<div class="modal" id="create-modal" hidden>
  <div class="modal-box">
    <h2><?= e(t('Ny lokal användare')) ?></h2>
    <p class="small muted"><?= e(t('Entra-användare skapas automatiskt vid första inloggningen om det är aktiverat under Inställningar.')) ?></p>
    <form method="post" autocomplete="off">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create">
      <div class="grid2">
        <label><?= e(t('Användarnamn')) ?><input name="username" required maxlength="190"></label>
        <label><?= e(t('Namn')) ?><input name="display_name" maxlength="190"></label>
        <label><?= e(t('E-post')) ?><input name="email" type="email" maxlength="190"></label>
        <label><?= e(t('Roll')) ?>
          <select name="role">
            <?php foreach (array_keys(ROLE_LEVEL) as $r): ?><option value="<?= $r ?>"><?= e(role_label($r)) ?></option><?php endforeach; ?>
          </select>
        </label>
        <label><?= e(t('Lösenord (minst 12 tecken)')) ?><input name="password" type="password" minlength="12" required autocomplete="new-password"></label>
      </div>
      <div class="modal-actions">
        <button class="btn" type="button" data-close><?= e(t('Avbryt')) ?></button>
        <button class="btn btn-primary" type="submit"><?= e(t('Skapa')) ?></button>
      </div>
    </form>
  </div>
</div>

<div class="modal" id="edit-modal" hidden>
  <div class="modal-box">
    <h2><?= e(t('Redigera')) ?> – <span data-text="username_label"></span></h2>
    <form method="post" autocomplete="off">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="update">
      <input type="hidden" name="id" value="0">
      <div class="grid2">
        <label><?= e(t('Namn')) ?><input name="display_name" maxlength="190"></label>
        <label><?= e(t('E-post')) ?><input name="email" type="email" maxlength="190"></label>
        <label><?= e(t('Roll')) ?>
          <select name="role">
            <?php foreach (array_keys(ROLE_LEVEL) as $r): ?><option value="<?= $r ?>"><?= e(role_label($r)) ?></option><?php endforeach; ?>
          </select>
        </label>
        <label data-show-if="is_local"><?= e(t('Nytt lösenord (lämna tomt)')) ?><input name="password" type="password" minlength="12" autocomplete="new-password"></label>
      </div>
      <label class="check"><input type="checkbox" name="active" value="1"> <?= e(t('Aktiv')) ?></label>
      <div class="modal-actions">
        <button class="btn" type="button" data-close><?= e(t('Avbryt')) ?></button>
        <button class="btn btn-primary" type="submit"><?= e(t('Spara')) ?></button>
      </div>
    </form>
    <div class="modal-extra">
      <form method="post" class="confirm-form inline">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="reset_mfa">
        <input type="hidden" name="id" value="0">
        <button class="btn btn-small" type="submit"><?= e(t('Återställ MFA')) ?></button>
      </form>
      <form method="post" class="confirm-form inline">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="id" value="0">
        <button class="btn btn-small btn-danger" type="submit"><?= e(t('Ta bort användaren')) ?></button>
      </form>
    </div>
  </div>
</div>
<?php
Layout::footer();
