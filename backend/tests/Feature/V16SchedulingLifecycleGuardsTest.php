<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Application;
use App\Core\Request;
use App\Infrastructure\Config\Config;
use App\Infrastructure\Database\DatabaseConnection;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Kiểm thử trọn bộ các quy tắc chống sai lịch, quá khứ, xung đột đồng thời,
 * vòng đời phòng/ca chơi, hoàn tiền no-show và quản trị nhân sự (25 điểm sửa).
 */
class V16SchedulingLifecycleGuardsTest extends TestCase
{
    protected Application $app;
    protected PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();
        $basePath = dirname(__DIR__, 2);
        Config::load($basePath);
        $this->app = new Application($basePath);
        $_SESSION = [];

        $routesFile = $basePath . '/routes/api.php';
        $router = $this->app->getRouter();
        require $routesFile;

        $this->pdo = DatabaseConnection::getInstance();
    }

    public function testPastTimeOperationsAreBlockedAcrossAdminDmAndPlayer(): void
    {
        $yesterdayStart = date('Y-m-d 14:00:00', strtotime('-1 day'));
        $yesterdayEnd = date('Y-m-d 18:00:00', strtotime('-1 day'));
        $pd = json_encode(['participant_seats' => ['7' => 4]]);

        // 1. Tạo phòng quá khứ kèm session SCHEDULED và phân công PENDING
        $st = $this->pdo->prepare("INSERT INTO `game_rooms` (`game_id`, `game_configuration_id`, `creator_id`, `title`, `min_players`, `max_players`, `total_players`, `status`, `target_time_slot`, `price_details`, `formation_deadline_at`, `created_at`, `updated_at`) VALUES (1, 1, 7, 'Phòng Quá Khứ Test', 4, 8, 4, 'SCHEDULED', :slot, :pd, DATE_ADD(NOW(), INTERVAL 1 DAY), NOW(), NOW())");
        $st->execute([':slot' => date('Y-m-d 14:00', strtotime('-1 day')), ':pd' => $pd]);
        $pastRoomId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO `room_participants` (`game_room_id`, `user_id`, `status`, `joined_at`, `created_at`, `updated_at`) VALUES ({$pastRoomId}, 7, 'DEPOSITED', NOW(), NOW(), NOW())");
        $this->pdo->exec("INSERT INTO `schedule_proposals` (`game_room_id`, `proposed_by`, `proposed_start_at`, `proposed_end_at`, `status`, `expires_at`, `created_at`) VALUES ({$pastRoomId}, 7, '{$yesterdayStart}', '{$yesterdayEnd}', 'CONFIRMED', DATE_ADD(NOW(), INTERVAL 1 DAY), NOW())");
        $propId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO `dm_assignments` (`game_room_id`, `dm_user_id`, `assigned_by`, `status`, `assigned_at`, `created_at`, `updated_at`) VALUES ({$pastRoomId}, 4, 1, 'PENDING', NOW(), NOW(), NOW())");
        $daId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO `sessions` (`game_room_id`, `schedule_proposal_id`, `dm_assignment_id`, `venue_id`, `physical_room_id`, `start_at`, `end_at`, `status`, `created_at`, `updated_at`) VALUES ({$pastRoomId}, {$propId}, {$daId}, 1, 2, '{$yesterdayStart}', '{$yesterdayEnd}', 'SCHEDULED', NOW(), NOW())");
        $sessId = (int) $this->pdo->lastInsertId();

        // Admin gán DM cho phòng quá khứ -> 422 ROOM_SLOT_EXPIRED
        $resAssignDm = $this->app->dispatch(new Request('POST', "/api/v1/admin/rooms/{$pastRoomId}/assign-dm", [], ['dm_user_id' => 5], ['Authorization' => 'Bearer 1']));
        $this->assertSame(422, $resAssignDm->getStatusCode());
        $this->assertSame('ROOM_SLOT_EXPIRED', json_decode($resAssignDm->getContent(), true)['error']['code']);

        // Admin gán phòng vật lý cho phòng quá khứ -> 422 ROOM_SLOT_EXPIRED
        $resAssignPr = $this->app->dispatch(new Request('POST', "/api/v1/admin/rooms/{$pastRoomId}/assign-venue", [], ['physical_room_id' => 3], ['Authorization' => 'Bearer 1']));
        $this->assertSame(422, $resAssignPr->getStatusCode());

        // DM nhận ca quá khứ -> 422 SHIFT_EXPIRED
        $resAccept = $this->app->dispatch(new Request('POST', "/api/v1/dm/assignments/{$daId}/accept", [], [], ['Authorization' => 'Bearer 4']));
        $this->assertSame(422, $resAccept->getStatusCode());
        $this->assertSame('SHIFT_EXPIRED', json_decode($resAccept->getContent(), true)['error']['code']);

        // Ép DM ACCEPTED rồi thử bấm Bắt đầu ca quá khứ -> 422 SHIFT_EXPIRED
        $this->pdo->exec("UPDATE `dm_assignments` SET `status` = 'ACCEPTED' WHERE `id` = {$daId}");
        $resStart = $this->app->dispatch(new Request('POST', "/api/v1/dm/sessions/{$sessId}/start", [], [], ['Authorization' => 'Bearer 4']));
        $this->assertSame(422, $resStart->getStatusCode());
        $this->assertSame('SHIFT_EXPIRED', json_decode($resStart->getContent(), true)['error']['code']);

        // Admin khóa phòng Hotline trong quá khứ -> 422 PAST_TIME_NOT_ALLOWED
        $resBlock = $this->app->dispatch(new Request('POST', '/api/v1/admin/rooms/offline-block', [], [
            'physical_room_id' => 2,
            'start_at' => $yesterdayStart,
            'end_at' => $yesterdayEnd,
            'reason' => 'Test quá khứ',
        ], ['Authorization' => 'Bearer 1']));
        $this->assertSame(422, $resBlock->getStatusCode());
        $this->assertSame('PAST_TIME_NOT_ALLOWED', json_decode($resBlock->getContent(), true)['error']['code']);
    }

    public function testPlayerCannotCreateOrJoinOverlappingFormingRoomsAndDeadlineClamps(): void
    {
        $slot = date('Y-m-d 15:00', strtotime('+40 days'));

        // 1. Player 15 tạo phòng ngày +40 lúc 15:00 -> 201 và formation_deadline_at <= target_time_slot
        $c1 = $this->app->dispatch(new Request('POST', '/api/v1/rooms', [], [
            'game_id' => 1,
            'title' => 'Phòng Overlap A',
            'target_time_slot' => $slot,
            'total_players' => 1,
            'is_18_plus_acknowledged' => true,
        ], ['Authorization' => 'Bearer 15']));
        $this->assertSame(201, $c1->getStatusCode());
        $r1 = json_decode($c1->getContent(), true)['data']['room'];
        $this->assertLessThanOrEqual(strtotime($slot), strtotime((string) $r1['formation_deadline_at']));

        // 2. Player 15 cố tạo phòng thứ 2 trùng giờ (16:00 cùng ngày) -> 409 PLAYER_SCHEDULE_CONFLICT
        $c2 = $this->app->dispatch(new Request('POST', '/api/v1/rooms', [], [
            'game_id' => 1,
            'title' => 'Phòng Overlap B',
            'target_time_slot' => date('Y-m-d 16:00', strtotime('+40 days')),
            'total_players' => 1,
            'is_18_plus_acknowledged' => true,
        ], ['Authorization' => 'Bearer 15']));
        $this->assertSame(409, $c2->getStatusCode());
        $this->assertSame('PLAYER_SCHEDULE_CONFLICT', json_decode($c2->getContent(), true)['error']['code']);

        // 3. Player 16 tạo phòng trùng giờ với Player 15, rồi Player 15 thử tham gia phòng đó -> 409 PLAYER_SCHEDULE_CONFLICT
        $c3 = $this->app->dispatch(new Request('POST', '/api/v1/rooms', [], [
            'game_id' => 1,
            'title' => 'Phòng Player 16',
            'target_time_slot' => $slot,
            'total_players' => 1,
            'is_18_plus_acknowledged' => true,
        ], ['Authorization' => 'Bearer 16']));
        $this->assertSame(201, $c3->getStatusCode());
        $r3Id = (int) json_decode($c3->getContent(), true)['data']['room']['id'];

        $joinConflict = $this->app->dispatch(new Request('POST', "/api/v1/rooms/{$r3Id}/join", [], ['seats' => 1], ['Authorization' => 'Bearer 15']));
        $this->assertSame(409, $joinConflict->getStatusCode());
        $this->assertSame('PLAYER_SCHEDULE_CONFLICT', json_decode($joinConflict->getContent(), true)['error']['code']);
    }

    public function testInProgressGuardsPhysicalRoomConcurrencyLeaveRevokeAndMaintenance(): void
    {
        // Dọn sạch các phiên IN_PROGRESS trên phòng vật lý #4 và DM #5/#6 để cô lập
        $this->pdo->exec("UPDATE `sessions` SET `status` = 'COMPLETED' WHERE `physical_room_id` = 4 AND `status` = 'IN_PROGRESS'");
        $this->pdo->exec("UPDATE `sessions` s INNER JOIN `dm_assignments` da ON da.`id` = s.`dm_assignment_id` SET s.`status` = 'COMPLETED' WHERE da.`dm_user_id` IN (5, 6) AND s.`status` = 'IN_PROGRESS'");

        $futureStart = date('Y-m-d 14:00:00', strtotime('+45 days'));
        $futureEnd = date('Y-m-d 18:00:00', strtotime('+45 days'));
        $pd = json_encode(['participant_seats' => ['17' => 4]]);

        $makeSession = function (int $dmId, int $prId, string $title) use ($futureStart, $futureEnd, $pd): array {
            $st = $this->pdo->prepare("INSERT INTO `game_rooms` (`game_id`, `game_configuration_id`, `creator_id`, `title`, `min_players`, `max_players`, `total_players`, `status`, `price_details`, `formation_deadline_at`, `created_at`, `updated_at`) VALUES (1, 1, 17, :t, 4, 8, 4, 'CONFIRMED', :pd, DATE_ADD(NOW(), INTERVAL 3 DAY), NOW(), NOW())");
            $st->execute([':t' => $title, ':pd' => $pd]);
            $rid = (int) $this->pdo->lastInsertId();
            $this->pdo->exec("INSERT INTO `room_participants` (`game_room_id`, `user_id`, `status`, `joined_at`, `created_at`, `updated_at`) VALUES ({$rid}, 17, 'DEPOSITED', NOW(), NOW(), NOW())");
            $this->pdo->exec("INSERT INTO `schedule_proposals` (`game_room_id`, `proposed_by`, `proposed_start_at`, `proposed_end_at`, `status`, `expires_at`, `created_at`) VALUES ({$rid}, 17, '{$futureStart}', '{$futureEnd}', 'CONFIRMED', DATE_ADD(NOW(), INTERVAL 1 DAY), NOW())");
            $pid = (int) $this->pdo->lastInsertId();
            $this->pdo->exec("INSERT INTO `dm_assignments` (`game_room_id`, `dm_user_id`, `assigned_by`, `status`, `assigned_at`, `created_at`, `updated_at`) VALUES ({$rid}, {$dmId}, 1, 'ACCEPTED', NOW(), NOW(), NOW())");
            $daid = (int) $this->pdo->lastInsertId();
            $this->pdo->exec("INSERT INTO `sessions` (`game_room_id`, `schedule_proposal_id`, `dm_assignment_id`, `venue_id`, `physical_room_id`, `start_at`, `end_at`, `status`, `created_at`, `updated_at`) VALUES ({$rid}, {$pid}, {$daid}, 1, {$prId}, '{$futureStart}', '{$futureEnd}', 'SCHEDULED', NOW(), NOW())");
            $sid = (int) $this->pdo->lastInsertId();
            return [$rid, $daid, $sid];
        };

        [$roomA, $daA, $sessA] = $makeSession(5, 4, 'Ca Phòng Vật Lý 4 - A');
        [$roomB, , $sessB] = $makeSession(6, 4, 'Ca Phòng Vật Lý 4 - B');

        // 1. DM 5 bắt đầu sớm ca A (Phương án A cho phép ca tương lai) -> 200 OK
        $stA = $this->app->dispatch(new Request('POST', "/api/v1/dm/sessions/{$sessA}/start", [], [], ['Authorization' => 'Bearer 5']));
        $this->assertSame(200, $stA->getStatusCode());

        // 2. DM 6 cố bắt đầu ca B trong CÙNG phòng vật lý #4 -> 409 PHYSICAL_ROOM_IN_USE
        $stB = $this->app->dispatch(new Request('POST', "/api/v1/dm/sessions/{$sessB}/start", [], [], ['Authorization' => 'Bearer 6']));
        $this->assertSame(409, $stB->getStatusCode());
        $this->assertSame('PHYSICAL_ROOM_IN_USE', json_decode($stB->getContent(), true)['error']['code']);

        // 3. Player 17 cố rời phòng A khi đang IN_PROGRESS -> 409 SESSION_IN_PROGRESS
        $leaveA = $this->app->dispatch(new Request('POST', "/api/v1/rooms/{$roomA}/leave", [], [], ['Authorization' => 'Bearer 17']));
        $this->assertSame(409, $leaveA->getStatusCode());
        $this->assertSame('SESSION_IN_PROGRESS', json_decode($leaveA->getContent(), true)['error']['code']);

        // 4. Admin cố thu hồi DM 5 khi phòng A đang IN_PROGRESS -> 409 SESSION_IN_PROGRESS
        $revA = $this->app->dispatch(new Request('POST', "/api/v1/dm/assignments/{$daA}/revoke", [], ['reason' => 'Test'], ['Authorization' => 'Bearer 1']));
        $this->assertSame(409, $revA->getStatusCode());
        $this->assertSame('SESSION_IN_PROGRESS', json_decode($revA->getContent(), true)['error']['code']);

        // 5. Admin cố bật bảo trì phòng vật lý #4 khi phòng A đang IN_PROGRESS -> 409 PHYSICAL_ROOM_IN_USE
        $maint4 = $this->app->dispatch(new Request('POST', '/api/v1/admin/physical-rooms/4/maintenance', [], ['is_maintenance' => true, 'reason' => 'Test'], ['Authorization' => 'Bearer 1']));
        $this->assertSame(409, $maint4->getStatusCode());
        $this->assertSame('PHYSICAL_ROOM_IN_USE', json_decode($maint4->getContent(), true)['error']['code']);

        // 6. Admin cố khóa tài khoản hoặc hạ vai trò DM 5 khi đang dẫn ca A -> 409 DM_HAS_ACTIVE_SESSION
        $suspDm = $this->app->dispatch(new Request('PATCH', '/api/v1/admin/users/5', [], ['status' => 'SUSPENDED'], ['Authorization' => 'Bearer 1']));
        $this->assertSame(409, $suspDm->getStatusCode());
        $this->assertSame('DM_HAS_ACTIVE_SESSION', json_decode($suspDm->getContent(), true)['error']['code']);

        $demoteDm = $this->app->dispatch(new Request('PUT', '/api/v1/admin/users/5/role', [], ['role_code' => 'PLAYER'], ['Authorization' => 'Bearer 1']));
        $this->assertSame(409, $demoteDm->getStatusCode());
        $this->assertSame('DM_HAS_ACTIVE_SESSION', json_decode($demoteDm->getContent(), true)['error']['code']);

        // 7. Dù ca A bắt đầu sớm, khung giờ gốc (+45 ngày 14:00) của DM 5 VẪN được giữ -> Admin gán DM 5 cho phòng khác cùng ngày +45 lúc 14:30 -> 409 DM_SCHEDULE_CONFLICT
        $stC = $this->pdo->prepare("INSERT INTO `game_rooms` (`game_id`, `game_configuration_id`, `creator_id`, `title`, `min_players`, `max_players`, `total_players`, `status`, `target_time_slot`, `price_details`, `formation_deadline_at`, `created_at`, `updated_at`) VALUES (1, 1, 18, 'Phòng Trùng Tương Lai', 4, 8, 4, 'FORMING', :slot, :pd, DATE_ADD(NOW(), INTERVAL 3 DAY), NOW(), NOW())");
        $stC->execute([':slot' => date('Y-m-d 14:30', strtotime('+45 days')), ':pd' => json_encode(['participant_seats' => ['18' => 4]])]);
        $roomC = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO `room_participants` (`game_room_id`, `user_id`, `status`, `joined_at`, `created_at`, `updated_at`) VALUES ({$roomC}, 18, 'DEPOSITED', NOW(), NOW(), NOW())");

        $doubleAssign = $this->app->dispatch(new Request('POST', "/api/v1/admin/rooms/{$roomC}/assign-dm", [], ['dm_user_id' => 5], ['Authorization' => 'Bearer 1']));
        $this->assertSame(409, $doubleAssign->getStatusCode());
        $this->assertSame('DM_SCHEDULE_CONFLICT', json_decode($doubleAssign->getContent(), true)['error']['code']);

        // Dọn trạng thái ca A xong xuôi cho các test sau
        $this->pdo->exec("UPDATE `sessions` SET `status` = 'COMPLETED' WHERE `id` = {$sessA}");
        $this->pdo->exec("UPDATE `game_rooms` SET `status` = 'COMPLETED' WHERE `id` = {$roomA}");
    }

    public function testNoShowForfeitedCannotRefundAndNonParticipantCannotReview(): void
    {
        $futureStart = date('Y-m-d 15:00:00', strtotime('+50 days'));
        $futureEnd = date('Y-m-d 19:00:00', strtotime('+50 days'));

        $this->pdo->exec("INSERT INTO `game_rooms` (`game_id`, `game_configuration_id`, `creator_id`, `title`, `min_players`, `max_players`, `total_players`, `status`, `formation_deadline_at`, `created_at`, `updated_at`) VALUES (1, 1, 19, 'Phòng Test NoShow & Review', 2, 6, 1, 'COMPLETED', DATE_ADD(NOW(), INTERVAL 3 DAY), NOW(), NOW())");
        $rid = (int) $this->pdo->lastInsertId();
        // Player 19 tham gia bình thường (DEPOSITED), Player 20 bị NO_SHOW_FORFEITED, Player 21 đã LEFT
        $this->pdo->exec("INSERT INTO `room_participants` (`game_room_id`, `user_id`, `status`, `joined_at`, `created_at`, `updated_at`) VALUES ({$rid}, 19, 'DEPOSITED', NOW(), NOW(), NOW())");
        $this->pdo->exec("INSERT INTO `room_participants` (`game_room_id`, `user_id`, `status`, `cancel_reason`, `joined_at`, `created_at`, `updated_at`) VALUES ({$rid}, 20, 'CANCELLED_BY_ADMIN', 'NO_SHOW_FORFEITED', NOW(), NOW(), NOW())");
        $part20 = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO `room_participants` (`game_room_id`, `user_id`, `status`, `left_at`, `joined_at`, `created_at`, `updated_at`) VALUES ({$rid}, 21, 'LEFT', NOW(), NOW(), NOW(), NOW())");
        $this->pdo->exec("INSERT INTO `player_payments` (`room_participant_id`, `payment_type`, `amount`, `paid_amount`, `status`, `paid_at`, `created_at`, `updated_at`) VALUES ({$part20}, 'DEPOSIT', 50000, 50000, 'PAID', NOW(), NOW(), NOW())");
        $pay20 = (int) $this->pdo->lastInsertId();

        $this->pdo->exec("INSERT INTO `schedule_proposals` (`game_room_id`, `proposed_by`, `proposed_start_at`, `proposed_end_at`, `status`, `expires_at`, `created_at`) VALUES ({$rid}, 19, '{$futureStart}', '{$futureEnd}', 'CONFIRMED', DATE_ADD(NOW(), INTERVAL 1 DAY), NOW())");
        $pid = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO `dm_assignments` (`game_room_id`, `dm_user_id`, `assigned_by`, `status`, `assigned_at`, `created_at`, `updated_at`) VALUES ({$rid}, 3, 1, 'ACCEPTED', NOW(), NOW(), NOW())");
        $daid = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO `sessions` (`game_room_id`, `schedule_proposal_id`, `dm_assignment_id`, `venue_id`, `physical_room_id`, `start_at`, `end_at`, `status`, `completed_at`, `created_at`, `updated_at`) VALUES ({$rid}, {$pid}, {$daid}, 1, 3, '{$futureStart}', '{$futureEnd}', 'COMPLETED', NOW(), NOW(), NOW())");
        $sid = (int) $this->pdo->lastInsertId();

        // 1. Player 20 (NO_SHOW_FORFEITED) cố xin hoàn cọc -> 422 DEPOSIT_FORFEITED_NO_SHOW
        $ref20 = $this->app->dispatch(new Request('POST', "/api/v1/payments/{$pay20}/refund-request", [], ['reason' => 'Xin lại tiền'], ['Authorization' => 'Bearer 20']));
        $this->assertSame(422, $ref20->getStatusCode());
        $this->assertSame('DEPOSIT_FORFEITED_NO_SHOW', json_decode($ref20->getContent(), true)['error']['code']);

        $ref20Room = $this->app->dispatch(new Request('POST', '/api/v1/payments/refund-request', [], ['room_id' => $rid, 'reason' => 'Xin lại tiền'], ['Authorization' => 'Bearer 20']));
        $this->assertSame(422, $ref20Room->getStatusCode());

        // 2. Player 20 (vắng mặt) & Player 21 (đã rời phòng) cố gửi đánh giá -> 403 FORBIDDEN
        $rev20 = $this->app->dispatch(new Request('POST', "/api/v1/sessions/{$sid}/reviews", [], ['dm_rating' => 1, 'scenario_rating' => 1, 'comment' => 'Spam 1 sao'], ['Authorization' => 'Bearer 20']));
        $this->assertSame(403, $rev20->getStatusCode());

        $rev21 = $this->app->dispatch(new Request('POST', "/api/v1/sessions/{$sid}/reviews", [], ['dm_rating' => 1, 'scenario_rating' => 1, 'comment' => 'Đã rời vẫn chấm'], ['Authorization' => 'Bearer 21']));
        $this->assertSame(403, $rev21->getStatusCode());

        // 3. Player 19 (tham gia thực tế) gửi đánh giá -> 200 OK
        $rev19 = $this->app->dispatch(new Request('POST', "/api/v1/sessions/{$sid}/reviews", [], ['dm_rating' => 5, 'scenario_rating' => 5, 'comment' => 'Rất hay!'], ['Authorization' => 'Bearer 19']));
        $this->assertSame(200, $rev19->getStatusCode());
    }

    public function testProposeRejectsOutsideOpeningHoursAndClosedRoom(): void
    {
        $this->pdo->exec("INSERT INTO `game_rooms` (`game_id`, `game_configuration_id`, `creator_id`, `title`, `min_players`, `max_players`, `total_players`, `status`, `formation_deadline_at`, `created_at`, `updated_at`) VALUES (1, 1, 22, 'Phòng Test Giờ Mở Cửa', 4, 8, 1, 'FORMING', DATE_ADD(NOW(), INTERVAL 3 DAY), NOW(), NOW())");
        $rid = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO `room_participants` (`game_room_id`, `user_id`, `status`, `joined_at`, `created_at`, `updated_at`) VALUES ({$rid}, 22, 'PENDING_DEPOSIT', NOW(), NOW(), NOW())");

        // Đề xuất lúc 03:00 sáng (ngoài 09:00-21:00) -> 422
        $resNight = $this->app->dispatch(new Request('POST', "/api/v1/rooms/{$rid}/proposals", [], [
            'proposed_start_at' => date('Y-m-d 03:00:00', strtotime('+10 days')),
        ], ['Authorization' => 'Bearer 22']));
        $this->assertSame(422, $resNight->getStatusCode());

        // Đóng phòng sang CANCELLED rồi thử đề xuất lịch hợp lệ -> 409 INVALID_ROOM_STATUS
        $this->pdo->exec("UPDATE `game_rooms` SET `status` = 'CANCELLED' WHERE `id` = {$rid}");
        $resClosed = $this->app->dispatch(new Request('POST', "/api/v1/rooms/{$rid}/proposals", [], [
            'proposed_start_at' => date('Y-m-d 14:00:00', strtotime('+10 days')),
        ], ['Authorization' => 'Bearer 22']));
        $this->assertSame(409, $resClosed->getStatusCode());
    }
}
