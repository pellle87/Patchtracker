<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

$u = require_login();
$canEdit = has_role('operator');

/* ---------- CSV export ---------- */
if (get_str('export') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="servers-' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['hostname', 'ip', 'os', 'environment', 'active', 'last_patched', 'notes'], ';');
    foreach (Servers::all() as $s) {
        $row = [$s['hostname'], $s['ip'], $s['os'], $s['environment'], $s['active'], $s['last_patched'] ?? '', $s['notes'] ?? ''];
        // Neutralise spreadsheet formulas.
        $row = array_map(fn($v) => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'" . $v : $v, $row);
        fputcsv($out, $row, ';');
    }
    fclose($out);
    exit;
}

/* ---------- Actions ---------- */
if (is_post()) {
    require_role('operator');
    csrf_check();
    $action = post_str('action', 30);

    if ($action === 'save') {
        $id = post_int('id');
        $d = [
            'hostname' => post_str('hostname', 190),
            'ip' => post_str('ip', 64),
            'os' => post_str('os', 190),
            'environment' => post_str('environment', 64),
            'notes' => post_str('notes', 5000),
            'active' => isset($_POST['active']) ? 1 : 0,
        ];
        if ($err = Servers::validate($d)) {
            flash('error', $err);
        } elseif (Db::val('SELECT COUNT(*) FROM servers WHERE hostname = ? AND id <> ?', [$d['hostname'], $id]) > 0) {
            flash('error', t('Det finns redan en server med värdnamnet {h}.', ['h' => $d['hostname']]));
        } elseif ($id > 0) {
            Db::exec(
                'UPDATE servers SET hostname = ?, ip = ?, os = ?, environment = ?, notes = ?, active = ?, updated_at = NOW() WHERE id = ?',
                [$d['hostname'], $d['ip'], $d['os'], $d['environment'], $d['notes'], $d['active'], $id]
            );
            audit('server_updated', $d['hostname']);
            flash('success', t('Servern sparades.'));
        } else {
            Db::exec(
                'INSERT INTO servers (hostname, ip, os, environment, notes, active) VALUES (?, ?, ?, ?, ?, ?)',
                [$d['hostname'], $d['ip'], $d['os'], $d['environment'], $d['notes'], $d['active']]
            );
            audit('server_created', $d['hostname']);
            flash('success', t('Servern lades till.'));
        }
    }

    if ($action === 'delete') {
        $s = Db::row('SELECT hostname FROM servers WHERE id = ?', [post_int('id')]);
        if ($s) {
            Db::exec('DELETE FROM servers WHERE id = ?', [post_int('id')]);
            audit('server_deleted', $s['hostname']);
            flash('success', t('Servern togs bort.'));
        }
    }

    if ($action === 'manual_patch') {
        $sid = post_int('server_id');
        $date = post_str('date', 10);
        $time = post_str('time', 5) ?: '12:00';
        if (!valid_date($date) || !preg_match('/^\d{2}:\d{2}$/', $time) || !Db::val('SELECT id FROM servers WHERE id = ?', [$sid])) {
            flash('error', t('Ogiltigt datum.'));
        } elseif ($date > date('Y-m-d')) {
            flash('error', t('Datumet kan inte ligga i framtiden.'));
        } else {
            Db::exec(
                'INSERT INTO patch_history (server_id, patched_at, user_id, note) VALUES (?, ?, ?, ?)',
                [$sid, $date . ' ' . $time . ':00', $u['id'], post_str('note', 500)]
            );
            audit('manual_patch', $sid . ' ' . $date);
            flash('success', t('Patchningen registrerades.'));
        }
    }

    if ($action === 'import') {
        $text = (string) ($_POST['csv'] ?? '');
        if (!empty($_FILES['file']['tmp_name']) && is_uploaded_file($_FILES['file']['tmp_name'])
            && $_FILES['file']['size'] < 2 * 1024 * 1024) {
            $text = (string) file_get_contents($_FILES['file']['tmp_name']);
        }
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
        $added = 0;
        $updated = 0;
        $skipped = 0;
        foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $delim = substr_count($line, ';') >= substr_count($line, ',') ? ';' : ',';
            $cols = array_map('trim', str_getcsv($line, $delim));
            if (strtolower($cols[0] ?? '') === 'hostname') {
                continue;
            }
            $d = [
                'hostname' => mb_substr($cols[0] ?? '', 0, 190),
                'ip' => mb_substr($cols[1] ?? '', 0, 64),
                'os' => mb_substr($cols[2] ?? '', 0, 190),
                'environment' => mb_substr($cols[3] ?? '', 0, 64),
            ];
            if (Servers::validate($d) !== null) {
                $skipped++;
                continue;
            }
            $existing = Db::val('SELECT id FROM servers WHERE hostname = ?', [$d['hostname']]);
            if ($existing) {
                Db::exec(
                    'UPDATE servers SET ip = ?, os = ?, environment = IF(? = \'\', environment, ?), updated_at = NOW() WHERE id = ?',
                    [$d['ip'], $d['os'], $d['environment'], $d['environment'], $existing]
                );
                $updated++;
            } else {
                Db::exec(
                    'INSERT INTO servers (hostname, ip, os, environment) VALUES (?, ?, ?, ?)',
                    [$d['hostname'], $d['ip'], $d['os'], $d['environment']]
                );
                $added++;
            }
        }
        audit('server_import', "added=$added updated=$updated skipped=$skipped");
        flash('success', t('Import klar: {a} nya, {u} uppdaterade, {s} överhoppade.', ['a' => $added, 'u' => $updated, 's' => $skipped]));
    }
    redirect('servers.php');
}

