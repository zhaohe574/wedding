<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 预约流程服务
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\service;

use app\common\model\schedule\Schedule;
use app\common\model\service\ServiceAddon;
use app\common\model\service\ServiceCategory;
use app\common\model\service\ServicePackage;
use app\common\model\service\ServicePackageAddon;
use app\common\model\staff\Staff;

/**
 * 预约流程统一服务
 */
class BookingFlowService
{
    public const ROLE_BUTLER = 'butler';
    public const ROLE_DIRECTOR = 'director';

    public const ROLE_SKIP_LABEL = '否，后续自行预约';

    /**
     * @notes 判断指定角色是否开启自主挑选
     * @param string $roleKey
     * @return bool
     */
    public static function isRoleSelfPickEnabled(string $roleKey): bool
    {
        $key = $roleKey === self::ROLE_BUTLER
            ? 'booking_butler_self_pick'
            : ($roleKey === self::ROLE_DIRECTOR ? 'booking_director_self_pick' : '');
        if ($key === '') {
            return true;
        }

        return (int) ConfigService::get('feature_switch', $key, 1) === 1;
    }

    /**
     * @notes 获取服务人员预约附加项
     * @param int $staffId
     * @param int $packageId
     * @return array
     */
    public static function getStaffBookingAddons(int $staffId, int $packageId = 0): array
    {
        if ($staffId <= 0) {
            return [];
        }

        $query = ServiceAddon::where('staff_id', $staffId)
            ->whereNull('delete_time')
            ->where('is_show', 1);

        if ($packageId > 0) {
            $package = ServicePackage::where('id', $packageId)
                ->where('staff_id', $staffId)
                ->whereNull('delete_time')
                ->find();
            if (!$package) {
                return [];
            }

            $allowedAddonIds = ServicePackageAddon::getAddonIds($packageId);
            if (empty($allowedAddonIds)) {
                return [];
            }

            $query->whereIn('id', $allowedAddonIds);
        }

        return $query
            ->field('id, staff_id, category_id, name, price, original_price, image, description, sort, is_recommend')
            ->order('is_recommend', 'desc')
            ->order('sort', 'desc')
            ->order('id', 'desc')
            ->select()
            ->toArray();
    }

    /**
     * @notes 获取角色统一价（自主挑选关闭时按平台统一安排收费）
     * @param string $roleKey
     * @return float
     */
    public static function getRoleUniformPrice(string $roleKey): float
    {
        $configKey = $roleKey === self::ROLE_BUTLER
            ? 'booking_butler_uniform_price'
            : ($roleKey === self::ROLE_DIRECTOR ? 'booking_director_uniform_price' : '');
        if ($configKey === '') {
            return 0.0;
        }

        $raw = ConfigService::get('feature_switch', $configKey, 0);

        return round(max((float)$raw, 0.0), 2);
    }

    /**
     * @notes 规范化预约附加项 ID
     * @param mixed $addonIds
     * @return array
     */
    public static function normalizeAddonIds($addonIds): array
    {
        if (is_string($addonIds)) {
            $addonIds = $addonIds === '' ? [] : explode(',', $addonIds);
        }

        if (!is_array($addonIds)) {
            return [];
        }

        $addonIds = array_map('intval', $addonIds);
        $addonIds = array_filter($addonIds, static fn (int $addonId) => $addonId > 0);
        return array_values(array_unique($addonIds));
    }

    /**
     * @notes 校验并获取已选预约附加项
     * @param int $staffId
     * @param int $packageId
     * @param array $addonIds
     * @return array
     */
    public static function resolveSelectedAddons(int $staffId, int $packageId, array $addonIds): array
    {
        $addonIds = self::normalizeAddonIds($addonIds);
        if ($staffId <= 0 || empty($addonIds)) {
            return [];
        }

        $addonMap = [];
        foreach (self::getStaffBookingAddons($staffId, $packageId) as $addon) {
            $addonMap[(int)($addon['id'] ?? 0)] = $addon;
        }

        $result = [];
        foreach ($addonIds as $addonId) {
            if (!isset($addonMap[$addonId])) {
                throw new \InvalidArgumentException('预约附加项已失效，请重新选择');
            }
            $result[] = $addonMap[$addonId];
        }

        return $result;
    }

