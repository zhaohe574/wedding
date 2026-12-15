<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\model\order\Order;
use app\common\model\wedding\OrderCeremonyProgram;
use app\common\model\wedding\OrderMaterialProp;
use app\common\model\wedding\OrderWeddingWorkspace;
use think\facade\Db;

/**
 * V11 第三期：结构化婚礼档案 SSOT、双人分版本回执（确认函/仪式终版）、三合一统一任务与多单合并冲突引擎。
 */
class WeddingDeliveryService
{
    public const DOC_CONFIRM_LETTER = 'confirm_letter';
    public const DOC_CEREMONY_PROGRAM = 'ceremony_program';

    public const RECEIPT_STATUS_LABELS = [
        'not_sent' => '未发送',
        'sent' => '已发送',
        'external_sent' => '已转发待查收',
        'viewed' => '已查看',
        'confirmed' => '已确认',
        'verbal_confirmed' => '口头已确认',
        'emergency_execute' => '应急执行·待补确认',
        'superseded' => '已被新版本替代',
    ];

    /**
     * 解析订单对应的有效婚礼 ID（无则自动补建非商单婚礼）。
     */
    public static function resolveWeddingIdForOrder(int $orderId): int
    {
        if ($orderId <= 0) {
            return 0;
        }
        $linked = (int)Db::name('wedding_order')
            ->where('order_id', $orderId)
            ->where('link_status', 1)
            ->value('wedding_id');
        if ($linked > 0) {
            return $linked;
        }
        $order = Order::find($orderId);
        if (!$order || !WeddingAccessService::isWeddingEligibleOrder($order)) {
            return 0;
        }
        $ensured = WeddingAccessService::ensureWeddingForOrder($order);
        return (int)($ensured['id'] ?? 0);
    }

    /**
     * 读取或初始化结构化婚礼共同档案 SSOT（la_wedding_profile）。
     */
    public static function getProfile(int $weddingId): array
    {
        if ($weddingId <= 0) {
            return [];
        }
        $row = Db::name('wedding_profile')->where('wedding_id', $weddingId)->find();
        if (!$row) {
            $wedding = Db::name('wedding')->where('id', $weddingId)->find();
            if (!$wedding) {
                return [];
            }
            $ws = self::findPrimaryWorkspaceForWedding($weddingId);
            $now = time();
            $seed = [
                'wedding_id' => $weddingId,
                'groom_name' => (string)($ws['groom_name'] ?? ''),
                'groom_pinyin' => (string)($ws['groom_pinyin'] ?? ''),
                'bride_name' => (string)($ws['bride_name'] ?? ''),
                'bride_pinyin' => (string)($ws['bride_pinyin'] ?? ''),
                'groom_parents' => (string)($ws['groom_parents'] ?? ''),
                'bride_parents' => (string)($ws['bride_parents'] ?? ''),
                'venue_name' => (string)($wedding['venue_name'] ?? ''),
                'venue_hall' => '',
                'venue_address' => '',
                'taboo_alerts_json' => (string)($ws['taboo_alerts_json'] ?? '[]'),
                'ceremony_notes' => '',
                'profile_version' => 1,
                'last_updated_by_type' => 'system',
                'last_updated_by_id' => 0,
                'create_time' => $now,
                'update_time' => $now,
            ];
            Db::name('wedding_profile')->insert($seed);
            $row = Db::name('wedding_profile')->where('wedding_id', $weddingId)->find();
        }
        return self::formatProfile($row ?: []);
    }

    /**
     * 更新结构化婚礼档案 SSOT，并同步回所有关联主舱与婚礼主表（乐观锁防并发覆盖）。
     */
    public static function saveProfile(
        int $weddingId,
        array $fields,
        string $operatorType,
        int $operatorId,
        ?int $expectedVersion = null
    ): array {
        if ($weddingId <= 0) {
            throw new \RuntimeException('婚礼档案不存在');
        }
        self::getProfile($weddingId);

        return Db::transaction(static function () use ($weddingId, $fields, $operatorType, $operatorId, $expectedVersion): array {
            $row = Db::name('wedding_profile')->where('wedding_id', $weddingId)->lock(true)->find();
            if (!$row) {
                throw new \RuntimeException('婚礼档案不存在');
            }
            $curVer = (int)$row['profile_version'];
            if ($expectedVersion !== null && $expectedVersion > 0 && $expectedVersion !== $curVer) {
                throw new \RuntimeException('共同婚礼档案已被另一半更新（版本 V' . $curVer . '），请刷新核对后再保存');
            }

            $updates = [];
            $strKeys = [
                'groom_name', 'groom_pinyin', 'bride_name', 'bride_pinyin',
                'groom_parents', 'bride_parents', 'venue_name', 'venue_hall',
                'venue_address', 'ceremony_notes',
            ];
            foreach ($strKeys as $k) {
                if (array_key_exists($k, $fields)) {
                    $updates[$k] = trim((string)$fields[$k]);
                }
            }
            if (array_key_exists('taboo_alerts', $fields)) {
                $taboos = is_array($fields['taboo_alerts'])
                    ? array_values(array_filter(array_map(static fn ($x) => trim((string)$x), $fields['taboo_alerts'])))
                    : [];
                $updates['taboo_alerts_json'] = json_encode($taboos, JSON_UNESCAPED_UNICODE);
            }

            if (empty($updates)) {
                return self::formatProfile($row);
            }

            $now = time();
            $updates['profile_version'] = $curVer + 1;
            $updates['last_updated_by_type'] = $operatorType;
            $updates['last_updated_by_id'] = $operatorId;
            $updates['update_time'] = $now;
            Db::name('wedding_profile')->where('id', (int)$row['id'])->update($updates);

            if (!empty($updates['venue_name'])) {
                Db::name('wedding')->where('id', $weddingId)->update([
                    'venue_name' => $updates['venue_name'],
                    'update_time' => $now,
                ]);
            }

            // 同步至关联的所有订单主舱（同一份 SSOT，消除重复录入）
            $wsSync = [];
            foreach (['groom_name', 'groom_pinyin', 'bride_name', 'bride_pinyin', 'groom_parents', 'bride_parents', 'taboo_alerts_json'] as $wk) {
                if (array_key_exists($wk, $updates)) {
                    $wsSync[$wk] = $updates[$wk];
                }
            }
            if (!empty($wsSync)) {
                $wsSync['update_time'] = $now;
                $orderIds = Db::name('wedding_order')
                    ->where('wedding_id', $weddingId)
                    ->where('link_status', 1)
                    ->column('order_id');
                if (!empty($orderIds)) {
                    Db::name('order_wedding_workspace')
                        ->whereIn('order_id', array_map('intval', $orderIds))
                        ->update($wsSync);
                }
            }

            $fresh = Db::name('wedding_profile')->where('id', (int)$row['id'])->find();
            return self::formatProfile($fresh ?: $row);
        });
    }

