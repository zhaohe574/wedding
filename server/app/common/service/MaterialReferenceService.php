<?php
declare(strict_types=1);

namespace app\common\service;

use app\adminapi\logic\MaterialCleanupLogic;

/**
 * 素材统一引用保护服务。
 *
 * 纯逻辑方法（weddingReferenceRules / normalizeUploadUri / extractUploadUrisFromValue /
 * evaluateDeletionSafety）零 DB 依赖，便于纯内存单测；checkUrisProtected 是给
 * FileLogic::delete() 直接调用的便捷入口，内部会执行一次完整的业务引用扫描快照。
 */
class MaterialReferenceService
{
    public const REFERENCE_ACTIVE = 'active';
    public const REFERENCE_ARCHIVE = 'archive';
    public const RECYCLE_RETENTION_DAYS = 30;
    public const UPLOAD_ROOT = 'uploads';

    /**
     * @notes 婚礼执行套件全部 7 组引用规则（全部 critical=true）
     */
    public static function weddingReferenceRules(): array
    {
        return [
            [
                'table' => 'staff_music_track',
                'fields' => ['audio_url', 'mood_image_url'],
                'state' => self::REFERENCE_ACTIVE,
                'label' => '婚礼配乐曲库',
                'critical' => true,
                'where' => [
                    ['delete_time', 'null'],
                ],
            ],
            [
                'table' => 'staff_ceremony_block_tpl',
                'fields' => ['mood_image_url'],
                'state' => self::REFERENCE_ACTIVE,
                'label' => '婚礼仪式积木母版',
                'critical' => true,
                'where' => [
                    ['delete_time', 'null'],
                ],
            ],
            [
                'table' => 'staff_ceremony_flow_tpl',
                'fields' => ['acts_schema_json'],
                'state' => self::REFERENCE_ACTIVE,
                'label' => '婚礼整场流程母版',
                'critical' => true,
                'where' => [
                    ['delete_time', 'null'],
                ],
            ],
            [
                'table' => 'order_ceremony_program',
                'fields' => ['acts_json'],
                'state' => self::REFERENCE_ACTIVE,
                'label' => '仪式流程方案',
                'critical' => true,
                'where' => [
                    ['delete_time', 'null'],
                ],
            ],
            [
                'table' => 'order_wedding_workspace',
                'fields' => ['rehearsal_cover_url', 'extra_collaborators_json'],
                'state' => self::REFERENCE_ACTIVE,
                'label' => '婚礼协同主舱封面与协作者',
                'critical' => true,
                'where' => [
                    ['delete_time', 'null'],
                ],
            ],
            [
                'table' => 'order_wedding_workspace',
                'fields' => ['memorial_photos_json'],
                'state' => self::REFERENCE_ARCHIVE,
                'label' => '婚礼声音纪念卡照片凭证',
                'critical' => true,
                'where' => [
                    ['delete_time', 'null'],
                ],
            ],
            [
                'table' => 'order_speech_submission',
                'fields' => ['image_urls_json'],
                'state' => self::REFERENCE_ARCHIVE,
                'label' => '婚礼致辞手写附图凭证',
                'critical' => true,
                'where' => [
                    ['delete_time', 'null'],
                ],
            ],
        ];
    }

    /**
     * @notes 清洗上传 URI：空白 / 反斜杠 / \/ / query-hash，提取从 uploads/ 开始的相对路径（无 .. 穿越），不命中返回 ''
     */
    public static function normalizeUploadUri(string $raw, string $uploadRoot = self::UPLOAD_ROOT): string
    {
        $value = html_entity_decode(trim($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = str_replace('\\', '/', $value);
        $value = str_replace('\/', '/', $value);
        $value = preg_replace('/[\x00-\x1F\x7F]/', '', $value) ?? '';
        $value = trim($value, " \t\n\r\0\x0B\"'`<>),;");
        $value = preg_split('/[?#]/', $value)[0] ?? '';

        $pos = stripos($value, $uploadRoot . '/');
        if ($pos === false) {
            return '';
        }

        $value = substr($value, $pos);
        $value = rawurldecode($value);
        $value = preg_replace('#/+#', '/', $value) ?? '';
        $value = trim($value, '/');

        if ($value === '' || !str_starts_with($value, $uploadRoot . '/')) {
            return '';
        }
        if (str_contains($value, '..') || str_contains($value, "\0")) {
            return '';
        }

        return $value;
    }

    /**
     * @notes 递归提取上传 URI：数组 / JSON 字符串 / 带完整域名或转义斜杠的文本，去重归一化返回 string[]
     */
    public static function extractUploadUrisFromValue($value, string $uploadRoot = self::UPLOAD_ROOT): array
    {
        $uris = [];
        self::collectUploadUris($value, $uploadRoot, $uris);
        return array_values(array_unique($uris));
    }

    private static function collectUploadUris($value, string $uploadRoot, array &$uris): void
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                self::collectUploadUris($item, $uploadRoot, $uris);
            }
            return;
        }