$servers = Servers::all();
$osList = array_values(array_unique(array_filter(array_column($servers, 'os'))));
$envList = array_values(array_unique(array_filter(array_column($servers, 'environment'))));
sort($osList);
sort($envList);

Layout::header(t('Servrar'), 'servers.php');
?>
<div class="page-head">
  <h1><?= e(t('Servrar')) ?> <span class="muted">(<?= count($servers) ?>)</span></h1>
  <div class="actions">
    <input type="search" class="table-filter" data-table="#servers-table" placeholder="<?= e(t('Sök…')) ?>">
    <a class="btn" href="?export=csv"><?= e(t('Exportera CSV')) ?></a>
    <?php if ($canEdit): ?>
      <button class="btn" type="button" data-modal="#import-modal"><?= e(t('Importera')) ?></button>
      <button class="btn btn-primary" type="button" data-modal="#server-modal" data-reset="1">+ <?= e(t('Ny server')) ?></button>
    <?php endif; ?>
  </div>
</div>

<div class="card no-pad">
<table class="table sortable" id="servers-table">
  <thead>
    <tr>
      <th data-sort="text"><?= e(t('Värdnamn')) ?></th>
      <th data-sort="ip"><?= e(t('IP-adress')) ?></th>
      <th data-sort="text"><?= e(t('Operativsystem')) ?></th>
      <th data-sort="text"><?= e(t('Miljö')) ?></th>
      <th data-sort="date"><?= e(t('Senast patchad')) ?></th>
      <th data-sort="text"><?= e(t('Tjänster')) ?></th>
      <th></th>
    </tr>
  </thead>
  <tbody>
  <?php foreach ($servers as $s): [$cls, $age] = Servers::ageStatus($s['last_patched']); ?>
    <tr class="<?= $s['active'] ? '' : 'inactive' ?>">
      <td>
        <strong><?= e($s['hostname']) ?></strong>
        <?php if (!$s['active']): ?><span class="pill"><?= e(t('Inaktiv')) ?></span><?php endif; ?>
        <?php if ($s['notes']): ?><div class="small muted"><?= e(mb_strimwidth($s['notes'], 0, 80, '…')) ?></div><?php endif; ?>
      </td>
      <td class="mono"><?= e($s['ip']) ?></td>
      <td><?= e($s['os']) ?></td>
      <td><?= e($s['environment']) ?></td>
      <td data-value="<?= e($s['last_patched'] ?? '') ?>">
        <span class="age <?= $cls ?>"><?= e($s['last_patched'] ? fmt_date($s['last_patched']) : $age) ?></span>
        <?php if ($s['last_patched']): ?><span class="small muted"><?= e($age) ?></span><?php endif; ?>
      </td>
      <td data-value="<?= sprintf('%05d', (int) $s['service_count']) ?>">
        <a href="<?= e(url('services.php?server=' . (int) $s['id'])) ?>"><?= (int) $s['service_count'] ?></a>
      </td>
      <td class="right nowrap">
        <a class="btn btn-small" href="<?= e(url('history.php?server=' . (int) $s['id'])) ?>"><?= e(t('Historik')) ?></a>
        <?php if ($canEdit): ?>
          <button class="btn btn-small" type="button" data-modal="#patch-modal"
                  data-fill='<?= e(json_encode(['server_id' => (int) $s['id'], 'server_name' => $s['hostname']])) ?>'>
            <?= e(t('Registrera patch')) ?>
          </button>
          <button class="btn btn-small" type="button" data-modal="#server-modal"
                  data-fill='<?= e(json_encode([
                      'id' => (int) $s['id'], 'hostname' => $s['hostname'], 'ip' => $s['ip'], 'os' => $s['os'],
                      'environment' => $s['environment'], 'notes' => $s['notes'] ?? '', 'active' => (bool) $s['active'],
                  ])) ?>'>
            <?= e(t('Redigera')) ?>
          </button>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$servers): ?>
    <tr><td colspan="7" class="muted center"><?= e(t('Inga servrar ännu.')) ?></td></tr>
  <?php endif; ?>
  </tbody>
