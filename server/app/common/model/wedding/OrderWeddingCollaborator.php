<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 订单婚礼增派协同人员索引表模型
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\model\wedding;

use app\common\model\BaseModel;
use think\facade\Db;

/**
 * 订单婚礼增派协同人员索引表（P2-15）。
 *
 * 替代 order_wedding_workspace.extra_collaborators_json 的 LIKE JSON 全表扫描，
 * 关系行采用「事务内先删后插」替换写入，不启 SoftDelete。
 *
 * Class OrderWeddingCollaborator
 * @package app\common\model\wedding
 */
class OrderWeddingCollaborator extends BaseModel
{
    protected $name = 'order_wedding_collaborator';

    private const ROLE_WHITELIST = ['mc', 'butler', 'director'];

    /**
     * @var bool|null 进程内静态缓存：关系表是否已存在
     */
    private static ?bool $tableExistsCache = null;

    /**
     * @notes 探测关系表是否存在（进程内静态缓存 SHOW TABLES；异常兜底 false，保证未跑迁移环境优雅降级）
     */
    public static function hasTable(): bool
    {
        if (self::$tableExistsCache !== null) {
            return self::$tableExistsCache;
        }

        try {
            $prefix = (string)config('database.connections.mysql.prefix', 'la_');
            if (!preg_match('/^[a-zA-Z0-9_]*$/', $prefix)) {
                return self::$tableExistsCache = false;
            }
            $rows = Db::query("SHOW TABLES LIKE '{$prefix}order_wedding_collaborator'");
            return self::$tableExistsCache = !empty($rows);
        } catch (\Throwable $error) {
            return self::$tableExistsCache = false;
        }
    }

    /**
     * @notes 重置进程内静态缓存（便于测试）
     */
    public static function resetTableCache(): void
    {
        self::$tableExistsCache = null;
    }

    /**
     * @notes 纯静态构造关系行（无 DB 依赖，便于纯内存单测）
     * @param int $workspaceId 主舱 ID
     * @param int $orderId 订单 ID
     * @param array $collaborators 增派成员原始数组
     * @param int|null $now 时间戳（默认当前时间）
     * @return array{workspace_id:int,order_id:int,staff_id:int,role:string,create_time:int,update_time:int}[]
     */
    public static function buildCollaboratorRows(int $workspaceId, int $orderId, array $collaborators, ?int $now = null): array
    {
        if ($workspaceId <= 0 || $orderId <= 0) {
            return [];
        }

        $now = $now ?? time();
        $rows = [];
        $seen = [];
        foreach ($collaborators as $item) {
            if (!is_array($item)) {
                continue;
            }
            $staffId = (int)($item['staff_id'] ?? 0);
            if ($staffId <= 0) {
                continue;
            }
            $role = (string)($item['role'] ?? 'mc');
            if (!in_array($role, self::ROLE_WHITELIST, true)) {
                $role = 'mc';
            }
            $key = $staffId . ':' . $role;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $rows[] = [
                'workspace_id' => $workspaceId,
                'order_id' => $orderId,
                'staff_id' => $staffId,
                'role' => $role,
                'create_time' => $now,
                'update_time' => $now,
            ];
        }
        return $rows;
    }

    /**
     * @notes 事务替换写入主舱的增派成员关系行（先删后插，由调用方事务包裹）
     */
    public static function syncForWorkspace(int $workspaceId, int $orderId, array $collaborators): void
    {
        if ($workspaceId <= 0 || $orderId <= 0 || !self::hasTable()) {
            return;
        }

        $rows = self::buildCollaboratorRows($workspaceId, $orderId, $collaborators);

        Db::transaction(static function () use ($workspaceId, $rows): void {
            Db::name('order_wedding_collaborator')->where('workspace_id', $workspaceId)->delete();
            if (!empty($rows)) {
                Db::name('order_wedding_collaborator')->insertAll($rows);
            }
        });
    }

    /**
     * @notes 通过 idx_staff_order 索引查询某服务人员增派涉及的全部订单 ID
     * @return int[]
     */
    public static function listOrderIdsByStaff(int $staffId): array
    {
        if ($staffId <= 0 || !self::hasTable()) {
            return [];
        }

        $ids = Db::name('order_wedding_collaborator')->where('staff_id', $staffId)->column('order_id');
        return array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static fn (int $v): bool => $v > 0
        )));
    }
}
