<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 结算批次列表
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\adminapi\lists\financial;

use app\adminapi\lists\BaseAdminDataLists;
use app\common\model\financial\SettlementBatch;
use app\common\model\financial\StaffSettlement;
use app\common\lists\ListsSearchInterface;

/**
 * 结算批次列表
 * Class SettlementBatchLists
 * @package app\adminapi\lists\financial
 */
class SettlementBatchLists extends BaseAdminDataLists implements ListsSearchInterface
{
    /**
     * @notes 搜索条件
     */
    public function setSearch(): array
    {
        return [
            '=' => ['status'],
            '%like%' => ['batch_sn', 'batch_name'],
        ];
    }

    /**
     * @notes 列表
     */
    public function lists(): array
    {
        $list = SettlementBatch::where($this->searchWhere)
            ->order('id', 'desc')
            ->limit($this->limitOffset, $this->limitLength)
            ->select()
            ->toArray();

        // 批量一次查询各批次明细分状态数量，避免逐行 N+1
        $countMap = [];
        if (!empty($list)) {
            $batchIds = array_values(array_filter(array_unique(array_column($list, 'id'))));
            if (!empty($batchIds)) {
                $stats = StaffSettlement::whereIn('batch_id', $batchIds)
                    ->field([
                        'batch_id',
                        'SUM(CASE WHEN status = ' . StaffSettlement::STATUS_SETTLED . ' THEN 1 ELSE 0 END) as settled_count',
                        'SUM(CASE WHEN status = ' . StaffSettlement::STATUS_TRANSFER_PROCESSING . ' THEN 1 ELSE 0 END) as processing_count',
                        'SUM(CASE WHEN status = ' . StaffSettlement::STATUS_PENDING . ' THEN 1 ELSE 0 END) as pending_count',
                        'SUM(CASE WHEN status = ' . StaffSettlement::STATUS_FAILED . ' THEN 1 ELSE 0 END) as failed_count',
                    ])
                    ->group('batch_id')
                    ->select()
                    ->toArray();
                foreach ($stats as $row) {
                    $countMap[(int)$row['batch_id']] = [
                        'settled_count' => (int)($row['settled_count'] ?? 0),
                        'processing_count' => (int)($row['processing_count'] ?? 0),
                        'pending_count' => (int)($row['pending_count'] ?? 0),
                        'failed_count' => (int)($row['failed_count'] ?? 0),
                    ];
                }
            }
        }

        foreach ($list as &$item) {
            $item['status_text'] = SettlementBatch::getStatusDesc($item['status']);
            $counts = $countMap[(int)($item['id'] ?? 0)] ?? [
                'settled_count' => 0,
                'processing_count' => 0,
                'pending_count' => 0,
                'failed_count' => 0,
            ];
            $item['settled_count'] = $counts['settled_count'];
            $item['processing_count'] = $counts['processing_count'];
            $item['pending_count'] = $counts['pending_count'];
            $item['failed_count'] = $counts['failed_count'];
        }
        
        return $list;
    }

    /**
     * @notes 总数
     */
    public function count(): int
    {
        return SettlementBatch::where($this->searchWhere)->count();
    }
}
