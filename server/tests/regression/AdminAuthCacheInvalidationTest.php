<?php
// +----------------------------------------------------------------------
// | 管理员权限缓存失效回归测试
// +----------------------------------------------------------------------
// | 覆盖：
// | 1) AdminAuthCache::clearAuthCache() 按 adminId 定向删除，不误伤其他管理员；
// | 2) 空 adminId 时整组清理（deleteTag）；
// | 3) AdminLogic::edit 新增/撤回角色后，不手动清缓存即可让
// |    AdminAuthCache::getAdminUri() 与 DashboardAccessService 快照立即生效，
// |    并让旧会话过期。
// |
// | 执行：php server/tests/regression/AdminAuthCacheInvalidationTest.php
// | 说明：测试数据全部临时创建，finally 中物理删除，不触碰真实管理员 #1 / #4 与真实用户。
// +----------------------------------------------------------------------

declare(strict_types=1);

use app\adminapi\logic\auth\AdminLogic;
use app\common\cache\AdminAuthCache;
use app\common\service\DashboardAccessService;
use app\common\service\PasswordService;
use think\facade\Db;

require __DIR__ . '/../../vendor/autoload.php';

$app = new \think\App(dirname(__DIR__, 2));
$app->initialize();

final class AdminAuthCacheInvalidationTest
{
    private int $assertions = 0;

    private ?int $tmpAdminId = null;
    private ?int $tmpUserId = null;
    private string $tmpToken = '';

    public function run(): void
    {
        try {
            $this->testTargetedClear();
            $this->testClearAllWhenAdminIdEmpty();
            $this->testRoleGrantAndRevoke();
        } finally {
            $this->cleanup();
        }

        echo 'OK - ' . $this->assertions . " assertions\n";
    }

    // 1) 定向清缓存：只删除指定 adminId 的 url 缓存
    private function testTargetedClear(): void
    {
        // 预热 all/md5，避免后续构造函数在 md5 缓存为空时整组清理干扰断言
        $cache = new AdminAuthCache();
        $cache->getAllUri();

        $cache->set('admin_auth_url_999991', ['test/a'], 3600);
        $cache->set('admin_auth_url_999992', ['test/b'], 3600);
        clearstatcache();

        $this->assertSame(['test/a'], $cache->get('admin_auth_url_999991'), '写入后 999991 缓存必须存在');
        $this->assertSame(['test/b'], $cache->get('admin_auth_url_999992'), '写入后 999992 缓存必须存在');

        (new AdminAuthCache(999991))->clearAuthCache();

        $this->assertTrue(empty($cache->get('admin_auth_url_999991')), 'clearAuthCache 必须删除指定管理员的 url 缓存');
        $this->assertSame(['test/b'], $cache->get('admin_auth_url_999992'), 'clearAuthCache 不得误删其他管理员的 url 缓存');
    }

    // 2) 空 adminId：整组清理
    private function testClearAllWhenAdminIdEmpty(): void
    {
        $cache = new AdminAuthCache();
        $cache->set('admin_auth_url_999992', ['test/b'], 3600);
        clearstatcache();
        $this->assertSame(['test/b'], $cache->get('admin_auth_url_999992'), '整组清理前 999992 缓存必须存在');

        $result = (new AdminAuthCache())->clearAuthCache();
        $this->assertTrue($result === true, '空 adminId 的 clearAuthCache 必须返回 true');
        $this->assertTrue(empty($cache->get('admin_auth_url_999992')), '空 adminId 必须整组清理全部权限缓存');
    }

