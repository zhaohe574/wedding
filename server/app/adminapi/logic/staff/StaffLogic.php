<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 工作人员管理逻辑
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\adminapi\logic\staff;

use app\common\logic\BaseLogic;
use app\common\model\auth\Admin;
use app\common\model\auth\AdminRole;
use app\common\model\service\ServiceAddon;
use app\common\model\service\ServicePackage;
use app\common\model\service\ServicePackageAddon;
use app\common\service\PackageRegionPriceService;
use app\common\model\staff\Staff;
use app\common\model\staff\StaffBadgeRelation;
use app\common\model\staff\StaffCertificate;
use app\common\model\staff\StaffTag;
use app\common\model\staff\StaffWork;
use app\common\model\user\User;
use app\common\service\ConfigService;
use app\common\service\FileService;
use app\common\service\MonthlyReportService;
use app\common\service\PasswordService;
use app\common\service\StaffBadgeService;
use app\common\service\StaffPriceService;
use app\common\service\StaffRankService;
use app\common\service\StaffService;
use app\common\service\StaffTagReviewService;
use app\common\service\StaffTeamService;
use app\common\service\InternalNotificationService;
use app\adminapi\logic\service\PackageLogic;
use think\facade\Db;
use think\facade\Config;
use think\facade\Log;

/**
 * 工作人员管理逻辑
 * Class StaffLogic
 * @package app\adminapi\logic\staff
 */
class StaffLogic extends BaseLogic
{
    /** 轮播高度上限（rpx）：前端 bannerStageHeight 的同名上限必须与它一致 */
    private const BANNER_HEIGHT_MAX = 1600;

    /**
     * @notes 获取工作人员详情
     * @param int $id
     * @return array
     */
    public static function detail(int $id): array
    {
        $staff = Staff::with(['category', 'works', 'certificates'])
            ->find($id);

        if (!$staff) {
            return [];
        }

        $data = $staff->toArray();
        $displayPrice = StaffPriceService::getDisplayPriceByStaffId((int)$staff->id);
        $data['price'] = $displayPrice['price'];
        $data['has_price'] = $displayPrice['has_price'];
        $data['price_text'] = $displayPrice['price_text'];
        $data['tag_ids'] = StaffTag::getTagIds($id);
        $data['packages'] = self::getStaffOwnedPackages($id);
        $data['monthly_report_material'] = MonthlyReportService::materialByStaffId((int)$staff->id);
        // 编辑场景需要完整手机号：优先 mobile_full，否则用原始 mobile（toArray 中 mobile 已被 getMobileAttr 脱敏）
        $fullMobile = $staff->getData('mobile_full') ?: $staff->getData('mobile');
        $data['mobile'] = $fullMobile;
        $data['mobile_full'] = $fullMobile;
        $data['admin_id'] = (int)($staff->admin_id ?? 0);
        $data['admin_account'] = '';
        $data['admin_disable'] = 0;
        if (!empty($staff->admin_id)) {
            $admin = Admin::field('id, account, disable')->find($staff->admin_id);
            if ($admin) {
                $data['admin_account'] = $admin->account;
                $data['admin_disable'] = (int)$admin->disable;
            }
        }

        $data = array_merge($data, StaffTagReviewService::getProfileTagState((int) $staff->id));
        $data['badge_ids'] = StaffBadgeRelation::getBadgeIds($id);
        $data = StaffBadgeService::injectBadgesAndTeamToRow($data, 'id', false);

        // 置顶字段兜底：列未就绪或历史数据为空时统一返回 0
        if (StaffRankService::hasTopColumns()) {
            $data['is_top'] = (int)($data['is_top'] ?? 0) === 1 ? 1 : 0;
            $data['top_sort'] = max(0, min(9999, (int)($data['top_sort'] ?? 0)));
        } else {
            $data['is_top'] = 0;
            $data['top_sort'] = 0;
        }

        return $data;
    }

