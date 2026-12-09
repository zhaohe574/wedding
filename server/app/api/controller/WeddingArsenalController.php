<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 小程序端婚礼军火库控制器
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\api\controller;

use app\common\service\StaffService;
use app\common\service\WeddingArsenalService;

/**
 * 我的婚礼军火库（小程序端，仅已登录服务人员查看 / 复用）
 * Class WeddingArsenalController
 * @package app\api\controller
 */
class WeddingArsenalController extends BaseApiController
{
    /**
     * @notes 军火库总览
     */
    public function overview()
    {
        return $this->guard(static fn (int $staffId): array => WeddingArsenalService::overview('staff', $staffId));
    }

    /**
     * @notes 配乐曲库列表
     */
    public function trackLists()
    {
        return $this->guard(static fn (int $staffId): array => WeddingArsenalService::listTracks(
            request()->param(),
            'staff',
            $staffId
        ));
    }

    /**
     * @notes 仪式环节积木列表
     */
    public function blockLists()
    {
        return $this->guard(static fn (int $staffId): array => WeddingArsenalService::listBlockTpls(
            request()->param(),
            'staff',
            $staffId
        ));
    }

    /**
     * @notes 整场仪式组合母版列表
     */
    public function flowLists()
    {
        return $this->guard(static fn (int $staffId): array => WeddingArsenalService::listFlowTpls(
            request()->param(),
            'staff',
            $staffId
        ));
    }

    /**
     * @notes 管家全天母版列表
     */
    public function dayPlanLists()
    {
        return $this->guard(static fn (int $staffId): array => WeddingArsenalService::listDayPlanTpls(
            request()->param(),
            'staff',
            $staffId
        ));
    }

    /**
     * @notes 复制公共母版到我的曲库 / 母版库
     */
    public function cloneToStaff()
    {
        return $this->guard(static function (int $staffId): array {
            return WeddingArsenalService::cloneToStaff(
                trim((string)request()->param('kind', '')),
                (int)request()->param('source_id', 0),
                $staffId
            );
        });
    }

    /**
     * @notes 解析当前登录服务人员 ID
     */
    private function resolveStaffId(): int
    {
        $staffId = StaffService::getStaffIdByUserId($this->userId);
        if ($staffId <= 0) {
            throw new \RuntimeException('请先绑定服务人员身份');
        }
        return $staffId;
    }

    /**
     * @notes 统一守卫：解析服务人员身份并返回数据
     */
    private function guard(callable $handler)
    {
        try {
            return $this->data($handler($this->resolveStaffId()));
        } catch (\Throwable $error) {
            return $this->fail($error->getMessage());
        }
    }
}
