<?php

declare(strict_types=1);

namespace app\common\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

/**
 * 基于迁移清单查看或顺序执行数据库迁移并维护版本台账（P0-04）。
 *
 * 权威清单：server/database/migrations_manifest.php
 * 版本台账：{prefix}schema_migrations
 *
 * 用法：
 *   php server/think schema:migrate                  # 只读预检（打印待执行清单）
 *   php server/think schema:migrate --status         # 仅打印台账状态
 *   php server/think schema:migrate --verify         # 只读核对安装基线
 *   php server/think schema:migrate --apply          # 顺序执行待跑迁移并登记台账
 *
 * 纯静态可无库单测的方法（不触库）：
 *   - validateManifest(array $manifest, array $diskFiles): array
 *   - planPendingMigrations(array $manifest, array $appliedNames): array
 */
class SchemaMigrate extends Command
{
    protected function configure()
    {
        $this->setName('schema:migrate')
            ->addOption('apply', null, Option::VALUE_NONE, '执行待跑迁移并登记台账（默认只读预检）')
            ->addOption('mark-baseline', null, Option::VALUE_NONE, '已停用，禁止跳过存量库迁移')
            ->addOption('verify', null, Option::VALUE_NONE, '只读核对基线表、字段、索引及头衔菜单')
            ->addOption('status', null, Option::VALUE_NONE, '仅打印台账状态')
            ->setDescription('基于迁移清单查看或顺序执行数据库迁移并维护版本台账');
    }

    /**
     * 校验迁移清单：零缺失、零幽灵项、零重名、类型/分类合法、拓扑依赖有效且无环。
     *
     * @param string[] $manifest  require migrations_manifest.php 返回的数组
     * @param string[] $diskFiles migrations 目录下实际存在的文件名列表（不含路径）
     * @return string[] 错误信息数组，空数组表示通过
     */
    public static function validateManifest(array $manifest, array $diskFiles): array
    {
        $errors = [];

        $diskSet = [];
        foreach ($diskFiles as $file) {
            $diskSet[(string)$file] = true;
        }

        $seen = [];
        foreach ($manifest as $i => $item) {
            $name = (string)($item['name'] ?? '');
            if ($name === '') {
                $errors[] = "清单第 {$i} 项缺少 name";
                continue;
            }

            // 零重名
            if (isset($seen[$name])) {
                $errors[] = "迁移重名：{$name}";
            }
            $seen[$name] = true;

            // 零幽灵项（清单有、磁盘无）
            if (!isset($diskSet[$name])) {
                $errors[] = "清单中存在磁盘上不存在的迁移（幽灵项）：{$name}";
            }

            // 类型合法
            $type = (string)($item['type'] ?? '');
            if (!in_array($type, ['php', 'sql'], true)) {
                $errors[] = "{$name} 的 type 非法（只允许 php/sql）：{$type}";
            }

            // 分类合法
            $category = (string)($item['category'] ?? '');
            if (!in_array($category, ['schema', 'permission', 'data'], true)) {
                $errors[] = "{$name} 的 category 非法（只允许 schema/permission/data）：{$category}";
            }
        }

        // 零缺失（磁盘有、清单无）
        foreach ($diskFiles as $file) {
            if (!isset($seen[(string)$file])) {
                $errors[] = "磁盘中存在清单里缺失的迁移：{$file}";
            }
        }

        // 拓扑依赖有效（依赖存在且排在前面）
        $positions = [];
        foreach ($manifest as $i => $item) {
            $positions[(string)($item['name'] ?? '')] = $i;
        }
        foreach ($manifest as $item) {
            $name = (string)($item['name'] ?? '');
            foreach ((array)($item['depends_on'] ?? []) as $dep) {
                $dep = (string)$dep;
                if (!array_key_exists($dep, $positions)) {
                    $errors[] = "{$name} 依赖了清单中不存在的迁移：{$dep}";
                    continue;
                }
                if ($positions[$dep] >= $positions[$name]) {
                    $errors[] = "{$name} 的依赖 {$dep} 未排在其前面（拓扑序违例）";
                }
            }
        }

        // 循环依赖检测
        $errors = array_merge($errors, self::detectCycles($manifest));

        return $errors;
    }

