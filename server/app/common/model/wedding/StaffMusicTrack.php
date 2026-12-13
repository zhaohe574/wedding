<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 婚礼配乐曲库模型
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\model\wedding;

use app\common\model\BaseModel;
use app\common\service\FileService;
use app\common\service\UploadService;
use think\model\concern\SoftDelete;

/**
 * 婚礼配乐曲库模型（平台公共 / 服务人员私有）
 * Class StaffMusicTrack
 * @package app\common\model\wedding
 */
class StaffMusicTrack extends BaseModel
{
    use SoftDelete;

    protected $name = 'staff_music_track';
    protected $deleteTime = 'delete_time';

    public const OWNER_PLATFORM = 'platform';
    public const OWNER_STAFF = 'staff';

    public const STATUS_DISABLED = 0;
    public const STATUS_ENABLED = 1;

    /**
     * @notes 输出对齐 WeddingMusicTrackDto
     * @param array $row
     * @return array
     */
    public static function formatRow(array $row): array
    {
        $cues = self::decodeArray($row['default_cues_json'] ?? ($row['default_cues'] ?? []));
        $normalizedCues = [];
        foreach ($cues as $cue) {
            if (!is_array($cue)) {
                continue;
            }
            $normalizedCues[] = [
                'sec' => max(0, (int)($cue['sec'] ?? 0)),
                'label' => trim((string)($cue['label'] ?? '')),
                'action_tip' => trim((string)($cue['action_tip'] ?? '')),
            ];
        }
        usort($normalizedCues, static function (array $a, array $b): int {
            if ($a['sec'] === $b['sec']) {
                return 0;
            }
            return $a['sec'] <=> $b['sec'];
        });

        $audioUrl = trim((string)($row['audio_url'] ?? ''));
        $moodImageUrl = trim((string)($row['mood_image_url'] ?? ''));
        $peaks = UploadService::normalizeWaveformPeaks($row['waveform_peaks_json'] ?? ($row['waveform_peaks'] ?? []));

        return [
            'id' => (int)($row['id'] ?? 0),
            'owner_type' => (string)($row['owner_type'] ?? self::OWNER_STAFF),
            'staff_id' => (int)($row['staff_id'] ?? 0),
            'title' => (string)($row['title'] ?? ''),
            'subtitle' => (string)($row['subtitle'] ?? ''),
            'audio_url' => $audioUrl !== '' ? FileService::getFileUrl($audioUrl) : '',
            'audio_file_id' => (int)($row['audio_file_id'] ?? 0),
            'duration_sec' => (int)($row['duration_sec'] ?? 0),
            'waveform_peaks' => $peaks,
            'waveform_status' => UploadService::normalizeWaveformStatus($row['waveform_status'] ?? '', $peaks),
            'mood_image_url' => $moodImageUrl !== '' ? FileService::getFileUrl($moodImageUrl) : '',
            'default_cues' => $normalizedCues,
            'scene_tags' => self::decodeTags($row['scene_tags'] ?? ($row['scene_tags_json'] ?? '')),
            'sort' => (int)($row['sort'] ?? 0),
            'status' => (int)($row['status'] ?? self::STATUS_ENABLED),
        ];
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
     * @notes 场景标签拆分为字符串数组（支持中英文逗号、顿号与竖线）
     * @param mixed $raw
     * @return string[]
     */
    public static function decodeTags($raw): array
    {
        if (is_array($raw)) {
            $list = $raw;
        } else {
            $list = preg_split('/[,，、|]/u', (string)$raw) ?: [];
        }

        $tags = [];
        foreach ($list as $tag) {
            $value = trim((string)$tag);
            if ($value !== '' && !in_array($value, $tags, true)) {
                $tags[] = $value;
            }
        }
        return $tags;
    }
}
