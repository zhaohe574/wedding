<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\model\questionnaire\CoupleQuestionnaireTask;
use think\facade\Db;

/**
 * V11 第三期：双人分体婚前问卷引擎（公共共同档案 + 新郎/新娘个人页 + 云草稿 + 并发乐观锁 + 8.8 保密授权隔离）。
 */
class SplitQuestionnaireService
{
    public const VALID_SECTIONS = ['public', 'groom_private', 'bride_private'];

    /** 结构化业务字段键到 WeddingProfile SSOT 字段的权威映射（消除正则猜题） */
    public const STRUCTURED_PROFILE_MAP = [
        'groom.name' => 'groom_name',
        'groom.pinyin' => 'groom_pinyin',
        'bride.name' => 'bride_name',
        'bride.pinyin' => 'bride_pinyin',
        'groom.parents' => 'groom_parents',
        'bride.parents' => 'bride_parents',
        'venue.name' => 'venue_name',
        'venue.hall' => 'venue_hall',
        'venue.address' => 'venue_address',
        'ceremony.notes' => 'ceremony_notes',
    ];

    /**
     * 读取双人分体问卷视图（严格隔离保密答案；8.8 换人未获重新授权不可读保密正文）。
     */
    public static function getSplitDetail(
        int $taskId,
        int $viewerUserId = 0,
        int $viewerStaffId = 0,
        bool $isPlatformAdmin = false
    ): array {
        $task = CoupleQuestionnaireTask::find($taskId);
        if (!$task) {
            throw new \RuntimeException('问卷任务不存在');
        }
        $orderId = (int)$task->order_id;
        $weddingId = (int)$task->wedding_id;
        if ($weddingId <= 0) {
            $weddingId = WeddingDeliveryService::resolveWeddingIdForOrder($orderId);
            if ($weddingId > 0) {
                Db::name('couple_questionnaire_task')->where('id', $taskId)->update(['wedding_id' => $weddingId]);
            }
        }

        // 核验用户访问资格（双方均可通过婚礼成员资格访问）
        $mySeatRole = 'solo';
        if ($viewerUserId > 0) {
            $access = WeddingAccessService::canAccessOrder($viewerUserId, $orderId);
            if (!$access['allowed'] || !$access['can_edit_prep']) {
                throw new \RuntimeException('无权访问该婚前问卷');
            }
            $mySeatRole = WeddingDeliveryService::resolveUserSeatRole($weddingId, $viewerUserId);
        }

        $entries = Db::name('couple_questionnaire_entry')
            ->where('task_id', $taskId)
            ->select()
            ->toArray();

        $formatted = [
            'public' => null,
            'groom_private' => null,
            'bride_private' => null,
        ];

        foreach ($entries as $e) {
            $sec = (string)$e['section_key'];
            if (!array_key_exists($sec, $formatted)) {
                continue;
            }
            $authorId = (int)$e['author_user_id'];
            $isSecret = (int)$e['secret_from_partner'] === 1;
            $authStaffIds = json_decode((string)($e['authorized_staff_ids_json'] ?? '[]'), true);
            $authStaffIds = is_array($authStaffIds) ? array_values(array_unique(array_map('intval', $authStaffIds))) : [];

            $canView = true;
            $requiresReauth = false;
            if ($sec !== 'public' && $isSecret) {
                if ($viewerUserId > 0) {
                    $canView = ($viewerUserId === $authorId);
                } elseif ($viewerStaffId > 0) {
                    $canView = in_array($viewerStaffId, $authStaffIds, true);
                    $requiresReauth = !$canView;
                } elseif ($isPlatformAdmin) {
                    // 平台管理员不越权查看新人保密惊喜原文
                    $canView = false;
                } else {
                    $canView = false;
                }
            }

            $rawAnswers = json_decode((string)($e['answers_json'] ?? '{}'), true);
            $fieldVersions = json_decode((string)($e['field_versions_json'] ?? '{}'), true);

            $formatted[$sec] = [
                'id' => (int)$e['id'],
                'task_id' => $taskId,
                'section_key' => $sec,
                'author_user_id' => $authorId,
                'seat_role' => (string)$e['seat_role'],
                'is_draft' => (int)$e['is_draft'] === 1,
                'secret_from_partner' => $isSecret,
                'authorized_staff_ids' => $authStaffIds,
                'answers' => $canView && is_array($rawAnswers) ? $rawAnswers : [],
                'field_versions' => is_array($fieldVersions) ? $fieldVersions : [],
                'entry_version' => (int)$e['entry_version'],
                'submitted_time' => (int)$e['submitted_time'],
                'update_time' => (int)$e['update_time'],
                'can_view_content' => $canView,
                'requires_reauth_for_staff' => $requiresReauth,
            ];
        }

        return [
            'task_id' => $taskId,
            'order_id' => $orderId,
            'wedding_id' => $weddingId,
            'my_seat_role' => $mySeatRole,
            'profile' => $weddingId > 0 ? WeddingDeliveryService::getProfile($weddingId) : null,
            'sections' => $formatted,
        ];
    }

