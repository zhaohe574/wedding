<?php
declare(strict_types=1);

namespace app\common\service\interact;

use app\common\model\ContentMediaCheckTask;
use app\common\model\order\Order;
use app\common\model\order\OrderItem;
use app\common\model\staff\Staff;
use app\common\model\user\User;
use app\common\model\user\UserAuth;
use app\common\model\wedding\OrderWeddingInteractBlessing;
use app\common\model\wedding\OrderWeddingInteractConfig;
use app\common\model\wedding\OrderWeddingInteractFunnel;
use app\common\model\wedding\OrderWeddingInteractGuest;
use app\common\model\wedding\OrderWeddingInteractRecord;
use app\common\model\wedding\OrderWeddingInteractRound;
use app\common\model\wedding\OrderWeddingWorkspace;
use app\common\service\ConfigService;
use app\common\service\FileService;
use app\common\service\MediaCheckService;
use app\common\service\WeddingAccessService;
use app\common\service\WeddingWorkspaceAccessService;
use app\common\service\WechatSecurityService;
use app\common\service\interact\games\BlessingWallGameHandler;
use app\common\service\interact\games\HeartbeatStopGameHandler;
use app\common\service\interact\games\LuckyDrawGameHandler;
use app\common\service\interact\games\RedPacketRainGameHandler;
use app\common\service\interact\games\RpsKnockoutGameHandler;
use app\common\service\interact\ws\ShakeRoomPubSub;
use app\common\service\interact\ws\ShakeTicketSigner;
use app\common\service\wechat\WeChatConfigService;
use app\common\service\wechat\WeChatMnpService;
use think\facade\Db;
use think\file\UploadedFile;

/**
 * 婚礼现场互动「摇一摇 + 多屏投屏」核心业务编排服务（Phase 1 生产实现 · 方案 A）。
 *
 * 100% 复用 Phase 0 验证通过的 WeddingShakeEngine / RedisShakeStore / ProductionShakeRoundRepository，
 * 每次状态跃迁自动向 Redis Pub/Sub 广播事件，由独立 Workerman WS 网关毫秒级推送至全房间手机与大屏。
 */
class WeddingInteractService
{
    private const ACTIVE_PHASES = ['initializing', 'preparing', 'countdown', 'running', 'draining', 'settling'];
    private const GLOBAL_DEFAULT_MAX_ACTIVE = 1500;
    private const AVATAR_TTL_DAYS = 30;
    private const FUNNEL_WINDOW_SECONDS = 30 * 86400;
    public const AUTO_CLOSE_NEXT_DAY_HOUR = 4;
    public const AUTO_CLOSE_REOPEN_GRACE_SECONDS = 12 * 3600;
    public const PUBLIC_FUNNEL_EVENTS = ['card_click', 'staff_view', 'schedule_query'];
    private const ALL_FUNNEL_EVENTS = ['scan', 'joined', 'played', 'card_click', 'staff_view', 'schedule_query', 'registered'];

    /** @var callable|null 测试注入自定义运行时工厂 */
    private static $runtimeFactoryOverride = null;
    private static bool $gamesBootstrapped = false;
    /** @var array<string,bool> 按数据库连接+库名+前缀缓存表/列存在性，确保兼容未跑多游戏迁移的旧库 */
    private static array $schemaCache = [];

    public static function bootstrapGames(): void
    {
        if (self::$gamesBootstrapped) {
            return;
        }
        InteractGameRegistry::registerHandler(new LuckyDrawGameHandler());
        InteractGameRegistry::registerHandler(new RedPacketRainGameHandler());
        InteractGameRegistry::registerHandler(new HeartbeatStopGameHandler());
        InteractGameRegistry::registerHandler(new RpsKnockoutGameHandler());
        InteractGameRegistry::registerHandler(new BlessingWallGameHandler());
        InteractGameRegistry::registerHandler(new games\LightTogetherGameHandler());
        self::$gamesBootstrapped = true;
    }

