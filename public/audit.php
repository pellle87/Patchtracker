<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

require_role('admin');

$q = get_str('q', 100);
$params = [];
$where = '';
if ($q !== '') {
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $where = 'WHERE a.action LIKE ? OR a.details LIKE ? OR u.username LIKE ? OR a.ip LIKE ?';
    $params = [$like, $like, $like, $like];
}
$rows = Db::all(
    "SELECT a.*, u.username FROM audit_log a LEFT JOIN users u ON u.id = a.user_id $where ORDER BY a.id DESC LIMIT 500",
    $params
);

Layout::header(t('Händelselogg'), 'audit.php');
?>
<div class="page-head">
  <h1><?= e(t('Händelselogg')) ?></h1>
  <form method="get" class="actions"><input type="search" name="q" value="<?= e($q) ?>" placeholder="<?= e(t('Sök…')) ?>"></form>
</div>
<div class="card no-pad">
<table class="table compact">
  <thead><tr><th><?= e(t('Tid')) ?></th><th><?= e(t('Användare')) ?></th><th><?= e(t('Händelse')) ?></th><th><?= e(t('Detaljer')) ?></th><th>IP</th></tr></thead>
  <tbody>
  <?php foreach ($rows as $r): ?>
    <tr>
      <td class="nowrap"><?= e(fmt_date($r['created_at'], true)) ?></td>
      <td><?= e($r['username'] ?? '–') ?></td>
      <td><code><?= e($r['action']) ?></code></td>
      <td><?= e($r['details']) ?></td>
      <td class="mono small"><?= e($r['ip']) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php
Layout::footer();
