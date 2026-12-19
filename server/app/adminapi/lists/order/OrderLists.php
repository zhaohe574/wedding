<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 订单列表
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\adminapi\lists\order;

use app\adminapi\lists\BaseAdminDataLists;
use app\adminapi\logic\order\OrderLogic;
use app\common\lists\ListsExcelInterface;
use app\common\lists\ListsSearchInterface;
use app\common\model\order\Order;
use app\common\model\order\OrderChange;
use app\common\model\order\OrderItem;
use app\common\service\OrderRefundService;
use think\facade\Db;

/**
 * 订单列表
 * Class OrderLists
 * @package app\adminapi\lists\order
 */
class OrderLists extends BaseAdminDataLists implements ListsExcelInterface, ListsSearchInterface
{
    /**
     * @notes 搜索条件
     * @return array
     */
    public function setSearch(): array
    {
        return [
            '=' => ['order_status', 'pay_status', 'pay_type', 'order_type', 'source'],
            '%like%' => ['order_sn', 'contact_name', 'contact_mobile'],
            'between_time' => 'create_time',
        ];
    }

    /** 工作台和订单页共用同一组可审核订单，兼容历史凭证。 */
    public static function pendingVoucherIds(): array
    {
        return Order::whereNotIn('order_status', [Order::STATUS_CANCELLED, Order::STATUS_USER_DELETED])
            ->where(function ($query) {
                $query->whereIn('id', function ($sub) {
                    $sub->name('order_receipt_request')->whereNotNull('pending_order_id')->where('pay_voucher', '<>', '')->field('pending_order_id');
                })->whereOr(function ($legacy) {
                    $legacy->where('pay_voucher_status', Order::VOUCHER_STATUS_PENDING)
                        ->where('pay_voucher', '<>', '')->where('payment_channel', Order::PAYMENT_CHANNEL_OFFLINE)
                        ->where('order_status', Order::STATUS_PENDING_PAY);
                });
            })->column('id');
    }

    public static function nearServiceConditions(): array
    {
        return [
            ['service_date', 'between', [date('Y-m-d'), date('Y-m-d', strtotime('+7 days'))]],
            ['order_status', 'in', [Order::STATUS_PENDING_CONFIRM, Order::STATUS_PENDING_PAY, Order::STATUS_PENDING_SERVICE]],
            ['balance_paid', '=', 0], ['deposit_amount', '>', 0], ['deposit_paid', '=', 1],
        ];
    }

    /**
     * @notes 额外搜索条件
     * @return array
     */
    public function queryWhere(): array
    {
        $where = [];
        $orderStatus = $this->params['order_status'] ?? '';

        // 未主动筛选状态时，默认排除已取消和用户已删除订单
        if ($orderStatus === '' || $orderStatus === null) {
            $where[] = ['order_status', '<>', Order::STATUS_CANCELLED];
            $where[] = ['order_status', '<>', Order::STATUS_USER_DELETED];
        }

        // 用户ID搜索
        if (!empty($this->params['user_id'])) {
            $where[] = ['user_id', '=', $this->params['user_id']];
        }

        // 用户昵称/手机号搜索
        if (!empty($this->params['user_keyword'])) {
            $userIds = \app\common\model\user\User::where('nickname|mobile', 'like', '%' . $this->params['user_keyword'] . '%')
                ->column('id');
            if (!empty($userIds)) {
                $where[] = ['user_id', 'in', $userIds];
            } else {
                $where[] = ['user_id', '=', 0]; // 无匹配用户
            }
        }

        // 金额范围
        if (!empty($this->params['min_amount'])) {
            $where[] = ['pay_amount', '>=', $this->params['min_amount']];
        }
        if (!empty($this->params['max_amount'])) {
            $where[] = ['pay_amount', '<=', $this->params['max_amount']];
        }

        if (($this->params['payment_mode'] ?? '') !== '') {
            if ($this->params['payment_mode'] === 'deposit') {
                $where[] = ['deposit_amount', '>', 0];
            }
            if ($this->params['payment_mode'] === 'full') {
                $where[] = ['deposit_amount', '=', 0];
            }
        }

        if (($this->params['deposit_paid'] ?? '') !== '') {
            $where[] = ['deposit_paid', '=', (int) $this->params['deposit_paid']];
        }

        if (($this->params['balance_paid'] ?? '') !== '') {
            $where[] = ['balance_paid', '=', (int) $this->params['balance_paid']];
        }

        if ((int)($this->params['has_voucher_pending'] ?? 0) === 1) {
            $where[] = ['id', 'in', self::pendingVoucherIds() ?: [0]];
        }
        if ((int)($this->params['near_service'] ?? 0) === 1) {
            $where = array_merge($where, self::nearServiceConditions());
        }

        if (($this->params['receipt_pending'] ?? '') !== '') {
            if ((int)$this->params['receipt_pending'] === 1) {
                $where[] = ['id', 'in', function ($subQuery) {
                    $subQuery->name('order_receipt_request')->where('status', 0)->field('order_id');
                }];
            }
        }

        if (($this->params['pay_voucher_status'] ?? '') !== '') {
            $where[] = ['pay_voucher_status', '=', (int)$this->params['pay_voucher_status']];
        }

        // 业务范围：全部 / 正常订单 / 商单
        $bizScope = trim((string)($this->params['biz_scope'] ?? ''));
        if ($bizScope === 'normal') {
            $where[] = ['order_type', '<>', Order::TYPE_COMMERCIAL];
        } elseif ($bizScope === 'commercial') {
            $where[] = ['order_type', '=', Order::TYPE_COMMERCIAL];
        }

        return $where;
    }

