<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

$u = require_login();
$canEdit = has_role('operator');

if (is_post()) {
    require_role('operator');
    csrf_check();
    $action = post_str('action', 20);

    if ($action === 'save') {
        $id = post_int('id');
        $rec = post_str('recurrence', 20);
        $d = [
            'name' => post_str('name', 190),
            'description' => post_str('description', 5000),
            'recurrence' => in_array($rec, ['once', 'weekly', 'monthly_nth', 'monthly_day'], true) ? $rec : 'monthly_nth',
            'interval_n' => max(1, min(52, post_int('interval_n'))),
            'weekday' => max(1, min(7, post_int('weekday'))),
            'nth' => in_array(post_int('nth'), [1, 2, 3, 4, 5, -1], true) ? post_int('nth') : 2,
            'day_of_month' => max(1, min(31, post_int('day_of_month'))),
            'offset_days' => max(-31, min(31, post_int('offset_days'))),
            'start_date' => post_str('start_date', 10),
            'time_of_day' => preg_match('/^\d{2}:\d{2}$/', post_str('time_of_day', 5)) ? post_str('time_of_day', 5) . ':00' : null,
            'active' => isset($_POST['active']) ? 1 : 0,
        ];
        $serverIds = post_ids('servers');
        $serviceIds = post_ids('services');
        if ($d['name'] === '' || !valid_date($d['start_date'])) {
            flash('error', t('Namn och startdatum krävs.'));
            redirect('schedules.php?edit=' . $id);
        }
        Db::tx(function () use (&$id, $d, $serverIds, $serviceIds) {
            if ($id > 0) {
                Db::exec(
                    'UPDATE schedules SET name=?, description=?, recurrence=?, interval_n=?, weekday=?, nth=?, day_of_month=?,
                     offset_days=?, start_date=?, time_of_day=?, active=? WHERE id=?',
                    [...array_values($d), $id]
                );
            } else {
                Db::exec(
                    'INSERT INTO schedules (name, description, recurrence, interval_n, weekday, nth, day_of_month, offset_days,
                     start_date, time_of_day, active) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
                    array_values($d)
                );
                $id = Db::lastId();
            }
            Db::exec('DELETE FROM schedule_servers WHERE schedule_id = ?', [$id]);
            foreach ($serverIds as $sid) {
                Db::exec('INSERT IGNORE INTO schedule_servers (schedule_id, server_id) SELECT ?, id FROM servers WHERE id = ?', [$id, $sid]);
            }
            Db::exec('DELETE FROM schedule_services WHERE schedule_id = ?', [$id]);
            foreach ($serviceIds as $vid) {
                Db::exec('INSERT IGNORE INTO schedule_services (schedule_id, service_id) SELECT ?, id FROM services WHERE id = ?', [$id, $vid]);
            }
        });
        audit('schedule_saved', $d['name']);
        flash('success', t('Schemat sparades.'));
        redirect('schedules.php');
    }

    if ($action === 'delete') {
        $s = Db::row('SELECT name FROM schedules WHERE id = ?', [post_int('id')]);
        if ($s) {
            Db::exec('DELETE FROM schedules WHERE id = ?', [post_int('id')]);
            audit('schedule_deleted', $s['name']);
            flash('success', t('Schemat togs bort.'));
        }
        redirect('schedules.php');
    }
}

