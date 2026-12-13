<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 订单婚礼协同主舱模型
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\model\wedding;

use app\common\model\BaseModel;
use app\common\service\FileService;
use think\facade\Db;
use think\model\concern\SoftDelete;

/**
 * 订单婚礼协同主舱模型（一单一舱）
 * Class OrderWeddingWorkspace
 * @package app\common\model\wedding
 */
class OrderWeddingWorkspace extends BaseModel
{
    use SoftDelete;

    protected $name = 'order_wedding_workspace';
    protected $deleteTime = 'delete_time';

    // 仪式方案状态
    public const CEREMONY_DRAFT = 'draft';
    public const CEREMONY_PUBLISHED = 'published';
    public const CEREMONY_CONFIRMED = 'confirmed';

    // 声音纪念卡状态
    public const MEMORIAL_NONE = 'none';
    public const MEMORIAL_DRAFT = 'draft';
    public const MEMORIAL_PUBLISHED = 'published';

    // 现场多设备单调递增同步修订号白名单（原子自增）
    public const REVISION_FIELDS = ['program_rev', 'timeline_rev', 'props_rev'];

    /**
     * @var bool|null 进程内静态缓存：是否已存在四版本指针列
     */
    private static ?bool $versionPointerColumnsCache = null;

    /**
     * @var bool|null 进程内静态缓存：是否已存在同步修订号列
     */
    private static ?bool $revisionColumnsCache = null;

    /**
     * @notes 探测四版本指针列（published_version / live_version）是否已存在
     * 进程内静态缓存 SHOW COLUMNS 结果；异常兜底返回 false，保证未跑迁移环境平稳降级。
     */
    public static function hasVersionPointerColumns(): bool
    {
        if (self::$versionPointerColumnsCache !== null) {
            return self::$versionPointerColumnsCache;
        }

        try {
            $prefix = (string)config('database.connections.mysql.prefix', 'la_');
            $rows = Db::query('SHOW COLUMNS FROM `' . $prefix . 'order_wedding_workspace`');
            $names = array_column($rows, 'Field');
            $has = in_array('published_version', $names, true)
                && in_array('live_version', $names, true);
            return self::$versionPointerColumnsCache = (bool)$has;
        } catch (\Throwable $error) {
            return self::$versionPointerColumnsCache = false;
        }
    }

    /**
     * @notes 探测现场同步修订号列（program_rev / timeline_rev / props_rev）是否已存在
     * 进程内静态缓存 SHOW COLUMNS 结果；异常兜底返回 false，保证未迁移环境平稳降级。
     */
    public static function hasRevisionColumns(): bool
    {
        if (self::$revisionColumnsCache !== null) {
            return self::$revisionColumnsCache;
        }

        try {
            $prefix = (string)config('database.connections.mysql.prefix', 'la_');
            $rows = Db::query('SHOW COLUMNS FROM `' . $prefix . 'order_wedding_workspace`');
            $names = array_column($rows, 'Field');
            $has = in_array('program_rev', $names, true)
                && in_array('timeline_rev', $names, true)
                && in_array('props_rev', $names, true);
            return self::$revisionColumnsCache = (bool)$has;
        } catch (\Throwable $error) {
            return self::$revisionColumnsCache = false;
        }
    }

    /**
     * @notes 原子单调推进现场同步修订号（单条 SQL 自增，绝不「先读后加 1 再写」）
     * @param int $workspaceId 主舱 ID
     * @param string ...$fields 待推进的修订号字段（白名单过滤后自增）
     */
    public static function bumpRevision(int $workspaceId, string ...$fields): void
    {
        if ($workspaceId <= 0 || !self::hasRevisionColumns()) {
            return;
        }

        $allowed = [];
        foreach (array_values(array_unique($fields)) as $field) {
            if (in_array($field, self::REVISION_FIELDS, true)) {
                $allowed[] = $field;
            }
        }
        if (empty($allowed)) {
            return;
        }

        $updates = ['update_time' => time()];
        foreach ($allowed as $field) {
            $updates[$field] = Db::raw("`{$field}` + 1");
        }

        Db::name('order_wedding_workspace')->where('id', $workspaceId)->update($updates);
    }

    /**
     * @notes 生成新人协同分享令牌（32 位随机十六进制）
     */
    public static function generateShareToken(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * @notes 生成 8 位数字 + 大小写字母场控口令（剔除 0/O/1/l/I 易混淆字符）
     */
    public static function generatePadCode(): string
    {
        $digits = '23456789';
        $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $lower = 'abcdefghjkmnpqrstuvwxyz';
        $all = $digits . $upper . $lower;

        // 强制包含数字 / 大写 / 小写各至少 1 位，其余 5 位全字符集随机
        $chars = [
            $digits[random_int(0, strlen($digits) - 1)],
            $upper[random_int(0, strlen($upper) - 1)],
            $lower[random_int(0, strlen($lower) - 1)],
        ];
        for ($i = 0; $i < 5; $i++) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }

        // 基于 random_int 的 Fisher-Yates 洗牌
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            $tmp = $chars[$i];
            $chars[$i] = $chars[$j];
            $chars[$j] = $tmp;
        }

