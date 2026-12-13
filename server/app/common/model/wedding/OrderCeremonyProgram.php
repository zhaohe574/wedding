<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 仪式流程与听觉彩排版本模型
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\model\wedding;

use app\common\model\BaseModel;
use app\common\service\FileService;
use think\model\concern\SoftDelete;

/**
 * 仪式流程与听觉彩排版本模型
 * Class OrderCeremonyProgram
 * @package app\common\model\wedding
 */
class OrderCeremonyProgram extends BaseModel
{
    use SoftDelete;

    protected $name = 'order_ceremony_program';
    protected $deleteTime = 'delete_time';

    public const SCENE_CONFIRM_PENDING = 'pending';
    public const SCENE_CONFIRM_LOCKED = 'locked';
    public const SCENE_CONFIRM_SWAPPED = 'swapped';
    public const SCENE_CONFIRM_COMMENT = 'comment';

    /**
     * @notes 输出对齐 WeddingCeremonyProgramDto
     * @param array $row
     * @return array
     */
    public static function formatRow(array $row): array
    {
        $acts = self::normalizeActs(self::decodeArray($row['acts_json'] ?? ($row['acts'] ?? [])));
        $summary = self::normalizeSummary(
            self::decodeArray($row['summary_json'] ?? ($row['summary'] ?? [])),
            $acts
        );

        return [
            'id' => (int)($row['id'] ?? 0),
            'workspace_id' => (int)($row['workspace_id'] ?? 0),
            'version_no' => (int)($row['version_no'] ?? 1),
            'title' => (string)($row['title'] ?? ''),
            'summary' => $summary,
            'acts' => $acts,
            'current_live_scene_no' => (int)($row['current_live_scene_no'] ?? 0),
            'is_locked_snapshot' => (int)($row['is_locked_snapshot'] ?? 0),
            'content_hash' => self::computeContentHash($acts),
            'create_time' => (int)($row['create_time'] ?? 0),
            'update_time' => (int)($row['update_time'] ?? 0),
        ];
    }

    /**
     * @notes 纯静态指纹计算：对 normalizeActs 结果做确定性 JSON 编码后取 sha256
     * @param array $acts
     * @return string
     */
    public static function computeContentHash(array $acts): string
    {
        $normalized = self::normalizeActs($acts);
        $json = json_encode($normalized, JSON_UNESCAPED_UNICODE);
        return hash('sha256', $json === false ? '' : $json);
    }

    /**
     * @notes 解码 JSON 数组字段
     * @param mixed $raw
     * @return array
     */
    public static function decodeArray($raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }

    /**
     * @notes 标准化幕次结构：重排连续 scene_no，补全 DTO 字段与音频 / 情绪图地址
     * @param array $acts
     * @return array
     */
    public static function normalizeActs(array $acts): array
    {
        $result = [];
        $sceneNo = 1;

        foreach ($acts as $act) {
            if (!is_array($act)) {
                continue;
            }
            $actCode = (string)($act['act_code'] ?? 'act1');
            if (!isset(StaffCeremonyBlockTpl::ACT_CODES[$actCode])) {
                $actCode = 'act1';
            }

            $audioBlocks = [];
            foreach ((array)($act['audio_blocks'] ?? []) as $block) {
                if (!is_array($block)) {
                    continue;
                }

                $scenes = [];
                foreach ((array)($block['scenes'] ?? []) as $scene) {
                    if (!is_array($scene)) {
                        continue;
                    }
                    $scenes[] = self::normalizeScene($scene, $sceneNo);
                    $sceneNo++;
                }

                $candidates = [];
                foreach ((array)($block['candidate_tracks'] ?? []) as $candidate) {
                    if (!is_array($candidate)) {
                        continue;
                    }
                    $candidates[] = StaffMusicTrack::formatRow($candidate);
                }

                $audioBlocks[] = [
                    'block_title' => trim((string)($block['block_title'] ?? '')),
                    'track_id' => (int)($block['track_id'] ?? 0),
                    'track_title' => (string)($block['track_title'] ?? ''),
                    'audio_url' => self::fileUrl($block['audio_url'] ?? ''),
                    'start_sec' => max(0, (int)($block['start_sec'] ?? 0)),
                    'scenes' => $scenes,
                    'candidate_tracks' => $candidates,
                ];
            }

            $result[] = [
                'act_code' => $actCode,
                'act_title' => (string)($act['act_title'] ?? ''),
                'audio_blocks' => $audioBlocks,
            ];
        }

        return $result;
    }

