<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 小程序端工作人员控制器
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\api\controller;

use app\api\lists\staff\StaffLists as ApiStaffLists;
use app\api\lists\staff\WorkLists;
use app\api\logic\StaffLogic;
use app\common\service\StaffActiveOrderService;

/**
 * 工作人员控制器（小程序端）
 * Class StaffController
 * @package app\api\controller
 */
class StaffController extends BaseApiController
{
    public array $notNeedLogin = ['lists', 'detail', 'works', 'workLists', 'workDetail', 'recommend', 'packages', 'addons', 'bookingRoleCandidates', 'badges', 'teamRoster'];

    /**
     * @notes 工作人员列表
     * @return \think\response\Json
     */
    public function lists()
    {
        return $this->dataLists(new ApiStaffLists());
    }

    /**
     * @notes 推荐工作人员
     * @return \think\response\Json
     */
    public function recommend()
    {
        $limit = $this->request->get('limit/d', 10);
        $result = StaffLogic::recommend($limit);
        return $this->data($result);
    }

    /**
     * @notes 工作人员详情
     * @return \think\response\Json
     */
    public function detail()
    {
        $id = $this->request->get('id/d');
        if (!$id) {
            return $this->fail('参数错误');
        }
        try {
            $result = StaffLogic::detail($id, $this->userId, $this->request->get(), $this->request->get('date/s', ''));
            if (empty($result)) {
                return $this->fail('工作人员不存在');
            }
            return $this->data($result);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage() ?: '获取详情失败');
        }
    }

    /**
     * @notes 当前用户在某人员某日的有效订单（详情页「查看订单」）
     * @return \think\response\Json
     */
    public function activeOrder()
    {
        $staffId = $this->request->get('staff_id/d');
        if (!$staffId) {
            return $this->fail('参数错误');
        }

        $date = (string)$this->request->get('date/s', '');

        return $this->data([
            'order' => StaffActiveOrderService::findForUser($this->userId, $staffId, $date),
        ]);
    }

    /**
     * @notes 工作人员作品列表
     * @return \think\response\Json
     */
    public function works()
    {
        $staffId = $this->request->get('staff_id/d');
        if (!$staffId) {
            return $this->fail('参数错误');
        }
        $result = StaffLogic::works($staffId);
        return $this->data($result);
    }

    /**
     * @notes 作品列表（支持关键词搜索）
     * @return \think\response\Json
     */
    public function workLists()
    {
        return $this->dataLists(new WorkLists());
    }

    /**
     * @notes 作品详情
     * @return \think\response\Json
     */
    public function workDetail()
    {
        $workId = $this->request->get('id/d');
        if (!$workId) {
            return $this->fail('参数错误');
        }
        $result = StaffLogic::workDetail($workId);
        if (empty($result)) {
            return $this->fail('作品不存在');
        }
        return $this->data($result);
    }

    /**
     * @notes 工作人员套餐列表
     * @return \think\response\Json
     */
    public function packages()
    {
        $staffId = $this->request->get('staff_id/d');
        if (!$staffId) {
            return $this->fail('参数错误');
        }
        try {
            $result = StaffLogic::packages($staffId, $this->request->get(), $this->request->get('date/s', ''));
            return $this->data($result);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage() ?: '获取套餐失败');
        }
    }

    /**
     * @notes 工作人员附加服务列表
     * @return \think\response\Json
     */
    public function addons()
    {
        $staffId = $this->request->get('staff_id/d');
        if (!$staffId) {
            return $this->fail('参数错误');
        }

        try {
            $result = StaffLogic::addons($staffId, $this->request->get('package_id/d', 0));
            return $this->data($result);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage() ?: '获取附加项失败');
        }
    }

    /**
     * @notes 预约角色候选人
     * @return \think\response\Json
     */
    public function bookingRoleCandidates()
    {
        $staffId = $this->request->get('staff_id/d');
        $roleKey = $this->request->get('role_key/s', '');
        if (!$staffId || $roleKey === '') {
            return $this->fail('参数错误');
        }

        try {
            $result = StaffLogic::bookingRoleCandidates(
                $staffId,
                $roleKey,
                $this->request->get(),
                $this->request->get('date/s', ''),
                $this->userId
            );
            return $this->data($result);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage() ?: '获取候选人失败');
        }
    }

    /**
     * @notes 获取小程序列表快捷筛选头衔标签
     * @return \think\response\Json
     */
    public function badges()
    {
        $categoryId = $this->request->get('category_id/d', 0);
        return $this->data(\app\common\service\StaffBadgeService::getFilterableBadges($categoryId));
    }

    /**
     * @notes 获取服务团队公开成员阵容
     * @return \think\response\Json
     */
    public function teamRoster()
    {
        $teamId = $this->request->get('team_id/d', 0);
        if ($teamId <= 0) {
            return $this->fail('参数错误');
        }
        $date = (string)$this->request->get('date/s', '');
        $result = StaffLogic::teamRoster($teamId, $date, $this->request->get(), $this->userId);
        if ($result === null) {
            return $this->fail('服务团队不存在或未开放展示');
        }
        return $this->data($result);
    }

    /**
     * @notes 收藏/取消收藏工作人员
     * @return \think\response\Json
     */
    public function toggleFavorite()
    {
        $staffId = $this->request->post('id/d');
        if (!$staffId) {
            return $this->fail('参数错误');
        }
        $result = StaffLogic::toggleFavorite($staffId, $this->userId);
        return $this->success($result['message'], ['is_favorite' => $result['is_favorited']]);
    }

    /**
     * @notes 我收藏的工作人员
     * @return \think\response\Json
     */
    public function myFavorites()
    {
        $result = StaffLogic::myFavorites($this->userId);
        return $this->data($result);
    }
}
