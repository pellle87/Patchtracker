<?php
/**
 * Checkbox list of servers with their services underneath. Expects:
 *   $servers           list of server rows (with last_patched)
 *   $selected          selected server ids
 * Optional:
 *   $servicesByServer  server id => list of service rows (Services::byServer())
 *   $selectedServices  selected service ids
 *   $excludeKeys       item keys to leave out, e.g. ['s:3', 'v:7'] (already in a checklist)
 */
$servicesByServer ??= [];
$selectedServices ??= [];
$excludeKeys ??= [];
$envs = array_values(array_unique(array_filter(array_column($servers, 'environment'))));
sort($envs);
$rows = 0;
?>
<div class="picker">
  <div class="picker-bar">
    <input type="search" class="picker-filter" placeholder="<?= e(t('Filtrera på namn, IP, OS eller tjänst…')) ?>">
    <button type="button" class="btn btn-small picker-all"><?= e(t('Markera alla')) ?></button>
    <button type="button" class="btn btn-small picker-none"><?= e(t('Avmarkera alla')) ?></button>
    <?php foreach ($envs as $env): ?>
      <button type="button" class="btn btn-small picker-env" data-env="<?= e($env) ?>">+ <?= e($env) ?></button>
    <?php endforeach; ?>
    <?php if ($servicesByServer): ?>
      <label class="check small picker-toggle"><input type="checkbox" class="picker-with-services" checked> <?= e(t('inkl. tjänster')) ?></label>
    <?php endif; ?>
    <span class="picker-count muted small"></span>
  </div>
  <div class="picker-list">
    <?php foreach ($servers as $srv):
        $sid = (int) $srv['id'];
        $svcs = array_values(array_filter(
            $servicesByServer[$sid] ?? [],
            fn($v) => !in_array('v:' . (int) $v['id'], $excludeKeys, true)
        ));
        $serverExcluded = in_array('s:' . $sid, $excludeKeys, true);
        if ($serverExcluded && !$svcs) {
            continue;
        }
        $rows++;
        $search = strtolower($srv['hostname'] . ' ' . $srv['ip'] . ' ' . $srv['os'] . ' ' . $srv['environment']
            . ' ' . implode(' ', array_map(fn($v) => $v['name'] . ' ' . $v['version'], $svcs)));
        [$cls, $age] = Servers::ageStatus($srv['last_patched']);
        ?>
      <div class="picker-group" data-search="<?= e($search) ?>" data-env="<?= e($srv['environment']) ?>">
        <label class="picker-item<?= $serverExcluded ? ' picker-head' : '' ?>">
          <?php if ($serverExcluded): ?>
            <span></span>
          <?php else: ?>
            <input type="checkbox" class="pick-server" name="servers[]" value="<?= $sid ?>" <?= in_array($sid, $selected, true) ? 'checked' : '' ?>>
          <?php endif; ?>
          <span class="pi-name"><?= e($srv['hostname']) ?></span>
          <span class="pi-meta mono"><?= e($srv['ip']) ?></span>
          <span class="pi-meta"><?= e($srv['os']) ?></span>
          <span class="pi-meta"><?= e($srv['environment']) ?></span>
          <?php if ($serverExcluded): ?>
            <span class="small muted"><?= e(t('redan med')) ?></span>
          <?php else: ?>
            <span class="age <?= $cls ?>" title="<?= e(t('Senast patchad')) ?>"><?= e($age) ?></span>
          <?php endif; ?>
        </label>
        <?php foreach ($svcs as $v): [$vcls, $vage] = Servers::ageStatus($v['last_patched']); ?>
          <label class="picker-item service">
            <input type="checkbox" class="pick-service" name="services[]" value="<?= (int) $v['id'] ?>" <?= in_array((int) $v['id'], $selectedServices, true) ? 'checked' : '' ?>>
            <span class="pi-name">↳ <?= e($v['name']) ?></span>
            <span class="pi-meta"><?= e($v['version']) ?></span>
            <span class="pi-meta"><?= e($v['category']) ?></span>
            <span class="pi-meta"></span>
            <span class="age <?= $vcls ?>" title="<?= e(t('Senast patchad')) ?>"><?= e($vage) ?></span>
          </label>
        <?php endforeach; ?>
      </div>
    <?php endforeach; ?>
    <?php if ($rows === 0): ?>
      <p class="muted picker-empty"><?= e(t('Inga aktiva servrar. Lägg till servrar under Servrar.')) ?></p>
    <?php endif; ?>
  </div>
</div>
