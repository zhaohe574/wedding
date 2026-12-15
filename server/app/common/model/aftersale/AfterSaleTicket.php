<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 售后工单模型
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\model\aftersale;

use app\common\model\BaseModel;
use app\common\model\ContentMediaCheckTask;
use app\common\model\order\Order;
use app\common\model\order\OrderItem;
use app\common\model\staff\Staff;
use app\common\model\user\User;
use app\common\service\MediaCheckService;
use think\facade\Db;
use think\facade\Log;

/**
 * 售后工单模型
 * Class AfterSaleTicket
 * @package app\common\model\aftersale
 */
class AfterSaleTicket extends BaseModel
{
    protected $name = 'after_sale_ticket';

    // 工单类型
    const TYPE_COMPLAINT = 1;   // 投诉
    const TYPE_CONSULT = 2;     // 咨询
    const TYPE_AFTER_SALE = 3;  // 售后
    const TYPE_SUGGEST = 4;     // 建议
    const TYPE_OTHER = 5;       // 其他

    // 优先级
    const PRIORITY_LOW = 1;     // 低
    const PRIORITY_MEDIUM = 2;  // 中
    const PRIORITY_HIGH = 3;    // 高
    const PRIORITY_URGENT = 4;  // 紧急

    // 工单状态
    const STATUS_PENDING = 0;       // 待分配
    const STATUS_PROCESSING = 1;    // 处理中
    const STATUS_CONFIRMING = 2;    // 待确认
    const STATUS_COMPLETED = 3;     // 已完成
    const STATUS_CLOSED = 4;        // 已关闭
    const STATUS_CANCELLED = 5;     // 已取消

    // 来源
    const SOURCE_MINIAPP = 1;   // 小程序
    const SOURCE_ADMIN = 2;     // 后台
    const SOURCE_PHONE = 3;     // 电话

    /**
     * @notes 关联订单
     * @return \think\model\relation\BelongsTo
     */
    public function order()
    {
        return $this->belongsTo(Order::class, 'order_id', 'id');
    }

    /**
     * @notes 关联用户
     * @return \think\model\relation\BelongsTo
     */
    public function user()
    {
        return $this->belongsTo(User::class, 'user_id', 'id')
            ->field('id,nickname,avatar,mobile');
    }

    /**
     * @notes 关联处理人
     * @return \think\model\relation\BelongsTo
     */
    public function assignAdmin()
    {
        return $this->belongsTo('app\common\model\auth\Admin', 'assign_admin_id', 'id')
            ->field('id,name,avatar');
    }

    /**
     * @notes 工单类型描述获取器
     * @param $value
     * @param $data
     * @return string
     */
    public function getTypeDescAttr($value, $data): string
    {
        $map = [
            self::TYPE_COMPLAINT => '投诉',
            self::TYPE_CONSULT => '咨询',
            self::TYPE_AFTER_SALE => '售后',
            self::TYPE_SUGGEST => '建议',
            self::TYPE_OTHER => '其他',
        ];
        return $map[$data['type']] ?? '未知';
    }

    /**
     * @notes 优先级描述获取器
     * @param $value
     * @param $data
     * @return string
     */
    public function getPriorityDescAttr($value, $data): string
    {
        $map = [
            self::PRIORITY_LOW => '低',
            self::PRIORITY_MEDIUM => '中',
            self::PRIORITY_HIGH => '高',
            self::PRIORITY_URGENT => '紧急',
        ];
        return $map[$data['priority']] ?? '未知';
    }

    /**
     * @notes 状态描述获取器
     * @param $value
     * @param $data
     * @return string
     */
    public function getStatusDescAttr($value, $data): string
    {
        $map = [
            self::STATUS_PENDING => '待分配',
            self::STATUS_PROCESSING => '处理中',
            self::STATUS_CONFIRMING => '待确认',
            self::STATUS_COMPLETED => '已完成',
            self::STATUS_CLOSED => '已关闭',
            self::STATUS_CANCELLED => '已取消',
        ];
        return $map[$data['status']] ?? '未知';
    }

    /**
     * @notes 图片获取器
     * @param $value
     * @return array
     */
    public function getImagesAttr($value): array
    {
        return $value ? json_decode($value, true) : [];
    }

    /**
     * @notes 图片设置器
     * @param $value
     * @return string
     */
    public function setImagesAttr($value): string
    {
        return is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : $value;
    }

