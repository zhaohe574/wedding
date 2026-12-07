<?php
// +----------------------------------------------------------------------
// | 管家/督导统一价协作项回归测试（20261207UniformRole）
// +----------------------------------------------------------------------
// | 覆盖：
// | 1) 关闭自主挑选并配置统一价后，关联分类无人或全员满档仍返回可预约（schedule_available=true），
// |    默认价格取统一价、默认套餐名为「平台统一安排」；分类未设置关联分类也正常返回；
// | 2) 核价（previewOrder）不校验管家/督导档期，金额按 主套餐价 + 统一价 累加，
// |    订单项 staff_id=0、confirm_status=1、item_meta.assign_mode=uniform_price；
// | 3) 主套餐已包含管家时不重复收费；
// | 4) 预约附加项返回 is_recommend，且推荐项排在 sort 更高的普通项之前。
// |
// | 执行：php server/tests/regression/BookingUniformRoleTest.php
// | 说明：测试夹具全部临时创建，finally 中物理删除；feature_switch 四个键恢复测试前原值。
// +----------------------------------------------------------------------

declare(strict_types=1);

use app\adminapi\logic\service\AddonLogic;
use app\adminapi\logic\service\PackageLogic;
use app\adminapi\logic\setting\FeatureSwitchLogic;
use app\api\logic\OrderLogic;
use app\common\model\order\OrderItem;
use app\common\model\service\ServicePackageRegionPrice;
use app\common\service\BookingFlowService;
use app\common\service\ConfigService;
use app\common\model\staff\Staff;
use think\facade\Db;

require __DIR__ . '/../../vendor/autoload.php';

$app = new \think\App(dirname(__DIR__, 2));
$app->initialize();

final class BookingUniformRoleTest
{
    private int $assertions = 0;

    /** @var int[] */
    private array $userIds = [];
    /** @var int[] */
    private array $staffIds = [];
    /** @var int[] */
    private array $categoryIds = [];
    /** @var int[] */
    private array $cityPoolIds = [];
    /** @var int[] */
    private array $packageIds = [];
    /** @var int[] */
    private array $addonIds = [];

    private string $token = '';

    /** @var array<string, array|null> */
    private array $originalConfig = [];

    private const CONFIG_KEYS = [
        'booking_butler_self_pick',
        'booking_director_self_pick',
        'booking_butler_uniform_price',
        'booking_director_uniform_price',
    ];

    public function run(): void
    {
        $this->token = 'unir' . date('YmdHis') . random_int(1000, 9999);

        try {
            $this->snapshotConfig();
            FeatureSwitchLogic::setConfig([
                'booking_butler_self_pick' => 0,
                'booking_director_self_pick' => 0,
                'booking_butler_uniform_price' => 888.50,
                'booking_director_uniform_price' => 666.00,
            ]);

            $fixtures = $this->createFixtures();

            $this->testRoleConfigs($fixtures);
            $this->testPreviewOrder($fixtures);
            $this->testIncludedRoleNotCharged($fixtures);
            $this->testAddonRecommendSorting($fixtures);
        } finally {
            $this->restoreConfig();
            $this->cleanup();
        }

        echo 'OK - ' . $this->assertions . " assertions\n";
    }

