<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 婚礼当日现场执行实时联动控制器
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\api\controller;

use app\common\service\StaffService;
use app\common\service\WeddingLiveExecutionService;
use app\common\service\WeddingTimelineService;

/**
 * 婚礼当日铁三角同源三视图作战台
 *
 * 服务人员登录态接口凭本人参与订单访问；
 * 场控口令与声音纪念卡接口免登录（8 位临时口令 / 分享令牌）。
 *
 * Class WeddingLiveController
 * @package app\api\controller
 */
class WeddingLiveController extends BaseApiController
{
    public array $notNeedLogin = [
        'padSnapshot',
        'padLiveState',
        'padAdvanceScene',
        'padUpdateProp',
        'memorialCard',
    ];

    // ------------------------------------------------------------------
    // 服务人员登录态
    // ------------------------------------------------------------------

    /**
     * @notes 作战台快照
     */
    public function cockpit()
    {
        return $this->guard(function (): array {
            return WeddingLiveExecutionService::getCockpitSnapshotByStaff(
                $this->orderIdParam(),
                $this->requireStaffId()
            );
        });
    }

    /**
     * @notes 现场轻量同步心跳（服务人员）
     */
    public function liveState()
    {
        return $this->guard(function (): array {
            return WeddingLiveExecutionService::getLiveStateByStaff(
                $this->orderIdParam(),
                $this->requireStaffId(),
                false,
                (int)$this->request->param('since_timeline_at', 0),
                (int)$this->request->param('since_props_at', 0),
                $this->optionalNonNegativeIntParam('since_program_rev'),
                $this->optionalNonNegativeIntParam('since_timeline_rev'),
                $this->optionalNonNegativeIntParam('since_props_rev')
            );
        });
    }

    /**
     * @notes 推进现场环节游标
     */
    public function advanceScene()
    {
        return $this->guard(function (): array {
            return WeddingLiveExecutionService::advanceLiveSceneByStaff(
                $this->orderIdParam(),
                (int)$this->request->param('scene_no', 0),
                $this->requireStaffId(),
                (int)$this->request->param('expected_version_no', 0)
            );
        });
    }

    /**
     * @notes 贵重道具点收 / 归还 / 重置
     */
    public function updatePropHandover()
    {
        return $this->guard(function (): array {
            return WeddingLiveExecutionService::updatePropHandoverByStaff(
                $this->orderIdParam(),
                (int)$this->request->param('prop_id', 0),
                trim((string)$this->request->param('action', '')),
                $this->requireStaffId(),
                trim((string)$this->request->param('returned_to_name', ''))
            );
        });
    }

    /**
     * @notes 全天时间轴级联顺延
     */
    public function shiftTimeline()
    {
        return $this->guard(function (): array {
            return WeddingTimelineService::shiftTimelineCascade(
                $this->orderIdParam(),
                (int)$this->request->param('from_node_id', 0),
                (int)$this->request->param('delta_minutes', 0),
                $this->requireStaffId()
            );
        });
    }

    /**
     * @notes 一键归零全天时间轴顺延
     */
    public function resetTimelineDelay()
    {
        return $this->guard(function (): array {
            return WeddingTimelineService::resetTimelineDelay(
                $this->orderIdParam(),
                (int)$this->request->param('from_node_id', 0),
                $this->requireStaffId()
            );
        });
    }

    /**
     * @notes 时间轴单节点打卡
     */
    public function toggleTimelineDone()
    {
        return $this->guard(function (): array {
            return WeddingTimelineService::toggleTimelineDone(
                $this->orderIdParam(),
                (int)$this->request->param('node_id', 0),
                (int)$this->request->param('is_done', 0),
                $this->requireStaffId()
            );
        });
    }

    /**
     * @notes 生成 8 位场控口令
     */
    public function generatePadCode()
    {
        return $this->guard(function (): array {
            return WeddingLiveExecutionService::generatePadCode(
                $this->orderIdParam(),
                $this->requireStaffId(),
                false,
                (int)$this->request->param('ttl_hours', 24)
            );
        });
    }

    /**
     * @notes 保存现场美照
     */
    public function saveMemorialPhotos()
    {
        return $this->guard(function (): array {
            return WeddingLiveExecutionService::saveMemorialPhotos(
                $this->orderIdParam(),
                (array)$this->request->param('photos', []),
                $this->requireStaffId()
            );
        });
    }

