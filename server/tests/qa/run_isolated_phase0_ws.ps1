param(
    [int]$HttpWorkers = 8,
    [int]$WsWorkers = 8,
    [int]$RedisPort = 16379,
    [int]$HttpBasePort = 18101,
    [int]$WsBasePort = 18201,
    [switch]$WeddingShow,
    [switch]$MultiGameOnly,
    [string]$ReportPath = ''
)

$ErrorActionPreference = 'Stop'
$repoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..\..\..')).Path
$serverRoot = Join-Path $repoRoot 'server'
$envPath = Join-Path $serverRoot '.env'
$phpPath = 'D:\phpstudy_pro\Extensions\php\php8.0.2nts\php.exe'
if (!(Test-Path -LiteralPath $phpPath)) {
    $phpPath = (Get-Command php -ErrorAction Stop).Source
}
$nodePath = (Get-Command node -ErrorAction Stop).Source
$timestamp = Get-Date -Format 'yyyyMMddHHmmss'
$testDb = "wedding_shake_phase0_ws_${timestamp}_test"
$markerTable = "phase0_ws_owner_$timestamp"
$redisDir = Join-Path $env:TEMP ("phase0_ws_redis_" + [guid]::NewGuid().ToString('N'))
$redisExe = Join-Path $redisDir 'redis-server.exe'
$redisProc = $null
$httpProcs = @()
$wsProcs = @()
$dbCreated = $false

$dbUser = 'root'
$dbPass = ''
foreach ($line in Get-Content -LiteralPath $envPath) {
    if ($line -match '^\s*USERNAME\s*=\s*(.*)$') { $dbUser = $Matches[1].Trim().Trim('"').Trim("'") }
    if ($line -match '^\s*PASSWORD\s*=\s*(.*)$') { $dbPass = $Matches[1].Trim().Trim('"').Trim("'") }
}

if ($ReportPath -eq '') {
    $reportDir = Join-Path $env:USERPROFILE '.gemini\antigravity\brain\6d0e34fb-8395-470c-ba3e-f72e2626026c\scratch'
    $ReportPath = Join-Path $reportDir "phase0_ws_v1_${timestamp}_raw.json"
}
New-Item -ItemType Directory -Force -Path (Split-Path -Parent $ReportPath) | Out-Null