    /**
     * 读取婚礼对应的主执行主舱（优先 wedding.primary_workspace_id，兼容单单映射）。
     */
    public static function findPrimaryWorkspaceForWedding(int $weddingId): ?array
    {
        if ($weddingId <= 0) {
            return null;
        }
        $primaryWsId = (int)Db::name('wedding')->where('id', $weddingId)->value('primary_workspace_id');
        if ($primaryWsId > 0) {
            $ws = Db::name('order_wedding_workspace')->where('id', $primaryWsId)->whereNull('delete_time')->find();
            if ($ws) {
                return $ws;
            }
        }
        $orderIds = Db::name('wedding_order')
            ->where('wedding_id', $weddingId)
            ->where('link_status', 1)
            ->column('order_id');
        if (empty($orderIds)) {
            return null;
        }
        return Db::name('order_wedding_workspace')
            ->whereIn('order_id', array_map('intval', $orderIds))
            ->whereNull('delete_time')
            ->order('confirmed_version', 'desc')
            ->order('id', 'asc')
            ->find() ?: null;
    }

    /**
     * 双人分版本回执汇总（P0-05 确认函 + P0-07 / 8.4 / 11.2 仪式终版共用引擎）。
     */
    public static function buildDualReceiptSummary(
        string $docType,
        int $docId,
        int $versionNo,
        string $snapshotHash,
        int $orderId,
        int $viewerUserId = 0,
        bool $isLocked = false,
        string $wsSignMode = 'online',
        bool $emergencyExecute = false,
        string $emergencyRemark = ''
    ): array {
        $weddingId = self::resolveWeddingIdForOrder($orderId);
        $seats = self::getActiveCoupleSeats($weddingId);
        $isDualWedding = !empty($seats['groom']) && !empty($seats['bride']);
        $requiresDualSign = $docType === self::DOC_CEREMONY_PROGRAM && $isDualWedding;

        $rows = Db::name('wedding_document_receipt')
            ->where('doc_type', $docType)
            ->where('doc_id', $docId)
            ->order('version_no', 'desc')
            ->order('id', 'desc')
            ->select()
            ->toArray();

        $currentRows = [];
        $historyRows = [];
        foreach ($rows as $r) {
            $formatted = self::formatReceiptRow($r);
            $sameVer = (int)$r['version_no'] === $versionNo
                && ($snapshotHash === '' || (string)$r['snapshot_hash'] === '' || (string)$r['snapshot_hash'] === $snapshotHash);
            if ($sameVer && (string)$r['receipt_status'] !== 'superseded') {
                $currentRows[] = $formatted;
            } else {
                $formatted['is_historical'] = true;
                $historyRows[] = $formatted;
            }
        }

        $pickBySeat = static function (string $role) use ($currentRows): ?array {
            foreach ($currentRows as $item) {
                if ((string)$item['seat_role'] === $role) {
                    return $item;
                }
            }
            return null;
        };

        $groomReceipt = $pickBySeat('groom');
        $brideReceipt = $pickBySeat('bride');
        $soloReceipt = $pickBySeat('solo');

        // 解析当前查看者席位
        $mySeatRole = 'solo';
        if ($viewerUserId > 0) {
            if (!empty($seats['groom']) && (int)$seats['groom']['user_id'] === $viewerUserId) {
                $mySeatRole = 'groom';
            } elseif (!empty($seats['bride']) && (int)$seats['bride']['user_id'] === $viewerUserId) {
                $mySeatRole = 'bride';
            } elseif (!empty($seats['solo']) && (int)$seats['solo']['user_id'] === $viewerUserId) {
                $mySeatRole = 'solo';
            }
        }

        $myReceipt = $mySeatRole === 'groom' ? $groomReceipt : ($mySeatRole === 'bride' ? $brideReceipt : $soloReceipt);
        $myStatus = $myReceipt ? (string)$myReceipt['receipt_status'] : 'not_sent';

        // 11.2 单人锁版后新增伴侣：原版有效不撤销，但对未确认方展示补确认要求
        $groomConfirmed = self::isConfirmedStatus((string)($groomReceipt['receipt_status'] ?? ''));
        $brideConfirmed = self::isConfirmedStatus((string)($brideReceipt['receipt_status'] ?? ''));
        $supplementalRequired = false;
        if ($docType === self::DOC_CEREMONY_PROGRAM && $isDualWedding && ($isLocked || $emergencyExecute)) {
            if (!$groomConfirmed || !$brideConfirmed) {
                $supplementalRequired = true;
            }
        }

        $canConfirmNow = false;
        if ($viewerUserId > 0 && $versionNo > 0) {
            $access = WeddingAccessService::canAccessOrder($viewerUserId, $orderId);
            if (!empty($access['can_edit_prep']) && !self::isConfirmedStatus($myStatus)) {
                if ($docType === self::DOC_CONFIRM_LETTER) {
                    $canConfirmNow = true;
                } elseif (!$isLocked || $supplementalRequired || $emergencyExecute) {
                    $canConfirmNow = true;
                }
            }
        }

        return [
            'doc_type' => $docType,
            'doc_id' => $docId,
            'version_no' => $versionNo,
            'snapshot_hash' => $snapshotHash,
            'is_dual_wedding' => $isDualWedding,
            'requires_dual_sign' => $requiresDualSign,
            'is_locked' => $isLocked,
            'sign_mode' => $wsSignMode ?: 'online',
            'emergency_execute' => $emergencyExecute,
            'emergency_remark' => $emergencyRemark,
            'supplemental_confirm_required' => $supplementalRequired,
            'my_seat_role' => $mySeatRole,
            'my_receipt_status' => $myStatus,
            'can_confirm_now' => $canConfirmNow,
            'groom_receipt' => $groomReceipt,
            'bride_receipt' => $brideReceipt,
            'solo_receipt' => $soloReceipt,
            'history_receipts' => array_slice($historyRows, 0, 20),
        ];
    }

