<?php
declare(strict_types=1);

final class Checklists
{
    /** Adds servers and services to a checklist; ones already on it are skipped. */
    public static function addItems(int $checklistId, array $serverIds, array $serviceIds): void
    {
        foreach ($serverIds as $sid) {
            Db::exec(
                'INSERT IGNORE INTO checklist_items (checklist_id, server_id, service_id, item_key)
                 SELECT ?, id, NULL, ? FROM servers WHERE id = ?',
                [$checklistId, 's:' . (int) $sid, (int) $sid]
            );
        }
        foreach ($serviceIds as $vid) {
            Db::exec(
                'INSERT IGNORE INTO checklist_items (checklist_id, server_id, service_id, item_key)
                 SELECT ?, server_id, id, ? FROM services WHERE id = ?',
                [$checklistId, 'v:' . (int) $vid, (int) $vid]
            );
        }
    }

    /** Rows of a checklist: servers first, each followed by its services. */
    public static function items(int $checklistId): array
    {
        return Db::all(
            "SELECT ci.*, s.hostname, s.ip, s.os, s.environment, v.name AS service_name, v.version AS service_version,
                    us.display_name AS done_by_name,
                    (SELECT MAX(ph.patched_at) FROM patch_history ph
                      WHERE ph.server_id = ci.server_id
                        AND ((ci.service_id IS NULL AND ph.service_id IS NULL) OR ph.service_id = ci.service_id)
                        AND (ci.history_id IS NULL OR ph.id <> ci.history_id)) AS last_patched
             FROM checklist_items ci
             JOIN servers s ON s.id = ci.server_id
             LEFT JOIN services v ON v.id = ci.service_id
             LEFT JOIN users us ON us.id = ci.done_by
             WHERE ci.checklist_id = ?
             ORDER BY s.environment, s.hostname, ci.service_id IS NOT NULL, v.name",
            [$checklistId]
        );
    }
}