    // 1) 统一价角色配置：不查人员、不校验档期
    private function testRoleConfigs(array $fixtures): void
    {
        $this->assertFalse(
            BookingFlowService::isRoleSelfPickEnabled(BookingFlowService::ROLE_BUTLER),
            '测试前置：管家自主挑选必须处于关闭状态'
        );
        $this->assertFalse(
            BookingFlowService::isRoleSelfPickEnabled(BookingFlowService::ROLE_DIRECTOR),
            '测试前置：督导自主挑选必须处于关闭状态'
        );

        $configs = BookingFlowService::getCategoryRoleConfigs(
            (int)$fixtures['main_category'],
            $this->regionContext(),
            (string)$fixtures['date'],
            0
        );

        $butler = $this->roleConfig($configs, BookingFlowService::ROLE_BUTLER);
        $this->assertTrue(!empty($butler), '启用管家角色时必须返回配置');
        $this->assertTrue((bool)($butler['schedule_available'] ?? false), '关联分类无人时统一价仍必须可预约');
        $this->assertSame(888.5, (float)($butler['default_price'] ?? 0), '管家默认价必须取统一价');
        $this->assertSame('平台统一安排', (string)($butler['default_package_name'] ?? ''), '管家默认套餐名必须为平台统一安排');

        $director = $this->roleConfig($configs, BookingFlowService::ROLE_DIRECTOR);
        $this->assertTrue(!empty($director), '启用督导角色时必须返回配置');
        $this->assertTrue((bool)($director['schedule_available'] ?? false), '关联人员全部满档时统一价仍必须可预约');
        $this->assertSame(666.0, (float)($director['default_price'] ?? 0), '督导默认价必须取统一价');
        $this->assertSame('平台统一安排', (string)($director['default_package_name'] ?? ''), '督导默认套餐名必须为平台统一安排');

        // 未设置关联分类也要正常返回统一价配置
        $noRelationConfigs = BookingFlowService::getCategoryRoleConfigs(
            (int)$fixtures['no_relation_category'],
            $this->regionContext(),
            (string)$fixtures['date'],
            0
        );
        $noRelationButler = $this->roleConfig($noRelationConfigs, BookingFlowService::ROLE_BUTLER);
        $this->assertTrue(!empty($noRelationButler), '未设置关联分类时管家配置必须正常返回');
        $this->assertSame(0, (int)($noRelationButler['related_category_id'] ?? -1), '未设置关联分类时 related_category_id 必须为 0');
        $this->assertTrue((bool)($noRelationButler['schedule_available'] ?? false), '未设置关联分类时统一价仍必须可预约');
        $this->assertSame(888.5, (float)($noRelationButler['default_price'] ?? 0), '未设置关联分类时仍取统一价');
    }

    // 2) 核价不校验角色档期，金额按统一价累加
    private function testPreviewOrder(array $fixtures): void
    {
        $params = array_merge($this->regionContext(), [
            'staff_id' => (int)$fixtures['main_staff'],
            'package_id' => (int)$fixtures['main_package'],
            'date' => (string)$fixtures['date'],
            'butler_needed' => 1,
            'director_needed' => 1,
        ]);

        $result = OrderLogic::previewOrder((int)$fixtures['user_id'], $params);
        $this->assertTrue((bool)($result['success'] ?? false), '统一价核价必须成功：' . ($result['message'] ?? ''));

        $data = (array)($result['data'] ?? []);
        $this->assertSame(2554.5, (float)($data['total_amount'] ?? 0), '总金额必须为主套餐价 + 管家统一价 + 督导统一价');

        $roleItems = [];
        foreach ((array)($data['items'] ?? []) as $item) {
            if ((int)($item['item_type'] ?? 0) === OrderItem::TYPE_RELATED_STAFF) {
                $roleItems[] = $item;
            }
        }
        $this->assertSame(2, count($roleItems), '必须生成管家与督导两个统一价协作项');

        $expectedPrices = [
            BookingFlowService::ROLE_BUTLER => 888.5,
            BookingFlowService::ROLE_DIRECTOR => 666.0,
        ];
        foreach ($roleItems as $item) {
            $roleKey = (string)($item['item_meta']['role_key'] ?? '');
            $this->assertTrue(isset($expectedPrices[$roleKey]), '协作项角色标识必须正确');
            $this->assertSame(0, (int)$item['staff_id'], '统一价协作项不得绑定具体人员');
            $this->assertSame(0, (int)$item['package_id'], '统一价协作项不得绑定套餐');
            $this->assertSame(1, (int)($item['confirm_status'] ?? -1), '统一价协作项必须为预确认状态');
            $this->assertSame('uniform_price', (string)($item['item_meta']['assign_mode'] ?? ''), '协作项分配方式必须为统一价');
            $this->assertSame($expectedPrices[$roleKey], (float)$item['price'], '协作项金额必须等于角色统一价');
            $this->assertSame('平台统一安排', (string)($item['package']['name'] ?? ''), '协作项套餐名必须为平台统一安排');
        }
    }

