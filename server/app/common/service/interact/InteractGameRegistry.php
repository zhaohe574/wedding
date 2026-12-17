<?php
declare(strict_types=1);

namespace app\common\service\interact;

use app\common\service\interact\games\InteractGameHandlerInterface;

/**
 * 婚礼现场互动多游戏注册表与配置规范化中心（PHP 侧唯一事实源，与 shared/contracts/wedding-interact.ts 严格对齐）。
 */
final class InteractGameRegistry
{
    public const GAME_LIGHT = 'light_together';
    public const GAME_SHAKE = 'shake';
    public const GAME_RED_PACKET_RAIN = 'red_packet_rain';
    public const GAME_HEARTBEAT_STOP = 'heartbeat_stop';
    public const GAME_LUCKY_DRAW = 'lucky_draw';
    public const GAME_BLESSING_WALL = 'blessing_wall';
    public const GAME_RPS_KNOCKOUT = 'rps_knockout';

    public const ALL_TYPES = [
        self::GAME_SHAKE,
        self::GAME_RED_PACKET_RAIN,
        self::GAME_HEARTBEAT_STOP,
        self::GAME_LUCKY_DRAW,
        self::GAME_BLESSING_WALL,
        self::GAME_RPS_KNOCKOUT,
        self::GAME_LIGHT,
    ];

    public const DEFAULT_BLESSING_PRESETS = [
        '新婚快乐，百年好合！',
        '永结同心，白头偕老！',
        '执子之手，与子偕老！',
        '郎才女貌，天作之合！',
        '甜甜蜜蜜，早生贵子！',
        '今生今世，幸福美满！',
    ];

    /** @var array<string,InteractGameHandlerInterface> */
    private static array $handlers = [];

    public static function registerHandler(InteractGameHandlerInterface $handler): void
    {
        self::$handlers[$handler->getGameType()] = $handler;
    }

    public static function getHandler(string $gameType): ?InteractGameHandlerInterface
    {
        $type = self::normalizeGameType($gameType);
        return self::$handlers[$type] ?? null;
    }

    public static function isValidGameType(string $raw): bool
    {
        return in_array(strtolower(trim($raw)), self::ALL_TYPES, true);
    }

    public static function normalizeGameType($raw): string
    {
        $val = strtolower(trim((string)($raw ?? '')));
        return in_array($val, self::ALL_TYPES, true) ? $val : self::GAME_SHAKE;
    }

    /**
     * @return array<string,array<string,mixed>>
     */
    public static function allMeta(): array
    {
        return [
            self::GAME_SHAKE => [
                'type' => self::GAME_SHAKE,
                'label' => '摇一摇竞速',
                'short_label' => '摇一摇',
                'engine_kind' => 'score',
                'default_duration_sec' => 30,
                'min_duration_sec' => 5,
                'max_duration_sec' => 180,
                'is_untimed' => false,
                'default_winner_limit' => 6,
            ],
            self::GAME_LUCKY_DRAW => [
                'type' => self::GAME_LUCKY_DRAW,
                'label' => '大屏星河抽奖',
                'short_label' => '星河抽奖',
                'engine_kind' => 'host_driven',
                'default_duration_sec' => 0,
                'min_duration_sec' => 0,
                'max_duration_sec' => 0,
                'is_untimed' => true,
                'default_winner_limit' => 3,
            ],
            self::GAME_RED_PACKET_RAIN => [
                'type' => self::GAME_RED_PACKET_RAIN,
                'label' => '红包雨 / 喜糖雨',
                'short_label' => '红包雨',
                'engine_kind' => 'score',
                'default_duration_sec' => 30,
                'min_duration_sec' => 10,
                'max_duration_sec' => 120,
                'is_untimed' => false,
                'default_winner_limit' => 6,
            ],
            self::GAME_HEARTBEAT_STOP => [
                'type' => self::GAME_HEARTBEAT_STOP,
                'label' => '13.14秒心动卡点',
                'short_label' => '心动卡点',
                'engine_kind' => 'score',
                'default_duration_sec' => 22,
                'min_duration_sec' => 8,
                'max_duration_sec' => 70,
                'is_untimed' => false,
                'default_winner_limit' => 5,
            ],
            self::GAME_RPS_KNOCKOUT => [
                'type' => self::GAME_RPS_KNOCKOUT,
                'label' => '全场猜拳大逃杀',
                'short_label' => '猜拳大逃杀',
                'engine_kind' => 'host_driven',
                'default_duration_sec' => 0,
                'min_duration_sec' => 0,
                'max_duration_sec' => 0,
                'is_untimed' => true,
                'default_winner_limit' => 3,
            ],
            self::GAME_LIGHT => [
                'type' => self::GAME_LIGHT, 'label' => '点亮此刻', 'short_label' => '点亮此刻',
                'engine_kind' => 'host_driven', 'is_untimed' => true,
                'default_duration_sec' => 0, 'min_duration_sec' => 0,
                'max_duration_sec' => 0, 'default_winner_limit' => 0,
            ],
            self::GAME_BLESSING_WALL => [
                'type' => self::GAME_BLESSING_WALL,
                'label' => '浪漫祝福弹幕墙',
                'short_label' => '祝福弹幕墙',
                'engine_kind' => 'stream_wall',
                'default_duration_sec' => 0,
                'min_duration_sec' => 0,
                'max_duration_sec' => 3600,
                'is_untimed' => true,
                'default_winner_limit' => 3,
            ],
        ];
    }

