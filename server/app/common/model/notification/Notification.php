<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 消息通知模型
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\model\notification;

use app\common\model\BaseModel;
use app\common\service\StationNotificationService;
use think\facade\Db;

/**
 * 消息通知模型
 * Class Notification
 * @package app\common\model\notification
 */
class Notification extends BaseModel
{
    protected $name = 'notification';

    /** 列表、详情、未读和已读操作共用当前工作身份及业务归属过滤。 */
    public static function visibleQuery(int $userId)
    {
        if ($userId <= 0 || !\app\common\model\user\User::where('id', $userId)->where('is_disable', 0)->count()) {
            return self::where('id', 0);
        }
        // 旧数据有默认用户身份的工作消息，仍按实际目标重新核权。
        $staffTargets = ['staff_order', 'staff_order_list', 'staff_schedule', 'staff_work', 'staff_dynamic',
            'staff_certificate', 'staff_settlement', 'settlement'];
        $personal = self::where('user_id', $userId)->where('identity_revoked', 0)
            ->where('audience', 'user')->whereNotIn('target_type', $staffTargets)
            ->field('id,target_type,target_id')->select()->toArray();
        $allowed = self::personalIds($personal, $userId);
        $work = self::where('user_id', $userId)->where('identity_revoked', 0)
            ->where(function ($query) use ($staffTargets) {
                $query->where('audience', '<>', 'user')->whereOr('target_type', 'in', $staffTargets);
            })->select();
        foreach ($work as $row) {
            if (\app\common\service\BusinessNotificationService::canReceive([
                'user_id' => $userId, 'audience' => $row->audience,
                'target_type' => $row->target_type, 'target_id' => (int)$row->target_id,
                'business_type' => $row->business_type, 'business_id' => (int)$row->business_id,
                'options' => json_decode((string)$row->access_options, true) ?: [],
            ])) $allowed[] = (int)$row->id;
        }
        return self::where('user_id', $userId)->where('identity_revoked', 0)->whereIn('id', $allowed ?: [0]);
    }

    /** 按目标批量核实本人记录，保留无编号的列表入口和无业务对象的系统消息。 */
    private static function personalIds(array $rows, int $userId): array
    {
        $tables = [
            'order' => 'order', 'change' => 'order_change', 'pause' => 'order_pause', 'refund' => 'refund',
            'refund_objection' => 'refund_objection',
            'ticket' => 'after_sale_ticket', 'complaint' => 'complaint', 'callback' => 'service_callback',
            'review_detail' => 'review', 'review_list' => 'review', 'questionnaire' => 'couple_questionnaire_task',
            'waitlist' => 'waitlist', 'activity' => 'activity_registration',
        ];
        $allowed = $groups = [];
        foreach ($rows as $row) {
            $type = StationNotificationService::target((string)$row['target_type'])['business_type'];
            $table = $tables[$type] ?? '';
            $id = (int)$row['target_id'];
            if (!$table || !$id) {
                $allowed[] = (int)$row['id'];
            } else {
                $groups[$table][$id][] = (int)$row['id'];
            }
        }
        $activeOrderIds = \app\common\service\WeddingAccessService::getAccessibleOrderIds($userId, false);
        $fundingOrderIds = \app\common\service\WeddingAccessService::getAccessibleOrderIds($userId, true);
        foreach ($groups as $table => $targets) {
            $query = Db::name($table)->whereIn('id', array_keys($targets));
            if (in_array($table, ['order', 'order_change', 'order_pause', 'review'], true)) $query->whereNull('delete_time');
            if ($table === 'order') {
                $query->whereIn('id', $activeOrderIds ?: [0]);
            } elseif (in_array($table, ['order_change', 'order_pause'], true)) {
                $query->whereIn('order_id', $activeOrderIds ?: [0]);
            } elseif (in_array($table, ['refund', 'refund_objection'], true)) {
                $query->whereIn('order_id', $fundingOrderIds ?: [0]);
            } elseif ($table === 'after_sale_ticket') {
                $query->where(function ($q) use ($userId, $activeOrderIds) {
                    $q->where('user_id', $userId);
                    if (!empty($activeOrderIds)) {
                        $q->whereOr('order_id', 'in', $activeOrderIds);
                    }
                });
            } elseif ($table === 'complaint') {
                $query->where(function ($q) use ($userId, $activeOrderIds) {
                    $q->where('user_id', $userId);
                    if (!empty($activeOrderIds)) {
                        $q->whereOr(function ($s) use ($activeOrderIds) {
                            $s->where('share_with_partner', 1)->whereIn('order_id', $activeOrderIds);
                        });
                    }
                });
            } else {
                $query->where('user_id', $userId);
            }
            foreach ($query->column('id') as $id) array_push($allowed, ...$targets[$id]);
        }
        return $allowed;
    }

    // 通知类型
    const TYPE_SYSTEM = 1;      // 系统通知
    const TYPE_ORDER = 2;       // 订单通知
    const TYPE_INTERACT = 3;    // 互动通知
    const TYPE_ACTIVITY = 4;    // 活动通知

    /**
     * @notes 通知类型描述获取器
     * @param $value
     * @param $data
     * @return string
     */
    public function getNotifyTypeDescAttr($value, $data): string
    {
        $map = [
            self::TYPE_SYSTEM => '系统通知',
            self::TYPE_ORDER => '订单通知',
            self::TYPE_INTERACT => '互动通知',
            self::TYPE_ACTIVITY => '活动通知',
        ];
        return $map[$data['notify_type']] ?? '未知';
    }

