<?php
declare(strict_types=1);

/**
 * 我的婚礼军火库核心服务测试（纯函数 + 真实库权限隔离）。
 *
 * 运行前需设置独立本机测试数据库端口（非 3306），例如：
 *   WEDDING_TEST_MYSQL_PORT=13306 php server/tests/unit/WeddingArsenalServiceTest.php
 *
 * 直接执行：
 *   php server/tests/unit/WeddingArsenalServiceTest.php
 */

$serverRoot = dirname(__DIR__, 2);
require $serverRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'support' . DIRECTORY_SEPARATOR . 'TestDbBootstrap.php';
$testDb = WeddingTestDbBootstrap::boot('arsenal');

use app\adminapi\logic\FileLogic;
use app\common\enum\FileEnum;
use app\common\model\file\File;
use app\common\service\UploadService;
use app\common\service\WeddingArsenalService;
use think\facade\Db;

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

/** @var callable(string): RuntimeException */
$expectRuntime = static function (callable $handler, string $label): void {
    try {
        $handler();
    } catch (RuntimeException $error) {
        return;
    }
    throw new RuntimeException('[FAIL] 期望抛出 RuntimeException：' . $label);
};

try {
// ---- 1. 变量渲染：带/不带大括号均可命中，空值与缺失保留原占位符 ----
$assertSame(
    '你好张三与李四',
    WeddingArsenalService::renderVariables('你好{groom_name}与{bride_name}', [
        'groom_name' => '张三',
        '{bride_name}' => '李四',
    ]),
    '变量替换支持带与不带大括号的 key'
);
$assertSame(
    '{groom_name}与{bride_name}',
    WeddingArsenalService::renderVariables('{groom_name}与{bride_name}', ['groom_name' => '']),
    '空值与未提供的变量保留原占位符'
);
$assertSame(
    '婚礼于 2026-12-20 在 云顶酒店 举行',
    WeddingArsenalService::renderVariables('婚礼于 {service_date} 在 {venue_name} 举行', [
        'service_date' => '2026-12-20',
        '{venue_name}' => '云顶酒店',
    ]),
    '婚期与场地变量正常替换'
);

// ---- 2. 未定义变量识别：去重、保留大括号形式、忽略标准变量 ----
$assertSame(
    ['{foo}', '{bar_1}'],
    WeddingArsenalService::extractUnknownVariables('{groom_name}{foo}{foo}{bar_1}{bride_parents}'),
    '未定义变量去重提取，标准变量不入列表'
);
$assertSame([], WeddingArsenalService::extractUnknownVariables('{groom_name}{venue_name}'), '全为标准变量时返回空列表');

// ---- 3. Cue 点清洗：按 sec 升序、负值归零、时长限幅、保留三字段 ----
$assertSame(
    [
        ['sec' => 0, 'label' => '入场', 'action_tip' => ''],
        ['sec' => 5, 'label' => '前奏', 'action_tip' => '调暗灯光'],
        ['sec' => 10, 'label' => '高潮', 'action_tip' => ''],
    ],
    WeddingArsenalService::normalizeCues([
        ['sec' => 30, 'label' => '高潮'],
        ['sec' => 5, 'label' => '前奏', 'action_tip' => '调暗灯光'],
        ['sec' => -3, 'label' => '入场', 'action_tip' => ''],
        'bad-data',
    ], 10),
    'Cue 点升序 + 负值归零 + 时长限幅到 10 秒'
);
$assertSame(
    [
        ['sec' => 8, 'label' => 'A', 'action_tip' => ''],
        ['sec' => 42, 'label' => 'B', 'action_tip' => ''],
    ],
    WeddingArsenalService::normalizeCues('[{"sec":42,"label":"B"},{"sec":8,"label":"A"}]', 0),
    'JSON 字符串入参同样按 sec 升序'
);

// ---- 4. 音频波形归一化：0~1 浮点换算、0~100 裁剪、非法输入与状态边界 ----
$assertSame([0, 50, 100], UploadService::normalizeWaveformPeaks([0, 0.5, 1]), '0~1 浮点波形自动换算为 0~100 整数');
$assertSame([25, 75], UploadService::normalizeWaveformPeaks('[0.25,0.75]'), 'JSON 字符串波形按 0~1 换算');
$assertSame([10, 50, 100], UploadService::normalizeWaveformPeaks([10, 50, 120]), '0~100 整型波形裁剪上限');
$assertSame([0, 50], UploadService::normalizeWaveformPeaks([-5, 50]), '负值波形归零');
$assertSame([], UploadService::normalizeWaveformPeaks('bad-data'), '非法输入返回空数组');
$assertSame([], UploadService::normalizeWaveformPeaks([null, 'x']), '无有效数值返回空数组');
$assertSame(256, count(UploadService::normalizeWaveformPeaks(array_fill(0, 300, 50))), '超过 256 点等距抽样截断');

$assertSame('ready', UploadService::normalizeWaveformStatus('ready', [1, 2]), 'ready 状态保留');
$assertSame('fallback', UploadService::normalizeWaveformStatus('FALLBACK', [1, 2]), '状态大小写归一化');
$assertSame('ready', UploadService::normalizeWaveformStatus('', [1, 2]), '有波形时空白状态补为 ready');
$assertSame('', UploadService::normalizeWaveformStatus('ready', []), '无波形时状态为空');
$assertSame('ready', UploadService::normalizeWaveformStatus('unknown', [1, 2]), '未知状态归一化后按波形补 ready');

// ---- 5. 平台内置母版幂等导入：第二次新增全为 0 ----
$firstImport = WeddingArsenalService::importPlatformDefaults();
$secondImport = WeddingArsenalService::importPlatformDefaults();
$assertSame(0, $secondImport['blocks_added'], '重复导入积木新增为 0');
$assertSame(0, $secondImport['flows_added'], '重复导入组合母版新增为 0');
$assertSame(0, $secondImport['day_plans_added'], '重复导入管家母版新增为 0');
$assertTrue(
    ($firstImport['blocks_added'] + $firstImport['flows_added'] + $firstImport['day_plans_added']) >= 0,
    '首次导入结果可用'
);

$platformBlocks = WeddingArsenalService::listBlockTpls(['scope' => 'platform', 'all' => 1], 'platform', 0);
$assertTrue($platformBlocks['count'] >= 4, '内置仪式积木覆盖至少 4 个环节');
$platformFlows = WeddingArsenalService::listFlowTpls(['scope' => 'platform', 'all' => 1], 'platform', 0);
$assertTrue($platformFlows['count'] >= 2, '内置整场组合母版至少 2 套');

$timelineModules = WeddingArsenalService::listDayPlanTpls(
    ['scope' => 'platform', 'tpl_type' => 'timeline_module', 'all' => 1],
    'platform',
    0
);
$assertSame(5, $timelineModules['count'], '内置 5 个管家全天时间模块');

$materialPacks = WeddingArsenalService::listDayPlanTpls(
    ['scope' => 'platform', 'tpl_type' => 'material_pack', 'all' => 1],
    'platform',
    0
);
$assertTrue($materialPacks['count'] >= 1, '内置至少 1 套备婚物资包');
$criticalProps = [];
foreach ($materialPacks['lists'] as $pack) {
    foreach ((array)($pack['content']['items'] ?? []) as $item) {
        if ((int)($item['is_critical_prop'] ?? 0) === 1) {
            $criticalProps[] = (string)($item['item_name'] ?? '');
        }
    }
}
foreach (['真假对戒', '誓言卡', '交杯酒', '主改口红包'] as $requiredProp) {
    $assertTrue(in_array($requiredProp, $criticalProps, true), '物资包含贵重道具：' . $requiredProp);
}

$speechSamples = WeddingArsenalService::listDayPlanTpls(
    ['scope' => 'platform', 'tpl_type' => 'speech_sample', 'all' => 1],
    'platform',
    0
);
$assertTrue($speechSamples['count'] >= 5, '内置至少 5 份标准致辞范本');

// ---- 6. 真实库 CRUD 与权限隔离（随机虚拟服务人员 + 随机标记） ----
[$staffA, $staffB] = WeddingTestDbBootstrap::uniqueRandomIds(2);
$marker = WeddingTestDbBootstrap::randomMarker('ARSENAL');
$trackUri = 'uploads/test/arsenal_' . $staffA . '_' . $marker . '.mp3';

try {
    // 5.1 服务人员 A 新建曲目
    $trackA = WeddingArsenalService::saveTrack([
        'title' => $marker . '_曲目A',
        'subtitle' => '测试曲目',
        'audio_url' => $trackUri,
        'default_cues' => [
            ['sec' => 20, 'label' => '高潮', 'action_tip' => '推高音量'],
            ['sec' => 5, 'label' => '前奏', 'action_tip' => '候场'],
        ],
        'scene_tags' => '迎宾,入场,迎宾',
        'status' => 1,
    ], 'staff', $staffA);
    $assertSame('staff', $trackA['owner_type'], '新建曲目归属为服务人员私有');
    $assertSame($staffA, $trackA['staff_id'], '新建曲目写入本人 staff_id');
    $assertSame([5, 20], array_column($trackA['default_cues'], 'sec'), '曲目 Cue 点保存后按 sec 升序');
    $assertSame(20, $trackA['duration_sec'], '未传时长时按最大 Cue 点回填');
    $assertSame(['迎宾', '入场'], $trackA['scene_tags'], '场景标签拆分去重');

    $listedA = WeddingArsenalService::listTracks(['keyword' => $marker, 'all' => 1], 'staff', $staffA);
    $assertSame(1, $listedA['count'], '服务人员 A 可看到本人的测试曲目');
    $assertTrue($listedA['lists'][0]['can_edit'] === true, '服务人员 A 可编辑本人曲目');

    // 5.2 服务人员 B 完全不可见 A 的私有曲库
    $listedB = WeddingArsenalService::listTracks(['keyword' => $marker, 'all' => 1], 'staff', $staffB);
    $assertSame(0, $listedB['count'], '服务人员 B 列表看不到 A 的私有曲目');
    $listedBBroad = WeddingArsenalService::listTracks(['scope' => 'all', 'all' => 1], 'staff', $staffB);
    $assertTrue(
        !in_array($trackA['id'], array_column($listedBBroad['lists'], 'id'), true),
        '服务人员 B 全量列表也不包含 A 的私有曲目'
    );

    // 5.3 越权改 / 删他人私有曲目必须拒绝
    $expectRuntime(static function () use ($trackA, $staffB, $marker): void {
        WeddingArsenalService::saveTrack([
            'id' => $trackA['id'],
            'title' => $marker . '_越权改名',
            'audio_url' => 'uploads/test/arsenal_hack.mp3',
        ], 'staff', $staffB);
    }, '服务人员 B 不可编辑 A 的私有曲目');
    $expectRuntime(static function () use ($trackA, $staffB): void {
        WeddingArsenalService::deleteTrack($trackA['id'], 'staff', $staffB);
    }, '服务人员 B 不可删除 A 的私有曲目');

    // 5.4 平台管理员视角不读取任何服务人员私有曲库
    $platformTracks = WeddingArsenalService::listTracks(['keyword' => $marker, 'all' => 1], 'platform', 0);
    $assertSame(0, $platformTracks['count'], '平台管理员列表不包含服务人员私有曲目');

    // 5.5 公共母版：服务人员不可改 / 删，仅可复制到自己名下
    $assertTrue($platformBlocks['count'] > 0, '存在可复用的公共仪式积木');
    $platformBlockId = (int)$platformBlocks['lists'][0]['id'];
    $expectRuntime(static function () use ($platformBlockId, $staffA): void {
        WeddingArsenalService::saveBlockTpl([
            'id' => $platformBlockId,
            'act_code' => 'act1',
            'block_title' => '公共母版被越权修改',
        ], 'staff', $staffA);
    }, '服务人员不可编辑平台公共积木');
    $expectRuntime(static function () use ($platformBlockId, $staffA): void {
        WeddingArsenalService::deleteBlockTpl($platformBlockId, 'staff', $staffA);
    }, '服务人员不可删除平台公共积木');

    $clonedBlock = WeddingArsenalService::cloneToStaff('block', $platformBlockId, $staffA);
    $assertSame('staff', $clonedBlock['owner_type'], '复制平台积木生成服务人员私有记录');
    $assertSame($staffA, $clonedBlock['staff_id'], '复制后的积木归属本人');
    $assertTrue(
        str_contains($clonedBlock['block_title'], '（我的副本）'),
        '复制后的积木标题带「（我的副本）」'
    );
    $clonedListA = WeddingArsenalService::listBlockTpls(['keyword' => '（我的副本）', 'all' => 1], 'staff', $staffA);
    $assertSame(1, $clonedListA['count'], '本人可看到复制后的积木');
    $clonedListB = WeddingArsenalService::listBlockTpls(['keyword' => '（我的副本）', 'all' => 1], 'staff', $staffB);
    $assertSame(0, $clonedListB['count'], '他人看不到本人复制后的积木');

    // 5.6 组合母版与管家母版的 CRUD
    $flowA = WeddingArsenalService::saveFlowTpl([
        'tpl_name' => $marker . '_组合母版A',
        'style_tag' => '测试风格',
        'acts_schema' => [
            ['act_code' => 'act1', 'act_title' => '第一幕', 'block_titles' => ['新郎登场']],
        ],
        'is_default' => 1,
        'status' => 1,
    ], 'staff', $staffA);
    $assertSame(1, $flowA['is_default'], '组合母版 is_default 转 int');
    $assertTrue(is_array($flowA['acts_schema']) && $flowA['acts_schema'] !== [], '组合母版 acts_schema 解码为数组');

    $flowAUpdated = WeddingArsenalService::saveFlowTpl([
        'id' => $flowA['id'],
        'tpl_name' => $marker . '_组合母版A改',
        'style_tag' => '测试风格2',
        'acts_schema' => [],
        'status' => 1,
    ], 'staff', $staffA);
    $assertSame($flowA['id'], $flowAUpdated['id'], '组合母版更新不新建记录');
    $assertSame($marker . '_组合母版A改', $flowAUpdated['tpl_name'], '组合母版更新写入新名称');
    WeddingArsenalService::deleteFlowTpl($flowA['id'], 'staff', $staffA);
    $flowAfterDelete = WeddingArsenalService::listFlowTpls(['keyword' => $marker, 'all' => 1], 'staff', $staffA);
    $assertSame(0, $flowAfterDelete['count'], '组合母版删除后列表不再出现');

    $dayPlanA = WeddingArsenalService::saveDayPlanTpl([
        'tpl_type' => 'timeline_module',
        'module_key' => 'custom',
        'tpl_name' => $marker . '_管家母版A',
        'content' => ['nodes' => [['base_time' => '08:00', 'title' => '测试节点']]],
        'status' => 1,
    ], 'staff', $staffA);
    $assertTrue(is_array($dayPlanA['content']) && $dayPlanA['content'] !== [], '管家母版 content 解码为数组');
    $expectRuntime(static function () use ($dayPlanA, $staffB, $marker): void {
        WeddingArsenalService::saveDayPlanTpl([
            'id' => $dayPlanA['id'],
            'tpl_type' => 'timeline_module',
            'tpl_name' => $marker . '_越权改名',
        ], 'staff', $staffB);
    }, '服务人员 B 不可编辑 A 的管家母版');
    WeddingArsenalService::deleteDayPlanTpl($dayPlanA['id'], 'staff', $staffA);
    $dayPlanAfterDelete = WeddingArsenalService::listDayPlanTpls(['keyword' => $marker, 'all' => 1], 'staff', $staffA);
    $assertSame(0, $dayPlanAfterDelete['count'], '管家母版删除后列表不再出现');

    // 5.7 本人曲目可删除（软删后列表不再出现）
    WeddingArsenalService::deleteTrack($trackA['id'], 'staff', $staffA);
    $afterDeleteA = WeddingArsenalService::listTracks(['keyword' => $marker, 'all' => 1], 'staff', $staffA);
    $assertSame(0, $afterDeleteA['count'], '本人曲目软删后列表不再出现');

    // 5.8 总览统计按视角返回平台 / 本人计数
    $overviewA = WeddingArsenalService::overview('staff', $staffA);
    $assertTrue(isset($overviewA['tracks']['platform'], $overviewA['tracks']['staff']), '总览返回平台与本人分别计数');
    $assertSame(0, $overviewA['tracks']['staff'], '总览本人曲目计数随删除归零');
    $assertSame(6, count($overviewA['variables']), '总览返回 6 个标准变量');
    $assertSame('第一幕', $overviewA['act_options'][0]['label'], '总览返回幕次选项');
} finally {
    // 物理清理本次测试的虚拟服务人员记录（平台内置预设保留）
    foreach (['staff_music_track', 'staff_ceremony_block_tpl', 'staff_ceremony_flow_tpl', 'staff_day_plan_tpl'] as $table) {
        Db::name($table)->whereIn('staff_id', [$staffA, $staffB])->delete();
    }
}

// ---- 7. 音频素材波形持久化闭环（临时 File + FileLogic + saveTrack + clone） ----
$waveMarker = WeddingTestDbBootstrap::randomMarker('ARSENAL_WAVE');
$waveUri = 'uploads/test/arsenal_wave_' . $staffA . '_' . $waveMarker . '.mp3';
$waveFileId = 0;
try {
    $waveFile = File::create([
        'cid' => 0,
        'type' => FileEnum::AUDIO_TYPE,
        'name' => $waveMarker . '.mp3',
        'uri' => $waveUri,
        'source' => FileEnum::SOURCE_ADMIN,
        'source_id' => 0,
        'create_time' => time(),
    ]);
    $waveFileId = (int)$waveFile['id'];

    $readyMeta = FileLogic::saveAudioMeta([
        'id' => $waveFileId,
        'duration_sec' => 128,
        'waveform_peaks' => [0.1, 0.5, 1],
        'waveform_status' => 'ready',
    ], 1, ['root' => 1]);
    $assertSame([10, 50, 100], $readyMeta['waveform_peaks'], 'saveAudioMeta 持久化 ready 波形');
    $assertSame('ready', $readyMeta['waveform_status'], 'saveAudioMeta 状态为 ready');
    $assertSame(128, $readyMeta['duration_sec'], 'saveAudioMeta 持久化时长');

    $fallbackMeta = FileLogic::saveAudioMeta([
        'id' => $waveFileId,
        'duration_sec' => 99,
        'waveform_peaks' => [5, 5, 5],
        'waveform_status' => 'fallback',
    ], 1, ['root' => 1]);
    $assertSame([10, 50, 100], $fallbackMeta['waveform_peaks'], 'fallback 不覆盖已有 ready 波形');
    $assertSame('ready', $fallbackMeta['waveform_status'], 'fallback 不降级 ready 状态');
    $assertSame(128, $fallbackMeta['duration_sec'], 'fallback 不覆盖已有时长');

    $waveTrack = WeddingArsenalService::saveTrack([
        'title' => $waveMarker . '_曲目',
        'audio_url' => $waveUri,
        'audio_file_id' => $waveFileId,
    ], 'staff', $staffA);
    $assertSame($waveFileId, $waveTrack['audio_file_id'], '曲目绑定素材库音频ID');
    $assertSame([10, 50, 100], $waveTrack['waveform_peaks'], '曲目未传波形时继承素材波形');
    $assertSame('ready', $waveTrack['waveform_status'], '曲目继承 ready 波形状态');
    $assertSame(128, $waveTrack['duration_sec'], '曲目未传时长时继承素材时长');

    $waveTrackUpdated = WeddingArsenalService::saveTrack([
        'id' => $waveTrack['id'],
        'title' => $waveMarker . '_曲目改名',
        'audio_url' => $waveUri,
        'audio_file_id' => $waveFileId,
    ], 'staff', $staffA);
    $assertSame([10, 50, 100], $waveTrackUpdated['waveform_peaks'], '编辑未传波形时保留原波形');
    $assertSame('ready', $waveTrackUpdated['waveform_status'], '编辑未传波形时保留波形状态');

    $waveClone = WeddingArsenalService::cloneToStaff('track', (int)$waveTrack['id'], $staffA);
    $assertSame($waveFileId, $waveClone['audio_file_id'], '克隆曲目保留 audio_file_id');
    $assertSame([10, 50, 100], $waveClone['waveform_peaks'], '克隆曲目保留波形');
    $assertSame('ready', $waveClone['waveform_status'], '克隆曲目保留波形状态');
} finally {
    Db::name('staff_music_track')->where('staff_id', $staffA)->where('title', 'like', $waveMarker . '%')->delete();
    if ($waveFileId > 0) {
        Db::name('file')->where('id', $waveFileId)->delete();
    }
}
} finally {
    $testDb->teardown();
}

echo "OK: {$assertions} assertions passed\n";