    /**
     * @notes 获取服务分类关联角色配置
     *
     * 传了 region/date 时顺带解析「平台统一安排」的默认套餐价格，供预约步骤页展示；
     * 不传则只返回开关与默认图（后台列表等场景）。
     *
     * @param int $categoryId
     * @param array $regionContext
     * @param string $date
     * @param int $userId
     * @return array
     */
    public static function getCategoryRoleConfigs(
        int $categoryId,
        array $regionContext = [],
        string $date = '',
        int $userId = 0
    ): array {
        if ($categoryId <= 0) {
            return [];
        }

        $category = ServiceCategory::find($categoryId);
        if (!$category) {
            return [];
        }

        $categoryData = $category->getData();
        $result = [];

        foreach ([
            self::ROLE_BUTLER => [
                'enabled_field' => 'booking_butler_enabled',
                'category_field' => 'booking_butler_category_id',
                'image_field' => 'booking_butler_image',
            ],
            self::ROLE_DIRECTOR => [
                'enabled_field' => 'booking_director_enabled',
                'category_field' => 'booking_director_category_id',
                'image_field' => 'booking_director_image',
            ],
        ] as $roleKey => $config) {
            $enabled = (int)($categoryData[$config['enabled_field']] ?? 0) === 1;
            $relatedCategoryId = (int)($categoryData[$config['category_field']] ?? 0);
            $selfPickEnabled = self::isRoleSelfPickEnabled($roleKey);
            if (!$enabled || ($selfPickEnabled && $relatedCategoryId <= 0)) {
                continue;
            }

            $relatedCategory = $relatedCategoryId > 0 ? ServiceCategory::find($relatedCategoryId) : null;
            $defaultPrice = 0.0;
            $defaultPackageName = '';
            $available = false;

            if (!$selfPickEnabled) {
                // 关闭自主挑选：人员由平台统一安排，不查候选人与档期，直接返回统一价
                $defaultPrice = self::getRoleUniformPrice($roleKey);
                $defaultPackageName = '平台统一安排';
                $available = true;
            } elseif ($regionContext || $date !== '') {
                // 只有详情/预约这类带真实日期与地区的调用才解析价格，避免无谓查询
                $candidates = self::fetchRoleCandidatesByCategory(
                    $relatedCategoryId,
                    $roleKey,
                    $regionContext,
                    $date,
                    $userId
                );
                $candidate = self::pickAvailableCandidate($candidates);
                if (!empty($candidate)) {
                    $defaultPrice = round((float)($candidate['price'] ?? 0), 2);
                    $defaultPackageName = (string)($candidate['package_name'] ?? '');
                    $available = true;
                }
            }

            $result[] = [
                'role_key' => $roleKey,
                'role_label' => self::getRoleLabel($roleKey),
                'related_category_id' => $relatedCategoryId,
                'related_category_name' => $relatedCategory ? (string)$relatedCategory->name : '',
                'skip_option_label' => self::ROLE_SKIP_LABEL,
                // 步骤页头图：后台分类里配置的默认图，不用服务人员头像
                'image' => (string)($categoryData[$config['image_field']] ?? ''),
                // 自主挑选关闭时人员由平台统一安排，前端只让用户选「需不需要」
                'self_pick_enabled' => $selfPickEnabled,
                'auto_assign' => !$selfPickEnabled,
                'default_price' => $defaultPrice,
                'default_package_name' => $defaultPackageName,
                'schedule_available' => $available,
            ];
        }

        return $result;
    }

