<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

$u = require_login();
$canEdit = has_role('operator');
if (has_role('admin')) {
    Updater::refreshIfStale();
}

$servers = Servers::all(true);
$warn = Servers::warnDays();
$ok = $overdue = $never = 0;
foreach ($servers as $s) {
    $d = days_since($s['last_patched']);
    if ($d === null) {
        $never++;
    } elseif ($d > $warn) {
        $overdue++;
    } else {
        $ok++;
    }
}
$worst = array_filter($servers, fn($s) => $s['last_patched'] === null || days_since($s['last_patched']) > $warn);
usort($worst, fn($a, $b) => strcmp((string) $a['last_patched'], (string) $b['last_patched']));
$worst = array_slice($worst, 0, 10);

$services = Services::all(true);
$svcOverdue = array_filter($services, fn($v) => $v['last_patched'] === null || days_since($v['last_patched']) > $warn);
usort($svcOverdue, fn($a, $b) => strcmp((string) $a['last_patched'], (string) $b['last_patched']));
$svcOverdueCount = count($svcOverdue);
$svcOverdue = array_slice($svcOverdue, 0, 10);

// Upcoming patch days from all active schedules (next 60 days).
$today = new DateTimeImmutable('today');
$until = $today->modify('+60 days');
$upcoming = [];
foreach (Db::all('SELECT sc.*, (SELECT COUNT(*) FROM schedule_servers ss WHERE ss.schedule_id = sc.id) AS server_count,
        (SELECT COUNT(*) FROM schedule_services sv WHERE sv.schedule_id = sc.id) AS service_count
        FROM schedules sc WHERE active = 1') as $sc) {
    foreach (Schedule::occurrences($sc, $today, 5, $until) as $d) {
        $upcoming[] = ['date' => $d, 'schedule' => $sc];
    }
}
usort($upcoming, fn($a, $b) => strcmp($a['date'], $b['date']));
$upcoming = array_slice($upcoming, 0, 10);

$openLists = Db::all(
    "SELECT c.*, (SELECT COUNT(*) FROM checklist_items ci WHERE ci.checklist_id = c.id) AS total,
            (SELECT COUNT(*) FROM checklist_items ci WHERE ci.checklist_id = c.id AND ci.done = 1) AS done
     FROM checklists c WHERE c.status = 'open' ORDER BY c.patch_date"
);

Layout::header(t('Översikt'), 'index.php');
?>
<h1><?= e(t('Översikt')) ?></h1>

<?php if (has_role('admin') && Updater::updateAvailable()): $c = Updater::cached(); ?>
  <div class="alert alert-info">
    <?= e(t('Version {v} finns tillgänglig.', ['v' => $c['version']])) ?>
    <a href="<?= e(url('update.php')) ?>"><?= e(t('Visa uppdatering')) ?></a>
  </div>
<?php endif; ?>

<div class="stats">
  <a class="stat" href="<?= e(url('servers.php')) ?>"><span class="stat-num"><?= count($servers) ?></span><span class="stat-label"><?= e(t('Aktiva servrar')) ?></span></a>
  <div class="stat stat-ok"><span class="stat-num"><?= $ok ?></span><span class="stat-label"><?= e(t('Patchade senaste {n} dagarna', ['n' => $warn])) ?></span></div>
  <div class="stat stat-bad"><span class="stat-num"><?= $overdue ?></span><span class="stat-label"><?= e(t('Försenade')) ?></span></div>
  <div class="stat stat-warn"><span class="stat-num"><?= $never ?></span><span class="stat-label"><?= e(t('Aldrig patchade')) ?></span></div>
  <a class="stat <?= $svcOverdueCount ? 'stat-bad' : 'stat-ok' ?>" href="<?= e(url('services.php')) ?>">
    <span class="stat-num"><?= $svcOverdueCount ?><span class="stat-of"> / <?= count($services) ?></span></span>
    <span class="stat-label"><?= e(t('Tjänster som behöver patchas')) ?></span>
  </a>
</div>

<div class="grid2">
  <div class="card">
    <h2><?= e(t('Kommande patchdagar')) ?></h2>
    <?php if (!$upcoming): ?>
      <p class="muted"><?= e(t('Inga planerade patchdagar.')) ?> <a href="<?= e(url('schedules.php')) ?>"><?= e(t('Skapa ett schema')) ?></a></p>
    <?php else: ?>
    <ul class="date-list">
      <?php foreach ($upcoming as $up):
          $sc = $up['schedule'];
          $cl = Db::row('SELECT id, status FROM checklists WHERE schedule_id = ? AND patch_date = ? ORDER BY id DESC LIMIT 1', [$sc['id'], $up['date']]);
          $diff = (int) $today->diff(new DateTimeImmutable($up['date']))->days;
          ?>
        <li>
          <span class="date"><?= e($up['date']) ?></span>
          <span class="grow"><?= e($sc['name']) ?>
            <span class="small muted"><?= $diff === 0 ? e(t('idag')) : e(t('om {n} d', ['n' => $diff])) ?> · <?= e(t('{n} servrar', ['n' => (int) $sc['server_count']])) ?><?php if ($sc['service_count']): ?>, <?= e(t('{n} tjänster', ['n' => (int) $sc['service_count']])) ?><?php endif; ?></span>
          </span>
          <?php if ($cl): ?>
            <a class="btn btn-small" href="<?= e(url('checklist.php?id=' . (int) $cl['id'])) ?>"><?= e(t('Checklista')) ?></a>
          <?php elseif ($canEdit): ?>
            <a class="btn btn-small btn-primary" href="<?= e(url('checklists.php?new=1&schedule=' . (int) $sc['id'] . '&date=' . $up['date'])) ?>"><?= e(t('Skapa checklista')) ?></a>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </div>

  <div class="card">
    <h2><?= e(t('Pågående checklistor')) ?></h2>
    <?php if (!$openLists): ?>
      <p class="muted"><?= e(t('Inga pågående checklistor.')) ?></p>
    <?php endif; ?>
    <?php foreach ($openLists as $c): $pct = $c['total'] ? (int) round($c['done'] / $c['total'] * 100) : 0; ?>
      <a class="list-row" href="<?= e(url('checklist.php?id=' . (int) $c['id'])) ?>">
        <span class="grow"><strong><?= e($c['title']) ?></strong> <span class="small muted"><?= e($c['patch_date']) ?></span></span>
        <span class="progress small-progress"><span class="progress-bar w-<?= $pct - $pct % 5 ?>"></span></span>
        <span class="small"><?= (int) $c['done'] ?>/<?= (int) $c['total'] ?></span>
      </a>
    <?php endforeach; ?>
  </div>
</div>

<div class="card">
  <h2><?= e(t('Behöver patchas')) ?></h2>
  <?php if (!$worst): ?>
    <p class="muted"><?= e(t('Alla aktiva servrar är patchade inom {n} dagar. 👍', ['n' => $warn])) ?></p>
  <?php else: ?>
  <table class="table compact">
    <thead><tr><th><?= e(t('Server')) ?></th><th><?= e(t('IP-adress')) ?></th><th><?= e(t('Operativsystem')) ?></th><th><?= e(t('Senast patchad')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($worst as $s): [$cls, $age] = Servers::ageStatus($s['last_patched']); ?>
      <tr>
        <td><a href="<?= e(url('history.php?server=' . (int) $s['id'])) ?>"><?= e($s['hostname']) ?></a></td>
        <td class="mono"><?= e($s['ip']) ?></td>
        <td><?= e($s['os']) ?></td>
        <td>
          <span class="age <?= $cls ?>"><?= e($s['last_patched'] ? fmt_date($s['last_patched']) : $age) ?></span>
          <?php if ($s['last_patched']): ?><span class="small muted"><?= e($age) ?></span><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<?php if ($services): ?>
<div class="card">
  <h2><?= e(t('Tjänster som behöver patchas')) ?></h2>
  <?php if (!$svcOverdue): ?>
    <p class="muted"><?= e(t('Alla aktiva tjänster är patchade inom {n} dagar. 👍', ['n' => $warn])) ?></p>
  <?php else: ?>
  <table class="table compact">
    <thead><tr><th><?= e(t('Tjänst')) ?></th><th><?= e(t('Version')) ?></th><th><?= e(t('Server')) ?></th><th><?= e(t('Senast patchad')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($svcOverdue as $v): [$cls, $age] = Servers::ageStatus($v['last_patched']); ?>
      <tr>
        <td><a href="<?= e(url('history.php?service=' . (int) $v['id'])) ?>"><?= e($v['name']) ?></a></td>
        <td><?= e($v['version']) ?></td>
        <td><?= e($v['hostname']) ?></td>
        <td>
          <span class="age <?= $cls ?>"><?= e($v['last_patched'] ? fmt_date($v['last_patched']) : $age) ?></span>
          <?php if ($v['last_patched']): ?><span class="small muted"><?= e($age) ?></span><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php
Layout::footer();
