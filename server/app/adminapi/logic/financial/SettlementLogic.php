<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 结算管理逻辑层
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\adminapi\logic\financial;

use app\common\logic\BaseLogic;
use app\common\model\financial\SettlementBatch;
use app\common\model\financial\StaffSettlement;
use app\common\model\financial\StaffSettlementConfig;
use app\common\model\financial\StaffSettlementTransfer;
use app\common\service\StaffSettlementRepayService;
use app\common\service\StaffSettlementService;
use app\common\service\WeChatMerchantTransferService;
use think\facade\Db;

/**
 * 结算管理逻辑层
 * Class SettlementLogic
 * @package app\adminapi\logic\financial
 */
class SettlementLogic extends BaseLogic
{
    /**
     * @notes 结算详情
     */
    public static function detail(int $id): array
    {
        $settlement = StaffSettlement::with(['staff', 'team', 'leader', 'order', 'orderItem', 'batch', 'transfers', 'repays'])
            ->find($id);

        if (!$settlement) {
            return [];
        }

        $data = $settlement->toArray();
        $data['status_text'] = StaffSettlement::getStatusDesc($settlement->status);
        $data['type_text'] = StaffSettlement::getTypeDesc($settlement->settlement_type);
        $data['settle_way_text'] = StaffSettlement::getSettleWayDesc($settlement->settle_way);
        $data['settlement_mode_text'] = StaffSettlementConfig::getModeDesc((int)($settlement->settlement_mode ?? StaffSettlementConfig::MODE_RATE));
        $data['scope_type_text'] = StaffSettlementConfig::getScopeDesc((int)($settlement->scope_type ?? StaffSettlementConfig::SCOPE_DEFAULT));
        $data['is_no_payout'] = $settlement->isNoPayout() ? 1 : 0;
        $data['is_offline_payment_order'] = self::isOfflinePaymentOrderData($data) ? 1 : 0;
        $data['platform_commission_amount'] = round((float)($data['platform_amount'] ?? $data['company_amount'] ?? 0), 2);
        $data['platform_paid_share_amount'] = round((float)($data['platform_paid_share_amount'] ?? 0), 2);
        $data['staff_due_platform_amount'] = round((float)($data['staff_due_platform_amount'] ?? 0), 2);
        $data['staff_due_collected_amount'] = round((float)($data['staff_due_collected_amount'] ?? 0), 2);
        $data['staff_due_left_amount'] = $settlement->getDuePlatformLeftAmount();
        $data['staff_due_collect_status_text'] = StaffSettlement::getDueCollectStatusDesc((int)($settlement->staff_due_collect_status ?? 0));
        $data['transfer_summary'] = self::buildTransferSummary($data['transfers'] ?? []);
        $repays = [];
        foreach ($settlement->repays as $repay) {
            $repays[] = StaffSettlementRepayService::formatRepay($repay);
        }
        $data['repays'] = $repays;

        return $data;
    }

