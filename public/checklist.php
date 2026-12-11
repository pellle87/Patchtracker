<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

$u = require_login();
$canEdit = has_role('operator');
$id = get_int('id') ?: post_int('id');
$cl = Db::row(
    'SELECT c.*, sc.name AS schedule_name, us.display_name AS creator
     FROM checklists c LEFT JOIN schedules sc ON sc.id = c.schedule_id LEFT JOIN users us ON us.id = c.created_by
     WHERE c.id = ?',
    [$id]
);
if (!$cl) {
    flash('error', t('Checklistan finns inte.'));
    redirect('checklists.php');
}

if (is_post()) {
    require_role('operator');
    csrf_check();
    $action = post_str('action', 20);

    switch ($action) {
        case 'complete':
            Db::exec("UPDATE checklists SET status = 'completed', completed_at = NOW() WHERE id = ?", [$id]);
            audit('checklist_completed', $cl['title']);
            flash('success', t('Checklistan är markerad som klar.'));
            break;

        case 'reopen':
            Db::exec("UPDATE checklists SET status = 'open', completed_at = NULL WHERE id = ?", [$id]);
            audit('checklist_reopened', $cl['title']);
            break;

        case 'notes':
            Db::exec('UPDATE checklists SET notes = ?, title = ?, patch_date = ? WHERE id = ?', [
                post_str('notes', 5000),
                post_str('title', 190) ?: $cl['title'],
                valid_date(post_str('patch_date', 10)) ? post_str('patch_date', 10) : $cl['patch_date'],
                $id,
            ]);
            flash('success', t('Sparat'));
            break;

        case 'add_servers':
            Checklists::addItems($id, post_ids('servers'), post_ids('services'));
            audit('checklist_servers_added', $cl['title']);
            break;

        case 'remove_item':
            $item = Db::row('SELECT * FROM checklist_items WHERE id = ? AND checklist_id = ?', [post_int('item'), $id]);
            if ($item) {
                if ($item['history_id']) {
                    Db::exec('DELETE FROM patch_history WHERE id = ?', [$item['history_id']]);
                }
                Db::exec('DELETE FROM checklist_items WHERE id = ?', [$item['id']]);
            }
            break;

        case 'delete':
            $keep = isset($_POST['keep_history']);
            Db::tx(function () use ($id, $keep) {
                if (!$keep) {
                    Db::exec('DELETE FROM patch_history WHERE checklist_id = ?', [$id]);
                }
                Db::exec('DELETE FROM checklists WHERE id = ?', [$id]);
            });
            audit('checklist_deleted', $cl['title'] . ($keep ? ' (history kept)' : ''));
            flash('success', t('Checklistan togs bort.'));
            redirect('checklists.php');
    }
    redirect('checklist.php?id=' . $id);
}

$items = Checklists::items($id);
$total = count($items);
$done = count(array_filter($items, fn($i) => (int) $i['done'] === 1));
$open = $cl['status'] === 'open';
$editable = $canEdit && $open;

$excludeKeys = array_column($items, 'item_key');
$addServers = $editable ? Servers::all(true) : [];
$addServices = $editable ? Services::byServer() : [];
$canAdd = false;
foreach ($addServers as $srv) {
    $keys = array_merge(['s:' . $srv['id']], array_map(fn($v) => 'v:' . $v['id'], $addServices[(int) $srv['id']] ?? []));
    if (array_diff($keys, $excludeKeys)) {
        $canAdd = true;
        break;
    }
}

Layout::header($cl['title'], 'checklists.php');
?>
<div class="page-head">
  <div>
    <h1><?= e($cl['title']) ?></h1>
    <p class="muted">
      <?= e(t('Patchdag')) ?>: <strong><?= e($cl['patch_date']) ?></strong>
      <?php if ($cl['schedule_name']): ?> · <?= e(t('Schema')) ?>: <?= e($cl['schedule_name']) ?><?php endif; ?>
      · <?= e(t('Skapad av {n}', ['n' => $cl['creator'] ?? '–'])) ?>
      <?php if (!$open): ?> · <span class="pill pill-ok"><?= e(t('Klar {d}', ['d' => fmt_date($cl['completed_at'], true)])) ?></span><?php endif; ?>
    </p>
  </div>
  <div class="actions">
    <?php if ($canEdit): ?>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= (int) $id ?>">
        <?php if ($open): ?>
          <input type="hidden" name="action" value="complete">
          <button class="btn btn-primary" type="submit" <?= $done < $total ? 'data-confirm="' . e(t('Alla servrar är inte avbockade. Markera checklistan som klar ändå?')) . '"' : '' ?>>
            ✓ <?= e(t('Markera checklistan som klar')) ?>
          </button>
        <?php else: ?>
          <input type="hidden" name="action" value="reopen">
          <button class="btn" type="submit"><?= e(t('Öppna igen')) ?></button>
        <?php endif; ?>
      </form>
    <?php endif; ?>
  </div>
</div>

<div class="card">
  <div class="progress big"><div class="progress-bar" id="cl-progress" data-done="<?= $done ?>" data-total="<?= $total ?>"></div></div>
  <p class="center"><strong id="cl-count"><?= $done ?> / <?= $total ?></strong> <?= e(t('patchade')) ?></p>
