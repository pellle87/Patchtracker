<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

$u = require_login();

if (is_post()) {
    require_role('operator');
    csrf_check();
    if (post_str('action', 20) === 'delete') {
        $h = Db::row('SELECT ph.*, s.hostname FROM patch_history ph JOIN servers s ON s.id = ph.server_id WHERE ph.id = ?', [post_int('id')]);
        if ($h && $h['checklist_id'] === null) {
            Db::exec('DELETE FROM patch_history WHERE id = ?', [$h['id']]);
            audit('history_deleted', $h['hostname'] . ' ' . $h['patched_at']);
            flash('success', t('Posten togs bort.'));
        } else {
            flash('error', t('Poster från checklistor ändras genom att bocka ur servern i checklistan.'));
        }
    }
    $back = $_POST['back'] ?? '';
    redirect('history.php' . (is_string($back) && preg_match('/^\?[A-Za-z0-9=&_\-%.]*$/', $back) ? $back : ''));
}

$serverId = get_int('server');
$from = get_str('from', 10);
$to = get_str('to', 10);
$q = get_str('q', 100);

$where = [];
$params = [];
if ($serverId) {
    $where[] = 'ph.server_id = ?';
    $params[] = $serverId;
}
if (valid_date($from)) {
    $where[] = 'ph.patched_at >= ?';
    $params[] = $from . ' 00:00:00';
}
if (valid_date($to)) {
    $where[] = 'ph.patched_at <= ?';
    $params[] = $to . ' 23:59:59';
}
if ($q !== '') {
    $where[] = '(s.hostname LIKE ? OR s.ip LIKE ? OR ph.note LIKE ?)';
    $like = '%' . addcslashes($q, '%_\\') . '%';
    array_push($params, $like, $like, $like);
}
$sqlWhere = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$rows = Db::all(
    "SELECT ph.*, s.hostname, s.ip, s.os, us.display_name AS user_name, c.title AS checklist_title
     FROM patch_history ph
     JOIN servers s ON s.id = ph.server_id
     LEFT JOIN users us ON us.id = ph.user_id
     LEFT JOIN checklists c ON c.id = ph.checklist_id
     $sqlWhere
     ORDER BY ph.patched_at DESC
     LIMIT 2000",
    $params
);

if (get_str('export') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="patch-history-' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['patched_at', 'hostname', 'ip', 'os', 'user', 'checklist', 'note'], ';');
    foreach ($rows as $r) {
        $row = [$r['patched_at'], $r['hostname'], $r['ip'], $r['os'], $r['user_name'] ?? '', $r['checklist_title'] ?? '', $r['note']];
        $row = array_map(fn($v) => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'" . $v : $v, $row);
        fputcsv($out, $row, ';');
    }
    fclose($out);
    exit;
}

$server = $serverId ? Db::row('SELECT * FROM servers WHERE id = ?', [$serverId]) : null;
$allServers = Db::all('SELECT id, hostname FROM servers ORDER BY hostname');
$qs = $_SERVER['QUERY_STRING'] ?? '';
$canEdit = has_role('operator');

Layout::header(t('Historik'), 'history.php');
?>
<div class="page-head">
  <h1><?= e($server ? t('Historik för {h}', ['h' => $server['hostname']]) : t('Patchhistorik')) ?></h1>
  <div class="actions">
    <a class="btn" href="?<?= e(http_build_query(array_filter(['server' => $serverId ?: null, 'from' => $from, 'to' => $to, 'q' => $q, 'export' => 'csv']))) ?>"><?= e(t('Exportera CSV')) ?></a>
  </div>
</div>

<?php if ($server): [$cls, $age] = Servers::ageStatus($rows[0]['patched_at'] ?? null); ?>
<div class="card">
  <div class="grid4">
    <div><span class="label"><?= e(t('IP-adress')) ?></span><span class="mono"><?= e($server['ip'] ?: '–') ?></span></div>
    <div><span class="label"><?= e(t('Operativsystem')) ?></span><?= e($server['os'] ?: '–') ?></div>
    <div><span class="label"><?= e(t('Miljö')) ?></span><?= e($server['environment'] ?: '–') ?></div>
    <div><span class="label"><?= e(t('Senast patchad')) ?></span><span class="age <?= $cls ?>"><?= e($age) ?></span></div>
  </div>
  <?php if ($server['notes']): ?><p class="mt"><?= nl2br(e($server['notes'])) ?></p><?php endif; ?>
</div>
<?php endif; ?>

<form method="get" class="card filter-bar">
  <label><?= e(t('Server')) ?>
    <select name="server">
      <option value=""><?= e(t('Alla')) ?></option>
      <?php foreach ($allServers as $s): ?>
        <option value="<?= (int) $s['id'] ?>" <?= $serverId === (int) $s['id'] ? 'selected' : '' ?>><?= e($s['hostname']) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label><?= e(t('Från')) ?><input type="date" name="from" value="<?= e($from) ?>"></label>
  <label><?= e(t('Till')) ?><input type="date" name="to" value="<?= e($to) ?>"></label>
  <label><?= e(t('Sök')) ?><input type="search" name="q" value="<?= e($q) ?>"></label>
  <button class="btn" type="submit"><?= e(t('Filtrera')) ?></button>
</form>

<div class="card no-pad">
<table class="table">
  <thead>
    <tr>
      <th><?= e(t('Patchad')) ?></th>
      <th><?= e(t('Server')) ?></th>
      <th><?= e(t('Operativsystem')) ?></th>
      <th><?= e(t('Av')) ?></th>
      <th><?= e(t('Checklista')) ?></th>
      <th><?= e(t('Notering')) ?></th>
      <?php if ($canEdit): ?><th></th><?php endif; ?>
    </tr>
  </thead>
  <tbody>
  <?php foreach ($rows as $r): ?>
    <tr>
      <td class="nowrap"><?= e(fmt_date($r['patched_at'], true)) ?></td>
      <td><a href="?server=<?= (int) $r['server_id'] ?>"><?= e($r['hostname']) ?></a> <span class="small muted mono"><?= e($r['ip']) ?></span></td>
      <td><?= e($r['os']) ?></td>
      <td><?= e($r['user_name'] ?? '–') ?></td>
      <td>
        <?php if ($r['checklist_id']): ?>
          <a href="<?= e(url('checklist.php?id=' . (int) $r['checklist_id'])) ?>"><?= e($r['checklist_title']) ?></a>
        <?php else: ?>
          <span class="muted"><?= e(t('Manuell')) ?></span>
        <?php endif; ?>
      </td>
      <td><?= e($r['note']) ?></td>
      <?php if ($canEdit): ?>
      <td class="right">
        <?php if (!$r['checklist_id']): ?>
        <form method="post" class="confirm-form">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="delete">
          <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
          <input type="hidden" name="back" value="<?= e($qs ? '?' . $qs : '') ?>">
          <button class="btn btn-small btn-ghost" type="submit" title="<?= e(t('Ta bort')) ?>">✕</button>
        </form>
        <?php endif; ?>
      </td>
      <?php endif; ?>
    </tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?>
    <tr><td colspan="7" class="muted center"><?= e(t('Ingen historik.')) ?></td></tr>
  <?php endif; ?>
  </tbody>
</table>
</div>
<?php
Layout::footer();
