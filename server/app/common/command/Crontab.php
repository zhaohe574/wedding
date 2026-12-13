<?php
// +----------------------------------------------------------------------
// | likeadmin快速开发前后端分离管理后台（PHP版）
// +----------------------------------------------------------------------
// | 欢迎阅读学习系统程序代码，建议反馈是我们前进的动力
// | 开源版本可自由商用，可去除界面版权logo
// | gitee下载：https://gitee.com/likeshop_gitee/likeadmin
// | github下载：https://github.com/likeshop-github/likeadmin
// | 访问官网：https://www.likeadmin.cn
// | likeadmin团队 版权所有 拥有最终解释权
// +----------------------------------------------------------------------
// | author: likeadminTeam
// +----------------------------------------------------------------------

namespace app\common\command;

use app\common\enum\CrontabEnum;
use think\console\Command;
use think\console\Input;
use think\console\Output;
use Cron\CronExpression;
use think\facade\Console;
use think\facade\Db;
use app\common\model\Crontab as CrontabModel;

/**
 * 定时任务
 * Class Crontab
 * @package app\command
 */
class Crontab extends Command
{
    protected function configure()
    {
        $this->setName('crontab')
            ->setDescription('定时任务');
    }

    /**
     * 退避梯度：连续失败次数 -> 退避秒数（<=0 返回 0）
     */
    public static function computeBackoffSeconds(int $consecutiveFails): int
    {
        if ($consecutiveFails <= 0) {
            return 0;
        }
        return match (true) {
            $consecutiveFails >= 5 => 900,
            $consecutiveFails === 4 => 600,
            $consecutiveFails === 3 => 300,
            $consecutiveFails === 2 => 120,
            default => 60,
        };
    }

    /**
     * 解析子命令输出中的 CRONTAB_META 元信息，并剥离元信息行。
     */
    public static function parseCommandMeta(string $outputText): array
    {
        $backlog = 0;
        $failed = 0;
        $cleanLines = [];

        foreach (preg_split('/\R/', (string)$outputText) as $line) {
            $trimmed = trim($line);
            if (str_starts_with($trimmed, 'CRONTAB_META:')) {
                $json = trim(substr($trimmed, strlen('CRONTAB_META:')));
                $decoded = json_decode($json, true);
                if (is_array($decoded)) {
                    if (isset($decoded['backlog']) && is_numeric($decoded['backlog'])) {
                        $backlog = max(0, (int)$decoded['backlog']);
                    }
                    if (isset($decoded['failed']) && is_numeric($decoded['failed'])) {
                        $failed = max(0, (int)$decoded['failed']);
                    }
                }
                continue;
            }
            $cleanLines[] = $line;
        }

        return [
            'backlog' => $backlog,
            'failed' => $failed,
            'clean_output' => trim(implode("\n", $cleanLines)),
        ];
    }

    /**
     * 判断任务本轮是否应执行（调度开关、退避、cron 到期三因素解耦）。
     */
    public static function shouldRunTask(array $item, int $now): array
    {
        if ((int)($item['status'] ?? 0) !== CrontabEnum::START) {
            return ['run' => false, 'init_last_time' => null, 'reason' => 'disabled'];
        }

        $nextRetry = (int)($item['next_retry_time'] ?? 0);
        if ($nextRetry > 0) {
            if ($now < $nextRetry) {
                return ['run' => false, 'init_last_time' => null, 'reason' => 'backoff'];
            }
            return ['run' => true, 'init_last_time' => null, 'reason' => 'retry_due'];
        }

        try {
            $cron = new CronExpression((string)($item['expression'] ?? ''));
        } catch (\Throwable $e) {
            return [
                'run' => false,
                'init_last_time' => null,
                'reason' => 'invalid_expression',
                'error' => '定时规则非法：' . $e->getMessage(),
            ];
        }

        if (empty($item['last_time'])) {
            $prevTs = $cron
                ->getPreviousRunDate((new \DateTimeImmutable())->setTimestamp($now))
                ->getTimestamp();
            return ['run' => false, 'init_last_time' => $prevTs, 'reason' => 'init_last_time'];
        }

        $nextTime = $cron
            ->getNextRunDate((new \DateTimeImmutable())->setTimestamp((int)$item['last_time']))
            ->getTimestamp();
        if ($nextTime > $now) {
            return ['run' => false, 'init_last_time' => null, 'reason' => 'not_due'];
        }
        return ['run' => true, 'init_last_time' => null, 'reason' => 'cron_due'];
    }

    /**
     * 构造本轮执行结果的落库字段（绝不包含 status，永不置 ERROR）。
     */
    public static function buildRunOutcomeUpdate(array $item, bool $ok, bool $partialFail, string $errorMsg, int $backlogCount, int $now, bool $hasHealthCols): array
    {
        $update = [];

        if ($ok && !$partialFail) {
            $update['error'] = '';
            if ($hasHealthCols) {
                $update['last_run_status'] = CrontabEnum::RUN_STATUS_SUCCESS;
                $update['last_success_time'] = $now;
                $update['consecutive_fail_count'] = 0;
                $update['next_retry_time'] = 0;
                $update['backlog_count'] = max(0, $backlogCount);
            }
            return $update;
        }

        $msg = trim($errorMsg);
        $update['error'] = function_exists('mb_substr') ? mb_substr($msg, 0, 250) : substr($msg, 0, 250);

        $nextFails = max(0, (int)($item['consecutive_fail_count'] ?? 0)) + 1;
        if ($hasHealthCols) {
            $update['last_run_status'] = $partialFail ? CrontabEnum::RUN_STATUS_PARTIAL_FAIL : CrontabEnum::RUN_STATUS_FAILED;
            $update['consecutive_fail_count'] = $nextFails;
            $update['next_retry_time'] = $now + self::computeBackoffSeconds($nextFails);
            $update['backlog_count'] = max(0, $backlogCount);
        }

        return $update;
    }

