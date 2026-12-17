<?php
declare(strict_types=1);

namespace app\common\service\interact\ws;

/**
 * Redis Pub/Sub 事件发布 + 纯 PHP 增量 RESP2 流解析器（供 Workerman AsyncTcpConnection 非阻塞订阅）。
 */
final class ShakeRoomPubSub
{
    public const CHANNEL = 'wedding:shake:events';

    private string $buffer = '';

    /**
     * 编码单条 Redis RESP2 命令帧。
     *
     * @param string[] $args
     */
    public static function encodeCommand(array $args): string
    {
        $out = '*' . count($args) . "\r\n";
        foreach ($args as $arg) {
            $out .= '$' . strlen($arg) . "\r\n" . $arg . "\r\n";
        }
        return $out;
    }

    /**
     * 非致命发布房间状态事件（PHP-FPM 写完 DB + Redis 后调用，广播至所有 Workerman Worker）。
     *
     * @param array<string,mixed> $event
     */
    public static function publish(\Redis $redis, array $event, string $channel = self::CHANNEL): bool
    {
        try {
            $json = json_encode($event, JSON_UNESCAPED_UNICODE);
            if (!is_string($json)) {
                return false;
            }
            $redis->publish($channel, $json);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function reset(): void
    {
        $this->buffer = '';
    }

    /**
     * 喂入任意分片或粘包的 TCP 字节流，返回已解析出的全部 Pub/Sub 消息列表。
     *
     * @return array<int,array{channel:string,payload:string}>
     */
    public function feed(string $chunk): array
    {
        $this->buffer .= $chunk;
        $messages = [];

        while ($this->buffer !== '') {
            $offset = 0;
            $parsed = $this->parseValue($this->buffer, $offset);
            if ($parsed === null) {
                break;
            }
            $this->buffer = substr($this->buffer, $offset);
            if (is_array($parsed) && count($parsed) === 3 && ($parsed[0] ?? null) === 'message') {
                $messages[] = [
                    'channel' => (string)$parsed[1],
                    'payload' => (string)$parsed[2],
                ];
            }
        }

        return $messages;
    }

    /**
     * @return mixed|null 返回 null 表示当前缓冲区字节不完整，需等待后续分片
     */
    private function parseValue(string $buf, int &$offset)
    {
        $len = strlen($buf);
        if ($offset >= $len) {
            return null;
        }
        $type = $buf[$offset];
        $crlf = strpos($buf, "\r\n", $offset);
        if ($crlf === false) {
            return null;
        }

        if ($type === '+' || $type === '-' || $type === ':') {
            $val = substr($buf, $offset + 1, $crlf - $offset - 1);
            $offset = $crlf + 2;
            return $type === ':' ? (int)$val : $val;
        }

        if ($type === '$') {
            $bulkLen = (int)substr($buf, $offset + 1, $crlf - $offset - 1);
            if ($bulkLen < 0) {
                $offset = $crlf + 2;
                return '';
            }
            $dataStart = $crlf + 2;
            if ($len < $dataStart + $bulkLen + 2) {
                return null;
            }
            $val = substr($buf, $dataStart, $bulkLen);
            $offset = $dataStart + $bulkLen + 2;
            return $val;
        }

        if ($type === '*') {
            $count = (int)substr($buf, $offset + 1, $crlf - $offset - 1);
            if ($count < 0) {
                $offset = $crlf + 2;
                return [];
            }
            $pos = $crlf + 2;
            $items = [];
            for ($i = 0; $i < $count; $i++) {
                $item = $this->parseValue($buf, $pos);
                if ($item === null) {
                    return null;
                }
                $items[] = $item;
            }
            $offset = $pos;
            return $items;
        }

        // 非预期前缀，丢弃至行尾防止死循环
        $offset = $crlf + 2;
        return '';
    }
}
