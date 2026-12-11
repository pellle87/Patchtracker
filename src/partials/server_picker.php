<?php
/**
 * Server checkbox list. Expects:
 *   $servers  list of server rows (with last_patched)
 *   $selected list of selected server ids
 */
$envs = array_values(array_unique(array_filter(array_column($servers, 'environment'))));
sort($envs);
?>
<div class="picker">
  <div class="picker-bar">
    <input type="search" class="picker-filter" placeholder="<?= e(t('Filtrera på namn, IP eller OS…')) ?>">
    <button type="button" class="btn btn-small picker-all"><?= e(t('Markera alla')) ?></button>
    <button type="button" class="btn btn-small picker-none"><?= e(t('Avmarkera alla')) ?></button>
    <?php foreach ($envs as $env): ?>
      <button type="button" class="btn btn-small picker-env" data-env="<?= e($env) ?>">+ <?= e($env) ?></button>
    <?php endforeach; ?>
    <span class="picker-count muted small"></span>
  </div>
  <div class="picker-list">
    <?php foreach ($servers as $srv): [$cls, $age] = Servers::ageStatus($srv['last_patched']); ?>
      <label class="picker-item" data-search="<?= e(strtolower($srv['hostname'] . ' ' . $srv['ip'] . ' ' . $srv['os'] . ' ' . $srv['environment'])) ?>"
             data-env="<?= e($srv['environment']) ?>">
        <input type="checkbox" name="servers[]" value="<?= (int) $srv['id'] ?>" <?= in_array((int) $srv['id'], $selected, true) ? 'checked' : '' ?>>
        <span class="pi-name"><?= e($srv['hostname']) ?></span>
        <span class="pi-meta mono"><?= e($srv['ip']) ?></span>
        <span class="pi-meta"><?= e($srv['os']) ?></span>
        <span class="pi-meta"><?= e($srv['environment']) ?></span>
        <span class="age <?= $cls ?>" title="<?= e(t('Senast patchad')) ?>"><?= e($age) ?></span>
      </label>
    <?php endforeach; ?>
    <?php if (!$servers): ?>
      <p class="muted"><?= e(t('Inga aktiva servrar. Lägg till servrar under Servrar.')) ?></p>
    <?php endif; ?>
  </div>
</div>
