<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\model\notification\Notification;

class StationNotificationService
{
    public const TARGET_ORDER_DETAIL = 'order_detail';
    public const TARGET_STAFF_ORDER = 'staff_order';
    public const TARGET_WAITLIST = 'waitlist';
    public const TARGET_CHANGE = 'change';
    public const TARGET_PAUSE = 'pause';
    public const TARGET_TICKET_DETAIL = 'ticket_detail';
    public const TARGET_REVIEW_LIST = 'review_list';
    public const TARGET_REVIEW_DETAIL = 'review_detail';
    public const TARGET_DYNAMIC_DETAIL = 'dynamic';
    public const TARGET_STAFF_DYNAMIC = 'staff_dynamic';
    public const TARGET_STAFF_WORK = 'staff_work';
    public const TARGET_STAFF_CERTIFICATE = 'staff_certificate';
    public const TARGET_STAFF_DETAIL = 'staff_detail';
    public const TARGET_COUPLE_QUESTIONNAIRE = 'couple_questionnaire';
    public const TARGET_ACTIVITY_REGISTRATION = 'activity_registration';
    public const TARGET_STAFF_SETTLEMENT = 'staff_settlement';


    /** 兼容业务调用入口；事件身份由调用方明确提供。 */
    public static function send(int $userId, int $notifyType, string $title, string $content,
        string $targetType = '', int $targetId = 0, int $senderId = 0, array $options = []): bool
    {
        $res = self::sendWithStatus($userId, $notifyType, $title, $content, $targetType, $targetId, $senderId, $options);
        return !empty($res['recorded']) || !empty($res['duplicate']);
    }

    /** 记录站内与业务通知事件，并返回 event_key 供调用方按需即时派发。 */
    public static function sendWithStatus(int $userId, int $notifyType, string $title, string $content,
        string $targetType = '', int $targetId = 0, int $senderId = 0, array $options = []): array
    {
        $target = self::target($targetType);
        $audience = $options['audience'] ?? $target['audience'];
        if (in_array($targetType, ['order', 'order_detail', 'staff_order'], true)) {
            $targetType = $audience === 'staff' ? self::TARGET_STAFF_ORDER : self::TARGET_ORDER_DETAIL;
            $target = self::target($targetType);
        }
        $event = $options['event'] ?? 'station_message';
        $instance = $options['instance'] ?? bin2hex(random_bytes(16));
        return BusinessNotificationService::recordWithStatus([
            'event' => $event, 'instance' => (string)$instance, 'user_id' => $userId,
            'audience' => $options['audience'] ?? $target['audience'],
            'notify_type' => $notifyType, 'title' => $title, 'content' => $content,
            'target_type' => $targetType, 'target_id' => $targetId, 'sender_id' => $senderId,
            'scene' => $options['scene'] ?? $target['scene'],
            'business_type' => $options['business_type'] ?? $target['business_type'],
            'business_id' => $options['business_id'] ?? $targetId,
            'page' => $target['page'] !== '' ? MiniappPagePathService::appendId($target['page'], (int) $targetId) : '',
            'data' => $options['data'] ?? [],
            'options' => $options,
        ]);
    }

    public static function batchSend(array $userIds, int $notifyType, string $title, string $content,
        string $targetType = '', int $targetId = 0, int $excludeUserId = 0, array $options = []): int
    {
        $count = 0;
        foreach (self::normalizeUserIds($userIds, $excludeUserId) as $id) {
            $count += (int)self::send($id, $notifyType, $title, $content, $targetType, $targetId, 0, $options);
        }
        return $count;
    }

    public static function sendUnique(int $userId, int $notifyType, string $title, string $content,
        string $targetType = '', int $targetId = 0, int $senderId = 0, array $options = []): bool
    {
        if (empty($options['event']) || !isset($options['instance'])) {
            throw new \InvalidArgumentException('一次性提醒必须提供业务事件和实例编号');
        }
        return self::send($userId, $notifyType, $title, $content, $targetType, $targetId, $senderId, $options);
    }