    /**
     * @notes 点亮发布声音纪念卡
     */
    public function publishMemorial()
    {
        return $this->guard(function (): array {
            return WeddingLiveExecutionService::publishMemorialCard(
                $this->orderIdParam(),
                $this->requireStaffId()
            );
        });
    }

    /**
     * @notes 高光仪式组合反存个人母版
     */
    public function saveAsTemplate()
    {
        return $this->guard(function (): array {
            return WeddingLiveExecutionService::saveProgramAsPersonalTemplate(
                $this->orderIdParam(),
                trim((string)$this->request->param('tpl_name', '')),
                trim((string)$this->request->param('style_tag', '')),
                $this->requireStaffId()
            );
        });
    }

    // ------------------------------------------------------------------
    // 8 位场控口令（免登录）
    // ------------------------------------------------------------------

    /**
     * @notes 场控口令作战台快照
     */
    public function padSnapshot()
    {
        return $this->guard(function (): array {
            return WeddingLiveExecutionService::getCockpitSnapshotByPadCode(
                trim((string)$this->request->param('pad_code', ''))
            );
        });
    }

    /**
     * @notes 场控口令轻量同步心跳（免登录）
     */
    public function padLiveState()
    {
        return $this->guard(function (): array {
            return WeddingLiveExecutionService::getLiveStateByPadCode(
                trim((string)$this->request->param('pad_code', '')),
                (int)$this->request->param('since_timeline_at', 0),
                (int)$this->request->param('since_props_at', 0),
                $this->optionalNonNegativeIntParam('since_program_rev'),
                $this->optionalNonNegativeIntParam('since_timeline_rev'),
                $this->optionalNonNegativeIntParam('since_props_rev')
            );
        });
    }

    /**
     * @notes 场控口令推进现场环节
     */
    public function padAdvanceScene()
    {
        return $this->guard(function (): array {
            return WeddingLiveExecutionService::advanceLiveSceneByPadCode(
                trim((string)$this->request->param('pad_code', '')),
                (int)$this->request->param('scene_no', 0),
                (int)$this->request->param('expected_version_no', 0)
            );
        });
    }

    /**
     * @notes 场控口令更新道具交接
     */
    public function padUpdateProp()
    {
        return $this->guard(function (): array {
            return WeddingLiveExecutionService::updatePropHandoverByPadCode(
                trim((string)$this->request->param('pad_code', '')),
                (int)$this->request->param('prop_id', 0),
                trim((string)$this->request->param('action', '')),
                trim((string)$this->request->param('returned_to_name', ''))
            );
        });
    }

    // ------------------------------------------------------------------
    // 公开声音纪念卡（免登录）
    // ------------------------------------------------------------------

    /**
     * @notes 读取脱敏声音纪念卡
     */
    public function memorialCard()
    {
        return $this->guard(function (): array {
            return WeddingLiveExecutionService::getMemorialCardPublic(
                trim((string)$this->request->param('token', '')),
                $this->userId,
                (int)$this->request->param('order_id', 0)
            );
        });
    }

    // ------------------------------------------------------------------
    // 内部工具
    // ------------------------------------------------------------------

    private function orderIdParam(): int
    {
        $orderId = (int)$this->request->param('order_id', 0);
        if ($orderId <= 0) {
            throw new \RuntimeException('请选择订单');
        }
        return $orderId;
    }

    private function requireStaffId(): int
    {
        $staffId = StaffService::getStaffIdByUserId($this->userId);
        if ($staffId <= 0) {
            throw new \RuntimeException('请先绑定服务人员身份');
        }
        return $staffId;
    }

    /**
     * @notes 可选非负整数参数解析：区分「旧客户端未传」与「新客户端显式传 0」
     * @param string $name 参数名
     * @return int|null 未传 / 空串返回 null，否则返回 max(0, int)
     */
    private function optionalNonNegativeIntParam(string $name): ?int
    {
        $raw = $this->request->param($name, null);
        if ($raw === null || $raw === '' || !is_numeric($raw)) {
            return null;
        }
        $value = (int)$raw;
        return $value >= 0 ? $value : null;
    }

    private function guard(callable $handler)
    {
        try {
            return $this->data($handler());
        } catch (\Throwable $error) {
            return $this->fail($error->getMessage());
        }
    }
}