    /**
     * @notes 列表
     * @return array
     */
    public function lists(): array
    {
        $query = Order::with([
            'user' => function ($query) {
                $query->field('id, nickname, avatar, mobile');
            }
        ])
            ->where($this->searchWhere)
            ->where($this->queryWhere());

        $staffScopeId = $this->getStaffScopeId();
        if ($staffScopeId > 0) {
            $query->with([
                'items' => function ($itemQuery) use ($staffScopeId) {
                    $itemQuery->field('id, order_id, staff_id, staff_name, package_name, service_date, item_status, confirm_status, schedule_id, price, quantity, subtotal')
                        ->where('staff_id', $staffScopeId)
                        ->with(['addons' => function ($addonQuery) {
                            $addonQuery->field('id, order_item_id, addon_id, addon_name, price, quantity, subtotal');
                        }]);
                }
            ]);
            $query->whereIn('id', function ($subQuery) use ($staffScopeId) {
                $subQuery->name('order_item')
                    ->where('staff_id', $staffScopeId)
                    ->field('order_id');
            });
        }

        $lists = $query->order($this->sortOrder ?: ['id' => 'desc'])
            ->limit($this->limitOffset, $this->limitLength)
            ->select()
            ->toArray();

        $pendingCounts = [];
        $orderItemTotals = [];
        $pendingChangeMap = [];
        $receiptPendingMap = [];
        $latestPendingReceiptMap = [];
        $refundableAmountMap = [];
        $pendingRefundMap = [];
        $mainItemMap = [];
        if (!empty($lists)) {
            $orderIds = array_column($lists, 'id');
            $totalRows = OrderItem::whereIn('order_id', $orderIds)
                ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
                ->field('order_id, COUNT(*) as total_count')
                ->group('order_id')
                ->select()
                ->toArray();
            $orderItemTotals = array_column($totalRows, 'total_count', 'order_id');
            $pendingQuery = OrderItem::whereIn('order_id', $orderIds)
                ->where('confirm_status', 0)
                ->where('item_status', '<>', OrderItem::STATUS_CANCELLED);
            if ($staffScopeId > 0) {
                $pendingQuery->where('staff_id', $staffScopeId);
            }
            $pendingRows = $pendingQuery
                ->field('order_id, COUNT(*) as pending_confirm_count')
                ->group('order_id')
                ->select()
                ->toArray();
            $pendingCounts = array_column($pendingRows, 'pending_confirm_count', 'order_id');
            $pendingChangeOrderIds = OrderChange::whereIn('order_id', $orderIds)
                ->whereIn('change_status', [OrderChange::STATUS_PENDING, OrderChange::STATUS_APPROVED])
                ->column('order_id');
            $pendingChangeMap = array_fill_keys(array_map('intval', $pendingChangeOrderIds), true);

            // 以下四项原本在 foreach 内逐行查询，属于典型的 N+1；改为按当前页订单一次性预取。
            $receiptPendingMap = \app\common\service\OrderReceiptService::pendingMap($orderIds);
            $latestPendingReceiptMap = \app\common\service\OrderReceiptService::latestPendingMap($orderIds);
            $refundableAmountMap = OrderRefundService::getRefundableAmountMap($orderIds);
            $pendingRefundMap = OrderRefundService::getPendingRefundOrderIdMap($orderIds);

            // 批量预取每笔订单主服务项摘要（服务人员 / 套餐），供商单与列表摘要展示
            $mainRows = OrderItem::whereIn('order_id', $orderIds)
                ->where('item_type', OrderItem::TYPE_SERVICE)
                ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
                ->field('order_id, staff_id, staff_name, package_id, package_name')
                ->order('id', 'asc')
                ->select()
                ->toArray();
            foreach ($mainRows as $mainRow) {
                $mainOrderId = (int)$mainRow['order_id'];
                if (!isset($mainItemMap[$mainOrderId])) {
                    $mainItemMap[$mainOrderId] = $mainRow;
                }
            }
        }

        foreach ($lists as &$item) {
            if ($staffScopeId > 0) {
                $item = $this->applyStaffVisibleOrderAmounts($item, $staffScopeId);
            }
            $item['order_status_desc'] = $this->getStatusDesc($item['order_status']);
            $item['source_desc'] = $this->getSourceDesc((int)($item['source'] ?? 0));
            $item['pay_status_desc'] = $this->getPayStatusDesc($item['pay_status']);
            $payStatusDisplay = Order::buildPayStatusDisplayFromState($item);
            $item['pay_status_display_key'] = $payStatusDisplay['key'];
            $item['pay_status_display_desc'] = $payStatusDisplay['desc'];
            $item['pay_type_desc'] = $this->getPayTypeDesc($item['pay_type']);
            $item['payment_channel'] = Order::resolvePaymentChannel(
                $item['payment_channel'] ?? null,
                $item['pay_type'] ?? null,
                $item['pay_voucher'] ?? ''
            );
            $item['payment_channel_desc'] = Order::getPaymentChannelText((int)$item['payment_channel']);
            $orderId = (int)$item['id'];
            $item['receipt_pending'] = !empty($receiptPendingMap[$orderId]);
            $item = array_replace($item, Order::tracks($item));
            $item['pending_receipt'] = null;
            if ($item['receipt_pending'] && isset($latestPendingReceiptMap[$orderId])) {
                $pendingReq = $latestPendingReceiptMap[$orderId];
                $pendingReq['pay_voucher'] = \app\common\service\FileService::getFileUrl($pendingReq['pay_voucher']);
                $pendingReq['status_desc'] = '待审核';
                $pendingReq['phase_desc'] = [1 => '定金', 2 => '尾款', 3 => '全款'][(int)$pendingReq['pay_type']] ?? '';
                $item['pending_receipt'] = $pendingReq;
            }
            $item = array_merge($item, Order::buildPaymentSummaryFromState($item));
            $isPendingConfirmOrder = (int)($item['order_status'] ?? -1) === Order::STATUS_PENDING_CONFIRM;
            $item['pending_confirm_count'] = $isPendingConfirmOrder ? (int)($pendingCounts[$item['id']] ?? 0) : 0;
            $item['has_pending_confirm'] = $item['pending_confirm_count'] > 0 ? 1 : 0;
            $item['can_staff_manage_payment'] = true;
            $responsible = !$staffScopeId || (int)($mainItemMap[$orderId]['staff_id'] ?? 0) === $staffScopeId;
            $item['can_staff_start'] = (int)($responsible && !$item['is_paused'] && (int)$item['order_status'] === Order::STATUS_PENDING_SERVICE);
            $item['can_staff_complete'] = (int)($responsible && !$item['is_paused'] && (int)$item['order_status'] === Order::STATUS_IN_SERVICE);
            if ($staffScopeId > 0) {
                $visibleActiveItemCount = count(array_filter($item['items'] ?? [], static function ($orderItem) {
                    return (int)($orderItem['item_status'] ?? 0) !== OrderItem::STATUS_CANCELLED;
                }));
                $totalItemCount = (int)($orderItemTotals[$item['id']] ?? $visibleActiveItemCount);
                $canManageWholeOrder = $totalItemCount > 0 && $totalItemCount === $visibleActiveItemCount;
                $item['can_staff_manage_payment'] = $canManageWholeOrder;
            }
            $item['can_direct_reschedule'] = OrderChange::canDirectRescheduleByState(
                (int)($item['order_status'] ?? -1),
                !empty($item['is_paused']),
                !empty($pendingChangeMap[(int)$item['id']]),
                $staffScopeId,
                !empty($item['can_staff_manage_payment'])
            ) ? 1 : 0;

            // 商单与临时客户识别、可执行动作标记
            $isCommercial = (int)($item['order_type'] ?? Order::TYPE_NORMAL) === Order::TYPE_COMMERCIAL;
            $mainItem = $mainItemMap[$orderId] ?? [];
            $voucherPending = (string)($item['pay_voucher'] ?? '') !== ''
                && (int)($item['pay_voucher_status'] ?? -1) === Order::VOUCHER_STATUS_PENDING;
            $item['order_type'] = (int)($item['order_type'] ?? Order::TYPE_NORMAL);
            $item['order_type_desc'] = Order::getOrderTypeText((int)$item['order_type']);
            $item['is_commercial'] = $isCommercial ? 1 : 0;
            $item['is_temp_customer'] = !$isCommercial && (int)($item['user_id'] ?? 0) === 0 ? 1 : 0;
            $item['commercial_title'] = $isCommercial ? (string)($mainItem['package_name'] ?? '') : '';
            $item['main_staff_name'] = (string)($mainItem['staff_name'] ?? '');
            $item['main_package_name'] = (string)($mainItem['package_name'] ?? '');
            $item['main_staff_id'] = (int)($mainItem['staff_id'] ?? 0);
            $item['main_package_id'] = (int)($mainItem['package_id'] ?? 0);
            $item['can_bind_user'] = !$isCommercial
                && (int)($item['user_id'] ?? 0) === 0
                && !in_array((int)($item['order_status'] ?? -1), [Order::STATUS_CANCELLED, Order::STATUS_USER_DELETED, Order::STATUS_REFUNDED], true)
                && empty($item['receipt_pending'])
                && !$voucherPending
                && !empty($item['can_staff_manage_payment']);
            $item['can_upload_offline_voucher'] = !empty($item['can_staff_manage_payment'])
                && (int)($item['order_status'] ?? -1) === Order::STATUS_PENDING_PAY
                && Order::canAcceptOfflineReceiptForState($item)
                && empty($item['receipt_pending'])
                && !$voucherPending;
            $item['can_staff_cancel'] = in_array(
                (int)($item['order_status'] ?? -1),
                [Order::STATUS_PENDING_CONFIRM, Order::STATUS_PENDING_PAY],
                true
            )
                && round((float)($item['paid_amount'] ?? 0), 2) <= 0
                && (int)($item['complete_time'] ?? 0) === 0
                && empty($item['receipt_pending'])
                && !$voucherPending
                && !empty($item['can_staff_manage_payment']);
            $item['can_confirm_offline_pay'] = $isCommercial
                && (int)($item['order_status'] ?? -1) === Order::STATUS_PENDING_PAY
                && empty($item['receipt_pending']);
            $item['payment_dual_track'] = Order::isManualOrderSource($item['source'] ?? 0)
                && !$isCommercial
                && (int)($item['order_status'] ?? -1) === Order::STATUS_PENDING_PAY
                && (int)($item['user_id'] ?? 0) > 0
                && round((float)($item['paid_amount'] ?? 0), 2) <= 0
                && empty($item['receipt_pending'])
                && !$voucherPending
                ? 1
                : 0;
            $item['can_edit_unpaid'] = (int)($item['order_status'] ?? -1) === Order::STATUS_PENDING_PAY
                && round((float)($item['paid_amount'] ?? 0), 2) <= 0
                && empty($item['receipt_pending'])
                && !$voucherPending;

            if ($isCommercial) {
                // 商单待支付/待服务/服务中也可直接改期（无暂停且无待处理变更）
                $item['can_direct_reschedule'] = in_array(
                    (int)($item['order_status'] ?? -1),
                    [Order::STATUS_PENDING_PAY, Order::STATUS_PENDING_SERVICE, Order::STATUS_IN_SERVICE],
                    true
                )
                    && empty($item['is_paused'])
                    && empty($pendingChangeMap[$orderId])
                    ? 1
                    : 0;
            }

            $item = array_merge(
                $item,
                Order::buildPayTimeoutSummaryFromState(
                    (int)($item['order_status'] ?? Order::STATUS_PENDING_PAY),
                    (int)($item['pay_deadline_time'] ?? 0),
                    $item
                ),
                Order::buildConfirmTimeoutSummaryFromState(
                    (int)($item['order_status'] ?? Order::STATUS_PENDING_CONFIRM),
                    (int)($item['confirm_deadline_time'] ?? 0)
                )
            );
            $item['refundable_amount'] = (float)($refundableAmountMap[$orderId] ?? 0);
            if ($staffScopeId > 0) {
                $item['refundable_amount'] = min((float)$item['refundable_amount'], (float)($item['paid_amount'] ?? 0));
            }
            $item['can_admin_refund'] = $item['refundable_amount'] > 0
                && !empty($item['can_staff_manage_payment'])
                && empty($pendingRefundMap[$orderId]);
            $item['can_admin_cancel'] = in_array(
                (int)($item['order_status'] ?? -1),
                [Order::STATUS_PENDING_CONFIRM, Order::STATUS_PENDING_PAY, Order::STATUS_PENDING_SERVICE],
                true
            )
                && !((int)($item['order_status'] ?? -1) === Order::STATUS_PENDING_PAY && (int)($item['complete_time'] ?? 0) > 0)
                && empty($item['receipt_pending'])
                && empty($pendingRefundMap[$orderId])
                && !empty($item['can_staff_manage_payment']);

        }

        return $lists;
    }

