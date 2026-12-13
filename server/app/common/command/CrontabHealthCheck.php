<?php
// +----------------------------------------------------------------------
// | likeadmin快速开发前后端分离管理后台（PHP版）
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\command;

use app\common\enum\CrontabEnum;
use app\common\model\Crontab;
use app\common\model\order\Refund;
use app\common\model\order\RefundItem;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

/**
 * 定时任务健康巡检（只读）。
 *
 * 用法：
 *   php think crontab:health
 *   php think crontab:health --stale-minutes=30
 */
class CrontabHealthCheck extends Command
{
    protected function configure()
    {
        $this->setName('crontab:health')
            ->setDescription('巡检定时任务健康状态与滞留退款积压（只读）')
            ->addOption('stale-minutes', null, Option::VALUE_REQUIRED, '滞留阈值（分钟），默认 30', 30);
    }

    protected function execute(Input $input, Output $output)
    {
        $staleMinutes = max(1, (int)$input->getOption('stale-minutes'));
        $staleThreshold = time() - $staleMinutes * 60;
        $hasHealth = Crontab::hasHealthColumns();

        // ---------- 1. 停跑 / 连续失败任务 ----------
        $field = 'id,name,command,status,status as status_desc,error,last_time';
        if ($hasHealth) {
            $field .= ',last_run_status,last_run_status as last_run_status_desc,last_success_time,consecutive_fail_count,next_retry_time,backlog_count';
        }

        $unhealthy = Crontab::field($field)
            ->where(static function ($query) use ($hasHealth) {
                $query->where('status', CrontabEnum::ERROR);
                if ($hasHealth) {
                    $query->whereOr('last_run_status', 'in', [CrontabEnum::RUN_STATUS_PARTIAL_FAIL, CrontabEnum::RUN_STATUS_FAILED]);
                    $query->whereOr('consecutive_fail_count', '>', 0);
                }
            })
            ->order('id', 'asc')
            ->select()
            ->toArray();

        if ($unhealthy) {
            $output->writeln(sprintf('== 停跑 / 连续失败任务（%d）==', count($unhealthy)));
            foreach ($unhealthy as $task) {
                $consecutive = (int)($task['consecutive_fail_count'] ?? 0);
                $lastSuccess = (string)($task['last_success_time'] ?? '');
                $nextRetry = (string)($task['next_retry_time'] ?? '');
                $backlog = (int)($task['backlog_count'] ?? 0);
                $output->writeln(sprintf(
                    '  - [%d] %s | 命令=%s | 调度开关=%s | 连续失败=%d | 最近成功=%s | 下次重试=%s | 积压=%d | 原因=%s',
                    (int)$task['id'],
                    (string)$task['name'],
                    (string)$task['command'],
                    (string)$task['status_desc'],
                    $consecutive,
                    $lastSuccess === '' ? '-' : $lastSuccess,
                    $nextRetry === '' ? '-' : $nextRetry,
                    $backlog,
                    (string)($task['error'] ?? '')
                ));
            }
        } else {
            $output->writeln('== 停跑 / 连续失败任务：无 ==');
        }

        // ---------- 2. 滞留退款积压（超过 stale-minutes 分钟） ----------
        $staleRefundCount = 0;
        try {
            $staleRefundCount = (int)Db::name('refund')
                ->where('refund_status', Refund::STATUS_APPROVED)
                ->where('update_time', '<', $staleThreshold)
                ->count();
        } catch (\Throwable $e) {
            $output->writeln('== 预约退款表未就绪，跳过滞留检查 ==');
        }

        $staleRefundItemCount = 0;
        try {
            $staleRefundItemCount = (int)Db::name('refund_item')
                ->where('refund_status', RefundItem::STATUS_PROCESSING)
                ->where('update_time', '<', $staleThreshold)
                ->count();
        } catch (\Throwable $e) {
            $output->writeln('== 退款子项表未就绪，跳过滞留检查 ==');
        }

        $output->writeln(sprintf(
            '== 滞留退款积压（超过 %d 分钟）== 预约退款待执行=%d 退款子项处理中=%d',
            $staleMinutes,
            $staleRefundCount,
            $staleRefundItemCount
        ));

        $hasIssue = count($unhealthy) > 0 || $staleRefundCount > 0 || $staleRefundItemCount > 0;
        $output->writeln($hasIssue ? '结论：发现异常' : '结论：全部健康');

        return $hasIssue ? 1 : 0;
    }
}
