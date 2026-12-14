<?php
declare(strict_types=1);
use app\adminapi\logic\MaterialCleanupLogic;
use app\common\service\MaterialReferenceService;
use think\facade\Db;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/../support/TestDbBootstrap.php';
$test = WeddingTestDbBootstrap::boot('material_scan');
try {
    $uris = ['uploads/wedding/cover.jpg', 'uploads/wedding/photo.jpg'];
    Db::name('order_wedding_workspace')->insert([
        'order_id' => 81, 'rehearsal_cover_url' => $uris[0], 'memorial_photos_json' => json_encode([$uris[1]]),
    ]);
    $healthy = MaterialCleanupLogic::scanReferenceSnapshot();
    $decision = MaterialReferenceService::evaluateDeletionSafety($healthy, $uris);
    if ($healthy['scan_incomplete'] || count($decision['blocked']) !== 2) {
        throw new RuntimeException('完整库必须同时保护封面和纪念卡照片');
    }
    Db::execute('ALTER TABLE qa_order_wedding_workspace DROP COLUMN rehearsal_cover_url');
    Db::execute('DROP TABLE qa_order_speech_submission');
    $snapshot = MaterialCleanupLogic::scanReferenceSnapshot();
    $failed = implode('，', $snapshot['failed_rules']);
    if (!$snapshot['scan_incomplete'] || !str_contains($failed, 'rehearsal_cover_url')
        || !str_contains($failed, 'order_speech_submission')) {
        throw new RuntimeException('关键表或字段异常未阻止清理：' . $failed);
    }
    if (MaterialReferenceService::evaluateDeletionSafety($snapshot, ['uploads/other.jpg'])['allowed']) {
        throw new RuntimeException('扫描不完整时仍允许删除');
    }
    echo "OK: 封面与照片保护、关键表和字段缺失禁止删除\n";
} finally {
    $test->teardown();
}
