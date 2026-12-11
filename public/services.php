<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

$u = require_login();
$canEdit = has_role('operator');
$serverFilter = get_int('server');

/* ---------- CSV export ---------- */
if (get_str('export') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="services-' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['hostname', 'service', 'version', 'category', 'active', 'last_patched', 'notes'], ';');
    foreach (Services::all() as $v) {
        $row = [$v['hostname'], $v['name'], $v['version'], $v['category'], $v['active'], $v['last_patched'] ?? '', $v['notes'] ?? ''];
        // Neutralise spreadsheet formulas.
        $row = array_map(fn($x) => preg_match('/^[=+\-@\t\r]/', (string) $x) ? "'" . $x : $x, $row);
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
            'server_id' => post_int('server_id'),
            'name' => post_str('name', 190),
            'version' => post_str('version', 100),
            'category' => post_str('category', 100),
            'notes' => post_str('notes', 5000),
            'active' => isset($_POST['active']) ? 1 : 0,
        ];
        $dupe = (int) Db::val(
            'SELECT COUNT(*) FROM services WHERE server_id = ? AND name = ? AND id <> ?',
            [$d['server_id'], $d['name'], $id]
        );
        if ($err = Services::validate($d)) {
            flash('error', $err);
        } elseif ($dupe > 0) {
            flash('error', t('Servern har redan en tjänst som heter {n}.', ['n' => $d['name']]));
        } elseif ($id > 0) {
            Db::exec(
                'UPDATE services SET server_id = ?, name = ?, version = ?, category = ?, notes = ?, active = ?, updated_at = NOW() WHERE id = ?',
                [$d['server_id'], $d['name'], $d['version'], $d['category'], $d['notes'], $d['active'], $id]
            );
            // History rows follow the service if it is moved to another server.
            Db::exec('UPDATE patch_history SET server_id = ? WHERE service_id = ?', [$d['server_id'], $id]);
            Db::exec(
                "UPDATE checklist_items SET server_id = ?
                 WHERE service_id = ? AND checklist_id IN (SELECT id FROM checklists WHERE status = 'open')",
                [$d['server_id'], $id]
            );
            audit('service_updated', $d['name']);
            flash('success', t('Tjänsten sparades.'));
        } else {
            Db::exec(
                'INSERT INTO services (server_id, name, version, category, notes, active) VALUES (?, ?, ?, ?, ?, ?)',
                [$d['server_id'], $d['name'], $d['version'], $d['category'], $d['notes'], $d['active']]
            );
            audit('service_created', $d['name']);
            flash('success', t('Tjänsten lades till.'));
        }
    }

    if ($action === 'delete') {
        $v = Db::row('SELECT name FROM services WHERE id = ?', [post_int('id')]);
        if ($v) {
            Services::delete(post_int('id'));
            audit('service_deleted', $v['name']);
            flash('success', t('Tjänsten togs bort.'));
        }
    }

    if ($action === 'manual_patch') {
        $v = Db::row('SELECT id, server_id FROM services WHERE id = ?', [post_int('service_id')]);
        $date = post_str('date', 10);
        $time = post_str('time', 5) ?: '12:00';
        if (!$v || !valid_date($date) || !preg_match('/^\d{2}:\d{2}$/', $time)) {
            flash('error', t('Ogiltigt datum.'));
        } elseif ($date > date('Y-m-d')) {
            flash('error', t('Datumet kan inte ligga i framtiden.'));
        } else {
            Db::exec(
                'INSERT INTO patch_history (server_id, service_id, patched_at, user_id, note) VALUES (?, ?, ?, ?, ?)',
                [$v['server_id'], $v['id'], $date . ' ' . $time . ':00', $u['id'], post_str('note', 500)]
            );
            audit('manual_patch_service', $v['id'] . ' ' . $date);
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
            $serverId = (int) Db::val('SELECT id FROM servers WHERE hostname = ?', [$cols[0] ?? '']);
            $name = mb_substr($cols[1] ?? '', 0, 190);
            if ($serverId === 0 || $name === '') {
                $skipped++;
                continue;
            }
            $version = mb_substr($cols[2] ?? '', 0, 100);
            $category = mb_substr($cols[3] ?? '', 0, 100);
            $existing = Db::val('SELECT id FROM services WHERE server_id = ? AND name = ?', [$serverId, $name]);
            if ($existing) {
                Db::exec(
                    'UPDATE services SET version = ?, category = IF(? = \'\', category, ?), updated_at = NOW() WHERE id = ?',
                    [$version, $category, $category, $existing]
                );
                $updated++;
            } else {
                Db::exec(
                    'INSERT INTO services (server_id, name, version, category) VALUES (?, ?, ?, ?)',
                    [$serverId, $name, $version, $category]
                );
                $added++;
            }
        }
        audit('service_import', "added=$added updated=$updated skipped=$skipped");
        flash('success', t('Import klar: {a} nya, {u} uppdaterade, {s} överhoppade.', ['a' => $added, 'u' => $updated, 's' => $skipped]));
    }
    redirect('services.php' . ($serverFilter ? '?server=' . $serverFilter : ''));
}