    /**
     * 保存云草稿或提交分体问卷（公共区带字段级乐观并发冲突检测，提交即回写 WeddingProfile SSOT）。
     */
    public static function saveSection(
        int $taskId,
        int $userId,
        string $sectionKey,
        array $answers,
        array $options = []
    ): array {
        if (!in_array($sectionKey, self::VALID_SECTIONS, true)) {
            throw new \RuntimeException('问卷分区不合法');
        }
        $task = CoupleQuestionnaireTask::find($taskId);
        if (!$task) {
            throw new \RuntimeException('问卷任务不存在');
        }
        $orderId = (int)$task->order_id;
        $access = WeddingAccessService::canAccessOrder($userId, $orderId);
        if (!$access['allowed'] || !$access['can_edit_prep']) {
            throw new \RuntimeException('无权填写该婚前问卷');
        }

        $weddingId = (int)$task->wedding_id ?: WeddingDeliveryService::resolveWeddingIdForOrder($orderId);
        $seatRole = WeddingDeliveryService::resolveUserSeatRole($weddingId, $userId);
        $seats = WeddingDeliveryService::getActiveCoupleSeats($weddingId);
        $isDual = !empty($seats['groom']) && !empty($seats['bride']);

        // 个人专属分区归属校验：双人状态下新郎不可写新娘专属页，反之亦然
        if ($isDual) {
            if ($sectionKey === 'groom_private' && $seatRole !== 'groom') {
                throw new \RuntimeException('仅新郎本人可填写新郎专属问卷');
            }
            if ($sectionKey === 'bride_private' && $seatRole !== 'bride') {
                throw new \RuntimeException('仅新娘本人可填写新娘专属问卷');
            }
        }

        $isDraft = array_key_exists('is_draft', $options) ? (bool)$options['is_draft'] : true;
        $secretFromPartner = $sectionKey === 'public' ? 0 : (!empty($options['secret_from_partner']) ? 1 : 0);
        $expectedFieldVersions = is_array($options['expected_field_versions'] ?? null) ? $options['expected_field_versions'] : [];
        $forceOverwrite = !empty($options['force_overwrite']);

        return Db::transaction(static function () use (
            $task, $taskId, $weddingId, $orderId, $userId, $seatRole, $sectionKey, $answers,
            $isDraft, $secretFromPartner, $expectedFieldVersions, $forceOverwrite
        ): array {
            // 公共区按 task_id + section_key 共用一条（author_user_id=0），个人区按 author_user_id 隔离
            $lookupAuthorId = $sectionKey === 'public' ? 0 : $userId;
            $row = Db::name('couple_questionnaire_entry')
                ->where('task_id', $taskId)
                ->where('section_key', $sectionKey)
                ->where('author_user_id', $lookupAuthorId)
                ->lock(true)
                ->find();

            $existingAnswers = $row ? (json_decode((string)($row['answers_json'] ?? '{}'), true) ?: []) : [];
            $existingVersions = $row ? (json_decode((string)($row['field_versions_json'] ?? '{}'), true) ?: []) : [];

            // 公共区字段级并发乐观锁检测
            if ($sectionKey === 'public' && !$forceOverwrite && !empty($expectedFieldVersions)) {
                $conflicts = [];
                foreach ($answers as $k => $incomingVal) {
                    $serverVer = (int)($existingVersions[$k] ?? 0);
                    $clientVer = (int)($expectedFieldVersions[$k] ?? 0);
                    $serverVal = $existingAnswers[$k] ?? null;
                    if ($serverVer > $clientVer && $serverVal !== $incomingVal) {
                        $conflicts[] = [
                            'field_key' => (string)$k,
                            'client_version' => $clientVer,
                            'server_version' => $serverVer,
                            'client_value' => $incomingVal,
                            'server_value' => $serverVal,
                        ];
                    }
                }
                if (!empty($conflicts)) {
                    return [
                        'conflict' => true,
                        'conflicts' => $conflicts,
                        'server_answers' => $existingAnswers,
                        'server_field_versions' => $existingVersions,
                    ];
                }
            }

            $mergedAnswers = $existingAnswers;
            $nextVersions = $existingVersions;
            foreach ($answers as $k => $val) {
                if (!array_key_exists($k, $existingAnswers) || $existingAnswers[$k] !== $val) {
                    $mergedAnswers[$k] = $val;
                    $nextVersions[$k] = (int)($existingVersions[$k] ?? 0) + 1;
                }
            }

            // 8.8 保密授权名单：首次创建保密答案时仅默认授权当前主责服务人员（换人后新人员默认不在名单中，需内容本人重授权）
            $authStaffIds = $row ? (json_decode((string)($row['authorized_staff_ids_json'] ?? '[]'), true) ?: []) : [];
            if ($secretFromPartner === 1 && empty($authStaffIds) && (int)$task->staff_id > 0) {
                $authStaffIds = [(int)$task->staff_id];
            }

            $now = time();
            $payload = [
                'wedding_id' => $weddingId,
                'order_id' => $orderId,
                'seat_role' => $seatRole,
                'is_draft' => $isDraft ? 1 : 0,
                'secret_from_partner' => $secretFromPartner,
                'authorized_staff_ids_json' => json_encode(array_values(array_unique(array_map('intval', $authStaffIds)))),
                'answers_json' => json_encode($mergedAnswers, JSON_UNESCAPED_UNICODE),
                'field_versions_json' => json_encode($nextVersions, JSON_UNESCAPED_UNICODE),
                'entry_version' => $row ? ((int)$row['entry_version'] + 1) : 1,
                'submitted_time' => $isDraft ? (int)($row['submitted_time'] ?? 0) : $now,
                'update_time' => $now,
            ];

            if ($row) {
                Db::name('couple_questionnaire_entry')->where('id', (int)$row['id'])->update($payload);
                $entryId = (int)$row['id'];
            } else {
                $payload['task_id'] = $taskId;
                $payload['section_key'] = $sectionKey;
                $payload['author_user_id'] = $lookupAuthorId;
                $payload['create_time'] = $now;
                $entryId = (int)Db::name('couple_questionnaire_entry')->insertGetId($payload);
            }

            // 结构化公共字段直接同步 WeddingProfile SSOT（告别正则猜题！）
            if ($sectionKey === 'public' && $weddingId > 0) {
                $profileFields = [];
                foreach (self::STRUCTURED_PROFILE_MAP as $qKey => $pCol) {
                    if (array_key_exists($qKey, $mergedAnswers) && trim((string)$mergedAnswers[$qKey]) !== '') {
                        $profileFields[$pCol] = trim((string)$mergedAnswers[$qKey]);
                    }
                }
                if (array_key_exists('ceremony.taboo', $mergedAnswers)) {
                    $rawTaboo = $mergedAnswers['ceremony.taboo'];
                    $profileFields['taboo_alerts'] = is_array($rawTaboo)
                        ? $rawTaboo
                        : array_values(array_filter(preg_split('/[\r\n,，;；]+/u', (string)$rawTaboo) ?: []));
                }
                if (!empty($profileFields)) {
                    WeddingDeliveryService::saveProfile($weddingId, $profileFields, 'user', $userId);
                }
            }

            return [
                'conflict' => false,
                'entry_id' => $entryId,
                'section_key' => $sectionKey,
                'is_draft' => $isDraft,
                'secret_from_partner' => $secretFromPartner === 1,
                'answers' => $mergedAnswers,
                'field_versions' => $nextVersions,
                'entry_version' => (int)$payload['entry_version'],
            ];
        });
    }

