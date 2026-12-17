<?php
declare(strict_types=1);

namespace app\common\service\interact\ws;

/**
 * 互动 WebSocket 无状态 HMAC-SHA256 短时效票据签发与校验器（0 SQL、0 Redis、防跨房/伪造 openid）。
 */
final class ShakeTicketSigner
{
    private string $secret;

    public function __construct(string $secret)
    {
        if (strlen($secret) < 16) {
            throw new \InvalidArgumentException('WS ticket secret length must be >= 16 bytes');
        }
        $this->secret = $secret;
    }

    public function issue(
        int $configId,
        bool $isRehearsal,
        string $subject,
        string $role = 'guest',
        int $ttlMs = 3600000,
        ?int $nowMs = null
    ): string {
        if ($configId <= 0 || trim($subject) === '' || !in_array($role, ['guest', 'screen'], true)) {
            throw new \InvalidArgumentException('Invalid WS ticket claims');
        }
        $now = $nowMs ?? (int)round(microtime(true) * 1000);
        $payload = [
            'cid' => $configId,
            'reh' => $isRehearsal ? 1 : 0,
            'sub' => trim($subject),
            'role' => $role,
            'exp' => $now + max(5000, $ttlMs),
            'n' => bin2hex(random_bytes(6)),
        ];
        $encoded = self::b64UrlEncode((string)json_encode($payload, JSON_UNESCAPED_UNICODE));
        $sig = self::b64UrlEncode(hash_hmac('sha256', $encoded, $this->secret, true));
        return $encoded . '.' . $sig;
    }

    /**
     * @return array{config_id:int,is_rehearsal:bool,subject:string,role:string,exp_ms:int}|null
     */
    public function verify(string $ticket, ?int $nowMs = null): ?array
    {
        $ticket = trim($ticket);
        if ($ticket === '' || substr_count($ticket, '.') !== 1) {
            return null;
        }
        [$encoded, $sig] = explode('.', $ticket, 2);
        if ($encoded === '' || $sig === '') {
            return null;
        }
        $expectedSig = self::b64UrlEncode(hash_hmac('sha256', $encoded, $this->secret, true));
        if (!hash_equals($expectedSig, $sig)) {
            return null;
        }
        $raw = self::b64UrlDecode($encoded);
        if ($raw === null) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return null;
        }
        $cid = $data['cid'] ?? null;
        $reh = $data['reh'] ?? null;
        $sub = $data['sub'] ?? null;
        $role = $data['role'] ?? null;
        $exp = $data['exp'] ?? null;
        if (!is_int($cid) || $cid <= 0 || !is_int($reh) || !in_array($reh, [0, 1], true)) {
            return null;
        }
        if (!is_string($sub) || trim($sub) === '' || !is_string($role) || !in_array($role, ['guest', 'screen'], true)) {
            return null;
        }
        if (!is_int($exp)) {
            return null;
        }
        $now = $nowMs ?? (int)round(microtime(true) * 1000);
        if ($now > $exp) {
            return null;
        }

        return [
            'config_id' => $cid,
            'is_rehearsal' => $reh === 1,
            'subject' => trim($sub),
            'role' => $role,
            'exp_ms' => $exp,
        ];
    }

    public function publicGuestKey(int $configId, bool $isRehearsal, string $openid): string
    {
        $openid = trim($openid);
        if ($openid === '') {
            return '';
        }
        $msg = 'guest:' . $configId . ':' . ($isRehearsal ? '1' : '0') . ':' . $openid;
        return 'g_' . substr(hash_hmac('sha256', $msg, $this->secret), 0, 16);
    }

    private static function b64UrlEncode(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    private static function b64UrlDecode(string $str): ?string
    {
        $pad = strlen($str) % 4;
        if ($pad > 0) {
            $str .= str_repeat('=', 4 - $pad);
        }
        $decoded = base64_decode(strtr($str, '-_', '+/'), true);
        return is_string($decoded) ? $decoded : null;
    }
}
