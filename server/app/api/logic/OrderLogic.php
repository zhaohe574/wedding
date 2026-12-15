<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 小程序端订单逻辑
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\api\logic;

use app\common\enum\ErrorCodeEnum;
use app\common\exception\ScheduleOccupancyException;
use app\common\exception\UserBookingConflictException;
use app\common\logic\BaseLogic;
use app\common\logic\OrderPayLogic;
use app\common\model\order\Order;
use app\common\model\order\OrderItem;
use app\common\model\order\OrderItemAddon;
use app\common\model\order\OrderLog;
use app\common\model\order\Payment;
use app\common\model\order\RefundItem;
use app\common\model\order\Refund;
use app\common\model\schedule\Schedule;
use app\common\model\service\ServicePackage;
use app\common\model\staff\Staff;
use app\common\service\BookingFlowService;
use app\common\service\OrderCreationService;
use app\common\service\OrderNotificationService;
use app\common\service\OrderReceiptService;
use app\common\service\OrderRefundService;
use app\common\service\PackageRegionPriceService;
use app\common\service\StaffScheduleConfirmLetterService;
use app\common\service\UserBookingConflictService;
use think\facade\Db;
use think\facade\Log;

/**
 * 小程序端订单逻辑
 * Class OrderLogic
 * @package app\api\logic
 */
class OrderLogic extends BaseLogic
{
    /**
     * @notes 构造直购选择项
     */
    private static function buildSelectedItems(array $params, int $userId = 0): array
    {
        $staffId = (int)($params['staff_id'] ?? 0);
        $packageId = (int)($params['package_id'] ?? 0);
        $date = (string)($params['date'] ?? '');
        $regionContext = self::resolveRegionContext($params);

        $staff = Staff::where('id', $staffId)
            ->where('status', Staff::STATUS_ENABLE)
            ->where('audit_status', Staff::AUDIT_PASS)
            ->whereNull('delete_time')
            ->find();
        if (!$staff) {
            throw new \Exception('服务人员不存在或已下线');
        }

        $package = ServicePackage::where('id', $packageId)
            ->where('staff_id', $staffId)
            ->where('is_show', 1)
            ->whereNull('delete_time')
            ->find();
        if (!$package) {
            throw new \Exception('套餐不存在或已下线');
        }

        $resolvedPrice = PackageRegionPriceService::resolvePackagePrice($packageId, $regionContext);
        if (!($resolvedPrice['available'] ?? false)) {
            throw new \Exception('当前套餐暂不支持所选区县');
        }

        $selectedItems = [[
            'staff_id' => $staffId,
            'package_id' => $packageId,
            'schedule_id' => 0,
            'schedule_date' => $date,
            'time_slot' => 0,
            'price' => round((float)($resolvedPrice['price'] ?? 0), 2),
            'quantity' => 1,
            'item_type' => OrderItem::TYPE_SERVICE,
            'item_meta' => [
                'role_key' => '',
                'role_label' => '',
            ],
            'remark' => $params['remark'] ?? '',
            'region_context' => $regionContext,
            'staff' => [
                'id' => (int)$staff->id,
                'name' => (string)$staff->name,
                'avatar' => (string)$staff->avatar,
                'category_id' => (int)$staff->category_id,
            ],
            'package' => [
                'id' => (int)$package->id,
                'name' => (string)$package->name,
                'category_id' => (int)$package->category_id,
                'price' => round((float)($resolvedPrice['price'] ?? 0), 2),
                'original_price' => round((float)$package->original_price, 2),
                'description' => (string)($package->description ?? ''),
                'image' => (string)($package->image ?? ''),
            ],
            'addons' => [],
        ]];

        $selectedAddons = BookingFlowService::resolveSelectedAddons(
            (int)$staff->id,
            $packageId,
            BookingFlowService::normalizeAddonIds($params['addon_ids'] ?? [])
        );
        foreach ($selectedAddons as $addon) {
            $selectedItems[] = [
                'staff_id' => $staffId,
                'package_id' => 0,
                'schedule_id' => 0,
                'schedule_date' => $date,
                'time_slot' => 0,
                'price' => round((float)($addon['price'] ?? 0), 2),
                'quantity' => 1,
                'item_type' => OrderItem::TYPE_CUSTOM_OPTION,
                'item_meta' => [
                    'addon_id' => (int)($addon['id'] ?? 0),
                    'label' => (string)($addon['name'] ?? ''),
                ],
                'remark' => '',
                'region_context' => $regionContext,
                'staff' => [
                    'id' => (int)$staff->id,
                    'name' => (string)$staff->name,
                    'avatar' => (string)$staff->avatar,
                    'category_id' => (int)$staff->category_id,
                ],
                'package' => [
                    'id' => (int)($addon['id'] ?? 0),
                    'name' => (string)($addon['name'] ?? ''),
                    'category_id' => (int)($addon['category_id'] ?? $staff->category_id),
                    'price' => round((float)($addon['price'] ?? 0), 2),
                    'original_price' => round((float)($addon['original_price'] ?? $addon['price'] ?? 0), 2),
                    'description' => (string)($addon['description'] ?? ''),
                    'image' => (string)($addon['image'] ?? ''),
                ],
                'addons' => [],
            ];
        }

        foreach ([
            BookingFlowService::ROLE_BUTLER => [
                'staff_id' => (int)($params['butler_staff_id'] ?? 0),
                'package_id' => (int)($params['butler_package_id'] ?? 0),
                'needed' => (int)($params['butler_needed'] ?? 0) === 1,
            ],
            BookingFlowService::ROLE_DIRECTOR => [
                'staff_id' => (int)($params['director_staff_id'] ?? 0),
                'package_id' => (int)($params['director_package_id'] ?? 0),
                'needed' => (int)($params['director_needed'] ?? 0) === 1,
            ],
        ] as $roleKey => $selection) {
            // 套餐已包含该角色时不再重复收费
            $packageIncluded = $roleKey === BookingFlowService::ROLE_BUTLER
                ? (int)($package->include_butler ?? 0) === 1
                : (int)($package->include_director ?? 0) === 1;
            if ($packageIncluded) {
                continue;
            }

            $explicit = $selection['staff_id'] > 0 && $selection['package_id'] > 0;
            $selfPickEnabled = BookingFlowService::isRoleSelfPickEnabled($roleKey);
            $confirmStatus = 0;

            if (!$selfPickEnabled) {
                // 关闭自主挑选：忽略显式人员参数，统一由平台安排，不校验任何人员档期
                if (!$selection['needed'] && !$explicit) {
                    continue;
                }

                $candidate = BookingFlowService::resolveUniformRoleItem($staffId, $roleKey);
                $assignMode = 'uniform_price';
                $confirmStatus = 1;
            } elseif (!$explicit) {
                // 用户只勾「需要」时人员由平台统一安排
                if (!$selection['needed']) {
                    continue;
                }

                $candidate = BookingFlowService::resolveAutoRoleCandidate(
                    $staffId,
                    $roleKey,
                    $regionContext,
                    $date,
                    $userId
                );
                $assignMode = 'auto';
            } else {
                // 显式带人选时仍走原有校验，兼容后台代下单
                $candidate = BookingFlowService::resolveSelectedRoleCandidate(
                    $staffId,
                    $roleKey,
                    $selection['staff_id'],
                    $selection['package_id'],
                    $regionContext,
                    $date,
                    $userId
                );
                $assignMode = 'manual';
            }

            $selectedItems[] = [
                'staff_id' => (int)$candidate['staff_id'],
                'package_id' => (int)$candidate['package_id'],
                'schedule_id' => 0,
                'schedule_date' => $date,
                'time_slot' => 0,
                'price' => round((float)($candidate['price'] ?? 0), 2),
                'quantity' => 1,
                'item_type' => OrderItem::TYPE_RELATED_STAFF,
                'item_meta' => [
                    'role_key' => $roleKey,
                    'role_label' => (string)($candidate['role_label'] ?? BookingFlowService::getRoleLabel($roleKey)),
                    'assign_mode' => $assignMode,
                ],
                'confirm_status' => $confirmStatus,
                'remark' => '',
                'region_context' => $regionContext,
                'staff' => [
                    'id' => (int)$candidate['staff_id'],
                    'name' => (string)($candidate['name'] ?? ''),
                    'avatar' => (string)($candidate['avatar'] ?? ''),
                    'category_id' => (int)($candidate['category_id'] ?? 0),
                ],
                'package' => [
                    'id' => (int)$candidate['package_id'],
                    'name' => (string)($candidate['package_name'] ?? ''),
                    'category_id' => (int)($candidate['category_id'] ?? 0),
                    'price' => round((float)($candidate['price'] ?? 0), 2),
                    'original_price' => round((float)($candidate['original_price'] ?? 0), 2),
                    'description' => (string)($candidate['package_description'] ?? ''),
                    'image' => '',
                ],
                'addons' => [],
            ];
        }

        return $selectedItems;
    }