    /**
     * @notes 执行单笔结算
     */
    public static function settle(int $id): bool
    {
        try {
            $settlement = StaffSettlement::find($id);
            if (!$settlement) {
                self::setError('结算记录不存在');
                return false;
            }

            if (StaffSettlementService::isOrderRefundBlocked((int)$settlement->order_id)) {
                self::setError(StaffSettlementService::REFUND_PAYOUT_BLOCKED_MESSAGE);
                return false;
            }

            if ($settlement->isNoPayout()) {
                self::setError('平台实收不足或无可打款金额，无需向服务人员打款');
                return false;
            }

            if (!in_array((int)$settlement->status, [
                StaffSettlement::STATUS_PENDING,
                StaffSettlement::STATUS_FAILED,
            ], true)) {
                self::setError('结算状态不正确');
                return false;
            }

            if ((int)$settlement->settle_way === StaffSettlement::SETTLE_WAY_WECHAT) {
                $result = (new StaffSettlementService())->sendSettlementTransfer($settlement, true);
                if (!($result['success'] ?? false)) {
                    self::setError((string)($result['message'] ?? '微信商家转账失败'));
                    return false;
                }
                return true;
            }

            // 非微信结算：事务内重锁并复核，避免并发重复结算
            return Db::transaction(function () use ($id) {
                $locked = StaffSettlement::where('id', $id)->lock(true)->find();
                if (!$locked) {
                    self::setError('结算记录不存在');
                    return false;
                }
                if ($locked->isNoPayout()) {
                    self::setError('平台实收不足或无可打款金额，无需向服务人员打款');
                    return false;
                }
                if (StaffSettlementService::isOrderRefundBlocked((int)$locked->order_id)) {
                    self::setError(StaffSettlementService::REFUND_PAYOUT_BLOCKED_MESSAGE);
                    return false;
                }
                if (!in_array((int)$locked->status, [
                    StaffSettlement::STATUS_PENDING,
                    StaffSettlement::STATUS_FAILED,
                ], true)) {
                    self::setError('结算状态不正确');
                    return false;
                }
                if (!$locked->settle()) {
                    self::setError('结算失败');
                    return false;
                }
                return true;
            });
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 批量结算
     */
    public static function batchSettle(array $ids): array|bool
    {
        try {
            $successCount = 0;
            $failCount = 0;
            $skipCount = 0;
            $errors = [];

            foreach ($ids as $id) {
                $settlement = StaffSettlement::find($id);
                if (!$settlement) {
                    $skipCount++;
                    continue;
                }

                if (in_array((int)$settlement->status, [
                    StaffSettlement::STATUS_PENDING,
                    StaffSettlement::STATUS_FAILED,
                ], true) && !$settlement->isNoPayout()
                    && !StaffSettlementService::isOrderRefundBlocked((int)$settlement->order_id)) {
                    $error = '';
                    try {
                        if ((int)$settlement->settle_way === StaffSettlement::SETTLE_WAY_WECHAT) {
                            $result = (new StaffSettlementService())->sendSettlementTransfer($settlement, true);
                            $success = (bool)($result['success'] ?? false);
                            $error = (string)($result['message'] ?? '微信商家转账失败');
                        } else {
                            $success = Db::transaction(function () use ($id, &$error) {
                                $locked = StaffSettlement::where('id', $id)->lock(true)->find();
                                if (!$locked) {
                                    $error = '结算记录不存在';
                                    return false;
                                }
                                if ($locked->isNoPayout()) {
                                    $error = '平台实收不足或无可打款金额，无需向服务人员打款';
                                    return false;
                                }
                                if (StaffSettlementService::isOrderRefundBlocked((int)$locked->order_id)) {
                                    $error = StaffSettlementService::REFUND_PAYOUT_BLOCKED_MESSAGE;
                                    return false;
                                }
                                if (!in_array((int)$locked->status, [
                                    StaffSettlement::STATUS_PENDING,
                                    StaffSettlement::STATUS_FAILED,
                                ], true)) {
                                    $error = '结算状态不正确';
                                    return false;
                                }
                                return $locked->settle();
                            });
                            if (!$success && $error === '') {
                                $error = '结算失败';
                            }
                        }
                    } catch (\Throwable $e) {
                        $success = false;
                        $error = $e->getMessage();
                    }

                    if ($success) {
                        $successCount++;
                    } else {
                        $failCount++;
                        if (count($errors) < 5) {
                            $errors[] = $settlement->settlement_sn . ': ' . $error;
                        }
                    }
                } else {
                    $skipCount++;
                }
            }

            return [
                'success_count' => $successCount,
                'fail_count' => $failCount,
                'skip_count' => $skipCount,
                'errors' => $errors,
            ];
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 取消结算
     */
    public static function cancel(int $id): bool
    {
        try {
            return Db::transaction(function () use ($id) {
                $settlement = StaffSettlement::where('id', $id)->lock(true)->find();
                if (!$settlement) {
                    self::setError('结算记录不存在');
                    return false;
                }

                $oldBatchId = (int)$settlement->batch_id;
                if (!$settlement->cancel()) {
                    self::setError('当前结算状态不可取消');
                    return false;
                }

                if ($oldBatchId > 0) {
                    $batch = SettlementBatch::find($oldBatchId);
                    if ($batch && !in_array((int)$batch->status, [
                        SettlementBatch::STATUS_CANCELLED,
                        SettlementBatch::STATUS_COMPLETED,
                    ], true)) {
                        $batch->updateStats();
                    }
                }

                return true;
            });
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 结算统计
     */
    public static function statistics(array $params): array
    {
        $startDate = trim((string)($params['start_date'] ?? '')) ?: date('Y-m-01');
        $endDate = trim((string)($params['end_date'] ?? '')) ?: date('Y-m-d');

        // 单条 SQL 聚合，避免 13 次 clone 查询在数据量大时串行打库
        $stats = StaffSettlement::whereBetween('service_date', [$startDate, $endDate])
            ->where('status', '<>', StaffSettlement::STATUS_CANCELLED)
            ->field([
                'SUM(CASE WHEN status = ' . StaffSettlement::STATUS_PENDING . ' THEN actual_amount ELSE 0 END) as pending_amount',
                'SUM(CASE WHEN status = ' . StaffSettlement::STATUS_SETTLED . ' THEN actual_amount ELSE 0 END) as settled_amount',
                'SUM(CASE WHEN status = ' . StaffSettlement::STATUS_PENDING . ' THEN 1 ELSE 0 END) as pending_count',
                'SUM(CASE WHEN status = ' . StaffSettlement::STATUS_SETTLED . ' THEN 1 ELSE 0 END) as settled_count',
                'SUM(CASE WHEN status = ' . StaffSettlement::STATUS_TRANSFER_PROCESSING . ' THEN 1 ELSE 0 END) as transfer_processing_count',
                'SUM(CASE WHEN status = ' . StaffSettlement::STATUS_TRANSFER_PROCESSING . ' THEN actual_amount ELSE 0 END) as transfer_processing_amount',
                'SUM(CASE WHEN status = ' . StaffSettlement::STATUS_NO_PAYOUT . ' THEN 1 ELSE 0 END) as no_payout_count',
                'SUM(CASE WHEN status = ' . StaffSettlement::STATUS_FAILED . ' THEN 1 ELSE 0 END) as failed_count',
                'SUM(CASE WHEN status = ' . StaffSettlement::STATUS_FAILED . ' THEN actual_amount ELSE 0 END) as failed_amount',
                'SUM(platform_amount) as platform_commission_amount',
                'SUM(platform_paid_share_amount) as platform_paid_share_amount',
                'SUM(staff_due_platform_amount) as staff_due_platform_amount',
                'SUM(staff_due_collected_amount) as staff_due_collected_amount',
            ])
            ->find();
        // 模型查询返回 Model 实例，必须兼容 toArray()，否则命中数据时会被清空
        $stats = $stats ? (is_array($stats) ? $stats : $stats->toArray()) : [];

        $pendingAmount = round((float)($stats['pending_amount'] ?? 0), 2);
        $settledAmount = round((float)($stats['settled_amount'] ?? 0), 2);
        $pendingCount = (int)($stats['pending_count'] ?? 0);
        $settledCount = (int)($stats['settled_count'] ?? 0);
        $transferProcessingCount = (int)($stats['transfer_processing_count'] ?? 0);
        $transferProcessingAmount = round((float)($stats['transfer_processing_amount'] ?? 0), 2);
        $noPayoutCount = (int)($stats['no_payout_count'] ?? 0);
        $failedCount = (int)($stats['failed_count'] ?? 0);
        $failedAmount = round((float)($stats['failed_amount'] ?? 0), 2);
        $staffDuePlatformAmount = round((float)($stats['staff_due_platform_amount'] ?? 0), 2);
        $staffDueCollectedAmount = round((float)($stats['staff_due_collected_amount'] ?? 0), 2);

        return [
            'pending_amount' => $pendingAmount,
            'settled_amount' => $settledAmount,
            'pending_count' => $pendingCount,
            'settled_count' => $settledCount,
            'transfer_processing_count' => $transferProcessingCount,
            'transfer_processing_amount' => $transferProcessingAmount,
            'no_payout_count' => $noPayoutCount,
            'failed_count' => $failedCount,
            'failed_amount' => $failedAmount,
            'platform_commission_amount' => round((float)($stats['platform_commission_amount'] ?? 0), 2),
            'platform_paid_share_amount' => round((float)($stats['platform_paid_share_amount'] ?? 0), 2),
            'staff_due_platform_amount' => $staffDuePlatformAmount,
            'staff_due_collected_amount' => $staffDueCollectedAmount,
            'staff_due_left_amount' => round(max($staffDuePlatformAmount - $staffDueCollectedAmount, 0), 2),
            'total_amount' => round($pendingAmount + $settledAmount + $transferProcessingAmount, 2),
            'total_count' => $pendingCount + $settledCount + $transferProcessingCount + $noPayoutCount,
        ];
    }

    /**
     * @notes 人员结算汇总
     */
    public static function staffSummary(array $params): array
    {
        $startDate = trim((string)($params['start_date'] ?? '')) ?: date('Y-m-01');
        $endDate = trim((string)($params['end_date'] ?? '')) ?: date('Y-m-d');

        $list = StaffSettlement::alias('s')
            ->leftJoin('staff st', 's.staff_id = st.id')
            ->whereBetween('s.service_date', [$startDate, $endDate])
            ->where('s.status', '<>', StaffSettlement::STATUS_CANCELLED)
            ->group('s.staff_id')
            ->field([
                's.staff_id',
                'st.name as staff_name',
                'st.avatar as staff_avatar',
                'COUNT(*) as total_count',
                'SUM(s.order_amount) as total_order_amount',
                'SUM(s.actual_amount) as total_settlement_amount',
                'SUM(s.platform_amount) as platform_commission_amount',
                'SUM(s.platform_paid_share_amount) as platform_paid_share_amount',
                'SUM(s.staff_due_platform_amount) as staff_due_platform_amount',
                'SUM(s.staff_due_collected_amount) as staff_due_collected_amount',
                'SUM(CASE WHEN s.status = ' . StaffSettlement::STATUS_PENDING . ' THEN s.actual_amount ELSE 0 END) as pending_amount',
                'SUM(CASE WHEN s.status = ' . StaffSettlement::STATUS_SETTLED . ' THEN s.actual_amount ELSE 0 END) as settled_amount',
                'SUM(CASE WHEN s.status = ' . StaffSettlement::STATUS_TRANSFER_PROCESSING . ' THEN s.actual_amount ELSE 0 END) as transfer_processing_amount',
                'SUM(CASE WHEN s.status = ' . StaffSettlement::STATUS_NO_PAYOUT . ' THEN 1 ELSE 0 END) as no_payout_count',
            ])
            ->order('total_settlement_amount', 'desc')
            ->select()
            ->toArray();

        foreach ($list as &$item) {
            $item['staff_due_left_amount'] = round(max(
                (float)($item['staff_due_platform_amount'] ?? 0) - (float)($item['staff_due_collected_amount'] ?? 0),
                0
            ), 2);
        }
        unset($item);

        return $list;
    }

    /**
     * @notes 创建结算批次
     */
    public static function createBatch(array $params): array|bool
    {
        $startDate = $params['settle_start_date'];
        $endDate = $params['settle_end_date'];
        if (strtotime((string)$endDate) < strtotime((string)$startDate)) {
            self::setError('结算结束日期不能早于开始日期');
            return false;
        }

        Db::startTrans();
        try {
            $pendingSettlements = StaffSettlement::where('status', StaffSettlement::STATUS_PENDING)
                ->where('settle_way', '<>', StaffSettlement::SETTLE_WAY_NO_PAYOUT)
                ->where('batch_id', 0)
                ->whereBetween('service_date', [$startDate, $endDate])
                ->lock(true)
                ->select();

            if ($pendingSettlements->isEmpty()) {
                Db::rollback();
                self::setError('没有找到待结算的记录');
                return false;
            }

            // 退款阻断中的订单不进批次，避免批次执行时整批被跳过
            $validSettlements = [];
            foreach ($pendingSettlements as $settlement) {
                if (StaffSettlementService::isOrderRefundBlocked((int)$settlement->order_id)) {
                    continue;
                }
                $validSettlements[] = $settlement;
            }

            if (empty($validSettlements)) {
                Db::rollback();
                self::setError('没有找到待结算的记录');
                return false;
            }

            $settlementIds = [];
            $totalAmount = 0.0;
            foreach ($validSettlements as $settlement) {
                $settlementIds[] = (int)$settlement->id;
                $totalAmount += (float)($settlement->actual_amount ?? 0);
            }
            $totalAmount = round($totalAmount, 2);

            $batch = SettlementBatch::createBatch([
                'batch_name' => $params['batch_name'] ?? '结算批次-' . date('Y-m-d'),
                'settle_start_date' => $startDate,
                'settle_end_date' => $endDate,
                'total_count' => count($validSettlements),
                'total_amount' => $totalAmount,
                'remark' => $params['remark'] ?? '',
            ]);

            StaffSettlement::whereIn('id', $settlementIds)
                ->update(['batch_id' => $batch->id]);

            Db::commit();
            return [
                'batch_id' => $batch->id,
                'batch_sn' => $batch->batch_sn,
                'total_count' => count($validSettlements),
                'total_amount' => round($totalAmount, 2),
            ];
        } catch (\Exception $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 审核批次
     */
    public static function auditBatch(array $params, int $adminId): bool
    {
        try {
            return Db::transaction(function () use ($params, $adminId) {
                $batch = SettlementBatch::where('id', (int)($params['batch_id'] ?? 0))->lock(true)->find();
                if (!$batch) {
                    self::setError('批次不存在');
                    return false;
                }

                if ((int)($params['status'] ?? 0) === 1) {
                    if (!$batch->approve($adminId, (string)($params['remark'] ?? ''))) {
                        self::setError('批次状态不正确');
                        return false;
                    }
                    return true;
                }

                if (!$batch->cancel()) {
                    self::setError('批次状态不正确');
                    return false;
                }
                return true;
            });
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 执行批次结算
     */
    public static function executeBatch(array $params, int $adminId): array|bool
    {
        try {
            // 抢占与状态校验放在事务内完成，微信 HTTP 请求留在事务外
            $batch = Db::transaction(function () use ($params, $adminId) {
                $batch = SettlementBatch::where('id', (int)($params['batch_id'] ?? 0))->lock(true)->find();
                if (!$batch) {
                    self::setError('批次不存在');
                    return null;
                }

                if (!$batch->startExecute($adminId)) {
                    self::setError('批次状态不正确');
                    return null;
                }

                return $batch;
            });

            if (!$batch) {
                return false;
            }

            return $batch->execute();
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 取消批次
     */
    public static function cancelBatch(array $params): bool
    {
        try {
            return Db::transaction(function () use ($params) {
                $batch = SettlementBatch::where('id', (int)($params['batch_id'] ?? 0))->lock(true)->find();
                if (!$batch) {
                    self::setError('批次不存在');
                    return false;
                }

                if (!$batch->cancel()) {
                    self::setError('批次状态不正确');
                    return false;
                }
                return true;
            });
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 结算配置列表
     */
    public static function configLists(): array
    {
        $list = StaffSettlementConfig::with(['staff', 'category', 'team'])
            ->order('is_default', 'desc')
            ->order('scope_type', 'asc')
            ->order('id', 'asc')
            ->select()
            ->toArray();

        foreach ($list as &$item) {
            $item['cycle_text'] = StaffSettlementConfig::getCycleDesc($item['settle_cycle']);
            $item['status_text'] = StaffSettlementConfig::getStatusDesc($item['status']);
            $item['scope_type_text'] = StaffSettlementConfig::getScopeDesc((int)($item['scope_type'] ?? StaffSettlementConfig::SCOPE_DEFAULT));
            $item['settlement_mode_text'] = StaffSettlementConfig::getModeDesc((int)($item['settlement_mode'] ?? StaffSettlementConfig::MODE_RATE));
        }

        return $list;
    }

    /**
     * @notes 添加结算配置
     */
    public static function addConfig(array $params): bool
    {
        try {
            self::validateConfigPayload($params);
            StaffSettlementConfig::createConfig($params);
            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 编辑结算配置
     */
    public static function editConfig(array $params): bool
    {
        try {
            $config = StaffSettlementConfig::find($params['id']);
            if (!$config) {
                self::setError('配置不存在');
                return false;
            }

            self::validateConfigPayload($params);
            return $config->saveConfig($params);
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 删除结算配置
     */
    public static function deleteConfig(int $id): bool
    {
        try {
            $config = StaffSettlementConfig::find($id);
            if (!$config) {
                self::setError('配置不存在');
                return false;
            }

            if ($config->is_default) {
                self::setError('默认配置不能删除');
                return false;
            }

            return $config->delete();
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 后台手动生成结算记录
     */
    public static function generate(array $params): array|bool
    {
        try {
            $startDate = trim((string)($params['start_date'] ?? '')) ?: date('Y-m-d', strtotime('-90 days'));
            $endDate = trim((string)($params['end_date'] ?? '')) ?: date('Y-m-d');
            $count = (new StaffSettlementService())->generateFromCompletedOrders($startDate, $endDate);
            return ['count' => $count];
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 重试转账
     */
    public static function retryTransfer(int $id): bool
    {
        $settlement = StaffSettlement::find($id);
        if ($settlement && $settlement->isNoPayout()) {
            self::setError('平台实收不足或无可打款金额，无需向服务人员打款');
            return false;
        }

        $result = (new StaffSettlementService())->retryTransfer($id);
        if (!($result['success'] ?? false)) {
            self::setError((string)($result['message'] ?? '转账重试失败'));
            return false;
        }
        return true;
    }


    /**
     * @notes 同步转账状态
     */
    public static function syncTransfer(int $id = 0): array|bool
    {
        try {
            return (new StaffSettlementService())->syncTransferStatus($id);
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 转账明细
     */
    public static function transferDetail(int $id): array
    {
        $settlement = StaffSettlement::with(['transfers'])
            ->find($id);
        if (!$settlement) {
            return [];
        }
        $transfers = $settlement->transfers ? $settlement->transfers->toArray() : [];
        foreach ($transfers as &$transfer) {
            $transfer['status_text'] = StaffSettlementTransfer::getStatusDesc((int)$transfer['status']);
        }
        return [
            'settlement_id' => (int)$settlement->id,
            'settlement_sn' => (string)$settlement->settlement_sn,
            'status_text' => StaffSettlement::getStatusDesc((int)$settlement->status),
            'transfer_summary' => self::buildTransferSummary($transfers),
            'transfers' => $transfers,
        ];
    }

    /**
     * @notes 转账配置
     */
    public static function transferConfig(): array
    {
        return WeChatMerchantTransferService::getConfig();
    }

    /**
     * @notes 校验结算配置业务字段
     */
    protected static function validateConfigPayload(array $params): void
    {
        $scopeType = (int)($params['scope_type'] ?? StaffSettlementConfig::SCOPE_DEFAULT);
        if ($scopeType === StaffSettlementConfig::SCOPE_STAFF && (int)($params['staff_id'] ?? 0) <= 0) {
            throw new \RuntimeException('人员配置必须选择服务人员');
        }
        if ($scopeType === StaffSettlementConfig::SCOPE_TEAM && (int)($params['team_id'] ?? 0) <= 0) {
            throw new \RuntimeException('队伍配置必须选择服务队伍');
        }

        $settlementMode = (int)($params['settlement_mode'] ?? StaffSettlementConfig::MODE_RATE);
        if ($settlementMode === StaffSettlementConfig::MODE_MONTHLY && (float)($params['monthly_fee'] ?? 0) <= 0) {
            throw new \RuntimeException('包月模式必须填写包月金额');
        }
        if ($settlementMode === StaffSettlementConfig::MODE_RATE) {
            $companyRate = (float)($params['company_rate'] ?? 0);
            $leaderRate = (float)($params['leader_rate'] ?? 0);
            if ($companyRate + $leaderRate > 100) {
                throw new \RuntimeException('公司抽成比例和队长抽成比例合计不能超过100%');
            }
        }
    }

    /**
     * @notes 保存转账配置
     */
    public static function saveTransferConfig(array $params): array|bool
    {
        try {
            return WeChatMerchantTransferService::saveConfig($params);
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 构造转账摘要
     */
    public static function buildTransferSummary(array $transfers): array
    {
        return StaffSettlementService::buildTransferSummary($transfers);
    }

    protected static function isOfflinePaymentOrderData(array $data): bool
    {
        $order = $data['order'] ?? [];
        return (int)($order['payment_channel'] ?? 0) === \app\common\model\order\Order::PAYMENT_CHANNEL_OFFLINE
            || (int)($order['pay_type'] ?? 0) === \app\common\model\order\Order::PAY_WAY_OFFLINE
            || trim((string)($order['pay_voucher'] ?? '')) !== '';
    }
}
