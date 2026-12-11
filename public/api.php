<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

$u = require_role('operator');
if (!is_post()) {
    json_out(['ok' => false, 'error' => 'POST required'], 405);
}
csrf_check();

$action = post_str('action', 30);

/** Loads an item that belongs to an open checklist. */
$loadItem = function (int $itemId): array {
    $item = Db::row(
        'SELECT ci.*, c.status, c.title, s.hostname, v.name AS service_name FROM checklist_items ci
         JOIN checklists c ON c.id = ci.checklist_id JOIN servers s ON s.id = ci.server_id
         LEFT JOIN services v ON v.id = ci.service_id
         WHERE ci.id = ?',
        [$itemId]
    );
    if (!$item) {
        json_out(['ok' => false, 'error' => t('Raden finns inte.')], 404);
    }
    if ($item['status'] !== 'open') {
        json_out(['ok' => false, 'error' => t('Checklistan är klar och kan inte ändras.')], 409);
    }
    return $item;
};

$counts = function (int $checklistId): array {
    return [
        'done_count' => (int) Db::val('SELECT COUNT(*) FROM checklist_items WHERE checklist_id = ? AND done = 1', [$checklistId]),
        'total' => (int) Db::val('SELECT COUNT(*) FROM checklist_items WHERE checklist_id = ?', [$checklistId]),
    ];
};

switch ($action) {
    case 'toggle_item':
        $item = $loadItem(post_int('item'));
        $done = post_int('done') === 1;
        $result = Db::tx(function () use ($item, $done, $u) {
            // Lock the row so two people ticking at once can't create double history.
            $cur = Db::row('SELECT done, history_id FROM checklist_items WHERE id = ? FOR UPDATE', [$item['id']]);
            if ($done && !(int) $cur['done']) {
                Db::exec(
                    'INSERT INTO patch_history (server_id, service_id, patched_at, user_id, checklist_id, note) VALUES (?, ?, NOW(), ?, ?, ?)',
                    [$item['server_id'], $item['service_id'], $u['id'], $item['checklist_id'], $item['note']]
                );
                $hid = Db::lastId();
                Db::exec(
                    'UPDATE checklist_items SET done = 1, done_at = NOW(), done_by = ?, history_id = ? WHERE id = ?',
                    [$u['id'], $hid, $item['id']]
                );
            } elseif (!$done && (int) $cur['done']) {
                if ($cur['history_id']) {
                    Db::exec('DELETE FROM patch_history WHERE id = ?', [$cur['history_id']]);
                }
                Db::exec(
                    'UPDATE checklist_items SET done = 0, done_at = NULL, done_by = NULL, history_id = NULL WHERE id = ?',
                    [$item['id']]
                );
            }
            return Db::row('SELECT done, done_at FROM checklist_items WHERE id = ?', [$item['id']]);
        });
        $what = $item['service_name'] ? $item['service_name'] . ' @ ' . $item['hostname'] : $item['hostname'];
        audit($done ? 'patched' : 'patch_undone', $what . ' / ' . $item['title']);
        json_out([
            'ok' => true,
            'done' => (int) $result['done'] === 1,
            'info' => (int) $result['done'] === 1 ? fmt_date($result['done_at'], true) . ' · ' . ($u['display_name'] ?: $u['username']) : '',
        ] + $counts((int) $item['checklist_id']));

    case 'item_note':
        $item = $loadItem(post_int('item'));
        $note = post_str('note', 500);
        Db::exec('UPDATE checklist_items SET note = ? WHERE id = ?', [$note, $item['id']]);
        if ($item['history_id']) {
            Db::exec('UPDATE patch_history SET note = ? WHERE id = ?', [$note, $item['history_id']]);
        }
        json_out(['ok' => true]);
}

json_out(['ok' => false, 'error' => 'Unknown action'], 400);
