param(
    [ValidateSet('local', 'full30s')]
    [string]$Profile = 'local',
    [int]$WorkerCount = 16,
    [int]$RedisPort = 16379,
    [int]$BasePort = 18101,
    [string]$ReportPath = ''
)

$ErrorActionPreference = 'Stop'
$repoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..\..\..')).Path
$serverRoot = Join-Path $repoRoot 'server'
$envPath = Join-Path $serverRoot '.env'
$phpPath = (Get-Command php -ErrorAction Stop).Source
$nodePath = (Get-Command node -ErrorAction Stop).Source
$timestamp = Get-Date -Format 'yyyyMMddHHmmss'
$testDb = "wedding_shake_phase0_${timestamp}_test"
$markerTable = "phase0_owner_$timestamp"
$redisDir = Join-Path $env:TEMP ("phase0_redis_" + [guid]::NewGuid().ToString('N'))
$redisExe = Join-Path $redisDir 'redis-server.exe'
$redisProc = $null
$workerProcs = @()
$dbCreated = $false

if ($WorkerCount -lt 1 -or $WorkerCount -gt 32) { throw 'WorkerCount 必须在 1 到 32 之间。' }
if ($RedisPort -lt 1024 -or $RedisPort -gt 65535) { throw 'RedisPort 超出有效范围。' }
if ($BasePort -lt 1024 -or ($BasePort + $WorkerCount - 1) -gt 65535) { throw 'BasePort 范围无效。' }
if (!(Test-Path -LiteralPath $envPath)) { throw '找不到 server/.env，无法读取本地隔离测试数据库凭据。' }

$dbUser = 'root'
$dbPass = ''
foreach ($line in Get-Content -LiteralPath $envPath) {
    if ($line -match '^\s*USERNAME\s*=\s*(.*)$') { $dbUser = $Matches[1].Trim().Trim('"').Trim("'") }
    if ($line -match '^\s*PASSWORD\s*=\s*(.*)$') { $dbPass = $Matches[1].Trim().Trim('"').Trim("'") }
}

$portsToCheck = @($RedisPort) + @(0..($WorkerCount - 1) | ForEach-Object { $BasePort + $_ })
foreach ($port in $portsToCheck) {
    if (Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue) {
        throw "测试端口 $port 已被占用，本次未启动任何进程。"
    }
}

if ($ReportPath -eq '') {
    $reportDir = Join-Path $env:USERPROFILE '.gemini\antigravity\brain\6d0e34fb-8395-470c-ba3e-f72e2626026c\scratch'
    $ReportPath = Join-Path $reportDir "phase0_http_${Profile}_${timestamp}_raw.json"
}
$reportDir = Split-Path -Parent $ReportPath
New-Item -ItemType Directory -Force -Path $reportDir | Out-Null

