<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 候补列表
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\adminapi\lists\schedule;

use app\adminapi\lists\BaseAdminDataLists;
use app\common\lists\ListsExtendInterface;
use app\common\model\schedule\Waitlist;

/**
 * 候补列表
 * Class WaitlistLists
 * @package app\adminapi\lists\schedule
 */
class WaitlistLists extends BaseAdminDataLists implements ListsExtendInterface
{
    /**
     * @notes 设置搜索条件（不使用框架自动搜索，因为需要JOIN查询）
     * @return array
     */
    public function setSearch(): array
    {
        // 返回空数组，不使用框架的自动搜索
        return [];
    }
    
    /**
     * @notes 创建搜索条件
     * @return array
     */
    private function createSearchWhere(): array
    {
        $where = [];

        $staffScopeId = $this->getStaffScopeId();
        if ($staffScopeId > 0) {
            $where[] = ['w.staff_id', '=', $staffScopeId];
        }
        
        // ID搜索
        if (!empty($this->params['id'])) {
            $where[] = ['w.id', '=', $this->params['id']];
        }
        
        // 工作人员搜索
        if ($staffScopeId === 0 && !empty($this->params['staff_id'])) {
            $where[] = ['w.staff_id', '=', $this->params['staff_id']];
        }
        
        $status = $this->params['status'] ?? '';
        if ($status === 'active') {
            $where[] = ['w.notify_status', 'in', [Waitlist::NOTIFY_STATUS_PENDING, Waitlist::NOTIFY_STATUS_NOTIFIED]];
        } elseif (in_array($status, ['notified', 'pending_order', 'expiring'], true)) {
            $where[] = ['w.notify_status', '=', Waitlist::NOTIFY_STATUS_NOTIFIED];
            $where[] = ['w.schedule_date', '>=', date('Y-m-d')];
            if ($status === 'expiring') {
                $where[] = ['w.expire_time', 'between', [time() + 1, time() + 86400]];
            } else {
                $where[] = ['w.intent_time', $status === 'notified' ? '=' : '>', 0];
                $where[] = ['w.expire_time', 'not between', [1, time()]];
            }
        } elseif ($status !== '') {
            $where[] = ['w.notify_status', '=', (int)$status];
        }
        
        // 客户姓名搜索
        if (!empty($this->params['customer_name'])) {
            $where[] = ['u.nickname', 'like', '%' . $this->params['customer_name'] . '%'];
        }
        
        // 日期范围搜索
        if (!empty($this->params['start_date']) && !empty($this->params['end_date'])) {
            $where[] = ['w.schedule_date', 'between', [$this->params['start_date'], $this->params['end_date']]];
        }
        
        return $where;
    }

    /**
     * @notes 列表
     * @return array
     */
    public function lists(): array
    {
        // 创建搜索条件
        $where = $this->createSearchWhere();
        
        $lists = Waitlist::alias('w')
            ->leftJoin('user u', 'w.user_id = u.id')
            ->leftJoin('staff s', 'w.staff_id = s.id')
            ->leftJoin('service_package sp', 'w.package_id = sp.id')
            ->field('w.*, u.nickname as customer_name, u.mobile as customer_phone, s.name as staff_name, sp.name as service_name')
            ->where($where)
            ->order('w.create_time', 'desc')
            ->limit($this->limitOffset, $this->limitLength)
            ->select()
            ->toArray();

        foreach ($lists as &$item) {
            $item = $this->formatWaitlist($item);
        }
        
        return $lists;
    }

    /**
     * @notes 总数
     * @return int
     */
    public function count(): int
    {
        // 创建搜索条件
        $where = $this->createSearchWhere();
        
        $query = Waitlist::alias('w');
        
        // 如果有客户姓名搜索，需要关联用户表
        if (!empty($this->params['customer_name'])) {
            $query->leftJoin('user u', 'w.user_id = u.id');
        }
        
        return $query->where($where)->count();
    }

    /**
     * @notes 格式化候补数据
     * @param array $item
     * @return array
     */
    private function formatWaitlist(array $item): array
    {
        $item = array_replace($item, Waitlist::progress($item));
        // 基本格式化 - 转换为整数
        $item['create_time'] = $this->formatTimeValue($item['create_time'] ?? null);
        $item['notify_time'] = $this->formatTimeValue($item['notify_time'] ?? null);
        $item['expire_time'] = $this->formatTimeValue($item['expire_time'] ?? null);
        $item['notify_status_desc'] = $item['stage_text'];

        return $item;
    }

    /**
     * @notes 格式化时间值（兼容时间戳与字符串时间）
     * @param mixed $value
     * @return string
     */
    private function formatTimeValue($value): string
    {
        if ($value === null || $value === '' || $value === '0000-00-00 00:00:00') {
            return '';
        }

        if (is_numeric($value)) {
            $timestamp = (int) $value;
            return $timestamp > 0 ? date('Y-m-d H:i:s', $timestamp) : '';
        }

        return (string) $value;
    }

    /**
     * @notes 获取统计
     * @return array
     */
    public function countExtend(): array
    {
        return \app\adminapi\logic\schedule\WaitlistLogic::statistics(['staff_id' => $this->getStaffScopeId()]);
    }

    /**
     * @notes 扩展字段
     * @return array
     */
    public function extend(): array
    {
        return $this->countExtend();
    }
}
