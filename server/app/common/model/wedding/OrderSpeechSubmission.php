<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 父母致辞与新人誓言提报模型
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\model\wedding;

use app\common\model\BaseModel;
use app\common\service\FileService;
use think\model\concern\SoftDelete;

/**
 * 父母致辞与新人誓言提报箱模型
 * Class OrderSpeechSubmission
 * @package app\common\model\wedding
 */
class OrderSpeechSubmission extends BaseModel
{
    use SoftDelete;

    protected $name = 'order_speech_submission';
    protected $deleteTime = 'delete_time';

    /** 5 个固定致辞角色槽位 */
    public const ROLES = [
        'groom_vow' => '新郎誓言',
        'bride_vow' => '新娘誓言',
        'groom_parent' => '新郎父母致辞',
        'bride_parent' => '新娘父母致辞',
        'witness' => '证婚人致辞',
    ];

    /**
     * @notes 输出对齐 WeddingSpeechSubmissionDto
     * @param array $row
     * @return array
     */
    public static function formatRow(array $row): array
    {
        return [
            'id' => (int)($row['id'] ?? 0),
            'workspace_id' => (int)($row['workspace_id'] ?? 0),
            'speech_role' => (string)($row['speech_role'] ?? 'groom_vow'),
            'speaker_name' => (string)($row['speaker_name'] ?? ''),
            'content_text' => (string)($row['content_text'] ?? ''),
            'image_urls' => self::formatImageUrls($row['image_urls_json'] ?? ($row['image_urls'] ?? [])),
            'updated_by_role' => (string)($row['updated_by_role'] ?? 'couple'),
            'create_time' => (int)($row['create_time'] ?? 0),
            'update_time' => (int)($row['update_time'] ?? 0),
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
     * @notes 附图地址补全
     */
    private static function formatImageUrls($raw): array
    {
        $urls = [];
        foreach (self::decodeArray($raw) as $url) {
            $value = trim((string)$url);
            if ($value !== '') {
                $urls[] = FileService::getFileUrl($value);
            }
        }
        return $urls;
    }
}
