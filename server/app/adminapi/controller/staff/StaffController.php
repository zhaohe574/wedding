<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 工作人员管理控制器
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\adminapi\controller\staff;

use app\adminapi\controller\BaseAdminController;
use app\adminapi\lists\staff\StaffLists;
use app\adminapi\logic\service\RegionLogic;
use app\adminapi\logic\staff\StaffLogic;
use app\adminapi\validate\service\AddonValidate;
use app\adminapi\validate\service\RegionValidate;
use app\adminapi\validate\staff\StaffValidate;
use app\common\model\staff\StaffBanner;
use app\common\service\CoupleQuestionnaireService;
use app\common\service\StaffScheduleConfirmLetterService;
use app\common\service\StaffRankService;
use app\common\service\StaffTeamService;
use app\common\service\StaffService;

/**
 * 工作人员管理控制器
 * Class StaffController
 * @package app\adminapi\controller\staff
 */
class StaffController extends BaseAdminController
{
    /**
     * @notes 获取服务人员数据范围（my* 接口必须）
     * @return int
     */
    protected function getRequiredStaffScopeId(): int
    {
        return StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
    }

    /**
     * @notes 工作人员列表
     * @return \think\response\Json
     */
    public function lists()
    {
        return $this->dataLists(new StaffLists());
    }

    /**
     * @notes 工作人员详情
     * @return \think\response\Json
     */
    public function detail()
    {
        try {
            $params = (new StaffValidate())->goCheck('detail');
            if (StaffService::isStaffRole($this->adminInfo) && !StaffService::canAccessStaff($this->adminId, $this->adminInfo, (int)$params['id'])) {
                return $this->fail('无权限查看');
            }
            $result = StaffLogic::detail((int) $params['id']);
            return $this->data($result);
        } catch (\Throwable $e) {
            return $this->fail(
                '详情加载失败: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine(),
                [],
                0,
                1
            );
        }
    }