        if (!is_scalar($value)) {
            return;
        }

        $text = str_replace('\/', '/', trim((string)$value));
        if ($text === '') {
            return;
        }

        $decoded = json_decode($text, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            self::collectUploadUris($decoded, $uploadRoot, $uris);
        }

        if (stripos($text, $uploadRoot . '/') === false) {
            return;
        }

        $pattern = '/(?:https?:\/\/[^\s"\'<>]+)?\/?' . preg_quote($uploadRoot, '/') . '\/[^\s"\'<>\)\]\}\\\\]+/i';
        preg_match_all($pattern, $text, $matches);
        foreach ($matches[0] ?? [] as $match) {
            $uri = self::normalizeUploadUri($match, $uploadRoot);
            if ($uri !== '') {
                $uris[] = $uri;
            }
        }
    }

    /**
     * @notes 删除安全评估（纯逻辑）：Fail-Closed 熔断 + 引用拦截 + 回收站保护
     * @return array{allowed: bool, abort_reason: string, blocked: array<string, string[]>}
     */
    public static function evaluateDeletionSafety(array $scanSnapshot, array $targetUris, array $recycleProtectedUris = []): array
    {
        $references = (array)($scanSnapshot['references'] ?? []);
        $failedRules = array_values(array_unique(array_map('strval', (array)($scanSnapshot['failed_rules'] ?? []))));
        $scanIncomplete = !empty($scanSnapshot['scan_incomplete']);

        // 1. Fail-Closed 熔断
        if ($scanIncomplete || !empty($failedRules)) {
            return [
                'allowed' => false,
                'abort_reason' => '素材业务引用扫描不完整（' . implode('、', $failedRules) . '），已熔断禁止删除',
                'blocked' => [],
            ];
        }

        $active = (array)($references[self::REFERENCE_ACTIVE] ?? []);
        $archive = (array)($references[self::REFERENCE_ARCHIVE] ?? []);

        // 回收站保护 map（list / map 均兼容，并统一归一化 URI）
        $protectedMap = [];
        foreach ($recycleProtectedUris as $key => $value) {
            $rawProtected = (is_int($key) && is_string($value)) ? $value : (string)$key;
            $normalizedProtected = self::normalizeUploadUri($rawProtected);
            if ($normalizedProtected !== '') {
                $protectedMap[$normalizedProtected] = true;
            }
        }

        // 2. 逐个 URI 归一化并汇总拦截来源
        $blocked = [];
        foreach ($targetUris as $target) {
            $uri = self::normalizeUploadUri((string)$target);
            if ($uri === '') {
                continue;
            }

            $sources = [];
            if (isset($active[$uri]) && is_array($active[$uri])) {
                $sources = array_merge($sources, $active[$uri]);
            }
            if (isset($archive[$uri]) && is_array($archive[$uri])) {
                $sources = array_merge($sources, $archive[$uri]);
            }
            $sources = array_values(array_unique(array_map('strval', $sources)));

            if (isset($protectedMap[$uri])) {
                $sources[] = '回收站30天保护期内';
            }

            if (!empty($sources)) {
                $blocked[$uri] = $sources;
            }
        }

        // 3. 有拦截则禁止删除
        if (!empty($blocked)) {
            return [
                'allowed' => false,
                'abort_reason' => '',
                'blocked' => $blocked,
            ];
        }

        return [
            'allowed' => true,
            'abort_reason' => '',
            'blocked' => [],
        ];
    }

    /**
     * @notes 供 FileLogic::delete() 直接使用的保护校验入口（执行一次完整引用扫描快照）
     */
    public static function checkUrisProtected(array $uris): array
    {
        $snapshot = MaterialCleanupLogic::scanReferenceSnapshot();
        return self::evaluateDeletionSafety($snapshot, $uris, []);
    }
}