    /**
     * @notes 发送通知
     * @param int $userId
     * @param int $notifyType
     * @param string $title
     * @param string $content
     * @param string $targetType
     * @param int $targetId
     * @param int $senderId
     * @return Notification
     */
    public static function send(int $userId, int $notifyType, string $title, string $content, string $targetType = '', int $targetId = 0, int $senderId = 0): Notification
    {
        return self::create([
            'user_id' => $userId,
            'sender_id' => $senderId,
            'notify_type' => $notifyType,
            'title' => $title,
            'content' => $content,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'is_read' => 0,
            'create_time' => time(),
        ]);
    }

    /**
     * @notes 批量发送通知
     * @param array $userIds
     * @param int $notifyType
     * @param string $title
     * @param string $content
     * @param string $targetType
     * @param int $targetId
     * @return int 发送数量
     */
    public static function batchSend(array $userIds, int $notifyType, string $title, string $content, string $targetType = '', int $targetId = 0): int
    {
        if (empty($userIds)) {
            return 0;
        }

        $data = [];
        $time = time();
        foreach ($userIds as $userId) {
            $data[] = [
                'user_id' => $userId,
                'sender_id' => 0,
                'notify_type' => $notifyType,
                'title' => $title,
                'content' => $content,
                'target_type' => $targetType,
                'target_id' => $targetId,
                'is_read' => 0,
                'create_time' => $time,
            ];
        }
        
        try {
            self::insertAll($data);
            return count($data);
        } catch (\Exception $e) {
            // 如果批量插入失败，尝试逐条插入
            $count = 0;
            foreach ($data as $item) {
                try {
                    self::create($item);
                    $count++;
                } catch (\Exception $e) {
                    // 忽略单条插入失败，继续处理下一条
                    continue;
                }
            }
            return $count;
        }
    }

    /**
     * @notes 标记已读
     * @param int $notificationId
     * @param int $userId
     * @return bool
     */
    public static function markRead(int $notificationId, int $userId): bool
    {
        return self::visibleQuery($userId)->where('id', $notificationId)
            ->update([
                'is_read' => 1,
                'read_time' => time(),
            ]) > 0;
    }

    /**
     * @notes 全部标记已读
     * @param int $userId
     * @param int $notifyType
     * @return int
     */
    public static function markAllRead(int $userId, int $notifyType = 0): int
    {
        $query = self::visibleQuery($userId)
            ->where('is_read', 0);
        
        if ($notifyType > 0) {
            $query->where('notify_type', $notifyType);
        }

        return $query->update([
            'is_read' => 1,
            'read_time' => time(),
        ]);
    }

    /**
     * @notes 获取用户通知列表
     * @param int $userId
     * @param int $notifyType
     * @param array $params
     * @return array
     */
    public static function getUserNotifications(int $userId, int $notifyType = 0, array $params = []): array
    {
        $query = self::visibleQuery($userId);
        
        if ($notifyType > 0) {
            $query->where('notify_type', $notifyType);
        }

        return $query->order('create_time', 'desc')
            ->paginate((int)($params['page_size'] ?? 20))
            ->toArray();
    }

    /**
     * @notes 获取未读数量
     * @param int $userId
     * @param int $notifyType
     * @return int
     */
    public static function getUnreadCount(int $userId, int $notifyType = 0): int
    {
        $query = self::visibleQuery($userId)
            ->where('is_read', 0);
        
        if ($notifyType > 0) {
            $query->where('notify_type', $notifyType);
        }

        return $query->count();
    }

    /**
     * @notes 获取各类型未读数量
     * @param int $userId
     * @return array
     */
    public static function getUnreadCountByType(int $userId): array
    {
        $result = self::visibleQuery($userId)
            ->where('is_read', 0)
            ->field('notify_type, count(*) as count')
            ->group('notify_type')
            ->select()
            ->toArray();

        $counts = [
            'total' => 0,
            'system' => 0,
            'order' => 0,
            'interact' => 0,
            'activity' => 0,
        ];

        foreach ($result as $item) {
            $counts['total'] += $item['count'];
            switch ($item['notify_type']) {
                case self::TYPE_SYSTEM:
                    $counts['system'] = $item['count'];
                    break;
                case self::TYPE_ORDER:
                    $counts['order'] = $item['count'];
                    break;
                case self::TYPE_INTERACT:
                    $counts['interact'] = $item['count'];
                    break;
                case self::TYPE_ACTIVITY:
                    $counts['activity'] = $item['count'];
                    break;
            }
        }

        return $counts;
    }

    /**
     * @notes 删除通知
     * @param int $notificationId
     * @param int $userId
     * @return bool
     */
    public static function deleteNotification(int $notificationId, int $userId): bool
    {
        return self::visibleQuery($userId)->where('id', $notificationId)
            ->delete() > 0;
    }

    /**
     * @notes 清空通知
     * @param int $userId
     * @param int $notifyType
     * @return int
     */
    public static function clearNotifications(int $userId, int $notifyType = 0): int
    {
        $query = self::visibleQuery($userId);
        
        if ($notifyType > 0) {
            $query->where('notify_type', $notifyType);
        }

        return $query->delete();
    }
}