    /**
     * @notes 校验预约日期是否可下单
     */
    private static function ensureScheduleAvailable(array $selectedItems, int $userId = 0): void
    {
        foreach ($selectedItems as $item) {
            if (!self::itemRequiresScheduleLock($item)) {
                continue;
            }

            [$available, $reason] = Schedule::checkAvailabilityForUserWithReason(
                (int)$item['staff_id'],
                (string)$item['schedule_date'],
                $userId,
                0
            );
            if (!$available) {
                throw new \Exception($reason ?: '请重新确认预约信息');
            }
        }
    }

    /**
     * @notes 汇总结算上下文
     */
    private static function buildCheckoutSummary(array $selectedItems): array
    {
        $serviceAmount = 0;
        $addonAmount = 0;
        $staffIds = [];
        $categoryIds = [];

        foreach ($selectedItems as $item) {
            $itemAmount = round((float)$item['price'] * (int)($item['quantity'] ?? 1), 2);
            if ((int)($item['item_type'] ?? OrderItem::TYPE_SERVICE) === OrderItem::TYPE_SERVICE) {
                $serviceAmount += $itemAmount;
            } else {
                $addonAmount += $itemAmount;
            }
            $staffIds[] = (int)($item['staff_id'] ?? 0);

            $packageCategoryId = (int)($item['package']['category_id'] ?? 0);
            $staffCategoryId = (int)($item['staff']['category_id'] ?? 0);
            if ($packageCategoryId > 0) {
                $categoryIds[] = $packageCategoryId;
            } elseif ($staffCategoryId > 0) {
                $categoryIds[] = $staffCategoryId;
            }

            foreach (($item['addons'] ?? []) as $addon) {
                $addonAmount += (float)($addon['price'] ?? 0) * (int)($addon['quantity'] ?? 1);
            }
        }

        $serviceAmount = round($serviceAmount, 2);
        $addonAmount = round($addonAmount, 2);

        return [
            'service_amount' => $serviceAmount,
            'addon_amount' => $addonAmount,
            'total_amount' => round($serviceAmount + $addonAmount, 2),
            'staff_ids' => array_values(array_unique(array_filter($staffIds))),
            'category_ids' => array_values(array_unique(array_filter($categoryIds))),
        ];
    }

    /**
     * @notes 获取用户订单列表
     * @param int $userId
     * @param array $params
     * @return array
     */
    public static function getUserOrders(int $userId, array $params): array
    {
        $accessibleIds = \app\common\service\WeddingAccessService::getAccessibleOrderIds($userId, false);
        if (empty($accessibleIds)) {
            return ['data' => [], 'total' => 0, 'per_page' => (int)($params['page_size'] ?? 10), 'current_page' => 1, 'last_page' => 1];
        }
        $query = Order::whereIn('id', $accessibleIds)
            ->where('order_status', '<>', Order::STATUS_USER_DELETED);

        // 状态筛选
        // 支持单值（status=2）与多值（status=4,5），用于小程序把 11 个状态收敛成 5 个分组 tab。
        // 注意：不能直接把 "4,5" 传给 where()，MySQL 会把它隐式转成 4 从而漏掉 5。
        if (isset($params['status']) && $params['status'] !== '' && $params['status'] !== 'all') {
            $statuses = array_values(array_filter(
                array_map('intval', explode(',', (string)$params['status'])),
                static fn (int $v): bool => $v >= 0
            ));
            if (count($statuses) === 1) {
                $query->where('order_status', $statuses[0]);
            } elseif (count($statuses) > 1) {
                $query->whereIn('order_status', $statuses);
            }
        }

        // 搜索
        if (!empty($params['keyword'])) {
            $query->where('order_sn|contact_name|contact_mobile', 'like', '%' . $params['keyword'] . '%');
        }

        $list = $query->with(['items' => function ($q) {
                $q->field('id, order_id, staff_id, staff_name, package_name, service_date, item_status, item_type, item_meta, price, quantity, subtotal')
                    ->order('id', 'asc')
                    ->with(['staff' => function ($staffQuery) {
                        $staffQuery->field('id, name, avatar');
                    }]);
            }])
            ->order('id', 'desc')
            ->paginate((int)($params['page_size'] ?? 10))
            ->toArray();

        // 添加状态描述
        $receipts = OrderReceiptService::pendingMap(array_column($list['data'], 'id'));
        foreach ($list['data'] as &$item) {
            $item['order_status_desc'] = self::getStatusDesc($item['order_status']);
            $item['pay_status_desc'] = self::getPayStatusDesc($item['pay_status']);
            $payStatusDisplay = Order::buildPayStatusDisplayFromState($item);
            $item['pay_status_display_key'] = $payStatusDisplay['key'];
            $item['pay_status_display_desc'] = $payStatusDisplay['desc'];
            $item['payment_channel'] = Order::resolvePaymentChannel(
                $item['payment_channel'] ?? null,
                $item['pay_type'] ?? null,
                $item['pay_voucher'] ?? ''
            );
            $item['payment_channel_desc'] = Order::getPaymentChannelText((int)$item['payment_channel']);
            $item['offline_collection_enabled'] = Order::isOfflineCollectionEnabled() ? 1 : 0;
            $item['service_region_text'] = implode(' ', array_filter([
                trim((string)($item['service_province'] ?? '')),
                trim((string)($item['service_city'] ?? '')),
                trim((string)($item['service_district'] ?? '')),
            ]));

            $item = array_merge($item, Order::buildPaymentSummaryFromState($item));

            $item = array_merge($item, Order::buildConfirmTimeoutSummaryFromState(
                (int)($item['order_status'] ?? Order::STATUS_PENDING_CONFIRM),
                (int)($item['confirm_deadline_time'] ?? 0)
            ));
            $item = array_merge($item, Order::buildPayTimeoutSummaryFromState(
                (int)($item['order_status'] ?? Order::STATUS_PENDING_PAY),
                (int)($item['pay_deadline_time'] ?? 0),
                $item
            ));
            $item['receipt_pending'] = !empty($receipts[$item['id']]);
            $item += Order::tracks($item);
            $item['can_user_complete'] = (int)($item['order_status'] ?? -1) === Order::STATUS_IN_SERVICE
                && Order::canUserCompleteService() && Order::itemsReady($item['items']);

        }

        return $list;
    }