try {
    $env:PHASE0_SETUP_DB = $testDb
    $env:PHASE0_SETUP_MARKER = $markerTable
    $env:PHASE0_SETUP_USER = $dbUser
    $env:PHASE0_SETUP_PASS = $dbPass
    $setupPhp = @'
<?php
$name = getenv('PHASE0_SETUP_DB') ?: '';
if (!preg_match('/^wedding_shake_phase0_[0-9]{14}_test$/', $name)) { fwrite(STDERR, "拒绝使用非隔离测试库名。\n"); exit(2); }
$marker = getenv('PHASE0_SETUP_MARKER') ?: '';
if (!preg_match('/^phase0_owner_[0-9]{14}$/', $marker)) { fwrite(STDERR, "拒绝使用无效测试标记。\n"); exit(2); }
$pdo = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', getenv('PHASE0_SETUP_USER') ?: 'root', getenv('PHASE0_SETUP_PASS') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$q = $pdo->prepare('SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ?');
$q->execute([$name]);
if ($q->fetchColumn()) { fwrite(STDERR, "隔离测试库已存在，拒绝覆盖。\n"); exit(3); }
try {
    $pdo->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');
    $pdo->exec('CREATE TABLE `' . $name . '`.`' . $marker . '` (`id` int NOT NULL PRIMARY KEY) ENGINE=InnoDB');
    echo "ISOLATED_TEST_DB_CREATED\n";
} catch (Throwable $e) {
    $check = $pdo->prepare('SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ?');
    $check->execute([$name]);
    if ($check->fetchColumn()) $pdo->exec('DROP DATABASE `' . $name . '`');
    fwrite(STDERR, "创建隔离测试库失败，已尝试回收本次资源。\n");
    exit(4);
}
'@
    $setupOutput = $setupPhp | & $phpPath
    $setupText = $setupOutput -join [Environment]::NewLine
    if ($LASTEXITCODE -ne 0 -or $setupText -notmatch 'ISOLATED_TEST_DB_CREATED') { throw '创建唯一隔离测试库失败。' }
    $dbCreated = $true
    Write-Output "测试库已创建：$testDb"

    New-Item -ItemType Directory -Path $redisDir | Out-Null
    $redisZip = Join-Path $redisDir 'redis.zip'
    Invoke-WebRequest -Uri 'https://github.com/tporadowski/redis/releases/download/v5.0.14.1/Redis-x64-5.0.14.1.zip' -OutFile $redisZip -TimeoutSec 60 -UseBasicParsing
    Expand-Archive -LiteralPath $redisZip -DestinationPath $redisDir -Force
    if (!(Test-Path -LiteralPath $redisExe)) { throw '隔离 Redis 可执行文件未找到。' }

    $redisArgs = '--port {0} --bind 127.0.0.1 --save "" --appendonly no' -f $RedisPort
    $redisProc = Start-Process -FilePath $redisExe -ArgumentList $redisArgs -WorkingDirectory $redisDir -PassThru -WindowStyle Hidden
    $redisReady = $false
    for ($i = 0; $i -lt 40; $i++) {
        if ($redisProc.HasExited) { throw '隔离 Redis 进程提前退出。' }
        $redisCli = Join-Path $redisDir 'redis-cli.exe'
        $ping = & $redisCli -h 127.0.0.1 -p $RedisPort ping 2>$null
        if ($LASTEXITCODE -eq 0 -and $ping -match 'PONG') { $redisReady = $true; break }
        Start-Sleep -Milliseconds 250
    }
    if (!$redisReady) { throw '隔离 Redis 未能就绪。' }

    $benchPath = Join-Path $serverRoot 'tests\qa\wedding_shake_phase0_bench.php'
    Write-Output "=== 真实 Redis Lua 基准，端口 $RedisPort ==="
    & $phpPath -d extension=php_redis.dll $benchPath --mode=redis "--redis-host=127.0.0.1" "--redis-port=$RedisPort"
    if ($LASTEXITCODE -ne 0) { throw '真实 Redis Lua 基准失败。' }

    $env:PHASE0_TEST_DB = $testDb
    $env:PHASE0_REDIS_HOST = '127.0.0.1'
    $env:PHASE0_REDIS_PORT = "$RedisPort"
    $env:PHASE0_DB_HOST = '127.0.0.1'
    $env:PHASE0_DB_PORT = '3306'
    $env:PHASE0_DB_USER = $dbUser
    $env:PHASE0_DB_PASS = $dbPass

    $routerPath = Join-Path $serverRoot 'tests\qa\phase0_http\router.php'
    $workerUrls = @()
    for ($i = 0; $i -lt $WorkerCount; $i++) {
        $port = $BasePort + $i
        $workerUrls += "http://127.0.0.1:$port"
        $workerArgs = "-d extension=php_redis.dll -S 127.0.0.1:$port `"$routerPath`""
        $workerProcs += Start-Process -FilePath $phpPath -ArgumentList $workerArgs -WorkingDirectory $repoRoot -PassThru -WindowStyle Hidden
    }
    $env:PHASE0_WORKER_URLS = $workerUrls -join ','
    Start-Sleep -Milliseconds 1200
    foreach ($proc in $workerProcs) { if ($proc.HasExited) { throw 'PHP HTTP Worker 提前退出。' } }

    $driverPath = Join-Path $serverRoot 'tests\qa\phase0_http\load_driver.mjs'
    Write-Output "=== Phase 0 HTTP 隔离压测，配置 $Profile，Workers $WorkerCount ==="
    Write-Output "原始 JSON：$ReportPath"
    & $nodePath $driverPath "--profile=$Profile" "--out=$ReportPath"
    $driverExitCode = $LASTEXITCODE
    if ($driverExitCode -ne 0) { throw "HTTP 压测或自动门禁失败，退出码 $driverExitCode。原始 JSON 已保留。" }
}
finally {
    foreach ($proc in $workerProcs) {
        if ($proc -and !$proc.HasExited) { Stop-Process -Id $proc.Id -Force -ErrorAction SilentlyContinue }
    }
    if ($redisProc -and !$redisProc.HasExited) { Stop-Process -Id $redisProc.Id -Force -ErrorAction SilentlyContinue }

    if ($dbCreated) {
        $env:PHASE0_SETUP_DB = $testDb
        $env:PHASE0_SETUP_MARKER = $markerTable
        $env:PHASE0_SETUP_USER = $dbUser
        $env:PHASE0_SETUP_PASS = $dbPass
        $cleanupPhp = @'
<?php
$name = getenv('PHASE0_SETUP_DB') ?: '';
if (!preg_match('/^wedding_shake_phase0_[0-9]{14}_test$/', $name)) { fwrite(STDERR, "拒绝清理非隔离测试库。\n"); exit(2); }
$marker = getenv('PHASE0_SETUP_MARKER') ?: '';
if (!preg_match('/^phase0_owner_[0-9]{14}$/', $marker)) { fwrite(STDERR, "拒绝清理无标记的数据库。\n"); exit(2); }
$pdo = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', getenv('PHASE0_SETUP_USER') ?: 'root', getenv('PHASE0_SETUP_PASS') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if (!$pdo->query("SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = " . $pdo->quote($name) . " AND TABLE_NAME = " . $pdo->quote($marker))->fetchColumn()) { fwrite(STDERR, "隔离测试库所有权标记缺失，拒绝删除。\n"); exit(3); }
$pdo->exec('DROP DATABASE `' . $name . '`');
echo "ISOLATED_TEST_DB_REMOVED\n";
'@
        $cleanupOutput = $cleanupPhp | & $phpPath
        $cleanupText = $cleanupOutput -join [Environment]::NewLine
        if ($LASTEXITCODE -eq 0 -and $cleanupText -match 'ISOLATED_TEST_DB_REMOVED') {
            Write-Output "已清理隔离测试库：$testDb"
        }
        else {
            Write-Warning "隔离测试库未能自动清理：$testDb"
        }
    }

    $resolvedTemp = [IO.Path]::GetFullPath($env:TEMP).TrimEnd('\') + '\'
    $resolvedRedisDir = [IO.Path]::GetFullPath($redisDir)
    if ($resolvedRedisDir.StartsWith($resolvedTemp, [StringComparison]::OrdinalIgnoreCase) -and (Test-Path -LiteralPath $resolvedRedisDir)) {
        Remove-Item -LiteralPath $resolvedRedisDir -Recurse -Force
        Write-Output '已清理本次下载的 Redis 文件和配置。'
    }
}
