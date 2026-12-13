<?php
declare(strict_types=1);

/**
 * 婚礼写库单测统一隔离库引导器（Batch 12 / P1-11）。
 *
 * 严格复用 FreshInstallPaymentTest.php 已验证的「零 .env 隔离模式」：
 *   1. 绝不加载项目默认 .env（不调 $app->initialize()），避免误连业务数据库；
 *   2. 仅连接 127.0.0.1:{WEDDING_TEST_MYSQL_PORT}（禁止 3306），root + 显式密码；
 *   3. 在独立临时库（wedding_test_*）上按安装基线 like.sql 建表；
 *   4. 启动轻量 ThinkPHP 运行时（独立 log / cache 目录）后返回引导实例；
 *   5. 通过 register_shutdown_function 与幂等 teardown() 自动 DROP 临时库并清理目录。
 *
 * 纯静态安全守卫（零数据库依赖）可供纯内存单测直接调用：
 *   validateTestPort / buildEphemeralDbName / assertSafeDatabaseName / randomId /
 *   uniqueRandomIds / randomMarker
 */

final class WeddingTestDbBootstrap
{
    private string $database;
    private \PDO $pdo;
    private string $logPath;
    private string $cachePath;
    private bool $tornDown = false;

    private function __construct(string $database, \PDO $pdo, string $logPath, string $cachePath)
    {
        $this->database = $database;
        $this->pdo = $pdo;
        $this->logPath = $logPath;
        $this->cachePath = $cachePath;
    }

    /**
     * 校验测试端口：必须为合法本机端口且禁止 3306。
     */
    public static function validateTestPort(?string $rawPort): int
    {
        $trimmed = trim((string)$rawPort);
        if ($trimmed === '' || !preg_match('/^\d+$/', $trimmed)) {
            throw new \RuntimeException('拒绝执行写库测试：必须设置独立本机测试数据库端口 WEDDING_TEST_MYSQL_PORT（且禁止使用 3306）');
        }
        $port = (int)$trimmed;
        if ($port <= 0 || $port > 65535 || $port === 3306) {
            throw new \RuntimeException('拒绝执行写库测试：必须设置独立本机测试数据库端口 WEDDING_TEST_MYSQL_PORT（且禁止使用 3306）');
        }
        return $port;
    }

    /**
     * 生成不可预测的临时库名（清洗 suite 为 [a-z0-9_] 且最多 20 字符）。
     */
    public static function buildEphemeralDbName(string $suite): string
    {
        $clean = preg_replace('/[^a-z0-9_]/', '', strtolower($suite));
        $clean = substr((string)$clean, 0, 20);
        if ($clean === '') {
            $clean = 'suite';
        }
        return sprintf('wedding_test_%s_%d_%d_%s', $clean, getmypid(), time(), bin2hex(random_bytes(3)));
    }

    /**
     * 严禁对任何非临时测试库名执行 CREATE / DROP。
     */
    public static function assertSafeDatabaseName(string $dbName): void
    {
        if (!preg_match('/^wedding_test_[a-z0-9_]{3,56}$/', $dbName)) {
            throw new \RuntimeException('拒绝操作非隔离测试数据库名：' . $dbName);
        }
    }

    /**
     * 生成随机实体 ID（默认 900000 ~ 999999）。
     */
    public static function randomId(int $min = 900000, int $max = 999999): int
    {
        return random_int($min, $max);
    }

