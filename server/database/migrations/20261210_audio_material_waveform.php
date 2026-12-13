<?php
declare(strict_types=1);

/**
 * 音频素材独立类型（type=40）与音频波形元数据持久化（2026-12-10）。
 *
 * 一、结构升级（幂等，缺失才补）：
 *   - la_file 补列：duration_sec / waveform_peaks_json / waveform_status
 *   - la_staff_music_track 补列：audio_file_id / waveform_peaks_json / waveform_status
 *
 * 二、存量数据迁移（幂等）：
 *   - la_file 中 type=30 且后缀为音频的记录，更新为 type=40, cid=0
 *   - la_staff_music_track 中 audio_file_id=0 且 audio_url 非空的记录，
 *     按 uri=audio_url 匹配 la_file（type=40）回填 audio_file_id
 *
 * 默认只读预检；确认无误后追加 --apply 执行（重复执行完全幂等）：
 *   php server/database/migrations/20261210_audio_material_waveform.php
 *   php server/database/migrations/20261210_audio_material_waveform.php --apply
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$serverRoot = dirname(__DIR__, 2);
require $serverRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

$app = new \think\App($serverRoot . DIRECTORY_SEPARATOR);
$app->initialize();

set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, '迁移失败：' . $error->getMessage() . "\n");
    exit(1);
});

$db = \think\facade\Db::connect();
$prefix = (string)config('database.connections.mysql.prefix', 'la_');
if (!preg_match('/^[a-zA-Z0-9_]*$/', $prefix)) {
    throw new RuntimeException('数据库表前缀不合法');
}

$apply = in_array('--apply', $argv, true);
$fileTable = $prefix . 'file';
$trackTable = $prefix . 'staff_music_track';

$tableExists = static function (string $table) use ($db): bool {
    return !empty($db->query("SHOW TABLES LIKE '{$table}'"));
};

$ensureColumns = static function (string $table, array $definitions) use ($db, $apply): void {
    if (empty($db->query("SHOW TABLES LIKE '{$table}'"))) {
        echo "[跳过] 表 `{$table}` 不存在\n";
        return;
    }

    $missing = [];
    foreach ($definitions as $column => $definition) {
        $exists = $db->query("SHOW COLUMNS FROM `{$table}` LIKE '{$column}'");
        if (empty($exists)) {
            echo "[补列] `{$table}`.{$column}\n";
            $missing[] = $definition;
        } else {
            echo "[已存在] `{$table}`.{$column}\n";
        }
    }

    if (empty($missing)) {
        return;
    }

    $sql = "ALTER TABLE `{$table}` " . implode(', ', $missing);
    echo $sql . ";\n";
    if ($apply) {
        $db->execute($sql);
        echo "[已执行] `{$table}` 结构升级完成\n";
    }
};

if (!$tableExists($fileTable)) {
    throw new RuntimeException("表 `{$fileTable}` 不存在，请先完成基础安装");
}

// ---------------------------------------------------------------------------
// 一、结构升级（缺失才补，幂等）
// ---------------------------------------------------------------------------
echo "== 结构升级 ==\n";
$ensureColumns($fileTable, [
    'duration_sec' => "ADD COLUMN `duration_sec` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '音视频时长(秒)' AFTER `uri`",
    'waveform_peaks_json' => "ADD COLUMN `waveform_peaks_json` text COLLATE utf8mb4_general_ci COMMENT '归一化音频波形峰值JSON数组(0-100)' AFTER `duration_sec`",
    'waveform_status' => "ADD COLUMN `waveform_status` varchar(16) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '波形状态:empty/ready/fallback' AFTER `waveform_peaks_json`",
]);
$ensureColumns($trackTable, [
    'audio_file_id' => "ADD COLUMN `audio_file_id` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '关联素材库音频ID(la_file.id)' AFTER `audio_url`",
    'waveform_peaks_json' => "ADD COLUMN `waveform_peaks_json` text COLLATE utf8mb4_general_ci COMMENT '归一化音频波形峰值JSON数组(0-100)' AFTER `audio_file_id`",
    'waveform_status' => "ADD COLUMN `waveform_status` varchar(16) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '波形状态:empty/ready/fallback' AFTER `waveform_peaks_json`",
]);

// ---------------------------------------------------------------------------
// 二、存量数据迁移（幂等）
// ---------------------------------------------------------------------------
echo "\n== 存量数据迁移 ==\n";
$audioExtensions = ['mp3', 'm4a', 'wav', 'aac', 'ogg'];
$extensionList = "'" . implode("','", $audioExtensions) . "'";

$audioFileCount = (int)($db->query(
    "SELECT COUNT(*) AS cnt FROM `{$fileTable}`"
    . " WHERE `type` = 30 AND `delete_time` IS NULL"
    . " AND LOWER(SUBSTRING_INDEX(`uri`, '.', -1)) IN ({$extensionList})"
)[0]['cnt'] ?? 0);
echo "[音频素材] la_file 中 type=30 的音频记录 {$audioFileCount} 条\n";
if ($apply && $audioFileCount > 0) {
    $db->execute(
        "UPDATE `{$fileTable}` SET `type` = 40, `cid` = 0"
        . " WHERE `type` = 30 AND `delete_time` IS NULL"
        . " AND LOWER(SUBSTRING_INDEX(`uri`, '.', -1)) IN ({$extensionList})"
    );
    echo "[已执行] 已更新为 type=40, cid=0\n";
}

if (!$tableExists($trackTable)) {
    echo "[跳过] 表 `{$trackTable}` 不存在，跳过曲目 audio_file_id 回填\n";
} elseif (empty($db->query("SHOW COLUMNS FROM `{$trackTable}` LIKE 'audio_file_id'"))) {
    echo "[跳过] 曲目表缺少 audio_file_id 列（只读预览阶段不补列，--apply 后自动回填）\n";
} else {
    $pairs = $db->query(
        "SELECT t.`id` AS track_id, f.`id` AS file_id"
        . " FROM `{$trackTable}` t"
        . " INNER JOIN `{$fileTable}` f ON f.`uri` = t.`audio_url` AND f.`type` = 40 AND f.`delete_time` IS NULL"
        . " WHERE t.`audio_file_id` = 0 AND t.`audio_url` <> '' AND t.`delete_time` IS NULL"
    );
    echo "[曲目回填] 可匹配素材的曲目 " . count($pairs) . " 条\n";
    if ($apply) {
        foreach ($pairs as $pair) {
            $db->execute(
                "UPDATE `{$trackTable}` SET `audio_file_id` = ? WHERE `id` = ? AND `audio_file_id` = 0",
                [(int)$pair['file_id'], (int)$pair['track_id']]
            );
        }
        if (!empty($pairs)) {
            echo "[已执行] 已回填 " . count($pairs) . " 条曲目的 audio_file_id\n";
        }
    }
}

if (!$apply) {
    echo "\n[只读预览] 未修改数据库；确认无误后追加 --apply 执行。\n";
} else {
    echo "\n[完成] 迁移已执行（可重复运行，幂等）。\n";
}
