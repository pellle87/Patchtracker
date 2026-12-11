<?php
declare(strict_types=1);

/** Services (software that is patched separately) running on a server. */
final class Services
{
    public const LAST_PATCHED_SQL = '(SELECT MAX(ph.patched_at) FROM patch_history ph WHERE ph.service_id = v.id)';

    public static function all(bool $activeOnly = false, int $serverId = 0): array
    {
        $where = [];
        $params = [];
        if ($activeOnly) {
            $where[] = 'v.active = 1 AND s.active = 1';
        }
        if ($serverId > 0) {
            $where[] = 'v.server_id = ?';
            $params[] = $serverId;
        }
        $sql = 'SELECT v.*, s.hostname, s.ip, s.environment, s.active AS server_active, '
            . self::LAST_PATCHED_SQL . ' AS last_patched
            FROM services v JOIN servers s ON s.id = v.server_id'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY s.hostname, v.name';
        return Db::all($sql, $params);
    }

    /** @return array<int, array> services grouped by server id */
    public static function byServer(bool $activeOnly = true): array
    {
        $out = [];
        foreach (self::all($activeOnly) as $v) {
            $out[(int) $v['server_id']][] = $v;
        }
        return $out;
    }

    public static function validate(array $d): ?string
    {
        if ($d['name'] === '') {
            return t('Tjänsten måste ha ett namn.');
        }
        if (!Db::val('SELECT id FROM servers WHERE id = ?', [$d['server_id']])) {
            return t('Välj en server.');
        }
        return null;
    }

    /** Removes a service and what refers to it (history, checklist rows). */
    public static function delete(int $id): void
    {
        Db::tx(function () use ($id) {
            Db::exec('DELETE FROM checklist_items WHERE service_id = ?', [$id]);
            Db::exec('DELETE FROM patch_history WHERE service_id = ?', [$id]);
            Db::exec('DELETE FROM services WHERE id = ?', [$id]);
        });
    }

    /** Label shown in lists, e.g. "SQL Server 2022 (srv-sql01)". */
    public static function label(array $v): string
    {
        return trim($v['name'] . ' ' . $v['version']);
    }
}
