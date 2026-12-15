<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 小程序端售后工单逻辑层
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\api\logic;

use app\common\logic\BaseLogic;
use app\common\model\aftersale\AfterSaleTicket;
use app\common\model\aftersale\AfterSaleTicketLog;
use app\common\model\aftersale\Complaint;
use app\common\model\aftersale\ServiceCallback;
use app\common\service\OrderNotificationService;

/**
 * 小程序端售后工单逻辑层
 * Class AfterSaleLogic
 * @package app\api\logic
 */
class AfterSaleLogic extends BaseLogic
{
    // ==================== 工单管理 ====================

    /**
     * @notes 获取工单列表
     * @param array $params
     * @return array
     */
    public static function getTicketLists(array $params): array
    {
        $page = (int)($params['page'] ?? 1);
        $limit = (int)($params['limit'] ?? 10);
        $status = $params['status'] ?? null;
        $userId = (int)$params['user_id'];
        $sharedOrderIds = \app\common\service\WeddingAccessService::getAccessibleOrderIds($userId, false);

        $query = AfterSaleTicket::where(function ($q) use ($userId, $sharedOrderIds) {
            $q->where('user_id', $userId);
            if (!empty($sharedOrderIds)) {
                $q->whereOr(function ($shared) use ($sharedOrderIds) {
                    $shared->where('order_id', 'in', $sharedOrderIds);
                });
            }
        });

        if ($status === 'unfinished') {
            $query->whereIn('status', [
                AfterSaleTicket::STATUS_PENDING,
                AfterSaleTicket::STATUS_PROCESSING,
                AfterSaleTicket::STATUS_CONFIRMING,
            ]);
        } elseif ($status !== null && $status !== '') {
            $query->where('status', $status);
        }

        $total = $query->count();
        $lists = $query->with(['order'])
            ->order('id', 'desc')
            ->page($page, $limit)
            ->select()
            ->toArray();

        foreach ($lists as &$item) {
            $ticket = AfterSaleTicket::find($item['id']);
            $item['type_desc'] = $ticket->type_desc ?? '';
            $item['priority_desc'] = $ticket->priority_desc ?? '';
            $item['status_desc'] = $ticket->status_desc ?? '';
            $item['order_info'] = AfterSaleTicket::buildOrderInfo((int)($item['order_id'] ?? 0));
            $item['create_time'] = self::formatDateTime($item['create_time'] ?? null, 'Y-m-d H:i');
        }

        return [
            'lists' => $lists,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
        ];
    }

    /**
     * @notes 获取工单详情
     * @param int $id
     * @param int $userId
     * @return array
     */
    public static function getTicketDetail(int $id, int $userId): array
    {
        $ticket = AfterSaleTicket::with(['order'])->where('id', $id)->find();
        if (!$ticket) {
            return [];
        }
        if ((int)$ticket->user_id !== $userId) {
            $orderId = (int)$ticket->order_id;
            $access = $orderId > 0 ? \app\common\service\WeddingAccessService::canAccessOrder($userId, $orderId) : ['allowed' => false, 'can_view_order' => false];
            if (!$access['allowed'] || !$access['can_view_order']) {
                return [];
            }
        }

        $data = $ticket->toArray();
        $data['type_desc'] = $ticket->type_desc;
        $data['priority_desc'] = $ticket->priority_desc;
        $data['status_desc'] = $ticket->status_desc;
        $data['order_info'] = AfterSaleTicket::buildOrderInfo((int)($data['order_id'] ?? 0));
        $data['create_time'] = self::formatDateTime($data['create_time'] ?? null, 'Y-m-d H:i:s');
        $data['logs'] = AfterSaleTicketLog::getLogsByTicket($id);

        return $data;
    }

    /**
     * @notes 创建工单
     * @param array $params
     * @return array|string
     */
    public static function createTicket(array $params)
    {
        $result = AfterSaleTicket::createTicket($params);
        if (!$result[0]) {
            return $result[1];
        }

        $ticket = $result[2];
        return ['id' => (int)$ticket->id, 'ticket_sn' => (string)$ticket->ticket_sn];
    }

