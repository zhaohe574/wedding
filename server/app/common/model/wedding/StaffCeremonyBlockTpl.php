<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 仪式环节积木母版模型
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\model\wedding;

use app\common\model\BaseModel;
use app\common\service\FileService;
use think\model\concern\SoftDelete;

/**
 * 仪式环节积木母版模型
 * Class StaffCeremonyBlockTpl
 * @package app\common\model\wedding
 */
class StaffCeremonyBlockTpl extends BaseModel
{
    use SoftDelete;

    protected $name = 'staff_ceremony_block_tpl';
    protected $deleteTime = 'delete_time';

    public const OWNER_PLATFORM = 'platform';
    public const OWNER_STAFF = 'staff';

    public const ACT_CODES = [
        'act1' => '第一幕',
        'act2' => '第二幕',
        'act3' => '第三幕',
        'act4' => '第四幕',
    ];

    /**
     * @notes 输出对齐 WeddingCeremonyBlockTplDto
     * @param array $row
     * @return array
     */
    public static function formatRow(array $row): array
    {
        $candidateIds = [];
        foreach (StaffMusicTrack::decodeArray($row['candidate_track_ids_json'] ?? ($row['candidate_track_ids'] ?? [])) as $trackId) {
            $trackId = (int)$trackId;
            if ($trackId > 0 && !in_array($trackId, $candidateIds, true)) {
                $candidateIds[] = $trackId;
            }
        }

        $directorCue = [];
        $rawCue = $row['director_cue_json'] ?? ($row['director_cue'] ?? []);
        if (is_string($rawCue) && trim($rawCue) !== '') {
            $decoded = json_decode($rawCue, true);
            $directorCue = is_array($decoded) ? $decoded : [];
        } elseif (is_array($rawCue)) {
            $directorCue = $rawCue;
        }
        $propTags = [];
        foreach ((array)($directorCue['prop_tags'] ?? []) as $propTag) {
            $value = trim((string)$propTag);
            if ($value !== '' && !in_array($value, $propTags, true)) {
                $propTags[] = $value;
            }
        }

        $linkedKeys = [];
        foreach (StaffMusicTrack::decodeArray($row['linked_material_keys_json'] ?? ($row['linked_material_keys'] ?? [])) as $key) {
            $value = trim((string)$key);
            if ($value !== '' && !in_array($value, $linkedKeys, true)) {
                $linkedKeys[] = $value;
            }
        }

        $moodImageUrl = trim((string)($row['mood_image_url'] ?? ''));

        return [
            'id' => (int)($row['id'] ?? 0),
            'owner_type' => (string)($row['owner_type'] ?? self::OWNER_STAFF),
            'staff_id' => (int)($row['staff_id'] ?? 0),
            'act_code' => (string)($row['act_code'] ?? 'act1'),
            'block_title' => (string)($row['block_title'] ?? ''),
            'action_prompt' => (string)($row['action_prompt'] ?? ''),
            'mc_design_tpl' => (string)($row['mc_design_tpl'] ?? ''),
            'mood_image_url' => $moodImageUrl !== '' ? FileService::getFileUrl($moodImageUrl) : '',
            'default_track_id' => (int)($row['default_track_id'] ?? 0),
            'candidate_track_ids' => $candidateIds,
            'director_cue' => [
                'standby_tip' => trim((string)($directorCue['standby_tip'] ?? '')),
                'light_tip' => trim((string)($directorCue['light_tip'] ?? '')),
                'mic_tip' => trim((string)($directorCue['mic_tip'] ?? '')),
                'prop_tags' => $propTags,
            ],
            'linked_material_keys' => $linkedKeys,
            'sort' => (int)($row['sort'] ?? 0),
            'status' => (int)($row['status'] ?? 1),
        ];
    }

    /**
     * @notes 获取幕次下拉选项
     */
    public static function getActOptions(): array
    {
        $options = [];
        foreach (self::ACT_CODES as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }
        return $options;
    }
}
