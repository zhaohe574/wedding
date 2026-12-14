<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 小程序端消息通知逻辑层
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\api\logic;

use app\common\logic\BaseLogic;
use app\common\model\notification\Notification;

/**
 * 小程序端消息通知逻辑层
 * Class NotificationLogic
 * @package app\api\logic
 */
class NotificationLogic extends BaseLogic
{
    /**
     * @notes 消息列表
     * @param array $params
     * @return array
     */
    public static function lists(array $params): array
    {
        $page = (int)($params['page'] ?? 1);
        $limit = (int)($params['limit'] ?? 10);
        $notifyType = (int)($params['notify_type'] ?? 0);

        $where = [
            ['user_id', '=', $params['user_id']],
        ];

        $notifyTypes = self::resolveQueryNotifyTypes($notifyType);
        if (!empty($notifyTypes)) {
            if (count($notifyTypes) === 1) {
                $where[] = ['notify_type', '=', $notifyTypes[0]];
            } else {
                $where[] = ['notify_type', 'in', $notifyTypes];
            }
        }

        $total = Notification::visibleQuery((int)$params['user_id'])->where($where)->count();

        $lists = Notification::visibleQuery((int)$params['user_id'])->where($where)
            ->order('create_time desc')
            ->page($page, $limit)
            ->select()
            ->toArray();

        foreach ($lists as &$item) {
            self::resolveRefund($item);
            $createTime = self::parseTimestampValue($item['create_time'] ?? null);
            $item['notify_type_text'] = self::getTypeText($item['notify_type']);
            $item['is_read_text'] = $item['is_read'] ? '已读' : '未读';
            $item['create_time'] = $createTime;
            $item['create_time_text'] = self::formatTime($createTime);
        }

        return [
            'lists' => $lists,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'has_more' => $total > $page * $limit,
        ];
    }

    /**
     * @notes 消息详情
     * @param int $id
     * @param int $userId
     * @return array|false
     */
    public static function detail(int $id, int $userId)
    {
        $notification = Notification::visibleQuery($userId)->where('id', $id)
            ->find();

        if (!$notification) {
            self::setError('消息不存在');
            return false;
        }

        // 标记已读
        if (!$notification->is_read) {
            $notification->save([
                'is_read' => 1,
                'read_time' => time(),
            ]);
        }

        $data = $notification->toArray();
        self::resolveRefund($data);
        $createTime = self::parseTimestampValue($data['create_time'] ?? null);
        $data['notify_type_text'] = self::getTypeText($data['notify_type']);
        $data['is_read_text'] = '已读';
        $data['create_time'] = $createTime;
        $data['create_time_text'] = $createTime > 0 ? date('Y-m-d H:i:s', $createTime) : '';

        return $data;
    }

    /**
     * 将退款申请编号解析回有权查看的原订单。
     */
    private static function resolveRefund(array &$item): void
    {
        if (!in_array($item['target_type'] ?? '', ['refund', 'refund_apply'], true)
            && !in_array($item['business_type'] ?? '', ['refund', 'refund_apply'], true)) return;
        $refundId = (int)(($item['business_id'] ?? 0) ?: $item['target_id']);
        $allowed = \app\common\service\BusinessNotificationService::canReceive([
            'user_id' => $item['user_id'], 'audience' => $item['audience'] ?? 'user',
            'business_type' => 'refund', 'business_id' => $refundId,
        ]);
        $item['refund_order_id'] = $allowed ? (int)\app\common\model\order\Refund::where('id', $refundId)->value('order_id') : 0;
        $item['target_type'] = 'refund';
    }

    public static function unreadCount(int $userId): array
    {
        $counts = Notification::getUnreadCountByType($userId);
        $counts['system'] = (int)($counts['system'] ?? 0) + (int)($counts['activity'] ?? 0);
        return $counts;
    }

    /**
     * @notes 标记已读
     * @param int $id
     * @param int $userId
     * @return bool
     */
    public static function markRead(int $id, int $userId): bool
    {
        $result = Notification::markRead($id, $userId);
        if (!$result) {
            self::setError('消息不存在或已读');
            return false;
        }
        return true;
    }

    /**
     * @notes 全部标记已读
     * @param int $userId
     * @param int $notifyType
     * @return int
     */
    public static function markAllRead(int $userId, int $notifyType = 0): int
    {
        $query = Notification::visibleQuery($userId)
            ->where('is_read', 0);

        $notifyTypes = self::resolveQueryNotifyTypes($notifyType);
        if (!empty($notifyTypes)) {
            $query->whereIn('notify_type', $notifyTypes);
        }

        return $query->update([
            'is_read' => 1,
            'read_time' => time(),
        ]);
    }

    /**
     * @notes 删除消息
     * @param int $id
     * @param int $userId
     * @return bool
     */
    public static function delete(int $id, int $userId): bool
    {
        $result = Notification::deleteNotification($id, $userId);
        if (!$result) {
            self::setError('消息不存在');
            return false;
        }
        return true;
    }

    /**
     * @notes 清空消息
     * @param int $userId
     * @param int $notifyType
     * @param int $readStatus
     * @return int
     */
    public static function clear(int $userId, int $notifyType = 0, int $readStatus = -1): int
    {
        $query = Notification::visibleQuery($userId);

        $notifyTypes = self::resolveQueryNotifyTypes($notifyType);
        if (!empty($notifyTypes)) {
            $query->whereIn('notify_type', $notifyTypes);
        }

        if (in_array($readStatus, [0, 1], true)) {
            $query->where('is_read', $readStatus);
        }

        return $query->delete();
    }

    /**
     * @notes 统一解析时间值，兼容时间戳和日期字符串
     * @param mixed $value
     * @return int
     */
    private static function parseTimestampValue($value): int
    {
        if ($value === null || $value === '' || $value === false) {
            return 0;
        }

        if (is_numeric($value)) {
            return (int) $value;
        }

        $timestamp = strtotime((string) $value);
        return $timestamp === false ? 0 : $timestamp;
    }

    /**
     * @notes 获取类型文本
     * @param int $type
     * @return string
     */
    private static function getTypeText(int $type): string
    {
        $map = [
            Notification::TYPE_SYSTEM => '系统通知',
            Notification::TYPE_ORDER => '订单通知',
            Notification::TYPE_INTERACT => '互动通知',
            Notification::TYPE_ACTIVITY => '活动通知',
        ];
        return $map[$type] ?? '未知';
    }

    /**
     * @notes 解析 C 端消息分类对应的通知类型
     * @param int $notifyType
     * @return array
     */
    private static function resolveQueryNotifyTypes(int $notifyType): array
    {
        if ($notifyType <= 0) {
            return [];
        }

        if ($notifyType === Notification::TYPE_SYSTEM) {
            return [Notification::TYPE_SYSTEM, Notification::TYPE_ACTIVITY];
        }

        return [$notifyType];
    }

    /**
     * @notes 格式化时间
     * @param int $timestamp
     * @return string
     */
    private static function formatTime(int $timestamp): string
    {
        if ($timestamp <= 0) {
            return '';
        }

        $diff = time() - $timestamp;

        if ($diff < 60) {
            return '刚刚';
        } elseif ($diff < 3600) {
            return floor($diff / 60) . '分钟前';
        } elseif ($diff < 86400) {
            return floor($diff / 3600) . '小时前';
        } elseif ($diff < 604800) {
            return floor($diff / 86400) . '天前';
        } else {
            return date('Y-m-d', $timestamp);
        }
    }
}