    /**
     * @notes 获取订单详情
     * @param int $orderId
     * @param int $userId
     * @return array|null
     */
    public static function getOrderDetail(int $orderId, int $userId): ?array
    {
        $access = \app\common\service\WeddingAccessService::canAccessOrder($userId, $orderId);
        if (!$access['allowed'] || !$access['can_view_order']) {
            return null;
        }

        $order = Order::with([
            'items' => function ($query) {
                $query->with(['staff' => function ($q) {
                    $q->field('id, name, avatar');
                }, 'addons']);
            },
            'payments' => function ($query) {
                $query->where('pay_status', Payment::STATUS_PAID);
            },
            'logs' => function ($query) {
                $query->order('create_time', 'desc')->limit(10);
            }
        ])->find($orderId);

        if (!$order) {
            return null;
        }

        if ((int)$order->order_status === Order::STATUS_USER_DELETED) {
            return null;
        }

        if (Order::syncExpiredAutoCancel($order)) {
            $order = Order::with([
                'items' => function ($query) {
                    $query->with(['staff' => function ($q) {
                        $q->field('id, name, avatar');
                    }, 'addons']);
                },
                'payments' => function ($query) {
                    $query->where('pay_status', Payment::STATUS_PAID);
                },
                'logs' => function ($query) {
                    $query->order('create_time', 'desc')->limit(10);
                }
            ])->find($orderId);
            if (!$order) {
                return null;
            }

            if ((int)$order->order_status === Order::STATUS_USER_DELETED) {
                return null;
            }
        }

        $data = $order->toArray();
        $data['order_status_desc'] = self::getStatusDesc((int)$order->order_status);
        $data['pay_status_desc'] = self::getPayStatusDesc((int)$order->pay_status);
        $payStatusDisplay = Order::buildPayStatusDisplayFromState($data);
        $data['pay_status_display_key'] = $payStatusDisplay['key'];
        $data['pay_status_display_desc'] = $payStatusDisplay['desc'];
        $data['pay_type_desc'] = self::getPayTypeDesc((int)$order->pay_type);
        $data['payment_channel_desc'] = $order->payment_channel_desc;
        $data['offline_collection_enabled'] = Order::isOfflineCollectionEnabled() ? 1 : 0;
        $data['pay_voucher_status_desc'] = $order->pay_voucher_status_desc ?? '';
        $data['service_region_text'] = $order->service_region_text;
        $data = array_merge($data, Order::getPaymentSummary($order));
        $data = array_merge($data, Order::getPayTimeoutSummary($order));
        $data = array_merge($data, Order::getConfirmTimeoutSummary($order));
        $data += Order::tracks($data);
        $data['can_user_complete'] = (int)$order->order_status === Order::STATUS_IN_SERVICE
            && Order::canUserCompleteService() && Order::itemsReady($data['items']);
        $data = array_merge($data, self::buildOrderStatusGuide($data));
        $data['service_amount'] = round(
            max(0, (float)($data['total_amount'] ?? 0) - (float)($data['addon_amount'] ?? 0)),
            2
        );
        $data['refundable_amount'] = OrderRefundService::getRefundableAmount((int)$order->id);
        $data['refund_apply_amount'] = $data['refundable_amount'];
        $data['can_user_refund'] = $access['can_high_risk'] && OrderRefundService::canUserApplyRefund($order);
        $data['access'] = $access;
        $data['wedding_id'] = (int)$access['wedding_id'];
        // 出资只读视角脱敏其他付款人的完整流水明细，仅保留本人出资记录
        if ($access['scope'] === 'payer_readonly' && is_array($data['payments'] ?? null)) {
            $data['payments'] = array_values(array_filter($data['payments'], static function ($p) use ($userId): bool {
                $pid = (int)($p['payer_user_id'] ?? 0) ?: (int)($p['user_id'] ?? 0);
                return $pid === $userId;
            }));
        }
        $data['pending_reselect_items'] = self::extractPendingReselectItems(
            $data,
            is_array($data['items'] ?? null) ? $data['items'] : []
        );

        // 获取退款信息
        $refundQuery = Refund::where('order_id', $orderId);
        if (RefundItem::isTableReady()) {
            $refundQuery = $refundQuery->with([
                'refundItems' => function ($query) {
                    $query->with(['payment']);
                },
            ]);
        }

        $refund = $refundQuery
            ->order('id', 'desc')
            ->find();
        if ($refund) {
            $refundData = $refund->toArray();
            $refundData['refund_items'] = $refundData['refund_items'] ?? [];
            $refundData['refund_status_desc'] = $refund->refund_status_desc;
            $refundData['refund_type_desc'] = $refund->refund_type_desc;
            $refundData['can_confirm_offline'] = (int)$refund->can_confirm_offline;
            $data['refund'] = $refundData;
        } else {
            $data['refund'] = null;
        }

        return $data;
    }

    /**
     * @notes 提取订单中待用户重新挑选的协作服务项
     * @param array $orderData
     * @param array $items
     * @return array
     */
    public static function extractPendingReselectItems(array $orderData, array $items): array
    {
        $orderStatus = (int)($orderData['order_status'] ?? 0);
        if (!in_array($orderStatus, [Order::STATUS_PENDING_CONFIRM, Order::STATUS_PENDING_PAY], true)) {
            return [];
        }

        // 只有未付款、未完成、无待审核凭证的订单才需要用户重新挑选
        if (round((float)($orderData['paid_amount'] ?? 0), 2) > 0.01) {
            return [];
        }
        if ((int)($orderData['complete_time'] ?? 0) > 0) {
            return [];
        }
        if (!empty($orderData['receipt_pending'])) {
            return [];
        }

        $activeRoleKeys = [];
        $hasActiveMainItem = false;
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            if ((int)($item['item_status'] ?? 0) === OrderItem::STATUS_CANCELLED) {
                continue;
            }

            $itemType = (int)($item['item_type'] ?? 0);
            if ($itemType === OrderItem::TYPE_SERVICE) {
                $hasActiveMainItem = true;
                continue;
            }

            if ($itemType === OrderItem::TYPE_RELATED_STAFF) {
                $meta = is_array($item['item_meta'] ?? null)
                    ? $item['item_meta']
                    : (json_decode((string)($item['item_meta'] ?? ''), true) ?: []);
                if (!is_array($meta)) {
                    $meta = [];
                }
                $roleKey = trim((string)($meta['role_key'] ?? ''));
                if ($roleKey !== '') {
                    $activeRoleKeys[$roleKey] = true;
                }
            }
        }

        // 整单已无生效主服务项时不再提示补充协作人员，避免引导用户继续下单
        if (!$hasActiveMainItem) {
            return [];
        }

        $result = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            if ((int)($item['item_type'] ?? 0) !== OrderItem::TYPE_RELATED_STAFF) {
                continue;
            }
            if ((int)($item['item_status'] ?? 0) !== OrderItem::STATUS_CANCELLED) {
                continue;
            }