    protected function execute(Input $input, Output $output)
    {
        $lists = CrontabModel::where('status', CrontabEnum::START)->select()
            ->map(static fn ($task) => $task->getData())->all();
        if (empty($lists)) {
            return 0;
        }
        $time =  time();
        $failed = false;
        foreach ($lists as $item) {
            $decision = self::shouldRunTask($item, $time);
            if ($decision['init_last_time'] !== null) {
                CrontabModel::where('id', $item['id'])->update([
                    'last_time' => $decision['init_last_time'],
                ]);
                continue;
            }
            if (!$decision['run']) {
                if (($decision['reason'] ?? '') === 'invalid_expression') {
                    $update = self::buildRunOutcomeUpdate(
                        $item,
                        false,
                        false,
                        (string)($decision['error'] ?? '定时规则非法'),
                        0,
                        $time,
                        CrontabModel::hasHealthColumns()
                    );
                    if (!empty($update)) {
                        CrontabModel::where('id', $item['id'])->update($update);
                    }
                    $failed = true;
                }
                continue;
            }
            // 开始执行
            $failed = !self::start($item) || $failed;
        }
        return $failed ? 1 : 0;
    }

    public static function start($item)
    {
        // 命名锁由数据库连接持有，进程退出时自动释放，避免长任务重叠执行。
        $lockSuffix = ':crontab:' . (int)$item['id'];
        $lock = Db::query('SELECT GET_LOCK(SHA2(CONCAT(DATABASE(), ?), 256), 0) AS acquired', [$lockSuffix]);
        if ((int)($lock[0]['acquired'] ?? 0) !== 1) {
            return true;
        }
        // 开始执行
        $startTime = microtime(true);
        $executed = false;
        $isOk = false;
        $isPartial = false;
        $latestData = (array)$item;
        $backlog = 0;
        try {
            $latest = CrontabModel::find((int)$item['id']);
            $snapshotTime = $item['last_time'] ?? 0;
            $snapshotTime = is_numeric($snapshotTime) ? (int)$snapshotTime : (int)strtotime((string)$snapshotTime);
            if (
                !$latest
                || (int)$latest->getData('status') !== CrontabEnum::START
                || (int)$latest->getData('last_time') !== $snapshotTime
            ) {
                return true;
            }
            $executed = true;
            $latestData = $latest->getData();
            $params = trim((string)($item['params'] ?? ''));
            $arguments = $params === '' ? [] : str_getcsv($params, ' ');
            $output = new Output('buffer');
            $exitCode = Console::find($item['command'])->run(
                new Input(array_merge([$item['command']], $arguments)), $output
            );
            $outputText = $output->fetch();
            $meta = self::parseCommandMeta($outputText);
            $backlog = $meta['backlog'];

            $isOk = ($exitCode === CrontabEnum::EXIT_OK);
            $isPartial = ($exitCode === CrontabEnum::EXIT_PARTIAL_FAIL);
            if (!$isOk && !$isPartial) {
                $errorMsg = $meta['clean_output'] !== '' ? $meta['clean_output'] : ('任务返回失败状态：' . $exitCode);
            } elseif ($isPartial) {
                $errorMsg = $meta['clean_output'] !== '' ? $meta['clean_output'] : ('任务部分失败：' . $meta['failed'] . ' 项待重试');
            } else {
                $errorMsg = '';
            }

            $update = self::buildRunOutcomeUpdate($latestData, $isOk, $isPartial, $errorMsg, $backlog, time(), CrontabModel::hasHealthColumns());
            if (!empty($update)) {
                CrontabModel::where('id', $item['id'])->update($update);
            }
            return $isOk;
        } catch (\Throwable $e) {
            $isOk = false;
            $isPartial = false;
            $errorMsg = $e->getMessage();
            $update = self::buildRunOutcomeUpdate($latestData, $isOk, $isPartial, $errorMsg, $backlog, time(), CrontabModel::hasHealthColumns());
            if (!empty($update)) {
                CrontabModel::where('id', $item['id'])->update($update);
            }
            return false;
        } finally {
            $endTime = microtime(true);
            // 本次执行时间
            $useTime = round(($endTime - $startTime), 2);
            // 最大执行时间
            $maxTime = max($useTime, $item['max_time']);
            // 更新最后执行时间
            try {
                if ($executed) {
                    CrontabModel::where('id', $item['id'])->update([
                        'last_time' => time(),
                        'time' => $useTime,
                        'max_time' => $maxTime
                    ]);
                }
            } finally {
                Db::query('SELECT RELEASE_LOCK(SHA2(CONCAT(DATABASE(), ?), 256))', [$lockSuffix]);
            }
        }
    }
}