        return implode('', $chars);
    }

    /**
     * @notes 输出对齐 WeddingWorkspaceDto
     * @param array $row
     * @return array
     */
    public static function formatRow(array $row): array
    {
        $coverUrl = trim((string)($row['rehearsal_cover_url'] ?? ''));

        return [
            'id' => (int)($row['id'] ?? 0),
            'order_id' => (int)($row['order_id'] ?? 0),
            'lead_staff_id' => (int)($row['lead_staff_id'] ?? 0),
            'extra_collaborators' => self::formatCollaborators($row['extra_collaborators_json'] ?? ($row['extra_collaborators'] ?? [])),
            'groom_name' => (string)($row['groom_name'] ?? ''),
            'groom_pinyin' => (string)($row['groom_pinyin'] ?? ''),
            'bride_name' => (string)($row['bride_name'] ?? ''),
            'bride_pinyin' => (string)($row['bride_pinyin'] ?? ''),
            'groom_parents' => (string)($row['groom_parents'] ?? ''),
            'bride_parents' => (string)($row['bride_parents'] ?? ''),
            'rehearsal_cover_url' => $coverUrl !== '' ? FileService::getFileUrl($coverUrl) : '',
            'vip_titles' => self::formatVipTitles($row['vip_titles_json'] ?? ($row['vip_titles'] ?? [])),
            'taboo_alerts' => self::formatTabooAlerts($row['taboo_alerts_json'] ?? ($row['taboo_alerts'] ?? [])),
            'couple_share_token' => (string)($row['couple_share_token'] ?? ''),
            'pad_console_code' => (string)($row['pad_console_code'] ?? ''),
            'pad_console_expire_at' => (int)($row['pad_console_expire_at'] ?? 0),
            'ceremony_status' => (string)($row['ceremony_status'] ?? self::CEREMONY_DRAFT),
            'published_version' => (int)($row['published_version'] ?? 0),
            'confirmed_version' => (int)($row['confirmed_version'] ?? 0),
            'live_version' => (int)($row['live_version'] ?? 0),
            'program_rev' => (int)($row['program_rev'] ?? 0),
            'timeline_rev' => (int)($row['timeline_rev'] ?? 0),
            'props_rev' => (int)($row['props_rev'] ?? 0),
            'confirmed_at' => (int)($row['confirmed_at'] ?? 0),
            'confirmed_by_name' => (string)($row['confirmed_by_name'] ?? ''),
            'memorial_status' => (string)($row['memorial_status'] ?? self::MEMORIAL_NONE),
            'memorial_photos' => self::formatPhotos($row['memorial_photos_json'] ?? ($row['memorial_photos'] ?? [])),
            'memorial_published_at' => (int)($row['memorial_published_at'] ?? 0),
            'create_time' => (int)($row['create_time'] ?? 0),
            'update_time' => (int)($row['update_time'] ?? 0),
        ];
    }

    /**
     * @notes 解码 JSON 数组字段
     * @param mixed $raw
     * @return array
     */
    public static function decodeArray($raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }

    /**
     * @notes 格式化增派铁三角成员
     */
    private static function formatCollaborators($raw): array
    {
        $list = [];
        foreach (self::decodeArray($raw) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $staffId = (int)($item['staff_id'] ?? 0);
            if ($staffId <= 0) {
                continue;
            }
            $role = (string)($item['role'] ?? 'mc');
            if (!in_array($role, ['mc', 'butler', 'director'], true)) {
                $role = 'mc';
            }
            $avatar = trim((string)($item['avatar'] ?? ''));
            $item = [
                'role' => $role,
                'staff_id' => $staffId,
                'name' => trim((string)($item['name'] ?? '')),
                'avatar' => $avatar !== '' ? FileService::getFileUrl($avatar) : '',
            ];
            $list[] = $item;
        }
        return $list;
    }

    /**
     * @notes 格式化证婚人 / 领导头衔与注音
     */
    private static function formatVipTitles($raw): array
    {
        $list = [];
        foreach (self::decodeArray($raw) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = trim((string)($item['name'] ?? ''));
            $title = trim((string)($item['title'] ?? ''));
            if ($name === '' && $title === '') {
                continue;
            }
            $list[] = [
                'name' => $name,
                'title' => $title,
                'pinyin' => trim((string)($item['pinyin'] ?? '')),
                'note' => trim((string)($item['note'] ?? '')),
            ];
        }
        return $list;
    }

    /**
     * @notes 格式化避讳红线警示
     */
    private static function formatTabooAlerts($raw): array
    {
        $list = [];
        foreach (self::decodeArray($raw) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $content = trim((string)($item['content'] ?? ''));
            $title = trim((string)($item['title'] ?? ''));
            if ($content === '' && $title === '') {
                continue;
            }
            $list[] = [
                'title' => $title !== '' ? $title : '避讳提醒',
                'content' => $content,
                'highlight' => (bool)($item['highlight'] ?? true),
            ];
        }
        return $list;
    }

    /**
     * @notes 格式化声音纪念卡照片（补全域名）
     */
    private static function formatPhotos($raw): array
    {
        $photos = [];
        foreach (self::decodeArray($raw) as $photo) {
            $value = trim((string)$photo);
            if ($value !== '') {
                $photos[] = FileService::getFileUrl($value);
            }
        }
        return $photos;
    }
}