    /**
     * @notes 生成工单编号
     * @return string
     */
    public static function generateTicketSn(): string
    {
        return 'TK' . date('YmdHis') . str_pad((string)mt_rand(1, 9999), 4, '0', STR_PAD_LEFT);
    }

    /**
     * @notes 创建工单
     * @param array $data
     * @return array [bool $success, string $message, AfterSaleTicket|null $ticket]
     */
    public static function createTicket(array $data): array
    {
        $userId = (int)($data['user_id'] ?? 0);
        if ($userId <= 0) {
            return [false, '用户不存在', null];
        }

        $key = trim((string)($data['submit_key'] ?? ''));
        if (trim((string)($data['title'] ?? '')) === '') return [false, '请填写工单标题', null];
        $orderId = (int)($data['order_id'] ?? 0);
        $order = null;
        $weddingId = 0;
        if ($orderId > 0) {
            $access = \app\common\service\WeddingAccessService::canAccessOrder($userId, $orderId);
            if (!$access['allowed'] || !$access['can_view_order']) {
                return [false, '关联订单不存在', null];
            }
            $order = Order::where('id', $orderId)->find();
            if (!$order) {
                return [false, '关联订单不存在', null];
            }
            $weddingId = (int)($access['wedding_id'] ?? 0);
        }

        Db::startTrans();
        try {
            if ($key !== '') {
                // 锁住提交人，避免弱网重试并发创建两份工单。
                Db::name('user')->where('id', $userId)->lock(true)->find();
                $existing = self::where('user_id', $userId)->where('submit_key', $key)->lock(true)->find();
                if ($existing) {
                    Db::commit();
                    if ((int)$existing->order_id !== $orderId || (int)$existing->getData('type') !== (int)($data['type'] ?? self::TYPE_AFTER_SALE)
                        || $existing->title !== $data['title'] || (string)$existing->content !== (string)($data['content'] ?? '')
                        || (int)$existing->priority !== (int)($data['priority'] ?? self::PRIORITY_MEDIUM)
                        || $existing->contact_name !== ($data['contact_name'] ?? '')
                        || $existing->contact_phone !== ($data['contact_phone'] ?? $data['contact_mobile'] ?? '')
                        || $existing->images !== ($data['images'] ?? [])) {
                        return [false, '本次申请内容已变更，请核对工单列表', null];
                    }
                    return [true, '已提交', $existing];
                }
            }
            // 计算截止时间（根据优先级）
            $deadlineHours = [
                self::PRIORITY_LOW => 72,
                self::PRIORITY_MEDIUM => 48,
                self::PRIORITY_HIGH => 24,
                self::PRIORITY_URGENT => 4,
            ];
            $priority = $data['priority'] ?? self::PRIORITY_MEDIUM;
            $deadline = time() + ($deadlineHours[$priority] ?? 48) * 3600;
            $autoAssign = self::resolveAutoAssignByOrder($orderId);
            $assignAdminId = (int)($autoAssign['admin_id'] ?? 0);
            $initialStatus = $assignAdminId > 0 ? self::STATUS_PROCESSING : self::STATUS_PENDING;
            $now = time();

            $ticket = self::create([
                'ticket_sn' => self::generateTicketSn(),
                'submit_key' => $key === '' ? null : $key,
                'wedding_id' => $weddingId,
                'order_id' => $orderId,
                'user_id' => $userId,
                'type' => $data['type'] ?? self::TYPE_AFTER_SALE,
                'priority' => $priority,
                'title' => $data['title'],
                'content' => $data['content'] ?? '',
                'images' => $data['images'] ?? [],
                'contact_name' => $data['contact_name'] ?? '',
                'contact_phone' => $data['contact_phone'] ?? ($data['contact_mobile'] ?? ''),
                'status' => $initialStatus,
                'assign_admin_id' => $assignAdminId,
                'assign_time' => $assignAdminId > 0 ? $now : 0,
                'deadline' => $deadline,
                'source' => $data['source'] ?? self::SOURCE_MINIAPP,
                'create_time' => $now,
                'update_time' => $now,
            ]);

            // 记录日志
            AfterSaleTicketLog::addLog($ticket->id, 1, $userId, 'create', 0, $initialStatus, '创建工单');
            if ($assignAdminId > 0) {
                $staffName = trim((string)($autoAssign['staff_name'] ?? ''));
                $content = '根据关联订单自动分配给主套餐服务人员';
                if ($staffName !== '') {
                    $content .= '：' . $staffName;
                }
                AfterSaleTicketLog::addLog($ticket->id, 3, 0, 'auto_assign', self::STATUS_PENDING, self::STATUS_PROCESSING, $content);
            }

            \app\common\service\OrderNotificationService::notifyUserOnTicketCreated((int)$ticket->id);
            if ($assignAdminId > 0) {
                \app\common\service\OrderNotificationService::notifyAssigneeOnTicketAssigned((int)$ticket->id, $assignAdminId);
            } else {
                \app\common\service\OrderNotificationService::notifyInternalOnTicketCreated((int)$ticket->id);
            }
            Db::commit();

            // 工单图片异步送检；失败只记日志，不影响工单创建
            try {
                $images = (array)($ticket->images ?? []);
                if (!empty($images)) {
                    MediaCheckService::submit(
                        $userId,
                        $images,
                        ContentMediaCheckTask::BIZ_TICKET,
                        (int)$ticket->id
                    );
                }
            } catch (\Throwable $e) {
                Log::warning('工单图片安全检测提交失败：ticket_id=' . $ticket->id . '，message=' . $e->getMessage());
            }

            return [true, '工单创建成功', $ticket];
        } catch (\Exception $e) {
            Db::rollback();
            return [false, '创建失败：' . $e->getMessage(), null];
        }
    }