    /**
     * @notes 添加工作人员
     * @return \think\response\Json
     */
    public function add()
    {
        $params = (new StaffValidate())->post()->goCheck('add');
        $params['operator_id'] = $this->adminId;
        $params['is_platform_admin'] = !StaffService::isStaffRole($this->adminInfo);
        $result = StaffLogic::add($params);
        if (false !== $result) {
            return $this->success('添加成功', $result ?: [], 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 编辑工作人员
     * @return \think\response\Json
     */
    public function edit()
    {
        try {
            $params = (new StaffValidate())->post()->goCheck('edit');
            if (StaffService::isStaffRole($this->adminInfo) && !StaffService::canAccessStaff($this->adminId, $this->adminInfo, (int)$params['id'])) {
                return $this->fail('无权限操作');
            }
            $params['is_platform_admin'] = !StaffService::isStaffRole($this->adminInfo);
            $result = StaffLogic::edit($params);
            if (true === $result) {
                return $this->success('编辑成功', [], 1, 1);
            }
            return $this->fail(StaffLogic::getError());
        } catch (\Throwable $e) {
            return $this->fail(
                '保存失败: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine(),
                [],
                0,
                1
            );
        }
    }

    /**
     * @notes 批量设置工作人员官方头衔
     * @return \think\response\Json
     */
    public function batchAssignBadges()
    {
        if (StaffService::isStaffRole($this->adminInfo)) {
            return $this->fail('仅平台管理员可批量设置官方头衔');
        }
        $params = (new StaffValidate())->post()->goCheck('batchAssignBadges');
        $result = StaffLogic::batchAssignBadges($params);
        if (false !== $result) {
            return $this->success('批量设置成功', $result, 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 设置人员置顶（仅平台管理员）
     * @return \think\response\Json
     */
    public function changeTop()
    {
        if (StaffService::isStaffRole($this->adminInfo)) {
            return $this->fail('仅平台管理员可操作');
        }
        $params = (new StaffValidate())->post()->goCheck('changeTop');
        $result = StaffLogic::changeTop($params);
        if (false !== $result) {
            return $this->success('操作成功', $result, 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 设置人员推荐（仅平台管理员）
     * @return \think\response\Json
     */
    public function changeRecommend()
    {
        if (StaffService::isStaffRole($this->adminInfo)) {
            return $this->fail('仅平台管理员可操作');
        }
        $params = (new StaffValidate())->post()->goCheck('changeRecommend');
        $result = StaffLogic::changeRecommend($params);
        if (false !== $result) {
            return $this->success('操作成功', $result, 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 推荐排序配置（仅平台管理员）
     * @return \think\response\Json
     */
    public function rankConfig()
    {
        if (StaffService::isStaffRole($this->adminInfo)) {
            return $this->fail('仅平台管理员可操作');
        }
        return $this->data([
            'config' => StaffRankService::getConfig(),
            'presets' => StaffRankService::getPresetOptions(),
            'window_options' => StaffRankService::ROTATION_WINDOW_HOURS,
            'has_top_columns' => StaffRankService::hasTopColumns(),
        ]);
    }

    /**
     * @notes 保存推荐排序配置（仅平台管理员）
     * @return \think\response\Json
     */
    public function saveRankConfig()
    {
        if (StaffService::isStaffRole($this->adminInfo)) {
            return $this->fail('仅平台管理员可操作');
        }
        $params = (new StaffValidate())->post()->goCheck('saveRankConfig');
        $saved = StaffRankService::saveConfig($params);
        return $this->success('保存成功', ['config' => $saved], 1, 1);
    }

    /**
     * @notes 榜单预览（仅平台管理员）
     * @return \think\response\Json
     */
    public function rankPreview()
    {
        if (StaffService::isStaffRole($this->adminInfo)) {
            return $this->fail('仅平台管理员可操作');
        }
        $params = $this->request->get();
        return $this->data(StaffRankService::previewRanking($params));
    }

    /**
     * @notes 删除工作人员
     * @return \think\response\Json
     */
    public function delete()
    {
        $params = (new StaffValidate())->post()->goCheck('delete');
        StaffLogic::delete($params);
        return $this->success('删除成功', [], 1, 1);
    }

    /**
     * @notes 修改工作人员状态
     * @return \think\response\Json
     */
    public function changeStatus()
    {
        $params = (new StaffValidate())->post()->goCheck('status');
        $result = StaffLogic::changeStatus($params);
        if (true === $result) {
            return $this->success('操作成功', [], 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 获取所有工作人员(用于下拉选择)
     * @return \think\response\Json
     */
    public function all()
    {
        $params = $this->request->get();
        if (StaffService::isStaffRole($this->adminInfo)) {
            $staffIds = StaffService::getStaffManageScopeIds($this->adminId, $this->adminInfo, true);
            $params['ids'] = $staffIds ?: [0];
        }
        $result = StaffLogic::getAll($params);
        return $this->data($result);
    }

    /**
     * @notes 重置后台账号密码
     * @return \think\response\Json
     */
    public function resetAdminPassword()
    {
        $params = (new StaffValidate())->post()->goCheck('resetAdmin');
        if (StaffService::isStaffRole($this->adminInfo) && !StaffService::canAccessStaff($this->adminId, $this->adminInfo, (int)$params['id'])) {
            return $this->fail('无权限操作');
        }
        $result = StaffLogic::resetAdminPassword((int)$params['id']);
        if ($result !== false) {
            return $this->success('重置成功', $result, 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 工作人员统计数据
     * @return \think\response\Json
     */
    public function statistics()
    {
        $staffScopeId = StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
        $result = StaffLogic::statistics($staffScopeId);
        return $this->data($result);
    }

    /**
     * @notes 配置员工套餐关联
     * @return \think\response\Json
     */
    public function configurePackages()
    {
        return $this->fail('请直接维护人员套餐');
    }

    /**
     * @notes 获取员工套餐配置
     * @return \think\response\Json
     */
    public function getPackageConfig()
    {
        $staffId = intval($this->request->get('staff_id', 0));
        $staffScopeId = StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
        if ($staffScopeId > 0) {
            $staffId = $staffScopeId;
        }

        if ($staffId <= 0) {
            return $this->fail('请选择员工');
        }

        $result = StaffLogic::getPackageConfig($staffId);
        return $this->data($result);
    }

    /**
     * @notes 创建员工专属套餐
     * @return \think\response\Json
     */
    public function createStaffPackage()
    {
        $params = $this->request->post();
        $staffId = intval($params['staff_id'] ?? 0);
        $staffScopeId = StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
        if ($staffScopeId > 0 && $staffId !== $staffScopeId) {
            return $this->fail('无权限操作');
        }

        if ($staffId <= 0) {
            return $this->fail('请选择员工');
        }

        // 验证套餐数据
        if (empty($params['name'])) {
            return $this->fail('请输入套餐名称');
        }
        $fieldError = $this->validatePackageFields($params);
        if ($fieldError !== '') {
            return $this->fail($fieldError);
        }

        $packageId = StaffLogic::createStaffPackage($staffId, $params);
        if ($packageId) {
            return $this->success('创建成功', ['package_id' => $packageId], 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 编辑员工专属套餐
     * @return \think\response\Json
     */
    public function updateStaffPackage()
    {
        $params = $this->request->post();
        $staffId = intval($params['staff_id'] ?? 0);
        $packageId = intval($params['package_id'] ?? 0);
        $staffScopeId = StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
        if ($staffScopeId > 0 && $staffId !== $staffScopeId) {
            return $this->fail('无权限操作');
        }

        if ($staffId <= 0 || $packageId <= 0) {
            return $this->fail('参数错误');
        }

        if (empty($params['name'])) {
            return $this->fail('请输入套餐名称');
        }
        $fieldError = $this->validatePackageFields($params);
        if ($fieldError !== '') {
            return $this->fail($fieldError);
        }

        $result = StaffLogic::updateStaffPackage($staffId, $packageId, $params);
        if (true === $result) {
            return $this->success('更新成功', [], 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 更新单个套餐配置
     * @return \think\response\Json
     */
    public function updatePackageConfig()
    {
        $params = $this->request->post();
        $staffId = intval($params['staff_id'] ?? 0);
        $packageId = intval($params['package_id'] ?? 0);
        $staffScopeId = StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
        if ($staffScopeId > 0 && $staffId !== $staffScopeId) {
            return $this->fail('无权限操作');
        }

        if ($staffId <= 0 || $packageId <= 0) {
            return $this->fail('参数错误');
        }

        $data = [];
        foreach (['original_price', 'duration', 'sort', 'is_recommend', 'include_butler', 'include_director'] as $field) {
            if (array_key_exists($field, $params)) {
                $data[$field] = $params[$field];
            }
        }
        if (array_key_exists('is_show', $params)) {
            $data['is_show'] = $params['is_show'];
        } elseif (array_key_exists('status', $params)) {
            $data['is_show'] = $params['status'];
        }
        if (array_key_exists('region_prices', $params) && is_array($params['region_prices'])) {
            $data['region_prices'] = $params['region_prices'];
        }

        $result = StaffLogic::updatePackageConfig($staffId, $packageId, $data);
        if (true === $result) {
            return $this->success('更新成功', [], 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 删除员工专属套餐
     * @return \think\response\Json
     */
    public function deleteStaffPackage()
    {
        $params = $this->request->post();
        $staffId = intval($params['staff_id'] ?? 0);
        $packageId = intval($params['package_id'] ?? 0);
        $staffScopeId = StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
        if ($staffScopeId > 0 && $staffId !== $staffScopeId) {
            return $this->fail('无权限操作');
        }

        if ($staffId <= 0 || $packageId <= 0) {
            return $this->fail('参数错误');
        }

        $result = StaffLogic::deleteStaffPackage($staffId, $packageId);
        if (true === $result) {
            return $this->success('删除成功', [], 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 获取员工附加服务配置
     * @return \think\response\Json
     */
    public function getAddonConfig()
    {
        $staffId = intval($this->request->get('staff_id', 0));
        $staffScopeId = StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
        if ($staffScopeId > 0) {
            $staffId = $staffScopeId;
        }

        if ($staffId <= 0) {
            return $this->fail('请选择员工');
        }

        $packageId = intval($this->request->get('package_id', 0));
        $result = StaffLogic::getAddonConfig($staffId, $packageId);
        return $this->data($result);
    }

    /**
     * @notes 创建员工附加服务
     * @return \think\response\Json
     */
    public function createStaffAddon()
    {
        $params = (new AddonValidate())->post()->goCheck('add');
        $staffId = intval($params['staff_id'] ?? 0);
        $staffScopeId = StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
        if ($staffScopeId > 0 && $staffId !== $staffScopeId) {
            return $this->fail('无权限操作');
        }

        if ($staffId <= 0) {
            return $this->fail('请选择员工');
        }

        $result = StaffLogic::createStaffAddon($staffId, $params);
        if (true === $result) {
            return $this->success('创建成功', [], 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 编辑员工附加服务
     * @return \think\response\Json
     */
    public function updateStaffAddon()
    {
        $params = $this->request->post();
        $staffId = intval($params['staff_id'] ?? 0);
        $addonId = intval($params['addon_id'] ?? 0);
        $staffScopeId = StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
        if ($staffScopeId > 0 && $staffId !== $staffScopeId) {
            return $this->fail('无权限操作');
        }

        if ($staffId <= 0 || $addonId <= 0) {
            return $this->fail('参数错误');
        }

        $params['id'] = $addonId;
        if (array_key_exists('status', $params) && !array_key_exists('is_show', $params)) {
            $params['is_show'] = $params['status'];
        }
        $isStatusOnly = !array_key_exists('name', $params)
            && !array_key_exists('price', $params)
            && array_key_exists('is_show', $params);
        $params = (new AddonValidate())->post()->goCheck($isStatusOnly ? 'status' : 'edit', $params);
        $result = StaffLogic::updateStaffAddon($staffId, $addonId, $params);
        if (true === $result) {
            return $this->success('更新成功', [], 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 删除员工附加服务
     * @return \think\response\Json
     */
    public function deleteStaffAddon()
    {
        $params = $this->request->post();
        $staffId = intval($params['staff_id'] ?? 0);
        $addonId = intval($params['addon_id'] ?? 0);
        $staffScopeId = StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
        if ($staffScopeId > 0 && $staffId !== $staffScopeId) {
            return $this->fail('无权限操作');
        }

        if ($staffId <= 0 || $addonId <= 0) {
            return $this->fail('参数错误');
        }

        $params['id'] = $addonId;
        (new AddonValidate())->post()->goCheck('delete', $params);
        $result = StaffLogic::deleteStaffAddon($staffId, $addonId);
        if (true === $result) {
            return $this->success('删除成功', [], 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 获取人员轮播图列表
     * @return \think\response\Json
     */
    public function getBannerList()
    {
        $staffId = intval($this->request->get('staff_id', 0));
        $staffScopeId = StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
        if ($staffScopeId > 0) {
            $staffId = $staffScopeId;
        }
        if ($staffId <= 0) {
            return $this->fail('参数错误');
        }

        $result = StaffLogic::getBannerList($staffId);
        return $this->data($result);
    }

    /**
     * @notes 添加轮播图
     * @return \think\response\Json
     */
    public function addBanner()
    {
        $params = $this->request->post();
        $staffId = intval($params['staff_id'] ?? 0);
        $staffScopeId = StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
        if ($staffScopeId > 0) {
            $staffId = $staffScopeId;
            $params['staff_id'] = $staffScopeId;
        }

        if ($staffId <= 0) {
            return $this->fail('参数错误');
        }

        if (empty($params['file_url'])) {
            return $this->fail('请上传文件');
        }

        $type = intval($params['type'] ?? 1);
        if ($type === 2 && empty($params['cover_url'])) {
            return $this->fail('视频需要上传封面图');
        }

        $result = StaffLogic::addBanner($staffId, $params);
        if ($result) {
            return $this->success('添加成功', ['id' => $result], 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 编辑轮播图
     * @return \think\response\Json
     */
    public function editBanner()
    {
        $params = $this->request->post();
        $id = intval($params['id'] ?? 0);

        if ($id <= 0) {
            return $this->fail('参数错误');
        }
        $staffScopeId = StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
        if ($staffScopeId > 0) {
            $staffId = (int) StaffBanner::where('id', $id)->value('staff_id');
            if ($staffId !== $staffScopeId) {
                return $this->fail('无权限操作');
            }
        }

        $result = StaffLogic::editBanner($id, $params);
        if (true === $result) {
            return $this->success('编辑成功', [], 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 删除轮播图
     * @return \think\response\Json
     */
    public function deleteBanner()
    {
        $params = $this->request->post();
        $id = intval($params['id'] ?? 0);

        if ($id <= 0) {
            return $this->fail('参数错误');
        }
        $staffScopeId = StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
        if ($staffScopeId > 0) {
            $staffId = (int) StaffBanner::where('id', $id)->value('staff_id');
            if ($staffId !== $staffScopeId) {
                return $this->fail('无权限操作');
            }
        }

        $result = StaffLogic::deleteBanner($id);
        if (true === $result) {
            return $this->success('删除成功', [], 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 更新轮播图排序
     * @return \think\response\Json
     */
    public function sortBanner()
    {
        $params = $this->request->post();
        $staffId = intval($params['staff_id'] ?? 0);
        $sortData = $params['sort_data'] ?? [];
        $staffScopeId = StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
        if ($staffScopeId > 0) {
            $staffId = $staffScopeId;
            $params['staff_id'] = $staffScopeId;
        }

        if ($staffId <= 0 || empty($sortData)) {
            return $this->fail('参数错误');
        }

        $result = StaffLogic::sortBanner($staffId, $sortData);
        if (true === $result) {
            return $this->success('排序成功', [], 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 更新轮播图配置
     * @return \think\response\Json
     */
    public function updateBannerConfig()
    {
        $params = $this->request->post();
        $staffId = intval($params['staff_id'] ?? 0);
        $staffScopeId = StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
        if ($staffScopeId > 0) {
            $staffId = $staffScopeId;
            $params['staff_id'] = $staffScopeId;
        }

        if ($staffId <= 0) {
            return $this->fail('参数错误');
        }

        $result = StaffLogic::updateBannerConfig($staffId, $params);
        if (true === $result) {
            return $this->success('配置成功', [], 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 档期确认函配置
     * @return \think\response\Json
     */
    public function scheduleConfirmLetterConfig()
    {
        $staffId = (int)$this->request->get('staff_id', 0);
        $staffScopeId = StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
        if ($staffScopeId > 0) {
            $staffId = $staffScopeId;
        }
        if ($staffId <= 0) {
            return $this->fail('请选择服务人员');
        }
        if (!StaffService::canAccessStaff($this->adminId, $this->adminInfo, $staffId)) {
            return $this->fail('无权限查看');
        }

        try {
            $configId = (int)$this->request->get('config_id', 0);
            $includeDisabled = (int)$this->request->get('include_disabled', 1) === 1;
            $config = StaffScheduleConfirmLetterService::getConfig($staffId, $configId);
            $config['versions'] = StaffScheduleConfirmLetterService::listConfigs($staffId, $includeDisabled);
            return $this->data($config);
        } catch (\Throwable $e) {
            return $this->fail(StaffScheduleConfirmLetterService::normalizeErrorMessage($e->getMessage()));
        }
    }

    /**
     * @notes 保存档期确认函配置
     * @return \think\response\Json
     */
    public function scheduleConfirmLetterSave()
    {
        $params = $this->request->post();
        $staffId = (int)($params['staff_id'] ?? 0);
        $staffScopeId = StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
        if ($staffScopeId > 0) {
            $staffId = $staffScopeId;
            $params['staff_id'] = $staffScopeId;
        }
        if ($staffId <= 0) {
            return $this->fail('请选择服务人员');
        }
        if (!StaffService::canAccessStaff($this->adminId, $this->adminInfo, $staffId)) {
            return $this->fail('无权限操作');
        }

        try {
            return $this->success('保存成功', StaffScheduleConfirmLetterService::saveConfig($staffId, $params), 1, 1);
        } catch (\Throwable $e) {
            return $this->fail(StaffScheduleConfirmLetterService::normalizeErrorMessage($e->getMessage()));
        }
    }

    public function scheduleConfirmLetterCopy()
    {
        $params = $this->request->post();
        $staffId = (int)($params['staff_id'] ?? 0);
        $staffScopeId = StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
        if ($staffScopeId > 0) {
            $staffId = $staffScopeId;
        }
        if ($staffId <= 0) {
            return $this->fail('请选择服务人员');
        }
        if (!StaffService::canAccessStaff($this->adminId, $this->adminInfo, $staffId)) {
            return $this->fail('无权限操作');
        }

        try {
            return $this->success('复制成功', StaffScheduleConfirmLetterService::copyConfig(
                $staffId,
                (int)($params['config_id'] ?? 0),
                (string)($params['template_name'] ?? '')
            ), 1, 1);
        } catch (\Throwable $e) {
            return $this->fail(StaffScheduleConfirmLetterService::normalizeErrorMessage($e->getMessage()));
        }
    }

    public function scheduleConfirmLetterSetDefault()
    {
        $params = $this->request->post();
        $staffId = (int)($params['staff_id'] ?? 0);
        $staffScopeId = StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
        if ($staffScopeId > 0) {
            $staffId = $staffScopeId;
        }
        if ($staffId <= 0) {
            return $this->fail('请选择服务人员');
        }
        if (!StaffService::canAccessStaff($this->adminId, $this->adminInfo, $staffId)) {
            return $this->fail('无权限操作');
        }

        try {
            return $this->success('设置成功', StaffScheduleConfirmLetterService::setDefaultConfig(
                $staffId,
                (int)($params['config_id'] ?? 0)
            ), 1, 1);
        } catch (\Throwable $e) {
            return $this->fail(StaffScheduleConfirmLetterService::normalizeErrorMessage($e->getMessage()));
        }
    }

    public function scheduleConfirmLetterDisable()
    {
        $params = $this->request->post();
        $staffId = (int)($params['staff_id'] ?? 0);
        $staffScopeId = StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
        if ($staffScopeId > 0) {
            $staffId = $staffScopeId;
        }
        if ($staffId <= 0) {
            return $this->fail('请选择服务人员');
        }
        if (!StaffService::canAccessStaff($this->adminId, $this->adminInfo, $staffId)) {
            return $this->fail('无权限操作');
        }

        try {
            return $this->success('停用成功', StaffScheduleConfirmLetterService::disableConfig(
                $staffId,
                (int)($params['config_id'] ?? 0)
            ), 1, 1);
        } catch (\Throwable $e) {
            return $this->fail(StaffScheduleConfirmLetterService::normalizeErrorMessage($e->getMessage()));
        }
    }

    public function scheduleConfirmLetterEnable()
    {
        $params = $this->request->post();
        $staffId = (int)($params['staff_id'] ?? 0);
        $staffScopeId = StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
        if ($staffScopeId > 0) {
            $staffId = $staffScopeId;
        }
        if ($staffId <= 0) {
            return $this->fail('请选择服务人员');
        }
        if (!StaffService::canAccessStaff($this->adminId, $this->adminInfo, $staffId)) {
            return $this->fail('无权限操作');
        }

        try {
            return $this->success('启用成功', StaffScheduleConfirmLetterService::enableConfig(
                $staffId,
                (int)($params['config_id'] ?? 0)
            ), 1, 1);
        } catch (\Throwable $e) {
            return $this->fail(StaffScheduleConfirmLetterService::normalizeErrorMessage($e->getMessage()));
        }
    }

    /**
     * @notes 档期确认函运营总览
     * @return \think\response\Json
     */
    public function scheduleConfirmLetterOverview()
    {
        if (StaffService::getStaffScopeId($this->adminId, $this->adminInfo) > 0) {
            return $this->fail('无权限查看运营总览');
        }

        try {
            return $this->data(StaffScheduleConfirmLetterService::adminOverview());
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @notes 档期确认函模板运营列表
     * @return \think\response\Json
     */
    public function scheduleConfirmLetterStaffLists()
    {
        if (StaffService::getStaffScopeId($this->adminId, $this->adminInfo) > 0) {
            return $this->fail('无权限查看运营列表');
        }

        try {
            return $this->data(StaffScheduleConfirmLetterService::adminStaffTemplateLists($this->request->get()));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @notes 档期确认函出图记录列表
     * @return \think\response\Json
     */
    public function scheduleConfirmLetterRecordLists()
    {
        if (StaffService::getStaffScopeId($this->adminId, $this->adminInfo) > 0) {
            return $this->fail('无权限查看运营记录');
        }

        try {
            return $this->data(StaffScheduleConfirmLetterService::adminRecordLists($this->request->get()));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @notes 预览档期确认函配置
     * @return \think\response\Json
     */
    public function scheduleConfirmLetterPreview()
    {
        $params = $this->request->post();
        $staffId = (int)($params['staff_id'] ?? 0);
        $staffScopeId = StaffService::getStaffScopeId($this->adminId, $this->adminInfo);
        if ($staffScopeId > 0) {
            $staffId = $staffScopeId;
            $params['staff_id'] = $staffScopeId;
        }
        if ($staffId <= 0) {
            return $this->fail('请选择服务人员');
        }
        if (!StaffService::canAccessStaff($this->adminId, $this->adminInfo, $staffId)) {
            return $this->fail('无权限查看');
        }

        try {
            return $this->data(StaffScheduleConfirmLetterService::previewConfig($staffId, $params));
        } catch (\Throwable $e) {
            return $this->fail(StaffScheduleConfirmLetterService::normalizeErrorMessage($e->getMessage()));
        }
    }

    /**
     * @notes 我的资料详情
     * @return \think\response\Json
     */
    public function myProfile()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }
        $result = StaffLogic::detail($staffScopeId);
        return $this->data($result);
    }

    /**
     * @notes 更新我的资料（锁系统字段）
     * @return \think\response\Json
     */
    public function myProfileUpdate()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }

        $params = $this->request->post();
        $origin = StaffLogic::detail($staffScopeId);
        if (empty($origin)) {
            return $this->fail('服务人员不存在');
        }

        $params['name'] = $params['name'] ?? (string)($origin['name'] ?? '');
        $params['mobile'] = $params['mobile'] ?? (string)($origin['mobile'] ?? '');
        $params['experience_years'] = $params['experience_years'] ?? ($origin['experience_years'] ?? 0);
        $params['category_id'] = (int)($origin['category_id'] ?? 0);

        // 锁定系统字段，只允许维护业务资料
        $params['id'] = $staffScopeId;
        $params['user_id'] = (int)($origin['user_id'] ?? 0);
        $params['status'] = (int)($origin['status'] ?? 1);
        $params['is_recommend'] = (int)($origin['is_recommend'] ?? 0);
        $params['sort'] = (int)($origin['sort'] ?? 0);

        $params = (new StaffValidate())->post()->goCheck('myProfile', $params);
        $result = StaffLogic::updateSelfProfile($staffScopeId, $params);
        if (false !== $result) {
            $tagAction = is_array($result) ? ($result['tag_action'] ?? 'applied') : 'applied';
            $message = $tagAction === 'pending'
                ? '资料已保存，标签修改已提交审核'
                : '保存成功';
            return $this->success($message, is_array($result) ? $result : [], 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 我的资料-已启用服务城市选项
     * @return \think\response\Json
     */
    public function myProfileRegionEnabledCityOptions()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }

        return $this->data(RegionLogic::enabledCityOptions());
    }

    /**
     * @notes 我的资料-区县选项
     * @return \think\response\Json
     */
    public function myProfileRegionDistrictOptions()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }

        $params = (new RegionValidate())->goCheck('districtOptions');
        return $this->data(RegionLogic::districtOptions((string)$params['city_code']));
    }

    /**
     * @notes 我的套餐配置
     * @return \think\response\Json
     */
    public function myProfilePackageConfig()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }

        $result = StaffLogic::getPackageConfig($staffScopeId);
        return $this->data($result);
    }

    /**
     * @notes 我的新人问卷配置
     * @return \think\response\Json
     */
    public function myCoupleQuestionnaireConfig()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }

        return $this->data(CoupleQuestionnaireService::getStaffConfig($staffScopeId));
    }

    /**
     * @notes 保存我的新人问卷草稿
     * @return \think\response\Json
     */
    public function myCoupleQuestionnaireSave()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }

        try {
            CoupleQuestionnaireService::saveStaffConfig($staffScopeId, $this->request->post());
            return $this->success('保存成功', [], 1, 1);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @notes 发布我的新人问卷新版
     * @return \think\response\Json
     */
    public function myCoupleQuestionnairePublish()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }

        try {
            $result = CoupleQuestionnaireService::publishStaffVersion($staffScopeId, $this->request->post());
            return $this->success('发布成功', $result, 1, 1);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @notes 我的新人问卷任务
     * @return \think\response\Json
     */
    public function myCoupleQuestionnaireTasks()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }

        return $this->data(CoupleQuestionnaireService::staffTaskList($staffScopeId, $this->request->get()));
    }

    /**
     * @notes 我的新人问卷任务详情
     * @return \think\response\Json
     */
    public function myCoupleQuestionnaireTaskDetail()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }

        $id = (int)$this->request->get('id', 0);
        $result = CoupleQuestionnaireService::staffTaskDetail($id, $staffScopeId);
        if (empty($result)) {
            return $this->fail('问卷任务不存在');
        }

        return $this->data($result);
    }

    /**
     * @notes 手动发送我的新人问卷
     * @return \think\response\Json
     */
    public function myCoupleQuestionnaireSend()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }

        try {
            $id = (int)$this->request->post('id', 0);
            $orderId = (int)$this->request->post('order_id', 0);
            if ($id > 0) {
                CoupleQuestionnaireService::manualSendTask($id, $staffScopeId);
                return $this->success('发送成功', ['id' => $id], 1, 1);
            }
            if ($orderId > 0) {
                $task = CoupleQuestionnaireService::manualSendTaskByOrder($orderId, $staffScopeId);
                return $this->success('发送成功', $task, 1, 1);
            }
            return $this->fail('请选择问卷任务或订单');
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @notes 我的档期确认函配置
     * @return \think\response\Json
     */
    public function myScheduleConfirmLetterConfig()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }

        try {
            $configId = (int)$this->request->get('config_id', 0);
            $config = StaffScheduleConfirmLetterService::getConfig($staffScopeId, $configId);
            $config['versions'] = StaffScheduleConfirmLetterService::listConfigs($staffScopeId, true);
            return $this->data($config);
        } catch (\Throwable $e) {
            return $this->fail(StaffScheduleConfirmLetterService::normalizeErrorMessage($e->getMessage()));
        }
    }

    /**
     * @notes 保存我的档期确认函配置
     * @return \think\response\Json
     */
    public function myScheduleConfirmLetterSave()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }

        try {
            $result = StaffScheduleConfirmLetterService::saveConfig($staffScopeId, $this->request->post());
            return $this->success('保存成功', $result, 1, 1);
        } catch (\Throwable $e) {
            return $this->fail(StaffScheduleConfirmLetterService::normalizeErrorMessage($e->getMessage()));
        }
    }

    /**
     * @notes 预览我的档期确认函配置
     * @return \think\response\Json
     */
    public function myScheduleConfirmLetterPreview()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }

        try {
            return $this->data(StaffScheduleConfirmLetterService::previewConfig($staffScopeId, $this->request->post()));
        } catch (\Throwable $e) {
            return $this->fail(StaffScheduleConfirmLetterService::normalizeErrorMessage($e->getMessage()));
        }
    }

    public function myScheduleConfirmLetterCopy()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }
        try {
            return $this->success('复制成功', StaffScheduleConfirmLetterService::copyConfig(
                $staffScopeId,
                (int)$this->request->post('config_id', 0),
                (string)$this->request->post('template_name', '')
            ), 1, 1);
        } catch (\Throwable $e) {
            return $this->fail(StaffScheduleConfirmLetterService::normalizeErrorMessage($e->getMessage()));
        }
    }

    public function myScheduleConfirmLetterSetDefault()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }
        try {
            return $this->success('设置成功', StaffScheduleConfirmLetterService::setDefaultConfig(
                $staffScopeId,
                (int)$this->request->post('config_id', 0)
            ), 1, 1);
        } catch (\Throwable $e) {
            return $this->fail(StaffScheduleConfirmLetterService::normalizeErrorMessage($e->getMessage()));
        }
    }

    public function myScheduleConfirmLetterDisable()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }
        try {
            return $this->success('停用成功', StaffScheduleConfirmLetterService::disableConfig(
                $staffScopeId,
                (int)$this->request->post('config_id', 0)
            ), 1, 1);
        } catch (\Throwable $e) {
            return $this->fail(StaffScheduleConfirmLetterService::normalizeErrorMessage($e->getMessage()));
        }
    }

    public function myScheduleConfirmLetterEnable()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }
        try {
            return $this->success('启用成功', StaffScheduleConfirmLetterService::enableConfig(
                $staffScopeId,
                (int)$this->request->post('config_id', 0)
            ), 1, 1);
        } catch (\Throwable $e) {
            return $this->fail(StaffScheduleConfirmLetterService::normalizeErrorMessage($e->getMessage()));
        }
    }

    public function myScheduleConfirmLetterGenerate()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }
        try {
            return $this->success('生成成功', StaffScheduleConfirmLetterService::generate(
                (int)$this->request->post('order_id', 0),
                $staffScopeId,
                'staff',
                $staffScopeId,
                (int)$this->request->post('config_id', 0),
                (int)$this->request->post('manual_schedule_id', 0)
            ), 1, 1);
        } catch (\Throwable $e) {
            return $this->fail(StaffScheduleConfirmLetterService::normalizeErrorMessage($e->getMessage()));
        }
    }

    public function myScheduleConfirmLetterHistory()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }
        try {
            return $this->data(StaffScheduleConfirmLetterService::history(
                (int)$this->request->get('order_id', 0),
                $staffScopeId,
                (int)$this->request->get('manual_schedule_id', 0)
            ));
        } catch (\Throwable $e) {
            return $this->fail(StaffScheduleConfirmLetterService::normalizeErrorMessage($e->getMessage()));
        }
    }

    public function myScheduleConfirmLetterDetail()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }
        try {
            $letter = StaffScheduleConfirmLetterService::detail(
                (int)$this->request->get('letter_id', 0),
                $staffScopeId
            );
            if (!$letter) {
                return $this->fail('档期确认海报不存在');
            }
            return $this->data($letter);
        } catch (\Throwable $e) {
            return $this->fail(StaffScheduleConfirmLetterService::normalizeErrorMessage($e->getMessage()));
        }
    }

    public function myScheduleConfirmLetterAssets()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }
        try {
            return $this->success('图片已更新', StaffScheduleConfirmLetterService::regenerateAssets(
                (int)$this->request->post('letter_id', 0),
                (string)$this->request->post('snapshot_hash', ''),
                $staffScopeId,
                true
            ), 1, 1);
        } catch (\Throwable $e) {
            return $this->fail(StaffScheduleConfirmLetterService::normalizeErrorMessage($e->getMessage()));
        }
    }

    public function myScheduleConfirmLetterRecords()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }
        try {
            return $this->data(StaffScheduleConfirmLetterService::adminRecordLists($this->request->get(), $staffScopeId));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /**
     * @notes 关联我的现有套餐
     * @return \think\response\Json
     */
    public function myProfileConfigurePackages()
    {
        return $this->fail('请直接维护我的套餐');
    }

    /**
     * @notes 更新我的套餐配置
     * @return \think\response\Json
     */
    public function myProfileUpdatePackageConfig()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }

        $params = $this->request->post();
        $packageId = intval($params['package_id'] ?? 0);
        if ($packageId <= 0) {
            return $this->fail('参数错误');
        }

        $data = [];
        foreach (['original_price', 'duration', 'sort', 'is_recommend', 'include_butler', 'include_director'] as $field) {
            if (array_key_exists($field, $params)) {
                $data[$field] = $params[$field];
            }
        }
        if (array_key_exists('is_show', $params)) {
            $data['is_show'] = $params['is_show'];
        } elseif (array_key_exists('status', $params)) {
            $data['is_show'] = $params['status'];
        }
        if (array_key_exists('region_prices', $params) && is_array($params['region_prices'])) {
            $data['region_prices'] = $params['region_prices'];
        }

        $result = StaffLogic::updatePackageConfig($staffScopeId, $packageId, $data);
        if (true === $result) {
            return $this->success('更新成功', [], 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 创建我的专属套餐
     * @return \think\response\Json
     */
    public function myProfileCreatePackage()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }

        $params = $this->request->post();
        if (empty($params['name'])) {
            return $this->fail('请输入套餐名称');
        }
        $fieldError = $this->validatePackageFields($params);
        if ($fieldError !== '') {
            return $this->fail($fieldError);
        }
        $packageId = StaffLogic::createStaffPackage($staffScopeId, $params);
        if ($packageId) {
            return $this->success('创建成功', ['package_id' => $packageId], 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 编辑我的专属套餐
     * @return \think\response\Json
     */
    public function myProfileUpdateStaffPackage()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }

        $params = $this->request->post();
        $packageId = intval($params['package_id'] ?? 0);
        if ($packageId <= 0) {
            return $this->fail('参数错误');
        }
        if (empty($params['name'])) {
            return $this->fail('请输入套餐名称');
        }
        $fieldError = $this->validatePackageFields($params);
        if ($fieldError !== '') {
            return $this->fail($fieldError);
        }

        $result = StaffLogic::updateStaffPackage($staffScopeId, $packageId, $params);
        if (true === $result) {
            return $this->success('更新成功', [], 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 删除我的专属套餐
     * @return \think\response\Json
     */
    public function myProfileDeletePackage()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }

        $params = $this->request->post();
        $packageId = intval($params['package_id'] ?? 0);
        if ($packageId <= 0) {
            return $this->fail('参数错误');
        }

        $result = StaffLogic::deleteStaffPackage($staffScopeId, $packageId);
        if (true === $result) {
            return $this->success('删除成功', [], 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 我的附加服务列表
     * @return \think\response\Json
     */
    public function myProfileAddonList()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }

        $result = StaffLogic::getAddonConfig($staffScopeId);
        return $this->data($result);
    }

    /**
     * @notes 添加我的附加服务
     * @return \think\response\Json
     */
    public function myProfileAddonAdd()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }

        $params = $this->request->post();
        $params['staff_id'] = $staffScopeId;
        $params = (new AddonValidate())->post()->goCheck('add', $params);
        $result = StaffLogic::createStaffAddon($staffScopeId, $params);
        if (true === $result) {
            return $this->success('创建成功', [], 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 编辑我的附加服务
     * @return \think\response\Json
     */
    public function myProfileAddonUpdate()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }

        $params = $this->request->post();
        $addonId = intval($params['addon_id'] ?? 0);
        if ($addonId <= 0) {
            return $this->fail('参数错误');
        }

        $params['staff_id'] = $staffScopeId;
        $params['id'] = $addonId;
        if (array_key_exists('status', $params) && !array_key_exists('is_show', $params)) {
            $params['is_show'] = $params['status'];
        }
        $isStatusOnly = !array_key_exists('name', $params)
            && !array_key_exists('price', $params)
            && array_key_exists('is_show', $params);
        $params = (new AddonValidate())->post()->goCheck($isStatusOnly ? 'status' : 'edit', $params);
        $result = StaffLogic::updateStaffAddon($staffScopeId, $addonId, $params);
        if (true === $result) {
            return $this->success('更新成功', [], 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 删除我的附加服务
     * @return \think\response\Json
     */
    public function myProfileAddonDelete()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }

        $params = $this->request->post();
        $addonId = intval($params['addon_id'] ?? 0);
        if ($addonId <= 0) {
            return $this->fail('参数错误');
        }

        $params['id'] = $addonId;
        (new AddonValidate())->post()->goCheck('delete', $params);
        $result = StaffLogic::deleteStaffAddon($staffScopeId, $addonId);
        if (true === $result) {
            return $this->success('删除成功', [], 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 我的轮播图列表
     * @return \think\response\Json
     */
    public function myProfileBannerList()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }
        $result = StaffLogic::getBannerList($staffScopeId);
        return $this->data($result);
    }

    /**
     * @notes 添加我的轮播图
     * @return \think\response\Json
     */
    public function myProfileBannerAdd()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }
        $params = $this->request->post();
        $params['staff_id'] = $staffScopeId;
        if (empty($params['file_url'])) {
            return $this->fail('请上传文件');
        }
        $type = intval($params['type'] ?? 1);
        if ($type === 2 && empty($params['cover_url'])) {
            return $this->fail('视频需要上传封面图');
        }

        $result = StaffLogic::addBanner($staffScopeId, $params);
        if ($result) {
            return $this->success('添加成功', ['id' => $result], 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 编辑我的轮播图
     * @return \think\response\Json
     */
    public function myProfileBannerEdit()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }

        $params = $this->request->post();
        $id = intval($params['id'] ?? 0);
        if ($id <= 0) {
            return $this->fail('参数错误');
        }

        $bannerStaffId = (int)StaffBanner::where('id', $id)->value('staff_id');
        if ($bannerStaffId !== $staffScopeId) {
            return $this->fail('无权限操作');
        }

        $result = StaffLogic::editBanner($id, $params);
        if (true === $result) {
            return $this->success('编辑成功', [], 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 删除我的轮播图
     * @return \think\response\Json
     */
    public function myProfileBannerDelete()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }

        $params = $this->request->post();
        $id = intval($params['id'] ?? 0);
        if ($id <= 0) {
            return $this->fail('参数错误');
        }

        $bannerStaffId = (int)StaffBanner::where('id', $id)->value('staff_id');
        if ($bannerStaffId !== $staffScopeId) {
            return $this->fail('无权限操作');
        }

        $result = StaffLogic::deleteBanner($id);
        if (true === $result) {
            return $this->success('删除成功', [], 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 更新我的轮播图排序
     * @return \think\response\Json
     */
    public function myProfileBannerSort()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }

        $params = $this->request->post();
        $sortData = $params['sort_data'] ?? [];
        if (empty($sortData)) {
            return $this->fail('参数错误');
        }
        $result = StaffLogic::sortBanner($staffScopeId, $sortData);
        if (true === $result) {
            return $this->success('排序成功', [], 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 更新我的轮播图配置
     * @return \think\response\Json
     */
    public function myProfileBannerConfig()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }
        $params = $this->request->post();
        $params['staff_id'] = $staffScopeId;
        $result = StaffLogic::updateBannerConfig($staffScopeId, $params);
        if (true === $result) {
            return $this->success('配置成功', [], 1, 1);
        }
        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 队长中心-队伍概要
     */
    public function myTeamSummary()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }

        $team = StaffTeamService::getLeaderTeam($staffScopeId);
        if (empty($team)) {
            return $this->fail('当前账号不是有效队长');
        }

        $memberIds = StaffTeamService::getLeaderMemberStaffIds($staffScopeId, false);
        return $this->data([
            'team' => $team,
            'member_count' => count($memberIds),
            'member_ids' => $memberIds,
        ]);
    }

    /**
     * @notes 队长中心-队员列表
     */
    public function myTeamMembers()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }
        if (!StaffTeamService::isLeader($staffScopeId)) {
            return $this->fail('当前账号不是有效队长');
        }

        return $this->dataLists(new StaffLists());
    }

    /**
     * @notes 队长中心-队员详情
     */
    public function myTeamMemberDetail()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }

        $params = (new StaffValidate())->goCheck('detail');
        if (!StaffTeamService::isLeaderOfStaff($staffScopeId, (int)$params['id'])) {
            return $this->fail('无权限查看');
        }

        return $this->data(StaffLogic::detail((int)$params['id']));
    }

    /**
     * @notes 队长中心-更新队员基础资料
     */
    public function myTeamMemberUpdate()
    {
        $staffScopeId = $this->getRequiredStaffScopeId();
        if ($staffScopeId <= 0) {
            return $this->failRequiredStaffScope();
        }

        $params = $this->request->post();
        $targetStaffId = (int)($params['id'] ?? 0);
        if (!StaffTeamService::isLeaderOfStaff($staffScopeId, $targetStaffId)) {
            return $this->fail('无权限操作');
        }

        $origin = StaffLogic::detail($targetStaffId);
        if (empty($origin)) {
            return $this->fail('服务人员不存在');
        }

        $params['id'] = $targetStaffId;
        $params['user_id'] = (int)($origin['user_id'] ?? 0);
        $params['category_id'] = (int)($origin['category_id'] ?? 0);
        $params['status'] = (int)($origin['status'] ?? 1);
        $params['is_recommend'] = (int)($origin['is_recommend'] ?? 0);
        $params['sort'] = (int)($origin['sort'] ?? 0);
        $params['name'] = $params['name'] ?? (string)($origin['name'] ?? '');
        $params['mobile'] = $params['mobile'] ?? (string)($origin['mobile_full'] ?? $origin['mobile'] ?? '');
        $params['experience_years'] = $params['experience_years'] ?? (int)($origin['experience_years'] ?? 0);

        $params = (new StaffValidate())->post()->goCheck('myProfile', $params);
        $result = StaffLogic::updateSelfProfile($targetStaffId, $params);
        if (false !== $result) {
            return $this->success('保存成功', is_array($result) ? $result : [], 1, 1);
        }

        return $this->fail(StaffLogic::getError());
    }

    /**
     * @notes 校验套餐价格/时长/排序/附加项参数
     * @param array $params
     * @return string 错误信息，空字符串表示通过
     */
    protected function validatePackageFields(array $params): string
    {
        if (array_key_exists('price', $params) && $params['price'] !== '' && $params['price'] !== null) {
            if (!is_numeric($params['price'])) {
                return '套餐价格必须为数字';
            }
            if ((float)$params['price'] < 0) {
                return '套餐价格不能小于0';
            }
        }

        if (array_key_exists('original_price', $params) && $params['original_price'] !== '' && $params['original_price'] !== null) {
            if (!is_numeric($params['original_price'])) {
                return '原价必须为数字';
            }
            if ((float)$params['original_price'] < 0) {
                return '原价不能小于0';
            }
        }

        if (array_key_exists('duration', $params) && $params['duration'] !== '' && $params['duration'] !== null) {
            if (filter_var($params['duration'], FILTER_VALIDATE_INT) === false) {
                return '服务时长必须为整数';
            }
            if ((int)$params['duration'] < 0) {
                return '服务时长不能小于0';
            }
        }

        if (array_key_exists('sort', $params) && $params['sort'] !== '' && $params['sort'] !== null) {
            if (filter_var($params['sort'], FILTER_VALIDATE_INT) === false) {
                return '排序必须为整数';
            }
            if ((int)$params['sort'] < 0) {
                return '排序不能小于0';
            }
        }

        foreach (['include_butler' => '包含婚礼管家参数错误', 'include_director' => '包含婚礼督导参数错误'] as $field => $error) {
            if (!array_key_exists($field, $params) || $params[$field] === '' || $params[$field] === null) {
                continue;
            }
            $value = $params[$field];
            $isValid = is_numeric($value)
                && (in_array((string)$value, ['0', '1'], true) || in_array((int)$value, [0, 1], true));
            if (!$isValid) {
                return $error;
            }
        }

        if (array_key_exists('addon_ids', $params) && !is_array($params['addon_ids'])) {
            return '附加服务参数格式错误';
        }

        return '';
    }
}
