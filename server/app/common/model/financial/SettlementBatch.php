<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 结算批次模型
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\model\financial;

use app\common\model\BaseModel;
use app\common\service\StaffSettlementService;
use think\facade\Db;

/**
 * 结算批次模型
 * Class SettlementBatch
 * @package app\common\model\financial
 */
class SettlementBatch extends BaseModel
{
    protected $name = 'settlement_batch';

    // 状态
    const STATUS_PENDING = 0;      // 待审核
    const STATUS_APPROVED = 1;     // 审核通过
    const STATUS_PROCESSING = 2;   // 处理中
    const STATUS_COMPLETED = 3;    // 已完成
    const STATUS_CANCELLED = 4;    // 已取消

    /**
     * @notes 状态描述
     */
    public static function getStatusDesc($value = true)
    {
        $data = [
            self::STATUS_PENDING => '待审核',
            self::STATUS_APPROVED => '审核通过',
            self::STATUS_PROCESSING => '处理中',
            self::STATUS_COMPLETED => '已完成',
            self::STATUS_CANCELLED => '已取消',
        ];
        if ($value === true) {
            return $data;
        }
        return $data[$value] ?? '';
    }

    /**
     * @notes 关联结算记录
     */
    public function settlements()
    {
        return $this->hasMany(StaffSettlement::class, 'batch_id', 'id');
    }

    /**
     * @notes 生成批次编号
     */
    public static function generateBatchSn(): string
    {
        return 'BAT' . date('ymdHis') . bin2hex(random_bytes(8));
    }

    /**
     * @notes 创建结算批次
     */
    public static function createBatch(array $data): self
    {
        $batch = new self();
        $batch->batch_sn = self::generateBatchSn();
        $batch->batch_name = $data['batch_name'] ?? '结算批次-' . date('Y-m-d');
        $batch->settle_start_date = $data['settle_start_date'];
        $batch->settle_end_date = $data['settle_end_date'];
        $batch->total_count = $data['total_count'] ?? 0;
        $batch->total_amount = $data['total_amount'] ?? 0;
        $batch->status = self::STATUS_PENDING;
        $batch->remark = $data['remark'] ?? '';
        $batch->save();
        return $batch;
    }

    /**
     * @notes 审核通过
     */
    public function approve(int $adminId, string $remark = ''): bool
    {
        if ((int)$this->status !== self::STATUS_PENDING) {
            return false;
        }
        $this->status = self::STATUS_APPROVED;
        $this->audit_admin_id = $adminId;
        $this->audit_time = time();
        $this->audit_remark = $remark;
        return $this->save();
    }

    /**
     * @notes 开始执行
     * 原子条件更新：并发/重复点击只有一次能从「审核通过」推进到「处理中」
     */
    public function startExecute(int $adminId): bool
    {
        $now = time();
        $affected = self::where('id', (int)$this->id)
            ->where('status', self::STATUS_APPROVED)
            ->update([
                'status' => self::STATUS_PROCESSING,
                'execute_admin_id' => $adminId,
                'execute_time' => $now,
                'update_time' => $now,
            ]);
        if ($affected <= 0) {
            return false;
        }
        $this->status = self::STATUS_PROCESSING;
        $this->execute_admin_id = $adminId;
        $this->execute_time = $now;
        return true;
    }

    /**
     * @notes 执行结算
     */
    public function execute(): array
    {
        if ((int)$this->status !== self::STATUS_PROCESSING) {
            return ['success' => false, 'message' => '批次状态不正确'];
        }
        
        $sentCount = 0;
        $settledCount = 0;
        $waitConfirmCount = 0;
        $processingCount = 0;
        $failCount = 0;
        $sentAmount = 0;
        $settledAmount = 0;
        $failAmount = 0;
        
        $settlements = StaffSettlement::where('batch_id', $this->id)
            ->where('status', StaffSettlement::STATUS_PENDING)
            ->where('settle_way', '<>', StaffSettlement::SETTLE_WAY_NO_PAYOUT)
            ->select();
        
        foreach ($settlements as $settlement) {
            try {
                if (StaffSettlementService::isOrderRefundBlocked((int)$settlement->order_id)) {
                    // 订单退款中/已退款：跳过打款，不标记结算失败
                    $failCount++;
                    $failAmount += (float)$settlement->actual_amount;
                    continue;
                }
                if ($settlement->isNoPayout()) {
                    $success = false;
                } elseif ((int)$settlement->settle_way === StaffSettlement::SETTLE_WAY_WECHAT) {
                    $result = (new StaffSettlementService())->sendSettlementTransfer($settlement, true);
                    $success = (bool)($result['success'] ?? false);
                } else {
                    $success = $settlement->settle();
                }

                if ($success) {
                    $sentCount++;
                    $sentAmount += (float)$settlement->actual_amount;
                    $freshSettlement = StaffSettlement::find((int)$settlement->id) ?: $settlement;
                    if ((int)$freshSettlement->status === StaffSettlement::STATUS_SETTLED) {
                        $settledCount++;
                        $settledAmount += (float)$freshSettlement->actual_amount;
                    } elseif ((int)$freshSettlement->status === StaffSettlement::STATUS_TRANSFER_PROCESSING) {
                        $transferStats = StaffSettlementService::getTransferStatusCounts((int)$freshSettlement->id);
                        if ($transferStats['wait_confirm_count'] > 0) {
                            $waitConfirmCount++;
                        } else {
                            $processingCount++;
                        }
                    }
                } else {
                    $failCount++;
                    $failAmount += (float)$settlement->actual_amount;
                }
            } catch (\Throwable $e) {
                $settlement->markFailed($e->getMessage());
                $failCount++;
                $failAmount += (float)$settlement->actual_amount;
            }
        }
        
        // 更新批次统计（重锁批次行，避免并发刷新丢失统计）
        Db::transaction(function () use ($sentCount, $failCount, $sentAmount, $failAmount) {
            $batch = self::where('id', (int)$this->id)->lock(true)->find();
            if (!$batch) {
                return;
            }
            $batch->success_count = $sentCount;
            $batch->fail_count = $failCount;
            $batch->success_amount = $sentAmount;
            $batch->fail_amount = $failAmount;
            $batch->status = self::STATUS_COMPLETED;
            $batch->complete_time = time();
            $batch->save();
        });
        
        return [
            'success' => true,
            'success_count' => $sentCount,
            'sent_count' => $sentCount,
            'settled_count' => $settledCount,
            'wait_confirm_count' => $waitConfirmCount,
            'processing_count' => $processingCount,
            'fail_count' => $failCount,
            'success_amount' => $sentAmount,
            'sent_amount' => $sentAmount,
            'settled_amount' => $settledAmount,
            'fail_amount' => $failAmount,
        ];
    }