    /** @return array<string,mixed> */
    public static function getMeta(string $gameType): array
    {
        $type = self::normalizeGameType($gameType);
        return self::allMeta()[$type];
    }

    public static function defaultTitle(string $gameType, int $roundNo): string
    {
        $meta = self::getMeta($gameType);
        $short = (string)($meta['short_label'] ?? '摇一摇');
        return '第' . max(1, $roundNo) . '轮' . $short;
    }

    public static function isUntimed(string $gameType): bool
    {
        return !empty(self::getMeta($gameType)['is_untimed']);
    }

    public static function isScoreEngine(string $gameType): bool
    {
        return (string)(self::getMeta($gameType)['engine_kind'] ?? '') === 'score';
    }

    public static function sanitizeDurationSec(string $gameType, int $rawDurationSec, array $normalizedConfig = []): int
    {
        $type = self::normalizeGameType($gameType);
        if ($type === self::GAME_HEARTBEAT_STOP) {
            $maxWindowMs = (int)($normalizedConfig['max_window_ms'] ?? 21140);
            $autoSec = (int)ceil($maxWindowMs / 1000);
            return max(8, min(70, $autoSec));
        }
        $meta = self::getMeta($type);
        if (!empty($meta['is_untimed'])) {
            $max = (int)$meta['max_duration_sec'];
            if ($max <= 0) {
                return 0;
            }
            return max(0, min($max, $rawDurationSec));
        }
        $min = (int)$meta['min_duration_sec'];
        $max = (int)$meta['max_duration_sec'];
        if ($rawDurationSec <= 0) {
            return (int)$meta['default_duration_sec'];
        }
        return max($min, min($max, $rawDurationSec));
    }