$services = Services::all(false, $serverFilter);
$servers = Db::all('SELECT id, hostname FROM servers ORDER BY hostname');
$filterServer = $serverFilter ? Db::row('SELECT id, hostname FROM servers WHERE id = ?', [$serverFilter]) : null;
$categories = array_column(Db::all("SELECT DISTINCT category FROM services WHERE category <> '' ORDER BY category"), 'category');
$names = array_column(Db::all('SELECT DISTINCT name FROM services ORDER BY name'), 'name');

Layout::header(t('Tjänster'), 'services.php');
?>
<div class="page-head">
  <div>
    <h1><?= e(t('Tjänster')) ?> <span class="muted">(<?= count($services) ?>)</span></h1>
    <?php if ($filterServer): ?>
      <p class="muted">
        <?= e(t('Visar tjänster på {h}', ['h' => $filterServer['hostname']])) ?> ·
        <a href="<?= e(url('services.php')) ?>"><?= e(t('Visa alla')) ?></a>
      </p>
    <?php endif; ?>
  </div>
  <div class="actions">
    <input type="search" class="table-filter" data-table="#services-table" placeholder="<?= e(t('Sök…')) ?>">
    <a class="btn" href="?export=csv"><?= e(t('Exportera CSV')) ?></a>
    <?php if ($canEdit): ?>
      <button class="btn" type="button" data-modal="#import-modal"><?= e(t('Importera')) ?></button>
      <button class="btn btn-primary" type="button" data-modal="#service-modal"
              data-fill='<?= e(json_encode(['id' => 0, 'server_id' => $serverFilter ?: '', 'active' => true])) ?>'>
        + <?= e(t('Ny tjänst')) ?>
      </button>
    <?php endif; ?>
  </div>
</div>

<div class="card no-pad">
<table class="table sortable" id="services-table">
  <thead>
    <tr>
      <th data-sort="text"><?= e(t('Tjänst')) ?></th>
      <th data-sort="text"><?= e(t('Version')) ?></th>
      <th data-sort="text"><?= e(t('Typ')) ?></th>
      <th data-sort="text"><?= e(t('Server')) ?></th>
      <th data-sort="date"><?= e(t('Senast patchad')) ?></th>
      <th></th>
    </tr>
  </thead>
  <tbody>
  <?php foreach ($services as $v): [$cls, $age] = Servers::ageStatus($v['last_patched']); ?>
    <tr class="<?= $v['active'] && $v['server_active'] ? '' : 'inactive' ?>">
      <td>
        <strong><?= e($v['name']) ?></strong>
        <?php if (!$v['active']): ?><span class="pill"><?= e(t('Inaktiv')) ?></span><?php endif; ?>
        <?php if ($v['notes']): ?><div class="small muted"><?= e(mb_strimwidth($v['notes'], 0, 80, '…')) ?></div><?php endif; ?>
      </td>
      <td><?= e($v['version']) ?></td>
      <td><?= e($v['category']) ?></td>
      <td>
        <a href="?server=<?= (int) $v['server_id'] ?>"><?= e($v['hostname']) ?></a>
        <span class="small muted mono"><?= e($v['ip']) ?></span>
      </td>
      <td data-value="<?= e($v['last_patched'] ?? '') ?>">
        <span class="age <?= $cls ?>"><?= e($v['last_patched'] ? fmt_date($v['last_patched']) : $age) ?></span>
        <?php if ($v['last_patched']): ?><span class="small muted"><?= e($age) ?></span><?php endif; ?>
      </td>
      <td class="right nowrap">
        <a class="btn btn-small" href="<?= e(url('history.php?service=' . (int) $v['id'])) ?>"><?= e(t('Historik')) ?></a>
        <?php if ($canEdit): ?>
          <button class="btn btn-small" type="button" data-modal="#patch-modal"
                  data-fill='<?= e(json_encode(['service_id' => (int) $v['id'], 'service_name' => Services::label($v) . ' – ' . $v['hostname']])) ?>'>
            <?= e(t('Registrera patch')) ?>
          </button>
          <button class="btn btn-small" type="button" data-modal="#service-modal"
                  data-fill='<?= e(json_encode([
                      'id' => (int) $v['id'], 'server_id' => (int) $v['server_id'], 'name' => $v['name'],
                      'version' => $v['version'], 'category' => $v['category'], 'notes' => $v['notes'] ?? '',
                      'active' => (bool) $v['active'],
                  ])) ?>'>
            <?= e(t('Redigera')) ?>
          </button>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$services): ?>
    <tr><td colspan="6" class="muted center"><?= e(t('Inga tjänster ännu.')) ?></td></tr>
  <?php endif; ?>
  </tbody>
