<?php
declare(strict_types=1);

namespace app\common\command;

use app\common\enum\CrontabEnum;
use app\common\model\wedding\OrderWeddingInteractGuest;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/**
 * 婚礼互动宾客原始头像 30 天自动清理任务（每日凌晨执行）。
 */
class CleanupWeddingInteractAvatars extends Command
{
    protected function configure()
    {
        $this->setName('cleanup_wedding_interact_avatars')
            ->setDescription('清理已过30天保留期的婚礼互动宾客原始头像文件');
    }

    protected function execute(Input $input, Output $output)
    {
        $now = time();
        $rows = OrderWeddingInteractGuest::where('avatar_expire_at', '>', 0)
            ->where('avatar_expire_at', '<=', $now)
            ->where('avatar', '<>', '')
            ->limit(200)
            ->select();

        $cleaned = 0;
        $errors = 0;
        $publicRoot = realpath(public_path()) ?: public_path();
        $uploadsReal = realpath($publicRoot . DIRECTORY_SEPARATOR . 'uploads');
        $uploadsPrefix = $uploadsReal !== false ? rtrim($uploadsReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR : null;

        foreach ($rows as $guest) {
            try {
                $rel = ltrim(str_replace('\\', '/', (string)$guest->avatar), '/');
                if ($rel !== '' && str_starts_with($rel, 'uploads/') && $uploadsPrefix !== null) {
                    $abs = $publicRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                    $absReal = realpath($abs);
                    if ($absReal !== false && str_starts_with($absReal, $uploadsPrefix) && is_file($absReal)) {
                        @unlink($absReal);
                    }
                }
                $guest->avatar = '';
                $guest->display_avatar = '';
                $guest->avatar_expire_at = 0;
                $guest->update_time = $now;
                $guest->save();
                $cleaned++;
            } catch (\Throwable $e) {
                $errors++;
                $output->writeln(sprintf('宾客 #%d 头像清理异常：%s', (int)$guest->id, $e->getMessage()));
            }
        }

        $backlog = (int)OrderWeddingInteractGuest::where('avatar_expire_at', '>', 0)
            ->where('avatar_expire_at', '<=', $now)
            ->where('avatar', '<>', '')
            ->count();

        $output->writeln('CRONTAB_META:' . json_encode([
            'backlog' => $backlog,
            'failed' => $errors,
        ], JSON_UNESCAPED_UNICODE));

        $output->writeln(sprintf('已清理过期互动宾客头像：%d 条，报错=%d，剩余积压=%d', $cleaned, $errors, $backlog));

        return $errors > 0 ? CrontabEnum::EXIT_PARTIAL_FAIL : CrontabEnum::EXIT_OK;
    }
}
