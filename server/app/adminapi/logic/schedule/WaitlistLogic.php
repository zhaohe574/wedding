<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 候补业务逻辑
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\adminapi\logic\schedule;

use app\common\logic\BaseLogic;
use app\common\model\notification\Notification;
use app\common\model\schedule\Schedule;
use app\common\model\schedule\Waitlist;
use app\common\service\StationNotificationService;
use think\facade\Db;

/**
 * 候补业务逻辑
 * Class WaitlistLogic
 * @package app\adminapi\logic\schedule
 */
class WaitlistLogic extends BaseLogic
{
    /**
     * @notes 候补详情
     * @param int $id
     * @return array|null
     */
    public static function detail(int $id): ?array
    {
        $waitlist = Waitlist::where('id', $id)
            ->with(['user', 'staff', 'package'])
            ->find();

        if (!$waitlist) {
            return null;
        }
        $data = $waitlist->toArray();
        $stage = Waitlist::progress($waitlist->getData());
        return array_replace($data, $stage, [
            'customer_name' => $data['user']['nickname'] ?? '', 'customer_phone' => $data['user']['mobile'] ?? '',
            'service_name' => $data['package']['name'] ?? '', 'notify_status_desc' => $stage['stage_text'],
        ]);
    }

    /**
     * @notes 批量通知
     * @param array $params
     * @return int|false
     */
    public static function batchNotify(array $params)
    {
        $ids = $params['ids'] ?? [];

        if (empty($ids)) {
            self::setError('请选择要通知的候补记录');
            return false;
        }

        Db::startTrans();
        try {
            $waitlists = Waitlist::whereIn('id', $ids)
                ->where('notify_status', Waitlist::NOTIFY_STATUS_PENDING)
                ->with([
                    'staff' => function ($q) {
                        $q->field('id, name');
                    },
                    'package' => function ($q) {
                        $q->field('id, name');
                    },
                ])
                ->order('create_time', 'asc')
                ->order('id', 'asc')
                ->select();

            if ($waitlists->isEmpty()) {
                self::setError('没有可通知的候补记录');
                Db::rollback();
                return false;
            }

            $notifiedWaitlists = [];
            $processedKeys = [];
            foreach ($waitlists as $waitlist) {
                $releaseKey = $waitlist->staff_id . '|' . $waitlist->schedule_date;
                if (isset($processedKeys[$releaseKey])) {
                    continue;
                }

                [$canNotify] = Waitlist::canNotifyWaitlist($waitlist);
                if (!$canNotify) {
                    continue;
                }

                if (Waitlist::markWaitlistAsNotified($waitlist)) {
                    $processedKeys[$releaseKey] = true;
                    $notifiedWaitlists[] = $waitlist;
                }
            }

            $count = count($notifiedWaitlists);
            if ($count === 0) {
                self::setError('当前档期未释放或存在更早候补，无法执行通知');
                Db::rollback();
                return false;
            }

            Db::commit();

            foreach ($notifiedWaitlists as $waitlist) {
                self::sendWaitlistNotification($waitlist);
            }

            return $count;
        } catch (\Exception $e) {
            Db::rollback();
            self::setError('通知失败：' . $e->getMessage());
            return false;
        }
    }

    /**
     * @notes 通知单个候补
     * @param array $params
     * @return bool
     */
    public static function notify(array $params): bool
    {
        $waitlist = Waitlist::where('id', $params['id'])
            ->with([
                'staff' => function ($q) {
                    $q->field('id, name');
                },
                'package' => function ($q) {
                    $q->field('id, name');
                },
            ])
            ->find();

        if (!$waitlist) {
            self::setError('候补记录不存在');
            return false;
        }

        if ($waitlist->notify_status != Waitlist::NOTIFY_STATUS_PENDING) {
            self::setError('只能通知等待中的候补');
            return false;
        }

        [$canNotify, $message] = Waitlist::canNotifyWaitlist($waitlist);
        if (!$canNotify) {
            self::setError($message);
            return false;
        }

        Db::startTrans();
        try {
            if (!Waitlist::markWaitlistAsNotified($waitlist)) {
                Db::rollback();
                self::setError('通知状态更新失败');
                return false;
            }

            Db::commit();

            self::sendWaitlistNotification($waitlist);
            return true;
        } catch (\Exception $e) {
            Db::rollback();
            self::setError('通知失败：' . $e->getMessage());
            return false;
        }
    }