    /**
     * 生成 count 个互不相同的随机实体 ID。
     */
    public static function uniqueRandomIds(int $count, int $min = 900000, int $max = 999999): array
    {
        if ($count <= 0) {
            return [];
        }
        if ($count > ($max - $min + 1)) {
            throw new \RuntimeException('唯一随机 ID 数量超出可用区间');
        }
        $ids = [];
        while (count($ids) < $count) {
            $id = random_int($min, $max);
            if (!in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /**
     * 生成随机测试标记（PREFIX_ + 8 位大写十六进制）。
     */
    public static function randomMarker(string $prefix = 'TEST'): string
    {
        return $prefix . '_' . strtoupper(bin2hex(random_bytes(4)));
    }

    /**
     * 隔离库引导：校验端口 -> 建临时库 -> 装基线 -> 轻量运行时 -> 注册幂等清理。
     */
    public static function boot(string $suite, string $prefix = 'qa_'): self
    {
        $serverRoot = dirname(__DIR__, 2);

        // 1. 端口守卫（任何 PDO / think\App 初始化之前，绝不加载 .env！）
        $rawPort = getenv('WEDDING_TEST_MYSQL_PORT');
        $port = self::validateTestPort($rawPort === false ? null : (string)$rawPort);

        // 2. 表前缀守卫（防止非法表前缀注入）
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $prefix)) {
            throw new \RuntimeException('拒绝执行写库测试：非法表前缀 ' . $prefix);
        }

        // 3. 仅连 127.0.0.1:port
        $password = (string)getenv('WEDDING_TEST_MYSQL_PASSWORD');
        $pdo = new \PDO(
            'mysql:host=127.0.0.1;port=' . $port . ';charset=utf8mb4',
            'root',
            $password,
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
        );

        // 4. 生成并校验临时库名，建库后立刻注册幂等清理（即便建表/引导异常也不留孤儿库）
        $database = self::buildEphemeralDbName($suite);
        self::assertSafeDatabaseName($database);
        $logPath = sys_get_temp_dir() . '/wedding-log-' . $database . '/';
        $cachePath = sys_get_temp_dir() . '/wedding-cache-' . $database . '/';
        $pdo->exec('CREATE DATABASE `' . $database . '` CHARACTER SET utf8mb4');
        $instance = new self($database, $pdo, $logPath, $cachePath);
        register_shutdown_function([$instance, 'teardown']);
        $pdo->exec('USE `' . $database . '`');

        // 5. 读取安装基线并替换表前缀建表（同步验证安装基线完整性）
        $sqlFile = $serverRoot . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'install'
            . DIRECTORY_SEPARATOR . 'db' . DIRECTORY_SEPARATOR . 'like.sql';
        $sql = file_get_contents($sqlFile);
        if ($sql === false) {
            throw new \RuntimeException('无法读取安装基线：' . $sqlFile);
        }
        $pdo->exec(str_replace('`la_', '`' . $prefix, $sql));

        // 6. 轻量 ThinkPHP 运行时（严禁调 $app->initialize() 读取业务 .env！）
        require_once $serverRoot . '/vendor/topthink/framework/src/helper.php';
        $app = new \think\App($serverRoot . DIRECTORY_SEPARATOR);

        $databaseConfig = [
            'default' => 'mysql',
            'auto_timestamp' => true,
            'datetime_format' => 'Y-m-d H:i:s',
            'connections' => [
                'mysql' => [
                    'type' => 'mysql',
                    'hostname' => '127.0.0.1',
                    'hostport' => $port,
                    'database' => $database,
                    'username' => 'root',
                    'password' => $password,
                    'charset' => 'utf8mb4',
                    'prefix' => $prefix,
                    'debug' => false,
                ],
            ],
        ];
        $app->config->set($databaseConfig, 'database');
        $app->config->set(['default' => 'file', 'channels' => ['file' => ['type' => 'File', 'path' => $logPath]]], 'log');

        $cacheConfig = ['type' => 'File', 'path' => $cachePath];
        $app->config->set(['default' => 'file', 'stores' => ['file' => $cacheConfig, 'config' => $cacheConfig]], 'cache');

        (new \think\service\ModelService($app))->boot();
        require_once $serverRoot . '/app/common.php';

        return $instance;
    }

    /**
     * 幂等拆除：DROP 临时库并递归清理本次临时 log / cache 目录。
     */
    public function teardown(): void
    {
        if ($this->tornDown) {
            return;
        }
        $this->tornDown = true;

        self::assertSafeDatabaseName($this->database);
        try {
            $this->pdo->exec('DROP DATABASE IF EXISTS `' . $this->database . '`');
        } catch (\Throwable $e) {
            fwrite(STDERR, '[WARN] 清理临时测试库失败：' . $this->database . ' —— ' . $e->getMessage() . "\n");
        }

        self::removeDirectory($this->logPath);
        self::removeDirectory($this->cachePath);
    }

    /**
     * 递归删除目录（仅用于本次临时 log / cache 目录）。
     */
    private static function removeDirectory(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
