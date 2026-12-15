<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 完单后置统一管线
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\service;

use app\common\model\aftersale\ServiceCallback;
use app\common\model\order\Order;
use app\common\model\staff\Staff;
use think\facade\Log;
use think\facade\Db;

/**
 * 完单后置单一权威管线
 *
 * 将全部完单路径（全额后完成、线下收款审核、后台确认收款、微信线上尾款支付、
 * 尾款超时收口）统一收敛至事务提交后的后置动作序列，消除事务内零散调用与重复通知，
 * 并对每个子动作做独立异常隔离。
 *
 * Class OrderCompletionService
 * @package app\common\service
 */
class OrderCompletionService
{
    public const STEP_STAFF_STATS = 'staff_stats';
    public const STEP_STAFF_SETTLEMENT = 'staff_settlement';
    public const STEP_SERVICE_CALLBACK = 'service_callback';
    public const STEP_COMPLETED_NOTICE = 'order_completed_notice';
    public const STEP_WEDDING_MEMORIAL = 'wedding_memorial_draft';

    public const STEPS = [
        self::STEP_STAFF_STATS,
        self::STEP_STAFF_SETTLEMENT,
        self::STEP_SERVICE_CALLBACK,
        self::STEP_COMPLETED_NOTICE,
        self::STEP_WEDDING_MEMORIAL,
    ];

    /**
     * @notes 判定支付回调是否应触发完单后置链路
     *
     * 重复支付回调（should_notify=false）、异常迟到回调（should_notify=false）、
     * 仅定金/全款未完单回调（should_notify_completed=false）绝不触发完单后置链路。
     */
    public static function shouldDispatchCompletion(array $payResultContext): bool
    {
        return (int)($payResultContext['order_id'] ?? 0) > 0
            && !empty($payResultContext['should_notify'])
            && !empty($payResultContext['should_notify_completed']);
    }

    /**
     * @notes 统一后置完单管线
     * @param int $orderId
     * @param array $options
     *  - exclude_steps: string[] 需跳过的步骤（如尾款超时收口跳过 order_completed_notice）
     *  - handlers: array<string, callable> 可选，纯内存单测注入
     *  - order_status: int 可选，单测直接注入订单状态
     *  - suppress_log: bool 可选，跳过 Log::error，避免无 ThinkPHP App 上下文时出错
     * @return array
     */
    public static function handlePostCommit(int $orderId, array $options = []): array
    {
        if ($orderId <= 0) {
            return ['executed' => false, 'reason' => 'invalid_order_id', 'steps' => []];
        }

        $handlers = $options['handlers'] ?? null;
        $excludeSteps = (array)($options['exclude_steps'] ?? []);
        $production = $handlers === null;
        $pipeline = self::STEPS;
        if (array_key_exists('order_status', $options)) {
            $status = (int)$options['order_status'];
        } elseif ($handlers === null) {
            $order = Order::find($orderId);
            if (!$order) return ['executed' => false, 'reason' => 'order_not_found', 'steps' => []];
            $status = (int)$order->order_status;
            if ($order->isInBalancePendingPaymentStage() && (int)$order->complete_time > 0) {
                $pipeline = [self::STEP_SERVICE_CALLBACK, self::STEP_WEDDING_MEMORIAL, 'service_notice'];
            } elseif (!Order::isSettled($order->getData())) {
                return ['executed' => false, 'reason' => 'unsettled', 'steps' => []];
            }
        } else {
            // 注入 handlers 但未注入 order_status：无法判定完成状态，保守不执行。
            return ['executed' => false, 'reason' => 'status_unknown', 'steps' => []];
        }

        if ($pipeline === self::STEPS && !in_array($status, [Order::STATUS_COMPLETED, Order::STATUS_REVIEWED], true)) {
            return ['executed' => false, 'reason' => 'status_not_completed', 'order_status' => $status, 'steps' => []];
        }

        if ($handlers === null) {
            $handlers = self::defaultHandlers();
        }

        $steps = [];
        foreach ($pipeline as $step) {
            if (in_array($step, $excludeSteps, true)) {
                $steps[$step] = ['ok' => true, 'skipped' => true, 'error' => ''];
                continue;
            }

            $handler = $handlers[$step] ?? null;
            if (!is_callable($handler)) {
                $steps[$step] = ['ok' => false, 'skipped' => false, 'error' => 'handler_not_callable'];
                continue;
            }

            try {
                $skipped = false;
                if ($production) {
                    $skipped = !self::runOnce($orderId, $step, $handler);
                } else {
                    $handler($orderId);
                }
                $steps[$step] = ['ok' => true, 'skipped' => $skipped, 'error' => ''];
            } catch (\Throwable $e) {
                $steps[$step] = ['ok' => false, 'skipped' => false, 'error' => $e->getMessage()];
                if (empty($options['suppress_log'])) {
                    try {
                        Log::error('订单完成后置步骤执行失败 order_id=' . $orderId . ' step=' . $step . ' error=' . $e->getMessage());
                    } catch (\Throwable $logError) {
                        // 无 ThinkPHP App 上下文时忽略日志失败，保证后续步骤不被阻断
                    }
                }
            }
        }

        return ['executed' => true, 'reason' => 'ok', 'order_id' => $orderId, 'steps' => $steps];
    }

    /**
     * 每个动作单独加订单行锁，动作与完成标记在同一事务提交，失败时允许单独重试。
     */
    private static function runOnce(int $orderId, string $step, callable $handler): bool
    {
        return Db::transaction(static function () use ($orderId, $step, $handler) {
            $order = Order::where('id', $orderId)->lock(true)->find();
            if (!$order) return false;
            $settled = Order::isSettled($order->getData())
                && in_array((int)$order->order_status, [Order::STATUS_COMPLETED, Order::STATUS_REVIEWED], true);
            $serviceOnly = $order->isInBalancePendingPaymentStage() && (int)$order->complete_time > 0;
            if ($step === 'service_notice' && !$serviceOnly) return false;
            if (!$settled && (!$serviceOnly || !in_array($step, [self::STEP_SERVICE_CALLBACK, self::STEP_WEDDING_MEMORIAL, 'service_notice'], true))) return false;
            $key = ['order_id' => $orderId, 'step' => $step];
            if (Db::name('order_completion_step')->where($key)->find()) return false;
            $handler($orderId);
            Db::name('order_completion_step')->insert($key + ['create_time' => time()]);
            return true;
        });
    }

    /**
     * 默认后置动作。
     */
    private static function defaultHandlers(): array
    {
        return [
            'service_notice' => [OrderNotificationService::class, 'notifyOnOrderServiceCompleted'],
            self::STEP_STAFF_STATS => static function (int $orderId): void {
                Staff::refreshServiceStatsByOrder($orderId);
            },
            self::STEP_STAFF_SETTLEMENT => static function (int $orderId): void {
                (new StaffSettlementService())->generateFromCompletedOrder($orderId);
            },
            self::STEP_SERVICE_CALLBACK => static function (int $orderId): void {
                if (!ServiceCallback::autoCreateAfterServiceCallback($orderId)) {
                    throw new \RuntimeException('服务回访创建失败，保留重试资格');
                }
            },
            self::STEP_COMPLETED_NOTICE => static function (int $orderId): void {
                OrderNotificationService::notifyOnOrderCompleted($orderId);
            },
            self::STEP_WEDDING_MEMORIAL => static function (int $orderId): void {
                WeddingLiveExecutionService::onOrderCompleted($orderId);
            },
        ];
    }
}