    public static function target(string $type): array
    {
        $type = match ($type) {
            'order_detail' => 'order', 'order_change', 'schedule_change' => 'change',
            'ticket_detail', 'aftersale' => 'ticket', 'couple_questionnaire' => 'questionnaire',
            'dynamic_detail' => 'dynamic', 'staff_detail' => 'staff',
            'refund_apply' => 'refund', 'settlement' => 'staff_settlement',
            default => $type,
        };
        $targets = [
            'order' => ['order', 'order_update', 'packages/pkg-order/pages/detail/detail', 'user'],
            'staff_order' => ['order', '', 'packages/pkg-staff/pages/order-detail/order-detail', 'staff'],
            'change' => ['change', 'change_result', 'packages/pkg-service/pages/change/detail', 'user'],
            'pause' => ['pause', 'order_update', 'packages/pkg-service/pages/change/detail?type=pause', 'user'],
            'ticket' => ['ticket', 'ticket_update', 'packages/pkg-service/pages/aftersale/ticket-detail', 'user'],
            'questionnaire' => ['questionnaire', 'questionnaire_update', 'packages/pkg-service/pages/questionnaire/detail', 'user'],
            'complaint' => ['complaint', '', 'packages/pkg-service/pages/aftersale/complaint-detail', 'user'],
            'callback' => ['callback', '', 'packages/pkg-service/pages/aftersale/callback-detail', 'user'],
            'dynamic' => ['dynamic', '', 'packages/pkg-catalog/pages/feed-detail/feed-detail', 'user'],
            'activity' => ['dynamic', '', 'packages/pkg-catalog/pages/feed-detail/feed-detail', 'user'],
            'article' => ['article', '', 'packages/pkg-catalog/pages/article-detail/article-detail', 'user'],
            'staff' => ['staff', '', 'packages/pkg-catalog/pages/staff-detail/staff-detail', 'user'],
            'activity_registration' => ['activity', 'activity_update', 'packages/pkg-user/pages/activity/activity', 'user'],
            'review_list' => ['review_list', '', 'packages/pkg-order/pages/review/list', 'user'],
            'review_detail' => ['review_detail', '', 'packages/pkg-order/pages/review/list', 'user'],
            'waitlist' => ['waitlist', '', 'packages/pkg-order/pages/waitlist/waitlist', 'user'],
            'staff_settlement' => ['settlement', 'settlement_update', 'packages/pkg-staff/pages/settlement-list/settlement-list', 'staff'],
            'staff_work' => ['staff_work', '', 'packages/pkg-staff/pages/work-list/work-list', 'staff'],
            'staff_certificate' => ['staff_certificate', '', 'packages/pkg-staff/pages/certificate-list/certificate-list', 'staff'],
            'staff_dynamic' => ['staff_dynamic', '', 'packages/pkg-staff/pages/dynamic-list/dynamic-list', 'staff'],
            'staff_schedule' => ['staff_schedule', '', 'packages/pkg-staff/pages/schedule/schedule', 'staff'],
            'staff_order_list' => ['staff_order_list', '', 'packages/pkg-staff/pages/order-list/order-list', 'staff'],
            'refund' => ['refund', 'refund_update', 'pages/order/order', 'user'],
            'wedding_invite' => ['wedding_invite', '', 'packages/pkg-wedding/pages/claim/claim', 'user'],
            'wedding_claim' => ['wedding_claim', '', 'packages/pkg-wedding/pages/claim/claim', 'user'],
            'my_funding' => ['my_funding', '', 'packages/pkg-user/pages/funding/funding', 'user'],
            'refund_objection' => ['refund_objection', 'refund_update', 'packages/pkg-user/pages/funding/funding', 'user'],
            'relation_verify' => ['relation_verify', '', 'pages/user/user', 'user'],
        ];
        [$business, $scene, $page, $audience] = $targets[$type] ?? ['', '', '', 'user'];
        return ['business_type' => $business, 'scene' => $scene, 'page' => $page, 'audience' => $audience];
    }

    public static function normalizeUserIds(array $userIds, int $excludeUserId = 0): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $userIds),
            static fn(int $id) => $id > 0 && $id !== $excludeUserId)));
    }
}