    /**
     * 标记文档已发送 / 外部转发，并将旧版本未完成回执标记为已被替代（保留历史已确认快照）。
     */
    public static function markDocumentSent(
        string $docType,
        int $docId,
        int $versionNo,
        string $snapshotHash,
        int $orderId,
        string $status = 'sent',
        int $operatorStaffId = 0,
        string $remark = ''
    ): void {
        if ($docId <= 0 || $versionNo <= 0 || $orderId <= 0) {
            return;
        }
        $now = time();
        $weddingId = self::resolveWeddingIdForOrder($orderId);

        // 旧版本未确认回执标为 superseded，已确认历史回执永久保留
        Db::name('wedding_document_receipt')
            ->where('doc_type', $docType)
            ->where('doc_id', $docId)
            ->where('version_no', '<', $versionNo)
            ->whereIn('receipt_status', ['sent', 'external_sent', 'viewed'])
            ->update([
                'receipt_status' => 'superseded',
                'update_time' => $now,
            ]);

        $seats = self::getActiveCoupleSeats($weddingId);
        $targets = [];
        if (!empty($seats['groom'])) {
            $targets['groom'] = $seats['groom'];
        }
        if (!empty($seats['bride'])) {
            $targets['bride'] = $seats['bride'];
        }
        if (empty($targets)) {
            $orderUserId = (int)Order::where('id', $orderId)->value('user_id');
            $targets['solo'] = ['user_id' => $orderUserId, 'display_name' => ''];
        }

        foreach ($targets as $role => $seat) {
            $existing = Db::name('wedding_document_receipt')
                ->where('doc_type', $docType)
                ->where('doc_id', $docId)
                ->where('version_no', $versionNo)
                ->where('seat_role', $role)
                ->find();
            if ($existing) {
                continue;
            }
            Db::name('wedding_document_receipt')->insert([
                'wedding_id' => $weddingId,
                'order_id' => $orderId,
                'doc_type' => $docType,
                'doc_id' => $docId,
                'version_no' => $versionNo,
                'snapshot_hash' => $snapshotHash,
                'seat_role' => $role,
                'user_id' => (int)($seat['user_id'] ?? 0),
                'signer_name' => (string)($seat['display_name'] ?? ''),
                'receipt_status' => in_array($status, ['sent', 'external_sent'], true) ? $status : 'sent',
                'sign_mode' => 'online',
                'operator_staff_id' => $operatorStaffId,
                'remark' => $remark,
                'viewed_time' => 0,
                'confirmed_time' => 0,
                'create_time' => $now,
                'update_time' => $now,
            ]);
        }
    }

    /**
     * 记录查看回执（sent/external_sent -> viewed）。
     */
    public static function markDocumentViewed(
        string $docType,
        int $docId,
        int $versionNo,
        string $snapshotHash,
        int $orderId,
        int $userId
    ): void {
        if ($userId <= 0 || $docId <= 0 || $versionNo <= 0) {
            return;
        }
        $weddingId = self::resolveWeddingIdForOrder($orderId);
        $seatRole = self::resolveUserSeatRole($weddingId, $userId);
        $now = time();
        $row = Db::name('wedding_document_receipt')
            ->where('doc_type', $docType)
            ->where('doc_id', $docId)
            ->where('version_no', $versionNo)
            ->where('seat_role', $seatRole)
            ->find();
        if ($row) {
            if (in_array((string)$row['receipt_status'], ['sent', 'external_sent'], true)) {
                Db::name('wedding_document_receipt')->where('id', (int)$row['id'])->update([
                    'receipt_status' => 'viewed',
                    'user_id' => $userId,
                    'viewed_time' => (int)$row['viewed_time'] > 0 ? (int)$row['viewed_time'] : $now,
                    'update_time' => $now,
                ]);
            }
            return;
        }
        Db::name('wedding_document_receipt')->insert([
            'wedding_id' => $weddingId,
            'order_id' => $orderId,
            'doc_type' => $docType,
            'doc_id' => $docId,
            'version_no' => $versionNo,
            'snapshot_hash' => $snapshotHash,
            'seat_role' => $seatRole,
            'user_id' => $userId,
            'signer_name' => self::resolveUserDisplayName($weddingId, $userId),
            'receipt_status' => 'viewed',
            'sign_mode' => 'online',
            'operator_staff_id' => 0,
            'remark' => '',
            'viewed_time' => $now,
            'confirmed_time' => 0,
            'create_time' => $now,
            'update_time' => $now,
        ]);
    }

    /**
     * 在线本人记名确认（P0-05 确认函 / P0-07 & 11.2 仪式终版）。
     * 返回 ['receipt' => ..., 'all_confirmed' => bool, 'is_dual_wedding' => bool, 'partner_user_id' => int]。
     */
    public static function confirmDocumentOnline(
        string $docType,
        int $docId,
        int $versionNo,
        string $snapshotHash,
        int $orderId,
        int $userId,
        string $signerName = ''
    ): array {
        if ($userId <= 0) {
            throw new \RuntimeException('请先登录后再本人确认');
        }
        $access = WeddingAccessService::canAccessOrder($userId, $orderId);
        if (!$access['allowed'] || !$access['can_edit_prep']) {
            throw new \RuntimeException('当前账号无权确认该文档');
        }
        $weddingId = self::resolveWeddingIdForOrder($orderId);
        $seats = self::getActiveCoupleSeats($weddingId);
        $isDual = !empty($seats['groom']) && !empty($seats['bride']);
        $seatRole = self::resolveUserSeatRole($weddingId, $userId);
        $displayName = trim($signerName) !== '' ? trim($signerName) : self::resolveUserDisplayName($weddingId, $userId);
        $now = time();

        $existing = Db::name('wedding_document_receipt')
            ->where('doc_type', $docType)
            ->where('doc_id', $docId)
            ->where('version_no', $versionNo)
            ->where('seat_role', $seatRole)
            ->lock(true)
            ->find();

        if ($existing && (string)$existing['snapshot_hash'] !== '' && $snapshotHash !== '' && (string)$existing['snapshot_hash'] !== $snapshotHash) {
            throw new \RuntimeException('版本内容已更新，请刷新核对最新内容后再确认');
        }

        if ($existing) {
            Db::name('wedding_document_receipt')->where('id', (int)$existing['id'])->update([
                'user_id' => $userId,
                'signer_name' => $displayName,
                'snapshot_hash' => $snapshotHash !== '' ? $snapshotHash : (string)$existing['snapshot_hash'],
                'receipt_status' => 'confirmed',
                'sign_mode' => 'online',
                'viewed_time' => (int)$existing['viewed_time'] > 0 ? (int)$existing['viewed_time'] : $now,
                'confirmed_time' => $now,
                'update_time' => $now,
            ]);
            $receiptId = (int)$existing['id'];
        } else {
            $receiptId = (int)Db::name('wedding_document_receipt')->insertGetId([
                'wedding_id' => $weddingId,
                'order_id' => $orderId,
                'doc_type' => $docType,
                'doc_id' => $docId,
                'version_no' => $versionNo,
                'snapshot_hash' => $snapshotHash,
                'seat_role' => $seatRole,
                'user_id' => $userId,
                'signer_name' => $displayName,
                'receipt_status' => 'confirmed',
                'sign_mode' => 'online',
                'operator_staff_id' => 0,
                'remark' => '',
                'viewed_time' => $now,
                'confirmed_time' => $now,
                'create_time' => $now,
                'update_time' => $now,
            ]);
        }

        // 检查是否同版本同哈希双方均已确认
        $sameVersionRows = Db::name('wedding_document_receipt')
            ->where('doc_type', $docType)
            ->where('doc_id', $docId)
            ->where('version_no', $versionNo)
            ->select()
            ->toArray();

        $groomOk = false;
        $brideOk = false;
        foreach ($sameVersionRows as $r) {
            $hashOk = $snapshotHash === '' || (string)$r['snapshot_hash'] === '' || (string)$r['snapshot_hash'] === $snapshotHash;
            if (!$hashOk || !self::isConfirmedStatus((string)$r['receipt_status'])) {
                continue;
            }
            if ((string)$r['seat_role'] === 'groom') {
                $groomOk = true;
            }
            if ((string)$r['seat_role'] === 'bride') {
                $brideOk = true;
            }
        }

        $allConfirmed = $isDual ? ($groomOk && $brideOk) : true;
        $partnerUserId = (int)($access['partner_user_id'] ?? 0);

        $receiptRow = Db::name('wedding_document_receipt')->where('id', $receiptId)->find();
        return [
            'receipt' => self::formatReceiptRow($receiptRow ?: []),
            'all_confirmed' => $allConfirmed,
            'is_dual_wedding' => $isDual,
            'partner_user_id' => $partnerUserId,
            'seat_role' => $seatRole,
            'signer_name' => $displayName,
        ];
    }