    /**
     * @notes 构建工单关联订单展示信息
     * @param int $orderId
     * @return array
     */
    public static function buildOrderInfo(int $orderId): array
    {
        $empty = [
            'id' => $orderId,
            'order_sn' => '',
            'order_status' => '',
            'order_status_desc' => '',
            'service_date' => '',
            'service_address' => '',
            'contact_name' => '',
            'contact_mobile' => '',
            'package_name' => '',
            'staff_id' => 0,
            'staff_name' => '',
            'exists' => false,
        ];

        if ($orderId <= 0) {
            return $empty;
        }

        $order = Order::find($orderId);
        if (!$order) {
            return $empty;
        }

        $mainItem = self::getMainOrderItem($orderId);
        return [
            'id' => (int)$order->id,
            'order_sn' => (string)($order->order_sn ?? ''),
            'order_status' => (int)($order->order_status ?? -1),
            'order_status_desc' => Order::getStatusText((int)($order->order_status ?? -1)),
            'service_date' => (string)($order->service_date ?? ''),
            'service_address' => self::buildServiceAddress($order),
            'contact_name' => (string)($order->contact_name ?? ''),
            'contact_mobile' => (string)($order->contact_mobile ?? ''),
            'package_name' => (string)($mainItem['package_name'] ?? ''),
            'staff_id' => (int)($mainItem['staff_id'] ?? 0),
            'staff_name' => (string)($mainItem['staff_name'] ?? ''),
            'exists' => true,
        ];
    }

    /**
     * @notes 根据关联订单解析自动分配处理人
     * @param int $orderId
     * @return array
     */
    private static function resolveAutoAssignByOrder(int $orderId): array
    {
        if ($orderId <= 0) {
            return ['admin_id' => 0, 'staff_id' => 0, 'staff_name' => ''];
        }

        $mainItem = self::getMainOrderItem($orderId);
        $staffId = (int)($mainItem['staff_id'] ?? 0);
        if ($staffId <= 0) {
            return ['admin_id' => 0, 'staff_id' => 0, 'staff_name' => ''];
        }

        $staff = Staff::field('id,name,admin_id')->find($staffId);
        $adminId = (int)($staff->admin_id ?? 0);
        return [
            'admin_id' => $adminId,
            'staff_id' => $staffId,
            'staff_name' => (string)($staff->name ?? ($mainItem['staff_name'] ?? '')),
        ];
    }

    /**
     * @notes 获取订单主服务项
     * @param int $orderId
     * @return array
     */
    public static function getMainOrderItem(int $orderId): array
    {
        if ($orderId <= 0) {
            return [];
        }

        $item = OrderItem::where('order_id', $orderId)
            ->where('item_type', OrderItem::TYPE_SERVICE)
            ->order('id', 'asc')
            ->find();
        if (!$item) {
            $item = OrderItem::where('order_id', $orderId)
                ->where('staff_id', '>', 0)
                ->order('id', 'asc')
                ->find();
        }

        return $item ? $item->toArray() : [];
    }

    /**
     * @notes 拼接订单服务地址
     * @param Order $order
     * @return string
     */
    private static function buildServiceAddress(Order $order): string
    {
        $parts = array_filter([
            trim((string)($order->service_province ?? '')),
            trim((string)($order->service_city ?? '')),
            trim((string)($order->service_district ?? '')),
            trim((string)($order->service_address ?? '')),
        ]);
        return implode('', $parts);
    }

