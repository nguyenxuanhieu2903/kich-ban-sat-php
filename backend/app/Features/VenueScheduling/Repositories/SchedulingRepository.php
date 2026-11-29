<?php

declare(strict_types=1);

namespace App\Features\VenueScheduling\Repositories;

use App\Infrastructure\Database\BaseRepository;
use PDO;

class SchedulingRepository extends BaseRepository
{
    /**
     * Find session by ID.
     *
     * @return array<string, mixed>|null
     */
    public function findSessionById(int $id): ?array
    {
        return $this->executeQuery(function () use ($id): ?array {
            $stmt = $this->pdo->prepare(
                'SELECT `id`, `game_room_id`, `schedule_proposal_id`, `dm_assignment_id`,
                        `venue_id`, `physical_room_id`, CONCAT(\'SESS_\', `id`) AS `session_code`,
                        DATE(`start_at`) AS `scheduled_date`, TIME(`start_at`) AS `start_time`, TIME(`end_at`) AS `end_time`,
                        `start_at`, `end_at`, `status`, `started_at` AS `actual_start_time`,
                        `completed_at` AS `actual_end_time`, `cancel_reason` AS `cancellation_reason`,
                        `created_at`, `updated_at`
                 FROM `sessions`
                 WHERE `id` = :id
                 LIMIT 1'
            );
            $stmt->bindValue(':id', $id, PDO::PARAM_INT);
            $stmt->execute();

            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            return $result !== false ? $result : null;
        });
    }

    /**
     * Find session by session code or ID.
     *
     * @return array<string, mixed>|null
     */
    public function findSessionByCode(string $sessionCode): ?array
    {
        $id = (int) preg_replace('/[^0-9]/', '', $sessionCode);
        if ($id <= 0) {
            return null;
        }
        return $this->findSessionById($id);
    }

    /**
     * List physical rooms by capacity.
     *
     * @return list<array<string, mixed>>
     */
    public function listAvailablePhysicalRooms(int $minCapacity = 1): array
    {
        return $this->executeQuery(function () use ($minCapacity): array {
            $stmt = $this->pdo->prepare(
                'SELECT `id`, `venue_id`, CONCAT(\'ROOM_\', `id`) AS `code`, `name`, `capacity`, `status`,
                        COALESCE(`is_maintenance`, 0) AS `is_maintenance`, COALESCE(`theme_code`, \'GENERAL\') AS `theme_code`, `description`
                 FROM `physical_rooms`
                 WHERE `status` = \'ACTIVE\' AND (`is_maintenance` = 0 OR `is_maintenance` IS NULL) AND `capacity` >= :min_capacity
                 ORDER BY `capacity` ASC, `name` ASC'
            );
            $stmt->bindValue(':min_capacity', max(1, $minCapacity), PDO::PARAM_INT);
            $stmt->execute();

            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            return $rows;
        });
    }

    /**
     * Check if a physical room has conflicting reservations (sessions or offline hotline blocks).
     */
    public function hasPhysicalRoomConflict(int $physicalRoomId, string $date, string $startTime, string $endTime): bool
    {
        return $this->executeQuery(function () use ($physicalRoomId, $date, $startTime, $endTime): bool {
            $startAt = $date . ' ' . $startTime;
            $endAt = $date . ' ' . $endTime;

            $stmt = $this->pdo->prepare(
                'SELECT (
                    (SELECT COUNT(*) FROM `sessions`
                     WHERE `physical_room_id` = :pr1
                       AND `status` IN (\'SCHEDULED\', \'IN_PROGRESS\')
                       AND `start_at` < DATE_ADD(:end1, INTERVAL 30 MINUTE)
                       AND `end_at` > DATE_SUB(:start1, INTERVAL 30 MINUTE))
                    +
                    (SELECT COUNT(*) FROM `offline_room_blocks`
                     WHERE `physical_room_id` = :pr2
                       AND `start_at` < DATE_ADD(:end2, INTERVAL 30 MINUTE)
                       AND `end_at` > DATE_SUB(:start2, INTERVAL 30 MINUTE))
                 ) AS conflict_count'
            );

            $stmt->bindValue(':pr1', $physicalRoomId, PDO::PARAM_INT);
            $stmt->bindValue(':start1', $startAt, PDO::PARAM_STR);
            $stmt->bindValue(':end1', $endAt, PDO::PARAM_STR);
            $stmt->bindValue(':pr2', $physicalRoomId, PDO::PARAM_INT);
            $stmt->bindValue(':start2', $startAt, PDO::PARAM_STR);
            $stmt->bindValue(':end2', $endAt, PDO::PARAM_STR);
            $stmt->execute();

            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            return !empty($result['conflict_count']) && (int) $result['conflict_count'] > 0;
        });
    }

    /**
     * Find an active physical room with sufficient capacity and no conflicting session or offline block.
     * Enforces strict buffer (default 30m) without degrading to 0m.
     *
     * @return array<string, mixed>|null
     */
    public function findAvailablePhysicalRoom(
        int $minCapacity,
        string $startAt,
        string $endAt,
        int $bufferMinutes = 30,
        ?int $venueId = null
    ): ?array {
        $strictBuffer = max(30, $bufferMinutes);
        return $this->querySingleAvailablePhysicalRoom($minCapacity, $startAt, $endAt, $strictBuffer, $venueId);
    }

    protected function querySingleAvailablePhysicalRoom(
        int $minCapacity,
        string $startAt,
        string $endAt,
        int $bufferMinutes,
        ?int $venueId = null
    ): ?array {
        return $this->executeQuery(function () use ($minCapacity, $startAt, $endAt, $bufferMinutes, $venueId): ?array {
            $venueSql = ($venueId !== null && $venueId > 0) ? ' AND pr.`venue_id` = :target_venue_id' : '';
            $stmt = $this->pdo->prepare(
                'SELECT pr.`id`, pr.`venue_id`, pr.`name`, pr.`capacity`
                 FROM `physical_rooms` pr
                 INNER JOIN `venues` v ON v.`id` = pr.`venue_id` AND v.`status` = \'ACTIVE\'' . $venueSql . '
                 WHERE pr.`status` = \'ACTIVE\'
                   AND pr.`capacity` >= :min_capacity
                   AND (pr.`is_maintenance` = 0 OR pr.`is_maintenance` IS NULL)
                   AND NOT EXISTS (
                       SELECT 1 FROM `sessions` s
                       WHERE s.`physical_room_id` = pr.`id`
                         AND s.`status` IN (\'SCHEDULED\', \'IN_PROGRESS\')
                         AND s.`start_at` < DATE_ADD(:end_at1, INTERVAL :buf1 MINUTE)
                         AND s.`end_at` > DATE_SUB(:start_at1, INTERVAL :buf2 MINUTE)
                   )
                   AND NOT EXISTS (
                       SELECT 1 FROM `offline_room_blocks` orb
                       WHERE orb.`physical_room_id` = pr.`id`
                         AND orb.`start_at` < DATE_ADD(:end_at2, INTERVAL :buf3 MINUTE)
                         AND orb.`end_at` > DATE_SUB(:start_at2, INTERVAL :buf4 MINUTE)
                   )
                 ORDER BY pr.`capacity` ASC, pr.`id` ASC
                 LIMIT 1'
            );
            $stmt->bindValue(':min_capacity', max(1, $minCapacity), PDO::PARAM_INT);
            $stmt->bindValue(':end_at1', $endAt, PDO::PARAM_STR);
            $stmt->bindValue(':start_at1', $startAt, PDO::PARAM_STR);
            $stmt->bindValue(':end_at2', $endAt, PDO::PARAM_STR);
            $stmt->bindValue(':start_at2', $startAt, PDO::PARAM_STR);
            $stmt->bindValue(':buf1', max(0, $bufferMinutes), PDO::PARAM_INT);
            $stmt->bindValue(':buf2', max(0, $bufferMinutes), PDO::PARAM_INT);
            $stmt->bindValue(':buf3', max(0, $bufferMinutes), PDO::PARAM_INT);
            $stmt->bindValue(':buf4', max(0, $bufferMinutes), PDO::PARAM_INT);
            if ($venueId !== null && $venueId > 0) {
                $stmt->bindValue(':target_venue_id', $venueId, PDO::PARAM_INT);
            }
            $stmt->execute();

            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            return $result !== false ? $result : null;
        });
    }

    /**
     * Find an alternative available physical room in the same venue excluding the current room.
     *
     * @return array<string, mixed>|null
     */
    public function findAlternativePhysicalRoom(
        int $venueId,
        int $excludePhysicalRoomId,
        int $minCapacity,
        string $startAt,
        string $endAt,
        int $bufferMinutes = 30
    ): ?array {
        return $this->executeQuery(function () use ($venueId, $excludePhysicalRoomId, $minCapacity, $startAt, $endAt, $bufferMinutes): ?array {
            $strictBuffer = max(30, $bufferMinutes);
            $stmt = $this->pdo->prepare(
                'SELECT pr.`id`, pr.`venue_id`, pr.`name`, pr.`capacity`
                 FROM `physical_rooms` pr
                 INNER JOIN `venues` v ON v.`id` = pr.`venue_id` AND v.`status` = \'ACTIVE\'
                 WHERE pr.`status` = \'ACTIVE\'
                   AND pr.`venue_id` = :venue_id
                   AND pr.`id` != :exclude_id
                   AND pr.`capacity` >= :min_capacity
                   AND (pr.`is_maintenance` = 0 OR pr.`is_maintenance` IS NULL)
                   AND NOT EXISTS (
                       SELECT 1 FROM `sessions` s
                       WHERE s.`physical_room_id` = pr.`id`
                         AND s.`status` IN (\'SCHEDULED\', \'IN_PROGRESS\')
                         AND s.`start_at` < DATE_ADD(:end_at1, INTERVAL :buf1 MINUTE)
                         AND s.`end_at` > DATE_SUB(:start_at1, INTERVAL :buf2 MINUTE)
                   )
                   AND NOT EXISTS (
                       SELECT 1 FROM `offline_room_blocks` orb
                       WHERE orb.`physical_room_id` = pr.`id`
                         AND orb.`start_at` < DATE_ADD(:end_at2, INTERVAL :buf3 MINUTE)
                         AND orb.`end_at` > DATE_SUB(:start_at2, INTERVAL :buf4 MINUTE)
                   )
                 ORDER BY pr.`capacity` ASC, pr.`id` ASC
                 LIMIT 1'
            );
            $stmt->bindValue(':venue_id', $venueId, PDO::PARAM_INT);
            $stmt->bindValue(':exclude_id', $excludePhysicalRoomId, PDO::PARAM_INT);
            $stmt->bindValue(':min_capacity', max(1, $minCapacity), PDO::PARAM_INT);
            $stmt->bindValue(':end_at1', $endAt, PDO::PARAM_STR);
            $stmt->bindValue(':start_at1', $startAt, PDO::PARAM_STR);
            $stmt->bindValue(':end_at2', $endAt, PDO::PARAM_STR);
            $stmt->bindValue(':start_at2', $startAt, PDO::PARAM_STR);
            $stmt->bindValue(':buf1', $strictBuffer, PDO::PARAM_INT);
            $stmt->bindValue(':buf2', $strictBuffer, PDO::PARAM_INT);
            $stmt->bindValue(':buf3', $strictBuffer, PDO::PARAM_INT);
            $stmt->bindValue(':buf4', $strictBuffer, PDO::PARAM_INT);
            $stmt->execute();

            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            return $result !== false ? $result : null;
        });
    }

    /**
     * Find an active DM user who does not have an overlapping session.
     */
    public function findAvailableDmUserId(string $startAt, string $endAt, int $bufferMinutes = 30): ?int
    {
        return $this->executeQuery(function () use ($startAt, $endAt, $bufferMinutes): ?int {
            $bufSec = max(0, $bufferMinutes) * 60;
            $myS = strtotime($startAt);
            $myE = strtotime($endAt);
            $nowTs = time();

            $dmStmt = $this->pdo->query(
                "SELECT u.`id`
                 FROM `users` u
                 INNER JOIN `roles` r ON r.`id` = u.`role_id`
                 WHERE r.`code` = 'DM'
                   AND u.`status` = 'ACTIVE'
                 ORDER BY u.`id` ASC"
            );
            $dmIds = $dmStmt ? array_map('intval', $dmStmt->fetchAll(PDO::FETCH_COLUMN)) : [];
            if (empty($dmIds)) {
                return null;
            }

            if ($myS === false || $myE === false) {
                return $dmIds[0];
            }

            $sessStmt = $this->pdo->prepare(
                "SELECT s.`status`, s.`start_at`, s.`end_at`, s.`started_at`,
                        COALESCE(g.`duration_minutes`, 210) AS `duration_minutes`
                 FROM `sessions` s
                 INNER JOIN `dm_assignments` da ON da.`id` = s.`dm_assignment_id`
                 INNER JOIN `game_rooms` gr ON gr.`id` = s.`game_room_id`
                 INNER JOIN `games` g ON g.`id` = gr.`game_id`
                 WHERE da.`dm_user_id` = :dm_uid
                   AND da.`status` IN ('PENDING', 'ACCEPTED')
                   AND s.`status` IN ('SCHEDULED', 'IN_PROGRESS')
                   AND gr.`status` NOT IN ('CANCELLED', 'COMPLETED', 'EXPIRED')"
            );
            $daOnlyStmt = $this->pdo->prepare(
                "SELECT gr.`target_time_slot`,
                        (SELECT sp.`proposed_start_at` FROM `schedule_proposals` sp WHERE sp.`game_room_id` = gr.`id` AND sp.`status` IN ('PROPOSED', 'CONFIRMED') ORDER BY sp.`id` DESC LIMIT 1) AS `proposed_start_at`,
                        COALESCE(g.`duration_minutes`, 210) AS `duration_minutes`
                 FROM `dm_assignments` da
                 INNER JOIN `game_rooms` gr ON gr.`id` = da.`game_room_id`
                 INNER JOIN `games` g ON g.`id` = gr.`game_id`
                 WHERE da.`dm_user_id` = :dm_uid
                   AND da.`status` IN ('PENDING', 'ACCEPTED')
                   AND gr.`status` NOT IN ('CANCELLED', 'COMPLETED', 'EXPIRED')
                   AND NOT EXISTS (
                       SELECT 1 FROM `sessions` s WHERE s.`game_room_id` = gr.`id` AND s.`status` IN ('SCHEDULED', 'IN_PROGRESS')
                   )"
            );

            foreach ($dmIds as $dmId) {
                $conflict = false;
                $sessStmt->execute([':dm_uid' => $dmId]);
                foreach ($sessStmt->fetchAll(PDO::FETCH_ASSOC) as $sr) {
                    $oDur = max(60, (int) ($sr['duration_minutes'] ?? 210));
                    $isRun = strtoupper((string) $sr['status']) === 'IN_PROGRESS';
                    $wins = [];
                    if (!empty($sr['start_at']) && strtotime((string) $sr['start_at']) !== false) {
                        $s1 = strtotime((string) $sr['start_at']);
                        $e1 = !empty($sr['end_at']) && strtotime((string) $sr['end_at']) !== false
                            ? max(strtotime((string) $sr['end_at']), $s1 + $oDur * 60)
                            : ($s1 + $oDur * 60);
                        $wins[] = [$s1, $e1];
                    }
                    if ($isRun) {
                        $s2 = !empty($sr['started_at']) && strtotime((string) $sr['started_at']) !== false
                            ? strtotime((string) $sr['started_at'])
                            : $nowTs;
                        $e2 = max($s2 + $oDur * 60, $nowTs + 60);
                        $wins[] = [$s2, $e2];
                    }
                    foreach ($wins as [$os, $oe]) {
                        if ($myS < ($oe + $bufSec) && $myE > ($os - $bufSec)) {
                            $conflict = true;
                            break 2;
                        }
                    }
                }
                if ($conflict) {
                    continue;
                }

                $daOnlyStmt->execute([':dm_uid' => $dmId]);
                foreach ($daOnlyStmt->fetchAll(PDO::FETCH_ASSOC) as $dr) {
                    $raw = trim((string) ($dr['proposed_start_at'] ?? $dr['target_time_slot'] ?? ''));
                    $os = $raw !== '' ? strtotime($raw) : false;
                    if ($os === false) {
                        continue;
                    }
                    $oe = $os + max(60, (int) ($dr['duration_minutes'] ?? 210)) * 60;
                    if ($myS < ($oe + $bufSec) && $myE > ($os - $bufSec)) {
                        $conflict = true;
                        break;
                    }
                }
                if (!$conflict) {
                    return $dmId;
                }
            }

            // Không gán chồng lịch Quản trò đang bận: trả về null để caller xử lý (409 DM_UNAVAILABLE)
            return null;
        });
    }

    /**
     * Check if a specific DM has a conflicting assignment or session in [startAt, endAt] +/- bufferMinutes.
     */
    public function hasDmScheduleConflict(
        int $dmUserId,
        string $startAt,
        string $endAt,
        int $excludeRoomId = 0,
        int $bufferMinutes = 30
    ): bool {
        return $this->executeQuery(function () use ($dmUserId, $startAt, $endAt, $excludeRoomId, $bufferMinutes): bool {
            $bufSec = max(0, $bufferMinutes) * 60;
            $myS = strtotime($startAt);
            $myE = strtotime($endAt);
            if ($myS === false || $myE === false) {
                return false;
            }
            $nowTs = time();

            $sessStmt = $this->pdo->prepare(
                "SELECT s.`status`, s.`start_at`, s.`end_at`, s.`started_at`,
                        COALESCE(g.`duration_minutes`, 210) AS `duration_minutes`
                 FROM `sessions` s
                 INNER JOIN `dm_assignments` da ON da.`id` = s.`dm_assignment_id`
                 INNER JOIN `game_rooms` gr ON gr.`id` = s.`game_room_id`
                 INNER JOIN `games` g ON g.`id` = gr.`game_id`
                 WHERE da.`dm_user_id` = :dm_uid
                   AND da.`status` IN ('PENDING', 'ACCEPTED')
                   AND s.`game_room_id` != :ex_rid
                   AND s.`status` IN ('SCHEDULED', 'IN_PROGRESS')
                   AND gr.`status` NOT IN ('CANCELLED', 'COMPLETED', 'EXPIRED')"
            );
            $sessStmt->execute([':dm_uid' => $dmUserId, ':ex_rid' => $excludeRoomId]);
            foreach ($sessStmt->fetchAll(PDO::FETCH_ASSOC) as $sr) {
                $oDur = max(60, (int) ($sr['duration_minutes'] ?? 210));
                $isRun = strtoupper((string) $sr['status']) === 'IN_PROGRESS';
                $wins = [];
                if (!empty($sr['start_at']) && strtotime((string) $sr['start_at']) !== false) {
                    $s1 = strtotime((string) $sr['start_at']);
                    $e1 = !empty($sr['end_at']) && strtotime((string) $sr['end_at']) !== false
                        ? max(strtotime((string) $sr['end_at']), $s1 + $oDur * 60)
                        : ($s1 + $oDur * 60);
                    $wins[] = [$s1, $e1];
                }
                if ($isRun) {
                    $s2 = !empty($sr['started_at']) && strtotime((string) $sr['started_at']) !== false
                        ? strtotime((string) $sr['started_at'])
                        : $nowTs;
                    $e2 = max($s2 + $oDur * 60, $nowTs + 60);
                    $wins[] = [$s2, $e2];
                }
                foreach ($wins as [$os, $oe]) {
                    if ($myS < ($oe + $bufSec) && $myE > ($os - $bufSec)) {
                        return true;
                    }
                }
            }

            $daStmt = $this->pdo->prepare(
                "SELECT gr.`target_time_slot`,
                        (SELECT sp.`proposed_start_at` FROM `schedule_proposals` sp WHERE sp.`game_room_id` = gr.`id` AND sp.`status` IN ('PROPOSED', 'CONFIRMED') ORDER BY sp.`id` DESC LIMIT 1) AS `proposed_start_at`,
                        COALESCE(g.`duration_minutes`, 210) AS `duration_minutes`
                 FROM `dm_assignments` da
                 INNER JOIN `game_rooms` gr ON gr.`id` = da.`game_room_id`
                 INNER JOIN `games` g ON g.`id` = gr.`game_id`
                 WHERE da.`dm_user_id` = :dm_uid
                   AND da.`status` IN ('PENDING', 'ACCEPTED')
                   AND gr.`id` != :ex_rid
                   AND gr.`status` NOT IN ('CANCELLED', 'COMPLETED', 'EXPIRED')
                   AND NOT EXISTS (
                       SELECT 1 FROM `sessions` s WHERE s.`game_room_id` = gr.`id` AND s.`status` IN ('SCHEDULED', 'IN_PROGRESS')
                   )"
            );
            $daStmt->execute([':dm_uid' => $dmUserId, ':ex_rid' => $excludeRoomId]);
            foreach ($daStmt->fetchAll(PDO::FETCH_ASSOC) as $dr) {
                $raw = trim((string) ($dr['proposed_start_at'] ?? $dr['target_time_slot'] ?? ''));
                $os = $raw !== '' ? strtotime($raw) : false;
                if ($os === false) {
                    continue;
                }
                $oe = $os + max(60, (int) ($dr['duration_minutes'] ?? 210)) * 60;
                if ($myS < ($oe + $bufSec) && $myE > ($os - $bufSec)) {
                    return true;
                }
            }

            return false;
        });
    }
}