    private static function hasSchemaTable(string $table): bool
    {
        $conn = Db::connect();
        $dbName = (string)($conn->getConfig('database') ?? '');
        $prefix = (string)($conn->getConfig('prefix') ?? '');
        $key = 'tbl|' . $dbName . '|' . $prefix . '|' . $table;
        if (array_key_exists($key, self::$schemaCache)) {
            return self::$schemaCache[$key];
        }
        $fullTable = $prefix . $table;
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $fullTable)) {
            self::$schemaCache[$key] = false;
            return false;
        }
        try {
            $rows = $conn->query(
                'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1',
                [$fullTable]
            );
            $exists = is_array($rows) && !empty($rows);
        } catch (\Throwable $e) {
            $exists = false;
        }
        self::$schemaCache[$key] = $exists;
        return $exists;
    }

    private static function hasSchemaColumn(string $table, string $column): bool
    {
        $conn = Db::connect();
        $dbName = (string)($conn->getConfig('database') ?? '');
        $prefix = (string)($conn->getConfig('prefix') ?? '');
        $key = 'col|' . $dbName . '|' . $prefix . '|' . $table . '|' . $column;
        if (array_key_exists($key, self::$schemaCache)) {
            return self::$schemaCache[$key];
        }
        $fullTable = $prefix . $table;
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $fullTable)) {
            self::$schemaCache[$key] = false;
            return false;
        }
        try {
            $rows = $conn->query(
                'SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? LIMIT 1',
                [$fullTable, $column]
            );
            $exists = is_array($rows) && !empty($rows);
        } catch (\Throwable $e) {
            $exists = false;
        }
        self::$schemaCache[$key] = $exists;
        return $exists;
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,mixed>|null $overrideConfig
     * @return array<string,mixed>
     */
    private static function formatRoundRow(array $row, ?string $overrideGameType = null, ?array $overrideConfig = null): array
    {
        $gameType = InteractGameRegistry::normalizeGameType($overrideGameType ?? ($row['game_type'] ?? InteractGameRegistry::GAME_SHAKE));
        $gameConfig = $overrideConfig !== null
            ? InteractGameRegistry::normalizeGameConfig($gameType, $overrideConfig)
            : InteractGameRegistry::decodeRoundConfig($gameType, $row['game_config_json'] ?? ($row['game_config'] ?? null));
        // 轮次列表仅展示配置和统计。原始快照包含未开启的盲盒及内部身份。
        unset($row['top_snapshot_json'], $row['top_snapshot'], $row['tie_break_json']);
        $row['game_type'] = $gameType;
        $row['game_config'] = $gameConfig;
        $row['is_untimed'] = InteractGameRegistry::isUntimed($gameType) ? 1 : 0;
        return $row;
    }

    public static function setRuntimeFactoryOverride(?callable $factory): void
    {
        self::$runtimeFactoryOverride = $factory;
    }

    /**
     * @return array{host:string,port:int,password:string,db:int}
     */
    public static function getRedisConfig(): array
    {
        $storeCfg = (array)config('cache.stores.redis', []);
        $host = trim((string)(getenv('INTERACT_REDIS_HOST') ?: ($storeCfg['host'] ?? '127.0.0.1')));
        if ($host === '' || $host === 'like-redis') {
            $host = '127.0.0.1';
        }
        $port = (int)(getenv('INTERACT_REDIS_PORT') ?: ($storeCfg['port'] ?? 6379));
        $pass = (string)(getenv('INTERACT_REDIS_PASS') ?: ($storeCfg['password'] ?? ''));
        $db = (int)(getenv('INTERACT_REDIS_DB') ?: ($storeCfg['select'] ?? 0));
        return [
            'host' => $host,
            'port' => $port > 0 ? $port : 6379,
            'password' => $pass,
            'db' => max(0, $db),
        ];
    }

    public static function createRedisConnection(): \Redis
    {
        if (!class_exists(\Redis::class)) {
            throw new \RuntimeException('服务器未启用 phpredis 扩展');
        }
        $cfg = self::getRedisConfig();
        $redis = new \Redis();
        $redis->connect($cfg['host'], $cfg['port'], 2.0);
        if ($cfg['password'] !== '') {
            $redis->auth($cfg['password']);
        }
        if ($cfg['db'] > 0) {
            $redis->select($cfg['db']);
        }
        return $redis;
    }

    public static function getTicketSecret(): string
    {
        $envSecret = trim((string)(getenv('INTERACT_WS_TICKET_SECRET') ?: ''));
        if (strlen($envSecret) >= 16) {
            return $envSecret;
        }
        try {
            $cfgSecret = trim((string)ConfigService::get('interact', 'ws_ticket_secret', ''));
            if (strlen($cfgSecret) >= 16) {
                return $cfgSecret;
            }
        } catch (\Throwable $e) {
            // 配置缓存不可用时安全回退确定性密钥
        }
        // 使用环境唯一密钥确定性派生，保证 PHP-FPM 与 Workerman 进程零配置即可共享同一验签密钥
        $seed = (string)config('project.unique_identification', 'gelinshe')
            . '|' . (string)config('database.connections.mysql.database', 'gelinshe')
            . '|wedding_interact_ws_v3';
        return hash('sha256', $seed);
    }

    public static function getWsPublicUrl(): string
    {
        $envUrl = trim((string)(getenv('INTERACT_WS_PUBLIC_URL') ?: ''));
        if ($envUrl !== '') {
            return $envUrl;
        }
        try {
            $cfgUrl = trim((string)ConfigService::get('interact', 'ws_public_url', ''));
            if ($cfgUrl !== '') {
                return $cfgUrl;
            }
        } catch (\Throwable $e) {
        }
        return 'wss://www.gelinshe.com/ws/interact';
    }

    public static function getTicketSigner(): ShakeTicketSigner
    {
        return new ShakeTicketSigner(self::getTicketSecret());
    }

    public static function publicGuestKey(int $configId, bool $isRehearsal, string $openid): string
    {
        return self::getTicketSigner()->publicGuestKey($configId, $isRehearsal, $openid);
    }

    /**
     * @return array{redis:?\Redis,store:ShakeStoreInterface,repo:ProductionShakeRoundRepository,engine:WeddingShakeEngine}
     */
    public static function buildRuntime(?string $connection = null): array
    {
        if (self::$runtimeFactoryOverride !== null) {
            return (self::$runtimeFactoryOverride)($connection);
        }
        $redis = self::createRedisConnection();
        $store = new RedisShakeStore($redis);
        $repo = new ProductionShakeRoundRepository($connection);
        $engine = new WeddingShakeEngine($store, $repo);
        return ['redis' => $redis, 'store' => $store, 'repo' => $repo, 'engine' => $engine];
    }

    public static function nowMs(): int
    {
        return (int)round(microtime(true) * 1000);
    }

    // ------------------------------------------------------------------
    // 1. 房间解析、V11 多订单婚礼聚合与自动初始化
    // ------------------------------------------------------------------

    public static function resolveOrCreateConfigByOrderId(int $orderId): OrderWeddingInteractConfig
    {
        if ($orderId <= 0) {
            throw new \RuntimeException('无效的订单 ID');
        }
        $workspace = OrderWeddingWorkspace::where('order_id', $orderId)->find();
        if (!$workspace) {
            throw new \RuntimeException('该订单尚未生成婚礼协同主舱，请先初始化婚礼工作台');
        }
        return self::resolveOrCreateConfigByWorkspace($workspace);
    }

    public static function resolveOrCreateConfigByWorkspace(OrderWeddingWorkspace $workspace): OrderWeddingInteractConfig
    {
        $workspaceId = (int)$workspace->id;
        $orderId = (int)$workspace->order_id;
        $weddingId = self::resolveOrderWeddingId($orderId, $workspace);

        // V11 多订单婚礼聚合：同一婚礼下多个订单自动共享唯一互动房间
        if ($weddingId > 0) {
            $byWedding = OrderWeddingInteractConfig::where('active_wedding_id', $weddingId)->find();
            if ($byWedding) {
                return $byWedding;
            }
        }

        $byWs = OrderWeddingInteractConfig::where('workspace_id', $workspaceId)->find();
        if ($byWs) {
            if ($weddingId > 0 && (int)$byWs->wedding_id === 0) {
                try {
                    $byWs->wedding_id = $weddingId;
                    $byWs->active_wedding_id = $weddingId;
                    $byWs->update_time = time();
                    $byWs->save();
                } catch (\Throwable $e) {
                    // 并发合并已被另一订单占用时，回查权威房
                    $existing = OrderWeddingInteractConfig::where('active_wedding_id', $weddingId)->find();
                    if ($existing) {
                        return $existing;
                    }
                }
            }
            return $byWs;
        }

        $now = time();
        $secret = bin2hex(random_bytes(16));
        try {
            $config = OrderWeddingInteractConfig::create([
                'wedding_id' => $weddingId,
                'active_wedding_id' => $weddingId > 0 ? $weddingId : null,
                'workspace_id' => $workspaceId,
                'order_id' => $orderId,
                'game_type' => 'shake',
                'enabled' => 1,
                'skin_theme' => OrderWeddingInteractConfig::SKIN_RED_GOLD,
                'led_safe_margin_pct' => 3,
                'join_mode' => OrderWeddingInteractConfig::JOIN_PROFILE_FIRST,
                'max_players' => 500,
                'screen_secret' => $secret,
                'current_mode' => OrderWeddingInteractConfig::MODE_LIVE,
                'live_screen_scene' => 'welcome',
                'live_status' => 'waiting',
                'live_state_rev' => 1,
                'rehearsal_screen_scene' => 'welcome',
                'rehearsal_status' => 'waiting',
                'rehearsal_state_rev' => 1,
                'create_time' => $now,
                'update_time' => $now,
            ]);
            self::seedDefaultRounds((int)$config->id, false);
            self::seedDefaultRounds((int)$config->id, true);
            return $config;
        } catch (\Throwable $e) {
            if ($weddingId > 0) {
                $existing = OrderWeddingInteractConfig::where('active_wedding_id', $weddingId)->find();
                if ($existing) {
                    return $existing;
                }
            }
            $existing = OrderWeddingInteractConfig::where('workspace_id', $workspaceId)->find();
            if ($existing) {
                return $existing;
            }
            throw $e;
        }
    }

    /**
     * 兼容当前无 wedding_id 列的存量 la_order 表与 V11 多订单聚合表（la_wedding_order / workspace.wedding_id）。
     */
    private static function resolveOrderWeddingId(int $orderId, ?OrderWeddingWorkspace $workspace = null): int
    {
        if ($orderId <= 0) {
            return 0;
        }
        try {
            $linkedWeddingId = (int)(Db::name('wedding_order')
                ->where('order_id', $orderId)
                ->where('link_status', 1)
                ->value('wedding_id') ?: 0);
            if ($linkedWeddingId > 0) {
                return $linkedWeddingId;
            }
        } catch (\Throwable $e) {
            // 隔离测试库或未建 la_wedding_order 时安全降级
        }
        if ($workspace !== null) {
            try {
                $wsWeddingId = (int)($workspace->wedding_id ?? 0);
                if ($wsWeddingId > 0) {
                    return $wsWeddingId;
                }
            } catch (\Throwable $e) {
            }
        }
        try {
            $order = Order::where('id', $orderId)->find();
            if (!$order) {
                return 0;
            }
            $arr = $order->toArray();
            return isset($arr['wedding_id']) ? max(0, (int)$arr['wedding_id']) : 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public static function resolveConfigByPadCode(string $padCode, ?string $clientIp = null): array
    {
        $workspace = WeddingWorkspaceAccessService::resolveWorkspaceByPadCode($padCode, $clientIp);
        $config = self::resolveOrCreateConfigByWorkspace($workspace);
        return ['workspace' => $workspace, 'config' => $config];
    }

    /**
     * 签发多屏只读投屏令牌（main=主屏唯一出声 / mirror=镜像静音 / qr=后排超大扫码静音）。
     */
    public static function issueSlaveScreenToken(OrderWeddingInteractConfig $config, string $screenRole = 'mirror', int $ttlSec = 86400): string
    {
        if (!in_array($screenRole, ['main', 'mirror', 'qr'], true)) {
            $screenRole = 'mirror';
        }
        $secret = (string)$config->screen_secret;
        if ($secret === '') {
            $secret = bin2hex(random_bytes(16));
            $config->screen_secret = $secret;
            $config->update_time = time();
            $config->save();
        }
        $payload = [
            'cid' => (int)$config->id,
            'role' => $screenRole,
            'exp' => time() + max(300, $ttlSec),
        ];
        $enc = rtrim(strtr(base64_encode((string)json_encode($payload)), '+/', '-_'), '=');
        $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', $enc, $secret, true)), '+/', '-_'), '=');
        return $enc . '.' . $sig;
    }

    /**
     * @return array{config:OrderWeddingInteractConfig,screen_role:string}
     */
    public static function resolveConfigByScreenToken(string $token): array
    {
        $token = trim($token);
        if ($token === '' || substr_count($token, '.') !== 1) {
            throw new \RuntimeException('投屏链接无效或已失效');
        }
        [$enc, $sig] = explode('.', $token, 2);
        $pad = strlen($enc) % 4;
        $raw = base64_decode(strtr($pad > 0 ? $enc . str_repeat('=', 4 - $pad) : $enc, '-_', '+/'), true);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || empty($data['cid']) || empty($data['exp']) || (int)$data['exp'] < time()) {
            throw new \RuntimeException('投屏链接已过期，请在导播主控台重新复制');
        }
        $config = OrderWeddingInteractConfig::find((int)$data['cid']);
        if (!$config || (string)$config->screen_secret === '') {
            throw new \RuntimeException('互动房间不存在');
        }
        $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', $enc, (string)$config->screen_secret, true)), '+/', '-_'), '=');
        if (!hash_equals($expected, $sig)) {
            throw new \RuntimeException('投屏签名校验失败');
        }
        $role = in_array((string)($data['role'] ?? ''), ['main', 'mirror', 'qr'], true)
            ? (string)$data['role']
            : 'mirror';
        return ['config' => $config, 'screen_role' => $role];
    }

    private static function seedDefaultRounds(int $configId, bool $isRehearsal): void
    {
        $exists = OrderWeddingInteractRound::where('config_id', $configId)
            ->where('is_rehearsal', $isRehearsal ? 1 : 0)
            ->count();
        if ($exists > 0) {
            return;
        }
        $now = time();
        $defaults = $isRehearsal
            ? [
                ['round_no' => 1, 'title' => '彩排体验轮', 'duration_sec' => 15, 'winner_limit' => 3, 'prize_name' => '彩排测试奖'],
            ]
            : [
                ['round_no' => 1, 'title' => '第一轮 · 换敬酒服热身赛', 'duration_sec' => 30, 'winner_limit' => 6, 'prize_name' => '伴手礼一份'],
                ['round_no' => 2, 'title' => '第二轮 · 手速狂飙赛', 'duration_sec' => 30, 'winner_limit' => 6, 'prize_name' => '定制喜礼一份'],
                ['round_no' => 3, 'title' => '第三轮 · 终极锦鲤大奖', 'duration_sec' => 30, 'winner_limit' => 3, 'prize_name' => '神秘大奖'],
            ];
        $version = self::hasSchemaColumn('order_wedding_interact_round', 'game_config_json')
            ? ['game_config_json' => '{"rules_version":12}'] : [];
        foreach ($defaults as $item) {
            OrderWeddingInteractRound::create($version + [
                'config_id' => $configId,
                'is_rehearsal' => $isRehearsal ? 1 : 0,
                'round_no' => $item['round_no'],
                'title' => $item['title'],
                'duration_sec' => $item['duration_sec'],
                'winner_limit' => $item['winner_limit'],
                'allow_repeat_winner' => 0,
                'prize_name' => $item['prize_name'],
                'status' => 'waiting',
                'create_time' => $now,
                'update_time' => $now,
            ]);
        }
    }

    // ------------------------------------------------------------------
    // 2. 配置、轮次 CRUD 与双模式（正式 / 彩排）隔离
    // ------------------------------------------------------------------

    private static function formatConfigForResponse(OrderWeddingInteractConfig $config, bool $readOnly = false): array
    {
        $visual = self::getRoomVisualSettings((int)$config->id);
        $data = [
            'id' => (int)$config->id,
            'enabled' => (int)$config->enabled,
            'current_mode' => (string)$config->current_mode,
            'skin_theme' => (string)$config->skin_theme,
            'bg_image_url' => (string)$visual['bg_image_url'],
            'bg_opacity' => (int)$visual['bg_opacity'],
            'led_safe_margin_pct' => (int)$config->led_safe_margin_pct,
            'join_mode' => (string)$config->join_mode,
            'max_players' => (int)$config->max_players,
            'live_screen_scene' => (string)$config->live_screen_scene,
            'rehearsal_screen_scene' => (string)$config->rehearsal_screen_scene,
            'live_active_round_id' => (int)$config->live_active_round_id,
            'rehearsal_active_round_id' => (int)$config->rehearsal_active_round_id,
            'live_state_rev' => (int)$config->live_state_rev,
            'rehearsal_state_rev' => (int)$config->rehearsal_state_rev,
            'live_status' => (string)$config->live_status,
            'rehearsal_status' => (string)$config->rehearsal_status,
        ];
        if (!$readOnly) {
            $data['order_id'] = (int)$config->order_id;
            $data['workspace_id'] = (int)$config->workspace_id;
            $data['wedding_id'] = (int)$config->wedding_id;
            $data['create_time'] = (int)$config->create_time;
            $data['update_time'] = (int)$config->update_time;
        }
        return $data;
    }

    public static function getConfigDetail(int $configId, bool $includeScreenLinks = true): array
    {
        $config = OrderWeddingInteractConfig::find($configId);
        if (!$config) {
            throw new \RuntimeException('互动房间不存在');
        }
        $readOnly = !$includeScreenLinks;
        $liveRounds = array_map(
            static fn (array $r): array => self::formatRoundRow($r),
            OrderWeddingInteractRound::where('config_id', $configId)
                ->where('is_rehearsal', 0)
                ->order('round_no', 'asc')
                ->order('id', 'asc')
                ->select()
                ->toArray()
        );
        $rehearsalRounds = array_map(
            static fn (array $r): array => self::formatRoundRow($r),
            OrderWeddingInteractRound::where('config_id', $configId)
                ->where('is_rehearsal', 1)
                ->order('round_no', 'asc')
                ->order('id', 'asc')
                ->select()
                ->toArray()
        );

        if (!$readOnly) {
            $verified = OrderWeddingInteractRecord::where('config_id', $configId)
                ->where('is_winner', 1)->where('prize_status', 1)->group('round_id')
                ->field('round_id, COUNT(*) AS total')->select()->column('total', 'round_id');
            $counts = static fn ($row) => $row + ['verified_count' => (int)($verified[$row['id']] ?? 0)];
            $liveRounds = array_map($counts, $liveRounds);
            $rehearsalRounds = array_map($counts, $rehearsalRounds);
        }
        $guestCountLive = (int)OrderWeddingInteractGuest::where('config_id', $configId)->where('is_rehearsal', 0)->count();
        $guestCountRehearsal = (int)OrderWeddingInteractGuest::where('config_id', $configId)->where('is_rehearsal', 1)->count();

        $workspace = OrderWeddingWorkspace::find((int)$config->workspace_id);
        $order = Order::find((int)$config->order_id);
        if ($readOnly) {
            $workspaceSummary = [
                'groom_name' => $workspace ? (string)($workspace->groom_name ?? '') : '',
                'bride_name' => $workspace ? (string)($workspace->bride_name ?? '') : '',
                'service_date' => $order ? (string)($order->service_date ?? '') : '',
                'service_address' => $order ? (string)($order->service_address ?? '') : '',
            ];
        } else {
            $workspaceSummary = [
                'workspace_id' => (int)$config->workspace_id,
                'order_id' => (int)$config->order_id,
                'order_sn' => $order ? (string)($order->order_sn ?? '') : '',
                'groom_name' => $workspace ? (string)($workspace->groom_name ?? '') : '',
                'bride_name' => $workspace ? (string)($workspace->bride_name ?? '') : '',
                'service_date' => $order ? (string)($order->service_date ?? '') : '',
                'service_address' => $order ? (string)($order->service_address ?? '') : '',
                'pad_console_code' => $workspace ? (string)($workspace->pad_console_code ?? '') : '',
                'pad_console_expire_at' => $workspace ? (int)($workspace->pad_console_expire_at ?? 0) : 0,
                'pad_console_active' => $workspace
                    && trim((string)($workspace->pad_console_code ?? '')) !== ''
                    && (int)($workspace->pad_console_expire_at ?? 0) > time(),
            ];
        }

        $data = [
            'config' => self::formatConfigForResponse($config, $readOnly),
            'workspace_summary' => $workspaceSummary,
            'brand_showcase' => self::getBrandShowcase($configId, (int)$config->order_id),
            'ws_url' => self::getWsPublicUrl(),
            'live_rounds' => $liveRounds,
            'rehearsal_rounds' => $rehearsalRounds,
            'guest_count_live' => $guestCountLive,
            'guest_count_rehearsal' => $guestCountRehearsal,
            'global_max_active_players' => self::getGlobalMaxActivePlayers(),
            'guest_entry_page' => 'packages/pkg-wedding/pages/interact-shake/index',
            'guest_entry_scene' => 'c=' . $configId,
        ];

        if ($includeScreenLinks) {
            $data['slave_screen_tokens'] = [
                'main' => self::issueSlaveScreenToken($config, 'main'),
                'mirror' => self::issueSlaveScreenToken($config, 'mirror'),
                'qr' => self::issueSlaveScreenToken($config, 'qr'),
            ];
            $domain = self::resolvePublicDomain();
            $prefix = $domain !== '' ? $domain : '';
            $tokens = $data['slave_screen_tokens'];
            $data['screen_urls'] = [
                'console' => $prefix . '/pc/wedding-screen/?mode=console',
                'main' => $prefix . '/pc/wedding-screen/?screen_token=' . rawurlencode($tokens['main']),
                'mirror' => $prefix . '/pc/wedding-screen/?screen_token=' . rawurlencode($tokens['mirror']),
                'qr' => $prefix . '/pc/wedding-screen/?screen_token=' . rawurlencode($tokens['qr']),
            ];
            $isReh = (string)$config->current_mode === OrderWeddingInteractConfig::MODE_REHEARSAL;
            $data['screen_ws_ticket'] = self::getTicketSigner()->issue(
                $configId,
                $isReh,
                'screen_' . $configId . '_' . bin2hex(random_bytes(3)),
                'screen',
                12 * 3600 * 1000
            );
        }

        $curIsReh = (string)$config->current_mode === OrderWeddingInteractConfig::MODE_REHEARSAL;
        $curScene = $curIsReh
            ? (string)($config->rehearsal_screen_scene ?: 'welcome')
            : (string)($config->live_screen_scene ?: 'welcome');
        self::syncScreenSceneCache($configId, $curIsReh, $curScene);

        return $data;
    }

    public static function saveConfig(int $configId, array $input): array
    {
        $config = OrderWeddingInteractConfig::find($configId);
        if (!$config) {
            throw new \RuntimeException('互动房间不存在');
        }
        if (isset($input['enabled'])) {
            $nextEnabled = !empty($input['enabled']) ? 1 : 0;
            if ($nextEnabled === 0 && (
                in_array((string)$config->live_status, self::ACTIVE_PHASES, true)
                || in_array((string)$config->rehearsal_status, self::ACTIVE_PHASES, true)
            )) {
                throw new \RuntimeException('当前有轮次正在进行中，请先结束或作废后再关闭互动开关');
            }
            $config->enabled = $nextEnabled;
        }
        if (isset($input['skin_theme']) && in_array((string)$input['skin_theme'], OrderWeddingInteractConfig::ALLOWED_SKINS, true)) {
            $config->skin_theme = (string)$input['skin_theme'];
        }
        $visualPatch = [];
        if (array_key_exists('bg_image', $input)) {
            $rawBg = trim((string)$input['bg_image']);
            if ($rawBg === '') {
                $visualPatch['bg_image'] = '';
            }
        }
        if (array_key_exists('bg_opacity', $input)) {
            $visualPatch['bg_opacity'] = max(0, min(85, (int)$input['bg_opacity']));
        }
        if (!empty($visualPatch)) {
            self::saveRoomVisualSettings($configId, $visualPatch);
        }
        if (isset($input['led_safe_margin_pct'])) {
            $margin = (int)$input['led_safe_margin_pct'];
            $config->led_safe_margin_pct = in_array($margin, [0, 3, 5], true) ? $margin : 3;
        }
        if (isset($input['join_mode']) && in_array((string)$input['join_mode'], [
            OrderWeddingInteractConfig::JOIN_PROFILE_FIRST,
            OrderWeddingInteractConfig::JOIN_QUICK,
        ], true)) {
            $config->join_mode = (string)$input['join_mode'];
        }
        if (isset($input['max_players'])) {
            $config->max_players = max(10, min(2000, (int)$input['max_players']));
        }
        $sceneUpdated = false;
        $sceneUpdatedReh = false;
        $sceneUpdatedVal = '';
        if (isset($input['screen_scene']) && in_array((string)$input['screen_scene'], ['welcome', 'waiting', 'race', 'result'], true)) {
            $isReh = isset($input['is_rehearsal'])
                ? !empty($input['is_rehearsal'])
                : ((string)$config->current_mode === OrderWeddingInteractConfig::MODE_REHEARSAL);
            if ($isReh) {
                $config->rehearsal_screen_scene = (string)$input['screen_scene'];
            } else {
                $config->live_screen_scene = (string)$input['screen_scene'];
            }
            $sceneUpdated = true;
            $sceneUpdatedReh = $isReh;
            $sceneUpdatedVal = (string)$input['screen_scene'];
        }
        $config->update_time = time();
        $config->save();

        if ($sceneUpdated) {
            self::syncScreenSceneCache($configId, $sceneUpdatedReh, $sceneUpdatedVal);
        }

        $visual = self::getRoomVisualSettings($configId);
        foreach ([false, true] as $modeIsReh) {
            self::publishSafe($configId, $modeIsReh, 'config_updated', [
                'enabled' => (int)$config->enabled,
                'max_players' => (int)$config->max_players,
                'skin_theme' => (string)$config->skin_theme,
                'bg_image_url' => (string)$visual['bg_image_url'],
                'bg_opacity' => (int)$visual['bg_opacity'],
                'led_safe_margin_pct' => (int)$config->led_safe_margin_pct,
                'join_mode' => (string)$config->join_mode,
                'screen_scene' => $modeIsReh
                    ? (string)$config->rehearsal_screen_scene
                    : (string)$config->live_screen_scene,
            ]);
        }

        return self::formatConfigForResponse($config, false);
    }

    /**
     * 导播主控台自定义大屏背景图直传（jpg/png/webp，<=8MB，实时广播同步至全部主/副屏）。
     */
    public static function uploadScreenBackground(int $configId, UploadedFile $file): array
    {
        $config = OrderWeddingInteractConfig::find($configId);
        if (!$config) {
            throw new \RuntimeException('互动房间不存在');
        }

        $ext = strtolower((string)$file->getOriginalExtension());
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            throw new \RuntimeException('仅支持 JPG / PNG / WEBP 背景图片');
        }
        $size = (int)$file->getSize();
        if ($size <= 0 || $size > 8 * 1024 * 1024) {
            throw new \RuntimeException('背景图片请控制在 8MB 以内');
        }
        $mime = strtolower((string)$file->getOriginalMime());
        if ($mime !== '' && !in_array($mime, ['image/jpeg', 'image/jpg', 'image/png', 'image/webp'], true)) {
            throw new \RuntimeException('背景图片格式不合法');
        }
        $tmpPath = (string)$file->getPathname();
        if ($tmpPath === '' || !is_file($tmpPath) || @getimagesize($tmpPath) === false) {
            throw new \RuntimeException('上传文件不是有效的图片');
        }

        $dateDir = date('Ymd');
        $relDir = 'uploads/interact/backgrounds/' . $dateDir;
        $absDir = public_path() . $relDir;
        if (!is_dir($absDir) && !@mkdir($absDir, 0775, true) && !is_dir($absDir)) {
            throw new \RuntimeException('背景存储目录创建失败');
        }

        $fileName = 'bg_' . date('His') . '_' . bin2hex(random_bytes(6)) . '.' . ($ext === 'jpeg' ? 'jpg' : $ext);
        $file->move($absDir, $fileName);
        $relativePath = $relDir . '/' . $fileName;

        $visual = self::saveRoomVisualSettings($configId, ['bg_image' => $relativePath]);
        $isReh = (string)$config->current_mode === OrderWeddingInteractConfig::MODE_REHEARSAL;
        foreach ([$isReh, !$isReh] as $modeFlag) {
            self::publishSafe($configId, $modeFlag, 'config_updated', [
                'skin_theme' => (string)$config->skin_theme,
                'bg_image_url' => (string)$visual['bg_image_url'],
                'bg_opacity' => (int)$visual['bg_opacity'],
            ]);
        }

        return [
            'bg_image' => $relativePath,
            'bg_image_url' => (string)$visual['bg_image_url'],
            'bg_opacity' => (int)$visual['bg_opacity'],
            'config' => self::formatConfigForResponse($config, false),
        ];
    }

    public static function switchMode(int $configId, string $mode): array
    {
        if (!in_array($mode, [OrderWeddingInteractConfig::MODE_LIVE, OrderWeddingInteractConfig::MODE_REHEARSAL], true)) {
            throw new \RuntimeException('无效的互动模式');
        }
        $config = OrderWeddingInteractConfig::find($configId);
        if (!$config) {
            throw new \RuntimeException('互动房间不存在');
        }

        // 正式赛进行中严格禁止切入彩排，防现场误操作！
        if ($mode === OrderWeddingInteractConfig::MODE_REHEARSAL
            && in_array((string)$config->live_status, self::ACTIVE_PHASES, true)
        ) {
            throw new \RuntimeException('正式比赛正在进行中，禁止切换至彩排模式');
        }
        if ($mode === OrderWeddingInteractConfig::MODE_LIVE
            && in_array((string)$config->rehearsal_status, self::ACTIVE_PHASES, true)
        ) {
            throw new \RuntimeException('彩排轮次正在进行中，请先结束或作废后再切回正式模式');
        }

        $config->current_mode = $mode;
        $config->update_time = time();
        $config->save();

        self::publishSafe($configId, false, 'mode_switched', ['current_mode' => $mode]);
        self::publishSafe($configId, true, 'mode_switched', ['current_mode' => $mode]);

        return ['current_mode' => $mode, 'config' => self::formatConfigForResponse($config, false)];
    }

    public static function clearRehearsal(int $configId): array
    {
        $config = OrderWeddingInteractConfig::find($configId);
        if (!$config) {
            throw new \RuntimeException('互动房间不存在');
        }
        if (in_array((string)$config->rehearsal_status, self::ACTIVE_PHASES, true)) {
            throw new \RuntimeException('彩排正在进行中，请先停止再清空彩排数据');
        }

        $hasBlessingTable = self::hasSchemaTable('order_wedding_interact_blessing');
        Db::transaction(static function () use ($configId, $hasBlessingTable): void {
            OrderWeddingInteractRecord::where('config_id', $configId)->where('is_rehearsal', 1)->delete();
            OrderWeddingInteractGuest::where('config_id', $configId)->where('is_rehearsal', 1)->delete();
            OrderWeddingInteractRound::where('config_id', $configId)->where('is_rehearsal', 1)->delete();
            if ($hasBlessingTable) {
                Db::name('order_wedding_interact_blessing')
                    ->where('config_id', $configId)
                    ->where('is_rehearsal', 1)
                    ->delete();
            }
            OrderWeddingInteractConfig::where('id', $configId)->update([
                'rehearsal_active_round_id' => 0,
                'rehearsal_active_run_instance_id' => '',
                'rehearsal_last_finished_round_id' => 0,
                'rehearsal_screen_scene' => 'welcome',
                'rehearsal_status' => 'waiting',
                'rehearsal_state_rev' => Db::raw('rehearsal_state_rev + 1'),
                'update_time' => time(),
            ]);
        });

        self::seedDefaultRounds($configId, true);

        $rtRedis = null;
        try {
            $rt = self::buildRuntime();
            $rtRedis = $rt['redis'] ?? null;
            $rt['store']->clearRehearsalNamespace($configId);
            self::syncScreenSceneCache($configId, true, 'welcome', $rt['store']);
        } catch (\Throwable $e) {
            // 仅清缓存失败不影响 DB 隔离结果
        }

        self::publishSafe($configId, true, 'rehearsal_cleared', [
            'screen_scene' => 'welcome',
            'rounds_version' => time(),
        ], $rtRedis);

        return ['ok' => true, 'config_id' => $configId];
    }

    public static function saveRound(int $configId, array $input): array
    {
        self::bootstrapGames();
        $config = OrderWeddingInteractConfig::find($configId);
        if (!$config) {
            throw new \RuntimeException('互动房间不存在');
        }
        $roundId = (int)($input['id'] ?? 0);
        $isRehearsal = !empty($input['is_rehearsal']) ? 1 : 0;
        $title = trim((string)($input['title'] ?? ''));
        $winnerLimit = max(1, min(20, (int)($input['winner_limit'] ?? 6)));
        $allowRepeat = !empty($input['allow_repeat_winner']) ? 1 : 0;
        $prizeName = mb_substr(trim((string)($input['prize_name'] ?? '')), 0, 120);
        $now = time();

        $hasGameTypeCol = self::hasSchemaColumn('order_wedding_interact_round', 'game_type');
        $hasGameConfigCol = self::hasSchemaColumn('order_wedding_interact_round', 'game_config_json');

        $hasIncomingGameType = array_key_exists('game_type', $input) && trim((string)$input['game_type']) !== '';
        if ($hasIncomingGameType && !InteractGameRegistry::isValidGameType((string)$input['game_type'])) {
            throw new \RuntimeException('不支持的游戏类型: ' . trim((string)$input['game_type']));
        }
        $hasIncomingGameConfig = array_key_exists('game_config', $input) || array_key_exists('game_config_json', $input);
        // 新版编辑器显式启用新版规则，保留已开始局及存量配置的计分口径。
        $rawIncomingConfig = array_key_exists('game_config', $input)
            ? $input['game_config']
            : ($input['game_config_json'] ?? null);

        if ($roundId > 0) {
            $round = OrderWeddingInteractRound::where('id', $roundId)->where('config_id', $configId)->find();
            if (!$round) {
                throw new \RuntimeException('轮次不存在');
            }
            if ((string)$round->status !== 'waiting') {
                throw new \RuntimeException('仅待开赛轮次允许编辑参数');
            }
            $existingData = $round->toArray();
            $existingGameType = InteractGameRegistry::normalizeGameType($existingData['game_type'] ?? InteractGameRegistry::GAME_SHAKE);
            $gameType = $hasIncomingGameType
                ? InteractGameRegistry::normalizeGameType($input['game_type'])
                : $existingGameType;
            if ($hasIncomingGameConfig || $gameType !== $existingGameType) {
                $gameConfig = InteractGameRegistry::normalizeGameConfig($gameType, $rawIncomingConfig);
            } else {
                $gameConfig = InteractGameRegistry::decodeRoundConfig($gameType, $existingData['game_config_json'] ?? null);
            }
            if ($gameType === InteractGameRegistry::GAME_LIGHT) {
                $winnerLimit = $allowRepeat = 0;
                $prizeName = '';
            }
            $rawDuration = array_key_exists('duration_sec', $input)
                ? (int)$input['duration_sec']
                : (int)$round->duration_sec;
            $durationSec = InteractGameRegistry::sanitizeDurationSec($gameType, $rawDuration, $gameConfig);

            $round->title = $title !== '' ? mb_substr($title, 0, 80) : (string)$round->title;
            $round->duration_sec = $durationSec;
            $round->winner_limit = $winnerLimit;
            $round->allow_repeat_winner = $allowRepeat;
            $round->prize_name = $prizeName;
            if ($hasGameTypeCol) {
                $round->game_type = $gameType;
            }
            if ($hasGameConfigCol) {
                $round->game_config_json = (string)json_encode($gameConfig, JSON_UNESCAPED_UNICODE);
            }
            if (isset($input['round_no']) && (int)$input['round_no'] > 0) {
                $round->round_no = (int)$input['round_no'];
            }
            $round->update_time = $now;
            $round->save();

            $roundIsReh = !empty($round->is_rehearsal);
            $activeCol = $roundIsReh ? 'rehearsal_active_round_id' : 'live_active_round_id';
            $rtRedis = null;
            if ((int)$config->{$activeCol} === (int)$round->id) {
                try {
                    $rt = self::buildRuntime();
                    $rtRedis = $rt['redis'] ?? null;
                    $meta = $rt['store']->getRoomMeta($configId, $roundIsReh);
                    if ($meta !== null
                        && (string)($meta['status'] ?? '') === 'waiting'
                        && (int)($meta['active_round_id'] ?? 0) === (int)$round->id
                    ) {
                        $meta['round_title'] = (string)$round->title;
                        $meta['prize_name'] = (string)$round->prize_name;
                        $meta['game_type'] = $gameType;
                        $meta['game_config'] = $gameConfig;
                        $meta['is_untimed'] = InteractGameRegistry::isUntimed($gameType) ? 1 : 0;
                        $meta['duration_sec'] = (int)$round->duration_sec;
                        $meta['winner_limit'] = (int)$round->winner_limit;
                        $meta['allow_repeat_winner'] = (int)$round->allow_repeat_winner;
                        $rt['store']->writeRoomMetaGuarded($configId, $roundIsReh, $meta, true);
                    }
                } catch (\Throwable $e) {
                    // 非致命：刷新等待态 meta 失败不阻断保存
                }
            }
            self::publishSafe($configId, $roundIsReh, 'rounds_updated', [
                'round_id' => (int)$round->id,
                'game_type' => $gameType,
                'game_config' => $gameConfig,
                'rounds_version' => time(),
            ], $rtRedis);

            return self::formatRoundRow($round->toArray(), $gameType, $gameConfig);
        }

        $gameType = $hasIncomingGameType
            ? InteractGameRegistry::normalizeGameType($input['game_type'])
            : InteractGameRegistry::GAME_SHAKE;
        $gameConfig = InteractGameRegistry::normalizeGameConfig($gameType, $rawIncomingConfig);
        if ($gameType === InteractGameRegistry::GAME_LIGHT) {
            $winnerLimit = $allowRepeat = 0;
            $prizeName = '';
        }
        $rawDuration = array_key_exists('duration_sec', $input) ? (int)$input['duration_sec'] : 0;
        $durationSec = InteractGameRegistry::sanitizeDurationSec($gameType, $rawDuration, $gameConfig);

        $maxNo = (int)(OrderWeddingInteractRound::where('config_id', $configId)
            ->where('is_rehearsal', $isRehearsal)
            ->max('round_no') ?: 0);
        $roundNo = isset($input['round_no']) && (int)$input['round_no'] > 0 ? (int)$input['round_no'] : ($maxNo + 1);
        $createPayload = [
            'config_id' => $configId,
            'is_rehearsal' => $isRehearsal,
            'round_no' => $roundNo,
            'title' => $title !== '' ? mb_substr($title, 0, 80) : InteractGameRegistry::defaultTitle($gameType, $roundNo),
            'duration_sec' => $durationSec,
            'winner_limit' => $winnerLimit,
            'allow_repeat_winner' => $allowRepeat,
            'prize_name' => $prizeName,
            'status' => 'waiting',
            'create_time' => $now,
            'update_time' => $now,
        ];
        if ($hasGameTypeCol) {
            $createPayload['game_type'] = $gameType;
        }
        if ($hasGameConfigCol) {
            $createPayload['game_config_json'] = (string)json_encode($gameConfig, JSON_UNESCAPED_UNICODE);
        }
        $round = OrderWeddingInteractRound::create($createPayload);
        self::publishSafe($configId, (bool)$isRehearsal, 'rounds_updated', [
            'round_id' => (int)$round->id,
            'game_type' => $gameType,
            'game_config' => $gameConfig,
            'rounds_version' => time(),
        ]);
        return self::formatRoundRow($round->toArray(), $gameType, $gameConfig);
    }

    public static function deleteRound(int $configId, int $roundId): array
    {
        $round = OrderWeddingInteractRound::where('id', $roundId)->where('config_id', $configId)->find();
        if (!$round) {
            throw new \RuntimeException('轮次不存在');
        }
        if (!in_array((string)$round->status, ['waiting', 'cancelled'], true)) {
            throw new \RuntimeException('进行中或已结算轮次禁止删除');
        }
        $isRehearsal = !empty($round->is_rehearsal);
        $prefix = $isRehearsal ? 'rehearsal_' : 'live_';
        $roundCol = $prefix . 'active_round_id';
        $runCol = $prefix . 'active_run_instance_id';
        $statusCol = $prefix . 'status';
        $revCol = $prefix . 'state_rev';

        $resetMeta = null;
        $rounds = Db::transaction(static function () use (
            $configId,
            $roundId,
            $isRehearsal,
            $roundCol,
            $runCol,
            $statusCol,
            $revCol,
            &$resetMeta
        ): array {
            $cfgRow = Db::name('order_wedding_interact_config')
                ->where('id', $configId)
                ->lock(true)
                ->find();
            OrderWeddingInteractRound::where('id', $roundId)->where('config_id', $configId)->delete();
            $resequenced = self::resequenceRounds($configId, $isRehearsal);

            if (is_array($cfgRow)
                && (int)($cfgRow[$roundCol] ?? 0) === $roundId
                && !in_array((string)($cfgRow[$statusCol] ?? 'waiting'), self::ACTIVE_PHASES, true)
            ) {
                $nextWaiting = null;
                foreach ($resequenced as $row) {
                    if ((string)($row['status'] ?? '') === 'waiting') {
                        $nextWaiting = $row;
                        break;
                    }
                }
                $nextActiveId = $nextWaiting !== null ? (int)$nextWaiting['id'] : 0;
                $nextRev = max(1, (int)($cfgRow[$revCol] ?? 1)) + 1;
                Db::name('order_wedding_interact_config')->where('id', $configId)->update([
                    $roundCol => $nextActiveId,
                    $runCol => '',
                    $statusCol => 'waiting',
                    $revCol => $nextRev,
                    'update_time' => time(),
                ]);
                $resetMeta = [
                    'active_round_id' => $nextActiveId,
                    'state_rev' => $nextRev,
                    'duration_sec' => $nextWaiting !== null ? (int)($nextWaiting['duration_sec'] ?? 30) : 30,
                    'winner_limit' => $nextWaiting !== null ? (int)($nextWaiting['winner_limit'] ?? 6) : 6,
                    'allow_repeat_winner' => $nextWaiting !== null ? (int)($nextWaiting['allow_repeat_winner'] ?? 0) : 0,
                ];
            }

            return $resequenced;
        });

        $rtRedis = null;
        if ($resetMeta !== null) {
            try {
                $rt = self::buildRuntime();
                $rtRedis = $rt['redis'] ?? null;
                $joinedCount = $resetMeta['active_round_id'] > 0
                    ? (int)$rt['store']->getJoinedCount($configId, $isRehearsal, $resetMeta['active_round_id'])
                    : 0;
                $nextMeta = [
                    'active_round_id' => $resetMeta['active_round_id'],
                    'active_run_instance_id' => '',
                    'is_rehearsal' => $isRehearsal ? 1 : 0,
                    'status' => 'waiting',
                    'state_rev' => $resetMeta['state_rev'],
                    'duration_sec' => $resetMeta['duration_sec'],
                    'winner_limit' => $resetMeta['winner_limit'],
                    'allow_repeat_winner' => $resetMeta['allow_repeat_winner'],
                    'joined_count' => $joinedCount,
                    'prepare_start_ms' => 0,
                    'countdown_start_ms' => 0,
                    'round_start_ms' => 0,
                    'round_end_ms' => 0,
                    'settle_at_ms' => 0,
                ];
                $rt['store']->writeRoomMetaGuarded($configId, $isRehearsal, $nextMeta, false);
            } catch (\Throwable $e) {
                // 非致命：Redis meta 同步失败不阻断删除
            }
        }

        self::publishSafe($configId, $isRehearsal, 'rounds_updated', [
            'deleted_round_id' => $roundId,
            'rounds_version' => time(),
        ], $rtRedis);

        return ['ok' => true, 'deleted_id' => $roundId, 'rounds' => $rounds];
    }

    /**
     * 调整指定模式下的轮次先后顺序，并重新连续编号为 1..N。
     *
     * @param int[] $roundIds
     */
    public static function reorderRounds(int $configId, bool $isRehearsal, array $roundIds): array
    {
        $config = OrderWeddingInteractConfig::find($configId);
        if (!$config) {
            throw new \RuntimeException('互动房间不存在');
        }
        $statusCol = $isRehearsal ? 'rehearsal_status' : 'live_status';
        if (in_array((string)$config->{$statusCol}, self::ACTIVE_PHASES, true)) {
            throw new \RuntimeException('当前轮次正在进行中，请先结束或作废后再调整顺序');
        }

        $orderedIds = [];
        foreach ($roundIds as $rawId) {
            $id = (int)$rawId;
            if ($id > 0 && !in_array($id, $orderedIds, true)) {
                $orderedIds[] = $id;
            }
        }
        if (empty($orderedIds)) {
            throw new \RuntimeException('缺少轮次排序参数');
        }

        $rounds = Db::transaction(static function () use ($configId, $isRehearsal, $orderedIds): array {
            $reh = $isRehearsal ? 1 : 0;
            $existing = OrderWeddingInteractRound::where('config_id', $configId)
                ->where('is_rehearsal', $reh)
                ->order('round_no', 'asc')
                ->order('id', 'asc')
                ->lock(true)
                ->select();
            $byId = [];
            foreach ($existing as $row) {
                $byId[(int)$row->id] = $row;
            }
            if (empty($byId)) {
                return [];
            }

            $finalOrder = [];
            foreach ($orderedIds as $id) {
                if (isset($byId[$id])) {
                    $finalOrder[] = $byId[$id];
                    unset($byId[$id]);
                }
            }
            foreach ($byId as $leftover) {
                $finalOrder[] = $leftover;
            }

            $now = time();
            foreach ($finalOrder as $idx => $row) {
                $newNo = $idx + 1;
                if ((int)$row->round_no !== $newNo && (string)$row->status !== 'waiting') {
                    throw new \RuntimeException('仅待开赛轮次支持调整顺序');
                }
            }
            $result = [];
            foreach ($finalOrder as $idx => $row) {
                $newNo = $idx + 1;
                if ((int)$row->round_no !== $newNo) {
                    $row->round_no = $newNo;
                    $row->update_time = $now;
                    $row->save();
                }
                $result[] = self::formatRoundRow($row->toArray());
            }
            return $result;
        });

        self::publishSafe($configId, $isRehearsal, 'rounds_updated', [
            'rounds_version' => time(),
        ]);

        return ['ok' => true, 'rounds' => $rounds];
    }

    /**
     * 将指定房间与模式下剩余轮次按当前顺序连续重编为 1..N（删除轮次后自动前调编号）。
     */
    private static function resequenceRounds(int $configId, bool $isRehearsal): array
    {
        $rows = OrderWeddingInteractRound::where('config_id', $configId)
            ->where('is_rehearsal', $isRehearsal ? 1 : 0)
            ->order('round_no', 'asc')
            ->order('id', 'asc')
            ->lock(true)
            ->select();
        $now = time();
        $result = [];
        foreach ($rows as $idx => $row) {
            $expectedNo = $idx + 1;
            if ((int)$row->round_no !== $expectedNo) {
                $row->round_no = $expectedNo;
                $row->update_time = $now;
                $row->save();
            }
            $result[] = self::formatRoundRow($row->toArray());
        }
        return $result;
    }

    // ------------------------------------------------------------------
    // 3. 宾客入场鉴权、审核降级、热路径 0-SQL 计分兜底与状态读取
    // ------------------------------------------------------------------

    public static function guestAuth(int $configId, string $wxCode, ?string $explicitOpenid = null, int $userId = 0): array
    {
        $config = OrderWeddingInteractConfig::find($configId);
        if (!$config || (int)$config->enabled !== 1) {
            throw new \RuntimeException('当前婚礼未开启互动游戏');
        }

        $openid = trim((string)$explicitOpenid);
        if ($openid === '') {
            if (trim($wxCode) === '') {
                throw new \RuntimeException('缺少微信登录凭证 code');
            }
            $mnpRes = (new WeChatMnpService())->getMnpResByCode(trim($wxCode));
            $openid = trim((string)($mnpRes['openid'] ?? ''));
            if ($openid === '') {
                throw new \RuntimeException('微信身份识别失败，请重新扫码');
            }
        }

        $isRehearsal = (string)$config->current_mode === OrderWeddingInteractConfig::MODE_REHEARSAL;
        $guest = self::findOrCreateGuest($config, $isRehearsal, $openid, $userId);
        self::syncGuestProfileCache($guest);

        if (!$isRehearsal) {
            self::recordFunnelEvent($configId, $openid, 'scan', $userId, 0, (int)$config->wedding_id);
        }

        $workspace = OrderWeddingWorkspace::find((int)$config->workspace_id);
        $order = Order::find((int)$config->order_id);
        $wsTicket = self::getTicketSigner()->issue($configId, $isRehearsal, $openid, 'guest', 6 * 3600 * 1000);
        return [
            'config_id' => $configId,
            'is_rehearsal' => $isRehearsal ? 1 : 0,
            'join_mode' => (string)$config->join_mode,
            'skin_theme' => (string)$config->skin_theme,
            'ws_url' => self::getWsPublicUrl(),
            'ws_ticket' => $wsTicket,
            'couple_names' => implode(' & ', array_filter([$workspace->groom_name ?? '', $workspace->bride_name ?? ''])),
            'service_date' => (string)($order->service_date ?? ''),
            'bg_image_url' => self::getRoomVisualSettings($configId)['bg_image_url'],
            'guest' => self::formatGuestProfile($guest),
            'server_now_ms' => self::nowMs(),
        ];
    }

    public static function guestJoin(string $ticket, array $input): array
    {
        $claims = self::requireTicketClaims($ticket, 'guest');
        $configId = $claims['config_id'];
        $isRehearsal = $claims['is_rehearsal'];
        $openid = $claims['subject'];

        $config = OrderWeddingInteractConfig::find($configId);
        if (!$config || (int)$config->enabled !== 1) {
            throw new \RuntimeException('互动活动未开启');
        }

        $configIsReh = (string)$config->current_mode === OrderWeddingInteractConfig::MODE_REHEARSAL;
        if ($configIsReh !== $isRehearsal) {
            return [
                'joined' => false,
                'admitted_to_current_run' => false,
                'code' => 'MODE_MISMATCH',
                'current_mode' => (string)$config->current_mode,
                'message' => '现场模式已切换，请重新同步房间状态',
            ];
        }

        $rt = self::buildRuntime();
        $engine = $rt['engine'];
        $repo = $rt['repo'];
        $nowMs = self::nowMs();

        $roundId = (int)($input['round_id'] ?? 0);
        if ($roundId > 0) {
            $targetRound = $repo->findRound($roundId);
            if ($targetRound === null
                || (int)($targetRound['config_id'] ?? 0) !== $configId
                || (bool)($targetRound['is_rehearsal'] ?? false) !== $isRehearsal
            ) {
                throw new \RuntimeException('指定轮次不存在或不属于当前房间');
            }
        }
        if ($roundId <= 0) {
            $room = $repo->findRoomState($configId, $isRehearsal);
            $activeId = (int)($room['active_round_id'] ?? 0);
            if ($activeId > 0) {
                $activeRound = $repo->findRound($activeId);
                if ($activeRound !== null && in_array((string)$activeRound['status'], ['waiting', 'preparing', 'countdown'], true)) {
                    $roundId = $activeId;
                }
            }
            if ($roundId <= 0) {
                $nextWait = $repo->findNextWaitingRound($configId, $isRehearsal);
                $roundId = $nextWait !== null ? (int)$nextWait['id'] : 0;
            }
        }
        if ($roundId <= 0) {
            throw new \RuntimeException('暂无待开赛轮次，请等待主持人开启下一轮');
        }

        $targetRound = $repo->findRound($roundId);
        $cfg = $targetRound['game_config'] ?? [];
        if (($cfg['rules_version'] ?? 0) === 12 && ($cfg['draw_mode'] ?? '') === 'table_no') {
            $table = (int)($input['table_no'] ?? 0);
            if ($table < 1 || $table > $cfg['table_count'] || in_array($table, $cfg['exclude_table_nos'], true)) {
                throw new \RuntimeException('请选择本轮可参与的桌号');
            }
            // 首次选择与报名绑定，开奖时只读冻结名单中宾客的桌号。
            $rt['store']->setPlayerDetail($configId, $isRehearsal, 'table-' . $roundId, $openid, ['table_no' => $table], true);
        }

        // 单场人数上限与全服并发护栏（#4 由 Redis/Store 原子准入占位，消除 PHP 预检查竞态）
        $maxPlayers = max(10, (int)$config->max_players);
        $globalMaxPlayers = self::getGlobalMaxActivePlayers();
        $joinRes = $engine->joinRound($configId, $isRehearsal, $roundId, $openid, $nowMs, $maxPlayers, $globalMaxPlayers);
        if (empty($joinRes['joined'])) {
            return array_merge($joinRes, [
                'round_id' => $roundId,
                'max_players' => $maxPlayers,
                'global_max_active_players' => $globalMaxPlayers,
            ]);
        }

        $guest = self::findOrCreateGuest($config, $isRehearsal, $openid, (int)($input['user_id'] ?? 0));
        $joinMode = (string)$config->join_mode;
        $rawNickname = trim((string)($input['nickname'] ?? ''));
        $moderation = [
            'check_status' => 'skipped_quick_join',
            'display_nickname' => (string)$guest->display_nickname,
            'degraded' => false,
            'reason' => 'QUICK_JOIN',
        ];

        if ($joinMode !== OrderWeddingInteractConfig::JOIN_QUICK && $rawNickname !== '') {
            $cleanNick = mb_substr($rawNickname, 0, 24);
            if (($rawNickname === (string)$guest->display_nickname || $cleanNick === (string)$guest->display_nickname)
                && (string)$guest->nickname_audit_status === 'approved'
            ) {
                $moderation = [
                    'check_status' => 'approved',
                    'display_nickname' => (string)$guest->display_nickname,
                    'degraded' => false,
                    'reason' => 'UNCHANGED_APPROVED',
                ];
            } else {
                $bulkhead = new ModerationBulkhead($rt['redis'], 12, 600);
                $moderation = $bulkhead->checkNicknameWithBulkhead(
                    $cleanNick,
                    (int)$guest->seq_no,
                    static function (int $budgetMs) use ($openid, $cleanNick): array {
                        return WechatSecurityService::checkTextByOpenidWithBudget(
                            $openid,
                            $cleanNick,
                            WechatSecurityService::SCENE_PROFILE,
                            $budgetMs
                        );
                    },
                    $nowMs
                );
                $rawAuditStatus = (string)($moderation['check_status'] ?? 'degraded');
                $guest->nickname = $cleanNick;
                $guest->nickname_audit_status = $rawAuditStatus === 'passed' ? 'approved' : $rawAuditStatus;
                $guest->display_nickname = (string)($moderation['display_nickname'] ?? $guest->display_nickname);
                $guest->update_time = time();
                $guest->save();
            }
        }
        self::syncGuestProfileCache($guest, $rt['store']);

        if (!empty($joinRes['joined']) && !$isRehearsal) {
            self::recordFunnelEvent($configId, $openid, 'joined', (int)$guest->user_id, 0, (int)$config->wedding_id);
        }

        if (!empty($joinRes['joined'])) {
            self::publishSafe($configId, $isRehearsal, 'guest_joined', [
                'round_id' => $roundId,
                'joined_count' => (int)($joinRes['joined_count'] ?? 0),
                'guest' => self::formatGuestProfile($guest),
            ], $rt['redis']);
        }

        return array_merge($joinRes, [
            'round_id' => $roundId,
            'max_players' => $maxPlayers,
            'global_max_active_players' => $globalMaxPlayers,
            'guest' => self::formatGuestProfile($guest),
            'moderation' => $moderation,
        ]);
    }

    /**
     * 免登录宾客头像文件直传（凭互动票据鉴权，限制 jpg/png/webp 且 <=512KB，落盘后自动触发异步微信审核）。
     */
    public static function guestUploadAvatarFile(string $ticket, UploadedFile $file): array
    {
        self::requireTicketClaims($ticket, 'guest');

        $ext = strtolower((string)$file->getOriginalExtension());
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            throw new \RuntimeException('仅支持 JPG / PNG / WEBP 头像图片');
        }
        $size = (int)$file->getSize();
        if ($size <= 0 || $size > 512 * 1024) {
            throw new \RuntimeException('头像图片请控制在 512KB 以内');
        }
        $mime = strtolower((string)$file->getOriginalMime());
        if ($mime !== '' && !in_array($mime, ['image/jpeg', 'image/jpg', 'image/png', 'image/webp'], true)) {
            throw new \RuntimeException('头像图片格式不合法');
        }
        $tmpPath = (string)$file->getPathname();
        if ($tmpPath === '' || !is_file($tmpPath) || @getimagesize($tmpPath) === false) {
            throw new \RuntimeException('上传文件不是有效的图片');
        }

        $dateDir = date('Ymd');
        $relDir = 'uploads/interact/avatars/' . $dateDir;
        $absDir = public_path() . $relDir;
        if (!is_dir($absDir) && !@mkdir($absDir, 0775, true) && !is_dir($absDir)) {
            throw new \RuntimeException('头像存储目录创建失败');
        }

        $fileName = 'av_' . date('His') . '_' . bin2hex(random_bytes(6)) . '.' . ($ext === 'jpeg' ? 'jpg' : $ext);
        $file->move($absDir, $fileName);
        $relativePath = $relDir . '/' . $fileName;

        $res = self::guestUploadAvatar($ticket, $relativePath);
        $res['relative_path'] = $relativePath;
        return $res;
    }

    /**
     * 生成/读取本场互动宾客扫码入场微信小程序码（失败优雅降级，不阻断大屏展示）。
     */
    public static function getGuestEntryQrcode(int $configId, bool $forceRefresh = false): array
    {
        $config = OrderWeddingInteractConfig::find($configId);
        if (!$config) {
            throw new \RuntimeException('互动房间不存在');
        }
        $page = 'packages/pkg-wedding/pages/interact-shake/index';
        $scene = 'c=' . $configId;
        $envRaw = strtolower(trim((string)(env('wechat.mnp_code_env_version', '') ?: getenv('WECHAT_MNP_CODE_ENV_VERSION') ?: 'release')));
        $envVersion = in_array($envRaw, ['release', 'trial', 'develop'], true) ? $envRaw : 'release';

        $hash = substr(md5($page . '|' . $scene . '|' . $envVersion), 0, 10);
        $relPath = 'uploads/miniapp-code/interact/interact_' . $configId . '_' . $envVersion . '_' . $hash . '.png';
        $absPath = public_path() . $relPath;

        if (!$forceRefresh && is_file($absPath) && (int)filesize($absPath) > 256) {
            return [
                'ok' => true,
                'url' => FileService::getFileUrl($relPath),
                'relative_path' => $relPath,
                'page' => $page,
                'scene' => $scene,
                'env_version' => $envVersion,
                'source' => 'wxacode_cache',
                'reason' => '',
            ];
        }

        try {
            $mnpConfig = WeChatConfigService::getMnpConfig();
            if (empty($mnpConfig['app_id']) || empty($mnpConfig['secret'])) {
                return [
                    'ok' => false,
                    'url' => '',
                    'relative_path' => '',
                    'page' => $page,
                    'scene' => $scene,
                    'env_version' => $envVersion,
                    'source' => 'unavailable',
                    'reason' => '未配置小程序 AppID/Secret',
                ];
            }
            $binary = (new WeChatMnpService())->getUnlimitedWxaCode($scene, $page, [
                'env_version' => $envVersion,
                'check_path' => false,
                'width' => 430,
                'is_hyaline' => false,
            ]);
            if ($binary === '' || strlen($binary) <= 256) {
                throw new \RuntimeException('微信返回小程序码为空');
            }
            $dir = dirname($absPath);
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new \RuntimeException('小程序码目录创建失败');
            }
            $tmp = $absPath . '.tmp' . bin2hex(random_bytes(4));
            if (@file_put_contents($tmp, $binary) === false || !@rename($tmp, $absPath)) {
                @unlink($tmp);
                throw new \RuntimeException('小程序码文件保存失败');
            }
            return [
                'ok' => true,
                'url' => FileService::getFileUrl($relPath),
                'relative_path' => $relPath,
                'page' => $page,
                'scene' => $scene,
                'env_version' => $envVersion,
                'source' => 'wxacode_generated',
                'reason' => '',
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'url' => '',
                'relative_path' => '',
                'page' => $page,
                'scene' => $scene,
                'env_version' => $envVersion,
                'source' => 'unavailable',
                'reason' => $e->getMessage(),
            ];
        }
    }

    public static function guestUploadAvatar(string $ticket, string $relativeAvatarPath): array
    {
        $claims = self::requireTicketClaims($ticket, 'guest');
        $rawPath = trim($relativeAvatarPath);
        if (preg_match('#^https?://#i', $rawPath)) {
            throw new \RuntimeException('头像路径不合法');
        }
        $normalizedPath = trim(str_replace('\\', '/', $rawPath), '/');
        if (
            $normalizedPath === ''
            || str_contains($normalizedPath, '..')
            || str_contains($normalizedPath, "\0")
            || preg_match('#^https?://#i', $normalizedPath)
            || !str_starts_with($normalizedPath, 'uploads/')
        ) {
            throw new \RuntimeException('头像路径不合法');
        }
        $relativeAvatarPath = $normalizedPath;

        $guest = OrderWeddingInteractGuest::where('config_id', $claims['config_id'])
            ->where('is_rehearsal', $claims['is_rehearsal'] ? 1 : 0)
            ->where('openid', $claims['subject'])
            ->find();
        if (!$guest) {
            throw new \RuntimeException('请先扫码进入互动房间');
        }

        $now = time();
        $guest->avatar = $relativeAvatarPath;
        $guest->avatar_audit_status = 'pending';
        $guest->display_avatar = '';
        $guest->avatar_expire_at = $now + self::AVATAR_TTL_DAYS * 86400;
        $guest->update_time = $now;
        $guest->save();

        $audit = MediaCheckService::submitByOpenid(
            $claims['subject'],
            [$relativeAvatarPath],
            ContentMediaCheckTask::BIZ_WEDDING_INTERACT_AVATAR,
            (int)$guest->id,
            WechatSecurityService::SCENE_PROFILE
        );

        $traceId = (string)($audit['trace_ids'][0] ?? '');
        if ($traceId !== '') {
            $guest->avatar_trace_id = $traceId;
            $guest->update_time = time();
            $guest->save();

            // 修复 avatar_trace_id 竞态：提交阶段立即终态或回调抢先到达时立即同步终态
            $task = ContentMediaCheckTask::where('trace_id', $traceId)->find();
            if ($task) {
                $taskStatus = (int)$task->status;
                if ($taskStatus === ContentMediaCheckTask::STATUS_PASS) {
                    $guest->avatar_audit_status = 'approved';
                    $guest->display_avatar = (string)$guest->avatar;
                    $guest->update_time = time();
                    $guest->save();
                } elseif ($taskStatus === ContentMediaCheckTask::STATUS_RISKY) {
                    $guest->avatar_audit_status = 'rejected';
                    $guest->display_avatar = '';
                    $guest->update_time = time();
                    $guest->save();
                }
            }
        }

        self::syncGuestProfileCache($guest);
        if ((string)$guest->avatar_audit_status === 'approved' && (string)$guest->display_avatar !== '') {
            self::publishGuestAvatarUpdated($guest);
        }

        return [
            'ok' => true,
            'avatar_audit_status' => (string)$guest->avatar_audit_status,
            'trace_id' => $traceId,
            'display_avatar' => (string)$guest->display_avatar,
        ];
    }

    /**
     * A 类热路径（严格 0 SQL）：HTTP 终值兜底与常规上报（WS 断链时自动降级调用）。
     */
    public static function guestReportHot(string $ticket, array $input): array
    {
        $claims = self::requireTicketClaims($ticket, 'guest');
        $rt = self::buildRuntime();
        $meta = $rt['store']->getRoomMeta($claims['config_id'], $claims['is_rehearsal']);
        $gameType = InteractGameRegistry::normalizeGameType($meta['game_type'] ?? InteractGameRegistry::GAME_SHAKE);
        if ($gameType !== 'shake' && ($meta['game_config']['rules_version'] ?? 0) === 12) {
            return ['accepted' => false, 'code' => 'GAME_ACTION_REQUIRED'];
        }
        $maxCps = $gameType === InteractGameRegistry::GAME_RED_PACKET_RAIN
            ? WeddingShakeEngine::RED_PACKET_RAIN_MAX_CPS
            : WeddingShakeEngine::DEFAULT_MAX_CPS;
        return $rt['store']->reportScoreAtomic(
            $claims['config_id'],
            $claims['is_rehearsal'],
            (int)($input['round_id'] ?? 0),
            (string)($input['run_instance_id'] ?? ''),
            $claims['subject'],
            (int)($input['count'] ?? 0),
            self::nowMs(),
            !empty($input['is_final']),
            $maxCps
        );
    }

    /**
     * 宾客实时互动统一动作入口（按 game_type 路由至对应多游戏 Handler）。
     */
    public static function guestGameAction(string $ticket, array $input): array
    {
        self::bootstrapGames();
        $claims = self::requireTicketClaims($ticket, 'guest');
        $rt = self::buildRuntime();
        $configId = (int)$claims['config_id'];
        $isRehearsal = (bool)$claims['is_rehearsal'];
        $openid = (string)$claims['subject'];
        $nowMs = self::nowMs();

        $meta = $rt['store']->getRoomMeta($configId, $isRehearsal);
        $roundId = (int)($input['round_id'] ?? ($meta['active_round_id'] ?? 0));
        $runInstanceId = trim((string)($input['run_instance_id'] ?? ($meta['active_run_instance_id'] ?? '')));

        $rawGameType = trim((string)($input['game_type'] ?? ''));
        if ($rawGameType !== '' && InteractGameRegistry::isValidGameType($rawGameType)) {
            $gameType = InteractGameRegistry::normalizeGameType($rawGameType);
        } elseif (is_array($meta) && !empty($meta['game_type'])) {
            $gameType = InteractGameRegistry::normalizeGameType($meta['game_type']);
        } elseif ($roundId > 0) {
            $round = $rt['repo']->findRound($roundId);
            $gameType = InteractGameRegistry::normalizeGameType($round['game_type'] ?? InteractGameRegistry::GAME_SHAKE);
        } else {
            $gameType = InteractGameRegistry::GAME_SHAKE;
        }

        if (($meta['game_config']['rules_version'] ?? 0) === 12 && (
            $gameType !== $meta['game_type'] || $roundId !== (int)$meta['active_round_id']
            || $runInstanceId === '' || $runInstanceId !== $meta['active_run_instance_id']
            || !in_array(WeddingShakeEngine::derivePhase($meta, $nowMs), ['running', 'draining'], true)
        )) {
            return ['accepted' => false, 'code' => 'STALE_INSTANCE'];
        }
        $action = trim((string)($input['action'] ?? ($input['game_action'] ?? '')));
        if ($action === '') {
            throw new \RuntimeException('缺少宾客互动动作名');
        }

        $handler = InteractGameRegistry::getHandler($gameType);
        if ($handler === null) {
            throw new \RuntimeException('暂不支持该游戏的互动动作: ' . $gameType);
        }

        return $handler->handleGuestAction([
            'config_id' => $configId,
            'is_rehearsal' => $isRehearsal,
            'openid' => $openid,
            'round_id' => $roundId,
            'run_instance_id' => $runInstanceId,
            'now_ms' => $nowMs,
            'rt' => $rt,
        ], $action, $input);
    }

    /**
     * A 类热路径（缓存命中严格 0 SQL；缺失走 SingleFlight 查库重建）。
     */
    public static function guestStateHot(string $ticket): array
    {
        $claims = self::requireTicketClaims($ticket, 'guest');
        $rt = self::buildRuntime();
        return $rt['engine']->getGuestState(
            $claims['config_id'],
            $claims['is_rehearsal'],
            $claims['subject'],
            self::nowMs()
        );
    }

    /**
     * 宾客查看当前场次全部轮次获奖榜单与个人全部领奖码（严格脱敏：不返回 openid，不泄露他人 claim_code）。
     */
    public static function guestHistory(string $ticket): array
    {
        $claims = self::requireTicketClaims($ticket, 'guest');
        $configId = (int)$claims['config_id'];
        $isRehearsal = (bool)$claims['is_rehearsal'];
        $openid = (string)$claims['subject'];
        $reh = $isRehearsal ? 1 : 0;

        $hasGameTypeCol = self::hasSchemaColumn('order_wedding_interact_round', 'game_type');
        $roundModels = OrderWeddingInteractRound::where('config_id', $configId)
            ->where('is_rehearsal', $reh)
            ->order('round_no', 'asc')
            ->order('id', 'asc')
            ->select();

        $winnerModels = OrderWeddingInteractRecord::where('config_id', $configId)
            ->where('is_rehearsal', $reh)
            ->where('is_winner', 1)
            ->order('round_id', 'asc')
            ->order('winner_rank_no', 'asc')
            ->order('id', 'asc')
            ->select();

        $winnerOpenids = [];
        $winnersByRound = [];
        foreach ($winnerModels as $wm) {
            $rid = (int)$wm->round_id;
            $woid = (string)$wm->openid;
            if ($woid !== '') {
                $winnerOpenids[] = $woid;
            }
            $winnersByRound[$rid][] = $wm;
        }
        $profileMap = self::loadGuestProfileMap($configId, $isRehearsal, $winnerOpenids);

        $myVouchers = [];
        $rounds = [];
        foreach ($roundModels as $rm) {
            $roundId = (int)$rm->id;
            $roundNo = (int)$rm->round_no;
            $roundTitle = (string)$rm->title;
            $gameType = $hasGameTypeCol
                ? InteractGameRegistry::normalizeGameType($rm->getData('game_type') ?? InteractGameRegistry::GAME_SHAKE)
                : InteractGameRegistry::GAME_SHAKE;
            $prizeName = (string)$rm->prize_name;

            $myWon = false;
            $myClaimCode = '';
            $myPrizeVerified = false;
            $winners = [];

            $snap = json_decode((string)($rm->top_snapshot_json ?? ''), true) ?: [];
            foreach ($winnersByRound[$roundId] ?? [] as $wm) {
                if (($snap['draw_mode'] ?? '') === 'blind_box' && ($snap['game_config']['rules_version'] ?? 0) === 12) {
                    $detail = json_decode((string)$wm->detail_json, true) ?: [];
                    if (!in_array($detail['box_index'] ?? -1, $snap['opened_boxes'] ?? [], true)) continue;
                }
                $winnerOpenid = (string)$wm->openid;
                $isMe = ($winnerOpenid !== '' && $winnerOpenid === $openid);
                $profile = $profileMap[$winnerOpenid] ?? null;
                $guestKey = is_array($profile) && !empty($profile['guest_key'])
                    ? (string)$profile['guest_key']
                    : self::publicGuestKey($configId, $isRehearsal, $winnerOpenid);
                $displayNickname = is_array($profile) && isset($profile['display_nickname'])
                    ? (string)$profile['display_nickname']
                    : '幸运宾客';
                $displayAvatar = is_array($profile) && isset($profile['display_avatar'])
                    ? (string)$profile['display_avatar']
                    : '';
                $rankNo = (int)$wm->winner_rank_no;
                $score = (int)$wm->score;

                $winners[] = [
                    'guest_key' => $guestKey,
                    'display_nickname' => $displayNickname,
                    'display_avatar' => $displayAvatar,
                    'winner_rank_no' => $rankNo,
                    'score' => $score,
                    'prize_name' => $prizeName,
                    'is_me' => $isMe,
                ];

                if ($isMe) {
                    $claimCode = (string)$wm->claim_code;
                    $prizeVerified = ((int)$wm->prize_status === 1);
                    $myWon = true;
                    $myClaimCode = $claimCode;
                    $myPrizeVerified = $prizeVerified;
                    $myVouchers[] = [
                        'record_id' => (int)$wm->id,
                        'round_id' => $roundId,
                        'round_no' => $roundNo,
                        'round_title' => $roundTitle,
                        'game_type' => $gameType,
                        'prize_name' => $prizeName,
                        'winner_rank_no' => $rankNo,
                        'claim_code' => $claimCode,
                        'prize_verified' => $prizeVerified,
                        'prize_verified_at' => self::toUnixTimestamp($wm->getData('prize_verified_at')),
                        'created_at' => self::toUnixTimestamp($wm->getData('create_time')),
                    ];
                }
            }

            $rounds[] = [
                'round_id' => $roundId,
                'round_no' => $roundNo,
                'title' => $roundTitle,
                'game_type' => $gameType,
                'status' => (string)$rm->status,
                'prize_name' => $prizeName,
                'winner_limit' => (int)$rm->winner_limit,
                'winner_count' => count($winners),
                'my_won' => $myWon,
                'my_claim_code' => $myClaimCode,
                'my_prize_verified' => $myPrizeVerified,
                'winners' => $winners,
            ];
        }

        usort($myVouchers, static function (array $a, array $b): int {
            if ($a['round_no'] !== $b['round_no']) {
                return $b['round_no'] <=> $a['round_no'];
            }
            return $b['record_id'] <=> $a['record_id'];
        });

        return [
            'config_id' => $configId,
            'is_rehearsal' => $reh,
            'my_vouchers' => $myVouchers,
            'rounds' => $rounds,
        ];
    }

    /**
     * 个人中心查询当前用户参与过的现场与自己所属婚礼的互动房间列表（最多 10 个，按本人婚礼优先、活跃时间倒序）。
     */
    public static function listUserInteractRooms(int $userId): array
    {
        if ($userId <= 0) {
            return ['rooms' => []];
        }

        $candidateMeta = [];
        $ensureMeta = static function (int $cid) use (&$candidateMeta): void {
            if (!isset($candidateMeta[$cid])) {
                $candidateMeta[$cid] = [
                    'is_my_wedding' => false,
                    'last_active_time' => 0,
                    'openids' => [],
                ];
            }
        };

        // 1. 用户参与过的现场
        $guestRows = OrderWeddingInteractGuest::where('user_id', $userId)
            ->order('update_time', 'desc')
            ->limit(30)
            ->select();
        foreach ($guestRows as $g) {
            $cid = (int)$g->config_id;
            if ($cid <= 0) {
                continue;
            }
            $ensureMeta($cid);
            $oid = trim((string)$g->openid);
            if ($oid !== '' && !in_array($oid, $candidateMeta[$cid]['openids'], true)) {
                $candidateMeta[$cid]['openids'][] = $oid;
            }
            $ts = self::toUnixTimestamp($g->getData('update_time'));
            if ($ts > $candidateMeta[$cid]['last_active_time']) {
                $candidateMeta[$cid]['last_active_time'] = $ts;
            }
        }

        // 2. 用户自己的婚礼现场（订单主账号 + V11 婚礼成员）
        $myOrderIds = [];
        $myWeddingIds = [];
        try {
            if (self::hasSchemaColumn('order', 'user_id')) {
                $myOrderIds = array_values(array_unique(array_filter(array_map(
                    'intval',
                    Order::where('user_id', $userId)->column('id')
                ))));
            }
        } catch (\Throwable $e) {
            // 兼容极简测试表缺列场景
        }

        if (class_exists(WeddingAccessService::class) && method_exists(WeddingAccessService::class, 'getWeddingSummariesForUser')) {
            try {
                $summaries = WeddingAccessService::getWeddingSummariesForUser($userId);
                foreach ((array)$summaries as $summary) {
                    if (!is_array($summary)) {
                        continue;
                    }
                    $wid = (int)($summary['wedding_id'] ?? $summary['id'] ?? 0);
                    if ($wid > 0) {
                        $myWeddingIds[] = $wid;
                    }
                    $oid = (int)($summary['order_id'] ?? $summary['primary_order_id'] ?? 0);
                    if ($oid > 0) {
                        $myOrderIds[] = $oid;
                    }
                    foreach ((array)($summary['order_ids'] ?? []) as $subOid) {
                        $subOidInt = (int)$subOid;
                        if ($subOidInt > 0) {
                            $myOrderIds[] = $subOidInt;
                        }
                    }
                }
            } catch (\Throwable $e) {
                // 婚礼成员表未初始化或查询异常时安全降级
            }
        }

        $myOrderIds = array_values(array_unique(array_filter($myOrderIds)));
        $myWeddingIds = array_values(array_unique(array_filter($myWeddingIds)));

        if (!empty($myOrderIds) || !empty($myWeddingIds)) {
            $myConfigs = OrderWeddingInteractConfig::where('enabled', 1)
                ->where(function ($query) use ($myOrderIds, $myWeddingIds) {
                    $hasCondition = false;
                    if (!empty($myOrderIds)) {
                        $query->whereIn('order_id', $myOrderIds);
                        $hasCondition = true;
                    }
                    if (!empty($myWeddingIds)) {
                        if ($hasCondition) {
                            $query->whereOr('wedding_id', 'in', $myWeddingIds);
                        } else {
                            $query->whereIn('wedding_id', $myWeddingIds);
                        }
                        $query->whereOr('active_wedding_id', 'in', $myWeddingIds);
                    }
                })
                ->select();

            foreach ($myConfigs as $mc) {
                $cid = (int)$mc->id;
                if ($cid <= 0) {
                    continue;
                }
                $ensureMeta($cid);
                $candidateMeta[$cid]['is_my_wedding'] = true;
                if ($candidateMeta[$cid]['last_active_time'] <= 0) {
                    $candidateMeta[$cid]['last_active_time'] = self::toUnixTimestamp($mc->getData('update_time'));
                }
            }
        }

        if (empty($candidateMeta)) {
            return ['rooms' => []];
        }

        $allConfigIds = array_keys($candidateMeta);
        $enabledConfigs = OrderWeddingInteractConfig::whereIn('id', $allConfigIds)
            ->where('enabled', 1)
            ->select();
        $configMap = [];
        foreach ($enabledConfigs as $cfg) {
            $cid = (int)$cfg->id;
            $configMap[$cid] = $cfg;
            if ($candidateMeta[$cid]['last_active_time'] <= 0) {
                $candidateMeta[$cid]['last_active_time'] = self::toUnixTimestamp($cfg->getData('update_time'));
            }
        }
        if (empty($configMap)) {
            return ['rooms' => []];
        }

        $rankedIds = array_keys($configMap);
        usort($rankedIds, static function (int $a, int $b) use ($candidateMeta): int {
            $myA = !empty($candidateMeta[$a]['is_my_wedding']) ? 1 : 0;
            $myB = !empty($candidateMeta[$b]['is_my_wedding']) ? 1 : 0;
            if ($myA !== $myB) {
                return $myB <=> $myA;
            }
            $tsA = (int)($candidateMeta[$a]['last_active_time'] ?? 0);
            $tsB = (int)($candidateMeta[$b]['last_active_time'] ?? 0);
            if ($tsA !== $tsB) {
                return $tsB <=> $tsA;
            }
            return $b <=> $a;
        });
        $targetConfigIds = array_slice($rankedIds, 0, 10);

        $extraGuests = OrderWeddingInteractGuest::where('user_id', $userId)
            ->whereIn('config_id', $targetConfigIds)
            ->select();
        foreach ($extraGuests as $eg) {
            $cid = (int)$eg->config_id;
            $oid = trim((string)$eg->openid);
            if ($oid !== '' && isset($candidateMeta[$cid]) && !in_array($oid, $candidateMeta[$cid]['openids'], true)) {
                $candidateMeta[$cid]['openids'][] = $oid;
            }
        }

        $workspaceIds = [];
        $orderIds = [];
        foreach ($targetConfigIds as $cid) {
            $cfg = $configMap[$cid];
            if ((int)$cfg->workspace_id > 0) {
                $workspaceIds[] = (int)$cfg->workspace_id;
            }
            if ((int)$cfg->order_id > 0) {
                $orderIds[] = (int)$cfg->order_id;
            }
        }
        $workspaceIds = array_values(array_unique($workspaceIds));
        $orderIds = array_values(array_unique($orderIds));

        $workspaceMap = [];
        if (!empty($workspaceIds)) {
            foreach (OrderWeddingWorkspace::whereIn('id', $workspaceIds)->select() as $ws) {
                $workspaceMap[(int)$ws->id] = $ws;
            }
        }
        $orderMap = [];
        if (!empty($orderIds)) {
            foreach (Order::whereIn('id', $orderIds)->select() as $ord) {
                $orderMap[(int)$ord->id] = $ord;
            }
        }

        $roundCountMap = [];
        $roundStatRows = OrderWeddingInteractRound::whereIn('config_id', $targetConfigIds)
            ->field('config_id,is_rehearsal,COUNT(*) AS cnt')
            ->group('config_id,is_rehearsal')
            ->select()
            ->toArray();
        foreach ($roundStatRows as $rs) {
            $roundCountMap[(int)$rs['config_id'] . ':' . (int)$rs['is_rehearsal']] = (int)$rs['cnt'];
        }

        $allUserOpenids = [];
        foreach ($targetConfigIds as $cid) {
            foreach ($candidateMeta[$cid]['openids'] as $oid) {
                $allUserOpenids[] = $oid;
            }
        }
        $allUserOpenids = array_values(array_unique($allUserOpenids));
        $wonCountMap = [];
        if (!empty($allUserOpenids)) {
            $winRows = OrderWeddingInteractRecord::whereIn('config_id', $targetConfigIds)
                ->whereIn('openid', $allUserOpenids)
                ->where('is_winner', 1)
                ->field('config_id,is_rehearsal,openid')
                ->select()
                ->toArray();
            foreach ($winRows as $wr) {
                $cid = (int)$wr['config_id'];
                $reh = (int)$wr['is_rehearsal'];
                $oid = (string)$wr['openid'];
                if (isset($candidateMeta[$cid]) && in_array($oid, $candidateMeta[$cid]['openids'], true)) {
                    $k = $cid . ':' . $reh;
                    $wonCountMap[$k] = ($wonCountMap[$k] ?? 0) + 1;
                }
            }
        }

        $rooms = [];
        foreach ($targetConfigIds as $cid) {
            $cfg = $configMap[$cid];
            $ws = $workspaceMap[(int)$cfg->workspace_id] ?? null;
            $order = $orderMap[(int)$cfg->order_id] ?? null;

            $groom = $ws ? trim((string)($ws->groom_name ?? '')) : '';
            $bride = $ws ? trim((string)($ws->bride_name ?? '')) : '';
            if ($groom !== '' && $bride !== '') {
                $title = "{$groom} & {$bride} 的婚礼";
            } elseif ($groom !== '' || $bride !== '') {
                $title = ($groom !== '' ? $groom : $bride) . ' 的婚礼';
            } else {
                $title = '婚礼现场互动';
            }

            $currentMode = (string)$cfg->current_mode;
            $isRehearsal = $currentMode === OrderWeddingInteractConfig::MODE_REHEARSAL ? 1 : 0;
            $modeKey = $cid . ':' . $isRehearsal;

            $rooms[] = [
                'config_id' => $cid,
                'order_id' => (int)$cfg->order_id,
                'title' => $title,
                'wedding_date' => $order ? trim((string)($order->service_date ?? '')) : '',
                'venue' => $order ? trim((string)($order->service_address ?? '')) : '',
                'current_mode' => $currentMode,
                'is_rehearsal' => $isRehearsal,
                'is_my_wedding' => !empty($candidateMeta[$cid]['is_my_wedding']),
                'won_count' => (int)($wonCountMap[$modeKey] ?? 0),
                'round_count' => (int)($roundCountMap[$modeKey] ?? 0),
                'last_active_time' => (int)($candidateMeta[$cid]['last_active_time'] ?? 0),
            ];
        }

        return ['rooms' => $rooms];
    }

    public static function screenStateHot(int $configId, bool $isRehearsal, int $limit = 10): array
    {
        $rt = self::buildRuntime();
        $state = $rt['engine']->getScreenState($configId, $isRehearsal, self::nowMs(), max(1, min(20, $limit)));
        $state = self::attachGuestProfilesToScreenState($configId, $isRehearsal, $state);
        if (!array_key_exists('game_type', $state)) {
            $state['game_type'] = InteractGameRegistry::GAME_SHAKE;
        }
        if (!array_key_exists('game_config', $state)) {
            $state['game_config'] = [];
        }
        if (!array_key_exists('game_state', $state)) {
            $state['game_state'] = null;
        }
        $sceneCol = $isRehearsal ? 'rehearsal_screen_scene' : 'live_screen_scene';
        $scene = (string)(OrderWeddingInteractConfig::where('id', $configId)->value($sceneCol) ?? '');
        $state['screen_scene'] = $scene !== '' ? $scene : 'welcome';
        $visual = self::getRoomVisualSettings($configId);
        $state['bg_image_url'] = (string)$visual['bg_image_url'];
        $state['bg_opacity'] = (int)$visual['bg_opacity'];
        return $state;
    }

    // ------------------------------------------------------------------
    // 4. 控场状态跃迁、结算、原子核销与开赛前自检
    // ------------------------------------------------------------------

    public static function controlAction(int $configId, string $action, array $input): array
    {
        self::bootstrapGames();
        $config = OrderWeddingInteractConfig::find($configId);
        if (!$config) {
            throw new \RuntimeException('互动房间不存在');
        }
        $isRehearsal = isset($input['is_rehearsal'])
            ? !empty($input['is_rehearsal'])
            : ((string)$config->current_mode === OrderWeddingInteractConfig::MODE_REHEARSAL);
        $roundId = (int)($input['round_id'] ?? 0);
        $expectedRev = (int)($input['expected_state_rev'] ?? 0);
        $nowMs = self::nowMs();

        $rt = self::buildRuntime();
        $engine = $rt['engine'];
        $redis = $rt['redis'];

        switch ($action) {
            case 'start':
                if ($roundId <= 0) {
                    $next = $rt['repo']->findNextWaitingRound($configId, $isRehearsal);
                    $roundId = $next !== null ? (int)$next['id'] : 0;
                }
                if ($roundId <= 0) {
                    throw new \RuntimeException('没有可开赛的等待轮次');
                }
                $target = $rt['repo']->findRound($roundId);
                $type = (string)($target['game_type'] ?? '');
                $specialStart = [
                    InteractGameRegistry::GAME_LUCKY_DRAW => 'draw_start',
                    InteractGameRegistry::GAME_RPS_KNOCKOUT => 'rps_start',
                ][$type] ?? null;
                if ($specialStart && (InteractGameRegistry::decodeRoundConfig($type, $target['game_config_json'] ?? $target['game_config'] ?? null)['rules_version'] ?? 0) === 12) {
                    return InteractGameRegistry::getHandler($type)->handleHostAction([
                        'config_id' => $configId, 'is_rehearsal' => $isRehearsal, 'round_id' => $roundId,
                        'now_ms' => $nowMs, 'rt' => $rt,
                    ], $specialStart, $input);
                }
                $res = $engine->startRound($configId, $isRehearsal, $roundId, $expectedRev, $nowMs);
                if (!empty($res['ok'])) {
                    self::updateScreenScene($configId, $isRehearsal, 'race');
                    $startMeta = is_array($res['meta'] ?? null) ? $res['meta'] : null;
                    self::publishSafe($configId, $isRehearsal, 'round_started', [
                        'round_id' => $roundId,
                        'run_instance_id' => (string)($res['run_instance_id'] ?? ''),
                        'state_rev' => (int)($res['state_rev'] ?? 0),
                        'meta' => $startMeta,
                        'game_type' => (string)($startMeta['game_type'] ?? InteractGameRegistry::GAME_SHAKE),
                        'game_config' => is_array($startMeta['game_config'] ?? null) ? $startMeta['game_config'] : [],
                        'screen_scene' => 'race',
                    ], $redis);
                }
                return $res;

            case 'cancel_countdown':
                $res = $engine->cancelCountdown($configId, $isRehearsal, $roundId, $expectedRev, $nowMs);
                if (!empty($res['ok'])) {
                    self::updateScreenScene($configId, $isRehearsal, 'waiting');
                    self::publishSafe($configId, $isRehearsal, 'countdown_cancelled', [
                        'round_id' => $roundId,
                        'status' => 'waiting',
                        'state_rev' => (int)($res['state_rev'] ?? 0),
                        'meta' => $res['meta'] ?? null,
                        'screen_scene' => 'waiting',
                    ], $redis);
                }
                return $res;

            case 'early_stop':
                $res = $engine->earlyStopRound($configId, $isRehearsal, $roundId, $expectedRev, $nowMs);
                if (!empty($res['ok'])) {
                    self::publishSafe($configId, $isRehearsal, 'round_early_stop', [
                        'round_id' => $roundId,
                        'status' => 'running',
                        'state_rev' => (int)($res['state_rev'] ?? 0),
                        'meta' => $res['meta'] ?? null,
                    ], $redis);
                }
                return $res;

            case 'cancel':
                $res = $engine->cancelRound($configId, $isRehearsal, $roundId, $expectedRev, (string)($input['reason'] ?? '主持人作废本轮'));
                if (!empty($res['ok'])) {
                    $curScene = self::readScreenScene($configId, $isRehearsal);
                    $nextScene = $curScene === 'race' ? 'waiting' : $curScene;
                    if ($curScene === 'race') {
                        self::updateScreenScene($configId, $isRehearsal, 'waiting');
                    }
                    self::publishSafe($configId, $isRehearsal, 'round_cancelled', [
                        'round_id' => $roundId,
                        'status' => 'cancelled',
                        'state_rev' => (int)($res['state_rev'] ?? 0),
                        'meta' => $rt['store']->getRoomMeta($configId, $isRehearsal),
                        'screen_scene' => $nextScene,
                    ], $redis);
                }
                return $res;

            case 'settle':
                if ($roundId <= 0) {
                    $room = $rt['repo']->findRoomState($configId, $isRehearsal);
                    $roundId = (int)($room['active_round_id'] ?? 0);
                }
                if ($roundId <= 0) {
                    throw new \RuntimeException('未找到待结算轮次');
                }
                $res = $engine->settleRound($roundId, $nowMs);
                if (!empty($res['ok'])) {
                    self::updateScreenScene($configId, $isRehearsal, 'result');
                    $enrichedSnap = self::enrichSnapshotWithGuestProfiles($configId, $isRehearsal, (array)($res['top_snapshot'] ?? []));
                    self::publishSafe($configId, $isRehearsal, 'round_finished', [
                        'round_id' => $roundId,
                        'status' => 'finished',
                        'meta' => $rt['store']->getRoomMeta($configId, $isRehearsal),
                        'final_snapshot' => $enrichedSnap,
                        'screen_scene' => 'result',
                    ], $redis);
                    $res['top_snapshot'] = $enrichedSnap;
                    if (isset($res['tie_break']) && is_array($res['tie_break'])) {
                        $res['tie_break'] = is_array($enrichedSnap['tie_break'] ?? null)
                            ? $enrichedSnap['tie_break']
                            : array_diff_key($res['tie_break'], ['tied_openids' => 1, 'selected_openids' => 1]);
                    }
                    if (!$isRehearsal) {
                        try {
                            $playedOpenids = OrderWeddingInteractRecord::where('config_id', $configId)
                                ->where('is_rehearsal', 0)
                                ->where('round_id', $roundId)
                                ->where(function ($query) {
                                    $query->where('score', '>', 0)->whereOr('final_acked', 1);
                                })
                                ->column('openid');
                            self::recordFunnelPlayedBatch($configId, is_array($playedOpenids) ? $playedOpenids : [], (int)$config->wedding_id);
                        } catch (\Throwable $e) {
                            // 获客漏斗参玩归因失败绝不阻断结算返回
                        }
                    }
                }
                return $res;

            case 'switch_scene':
                $scene = (string)($input['screen_scene'] ?? 'welcome');
                $meta = $rt['store']->getRoomMeta($configId, $isRehearsal);
                $statusCol = $isRehearsal ? 'rehearsal_status' : 'live_status';
                $curPhase = $meta !== null
                    ? WeddingShakeEngine::derivePhase($meta, $nowMs)
                    : (string)($config->{$statusCol} ?? 'waiting');
                if (in_array($curPhase, self::ACTIVE_PHASES, true)) {
                    throw new \RuntimeException('比赛进行中不支持手动切换大屏场景');
                }
                if ($scene === 'race' && !in_array($curPhase, self::ACTIVE_PHASES, true)) {
                    throw new \RuntimeException('当前未在比赛中，无法切至竞速画面');
                }
                return [
                    'ok' => true,
                    'config' => self::saveConfig($configId, [
                        'screen_scene' => $scene,
                        'is_rehearsal' => $isRehearsal ? 1 : 0,
                    ]),
                ];

            case 'switch_round':
                return self::switchActiveRound($configId, $isRehearsal, $roundId, $rt);

            case 'draw_start':
            case 'draw_pick':
            case 'draw_open_box':
            case 'rps_start':
            case 'rps_next_sub':
            case 'rps_host_move':
            case 'light_reveal':
            case 'blessing_focus':
            case 'blessing_hide':
            case 'blessing_draw_winners':
            case 'game_action':
                $subAction = $action === 'game_action'
                    ? trim((string)($input['game_action'] ?? ($input['sub_action'] ?? '')))
                    : $action;
                if ($subAction === '') {
                    throw new \RuntimeException('缺少游戏控场子动作参数');
                }
                if ($roundId <= 0 && $subAction !== 'blessing_hide') {
                    $room = $rt['repo']->findRoomState($configId, $isRehearsal);
                    $roundId = (int)($room['active_round_id'] ?? 0);
                }
                if ($roundId <= 0 && $subAction !== 'blessing_hide') {
                    $next = $rt['repo']->findNextWaitingRound($configId, $isRehearsal);
                    $roundId = $next !== null ? (int)$next['id'] : 0;
                }
                $targetRound = $roundId > 0 ? $rt['repo']->findRound($roundId) : null;
                $inferredGameType = InteractGameRegistry::GAME_SHAKE;
                if (str_starts_with($subAction, 'draw_')) {
                    $inferredGameType = InteractGameRegistry::GAME_LUCKY_DRAW;
                } elseif (str_starts_with($subAction, 'rps_')) {
                    $inferredGameType = InteractGameRegistry::GAME_RPS_KNOCKOUT;
                } elseif (str_starts_with($subAction, 'blessing_')) {
                    $inferredGameType = InteractGameRegistry::GAME_BLESSING_WALL;
                }
                if ($subAction === 'blessing_hide') {
                    $gameType = InteractGameRegistry::GAME_BLESSING_WALL;
                } elseif ($targetRound !== null) {
                    $gameType = InteractGameRegistry::normalizeGameType($targetRound['game_type'] ?? $inferredGameType);
                } else {
                    $gameType = InteractGameRegistry::normalizeGameType($input['game_type'] ?? $inferredGameType);
                }
                $handler = InteractGameRegistry::getHandler($gameType);
                if ($handler === null) {
                    throw new \RuntimeException('当前游戏类型暂不支持控场动作: ' . $gameType);
                }
                return $handler->handleHostAction([
                    'config_id' => $configId,
                    'is_rehearsal' => $isRehearsal,
                    'round_id' => $roundId,
                    'now_ms' => $nowMs,
                    'rt' => $rt,
                ], $subAction, $input);

            default:
                throw new \RuntimeException('不支持的控场动作: ' . $action);
        }
    }

    public static function verifyPrizeClaim(
        int $configId,
        bool $isRehearsal,
        string $claimCode,
        string $verifierType,
        int $verifierId
    ): array {
        $repo = new ProductionShakeRoundRepository();
        $res = $repo->verifyPrizeClaimAtomic($configId, $isRehearsal, $claimCode, $verifierType, $verifierId);
        $messageMap = [
            'OK' => '核销成功',
            'EMPTY_CLAIM_CODE' => '请输入 4 位领奖码',
            'CLAIM_CODE_NOT_FOUND' => '未找到该领奖码，请核对当前模式（正式/彩排）或数字',
            'ALREADY_VERIFIED' => '该领奖码已核销，请勿重复发奖',
        ];
        $code = (string)($res['code'] ?? '');
        $res['message'] = $messageMap[$code] ?? '核销失败，请稍后重试';
        if (!empty($res['record'])) {
            $openid = (string)($res['record']['openid'] ?? '');
            $guest = OrderWeddingInteractGuest::where('config_id', $configId)
                ->where('is_rehearsal', $isRehearsal ? 1 : 0)
                ->where('openid', $openid)
                ->find();
            $round = OrderWeddingInteractRound::find((int)($res['record']['round_id'] ?? 0));
            $res['record']['guest_key'] = self::publicGuestKey($configId, $isRehearsal, $openid);
            unset($res['record']['openid']);
            $res['guest'] = $guest ? self::formatGuestProfile($guest) : null;
            $res['prize_name'] = $round ? (string)$round->prize_name : '';
            $res['round_title'] = $round ? (string)$round->title : '';
            if ((int)($res['record']['prize_verified_at'] ?? 0) > 0) {
                $res['verified_at'] = (int)$res['record']['prize_verified_at'];
                $res['verified_by_type'] = (string)($res['record']['prize_verified_by_type'] ?? '');
            }
        }
        return $res;
    }

    /**
     * 主屏定期上报设备准备状态，过期后显示离线。
     */
    public static function recordStageCheck(int $id, bool $mode, array $input): void
    {
        try {
            self::createRedisConnection()->setex('la:wshake:stage_check:' . $id . ':' . (int)$mode, 30,
                json_encode(['qr' => !empty($input['qr_ready']), 'audio' => !empty($input['audio_ready']),
                    'photo' => !empty($input['photo_ready'])]));
        } catch (\Throwable $e) {
            // 自检状态写入失败时，仍允许主屏拉取现场数据。
        }
    }

    public static function precheck(int $configId): array
    {
        $config = OrderWeddingInteractConfig::find($configId);
        if (!$config) {
            throw new \RuntimeException('互动房间不存在');
        }
        $isRehearsal = (string)$config->current_mode === OrderWeddingInteractConfig::MODE_REHEARSAL;

        $redisOk = false;
        $redisMsg = '';
        $stage = [];
        try {
            $redis = self::createRedisConnection();
            $redisOk = (bool)$redis->ping();
            $stage = json_decode((string)$redis->get('la:wshake:stage_check:' . $configId . ':' . (int)$isRehearsal), true) ?: [];
            $redisMsg = $redisOk ? 'Redis 连接正常' : 'Redis Ping 异常';
        } catch (\Throwable $e) {
            $redisMsg = 'Redis 不可用: ' . $e->getMessage();
        }

        $wsHost = (string)(getenv('INTERACT_WS_HOST') ?: '127.0.0.1');
        $wsPort = (int)(getenv('INTERACT_WS_PORT') ?: 2346);
        $wsOk = false;
        $fp = @fsockopen($wsHost, $wsPort, $errno, $errstr, 0.4);
        if (is_resource($fp)) {
            $wsOk = true;
            fclose($fp);
        }

        $waitingCount = (int)OrderWeddingInteractRound::where('config_id', $configId)
            ->where('is_rehearsal', $isRehearsal ? 1 : 0)
            ->where('status', 'waiting')
            ->count();

        $items = [
            ['key' => 'config_enabled', 'label' => '互动开关已启用', 'ok' => (int)$config->enabled === 1, 'detail' => (int)$config->enabled === 1 ? '已开启' : '未开启'],
            ['key' => 'redis_health', 'label' => 'Redis 实时计分引擎', 'ok' => $redisOk, 'detail' => $redisMsg],
            ['key' => 'ws_gateway', 'label' => 'Workerman 实时推送网关', 'ok' => $wsOk, 'detail' => $wsOk ? "在线 ({$wsHost}:{$wsPort})" : '离线（将自动回退 HTTP 兜底）'],
            ['key' => 'waiting_round', 'label' => '待开赛轮次就绪', 'ok' => $waitingCount > 0, 'detail' => "待开赛 {$waitingCount} 轮"],
            ['key' => 'max_players', 'label' => '容量护栏配置', 'ok' => (int)$config->max_players > 0, 'detail' => "单场上限 {$config->max_players} 人 / 全服上限 " . self::getGlobalMaxActivePlayers() . ' 人'],
            ['key' => 'join_mode', 'label' => '宾客入场与审核策略', 'ok' => true, 'detail' => (string)$config->join_mode === OrderWeddingInteractConfig::JOIN_QUICK ? '快速入场（0 审核等待）' : '标准资料审核（600ms 舱壁降级保护）'],
        ];

        $prizeQuery = OrderWeddingInteractRound::where('config_id', $configId)
            ->where('is_rehearsal', (int)$isRehearsal)->where('status', 'waiting')
            ->where('winner_limit', '>', 0)->where('prize_name', '');
        if (self::hasSchemaColumn('order_wedding_interact_round', 'game_type')) {
            $prizeQuery->where('game_type', '<>', InteractGameRegistry::GAME_LIGHT);
        }
        $noPrize = $prizeQuery->count();
        $hasPhoto = self::getRoomVisualSettings($configId)['bg_image_url'] !== '';
        $items[] = ['key' => 'stage', 'label' => '主屏在线', 'ok' => (bool)$stage,
            'detail' => $stage ? '最近 30 秒收到主屏状态' : '请打开主屏，稍后重新检查'];
        $items[] = ['key' => 'qr', 'label' => '扫码入口', 'ok' => !empty($stage['qr']),
            'detail' => !empty($stage['qr']) ? '主屏已加载二维码，请现场试扫' : '尚未确认二维码加载'];
        $items[] = ['key' => 'sound', 'label' => '婚礼音效', 'ok' => !empty($stage['audio']),
            'detail' => !empty($stage['audio']) ? '主屏已解锁音效' : '主屏未连接、静音或尚未解锁'];
        $items[] = ['key' => 'photo', 'label' => '新人合影', 'ok' => !$hasPhoto || !empty($stage['photo']),
            'detail' => !$hasPhoto ? '未配置，使用姓名和主题光影' : (!empty($stage['photo']) ? '主屏已加载' : '主屏尚未确认合影加载')];
        $items[] = ['key' => 'prizes', 'label' => '奖品配置', 'ok' => !$noPrize,
            'detail' => $noPrize ? "有 {$noPrize} 轮未填写奖品名称" : '待开启的有奖轮次已检查'];
        $allCriticalOk = !in_array(false, array_column($items, 'ok'), true);
        return [
            'ready' => $allCriticalOk,
            'current_mode' => (string)$config->current_mode,
            'items' => $items,
            'checked_at' => time(),
        ];
    }

    // ------------------------------------------------------------------
    // 5. 成绩查询、获客漏斗 30 天末次归因与团队名片
    // ------------------------------------------------------------------

    public static function listRecords(int $configId, array $filters = []): array
    {
        $query = OrderWeddingInteractRecord::where('config_id', $configId);
        if (isset($filters['is_rehearsal']) && $filters['is_rehearsal'] !== '') {
            $query->where('is_rehearsal', !empty($filters['is_rehearsal']) ? 1 : 0);
        }
        if (!empty($filters['round_id'])) {
            $query->where('round_id', (int)$filters['round_id']);
        }
        if (isset($filters['is_winner']) && $filters['is_winner'] !== '') {
            $query->where('is_winner', !empty($filters['is_winner']) ? 1 : 0);
        }
        if (!empty($filters['claim_code'])) {
            $query->where('claim_code', trim((string)$filters['claim_code']));
        }

        $page = max(1, (int)($filters['page'] ?? 1));
        $limit = max(1, min(100, (int)($filters['limit'] ?? 20)));
        $total = (int)$query->count();
        $rows = $query->order('round_id', 'desc')->order('raw_rank_no', 'asc')->page($page, $limit)->select()->toArray();

        $openids = array_values(array_unique(array_column($rows, 'openid')));
        $guestMap = [];
        if (!empty($openids)) {
            $guests = OrderWeddingInteractGuest::where('config_id', $configId)->whereIn('openid', $openids)->select();
            foreach ($guests as $g) {
                $guestMap[(int)$g->is_rehearsal . ':' . (string)$g->openid] = self::formatGuestProfile($g);
            }
        }
        $roundIds = array_values(array_unique(array_filter(array_map('intval', array_column($rows, 'round_id')))));
        $roundMap = [];
        if (!empty($roundIds)) {
            $roundRows = OrderWeddingInteractRound::where('config_id', $configId)
                ->whereIn('id', $roundIds)
                ->select()
                ->toArray();
            foreach ($roundRows as $rr) {
                $roundMap[(int)$rr['id']] = [
                    'title' => (string)($rr['title'] ?? ''),
                    'game_type' => InteractGameRegistry::normalizeGameType($rr['game_type'] ?? InteractGameRegistry::GAME_SHAKE),
                    'prize_name' => (string)($rr['prize_name'] ?? ''),
                ];
            }
        }
        foreach ($rows as &$r) {
            $r['guest'] = $guestMap[(int)$r['is_rehearsal'] . ':' . (string)$r['openid']] ?? null;
            $r['guest_key'] = self::publicGuestKey($configId, !empty($r['is_rehearsal']), (string)($r['openid'] ?? ''));
            $rid = (int)($r['round_id'] ?? 0);
            $rMeta = $roundMap[$rid] ?? null;
            $r['round_title'] = $rMeta !== null ? (string)$rMeta['title'] : '';
            $r['game_type'] = $rMeta !== null ? (string)$rMeta['game_type'] : InteractGameRegistry::GAME_SHAKE;
            $r['prize_name'] = $rMeta !== null ? (string)$rMeta['prize_name'] : '';
            $decodedDetail = null;
            if (!empty($r['detail_json']) && is_string($r['detail_json'])) {
                $tmpDetail = json_decode($r['detail_json'], true);
                if (is_array($tmpDetail)) {
                    $decodedDetail = $tmpDetail;
                }
            }
            $r['detail'] = $decodedDetail;
            unset($r['openid']);
        }
        unset($r);

        return ['total' => $total, 'page' => $page, 'limit' => $limit, 'lists' => $rows];
    }

    public static function recordGuestFunnelEvent(int $configId, string $openid, string $event, int $userId = 0, int $orderId = 0): void
    {
        if (!in_array($event, self::PUBLIC_FUNNEL_EVENTS, true)) {
            throw new \RuntimeException('无效的漏斗事件类型');
        }
        self::recordFunnelEvent($configId, $openid, $event, $userId, $orderId);
    }

    public static function recordFunnelEvent(
        int $configId,
        string $openid,
        string $event,
        int $userId = 0,
        int $orderId = 0,
        int $weddingId = 0
    ): void {
        if (!in_array($event, self::ALL_FUNNEL_EVENTS, true)) {
            throw new \RuntimeException('无效的漏斗事件类型');
        }
        $openid = trim($openid);
        if ($configId <= 0 || $openid === '') {
            return;
        }
        $colMap = [
            'scan' => 'scan_at',
            'joined' => 'joined_at',
            'played' => 'played_at',
            'card_click' => 'card_click_at',
            'staff_view' => 'staff_view_at',
            'schedule_query' => 'schedule_query_at',
            'registered' => 'registered_at',
        ];
        $now = time();
        $row = OrderWeddingInteractFunnel::where('config_id', $configId)->where('openid', $openid)->find();
        if (!$row) {
            $data = [
                'config_id' => $configId,
                'wedding_id' => $weddingId,
                'openid' => $openid,
                'user_id' => max(0, $userId),
                'booked_order_id' => max(0, $orderId),
                'last_touch_at' => $now,
                'create_time' => $now,
                'update_time' => $now,
            ];
            if (isset($colMap[$event])) {
                $data[$colMap[$event]] = $now;
            }
            try {
                OrderWeddingInteractFunnel::create($data);
            } catch (\Throwable $e) {
                // 并发首次插入冲突则回查更新
                $row = OrderWeddingInteractFunnel::where('config_id', $configId)->where('openid', $openid)->find();
            }
            if (!$row) {
                return;
            }
        }

        if ($userId > 0 && (int)$row->user_id === 0) {
            $row->user_id = $userId;
        }
        if ($orderId > 0 && (int)$row->booked_order_id === 0) {
            $row->booked_order_id = $orderId;
        }
        if (isset($colMap[$event]) && (int)$row->{$colMap[$event]} === 0) {
            $row->{$colMap[$event]} = $now;
        }
        $row->last_touch_at = $now;
        $row->update_time = $now;
        $row->save();
    }

    /**
     * #7 参玩归因：正式轮次结算成功后批量为本轮实际参与摇动（score > 0 或 final_acked = 1）的宾客写入 played_at。
     *
     * @param string[] $openids
     */
    public static function recordFunnelPlayedBatch(int $configId, array $openids, int $weddingId = 0): void
    {
        if ($configId <= 0) {
            return;
        }
        $clean = [];
        foreach ($openids as $openid) {
            $oid = trim((string)$openid);
            if ($oid !== '') {
                $clean[$oid] = true;
            }
        }
        $openids = array_keys($clean);
        if (empty($openids)) {
            return;
        }

        $now = time();
        $rows = OrderWeddingInteractFunnel::where('config_id', $configId)
            ->whereIn('openid', $openids)
            ->select();
        $existingMap = [];
        foreach ($rows as $row) {
            $existingMap[(string)$row->openid] = $row;
        }

        // 已存在且 played_at = 0 -> 补写 played_at 并刷新末次互动时间
        if (!empty($existingMap)) {
            $unplayedNew = [];
            $unplayedOld = [];
            foreach ($existingMap as $oid => $row) {
                if ((int)$row->played_at === 0) {
                    $unplayedNew[] = $oid;
                } else {
                    $unplayedOld[] = $oid;
                }
            }
            if (!empty($unplayedNew)) {
                OrderWeddingInteractFunnel::where('config_id', $configId)
                    ->whereIn('openid', $unplayedNew)
                    ->where('played_at', 0)
                    ->update([
                        'played_at' => $now,
                        'last_touch_at' => $now,
                        'update_time' => $now,
                    ]);
            }
            if (!empty($unplayedOld)) {
                OrderWeddingInteractFunnel::where('config_id', $configId)
                    ->whereIn('openid', $unplayedOld)
                    ->update([
                        'last_touch_at' => $now,
                        'update_time' => $now,
                    ]);
            }
        }

        // 不存在漏斗记录的 openid 逐条补建
        foreach ($openids as $oid) {
            if (isset($existingMap[$oid])) {
                continue;
            }
            try {
                OrderWeddingInteractFunnel::create([
                    'config_id' => $configId,
                    'wedding_id' => max(0, $weddingId),
                    'openid' => $oid,
                    'user_id' => 0,
                    'booked_order_id' => 0,
                    'scan_at' => $now,
                    'joined_at' => $now,
                    'played_at' => $now,
                    'last_touch_at' => $now,
                    'create_time' => $now,
                    'update_time' => $now,
                ]);
            } catch (\Throwable $e) {
                // 并发主键冲突兜底补更新 played_at
                try {
                    OrderWeddingInteractFunnel::where('config_id', $configId)
                        ->where('openid', $oid)
                        ->where('played_at', 0)
                        ->update([
                            'played_at' => $now,
                            'last_touch_at' => $now,
                            'update_time' => $now,
                        ]);
                } catch (\Throwable $ignored) {
                }
            }
        }
    }

    /**
     * 30 天末次互动归因（Last-Touch）：用户注册或成单时按 openid 回绑最近一次互动记录。
     */
    public static function bindFunnelUserByOpenid(string $openid, int $userId, int $bookedOrderId = 0): ?int
    {
        $openid = trim($openid);
        if ($openid === '' || $userId <= 0) {
            return null;
        }
        $cutoff = time() - self::FUNNEL_WINDOW_SECONDS;
        $candidates = OrderWeddingInteractFunnel::where('openid', $openid)
            ->where('last_touch_at', '>=', $cutoff)
            ->order('last_touch_at', 'desc')
            ->limit(20)
            ->select();
        $latest = null;
        foreach ($candidates as $candidate) {
            if ($bookedOrderId > 0) {
                $cfg = OrderWeddingInteractConfig::find((int)$candidate->config_id);
                if ($cfg && (int)$cfg->order_id === $bookedOrderId) {
                    // 主办新人给本场婚礼自己付尾款：排除自归因，继续寻找下一条符合条件记录
                    continue;
                }
            }
            $latest = $candidate;
            break;
        }
        if (!$latest) {
            return null;
        }
        $now = time();
        $latest->user_id = $userId;
        if ((int)$latest->registered_at === 0) {
            $latest->registered_at = $now;
        }
        if ($bookedOrderId > 0 && (int)$latest->booked_order_id === 0) {
            $latest->booked_order_id = $bookedOrderId;
        }
        $latest->update_time = $now;
        $latest->save();
        return (int)$latest->id;
    }

    /**
     * #7 成单归因：按平台用户 ID（或该用户在 UserAuth 表中的全部 openid）回绑 30 天窗口内的互动记录。
     * 排除归因到本场婚礼自身 config.order_id 的自归因误算。
     */
    public static function bindFunnelOrderByUserId(int $userId, int $orderId): ?int
    {
        if ($userId <= 0 || $orderId <= 0) {
            return null;
        }
        $openids = [];
        try {
            $raw = UserAuth::where('user_id', $userId)->column('openid');
            foreach ((array)$raw as $oid) {
                $oid = trim((string)$oid);
                if ($oid !== '') {
                    $openids[$oid] = true;
                }
            }
        } catch (\Throwable $e) {
            $openids = [];
        }
        $openids = array_keys($openids);

        $cutoff = time() - self::FUNNEL_WINDOW_SECONDS;
        $query = OrderWeddingInteractFunnel::where('last_touch_at', '>=', $cutoff)
            ->where(function ($q) use ($userId, $openids) {
                $q->where('user_id', $userId);
                if (!empty($openids)) {
                    $q->whereOr('openid', 'in', $openids);
                }
            })
            ->order('last_touch_at', 'desc')
            ->limit(20);
        $candidates = $query->select();

        $now = time();
        foreach ($candidates as $row) {
            $cfg = OrderWeddingInteractConfig::find((int)$row->config_id);
            if ($cfg && (int)$cfg->order_id === $orderId) {
                continue;
            }
            if ((int)$row->user_id === 0) {
                $row->user_id = $userId;
            }
            if ((int)$row->registered_at === 0) {
                $row->registered_at = $now;
            }
            if ((int)$row->booked_order_id === 0) {
                $row->booked_order_id = $orderId;
            }
            $row->update_time = $now;
            $row->save();
            return (int)$row->id;
        }
        return null;
    }

    public static function getFunnelStats(int $configId): array
    {
        $base = OrderWeddingInteractFunnel::where('config_id', $configId);
        return [
            'scan_count' => (int)(clone $base)->where('scan_at', '>', 0)->count(),
            'joined_count' => (int)(clone $base)->where('joined_at', '>', 0)->count(),
            'played_count' => (int)(clone $base)->where('played_at', '>', 0)->count(),
            'card_click_count' => (int)(clone $base)->where('card_click_at', '>', 0)->count(),
            'staff_view_count' => (int)(clone $base)->where('staff_view_at', '>', 0)->count(),
            'schedule_query_count' => (int)(clone $base)->where('schedule_query_at', '>', 0)->count(),
            'registered_count' => (int)(clone $base)->where('registered_at', '>', 0)->count(),
            'booked_count' => (int)(clone $base)->where('booked_order_id', '>', 0)->count(),
        ];
    }

    /**
     * 完赛团队名片与声音纪念卡入口（仅当主舱 memorial_status === 'published' 时暴露纪念卡分享 token）。
     */
    public static function getTeamCard(int $configId): array
    {
        $config = OrderWeddingInteractConfig::find($configId);
        if (!$config) {
            throw new \RuntimeException('互动房间不存在');
        }
        $workspace = OrderWeddingWorkspace::find((int)$config->workspace_id);
        $orderId = (int)$config->order_id;
        $staffIds = OrderItem::where('order_id', $orderId)->where('staff_id', '>', 0)->column('staff_id');
        $staffIds = array_values(array_unique(array_map('intval', is_array($staffIds) ? $staffIds : [])));

        $staffList = [];
        if (!empty($staffIds)) {
            $rows = Staff::whereIn('id', $staffIds)
                ->field('id, name, avatar, list_intro, category_id')
                ->append(['category_name'])
                ->select()
                ->toArray();
            foreach ($rows as $row) {
                $staffList[] = [
                    'staff_id' => (int)$row['id'],
                    'name' => (string)($row['name'] ?? ''),
                    'avatar' => !empty($row['avatar']) ? FileService::getFileUrl((string)$row['avatar']) : '',
                    'category_name' => (string)($row['category_name'] ?? ''),
                    'list_intro' => (string)($row['list_intro'] ?? ''),
                ];
            }
        }

        $memorialPublished = $workspace && (string)$workspace->memorial_status === OrderWeddingWorkspace::MEMORIAL_PUBLISHED;
        return [
            'config_id' => $configId,
            'staff_list' => $staffList,
            'memorial_available' => $memorialPublished,
            'memorial_share_token' => $memorialPublished ? (string)($workspace->couple_share_token ?? '') : '',
        ];
    }

    // ------------------------------------------------------------------
    // 内部辅助方法
    // ------------------------------------------------------------------

    public static function getGlobalMaxActivePlayers(): int
    {
        try {
            $val = (int)ConfigService::get('interact', 'global_max_active_players', self::GLOBAL_DEFAULT_MAX_ACTIVE);
        } catch (\Throwable $e) {
            $val = self::GLOBAL_DEFAULT_MAX_ACTIVE;
        }
        return max(100, min(10000, $val));
    }

    private static function resolvePublicDomain(): string
    {
        $domain = '';
        try {
            $domain = rtrim((string)request()->domain(), '/');
        } catch (\Throwable $e) {
            $domain = '';
        }
        if ($domain !== '' && preg_match('#^https?://[^/]+#i', $domain) !== 1) {
            $domain = '';
        }
        return $domain;
    }

    /**
     * @return array{config_id:int,is_rehearsal:bool,subject:string,role:string,exp_ms:int}
     */
    private static function requireTicketClaims(string $ticket, string $expectedRole): array
    {
        $claims = self::getTicketSigner()->verify($ticket);
        if ($claims === null || $claims['role'] !== $expectedRole) {
            throw new \RuntimeException('互动票据无效或已过期，请重新扫码');
        }
        return $claims;
    }

    private static function isDefaultRandomNickname(string $nickname): bool
    {
        $trimmed = trim($nickname);
        if ($trimmed === '') {
            return true;
        }
        return preg_match('/^(幸运宾客|宾客)\d+$/u', $trimmed) === 1;
    }

    /**
     * @return array{nickname:string,avatar:string}
     */
    private static function resolvePlatformUserProfile(int $userId): array
    {
        if ($userId <= 0) {
            return ['nickname' => '', 'avatar' => ''];
        }
        try {
            $user = User::find($userId);
            if (!$user) {
                return ['nickname' => '', 'avatar' => ''];
            }
            $nickname = trim((string)$user->getData('nickname'));
            if ($nickname !== '') {
                $nickname = mb_substr($nickname, 0, 24);
            }
            $avatar = trim((string)$user->getData('avatar'));
            return [
                'nickname' => $nickname,
                'avatar' => $avatar,
            ];
        } catch (\Throwable $e) {
            return ['nickname' => '', 'avatar' => ''];
        }
    }

    private static function toUnixTimestamp(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (int)$value;
        }
        $str = trim((string)$value);
        if ($str === '') {
            return 0;
        }
        $ts = strtotime($str);
        return $ts !== false ? (int)$ts : 0;
    }

    private static function findOrCreateGuest(
        OrderWeddingInteractConfig $config,
        bool $isRehearsal,
        string $openid,
        int $userId = 0
    ): OrderWeddingInteractGuest {
        $configId = (int)$config->id;
        $reh = $isRehearsal ? 1 : 0;
        $platformProfile = self::resolvePlatformUserProfile($userId);
        $guest = OrderWeddingInteractGuest::where('config_id', $configId)
            ->where('is_rehearsal', $reh)
            ->where('openid', $openid)
            ->find();
        if ($guest) {
            $dirty = false;
            if ($userId > 0 && (int)$guest->user_id === 0) {
                $guest->user_id = $userId;
                $dirty = true;
            }
            if ($platformProfile['nickname'] !== ''
                && self::isDefaultRandomNickname((string)$guest->display_nickname)
                && self::isDefaultRandomNickname((string)$guest->nickname)
            ) {
                $guest->nickname = $platformProfile['nickname'];
                $guest->display_nickname = $platformProfile['nickname'];
                $guest->nickname_audit_status = 'approved';
                $dirty = true;
            }
            if ($platformProfile['avatar'] !== ''
                && trim((string)$guest->avatar) === ''
                && trim((string)$guest->display_avatar) === ''
            ) {
                $guest->avatar = $platformProfile['avatar'];
                $guest->display_avatar = $platformProfile['avatar'];
                $guest->avatar_audit_status = 'approved';
                $dirty = true;
            }
            if ($dirty) {
                $guest->update_time = time();
                $guest->save();
                self::syncGuestProfileCache($guest);
            }
            return $guest;
        }

        $maxSeq = (int)(OrderWeddingInteractGuest::where('config_id', $configId)->where('is_rehearsal', $reh)->max('seq_no') ?: 0);
        try {
            $seqNo = self::buildRuntime()['store']->nextGuestSeqNo($configId, $isRehearsal, $maxSeq);
        } catch (\Throwable $e) {
            $seqNo = $maxSeq + 1;
        }
        $fallbackNick = '幸运宾客' . str_pad((string)$seqNo, 3, '0', STR_PAD_LEFT);
        $initNick = $platformProfile['nickname'] !== '' ? $platformProfile['nickname'] : $fallbackNick;
        $initAvatar = $platformProfile['avatar'];
        $now = time();
        try {
            $created = OrderWeddingInteractGuest::create([
                'config_id' => $configId,
                'is_rehearsal' => $reh,
                'seq_no' => $seqNo,
                'user_id' => max(0, $userId),
                'openid' => $openid,
                'nickname' => $initNick,
                'nickname_audit_status' => 'approved',
                'display_nickname' => $initNick,
                'avatar' => $initAvatar,
                'avatar_audit_status' => 'approved',
                'display_avatar' => $initAvatar,
                'create_time' => $now,
                'update_time' => $now,
            ]);
            self::syncGuestProfileCache($created);
            return $created;
        } catch (\Throwable $e) {
            $existing = OrderWeddingInteractGuest::where('config_id', $configId)
                ->where('is_rehearsal', $reh)
                ->where('openid', $openid)
                ->find();
            if ($existing) {
                self::syncGuestProfileCache($existing);
                return $existing;
            }
            throw $e;
        }
    }

    public static function syncGuestProfileCache(OrderWeddingInteractGuest $guest, ?ShakeStoreInterface $store = null): void
    {
        try {
            $targetStore = $store ?? self::buildRuntime()['store'];
            $targetStore->upsertGuestProfile(
                (int)$guest->config_id,
                !empty($guest->is_rehearsal),
                (string)$guest->openid,
                self::formatGuestProfile($guest)
            );
        } catch (\Throwable $e) {
            // 宾客公开档案热缓存同步失败非致命，不阻断主流程
        }
    }

    public static function publishGuestAvatarUpdated(OrderWeddingInteractGuest $guest): void
    {
        try {
            self::publishSafe(
                (int)$guest->config_id,
                !empty($guest->is_rehearsal),
                'guest_avatar_updated',
                ['guest' => self::formatGuestProfile($guest)]
            );
        } catch (\Throwable $e) {
            // 头像过审事件推送失败非致命，不阻断审核回调
        }
    }

    private static function syncScreenSceneCache(
        int $configId,
        bool $isRehearsal,
        string $scene,
        ?ShakeStoreInterface $store = null
    ): void {
        try {
            $targetStore = $store ?? self::buildRuntime()['store'];
            $targetStore->setRoomScreenScene($configId, $isRehearsal, $scene);
        } catch (\Throwable $e) {
            // 大屏场景缓存写入失败非致命，不阻断主流程
        }
    }

    private static function formatGuestProfile(OrderWeddingInteractGuest $guest): array
    {
        $dispAvatar = trim((string)$guest->display_avatar);
        if ($dispAvatar !== '' && !preg_match('#^https?://#i', $dispAvatar)) {
            try {
                $dispAvatar = FileService::getFileUrl($dispAvatar);
            } catch (\Throwable $e) {
                // 保留相对路径
            }
        }
        return [
            'guest_key' => self::publicGuestKey((int)$guest->config_id, !empty($guest->is_rehearsal), (string)$guest->openid),
            'seq_no' => (int)$guest->seq_no,
            'display_nickname' => (string)$guest->display_nickname,
            'nickname_audit_status' => (string)$guest->nickname_audit_status,
            'display_avatar' => $dispAvatar,
            'avatar_audit_status' => (string)$guest->avatar_audit_status,
        ];
    }

    private static function attachGuestProfilesToScreenState(int $configId, bool $isRehearsal, array $state): array
    {
        $openids = [];
        foreach ((array)($state['top'] ?? []) as $item) {
            if (!empty($item['openid'])) {
                $openids[] = (string)$item['openid'];
            }
        }
        if (is_array($state['final_snapshot'] ?? null)) {
            $state['final_snapshot'] = self::enrichSnapshotWithGuestProfiles($configId, $isRehearsal, $state['final_snapshot']);
        }
        $profileMap = self::loadGuestProfileMap($configId, $isRehearsal, $openids);
        if (isset($state['top']) && is_array($state['top'])) {
            foreach ($state['top'] as &$item) {
                if (!is_array($item)) {
                    continue;
                }
                $oid = (string)($item['openid'] ?? '');
                if ($oid !== '') {
                    $item['guest_key'] = $profileMap[$oid]['guest_key'] ?? self::publicGuestKey($configId, $isRehearsal, $oid);
                    $item['seq_no'] = (int)($profileMap[$oid]['seq_no'] ?? 0);
                    $item['display_nickname'] = $profileMap[$oid]['display_nickname'] ?? ($item['display_nickname'] ?? '幸运宾客');
                    $item['display_avatar'] = $profileMap[$oid]['display_avatar'] ?? ($item['display_avatar'] ?? '');
                }
                unset($item['openid'], $item['id']);
            }
            unset($item);
        }
        return $state;
    }

    private static function enrichSnapshotWithGuestProfiles(int $configId, bool $isRehearsal, array $snapshot): array
    {
        $openids = [];
        foreach (['top10', 'winners'] as $k) {
            foreach ((array)($snapshot[$k] ?? []) as $row) {
                if (!empty($row['openid'])) {
                    $openids[] = (string)$row['openid'];
                }
            }
        }
        $profileMap = self::loadGuestProfileMap($configId, $isRehearsal, $openids);
        foreach (['top10', 'winners'] as $k) {
            if (!isset($snapshot[$k]) || !is_array($snapshot[$k])) {
                continue;
            }
            foreach ($snapshot[$k] as &$row) {
                if (!is_array($row)) {
                    continue;
                }
                $oid = (string)($row['openid'] ?? '');
                if ($oid !== '') {
                    $row['guest_key'] = $profileMap[$oid]['guest_key'] ?? self::publicGuestKey($configId, $isRehearsal, $oid);
                    $row['seq_no'] = (int)($profileMap[$oid]['seq_no'] ?? ($row['seq_no'] ?? 0));
                    $row['display_nickname'] = $profileMap[$oid]['display_nickname'] ?? ($row['display_nickname'] ?? '幸运宾客');
                    $row['display_avatar'] = $profileMap[$oid]['display_avatar'] ?? ($row['display_avatar'] ?? '');
                } else {
                    $row['guest_key'] = (string)($row['guest_key'] ?? '');
                    $row['seq_no'] = (int)($row['seq_no'] ?? 0);
                    $row['display_nickname'] = (string)($row['display_nickname'] ?? '幸运宾客');
                    $row['display_avatar'] = (string)($row['display_avatar'] ?? '');
                }
            }
            unset($row);
        }
        return WeddingShakeEngine::anonymizePublicSnapshot(
            $snapshot,
            static fn (string $oid): string => self::publicGuestKey($configId, $isRehearsal, $oid)
        );
    }

    /**
     * @param string[] $openids
     * @return array<string,array<string,mixed>>
     */
    private static function loadGuestProfileMap(int $configId, bool $isRehearsal, array $openids): array
    {
        $openids = array_values(array_unique(array_filter($openids)));
        if (empty($openids)) {
            return [];
        }
        $rows = OrderWeddingInteractGuest::where('config_id', $configId)
            ->where('is_rehearsal', $isRehearsal ? 1 : 0)
            ->whereIn('openid', $openids)
            ->select();
        $map = [];
        foreach ($rows as $g) {
            $map[(string)$g->openid] = self::formatGuestProfile($g);
        }
        return $map;
    }

    /**
     * 读取单场大屏视觉自定义配置（自定义背景图 + 遮罩浓度），复用配置表无需改表结构。
     *
     * @return array{bg_image:string,bg_image_url:string,bg_opacity:int}
     */
    public static function getRoomVisualSettings(int $configId): array
    {
        $bgImage = '';
        $bgOpacity = 45;
        if ($configId > 0) {
            try {
                $raw = ConfigService::get('interact_screen_visual', 'cfg_' . $configId, '');
                if (is_string($raw) && trim($raw) !== '') {
                    $decoded = json_decode($raw, true);
                    if (is_array($decoded)) {
                        $bgImage = trim((string)($decoded['bg_image'] ?? ''));
                        if (isset($decoded['bg_opacity'])) {
                            $bgOpacity = max(0, min(85, (int)$decoded['bg_opacity']));
                        }
                    }
                } elseif (is_array($raw)) {
                    $bgImage = trim((string)($raw['bg_image'] ?? ''));
                    if (isset($raw['bg_opacity'])) {
                        $bgOpacity = max(0, min(85, (int)$raw['bg_opacity']));
                    }
                }
            } catch (\Throwable $e) {
                // 配置表不可用时静默回退默认主题背景
            }
        }
        $bgUrl = '';
        if ($bgImage !== '') {
            if (preg_match('#^https?://#i', $bgImage)) {
                $bgUrl = $bgImage;
            } else {
                try {
                    $bgUrl = FileService::getFileUrl($bgImage);
                } catch (\Throwable $e) {
                    $bgUrl = '/' . ltrim($bgImage, '/');
                }
            }
        }
        return [
            'bg_image' => $bgImage,
            'bg_image_url' => $bgUrl,
            'bg_opacity' => $bgOpacity,
        ];
    }

    /**
     * @param array{bg_image?:string,bg_opacity?:int} $patch
     * @return array{bg_image:string,bg_image_url:string,bg_opacity:int}
     */
    private static function saveRoomVisualSettings(int $configId, array $patch): array
    {
        $cur = self::getRoomVisualSettings($configId);
        $nextImage = array_key_exists('bg_image', $patch) ? trim((string)$patch['bg_image']) : $cur['bg_image'];
        $nextOpacity = array_key_exists('bg_opacity', $patch)
            ? max(0, min(85, (int)$patch['bg_opacity']))
            : $cur['bg_opacity'];
        try {
            ConfigService::set('interact_screen_visual', 'cfg_' . $configId, json_encode([
                'bg_image' => $nextImage,
                'bg_opacity' => $nextOpacity,
            ], JSON_UNESCAPED_UNICODE));
        } catch (\Throwable $e) {
            // 忽略测试隔离库无 config 表时的写入失败
        }
        $bgUrl = '';
        if ($nextImage !== '') {
            if (preg_match('#^https?://#i', $nextImage)) {
                $bgUrl = $nextImage;
            } else {
                try {
                    $bgUrl = FileService::getFileUrl($nextImage);
                } catch (\Throwable $e) {
                    $bgUrl = '/' . ltrim($nextImage, '/');
                }
            }
        }
        return [
            'bg_image' => $nextImage,
            'bg_image_url' => $bgUrl,
            'bg_opacity' => $nextOpacity,
        ];
    }

    /**
     * 现场大屏公开品牌展示信息（仅公开品牌名称/标语/Logo/官方二维码与本场服务团队公开姓名角色，绝不含私密字段）。
     */
    public static function getBrandShowcase(int $configId, int $orderId = 0): array
    {
        $name = '';
        $slogan = '';
        $logo = '';
        $oaQrcode = '';
        $mnpQrcode = '';
        try {
            $shopName = trim((string)ConfigService::get('website', 'shop_name', ''));
            if ($shopName !== '' && strcasecmp($shopName, 'likeadmin') !== 0) {
                $name = $shopName;
            }
            if ($name === '') {
                $pcTitle = trim((string)ConfigService::get('website', 'pc_title', ''));
                if ($pcTitle !== '' && strcasecmp($pcTitle, 'likeadmin') !== 0) {
                    $name = $pcTitle;
                }
            }
            $slogan = trim((string)ConfigService::get('website', 'shop_slogan', ''));
            if ($slogan === '') {
                $slogan = trim((string)ConfigService::get('website', 'pc_desc', ''));
            }
            $logoRaw = trim((string)ConfigService::get('website', 'pc_logo', ''));
            if ($logoRaw === '' || strpos($logoRaw, 'resource/image/adminapi/default/') === 0) {
                $logoRaw = trim((string)ConfigService::get('website', 'shop_logo', ''));
            }
            if ($logoRaw !== '' && strpos($logoRaw, 'resource/image/adminapi/default/') !== 0) {
                $logo = FileService::getFileUrl($logoRaw);
            }
            $oaRaw = trim((string)ConfigService::get('oa_setting', 'qr_code', ''));
            if ($oaRaw !== '') {
                $oaQrcode = FileService::getFileUrl($oaRaw);
            }
            $mnpRaw = trim((string)ConfigService::get('mnp_setting', 'qr_code', ''));
            if ($mnpRaw !== '') {
                $mnpQrcode = FileService::getFileUrl($mnpRaw);
            }
        } catch (\Throwable $e) {
            // 配置不可用时使用品牌兜底展示
        }

        if ($name === '') {
            $name = '格林社婚礼';
        }
        if ($slogan === '') {
            $slogan = '高端婚礼司仪 · 定制全案统筹';
        }

        $serviceTeam = [];
        if ($orderId > 0) {
            try {
                $staffIds = OrderItem::where('order_id', $orderId)->where('staff_id', '>', 0)->column('staff_id');
                $staffIds = array_values(array_unique(array_map('intval', is_array($staffIds) ? $staffIds : [])));
                if (!empty($staffIds)) {
                    $rows = Staff::whereIn('id', array_slice($staffIds, 0, 6))
                        ->field('id, name, avatar, category_id')
                        ->append(['category_name'])
                        ->select()
                        ->toArray();
                    foreach ($rows as $row) {
                        $avatar = '';
                        if (!empty($row['avatar'])) {
                            try {
                                $avatar = FileService::getFileUrl((string)$row['avatar']);
                            } catch (\Throwable $e) {
                                $avatar = (string)$row['avatar'];
                            }
                        }
                        $serviceTeam[] = [
                            'name' => (string)($row['name'] ?? ''),
                            'category_name' => (string)($row['category_name'] ?? '婚礼团队'),
                            'avatar' => $avatar,
                        ];
                    }
                }
            } catch (\Throwable $e) {
                // 团队读取失败不影响大屏启动
            }
        }

        return [
            'name' => $name,
            'slogan' => $slogan,
            'logo' => $logo,
            'oa_qrcode' => $oaQrcode,
            'mnp_qrcode' => $mnpQrcode,
            'service_team' => $serviceTeam,
        ];
    }

    private static function readScreenScene(int $configId, bool $isRehearsal): string
    {
        $sceneCol = $isRehearsal ? 'rehearsal_screen_scene' : 'live_screen_scene';
        $scene = (string)(OrderWeddingInteractConfig::where('id', $configId)->value($sceneCol) ?? '');
        return $scene !== '' ? $scene : 'welcome';
    }

    private static function updateScreenScene(int $configId, bool $isRehearsal, string $scene): void
    {
        $sceneCol = $isRehearsal ? 'rehearsal_screen_scene' : 'live_screen_scene';
        try {
            OrderWeddingInteractConfig::where('id', $configId)->update([
                $sceneCol => $scene,
                'update_time' => time(),
            ]);
        } catch (\Throwable $e) {
            // 场景同步失败不阻断主流程
        }
        self::syncScreenSceneCache($configId, $isRehearsal, $scene);
    }

    /**
     * 手动切换当前模式的活跃轮次（允许切到 waiting / finished / cancelled 轮次）。
     */
    private static function switchActiveRound(int $configId, bool $isRehearsal, int $roundId, array $rt): array
    {
        if ($roundId <= 0) {
            throw new \RuntimeException('缺少目标轮次 ID');
        }

        $store = $rt['store'];
        $meta = $store->getRoomMeta($configId, $isRehearsal);
        if ($meta !== null && in_array(WeddingShakeEngine::derivePhase($meta, self::nowMs()), self::ACTIVE_PHASES, true)) {
            return ['ok' => false, 'code' => 'ROUND_ALREADY_ACTIVE'];
        }

        $prefix = $isRehearsal ? 'rehearsal_' : 'live_';
        $roundCol = $prefix . 'active_round_id';
        $runCol = $prefix . 'active_run_instance_id';
        $statusCol = $prefix . 'status';
        $revCol = $prefix . 'state_rev';
        $sceneCol = $prefix . 'screen_scene';

        $round = null;
        $targetStatus = '';
        $nextRev = 1;
        $nextScene = 'welcome';
        $cfgRow = null;

        $txResult = Db::transaction(static function () use (
            $configId,
            $isRehearsal,
            $roundId,
            $roundCol,
            $runCol,
            $statusCol,
            $revCol,
            $sceneCol,
            &$round,
            &$targetStatus,
            &$nextRev,
            &$nextScene,
            &$cfgRow
        ): array {
            $cfgRow = Db::name('order_wedding_interact_config')->where('id', $configId)->lock(true)->find();
            if (!is_array($cfgRow) || empty($cfgRow)) {
                throw new \RuntimeException('互动房间不存在');
            }
            $curStatus = (string)($cfgRow[$statusCol] ?? 'waiting');
            if (in_array($curStatus, self::ACTIVE_PHASES, true)) {
                return ['ok' => false, 'code' => 'ROUND_ALREADY_ACTIVE'];
            }

            $round = Db::name('order_wedding_interact_round')->where('id', $roundId)->lock(true)->find();
            if (!is_array($round) || empty($round)
                || (int)($round['config_id'] ?? 0) !== $configId
                || (bool)($round['is_rehearsal'] ?? false) !== $isRehearsal
            ) {
                throw new \RuntimeException('目标轮次不存在或不属于当前模式');
            }

            $targetStatus = (string)($round['status'] ?? 'waiting');
            $targetRunId = $targetStatus === 'waiting' ? '' : (string)($round['run_instance_id'] ?? '');
            $nextRev = max(1, (int)($cfgRow[$revCol] ?? 1)) + 1;

            $curScene = (string)($cfgRow[$sceneCol] ?? 'welcome');
            $nextScene = $curScene;
            if ($targetStatus === 'finished') {
                $nextScene = 'result';
            } elseif ($targetStatus === 'waiting' && in_array($curScene, ['race', 'result'], true)) {
                $nextScene = 'waiting';
            } elseif ($targetStatus === 'cancelled' && $curScene === 'race') {
                $nextScene = 'waiting';
            }

            Db::name('order_wedding_interact_config')->where('id', $configId)->update([
                $roundCol => $roundId,
                $runCol => $targetRunId,
                $statusCol => $targetStatus,
                $revCol => $nextRev,
                $sceneCol => $nextScene,
                'update_time' => time(),
            ]);

            return ['ok' => true, 'code' => 'OK'];
        });

        if (empty($txResult['ok'])) {
            return $txResult;
        }

        $joinedCount = $targetStatus === 'waiting'
            ? (int)$store->getJoinedCount($configId, $isRehearsal, $roundId)
            : (int)($round['joined_count'] ?? 0);

        $roundGameType = InteractGameRegistry::normalizeGameType($round['game_type'] ?? InteractGameRegistry::GAME_SHAKE);
        $roundGameConfig = InteractGameRegistry::decodeRoundConfig($roundGameType, $round['game_config_json'] ?? null);

        $nextMeta = [
            'active_round_id' => $roundId,
            'active_run_instance_id' => (string)($round['run_instance_id'] ?? ''),
            'is_rehearsal' => $isRehearsal ? 1 : 0,
            'round_title' => (string)($round['title'] ?? ''),
            'prize_name' => (string)($round['prize_name'] ?? ''),
            'game_type' => $roundGameType,
            'game_config' => $roundGameConfig,
            'is_untimed' => InteractGameRegistry::isUntimed($roundGameType) ? 1 : 0,
            'status' => $targetStatus,
            'state_rev' => $nextRev,
            'duration_sec' => (int)($round['duration_sec'] ?? 30),
            'winner_limit' => (int)($round['winner_limit'] ?? 6),
            'allow_repeat_winner' => (int)($round['allow_repeat_winner'] ?? 0),
            'joined_count' => $joinedCount,
            'prepare_start_ms' => 0,
            'countdown_start_ms' => 0,
            'round_start_ms' => 0,
            'round_end_ms' => 0,
            'settle_at_ms' => 0,
        ];
        if ($targetStatus === 'waiting') {
            $nextMeta['active_run_instance_id'] = '';
        }

        $store->writeRoomMetaGuarded($configId, $isRehearsal, $nextMeta, false);
        self::syncScreenSceneCache($configId, $isRehearsal, $nextScene, $store);

        $finalSnapshot = null;
        if ($targetStatus === 'finished') {
            $snap = $store->getFinishedSnapshot($configId, $isRehearsal, $roundId);
            if (!is_array($snap) || empty($snap)) {
                $raw = (string)($round['top_snapshot_json'] ?? '');
                $decoded = $raw !== '' ? json_decode($raw, true) : [];
                $snap = is_array($decoded) ? $decoded : [];
            }
            $snap = WeddingShakeEngine::visibleDraw($store, $configId, $isRehearsal, $snap);
            $finalSnapshot = self::enrichSnapshotWithGuestProfiles($configId, $isRehearsal, $snap);
        }

        $publishPayload = [
            'round_id' => $roundId,
            'status' => $targetStatus,
            'state_rev' => $nextRev,
            'meta' => $nextMeta,
            'game_type' => $roundGameType,
            'game_config' => $roundGameConfig,
            'joined_count' => $joinedCount,
            'screen_scene' => $nextScene,
        ];
        if ($finalSnapshot !== null) {
            $publishPayload['final_snapshot'] = $finalSnapshot;
        }
        self::publishSafe($configId, $isRehearsal, 'round_switched', $publishPayload, $rt['redis'] ?? null);

        return [
            'ok' => true,
            'code' => 'OK',
            'round_id' => $roundId,
            'status' => $targetStatus,
            'state_rev' => $nextRev,
            'game_type' => $roundGameType,
            'game_config' => $roundGameConfig,
            'joined_count' => $joinedCount,
            'screen_scene' => $nextScene,
            'meta' => $nextMeta,
            'final_snapshot' => $finalSnapshot,
        ];
    }

    public static function publishRoomEvent(int $configId, bool $isRehearsal, string $event, array $extra = [], ?\Redis $redis = null): void
    {
        self::publishSafe($configId, $isRehearsal, $event, $extra, $redis);
    }

    public static function setRoomScreenScenePublic(int $configId, bool $isRehearsal, string $scene): void
    {
        self::updateScreenScene($configId, $isRehearsal, $scene);
    }

    /**
     * @param array<string,mixed> $snapshot
     * @return array<string,mixed>
     */
    public static function enrichPublicSnapshot(int $configId, bool $isRehearsal, array $snapshot): array
    {
        return self::enrichSnapshotWithGuestProfiles($configId, $isRehearsal, $snapshot);
    }

    /**
     * @return array<string,mixed>
     */
    public static function formatGuestProfilePublic(OrderWeddingInteractGuest $guest): array
    {
        return self::formatGuestProfile($guest);
    }

    /**
     * 格式化单条祝福弹幕为严格脱敏公开结构（严禁泄漏 openid）。
     *
     * @return array<string,mixed>
     */
    public static function formatBlessingPublic(
        OrderWeddingInteractBlessing $blessing,
        ?OrderWeddingInteractGuest $guest = null
    ): array {
        $configId = (int)$blessing->config_id;
        $isReh = !empty($blessing->is_rehearsal);
        $openid = (string)$blessing->openid;
        $profile = null;
        if ($guest !== null) {
            $profile = self::formatGuestProfile($guest);
        } elseif ($openid !== '') {
            $g = OrderWeddingInteractGuest::where('config_id', $configId)
                ->where('is_rehearsal', $isReh ? 1 : 0)
                ->where('openid', $openid)
                ->find();
            if ($g) {
                $profile = self::formatGuestProfile($g);
            }
        }
        $imgUrl = trim((string)$blessing->image_url);
        if ($imgUrl !== '' && !preg_match('#^https?://#i', $imgUrl)) {
            try {
                $imgUrl = FileService::getFileUrl($imgUrl);
            } catch (\Throwable $e) {
                // 保留相对路径
            }
        }
        return [
            'id' => (int)$blessing->id,
            'config_id' => $configId,
            'is_rehearsal' => $isReh ? 1 : 0,
            'round_id' => (int)$blessing->round_id,
            'guest_key' => (string)($profile['guest_key'] ?? self::publicGuestKey($configId, $isReh, $openid)),
            'seq_no' => (int)($profile['seq_no'] ?? 0),
            'display_nickname' => (string)($profile['display_nickname'] ?? '幸运宾客'),
            'display_avatar' => (string)($profile['display_avatar'] ?? ''),
            'content' => (string)$blessing->content,
            'image_url' => $imgUrl,
            'style_type' => (string)$blessing->style_type,
            'audit_status' => (string)$blessing->audit_status,
            'is_drawn_winner' => (int)$blessing->is_drawn_winner,
            'create_time' => (int)$blessing->create_time,
        ];
    }

    /**
     * 祝福审核通过后广播上墙（纯文本直通与照片异步图审通过回调统一入口）。
     */
    public static function publishBlessingApproved(
        OrderWeddingInteractBlessing $blessing,
        ?OrderWeddingInteractGuest $guest = null,
        ?\Redis $redis = null
    ): void {
        if ((string)$blessing->audit_status !== 'approved') {
            return;
        }
        $item = self::formatBlessingPublic($blessing, $guest);
        self::publishSafe((int)$blessing->config_id, !empty($blessing->is_rehearsal), 'game_event', [
            'round_id' => (int)$blessing->round_id,
            'game_type' => InteractGameRegistry::GAME_BLESSING_WALL,
            'game_event' => 'blessing_published',
            'blessing_id' => (int)$blessing->id,
            'blessing' => $item,
        ], $redis);
    }

    /**
     * 查询祝福弹幕墙列表（大屏默认仅拉 approved，控场台/运营后台可传 $includeAll=true 查看全部状态）。
     *
     * @return array{total:int,lists:array<int,array<string,mixed>>}
     */
    public static function listBlessings(
        int $configId,
        bool $isRehearsal,
        int $roundId = 0,
        bool $includeAll = false,
        int $limit = 60
    ): array {
        if (!self::hasSchemaTable('order_wedding_interact_blessing')) {
            return ['total' => 0, 'lists' => []];
        }
        $limit = max(1, min(200, $limit));
        $query = OrderWeddingInteractBlessing::where('config_id', $configId)
            ->where('is_rehearsal', $isRehearsal ? 1 : 0);
        if ($roundId > 0) {
            $query->where('round_id', $roundId);
        }
        if (!$includeAll) {
            $query->where('audit_status', 'approved');
        }
        $total = (int)$query->count();
        $rows = $query->order('id', 'desc')->limit($limit)->select();

        $openids = [];
        foreach ($rows as $row) {
            $oid = (string)$row->openid;
            if ($oid !== '') {
                $openids[] = $oid;
            }
        }
        $guestMap = [];
        if (!empty($openids)) {
            $guests = OrderWeddingInteractGuest::where('config_id', $configId)
                ->where('is_rehearsal', $isRehearsal ? 1 : 0)
                ->whereIn('openid', array_values(array_unique($openids)))
                ->select();
            foreach ($guests as $g) {
                $guestMap[(string)$g->openid] = $g;
            }
        }

        $lists = [];
        foreach ($rows as $row) {
            $lists[] = self::formatBlessingPublic($row, $guestMap[(string)$row->openid] ?? null);
        }

        return ['total' => $total, 'lists' => $lists];
    }

    /**
     * 免登录宾客祝福合影图片上传（凭互动票据鉴权，限制 jpg/png/webp 且 <=2MB，落盘后返回相对路径与预览 URL）。
     *
     * @return array{relative_path:string,url:string}
     */
    public static function guestUploadBlessingImage(string $ticket, UploadedFile $file): array
    {
        self::requireTicketClaims($ticket, 'guest');

        $ext = strtolower((string)$file->getOriginalExtension());
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            throw new \RuntimeException('仅支持 JPG / PNG / WEBP 祝福照片');
        }
        $size = (int)$file->getSize();
        if ($size <= 0 || $size > 2 * 1024 * 1024) {
            throw new \RuntimeException('祝福照片请控制在 2MB 以内');
        }
        $mime = strtolower((string)$file->getOriginalMime());
        if ($mime !== '' && !in_array($mime, ['image/jpeg', 'image/jpg', 'image/png', 'image/webp'], true)) {
            throw new \RuntimeException('祝福照片格式不合法');
        }
        $tmpPath = (string)$file->getPathname();
        if ($tmpPath === '' || !is_file($tmpPath) || @getimagesize($tmpPath) === false) {
            throw new \RuntimeException('上传文件不是有效的图片');
        }

        $dateDir = date('Ymd');
        $relDir = 'uploads/interact/blessings/' . $dateDir;
        $absDir = public_path() . $relDir;
        if (!is_dir($absDir) && !@mkdir($absDir, 0775, true) && !is_dir($absDir)) {
            throw new \RuntimeException('祝福照片目录创建失败');
        }

        $fileName = 'bl_' . date('His') . '_' . bin2hex(random_bytes(6)) . '.' . ($ext === 'jpeg' ? 'jpg' : $ext);
        $file->move($absDir, $fileName);
        $relativePath = $relDir . '/' . $fileName;

        $url = $relativePath;
        try {
            $url = FileService::getFileUrl($relativePath);
        } catch (\Throwable $e) {
            // 保留相对路径
        }

        return [
            'relative_path' => $relativePath,
            'url' => $url,
        ];
    }

    /**
     * 计算互动房间的自动关闭时间戳：
     * - 常规婚期：婚期次日凌晨 04:00:00（service_date + 1 天 + 4 小时）；
     * - 事后重开/操作（最后活跃时间 >= 婚期次日 04:00）：顺延至最后活跃时间后 12 小时自动关闭，避免误杀历史订单演练/测试。
     */
    public static function computeAutoCloseDeadline(string $serviceDate, int $lastActivityAt): int
    {
        $normalized = self::normalizeServiceDate($serviceDate);
        if ($normalized === '') {
            return 0;
        }
        $dayStart = strtotime($normalized . ' 00:00:00');
        if ($dayStart === false || $dayStart <= 0) {
            return 0;
        }
        $weddingCloseAt = (int)$dayStart + 86400 + self::AUTO_CLOSE_NEXT_DAY_HOUR * 3600;
        if ($lastActivityAt >= $weddingCloseAt) {
            return $lastActivityAt + self::AUTO_CLOSE_REOPEN_GRACE_SECONDS;
        }
        return $weddingCloseAt;
    }

    /**
     * 扫描所有开启中的互动房间，对已到达自动关闭窗口的房间自动作废滞留无定时轮次并关闭互动开关（enabled = 0）。
     *
     * 保护机制：
     * 1. 未关联有效婚期（service_date / event_date）的房间跳过，不做盲关；
     * 2. 仍存在带倒计时的限时进行中轮次（settle_at_ms > 0）的房间暂缓关闭，交给定时结算任务先正常完结；
     * 3. 仍存在未结束的无定时轮次（祝福墙/猜拳/抽奖/一起点亮，settle_at_ms = 0）时，自动走 cancel 流程清理并广播后关开关；
     * 4. 关开关仅阻断新宾客进入与新局互动，不影响历史中奖核销（verifyPrizeClaim）与后台复盘查看。
     *
     * @return array{
     *     scanned:int,
     *     closed:int,
     *     cancelled_rounds:int,
     *     skipped_not_due:int,
     *     skipped_no_date:int,
     *     skipped_timed:int,
     *     errors:int,
     *     closed_config_ids:int[],
     *     error_messages:string[]
     * }
     */
    public static function autoCloseExpiredRooms(?int $nowSec = null, int $maxClosures = 50): array
    {
        $now = ($nowSec !== null && $nowSec > 0) ? $nowSec : time();
        $maxClosures = max(1, min(200, $maxClosures));

        $configs = OrderWeddingInteractConfig::where('enabled', 1)
            ->order('id', 'asc')
            ->select();

        $summary = [
            'scanned' => count($configs),
            'closed' => 0,
            'cancelled_rounds' => 0,
            'skipped_not_due' => 0,
            'skipped_no_date' => 0,
            'skipped_timed' => 0,
            'errors' => 0,
            'closed_config_ids' => [],
            'error_messages' => [],
        ];

        foreach ($configs as $config) {
            if ($summary['closed'] >= $maxClosures) {
                break;
            }
            $configId = (int)$config->id;
            try {
                $serviceDate = self::resolveRoomLatestServiceDate($config);
                if ($serviceDate === '') {
                    $summary['skipped_no_date']++;
                    continue;
                }

                $configUpdateTs = self::toUnixTimestamp($config->getData('update_time'));
                $configCreateTs = self::toUnixTimestamp($config->getData('create_time'));
                $roundMaxUpdateRaw = Db::name('order_wedding_interact_round')
                    ->where('config_id', $configId)
                    ->max('update_time');
                $roundMaxUpdateTs = self::toUnixTimestamp($roundMaxUpdateRaw);
                $lastActivityAt = max($configUpdateTs, $configCreateTs, $roundMaxUpdateTs);

                $closeAt = self::computeAutoCloseDeadline($serviceDate, $lastActivityAt);
                if ($closeAt <= 0 || $now < $closeAt) {
                    $summary['skipped_not_due']++;
                    continue;
                }

                // 扫描本房间所有进行中轮次（正式 + 彩排）
                $activeRounds = OrderWeddingInteractRound::where('config_id', $configId)
                    ->whereIn('status', self::ACTIVE_PHASES)
                    ->order('id', 'asc')
                    ->select();

                $hasTimedActive = false;
                $untimedActiveRounds = [];
                foreach ($activeRounds as $round) {
                    if ((int)$round->settle_at_ms > 0) {
                        $hasTimedActive = true;
                        break;
                    }
                    $untimedActiveRounds[] = $round;
                }

                if ($hasTimedActive) {
                    $summary['skipped_timed']++;
                    continue;
                }

                $cancelFailed = false;
                foreach ($untimedActiveRounds as $round) {
                    $res = self::controlAction($configId, 'cancel', [
                        'round_id' => (int)$round->id,
                        'is_rehearsal' => (int)$round->is_rehearsal,
                        'reason' => '互动超时自动关闭',
                    ]);
                    if (empty($res['ok'])) {
                        $cancelFailed = true;
                        $summary['errors']++;
                        $summary['error_messages'][] = sprintf(
                            '房间 #%d 作废滞留轮次 #%d 失败（%s）',
                            $configId,
                            (int)$round->id,
                            (string)($res['code'] ?? 'UNKNOWN')
                        );
                        break;
                    }
                    $summary['cancelled_rounds']++;
                }

                if ($cancelFailed) {
                    continue;
                }

                // 二次核验无残留进行中轮次；若配置表存在孤立进行中状态指针，先行复位再走标准 saveConfig
                $remainingActive = (int)OrderWeddingInteractRound::where('config_id', $configId)
                    ->whereIn('status', self::ACTIVE_PHASES)
                    ->count();
                if ($remainingActive > 0) {
                    $summary['skipped_timed']++;
                    continue;
                }

                $freshConfig = OrderWeddingInteractConfig::find($configId);
                if (!$freshConfig || (int)$freshConfig->enabled !== 1) {
                    continue;
                }

                $stalePatch = [];
                if (in_array((string)$freshConfig->live_status, self::ACTIVE_PHASES, true)) {
                    $stalePatch['live_status'] = 'waiting';
                    $stalePatch['live_active_run_instance_id'] = '';
                    if ((string)$freshConfig->live_screen_scene === 'race') {
                        $stalePatch['live_screen_scene'] = 'waiting';
                    }
                }
                if (in_array((string)$freshConfig->rehearsal_status, self::ACTIVE_PHASES, true)) {
                    $stalePatch['rehearsal_status'] = 'waiting';
                    $stalePatch['rehearsal_active_run_instance_id'] = '';
                    if ((string)$freshConfig->rehearsal_screen_scene === 'race') {
                        $stalePatch['rehearsal_screen_scene'] = 'waiting';
                    }
                }
                if (!empty($stalePatch)) {
                    $stalePatch['update_time'] = time();
                    Db::name('order_wedding_interact_config')
                        ->where('id', $configId)
                        ->update($stalePatch);
                }

                self::saveConfig($configId, ['enabled' => 0]);
                $summary['closed']++;
                $summary['closed_config_ids'][] = $configId;
            } catch (\Throwable $e) {
                $summary['errors']++;
                $summary['error_messages'][] = sprintf('房间 #%d 自动关闭异常：%s', $configId, $e->getMessage());
            }
        }

        return $summary;
    }

    private static function normalizeServiceDate(mixed $raw): string
    {
        $str = trim((string)$raw);
        if ($str === '' || !preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $str, $m)) {
            return '';
        }
        $y = (int)$m[1];
        $mo = (int)$m[2];
        $d = (int)$m[3];
        if ($y < 2000 || !checkdate($mo, $d, $y)) {
            return '';
        }
        return sprintf('%04d-%02d-%02d', $y, $mo, $d);
    }

    /**
     * 解析互动房间关联婚礼的最晚有效婚期（YYYY-MM-DD）：
     * 综合主订单 service_date、V11 婚礼主体 event_date 及多单合场关联订单的 service_date，取最晚日期避免误关。
     */
    private static function resolveRoomLatestServiceDate(OrderWeddingInteractConfig $config): string
    {
        $dates = [];
        $orderIds = [];
        $primaryOrderId = (int)$config->order_id;
        if ($primaryOrderId > 0) {
            $orderIds[] = $primaryOrderId;
        }
        $weddingId = (int)$config->wedding_id;

        if ($weddingId > 0) {
            if (self::hasSchemaTable('wedding') && self::hasSchemaColumn('wedding', 'event_date')) {
                try {
                    $eventDate = self::normalizeServiceDate(
                        Db::name('wedding')->where('id', $weddingId)->value('event_date')
                    );
                    if ($eventDate !== '') {
                        $dates[] = $eventDate;
                    }
                } catch (\Throwable $e) {
                }
            }
            if (self::hasSchemaTable('wedding_order')) {
                try {
                    $linkedIds = Db::name('wedding_order')
                        ->where('wedding_id', $weddingId)
                        ->where('link_status', 1)
                        ->column('order_id');
                    foreach (is_array($linkedIds) ? $linkedIds : [] as $oid) {
                        if ((int)$oid > 0) {
                            $orderIds[] = (int)$oid;
                        }
                    }
                } catch (\Throwable $e) {
                }
            }
        }

        if (self::hasSchemaColumn('order', 'service_date')) {
            $orderIds = array_values(array_unique($orderIds));
            $hasDeleteTime = self::hasSchemaColumn('order', 'delete_time');
            if (!empty($orderIds)) {
                try {
                    $fields = $hasDeleteTime ? 'id,service_date,delete_time' : 'id,service_date';
                    $rows = Db::name('order')
                        ->whereIn('id', $orderIds)
                        ->field($fields)
                        ->select()
                        ->toArray();
                    $activeDates = [];
                    $allDates = [];
                    foreach ($rows as $row) {
                        $d = self::normalizeServiceDate($row['service_date'] ?? '');
                        if ($d === '') {
                            continue;
                        }
                        $allDates[] = $d;
                        if (!$hasDeleteTime || ($row['delete_time'] ?? null) === null || (int)$row['delete_time'] === 0) {
                            $activeDates[] = $d;
                        }
                    }
                    $dates = array_merge($dates, !empty($activeDates) ? $activeDates : $allDates);
                } catch (\Throwable $e) {
                }
            }
            if ($weddingId > 0 && self::hasSchemaColumn('order', 'wedding_id')) {
                try {
                    $query = Db::name('order')->where('wedding_id', $weddingId);
                    if ($hasDeleteTime) {
                        $query->whereNull('delete_time');
                    }
                    $weddingOrderDates = $query->column('service_date');
                    foreach (is_array($weddingOrderDates) ? $weddingOrderDates : [] as $rawDate) {
                        $d = self::normalizeServiceDate($rawDate);
                        if ($d !== '') {
                            $dates[] = $d;
                        }
                    }
                } catch (\Throwable $e) {
                }
            }
        }

        if (empty($dates)) {
            return '';
        }
        rsort($dates, SORT_STRING);
        return $dates[0];
    }

    private static function publishSafe(int $configId, bool $isRehearsal, string $event, array $extra = [], ?\Redis $redis = null): void
    {
        try {
            $r = $redis ?? self::createRedisConnection();
            ShakeRoomPubSub::publish($r, array_merge([
                'event' => $event,
                'config_id' => $configId,
                'is_rehearsal' => $isRehearsal,
            ], $extra));
        } catch (\Throwable $e) {
            // 非致命事件发布失败绝不阻断业务主流程
        }
    }
}