    /**
     * @notes 总数
     * @return int
     */
    public function count(): int
    {
        $query = Order::where($this->searchWhere)
            ->where($this->queryWhere());

        $staffScopeId = $this->getStaffScopeId();
        if ($staffScopeId > 0) {
            $query->whereIn('id', function ($subQuery) use ($staffScopeId) {
                $subQuery->name('order_item')
                    ->where('staff_id', $staffScopeId)
                    ->field('order_id');
            });
        }

        return $query->count();
    }

    /**
     * @notes 导出字段
     * @return array
     */
    public function setExcelFields(): array
    {
        return [
            'order_sn' => '订单编号',
            'order_type_desc' => '订单类型',
            'user.nickname' => '用户昵称',
            'user.mobile' => '用户手机',
            'order_status_desc' => '订单状态',
            'pay_status_display_desc' => '支付状态',
            'pay_type_desc' => '支付方式',
            'payment_channel_desc' => '付款渠道',
            'payment_mode_desc' => '支付模式',
            'total_amount' => '订单总额',
            'discount_amount' => '优惠金额',
            'pay_amount' => '应付金额',
            'paid_amount' => '已付金额',
            'unpaid_amount' => '待付金额',
            'deposit_amount' => '定金金额',
            'balance_amount' => '尾款金额',
            'contact_name' => '联系人',
            'contact_mobile' => '联系电话',
            'service_date' => '服务日期',
            'create_time' => '创建时间',
        ];
    }

