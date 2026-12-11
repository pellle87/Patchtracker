<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

require_role('admin');

$bools = ['trust_proxy', 'require_mfa', 'local_login_enabled', 'passkeys_enabled', 'update_check',
    'entra_enabled', 'entra_auto_create', 'entra_link_existing'];

if (is_post()) {
    csrf_check();
    $section = post_str('section', 20);

    if ($section === 'general') {
        $appUrl = rtrim(post_str('app_url', 300), '/');
        if ($appUrl !== '' && !preg_match('#^https?://[A-Za-z0-9.\-]+(:\d+)?(/[A-Za-z0-9._~\-/]*)?$#', $appUrl)) {
            flash('error', t('Ogiltig adress. Ange t.ex. https://patch.example.com'));
            redirect('settings.php');
        }
        Settings::set('app_url', $appUrl);
        $lang = post_str('default_lang', 5);
        Settings::set('default_lang', isset(Lang::AVAILABLE[$lang]) ? $lang : 'sv');
        Settings::set('patch_warn_days', (string) max(1, min(365, post_int('patch_warn_days'))));
        Settings::set('session_timeout_min', (string) max(5, min(1440, post_int('session_timeout_min'))));
        Settings::set('totp_issuer', post_str('totp_issuer', 50) ?: APP_NAME);
        foreach (['trust_proxy', 'require_mfa', 'local_login_enabled', 'passkeys_enabled', 'update_check'] as $b) {
            Settings::set($b, isset($_POST[$b]) ? '1' : '0');
        }
        if (Settings::get('local_login_enabled') === '0' && !Entra::enabled() && Settings::get('passkeys_enabled') === '0') {
            Settings::set('local_login_enabled', '1');
            flash('warning', t('Lokal inloggning hölls påslagen eftersom ingen annan inloggningsmetod är aktiv.'));
        }
        audit('settings_general');
        flash('success', t('Inställningarna sparades.'));
    }

    if ($section === 'entra') {
        $tenant = post_str('entra_tenant_id', 64);
        $client = post_str('entra_client_id', 64);
        $guid = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/';
        if (($tenant !== '' && !preg_match($guid, $tenant)) || ($client !== '' && !preg_match($guid, $client))) {
            flash('error', t('Tenant-ID och klient-ID ska vara GUID:er.'));
            redirect('settings.php#entra');
        }
        Settings::set('entra_tenant_id', $tenant);
        Settings::set('entra_client_id', $client);
        $secret = (string) ($_POST['entra_client_secret'] ?? '');
        if ($secret !== '') {
            Settings::set('entra_client_secret', mb_substr(trim($secret), 0, 500));
        }
        if (isset($_POST['entra_clear_secret'])) {
            Settings::set('entra_client_secret', '');
        }
        foreach (['entra_enabled', 'entra_auto_create', 'entra_link_existing'] as $b) {
            Settings::set($b, isset($_POST[$b]) ? '1' : '0');
        }
        $def = post_str('entra_default_role', 10);
        Settings::set('entra_default_role', in_array($def, ['none', 'viewer', 'operator', 'admin'], true) ? $def : 'viewer');

        $map = [];
        $groups = $_POST['map_group'] ?? [];
        $roles = $_POST['map_role'] ?? [];
        if (is_array($groups) && is_array($roles)) {
            foreach ($groups as $i => $g) {
                $g = strtolower(trim((string) $g));
                $r = (string) ($roles[$i] ?? '');
                if ($g !== '' && preg_match($guid, $g) && isset(ROLE_LEVEL[$r])) {
                    $map[] = ['group' => $g, 'role' => $r, 'label' => mb_substr(trim((string) ($_POST['map_label'][$i] ?? '')), 0, 100)];
                }
            }
        }
        Settings::set('entra_group_map', json_encode($map));
        audit('settings_entra');
        flash('success', t('Inställningarna sparades.'));
    }
    redirect('settings.php');
}

$s = fn(string $k, string $d = ''): string => (string) Settings::get($k, $d);
$checked = fn(string $k, string $d = '0'): string => Settings::get($k, $d) === '1' ? 'checked' : '';
$groupMap = json_decode($s('entra_group_map', '[]'), true) ?: [];

Layout::header(t('Inställningar'), 'settings.php');
?>
<h1><?= e(t('Inställningar')) ?></h1>

<form method="post" class="card">
  <?= csrf_field() ?>
  <input type="hidden" name="section" value="general">
  <h2><?= e(t('Allmänt')) ?></h2>
  <div class="grid2">
    <label><?= e(t('Systemets adress (URL)')) ?>
      <input name="app_url" value="<?= e($s('app_url')) ?>" placeholder="<?= e(app_url()) ?>">
      <span class="hint"><?= e(t('Används för passkeys och Entra. Lämna tomt för att använda adressen i webbläsaren.')) ?></span>
    </label>
    <label><?= e(t('Standardspråk')) ?>
      <select name="default_lang">
        <?php foreach (Lang::AVAILABLE as $code => $label): ?>
          <option value="<?= $code ?>" <?= $s('default_lang', 'sv') === $code ? 'selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label><?= e(t('Varna när en server inte patchats på (dagar)')) ?>
      <input type="number" name="patch_warn_days" min="1" max="365" value="<?= e($s('patch_warn_days', '35')) ?>">
    </label>
    <label><?= e(t('Utloggning vid inaktivitet (minuter)')) ?>
      <input type="number" name="session_timeout_min" min="5" max="1440" value="<?= e($s('session_timeout_min', '480')) ?>">
    </label>
    <label><?= e(t('Namn i autentiseringsappen')) ?>
      <input name="totp_issuer" maxlength="50" value="<?= e($s('totp_issuer', APP_NAME)) ?>">
    </label>
  </div>
  <label class="check"><input type="checkbox" name="local_login_enabled" value="1" <?= $checked('local_login_enabled', '1') ?>> <?= e(t('Tillåt inloggning med lokalt användarnamn och lösenord')) ?></label>
  <p class="hint indent"><?= e(t('Om avstängt kan lokal inloggning ändå nås via login.php?local=1 (nödåtkomst).')) ?></p>
  <label class="check"><input type="checkbox" name="passkeys_enabled" value="1" <?= $checked('passkeys_enabled', '1') ?>> <?= e(t('Tillåt passkeys')) ?></label>
  <label class="check"><input type="checkbox" name="require_mfa" value="1" <?= $checked('require_mfa') ?>> <?= e(t('Kräv TOTP eller passkey för lokala konton')) ?></label>
  <label class="check"><input type="checkbox" name="trust_proxy" value="1" <?= $checked('trust_proxy') ?>> <?= e(t('Bakom omvänd proxy (lita på X-Forwarded-*)')) ?></label>
  <label class="check"><input type="checkbox" name="update_check" value="1" <?= $checked('update_check', '1') ?>> <?= e(t('Leta automatiskt efter uppdateringar')) ?></label>
  <button class="btn btn-primary" type="submit"><?= e(t('Spara')) ?></button>