    /**
     * @notes 分配工单
     * @param int $ticketId
     * @param int $adminId
     * @param int $operatorId
     * @return array [bool $success, string $message]
     */
    public static function assignTicket(int $ticketId, int $adminId, int $operatorId): array
    {
        Db::startTrans();
        try {
            $ticket = self::find($ticketId);
            if (!$ticket) {
                return [false, '工单不存在'];
            }

            if ($ticket->status != self::STATUS_PENDING) {
                return [false, '当前状态不可分配'];
            }

            $oldStatus = $ticket->status;
            $ticket->assign_admin_id = $adminId;
            $ticket->assign_time = time();
            $ticket->status = self::STATUS_PROCESSING;
            $ticket->update_time = time();
            $ticket->save();

            // 记录日志
            $admin = \app\common\model\auth\Admin::field('id,name,account')->find($adminId);
            $adminName = trim((string)($admin->name ?? $admin->account ?? ''));
            $content = $adminName !== '' ? '分配工单给' . $adminName : '分配工单';
            AfterSaleTicketLog::addLog($ticketId, 2, $operatorId, 'assign', $oldStatus, self::STATUS_PROCESSING, $content);

            \app\common\service\OrderNotificationService::notifyUserOnTicketAccepted($ticketId);
            \app\common\service\OrderNotificationService::notifyAssigneeOnTicketAssigned($ticketId, $adminId);
            Db::commit();
            return [true, '分配成功'];
        } catch (\Exception $e) {
            Db::rollback();
            return [false, '分配失败：' . $e->getMessage()];
        }
    }

    /**
     * @notes 处理工单
     * @param int $ticketId
     * @param int $adminId
     * @param string $result
     * @return array [bool $success, string $message]
     */
    public static function handleTicket(int $ticketId, int $adminId, string $result): array
    {
        Db::startTrans();
        try {
            $ticket = self::find($ticketId);
            if (!$ticket) {
                return [false, '工单不存在'];
            }

            if ($ticket->status != self::STATUS_PROCESSING) {
                return [false, '当前状态不可处理'];
            }

            $oldStatus = $ticket->status;
            $ticket->handle_result = $result;
            $ticket->handle_time = time();
            $ticket->status = self::STATUS_CONFIRMING;
            $ticket->update_time = time();
            $ticket->save();

            // 记录日志
            AfterSaleTicketLog::addLog($ticketId, 2, $adminId, 'handle', $oldStatus, self::STATUS_CONFIRMING, '处理工单：' . $result);

            \app\common\service\OrderNotificationService::notifyUserOnTicketPendingConfirm($ticketId);
            Db::commit();
            return [true, '处理成功'];
        } catch (\Exception $e) {
            Db::rollback();
            return [false, '处理失败：' . $e->getMessage()];
        }
    }

    /**
     * @notes 用户确认完成
     * @param int $ticketId
     * @param int $userId
     * @param int $satisfaction
     * @param string $remark
     * @return array [bool $success, string $message]
     */
    public static function confirmComplete(int $ticketId, int $userId, int $satisfaction = 5, string $remark = ''): array
    {
        Db::startTrans();
        try {
            $ticket = self::find($ticketId);
            if (!$ticket) {
                return [false, '工单不存在'];
            }

            if ($ticket->user_id != $userId) {
                return [false, '无权操作此工单'];
            }

            if ($ticket->status != self::STATUS_CONFIRMING) {
                return [false, '当前状态不可确认'];
            }

            $oldStatus = $ticket->status;
            $ticket->status = self::STATUS_COMPLETED;
            $ticket->satisfaction = $satisfaction;
            $ticket->satisfaction_remark = $remark;
            $ticket->update_time = time();
            $ticket->save();

            // 记录日志
            AfterSaleTicketLog::addLog($ticketId, 1, $userId, 'confirm', $oldStatus, self::STATUS_COMPLETED, '用户确认完成，满意度：' . $satisfaction . '星');

            \app\common\service\OrderNotificationService::notifyUserOnTicketCompleted($ticketId);
            Db::commit();
            return [true, '确认成功'];
        } catch (\Exception $e) {
            Db::rollback();
            return [false, '确认失败：' . $e->getMessage()];
        }
    }

    /**
     * @notes 用户拒绝处理结果，退回继续处理
     * @param int $ticketId
     * @param int $userId
     * @param string $reason
     * @return array [bool $success, string $message]
     */
    public static function rejectComplete(int $ticketId, int $userId, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '') {
            return [false, '请填写拒绝原因'];
        }