    /**
     * 8.8 换人交接时，内容本人显式授权或撤销指定服务人员查看其保密问卷答案。
     */
    public static function authorizeStaffForSecret(
        int $taskId,
        string $sectionKey,
        int $authorUserId,
        int $staffId,
        bool $grant = true
    ): array {
        if (!in_array($sectionKey, ['groom_private', 'bride_private'], true) || $staffId <= 0) {
            throw new \RuntimeException('授权参数错误');
        }
        $row = Db::name('couple_questionnaire_entry')
            ->where('task_id', $taskId)
            ->where('section_key', $sectionKey)
            ->where('author_user_id', $authorUserId)
            ->find();
        if (!$row) {
            throw new \RuntimeException('仅内容本人可管理该保密回答的查看授权');
        }
        $ids = json_decode((string)($row['authorized_staff_ids_json'] ?? '[]'), true);
        $ids = is_array($ids) ? array_map('intval', $ids) : [];
        if ($grant) {
            $ids[] = $staffId;
        } else {
            $ids = array_values(array_filter($ids, static fn (int $x) => $x !== $staffId));
        }
        $ids = array_values(array_unique(array_filter($ids, static fn (int $x) => $x > 0)));
        Db::name('couple_questionnaire_entry')->where('id', (int)$row['id'])->update([
            'authorized_staff_ids_json' => json_encode($ids),
            'update_time' => time(),
        ]);

        WeddingRelationService::logAudit(
            (int)$row['wedding_id'],
            (int)$row['order_id'],
            'questionnaire_secret',
            (int)$row['id'],
            $grant ? 'grant_secret_staff' : 'revoke_secret_staff',
            'user',
            $authorUserId,
            [],
            ['authorized_staff_ids' => $ids],
            $grant ? '内容本人授权服务人员查看保密内容(8.8)' : '内容本人撤销服务人员保密查看权限(8.8)'
        );

        return ['authorized_staff_ids' => $ids];
    }
}