    /**
     * 返回按依赖顺序（清单顺序）排列的待执行迁移项列表，跳过已应用项。
     *
     * @param string[] $manifest     清单数组
     * @param string[] $appliedNames 已应用迁移文件名列表
     * @return array 待执行迁移项
     */
    public static function planPendingMigrations(array $manifest, array $appliedNames): array
    {
        $applied = [];
        foreach ($appliedNames as $name) {
            $applied[(string)$name] = true;
        }

        $pending = [];
        foreach ($manifest as $item) {
            $name = (string)($item['name'] ?? '');
            if (isset($applied[$name])) {
                continue;
            }
            $pending[] = $item;
        }

        return $pending;
    }

    /**
     * 基于颜色标记的 DFS 检测循环依赖。
     *
     * @return string[] 错误信息数组
     */
    private static function detectCycles(array $manifest): array
    {
        $errors = [];
        $index = [];
        foreach ($manifest as $item) {
            $index[(string)($item['name'] ?? '')] = $item;
        }

        $color = []; // 0=未访问 1=访问中 2=已完成
        $stack = [];

        $visit = function (string $node) use (&$visit, &$color, &$stack, &$index, &$errors): void {
            $color[$node] = 1;
            $stack[] = $node;
            foreach ((array)($index[$node]['depends_on'] ?? []) as $dep) {
                $dep = (string)$dep;
                if (!array_key_exists($dep, $index)) {
                    continue; // 依赖不存在已由主校验报告
                }
                if (!isset($color[$dep])) {
                    $visit($dep);
                } elseif ($color[$dep] === 1) {
                    $cycleStart = array_search($dep, $stack, true);
                    $cycle = array_slice($stack, $cycleStart === false ? 0 : $cycleStart);
                    $cycle[] = $dep;
                    $errors[] = '检测到循环依赖：' . implode(' -> ', $cycle);
                }
            }
            array_pop($stack);
            $color[$node] = 2;
        };

        foreach (array_keys($index) as $node) {
            if (!isset($color[$node])) {
                $visit($node);
            }
        }

        return array_values(array_unique($errors));
    }