    // 3) 套餐已包含角色时不重复收费
    private function testIncludedRoleNotCharged(array $fixtures): void
    {
        $params = array_merge($this->regionContext(), [
            'staff_id' => (int)$fixtures['main_staff'],
            'package_id' => (int)$fixtures['include_butler_package'],
            'date' => (string)$fixtures['date'],
            'butler_needed' => 1,
            'director_needed' => 0,
        ]);

        $result = OrderLogic::previewOrder((int)$fixtures['user_id'], $params);
        $this->assertTrue((bool)($result['success'] ?? false), '包含管家的套餐核价必须成功：' . ($result['message'] ?? ''));
        $data = (array)($result['data'] ?? []);
        $this->assertSame(2000.0, (float)($data['total_amount'] ?? 0), '套餐已包含管家时不得重复收取统一价');

        foreach ((array)($data['items'] ?? []) as $item) {
            $this->assertFalse(
                (int)($item['item_type'] ?? 0) === OrderItem::TYPE_RELATED_STAFF,
                '套餐已包含管家时不得生成管家协作项'
            );
        }
    }

    // 4) 预约附加项推荐排序
    private function testAddonRecommendSorting(array $fixtures): void
    {
        $addons = BookingFlowService::getStaffBookingAddons((int)$fixtures['main_staff']);
        $this->assertSame(2, count($addons), '预约附加项必须返回两条夹具');
        foreach ($addons as $addon) {
            $this->assertTrue(array_key_exists('is_recommend', $addon), '预约附加项必须返回 is_recommend 字段');
        }

        $this->assertSame(
            (int)$fixtures['recommend_addon'],
            (int)($addons[0]['id'] ?? 0),
            '推荐附加项即使 sort 更低也必须排在普通附加项之前'
        );
        $this->assertSame(1, (int)($addons[0]['is_recommend'] ?? 0), '首位附加项的 is_recommend 必须为 1');
        $this->assertSame(
            (int)$fixtures['normal_addon'],
            (int)($addons[1]['id'] ?? 0),
            '普通附加项必须排在推荐附加项之后'
        );
    }

    // ------------------------------------------------------------------ fixtures