    /**
     * 8.4 如实登记双人口头确认（与在线双签分开记录，不伪造在线回执）。
     */
    public static function recordVerbalDualConfirm(
        int $orderId,
        int $expectedVersionNo,
        string $remark,
        int $operatorStaffId,
        int $operatorAdminId = 0
    ): array {
        $note = trim($remark);
        if ($note === '') {
            throw new \RuntimeException('登记双人口头确认时必须填写沟通记录与时间说明');
        }
        $ws = OrderWeddingWorkspace::where('order_id', $orderId)->find();
        if (!$ws) {
            throw new \RuntimeException('婚礼协同主舱不存在');
        }
        $program = OrderCeremonyProgram::where('workspace_id', (int)$ws->id)
            ->where('version_no', $expectedVersionNo)
            ->find();
        if (!$program) {
            throw new \RuntimeException('仪式方案版本不存在');
        }
        $acts = OrderCeremonyProgram::decodeArray($program->acts_json);
        $hash = OrderCeremonyProgram::computeContentHash($acts);
        $weddingId = self::resolveWeddingIdForOrder($orderId);
        $seats = self::getActiveCoupleSeats($weddingId);
        $now = time();

        return Db::transaction(static function () use ($ws, $program, $expectedVersionNo, $hash, $weddingId, $orderId, $seats, $note, $operatorStaffId, $operatorAdminId, $now): array {
            $roles = (!empty($seats['groom']) && !empty($seats['bride'])) ? ['groom', 'bride'] : ['solo'];
            foreach ($roles as $role) {
                $existing = Db::name('wedding_document_receipt')
                    ->where('doc_type', self::DOC_CEREMONY_PROGRAM)
                    ->where('doc_id', (int)$ws->id)
                    ->where('version_no', $expectedVersionNo)
                    ->where('seat_role', $role)
                    ->find();
                // 已经在线确认的回执不可被口头登记覆盖
                if ($existing && (string)$existing['receipt_status'] === 'confirmed') {
                    continue;
                }
                $data = [
                    'wedding_id' => $weddingId,
                    'order_id' => $orderId,
                    'doc_type' => self::DOC_CEREMONY_PROGRAM,
                    'doc_id' => (int)$ws->id,
                    'version_no' => $expectedVersionNo,
                    'snapshot_hash' => $hash,
                    'seat_role' => $role,
                    'user_id' => (int)($seats[$role]['user_id'] ?? 0),
                    'signer_name' => (string)($seats[$role]['display_name'] ?? ''),
                    'receipt_status' => 'verbal_confirmed',
                    'sign_mode' => 'verbal_staff_log',
                    'operator_staff_id' => $operatorStaffId,
                    'remark' => $note,
                    'confirmed_time' => $now,
                    'update_time' => $now,
                ];
                if ($existing) {
                    Db::name('wedding_document_receipt')->where('id', (int)$existing['id'])->update($data);
                } else {
                    $data['viewed_time'] = 0;
                    $data['create_time'] = $now;
                    Db::name('wedding_document_receipt')->insert($data);
                }
            }

            OrderCeremonyProgram::where('id', (int)$program->id)->update([
                'is_locked_snapshot' => 1,
                'update_time' => $now,
            ]);
            $updates = [
                'wedding_id' => $weddingId,
                'ceremony_status' => OrderWeddingWorkspace::CEREMONY_CONFIRMED,
                'confirmed_version' => $expectedVersionNo,
                'confirmed_at' => $now,
                'confirmed_by_name' => '双人口头确认（负责人登记）',
                'sign_mode' => 'verbal_staff_log',
                'emergency_execute' => 0,
                'update_time' => $now,
            ];
            if (OrderWeddingWorkspace::hasVersionPointerColumns()) {
                $updates['published_version'] = $expectedVersionNo;
                $updates['live_version'] = $expectedVersionNo;
            }
            OrderWeddingWorkspace::where('id', (int)$ws->id)->update($updates);
            OrderWeddingWorkspace::bumpRevision((int)$ws->id, 'program_rev');

            WeddingRelationService::logAudit(
                $weddingId,
                $orderId,
                'ceremony_program',
                (int)$ws->id,
                'record_verbal_dual_confirm',
                $operatorAdminId > 0 ? 'admin' : 'staff',
                $operatorAdminId > 0 ? $operatorAdminId : $operatorStaffId,
                [],
                ['version_no' => $expectedVersionNo, 'sign_mode' => 'verbal_staff_log'],
                $note
            );

            return self::buildDualReceiptSummary(
                self::DOC_CEREMONY_PROGRAM,
                (int)$ws->id,
                $expectedVersionNo,
                $hash,
                $orderId,
                0,
                true,
                'verbal_staff_log',
                false,
                ''
            );
        });
    }