/* ---------- Edit form ---------- */
if ($canEdit && (isset($_GET['new']) || get_int('edit') > 0)) {
    $id = get_int('edit');
    $s = $id ? Db::row('SELECT * FROM schedules WHERE id = ?', [$id]) : null;
    if ($id && !$s) {
        redirect('schedules.php');
    }
    $s ??= [
        'id' => 0, 'name' => '', 'description' => '', 'recurrence' => 'monthly_nth', 'interval_n' => 1, 'weekday' => 2,
        'nth' => 2, 'day_of_month' => 1, 'offset_days' => 0, 'start_date' => date('Y-m-d'), 'time_of_day' => null, 'active' => 1,
    ];
    $selected = $id ? array_map('intval', array_column(Db::all('SELECT server_id FROM schedule_servers WHERE schedule_id = ?', [$id]), 'server_id')) : [];
    $selectedServices = $id ? array_map('intval', array_column(Db::all('SELECT service_id FROM schedule_services WHERE schedule_id = ?', [$id]), 'service_id')) : [];
    $servers = Servers::all(true);
    $servicesByServer = Services::byServer();

    Layout::header($id ? t('Redigera schema') : t('Nytt schema'), 'schedules.php');
    ?>
<h1><?= e($id ? t('Redigera schema') : t('Nytt schema')) ?></h1>
<form method="post" class="card" id="schedule-form">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save">
  <input type="hidden" name="id" value="<?= (int) $s['id'] ?>">
  <div class="grid2">
    <label><?= e(t('Namn')) ?><input name="name" value="<?= e($s['name']) ?>" required maxlength="190" placeholder="<?= e(t('t.ex. Patch Tuesday – Prod')) ?>"></label>
    <label><?= e(t('Startdatum')) ?><input type="date" name="start_date" value="<?= e($s['start_date']) ?>" required></label>
  </div>
  <label><?= e(t('Beskrivning')) ?><textarea name="description" rows="2"><?= e($s['description']) ?></textarea></label>

  <fieldset>
    <legend><?= e(t('Återkommer')) ?></legend>
    <div class="grid4">
      <label><?= e(t('Typ')) ?>
        <select name="recurrence" id="recurrence">
          <option value="monthly_nth" <?= $s['recurrence'] === 'monthly_nth' ? 'selected' : '' ?>><?= e(t('Veckodag i månaden (t.ex. andra tisdagen)')) ?></option>
          <option value="monthly_day" <?= $s['recurrence'] === 'monthly_day' ? 'selected' : '' ?>><?= e(t('Datum i månaden')) ?></option>
          <option value="weekly" <?= $s['recurrence'] === 'weekly' ? 'selected' : '' ?>><?= e(t('Varje vecka')) ?></option>
          <option value="once" <?= $s['recurrence'] === 'once' ? 'selected' : '' ?>><?= e(t('En gång')) ?></option>
        </select>
      </label>
      <label data-rec="monthly_nth"><?= e(t('Vilken')) ?>
        <select name="nth">
          <?php foreach ([1, 2, 3, 4, 5, -1] as $n): ?>
            <option value="<?= $n ?>" <?= (int) $s['nth'] === $n ? 'selected' : '' ?>><?= e(Schedule::nthLabel($n)) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label data-rec="monthly_nth weekly"><?= e(t('Veckodag')) ?>
        <select name="weekday">
          <?php foreach (Schedule::WEEKDAYS as $n => $name): ?>
            <option value="<?= $n ?>" <?= (int) $s['weekday'] === $n ? 'selected' : '' ?>><?= e(t($name)) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label data-rec="monthly_day"><?= e(t('Dag i månaden')) ?><input type="number" name="day_of_month" min="1" max="31" value="<?= (int) $s['day_of_month'] ?>"></label>
      <label data-rec="monthly_nth monthly_day weekly"><span data-rec-label="weekly"><?= e(t('Var n:e vecka')) ?></span><span data-rec-label="monthly_nth monthly_day"><?= e(t('Var n:e månad')) ?></span>
        <input type="number" name="interval_n" min="1" max="52" value="<?= (int) $s['interval_n'] ?>">
      </label>
      <label data-rec="monthly_nth monthly_day once"><?= e(t('Förskjutning (dagar)')) ?>
        <input type="number" name="offset_days" min="-31" max="31" value="<?= (int) $s['offset_days'] ?>">
      </label>
      <label><?= e(t('Klockslag')) ?><input type="time" name="time_of_day" value="<?= e($s['time_of_day'] ? substr($s['time_of_day'], 0, 5) : '') ?>"></label>
    </div>
    <p class="small muted"><?= e(t('Tips: Microsofts Patch Tuesday är andra tisdagen i månaden. Förskjutning +7 ger t.ex. tisdagen veckan efter.')) ?></p>
  </fieldset>

  <fieldset>
    <legend><?= e(t('Servrar och tjänster som ingår i schemat')) ?></legend>
    <p class="small muted"><?= e(t('Förvalda när du skapar en checklista för en patchdag. Du kan alltid ändra urvalet i checklistan.')) ?></p>
    <?php include __DIR__ . '/../src/partials/server_picker.php'; ?>
  </fieldset>

  <label class="check"><input type="checkbox" name="active" value="1" <?= $s['active'] ? 'checked' : '' ?>> <?= e(t('Aktivt')) ?></label>
  <div class="form-actions">
    <a class="btn" href="<?= e(url('schedules.php')) ?>"><?= e(t('Avbryt')) ?></a>
    <button class="btn btn-primary" type="submit"><?= e(t('Spara')) ?></button>
  </div>
</form>
<?php if ($id): ?>
<form method="post" class="confirm-form mt">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="delete">
  <input type="hidden" name="id" value="<?= (int) $id ?>">
  <button class="btn btn-danger" type="submit"><?= e(t('Ta bort schemat')) ?></button>
</form>
<?php endif; ?>
    <?php
    Layout::footer();
    exit;
}