try {
    $env:PHASE0_SETUP_DB = $testDb
    $env:PHASE0_SETUP_MARKER = $markerTable
    $env:PHASE0_SETUP_USER = $dbUser
    $env:PHASE0_SETUP_PASS = $dbPass
    $setupPhp = @'
<?php
$name = getenv('PHASE0_SETUP_DB') ?: '';
if (!preg_match('/^wedding_shake_phase0_ws_[0-9]{14}_test$/', $name)) { exit(2); }
$marker = getenv('PHASE0_SETUP_MARKER') ?: '';
$pdo = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', getenv('PHASE0_SETUP_USER') ?: 'root', getenv('PHASE0_SETUP_PASS') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');
$pdo->exec('CREATE TABLE `' . $name . '`.`' . $marker . '` (`id` int NOT NULL PRIMARY KEY) ENGINE=InnoDB');
echo "OK_DB\n";
'@
    $out = $setupPhp | & $phpPath
    if ($LASTEXITCODE -ne 0 -or ($out -join '') -notmatch 'OK_DB') { throw '创建隔离测试库失败' }
    $dbCreated = $true

    New-Item -ItemType Directory -Path $redisDir | Out-Null
    $redisZip = Join-Path $redisDir 'redis.zip'
    Invoke-WebRequest -Uri 'https://github.com/tporadowski/redis/releases/download/v5.0.14.1/Redis-x64-5.0.14.1.zip' -OutFile $redisZip -TimeoutSec 60 -UseBasicParsing
    Expand-Archive -LiteralPath $redisZip -DestinationPath $redisDir -Force
    $redisProc = Start-Process -FilePath $redisExe -ArgumentList ("--port $RedisPort --bind 127.0.0.1 --save `"`" --appendonly no") -WorkingDirectory $redisDir -PassThru -WindowStyle Hidden
    $ready = $false
    for ($i = 0; $i -lt 40; $i++) {
        $ping = & (Join-Path $redisDir 'redis-cli.exe') -h 127.0.0.1 -p $RedisPort ping 2>$null
        if ($LASTEXITCODE -eq 0 -and $ping -match 'PONG') { $ready = $true; break }
        Start-Sleep -Milliseconds 200
    }
    if (!$ready) { throw '隔离 Redis 未就绪' }

    $env:PHASE0_TEST_DB = $testDb
    $env:PHASE0_REDIS_HOST = '127.0.0.1'
    $env:PHASE0_REDIS_PORT = "$RedisPort"
    $env:PHASE0_DB_HOST = '127.0.0.1'
    $env:PHASE0_DB_PORT = '3306'
    $env:PHASE0_DB_USER = $dbUser
    $env:PHASE0_DB_PASS = $dbPass
    $env:PHASE0_WS_TICKET_SECRET = 'wedding_shake_phase0_ws_secret_key_2026'

    if ($MultiGameOnly) {
        if ($redisProc.HasExited) { throw '临时缓存启动失败' }
        $owner = & (Join-Path $redisDir 'redis-cli.exe') -h 127.0.0.1 -p $RedisPort SET qa:show:owner $testDb NX EX 300
        if ($owner -ne 'OK') { throw '无法确认临时缓存归属' }
        $multiGame = Join-Path $serverRoot 'tests\unit\WeddingInteractMultiGameTest.php'
        & $phpPath -d extension=php_redis.dll $multiGame --isolated-redis
        if ($LASTEXITCODE -ne 0) { throw '多游戏缓存验证失败' }
        return
    }

    $routerPath = Join-Path $serverRoot 'tests\qa\phase0_http\router.php'
    $httpUrls = @()
    for ($i = 0; $i -lt $HttpWorkers; $i++) {
        $p = $HttpBasePort + $i
        $httpUrls += "http://127.0.0.1:$p"
        $httpProcs += Start-Process -FilePath $phpPath -ArgumentList "-d extension=php_redis.dll -S 127.0.0.1:$p `"$routerPath`"" -WorkingDirectory $repoRoot -PassThru -WindowStyle Hidden
    }

    $wsGatewayPath = Join-Path $serverRoot 'tests\qa\phase0_ws\ws_gateway.php'
    $wsUrls = @()
    for ($i = 0; $i -lt $WsWorkers; $i++) {
        $p = $WsBasePort + $i
        $wsUrls += "ws://127.0.0.1:$p"
        $env:PHASE0_WS_PORT = "$p"
        $wsProcs += Start-Process -FilePath $phpPath -ArgumentList "-d extension=php_redis.dll `"$wsGatewayPath`"" -WorkingDirectory $repoRoot -PassThru -WindowStyle Hidden
    }

    $env:PHASE0_HTTP_URLS = $httpUrls -join ','
    $env:PHASE0_WS_URLS = $wsUrls -join ','

    Start-Sleep -Milliseconds 1500
    foreach ($proc in ($httpProcs + $wsProcs)) {
        if ($proc.HasExited) { throw 'Worker 进程提前退出' }
    }

    $driverPath = Join-Path $serverRoot 'tests\qa\phase0_ws\ws_load_driver.mjs'
    Write-Output "=== Phase 0 方案 A Workerman WS 隔离压测 (HTTP=$HttpWorkers, WS=$WsWorkers, Redis=$RedisPort) ==="
    & $nodePath $driverPath "--out=$ReportPath" "--wedding-show=$WeddingShow"
    if ($LASTEXITCODE -ne 0) { throw "WS 压测或自动门禁失败，退出码 $LASTEXITCODE" }
}
finally {
    foreach ($proc in ($wsProcs + $httpProcs)) {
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
$marker = getenv('PHASE0_SETUP_MARKER') ?: '';
if (!preg_match('/^wedding_shake_phase0_ws_[0-9]{14}_test$/', $name)) { exit(2); }
$pdo = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', getenv('PHASE0_SETUP_USER') ?: 'root', getenv('PHASE0_SETUP_PASS') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if (!$pdo->query("SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = " . $pdo->quote($name) . " AND TABLE_NAME = " . $pdo->quote($marker))->fetchColumn()) { exit(3); }
$pdo->exec('DROP DATABASE `' . $name . '`');
echo "CLEANED_DB\n";
'@
        $cleanupPhp | & $phpPath | Out-Null
    }
    if (Test-Path -LiteralPath $redisDir) {
        $resolvedRedis = (Resolve-Path -LiteralPath $redisDir).ProviderPath
        if ((Split-Path -Parent $resolvedRedis) -ne (Resolve-Path -LiteralPath $env:TEMP).ProviderPath -or
            (Split-Path -Leaf $resolvedRedis) -notmatch '^phase0_ws_redis_[a-f0-9]{32}$' -or
            ((Get-Item -LiteralPath $resolvedRedis).Attributes -band [IO.FileAttributes]::ReparsePoint)) {
            throw '隔离缓存清理路径异常'
        }
        Remove-Item -LiteralPath $resolvedRedis -Recurse -Force
    }
}