    /**
     * 8.4 登记「应急执行·待补确认」（允许现场推进执行，但仍保留缺失方的待补确认状态，绝不伪造双签完成）。
     */
    public static function recordEmergencyExecute(
        int $orderId,
        int $expectedVersionNo,
        string $remark,
        int $operatorStaffId,
        int $operatorAdminId = 0
    ): array {
        $note = trim($remark);
        if ($note === '') {
            throw new \RuntimeException('登记应急执行时必须说明现场紧急情况与联系人核实记录');
        }
        $ws = OrderWeddingWorkspace::where('order_id', $orderId)->find();
        if (!$ws) {
            throw new \RuntimeException('婚礼协同主舱不存在');
        }
        $program = OrderCeremonyProgram::where('workspace_id', (int)$ws->id)
            ->where('version_no', $expectedVersionNo)
            ->find();
        if (!$program) {
            throw new \RuntimeException('仪式方案版本不存在');
        }
        $acts = OrderCeremonyProgram::decodeArray($program->acts_json);
        $hash = OrderCeremonyProgram::computeContentHash($acts);
        $weddingId = self::resolveWeddingIdForOrder($orderId);
        $seats = self::getActiveCoupleSeats($weddingId);
        $now = time();

        return Db::transaction(static function () use ($ws, $expectedVersionNo, $hash, $weddingId, $orderId, $seats, $note, $operatorStaffId, $operatorAdminId, $now): array {
            $roles = (!empty($seats['groom']) && !empty($seats['bride'])) ? ['groom', 'bride'] : ['solo'];
            foreach ($roles as $role) {
                $existing = Db::name('wedding_document_receipt')
                    ->where('doc_type', self::DOC_CEREMONY_PROGRAM)
                    ->where('doc_id', (int)$ws->id)
                    ->where('version_no', $expectedVersionNo)
                    ->where('seat_role', $role)
                    ->find();
                if ($existing && self::isConfirmedStatus((string)$existing['receipt_status'])) {
                    continue;
                }
                $data = [
                    'wedding_id' => $weddingId,
                    'order_id' => $orderId,
                    'doc_type' => self::DOC_CEREMONY_PROGRAM,
                    'doc_id' => (int)$ws->id,
                    'version_no' => $expectedVersionNo,
                    'snapshot_hash' => $hash,
                    'seat_role' => $role,
                    'user_id' => (int)($seats[$role]['user_id'] ?? 0),
                    'signer_name' => (string)($seats[$role]['display_name'] ?? ''),
                    'receipt_status' => 'emergency_execute',
                    'sign_mode' => 'emergency_staff_log',
                    'operator_staff_id' => $operatorStaffId,
                    'remark' => $note,
                    'update_time' => $now,
                ];
                if ($existing) {
                    Db::name('wedding_document_receipt')->where('id', (int)$existing['id'])->update($data);
                } else {
                    $data['viewed_time'] = 0;
                    $data['confirmed_time'] = 0;
                    $data['create_time'] = $now;
                    Db::name('wedding_document_receipt')->insert($data);
                }
            }

            $updates = [
                'wedding_id' => $weddingId,
                'sign_mode' => 'emergency_staff_log',
                'emergency_execute' => 1,
                'emergency_staff_id' => $operatorStaffId,
                'emergency_remark' => mb_substr($note, 0, 250),
                'update_time' => $now,
            ];
            if (OrderWeddingWorkspace::hasVersionPointerColumns()) {
                $updates['published_version'] = $expectedVersionNo;
                $updates['live_version'] = $expectedVersionNo;
            }
            OrderWeddingWorkspace::where('id', (int)$ws->id)->update($updates);
            OrderWeddingWorkspace::bumpRevision((int)$ws->id, 'program_rev');

            WeddingRelationService::logAudit(
                $weddingId,
                $orderId,
                'ceremony_program',
                (int)$ws->id,
                'record_emergency_execute',
                $operatorAdminId > 0 ? 'admin' : 'staff',
                $operatorAdminId > 0 ? $operatorAdminId : $operatorStaffId,
                [],
                ['version_no' => $expectedVersionNo, 'emergency_execute' => 1],
                $note
            );

            return self::buildDualReceiptSummary(
                self::DOC_CEREMONY_PROGRAM,
                (int)$ws->id,
                $expectedVersionNo,
                $hash,
                $orderId,
                0,
                false,
                'emergency_staff_log',
                true,
                $note
            );
        });
    }

    /**
     * 统一三合一任务列表（筹备 / 自检 / 物资），自动与物资源对象同步，消除状态分歧。
     */
    public static function listTasks(int $weddingId, int $orderId = 0, string $taskGroup = ''): array
    {
        if ($weddingId <= 0 && $orderId > 0) {
            $weddingId = self::resolveWeddingIdForOrder($orderId);
        }
        if ($weddingId <= 0) {
            return [];
        }
        self::syncMaterialTasks($weddingId);

        $query = Db::name('wedding_task')->where('wedding_id', $weddingId);
        if (in_array($taskGroup, ['prep', 'staff_check', 'material'], true)) {
            $query->where('task_group', $taskGroup);
        }
        $rows = $query->order('status', 'asc')->order('sort_order', 'asc')->order('id', 'asc')->select()->toArray();
        return array_map(static fn (array $r) => [
            'id' => (int)$r['id'],
            'wedding_id' => (int)$r['wedding_id'],
            'order_id' => (int)$r['order_id'],
            'workspace_id' => (int)$r['workspace_id'],
            'task_group' => (string)$r['task_group'],
            'source_type' => (string)$r['source_type'],
            'source_id' => (int)$r['source_id'],
            'title' => (string)$r['title'],
            'assignee_role' => (string)$r['assignee_role'],
            'assignee_user_id' => (int)$r['assignee_user_id'],
            'due_date' => (string)$r['due_date'],
            'status' => (string)$r['status'],
            'completed_by_type' => (string)$r['completed_by_type'],
            'completed_by_id' => (int)$r['completed_by_id'],
            'completed_time' => (int)$r['completed_time'],
            'sort_order' => (int)$r['sort_order'],
        ], $rows);
    }

    /**
     * 新建统一任务（筹备/自检/物资）。
     */
    public static function createTask(int $weddingId, int $orderId, array $params): array
    {
        if ($weddingId <= 0 && $orderId > 0) {
            $weddingId = self::resolveWeddingIdForOrder($orderId);
        }
        if ($weddingId <= 0) {
            throw new \RuntimeException('婚礼档案不存在');
        }
        $title = trim((string)($params['title'] ?? ''));
        if ($title === '') {
            throw new \RuntimeException('请填写任务名称');
        }
        $group = in_array((string)($params['task_group'] ?? ''), ['prep', 'staff_check', 'material'], true)
            ? (string)$params['task_group']
            : 'prep';
        $assigneeRole = in_array((string)($params['assignee_role'] ?? ''), ['both', 'groom', 'bride', 'staff'], true)
            ? (string)$params['assignee_role']
            : ($group === 'staff_check' ? 'staff' : 'both');
        $ws = self::findPrimaryWorkspaceForWedding($weddingId);
        $now = time();

        $id = (int)Db::name('wedding_task')->insertGetId([
            'wedding_id' => $weddingId,
            'order_id' => $orderId > 0 ? $orderId : (int)($ws['order_id'] ?? 0),
            'workspace_id' => (int)($ws['id'] ?? 0),
            'task_group' => $group,
            'source_type' => 'manual',
            'source_id' => 0,
            'title' => mb_substr($title, 0, 150),
            'assignee_role' => $assigneeRole,
            'assignee_user_id' => (int)($params['assignee_user_id'] ?? 0),
            'due_date' => trim((string)($params['due_date'] ?? '')),
            'status' => 'todo',
            'completed_by_type' => '',
            'completed_by_id' => 0,
            'completed_time' => 0,
            'sort_order' => (int)($params['sort_order'] ?? 0),
            'create_time' => $now,
            'update_time' => $now,
        ]);
        $row = Db::name('wedding_task')->where('id', $id)->find();
        return $row ?: ['id' => $id];
    }