    /**
     * @notes 导出文件名
     * @return string
     */
    public function setFileName(): string
    {
        return '订单列表';
    }

    /**
     * @notes 获取订单状态描述
     * @param int $status
     * @return string
     */
    protected function getStatusDesc(int $status): string
    {
        return Order::getStatusText($status);
    }

    /**
     * @notes 获取支付状态描述
     * @param int $status
     * @return string
     */
    protected function getPayStatusDesc(int $status): string
    {
        $map = [
            Order::PAY_STATUS_UNPAID => '未支付',
            Order::PAY_STATUS_PAID => '已支付',
            Order::PAY_STATUS_PARTIAL_REFUND => '部分退款',
            Order::PAY_STATUS_FULL_REFUND => '全额退款',
        ];
        return $map[$status] ?? '未知';
    }

    /**
     * @notes 获取支付方式描述
     * @param int $type
     * @return string
     */
    protected function getPayTypeDesc(int $type): string
    {
        return Order::getPayWayText($type);
    }

    /**
     * @notes 获取来源描述
     * @param int $source
     * @return string
     */
    protected function getSourceDesc(int $source): string
    {
        $map = [
            Order::SOURCE_MINIAPP => '小程序',
            Order::SOURCE_ADMIN => '后台',
            Order::SOURCE_STAFF => '服务人员录入',
        ];
        return $map[$source] ?? '未知';
    }