    /**
     * @notes 取消批次
     */
    public function cancel(): bool
    {
        return Db::transaction(function () {
            $locked = self::where('id', (int)$this->id)->lock(true)->find();
            if (!$locked) {
                return false;
            }

            // 以行锁后的最新状态为准，兼容调用方持有过期模型
            $this->status = (int)$locked->status;
            if (!in_array((int)$this->status, [self::STATUS_PENDING, self::STATUS_APPROVED], true)) {
                return false;
            }

            // 释放批次关联，结算记录保持待结算状态
            StaffSettlement::where('batch_id', (int)$this->id)
                ->where('status', StaffSettlement::STATUS_PENDING)
                ->update(['batch_id' => 0, 'update_time' => time()]);

            $this->status = self::STATUS_CANCELLED;
            return $this->save();
        });
    }

    /**
     * @notes 更新统计数据
     */
    public function updateStats(): bool
    {
        if ((int)$this->status === self::STATUS_CANCELLED) {
            // 已取消批次保留取消时的快照，不再刷新统计
            return false;
        }

        $stats = StaffSettlement::where('batch_id', $this->id)
            ->field([
                'COUNT(*) as total_count',
                'SUM(actual_amount) as total_amount',
                'SUM(CASE WHEN status IN (' . StaffSettlement::STATUS_SETTLED . ',' . StaffSettlement::STATUS_TRANSFER_PROCESSING . ') THEN 1 ELSE 0 END) as success_count',
                'SUM(CASE WHEN status IN (' . StaffSettlement::STATUS_SETTLED . ',' . StaffSettlement::STATUS_TRANSFER_PROCESSING . ') THEN actual_amount ELSE 0 END) as success_amount',
                'SUM(CASE WHEN status = ' . StaffSettlement::STATUS_FAILED . ' THEN 1 ELSE 0 END) as fail_count',
                'SUM(CASE WHEN status = ' . StaffSettlement::STATUS_FAILED . ' THEN actual_amount ELSE 0 END) as fail_amount',
            ])
            ->find();
        // 模型查询返回 Model 实例，统一转数组后取值，避免依赖 ArrayAccess 语义
        $stats = $stats ? (is_array($stats) ? $stats : $stats->toArray()) : [];
        
        // 全为空时 SUM() 返回 null，必须强转避免写入 NOT NULL 列报错
        $this->total_count = (int)($stats['total_count'] ?? 0);
        $this->total_amount = round((float)($stats['total_amount'] ?? 0), 2);
        $this->success_count = (int)($stats['success_count'] ?? 0);
        $this->success_amount = round((float)($stats['success_amount'] ?? 0), 2);
        $this->fail_count = (int)($stats['fail_count'] ?? 0);
        $this->fail_amount = round((float)($stats['fail_amount'] ?? 0), 2);
        return $this->save();
    }

    /**
     * @notes 按批次ID刷新统计（供结算状态变更时联动调用）
     */
    public static function refreshStatsById(int $batchId): void
    {
        if ($batchId <= 0) {
            return;
        }

        Db::transaction(function () use ($batchId) {
            $batch = self::where('id', $batchId)->lock(true)->find();
            if (!$batch) {
                return;
            }
            if ((int)$batch->status === self::STATUS_CANCELLED) {
                return;
            }
            $batch->updateStats();
        });
    }
}