    /**
     * @notes 取消工单
     * @param int $ticketId
     * @param int $userId
     * @return bool|string
     */
    public static function cancelTicket(int $ticketId, int $userId)
    {
        try {
            $ticket = AfterSaleTicket::where('id', $ticketId)->where('user_id', $userId)->find();
            if (!$ticket) {
                return '工单不存在';
            }

            if (!in_array($ticket->status, [AfterSaleTicket::STATUS_PENDING])) {
                return '当前状态不可取消';
            }

            $oldStatus = (int)$ticket->status;
            $ticket->status = AfterSaleTicket::STATUS_CANCELLED;
            $ticket->update_time = time();
            $ticket->save();

            AfterSaleTicketLog::addLog(
                $ticketId,
                1,
                $userId,
                'cancel',
                $oldStatus,
                AfterSaleTicket::STATUS_CANCELLED,
                '用户取消工单'
            );

            return true;
        } catch (\Exception $e) {
            return '取消失败：' . $e->getMessage();
        }
    }

    /**
     * @notes 确认完成
     * @param int $ticketId
     * @param int $userId
     * @param int $satisfaction
     * @param string $remark
     * @return bool|string
     */
    public static function confirmComplete(int $ticketId, int $userId, int $satisfaction = 5, string $remark = '')
    {
        $result = AfterSaleTicket::confirmComplete($ticketId, $userId, $satisfaction, $remark);
        if (!$result[0]) {
            return $result[1];
        }

        OrderNotificationService::notifyUserOnTicketCompleted($ticketId);
        return true;
    }

    /**
     * @notes 拒绝处理结果
     * @param int $ticketId
     * @param int $userId
     * @param string $reason
     * @return bool|string
     */
    public static function rejectComplete(int $ticketId, int $userId, string $reason = '')
    {
        $result = AfterSaleTicket::rejectComplete($ticketId, $userId, $reason);
        if (!$result[0]) {
            return $result[1];
        }

        return true;
    }

    // ==================== 投诉管理 ====================

    /**
     * @notes 获取投诉列表
     * @param array $params
     * @return array
     */
    public static function getComplaintLists(array $params): array
    {
        $page = (int)($params['page'] ?? 1);
        $limit = (int)($params['limit'] ?? 10);
        $status = $params['status'] ?? null;

        $userId = (int)$params['user_id'];
        $sharedOrderIds = \app\common\service\WeddingAccessService::getActiveCoupleOrderIds($userId);

        // 私密投诉默认仅本人可见；仅当发起人显式勾选 share_with_partner=1 时，同婚礼有效伴侣方可见
        $query = Complaint::where(function ($q) use ($userId, $sharedOrderIds) {
            $q->where('user_id', $userId);
            if (!empty($sharedOrderIds)) {
                $q->whereOr(function ($shared) use ($sharedOrderIds) {
                    $shared->where('share_with_partner', 1)->whereIn('order_id', $sharedOrderIds);
                });
            }
        });

        if ($status === 'unfinished') {
            $query->where(function ($q) {
                $q->whereIn('status', [
                    Complaint::STATUS_PENDING,
                    Complaint::STATUS_PROCESSING,
                    Complaint::STATUS_APPEALED,
                ])->whereOr(function ($subQuery) {
                    $subQuery->where('status', Complaint::STATUS_HANDLED)
                        ->whereRaw('(satisfaction IS NULL OR satisfaction = 0)');
                });
            });
        } elseif ($status !== null && $status !== '') {
            $query->where('status', $status);
        }

        $total = $query->count();
        $lists = $query->with(['staff', 'order'])
            ->order('id', 'desc')
            ->page($page, $limit)
            ->select()
            ->toArray();

        foreach ($lists as &$item) {
            $complaint = Complaint::find($item['id']);
            $item['type_desc'] = $complaint->type_desc ?? '';
            $item['level_desc'] = $complaint->level_desc ?? '';
            $item['status_desc'] = $complaint->status_desc ?? '';
            $item['create_time'] = self::formatDateTime($item['create_time'] ?? null, 'Y-m-d H:i');
        }

        return [
            'lists' => $lists,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
        ];
    }

