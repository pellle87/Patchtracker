<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

$u = require_login();
$canEdit = has_role('operator');

if (is_post()) {
    require_role('operator');
    csrf_check();
    $title = post_str('title', 190);
    $date = post_str('patch_date', 10);
    $scheduleId = post_int('schedule_id') ?: null;
    $serverIds = post_ids('servers');
    $serviceIds = post_ids('services');
    if ($title === '' || !valid_date($date)) {
        flash('error', t('Titel och datum krävs.'));
        redirect('checklists.php?new=1');
    }
    if (!$serverIds && !$serviceIds) {
        flash('error', t('Välj minst en server eller tjänst.'));
        redirect('checklists.php?new=1' . ($scheduleId ? '&schedule=' . $scheduleId . '&date=' . $date : ''));
    }
    if ($scheduleId && !Db::val('SELECT id FROM schedules WHERE id = ?', [$scheduleId])) {
        $scheduleId = null;
    }
    $id = Db::tx(function () use ($title, $date, $scheduleId, $serverIds, $serviceIds, $u) {
        Db::exec(
            'INSERT INTO checklists (schedule_id, title, patch_date, notes, created_by) VALUES (?, ?, ?, ?, ?)',
            [$scheduleId, $title, $date, post_str('notes', 5000), $u['id']]
        );
        $id = Db::lastId();
        Checklists::addItems($id, $serverIds, $serviceIds);
        return $id;
    });
    audit('checklist_created', $title . ' (' . count($serverIds) . '+' . count($serviceIds) . ')');
    flash('success', t('Checklistan skapades.'));
    redirect('checklist.php?id=' . $id);
}

