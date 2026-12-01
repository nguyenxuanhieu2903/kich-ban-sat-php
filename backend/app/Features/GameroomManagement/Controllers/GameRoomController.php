<?php

declare(strict_types=1);

namespace App\Features\GameroomManagement\Controllers;

use App\Core\Middleware\AuthMiddleware;
use App\Core\Request;
use App\Core\Response;
use App\Features\GameCatalog\Repositories\GameRepository;
use App\Features\GameroomManagement\Repositories\GameRoomRepository;
use App\Infrastructure\Database\DatabaseConnection;
use PDO;

class GameRoomController
{
    protected GameRoomRepository $roomRepo;
    protected GameRepository $gameRepo;
    protected PDO $pdo;

    public function __construct(
        ?GameRoomRepository $roomRepo = null,
        ?GameRepository $gameRepo = null,
        ?PDO $pdo = null
    ) {
        $this->pdo = $pdo ?? DatabaseConnection::getInstance();
        $this->roomRepo = $roomRepo ?? new GameRoomRepository($this->pdo);
        $this->gameRepo = $gameRepo ?? new GameRepository($this->pdo);

        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            @session_start();
        }
    }

    /**
     * GET /api/v1/rooms
     * Lấy danh sách các phòng đang tuyển người (FORMING)
     */
    public function index(Request $request): Response
    {
        $auth = AuthMiddleware::authenticate($request);
        if ($auth instanceof Response) {
            return Response::fail('Vui lòng đăng nhập để xem danh sách phòng đang tuyển', 'UNAUTHORIZED', 401);
        }

        // Tự động đóng các phòng FORMING đã qua khung giờ dự kiến để không còn hiện phòng quá hạn trên Sảnh
        $this->expirePastFormingRooms();

        $gameId = $request->query('game_id') !== null ? (int) $request->query('game_id') : null;
        $statusRaw = $request->query('status');
        $status = ($statusRaw !== null && trim((string) $statusRaw) !== '') ? strtoupper(trim((string) $statusRaw)) : 'FORMING';
        $searchQ = trim((string) ($request->query('q') ?? $request->query('search') ?? ''));
        $genre = trim((string) ($request->query('genre') ?? ''));

        $perPageParam = $request->query('per_page') ?? $request->query('limit');
        $limit = max(1, min(100, (int) ($perPageParam ?? 20)));
        $page = max(1, (int) ($request->query('page') ?? 1));
        $offset = $request->query('offset') !== null
            ? max(0, (int) $request->query('offset'))
            : ($page - 1) * $limit;

        $whereSql = ' WHERE 1 = 1';
        $bindings = [];

        if ($status !== 'ALL') {
            $whereSql .= ' AND gr.`status` = :status';
            $bindings[':status'] = [$status, PDO::PARAM_STR];
        }

        if ($gameId !== null && $gameId > 0) {
            $whereSql .= ' AND gr.`game_id` = :game_id';
            $bindings[':game_id'] = [$gameId, PDO::PARAM_INT];
        }

        if ($searchQ !== '') {
            $whereSql .= ' AND (gr.`title` LIKE :q_title OR g.`name` LIKE :q_game)';
            $like = '%' . $searchQ . '%';
            $bindings[':q_title'] = [$like, PDO::PARAM_STR];
            $bindings[':q_game'] = [$like, PDO::PARAM_STR];
        }

        if ($genre !== '' && strtolower($genre) !== 'all') {
            $whereSql .= ' AND (g.`name` LIKE :genre_name OR g.`description` LIKE :genre_desc)';
            $genreLike = '%' . $genre . '%';
            $bindings[':genre_name'] = [$genreLike, PDO::PARAM_STR];
            $bindings[':genre_desc'] = [$genreLike, PDO::PARAM_STR];
        }

        $bookingType = $request->query('booking_type') !== null ? strtoupper(trim((string) $request->query('booking_type'))) : null;
        if ($bookingType !== null && in_array($bookingType, ['PUBLIC', 'PRIVATE'], true)) {
            $whereSql .= ' AND gr.`booking_type` = :booking_type';
            $bindings[':booking_type'] = [$bookingType, PDO::PARAM_STR];
        }

        $countSql = 'SELECT COUNT(*) FROM `game_rooms` gr INNER JOIN `games` g ON g.`id` = gr.`game_id`' . $whereSql;
        $countStmt = $this->pdo->prepare($countSql);
        foreach ($bindings as $key => [$val, $type]) {
            $countStmt->bindValue($key, $val, $type);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $sql = 'SELECT gr.`id`, gr.`game_id`, gr.`creator_id`, gr.`title`, gr.`description`,
                       gr.`min_players`, gr.`max_players`, gr.`status`, gr.`formation_deadline_at`,
                       gr.`booking_type`, gr.`target_venue_id`, gr.`target_time_slot`,
                       gr.`total_players`, gr.`confirmed_players`, gr.`required_players`, gr.`guest_slots`, gr.`is_18_plus_acknowledged`,
                       gr.`price_details`, gr.`replacement_status`, gr.`replacement_deadline_at`,
                       g.`name` AS `game_name`, g.`image_url` AS `game_image_url`, g.`duration_minutes`,
                       u.`full_name` AS `creator_name`,
                       v.`name` AS `target_venue_name`
                FROM `game_rooms` gr
                INNER JOIN `games` g ON g.`id` = gr.`game_id`
                INNER JOIN `users` u ON u.`id` = gr.`creator_id`
                LEFT JOIN `venues` v ON v.`id` = gr.`target_venue_id`'
            . $whereSql
            . ' ORDER BY gr.`id` DESC LIMIT :limit OFFSET :offset';

        $stmt = $this->pdo->prepare($sql);
        foreach ($bindings as $key => [$val, $type]) {
            $stmt->bindValue($key, $val, $type);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $rooms = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($rooms)) {
            $rIds = array_map(static fn (array $r): int => (int) $r['id'], $rooms);
            $inSql = implode(',', array_fill(0, count($rIds), '?'));
            $pStmt = $this->pdo->prepare(
                "SELECT `game_room_id`, `user_id` FROM `room_participants`
                 WHERE `game_room_id` IN ({$inSql})
                   AND `status` IN ('PENDING_DEPOSIT', 'DEPOSITED', 'LEAVE_REQUESTED')"
            );
            foreach ($rIds as $idx => $ridVal) {
                $pStmt->bindValue($idx + 1, $ridVal, PDO::PARAM_INT);
            }
            $pStmt->execute();
            $uidsByRoom = [];
            foreach ($pStmt->fetchAll(PDO::FETCH_ASSOC) as $prow) {
                $uidsByRoom[(int) $prow['game_room_id']][] = (int) $prow['user_id'];
            }

            foreach ($rooms as &$room) {
                $ridVal = (int) $room['id'];
                $seatCalc = \App\Shared\Services\RoomSeatHelper::computeSeats($room, $uidsByRoom[$ridVal] ?? []);
                $room['current_players'] = $seatCalc['occupied_seats'];
                $room['member_count'] = $seatCalc['occupied_seats'];
                unset($room['price_details']);
            }
            unset($room);
        }

        return Response::success([
            'rooms' => $rooms,
            'count' => count($rooms),
            'meta' => [
                'total' => $total,
                'page' => $page,
                'per_page' => $limit,
                'total_pages' => max(1, (int) ceil($total / $limit)),
            ],
        ], 'Danh sách phòng chơi');
    }

    /**
     * GET /api/v1/rooms/{id}
     * Chi tiết phòng chơi và danh sách người tham gia
     */
    public function show(Request $request, string $id): Response
    {
        $auth = AuthMiddleware::authenticate($request);
        if ($auth instanceof Response) {
            return Response::fail('Vui lòng đăng nhập để xem chi tiết phòng chơi', 'UNAUTHORIZED', 401);
        }

        $roomId = (int) $id;
        $this->performLazyExpirationCheck($roomId);
        $room = $this->roomRepo->findById($roomId);

        if ($room === null) {
            return Response::fail('Không tìm thấy phòng chơi yêu cầu', 'ROOM_NOT_FOUND', 404);
        }

        // Lấy kịch bản game
        $game = $this->gameRepo->findById((int) $room['game_id']);
        $room['game'] = $game;

        // Lấy tên chi nhánh dự kiến (nếu có)
        if (!empty($room['target_venue_id'])) {
            $vStmt = $this->pdo->prepare('SELECT `name`, `address` FROM `venues` WHERE `id` = :vid LIMIT 1');
            $vStmt->bindValue(':vid', (int) $room['target_venue_id'], PDO::PARAM_INT);
            $vStmt->execute();
            $vInfo = $vStmt->fetch(PDO::FETCH_ASSOC);
            if ($vInfo !== false) {
                $room['target_venue_name'] = $vInfo['name'];
                $room['target_venue_address'] = $vInfo['address'];
            }
        }

        // Lấy danh sách thành viên tham gia (chỉ thành viên đang hoạt động) và tính đúng số chỗ từng người
        $participants = $this->roomRepo->getParticipants($roomId);
        $activeParts = array_filter($participants, function ($p) {
            return in_array($p['status'], ['PENDING_DEPOSIT', 'DEPOSITED', 'LEAVE_REQUESTED'], true);
        });
        $activeUids = array_map(static fn (array $ap): int => (int) $ap['user_id'], $activeParts);
        $seatCalc = \App\Shared\Services\RoomSeatHelper::computeSeats($room, $activeUids);
        foreach ($participants as &$pRow) {
            $pRow['seats'] = $seatCalc['seats_by_user'][(int) $pRow['user_id']] ?? 1;
        }
        unset($pRow);
        $room['participants'] = $participants;
        $room['current_players'] = $seatCalc['occupied_seats'];

        // Xác định user hiện tại (nếu có)
        $currentUserId = $this->resolveCurrentUserId($request);
        $myParticipantId = null;
        if ($currentUserId !== null) {
            foreach ($participants as $part) {
                if ((int) $part['user_id'] === $currentUserId) {
                    $myParticipantId = (int) $part['id'];
                    break;
                }
            }
        }

        // Lấy các đề xuất lịch của phòng kèm thống kê phiếu biểu quyết
        $propStmt = $this->pdo->prepare(
            'SELECT sp.`id`, sp.`game_room_id`, sp.`proposed_by`, sp.`proposed_start_at`, sp.`proposed_end_at`,
                    sp.`status`, sp.`expires_at`, sp.`confirmed_at`, sp.`rejected_at`, sp.`created_at`,
                    u.`full_name` AS `proposer_name`,
                    (SELECT COUNT(*) FROM `schedule_responses` sr WHERE sr.`schedule_proposal_id` = sp.`id` AND sr.`response` = \'ACCEPTED\') AS `accepted_votes`,
                    (SELECT COUNT(*) FROM `schedule_responses` sr WHERE sr.`schedule_proposal_id` = sp.`id` AND sr.`response` = \'REJECTED\') AS `rejected_votes`
             FROM `schedule_proposals` sp
             INNER JOIN `users` u ON u.`id` = sp.`proposed_by`
             WHERE sp.`game_room_id` = :room_id
             ORDER BY sp.`id` DESC'
        );
        $propStmt->bindValue(':room_id', $roomId, PDO::PARAM_INT);
        $propStmt->execute();
        $proposals = $propStmt->fetchAll(PDO::FETCH_ASSOC);

        if ($myParticipantId !== null && !empty($proposals)) {
            $myVoteStmt = $this->pdo->prepare(
                'SELECT `schedule_proposal_id`, `response` FROM `schedule_responses`
                 WHERE `game_room_id` = :room_id AND `room_participant_id` = :part_id'
            );
            $myVoteStmt->bindValue(':room_id', $roomId, PDO::PARAM_INT);
            $myVoteStmt->bindValue(':part_id', $myParticipantId, PDO::PARAM_INT);
            $myVoteStmt->execute();
            $myVotesMap = [];
            foreach ($myVoteStmt->fetchAll(PDO::FETCH_ASSOC) as $vr) {
                $myVotesMap[(int) $vr['schedule_proposal_id']] = $vr['response'];
            }
            foreach ($proposals as &$prop) {
                $prop['accepted_votes'] = (int) $prop['accepted_votes'];
                $prop['rejected_votes'] = (int) $prop['rejected_votes'];
                $prop['total_active'] = $room['current_players'];
                $prop['my_vote'] = $myVotesMap[(int) $prop['id']] ?? null;
            }
            unset($prop);
        } else {
            foreach ($proposals as &$prop) {
                $prop['accepted_votes'] = (int) $prop['accepted_votes'];
                $prop['rejected_votes'] = (int) $prop['rejected_votes'];
                $prop['total_active'] = $room['current_players'];
                $prop['my_vote'] = null;
            }
            unset($prop);
        }
        $room['proposals'] = $proposals;

        // Lấy thông tin Session chính thức (nếu đã chốt lịch)
        $sessStmt = $this->pdo->prepare(
            'SELECT s.`id`, s.`venue_id`, s.`physical_room_id`, s.`start_at`, s.`end_at`, s.`status`,
                    v.`name` AS `venue_name`, v.`address` AS `venue_address`,
                    pr.`name` AS `physical_room_name`,
                    dm.`full_name` AS `dm_name`, dma.`status` AS `dm_assignment_status`
             FROM `sessions` s
             LEFT JOIN `venues` v ON v.`id` = s.`venue_id`
             LEFT JOIN `physical_rooms` pr ON pr.`id` = s.`physical_room_id`
             LEFT JOIN `dm_assignments` dma ON dma.`id` = s.`dm_assignment_id`
             LEFT JOIN `users` dm ON dm.`id` = dma.`dm_user_id`
             WHERE s.`game_room_id` = :room_id
             ORDER BY s.`id` DESC
             LIMIT 1'
        );
        $sessStmt->bindValue(':room_id', $roomId, PDO::PARAM_INT);
        $sessStmt->execute();
        $sessionRow = $sessStmt->fetch(PDO::FETCH_ASSOC);
        $room['session'] = $sessionRow !== false ? $sessionRow : null;

        return Response::success([
            'room' => $room,
        ], 'Chi tiết phòng chơi');
    }

    /**
     * Tạo mã mời ổn định cho phòng chơi (không cần đổi schema CSDL).
     *
     * @param array<string, mixed> $room
     */
    protected function buildInviteToken(array $room): string
    {
        $seed = 'KBS_V16_INVITE_' . ($room['id'] ?? 0) . '_' . ($room['creator_id'] ?? 0) . '_' . ($room['created_at'] ?? '');
        return strtoupper(substr(hash('sha256', $seed), 0, 10));
    }

    /**
     * POST /api/v1/rooms
     * Tạo phòng ghép người chơi mới
     */
    public function create(Request $request): Response
    {
        $auth = AuthMiddleware::authenticate($request);
        if ($auth instanceof Response) {
            return Response::fail('Bạn cần đăng nhập để tạo phòng chơi', 'UNAUTHORIZED', 401);
        }
        $userRole = strtoupper((string) ($auth['role_code'] ?? $auth['role'] ?? 'PLAYER'));
        if (in_array($userRole, ['DM', 'ADMIN'], true)) {
            return Response::fail('Tài khoản Quản trò (DM) và Quản trị viên (Admin) không tạo phòng ghép người chơi trực tiếp', 'FORBIDDEN_ROLE', 403);
        }
        $userId = (int) $auth['id'];

        $body = $request->getBodyParams();
        $gameId = (int) ($body['game_id'] ?? 0);
        $title = trim((string) ($body['title'] ?? ''));
        $description = isset($body['description']) ? trim((string) $body['description']) : null;
        $formationDeadline = $body['formation_deadline_at'] ?? $body['formation_deadline'] ?? null;

        if ($gameId <= 0) {
            return Response::fail('Vui lòng chọn kịch bản game hợp lệ', 'VALIDATION_ERROR', 422);
        }

        $game = $this->gameRepo->findById($gameId);
        if ($game === null) {
            return Response::fail('Kịch bản game không tồn tại trên hệ thống', 'NOT_FOUND', 404);
        }
        if (strtoupper((string) ($game['status'] ?? 'ACTIVE')) !== 'ACTIVE') {
            return Response::fail('Kịch bản này hiện đang tạm ẩn và không nhận đặt phòng mới', 'GAME_INACTIVE', 422);
        }

        if ($title === '') {
            $title = 'Phòng chơi ' . $game['name'] . ' #' . strtoupper(substr(uniqid(), -4));
        }

        $minPlayers = isset($body['min_players']) ? (int) $body['min_players'] : (int) $game['min_players'];
        $maxPlayers = isset($body['max_players']) ? (int) $body['max_players'] : (int) $game['max_players'];

        if ($minPlayers < 2) {
            $minPlayers = (int) $game['min_players'];
        }
        if ($maxPlayers < $minPlayers) {
            return Response::fail('Số lượng người chơi tối đa không được nhỏ hơn số lượng tối thiểu', 'VALIDATION_ERROR', 422);
        }

        if ($deadlineStr = $formationDeadline) {
            $deadline = date('Y-m-d H:i:s', strtotime((string) $deadlineStr));
        } else {
            $deadlineDays = isset($body['deadline_days']) ? max(1, min(14, (int) $body['deadline_days'])) : 3;
            $deadline = date('Y-m-d H:i:s', strtotime("+{$deadlineDays} days"));
        }

        // Chống spam: Giới hạn số phòng FORMING một user được mở cùng lúc (tối đa 5 phòng trong môi trường production)
        if (\App\Infrastructure\Config\Config::get('APP_ENV') === 'production') {
            $formingCheck = $this->pdo->prepare('SELECT COUNT(*) FROM `game_rooms` WHERE `creator_id` = :uid AND `status` = \'FORMING\'');
            $formingCheck->bindValue(':uid', $userId, PDO::PARAM_INT);
            $formingCheck->execute();
            if ((int) $formingCheck->fetchColumn() >= 5) {
                return Response::fail('Bạn đang có nhiều phòng chờ ghép đội chưa hoàn tất (tối đa 5 phòng), vui lòng quản lý phòng hiện tại trước khi tạo mới', 'LIMIT_FORMING_ROOMS_EXCEEDED', 422);
            }
        }

        // Chuẩn hóa phòng ghép thống nhất (không phân biệt Công khai / Riêng tư)
        $bookingType = 'PUBLIC';

        $targetVenueId = isset($body['target_venue_id']) && (int) $body['target_venue_id'] > 0 ? (int) $body['target_venue_id'] : null;
        $targetTimeSlot = isset($body['target_time_slot']) ? trim((string) $body['target_time_slot']) : null;
        if ($targetTimeSlot === '') {
            $targetTimeSlot = null;
        }

        // Validate server-side cho khung giờ dự kiến (không đặt quá khứ, trong giờ mở cửa 09:00 - 21:00, không trùng lịch cá nhân)
        if ($targetTimeSlot !== null) {
            $slotTs = strtotime($targetTimeSlot);
            if ($slotTs === false) {
                return Response::fail('Định dạng ngày giờ dự kiến (target_time_slot) không hợp lệ', 'VALIDATION_ERROR', 422);
            }
            if ($slotTs < time() - 300) {
                return Response::fail('Không thể tạo phòng cho ngày hoặc khung giờ trong quá khứ', 'VALIDATION_ERROR', 422);
            }
            $slotMinutesOfDay = ((int) date('H', $slotTs)) * 60 + ((int) date('i', $slotTs));
            if ($slotMinutesOfDay < (9 * 60) || $slotMinutesOfDay > (21 * 60)) {
                return Response::fail('Giờ bắt đầu ca chơi phải nằm trong khung giờ mở cửa từ 09:00 đến 21:00', 'VALIDATION_ERROR', 422);
            }

            // Ràng buộc formation_deadline_at không vượt quá thời điểm diễn ra dự kiến
            $deadlineTs = strtotime($deadline);
            if ($deadlineTs === false || $deadlineTs > $slotTs) {
                $deadline = date('Y-m-d H:i:s', $slotTs);
            }

            // Chặn người chơi tạo 2 phòng trùng khung giờ với lịch chơi/phòng ghép hiện có của chính mình
            $durMins = max(60, (int) ($game['duration_minutes'] ?? 210));
            $conflictRoomId = $this->findPlayerScheduleConflict($userId, $slotTs, $slotTs + $durMins * 60, 0);
            if ($conflictRoomId !== null) {
                return Response::fail(
                    "Bạn đã có lịch tham gia phòng #{$conflictRoomId} trùng khung giờ này, không thể tạo thêm phòng trùng giờ.",
                    'PLAYER_SCHEDULE_CONFLICT',
                    409
                );
            }
        }

        $totalPlayers = isset($body['total_players']) && (int) $body['total_players'] > 0
            ? min($maxPlayers, (int) $body['total_players'])
            : 1;
        $guestSlots = max(0, $maxPlayers - $totalPlayers);
        $is18Plus = !empty($body['is_18_plus_acknowledged']) ? 1 : 0;

        // Validate server-side cam kết độ tuổi 18+ cho kịch bản giới hạn tuổi
        $requires18Plus = !empty($game['is_18_plus']) || (int) ($game['age_restriction'] ?? 0) >= 18;
        if ($requires18Plus && $is18Plus !== 1) {
            return Response::fail(
                'Kịch bản này giới hạn độ tuổi 18+. Bạn bắt buộc phải xác nhận cam kết đủ 18 tuổi trước khi tạo phòng.',
                'AGE_CONFIRMATION_REQUIRED',
                422
            );
        }

        // Lấy configuration id v1
        $cfgStmt = $this->pdo->prepare('SELECT `id` FROM `game_configurations` WHERE `game_id` = :game_id ORDER BY `version` DESC LIMIT 1');
        $cfgStmt->bindValue(':game_id', $gameId, PDO::PARAM_INT);
        $cfgStmt->execute();
        $cfgId = (int) ($cfgStmt->fetchColumn() ?: 1);

        $roomId = $this->roomRepo->create([
            'game_id' => $gameId,
            'game_configuration_id' => $cfgId,
            'creator_id' => $userId,
            'title' => $title,
            'description' => $description,
            'min_players' => $minPlayers,
            'max_players' => $maxPlayers,
            'status' => 'FORMING',
            'booking_type' => $bookingType,
            'target_venue_id' => $targetVenueId,
            'target_time_slot' => $targetTimeSlot,
            'total_players' => $totalPlayers,
            'confirmed_players' => 1,
            'required_players' => $minPlayers,
            'guest_slots' => $guestSlots,
            'is_18_plus_acknowledged' => $is18Plus,
            'formation_deadline_at' => $deadline,
        ]);

        // Thêm creator vào làm thành viên đầu tiên và lưu rõ số ghế chủ phòng giữ
        $this->roomRepo->addParticipant($roomId, $userId);
        \App\Shared\Services\RoomSeatHelper::saveUserSeats($this->pdo, $roomId, $userId, $totalPlayers);

        $createdRoom = $this->roomRepo->findById($roomId);

        return Response::success([
            'room' => $createdRoom,
            'game_room' => $createdRoom,
        ], 'Tạo phòng chơi thành công', null, 201);
    }

    /**
     * POST /api/v1/rooms/{id}/join
     * Tham gia vào phòng chơi
     */
    public function join(Request $request, string $id): Response
    {
        $auth = AuthMiddleware::authenticate($request);
        if ($auth instanceof Response) {
            return Response::fail('Bạn cần đăng nhập để tham gia phòng', 'UNAUTHORIZED', 401);
        }
        $userRole = strtoupper((string) ($auth['role_code'] ?? $auth['role'] ?? 'PLAYER'));
        if (in_array($userRole, ['DM', 'ADMIN'], true)) {
            return Response::fail('Tài khoản Quản trò (DM) và Quản trị viên (Admin) không tham gia làm người chơi trong phòng ghép khách', 'FORBIDDEN_ROLE', 403);
        }
        $userId = (int) $auth['id'];

        $roomId = (int) $id;
        $this->performLazyExpirationCheck($roomId);
        $room = $this->roomRepo->findById($roomId);
        if ($room === null) {
            return Response::fail('Phòng chơi không tồn tại', 'ROOM_NOT_FOUND', 404);
        }

        // Chặn tham gia nếu khung giờ dự kiến của phòng đã trôi qua
        if (!empty($room['target_time_slot'])) {
            $roomSlotTs = strtotime((string) $room['target_time_slot']);
            if ($roomSlotTs !== false && $roomSlotTs <= time() && strtoupper((string) ($room['status'] ?? '')) === 'FORMING') {
                return Response::fail('Phòng chơi này đã quá thời gian dự kiến, không thể tham gia', 'ROOM_SLOT_EXPIRED', 422);
            }
        }

        $isReplacementOpen = ($room['replacement_status'] ?? '') === 'OPEN';

        if ($room['status'] !== 'FORMING' && !$isReplacementOpen) {
            return Response::fail('Phòng chơi hiện không trong giai đoạn nhận thành viên (Trạng thái: ' . $room['status'] . ')', 'ROOM_NOT_FORMING', 400);
        }

        // Kiểm tra số lượng người hiện tại
        $participants = $this->roomRepo->getParticipants($roomId);
        $activeParticipants = array_filter($participants, function ($p) {
            return in_array($p['status'], ['PENDING_DEPOSIT', 'DEPOSITED', 'LEAVE_REQUESTED'], true);
        });

        // Kiểm tra xem user này đã ở trong phòng chưa
        foreach ($activeParticipants as $part) {
            if ((int) $part['user_id'] === $userId) {
                return Response::fail('Bạn đã có tên trong phòng chơi này rồi', 'ALREADY_JOINED', 409);
            }
        }

        $body = $request->getBodyParams();
        $allowReplay = !empty($body['allow_replay']) || !empty($body['acknowledge_spoiler']);
        $checkAntiReplay = !empty($body['strict_anti_spoiler']) || !empty($body['check_replay']);
        $joinSeats = max(1, (int) ($body['seats'] ?? $body['player_count'] ?? $body['quantity'] ?? 1));

        // 1. Chống chơi lại kịch bản đã hoàn thành (Bảo vệ bí mật cốt truyện cho cả bàn chơi khi kích hoạt)
        if ($checkAntiReplay && !$allowReplay) {
            $playedCheck = $this->pdo->prepare(
                'SELECT COUNT(*) FROM `room_participants` rp
                 INNER JOIN `game_rooms` gr ON gr.`id` = rp.`game_room_id`
                 INNER JOIN `sessions` s ON s.`game_room_id` = gr.`id`
                 WHERE rp.`user_id` = :uid AND gr.`game_id` = :gid AND s.`status` = \'COMPLETED\''
            );
            $playedCheck->bindValue(':uid', $userId, PDO::PARAM_INT);
            $playedCheck->bindValue(':gid', (int) $room['game_id'], PDO::PARAM_INT);
            $playedCheck->execute();
            if ((int) $playedCheck->fetchColumn() > 0) {
                return Response::fail(
                    'Bạn đã từng tham gia và hoàn tất kịch bản này trước đây. Để đảm bảo trải nghiệm suy luận và giữ kín bí mật vụ án cho các thành viên khác, vui lòng chọn kịch bản khác (hoặc gửi cờ xác nhận allow_replay nếu đi cùng bạn bè).',
                    'ALREADY_COMPLETED_SCENARIO',
                    400
                );
            }
        }

        // 2. Chống trùng lịch ca chơi: Kiểm tra cả sessions lẫn phòng FORMING (target_time_slot / schedule_proposals)
        $targetWindow = $this->resolveRoomTimeWindow($roomId, $room);
        if ($targetWindow !== null) {
            [$winStart, $winEnd] = $targetWindow;
            $conflictRoomId = $this->findPlayerScheduleConflict($userId, $winStart, $winEnd, $roomId);
            if ($conflictRoomId !== null) {
                return Response::fail(
                    "Bạn đã tham gia phòng #{$conflictRoomId} trùng khung giờ này, không thể tham gia 2 phòng cùng lúc.",
                    'PLAYER_SCHEDULE_CONFLICT',
                    409
                );
            }
        }

        // TRƯỜNG HỢP 1: Vào thay thế (Replacement Slot Takeover) — có khóa FOR UPDATE chống double-booking
        if ($isReplacementOpen) {
            $this->pdo->beginTransaction();
            try {
                $leavePartStmt = $this->pdo->prepare(
                    'SELECT `id`, `user_id`, `status` FROM `room_participants`
                     WHERE `game_room_id` = :room_id AND `status` IN (\'LEAVE_REQUESTED\', \'CANCELLED_UNPAID\')
                     ORDER BY FIELD(`status`, \'LEAVE_REQUESTED\', \'CANCELLED_UNPAID\'), `id` ASC
                     LIMIT 1 FOR UPDATE'
                );
                $leavePartStmt->bindValue(':room_id', $roomId, PDO::PARAM_INT);
                $leavePartStmt->execute();
                $leavingPart = $leavePartStmt->fetch(PDO::FETCH_ASSOC);

                if ($leavingPart === false) {
                    $this->pdo->rollBack();
                    return Response::fail('Hiện không còn slot tìm người thay thế trong phòng này', 'NO_REPLACEMENT_SLOT', 400);
                }

                $leavingPartId = (int) $leavingPart['id'];
                $leavingUserId = (int) $leavingPart['user_id'];
                $leavingStatus = (string) $leavingPart['status'];

                // 1. Cho người cũ rời phòng (atomic check status)
                $upOld = $this->pdo->prepare(
                    'UPDATE `room_participants`
                     SET `status` = \'LEFT\', `left_at` = NOW(), `cancel_reason` = \'Đã có người chơi khác nhận thay thế slot\'
                     WHERE `id` = :id AND `status` = :expected_status'
                );
                $upOld->bindValue(':id', $leavingPartId, PDO::PARAM_INT);
                $upOld->bindValue(':expected_status', $leavingStatus, PDO::PARAM_STR);
                $upOld->execute();

                if ($upOld->rowCount() === 0) {
                    $this->pdo->rollBack();
                    return Response::fail('Slot thay thế này vừa được người khác nhận', 'NO_REPLACEMENT_SLOT', 409);
                }

                // 2. Thêm người mới vào slot thay thế
                $newPartId = $this->roomRepo->addParticipant($roomId, $userId);

                // 3. Kiểm tra xem còn ai LEAVE_REQUESTED hoặc CANCELLED_UNPAID không
                $checkLeftStmt = $this->pdo->prepare(
                    'SELECT COUNT(*) FROM `room_participants`
                     WHERE `game_room_id` = :room_id AND `status` IN (\'LEAVE_REQUESTED\', \'CANCELLED_UNPAID\')'
                );
                $checkLeftStmt->bindValue(':room_id', $roomId, PDO::PARAM_INT);
                $checkLeftStmt->execute();
                $remainingReplacements = (int) $checkLeftStmt->fetchColumn();

                if ($remainingReplacements === 0) {
                    $closeRw = $this->pdo->prepare(
                        'UPDATE `game_rooms`
                         SET `replacement_status` = \'CLOSED\', `replacement_closed_at` = NOW()
                         WHERE `id` = :room_id'
                    );
                    $closeRw->bindValue(':room_id', $roomId, PDO::PARAM_INT);
                    $closeRw->execute();
                }

                $this->pdo->commit();

                // Gửi thông báo cho người cũ
                $notiRepo = new \App\Features\Notification\Repositories\NotificationRepository($this->pdo);
                $notiRepo->createNotification(
                    'Đã có người thay thế slot',
                    "Yêu cầu rút phòng của bạn tại phòng '{$room['title']}' đã hoàn tất nhờ có người chơi khác thế chỗ.",
                    'ROOM',
                    null,
                    [$leavingUserId]
                );

                return Response::success([
                    'room_id' => $roomId,
                    'participant_id' => $newPartId,
                    'is_replacement' => true,
                    'replaced_participant_id' => $leavingPartId,
                    'replacement_window_closed' => $remainingReplacements === 0,
                ], 'Bạn đã tham gia thế chỗ thành công vào phòng chơi');
            } catch (\Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $e;
            }
        }

        // TRƯỜNG HỢP 2: Vào phòng FORMING bình thường — cho phép đặt nhiều chỗ cùng lúc (seats >= 1)
        $effectiveMax = (int) ($room['max_players'] ?? 8);
        $activeUidsPre = array_map(static fn (array $ap): int => (int) $ap['user_id'], $activeParticipants);
        $seatCalcPre = \App\Shared\Services\RoomSeatHelper::computeSeats($room, $activeUidsPre);
        $occupiedSeats = $seatCalcPre['occupied_seats'];

        if ($occupiedSeats >= $effectiveMax) {
            return Response::fail('Phòng chơi đã đủ số lượng thành viên tối đa (' . $effectiveMax . ' người)', 'ROOM_FULL', 400);
        }
        $availPre = max(0, $effectiveMax - $occupiedSeats);
        if ($joinSeats > $availPre) {
            return Response::fail(
                "Phòng hiện chỉ còn {$availPre} chỗ trống, không đủ cho {$joinSeats} người tham gia cùng lúc.",
                'INSUFFICIENT_ROOM_SLOTS',
                422
            );
        }

        $this->pdo->beginTransaction();
        try {
            $lockStmt = $this->pdo->prepare('SELECT `id`, `status`, `creator_id`, `max_players`, `total_players`, `price_details` FROM `game_rooms` WHERE `id` = :id FOR UPDATE');
            $lockStmt->bindValue(':id', $roomId, PDO::PARAM_INT);
            $lockStmt->execute();
            $roomRow = $lockStmt->fetch(PDO::FETCH_ASSOC);
            if ($roomRow === false || strtoupper((string) ($roomRow['status'] ?? '')) !== 'FORMING') {
                $this->pdo->rollBack();
                return Response::fail('Phòng chơi không còn mở nhận thành viên mới', 'ROOM_NOT_FORMING', 400);
            }
            $effectiveMax = (int) ($roomRow['max_players'] ?? $room['max_players']);

            $cntStmt = $this->pdo->prepare(
                'SELECT `user_id` FROM `room_participants`
                 WHERE `game_room_id` = :id AND `status` IN (\'PENDING_DEPOSIT\', \'DEPOSITED\', \'LEAVE_REQUESTED\')'
            );
            $cntStmt->bindValue(':id', $roomId, PDO::PARAM_INT);
            $cntStmt->execute();
            $activeUids = array_map('intval', $cntStmt->fetchAll(PDO::FETCH_COLUMN));
            $seatCalcLock = \App\Shared\Services\RoomSeatHelper::computeSeats($roomRow, $activeUids);
            $currOccupied = $seatCalcLock['occupied_seats'];

            if (($currOccupied + $joinSeats) > $effectiveMax) {
                $this->pdo->rollBack();
                $availNow = max(0, $effectiveMax - $currOccupied);
                return Response::fail(
                    $availNow <= 0
                        ? 'Phòng chơi đã đủ số lượng thành viên tối đa (' . $effectiveMax . ' người)'
                        : "Phòng hiện chỉ còn {$availNow} chỗ trống, không đủ cho {$joinSeats} người tham gia cùng lúc.",
                    'ROOM_FULL',
                    400
                );
            }

            $participantId = $this->roomRepo->addParticipant($roomId, $userId);
            \App\Shared\Services\RoomSeatHelper::saveUserSeats($this->pdo, $roomId, $userId, $joinSeats);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return Response::success([
            'room_id' => $roomId,
            'participant_id' => $participantId,
            'seats_booked' => $joinSeats,
            'current_players' => min($effectiveMax, $currOccupied + $joinSeats),
            'remaining_seats' => max(0, $effectiveMax - ($currOccupied + $joinSeats)),
        ], $joinSeats > 1 ? "Đã tham gia phòng chơi ({$joinSeats} người) thành công" : 'Tham gia phòng chơi thành công');
    }

    /**
     * POST /api/v1/rooms/{id}/leave
     * Rời phòng chơi hoặc mở cửa sổ tìm người thay thế
     */
    public function leave(Request $request, string $id): Response
    {
        $userId = $this->resolveCurrentUserId($request);
        if ($userId === null) {
            return Response::fail('Bạn cần đăng nhập để thực hiện thao tác này', 'UNAUTHORIZED', 401);
        }

        $roomId = (int) $id;
        $room = $this->roomRepo->findById($roomId);
        if ($room === null) {
            return Response::fail('Phòng chơi không tồn tại', 'ROOM_NOT_FOUND', 404);
        }

        // Tìm participant active của user trong room
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `status` FROM `room_participants`
             WHERE `game_room_id` = :room_id AND `user_id` = :user_id
               AND `status` IN (\'PENDING_DEPOSIT\', \'DEPOSITED\', \'LEAVE_REQUESTED\')
             LIMIT 1'
        );
        $stmt->bindValue(':room_id', $roomId, PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();
        $part = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($part === false) {
            return Response::fail('Bạn không phải là thành viên đang hoạt động trong phòng này', 'PARTICIPANT_NOT_FOUND', 404);
        }

        $partId = (int) $part['id'];

        $roomStatusUpper = strtoupper((string) ($room['status'] ?? ''));
        if ($roomStatusUpper === 'IN_PROGRESS') {
            return Response::fail('Buổi chơi đang diễn ra, không thể hủy hoặc rời phòng giữa chừng', 'SESSION_IN_PROGRESS', 409);
        }
        if (in_array($roomStatusUpper, ['CANCELLED', 'COMPLETED', 'EXPIRED'], true)) {
            return Response::fail('Phòng chơi đã kết thúc hoặc bị hủy, không thể rời phòng', 'INVALID_ROOM_STATUS', 400);
        }
        $liveSessChk = $this->pdo->prepare("SELECT `status` FROM `sessions` WHERE `game_room_id` = :rid ORDER BY `id` DESC LIMIT 1");
        $liveSessChk->execute([':rid' => $roomId]);
        $liveSessSt = strtoupper((string) ($liveSessChk->fetchColumn() ?: ''));
        if ($liveSessSt === 'IN_PROGRESS') {
            return Response::fail('Buổi chơi đang diễn ra, không thể hủy hoặc rời phòng giữa chừng', 'SESSION_IN_PROGRESS', 409);
        }
        if ($liveSessSt === 'COMPLETED') {
            return Response::fail('Buổi chơi đã hoàn tất, không thể rời phòng', 'INVALID_ROOM_STATUS', 400);
        }

        if ($room['status'] === 'FORMING') {
            // Rời phòng trực tiếp khi phòng chưa chốt lịch
            $upStmt = $this->pdo->prepare('UPDATE `room_participants` SET `status` = \'LEFT\', `left_at` = NOW() WHERE `id` = :id');
            $upStmt->bindValue(':id', $partId, PDO::PARAM_INT);
            $upStmt->execute();
            \App\Shared\Services\RoomSeatHelper::saveUserSeats($this->pdo, $roomId, $userId, 0);

            // Nếu người rời phòng là Chủ phòng (Host), chuyển quyền Host cho thành viên tiếp theo
            if ((int) $room['creator_id'] === $userId) {
                $nextHostStmt = $this->pdo->prepare(
                    'SELECT `user_id` FROM `room_participants`
                     WHERE `game_room_id` = :room_id AND `user_id` != :uid
                       AND `status` IN (\'PENDING_DEPOSIT\', \'DEPOSITED\')
                     ORDER BY `joined_at` ASC, `id` ASC LIMIT 1'
                );
                $nextHostStmt->bindValue(':room_id', $roomId, PDO::PARAM_INT);
                $nextHostStmt->bindValue(':uid', $userId, PDO::PARAM_INT);
                $nextHostStmt->execute();
                $nextHostId = $nextHostStmt->fetchColumn();

                if ($nextHostId !== false) {
                    $newGuestSlots = max(0, (int) ($room['max_players'] ?? 6) - 1);
                    $upHost = $this->pdo->prepare(
                        'UPDATE `game_rooms`
                         SET `creator_id` = :next_uid,
                             `total_players` = 1,
                             `guest_slots` = :gslots,
                             `updated_at` = NOW()
                         WHERE `id` = :room_id'
                    );
                    $upHost->bindValue(':next_uid', (int) $nextHostId, PDO::PARAM_INT);
                    $upHost->bindValue(':gslots', $newGuestSlots, PDO::PARAM_INT);
                    $upHost->bindValue(':room_id', $roomId, PDO::PARAM_INT);
                    $upHost->execute();
                } else {
                    // Không còn thành viên nào trong phòng -> Hủy giải tán phòng, đồng thời thu hồi DM và đóng đề xuất lịch
                    $disbandStmt = $this->pdo->prepare('UPDATE `game_rooms` SET `status` = \'CANCELLED\', `cancel_reason` = \'Chủ phòng rời và không còn thành viên nào trong phòng\', `cancelled_at` = NOW(), `updated_at` = NOW() WHERE `id` = :room_id');
                    $disbandStmt->bindValue(':room_id', $roomId, PDO::PARAM_INT);
                    $disbandStmt->execute();
                    $this->pdo->prepare(
                        "UPDATE `dm_assignments` SET `status` = 'REVOKED', `reason` = 'Phòng giải tán do không còn thành viên', `revoked_at` = NOW(), `updated_at` = NOW()
                         WHERE `game_room_id` = :rid AND `status` IN ('PENDING', 'ACCEPTED')"
                    )->execute([':rid' => $roomId]);
                    $this->pdo->prepare(
                        "UPDATE `schedule_proposals` SET `status` = 'CANCELLED' WHERE `game_room_id` = :rid AND `status` = 'PROPOSED'"
                    )->execute([':rid' => $roomId]);
                }
            }

            return Response::success(null, 'Đã rời phòng chơi thành công');
        }

        // Nếu phòng đã chốt lịch/cọc: Mở cửa sổ tìm người thay thế (Replacement Window)
        $upStmt = $this->pdo->prepare('UPDATE `room_participants` SET `status` = \'LEAVE_REQUESTED\' WHERE `id` = :id');
        $upStmt->bindValue(':id', $partId, PDO::PARAM_INT);
        $upStmt->execute();

        // Tính replacement_deadline_at không vượt quá giờ bắt đầu Session (Quy tắc V16)
        $sessStmt = $this->pdo->prepare('SELECT `start_at` FROM `sessions` WHERE `game_room_id` = :room_id AND `status` = \'SCHEDULED\' LIMIT 1');
        $sessStmt->bindValue(':room_id', $roomId, PDO::PARAM_INT);
        $sessStmt->execute();
        $sessStart = $sessStmt->fetchColumn();

        $deadlineExpr = 'DATE_ADD(NOW(), INTERVAL 24 HOUR)';
        $sessParam = null;
        if ($sessStart !== false && $sessStart !== null) {
            $sessTs = strtotime((string) $sessStart);
            if ($sessTs < (time() + 24 * 3600)) {
                $deadlineExpr = ':sess_start';
                $sessParam = (string) $sessStart;
            }
        }

        $openRw = $this->pdo->prepare(
            "UPDATE `game_rooms`
             SET `replacement_opened_by` = :uid,
                 `replacement_reason` = 'Thành viên bận xin rút và tìm người thay thế',
                 `replacement_status` = 'OPEN',
                 `replacement_started_at` = NOW(),
                 `replacement_deadline_at` = {$deadlineExpr}
             WHERE `id` = :room_id"
        );
        $openRw->bindValue(':uid', $userId, PDO::PARAM_INT);
        $openRw->bindValue(':room_id', $roomId, PDO::PARAM_INT);
        if ($sessParam !== null) {
            $openRw->bindValue(':sess_start', $sessParam, PDO::PARAM_STR);
        }
        $openRw->execute();

        return Response::success([
            'replacement_status' => 'OPEN',
        ], 'Yêu cầu rút phòng đã được ghi nhận. Đã mở cửa sổ tuyển người thay thế trong 24 giờ.');
    }

    /**
     * POST /api/v1/rooms/{id}/kick
     * Chủ phòng (hoặc Admin) mời một thành viên rời phòng khi phòng đang ở trạng thái FORMING
     */
    public function kick(Request $request, string $id): Response
    {
        return Response::fail('Chức năng chủ phòng mời thành viên ra khỏi phòng không được áp dụng.', 'FEATURE_DISABLED', 403);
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

    /**
     * Tự động kiểm tra và chuyển trạng thái quá hạn ngay khi có người xem phòng (Lazy Expiration Check)
     * Đảm bảo hệ thống vận hành chuẩn xác ngay cả khi chưa có Cron job ngoài chạy.
     */
    protected function performLazyExpirationCheck(int $roomId): void
    {
        try {
            // 1. Kiểm tra quá hạn biểu quyết đề xuất lịch (12h)
            $expProp = $this->pdo->prepare(
                'UPDATE `schedule_proposals`
                 SET `status` = \'EXPIRED\'
                 WHERE `game_room_id` = :room_id
                   AND `status` = \'PROPOSED\'
                   AND `expires_at` IS NOT NULL
                   AND `expires_at` <= NOW()'
            );
            $expProp->bindValue(':room_id', $roomId, PDO::PARAM_INT);
            $expProp->execute();

            // 2. Kiểm tra quá hạn nộp cọc (2h) của từng người chơi
            $expParts = $this->pdo->prepare(
                'SELECT `id`, `user_id` FROM `room_participants`
                 WHERE `game_room_id` = :room_id
                   AND `status` = \'PENDING_DEPOSIT\'
                   AND `deposit_deadline_at` IS NOT NULL
                   AND `deposit_deadline_at` <= NOW()'
            );
            $expParts->bindValue(':room_id', $roomId, PDO::PARAM_INT);
            $expParts->execute();
            $expiredList = $expParts->fetchAll(PDO::FETCH_ASSOC);

            if (!empty($expiredList)) {
                foreach ($expiredList as $ep) {
                    $upEp = $this->pdo->prepare(
                        'UPDATE `room_participants`
                         SET `status` = \'CANCELLED_UNPAID\',
                             `cancelled_at` = NOW(),
                             `cancel_reason` = \'Quá hạn nộp tiền cọc (Lazy Expiration)\',
                             `updated_at` = NOW()
                         WHERE `id` = :id AND `status` = \'PENDING_DEPOSIT\''
                    );
                    $upEp->bindValue(':id', (int) $ep['id'], PDO::PARAM_INT);
                    $upEp->execute();
                }

                // Mở cửa sổ tìm người thay thế
                $upRoom = $this->pdo->prepare(
                    'UPDATE `game_rooms`
                     SET `replacement_status` = \'OPEN\',
                         `replacement_started_at` = NOW(),
                         `replacement_deadline_at` = DATE_ADD(NOW(), INTERVAL 24 HOUR),
                         `replacement_reason` = \'Có thành viên quá hạn đóng tiền cọc cần tìm người thay thế\',
                         `updated_at` = NOW()
                     WHERE `id` = :room_id AND `replacement_status` != \'OPEN\''
                );
                $upRoom->bindValue(':room_id', $roomId, PDO::PARAM_INT);
                $upRoom->execute();
            }

            // 3. Kiểm tra quá hạn gom đội hoặc quá giờ hẹn dự kiến nếu phòng FORMING (dùng RoomSeatHelper)
            $roomStmt = $this->pdo->prepare(
                'SELECT `creator_id`, `status`, `min_players`, `max_players`, `total_players`, `target_time_slot`, `formation_deadline_at`, `price_details`
                 FROM `game_rooms` WHERE `id` = :id'
            );
            $roomStmt->bindValue(':id', $roomId, PDO::PARAM_INT);
            $roomStmt->execute();
            $rData = $roomStmt->fetch(PDO::FETCH_ASSOC);

            if ($rData && $rData['status'] === 'FORMING') {
                $slotPassed = !empty($rData['target_time_slot'])
                    && strtotime((string) $rData['target_time_slot']) !== false
                    && strtotime((string) $rData['target_time_slot']) <= time();
                $deadlinePassed = !empty($rData['formation_deadline_at'])
                    && strtotime((string) $rData['formation_deadline_at']) <= time();

                $shouldCancel = false;
                $cancelReason = 'Quá hạn gom đủ người chơi';
                if ($slotPassed) {
                    $shouldCancel = true;
                    $cancelReason = 'Đã quá khung giờ dự kiến khi phòng vẫn đang ghép đội';
                } elseif ($deadlinePassed) {
                    $cntStmt = $this->pdo->prepare(
                        'SELECT `user_id` FROM `room_participants`
                         WHERE `game_room_id` = :id AND `status` IN (\'PENDING_DEPOSIT\', \'DEPOSITED\', \'LEAVE_REQUESTED\')'
                    );
                    $cntStmt->bindValue(':id', $roomId, PDO::PARAM_INT);
                    $cntStmt->execute();
                    $activeUids = array_map('intval', $cntStmt->fetchAll(PDO::FETCH_COLUMN));
                    $occupiedSeats = (int) \App\Shared\Services\RoomSeatHelper::computeSeats($rData, $activeUids)['occupied_seats'];

                    if ($occupiedSeats < (int) $rData['min_players']) {
                        $shouldCancel = true;
                    }
                }

                if ($shouldCancel) {
                    $upExp = $this->pdo->prepare(
                        'UPDATE `game_rooms`
                         SET `status` = \'CANCELLED\', `cancelled_at` = NOW(), `cancel_reason` = :reason, `updated_at` = NOW()
                         WHERE `id` = :id AND `status` = \'FORMING\''
                    );
                    $upExp->bindValue(':reason', $cancelReason, PDO::PARAM_STR);
                    $upExp->bindValue(':id', $roomId, PDO::PARAM_INT);
                    $upExp->execute();
                    $this->pdo->prepare(
                        "UPDATE `dm_assignments` SET `status` = 'REVOKED', `reason` = :reason, `revoked_at` = NOW(), `updated_at` = NOW()
                         WHERE `game_room_id` = :id AND `status` IN ('PENDING', 'ACCEPTED')"
                    )->execute([':reason' => $cancelReason, ':id' => $roomId]);
                    $this->pdo->prepare(
                        "UPDATE `schedule_proposals` SET `status` = 'CANCELLED' WHERE `game_room_id` = :id AND `status` = 'PROPOSED'"
                    )->execute([':id' => $roomId]);
                }
            }
        } catch (\Throwable $e) {
            // Lazy check never breaks primary read flow
        }
    }

    /**
     * Tự động đóng các phòng FORMING đã qua khung giờ dự kiến (target_time_slot <= NOW()) khi tải Sảnh chờ.
     */
    protected function expirePastFormingRooms(): void
    {
        try {
            $stmt = $this->pdo->query(
                "SELECT `id`, `target_time_slot` FROM `game_rooms`
                 WHERE `status` = 'FORMING' AND `target_time_slot` IS NOT NULL AND TRIM(`target_time_slot`) != ''"
            );
            $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            $now = time();
            foreach ($rows as $row) {
                $ts = strtotime((string) $row['target_time_slot']);
                if ($ts !== false && $ts <= $now) {
                    $rid = (int) $row['id'];
                    $reason = 'Đã quá khung giờ dự kiến khi phòng vẫn đang ghép đội';
                    $this->pdo->prepare(
                        "UPDATE `game_rooms` SET `status` = 'CANCELLED', `cancelled_at` = NOW(), `cancel_reason` = :reason, `updated_at` = NOW()
                         WHERE `id` = :rid AND `status` = 'FORMING'"
                    )->execute([':reason' => $reason, ':rid' => $rid]);
                    $this->pdo->prepare(
                        "UPDATE `dm_assignments` SET `status` = 'REVOKED', `reason` = :reason, `revoked_at` = NOW(), `updated_at` = NOW()
                         WHERE `game_room_id` = :rid AND `status` IN ('PENDING', 'ACCEPTED')"
                    )->execute([':reason' => $reason, ':rid' => $rid]);
                    $this->pdo->prepare(
                        "UPDATE `schedule_proposals` SET `status` = 'CANCELLED' WHERE `game_room_id` = :rid AND `status` = 'PROPOSED'"
                    )->execute([':rid' => $rid]);
                }
            }
        } catch (\Throwable) {
            // Không gián đoạn luồng đọc sảnh
        }
    }

    /**
     * Xác định khung giờ [startTs, endTs] của một phòng chơi (sessions -> schedule_proposals -> target_time_slot).
     *
     * @param array<string, mixed> $room
     * @return array{0: int, 1: int}|null
     */
    protected function resolveRoomTimeWindow(int $roomId, array $room): ?array
    {
        $durStmt = $this->pdo->prepare('SELECT COALESCE(`duration_minutes`, 210) FROM `games` WHERE `id` = :gid LIMIT 1');
        $durStmt->execute([':gid' => (int) ($room['game_id'] ?? 0)]);
        $durMins = max(60, (int) ($durStmt->fetchColumn() ?: 210));

        $sStmt = $this->pdo->prepare(
            "SELECT `start_at`, `end_at` FROM `sessions`
             WHERE `game_room_id` = :rid AND `status` IN ('SCHEDULED', 'IN_PROGRESS')
             ORDER BY `id` DESC LIMIT 1"
        );
        $sStmt->execute([':rid' => $roomId]);
        $sess = $sStmt->fetch(PDO::FETCH_ASSOC);
        if ($sess !== false && !empty($sess['start_at']) && strtotime((string) $sess['start_at']) !== false) {
            $s = strtotime((string) $sess['start_at']);
            $e = !empty($sess['end_at']) && strtotime((string) $sess['end_at']) !== false
                ? strtotime((string) $sess['end_at'])
                : ($s + $durMins * 60);
            return [$s, max($e, $s + 60)];
        }

        $pStmt = $this->pdo->prepare(
            "SELECT `proposed_start_at`, `proposed_end_at` FROM `schedule_proposals`
             WHERE `game_room_id` = :rid AND `status` IN ('PROPOSED', 'CONFIRMED')
             ORDER BY `id` DESC LIMIT 1"
        );
        $pStmt->execute([':rid' => $roomId]);
        $prop = $pStmt->fetch(PDO::FETCH_ASSOC);
        if ($prop !== false && !empty($prop['proposed_start_at']) && strtotime((string) $prop['proposed_start_at']) !== false) {
            $s = strtotime((string) $prop['proposed_start_at']);
            $e = !empty($prop['proposed_end_at']) && strtotime((string) $prop['proposed_end_at']) !== false
                ? strtotime((string) $prop['proposed_end_at'])
                : ($s + $durMins * 60);
            return [$s, max($e, $s + 60)];
        }

        if (!empty($room['target_time_slot'])) {
            $s = strtotime((string) $room['target_time_slot']);
            if ($s !== false) {
                return [$s, $s + $durMins * 60];
            }
        }

        return null;
    }

    /**
     * Tìm phòng chơi khác mà người chơi đang tham gia bị trùng khung giờ [winStart, winEnd].
     */
    protected function findPlayerScheduleConflict(int $userId, int $winStart, int $winEnd, int $excludeRoomId): ?int
    {
        $stmt = $this->pdo->prepare(
            "SELECT gr.`id`, gr.`target_time_slot`, COALESCE(g.`duration_minutes`, 210) AS `duration_minutes`,
                    (SELECT s.`start_at` FROM `sessions` s WHERE s.`game_room_id` = gr.`id` AND s.`status` IN ('SCHEDULED', 'IN_PROGRESS') ORDER BY s.`id` DESC LIMIT 1) AS `sess_start`,
                    (SELECT s.`end_at` FROM `sessions` s WHERE s.`game_room_id` = gr.`id` AND s.`status` IN ('SCHEDULED', 'IN_PROGRESS') ORDER BY s.`id` DESC LIMIT 1) AS `sess_end`,
                    (SELECT sp.`proposed_start_at` FROM `schedule_proposals` sp WHERE sp.`game_room_id` = gr.`id` AND sp.`status` IN ('PROPOSED', 'CONFIRMED') ORDER BY sp.`id` DESC LIMIT 1) AS `prop_start`,
                    (SELECT sp.`proposed_end_at` FROM `schedule_proposals` sp WHERE sp.`game_room_id` = gr.`id` AND sp.`status` IN ('PROPOSED', 'CONFIRMED') ORDER BY sp.`id` DESC LIMIT 1) AS `prop_end`
             FROM `room_participants` rp
             INNER JOIN `game_rooms` gr ON gr.`id` = rp.`game_room_id`
             INNER JOIN `games` g ON g.`id` = gr.`game_id`
             WHERE rp.`user_id` = :uid
               AND rp.`status` IN ('PENDING_DEPOSIT', 'DEPOSITED')
               AND gr.`id` != :ex_rid
               AND gr.`status` NOT IN ('CANCELLED', 'COMPLETED', 'EXPIRED')"
        );
        $stmt->execute([':uid' => $userId, ':ex_rid' => $excludeRoomId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $durMins = max(60, (int) ($row['duration_minutes'] ?? 210));
            $os = false;
            $oe = false;
            if (!empty($row['sess_start']) && strtotime((string) $row['sess_start']) !== false) {
                $os = strtotime((string) $row['sess_start']);
                $oe = !empty($row['sess_end']) && strtotime((string) $row['sess_end']) !== false
                    ? strtotime((string) $row['sess_end'])
                    : ($os + $durMins * 60);
            } elseif (!empty($row['prop_start']) && strtotime((string) $row['prop_start']) !== false) {
                $os = strtotime((string) $row['prop_start']);
                $oe = !empty($row['prop_end']) && strtotime((string) $row['prop_end']) !== false
                    ? strtotime((string) $row['prop_end'])
                    : ($os + $durMins * 60);
            } elseif (!empty($row['target_time_slot']) && strtotime((string) $row['target_time_slot']) !== false) {
                $os = strtotime((string) $row['target_time_slot']);
                $oe = $os + $durMins * 60;
            }
            if ($os !== false && $oe !== false && $winStart < $oe && $winEnd > $os) {
                return (int) $row['id'];
            }
        }

        return null;
    }
}