</table>
</div>

<datalist id="category-list">
  <?php foreach (array_unique(array_merge($categories, ['Webbserver', 'Databas', 'Applikation', 'Container', 'Middleware', 'Agent'])) as $c): ?>
    <option value="<?= e($c) ?>">
  <?php endforeach; ?>
</datalist>
<datalist id="name-list"><?php foreach ($names as $n): ?><option value="<?= e($n) ?>"><?php endforeach; ?></datalist>

<?php if ($canEdit): ?>
<div class="modal" id="service-modal" hidden>
  <div class="modal-box">
    <h2><?= e(t('Tjänst')) ?></h2>
    <?php if (!$servers): ?>
      <div class="alert alert-warning"><?= e(t('Lägg först till servrar under Servrar.')) ?></div>
    <?php endif; ?>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" value="0">
      <div class="grid2">
        <label><?= e(t('Namn')) ?><input name="name" list="name-list" required maxlength="190" placeholder="SQL Server, IIS, Apache…"></label>
        <label><?= e(t('Server')) ?>
          <select name="server_id" required>
            <option value=""><?= e(t('Välj server…')) ?></option>
            <?php foreach ($servers as $s): ?>
              <option value="<?= (int) $s['id'] ?>"><?= e($s['hostname']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label><?= e(t('Version')) ?><input name="version" maxlength="100" placeholder="2022 CU15"></label>
        <label><?= e(t('Typ')) ?><input name="category" list="category-list" maxlength="100"></label>
      </div>
      <label><?= e(t('Anteckningar')) ?><textarea name="notes" rows="3"></textarea></label>
      <label class="check"><input type="checkbox" name="active" value="1" checked> <?= e(t('Aktiv (visas i checklistor)')) ?></label>
      <div class="modal-actions">
        <button class="btn btn-danger btn-left delete-item" type="button" data-form="#delete-service-form" data-show-if-id><?= e(t('Ta bort')) ?></button>
        <button class="btn" type="button" data-close><?= e(t('Avbryt')) ?></button>
        <button class="btn btn-primary" type="submit"><?= e(t('Spara')) ?></button>
      </div>
    </form>
    <form method="post" id="delete-service-form" hidden>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="delete">
      <input type="hidden" name="id" value="0">
    </form>
  </div>
</div>

<div class="modal" id="patch-modal" hidden>
  <div class="modal-box">
    <h2><?= e(t('Registrera patchning')) ?> – <span data-text="service_name"></span></h2>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="manual_patch">
      <input type="hidden" name="service_id" value="0">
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
    <h2><?= e(t('Importera tjänster')) ?></h2>
    <p class="small muted"><?= e(t('En tjänst per rad: värdnamn;tjänst;version;typ. Servern måste redan finnas. Befintliga tjänster uppdateras.')) ?></p>
    <form method="post" enctype="multipart/form-data">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="import">
      <textarea name="csv" rows="8" class="mono" placeholder="srv-sql01;SQL Server;2022 CU15;Databas&#10;web01;nginx;1.26;Webbserver"></textarea>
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