    /**
     * @notes 获取单个角色配置
     * @param int $categoryId
     * @param string $roleKey
     * @return array
     */
    public static function getCategoryRoleConfig(int $categoryId, string $roleKey): array
    {
        foreach (self::getCategoryRoleConfigs($categoryId) as $config) {
            if (($config['role_key'] ?? '') === $roleKey) {
                return $config;
            }
        }

        return [];
    }

    /**
     * @notes 获取预约角色候选人员
     * @param int $serviceStaffId
     * @param string $roleKey
     * @param array $regionContext
     * @param string $date
     * @return array
     */
    public static function getRoleCandidates(
        int $serviceStaffId,
        string $roleKey,
        array $regionContext = [],
        string $date = '',
        int $userId = 0
    ): array {
        if ($serviceStaffId <= 0 || !in_array($roleKey, [self::ROLE_BUTLER, self::ROLE_DIRECTOR], true)) {
            return [];
        }

        $serviceStaff = Staff::where('id', $serviceStaffId)
            ->where('status', Staff::STATUS_ENABLE)
            ->where('audit_status', Staff::AUDIT_PASS)
            ->whereNull('delete_time')
            ->find();
        if (!$serviceStaff) {
            return [];
        }

        $config = self::getCategoryRoleConfig((int)$serviceStaff->category_id, $roleKey);
        if (empty($config)) {
            return [];
        }

        $normalizedRegion = [];
        if (PackageRegionPriceService::hasRegionContext($regionContext)) {
            $normalizedRegion = PackageRegionPriceService::validateEnabledRegion($regionContext);
        }

        return self::fetchRoleCandidatesByCategory(
            (int)$config['related_category_id'],
            $roleKey,
            $normalizedRegion,
            $date,
            $userId
        );
    }

    /**
     * @notes 校验并返回角色已选候选人
     * @param int $serviceStaffId
     * @param string $roleKey
     * @param int $selectedStaffId
     * @param int $selectedPackageId
     * @param array $regionContext
     * @param string $date
     * @return array
     */
    public static function resolveSelectedRoleCandidate(
        int $serviceStaffId,
        string $roleKey,
        int $selectedStaffId,
        int $selectedPackageId,
        array $regionContext = [],
        string $date = '',
        int $userId = 0
    ): array {
        if ($selectedStaffId <= 0 || $selectedPackageId <= 0) {
            throw new \InvalidArgumentException('预约人选参数错误');
        }

        $candidates = self::getRoleCandidates(
            $serviceStaffId,
            $roleKey,
            $regionContext,
            $date,
            $userId
        );
        foreach ($candidates as $candidate) {
            if ((int)($candidate['staff_id'] ?? 0) !== $selectedStaffId) {
                continue;
            }

            if ((int)($candidate['package_id'] ?? 0) !== $selectedPackageId) {
                throw new \InvalidArgumentException('预约人选套餐已变更，请重新选择');
            }

            if (isset($candidate['schedule_available']) && !$candidate['schedule_available']) {
                $message = (string)($candidate['schedule_message'] ?? '');
                throw new \InvalidArgumentException($message !== '' ? $message : '所选服务人员当前档期不可预约');
            }

            return $candidate;
        }

        throw new \InvalidArgumentException('所选预约人选已失效，请重新选择');
    }

    /**
     * @notes 「平台统一安排」时自动指定角色人员
     *
     * 用户只勾选需不需要管家/督导，不再挑人。这里按候选排序（推荐 → 排序 → 评分 → 单量）
     * 取第一个该日期可约的人及其推荐套餐，与人工选择的校验口径完全一致。
     *
     * @param int $serviceStaffId
     * @param string $roleKey
     * @param array $regionContext
     * @param string $date
     * @param int $userId
     * @return array
     */
    public static function resolveAutoRoleCandidate(
        int $serviceStaffId,
        string $roleKey,
        array $regionContext = [],
        string $date = '',
        int $userId = 0
    ): array {
        $candidates = self::getRoleCandidates(
            $serviceStaffId,
            $roleKey,
            $regionContext,
            $date,
            $userId
        );

        $candidate = self::pickAvailableCandidate($candidates);
        if (!empty($candidate)) {
            return $candidate;
        }

        throw new \InvalidArgumentException(
            self::getRoleLabel($roleKey) . '在当前日期暂无可安排人员，请选择不需要或更换日期'
        );
    }