</div>

<div class="card no-pad">
<table class="table checklist-table" id="checklist" data-api="<?= e(url('api.php')) ?>" data-editable="<?= $editable ? '1' : '0' ?>">
  <thead>
    <tr>
      <th class="check-col"><?= e(t('Klar')) ?></th>
      <th><?= e(t('Server / tjänst')) ?></th>
      <th><?= e(t('IP-adress')) ?></th>
      <th><?= e(t('OS / version')) ?></th>
      <th><?= e(t('Föregående patch')) ?></th>
      <th><?= e(t('Avbockad')) ?></th>
      <th><?= e(t('Notering')) ?></th>
      <?php if ($editable): ?><th></th><?php endif; ?>
    </tr>
  </thead>
  <tbody>
  <?php foreach ($items as $it): ?>
    <tr data-item="<?= (int) $it['id'] ?>" class="<?= $it['done'] ? 'done' : '' ?>">
      <td class="check-col">
        <input type="checkbox" class="item-check big-check" <?= $it['done'] ? 'checked' : '' ?> <?= $editable ? '' : 'disabled' ?>
               aria-label="<?= e($it['service_id'] ? $it['service_name'] . ' – ' . $it['hostname'] : $it['hostname']) ?>">
      </td>
      <?php if ($it['service_id']): ?>
      <td class="indent-service">
        <strong><?= e($it['service_name']) ?></strong> <span class="kind"><?= e(t('Tjänst')) ?></span>
        <div class="small muted">↳ <?= e($it['hostname']) ?></div>
      </td>
      <td class="mono"><?= e($it['ip']) ?></td>
      <td><?= e($it['service_version']) ?></td>
      <?php else: ?>
      <td><strong><?= e($it['hostname']) ?></strong> <span class="small muted"><?= e($it['environment']) ?></span></td>
      <td class="mono"><?= e($it['ip']) ?></td>
      <td><?= e($it['os']) ?></td>
      <?php endif; ?>
      <td class="small"><?= e(fmt_date($it['last_patched'])) ?></td>
      <td class="small done-info"><?= $it['done'] ? e(fmt_date($it['done_at'], true) . ' · ' . ($it['done_by_name'] ?? '')) : '' ?></td>
      <td>
        <input class="item-note" value="<?= e($it['note']) ?>" maxlength="500" <?= $editable ? '' : 'disabled' ?> placeholder="<?= $editable ? e(t('Valfri notering')) : '' ?>">
      </td>
      <?php if ($editable): ?>
      <td class="right">
        <form method="post" class="confirm-form">
          <?= csrf_field() ?>
          <input type="hidden" name="id" value="<?= (int) $id ?>">
          <input type="hidden" name="action" value="remove_item">
          <input type="hidden" name="item" value="<?= (int) $it['id'] ?>">
          <button class="btn btn-small btn-ghost" type="submit" title="<?= e(t('Ta bort från checklistan')) ?>">✕</button>
        </form>
      </td>
      <?php endif; ?>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>

<div class="grid2">
  <div class="card">
    <h2><?= e(t('Anteckningar')) ?></h2>
    <?php if ($canEdit): ?>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="id" value="<?= (int) $id ?>">
      <input type="hidden" name="action" value="notes">
      <div class="grid2">
        <label><?= e(t('Titel')) ?><input name="title" value="<?= e($cl['title']) ?>" maxlength="190"></label>
        <label><?= e(t('Patchdag')) ?><input type="date" name="patch_date" value="<?= e($cl['patch_date']) ?>"></label>
      </div>
      <textarea name="notes" rows="4"><?= e($cl['notes']) ?></textarea>
      <button class="btn" type="submit"><?= e(t('Spara')) ?></button>
    </form>
    <?php else: ?>
      <p><?= nl2br(e($cl['notes'] ?: '–')) ?></p>
    <?php endif; ?>
  </div>

  <?php if ($editable && $canAdd): ?>
  <div class="card">
    <h2><?= e(t('Lägg till servrar eller tjänster')) ?></h2>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="id" value="<?= (int) $id ?>">
      <input type="hidden" name="action" value="add_servers">
      <?php
      $servers = $addServers;
      $servicesByServer = $addServices;
      $selected = [];
      $selectedServices = [];
      include __DIR__ . '/../src/partials/server_picker.php';
      ?>
      <button class="btn" type="submit"><?= e(t('Lägg till markerade')) ?></button>
    </form>
  </div>
  <?php endif; ?>
</div>

<?php if ($canEdit): ?>
<details class="card danger-zone">
  <summary><?= e(t('Ta bort checklistan')) ?></summary>
  <form method="post" class="confirm-form">
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= (int) $id ?>">
    <input type="hidden" name="action" value="delete">
    <label class="check"><input type="checkbox" name="keep_history" value="1" checked> <?= e(t('Behåll patchhistoriken för avbockade servrar och tjänster')) ?></label>
    <button class="btn btn-danger" type="submit"><?= e(t('Ta bort')) ?></button>
  </form>
</details>
<?php endif; ?>
<?php
Layout::footer();