    /**
     * @param mixed $rawConfig
     * @return array<string,mixed>
     */
    public static function normalizeGameConfig(string $gameType, $rawConfig): array
    {
        $type = self::normalizeGameType($gameType);
        $cfg = [];
        if (is_string($rawConfig) && trim($rawConfig) !== '') {
            $decoded = json_decode($rawConfig, true);
            if (is_array($decoded)) {
                $cfg = $decoded;
            }
        } elseif (is_array($rawConfig)) {
            $cfg = $rawConfig;
        }

        $base = (int)($cfg['rules_version'] ?? 0) === 12 ? ['rules_version' => 12] : [];
        switch ($type) {
            case self::GAME_LIGHT:
                return ['rules_version' => 12, 'target_percent' => 80];
            case self::GAME_RED_PACKET_RAIN:
                $theme = strtolower(trim((string)($cfg['rain_theme'] ?? 'red_packet')));
                if (!in_array($theme, ['red_packet', 'wedding_candy'], true)) {
                    $theme = 'red_packet';
                }
                return $base + [
                    'rain_theme' => $theme,
                    'enable_bomb' => array_key_exists('enable_bomb', $cfg) ? (bool)$cfg['enable_bomb'] : true,
                    'combo_threshold' => max(3, min(20, (int)($cfg['combo_threshold'] ?? 8))),
                ];

            case self::GAME_HEARTBEAT_STOP:
                $targetMs = max(3000, min(60000, (int)($cfg['target_ms'] ?? 13140)));
                $blindAfterMs = max(1000, min($targetMs - 1000, (int)($cfg['blind_after_ms'] ?? 3000)));
                $maxWindowMs = max($targetMs + 3000, min(70000, (int)($cfg['max_window_ms'] ?? ($targetMs + 8000))));
                return $base + [
                    'target_ms' => $targetMs,
                    'blind_after_ms' => $blindAfterMs,
                    'max_window_ms' => $maxWindowMs,
                ];

            case self::GAME_LUCKY_DRAW:
                $drawMode = strtolower(trim((string)($cfg['draw_mode'] ?? 'avatar_galaxy')));
                if (!in_array($drawMode, ['avatar_galaxy', 'table_no', 'blind_box'], true)) {
                    $drawMode = 'avatar_galaxy';
                }
                $tableCount = max(2, min(200, (int)($cfg['table_count'] ?? 30)));
                $rawExclude = is_array($cfg['exclude_table_nos'] ?? null) ? $cfg['exclude_table_nos'] : [];
                $excludeTables = [];
                foreach ($rawExclude as $t) {
                    $n = (int)$t;
                    if ($n >= 1 && $n <= $tableCount) {
                        $excludeTables[$n] = $n;
                    }
                }
                ksort($excludeTables);
                return $base + [
                    'draw_mode' => $drawMode,
                    'table_count' => $tableCount,
                    'exclude_table_nos' => array_values($excludeTables),
                    'box_count' => max(3, min(16, (int)($cfg['box_count'] ?? 9))),
                ];

            case self::GAME_RPS_KNOCKOUT:
                $advanceRule = strtolower(trim((string)($cfg['advance_rule'] ?? 'win_or_draw')));
                if (!in_array($advanceRule, ['win_only', 'win_or_draw'], true)) {
                    $advanceRule = 'win_or_draw';
                }
                $hostMode = strtolower(trim((string)($cfg['host_mode'] ?? 'manual')));
                if (!in_array($hostMode, ['manual', 'auto_random'], true)) {
                    $hostMode = 'manual';
                }
                return $base + [
                    'choice_sec' => max(5, min(15, (int)($cfg['choice_sec'] ?? 8))),
                    'advance_rule' => $advanceRule,
                    'max_sub_rounds' => max(2, min(15, (int)($cfg['max_sub_rounds'] ?? 8))),
                    'host_mode' => $hostMode,
                ];

            case self::GAME_BLESSING_WALL:
                $displayMode = strtolower(trim((string)($cfg['display_mode'] ?? 'mixed')));
                if (!in_array($displayMode, ['danmaku', 'card_wall', 'mixed'], true)) {
                    $displayMode = 'mixed';
                }
                $rawPresets = is_array($cfg['preset_blessings'] ?? null) ? $cfg['preset_blessings'] : self::DEFAULT_BLESSING_PRESETS;
                $presets = [];
                foreach ($rawPresets as $line) {
                    $clean = mb_substr(trim((string)$line), 0, 40);
                    if ($clean !== '') {
                        $presets[] = $clean;
                    }
                    if (count($presets) >= 12) {
                        break;
                    }
                }
                if (empty($presets)) {
                    $presets = self::DEFAULT_BLESSING_PRESETS;
                }
                return $base + [
                    'allow_photo' => array_key_exists('allow_photo', $cfg) ? (bool)$cfg['allow_photo'] : false,
                    'display_mode' => $displayMode,
                    'cooldown_sec' => max(2, min(30, (int)($cfg['cooldown_sec'] ?? 5))),
                    'preset_blessings' => $presets,
                ];

            case self::GAME_SHAKE:
            default:
                return $base;
        }
    }

    /**
     * @param mixed $rawJson
     * @return array<string,mixed>
     */
    public static function decodeRoundConfig(string $gameType, $rawJson): array
    {
        return self::normalizeGameConfig($gameType, $rawJson);
    }
}