    /**
     * @notes 添加工作人员
     * @param array $params
     * @return bool
     */
    public static function add(array $params)
    {
        Db::startTrans();
        try {
            $userId = (int) ($params['user_id'] ?? 0);
            if ($userId <= 0) {
                throw new \Exception('请选择系统用户');
            }
            $user = User::find($userId);
            if (!$user) {
                throw new \Exception('系统用户不存在');
            }
            $boundStaff = Staff::where('user_id', $userId)->find();
            if ($boundStaff) {
                throw new \Exception('该用户已绑定服务人员');
            }

            // 生成工号
            $params['sn'] = Staff::generateSn();
            $params['create_time'] = time();
            $params['update_time'] = time();

            // 处理手机号：脱敏列与完整列必须始终同源
            $mobile = trim((string)($params['mobile'] ?? ''));

            // 创建工作人员
            $createData = [
                'user_id' => $userId,
                'sn' => $params['sn'],
                'name' => $params['name'],
                'avatar' => $params['avatar'] ?? '',
                'mobile' => $mobile,
                'mobile_full' => $mobile,
                'category_id' => $params['category_id'] ?? 0,
                'experience_years' => $params['experience_years'] ?? 0,
                'list_intro' => trim((string)($params['list_intro'] ?? '')),
                'profile' => $params['profile'] ?? '',
                'service_desc' => $params['service_desc'] ?? '',
                'long_detail' => $params['long_detail'] ?? '',
                'sort' => $params['sort'] ?? 0,
                'is_recommend' => $params['is_recommend'] ?? 0,
                'status' => $params['status'] ?? 1,
                'audit_status' => Staff::AUDIT_PASS,
                'create_time' => time(),
                'update_time' => time(),
            ];
            // 平台管理员可写入独立置顶字段（列未就绪时不写，避免 SQL 报错）
            if (StaffRankService::hasTopColumns() && !empty($params['is_platform_admin'])) {
                $isTop = (int)($params['is_top'] ?? 0) === 1 ? 1 : 0;
                $createData['is_top'] = $isTop;
                $createData['top_sort'] = $isTop === 1 ? (int)($params['top_sort'] ?? 0) : 0;
            }
            $staff = Staff::create($createData);

            $adminAccount = '';
            $adminPassword = '';
            {
                if (!empty($params['admin_id'])) {
                    \app\common\service\AccountBindingService::assertManage((int)($params['operator_id'] ?? 0));
                    $adminId = (int)$params['admin_id'];
                    $existingAdmin = Admin::find($adminId);
                    if (!$existingAdmin || ((int)$existingAdmin->user_id > 0 && (int)$existingAdmin->user_id !== $userId)) {
                        throw new \Exception('所选后台账号不存在或已关联其他用户');
                    }
                    $roleId = StaffService::getStaffRoleId();
                    if ($roleId <= 0) throw new \Exception('服务人员角色不存在');
                    if (!AdminRole::where('admin_id', $adminId)->where('role_id', $roleId)->find()) {
                        AdminRole::create(['admin_id' => $adminId, 'role_id' => $roleId]);
                    }
                } else {
                [$adminId, $adminAccount, $adminPassword] = self::createStaffAdmin($staff);
                }
                if ($adminId > 0) {
                    $staff->save([
                        'admin_id' => $adminId,
                        'update_time' => time(),
                    ]);
                }
                \app\common\service\AccountBindingService::bind($adminId, $userId,
                    (int)($params['operator_id'] ?? 0), '管理员新建服务人员', (int)$staff->id);
            }

            // 设置标签
            if (!empty($params['tag_ids'])) {
                StaffTagReviewService::syncEffectiveTags((int) $staff->id, (int) ($params['category_id'] ?? 0), $params['tag_ids']);
            }

            // 平台管理员可写入官方头衔
            if (!empty($params['is_platform_admin']) && !empty($params['badge_ids']) && is_array($params['badge_ids'])) {
                StaffBadgeService::syncStaffBadges((int)$staff->id, (int)($params['category_id'] ?? 0), $params['badge_ids']);
            }

            if (array_key_exists('monthly_report_material', $params) && is_array($params['monthly_report_material'])) {
                $materialParams = self::normalizeMonthlyReportMaterialParams(
                    $params['monthly_report_material'],
                    (string)($params['name'] ?? $staff->name)
                );
                if ($materialParams !== null) {
                    MonthlyReportService::materialSaveForStaff((int)$staff->id, $materialParams);
                }
            }

            self::notifyStaffAdminOpened($staff, $adminAccount, $adminPassword);
            Db::commit();
            return [
                'staff_id' => $staff->id,
                'admin_account' => $adminAccount,
                'admin_password' => $adminPassword,
            ];
        } catch (\Exception $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 编辑工作人员
     * @param array $params
     * @return bool
     */
    public static function edit(array $params): bool
    {
        Db::startTrans();
        try {
            $staff = Staff::find($params['id']);
            if (!$staff) {
                throw new \Exception('工作人员不存在');
            }

            $userId = array_key_exists('user_id', $params) ? (int) $params['user_id'] : (int) $staff->user_id;
            if ($userId !== (int)$staff->user_id) {
                throw new \Exception('请通过账号绑定操作换绑，资料编辑不能修改身份');
            }
            if (!$userId && (int)($params['status'] ?? $staff->status) === 1) {
                throw new \Exception('请先绑定账号再启用服务人员');
            }
            if ($userId > 0) {
                $user = User::find($userId);
                if (!$user) {
                    throw new \Exception('系统用户不存在');
                }
                $boundStaff = Staff::where('user_id', $userId)
                    ->where('id', '<>', $staff->id)
                    ->find();
                if ($boundStaff) {
                    throw new \Exception('该用户已绑定服务人员');
                }
            }

            // 处理手机号：显式传入（含置空）时脱敏列与完整列同步；未传时沿用原始完整号
            $rawMobile = (string)($staff->getData('mobile_full') ?: $staff->getData('mobile') ?? '');
            $mobile = array_key_exists('mobile', $params)
                ? trim((string)($params['mobile'] ?? ''))
                : $rawMobile;
            $oldCategoryId = (int)$staff->category_id;
            $newCategoryId = (int)($params['category_id'] ?? $oldCategoryId);

            // 更新工作人员信息
            $updateData = [
                'user_id' => $userId ?: null,
                'name' => $params['name'],
                'mobile' => $mobile,
                'mobile_full' => $mobile,
                'category_id' => $params['category_id'] ?? $staff->category_id,
                'experience_years' => $params['experience_years'] ?? $staff->experience_years,
                'profile' => $params['profile'] ?? $staff->profile,
                'service_desc' => $params['service_desc'] ?? $staff->service_desc,
                'long_detail' => $params['long_detail'] ?? $staff->long_detail,
                'sort' => $params['sort'] ?? $staff->sort,
                'is_recommend' => $params['is_recommend'] ?? $staff->is_recommend,
                'status' => $params['status'] ?? $staff->status,
                'update_time' => time(),
            ];
            // avatar 有 getter（空值会回落默认占位图），未传时必须读原始值，避免把默认图写回库
            $updateData['avatar'] = array_key_exists('avatar', $params)
                ? (string)($params['avatar'] ?? '')
                : (string)($staff->getData('avatar') ?? '');
            if (array_key_exists('list_intro', $params)) {
                $updateData['list_intro'] = trim((string)($params['list_intro'] ?? ''));
            }
            // 平台管理员可按传入更新独立置顶字段；非平台管理员不得修改
            if (StaffRankService::hasTopColumns() && !empty($params['is_platform_admin'])) {
                if (array_key_exists('is_top', $params)) {
                    $updateData['is_top'] = (int)($params['is_top'] ?? 0) === 1 ? 1 : 0;
                }
                if (array_key_exists('top_sort', $params)) {
                    $updateData['top_sort'] = max(0, min(9999, (int)($params['top_sort'] ?? 0)));
                }
            }

            $staff->save($updateData);

            if ($newCategoryId > 0 && $newCategoryId !== $oldCategoryId) {
                self::syncOwnedPackageCategory($staff->id, $newCategoryId);
                self::syncOwnedAddonCategory($staff->id, $newCategoryId);
                StaffBadgeService::pruneIncompatibleCategoryBadges((int)$staff->id, $newCategoryId);
            }

            if (!empty($staff->admin_id)) {
                $adminUpdate = [];
                if (array_key_exists('name', $params)) {
                    $adminUpdate['name'] = $params['name'];
                }
                if (array_key_exists('status', $params)) {
                    $adminUpdate['disable'] = (int)($params['status'] ? 0 : 1);
                }
                if (!empty($adminUpdate)) {
                    $adminUpdate['id'] = $staff->admin_id;
                    Admin::update($adminUpdate);
                    if (!empty($adminUpdate['disable'])) \app\common\service\AccountBindingService::stopPendingWork((int)$staff->admin_id);
                }
            } elseif ($userId > 0) {
                [$adminId] = self::createStaffAdmin($staff);
                if ($adminId > 0) {
                    $staff->save([
                        'admin_id' => $adminId,
                        'update_time' => time(),
                    ]);
                }
                \app\common\service\AccountBindingService::bind($adminId, $userId,
                    (int)($params['operator_id'] ?? 0), '补开服务人员后台账号', (int)$staff->id);
            }

            // 更新标签（setTags/setPackages 要求 int，POST 的 id 为字符串）
            $staffId = (int) $params['id'];
            if (isset($params['tag_ids'])) {
                StaffTagReviewService::syncEffectiveTags($staffId, $newCategoryId, $params['tag_ids']);
            }

            // 平台管理员可写入官方头衔（array_key_exists 允许显式清空）
            if (!empty($params['is_platform_admin']) && array_key_exists('badge_ids', $params) && is_array($params['badge_ids'])) {
                StaffBadgeService::syncStaffBadges($staffId, $newCategoryId, $params['badge_ids']);
            }

            if (array_key_exists('monthly_report_material', $params) && is_array($params['monthly_report_material'])) {
                $materialParams = self::normalizeMonthlyReportMaterialParams(
                    $params['monthly_report_material'],
                    (string)($params['name'] ?? $staff->name)
                );
                if ($materialParams !== null) {
                    MonthlyReportService::materialSaveForStaff($staffId, $materialParams);
                }
            }

            Db::commit();
            return true;
        } catch (\Throwable $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 删除工作人员
     * @param array $params
     * @return bool
     */
    public static function delete(array $params): bool
    {
        return Staff::destroy($params['id']);
    }

    /**
     * @notes 批量设置官方头衔
     * @param array $params
     * @return array|false
     */
    public static function batchAssignBadges(array $params): array|false
    {
        try {
            $affected = StaffBadgeService::batchAssignBadges(
                is_array($params['staff_ids'] ?? null) ? $params['staff_ids'] : [],
                is_array($params['badge_ids'] ?? null) ? $params['badge_ids'] : [],
                (string)($params['mode'] ?? 'replace')
            );
            return ['affected_count' => $affected];
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 更新我的资料
     */
    public static function updateSelfProfile(int $staffId, array $params): array|bool
    {
        Db::startTrans();
        try {
            $staff = Staff::find($staffId);
            if (!$staff) {
                throw new \RuntimeException('服务人员不存在');
            }

            // 基本资料页与服务展示页各自局部保存：严格按提交字段合并，
            // 未提交的字段一律不写，避免两页互相覆盖；avatar 未提交时不回写 getter 默认图。
            $oldName = trim((string)($staff->getData('name') ?? ''));
            $newName = $oldName;
            $update = ['update_time' => time()];
            if (array_key_exists('name', $params)) {
                $submittedName = trim((string)$params['name']);
                if ($submittedName !== '') {
                    $update['name'] = $submittedName;
                    $newName = $submittedName;
                }
            }
            if (array_key_exists('avatar', $params)) {
                $update['avatar'] = (string)($params['avatar'] ?? '');
            }
            if (array_key_exists('mobile', $params)) {
                $mobile = trim((string)($params['mobile'] ?? ''));
                $update['mobile'] = $mobile;
                $update['mobile_full'] = $mobile;
            }
            if (array_key_exists('experience_years', $params)) {
                $update['experience_years'] = (int)($params['experience_years'] ?? 0);
            }
            if (array_key_exists('list_intro', $params)) {
                $update['list_intro'] = trim((string)($params['list_intro'] ?? ''));
            }
            if (array_key_exists('profile', $params)) {
                $update['profile'] = (string)($params['profile'] ?? '');
            }
            if (array_key_exists('service_desc', $params)) {
                $update['service_desc'] = (string)($params['service_desc'] ?? '');
            }
            if (array_key_exists('long_detail', $params)) {
                $update['long_detail'] = (string)($params['long_detail'] ?? '');
            }

            $staff->save($update);

            // 姓名是后台账号展示名，资料页改名后必须同步，避免两处不一致
            if ($newName !== $oldName && (int)$staff->admin_id > 0) {
                Admin::update(['id' => (int)$staff->admin_id, 'name' => $newName]);
            }

            $categoryId = (int) $staff->category_id;

            $tagResult = [
                'action' => 'applied',
                'message' => '标签未变化',
            ];
            if (array_key_exists('tag_ids', $params)) {
                $tagResult = StaffTagReviewService::handleSelfTagUpdate(
                    $staffId,
                    $categoryId,
                    is_array($params['tag_ids']) ? $params['tag_ids'] : [],
                    [
                        'source' => \app\common\model\staff\StaffTagApply::SOURCE_STAFF_ADMIN,
                        'submit_admin_id' => (int) ($staff->admin_id ?? 0),
                    ]
                );
            }

            if (array_key_exists('monthly_report_material', $params) && is_array($params['monthly_report_material'])) {
                $materialParams = self::normalizeMonthlyReportMaterialParams(
                    $params['monthly_report_material'],
                    (string)($params['name'] ?? $staff->name),
                    1
                );
                if ($materialParams !== null) {
                    MonthlyReportService::materialSaveForStaff($staffId, $materialParams);
                }
            }

            Db::commit();

            return [
                'tag_action' => $tagResult['action'] ?? 'applied',
                'tag_message' => $tagResult['message'] ?? '',
            ];
        } catch (\Throwable $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 归一化服务人员入口提交的月报素材
     */
    protected static function normalizeMonthlyReportMaterialParams(array $material, string $staffName, ?int $status = null): ?array
    {
        $payload = [
            'id' => (int)($material['id'] ?? 0),
            'avatar_photo' => trim((string)($material['avatar_photo'] ?? '')),
            'half_body_photo' => trim((string)($material['half_body_photo'] ?? '')),
            'english_name' => trim((string)($material['english_name'] ?? '')),
            'chinese_name' => trim($staffName),
        ];

        $hasMaterialContent = $payload['id'] > 0
            || $payload['avatar_photo'] !== ''
            || $payload['half_body_photo'] !== ''
            || $payload['english_name'] !== '';
        if (!$hasMaterialContent) {
            return null;
        }

        if (array_key_exists('status', $material)) {
            $payload['status'] = (int)$material['status'];
        }
        if ($status !== null) {
            $payload['status'] = $status;
        }

        return $payload;
    }

    /**
     * @notes 修改工作人员状态
     * @param array $params
     * @return bool
     */
    public static function changeStatus(array $params): bool
    {
        Db::startTrans();
        try {
            $current = Staff::where('id', $params['id'])->lock(true)->find();
            if (!$current) throw new \RuntimeException('服务人员不存在');
            if ((int)$params['status'] === 1) {
                $admin = Admin::where('id', (int)$current->admin_id)->lock(true)->find();
                if (!$admin || !(int)$current->user_id || (int)$admin->user_id !== (int)$current->user_id) {
                    throw new \RuntimeException('请先完成一致的账号绑定再启用');
                }
            }
            Staff::update([
                'id' => $params['id'],
                'status' => $params['status'],
                'update_time' => time(),
            ]);

            $staff = Staff::find($params['id']);
            if ($staff && !empty($staff->admin_id)) {
                Admin::update([
                    'id' => $staff->admin_id,
                    'disable' => (int)($params['status'] ? 0 : 1),
                ]);
                if (!(int)$params['status']) \app\common\service\AccountBindingService::stopPendingWork((int)$staff->admin_id);
            }
            Db::commit();
            return true;
        } catch (\Exception $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 获取所有工作人员
     * @param array $params
     * @return array
     */
    public static function getAll(array $params = []): array
    {
        $query = Staff::where('delete_time', null)
            ->where('status', Staff::STATUS_ENABLE);

        if (!empty($params['ids']) && is_array($params['ids'])) {
            $query->whereIn('id', $params['ids']);
        }

        if (!empty($params['category_id'])) {
            $query->where('category_id', $params['category_id']);
        }

        $result = $query->order('sort desc, id desc')
            ->field('id, sn, name, avatar, category_id, rating')
            ->select()
            ->toArray();
        StaffPriceService::injectDisplayPrice($result);

        // 供后台团队管理页选择器标注并置灰已被其他启用团队占用的人员
        $excludeTeamId = (int)($params['exclude_team_id'] ?? 0);
        $occupancyMap = StaffTeamService::getTeamOccupancyMap($excludeTeamId);
        foreach ($result as &$item) {
            $item['team_occupancy'] = $occupancyMap[(int)$item['id']] ?? null;
        }
        unset($item);

        return $result;
    }

    /**
     * @notes 统计数据
     * @return array
     */
    public static function statistics(int $staffId = 0): array
    {
        $query = Staff::where('delete_time', null);
        if ($staffId > 0) {
            $query->where('id', $staffId);
        }
        $total = (clone $query)->count();
        $enable = (clone $query)->where('status', Staff::STATUS_ENABLE)->count();
        $disable = (clone $query)->where('status', Staff::STATUS_DISABLE)->count();
        $recommend = (clone $query)->where('is_recommend', 1)->count();
        $top = StaffRankService::hasTopColumns()
            ? (clone $query)->where('is_top', 1)->count()
            : 0;

        return [
            'total' => $total,
            'enable' => $enable,
            'disable' => $disable,
            'recommend' => $recommend,
            'top' => $top,
        ];
    }

    /**
     * @notes 设置人员置顶
     * @param array $params
     * @return array|false 最新 ['id', 'is_top', 'top_sort']
     */
    public static function changeTop(array $params): array|false
    {
        try {
            if (!StaffRankService::hasTopColumns()) {
                throw new \RuntimeException('置顶字段尚未就绪');
            }
            $staff = Staff::find((int)($params['id'] ?? 0));
            if (!$staff) {
                throw new \RuntimeException('工作人员不存在');
            }

            $isTop = (int)($params['is_top'] ?? 0) === 1 ? 1 : 0;
            $topSort = array_key_exists('top_sort', $params)
                ? max(0, min(9999, (int)$params['top_sort']))
                : max(0, min(9999, (int)($staff->getData('top_sort') ?? 0)));

            Staff::update([
                'id' => (int)$staff->id,
                'is_top' => $isTop,
                'top_sort' => $topSort,
                'update_time' => time(),
            ]);

            return [
                'id' => (int)$staff->id,
                'is_top' => $isTop,
                'top_sort' => $topSort,
            ];
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 设置人员推荐
     * @param array $params
     * @return array|false 最新 ['id', 'is_recommend']
     */
    public static function changeRecommend(array $params): array|false
    {
        try {
            $staff = Staff::find((int)($params['id'] ?? 0));
            if (!$staff) {
                throw new \RuntimeException('工作人员不存在');
            }

            $isRecommend = (int)($params['is_recommend'] ?? 0) === 1 ? 1 : 0;

            Staff::update([
                'id' => (int)$staff->id,
                'is_recommend' => $isRecommend,
                'update_time' => time(),
            ]);

            return [
                'id' => (int)$staff->id,
                'is_recommend' => $isRecommend,
            ];
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 旧的全局套餐关联入口已下线
     * @param int $staffId 员工ID
     * @param array $packages 套餐配置数组
     *        格式: [
     *            ['package_id' => 1, 'price' => 100.00, 'status' => 1],
     *            ...
     *        ]
     * @return bool
     */
    public static function configurePackages(int $staffId, array $packages): bool
    {
        self::setError('请直接维护人员套餐');
        return false;
    }

    /**
     * @notes 获取员工套餐配置
     * @param int $staffId 员工ID
     * @param bool $includeGlobal 是否包含可关联的全局套餐
     * @return array
     */
    public static function getPackageConfig(int $staffId, bool $includeGlobal = false): array
    {
        return self::getStaffOwnedPackages($staffId);
    }

    /**
     * @notes 创建员工专属套餐
     * @param int $staffId 员工ID
     * @param array $packageData 套餐数据
     * @return int|false 成功返回套餐ID，失败返回false
     */
    public static function createStaffPackage(int $staffId, array $packageData)
    {
        try {
            $staff = Staff::find($staffId);
            if (!$staff) {
                self::setError('员工不存在');
                return false;
            }

            // 使用 PackageLogic 创建人员专属套餐
            $packageId = PackageLogic::addStaffPackage($staffId, $packageData);
            if (!$packageId) {
                self::setError(PackageLogic::getError());
                return false;
            }

            return $packageId;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 编辑员工专属套餐
     * @param int $staffId 员工ID
     * @param int $packageId 套餐ID
     * @param array $packageData 套餐数据
     * @return bool
     */
    public static function updateStaffPackage(int $staffId, int $packageId, array $packageData): bool
    {
        try {
            $package = ServicePackage::find($packageId);
            if (!$package) {
                self::setError('套餐不存在');
                return false;
            }

            if ((int) $package->staff_id !== $staffId) {
                self::setError('只能编辑自己的专属套餐');
                return false;
            }

            $payload = $packageData;
            $payload['id'] = $packageId;
            $payload['staff_id'] = $staffId;

            $result = PackageLogic::edit($payload);
            if (!$result) {
                self::setError(PackageLogic::getError());
                return false;
            }

            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 更新单个套餐配置（兼容旧入口，直接修改人员专属套餐）
     * @param int $staffId 员工ID
     * @param int $packageId 套餐ID
     * @param array $data 配置数据 ['price' => ..., 'original_price' => ..., 'status' => ...]
     * @return bool
     */
    public static function updatePackageConfig(int $staffId, int $packageId, array $data): bool
    {
        try {
            $package = ServicePackage::where('id', $packageId)
                ->where('staff_id', $staffId)
                ->find();
            if (!$package) {
                self::setError('套餐不存在');
                return false;
            }

            $updateData = [];
            foreach (['original_price', 'name', 'description', 'image', 'sort', 'duration', 'is_show', 'is_recommend', 'include_butler', 'include_director'] as $field) {
                if (array_key_exists($field, $data)) {
                    $updateData[$field] = in_array($field, ['include_butler', 'include_director'], true)
                        ? (int)$data[$field]
                        : $data[$field];
                }
            }
            $needSyncRegionPrices = array_key_exists('region_prices', $data) && is_array($data['region_prices']);
            if (empty($updateData) && !$needSyncRegionPrices) {
                return true;
            }

            Db::transaction(function () use ($package, $updateData, $staffId, $needSyncRegionPrices, $data) {
                if (!empty($updateData)) {
                    $updateData['staff_id'] = $staffId;
                    $updateData['update_time'] = time();
                    $package->save($updateData);
                }

                if ($needSyncRegionPrices) {
                    PackageRegionPriceService::syncPackageRegionPrices(
                        (int)$package->id,
                        $staffId,
                        $data['region_prices'] ?? []
                    );
                }
            });
            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 删除员工专属套餐
     * @param int $staffId 员工ID
     * @param int $packageId 套餐ID
     * @return bool
     */
    public static function deleteStaffPackage(int $staffId, int $packageId): bool
    {
        try {
            $package = ServicePackage::find($packageId);
            if (!$package) {
                self::setError('套餐不存在');
                return false;
            }

            // 只能删除自己的专属套餐
            if ((int)$package->staff_id !== $staffId) {
                self::setError('只能删除自己的专属套餐');
                return false;
            }

            $result = PackageLogic::delete(['id' => $packageId]);
            if (!$result) {
                self::setError(PackageLogic::getError() ?: '删除套餐失败');
                return false;
            }

            return true;        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 获取员工附加服务配置
     * @param int $staffId
     * @return array
     */
    public static function getAddonConfig(int $staffId, int $packageId = 0): array
    {
        return self::getStaffOwnedAddons($staffId, $packageId);
    }

    /**
     * @notes 创建员工专属附加服务
     * @param int $staffId
     * @param array $addonData
     * @return bool
     */
    public static function createStaffAddon(int $staffId, array $addonData): bool
    {
        try {
            $staff = Staff::find($staffId);
            if (!$staff) {
                self::setError('员工不存在');
                return false;
            }

            Db::transaction(function () use ($staffId, $addonData) {
                $addon = ServiceAddon::create(self::buildAddonPayload($staffId, $addonData));
                if (array_key_exists('package_ids', $addonData)) {
                    ServicePackageAddon::syncAddonPackages(
                        (int)$addon->id,
                        $staffId,
                        $addonData['package_ids']
                    );
                }
            });
            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 编辑员工专属附加服务
     * @param int $staffId
     * @param int $addonId
     * @param array $addonData
     * @return bool
     */
    public static function updateStaffAddon(int $staffId, int $addonId, array $addonData): bool
    {
        try {
            $addon = ServiceAddon::find($addonId);
            if (!$addon) {
                self::setError('附加服务不存在');
                return false;
            }

            if ((int)$addon->staff_id !== $staffId) {
                self::setError('只能编辑自己的附加服务');
                return false;
            }

            Db::transaction(function () use ($addon, $staffId, $addonData) {
                $addon->save(self::buildAddonPayload($staffId, $addonData, false, $addon));
                if (array_key_exists('package_ids', $addonData)) {
                    ServicePackageAddon::syncAddonPackages(
                        (int)$addon->id,
                        $staffId,
                        $addonData['package_ids']
                    );
                }
            });
            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 删除员工专属附加服务
     * @param int $staffId
     * @param int $addonId
     * @return bool
     */
    public static function deleteStaffAddon(int $staffId, int $addonId): bool
    {
        try {
            $addon = ServiceAddon::find($addonId);
            if (!$addon) {
                self::setError('附加服务不存在');
                return false;
            }

            if ((int)$addon->staff_id !== $staffId) {
                self::setError('只能删除自己的附加服务');
                return false;
            }

            Db::transaction(function () use ($addon, $addonId) {
                ServicePackageAddon::clearByAddonId($addonId);
                $addon->delete();
            });
            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 重置工作人员后台密码
     * @param int $staffId
     * @return array|false
     */
    public static function resetAdminPassword(int $staffId)
    {
        try {
            $staff = Staff::find($staffId);
            if (!$staff) {
                self::setError('工作人员不存在');
                return false;
            }
            if (empty($staff->admin_id)) {
                self::setError('未关联后台账号');
                return false;
            }

            $admin = Admin::find($staff->admin_id);
            if (!$admin) {
                self::setError('后台账号不存在');
                return false;
            }

            $user = User::field('id,mobile')->find((int)$staff->user_id);
            if (!$user) {
                self::setError('绑定的前端用户不存在');
                return false;
            }

            $password = trim((string)$user->mobile);
            if ($password === '') {
                self::setError('绑定的前端用户未设置手机号，无法重置密码');
                return false;
            }

            $admin->password = PasswordService::hash($password);
            $admin->force_password_reset = 1;
            $admin->save();

            \app\common\service\AccountBindingService::expireSessions((int)$admin->id);

            return [
                'admin_account' => $admin->account,
                'admin_password' => $password,
            ];
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 是否启用后台账号自动创建
     */
    protected static function shouldCreateAdmin(): bool
    {
        return (int)ConfigService::get('feature_switch', 'staff_admin', 1) === 1;
    }

    /**
     * @notes 发送服务人员后台权限开通服务号通知
     */
    protected static function notifyStaffAdminOpened(Staff $staff, string $adminAccount, string $adminPassword): void
    {
        try {
            InternalNotificationService::send(
                [(int) $staff->admin_id],
                '服务人员后台权限已开通',
                '您的工作人员后台账号已开通，请在管理后台查看权限并维护个人资料。',
                'staff_admin_opened',
                (int) $staff->id
            );
        } catch (\Throwable $e) {
            Log::error('后台权限开通通知失败：staff_id=' . (int) $staff->id . '，error=' . $e->getMessage());
            throw $e;
        }
    }


    /**
     * @notes 创建工作人员后台账号
     * @param Staff $staff
     * @return array [adminId, account, password]
     * @throws \Exception
     */
    protected static function createStaffAdmin(Staff $staff): array
    {
        $roleId = StaffService::getStaffRoleId();
        if ($roleId <= 0) {
            throw new \Exception('服务人员角色不存在');
        }

        $user = User::field('id,mobile')->find((int)$staff->user_id);
        if (!$user) {
            throw new \Exception('绑定的前端用户不存在');
        }

        $mobile = trim((string)$user->mobile);
        if ($mobile === '') {
            throw new \Exception('绑定的前端用户未设置手机号，无法创建后台账号');
        }

        if (Admin::where('account', $mobile)->find()) {
            throw new \Exception('手机号已被占用，无法创建后台账号');
        }

        // 按需求：后台账号=绑定前端用户手机号，初始密码=手机号
        $account = $mobile;
        $password = $mobile;

        $passwordHash = PasswordService::hash($password);

        $avatarRaw = $staff->getData('avatar') ?: '';
        $avatar = $avatarRaw ? FileService::setFileUrl($avatarRaw) : (string)config('project.default_image.admin_avatar', '');

        $admin = Admin::create([
            'name' => $staff->name,
            'account' => $account,
            'avatar' => $avatar,
            'password' => $passwordHash,
            'force_password_reset' => 1,
            'create_time' => time(),
            'disable' => (int)$staff->status ? 0 : 1,
            'multipoint_login' => 1,
        ]);

        AdminRole::create([
            'admin_id' => $admin->id,
            'role_id' => $roleId,
        ]);

        return [$admin->id, $account, $password];
    }

    /**
     * @notes 生成唯一后台账号
     */
    protected static function generateUniqueAccount(string $baseAccount): string
    {
        $account = $baseAccount;
        $suffix = 1;
        while (Admin::where('account', $account)->find()) {
            $account = $baseAccount . '_' . $suffix;
            $suffix++;
        }
        return $account;
    }

    /**
     * @notes 生成随机密码
     */
    protected static function generateRandomPassword(int $length = 12): string
    {
        $raw = bin2hex(random_bytes((int)ceil($length / 2)));
        return substr($raw, 0, $length);
    }

    /**
     * @notes 获取人员直属套餐
     * @param int $staffId
     * @return array
     */
    protected static function getStaffOwnedPackages(int $staffId): array
    {
        $packages = ServicePackage::where('staff_id', $staffId)
            ->whereNull('delete_time')
            ->field('id, staff_id, category_id, name, price, original_price, description, image, duration, sort, is_show, is_recommend, include_butler, include_director')
            ->append(['category_name', 'staff_name'])
            ->order('sort', 'desc')
            ->order('id', 'desc')
            ->select()
            ->toArray();

        $packages = ServicePackageAddon::attachAddonIds($packages);
        return PackageRegionPriceService::attachRegionPrices($packages);
    }

    /**
     * @notes 获取人员直属附加服务
     * @param int $staffId
     * @return array
     */
    protected static function getStaffOwnedAddons(int $staffId, int $packageId = 0): array
    {
        $query = ServiceAddon::where('staff_id', $staffId)
            ->whereNull('delete_time')
            ->field('id, staff_id, category_id, name, price, original_price, description, image, sort, is_show, is_recommend')
            ->append(['category_name', 'staff_name'])
            ->order('is_recommend', 'desc')
            ->order('sort', 'desc')
            ->order('id', 'desc');

        if ($packageId > 0) {
            $allowedAddonIds = ServicePackageAddon::getAddonIds($packageId);
            if (empty($allowedAddonIds)) {
                return [];
            }
            $query->whereIn('id', $allowedAddonIds);
        }

        return ServicePackageAddon::attachPackageIds($query->select()->toArray());
    }

    /**
     * @notes 同步人员名下套餐分类
     * @param int $staffId
     * @param int $categoryId
     * @return void
     */
    protected static function syncOwnedPackageCategory(int $staffId, int $categoryId): void
    {
        if ($staffId <= 0 || $categoryId <= 0) {
            return;
        }

        ServicePackage::where('staff_id', $staffId)
            ->whereNull('delete_time')
            ->update([
                'category_id' => $categoryId,
                'update_time' => time(),
            ]);
    }

    /**
     * @notes 同步人员名下附加服务分类
     * @param int $staffId
     * @param int $categoryId
     * @return void
     */
    protected static function syncOwnedAddonCategory(int $staffId, int $categoryId): void
    {
        if ($staffId <= 0 || $categoryId <= 0) {
            return;
        }

        ServiceAddon::where('staff_id', $staffId)
            ->whereNull('delete_time')
            ->update([
                'category_id' => $categoryId,
                'update_time' => time(),
            ]);
    }

    /**
     * @notes 构造附加服务写入数据
     * @param int $staffId
     * @param array $params
     * @param bool $withCreateFields
     * @param ServiceAddon|null $existing
     * @return array
     */
    protected static function buildAddonPayload(
        int $staffId,
        array $params,
        bool $withCreateFields = true,
        ?ServiceAddon $existing = null
    ): array {
        $staff = Staff::find($staffId);
        if (!$staff) {
            throw new \RuntimeException('员工不存在');
        }

        $categoryId = (int)($staff->category_id ?? 0);
        if ($categoryId <= 0) {
            throw new \RuntimeException('请先为员工设置服务分类');
        }

        $payload = [
            'staff_id' => $staffId,
            'category_id' => $categoryId,
            'name' => array_key_exists('name', $params)
                ? trim((string)$params['name'])
                : (string)($existing->name ?? ''),
            'price' => array_key_exists('price', $params)
                ? round((float)$params['price'], 2)
                : round((float)($existing->price ?? 0), 2),
            'original_price' => array_key_exists('original_price', $params)
                ? round((float)$params['original_price'], 2)
                : round((float)($existing->original_price ?? 0), 2),
            'description' => array_key_exists('description', $params)
                ? (string)$params['description']
                : (string)($existing->description ?? ''),
            'image' => array_key_exists('image', $params)
                ? (string)$params['image']
                : ($existing ? (string)$existing->getData('image') : ''),
            'sort' => array_key_exists('sort', $params)
                ? (int)$params['sort']
                : (int)($existing->sort ?? 0),
            'is_show' => array_key_exists('is_show', $params)
                ? (int)$params['is_show']
                : (int)($existing->is_show ?? 1),
            'is_recommend' => array_key_exists('is_recommend', $params)
                ? ((int)$params['is_recommend'] === 1 ? 1 : 0)
                : (int)($existing->is_recommend ?? 0),
            'update_time' => time(),
        ];

        if ($withCreateFields) {
            $payload['create_time'] = time();
        }

        return $payload;
    }

    /**
     * @notes 获取人员轮播图列表
     * @param int $staffId
     * @return array
     */
    public static function getBannerList(int $staffId): array
    {
        $banners = \app\common\model\staff\StaffBanner::where('staff_id', $staffId)
            ->order('sort', 'asc')
            ->order('id', 'asc')
            ->select()
            ->toArray();

        return $banners;
    }

    /**
     * @notes 添加轮播图
     * @param int $staffId
     * @param array $params
     * @return int|false
     */
    public static function addBanner(int $staffId, array $params)
    {
        try {
            $data = [
                'staff_id' => $staffId,
                'type' => intval($params['type'] ?? 1),
                'file_url' => $params['file_url'] ?? '',
                'cover_url' => $params['cover_url'] ?? '',
                'is_autoplay' => intval($params['is_autoplay'] ?? 0),
                'sort' => intval($params['sort'] ?? 0),
                'create_time' => time(),
                'update_time' => time(),
            ];

            $banner = \app\common\model\staff\StaffBanner::create($data);
            return $banner->id;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 编辑轮播图
     * @param int $id
     * @param array $params
     * @return bool
     */
    public static function editBanner(int $id, array $params): bool
    {
        try {
            $banner = \app\common\model\staff\StaffBanner::find($id);
            if (!$banner) {
                self::setError('轮播图不存在');
                return false;
            }

            $data = [];
            if (isset($params['type'])) {
                $data['type'] = intval($params['type']);
            }
            if (isset($params['file_url'])) {
                $data['file_url'] = $params['file_url'];
            }
            if (isset($params['cover_url'])) {
                $data['cover_url'] = $params['cover_url'];
            }
            if (isset($params['is_autoplay'])) {
                $data['is_autoplay'] = intval($params['is_autoplay']);
            }
            if (isset($params['sort'])) {
                $data['sort'] = intval($params['sort']);
            }
            $data['update_time'] = time();

            $banner->save($data);
            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 删除轮播图
     * @param int $id
     * @return bool
     */
    public static function deleteBanner(int $id): bool
    {
        try {
            $banner = \app\common\model\staff\StaffBanner::find($id);
            if (!$banner) {
                self::setError('轮播图不存在');
                return false;
            }

            $banner->delete();
            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 更新轮播图排序
     * @param int $staffId
     * @param array $sortData 格式：[['id' => 1, 'sort' => 0], ['id' => 2, 'sort' => 1]]
     * @return bool
     */
    public static function sortBanner(int $staffId, array $sortData): bool
    {
        try {
            foreach ($sortData as $item) {
                $id = intval($item['id'] ?? 0);
                $sort = intval($item['sort'] ?? 0);

                if ($id > 0) {
                    \app\common\model\staff\StaffBanner::where('id', $id)
                        ->where('staff_id', $staffId)
                        ->update([
                            'sort' => $sort,
                            'update_time' => time()
                        ]);
                }
            }

            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 更新轮播图配置
     * @param int $staffId
     * @param array $params
     * @return bool
     */
    public static function updateBannerConfig(int $staffId, array $params): bool
    {
        try {
            $staff = Staff::find($staffId);
            if (!$staff) {
                self::setError('人员不存在');
                return false;
            }

            $data = [];
            if (isset($params['banner_mode'])) {
                $data['banner_mode'] = intval($params['banner_mode']);
            }
            if (isset($params['banner_small_height'])) {
                // 高度上限 1600rpx：与小程序端 bannerStageHeight 的上限保持一致，
                // 后台能存多高，前台就画多高（低于下限的值按最小值收口）
                $data['banner_small_height'] = max(200, min(self::BANNER_HEIGHT_MAX, intval($params['banner_small_height'])));
            }
            if (isset($params['banner_large_height'])) {
                $data['banner_large_height'] = max(300, min(self::BANNER_HEIGHT_MAX, intval($params['banner_large_height'])));
            }
            if (isset($params['banner_indicator_style'])) {
                $data['banner_indicator_style'] = intval($params['banner_indicator_style']);
            }
            if (isset($params['banner_autoplay'])) {
                $data['banner_autoplay'] = intval($params['banner_autoplay']);
            }
            if (isset($params['banner_interval'])) {
                $data['banner_interval'] = intval($params['banner_interval']);
            }
            $data['update_time'] = time();

            $staff->save($data);
            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }
}