</form>

<form method="post" class="card" id="entra">
  <?= csrf_field() ?>
  <input type="hidden" name="section" value="entra">
  <h2>Microsoft Entra ID</h2>
  <p class="small muted">
    <?= e(t('Skapa en appregistrering i Entra (Web-plattform) med denna omdirigerings-URI:')) ?>
    <code class="copy"><?= e(Entra::redirectUri()) ?></code><br>
    <?= e(t('För grupp → roll: lägg till anspråket "groups" (säkerhetsgrupper) under Token configuration.')) ?>
  </p>
  <label class="check"><input type="checkbox" name="entra_enabled" value="1" <?= $checked('entra_enabled') ?>> <?= e(t('Aktivera inloggning med Microsoft')) ?></label>
  <div class="grid3">
    <label><?= e(t('Tenant-ID (katalog-ID)')) ?><input name="entra_tenant_id" value="<?= e($s('entra_tenant_id')) ?>" placeholder="00000000-0000-0000-0000-000000000000"></label>
    <label><?= e(t('Klient-ID (program-ID)')) ?><input name="entra_client_id" value="<?= e($s('entra_client_id')) ?>" placeholder="00000000-0000-0000-0000-000000000000"></label>
    <label><?= e(t('Klienthemlighet')) ?>
      <input name="entra_client_secret" type="password" autocomplete="new-password"
             placeholder="<?= Settings::isSet('entra_client_secret') ? e(t('•••••• sparad – fyll i för att byta')) : '' ?>">
      <?php if (Settings::isSet('entra_client_secret')): ?>
        <span class="hint"><label class="check"><input type="checkbox" name="entra_clear_secret" value="1"> <?= e(t('Radera sparad hemlighet')) ?></label></span>
      <?php endif; ?>
    </label>
  </div>
  <p class="hint"><?= e(t('Hemligheten lagras krypterad och visas aldrig igen.')) ?></p>

  <label class="check"><input type="checkbox" name="entra_auto_create" value="1" <?= $checked('entra_auto_create', '1') ?>> <?= e(t('Skapa användare automatiskt vid första inloggningen')) ?></label>
  <label class="check"><input type="checkbox" name="entra_link_existing" value="1" <?= $checked('entra_link_existing', '1') ?>> <?= e(t('Koppla till befintlig lokal användare med samma användarnamn eller e-post')) ?></label>
  <label><?= e(t('Roll när användaren inte matchar någon grupp')) ?>
    <select name="entra_default_role">
      <?php foreach (['none' => t('Ingen åtkomst'), 'viewer' => role_label('viewer'), 'operator' => role_label('operator'), 'admin' => role_label('admin')] as $k => $label): ?>
        <option value="<?= $k ?>" <?= $s('entra_default_role', 'viewer') === $k ? 'selected' : '' ?>><?= e($label) ?></option>
      <?php endforeach; ?>
    </select>
  </label>

  <h3><?= e(t('Entra-grupper → roller')) ?></h3>
  <p class="small muted"><?= e(t('Högsta matchande roll gäller och uppdateras vid varje inloggning.')) ?></p>
  <table class="table compact" id="group-map">
    <thead><tr><th><?= e(t('Gruppens objekt-ID')) ?></th><th><?= e(t('Beskrivning')) ?></th><th><?= e(t('Roll')) ?></th><th></th></tr></thead>
    <tbody>
      <?php foreach (array_merge($groupMap, [['group' => '', 'role' => 'viewer', 'label' => '']]) as $row): ?>
      <tr>
        <td><input name="map_group[]" value="<?= e($row['group']) ?>" placeholder="00000000-0000-0000-0000-000000000000"></td>
        <td><input name="map_label[]" value="<?= e($row['label'] ?? '') ?>" placeholder="<?= e(t('t.ex. SG-Patch-Admins')) ?>"></td>
        <td>
          <select name="map_role[]">
            <?php foreach (array_keys(ROLE_LEVEL) as $r): ?>
              <option value="<?= $r ?>" <?= $row['role'] === $r ? 'selected' : '' ?>><?= e(role_label($r)) ?></option>
            <?php endforeach; ?>
          </select>
        </td>
        <td><button type="button" class="btn btn-small btn-ghost row-remove">✕</button></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  <button type="button" class="btn btn-small" id="group-map-add">+ <?= e(t('Lägg till rad')) ?></button>
  <div class="form-actions"><button class="btn btn-primary" type="submit"><?= e(t('Spara')) ?></button></div>
</form>
<?php
Layout::footer();