    /**
     * 勾选/取消完成统一任务；若来源为物资项，原子同步回 la_order_wedding_material.prepare_status！
     */
    public static function toggleTask(int $taskId, string $status, string $operatorType, int $operatorId): array
    {
        $nextStatus = $status === 'done' ? 'done' : 'todo';
        return Db::transaction(static function () use ($taskId, $nextStatus, $operatorType, $operatorId): array {
            $task = Db::name('wedding_task')->where('id', $taskId)->lock(true)->find();
            if (!$task) {
                throw new \RuntimeException('任务不存在');
            }
            $now = time();
            Db::name('wedding_task')->where('id', $taskId)->update([
                'status' => $nextStatus,
                'completed_by_type' => $nextStatus === 'done' ? $operatorType : '',
                'completed_by_id' => $nextStatus === 'done' ? $operatorId : 0,
                'completed_time' => $nextStatus === 'done' ? $now : 0,
                'update_time' => $now,
            ]);

            if ((string)$task['source_type'] === 'material_item' && (int)$task['source_id'] > 0) {
                OrderMaterialProp::where('id', (int)$task['source_id'])->update([
                    'prepare_status' => $nextStatus === 'done' ? OrderMaterialProp::PREPARE_READY : OrderMaterialProp::PREPARE_TODO,
                    'update_time' => $now,
                ]);
                if ((int)$task['workspace_id'] > 0) {
                    OrderWeddingWorkspace::bumpRevision((int)$task['workspace_id'], 'props_rev');
                }
            }

            return Db::name('wedding_task')->where('id', $taskId)->find() ?: $task;
        });
    }

    /**
     * 将婚礼关联主舱的物资项同步映射为统一任务（双向幂等，确保物资任务与交接状态零差异）。
     */
    public static function syncMaterialTasks(int $weddingId): void
    {
        if ($weddingId <= 0) {
            return;
        }
        $orderIds = Db::name('wedding_order')
            ->where('wedding_id', $weddingId)
            ->where('link_status', 1)
            ->column('order_id');
        if (empty($orderIds)) {
            return;
        }
        $workspaces = Db::name('order_wedding_workspace')
            ->whereIn('order_id', array_map('intval', $orderIds))
            ->whereNull('delete_time')
            ->select()
            ->toArray();
        if (empty($workspaces)) {
            return;
        }
        $wsMap = [];
        foreach ($workspaces as $ws) {
            $wsMap[(int)$ws['id']] = (int)$ws['order_id'];
        }
        $materials = Db::name('order_material_prop')
            ->whereIn('workspace_id', array_keys($wsMap))
            ->whereNull('delete_time')
            ->select()
            ->toArray();
        $now = time();
        foreach ($materials as $m) {
            $matId = (int)$m['id'];
            $expectedStatus = (string)($m['prepare_status'] ?? 'todo') === 'ready' ? 'done' : 'todo';
            $existing = Db::name('wedding_task')
                ->where('wedding_id', $weddingId)
                ->where('source_type', 'material_item')
                ->where('source_id', $matId)
                ->find();
            if ($existing) {
                if ((string)$existing['status'] !== $expectedStatus || (string)$existing['title'] !== (string)$m['item_name']) {
                    Db::name('wedding_task')->where('id', (int)$existing['id'])->update([
                        'title' => (string)$m['item_name'],
                        'status' => $expectedStatus,
                        'update_time' => $now,
                    ]);
                }
            } else {
                Db::name('wedding_task')->insert([
                    'wedding_id' => $weddingId,
                    'order_id' => $wsMap[(int)$m['workspace_id']] ?? 0,
                    'workspace_id' => (int)$m['workspace_id'],
                    'task_group' => 'material',
                    'source_type' => 'material_item',
                    'source_id' => $matId,
                    'title' => (string)$m['item_name'],
                    'assignee_role' => in_array((string)($m['owner_side'] ?? 'both'), ['both', 'groom', 'bride'], true)
                        ? (string)$m['owner_side']
                        : 'both',
                    'assignee_user_id' => 0,
                    'due_date' => '',
                    'status' => $expectedStatus,
                    'completed_by_type' => $expectedStatus === 'done' ? 'sync' : '',
                    'completed_by_id' => 0,
                    'completed_time' => $expectedStatus === 'done' ? $now : 0,
                    'sort_order' => (int)($m['sort'] ?? 0),
                    'create_time' => $now,
                    'update_time' => $now,
                ]);
            }
        }
    }