    /**
     * @notes 获取投诉详情
     * @param int $id
     * @param int $userId
     * @return array
     */
    public static function getComplaintDetail(int $id, int $userId): array
    {
        $complaint = Complaint::with(['staff', 'order'])->where('id', $id)->find();
        if (!$complaint) {
            return [];
        }
        if ((int)$complaint->user_id !== $userId) {
            if ((int)($complaint->share_with_partner ?? 0) !== 1 || (int)$complaint->order_id <= 0) {
                return [];
            }
            $access = \app\common\service\WeddingAccessService::canAccessOrder($userId, (int)$complaint->order_id);
            if (!$access['allowed'] || !$access['can_edit_prep']) {
                return [];
            }
        }

        $data = $complaint->toArray();
        $data['type_desc'] = $complaint->type_desc;
        $data['level_desc'] = $complaint->level_desc;
        $data['status_desc'] = $complaint->status_desc;
        $data['create_time'] = self::formatDateTime($data['create_time'] ?? null, 'Y-m-d H:i:s');

        return $data;
    }

    /**
     * @notes 提交投诉
     * @param array $params
     * @return bool|string
     */
    public static function submitComplaint(array $params)
    {
        $result = Complaint::submitComplaint($params);
        if (!$result[0]) {
            return $result[1];
        }
        return true;
    }

    /**
     * @notes 评价投诉处理满意度
     * @param int $complaintId
     * @param int $userId
     * @param int $satisfaction
     * @return bool|string
     */
    public static function rateComplaintSatisfaction(int $complaintId, int $userId, int $satisfaction)
    {
        $result = Complaint::rateSatisfaction($complaintId, $userId, $satisfaction);
        if (!$result[0]) {
            return $result[1];
        }
        return true;
    }

    // ==================== 回访问卷 ====================

    /**
     * @notes 获取回访列表
     * @param array $params
     * @return array
     */
    public static function getCallbackLists(array $params): array
    {
        $page = (int)($params['page'] ?? 1);
        $limit = (int)($params['limit'] ?? 10);
        $status = $params['status'] ?? null;

        $query = ServiceCallback::where('user_id', $params['user_id'])
            ->where('method', ServiceCallback::METHOD_QUESTIONNAIRE);  // 只显示问卷类型

        if ($status !== null && $status !== '') {
            $query->where('status', $status);
        }

        $total = $query->count();
        $lists = $query->with(['staff', 'order'])
            ->order('id', 'desc')
            ->page($page, $limit)
            ->select()
            ->toArray();

        foreach ($lists as &$item) {
            $callback = ServiceCallback::find($item['id']);
            $item['type_desc'] = $callback->type_desc ?? '';
            $item['status_desc'] = $callback->status_desc ?? '';
            $item['create_time'] = self::formatDateTime($item['create_time'] ?? null, 'Y-m-d H:i');
            $item['plan_time'] = self::formatDateTime($item['plan_time'] ?? null, 'Y-m-d H:i');
        }

        return [
            'lists' => $lists,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
        ];
    }

    /**
     * @notes 获取回访问卷
     * @param int $callbackId
     * @param int $userId
     * @return array
     */
    public static function getQuestionnaire(int $callbackId, int $userId): array
    {
        $callback = ServiceCallback::with(['staff', 'order'])->where('id', $callbackId)->where('user_id', $userId)->find();
        if (!$callback) {
            return [];
        }

        if ((int)$callback->method !== ServiceCallback::METHOD_QUESTIONNAIRE) {
            return [];
        }

        // 获取问卷配置，优先匹配回访类型，缺省回落到服务后通用问卷。
        $questionnaire = ServiceCallback::getActiveQuestionnaireByType((int)$callback->type);

        $data = $callback->toArray();
        $data['type_desc'] = $callback->type_desc;
        $data['status_desc'] = $callback->status_desc;
        $data['questionnaire'] = null;

        if ($questionnaire) {
            $data['questionnaire'] = [
                'id' => $questionnaire['id'],
                'title' => $questionnaire['title'],
                'description' => $questionnaire['description'],
                'questions' => $questionnaire['questions'] ?? [],
            ];
        }

        return $data;
    }