    /**
     * @return array<string, int|string>
     */
    private function createFixtures(): array
    {
        $now = time();
        $date = date('Y-m-d', strtotime('+30 days'));

        do {
            $sn = random_int(100000000, 999999999);
        } while (Db::name('user')->where('sn', $sn)->count() > 0);
        do {
            $mobile = '13' . str_pad((string)random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
        } while (Db::name('user')->where('mobile', $mobile)->count() > 0);

        $userId = (int)Db::name('user')->insertGetId([
            'sn' => $sn,
            'account' => 'unir_' . $this->token,
            'mobile' => $mobile,
            'nickname' => '统一价回归测试用户',
            'create_time' => $now,
            'update_time' => $now,
        ]);
        $this->userIds[] = $userId;

        $this->cityPoolIds[] = (int)Db::name('service_city_pool')->insertGetId([
            'province_code' => '130000',
            'province_name' => '河北省',
            'city_code' => '130100',
            'city_name' => '石家庄市',
            'sort' => 0,
            'status' => 1,
            'create_time' => $now,
            'update_time' => $now,
        ]);

        // 关联分类：管家分类下无任何人员；督导分类下人员全部满档
        $butlerPoolCategory = $this->createCategory('统一价管家分类' . $this->token);
        $directorPoolCategory = $this->createCategory('统一价督导分类' . $this->token);

        $mainCategory = $this->createCategory('统一价主服务分类' . $this->token, [
            'booking_butler_enabled' => 1,
            'booking_butler_category_id' => $butlerPoolCategory,
            'booking_director_enabled' => 1,
            'booking_director_category_id' => $directorPoolCategory,
        ]);

        $noRelationCategory = $this->createCategory('统一价无关联分类' . $this->token, [
            'booking_butler_enabled' => 1,
            'booking_director_enabled' => 1,
        ]);

        $mainStaff = $this->createStaff($mainCategory, '统一价主服务人员');

        // 督导分类下放一个人并制造满档
        $directorStaff = $this->createStaff($directorPoolCategory, '统一价督导人员');
        $this->createPackage($directorStaff, '督导满档套餐' . $this->token, [
            'region_prices' => $this->districtRegionPrice(500.0),
        ]);
        Db::name('schedule')->insert([
            'staff_id' => $directorStaff,
            'schedule_date' => $date,
            'time_slot' => 0,
            'status' => 0,
            'create_time' => $now,
            'update_time' => $now,
        ]);

        $mainPackage = $this->createPackage($mainStaff, '统一价主套餐' . $this->token, [
            'region_prices' => $this->districtRegionPrice(1000.0),
        ]);
        $includeButlerPackage = $this->createPackage($mainStaff, '包含管家套餐' . $this->token, [
            'include_butler' => 1,
            'region_prices' => $this->districtRegionPrice(2000.0),
        ]);

        // 推荐附加项 sort 更低，普通附加项 sort 更高
        $recommendAddon = $this->createAddon($mainStaff, '推荐附加项' . $this->token, 10.0, [
            'is_recommend' => 1,
            'sort' => 0,
        ]);
        $normalAddon = $this->createAddon($mainStaff, '普通附加项' . $this->token, 20.0, [
            'is_recommend' => 0,
            'sort' => 100,
        ]);

        return [
            'user_id' => $userId,
            'main_category' => $mainCategory,
            'no_relation_category' => $noRelationCategory,
            'main_staff' => $mainStaff,
            'main_package' => $mainPackage,
            'include_butler_package' => $includeButlerPackage,
            'recommend_addon' => $recommendAddon,
            'normal_addon' => $normalAddon,
            'date' => $date,
        ];
    }

    private function createCategory(string $name, array $extra = []): int
    {
        $now = time();
        $categoryId = (int)Db::name('service_category')->insertGetId(array_merge([
            'name' => $name,
            'pid' => 0,
            'sort' => 0,
            'is_show' => 1,
            'create_time' => $now,
            'update_time' => $now,
        ], $extra));
        $this->categoryIds[] = $categoryId;

        return $categoryId;
    }

    private function createStaff(int $categoryId, string $name): int
    {
        $now = time();
        do {
            $mobile = '13' . str_pad((string)random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
        } while (Db::name('staff')->where('mobile', $mobile)->count() > 0);

        $staffId = (int)Db::name('staff')->insertGetId([
            'sn' => Staff::generateSn(),
            'name' => $name . $this->token,
            'avatar' => 'uploads/regression/staff.png',
            'mobile' => $mobile,
            'mobile_full' => $mobile,
            'category_id' => $categoryId,
            'list_intro' => '统一价回归测试',
            'rating' => 5,
            'sort' => 0,
            'is_recommend' => 0,
            'status' => Staff::STATUS_ENABLE,
            'audit_status' => Staff::AUDIT_PASS,
            'create_time' => $now,
            'update_time' => $now,
        ]);
        $this->staffIds[] = $staffId;

        return $staffId;
    }

    private function createPackage(int $staffId, string $name, array $extra = []): int
    {
        $result = PackageLogic::add(array_merge([
            'staff_id' => $staffId,
            'name' => $name,
            'duration' => 0,
        ], $extra));
        $this->assertTrue($result, '套餐夹具必须创建成功：' . PackageLogic::getError());

        $packageId = (int)Db::name('service_package')
            ->where('staff_id', $staffId)
            ->where('name', $name)
            ->value('id');
        if ($packageId > 0) {
            $this->packageIds[] = $packageId;
        }

        return $packageId;
    }

    private function createAddon(int $staffId, string $name, float $price, array $extra = []): int
    {
        $result = AddonLogic::add(array_merge([
            'staff_id' => $staffId,
            'name' => $name,
            'price' => $price,
        ], $extra));
        $this->assertTrue($result, '附加项夹具必须创建成功：' . AddonLogic::getError());

        $addonId = (int)Db::name('service_addon')
            ->where('staff_id', $staffId)
            ->where('name', $name)
            ->value('id');
        if ($addonId > 0) {
            $this->addonIds[] = $addonId;
        }

        return $addonId;
    }

    /**
     * @param float $price
     * @param string $districtCode
     * @param string $districtName
     * @return array<int, array<string, mixed>>
     */
    private function districtRegionPrice(float $price, string $districtCode = '130102', string $districtName = '长安区'): array
    {
        return [[
            'region_level' => ServicePackageRegionPrice::LEVEL_DISTRICT,
            'province_code' => '130000',
            'province_name' => '河北省',
            'city_code' => '130100',
            'city_name' => '石家庄市',
            'district_code' => $districtCode,
            'district_name' => $districtName,
            'price' => $price,
        ]];
    }

    private function regionContext(): array
    {
        return [
            'province_code' => '130000',
            'province_name' => '河北省',
            'city_code' => '130100',
            'city_name' => '石家庄市',
            'district_code' => '130102',
            'district_name' => '长安区',
        ];
    }

    private function roleConfig(array $configs, string $roleKey): array
    {
        foreach ($configs as $config) {
            if ((string)($config['role_key'] ?? '') === $roleKey) {
                return $config;
            }
        }

        return [];
    }

    private function snapshotConfig(): void
    {
        foreach (self::CONFIG_KEYS as $key) {
            $row = Db::name('config')->where('type', 'feature_switch')->where('name', $key)->find();
            $this->originalConfig[$key] = $row ?: null;
        }
    }

    private function restoreConfig(): void
    {
        try {
            foreach (self::CONFIG_KEYS as $key) {
                $original = $this->originalConfig[$key] ?? null;
                if ($original === null) {
                    Db::name('config')->where('type', 'feature_switch')->where('name', $key)->delete();
                    continue;
                }
                ConfigService::set('feature_switch', $key, $original['value']);
            }
        } catch (Throwable $e) {
            fwrite(STDERR, '功能开关配置恢复失败：' . $e->getMessage() . "\n");
        }
    }

    private function cleanup(): void
    {
        try {
            if ($this->staffIds) {
                Db::name('schedule')->whereIn('staff_id', $this->staffIds)->delete();
            }
            if ($this->packageIds) {
                Db::name('service_package_addon')->whereIn('package_id', $this->packageIds)->delete();
                Db::name('service_package_region_price')->whereIn('package_id', $this->packageIds)->delete();
                Db::name('service_package')->whereIn('id', $this->packageIds)->delete();
            }
            if ($this->addonIds) {
                Db::name('service_package_addon')->whereIn('addon_id', $this->addonIds)->delete();
                Db::name('service_addon')->whereIn('id', $this->addonIds)->delete();
            }
            if ($this->staffIds) {
                Db::name('staff')->whereIn('id', $this->staffIds)->delete();
            }
            if ($this->categoryIds) {
                Db::name('service_category')->whereIn('id', $this->categoryIds)->delete();
            }
            if ($this->cityPoolIds) {
                Db::name('service_city_pool')->whereIn('id', $this->cityPoolIds)->delete();
            }
            if ($this->userIds) {
                Db::name('user')->whereIn('id', $this->userIds)->delete();
            }
        } catch (Throwable $e) {
            fwrite(STDERR, '临时数据清理失败：' . $e->getMessage() . "\n");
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
    (new BookingUniformRoleTest())->run();
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL - ' . $e->getMessage() . "\n");
    exit(1);
}
