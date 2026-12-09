<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 8 位场控口令防暴力破解缓存守卫
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\cache;

/**
 * 场控口令安全机制：同一客户端 IP 连续输错后锁定，防止 8 位口令被暴力枚举
 *
 * Class WeddingPadCodeSafeCache
 * @package app\common\cache
 */
class WeddingPadCodeSafeCache extends BaseCache
{
    public const DEFAULT_MAX_ATTEMPTS = 5;
    public const DEFAULT_LOCK_MINUTES = 15;

    private string $key;
    private int $maxAttempts;
    private int $lockMinutes;

    public function __construct(
        ?string $clientIp = null,
        int $maxAttempts = self::DEFAULT_MAX_ATTEMPTS,
        int $lockMinutes = self::DEFAULT_LOCK_MINUTES
    ) {
        parent::__construct();
        $ip = trim((string)$clientIp);
        if ($ip === '') {
            $ip = trim((string)\request()->ip());
        }
        if ($ip === '') {
            $ip = 'cli-unknown';
        }
        $this->maxAttempts = max(1, $maxAttempts);
        $this->lockMinutes = max(1, $lockMinutes);
        $this->key = $this->tagName . 'pad_code:' . md5($ip);
    }

    /**
     * @notes 读取当前错误计数与锁定截止时间
     * @return array{count:int,locked_until:int}
     */
    public function getState(): array
    {
        $state = $this->get($this->key);
        if (!is_array($state)) {
            return ['count' => 0, 'locked_until' => 0];
        }
        $count = max(0, (int)($state['count'] ?? 0));
        $lockedUntil = max(0, (int)($state['locked_until'] ?? 0));
        if ($lockedUntil > 0 && $lockedUntil <= time()) {
            return ['count' => 0, 'locked_until' => 0];
        }
        return ['count' => $count, 'locked_until' => $lockedUntil];
    }

    /**
     * @notes 是否仍可继续校验口令
     */
    public function isSafe(): bool
    {
        $state = $this->getState();
        if ($state['locked_until'] > time()) {
            return false;
        }
        return $state['count'] < $this->maxAttempts;
    }

    /**
     * @notes 锁定剩余秒数
     */
    public function getRemainingLockSeconds(): int
    {
        $state = $this->getState();
        return max(0, $state['locked_until'] - time());
    }

    /**
     * @notes 锁定剩余分钟数（向上取整，最小 1 分钟）
     */
    public function getRemainingLockMinutes(): int
    {
        return max(1, (int)ceil($this->getRemainingLockSeconds() / 60));
    }

    /**
     * @notes 剩余可尝试次数
     */
    public function getRemainingAttempts(): int
    {
        $state = $this->getState();
        return max(0, $this->maxAttempts - $state['count']);
    }

    /**
     * @notes 已锁定直接拦截（调用方应在查库前执行）
     */
    public function assertSafe(): void
    {
        if (!$this->isSafe()) {
            throw new \RuntimeException(
                "场控口令连续输错 {$this->maxAttempts} 次，已临时锁定，请 {$this->getRemainingLockMinutes()} 分钟后再试"
            );
        }
    }

    /**
     * @notes 记录一次失败尝试，达到阈值写入锁定
     * @return array{locked:bool,count:int,remaining_attempts:int,lock_minutes:int}
     */
    public function recordFailure(): array
    {
        $state = $this->getState();
        $count = $state['count'] + 1;
        $lockedUntil = $state['locked_until'];
        $locked = $count >= $this->maxAttempts;
        if ($locked) {
            $lockedUntil = time() + $this->lockMinutes * 60;
        }

        $this->set($this->key, [
            'count' => $count,
            'locked_until' => $lockedUntil,
        ], $this->lockMinutes * 60);

        return [
            'locked' => $locked,
            'count' => $count,
            'remaining_attempts' => max(0, $this->maxAttempts - $count),
            'lock_minutes' => $this->lockMinutes,
        ];
    }

    /**
     * @notes 校验通过后清零错误计数
     */
    public function relieve(): void
    {
        $this->delete($this->key);
    }
}