    /**
     * P0-12 & 8.2 多单合并申请：若两方工作台均已有锁定仪式版本，保留关系但暂缓空间合并并交由负责人比对。
     */
    public static function requestOrderMerge(int $targetWeddingId, int $sourceOrderId, int $initiatorUserId): array
    {
        if ($targetWeddingId <= 0 || $sourceOrderId <= 0 || $initiatorUserId <= 0) {
            throw new \RuntimeException('合并参数不完整');
        }
        $sourceOrder = Order::find($sourceOrderId);
        if (!$sourceOrder || !WeddingAccessService::isWeddingEligibleOrder($sourceOrder)) {
            throw new \RuntimeException('商单或非婚庆订单禁止挂入婚礼空间');
        }
        $sourceAccess = WeddingAccessService::canAccessOrder($initiatorUserId, $sourceOrderId);
        if (!$sourceAccess['allowed']) {
            throw new \RuntimeException('无权操作该源订单');
        }

        return Db::transaction(static function () use ($targetWeddingId, $sourceOrderId, $initiatorUserId): array {
            $targetWedding = Db::name('wedding')->where('id', $targetWeddingId)->lock(true)->find();
            if (!$targetWedding) {
                throw new \RuntimeException('目标婚礼不存在');
            }
            $sourceLink = Db::name('wedding_order')
                ->where('order_id', $sourceOrderId)
                ->where('link_status', 1)
                ->lock(true)
                ->find();
            $sourceWeddingId = (int)($sourceLink['wedding_id'] ?? 0);
            if ($sourceWeddingId === $targetWeddingId) {
                return ['status' => 'merged', 'conflict_type' => 'none', 'already_linked' => true];
            }

            $targetWs = self::findPrimaryWorkspaceForWedding($targetWeddingId);
            $sourceWs = Db::name('order_wedding_workspace')
                ->where('order_id', $sourceOrderId)
                ->whereNull('delete_time')
                ->find();

            $targetLocked = $targetWs && (int)($targetWs['confirmed_version'] ?? 0) > 0;
            $sourceLocked = $sourceWs && (int)($sourceWs['confirmed_version'] ?? 0) > 0;
            $now = time();

            // 8.2 双锁版冲突：先保留双方绑定与历史版本，暂缓空间自动合并，待主负责人比对主版本并重签
            if ($targetLocked && $sourceLocked && (int)$targetWs['id'] !== (int)$sourceWs['id']) {
                $diff = [
                    'target_workspace_id' => (int)$targetWs['id'],
                    'target_order_id' => (int)$targetWs['order_id'],
                    'target_confirmed_version' => (int)$targetWs['confirmed_version'],
                    'source_workspace_id' => (int)$sourceWs['id'],
                    'source_order_id' => (int)$sourceWs['order_id'],
                    'source_confirmed_version' => (int)$sourceWs['confirmed_version'],
                    'note' => '双方工作台均已锁定仪式终版，已暂缓自动合并，请主负责人核对主版本并由双方重新确认',
                ];
                $reqId = (int)Db::name('wedding_merge_request')->insertGetId([
                    'target_wedding_id' => $targetWeddingId,
                    'source_wedding_id' => $sourceWeddingId,
                    'source_order_id' => $sourceOrderId,
                    'initiator_user_id' => $initiatorUserId,
                    'status' => 'conflict_deferred',
                    'conflict_type' => 'dual_locked_program',
                    'diff_json' => json_encode($diff, JSON_UNESCAPED_UNICODE),
                    'resolved_primary_workspace_id' => 0,
                    'confirmed_by_users_json' => json_encode([$initiatorUserId]),
                    'resolved_by_type' => '',
                    'resolved_by_id' => 0,
                    'create_time' => $now,
                    'update_time' => $now,
                ]);
                Db::name('wedding')->where('id', $targetWeddingId)->update([
                    'merge_conflict_status' => 1,
                    'update_time' => $now,
                ]);
                WeddingRelationService::logAudit(
                    $targetWeddingId,
                    $sourceOrderId,
                    'wedding_merge',
                    $reqId,
                    'merge_deferred_dual_locked',
                    'user',
                    $initiatorUserId,
                    [],
                    $diff,
                    '双锁版暂缓合并(8.2)'
                );
                return [
                    'id' => $reqId,
                    'status' => 'conflict_deferred',
                    'conflict_type' => 'dual_locked_program',
                    'diff' => $diff,
                ];
            }

            // 无双锁版冲突：将源订单挂载至目标婚礼，保留交易与原工作台快照并确立唯一有效主舱
            if ($sourceLink) {
                Db::name('wedding_order')->where('id', (int)$sourceLink['id'])->update([
                    'link_status' => 0,
                    'active_order_id' => null,
                    'unlinked_at' => $now,
                    'update_time' => $now,
                ]);
            }
            Db::name('wedding_order')->insert([
                'wedding_id' => $targetWeddingId,
                'order_id' => $sourceOrderId,
                'active_order_id' => $sourceOrderId,
                'link_status' => 1,
                'link_source' => 'merge',
                'linked_by_user_id' => $initiatorUserId,
                'linked_at' => $now,
                'unlinked_at' => 0,
                'create_time' => $now,
                'update_time' => $now,
            ]);

            $primaryWsId = $targetLocked
                ? (int)$targetWs['id']
                : ($sourceLocked ? (int)$sourceWs['id'] : (int)($targetWs['id'] ?? $sourceWs['id'] ?? 0));
            if ($primaryWsId > 0) {
                Db::name('wedding')->where('id', $targetWeddingId)->update([
                    'primary_workspace_id' => $primaryWsId,
                    'update_time' => $now,
                ]);
            }
            if ($sourceWs) {
                Db::name('order_wedding_workspace')->where('id', (int)$sourceWs['id'])->update([
                    'wedding_id' => $targetWeddingId,
                    'update_time' => $now,
                ]);
            }

            $reqId = (int)Db::name('wedding_merge_request')->insertGetId([
                'target_wedding_id' => $targetWeddingId,
                'source_wedding_id' => $sourceWeddingId,
                'source_order_id' => $sourceOrderId,
                'initiator_user_id' => $initiatorUserId,
                'status' => 'merged',
                'conflict_type' => 'none',
                'diff_json' => '{}',
                'resolved_primary_workspace_id' => $primaryWsId,
                'confirmed_by_users_json' => json_encode([$initiatorUserId]),
                'resolved_by_type' => 'user',
                'resolved_by_id' => $initiatorUserId,
                'create_time' => $now,
                'update_time' => $now,
            ]);

            return [
                'id' => $reqId,
                'status' => 'merged',
                'conflict_type' => 'none',
                'resolved_primary_workspace_id' => $primaryWsId,
            ];
        });
    }

    /**
     * 8.2 主负责人/管理员解决双锁版合并冲突：选定唯一主工作台、保留历史版本、并将新版本重置为待双方重签。
     */
    public static function resolveMergeConflict(
        int $mergeId,
        int $primaryWorkspaceId,
        string $operatorType,
        int $operatorId,
        string $note = ''
    ): array {
        return Db::transaction(static function () use ($mergeId, $primaryWorkspaceId, $operatorType, $operatorId, $note): array {
            $req = Db::name('wedding_merge_request')->where('id', $mergeId)->lock(true)->find();
            if (!$req || (string)$req['status'] !== 'conflict_deferred') {
                throw new \RuntimeException('未找到待处理的合并冲突记录');
            }
            $ws = Db::name('order_wedding_workspace')->where('id', $primaryWorkspaceId)->whereNull('delete_time')->find();
            if (!$ws) {
                throw new \RuntimeException('选定的主工作台不存在');
            }
            $now = time();
            $targetWeddingId = (int)$req['target_wedding_id'];
            $sourceOrderId = (int)$req['source_order_id'];

            // 迁移源订单挂载
            Db::name('wedding_order')
                ->where('order_id', $sourceOrderId)
                ->where('link_status', 1)
                ->update([
                    'link_status' => 0,
                    'active_order_id' => null,
                    'unlinked_at' => $now,
                    'update_time' => $now,
                ]);
            Db::name('wedding_order')->insert([
                'wedding_id' => $targetWeddingId,
                'order_id' => $sourceOrderId,
                'active_order_id' => $sourceOrderId,
                'link_status' => 1,
                'link_source' => 'merge',
                'linked_by_user_id' => $operatorId,
                'linked_at' => $now,
                'unlinked_at' => 0,
                'create_time' => $now,
                'update_time' => $now,
            ]);

            Db::name('wedding')->where('id', $targetWeddingId)->update([
                'primary_workspace_id' => $primaryWorkspaceId,
                'merge_conflict_status' => 0,
                'update_time' => $now,
            ]);
            Db::name('order_wedding_workspace')->where('id', $primaryWorkspaceId)->update([
                'wedding_id' => $targetWeddingId,
                'update_time' => $now,
            ]);

            // 为选定主工作台创建下一待双签版本号（保留原锁定历史版本不变）
            $latestProgram = OrderCeremonyProgram::where('workspace_id', $primaryWorkspaceId)
                ->order('version_no', 'desc')
                ->find();
            if ($latestProgram) {
                $nextVer = (int)$latestProgram->version_no + 1;
                OrderCeremonyProgram::create([
                    'workspace_id' => $primaryWorkspaceId,
                    'version_no' => $nextVer,
                    'title' => '合并核对版 V' . $nextVer,
                    'summary_json' => (string)$latestProgram->summary_json,
                    'acts_json' => (string)$latestProgram->acts_json,
                    'current_live_scene_no' => 0,
                    'is_locked_snapshot' => 0,
                    'create_time' => $now,
                    'update_time' => $now,
                ]);
                $wsUp = [
                    'ceremony_status' => OrderWeddingWorkspace::CEREMONY_PUBLISHED,
                    'update_time' => $now,
                ];
                if (OrderWeddingWorkspace::hasVersionPointerColumns()) {
                    $wsUp['published_version'] = $nextVer;
                }
                OrderWeddingWorkspace::where('id', $primaryWorkspaceId)->update($wsUp);
                $acts = OrderCeremonyProgram::decodeArray((string)$latestProgram->acts_json);
                self::markDocumentSent(
                    self::DOC_CEREMONY_PROGRAM,
                    $primaryWorkspaceId,
                    $nextVer,
                    OrderCeremonyProgram::computeContentHash($acts),
                    (int)$ws['order_id'],
                    'sent',
                    $operatorType === 'staff' ? $operatorId : 0,
                    $note ?: '多单合并后需双方重新确认生效版本'
                );
            }

            Db::name('wedding_merge_request')->where('id', $mergeId)->update([
                'status' => 'merged',
                'resolved_primary_workspace_id' => $primaryWorkspaceId,
                'resolved_by_type' => $operatorType,
                'resolved_by_id' => $operatorId,
                'update_time' => $now,
            ]);

            WeddingRelationService::logAudit(
                $targetWeddingId,
                $sourceOrderId,
                'wedding_merge',
                $mergeId,
                'resolve_merge_conflict',
                $operatorType,
                $operatorId,
                [],
                ['primary_workspace_id' => $primaryWorkspaceId],
                $note ?: '选定唯一主工作台并重签'
            );

            return [
                'id' => $mergeId,
                'status' => 'merged',
                'resolved_primary_workspace_id' => $primaryWorkspaceId,
            ];
        });
    }

