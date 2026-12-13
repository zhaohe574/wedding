<?php
declare(strict_types=1);

/**
 * 婚礼流程四版本语义分离纯内存单测（P0-05，严禁连接或写入任何数据库）。
 *
 * 仅通过 vendor/autoload.php 加载 OrderWeddingWorkspace、OrderCeremonyProgram、
 * WeddingWorkspaceService 三个类，调用纯静态方法 resolveVersionPointers 与
 * computeContentHash；不启动 ThinkPHP 应用、不触碰任何数据表。
 *
 * 直接执行：
 *   php server/tests/unit/WeddingProgramVersionStateTest.php
 */

$serverRoot = dirname(__DIR__, 2);
require $serverRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

use app\common\model\wedding\OrderCeremonyProgram;
use app\common\service\WeddingWorkspaceService;

$assertions = 0;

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
// 1. 纯草稿阶段（V1 未发布）
// ---------------------------------------------------------------------------
$p = WeddingWorkspaceService::resolveVersionPointers([
    'ceremony_status' => 'draft',
    'published_version' => 0,
    'confirmed_version' => 0,
    'live_version' => 0,
], [1]);
$assertSame(1, (int)$p['draft_version'], '1. 草稿阶段 draft_version=1');
$assertSame(0, (int)$p['published_version'], '1. 草稿阶段 published_version=0');
$assertSame(0, (int)$p['confirmed_version'], '1. 草稿阶段 confirmed_version=0');
$assertSame(0, (int)$p['live_version'], '1. 草稿阶段 live_version=0');
$assertSame(0, (int)$p['couple_visible_version'], '1. 草稿阶段 couple_visible_version=0');
$assertSame(0, (int)$p['execution_version'], '1. 草稿阶段 execution_version=0');
$assertSame(0, (int)$p['memorial_version'], '1. 草稿阶段 memorial_version=0');
$assertSame(true, (bool)$p['has_unpublished_draft'], '1. 草稿阶段 has_unpublished_draft=true');

// ---------------------------------------------------------------------------
// 2. 发布 V1 后未签署
// ---------------------------------------------------------------------------
$p = WeddingWorkspaceService::resolveVersionPointers([
    'ceremony_status' => 'published',
    'published_version' => 1,
    'confirmed_version' => 0,
    'live_version' => 0,
], [1]);
$assertSame(1, (int)$p['published_version'], '2. 发布 V1 published_version=1');
$assertSame(0, (int)$p['confirmed_version'], '2. 发布 V1 confirmed_version=0');
$assertSame(1, (int)$p['live_version'], '2. 发布 V1 live_version 回退为 1');
$assertSame(1, (int)$p['couple_visible_version'], '2. 发布 V1 couple_visible_version=1');
$assertSame(1, (int)$p['execution_version'], '2. 发布 V1 execution_version=1');
$assertSame(false, (bool)$p['has_unpublished_draft'], '2. 发布 V1 has_unpublished_draft=false');

// ---------------------------------------------------------------------------
// 3. 签署 V1 后
// ---------------------------------------------------------------------------
$p = WeddingWorkspaceService::resolveVersionPointers([
    'ceremony_status' => 'confirmed',
    'published_version' => 1,
    'confirmed_version' => 1,
    'live_version' => 1,
], [1]);
$assertSame(1, (int)$p['published_version'], '3. 签署 V1 published_version=1');
$assertSame(1, (int)$p['confirmed_version'], '3. 签署 V1 confirmed_version=1');
$assertSame(1, (int)$p['live_version'], '3. 签署 V1 live_version=1');
$assertSame(1, (int)$p['couple_visible_version'], '3. 签署 V1 couple_visible_version=1');
$assertSame(1, (int)$p['execution_version'], '3. 签署 V1 execution_version=1');
$assertSame(1, (int)$p['memorial_version'], '3. 签署 V1 memorial_version=1');

