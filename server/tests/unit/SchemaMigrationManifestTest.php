<?php

declare(strict_types=1);

/**
 * 迁移清单校验与待执行规划 —— 纯内存无库单测（P0-04）。
 *
 * 不启动 ThinkPHP 应用、不连接/写入任何数据库，仅通过 vendor/autoload.php
 * 加载 app\common\command\SchemaMigrate，调用两个纯静态方法：
 *   - validateManifest(array $manifest, array $diskFiles): array
 *   - planPendingMigrations(array $manifest, array $appliedNames): array
 *
 * 直接执行：
 *   php server/tests/unit/SchemaMigrationManifestTest.php
 */

$serverRoot = dirname(__DIR__, 2);
require $serverRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

use app\common\command\SchemaMigrate;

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

$assertTrue = static function (bool $condition, string $label) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('[FAIL] ' . $label);
    }
};

$assertContains = static function (string $needle, array $haystack, string $label) use (&$assertions): void {
    $assertions++;
    foreach ($haystack as $item) {
        if (str_contains($item, $needle)) {
            return;
        }
    }
    throw new RuntimeException('[FAIL] ' . $label . '（未在错误列表中找到：' . $needle . '）');
};

$migration = static fn (string $name, array $dependsOn = []): array => [
    'name' => $name,
    'type' => 'php',
    'category' => 'schema',
    'in_baseline' => false,
    'depends_on' => $dependsOn,
    'summary' => '测试迁移',
];

// ---------------------------------------------------------------------------
// 1. 真实清单 + 真实磁盘文件：0 错误
// ---------------------------------------------------------------------------
$realManifest = require $serverRoot . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations_manifest.php';
$realDiskFiles = [];
foreach (['*.php', '*.sql'] as $pattern) {
    foreach ((array) glob($serverRoot . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . $pattern) as $file) {
        $realDiskFiles[] = basename($file);
    }
}
sort($realDiskFiles);

$errors = SchemaMigrate::validateManifest($realManifest, $realDiskFiles);
$assertSame(0, count($errors), '真实清单与磁盘文件校验 0 错误');

// ---------------------------------------------------------------------------
// 2. 缺失文件（磁盘有、清单无）
// ---------------------------------------------------------------------------
$missing = SchemaMigrate::validateManifest(
    [$migration('a.php'), $migration('b.php')],
    ['a.php', 'b.php', 'c.php']
);
$assertTrue(count($missing) > 0, '缺失文件能检出错误');
$assertContains('c.php', $missing, '缺失文件报告精确文件名');

// ---------------------------------------------------------------------------
// 3. 幽灵项（清单有、磁盘无）
// ---------------------------------------------------------------------------
$ghost = SchemaMigrate::validateManifest(
    [$migration('a.php'), $migration('ghost.php')],
    ['a.php']
);
$assertContains('ghost.php', $ghost, '幽灵项能检出并报告文件名');

// ---------------------------------------------------------------------------
// 4. 重名
// ---------------------------------------------------------------------------
$dup = SchemaMigrate::validateManifest(
    [$migration('a.php'), $migration('a.php')],
    ['a.php']
);
$assertContains('重名', $dup, '重复迁移名能检出错误');

// ---------------------------------------------------------------------------
// 5. 逆序依赖（依赖排在后面）
// ---------------------------------------------------------------------------
$reversed = SchemaMigrate::validateManifest(
    [
        ['name' => 'b.php', 'type' => 'php', 'category' => 'schema', 'in_baseline' => false, 'depends_on' => ['a.php'], 'summary' => ''],
        ['name' => 'a.php', 'type' => 'php', 'category' => 'schema', 'in_baseline' => false, 'depends_on' => [], 'summary' => ''],
    ],
    ['a.php', 'b.php']
);
$assertTrue(count($reversed) > 0, '逆序依赖能检出错误');

// ---------------------------------------------------------------------------
// 6. 循环依赖
// ---------------------------------------------------------------------------
$cyclic = SchemaMigrate::validateManifest(
    [
        $migration('a.php', ['b.php']),
        $migration('b.php', ['a.php']),
    ],
    ['a.php', 'b.php']
);
$assertContains('循环依赖', $cyclic, '循环依赖能检出错误');