/* ---------- New checklist ---------- */
if ($canEdit && isset($_GET['new'])) {
    $schedule = get_int('schedule') ? Db::row('SELECT * FROM schedules WHERE id = ?', [get_int('schedule')]) : null;
    $date = get_str('date', 10);
    if (!valid_date($date)) {
        $date = date('Y-m-d');
        if ($schedule) {
            $next = Schedule::occurrences($schedule, new DateTimeImmutable('today'), 1);
            $date = $next[0] ?? $date;
        }
    }
    $servers = Servers::all(true);
    $selected = $schedule
        ? array_map('intval', array_column(Db::all('SELECT server_id FROM schedule_servers WHERE schedule_id = ?', [$schedule['id']]), 'server_id'))
        : [];
    $servicesByServer = Services::byServer();
    $selectedServices = $schedule
        ? array_map('intval', array_column(Db::all('SELECT service_id FROM schedule_services WHERE schedule_id = ?', [$schedule['id']]), 'service_id'))
        : [];
    $schedules = Db::all('SELECT id, name FROM schedules WHERE active = 1 ORDER BY name');
    $title = ($schedule ? $schedule['name'] : t('Patchning')) . ' ' . $date;

    Layout::header(t('Ny checklista'), 'checklists.php');
    ?>
<h1><?= e(t('Ny checklista')) ?></h1>
<form method="post" class="card">
  <?= csrf_field() ?>
  <div class="grid3">
    <label><?= e(t('Titel')) ?><input name="title" value="<?= e($title) ?>" required maxlength="190"></label>
    <label><?= e(t('Patchdag')) ?><input type="date" name="patch_date" value="<?= e($date) ?>" required></label>
    <label><?= e(t('Schema')) ?>
      <select name="schedule_id">
        <option value=""><?= e(t('Inget (fristående)')) ?></option>
        <?php foreach ($schedules as $sc): ?>
          <option value="<?= (int) $sc['id'] ?>" <?= $schedule && (int) $schedule['id'] === (int) $sc['id'] ? 'selected' : '' ?>><?= e($sc['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
  </div>
  <label><?= e(t('Anteckningar')) ?><textarea name="notes" rows="2"></textarea></label>
  <h2><?= e(t('Välj servrar och tjänster som ska patchas')) ?></h2>
  <?php include __DIR__ . '/../src/partials/server_picker.php'; ?>
  <div class="form-actions">
    <a class="btn" href="<?= e(url('checklists.php')) ?>"><?= e(t('Avbryt')) ?></a>
    <button class="btn btn-primary" type="submit"><?= e(t('Skapa checklista')) ?></button>
  </div>
</form>
    <?php
    Layout::footer();
    exit;
}

/* ---------- List ---------- */
$status = get_str('status', 10);
$where = in_array($status, ['open', 'completed'], true) ? 'WHERE c.status = ?' : '';
$params = $where ? [$status] : [];
$lists = Db::all(
    "SELECT c.*, sc.name AS schedule_name, us.display_name AS creator,
            (SELECT COUNT(*) FROM checklist_items ci WHERE ci.checklist_id = c.id) AS total,
            (SELECT COUNT(*) FROM checklist_items ci WHERE ci.checklist_id = c.id AND ci.done = 1) AS done
     FROM checklists c
     LEFT JOIN schedules sc ON sc.id = c.schedule_id
     LEFT JOIN users us ON us.id = c.created_by
     $where
     ORDER BY c.status = 'open' DESC, c.patch_date DESC, c.id DESC
     LIMIT 300",
    $params
);

Layout::header(t('Checklistor'), 'checklists.php');
?>
<div class="page-head">
  <h1><?= e(t('Checklistor')) ?></h1>
  <div class="actions">
    <div class="segmented">
      <a href="?" class="<?= $status === '' ? 'active' : '' ?>"><?= e(t('Alla')) ?></a>
      <a href="?status=open" class="<?= $status === 'open' ? 'active' : '' ?>"><?= e(t('Pågående')) ?></a>
      <a href="?status=completed" class="<?= $status === 'completed' ? 'active' : '' ?>"><?= e(t('Klara')) ?></a>
    </div>
    <?php if ($canEdit): ?>
      <a class="btn btn-primary" href="?new=1">+ <?= e(t('Ny checklista')) ?></a>
    <?php endif; ?>
  </div>
</div>

<div class="card no-pad">
<table class="table">
  <thead>
    <tr>
      <th><?= e(t('Patchdag')) ?></th>
      <th><?= e(t('Titel')) ?></th>
      <th><?= e(t('Schema')) ?></th>
      <th><?= e(t('Status')) ?></th>
      <th><?= e(t('Framsteg')) ?></th>
      <th><?= e(t('Skapad av')) ?></th>
    </tr>
  </thead>
  <tbody>
  <?php foreach ($lists as $c): $pct = $c['total'] ? (int) round($c['done'] / $c['total'] * 100) : 0; ?>
    <tr class="clickable" data-href="<?= e(url('checklist.php?id=' . (int) $c['id'])) ?>">
      <td class="nowrap"><?= e($c['patch_date']) ?></td>
      <td><a href="<?= e(url('checklist.php?id=' . (int) $c['id'])) ?>"><?= e($c['title']) ?></a></td>
      <td><?= e($c['schedule_name'] ?? '–') ?></td>
      <td>
        <?php if ($c['status'] === 'completed'): ?>
          <span class="pill pill-ok"><?= e(t('Klar')) ?></span>
        <?php else: ?>
          <span class="pill pill-info"><?= e(t('Pågående')) ?></span>
        <?php endif; ?>
      </td>
      <td class="progress-cell">
        <div class="progress"><div class="progress-bar w-<?= $pct - $pct % 5 ?>"></div></div>
        <span class="small muted"><?= (int) $c['done'] ?>/<?= (int) $c['total'] ?></span>
      </td>
      <td><?= e($c['creator'] ?? '–') ?></td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$lists): ?>
    <tr><td colspan="6" class="muted center"><?= e(t('Inga checklistor.')) ?></td></tr>
  <?php endif; ?>
  </tbody>
</table>
</div>
<?php
Layout::footer();