// ---------------------------------------------------------------------------
// 4. 核心 P0-05 复现：V1 已签署后主持人保存派生 V2 草稿
// ---------------------------------------------------------------------------
$p = WeddingWorkspaceService::resolveVersionPointers([
    'ceremony_status' => 'draft',
    'published_version' => 1,
    'confirmed_version' => 1,
    'live_version' => 1,
], [1, 2]);
$assertSame(2, (int)$p['draft_version'], '4. 派生 V2 draft_version=2');
$assertSame(1, (int)$p['couple_visible_version'], '4. 现场/新人绝不被 V2 污染 couple_visible=1');
$assertSame(1, (int)$p['execution_version'], '4. 现场仍稳跑 execution_version=1');
$assertSame(1, (int)$p['memorial_version'], '4. 纪念卡仍用 memorial_version=1');
$assertSame(true, (bool)$p['has_unpublished_draft'], '4. has_unpublished_draft=true');

// ---------------------------------------------------------------------------
// 5. 主持人把 V2 发布给新人待核对
// ---------------------------------------------------------------------------
$p = WeddingWorkspaceService::resolveVersionPointers([
    'ceremony_status' => 'published',
    'published_version' => 2,
    'confirmed_version' => 1,
    'live_version' => 1,
], [1, 2]);
$assertSame(2, (int)$p['couple_visible_version'], '5. 发布 V2 后新人可见 couple_visible=2');
$assertSame(1, (int)$p['execution_version'], '5. 发布 V2 后现场仍稳跑 execution_version=1');
$assertSame(1, (int)$p['memorial_version'], '5. 发布 V2 后纪念卡仍用 memorial_version=1');

// ---------------------------------------------------------------------------
// 6. 新人签署 V2 后
// ---------------------------------------------------------------------------
$p = WeddingWorkspaceService::resolveVersionPointers([
    'ceremony_status' => 'confirmed',
    'published_version' => 2,
    'confirmed_version' => 2,
    'live_version' => 2,
], [1, 2]);
$assertSame(2, (int)$p['execution_version'], '6. 签署 V2 后现场切换 execution_version=2');
$assertSame(2, (int)$p['memorial_version'], '6. 签署 V2 后纪念卡切换 memorial_version=2');

// ---------------------------------------------------------------------------
// 7. 历史未迁移旧行兼容
// ---------------------------------------------------------------------------
$p = WeddingWorkspaceService::resolveVersionPointers([
    'ceremony_status' => 'draft',
    'published_version' => 0,
    'live_version' => 0,
    'confirmed_version' => 1,
], [1, 2]);
$assertSame(1, (int)$p['execution_version'], '7. 历史旧行 execution_version=1');
$assertSame(1, (int)$p['memorial_version'], '7. 历史旧行 memorial_version=1');
$assertSame(1, (int)$p['couple_visible_version'], '7. 历史旧行 couple_visible_version=1（绝不读 V2 草稿）');

// ---------------------------------------------------------------------------
// 8. computeContentHash 确定性校验
// ---------------------------------------------------------------------------
$makeAct = static function (int $trackId, string $mcDesign): array {
    return [
        'act_code' => 'act1',
        'act_title' => '第一幕',
        'audio_blocks' => [
            [
                'block_title' => '',
                'track_id' => $trackId,
                'track_title' => '曲目A',
                'audio_url' => '',
                'start_sec' => 0,
                'scenes' => [
                    [
                        'scene_no' => 1,
                        'title' => '新郎登场',
                        'action_prompt' => '',
                        'cue_sec' => 0,
                        'cue_button_label' => '下一环节',
                        'mood_image_url' => '',
                        'mc_design' => $mcDesign,
                        'director_cue' => [],
                        'confirm_status' => 'pending',
                        'couple_comment' => '',
                    ],
                ],
                'candidate_tracks' => [],
            ],
        ],
    ];
};

$hashA1 = OrderCeremonyProgram::computeContentHash([$makeAct(10, '欢迎词')]);
$hashA2 = OrderCeremonyProgram::computeContentHash([$makeAct(10, '欢迎词')]);
$assertSame($hashA1, $hashA2, '8. 相同内容哈希一致');

$hashB = OrderCeremonyProgram::computeContentHash([$makeAct(20, '欢迎词')]);
$assertSame(true, $hashA1 !== $hashB, '8. 修改曲目后哈希必变');

$hashC = OrderCeremonyProgram::computeContentHash([$makeAct(10, '修改后的词案')]);
$assertSame(true, $hashA1 !== $hashC, '8. 修改词案后哈希必变');

echo "OK: {$assertions} assertions passed\n";