// ---------------------------------------------------------------------------
// 7. 依赖了不存在的迁移
// ---------------------------------------------------------------------------
$badDep = SchemaMigrate::validateManifest(
    [$migration('a.php', ['nonexistent.php'])],
    ['a.php']
);
$assertContains('nonexistent.php', $badDep, '依赖不存在迁移能检出错误');

// ---------------------------------------------------------------------------
// 8. 非法 type / category
// ---------------------------------------------------------------------------
$badType = SchemaMigrate::validateManifest(
    [['name' => 'a.php', 'type' => 'yaml', 'category' => 'schema', 'in_baseline' => false, 'depends_on' => [], 'summary' => '']],
    ['a.php']
);
$assertContains('type 非法', $badType, '非法 type 能检出错误');

$badCategory = SchemaMigrate::validateManifest(
    [['name' => 'a.php', 'type' => 'php', 'category' => 'unknown', 'in_baseline' => false, 'depends_on' => [], 'summary' => '']],
    ['a.php']
);
$assertContains('category 非法', $badCategory, '非法 category 能检出错误');

// ---------------------------------------------------------------------------
// 9. planPendingMigrations：已应用跳过、未应用按清单顺序返回
// ---------------------------------------------------------------------------
$planManifest = [$migration('a.php'), $migration('b.php', ['a.php']), $migration('c.php', ['b.php'])];

$pending = SchemaMigrate::planPendingMigrations($planManifest, []);
$assertSame(['a.php', 'b.php', 'c.php'], array_column($pending, 'name'), '无已应用时按清单顺序返回全部');

$pending = SchemaMigrate::planPendingMigrations($planManifest, ['a.php']);
$assertSame(['b.php', 'c.php'], array_column($pending, 'name'), '已应用项被跳过且顺序保持');

$pending = SchemaMigrate::planPendingMigrations($planManifest, ['a.php', 'b.php', 'c.php']);
$assertSame([], array_column($pending, 'name'), '全部已应用时返回空数组');

$pending = SchemaMigrate::planPendingMigrations($planManifest, ['a.php', 'c.php']);
$assertSame(['b.php'], array_column($pending, 'name'), '乱序已应用集合不影响剩余顺序');

// ---------------------------------------------------------------------------
// 10. rewriteSqlPrefix：精准替换表名前缀而不误伤字段名
// ---------------------------------------------------------------------------
$rewritten = SchemaMigrate::rewriteSqlPrefix(
    "SELECT formula_id FROM `la_dynamic` WHERE TABLE_NAME = 'la_activity_registration' AND villa_name = 'x';",
    'qa_'
);
$assertSame(
    "SELECT formula_id FROM `qa_dynamic` WHERE TABLE_NAME = 'qa_activity_registration' AND villa_name = 'x';",
    $rewritten,
    'rewriteSqlPrefix 应只替换词边界 la_ 表名，不误伤 formula_id / villa_name'
);

// ---------------------------------------------------------------------------
// 11. splitSqlStatements：过滤纯注释片段、保留引号和注释内分号
// ---------------------------------------------------------------------------
$sqlFixture = <<<'SQL'
-- 文件头注释; 带分号
/* 块注释; */
SELECT 'a;b' AS x;
# 井号注释;
UPDATE `qa_t` SET `v` = "c;d";
-- 尾部纯注释不应生成空查询
SQL;
$stmts = SchemaMigrate::splitSqlStatements($sqlFixture);
$assertSame(2, count($stmts), 'splitSqlStatements 应恰好拆出 2 条可执行语句并过滤纯注释尾块');
$assertTrue(str_contains($stmts[0], "SELECT 'a;b' AS x"), '第 1 条语句完整保留单引号内分号');
$assertTrue(str_contains($stmts[1], 'UPDATE `qa_t` SET `v` = "c;d"'), '第 2 条语句完整保留双引号内分号');

echo "OK: {$assertions} assertions passed\n";