    /**
     * @notes 关闭自主挑选时解析统一价协作项
     *
     * 不查关联人员、不校验任何档期，只确认主服务分类已开放该角色，按配置的统一价生成订单项。
     *
     * @param int $serviceStaffId
     * @param string $roleKey
     * @return array
     */
    public static function resolveUniformRoleItem(int $serviceStaffId, string $roleKey): array
    {
        if ($serviceStaffId <= 0 || !in_array($roleKey, [self::ROLE_BUTLER, self::ROLE_DIRECTOR], true)) {
            throw new \InvalidArgumentException('预约人选参数错误');
        }

        $serviceStaff = Staff::where('id', $serviceStaffId)
            ->where('status', Staff::STATUS_ENABLE)
            ->where('audit_status', Staff::AUDIT_PASS)
            ->whereNull('delete_time')
            ->find();
        if (!$serviceStaff) {
            throw new \InvalidArgumentException('服务人员不存在或已停用');
        }

        $config = self::getCategoryRoleConfig((int)$serviceStaff->category_id, $roleKey);
        if (empty($config)) {
            throw new \InvalidArgumentException('当前服务未开放' . self::getRoleLabel($roleKey));
        }

        return [
            'role_key' => $roleKey,
            'role_label' => self::getRoleLabel($roleKey),
            'staff_id' => 0,
            'name' => '',
            'avatar' => '',
            'category_id' => (int)($config['related_category_id'] ?? 0),
            'package_id' => 0,
            'package_name' => '平台统一安排',
            'package_description' => '',
            'price' => self::getRoleUniformPrice($roleKey),
            'original_price' => 0.0,
            'schedule_available' => true,
            'schedule_message' => '',
        ];
    }

    /**
     * @notes 从候选人列表里取第一个档期可约的
     * @param array $candidates
     * @return array
     */
    protected static function pickAvailableCandidate(array $candidates): array
    {
        foreach ($candidates as $candidate) {
            if (isset($candidate['schedule_available']) && !$candidate['schedule_available']) {
                continue;
            }
            return $candidate;
        }

        return [];
    }

    /**
     * @notes 获取角色中文名称
     * @param string $roleKey
     * @return string
     */
    public static function getRoleLabel(string $roleKey): string
    {
        $map = [
            self::ROLE_BUTLER => '婚礼管家',
            self::ROLE_DIRECTOR => '婚礼督导',
        ];

        return $map[$roleKey] ?? '关联服务';
    }

