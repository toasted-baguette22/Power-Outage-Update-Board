<?php
declare(strict_types=1);

/**
 * All database access. Every query that includes user input uses a PDO
 * prepared statement with bound parameters; the only SQL built dynamically
 * (ORDER BY and placeholder lists) comes from fixed whitelists or integer counts.
 */
final class OutageRepository
{
    public function __construct(private PDO $db)
    {
    }

    /* ---------- lookups ---------- */

    /** @return array<int,array{code:string,name:string}> */
    public function zones(): array
    {
        return $this->db->query('SELECT code, name FROM zones ORDER BY code')->fetchAll();
    }

    /** @return array<int,array{key:string,label:string}> */
    public function services(): array
    {
        return $this->db->query('SELECT key, label FROM services ORDER BY rowid')->fetchAll();
    }

    /* ---------- read ---------- */

    private const BASE_SELECT = "
        SELECT o.*, z.name AS zone_name,
               (SELECT COUNT(*) FROM confirmations c WHERE c.outage_id = o.id) AS confirmations,
               EXISTS (SELECT 1 FROM confirmations c WHERE c.outage_id = o.id AND c.voter_token = :me) AS confirmed_by_me
        FROM outages o
        JOIN zones z ON z.code = o.zone_code";

    /**
     * @param array<string,string> $f validated filters
     * @return array<int,array<string,mixed>>
     */
    public function list(array $f, string $me): array
    {
        $where = [];
        $params = [':me' => $me];

        if ($f['zone'] !== '') {
            $where[] = 'o.zone_code = :zone';
            $params[':zone'] = $f['zone'];
        }
        if ($f['status'] === 'active') {
            $where[] = "o.status <> 'restored'";
        } elseif ($f['status'] !== '') {
            $where[] = 'o.status = :status';
            $params[':status'] = $f['status'];
        }
        if ($f['service'] !== '') {
            $where[] = 'EXISTS (SELECT 1 FROM outage_services s WHERE s.outage_id = o.id AND s.service_key = :service)';
            $params[':service'] = $f['service'];
        }
        if ($f['q'] !== '') {
            // escape LIKE wildcards so "%" and "_" in the search text are literal
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $f['q']) . '%';
            $where[] = "(o.reporter_name LIKE :q ESCAPE '\\' OR o.description LIKE :q ESCAPE '\\' OR z.name LIKE :q ESCAPE '\\')";
            $params[':q'] = $like;
        }

