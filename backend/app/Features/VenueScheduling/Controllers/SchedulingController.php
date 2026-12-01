<?php

declare(strict_types=1);

namespace App\Features\VenueScheduling\Controllers;

use App\Core\Middleware\AuthMiddleware;
use App\Core\Request;
use App\Core\Response;
use App\Features\PaymentRefund\Repositories\PaymentRepository;
use App\Features\Pricing\Services\PricingService;
use App\Features\VenueScheduling\Repositories\SchedulingRepository;
use App\Infrastructure\Database\DatabaseConnection;
use App\Shared\Services\RoomSeatHelper;
use PDO;

class SchedulingController
{
    protected PDO $pdo;
    protected SchedulingRepository $schedRepo;
    protected PaymentRepository $paymentRepo;

    public function __construct(
        ?PDO $pdo = null,
        ?SchedulingRepository $schedRepo = null,
        ?PaymentRepository $paymentRepo = null
    ) {
        $this->pdo = $pdo ?? DatabaseConnection::getInstance();
        $this->schedRepo = $schedRepo ?? new SchedulingRepository($this->pdo);
        $this->paymentRepo = $paymentRepo ?? new PaymentRepository($this->pdo);

        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            @session_start();
        }
    }

    /**
     * GET /api/v1/venues
     * Lấy danh sách chi nhánh và phòng chơi vật lý
     */
    public function venues(Request $request): Response
    {
        $stmt = $this->pdo->query('SELECT `id`, `name`, `address`, `phone`, `description`, `status` FROM `venues` WHERE `status` = \'ACTIVE\'');
        $venues = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($venues as &$v) {
            $rStmt = $this->pdo->prepare('SELECT `id`, `venue_id`, `name`, `capacity`, `description`, `status` FROM `physical_rooms` WHERE `venue_id` = :vid AND `status` = \'ACTIVE\'');
            $rStmt->bindValue(':vid', (int) $v['id'], PDO::PARAM_INT);
            $rStmt->execute();
            $v['rooms'] = $rStmt->fetchAll(PDO::FETCH_ASSOC);
        }

        return Response::success([
            'venues' => $venues,
        ], 'Danh sách chi nhánh và phòng chơi vật lý');
    }

    /**
     * POST /api/v1/rooms/{id}/proposals
     * Tạo đề xuất mốc thời gian chơi
     */
    public function propose(Request $request, string $id): Response
    {
        $userId = $this->resolveCurrentUserId($request);
        if ($userId === null) {
            return Response::fail('Bạn cần đăng nhập để đề xuất lịch chơi', 'UNAUTHORIZED', 401);
        }

        $roomId = (int) $id;
        $body = $request->getBodyParams();

        $startAt = trim((string) ($body['proposed_start_at'] ?? ''));
        $endAt = trim((string) ($body['proposed_end_at'] ?? ''));

        if ($startAt === '') {
            return Response::fail('Vui lòng chọn thời gian bắt đầu', 'VALIDATION_ERROR', 422);
        }

        // Lấy thông tin phòng và thời lượng chuẩn của kịch bản
        $gameStmt = $this->pdo->prepare(
            'SELECT gr.`status` AS `room_status`, g.`name`, g.`duration_minutes` FROM `game_rooms` gr 
             INNER JOIN `games` g ON g.`id` = gr.`game_id` 
             WHERE gr.`id` = :room_id LIMIT 1'
        );
        $gameStmt->bindValue(':room_id', $roomId, PDO::PARAM_INT);
        $gameStmt->execute();
        $gameInfo = $gameStmt->fetch(PDO::FETCH_ASSOC);

        if ($gameInfo === false) {
            return Response::fail('Không tìm thấy phòng chơi yêu cầu', 'ROOM_NOT_FOUND', 404);
        }
        $propRoomStatus = strtoupper((string) ($gameInfo['room_status'] ?? ''));
        if (in_array($propRoomStatus, ['CANCELLED', 'COMPLETED', 'EXPIRED', 'IN_PROGRESS'], true)) {
            return Response::fail(
                'Phòng chơi hiện đang diễn ra hoặc đã đóng (Trạng thái: ' . $propRoomStatus . '), không thể tạo đề xuất lịch mới',
                'INVALID_ROOM_STATUS',
                409
            );
        }

        $gameDuration = (int) ($gameInfo['duration_minutes'] ?? 240);
        if ($gameDuration <= 0) {
            $gameDuration = 240;
        }

        // Tự động tính thời gian kết thúc dựa trên thời lượng chuẩn của kịch bản nếu không truyền hoặc để trống
        $startTs = strtotime($startAt);
        if ($startTs === false) {
            return Response::fail('Định dạng thời gian bắt đầu không hợp lệ', 'VALIDATION_ERROR', 422);
        }
        if ($endAt === '') {
            $endAt = date('Y-m-d H:i:s', $startTs + $gameDuration * 60);
        }
        $endTs = strtotime($endAt);
        if ($endTs === false || $startTs >= $endTs) {
            return Response::fail('Thời gian bắt đầu phải trước thời gian kết thúc', 'VALIDATION_ERROR', 422);
        }

        if ($startTs <= time()) {
            return Response::fail('Thời gian đề xuất chơi phải ở trong tương lai', 'VALIDATION_ERROR', 422);
        }

        $slotMinutesOfDay = ((int) date('H', $startTs)) * 60 + ((int) date('i', $startTs));
        if ($slotMinutesOfDay < (9 * 60) || $slotMinutesOfDay > (21 * 60)) {
            return Response::fail('Giờ bắt đầu đề xuất phải nằm trong khung giờ mở cửa từ 09:00 đến 21:00', 'VALIDATION_ERROR', 422);
        }

        // Kiểm tra thời lượng chơi tối thiểu (ít nhất 60 phút để đảm bảo tiến trình kịch bản)
        $actualDurationMinutes = (strtotime($endAt) - strtotime($startAt)) / 60;
        if ($actualDurationMinutes < 60) {
            return Response::fail(
                "Khung giờ chơi quá ngắn (yêu cầu tối thiểu 60 phút, hiện tại: {$actualDurationMinutes} phút)",
                'DURATION_TOO_SHORT',
                422
            );
        }

        // Kiểm tra xem user có phải là thành viên active trong phòng không
        $partStmt = $this->pdo->prepare(
            'SELECT `id` FROM `room_participants`
             WHERE `game_room_id` = :room_id AND `user_id` = :user_id
               AND `status` IN (\'PENDING_DEPOSIT\', \'DEPOSITED\', \'LEAVE_REQUESTED\')
             LIMIT 1'
        );
        $partStmt->bindValue(':room_id', $roomId, PDO::PARAM_INT);
        $partStmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $partStmt->execute();
        $participantId = $partStmt->fetchColumn();

        if ($participantId === false) {
            return Response::fail('Chỉ thành viên trong phòng mới có thể đề xuất lịch', 'FORBIDDEN', 403);
        }

        $this->pdo->beginTransaction();
        try {
            // Bảo vệ đề xuất đang mở của Chủ phòng: thành viên khác không được ghi đè đề xuất của Chủ phòng
            $hostCheck = $this->pdo->prepare('SELECT `creator_id` FROM `game_rooms` WHERE `id` = :rid LIMIT 1');
            $hostCheck->bindValue(':rid', $roomId, PDO::PARAM_INT);
            $hostCheck->execute();
            $hostUserId = (int) $hostCheck->fetchColumn();

            $activePropStmt = $this->pdo->prepare(
                'SELECT `id`, `proposed_by` FROM `schedule_proposals` WHERE `game_room_id` = :room_id AND `status` = \'PROPOSED\' ORDER BY `id` DESC LIMIT 1'
            );
            $activePropStmt->bindValue(':room_id', $roomId, PDO::PARAM_INT);
            $activePropStmt->execute();
            $activeProp = $activePropStmt->fetch(PDO::FETCH_ASSOC);

            if ($activeProp !== false && (int) $activeProp['proposed_by'] === $hostUserId && $userId !== $hostUserId) {
                $this->pdo->rollBack();
                return Response::fail(
                    'Đang có đề xuất lịch của Chủ phòng. Chỉ Chủ phòng mới có quyền thay thế đề xuất này.',
                    'HOST_PROPOSAL_PROTECTED',
                    403
                );
            }

            // Hủy đề xuất cũ đang mở (nếu có)
            $cancelStmt = $this->pdo->prepare('UPDATE `schedule_proposals` SET `status` = \'CANCELLED\' WHERE `game_room_id` = :room_id AND `status` = \'PROPOSED\'');
            $cancelStmt->bindValue(':room_id', $roomId, PDO::PARAM_INT);
            $cancelStmt->execute();

            // Thời hạn tối đa cho một đợt biểu quyết là 12 giờ (Điểm 4 & Điểm 9)
            $expiresAt = date('Y-m-d H:i:s', strtotime('+12 hours'));

            $insProp = $this->pdo->prepare(
                'INSERT INTO `schedule_proposals` (`game_room_id`, `proposed_by`, `proposed_start_at`, `proposed_end_at`, `status`, `expires_at`, `created_at`)
                 VALUES (:room_id, :user_id, :start_at, :end_at, \'PROPOSED\', :expires_at, NOW())'
            );
            $insProp->bindValue(':room_id', $roomId, PDO::PARAM_INT);
            $insProp->bindValue(':user_id', $userId, PDO::PARAM_INT);
            $insProp->bindValue(':start_at', $startAt, PDO::PARAM_STR);
            $insProp->bindValue(':end_at', $endAt, PDO::PARAM_STR);
            $insProp->bindValue(':expires_at', $expiresAt, PDO::PARAM_STR);
            $insProp->execute();

            $proposalId = (int) $this->pdo->lastInsertId();

            // Tự động ghi nhận vote ACCEPTED của người đề xuất
            $insVote = $this->pdo->prepare(
                'INSERT INTO `schedule_responses` (`game_room_id`, `schedule_proposal_id`, `room_participant_id`, `response`, `responded_at`, `created_at`)
                 VALUES (:room_id, :proposal_id, :part_id, \'ACCEPTED\', NOW(), NOW())'
            );
            $insVote->bindValue(':room_id', $roomId, PDO::PARAM_INT);
            $insVote->bindValue(':proposal_id', $proposalId, PDO::PARAM_INT);
            $insVote->bindValue(':part_id', (int) $participantId, PDO::PARAM_INT);
            $insVote->execute();

            $this->pdo->commit();

            return Response::success([
                'proposal_id' => $proposalId,
                'proposal' => [
                    'id' => $proposalId,
                    'game_room_id' => $roomId,
                    'proposed_start_at' => $startAt,
                    'proposed_end_at' => $endAt,
                    'status' => 'PROPOSED',
                    'expires_at' => $expiresAt,
                ],
                'game_room_id' => $roomId,
                'proposed_start_at' => $startAt,
                'proposed_end_at' => $endAt,
                'status' => 'PROPOSED',
                'expires_at' => $expiresAt,
            ], 'Đã tạo đề xuất lịch chơi và mở biểu quyết cho thành viên phòng', null, 201);
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * GET /api/v1/proposals/{id}
     * Xem chi tiết đề xuất lịch và các phiếu bầu
     */
    public function showProposal(Request $request, string $id): Response
    {
        $auth = AuthMiddleware::authenticate($request);
        if ($auth instanceof Response) {
            return $auth;
        }

        $proposalId = (int) $id;
        $stmt = $this->pdo->prepare(
            'SELECT sp.`id`, sp.`game_room_id`, sp.`proposed_by`, sp.`proposed_start_at`, sp.`proposed_end_at`,
                    sp.`status`, sp.`expires_at`, sp.`confirmed_at`, sp.`rejected_at`, sp.`created_at`,
                    u.`full_name` AS `proposer_name`
             FROM `schedule_proposals` sp
             INNER JOIN `users` u ON u.`id` = sp.`proposed_by`
             WHERE sp.`id` = :id
             LIMIT 1'
        );
        $stmt->bindValue(':id', $proposalId, PDO::PARAM_INT);
        $stmt->execute();
        $proposal = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($proposal === false) {
            return Response::fail('Không tìm thấy đề xuất lịch chơi', 'PROPOSAL_NOT_FOUND', 404);
        }

        // Chống IDOR: Player chỉ được xem đề xuất lịch của phòng mình tham gia hoặc làm chủ phòng
        $callerRole = strtoupper((string) ($auth['role_code'] ?? $auth['role'] ?? 'PLAYER'));
        $callerId = (int) ($auth['id'] ?? 0);
        if (!in_array($callerRole, ['ADMIN', 'DM'], true)) {
            $ownStmt = $this->pdo->prepare(
                'SELECT 1 FROM `game_rooms` gr
                 LEFT JOIN `room_participants` rp ON rp.`game_room_id` = gr.`id` AND rp.`user_id` = :uid1
                 WHERE gr.`id` = :rid AND (gr.`creator_id` = :uid2 OR rp.`id` IS NOT NULL)
                 LIMIT 1'
            );
            $ownStmt->execute([
                ':rid' => (int) $proposal['game_room_id'],
                ':uid1' => $callerId,
                ':uid2' => $callerId,
            ]);
            if ($ownStmt->fetchColumn() === false) {
                return Response::fail('Bạn không có quyền xem đề xuất lịch của phòng chơi này', 'FORBIDDEN', 403);
            }
        }

        $vStmt = $this->pdo->prepare(
            'SELECT sr.`id`, sr.`room_participant_id`, sr.`response`, sr.`responded_at`,
                    u.`full_name` AS `participant_name`
             FROM `schedule_responses` sr
             INNER JOIN `room_participants` rp ON rp.`id` = sr.`room_participant_id`
             INNER JOIN `users` u ON u.`id` = rp.`user_id`
             WHERE sr.`schedule_proposal_id` = :pid'
        );
        $vStmt->bindValue(':pid', $proposalId, PDO::PARAM_INT);
        $vStmt->execute();
        $proposal['votes'] = $vStmt->fetchAll(PDO::FETCH_ASSOC);

        return Response::success([
            'proposal' => $proposal,
        ], 'Chi tiết đề xuất lịch chơi');
    }

    /**
     * POST /api/v1/proposals/{id}/vote
     * Thành viên biểu quyết đề xuất lịch (bọc transaction, tìm phòng vật lý & DM động, sinh hóa đơn cọc 50k)
     */
    public function vote(Request $request, string $id): Response
    {
        $userId = $this->resolveCurrentUserId($request);
        if ($userId === null) {
            return Response::fail('Bạn cần đăng nhập để biểu quyết', 'UNAUTHORIZED', 401);
        }

        $proposalId = (int) $id;
        $body = $request->getBodyParams();
        $rawVote = $body['response'] ?? $body['decision'] ?? $body['vote'] ?? 'ACCEPTED';
        $responseVote = strtoupper(trim((string) $rawVote));
        if ($responseVote === 'YES' || $responseVote === 'ACCEPT') {
            $responseVote = 'ACCEPTED';
        }
        if ($responseVote === 'NO' || $responseVote === 'REJECT') {
            $responseVote = 'REJECTED';
        }

        if (!in_array($responseVote, ['ACCEPTED', 'REJECTED'], true)) {
            return Response::fail('Lựa chọn biểu quyết không hợp lệ (phải là ACCEPTED hoặc REJECTED)', 'VALIDATION_ERROR', 422);
        }

        $this->pdo->beginTransaction();
        try {
            // Khóa proposal FOR UPDATE
            $pStmt = $this->pdo->prepare(
                'SELECT `id`, `game_room_id`, `status`, `proposed_start_at`, `proposed_end_at`, `expires_at`
                 FROM `schedule_proposals`
                 WHERE `id` = :id
                 LIMIT 1 FOR UPDATE'
            );
            $pStmt->bindValue(':id', $proposalId, PDO::PARAM_INT);
            $pStmt->execute();
            $proposal = $pStmt->fetch(PDO::FETCH_ASSOC);

            if ($proposal === false) {
                $this->pdo->rollBack();
                return Response::fail('Đề xuất lịch chơi không tồn tại', 'PROPOSAL_NOT_FOUND', 404);
            }

            if ($proposal['status'] !== 'PROPOSED') {
                $this->pdo->rollBack();
                return Response::fail('Đề xuất lịch này đã kết thúc hoặc bị hủy (Trạng thái: ' . $proposal['status'] . ')', 'PROPOSAL_CLOSED', 400);
            }

            // Kiểm tra hạn biểu quyết
            if (!empty($proposal['expires_at']) && strtotime((string) $proposal['expires_at']) < time()) {
                $expStmt = $this->pdo->prepare('UPDATE `schedule_proposals` SET `status` = \'EXPIRED\' WHERE `id` = :id');
                $expStmt->bindValue(':id', $proposalId, PDO::PARAM_INT);
                $expStmt->execute();
                $this->pdo->commit();
                return Response::fail('Đề xuất lịch chơi này đã hết hạn biểu quyết', 'PROPOSAL_EXPIRED', 400);
            }

            $roomId = (int) $proposal['game_room_id'];

            // Khóa game_room FOR UPDATE & kiểm tra trạng thái phòng
            $roomLock = $this->pdo->prepare('SELECT `id`, `status` FROM `game_rooms` WHERE `id` = :room_id FOR UPDATE');
            $roomLock->bindValue(':room_id', $roomId, PDO::PARAM_INT);
            $roomLock->execute();
            $lockedRoom = $roomLock->fetch(PDO::FETCH_ASSOC);
            if ($lockedRoom === false || in_array(strtoupper((string) ($lockedRoom['status'] ?? '')), ['CANCELLED', 'COMPLETED', 'EXPIRED', 'IN_PROGRESS'], true)) {
                $this->pdo->rollBack();
                return Response::fail('Phòng chơi đã đóng hoặc đang diễn ra, không thể biểu quyết lịch', 'INVALID_ROOM_STATUS', 409);
            }

            // Lấy participant của user trong phòng
            $partStmt = $this->pdo->prepare(
                'SELECT `id` FROM `room_participants`
                 WHERE `game_room_id` = :room_id AND `user_id` = :user_id
                   AND `status` IN (\'PENDING_DEPOSIT\', \'DEPOSITED\', \'LEAVE_REQUESTED\')
                 LIMIT 1'
            );
            $partStmt->bindValue(':room_id', $roomId, PDO::PARAM_INT);
            $partStmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
            $partStmt->execute();
            $participantId = $partStmt->fetchColumn();

            if ($participantId === false) {
                $this->pdo->rollBack();
                return Response::fail('Bạn không phải là thành viên hợp lệ trong phòng để biểu quyết', 'FORBIDDEN', 403);
            }

            $participantId = (int) $participantId;

            // Ghi nhận hoặc cập nhật vote
            $voteStmt = $this->pdo->prepare(
                'INSERT INTO `schedule_responses` (`game_room_id`, `schedule_proposal_id`, `room_participant_id`, `response`, `responded_at`, `created_at`)
                 VALUES (:room_id, :proposal_id, :part_id, :response, NOW(), NOW())
                 ON DUPLICATE KEY UPDATE `response` = VALUES(`response`), `responded_at` = NOW()'
            );
            $voteStmt->bindValue(':room_id', $roomId, PDO::PARAM_INT);
            $voteStmt->bindValue(':proposal_id', $proposalId, PDO::PARAM_INT);
            $voteStmt->bindValue(':part_id', $participantId, PDO::PARAM_INT);
            $voteStmt->bindValue(':response', $responseVote, PDO::PARAM_STR);
            $voteStmt->execute();

            // Đếm số active participants và số phiếu ACCEPTED / REJECTED
            $allPartsStmt = $this->pdo->prepare(
                'SELECT `id`, `user_id` FROM `room_participants`
                 WHERE `game_room_id` = :room_id
                   AND `status` IN (\'PENDING_DEPOSIT\', \'DEPOSITED\', \'LEAVE_REQUESTED\')'
            );
            $allPartsStmt->bindValue(':room_id', $roomId, PDO::PARAM_INT);
            $allPartsStmt->execute();
            $activePartRows = $allPartsStmt->fetchAll(PDO::FETCH_ASSOC);
            $activeParticipantIds = array_map(static fn (array $row): int => (int) $row['id'], $activePartRows);
            $activeUserIds = array_map(static fn (array $row): int => (int) $row['user_id'], $activePartRows);

            $acceptStmt = $this->pdo->prepare(
                'SELECT COUNT(*) FROM `schedule_responses`
                 WHERE `schedule_proposal_id` = :pid AND `response` = \'ACCEPTED\''
            );
            $acceptStmt->bindValue(':pid', $proposalId, PDO::PARAM_INT);
            $acceptStmt->execute();
            $acceptedCount = (int) $acceptStmt->fetchColumn();

            $rejectStmt = $this->pdo->prepare(
                'SELECT COUNT(*) FROM `schedule_responses`
                 WHERE `schedule_proposal_id` = :pid AND `response` = \'REJECTED\''
            );
            $rejectStmt->bindValue(':pid', $proposalId, PDO::PARAM_INT);
            $rejectStmt->execute();
            $rejectedCount = (int) $rejectStmt->fetchColumn();

            $totalActive = count($activeParticipantIds);
            $quorumThreshold = max(1, (int) ceil($totalActive * 0.8));

            // Chỉ bác bỏ proposal khi số phiếu REJECTED làm mất khả năng đạt Quorum 80%
            if ($responseVote === 'REJECTED') {
                $maxAllowedRejects = max(0, $totalActive - $quorumThreshold);
                if ($rejectedCount > $maxAllowedRejects) {
                    $rejStmt = $this->pdo->prepare('UPDATE `schedule_proposals` SET `status` = \'REJECTED\', `rejected_at` = NOW() WHERE `id` = :id');
                    $rejStmt->bindValue(':id', $proposalId, PDO::PARAM_INT);
                    $rejStmt->execute();
                    $this->pdo->commit();

                    return Response::success([
                        'proposal_status' => 'REJECTED',
                        'accepted_votes' => $acceptedCount,
                        'rejected_votes' => $rejectedCount,
                    ], 'Số phiếu từ chối vượt ngưỡng cho phép. Đề xuất lịch đã bị bác bỏ để phòng đề xuất mốc khác.');
                }

                $this->pdo->commit();
                return Response::success([
                    'proposal_status' => 'PROPOSED',
                    'accepted_votes' => $acceptedCount,
                    'rejected_votes' => $rejectedCount,
                ], 'Đã ghi nhận phiếu từ chối. Đề xuất vẫn tiếp tục chờ các thành viên còn lại biểu quyết.');
            }

            $sessionCreated = false;
            $sessionId = null;
            $assignedPhysicalRoomId = null;
            $assignedVenueId = null;
            $proposalConfirmed = false;

            // Kiểm tra số người tối thiểu cho phòng PUBLIC (đồng bộ RoomSeatHelper để tính chính xác nhóm đặt nhiều ghế)
            $roomMetaStmt = $this->pdo->prepare(
                'SELECT `booking_type`, `min_players`, `max_players`, `total_players`, `creator_id`, `price_details`
                 FROM `game_rooms` WHERE `id` = :rid LIMIT 1'
            );
            $roomMetaStmt->bindValue(':rid', $roomId, PDO::PARAM_INT);
            $roomMetaStmt->execute();
            $roomMeta = $roomMetaStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $minPlayers = (int) ($roomMeta['min_players'] ?? 1);
            $roomType = strtoupper((string) ($roomMeta['booking_type'] ?? 'PUBLIC'));
            $seatSummary = RoomSeatHelper::computeSeats($roomMeta, $activeUserIds);
            $occupiedSeats = (int) $seatSummary['occupied_seats'];
            $hasEnoughPlayers = ($roomType === 'PRIVATE') || ($occupiedSeats >= $minPlayers);

            // Nếu đạt Quorum >= 80% thành viên ACCEPTED và đủ số người tối thiểu -> Chốt session
            if ($acceptedCount >= $quorumThreshold && $totalActive > 0 && $hasEnoughPlayers) {
                $startAt = (string) $proposal['proposed_start_at'];
                $endAt = (string) $proposal['proposed_end_at'];
                if (strtotime($startAt) !== false && strtotime($startAt) <= time()) {
                    $this->pdo->prepare('UPDATE `schedule_proposals` SET `status` = \'EXPIRED\' WHERE `id` = :id')
                        ->execute([':id' => $proposalId]);
                    $this->pdo->commit();
                    return Response::fail('Khung giờ đề xuất này đã trôi qua, không thể chốt lịch. Vui lòng tạo đề xuất khung giờ mới.', 'PROPOSAL_TIME_EXPIRED', 422);
                }
                $proposalConfirmed = true;

                // Kiểm tra đã có session cho phòng này chưa
                $sessCheck = $this->pdo->prepare('SELECT `id`, `venue_id`, `physical_room_id` FROM `sessions` WHERE `game_room_id` = :room_id LIMIT 1');
                $sessCheck->bindValue(':room_id', $roomId, PDO::PARAM_INT);
                $sessCheck->execute();
                $existingSess = $sessCheck->fetch(PDO::FETCH_ASSOC);

                if ($existingSess === false) {
                    // Tìm phòng vật lý trống đủ sức chứa thực tế theo tổng số ghế (ưu tiên target_venue_id nếu có)
                    $targetVenueId = null;
                    $rVenueStmt = $this->pdo->prepare('SELECT `target_venue_id` FROM `game_rooms` WHERE `id` = :room_id LIMIT 1');
                    $rVenueStmt->bindValue(':room_id', $roomId, PDO::PARAM_INT);
                    $rVenueStmt->execute();
                    $tVid = (int) $rVenueStmt->fetchColumn();
                    $targetVenueId = $tVid > 0 ? $tVid : null;

                    $requiredCapacity = max(1, $occupiedSeats);
                    $availableRoom = $targetVenueId !== null
                        ? $this->schedRepo->findAvailablePhysicalRoom($requiredCapacity, $startAt, $endAt, 30, $targetVenueId)
                        : null;
                    if ($availableRoom === null) {
                        $availableRoom = $this->schedRepo->findAvailablePhysicalRoom($requiredCapacity, $startAt, $endAt, 30);
                    }

                    if ($availableRoom === null) {
                        $this->pdo->rollBack();
                        return Response::fail(
                            'Không còn phòng vật lý trống đủ sức chứa trong khung giờ này. Vui lòng đề xuất khung giờ khác.',
                            'PHYSICAL_ROOM_CONFLICT',
                            409
                        );
                    }

                    $assignedVenueId = (int) $availableRoom['venue_id'];
                    $assignedPhysicalRoomId = (int) $availableRoom['id'];

                    // Lấy hoặc phân công DM rảnh động
                    $dmStmt = $this->pdo->prepare(
                        'SELECT `id` FROM `dm_assignments`
                         WHERE `game_room_id` = :room_id AND `status` IN (\'PENDING\', \'ACCEPTED\')
                         ORDER BY `id` DESC LIMIT 1'
                    );
                    $dmStmt->bindValue(':room_id', $roomId, PDO::PARAM_INT);
                    $dmStmt->execute();
                    $dmAssignId = $dmStmt->fetchColumn();

                    if ($dmAssignId === false) {
                        $dmUserId = $this->schedRepo->findAvailableDmUserId($startAt, $endAt, 30);
                        if ($dmUserId === null) {
                            $this->pdo->rollBack();
                            return Response::fail('Hiện chưa có Quản trò (DM) khả dụng trong hệ thống', 'DM_UNAVAILABLE', 409);
                        }

                        $insDm = $this->pdo->prepare(
                            'INSERT INTO `dm_assignments` (`game_room_id`, `dm_user_id`, `assigned_by`, `status`, `assigned_at`, `created_at`, `updated_at`)
                             VALUES (:room_id, :dm_user_id, :assigned_by, \'PENDING\', NOW(), NOW(), NOW())'
                        );
                        $insDm->bindValue(':room_id', $roomId, PDO::PARAM_INT);
                        $insDm->bindValue(':dm_user_id', $dmUserId, PDO::PARAM_INT);
                        $insDm->bindValue(':assigned_by', $userId, PDO::PARAM_INT);
                        $insDm->execute();
                        $dmAssignId = (int) $this->pdo->lastInsertId();
                    } else {
                        $dmAssignId = (int) $dmAssignId;
                    }

                    // Đánh dấu proposal CONFIRMED
                    $confStmt = $this->pdo->prepare('UPDATE `schedule_proposals` SET `status` = \'CONFIRMED\', `confirmed_at` = NOW() WHERE `id` = :id');
                    $confStmt->bindValue(':id', $proposalId, PDO::PARAM_INT);
                    $confStmt->execute();

                    // Tạo Session chính thức
                    $insSess = $this->pdo->prepare(
                        'INSERT INTO `sessions` (`game_room_id`, `schedule_proposal_id`, `dm_assignment_id`, `venue_id`, `physical_room_id`, `start_at`, `end_at`, `status`, `created_at`, `updated_at`)
                         VALUES (:room_id, :proposal_id, :dm_id, :venue_id, :physical_room_id, :start_at, :end_at, \'SCHEDULED\', NOW(), NOW())'
                    );
                    $insSess->bindValue(':room_id', $roomId, PDO::PARAM_INT);
                    $insSess->bindValue(':proposal_id', $proposalId, PDO::PARAM_INT);
                    $insSess->bindValue(':dm_id', $dmAssignId, PDO::PARAM_INT);
                    $insSess->bindValue(':venue_id', $assignedVenueId, PDO::PARAM_INT);
                    $insSess->bindValue(':physical_room_id', $assignedPhysicalRoomId, PDO::PARAM_INT);
                    $insSess->bindValue(':start_at', $startAt, PDO::PARAM_STR);
                    $insSess->bindValue(':end_at', $endAt, PDO::PARAM_STR);
                    $insSess->execute();
                    $sessionId = (int) $this->pdo->lastInsertId();
                    $sessionCreated = true;

                    // Cập nhật trạng thái phòng -> SCHEDULED
                    $upRoom = $this->pdo->prepare('UPDATE `game_rooms` SET `status` = \'SCHEDULED\', `updated_at` = NOW() WHERE `id` = :room_id AND `status` = \'FORMING\'');
                    $upRoom->bindValue(':room_id', $roomId, PDO::PARAM_INT);
                    $upRoom->execute();

                    // Tự động tạo hóa đơn cọc 50.000đ cho toàn bộ thành viên active
                    $this->paymentRepo->ensureDepositPaymentsForRoom($roomId, PricingService::DEPOSIT_PER_PERSON, 2);
                } else {
                    $confStmt = $this->pdo->prepare('UPDATE `schedule_proposals` SET `status` = \'CONFIRMED\', `confirmed_at` = NOW() WHERE `id` = :id');
                    $confStmt->bindValue(':id', $proposalId, PDO::PARAM_INT);
                    $confStmt->execute();
                    $sessionId = (int) $existingSess['id'];
                    $assignedVenueId = (int) $existingSess['venue_id'];
                    $assignedPhysicalRoomId = (int) $existingSess['physical_room_id'];
                }
            }

            $this->pdo->commit();

            return Response::success([
                'proposal_id' => $proposalId,
                'accepted_votes' => $acceptedCount,
                'total_required' => $totalActive,
                'quorum_threshold' => $quorumThreshold,
                'proposal_confirmed' => $proposalConfirmed,
                'session_id' => $sessionId,
                'venue_id' => $assignedVenueId,
                'physical_room_id' => $assignedPhysicalRoomId,
            ], $sessionCreated ? 'Đề xuất đạt Quorum 80% biểu quyết đồng ý! Phòng vật lý và Quản trò đã được giữ tạm.' : 'Đã ghi nhận biểu quyết của bạn');
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * GET /api/v1/proposals hoặc GET /api/v1/admin/proposals
     * Lấy danh sách đề xuất lịch chơi (hỗ trợ lọc theo status, room_id)
     */
    public function listProposals(Request $request): Response
    {
        $isAdminRoute = str_contains($request->getPath(), '/admin/proposals');
        $auth = AuthMiddleware::authenticate($request, $isAdminRoute ? ['ADMIN', 'DM'] : []);
        if ($auth instanceof Response) {
            return $auth;
        }

        $queryParams = $request->getQueryParams();
        $status = trim((string) ($queryParams['status'] ?? ''));
        $roomId = (int) ($queryParams['room_id'] ?? 0);

        $sql = 'SELECT sp.`id`, sp.`game_room_id`, sp.`proposed_by`, sp.`proposed_start_at`, sp.`proposed_end_at`,
                       sp.`status`, sp.`expires_at`, sp.`confirmed_at`, sp.`rejected_at`, sp.`created_at`,
                       u.`full_name` AS `proposer_name`, u.`email` AS `proposer_email`,
                       gr.`title` AS `room_title`, gr.`status` AS `room_status`,
                       g.`name` AS `game_name`
                FROM `schedule_proposals` sp
                INNER JOIN `users` u ON u.`id` = sp.`proposed_by`
                INNER JOIN `game_rooms` gr ON gr.`id` = sp.`game_room_id`
                INNER JOIN `games` g ON g.`id` = gr.`game_id`
                WHERE 1=1';

        $params = [];
        $callerRole = strtoupper((string) ($auth['role_code'] ?? $auth['role'] ?? 'PLAYER'));
        $callerId = (int) ($auth['id'] ?? 0);
        // Chống IDOR: Player chỉ xem được đề xuất lịch của các phòng mình tham gia hoặc làm chủ phòng
        if (!in_array($callerRole, ['ADMIN', 'DM'], true)) {
            $sql .= ' AND (gr.`creator_id` = :caller_uid1 OR EXISTS (
                SELECT 1 FROM `room_participants` rp_own
                WHERE rp_own.`game_room_id` = gr.`id`
                  AND rp_own.`user_id` = :caller_uid2
            ))';
            $params[':caller_uid1'] = $callerId;
            $params[':caller_uid2'] = $callerId;
        }
        if ($status !== '') {
            $sql .= ' AND sp.`status` = :status';
            $params[':status'] = $status;
        }
        if ($roomId > 0) {
            $sql .= ' AND sp.`game_room_id` = :room_id';
            $params[':room_id'] = $roomId;
        }

        $sql .= ' ORDER BY sp.`id` DESC';

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->execute();
        $proposals = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return Response::success([
            'proposals' => $proposals,
            'total' => count($proposals),
        ], 'Danh sách đơn đề xuất lịch chơi');
    }

    /**
     * POST /api/v1/admin/proposals/{id}/approve hoặc POST /api/v1/proposals/{id}/approve
     * Quản trị viên (Admin) hoặc Quản trò (DM) phê duyệt đơn đề xuất lịch chơi,
     * tự động xếp phòng vật lý, phân công DM, chốt Session và kích hoạt thu cọc.
     */
    public function approveProposal(Request $request, string $id): Response
    {
        $auth = AuthMiddleware::authenticate($request, ['ADMIN', 'DM']);
        if ($auth instanceof Response) {
            return $auth;
        }

        $proposalId = (int) $id;
        $body = $request->getBodyParams();

        $this->pdo->beginTransaction();
        try {
            // Khóa proposal FOR UPDATE
            $pStmt = $this->pdo->prepare(
                'SELECT `id`, `game_room_id`, `status`, `proposed_start_at`, `proposed_end_at`, `expires_at`
                 FROM `schedule_proposals`
                 WHERE `id` = :id
                 LIMIT 1 FOR UPDATE'
            );
            $pStmt->bindValue(':id', $proposalId, PDO::PARAM_INT);
            $pStmt->execute();
            $proposal = $pStmt->fetch(PDO::FETCH_ASSOC);

            if ($proposal === false) {
                $this->pdo->rollBack();
                return Response::fail('Đề xuất lịch chơi không tồn tại', 'PROPOSAL_NOT_FOUND', 404);
            }

            if ($proposal['status'] !== 'PROPOSED') {
                $this->pdo->rollBack();
                return Response::fail('Đơn đề xuất này không ở trạng thái chờ duyệt (Trạng thái: ' . $proposal['status'] . ')', 'PROPOSAL_NOT_PENDING', 400);
            }

            $roomId = (int) $proposal['game_room_id'];
            $startAt = (string) $proposal['proposed_start_at'];
            $endAt = (string) $proposal['proposed_end_at'];

            // Chặn phê duyệt đề xuất có thời gian đã trôi qua
            $propStartTs = strtotime($startAt);
            if ($propStartTs === false || $propStartTs <= time()) {
                $this->pdo->prepare("UPDATE `schedule_proposals` SET `status` = 'EXPIRED' WHERE `id` = :id")
                    ->execute([':id' => $proposalId]);
                $this->pdo->commit();
                return Response::fail('Khung giờ của đề xuất lịch này đã qua, không thể phê duyệt lịch trong quá khứ', 'PROPOSAL_TIME_EXPIRED', 422);
            }

            // Khóa game_room FOR UPDATE
            $rStmt = $this->pdo->prepare(
                'SELECT `id`, `title`, `status`, `creator_id`, `max_players`, `total_players`, `price_details`
                 FROM `game_rooms` WHERE `id` = :room_id FOR UPDATE'
            );
            $rStmt->bindValue(':room_id', $roomId, PDO::PARAM_INT);
            $rStmt->execute();
            $room = $rStmt->fetch(PDO::FETCH_ASSOC);

            if ($room === false) {
                $this->pdo->rollBack();
                return Response::fail('Không tìm thấy phòng chơi liên kết', 'ROOM_NOT_FOUND', 404);
            }
            $approveRoomStatus = strtoupper((string) ($room['status'] ?? ''));
            if (in_array($approveRoomStatus, ['CANCELLED', 'COMPLETED', 'EXPIRED', 'IN_PROGRESS'], true)) {
                $this->pdo->rollBack();
                return Response::fail('Phòng chơi đã đóng hoặc đang diễn ra, không thể phê duyệt đề xuất lịch', 'INVALID_ROOM_STATUS', 409);
            }

            // Đếm tổng sĩ số thực tế (gồm cả nhóm đặt nhiều ghế) bằng RoomSeatHelper
            $partStmt = $this->pdo->prepare(
                'SELECT `user_id` FROM `room_participants`
                 WHERE `game_room_id` = :room_id
                   AND `status` IN (\'PENDING_DEPOSIT\', \'DEPOSITED\', \'LEAVE_REQUESTED\')'
            );
            $partStmt->bindValue(':room_id', $roomId, PDO::PARAM_INT);
            $partStmt->execute();
            $activeUserIds = array_map('intval', $partStmt->fetchAll(PDO::FETCH_COLUMN));
            $occupiedSeats = max(1, (int) RoomSeatHelper::computeSeats($room, $activeUserIds)['occupied_seats']);

            // 1. Xác định hoặc tự động xếp phòng chơi vật lý
            $physicalRoomId = (int) ($body['physical_room_id'] ?? 0);
            $venueId = (int) ($body['venue_id'] ?? 0);

            if ($physicalRoomId > 0) {
                $prCheck = $this->pdo->prepare('SELECT `id`, `venue_id`, `name`, `capacity`, `status`, `is_maintenance` FROM `physical_rooms` WHERE `id` = :prid LIMIT 1');
                $prCheck->execute([':prid' => $physicalRoomId]);
                $prInfo = $prCheck->fetch(PDO::FETCH_ASSOC);
                if ($prInfo === false || strtoupper((string) ($prInfo['status'] ?? '')) !== 'ACTIVE' || !empty($prInfo['is_maintenance'])) {
                    $this->pdo->rollBack();
                    return Response::fail('Phòng vật lý được chọn không tồn tại hoặc đang bảo trì', 'PHYSICAL_ROOM_UNAVAILABLE', 422);
                }
                if ((int) $prInfo['capacity'] < $occupiedSeats) {
                    $this->pdo->rollBack();
                    return Response::fail("Phòng vật lý '{$prInfo['name']}' chỉ chứa {$prInfo['capacity']} chỗ, không đủ cho {$occupiedSeats} người chơi", 'INSUFFICIENT_ROOM_CAPACITY', 422);
                }
                $venueId = (int) $prInfo['venue_id'];
                $conflict = $this->schedRepo->hasPhysicalRoomConflict($physicalRoomId, date('Y-m-d', strtotime($startAt)), date('H:i:s', strtotime($startAt)), date('H:i:s', strtotime($endAt)));
                if ($conflict) {
                    $this->pdo->rollBack();
                    return Response::fail('Phòng vật lý được chọn đã có lịch trùng', 'PHYSICAL_ROOM_CONFLICT', 409);
                }
            } else {
                $targetVenueId = null;
                $rVenueStmt = $this->pdo->prepare('SELECT `target_venue_id` FROM `game_rooms` WHERE `id` = :room_id LIMIT 1');
                $rVenueStmt->bindValue(':room_id', $roomId, PDO::PARAM_INT);
                $rVenueStmt->execute();
                $tVid = (int) $rVenueStmt->fetchColumn();
                $targetVenueId = $tVid > 0 ? $tVid : null;

                $availableRoom = $targetVenueId !== null
                    ? $this->schedRepo->findAvailablePhysicalRoom($occupiedSeats, $startAt, $endAt, 30, $targetVenueId)
                    : null;
                if ($availableRoom === null) {
                    $availableRoom = $this->schedRepo->findAvailablePhysicalRoom($occupiedSeats, $startAt, $endAt, 30);
                }
                if ($availableRoom === null) {
                    $this->pdo->rollBack();
                    return Response::fail('Không còn phòng vật lý trống đủ sức chứa trong khung giờ này', 'PHYSICAL_ROOM_CONFLICT', 409);
                }
                $physicalRoomId = (int) $availableRoom['id'];
                $venueId = (int) $availableRoom['venue_id'];
            }

            // 2. Xác định hoặc phân công Quản trò (DM) — kiểm tra hợp lệ & chống trùng lịch
            $callerRole = strtoupper((string) ($auth['role_code'] ?? 'ADMIN'));
            $dmUserId = (int) ($body['dm_user_id'] ?? 0);

            if ($dmUserId <= 0) {
                if ($callerRole === 'DM') {
                    $dmUserId = (int) $auth['id'];
                } else {
                    $dmCheck = $this->pdo->prepare(
                        'SELECT `dm_user_id` FROM `dm_assignments`
                         WHERE `game_room_id` = :room_id AND `status` IN (\'PENDING\', \'ACCEPTED\')
                         ORDER BY `id` DESC LIMIT 1'
                    );
                    $dmCheck->bindValue(':room_id', $roomId, PDO::PARAM_INT);
                    $dmCheck->execute();
                    $existingDmId = $dmCheck->fetchColumn();

                    if ($existingDmId !== false) {
                        $dmUserId = (int) $existingDmId;
                    } else {
                        $autoDm = $this->schedRepo->findAvailableDmUserId($startAt, $endAt, 30);
                        if ($autoDm === null) {
                            $this->pdo->rollBack();
                            return Response::fail(
                                'Hiện không có Quản trò (DM) nào rảnh trong khung giờ này. Vui lòng chọn khung giờ khác hoặc điều phối DM thủ công.',
                                'DM_UNAVAILABLE',
                                409
                            );
                        }
                        $dmUserId = $autoDm;
                    }
                }
            }

            $dmCheckUser = $this->pdo->prepare(
                "SELECT u.`id`, u.`status`, r.`code` AS `role_code`
                 FROM `users` u INNER JOIN `roles` r ON r.`id` = u.`role_id`
                 WHERE u.`id` = :uid LIMIT 1"
            );
            $dmCheckUser->execute([':uid' => $dmUserId]);
            $dmUserRow = $dmCheckUser->fetch(PDO::FETCH_ASSOC);
            if ($dmUserRow === false || strtoupper((string) ($dmUserRow['status'] ?? '')) !== 'ACTIVE' || !in_array(strtoupper((string) ($dmUserRow['role_code'] ?? '')), ['DM', 'ADMIN'], true)) {
                $this->pdo->rollBack();
                return Response::fail('Quản trò được chọn không hợp lệ hoặc đang bị khóa', 'INVALID_DM', 422);
            }
            if ($this->schedRepo->hasDmScheduleConflict($dmUserId, $startAt, $endAt, $roomId, 30)) {
                $this->pdo->rollBack();
                return Response::fail('Quản trò được chọn đã có ca trùng khung giờ hoặc vi phạm khoảng đệm nghỉ 30 phút', 'DM_SCHEDULE_CONFLICT', 409);
            }

            // Thu hồi các phân công DM khác đang PENDING/ACCEPTED trên phòng này để tránh 2 DM cùng nhận 1 phòng
            $this->pdo->prepare(
                "UPDATE `dm_assignments`
                 SET `status` = 'REVOKED', `reason` = 'Cập nhật phân công khi phê duyệt lịch', `revoked_at` = NOW(), `updated_at` = NOW()
                 WHERE `game_room_id` = :room_id AND `dm_user_id` != :dm_user_id AND `status` IN ('PENDING', 'ACCEPTED')"
            )->execute([':room_id' => $roomId, ':dm_user_id' => $dmUserId]);

            // Tạo hoặc cập nhật dm_assignments
            $dmAssignStmt = $this->pdo->prepare(
                'SELECT `id` FROM `dm_assignments`
                 WHERE `game_room_id` = :room_id AND `dm_user_id` = :dm_user_id
                 ORDER BY `id` DESC LIMIT 1'
            );
            $dmAssignStmt->bindValue(':room_id', $roomId, PDO::PARAM_INT);
            $dmAssignStmt->bindValue(':dm_user_id', $dmUserId, PDO::PARAM_INT);
            $dmAssignStmt->execute();
            $dmAssignmentId = $dmAssignStmt->fetchColumn();

            if ($dmAssignmentId === false) {
                $insDm = $this->pdo->prepare(
                    'INSERT INTO `dm_assignments` (`game_room_id`, `dm_user_id`, `assigned_by`, `status`, `assigned_at`, `created_at`, `updated_at`)
                     VALUES (:room_id, :dm_user_id, :assigned_by, \'ACCEPTED\', NOW(), NOW(), NOW())'
                );
                $insDm->bindValue(':room_id', $roomId, PDO::PARAM_INT);
                $insDm->bindValue(':dm_user_id', $dmUserId, PDO::PARAM_INT);
                $insDm->bindValue(':assigned_by', (int) $auth['id'], PDO::PARAM_INT);
                $insDm->execute();
                $dmAssignmentId = (int) $this->pdo->lastInsertId();
            } else {
                $dmAssignmentId = (int) $dmAssignmentId;
                $upDm = $this->pdo->prepare('UPDATE `dm_assignments` SET `status` = \'ACCEPTED\', `updated_at` = NOW() WHERE `id` = :id');
                $upDm->bindValue(':id', $dmAssignmentId, PDO::PARAM_INT);
                $upDm->execute();
            }

            // 3. Cập nhật Proposal -> CONFIRMED
            $upProp = $this->pdo->prepare('UPDATE `schedule_proposals` SET `status` = \'CONFIRMED\', `confirmed_at` = NOW() WHERE `id` = :id');
            $upProp->bindValue(':id', $proposalId, PDO::PARAM_INT);
            $upProp->execute();

            // 4. Tạo hoặc cập nhật Session chính thức
            $sessStmt = $this->pdo->prepare('SELECT `id` FROM `sessions` WHERE `game_room_id` = :room_id LIMIT 1');
            $sessStmt->bindValue(':room_id', $roomId, PDO::PARAM_INT);
            $sessStmt->execute();
            $existingSessionId = $sessStmt->fetchColumn();

            if ($existingSessionId === false) {
                $insSess = $this->pdo->prepare(
                    'INSERT INTO `sessions` (`game_room_id`, `schedule_proposal_id`, `dm_assignment_id`, `venue_id`, `physical_room_id`, `start_at`, `end_at`, `status`, `created_at`, `updated_at`)
                     VALUES (:room_id, :proposal_id, :dm_id, :venue_id, :physical_room_id, :start_at, :end_at, \'SCHEDULED\', NOW(), NOW())'
                );
                $insSess->bindValue(':room_id', $roomId, PDO::PARAM_INT);
                $insSess->bindValue(':proposal_id', $proposalId, PDO::PARAM_INT);
                $insSess->bindValue(':dm_id', $dmAssignmentId, PDO::PARAM_INT);
                $insSess->bindValue(':venue_id', $venueId, PDO::PARAM_INT);
                $insSess->bindValue(':physical_room_id', $physicalRoomId, PDO::PARAM_INT);
                $insSess->bindValue(':start_at', $startAt, PDO::PARAM_STR);
                $insSess->bindValue(':end_at', $endAt, PDO::PARAM_STR);
                $insSess->execute();
                $sessionId = (int) $this->pdo->lastInsertId();
            } else {
                $sessionId = (int) $existingSessionId;
                $upSess = $this->pdo->prepare(
                    'UPDATE `sessions`
                     SET `schedule_proposal_id` = :proposal_id, `dm_assignment_id` = :dm_id,
                         `venue_id` = :venue_id, `physical_room_id` = :physical_room_id,
                         `start_at` = :start_at, `end_at` = :end_at, `status` = \'SCHEDULED\', `updated_at` = NOW()
                     WHERE `id` = :id'
                );
                $upSess->bindValue(':proposal_id', $proposalId, PDO::PARAM_INT);
                $upSess->bindValue(':dm_id', $dmAssignmentId, PDO::PARAM_INT);
                $upSess->bindValue(':venue_id', $venueId, PDO::PARAM_INT);
                $upSess->bindValue(':physical_room_id', $physicalRoomId, PDO::PARAM_INT);
                $upSess->bindValue(':start_at', $startAt, PDO::PARAM_STR);
                $upSess->bindValue(':end_at', $endAt, PDO::PARAM_STR);
                $upSess->bindValue(':id', $sessionId, PDO::PARAM_INT);
                $upSess->execute();
            }

            // 5. Cập nhật trạng thái phòng -> SCHEDULED
            $upRoom = $this->pdo->prepare('UPDATE `game_rooms` SET `status` = \'SCHEDULED\', `updated_at` = NOW() WHERE `id` = :room_id');
            $upRoom->bindValue(':room_id', $roomId, PDO::PARAM_INT);
            $upRoom->execute();

            // 6. Tự động sinh hóa đơn cọc (50.000đ/người)
            $this->paymentRepo->ensureDepositPaymentsForRoom($roomId, PricingService::DEPOSIT_PER_PERSON, 2);

            $this->pdo->commit();

            return Response::success([
                'proposal_id' => $proposalId,
                'status' => 'CONFIRMED',
                'session_id' => $sessionId,
                'venue_id' => $venueId,
                'physical_room_id' => $physicalRoomId,
                'dm_user_id' => $dmUserId,
                'dm_assignment_id' => $dmAssignmentId,
            ], 'Đã phê duyệt đơn đề xuất lịch chơi, chỉ định phòng vật lý & phân công quản trò thành công');
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * POST /api/v1/admin/proposals/{id}/reject hoặc POST /api/v1/proposals/{id}/reject
     * Quản trị viên (Admin) hoặc Quản trò (DM) từ chối đơn đề xuất lịch chơi
     */
    public function rejectProposal(Request $request, string $id): Response
    {
        $auth = AuthMiddleware::authenticate($request, ['ADMIN', 'DM']);
        if ($auth instanceof Response) {
            return $auth;
        }

        $proposalId = (int) $id;
        $body = $request->getBodyParams();
        $reason = trim((string) ($body['reason'] ?? 'Không phù hợp lịch hoặc phòng'));

        $this->pdo->beginTransaction();
        try {
            $pStmt = $this->pdo->prepare('SELECT `id`, `status` FROM `schedule_proposals` WHERE `id` = :id FOR UPDATE');
            $pStmt->bindValue(':id', $proposalId, PDO::PARAM_INT);
            $pStmt->execute();
            $proposal = $pStmt->fetch(PDO::FETCH_ASSOC);

            if ($proposal === false) {
                $this->pdo->rollBack();
                return Response::fail('Đề xuất lịch chơi không tồn tại', 'PROPOSAL_NOT_FOUND', 404);
            }

            if ($proposal['status'] !== 'PROPOSED') {
                $this->pdo->rollBack();
                return Response::fail('Đơn đề xuất này không ở trạng thái chờ duyệt (Trạng thái: ' . $proposal['status'] . ')', 'PROPOSAL_NOT_PENDING', 400);
            }

            $rejStmt = $this->pdo->prepare('UPDATE `schedule_proposals` SET `status` = \'REJECTED\', `rejected_at` = NOW() WHERE `id` = :id');
            $rejStmt->bindValue(':id', $proposalId, PDO::PARAM_INT);
            $rejStmt->execute();

            $this->pdo->commit();

            return Response::success([
                'proposal_id' => $proposalId,
                'status' => 'REJECTED',
                'reason' => $reason,
            ], 'Đã từ chối đơn đề xuất lịch chơi thành công');
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Resolve current user ID from session or header.
     */
    protected function resolveCurrentUserId(Request $request): ?int
    {
        $auth = AuthMiddleware::authenticate($request);
        if ($auth instanceof Response) {
            return null;
        }

        return (int) $auth['id'];
    }
}