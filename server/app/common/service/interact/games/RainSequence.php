<?php
declare(strict_types=1);

namespace app\common\service\interact\games;

/** 按本局编号生成公共时间轴，每个字符对应唯一一枚掉落物。 */
final class RainSequence
{
    public static function schedule(string $run, int $duration, bool $bomb): array
    {
        $out = [];
        for ($ms = 0, $id = 0; $ms < $duration - 500; $id++) {
            $rush = $ms >= $duration - 8000;
            $r = crc32($run . ':' . $id) % 100;
            $kind = $bomb && $r < 10 ? 'b' : ($r >= 94 ? 's' : ($r >= ($rush ? 50 : 76) ? 'g' : 'n'));
            $out[] = [$ms, $kind];
            $ms += $rush ? 220 : ($ms < 4000 ? 440 : 320);
        }
        return $out;
    }

    public static function config(array $cfg, string $run, int $duration): array
    {
        if (($cfg['rules_version'] ?? 0) === 12) {
            $cfg['drops'] = implode('', array_column(self::schedule($run, $duration, !empty($cfg['enable_bomb'])), 1));
            $cfg['duration_ms'] = $duration;
        }
        return $cfg;
    }

    /** 客户端按点击顺序重复提交已命中的编号，已确认的前缀不可更改。 */
    public static function apply(array $meta, array $detail, array $hits, int $now): array
    {
        $cfg = $meta['game_config'];
        $start = (int)$meta['round_start_ms'];
        $duration = (int)$meta['duration_sec'] * 1000;
        $drops = self::schedule($meta['active_run_instance_id'], $duration, !empty($cfg['enable_bomb']));
        $detail += ['hits' => [], 'score' => 0, 'combo' => 0, 'hit_count' => 0, 'jackpot_count' => 0,
            'bomb_count' => 0, 'max_combo' => 0, 'last_ms' => -1];
        $seen = array_fill_keys(array_column($detail['hits'], 'id'), true);
        foreach (array_slice($hits, 0, count($drops)) as $hit) {
            $id = (int)($hit['id'] ?? -1);
            $t = (int)($hit['elapsed_ms'] ?? -1);
            if (isset($seen[$id]) || !isset($drops[$id]) || $t < $detail['last_ms']
                || $t > $now - $start + 250 || $t >= $duration
                || $t < $drops[$id][0] || $t > $drops[$id][0] + 2600) continue;
            $kind = $drops[$id][1];
            $seen[$id] = true;
            $detail['hits'][] = ['id' => $id, 'elapsed_ms' => $t];
            if ($t - $detail['last_ms'] > 2400) $detail['combo'] = 0;
            $detail['last_ms'] = $t;
            if ($kind === 'b') {
                $detail['combo'] = 0;
                $detail['bomb_count']++;
                continue;
            }
            $detail['hit_count']++;
            $detail['combo']++;
            $detail['max_combo'] = max($detail['max_combo'], $detail['combo']);
            $points = ['n' => 1, 'g' => 5, 's' => 10][$kind] * ($detail['combo'] >= $cfg['combo_threshold'] ? 2 : 1);
            $detail['score'] += $points;
            if ($kind === 's') {
                $detail['jackpot_count']++;
                $detail['bonus'] = $points;
            }
        }
        return $detail;
    }
}