        $orderMap = [   // whitelist: user input only selects a key, never reaches SQL
            'newest'    => 'o.started_at DESC, o.id DESC',
            'longest'   => "(julianday(COALESCE(o.restored_at, strftime('%Y-%m-%dT%H:%M:%SZ','now'))) - julianday(o.started_at)) DESC, o.id DESC",
            'confirmed' => 'confirmations DESC, o.id DESC',
        ];
        $sql = self::BASE_SELECT
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY ' . $orderMap[$f['sort']];

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        return $this->attachServices($rows);
    }

    public function total(): int
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM outages')->fetchColumn();
    }

    /** @return array<string,mixed>|null */
    public function find(int $id, string $me): ?array
    {
        $stmt = $this->db->prepare(self::BASE_SELECT . ' WHERE o.id = :id');
        $stmt->execute([':id' => $id, ':me' => $me]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        return $this->attachServices([$row])[0];
    }

    /** @return array<int,array<string,mixed>> */
    public function timeline(int $id): array
    {
        $stmt = $this->db->prepare(
            'SELECT event_type, message, created_at FROM timeline_events WHERE outage_id = :id ORDER BY created_at, id'
        );
        $stmt->execute([':id' => $id]);
        return $stmt->fetchAll();
    }

    /** @param array<int,array<string,mixed>> $rows */
    private function attachServices(array $rows): array
    {
        if (!$rows) {
            return [];
        }
        $ids = array_map(fn($r) => (int) $r['id'], $rows);
        $marks = implode(',', array_fill(0, count($ids), '?'));   // only "?" characters
        $stmt = $this->db->prepare("SELECT outage_id, service_key FROM outage_services WHERE outage_id IN ($marks) ORDER BY service_key");
        $stmt->execute($ids);
        $map = [];
        foreach ($stmt->fetchAll() as $s) {
            $map[(int) $s['outage_id']][] = $s['service_key'];
        }
        foreach ($rows as &$r) {
            $r['services'] = $map[(int) $r['id']] ?? [];
        }
        return $rows;
    }

    /** @return array<string,mixed> */
    public function summary(): array
    {
        $db = $this->db;
        $active = (int) $db->query("SELECT COUNT(*) FROM outages WHERE status <> 'restored'")->fetchColumn();
        $unverified = (int) $db->query("SELECT COUNT(*) FROM outages WHERE status = 'reported'")->fetchColumn();
        $avg = $db->query(
            "SELECT AVG((julianday(restored_at) - julianday(started_at)) * 86400) FROM outages WHERE status = 'restored' AND restored_at IS NOT NULL"
        )->fetchColumn();
        $top = $db->query(
            "SELECT z.name AS name, COUNT(*) AS n FROM outages o JOIN zones z ON z.code = o.zone_code
             WHERE o.status <> 'restored' GROUP BY z.code ORDER BY n DESC, z.code LIMIT 1"
        )->fetch();
        return [
            'active'               => $active,
            'awaitingVerification' => $unverified,
            'avgRestorationSeconds' => $avg === null || $avg === false ? null : (int) round((float) $avg),
            'topZone'              => $top ? ['name' => $top['name'], 'count' => (int) $top['n']] : null,
        ];
    }

    /** First active report in the same zone started within the duplicate window. */
    public function findDuplicate(string $zone, string $startedAt, int $windowHours): ?array
    {
        $lo = gmdate('Y-m-d\TH:i:s\Z', strtotime($startedAt) - $windowHours * 3600);
        $hi = gmdate('Y-m-d\TH:i:s\Z', strtotime($startedAt) + $windowHours * 3600);
        $stmt = $this->db->prepare(
            "SELECT o.id, o.started_at, o.status, z.name AS zone_name
             FROM outages o JOIN zones z ON z.code = o.zone_code
             WHERE o.zone_code = :zone AND o.status <> 'restored' AND o.started_at BETWEEN :lo AND :hi
             ORDER BY o.started_at DESC LIMIT 1"
        );
        $stmt->execute([':zone' => $zone, ':lo' => $lo, ':hi' => $hi]);
        return $stmt->fetch() ?: null;
    }

    /* ---------- create ---------- */

    /** @param array<string,mixed> $d validated data */
    public function create(array $d, string $owner): int
    {
        $now = Validator::nowUtc();
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                'INSERT INTO outages (zone_code, reporter_name, email, severity, description, started_at, status, owner_token, created_at, updated_at)
                 VALUES (:zone, :name, :email, :sev, :desc, :started, \'reported\', :owner, :now, :now)'
            );
            $stmt->execute([
                ':zone' => $d['zone'], ':name' => $d['reporter_name'], ':email' => $d['email'],
                ':sev' => $d['severity'], ':desc' => $d['description'], ':started' => $d['started_at'],
                ':owner' => $owner, ':now' => $now,
            ]);
            $id = (int) $this->db->lastInsertId();
            $this->replaceServices($id, $d['services']);
            // the reporter counts as the first confirmation
            $this->db->prepare('INSERT INTO confirmations (outage_id, voter_token, created_at) VALUES (:id, :v, :now)')
                ->execute([':id' => $id, ':v' => $owner, ':now' => $now]);
            $this->addEvent($id, 'reported', 'Reported by ' . $d['reporter_name'] . '.');
            $this->db->commit();
            return $id;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /* ---------- update / delete ---------- */

    /** Reporter edits their own report. @param array<string,mixed> $d */
    public function updateReport(int $id, array $d): void
    {
        $this->db->beginTransaction();
        try {
            $this->db->prepare(
                'UPDATE outages SET reporter_name = :name, email = :email, severity = :sev, description = :desc, updated_at = :now WHERE id = :id'
            )->execute([
                ':name' => $d['reporter_name'], ':email' => $d['email'], ':sev' => $d['severity'],
                ':desc' => $d['description'], ':now' => Validator::nowUtc(), ':id' => $id,
            ]);
            $this->replaceServices($id, $d['services']);
            $this->addEvent($id, 'note', 'Report details edited by the reporter.');
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Add a neighbour confirmation; auto-verify at the threshold. Returns false if already confirmed. */
    public function confirm(int $id, string $voter, int $threshold): bool
    {
        $this->db->beginTransaction();
        try {
            $now = Validator::nowUtc();
            $ins = $this->db->prepare('INSERT OR IGNORE INTO confirmations (outage_id, voter_token, created_at) VALUES (:id, :v, :now)');
            $ins->execute([':id' => $id, ':v' => $voter, ':now' => $now]);
            if ($ins->rowCount() === 0) {
                $this->db->rollBack();
                return false;
            }
            $count = $this->db->prepare('SELECT COUNT(*) FROM confirmations WHERE outage_id = :id');
            $count->execute([':id' => $id]);
            if ((int) $count->fetchColumn() >= $threshold) {
                $upd = $this->db->prepare("UPDATE outages SET status = 'verified', updated_at = :now WHERE id = :id AND status = 'reported'");
                $upd->execute([':now' => $now, ':id' => $id]);
                if ($upd->rowCount() === 1) {
                    $this->addEvent($id, 'verified', "Reached $threshold neighbour confirmations - auto-verified.");
                }
            }
            $this->db->commit();
            return true;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Utility-desk update. @param array<string,mixed> $d validated data, @param array<string,mixed> $current */
    public function applyDeskUpdate(int $id, array $d, array $current): void
    {
        $this->db->beginTransaction();
        try {
            $now = Validator::nowUtc();
            $restoredAt = $d['status'] === 'restored' && $current['status'] !== 'restored' ? $now : $current['restored_at'];
            $etr = $d['etr_at'] ?? $current['etr_at'];
            $etrNote = $d['etr_at'] !== null ? $d['etr_note'] : $current['etr_note'];
            $this->db->prepare(
                'UPDATE outages SET status = :st, restored_at = :rest, etr_at = :etr, etr_note = :etrn, updated_at = :now WHERE id = :id'
            )->execute([
                ':st' => $d['status'], ':rest' => $restoredAt, ':etr' => $d['status'] === 'restored' ? $current['etr_at'] : $etr,
                ':etrn' => $etrNote, ':now' => $now, ':id' => $id,
            ]);
            $type = match ($d['status']) {
                'restored' => 'restored',
                'crew'     => 'crew',
                'verified' => 'verified',
                default    => 'note',
            };
            if ($d['status'] === $current['status']) {
                $type = 'note';
            }
            $this->addEvent($id, $type, $d['note']);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function delete(int $id): bool
    {
        $stmt = $this->db->prepare('DELETE FROM outages WHERE id = :id');   // children removed by ON DELETE CASCADE
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() === 1;
    }

    /* ---------- internals ---------- */

    public function addEvent(int $id, string $type, string $message, ?string $at = null): void
    {
        $this->db->prepare('INSERT INTO timeline_events (outage_id, event_type, message, created_at) VALUES (:id, :t, :m, :at)')
            ->execute([':id' => $id, ':t' => $type, ':m' => $message, ':at' => $at ?? Validator::nowUtc()]);
    }

    /** @param array<int,string> $keys */
    private function replaceServices(int $id, array $keys): void
    {
        $this->db->prepare('DELETE FROM outage_services WHERE outage_id = :id')->execute([':id' => $id]);
        $ins = $this->db->prepare('INSERT INTO outage_services (outage_id, service_key) VALUES (:id, :k)');
        foreach ($keys as $k) {
            $ins->execute([':id' => $id, ':k' => $k]);
        }
    }
}