    public static function getActiveCoupleSeats(int $weddingId): array
    {
        if ($weddingId <= 0) {
            return ['groom' => null, 'bride' => null, 'solo' => null];
        }
        $rows = Db::name('wedding_member')
            ->where('wedding_id', $weddingId)
            ->whereIn('member_status', ['joined', 'disputed'])
            ->select()
            ->toArray();
        $result = ['groom' => null, 'bride' => null, 'solo' => null];
        foreach ($rows as $r) {
            if ((string)$r['seat_role'] === 'groom') {
                $result['groom'] = $r;
            } elseif ((string)$r['seat_role'] === 'bride') {
                $result['bride'] = $r;
            } elseif ($result['solo'] === null) {
                $result['solo'] = $r;
            }
        }
        return $result;
    }

    public static function resolveUserSeatRole(int $weddingId, int $userId): string
    {
        if ($weddingId <= 0 || $userId <= 0) {
            return 'solo';
        }
        $seat = Db::name('wedding_member')
            ->where('wedding_id', $weddingId)
            ->where('user_id', $userId)
            ->whereIn('member_status', ['joined', 'disputed'])
            ->value('seat_role');
        return in_array((string)$seat, ['groom', 'bride'], true) ? (string)$seat : 'solo';
    }

    private static function resolveUserDisplayName(int $weddingId, int $userId): string
    {
        if ($weddingId > 0 && $userId > 0) {
            $name = (string)Db::name('wedding_member')
                ->where('wedding_id', $weddingId)
                ->where('user_id', $userId)
                ->whereIn('member_status', ['joined', 'disputed'])
                ->value('display_name');
            if (trim($name) !== '') {
                return trim($name);
            }
        }
        return (string)(Db::name('user')->where('id', $userId)->value('nickname') ?: '新人');
    }

    private static function isConfirmedStatus(string $status): bool
    {
        return in_array($status, ['confirmed', 'verbal_confirmed'], true);
    }

    private static function formatProfile(array $row): array
    {
        if (empty($row)) {
            return [];
        }
        $taboos = json_decode((string)($row['taboo_alerts_json'] ?? '[]'), true);
        return [
            'wedding_id' => (int)($row['wedding_id'] ?? 0),
            'groom_name' => (string)($row['groom_name'] ?? ''),
            'groom_pinyin' => (string)($row['groom_pinyin'] ?? ''),
            'bride_name' => (string)($row['bride_name'] ?? ''),
            'bride_pinyin' => (string)($row['bride_pinyin'] ?? ''),
            'groom_parents' => (string)($row['groom_parents'] ?? ''),
            'bride_parents' => (string)($row['bride_parents'] ?? ''),
            'venue_name' => (string)($row['venue_name'] ?? ''),
            'venue_hall' => (string)($row['venue_hall'] ?? ''),
            'venue_address' => (string)($row['venue_address'] ?? ''),
            'taboo_alerts' => is_array($taboos) ? $taboos : [],
            'ceremony_notes' => (string)($row['ceremony_notes'] ?? ''),
            'profile_version' => (int)($row['profile_version'] ?? 1),
            'last_updated_by_type' => (string)($row['last_updated_by_type'] ?? ''),
            'last_updated_by_id' => (int)($row['last_updated_by_id'] ?? 0),
            'update_time' => (int)($row['update_time'] ?? 0),
        ];
    }

    private static function formatReceiptRow(array $r): array
    {
        $st = (string)($r['receipt_status'] ?? 'sent');
        return [
            'id' => (int)($r['id'] ?? 0),
            'wedding_id' => (int)($r['wedding_id'] ?? 0),
            'order_id' => (int)($r['order_id'] ?? 0),
            'doc_type' => (string)($r['doc_type'] ?? ''),
            'doc_id' => (int)($r['doc_id'] ?? 0),
            'version_no' => (int)($r['version_no'] ?? 0),
            'snapshot_hash' => (string)($r['snapshot_hash'] ?? ''),
            'seat_role' => (string)($r['seat_role'] ?? 'solo'),
            'user_id' => (int)($r['user_id'] ?? 0),
            'signer_name' => (string)($r['signer_name'] ?? ''),
            'receipt_status' => $st,
            'receipt_status_text' => self::RECEIPT_STATUS_LABELS[$st] ?? $st,
            'sign_mode' => (string)($r['sign_mode'] ?? 'online'),
            'operator_staff_id' => (int)($r['operator_staff_id'] ?? 0),
            'remark' => (string)($r['remark'] ?? ''),
            'viewed_time' => (int)($r['viewed_time'] ?? 0),
            'confirmed_time' => (int)($r['confirmed_time'] ?? 0),
        ];
    }
}
