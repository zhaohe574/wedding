<?php
declare(strict_types=1);

/**
 * 素材统一引用保护服务纯内存单测（严禁连接或写入任何数据库）。
 *
 * 仅通过 vendor/autoload.php 加载 MaterialReferenceService 的纯逻辑方法，
 * 验证婚礼引用规则覆盖、URI 提取与删除安全评估（Fail-Closed 熔断）。
 *
 * 直接执行：
 *   php server/tests/unit/MaterialReferenceProtectionTest.php
 */

$serverRoot = dirname(__DIR__, 2);
require $serverRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

use app\common\service\MaterialReferenceService;

$assertions = 0;

$assertTrue = static function (bool $condition, string $label) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('[FAIL] ' . $label);
    }
};

$assertSame = static function ($actual, $expected, string $label) use (&$assertions): void {
    $assertions++;
    if ($actual !== $expected) {
        throw new RuntimeException(sprintf(
            "[FAIL] %s\n  expected: %s\n  actual:   %s",
            $label,
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
};

// ---------------------------------------------------------------------------
// 1. weddingReferenceRules()：7 组规则、6 张关键表、6 处曾遗漏字段 + 原有 2 处，archive/critical 语义
// ---------------------------------------------------------------------------
$rules = MaterialReferenceService::weddingReferenceRules();
$assertSame(7, count($rules), '婚礼引用规则共 7 组');

foreach ($rules as $rule) {
    $assertTrue(($rule['critical'] ?? false) === true, '规则 critical=true：' . ($rule['label'] ?? ''));
}

$tables = array_values(array_unique(array_column($rules, 'table')));
sort($tables);
$assertSame(
    [
        'order_ceremony_program',
        'order_speech_submission',
        'order_wedding_workspace',
        'staff_ceremony_block_tpl',
        'staff_ceremony_flow_tpl',
        'staff_music_track',
    ],
    $tables,
    '完整覆盖 6 张关键婚礼表'
);

$fieldMap = [];
foreach ($rules as $rule) {
    $fieldMap[$rule['table']] = array_merge($fieldMap[$rule['table']] ?? [], $rule['fields']);
}

$assertTrue(in_array('rehearsal_cover_url', $fieldMap['order_wedding_workspace'], true), '遗漏字段 rehearsal_cover_url 已覆盖');
$assertTrue(in_array('memorial_photos_json', $fieldMap['order_wedding_workspace'], true), '遗漏字段 memorial_photos_json 已覆盖');
$assertTrue(in_array('extra_collaborators_json', $fieldMap['order_wedding_workspace'], true), '遗漏字段 extra_collaborators_json 已覆盖');
$assertTrue(in_array('image_urls_json', $fieldMap['order_speech_submission'], true), '遗漏字段 image_urls_json 已覆盖');
$assertTrue(in_array('mood_image_url', $fieldMap['staff_ceremony_block_tpl'], true), '遗漏字段 staff_ceremony_block_tpl.mood_image_url 已覆盖');
$assertTrue(in_array('acts_schema_json', $fieldMap['staff_ceremony_flow_tpl'], true), '遗漏字段 staff_ceremony_flow_tpl.acts_schema_json 已覆盖');
$assertTrue(in_array('audio_url', $fieldMap['staff_music_track'], true), '原有字段 staff_music_track.audio_url 保留');
$assertTrue(in_array('mood_image_url', $fieldMap['staff_music_track'], true), '原有字段 staff_music_track.mood_image_url 保留');
$assertTrue(in_array('acts_json', $fieldMap['order_ceremony_program'], true), '原有字段 order_ceremony_program.acts_json 保留');

$ruleByLabel = array_column($rules, null, 'label');
$assertSame('archive', $ruleByLabel['婚礼声音纪念卡照片凭证']['state'], '纪念卡照片为 archive 长期保护');
$assertSame('archive', $ruleByLabel['婚礼致辞手写附图凭证']['state'], '致辞附图为 archive 长期保护');
$assertSame('active', $ruleByLabel['婚礼协同主舱封面与协作者']['state'], '协同主舱封面为 active 引用');

// ---------------------------------------------------------------------------
// 2. extractUploadUrisFromValue()：相对路径 / 完整 URL / JSON 数组 / 嵌套 / 拒绝 .. 穿越
// ---------------------------------------------------------------------------
$assertSame(
    ['uploads/a/b.jpg'],
    MaterialReferenceService::extractUploadUrisFromValue('uploads/a/b.jpg'),
    '普通相对路径提取'
);
$assertSame(
    ['uploads/a/b.jpg'],
    MaterialReferenceService::extractUploadUrisFromValue('https://cdn.example.com/uploads/a/b.jpg?x=1#frag'),
    '完整域名 URL 提取并剥离 query/hash'
);
$assertSame(
    ['uploads/p1.jpg', 'uploads/p2.jpg'],
    MaterialReferenceService::extractUploadUrisFromValue('["uploads\/p1.jpg","uploads\/p2.jpg"]'),
    'JSON 字符串数组提取（含 \/ 转义）'
);

$nested = [
    'acts' => [
        ['bgm' => 'uploads/bgm.mp3', 'props' => ['image' => 'https://x.com/uploads/prop.png']],
        ['cover' => '/uploads/cover.jpg'],
    ],
];
$assertSame(
    ['uploads/bgm.mp3', 'uploads/prop.png', 'uploads/cover.jpg'],
    MaterialReferenceService::extractUploadUrisFromValue($nested),
    '嵌套结构 acts_schema_json 递归提取'
);

$assertSame(
    [],
    MaterialReferenceService::extractUploadUrisFromValue('uploads/../etc/passwd'),
    '拒绝 .. 路径穿越'
);
$assertSame(
    '',
    MaterialReferenceService::normalizeUploadUri('uploads/../etc/passwd'),
    'normalizeUploadUri 拒绝 .. 路径穿越'
);
$assertSame(
    'uploads/a/b.jpg',
    MaterialReferenceService::normalizeUploadUri('https://x.com/uploads/a/b.jpg?v=1'),
    'normalizeUploadUri 提取相对路径'
);

// ---------------------------------------------------------------------------
// 3. evaluateDeletionSafety()：active/archive 拦截、回收站保护、Fail-Closed 熔断、放行
// ---------------------------------------------------------------------------
$references = [
    'active' => [
        'uploads/rehearsal/cover.jpg' => ['婚礼协同主舱封面与协作者.order_wedding_workspace.rehearsal_cover_url'],
    ],
    'archive' => [
        'uploads/memorial/p1.jpg' => ['婚礼声音纪念卡照片凭证.order_wedding_workspace.memorial_photos_json'],
        'uploads/speech/img.jpg' => ['婚礼致辞手写附图凭证.order_speech_submission.image_urls_json'],
    ],
];
$cleanSnapshot = [
    'references' => $references,
    'failed_rules' => [],
    'scan_incomplete' => false,
];

$safety = MaterialReferenceService::evaluateDeletionSafety($cleanSnapshot, ['uploads/rehearsal/cover.jpg']);
$assertSame(false, $safety['allowed'], '彩排封面 active 引用被拦截');
$assertSame('', $safety['abort_reason'], '非熔断时不返回 abort_reason');
$assertSame(
    ['婚礼协同主舱封面与协作者.order_wedding_workspace.rehearsal_cover_url'],
    $safety['blocked']['uploads/rehearsal/cover.jpg'],
    '彩排封面给出引用来源'
);

$safety = MaterialReferenceService::evaluateDeletionSafety($cleanSnapshot, ['uploads/memorial/p1.jpg']);
$assertSame(false, $safety['allowed'], '纪念卡照片 archive 引用被拦截');
$assertTrue(isset($safety['blocked']['uploads/memorial/p1.jpg']), '纪念卡照片给出引用来源');

$safety = MaterialReferenceService::evaluateDeletionSafety($cleanSnapshot, ['uploads/speech/img.jpg']);
$assertSame(false, $safety['allowed'], '致辞手写附图 archive 引用被拦截');
$assertTrue(isset($safety['blocked']['uploads/speech/img.jpg']), '致辞附图给出引用来源');

// 回收站保护（map 形式）
$safety = MaterialReferenceService::evaluateDeletionSafety(
    ['references' => ['active' => [], 'archive' => []], 'failed_rules' => [], 'scan_incomplete' => false],
    ['uploads/recycle/old.jpg'],
    ['uploads/recycle/old.jpg' => true]
);
$assertSame(false, $safety['allowed'], '回收站 30 天保护期内 URI 被拦截（防孤儿误删）');
$assertTrue(
    in_array('回收站30天保护期内', $safety['blocked']['uploads/recycle/old.jpg'], true),
    '回收站保护来源已标注'
);

// 回收站保护（list 形式兼容）
$safety = MaterialReferenceService::evaluateDeletionSafety(
    ['references' => ['active' => [], 'archive' => []], 'failed_rules' => [], 'scan_incomplete' => false],
    ['uploads/recycle/old2.jpg'],
    ['uploads/recycle/old2.jpg']
);
$assertSame(false, $safety['allowed'], '回收站保护（list 形式）同样拦截');

// Fail-Closed 熔断
$safety = MaterialReferenceService::evaluateDeletionSafety(
    ['references' => ['active' => [], 'archive' => []], 'failed_rules' => ['婚礼声音纪念卡照片凭证'], 'scan_incomplete' => true],
    ['uploads/any.jpg']
);
$assertSame(false, $safety['allowed'], 'Fail-Closed：扫描不完整即使无引用也禁止删除');
$assertTrue(str_contains($safety['abort_reason'], '熔断'), 'abort_reason 明确报熔断');
$assertTrue(str_contains($safety['abort_reason'], '婚礼声音纪念卡照片凭证'), 'abort_reason 含失败规则');

// 扫描完整且无引用/无保护时放行
$safety = MaterialReferenceService::evaluateDeletionSafety(
    ['references' => ['active' => [], 'archive' => []], 'failed_rules' => [], 'scan_incomplete' => false],
    ['uploads/free.jpg']
);
$assertSame(true, $safety['allowed'], '扫描完整且无引用无保护时允许删除');

echo "OK: {$assertions} assertions passed\n";