    /**
     * @notes 查询某分类下的预约候选人（推荐项优先，推荐缺失时回退全部可售）
     * @param int $categoryId
     * @param string $roleKey
     * @param array $regionContext
     * @param string $date
     * @return array
     */
    protected static function fetchRoleCandidatesByCategory(
        int $categoryId,
        string $roleKey,
        array $regionContext = [],
        string $date = '',
        int $userId = 0
    ): array {
        if ($categoryId <= 0) {
            return [];
        }

        $staffList = Staff::where('category_id', $categoryId)
            ->where('status', Staff::STATUS_ENABLE)
            ->where('audit_status', Staff::AUDIT_PASS)
            ->whereNull('delete_time')
            ->order('is_recommend', 'desc')
            ->order('sort', 'desc')
            ->order('id', 'desc')
            ->field('id, name, avatar, category_id, is_recommend, sort, rating, order_count, review_count')
            ->select()
            ->toArray();

        Staff::injectServiceStats($staffList);
        usort($staffList, static function (array $a, array $b) {
            $aRecommend = (int)($a['is_recommend'] ?? 0);
            $bRecommend = (int)($b['is_recommend'] ?? 0);
            if ($aRecommend !== $bRecommend) {
                return $bRecommend <=> $aRecommend;
            }

            $aSort = (int)($a['sort'] ?? 0);
            $bSort = (int)($b['sort'] ?? 0);
            if ($aSort !== $bSort) {
                return $bSort <=> $aSort;
            }

            $aRating = (float)($a['rating'] ?? 0);
            $bRating = (float)($b['rating'] ?? 0);
            if ($aRating != $bRating) {
                return $bRating <=> $aRating;
            }

            $aOrderCount = (int)($a['order_count'] ?? 0);
            $bOrderCount = (int)($b['order_count'] ?? 0);
            if ($aOrderCount !== $bOrderCount) {
                return $bOrderCount <=> $aOrderCount;
            }

            return (int)($b['id'] ?? 0) <=> (int)($a['id'] ?? 0);
        });

        $result = [];
        foreach ($staffList as $staff) {
            $staffId = (int)($staff['id'] ?? 0);
            $package = self::getRecommendedPackage($staffId, $regionContext);
            if (empty($package)) {
                continue;
            }

            $scheduleStatus = self::resolveScheduleStatus($staffId, $date, $userId);
            $result[] = [
                'role_key' => $roleKey,
                'role_label' => self::getRoleLabel($roleKey),
                'staff_id' => $staffId,
                'name' => (string)($staff['name'] ?? ''),
                'avatar' => (string)($staff['avatar'] ?? ''),
                'category_id' => (int)($staff['category_id'] ?? 0),
                'package_id' => (int)$package['id'],
                'package_name' => (string)$package['name'],
                'package_description' => (string)($package['description'] ?? ''),
                'price' => round((float)$package['price'], 2),
                'original_price' => round((float)($package['original_price'] ?? 0), 2),
                'schedule_available' => $scheduleStatus['available'],
                'schedule_message' => $scheduleStatus['message'],
            ];
        }

        return $result;
    }

    /**
     * @notes 获取推荐套餐
     * @param int $staffId
     * @param array $regionContext
     * @return array
     */
    protected static function getRecommendedPackage(int $staffId, array $regionContext = []): array
    {
        if ($staffId <= 0) {
            return [];
        }

        $packages = ServicePackage::where('staff_id', $staffId)
            ->where('is_show', 1)
            ->whereNull('delete_time')
            ->select()
            ->toArray();

        if (empty($packages)) {
            return [];
        }

        if (PackageRegionPriceService::hasRegionContext($regionContext)) {
            $packages = PackageRegionPriceService::applyResolvedPrices($packages, $regionContext, true);
            if (empty($packages)) {
                return [];
            }
        }

        $packages = ServicePackage::sortForSelection($packages);
        $first = $packages[0];

        return [
            'id' => (int)($first['id'] ?? 0),
            'name' => (string)($first['name'] ?? ''),
            'description' => (string)($first['description'] ?? ''),
            'price' => round((float)($first['price'] ?? 0), 2),
            'original_price' => round((float)($first['original_price'] ?? 0), 2),
            'category_id' => (int)($first['category_id'] ?? 0),
        ];
    }

    /**
     * @notes 查询档期状态
     * @param int $staffId
     * @param string $date
     * @return array
     */
    protected static function resolveScheduleStatus(int $staffId, string $date, int $userId = 0): array
    {
        $date = trim($date);
        if ($staffId <= 0 || $date === '') {
            return [
                'available' => true,
                'message' => '',
            ];
        }

        [$available, $message] = Schedule::checkAvailabilityForUserWithReason(
            $staffId,
            $date,
            $userId,
            0
        );
        return [
            'available' => $available,
            'message' => (string)$message,
        ];
    }
}