    /**
     * @notes 提交回访问卷
     * @param int $callbackId
     * @param int $userId
     * @param array $answers
     * @return bool|string
     */
    public static function submitQuestionnaire(int $callbackId, int $userId, array $answers)
    {
        $result = ServiceCallback::submitQuestionnaire($callbackId, $userId, $answers);
        if (!$result[0]) {
            return $result[1];
        }
        return true;
    }

    // ==================== 统计 ====================

    /**
     * @notes 获取用户售后统计
     * @param int $userId
     * @return array
     */
    public static function getUserStatistics(int $userId): array
    {
        $ticketPending = AfterSaleTicket::where('user_id', $userId)
            ->where('status', AfterSaleTicket::STATUS_PENDING)
            ->count();
        $ticketProcessing = AfterSaleTicket::where('user_id', $userId)
            ->where('status', AfterSaleTicket::STATUS_PROCESSING)
            ->count();
        $ticketConfirming = AfterSaleTicket::where('user_id', $userId)
            ->where('status', AfterSaleTicket::STATUS_CONFIRMING)
            ->count();
        $ticketUnfinished = $ticketPending + $ticketProcessing + $ticketConfirming;

        $complaintPending = Complaint::where('user_id', $userId)
            ->where('status', Complaint::STATUS_PENDING)
            ->count();
        $complaintProcessing = Complaint::where('user_id', $userId)
            ->where('status', Complaint::STATUS_PROCESSING)
            ->count();
        $complaintAppealed = Complaint::where('user_id', $userId)
            ->where('status', Complaint::STATUS_APPEALED)
            ->count();
        $complaintRatePending = Complaint::where('user_id', $userId)
            ->where('status', Complaint::STATUS_HANDLED)
            ->whereRaw('(satisfaction IS NULL OR satisfaction = 0)')
            ->count();
        $complaintUnfinished = $complaintPending + $complaintProcessing + $complaintAppealed + $complaintRatePending;

        $callbackPending = ServiceCallback::where('user_id', $userId)
            ->where('method', ServiceCallback::METHOD_QUESTIONNAIRE)
            ->where('status', ServiceCallback::STATUS_PENDING)
            ->count();
        $unfinishedTotal = $ticketUnfinished + $complaintUnfinished + $callbackPending;

        return [
            'ticket' => [
                'total' => AfterSaleTicket::where('user_id', $userId)->count(),
                'pending' => $ticketUnfinished,
                'wait_assign' => $ticketPending,
                'processing' => $ticketProcessing,
                'confirming' => $ticketConfirming,
                'unfinished' => $ticketUnfinished,
            ],
            'complaint' => [
                'total' => Complaint::where('user_id', $userId)->count(),
                'pending' => $complaintUnfinished,
                'wait_accept' => $complaintPending,
                'processing' => $complaintProcessing,
                'appealed' => $complaintAppealed,
                'rate_pending' => $complaintRatePending,
                'unfinished' => $complaintUnfinished,
            ],
            'callback' => [
                'total' => ServiceCallback::where('user_id', $userId)->where('method', ServiceCallback::METHOD_QUESTIONNAIRE)->count(),
                'pending' => $callbackPending,
                'unfinished' => $callbackPending,
            ],
            'unfinished_total' => $unfinishedTotal,
        ];
    }

    /**
     * @notes 解析时间值，兼容时间戳和日期字符串
     * @param mixed $value
     * @return int
     */
    private static function parseTimestampValue($value): int
    {
        if ($value === null || $value === '' || $value === false) {
            return 0;
        }

        if (is_numeric($value)) {
            return (int)$value;
        }

        $timestamp = strtotime((string)$value);
        return $timestamp === false ? 0 : $timestamp;
    }

    /**
     * @notes 安全格式化时间
     * @param mixed $value
     * @param string $format
     * @return string
     */
    private static function formatDateTime($value, string $format): string
    {
        $timestamp = self::parseTimestampValue($value);
        return $timestamp > 0 ? date($format, $timestamp) : '';
    }
}