/* ---------- List ---------- */
$schedules = Db::all(
    'SELECT sc.*, (SELECT COUNT(*) FROM schedule_servers ss WHERE ss.schedule_id = sc.id) AS server_count,
            (SELECT COUNT(*) FROM schedule_services sv WHERE sv.schedule_id = sc.id) AS service_count
     FROM schedules sc ORDER BY sc.active DESC, sc.name'
);
$today = new DateTimeImmutable('today');

Layout::header(t('Patchscheman'), 'schedules.php');
?>
<div class="page-head">
  <h1><?= e(t('Patchscheman')) ?></h1>
  <?php if ($canEdit): ?>
    <div class="actions"><a class="btn btn-primary" href="?new=1">+ <?= e(t('Nytt schema')) ?></a></div>
  <?php endif; ?>
</div>

<?php if (!$schedules): ?>
  <div class="card"><p class="muted"><?= e(t('Inga scheman ännu. Skapa ett schema för att planera patchdagar.')) ?></p></div>
<?php endif; ?>

<div class="cards">
<?php foreach ($schedules as $s):
    $dates = $s['active'] ? Schedule::occurrences($s, $today, 4) : [];
    ?>
  <div class="card schedule-card <?= $s['active'] ? '' : 'inactive' ?>">
    <div class="card-head">
      <h2><?= e($s['name']) ?></h2>
      <?php if (!$s['active']): ?><span class="pill"><?= e(t('Inaktivt')) ?></span><?php endif; ?>
    </div>
    <p class="muted"><?= e(Schedule::describe($s)) ?> · <?= e(t('{n} servrar', ['n' => (int) $s['server_count']])) ?><?php if ($s['service_count']): ?>, <?= e(t('{n} tjänster', ['n' => (int) $s['service_count']])) ?><?php endif; ?></p>
    <?php if ($s['description']): ?><p><?= nl2br(e($s['description'])) ?></p><?php endif; ?>
    <?php if ($dates): ?>
      <h3><?= e(t('Kommande patchdagar')) ?></h3>
      <ul class="date-list">
      <?php foreach ($dates as $d):
          $cl = Db::row('SELECT id, status FROM checklists WHERE schedule_id = ? AND patch_date = ? ORDER BY id DESC LIMIT 1', [$s['id'], $d]);
          ?>
        <li>
          <span class="date"><?= e($d) ?></span>
          <?php if ($cl): ?>
            <a class="btn btn-small" href="<?= e(url('checklist.php?id=' . (int) $cl['id'])) ?>">
              <?= e($cl['status'] === 'completed' ? t('Klar – visa') : t('Öppna checklista')) ?>
            </a>
          <?php elseif ($canEdit): ?>
            <a class="btn btn-small btn-primary" href="<?= e(url('checklists.php?new=1&schedule=' . (int) $s['id'] . '&date=' . $d)) ?>">
              <?= e(t('Skapa checklista')) ?>
            </a>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <?php if ($canEdit): ?>
      <div class="card-foot"><a class="btn btn-small" href="?edit=<?= (int) $s['id'] ?>"><?= e(t('Redigera')) ?></a></div>
    <?php endif; ?>
  </div>
<?php endforeach; ?>
</div>
<?php
Layout::footer();