            $meta = is_array($item['item_meta'] ?? null)
                ? $item['item_meta']
                : (json_decode((string)($item['item_meta'] ?? ''), true) ?: []);
            if (!is_array($meta)) {
                $meta = [];
            }

            if ((string)($meta['reselect_status'] ?? '') !== 'pending') {
                continue;
            }

            $roleKey = trim((string)($meta['reselect_role_key'] ?? $meta['role_key'] ?? ''));
            if ($roleKey === '' || isset($activeRoleKeys[$roleKey])) {
                continue;
            }

            $cancelTime = (int)($meta['cancel_time'] ?? 0);
            $result[] = [
                'order_item_id' => (int)($item['id'] ?? 0),
                'role_key' => $roleKey,
                'role_label' => (string)(
                    $meta['reselect_role_label']
                    ?? $meta['role_label']
                    ?? (BookingFlowService::getRoleLabel($roleKey) ?: '协作服务')
                ),
                'original_staff_id' => (int)($item['staff_id'] ?? 0),
                'original_staff_name' => (string)($meta['original_staff_name'] ?? ($item['staff_name'] ?? '')),
                'cancel_reason' => (string)($meta['cancel_reason'] ?? ''),
                'cancel_time' => $cancelTime,
                'cancel_time_text' => $cancelTime > 0 ? date('Y-m-d H:i:s', $cancelTime) : '',
                'service_date' => (string)($item['service_date'] ?? ($orderData['service_date'] ?? '')),
            ];
        }

        return $result;
    }

    /**
     * @notes 获取协作服务重新挑选的候选人
     * @param int $userId
     * @param int $orderId
     * @param int $orderItemId
     * @return array|null
     */
    public static function getReselectCandidates(int $userId, int $orderId, int $orderItemId): ?array
    {
        $order = Order::with(['items'])->where('user_id', $userId)->find($orderId);
        if (!$order) {
            self::setError('订单不存在');
            return null;
        }

        $orderData = $order->toArray();
        $orderData['receipt_pending'] = OrderReceiptService::pending((int)$order->id);
        $items = is_array($orderData['items'] ?? null) ? $orderData['items'] : [];

        $pendingItems = self::extractPendingReselectItems($orderData, $items);
        $targetPendingItem = null;
        foreach ($pendingItems as $pendingItem) {
            if ((int)$pendingItem['order_item_id'] === $orderItemId) {
                $targetPendingItem = $pendingItem;
                break;
            }
        }

        if ($targetPendingItem === null) {
            self::setError('该协作服务无需重新挑选或订单状态已变化');
            return null;
        }

        $mainItem = null;
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            if ((int)($item['item_type'] ?? 0) === OrderItem::TYPE_SERVICE
                && (int)($item['item_status'] ?? 0) !== OrderItem::STATUS_CANCELLED) {
                $mainItem = $item;
                break;
            }
        }

        if ($mainItem === null) {
            self::setError('订单缺少生效的主服务项');
            return null;
        }

        $mainStaffId = (int)($mainItem['staff_id'] ?? 0);
        $serviceDate = (string)($mainItem['service_date'] ?? ($orderData['service_date'] ?? ''));
        $roleKey = (string)($targetPendingItem['role_key'] ?? '');
        $originalStaffId = (int)($targetPendingItem['original_staff_id'] ?? 0);

        $regionContext = [
            'province_code' => (string)($orderData['service_province_code'] ?? ''),
            'city_code' => (string)($orderData['service_city_code'] ?? ''),
            'district_code' => (string)($orderData['service_district_code'] ?? ''),
        ];
        // 历史订单可能没有地区快照，此时按无地区上下文处理，避免报价校验抛异常
        if (!PackageRegionPriceService::hasRegionContext($regionContext)) {
            $regionContext = [];
        }

        $candidates = BookingFlowService::getRoleCandidates(
            $mainStaffId,
            $roleKey,
            $regionContext,
            $serviceDate,
            $userId
        );

        $candidates = array_values(array_filter(
            $candidates,
            static fn (array $candidate): bool => (int)($candidate['staff_id'] ?? 0) !== $originalStaffId
        ));

        // 可约人员优先展示，其余保持 getRoleCandidates 原有排序（usort 在 PHP 8 下稳定）
        usort($candidates, static function (array $a, array $b): int {
            return (int)($b['schedule_available'] ?? 0) <=> (int)($a['schedule_available'] ?? 0);
        });

        return [
            'item' => $targetPendingItem,
            'candidates' => array_values($candidates),
        ];
    }

    /**
     * @notes 用户重新挑选协作服务人员
     * @param int $userId
     * @param int $orderId
     * @param int $orderItemId
     * @param int $newStaffId
     * @param int $newPackageId
     * @return bool
     */
    public static function reselectCollaborator(
        int $userId,
        int $orderId,
        int $orderItemId,
        int $newStaffId,
        int $newPackageId
    ): bool {
        $newItem = null;

        Db::startTrans();
        try {
            $order = Order::where('id', $orderId)->lock(true)->find();
            if (!$order || (int)$order->user_id !== $userId) {
                Db::rollback();
                self::setError('订单不存在');
                return false;
            }

            $beforeStatus = (int)$order->order_status;
            if (!in_array($beforeStatus, [Order::STATUS_PENDING_CONFIRM, Order::STATUS_PENDING_PAY], true)) {
                Db::rollback();
                self::setError('当前订单状态不支持重新挑选协作服务人员');
                return false;
            }

            if (round((float)$order->paid_amount, 2) > 0.01) {
                Db::rollback();
                self::setError('订单已支付，如需调整请联系客服处理');
                return false;
            }

            if ((int)$order->complete_time > 0) {
                Db::rollback();
                self::setError('订单已完成，无法重新挑选协作服务人员');
                return false;
            }

            if (OrderReceiptService::pending($orderId)) {
                Db::rollback();
                self::setError('存在待审核的支付凭证，暂不能调整协作服务人员');
                return false;
            }

            $orderData = $order->toArray();
            $orderData['receipt_pending'] = false;
            $items = OrderItem::where('order_id', $orderId)->select()->toArray();
            $pendingItems = self::extractPendingReselectItems($orderData, $items);

            $targetPendingItem = null;
            foreach ($pendingItems as $pendingItem) {
                if ((int)$pendingItem['order_item_id'] === $orderItemId) {
                    $targetPendingItem = $pendingItem;
                    break;
                }
            }

            if ($targetPendingItem === null) {
                Db::rollback();
                self::setError('该协作服务无需重新挑选或订单状态已变化');
                return false;
            }

            $targetItem = OrderItem::where('id', $orderItemId)->where('order_id', $orderId)->find();
            if (!$targetItem) {
                Db::rollback();
                self::setError('协作服务项不存在');
                return false;
            }

            if ((int)$targetItem->item_type !== OrderItem::TYPE_RELATED_STAFF
                || (int)$targetItem->item_status !== OrderItem::STATUS_CANCELLED) {
                Db::rollback();
                self::setError('该协作服务项已变更，请刷新后重试');
                return false;
            }

            $targetMeta = $targetItem->item_meta;
            if (!is_array($targetMeta)) {
                $targetMeta = [];
            }
            if ((string)($targetMeta['reselect_status'] ?? '') !== 'pending') {
                Db::rollback();
                self::setError('该协作服务无需重新挑选或订单状态已变化');
                return false;
            }

            $roleKey = trim((string)($targetMeta['reselect_role_key'] ?? $targetMeta['role_key'] ?? ''));
            if ($roleKey === '') {
                Db::rollback();
                self::setError('协作服务角色信息缺失，请联系客服处理');
                return false;
            }

            $roleLabel = (string)($targetMeta['reselect_role_label'] ?? $targetMeta['role_label'] ?? '');
            if ($roleLabel === '') {
                $roleLabel = BookingFlowService::getRoleLabel($roleKey);
            }

            $originalStaffId = (int)$targetItem->staff_id;
            if ($newStaffId === $originalStaffId) {
                Db::rollback();
                self::setError('请选择其他协作服务人员');
                return false;
            }

            $mainItem = null;
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                if ((int)($item['id'] ?? 0) === $orderItemId) {
                    continue;
                }
                if ((int)($item['item_type'] ?? 0) === OrderItem::TYPE_SERVICE
                    && (int)($item['item_status'] ?? 0) !== OrderItem::STATUS_CANCELLED) {
                    if ($mainItem === null) {
                        $mainItem = $item;
                    }
                    continue;
                }
                if ((int)($item['item_type'] ?? 0) === OrderItem::TYPE_RELATED_STAFF
                    && (int)($item['item_status'] ?? 0) !== OrderItem::STATUS_CANCELLED) {
                    $itemMeta = is_array($item['item_meta'] ?? null)
                        ? $item['item_meta']
                        : (json_decode((string)($item['item_meta'] ?? ''), true) ?: []);
                    if (!is_array($itemMeta)) {
                        $itemMeta = [];
                    }
                    if (trim((string)($itemMeta['role_key'] ?? '')) === $roleKey) {
                        Db::rollback();
                        self::setError('该协作角色已有生效人员，请刷新后重试');
                        return false;
                    }
                }
            }

            if ($mainItem === null) {
                Db::rollback();
                self::setError('订单缺少生效的主服务项');
                return false;
            }

            $mainStaffId = (int)($mainItem['staff_id'] ?? 0);
            $serviceDate = (string)($mainItem['service_date'] ?? ($orderData['service_date'] ?? ''));

            $regionContext = [
                'province_code' => (string)($orderData['service_province_code'] ?? ''),
                'city_code' => (string)($orderData['service_city_code'] ?? ''),
                'district_code' => (string)($orderData['service_district_code'] ?? ''),
            ];
            if (!PackageRegionPriceService::hasRegionContext($regionContext)) {
                $regionContext = [];
            }

            try {
                $candidate = BookingFlowService::resolveSelectedRoleCandidate(
                    $mainStaffId,
                    $roleKey,
                    $newStaffId,
                    $newPackageId,
                    $regionContext,
                    $serviceDate,
                    $userId
                );
            } catch (\InvalidArgumentException | \RuntimeException $e) {
                Db::rollback();
                self::setError($e->getMessage() ?: '所选协作服务人员不可预约');
                return false;
            }

            $now = time();
            $candidatePackageId = (int)($candidate['package_id'] ?? 0);
            $candidatePrice = round((float)($candidate['price'] ?? 0), 2);

            $newItem = OrderItem::create([
                'order_id' => $orderId,
                'staff_id' => (int)($candidate['staff_id'] ?? 0),
                'package_id' => $candidatePackageId,
                'schedule_id' => 0,
                'service_date' => $serviceDate,
                'time_slot' => 0,
                'staff_name' => (string)($candidate['name'] ?? ''),
                'package_name' => (string)($candidate['package_name'] ?? ''),
                'package_description' => OrderItem::resolvePackageDescription(
                    $candidatePackageId,
                    (string)($candidate['package_description'] ?? '')
                ),
                'price' => $candidatePrice,
                'quantity' => 1,
                'subtotal' => $candidatePrice,
                'item_type' => OrderItem::TYPE_RELATED_STAFF,
                'confirm_status' => 0,
                'item_status' => OrderItem::STATUS_PENDING,
                'item_meta' => [
                    'role_key' => $roleKey,
                    'role_label' => $roleLabel,
                    'replaced_from_item_id' => $orderItemId,
                ],
                'create_time' => $now,
                'update_time' => $now,
            ]);

            $targetMeta['reselect_status'] = 'replaced';
            $targetMeta['replaced_by_item_id'] = (int)$newItem->id;
            $targetMeta['replaced_time'] = $now;
            $targetItem->item_meta = $targetMeta;
            $targetItem->update_time = $now;
            $targetItem->save();

            OrderItemAddon::refreshOrderAmounts($orderId);
            Payment::markOrderPendingAsFailed($orderId);
            StaffScheduleConfirmLetterService::markOutdatedByOrderId($orderId);

            // refreshOrderAmounts 会回写订单金额，重新加载后再调整状态与截止时间
            $order = Order::where('id', $orderId)->lock(true)->find();
            if (!$order) {
                Db::rollback();
                self::setError('订单不存在');
                return false;
            }

            if ($beforeStatus === Order::STATUS_PENDING_PAY) {
                $order->order_status = Order::STATUS_PENDING_CONFIRM;
                $order->pay_deadline_time = 0;
            }
            $order->confirm_deadline_time = Order::buildConfirmDeadlineTime($now);
            $order->update_time = $now;
            $order->save();

            OrderLog::addLog(
                $orderId,
                OrderLog::OPERATOR_USER,
                $userId,
                'reselect_collaborator',
                $beforeStatus,
                (int)$order->order_status,
                '用户重新挑选协作服务人员：' . (string)($candidate['name'] ?? '')
            );

            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            self::setError($e->getMessage() ?: '重新挑选协作服务人员失败');
            return false;
        }

        // 通知发送失败不影响已提交的调整结果
        try {
            OrderNotificationService::notifyStaffOnCollaboratorReselected($orderId, (int)$newItem->id);
        } catch (\Throwable $e) {
            Log::error('协作服务重新挑选通知发送失败 order_id=' . $orderId . ' error=' . $e->getMessage());
        }

        return true;
    }

    /**
     * @notes 用户关闭协作服务重新挑选提醒
     * @param int $userId
     * @param int $orderId
     * @param int $orderItemId
     * @return bool
     */
    public static function dismissReselect(int $userId, int $orderId, int $orderItemId): bool
    {
        Db::startTrans();
        try {
            $order = Order::where('id', $orderId)->lock(true)->find();
            if (!$order || (int)$order->user_id !== $userId) {
                Db::rollback();
                self::setError('订单不存在');
                return false;
            }

            $orderData = $order->toArray();
            $orderData['receipt_pending'] = OrderReceiptService::pending($orderId);
            $items = OrderItem::where('order_id', $orderId)->select()->toArray();
            $pendingItems = self::extractPendingReselectItems($orderData, $items);

            $found = false;
            foreach ($pendingItems as $pendingItem) {
                if ((int)$pendingItem['order_item_id'] === $orderItemId) {
                    $found = true;
                    break;
                }
            }

            if (!$found) {
                Db::rollback();
                self::setError('该协作服务无需重新挑选或订单状态已变化');
                return false;
            }

            $targetItem = OrderItem::where('id', $orderItemId)->where('order_id', $orderId)->find();
            if (!$targetItem) {
                Db::rollback();
                self::setError('协作服务项不存在');
                return false;
            }

            $meta = $targetItem->item_meta;
            if (!is_array($meta)) {
                $meta = [];
            }

            $now = time();
            $meta['reselect_status'] = 'dismissed';
            $meta['dismissed_time'] = $now;
            $targetItem->item_meta = $meta;
            $targetItem->update_time = $now;
            $targetItem->save();

            OrderLog::addLog(
                $orderId,
                OrderLog::OPERATOR_USER,
                $userId,
                'dismiss_reselect',
                (int)$order->order_status,
                (int)$order->order_status,
                '用户关闭协作服务重新挑选提醒'
            );

            Db::commit();
            return true;
        } catch (\Throwable $e) {
            Db::rollback();
            self::setError($e->getMessage() ?: '关闭提醒失败');
            return false;
        }
    }

    /**
     * @notes 订单预览
     * @param int $userId
     * @param array $params
     * @return array
     */
    public static function previewOrder(int $userId, array $params): array
    {
        try {
            $selection = OrderCreationService::buildSelection($params, [
                'source' => Order::SOURCE_MINIAPP,
                'user_id' => $userId,
                'allow_collaborators' => true,
                'check_package_booking' => true,
            ]);
            $quote = OrderCreationService::buildQuote(
                $selection,
                0.0,
                OrderCreationService::PAYMENT_ENTRY_MODE_ONLINE_PENDING,
                Order::SOURCE_MINIAPP
            );
        } catch (UserBookingConflictException | ScheduleOccupancyException $e) {
            return ['success' => false, 'message' => $e->getMessage(), 'error_code' => ErrorCodeEnum::SCHEDULE_LOCKED];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }

        return [
            'success' => true,
            'data' => array_merge([
                'items' => $selection['preview_items'],
                'addons' => $selection['addons'],
            ], $quote),
        ];
    }

    /**
     * @notes 创建订单
     * @param array $params
     * @return array
     */
    public static function createOrder(array $params): array
    {
        try {
            $result = OrderCreationService::createNormalOrder($params, [
                'source' => Order::SOURCE_MINIAPP,
                'user_id' => (int)$params['user_id'],
                'creator_user_id' => (int)$params['user_id'],
                'allow_collaborators' => true,
                'verify_quote_hash' => trim((string)($params['quote_hash'] ?? '')),
            ]);
        } catch (UserBookingConflictException | ScheduleOccupancyException $e) {
            return ['success' => false, 'message' => $e->getMessage(), 'error_code' => ErrorCodeEnum::SCHEDULE_LOCKED];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage() ?: '请重新确认预约信息'];
        }

        if (!empty($result['quote_changed'])) {
            return [
                'success' => false,
                'message' => '服务价格或配置已更新，请核对最新报价后重新提交',
                'quote_changed' => true,
                'quote' => $result['quote'] ?? null,
            ];
        }

        return array_merge(['success' => true, 'message' => '订单创建成功'], $result);
    }

    /**
     * @notes 解析并校验服务地区
     * @param array $params
     * @return array
     */
    private static function resolveRegionContext(array $params): array
    {
        return PackageRegionPriceService::validateEnabledRegion([
            'province_code' => (string)($params['province_code'] ?? ''),
            'province_name' => (string)($params['province_name'] ?? ''),
            'city_code' => (string)($params['city_code'] ?? ''),
            'city_name' => (string)($params['city_name'] ?? ''),
            'district_code' => (string)($params['district_code'] ?? ''),
            'district_name' => (string)($params['district_name'] ?? ''),
        ]);
    }

    /**
     * @notes 是否需要校验档期
     * @param array $item
     * @return bool
     */
    private static function itemRequiresScheduleLock(array $item): bool
    {
        return (int)($item['staff_id'] ?? 0) > 0
            && in_array(
                (int)($item['item_type'] ?? OrderItem::TYPE_SERVICE),
                [OrderItem::TYPE_SERVICE, OrderItem::TYPE_RELATED_STAFF],
                true
            );
    }

    /**
     * @notes 是否需要锁定套餐
     * @param array $item
     * @return bool
     */
    private static function itemRequiresPackageLock(array $item): bool
    {
        return self::itemRequiresScheduleLock($item) && (int)($item['package_id'] ?? 0) > 0;
    }

    /**
     * @notes 取消订单
     * @param int $orderId
     * @param int $userId
     * @param string $reason
     * @return array
     */
    public static function cancelOrder(int $orderId, int $userId, string $reason = ''): array
    {
        $access = \app\common\service\WeddingAccessService::canAccessOrder($userId, $orderId);
        if (!$access['allowed'] || !$access['can_high_risk']) {
            return [
                'success' => false,
                'message' => $access['is_disputed'] ? '当前婚礼处于关系核实冻结中，暂不可取消订单' : ($access['allowed'] ? '当前身份无权取消该订单' : '订单不存在'),
                'error_code' => $access['allowed'] ? ErrorCodeEnum::ORDER_STATUS_INVALID : ErrorCodeEnum::ORDER_NOT_FOUND,
            ];
        }
        $order = Order::find($orderId);
        if (!$order) {
            return ['success' => false, 'message' => '订单不存在', 'error_code' => ErrorCodeEnum::ORDER_NOT_FOUND];
        }

        if ($order->isInBalancePendingPaymentStage()) {
            return ['success' => false, 'message' => '服务已完成，待支付尾款，订单不可取消', 'error_code' => ErrorCodeEnum::ORDER_STATUS_INVALID];
        }

        [$success, $message] = Order::cancelOrder($orderId, $userId, OrderLog::OPERATOR_USER, $reason);
        if ($success && (int)$access['partner_user_id'] > 0) {
            \app\common\service\StationNotificationService::send(
                (int)$access['partner_user_id'],
                \app\common\model\notification\Notification::TYPE_ORDER,
                '伴侣已取消婚礼订单',
                sprintf('订单 %s 已被伴侣取消%s，请及时核对。', (string)$order->order_sn, trim($reason) !== '' ? '（原因：' . trim($reason) . '）' : ''),
                'order',
                $orderId,
                $userId,
                ['event' => 'partner_order_cancelled', 'instance' => $orderId . ':' . $access['partner_user_id']]
            );
        }
        return [
            'success' => $success,
            'message' => $message,
            'error_code' => $success ? null : ErrorCodeEnum::ORDER_STATUS_INVALID,
        ];
    }

    /**
     * @notes 确认完成
     * @param int $orderId
     * @param int $userId
     * @return array
     */
    public static function confirmComplete(int $orderId, int $userId): array
    {
        $access = \app\common\service\WeddingAccessService::canAccessOrder($userId, $orderId);
        if (!$access['allowed'] || !$access['can_edit_prep']) {
            return ['success' => false, 'message' => '订单不存在', 'error_code' => ErrorCodeEnum::ORDER_NOT_FOUND];
        }
        $order = Order::find($orderId);
        if (!$order) {
            return ['success' => false, 'message' => '订单不存在', 'error_code' => ErrorCodeEnum::ORDER_NOT_FOUND];
        }

        [$success, $message] = Order::completeOrder($orderId, $userId, OrderLog::OPERATOR_USER, 'user');
        return [
            'success' => $success,
            'message' => $message,
            'error_code' => $success ? null : ErrorCodeEnum::ORDER_STATUS_INVALID,
        ];
    }

    /**
     * @notes 删除订单（标记为用户删除）
     * @param int $orderId
     * @param int $userId
     * @return array
     */
    public static function deleteOrder(int $orderId, int $userId): array
    {
        Db::startTrans();
        try {
            $order = Order::where('user_id', $userId)
                ->lock(true)
                ->find($orderId);
            if (!$order) {
                Db::rollback();
                return ['success' => false, 'message' => '订单不存在', 'error_code' => ErrorCodeEnum::ORDER_NOT_FOUND];
            }

            if ((int)$order->order_status === Order::STATUS_USER_DELETED) {
                Db::rollback();
                return ['success' => false, 'message' => '订单已删除', 'error_code' => ErrorCodeEnum::ORDER_STATUS_INVALID];
            }

            if ($order->isInBalancePendingPaymentStage()) {
                Db::rollback();
                return ['success' => false, 'message' => '服务已完成，待支付尾款，订单不可删除', 'error_code' => ErrorCodeEnum::ORDER_STATUS_INVALID];
            }

            if (!in_array($order->order_status, [Order::STATUS_COMPLETED, Order::STATUS_REVIEWED, Order::STATUS_CANCELLED, Order::STATUS_REFUNDED], true)) {
                Db::rollback();
                return ['success' => false, 'message' => '只能删除已完成、已评价、已取消或已退款的订单', 'error_code' => ErrorCodeEnum::ORDER_STATUS_INVALID];
            }

            $beforeStatus = (int)$order->order_status;
            $order->order_status = Order::STATUS_USER_DELETED;
            $order->update_time = time();
            $order->save();

            OrderLog::addLog(
                (int)$order->id,
                OrderLog::OPERATOR_USER,
                $userId,
                'user_delete',
                $beforeStatus,
                Order::STATUS_USER_DELETED,
                '用户删除订单'
            );

            Db::commit();
            return ['success' => true, 'message' => '删除成功'];
        } catch (\Throwable $e) {
            Db::rollback();
            return ['success' => false, 'message' => $e->getMessage() ?: '删除失败'];
        }
    }

    /**
     * @notes 获取支付信息
     * @param int $orderId
     * @param int $userId
     * @return array|null
     */
    public static function getPayInfo(int $orderId, int $userId): ?array
    {
        $access = \app\common\service\WeddingAccessService::canAccessOrder($userId, $orderId);
        if (!$access['allowed'] || !$access['can_view_order']) {
            return null;
        }
        $order = Order::where('order_status', '<>', Order::STATUS_USER_DELETED)
            ->find($orderId);
        if (!$order) {
            return null;
        }

        if (Order::syncExpiredAutoCancel($order)) {
            $order = Order::where('order_status', '<>', Order::STATUS_USER_DELETED)
                ->find($orderId);
            if (!$order) {
                return null;
            }
        }

        $payTimeoutSummary = Order::getPayTimeoutSummary($order);
        $info = [
            'order_id' => $order->id,
            'order_sn' => $order->order_sn,
            'pay_amount' => $order->pay_amount,
            'deposit_amount' => $order->deposit_amount,
            'balance_amount' => $order->balance_amount,
            'deposit_paid' => $order->deposit_paid,
            'balance_paid' => $order->balance_paid,
            'pay_status' => $order->pay_status,
            'order_status' => $order->order_status,
            'pay_voucher' => $order->pay_voucher ?? '',
            'pay_voucher_status' => $order->pay_voucher_status ?? null,
            'pay_voucher_status_desc' => $order->pay_voucher_status_desc ?? '',
            'pay_deadline_time' => (int)$payTimeoutSummary['pay_deadline_time'],
            'pay_remain_seconds' => (int)$payTimeoutSummary['pay_remain_seconds'],
        ];

        return array_merge($info, Order::getPaymentSummary($order), $payTimeoutSummary, Order::getConfirmTimeoutSummary($order));
    }

    /**
     * @notes 上传线下支付凭证
     * @param int $orderId
     * @param int $userId
     * @param string $voucher
     * @return array
     */
    public static function uploadPayVoucher(int $orderId, int $userId, string $voucher): array
    {
        if (trim($voucher) === '') {
            return ['success' => false, 'message' => '请上传支付凭证', 'error_code' => ErrorCodeEnum::VALIDATE_FAILED];
        }

        try {
            OrderReceiptService::submitByUser($userId, ['order_id' => $orderId, 'voucher' => $voucher]);
        } catch (\Throwable $e) {
            $message = $e->getMessage() ?: '凭证提交失败，请稍后重试';
            $errorCode = ErrorCodeEnum::VALIDATE_FAILED;
            if (mb_strpos($message, '订单不存在') !== false) {
                $errorCode = ErrorCodeEnum::ORDER_NOT_FOUND;
            } elseif (mb_strpos($message, '审核中') !== false || mb_strpos($message, '待审核') !== false) {
                $errorCode = ErrorCodeEnum::VOUCHER_PENDING;
            } elseif (mb_strpos($message, '超时') !== false) {
                $errorCode = ErrorCodeEnum::PAY_TIMEOUT;
            } elseif (mb_strpos($message, '不支持') !== false || mb_strpos($message, '仅支持') !== false || mb_strpos($message, '未进入待付款') !== false) {
                $errorCode = ErrorCodeEnum::ORDER_STATUS_INVALID;
            }

            return ['success' => false, 'message' => $message, 'error_code' => $errorCode];
        }

        return ['success' => true, 'message' => '凭证已提交，请等待审核'];
    }

    /**
     * @notes 申请退款
     * @param int $orderId
     * @param int $userId
     * @param string $reason
     * @return array
     */
    public static function applyRefund(int $orderId, int $userId, string $reason): array
    {
        // 退款申请通知已由 Refund::applyRefund 在事务提交后统一发送，
        // 此处不再重复调用，避免用户收到两条相同的退款申请通知。
        [$success, $message, $refund] = Refund::applyRefund($orderId, $userId, $reason);
        return ['success' => $success, 'message' => $message];
    }

    /**
     * @notes 获取退款详情
     * @param int $orderId
     * @param int $userId
     * @return array|null
     */
    public static function getRefundDetail(int $orderId, int $userId): ?array
    {
        $access = \app\common\service\WeddingAccessService::canAccessOrder($userId, $orderId);
        if (!$access['allowed'] || !$access['can_view_order']) {
            return null;
        }
        $refundQuery = Refund::where('order_id', $orderId);
        if (RefundItem::isTableReady()) {
            $refundQuery = $refundQuery->with([
                'refundItems' => function ($query) {
                    $query->with(['payment']);
                },
            ]);
        }

        $refund = $refundQuery
            ->order('id', 'desc')
            ->find();

        if (!$refund) {
            return null;
        }

        $data = $refund->toArray();
        $data['refund_items'] = $data['refund_items'] ?? [];
        $data['refund_status_desc'] = $refund->refund_status_desc;
        $data['refund_type_desc'] = $refund->refund_type_desc;
        $data['can_confirm_offline'] = (int)$refund->can_confirm_offline;
        $data['objection_paused'] = (int)($refund->objection_paused ?? 0) === 1;
        $data['active_objection_id'] = (int)($refund->active_objection_id ?? 0);
        $data['objection'] = \app\common\service\RefundObjectionService::detailByRefund((int)$refund->id, $userId, false);
        $data['can_object_refund'] = $access['can_object_refund']
            && in_array((int)$refund->refund_status, [Refund::STATUS_PENDING, Refund::STATUS_APPROVED, Refund::STATUS_PROCESSING], true)
            && !(bool)$data['objection_paused'];
        return $data;
    }

    /**
     * @notes 用户订单统计
     * @param int $userId
     * @return array
     */
    public static function getUserOrderStatistics(int $userId): array
    {
        $accessibleIds = \app\common\service\WeddingAccessService::getAccessibleOrderIds($userId, false);
        $counts = [];
        foreach ([
            'pending_confirm' => Order::STATUS_PENDING_CONFIRM,
            'pending_pay' => Order::STATUS_PENDING_PAY,
            'paid' => Order::STATUS_PAID,
            'in_service' => Order::STATUS_IN_SERVICE,
            'completed' => Order::STATUS_COMPLETED,
            'reviewed' => Order::STATUS_REVIEWED,
            'cancelled' => Order::STATUS_CANCELLED,
            'paused' => Order::STATUS_PAUSED,
            'refunding' => Order::STATUS_REFUNDING,
            'refund' => Order::STATUS_REFUNDED,
        ] as $key => $status) {
            if (empty($accessibleIds)) {
                $counts[$key] = 0;
                continue;
            }
            $query = Order::whereIn('id', $accessibleIds)
                ->where('order_status', '<>', Order::STATUS_USER_DELETED)
                ->where('order_status', $status);
            // 全额退款已到账但订单状态尚未同步到「已退款」的脏数据，不再计入「退款中」
            if ($key === 'refunding') {
                $query->where('pay_status', '<>', Order::PAY_STATUS_FULL_REFUND);
            }
            $counts[$key] = $query->count();
        }
        $counts['pending_service'] = (int)($counts['paid'] ?? 0);
        $counts['all'] = empty($accessibleIds)
            ? 0
            : Order::whereIn('id', $accessibleIds)
                ->where('order_status', '<>', Order::STATUS_USER_DELETED)
                ->count();

        return $counts;
    }

    /**
     * @notes 构建用户侧订单状态说明
     */
    protected static function buildOrderStatusGuide(array $order): array
    {
        $status = (int)($order['order_status'] ?? -1);
        $paymentChannel = (int)($order['payment_channel'] ?? Order::PAYMENT_CHANNEL_ONLINE);
        $voucherPending = $paymentChannel === Order::PAYMENT_CHANNEL_OFFLINE
            && trim((string)($order['pay_voucher'] ?? '')) !== ''
            && (int)($order['pay_voucher_status'] ?? -1) === Order::VOUCHER_STATUS_PENDING;
        $canUserComplete = (int)($order['can_user_complete'] ?? 0) === 1;

        $guide = [
            'status_summary' => '订单状态已更新，请留意后续进度。',
            'waiting_for' => '等待平台同步',
            'next_action_text' => '进入订单详情查看最新安排'
        ];

        switch ($status) {
            case Order::STATUS_PENDING_CONFIRM:
                $guide = [
                    'status_summary' => '订单已提交，正在等待服务人员确认档期与接单安排。',
                    'waiting_for' => '等待服务人员确认档期',
                    'next_action_text' => '确认通过后进入支付流程'
                ];
                break;
            case Order::STATUS_PENDING_PAY:
                if (!empty($order['service_completed'])) {
                    $reviewing = !empty($order['receipt_pending']) || $voucherPending;
                    return [
                        'status_summary' => '服务已完成，结清尾款后可评价本单。',
                        'waiting_for' => $reviewing ? '等待尾款凭证核验' : '待付尾款',
                        'next_action_text' => $reviewing ? '查看审核进度' : ($paymentChannel === Order::PAYMENT_CHANNEL_OFFLINE ? '上传尾款凭证' : '支付尾款'),
                    ];
                }
                if ($voucherPending || !empty($order['receipt_pending'])) {
                    $guide = [
                        'status_summary' => '线下付款凭证审核中，审核结果会直接同步到当前订单。',
                        'waiting_for' => '等待后台审核支付凭证',
                        'next_action_text' => '审核通过后订单进入待服务状态'
                    ];
                    break;
                }

                if ($paymentChannel === Order::PAYMENT_CHANNEL_OFFLINE) {
                    $guide = [
                        'status_summary' => '当前订单需线下付款，完成付款后请尽快上传支付凭证。',
                        'waiting_for' => '等待你完成付款并上传凭证',
                        'next_action_text' => '凭证审核通过后进入待服务状态'
                    ];
                    break;
                }

                $guide = [
                    'status_summary' => '订单待支付，支付完成后即可锁定当前服务安排。',
                    'waiting_for' => '等待你完成支付',
                    'next_action_text' => '支付成功后进入待服务状态'
                ];
                break;
            case Order::STATUS_PAID:
                $guide = [
                    'status_summary' => '订单首款已到账，当前档期与服务安排已锁定。',
                    'waiting_for' => '等待服务日期到来或后台开工',
                    'next_action_text' => '服务开始后自动进入执行中'
                ];
                break;
            case Order::STATUS_IN_SERVICE:
                $guide = [
                    'status_summary' => '当前服务执行中，平台会持续同步履约进度。',
                    'waiting_for' => $canUserComplete ? '等待你确认服务完成' : '等待服务人员或后台推进',
                    'next_action_text' => $canUserComplete ? '核对本单交接和尾款' : '如需调整服务，可在更多操作中发起申请'
                ];
                break;
            case Order::STATUS_COMPLETED:
                if (empty($order['can_review'])) {
                    return [
                        'status_summary' => '服务已完成，款项待核实。',
                        'waiting_for' => '等待平台核实款项',
                        'next_action_text' => '查看收款记录或联系平台',
                    ];
                }
                $guide = [
                    'status_summary' => '服务已完成，若无异常可继续前往评价。',
                    'waiting_for' => '当前无需等待',
                    'next_action_text' => '前往评价或保留订单作为后续售后依据'
                ];
                break;
            case Order::STATUS_REVIEWED:
                $guide = [
                    'status_summary' => '订单与评价已闭环，本次服务记录已归档。',
                    'waiting_for' => '当前无需等待',
                    'next_action_text' => '可查看评价详情或再次预约服务'
                ];
                break;
            case Order::STATUS_CANCELLED:
                $guide = [
                    'status_summary' => '当前订单已取消，不再继续占用档期或进入履约流程。',
                    'waiting_for' => '当前无需等待',
                    'next_action_text' => '如仍需服务，可重新下单预约'
                ];
                break;
            case Order::STATUS_PAUSED:
                $guide = [
                    'status_summary' => '订单当前处于暂停状态，暂停结束后会继续履约。',
                    'waiting_for' => '等待平台恢复履约或处理暂停申请',
                    'next_action_text' => '可在“我的申请”中查看暂停进度'
                ];
                break;
            case Order::STATUS_REFUNDING:
                $guide = [
                    'status_summary' => '退款申请处理中，到账结果会同步更新到订单与消息中心。',
                    'waiting_for' => '等待平台审核或支付渠道完成退款',
                    'next_action_text' => '到账后订单状态会自动更新'
                ];
                break;
            case Order::STATUS_REFUNDED:
                $guide = [
                    'status_summary' => '订单已退款，本次交易流程已结束。',
                    'waiting_for' => '当前无需等待',
                    'next_action_text' => '如仍需预约，可重新发起下单'
                ];
                break;
        }

        return $guide;
    }

    /**
     * @notes 获取状态描述
     */
    protected static function getStatusDesc(int $status): string
    {
        return Order::getStatusText($status);
    }

    protected static function getPayStatusDesc(int $status): string
    {
        return Order::getPayStatusText($status);
    }

    protected static function getPayTypeDesc(int $type): string
    {
        return Order::getPayWayText($type);
    }

}
