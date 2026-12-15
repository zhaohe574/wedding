<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\model\order\Order;
use app\common\model\order\OrderItem;
use app\common\model\order\OrderLog;
use think\facade\Db;

/** 整单履约授权与财务、取消权限独立。读写使用相同的有效项和核对版本。 */
final class OrderExecutionService
{
    public static function items(array $orderIds, bool $lock = false): array
    {
        if (!$orderIds) return [];
        $query = Db::name('order_item')->whereIn('order_id', $orderIds)
            ->whereIn('item_type', [OrderItem::TYPE_SERVICE, OrderItem::TYPE_RELATED_STAFF])
            ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
            ->field('id,order_id,staff_id,staff_name,package_id,package_name,service_date,item_type,item_status,arrival_time')
            ->order('id', 'asc');
        if ($lock) $query->lock(true);
        $grouped = [];
        foreach ($query->select()->toArray() as $item) $grouped[$item['order_id']][] = $item;
        return $grouped;
    }

    public static function summary(array $order, array $items, int $staffId, bool $operations = false): array
    {
        $status = (int)$order['order_status'];
        $scheduled = $status === Order::STATUS_PENDING_SERVICE && empty($order['is_paused']);
        $serving = $status === Order::STATUS_IN_SERVICE && empty($order['is_paused']);
        $responsible = $operations;
        foreach ($items as $item) {
            if ($staffId > 0 && (int)$item['staff_id'] === $staffId && (int)$item['item_type'] === OrderItem::TYPE_SERVICE) {
                $responsible = true;
            }
        }
        $canCheck = $serving && $responsible;
        $enabled = $canCheck && ($operations || Order::canStaffCompleteService());
        $ready = Order::itemsReady($items);
        $rows = [];
        foreach ($items as $item) {
            $mine = $staffId > 0 && (int)$item['staff_id'] === $staffId;
            if (!$mine && !$responsible) continue;
            $itemStatus = (int)$item['item_status'];
            $actions = [];
            if ($mine && ($scheduled || $serving)) {
                if (empty($item['arrival_time']) && $itemStatus !== OrderItem::STATUS_COMPLETED) $actions[] = 'arrive';
                if ($serving && $itemStatus === OrderItem::STATUS_PENDING) $actions[] = 'start';
                if ($serving && $itemStatus === OrderItem::STATUS_IN_SERVICE) $actions[] = 'complete';
                $actions[] = 'exception';
                if ($canCheck && !$enabled) $actions[] = 'verify';
            }
            $rows[] = [
                'id' => (int)$item['id'], 'staff_name' => $item['staff_name'], 'package_name' => $item['package_name'],
                'mine' => $mine, 'arrived' => !empty($item['arrival_time']), 'item_status' => $itemStatus,
                'status_text' => match ($itemStatus) {
                    OrderItem::STATUS_COMPLETED => '已完成', OrderItem::STATUS_IN_SERVICE => '服务中',
                    default => empty($item['arrival_time']) ? '待开工' : '已到场',
                },
                'actions' => $actions,
            ];
        }
        $balance = (float)($order['balance_amount'] ?? 0) > 0 && empty($order['balance_paid']);
        $version = [$order['id'], $status, $items, $order['balance_amount'] ?? 0, $order['balance_paid'] ?? 0,
            $order['pay_status'], $order['paid_amount'] ?? 0, $order['pay_amount'] ?? 0, $order['deposit_paid'] ?? 0];
        return [
            'version' => hash('sha256', json_encode($version, JSON_THROW_ON_ERROR)),
            'responsible' => $responsible, 'can_start' => $scheduled && $responsible,
            'can_check' => $canCheck, 'can_complete' => $enabled && $ready,
            'blocked_reason' => match (true) {
                !$responsible => '仅本单负责人可核对完工', !$serving => '订单尚未开工或已结束',
                !$ready => '仍有服务项未完成，请联系对应人员或登记异常',
                !$enabled => '平台未开放完工，请申请核实', default => '',
            },
            'balance_effect' => $balance ? '本单完工后开放尾款，结清后进入结算' : '本单无待收尾款',
            'items' => $rows,
        ];
    }

    public static function act(int $userId, int $orderId, int $itemId, string $action, string $note): void
    {
        Db::transaction(static function () use ($userId, $orderId, $itemId, $action, $note) {
            $order = Order::where('id', $orderId)->lock(true)->find();
            $staffId = StaffService::getStaffIdByUserId($userId);
            if (!$order || !$staffId) throw new \RuntimeException('无权操作该订单');
            $items = self::items([$orderId], true)[$orderId] ?? [];
            $execution = self::summary($order->getData(), $items, $staffId);
            $mine = array_column($execution['items'], null, 'id')[$itemId] ?? null;
            if (!$mine || !$mine['mine'] || !in_array($action, $mine['actions'], true)) {
                throw new \RuntimeException('服务项或授权已变化，请刷新后核对');
            }
            $labels = ['arrive' => '到场', 'start' => '开工', 'complete' => '完成', 'exception' => '登记异常', 'verify' => '申请核实'];
            $now = time();
            $changes = match ($action) {
                'arrive' => ['arrival_time' => $now],
                'start' => ['item_status' => OrderItem::STATUS_IN_SERVICE],
                'complete' => ['item_status' => OrderItem::STATUS_COMPLETED],
                default => [],
            };
            $content = '服务项 #' . $itemId . ' ' . $labels[$action];
            if ($changes) {
                OrderItem::where('id', $itemId)->update($changes + ['update_time' => $now]);
            } else {
                if (trim($note) === '' || mb_strlen($note) > 300) throw new \RuntimeException('请填写 1～300 字的核实说明');
                $content .= '，' . trim($note);
            }
            $status = (int)$order->order_status;
            OrderLog::addLog($orderId, OrderLog::OPERATOR_STAFF, $staffId, 'item_' . $action, $status, $status, $content);
        });
    }
}