</table>
</div>

<datalist id="os-list"><?php foreach ($osList as $o): ?><option value="<?= e($o) ?>"><?php endforeach; ?></datalist>
<datalist id="env-list"><?php foreach ($envList as $o): ?><option value="<?= e($o) ?>"><?php endforeach; ?></datalist>

<?php if ($canEdit): ?>
<div class="modal" id="server-modal" hidden>
  <div class="modal-box">
    <h2><?= e(t('Server')) ?></h2>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" value="0">
      <div class="grid2">
        <label><?= e(t('Värdnamn')) ?><input name="hostname" required maxlength="190"></label>
        <label><?= e(t('IP-adress')) ?><input name="ip" maxlength="64"></label>
        <label><?= e(t('Operativsystem')) ?><input name="os" list="os-list" maxlength="190" placeholder="Windows Server 2022"></label>
        <label><?= e(t('Miljö')) ?><input name="environment" list="env-list" maxlength="64" placeholder="Prod / Test"></label>
      </div>
      <label><?= e(t('Anteckningar')) ?><textarea name="notes" rows="3"></textarea></label>
      <label class="check"><input type="checkbox" name="active" value="1" checked> <?= e(t('Aktiv (visas i checklistor)')) ?></label>
      <div class="modal-actions">
        <button class="btn btn-danger btn-left delete-item" type="button" data-form="#delete-server-form" data-show-if-id><?= e(t('Ta bort')) ?></button>
        <button class="btn" type="button" data-close><?= e(t('Avbryt')) ?></button>
        <button class="btn btn-primary" type="submit"><?= e(t('Spara')) ?></button>
      </div>
    </form>
    <form method="post" id="delete-server-form" hidden>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="delete">
      <input type="hidden" name="id" value="0">
    </form>
  </div>
</div>

<div class="modal" id="patch-modal" hidden>
  <div class="modal-box">
    <h2><?= e(t('Registrera patchning')) ?> – <span data-text="server_name"></span></h2>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="manual_patch">
      <input type="hidden" name="server_id" value="0">
      <div class="grid2">
        <label><?= e(t('Datum')) ?><input type="date" name="date" value="<?= e(date('Y-m-d')) ?>" max="<?= e(date('Y-m-d')) ?>" required></label>
        <label><?= e(t('Tid')) ?><input type="time" name="time" value="<?= e(date('H:i')) ?>"></label>
      </div>
      <label><?= e(t('Notering')) ?><input name="note" maxlength="500"></label>
      <div class="modal-actions">
        <button class="btn" type="button" data-close><?= e(t('Avbryt')) ?></button>
        <button class="btn btn-primary" type="submit"><?= e(t('Spara')) ?></button>
      </div>
    </form>
  </div>
</div>

<div class="modal" id="import-modal" hidden>
  <div class="modal-box">
    <h2><?= e(t('Importera servrar')) ?></h2>
    <p class="small muted"><?= e(t('En server per rad: värdnamn;ip;operativsystem;miljö. Befintliga värdnamn uppdateras.')) ?></p>
    <form method="post" enctype="multipart/form-data">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="import">
      <textarea name="csv" rows="8" class="mono" placeholder="srv-dc01;10.0.0.10;Windows Server 2022;Prod&#10;web01;10.0.0.20;Ubuntu 24.04;Prod"></textarea>
      <label><?= e(t('…eller välj en CSV-fil')) ?><input type="file" name="file" accept=".csv,.txt"></label>
      <div class="modal-actions">
        <button class="btn" type="button" data-close><?= e(t('Avbryt')) ?></button>
        <button class="btn btn-primary" type="submit"><?= e(t('Importera')) ?></button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>
<?php
Layout::footer();