    /**
     * @notes 计算流程摘要
     * @param array $acts
     * @return array{act_count:int,scene_count:int,track_count:int,est_minutes:int}
     */
    public static function buildSummary(array $acts): array
    {
        $actCount = 0;
        $sceneCount = 0;
        $trackIds = [];

        foreach ($acts as $act) {
            if (!is_array($act)) {
                continue;
            }
            $actCount++;
            foreach ((array)($act['audio_blocks'] ?? []) as $block) {
                if (!is_array($block)) {
                    continue;
                }
                $trackId = (int)($block['track_id'] ?? 0);
                if ($trackId > 0) {
                    $trackIds[$trackId] = $trackId;
                }
                $sceneCount += count((array)($block['scenes'] ?? []));
            }
        }

        return [
            'act_count' => $actCount,
            'scene_count' => $sceneCount,
            'track_count' => count($trackIds),
            'est_minutes' => $sceneCount > 0 ? $sceneCount * 5 : 0,
        ];
    }

    /**
     * @notes 标准化摘要字段
     */
    private static function normalizeSummary(array $summary, array $acts): array
    {
        if (empty($summary)) {
            return self::buildSummary($acts);
        }
        return [
            'act_count' => (int)($summary['act_count'] ?? 0),
            'scene_count' => (int)($summary['scene_count'] ?? 0),
            'track_count' => (int)($summary['track_count'] ?? 0),
            'est_minutes' => (int)($summary['est_minutes'] ?? 0),
        ];
    }

    /**
     * @notes 标准化单个仪式场景
     */
    private static function normalizeScene(array $scene, int $sceneNo): array
    {
        $directorCue = $scene['director_cue'] ?? [];
        if (is_string($directorCue)) {
            $decoded = json_decode($directorCue, true);
            $directorCue = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($directorCue)) {
            $directorCue = [];
        }

        $confirmStatus = (string)($scene['confirm_status'] ?? self::SCENE_CONFIRM_PENDING);
        if (!in_array($confirmStatus, [
            self::SCENE_CONFIRM_PENDING,
            self::SCENE_CONFIRM_LOCKED,
            self::SCENE_CONFIRM_SWAPPED,
            self::SCENE_CONFIRM_COMMENT,
        ], true)) {
            $confirmStatus = self::SCENE_CONFIRM_PENDING;
        }

        $propTags = [];
        foreach ((array)($directorCue['prop_tags'] ?? []) as $propTag) {
            $value = trim((string)$propTag);
            if ($value !== '' && !in_array($value, $propTags, true)) {
                $propTags[] = $value;
            }
        }

        return [
            'scene_no' => $sceneNo,
            'title' => trim((string)($scene['title'] ?? '')),
            'action_prompt' => (string)($scene['action_prompt'] ?? ''),
            'cue_sec' => max(0, (int)($scene['cue_sec'] ?? 0)),
            'cue_button_label' => trim((string)($scene['cue_button_label'] ?? '')),
            'mood_image_url' => self::fileUrl($scene['mood_image_url'] ?? ''),
            'mc_design' => (string)($scene['mc_design'] ?? ''),
            'director_cue' => [
                'standby_tip' => trim((string)($directorCue['standby_tip'] ?? '')),
                'light_tip' => trim((string)($directorCue['light_tip'] ?? '')),
                'mic_tip' => trim((string)($directorCue['mic_tip'] ?? '')),
                'prop_tags' => $propTags,
            ],
            'confirm_status' => $confirmStatus,
            'couple_comment' => (string)($scene['couple_comment'] ?? ''),
        ];
    }

    private static function fileUrl($raw): string
    {
        $value = trim((string)$raw);
        return $value === '' ? '' : FileService::getFileUrl($value);
    }
}