    /**
     * @notes 列表按服务人员视角重算金额
     */
    protected function applyStaffVisibleOrderAmounts(array $order, int $staffScopeId): array
    {
        $items = $order['items'] ?? [];
        $serviceAmount = 0.0;
        $addonAmount = 0.0;

        foreach ($items as $item) {
            if ((int)($item['staff_id'] ?? 0) !== $staffScopeId) {
                continue;
            }

            $subtotal = isset($item['subtotal']) ? (float)$item['subtotal'] : 0.0;
            if ($subtotal <= 0) {
                $price = (float)($item['price'] ?? 0);
                $quantity = max((int)($item['quantity'] ?? 1), 1);
                $subtotal = $price * $quantity;
            }

            $itemAddonAmount = 0.0;
            foreach (($item['addons'] ?? []) as $addon) {
                $itemAddonAmount += (float)($addon['subtotal'] ?? $addon['price'] ?? 0);
            }

            if ((int)($item['item_type'] ?? 1) === 1) {
                $serviceAmount += $subtotal;
            } else {
                $addonAmount += $subtotal;
            }
            $addonAmount += round($itemAddonAmount, 2);
        }

        $serviceAmount = round($serviceAmount, 2);
        $addonAmount = round($addonAmount, 2);
        $visibleTotal = round($serviceAmount + $addonAmount, 2);
        $originTotalAmount = (float)($order['total_amount'] ?? 0);
        $originPayAmount = (float)($order['pay_amount'] ?? 0);
        $originDepositAmount = (float)($order['deposit_amount'] ?? 0);
        $originBalanceAmount = (float)($order['balance_amount'] ?? 0);
        $discountTotal = (float)($order['discount_amount'] ?? 0);
        $paidTotal = (float)($order['paid_amount'] ?? 0);

        $staffDiscount = 0.0;
        if ($originTotalAmount > 0 && $visibleTotal > 0) {
            $staffDiscount = round($discountTotal * ($visibleTotal / $originTotalAmount), 2);
        }

        $staffPayAmount = round(max($visibleTotal - $staffDiscount, 0), 2);
        $staffPaidAmount = 0.0;
        if ($originPayAmount > 0 && $staffPayAmount > 0 && $paidTotal > 0) {
            $staffPaidAmount = round($paidTotal * ($staffPayAmount / $originPayAmount), 2);
            if ($staffPaidAmount > $staffPayAmount) {
                $staffPaidAmount = $staffPayAmount;
            }
        }

        $staffDepositAmount = 0.0;
        $staffBalanceAmount = 0.0;
        if ($originDepositAmount > 0 && $originPayAmount > 0 && $staffPayAmount > 0) {
            $staffDepositAmount = round($originDepositAmount * ($staffPayAmount / $originPayAmount), 2);
            if ($staffDepositAmount > $staffPayAmount) {
                $staffDepositAmount = $staffPayAmount;
            }
            $staffBalanceAmount = round(max($staffPayAmount - $staffDepositAmount, 0), 2);
        }

        $depositPaid = 0;
        $balancePaid = 0;
        if ($staffDepositAmount > 0) {
            if ((int)($order['deposit_paid'] ?? 0) === 1 && $staffPaidAmount >= $staffDepositAmount) {
                $depositPaid = 1;
            }
            if ((int)($order['balance_paid'] ?? 0) === 1 && $staffPaidAmount >= $staffPayAmount) {
                $balancePaid = 1;
            }
        }

        $order['service_amount'] = $serviceAmount;
        $order['addon_amount'] = $addonAmount;
        $order['total_amount'] = $visibleTotal;
        $order['discount_amount'] = $staffDiscount;
        $order['pay_amount'] = $staffPayAmount;
        $order['paid_amount'] = $staffPaidAmount;
        $order['unpaid_amount'] = round(max($staffPayAmount - $staffPaidAmount, 0), 2);
        $order['deposit_amount'] = $staffDepositAmount;
        $order['balance_amount'] = $staffBalanceAmount;
        $order['deposit_paid'] = $depositPaid;
        $order['balance_paid'] = $balancePaid;
        if ($staffPayAmount <= 0) {
            $order['pay_status'] = Order::PAY_STATUS_UNPAID;
        } elseif ($staffPaidAmount >= $staffPayAmount) {
            $order['pay_status'] = Order::PAY_STATUS_PAID;
        }

        return $order;
    }
}