        Db::startTrans();
        try {
            $ticket = self::find($ticketId);
            if (!$ticket) {
                Db::rollback();
                return [false, '工单不存在'];
            }

            if ($ticket->user_id != $userId) {
                Db::rollback();
                return [false, '无权操作此工单'];
            }

            if ($ticket->status != self::STATUS_CONFIRMING) {
                Db::rollback();
                return [false, '当前状态不可拒绝'];
            }

            $oldStatus = $ticket->status;
            $ticket->status = self::STATUS_PROCESSING;
            $ticket->update_time = time();
            $ticket->save();

            // 记录日志
            AfterSaleTicketLog::addLog($ticketId, 1, $userId, 'reject_confirm', $oldStatus, self::STATUS_PROCESSING, '用户拒绝处理结果：' . $reason);

            Db::commit();
            return [true, '已退回处理'];
        } catch (\Exception $e) {
            Db::rollback();
            return [false, '拒绝失败：' . $e->getMessage()];
        }
    }

    /**
     * @notes 关闭工单
     * @param int $ticketId
     * @param int $adminId
     * @param string $reason
     * @return array [bool $success, string $message]
     */
    public static function closeTicket(int $ticketId, int $adminId, string $reason): array
    {
        Db::startTrans();
        try {
            $ticket = self::find($ticketId);
            if (!$ticket) {
                return [false, '工单不存在'];
            }

            if ($ticket->status == self::STATUS_COMPLETED || $ticket->status == self::STATUS_CLOSED) {
                return [false, '当前状态不可关闭'];
            }

            $oldStatus = $ticket->status;
            $ticket->status = self::STATUS_CLOSED;
            $ticket->close_reason = $reason;
            $ticket->close_time = time();
            $ticket->update_time = time();
            $ticket->save();

            // 记录日志
            AfterSaleTicketLog::addLog($ticketId, 2, $adminId, 'close', $oldStatus, self::STATUS_CLOSED, '关闭工单：' . $reason);

            \app\common\service\OrderNotificationService::notifyUserOnTicketClosed($ticketId);
            Db::commit();
            return [true, '关闭成功'];
        } catch (\Exception $e) {
            Db::rollback();
            return [false, '关闭失败：' . $e->getMessage()];
        }
    }

    /**
     * @notes 升级工单
     * @param int $ticketId
     * @param int $operatorId
     * @return array [bool $success, string $message]
     */
    public static function escalateTicket(int $ticketId, int $operatorId): array
    {
        Db::startTrans();
        try {
            $ticket = self::find($ticketId);
            if (!$ticket) {
                return [false, '工单不存在'];
            }

            // 升级优先级
            $newPriority = min($ticket->priority + 1, self::PRIORITY_URGENT);
            $ticket->priority = $newPriority;
            $ticket->escalate_level = $ticket->escalate_level + 1;
            $ticket->escalate_time = time();
            $ticket->update_time = time();
            $ticket->save();

            // 记录日志
            AfterSaleTicketLog::addLog($ticketId, 3, $operatorId, 'escalate', $ticket->status, $ticket->status, '工单升级，当前优先级：' . $newPriority);

            Db::commit();
            return [true, '升级成功'];
        } catch (\Exception $e) {
            Db::rollback();
            return [false, '升级失败：' . $e->getMessage()];
        }
    }

    /**
     * @notes 获取统计数据
     * @return array
     */
    public static function getStatistics(): array
    {
        $today = strtotime(date('Y-m-d'));
        $todayEnd = $today + 86400;
        $waitAssign = self::where('status', self::STATUS_PENDING)->count();
        $processing = self::where('status', self::STATUS_PROCESSING)->count();
        $confirming = self::where('status', self::STATUS_CONFIRMING)->count();
        $unfinished = $waitAssign + $processing + $confirming;

        return [
            'total' => self::count(),
            'pending' => $unfinished,
            'wait_assign' => $waitAssign,
            'processing' => $processing,
            'confirming' => $confirming,
            'unfinished' => $unfinished,
            'completed' => self::where('status', self::STATUS_COMPLETED)->count(),
            'today_new' => self::where('create_time', '>=', $today)->where('create_time', '<', $todayEnd)->count(),
            'overtime' => self::where('is_overtime', 1)->whereNotIn('status', [self::STATUS_COMPLETED, self::STATUS_CLOSED, self::STATUS_CANCELLED])->count(),
        ];
    }
}
