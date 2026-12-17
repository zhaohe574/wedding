<?php
declare(strict_types=1);

namespace app\common\command;

use app\common\enum\CrontabEnum;
use app\common\model\wedding\OrderWeddingInteractRound;
use app\common\service\interact\WeddingInteractService;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/**
 * 婚礼现场互动滞留轮次自动补偿结算、初始化恢复与过期房间自动关开关任务（每分钟执行）。
 *
 * 1. 扫描状态仍处于 preparing / countdown / running / draining / settling 且
 *    当前时间已超过 settle_at_ms + 5000ms 的轮次，自动走强一致结算事务并推送结果。
 * 2. 扫描滞留超过 30 秒的 initializing 轮次，通过 hydrateRoomFromDb 尝试自愈恢复。
 * 3. 扫描已超过婚期次日 04:00（事后重开/操作则顺延 12 小时）的开启中互动房间，
 *    自动作废滞留无定时轮次并关闭互动开关（enabled = 0）。
 */
class SettleWeddingInteractRounds extends Command
{
    protected function configure()
    {
        $this->setName('settle_wedding_interact_rounds')
            ->setDescription('补偿结算滞留的婚礼互动轮次、恢复 initializing 状态并自动关闭过期互动开关');
    }

    protected function execute(Input $input, Output $output)
    {
        $nowMs = WeddingInteractService::nowMs();
        $deadlineMs = $nowMs - 5000;
        $staleBefore = time() - 30;

        $rows = OrderWeddingInteractRound::whereIn('status', ['preparing', 'countdown', 'running', 'draining', 'settling'])
            ->where('settle_at_ms', '>', 0)
            ->where('settle_at_ms', '<=', $deadlineMs)
            ->limit(50)
            ->select();

        $settled = 0;
        $anomalies = 0;
        $errors = 0;

        foreach ($rows as $row) {
            try {
                $res = WeddingInteractService::controlAction((int)$row->config_id, 'settle', [
                    'round_id' => (int)$row->id,
                    'is_rehearsal' => (int)$row->is_rehearsal,
                ]);
                if (!empty($res['ok'])) {
                    $settled++;
                } elseif (($res['status'] ?? '') === 'anomaly') {
                    $anomalies++;
                }
            } catch (\Throwable $e) {
                $errors++;
                $output->writeln(sprintf('轮次 #%d 补偿结算异常：%s', (int)$row->id, $e->getMessage()));
            }
        }

        // 扫描滞留超过 30s 的 initializing 轮次并尝试通过引擎 hydrateRoomFromDb 自愈恢复
        $staleInitRows = OrderWeddingInteractRound::where('status', 'initializing')
            ->where('update_time', '<=', $staleBefore)
            ->limit(20)
            ->select();

        $recoveredInit = 0;
        if (count($staleInitRows) > 0) {
            $engine = null;
            try {
                $runtime = WeddingInteractService::buildRuntime();
                $engine = $runtime['engine'] ?? null;
            } catch (\Throwable $e) {
                $errors += count($staleInitRows);
                $output->writeln('初始化互动引擎异常（initializing 恢复跳过）：' . $e->getMessage());
            }

            if ($engine !== null) {
                foreach ($staleInitRows as $row) {
                    try {
                        $rec = $engine->recoverStaleInitializingRound(
                            (int)$row->config_id,
                            !empty($row->is_rehearsal),
                            (int)$row->id
                        );
                        if (!empty($rec['recovered'])) {
                            $recoveredInit++;
                        }
                    } catch (\Throwable $e) {
                        $errors++;
                        $output->writeln(sprintf('轮次 #%d initializing 恢复异常：%s', (int)$row->id, $e->getMessage()));
                    }
                }
            }
        }

        // 3. 自动关闭已过期互动房间开关（婚期次日 04:00；事后重开/操作则顺延 12 小时）
        $autoClose = [
            'scanned' => 0,
            'closed' => 0,
            'cancelled_rounds' => 0,
            'skipped_timed' => 0,
            'errors' => 0,
            'error_messages' => [],
        ];
        try {
            $autoClose = WeddingInteractService::autoCloseExpiredRooms();
            $errors += (int)($autoClose['errors'] ?? 0);
            foreach ((array)($autoClose['error_messages'] ?? []) as $errMsg) {
                $output->writeln((string)$errMsg);
            }
        } catch (\Throwable $e) {
            $errors++;
            $output->writeln('互动开关自动关闭扫描异常：' . $e->getMessage());
        }

        $remainingOverdue = (int)OrderWeddingInteractRound::whereIn('status', ['preparing', 'countdown', 'running', 'draining', 'settling'])
            ->where('settle_at_ms', '>', 0)
            ->where('settle_at_ms', '<=', $deadlineMs)
            ->count();
        $remainingInit = (int)OrderWeddingInteractRound::where('status', 'initializing')
            ->where('update_time', '<=', $staleBefore)
            ->count();
        $backlog = $remainingOverdue + $remainingInit;

        $output->writeln('CRONTAB_META:' . json_encode([
            'backlog' => $backlog,
            'failed' => $errors,
        ], JSON_UNESCAPED_UNICODE));

        $output->writeln(sprintf(
            '互动轮次补偿扫描完成：待结算=%d，已结算=%d，异常挂起=%d，滞留初始化=%d，已恢复=%d，自动关闭开关=%d，作废滞留无定时轮次=%d，报错=%d，积压=%d',
            count($rows),
            $settled,
            $anomalies,
            count($staleInitRows),
            $recoveredInit,
            (int)($autoClose['closed'] ?? 0),
            (int)($autoClose['cancelled_rounds'] ?? 0),
            $errors,
            $backlog
        ));

        return $errors > 0 ? CrontabEnum::EXIT_PARTIAL_FAIL : CrontabEnum::EXIT_OK;
    }
}