    // 3) 端到端：新增角色立即获得驾驶舱权限，撤回角色立即回收
    private function testRoleGrantAndRevoke(): void
    {
        $overviewNode = DashboardAccessService::NODE_OVERVIEW;
        $teamOverviewNode = DashboardAccessService::NODE_TEAM_OVERVIEW;

        $menuId = (int)Db::name('system_menu')
            ->where('perms', $overviewNode)
            ->where('is_disable', 0)
            ->value('id');
        if ($menuId <= 0) {
            throw new RuntimeException('缺少 ' . $overviewNode . ' 菜单节点，无法构造测试数据');
        }

        // 动态选择非删除角色：一个不带驾驶舱权限，一个带驾驶舱权限
        $roles = Db::name('system_role')
            ->where(function ($query) {
                $query->whereNull('delete_time')->whereOr('delete_time', 0);
            })
            ->order('id asc')
            ->select()
            ->toArray();

        $nonDashRoleId = 0;
        $dashRoleId = 0;
        foreach ($roles as $role) {
            $hasDashboard = Db::name('system_role_menu')
                ->where('role_id', (int)$role['id'])
                ->where('menu_id', $menuId)
                ->count() > 0;
            if ($hasDashboard && $dashRoleId === 0) {
                $dashRoleId = (int)$role['id'];
            }
            if (!$hasDashboard && $nonDashRoleId === 0) {
                $nonDashRoleId = (int)$role['id'];
            }
        }
        if ($nonDashRoleId <= 0 || $dashRoleId <= 0) {
            throw new RuntimeException('缺少可用的非驾驶舱角色或驾驶舱角色，无法构造测试数据');
        }

        $now = time();
        $suffix = date('YmdHis') . random_int(1000, 9999);

        do {
            $sn = random_int(100000000, 999999999);
        } while (Db::name('user')->where('sn', $sn)->count() > 0);
        do {
            $mobile = '13' . str_pad((string)random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
        } while (Db::name('user')->where('mobile', $mobile)->count() > 0);

        $this->tmpUserId = (int)Db::name('user')->insertGetId([
            'sn' => $sn,
            'account' => 'qa_u_' . $suffix,
            'mobile' => $mobile,
            'nickname' => '权限缓存回归用户',
            'create_time' => $now,
            'update_time' => $now,
        ]);

        $this->tmpAdminId = (int)Db::name('admin')->insertGetId([
            'root' => 0,
            'name' => '权限缓存回归人员',
            'avatar' => '',
            'account' => 'qa_a_' . $suffix,
            'password' => PasswordService::hash('123456'),
            'multipoint_login' => 1,
            'force_password_reset' => 0,
            'disable' => 0,
            'user_id' => $this->tmpUserId,
            'create_time' => $now,
            'update_time' => $now,
        ]);
        $adminId = $this->tmpAdminId;

        Db::name('admin_role')->insert([
            'admin_id' => $adminId,
            'role_id' => $nonDashRoleId,
        ]);

        $this->tmpToken = substr(md5('qa_admin_auth_' . $suffix . random_int(1000, 9999)), 0, 32);
        Db::name('admin_session')->insert([
            'admin_id' => $adminId,
            'terminal' => 1,
            'token' => $this->tmpToken,
            'update_time' => $now,
            'expire_time' => $now + 3600,
        ]);

        // 预热缓存：此时仅非驾驶舱角色，不含 overview
        $cache = new AdminAuthCache($adminId);
        $cache->getAllUri();
        $warmUris = DashboardAccessService::normalizeUriList($cache->getAdminUri() ?: []);
        $this->assertTrue(
            !empty($cache->get('admin_auth_url_' . $adminId)),
            '预热后必须存在该管理员的 url 缓存，才能验证后台逻辑会清除它'
        );
        $this->assertFalse(
            in_array(DashboardAccessService::normalizeUri($overviewNode), $warmUris, true),
            '预热缓存不得包含 ' . $overviewNode
        );

        $featureEnabled = DashboardAccessService::isFeatureEnabled();
        if ($featureEnabled) {
            $this->assertFalse(
                (bool)DashboardAccessService::getAccessSnapshot($this->tmpUserId)['can_view'],
                '新增角色前驾驶舱快照必须不可见'
            );
        }

        $params = [
            'id' => $adminId,
            'name' => '权限缓存回归人员',
            'account' => 'qa_a_' . $suffix,
            'disable' => 0,
            'multipoint_login' => 1,
            'avatar' => '',
            'role_id' => [$nonDashRoleId, $dashRoleId],
            'dept_id' => [],
            'jobs_id' => [],
        ];

        // 新增角色（旧角色是子集，旧逻辑 array_diff_assoc 识别不到变更）
        $this->assertTrue(AdminLogic::edit($params), '新增角色必须保存成功：' . AdminLogic::getError());

        $expireTime = (int)Db::name('admin_session')
            ->where('admin_id', $adminId)
            ->where('token', $this->tmpToken)
            ->value('expire_time');
        $this->assertTrue($expireTime <= time(), '新增角色必须让旧会话过期（$editRole 必须为 true）');

        // 不手动清缓存，权限缓存必须已被后台逻辑清除并重新计算
        $grantedUris = DashboardAccessService::normalizeUriList((new AdminAuthCache($adminId))->getAdminUri() ?: []);
        $this->assertTrue(
            in_array(DashboardAccessService::normalizeUri($overviewNode), $grantedUris, true),
            '新增角色后 getAdminUri 必须立即包含 ' . $overviewNode
        );
        $this->assertTrue(
            in_array(DashboardAccessService::normalizeUri($teamOverviewNode), $grantedUris, true),
            '新增角色后 getAdminUri 必须立即包含 ' . $teamOverviewNode
        );

        if ($featureEnabled) {
            $snapshot = DashboardAccessService::getAccessSnapshot($this->tmpUserId);
            $this->assertTrue($snapshot['can_view'] === true, '新增角色后驾驶舱快照必须可见');
            $this->assertTrue($snapshot['permissions']['overview'] === true, '新增角色后 overview 权限必须为 true');
            $this->assertTrue($snapshot['permissions']['team_overview'] === true, '新增角色后 team_overview 权限必须为 true');
        }

        // 撤回角色
        $params['role_id'] = [$nonDashRoleId];
        $this->assertTrue(AdminLogic::edit($params), '撤回角色必须保存成功：' . AdminLogic::getError());

        $revokedUris = DashboardAccessService::normalizeUriList((new AdminAuthCache($adminId))->getAdminUri() ?: []);
        $this->assertFalse(
            in_array(DashboardAccessService::normalizeUri($overviewNode), $revokedUris, true),
            '撤回角色后 getAdminUri 不得再包含 ' . $overviewNode
        );

        if ($featureEnabled) {
            $this->assertFalse(
                (bool)DashboardAccessService::getAccessSnapshot($this->tmpUserId)['can_view'],
                '撤回角色后驾驶舱快照必须立即不可见'
            );
        }
    }

    private function cleanup(): void
    {
        try {
            if ($this->tmpAdminId !== null) {
                Db::name('admin_session')->where('admin_id', $this->tmpAdminId)->delete();
                Db::name('admin_role')->where('admin_id', $this->tmpAdminId)->delete();
                Db::name('admin_dept')->where('admin_id', $this->tmpAdminId)->delete();
                Db::name('admin_jobs')->where('admin_id', $this->tmpAdminId)->delete();
                Db::name('admin')->where('id', $this->tmpAdminId)->delete();
            }
            if ($this->tmpUserId !== null) {
                Db::name('user')->where('id', $this->tmpUserId)->delete();
            }
        } catch (Throwable $e) {
            fwrite(STDERR, '临时数据清理失败：' . $e->getMessage() . "\n");
        }

        try {
            $cache = new AdminAuthCache();
            $cache->delete('admin_auth_url_999991');
            $cache->delete('admin_auth_url_999992');
            if ($this->tmpAdminId !== null) {
                $cache->delete('admin_auth_url_' . $this->tmpAdminId);
            }
        } catch (Throwable $e) {
            fwrite(STDERR, '临时缓存清理失败：' . $e->getMessage() . "\n");
        }
    }

    private function assertSame($expected, $actual, string $message): void
    {
        $this->assertions++;
        if ($expected !== $actual) {
            throw new RuntimeException($message . '，期望：' . var_export($expected, true) . '，实际：' . var_export($actual, true));
        }
    }

    private function assertTrue(bool $condition, string $message): void
    {
        $this->assertions++;
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    private function assertFalse(bool $condition, string $message): void
    {
        $this->assertions++;
        if ($condition) {
            throw new RuntimeException($message);
        }
    }
}

try {
    (new AdminAuthCacheInvalidationTest())->run();
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL - ' . $e->getMessage() . "\n");
    exit(1);
}
