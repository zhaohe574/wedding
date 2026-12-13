<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 婚礼协同主舱只读查询子服务
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\service;

use app\common\model\order\Order;
use app\common\model\order\OrderItem;
use app\common\model\user\User;
use app\common\model\wedding\OrderWeddingCollaborator;
use app\common\model\wedding\OrderWeddingWorkspace;

/**
 * 婚礼协同主舱只读查询子服务（P2-14 / P2-15）。
 *
 * 从 WeddingWorkspaceService 抽离可访问订单列表与人员订单归属解析，
 * 收敛 2100+ 行大类体积；对外由 WeddingWorkspaceService::listAccessibleOrders 薄委托。
 *
 * Class WeddingWorkspaceQueryService
 * @package app\common\service
 */
class WeddingWorkspaceQueryService
{
    /**
     * @notes 扁平合并多组订单 ID：转整型、过滤 <= 0、去重并保持首次出现顺序
     * @return int[]
     */
    public static function mergeUniqueOrderIds(array ...$idGroups): array
    {
        $ids = [];
        $seen = [];
        foreach ($idGroups as $group) {
            foreach ((array)$group as $id) {
                $id = (int)$id;
                if ($id <= 0 || isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /**
     * @notes 服务人员名下订单 ID（订单项成员 + 主理人 + 增派协作者）
     * 优先走索引表快路径，彻底消灭 LIKE JSON 全表扫描；未跑迁移旧库优雅降级。
     * @return int[]
     */
    public static function resolveStaffOrderIds(int $staffId): array
    {
        $itemOrderIds = OrderItem::where('staff_id', $staffId)
            ->whereIn('item_type', [OrderItem::TYPE_SERVICE, OrderItem::TYPE_RELATED_STAFF])
            ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
            ->column('order_id');

        if (OrderWeddingCollaborator::hasTable()) {
            $leadOrderIds = OrderWeddingWorkspace::where('lead_staff_id', $staffId)->column('order_id');
            $collabOrderIds = OrderWeddingCollaborator::listOrderIdsByStaff($staffId);
            return self::mergeUniqueOrderIds($itemOrderIds, $leadOrderIds, $collabOrderIds);
        }

        // 未迁移旧环境兜底：保留 lead_staff_id + extra_collaborators_json 兼容查询路径
        $workspaceRows = OrderWeddingWorkspace::field('order_id, lead_staff_id, extra_collaborators_json')
            ->where(static function ($query) use ($staffId) {
                $query->where('lead_staff_id', $staffId)
                    ->whereOr('extra_collaborators_json', 'like', '%"staff_id":' . $staffId . '%');
            })
            ->select()
            ->toArray();

        $workspaceOrderIds = [];
        foreach ($workspaceRows as $row) {
            if ((int)($row['lead_staff_id'] ?? 0) === $staffId) {
                $workspaceOrderIds[] = (int)$row['order_id'];
                continue;
            }
            foreach (OrderWeddingWorkspace::decodeArray($row['extra_collaborators_json'] ?? '') as $collaborator) {
                if (is_array($collaborator) && (int)($collaborator['staff_id'] ?? 0) === $staffId) {
                    $workspaceOrderIds[] = (int)$row['order_id'];
                    break;
                }
            }
        }

        return self::mergeUniqueOrderIds($itemOrderIds, $workspaceOrderIds);
    }

    /**
     * @notes 服务人员 / 平台管理员可访问的订单列表（完整承接原 WeddingWorkspaceService::listAccessibleOrders）
     */
    public static function listAccessibleOrders(int $staffId, bool $isPlatformAdmin, array $filters = []): array
    {
        $query = Order::whereNotIn('order_status', [
            Order::STATUS_CANCELLED,
            Order::STATUS_REFUNDED,
            Order::STATUS_USER_DELETED,
        ]);

        if (!$isPlatformAdmin) {
            if ($staffId <= 0) {
                return ['lists' => [], 'count' => 0];
            }
            $orderIds = self::resolveStaffOrderIds($staffId);
            if (empty($orderIds)) {
                return ['lists' => [], 'count' => 0];
            }
            $query->whereIn('id', $orderIds);
        }

        $keyword = trim((string)($filters['keyword'] ?? ''));
        if ($keyword !== '') {
            $like = '%' . $keyword . '%';
            $query->where(static function ($q) use ($like) {
                $q->whereLike('order_sn', $like)
                    ->whereOr('contact_name', 'like', $like)
                    ->whereOr('service_address', 'like', $like);
            });
        }

        $count = (int)$query->count();

        $page = max(1, (int)($filters['page'] ?? 1));
        $limit = max(1, min(200, (int)($filters['limit'] ?? 20)));
        $orders = $query->order('service_date', 'desc')
            ->order('id', 'desc')
            ->page($page, $limit)
            ->select()
            ->toArray();

        if (empty($orders)) {
            return ['lists' => [], 'count' => $count];
        }

        $orderIds = array_map('intval', array_column($orders, 'id'));
        $workspaceMap = [];
        foreach (OrderWeddingWorkspace::whereIn('order_id', $orderIds)->select()->toArray() as $workspace) {
            $workspaceMap[(int)$workspace['order_id']] = $workspace;
        }

        $userIds = array_values(array_unique(array_filter(array_map('intval', array_column($orders, 'user_id')))));
        $nicknameMap = [];
        if (!empty($userIds)) {
            $nicknameMap = User::whereIn('id', $userIds)->column('nickname', 'id');
        }

        $lists = [];
        foreach ($orders as $order) {
            $workspace = $workspaceMap[(int)$order['id']] ?? null;
            $customerName = trim((string)($order['contact_name'] ?? ''));
            if ($customerName === '') {
                $customerName = (string)($nicknameMap[(int)($order['user_id'] ?? 0)] ?? '');
            }
            $lists[] = [
                'order_id' => (int)$order['id'],
                'order_sn' => (string)($order['order_sn'] ?? ''),
                'service_date' => (string)($order['service_date'] ?? ''),
                'service_address' => (string)($order['service_address'] ?? ''),
                'customer_name' => $customerName,
                'contact_mobile' => (string)($order['contact_mobile'] ?? ''),
                'order_status' => (int)($order['order_status'] ?? 0),
                'order_status_text' => Order::getStatusText((int)($order['order_status'] ?? 0)),
                'workspace_id' => $workspace ? (int)$workspace['id'] : 0,
                'has_workspace' => $workspace ? 1 : 0,
                'ceremony_status' => $workspace
                    ? (string)$workspace['ceremony_status']
                    : OrderWeddingWorkspace::CEREMONY_DRAFT,
                'confirmed_version' => $workspace ? (int)$workspace['confirmed_version'] : 0,
                'memorial_status' => $workspace
                    ? (string)$workspace['memorial_status']
                    : OrderWeddingWorkspace::MEMORIAL_NONE,
            ];
        }

        return ['lists' => $lists, 'count' => $count];
    }
}