    /**
     * @notes 发送候补站内通知
     * @param Waitlist $waitlist
     * @return void
     */
    private static function sendWaitlistNotification(Waitlist $waitlist): void
    {
        Waitlist::dispatchReleaseNotifications($waitlist);
    }

    /** 确认意向只进入待建单，实际订单由统一建单事务关联。 */
    public static function convert(array $params): array|false
    {
        try {
            return Db::transaction(static function () use ($params) {
                $waitlist = Waitlist::where('id', (int)$params['id'])->lock(true)->find();
                if (!$waitlist) throw new \RuntimeException('候补记录不存在');
                $progress = Waitlist::progress($waitlist->getData());
                $invite = !empty($params['invite']);
                if ($progress['stage'] === 'pending_order' && !$invite) return $progress;
                if ($progress['stage'] !== ($invite ? 'pending_order' : 'notified')) {
                    throw new \RuntimeException('候补阶段已变化，请重新核对');
                }
                [$ok, $reason] = Schedule::checkAvailabilityForUserWithReason((int)$waitlist->staff_id,
                    (string)$waitlist->schedule_date, (int)$waitlist->user_id, Schedule::TIME_SLOT_ALL);
                if (!$ok) throw new \RuntimeException($reason ?: '档期不可用');
                if ($invite) {
                    $sent = StationNotificationService::sendUnique((int)$waitlist->user_id, Notification::TYPE_ORDER,
                        '请确认候补预约', '请在候补截止前核对' . $waitlist->schedule_date . '的服务和报价，提交预约。',
                        StationNotificationService::TARGET_WAITLIST, (int)$waitlist->id, 0,
                        ['event' => 'waitlist_invite', 'instance' => (string)$waitlist->id]);
                    if (!$sent) throw new \RuntimeException('预约邀请发送失败，请重试');
                    return $progress;
                }
                $waitlist->save(['intent_time' => time(), 'update_time' => time()]);
                return Waitlist::progress($waitlist->getData());
            });
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }


    /**
     * @notes 标记失效
     * @param array $params
     * @return bool
     */
    public static function invalidate(array $params): bool
    {
        $waitlist = Waitlist::where('id', $params['id'])->find();

        if (!$waitlist) {
            self::setError('候补记录不存在');
            return false;
        }

        if ($waitlist->notify_status == Waitlist::NOTIFY_STATUS_ORDERED) {
            self::setError('已有建单或待核实记录，请核对候补详情');
            return false;
        }

        if ((int)$waitlist->notify_status === Waitlist::NOTIFY_STATUS_EXPIRED) {
            self::setError('该候补已是失效状态');
            return false;
        }
        $updated = Waitlist::where('id', $waitlist->id)->whereIn('notify_status', [Waitlist::NOTIFY_STATUS_PENDING, Waitlist::NOTIFY_STATUS_NOTIFIED])
            ->update(['notify_status' => Waitlist::NOTIFY_STATUS_EXPIRED, 'expire_time' => time(), 'update_time' => time()]);
        if (!$updated) self::setError('候补已变更，请刷新');
        return (bool)$updated;
    }

    /**
     * @notes 候补统计
     * @return array
     */
    public static function statistics(array $params = []): array
    {
        $staffId = (int)($params['staff_id'] ?? 0);
        $baseQuery = \app\common\model\schedule\Waitlist::where([]);
        if ($staffId > 0) {
            $baseQuery->where('staff_id', $staffId);
        }

        $total = (clone $baseQuery)->count();
        $waiting = (clone $baseQuery)->where('notify_status', \app\common\model\schedule\Waitlist::NOTIFY_STATUS_PENDING)->count();
        $notified = (clone $baseQuery)->where('notify_status', Waitlist::NOTIFY_STATUS_NOTIFIED)->count();
        $ordered = (clone $baseQuery)->where('notify_status', Waitlist::NOTIFY_STATUS_ORDERED)->where('order_id', '>', 0)->count();
        $pending = (clone $baseQuery)->where('notify_status', Waitlist::NOTIFY_STATUS_NOTIFIED)
            ->where('intent_time', '>', 0)->where('schedule_date', '>=', date('Y-m-d'))
            ->where(function ($q) { $q->where('expire_time', 0)->whereOr('expire_time', '>', time()); })->count();
        $expired = (clone $baseQuery)->where('notify_status', \app\common\model\schedule\Waitlist::NOTIFY_STATUS_EXPIRED)->count();

        return [
            'total' => $total,
            'waiting' => $waiting,
            'notified' => $notified,
            'converted' => $ordered,
            'pending_order' => $pending,
            'expired' => $expired,
        ];
    }
}