    protected function execute(Input $input, Output $output)
    {
        $apply = (bool)$input->getOption('apply');
        $markBaseline = (bool)$input->getOption('mark-baseline');
        $statusOnly = (bool)$input->getOption('status');

        $verify = (bool)$input->getOption('verify');
        if ($markBaseline || (int)$apply + (int)$statusOnly + (int)$verify > 1) {
            $output->error('禁止批量补登基线。--status、--verify、--apply 只能单独使用。');
            return 1;
        }

        $serverRoot = root_path();
        $migrationsDir = $serverRoot . 'database' . DIRECTORY_SEPARATOR . 'migrations';
        $manifestPath = $serverRoot . 'database' . DIRECTORY_SEPARATOR . 'migrations_manifest.php';

        if (!is_file($manifestPath)) {
            $output->error('找不到迁移清单：' . $manifestPath);
            return 1;
        }
        $manifest = require $manifestPath;
        if (!is_array($manifest)) {
            $output->error('迁移清单格式非法（应为数组）');
            return 1;
        }

        $diskFiles = [];
        foreach (['*.php', '*.sql'] as $pattern) {
            foreach ((array)glob($migrationsDir . DIRECTORY_SEPARATOR . $pattern) as $file) {
                $diskFiles[] = basename($file);
            }
        }
        sort($diskFiles);

        $errors = self::validateManifest($manifest, $diskFiles);
        if ($errors) {
            $output->writeln('迁移清单校验失败：');
            foreach ($errors as $error) {
                $output->writeln('  - ' . $error);
            }
            return 1;
        }

        $connection = (string)config('database.default', 'mysql');
        $prefix = (string)config('database.connections.' . $connection . '.prefix', 'la_');
        if (!preg_match('/^[a-zA-Z0-9_]*$/', $prefix)) {
            $output->error('数据库表前缀不合法：' . $prefix);
            return 1;
        }
        $ledgerTable = $prefix . 'schema_migrations';

        $exists = Db::query('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$ledgerTable]);
        $applied = $exists ? array_column(Db::query("SELECT migration FROM `{$ledgerTable}`"), 'migration') : [];
        $pending = self::planPendingMigrations($manifest, $applied);
        if ($verify) {
            return $this->verifyBaseline($prefix, $output);
        }
        if ($statusOnly) {
            $output->writeln('迁移台账：' . $ledgerTable . (!$exists ? '（尚未创建）' : ''));
            $output->writeln('清单迁移数：' . count($manifest) . '　已登记：' . count($applied));
            foreach ($applied as $name) {
                $output->writeln('  [applied] ' . $name);
            }
        }
        if (!$pending) {
            $output->writeln('无待执行迁移，正在核对基线。');
            return $this->verifyBaseline($prefix, $output);
        }

        $output->writeln('待执行迁移 ' . count($pending) . ' 项：');
        foreach ($pending as $item) {
            $output->writeln('  - ' . ($item['name'] ?? '') . '（' . ($item['type'] ?? '') . '）');
        }

        if (!$statusOnly && in_array('20261108_privacy_policy_refresh.php', array_column($pending, 'name'), true)
            && !Db::name('config')->where(['type' => 'agreement', 'name' => 'privacy_content'])->find()) {
            $output->error('迁移前请先在后台保存经确认的隐私政策，缺少 agreement.privacy_content。');
            return 1;
        }
        if (!$apply) {
            $output->writeln('');
            $output->writeln('<comment>只读预检完成；确认无误后追加 --apply 执行。</comment>');
            return 0;
        }

        if (!$exists) {
            Db::execute($this->ledgerDdl($ledgerTable));
        }
        $batch = 1 + (int)Db::query("SELECT MAX(batch) AS b FROM `{$ledgerTable}`")[0]['b'];

        foreach ($pending as $item) {
            $name = (string)($item['name'] ?? '');
            $type = (string)($item['type'] ?? 'php');
            $scriptPath = $migrationsDir . DIRECTORY_SEPARATOR . $name;

            $output->writeln('正在执行迁移：' . $name);
            try {
                if ($type === 'php') {
                    [$exitCode, $buffer] = $this->runPhpMigration($scriptPath, $serverRoot);
                    if ($exitCode !== 0) {
                        $output->writeln($buffer);
                        $output->error("迁移失败：{$name}");
                        return 1;
                    }
                    $output->writeln($buffer);
                } else {
                    $this->runSqlMigration($scriptPath, $prefix);
                    $output->writeln('  [ok] ' . $name);
                }
            } catch (\Throwable $e) {
                $output->error("迁移异常中止：{$name} —— " . $e->getMessage());
                return 1;
            }

            // 登记台账
            $this->insertLedger($ledgerTable, $name, $batch, 'migrated', $migrationsDir);
        }

        if ($this->verifyBaseline($prefix, $output) !== 0) {
            return 1;
        }
        $output->writeln('<info>迁移执行完成，共 ' . count($pending) . ' 项。</info>');
        return 0;
    }

    /** 按安装脚本核对必需对象。保留存量库额外列和索引。 */
    private function verifyBaseline(string $prefix, Output $output): int
    {
        $sql = (string)file_get_contents(root_path() . 'public/install/db/like.sql');
        $count = preg_match_all('/CREATE TABLE (?:IF NOT EXISTS )?`la_(\w+)`\s*\((.*?)\)\s*ENGINE\s*=/is', $sql, $tables, PREG_SET_ORDER);
        if (!$count || $count !== preg_match_all('/^CREATE TABLE /mi', $sql)) {
            $output->error('无法完整解析安装基线');
            return 1;
        }
        $columns = $indexes = $missing = [];
        foreach (Db::query('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()') as $row) {
            $columns[$row['TABLE_NAME']][$row['COLUMN_NAME']] = true;
        }
        foreach (Db::query('SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, COLUMN_NAME, SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() ORDER BY SEQ_IN_INDEX') as $row) {
            $indexes[$row['TABLE_NAME']][$row['INDEX_NAME']][(int)$row['NON_UNIQUE']][] =
                $row['COLUMN_NAME'] . ($row['SUB_PART'] === null ? '' : '(' . $row['SUB_PART'] . ')');
        }
        foreach ($tables as [, $name, $body]) {
            $table = $prefix . $name;
            if (!isset($columns[$table])) {
                $missing[] = $table;
                continue;
            }
            foreach (explode("\n", $body) as $line) {
                $line = trim($line);
                if (preg_match('/^`(\w+)`/', $line, $m) && !isset($columns[$table][$m[1]])) {
                    $missing[] = $table . '.' . $m[1];
                } elseif (preg_match('/^(PRIMARY KEY|(?:UNIQUE )?KEY `([^`]+)`)\s*\((.+)\)/i', $line, $m)) {
                    $key = $m[2] ?: 'PRIMARY';
                    $parts = explode(',', str_replace(['`', ' '], '', $m[3]));
                    if (($indexes[$table][$key][(int)str_starts_with($line, 'KEY ')] ?? []) !== $parts) {
                        $missing[] = $table . ' 索引 ' . $key;
                    }
                }
            }
        }
        if (!$missing) {
            $menu = Db::name('system_menu')->where('perms', 'ops.staffBadge/lists')->value('id');
            $actions = $menu ? Db::name('system_menu')->where('pid', $menu)->column('perms') : [];
            foreach (['detail', 'add', 'edit', 'delete', 'changeStatus', 'all', 'styleOptions'] as $action) {
                if (!in_array('ops.staffBadge/' . $action, $actions, true)) {
                    $missing[] = 'ops.staffBadge/' . $action;
                }
            }
        }
        if ($missing) {
            $output->error('安装基线缺失或不一致，请核对历史台账及迁移：' . implode('，', $missing));
            return 1;
        }
        $output->writeln('<info>已核对 ' . $count . ' 张表的字段、索引及官方头衔菜单。</info>');
        return 0;
    }

    /**
     * 写入一条台账记录（幂等 INSERT IGNORE，batch 默认 1，mode 默认 migrated）。
     */
    private function insertLedger(string $ledgerTable, string $name, int $batch, string $mode, string $migrationsDir): int
    {
        $scriptPath = $migrationsDir . DIRECTORY_SEPARATOR . $name;
        $checksum = is_file($scriptPath) ? hash_file('sha256', $scriptPath) : '';
        $executedAt = time();

        $count = Db::execute(
            "INSERT IGNORE INTO `{$ledgerTable}` (`migration`, `batch`, `mode`, `checksum`, `executed_at`) VALUES (?, ?, ?, ?, ?)",
            [$name, $batch, $mode, $checksum, $executedAt]
        );

        return (int)$count;
    }

    /**
     * 版本台账建表语句（CREATE TABLE IF NOT EXISTS）。
     */
    private function ledgerDdl(string $ledgerTable): string
    {
        return "CREATE TABLE IF NOT EXISTS `{$ledgerTable}` (
  `migration` varchar(191) COLLATE utf8mb4_general_ci NOT NULL COMMENT '迁移文件名',
  `batch` int(10) unsigned NOT NULL DEFAULT '1' COMMENT '执行批次号',
  `mode` varchar(32) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'migrated' COMMENT '记录来源:baseline=新装基线,migrated=增量迁移',
  `checksum` char(64) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '迁移文件SHA256',
  `executed_at` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '执行时间戳',
  PRIMARY KEY (`migration`) USING BTREE,
  KEY `idx_batch` (`batch`) USING BTREE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='数据库迁移版本台账'";
    }

    /**
     * 以独立子进程执行 php 类型迁移脚本（迁移脚本自带 --apply 语义与幂等保护）。
     *
     * @return array{0:int,1:string} [退出码, 输出]
     */
    private function runPhpMigration(string $scriptPath, string $cwd): array
    {
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($scriptPath) . ' --apply';
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open($command, $descriptors, $pipes, $cwd);
        if (!is_resource($process)) {
            return [1, '无法启动子进程执行迁移脚本'];
        }
        fclose($pipes[0]);
        $stdout = (string)stream_get_contents($pipes[1]);
        $stderr = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = (int)proc_close($process);

        return [$exitCode, trim($stdout . "\n" . $stderr)];
    }

    /**
     * 将 SQL 迁移脚本中的 la_ 表名前缀替换为当前库前缀（仅替换词边界前缀，避免误伤 formula_ 等字段名）。
     */
    public static function rewriteSqlPrefix(string $sql, string $prefix): string
    {
        if ($prefix === 'la_') {
            return $sql;
        }

        return (string)preg_replace('/(?<![a-zA-Z0-9_])la_([a-z0-9_]+)/', $prefix . '$1', $sql);
    }

    /**
     * 执行 sql 类型迁移：把 la_ 替换为当前前缀后按语句分句执行。
     */
    private function runSqlMigration(string $scriptPath, string $prefix): void
    {
        $content = (string)file_get_contents($scriptPath);
        $content = self::rewriteSqlPrefix($content, $prefix);

        foreach (self::splitSqlStatements($content) as $statement) {
            Db::execute($statement);
        }
    }

    /**
     * 判断 SQL 片段去除所有注释与空白后是否仍含可执行语句，避免纯注释片段触发 MySQL Query was empty。
     */
    private static function hasExecutableSql(string $statement): bool
    {
        $stripped = (string)preg_replace('#/\*.*?\*/#s', '', $statement);
        $stripped = (string)preg_replace('/(?:--|#)[^\r\n]*/', '', $stripped);
        return trim($stripped) !== '';
    }

    /**
     * 将 SQL 文本按分号拆分为可执行语句，忽略字符串/反引号/注释内的分号，并过滤纯注释片段。
     *
     * @return string[]
     */
    public static function splitSqlStatements(string $sql): array
    {
        $statements = [];
        $buffer = '';
        $length = strlen($sql);
        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;
        $inLineComment = false;
        $inBlockComment = false;

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            $next = $i + 1 < $length ? $sql[$i + 1] : '';

            if ($inLineComment) {
                if ($char === "\n" || $char === "\r") {
                    $inLineComment = false;
                }
                $buffer .= $char;
                continue;
            }
            if ($inBlockComment) {
                if ($char === '*' && $next === '/') {
                    $inBlockComment = false;
                    $buffer .= '*/';
                    $i++;
                } else {
                    $buffer .= $char;
                }
                continue;
            }
            if ($inSingle) {
                if ($char === '\\' && $next !== '') {
                    $buffer .= $char . $next;
                    $i++;
                } elseif ($char === "'") {
                    $inSingle = false;
                    $buffer .= $char;
                } else {
                    $buffer .= $char;
                }
                continue;
            }
            if ($inDouble) {
                if ($char === '\\' && $next !== '') {
                    $buffer .= $char . $next;
                    $i++;
                } elseif ($char === '"') {
                    $inDouble = false;
                    $buffer .= $char;
                } else {
                    $buffer .= $char;
                }
                continue;
            }
            if ($inBacktick) {
                $buffer .= $char;
                if ($char === '`') {
                    $inBacktick = false;
                }
                continue;
            }

            if (($char === '-' && $next === '-') || $char === '#') {
                $inLineComment = true;
                if ($char === '-') {
                    $buffer .= '--';
                    $i++;
                } else {
                    $buffer .= '#';
                }
                continue;
            }
            if ($char === '/' && $next === '*') {
                $inBlockComment = true;
                $buffer .= '/*';
                $i++;
                continue;
            }
            if ($char === "'") {
                $inSingle = true;
                $buffer .= $char;
                continue;
            }
            if ($char === '"') {
                $inDouble = true;
                $buffer .= $char;
                continue;
            }
            if ($char === '`') {
                $inBacktick = true;
                $buffer .= $char;
                continue;
            }
            if ($char === ';') {
                $trimmed = trim($buffer);
                if ($trimmed !== '' && self::hasExecutableSql($trimmed)) {
                    $statements[] = $trimmed;
                }
                $buffer = '';
                continue;
            }
            $buffer .= $char;
        }

        $trimmed = trim($buffer);
        if ($trimmed !== '' && self::hasExecutableSql($trimmed)) {
            $statements[] = $trimmed;
        }

        return $statements;
    }
}
