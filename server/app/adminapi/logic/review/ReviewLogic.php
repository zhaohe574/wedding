<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 评价管理逻辑层
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\adminapi\logic\review;

use app\common\logic\BaseLogic;
use app\common\model\review\Review;
use app\common\model\review\ReviewReply;
use app\common\model\review\ReviewTag;
use app\common\model\review\StaffReviewStats;
use app\common\service\OrderNotificationService;
use think\facade\Db;

/**
 * 评价管理逻辑层
 * Class ReviewLogic
 * @package app\adminapi\logic\review
 */
class ReviewLogic extends BaseLogic
{
    /**
     * @notes 评价详情
     * @param int $id
     * @return array
     */
    public static function detail(int $id): array
    {
        $review = Review::with(['user', 'staff', 'order', 'orderItem', 'tags', 'replies'])
            ->find($id);
        
        if (!$review) {
            return [];
        }

        $data = $review->toArray();
        $data['status_text'] = Review::getStatusDesc($data['status']);
        $data['review_type_text'] = Review::getTypeDesc($data['review_type']);
        $data['score_level'] = Review::getScoreLevel($data['score']);
        $data['tags'] = self::buildDisplayTags($data);
        
        return $data;
    }

    /**
     * @notes 审核评价
     * @param array $params
     * @return bool
     */
    public static function audit(array $params): bool
    {
        $reviewId = (int)($params['id'] ?? 0);
        $approved = (int)($params['status'] ?? 0) === Review::STATUS_APPROVED;

        try {
            $review = Review::find($params['id']);
            if (!$review) {
                self::setError('评价不存在');
                return false;
            }

            if ($review->status != Review::STATUS_PENDING) {
                self::setError('该评价已审核');
                return false;
            }

            Db::startTrans();
            try {
                // 锁定关联订单，确保同一订单服务项并发审核通过时，严格按后端确认顺序仅授予唯一主评分
                $orderId = (int)$review->order_id;
                if ($orderId > 0) {
                    \app\common\model\order\Order::where('id', $orderId)->lock(true)->find();
                }
                $review = Review::where('id', $reviewId)->lock(true)->find();
                if (!$review || (int)$review->status !== Review::STATUS_PENDING) {
                    Db::rollback();
                    self::setError('该评价已审核');
                    return false;
                }

                $updateData = [
                    'status' => $params['status'],
                    'admin_id' => $params['admin_id'],
                    'audit_time' => time(),
                ];

                if ($params['status'] == Review::STATUS_REJECTED) {
                    $updateData['reject_reason'] = $params['reject_reason'] ?? '';
                    $updateData['is_primary'] = 0;
                    $updateData['primary_item_key'] = null;
                } elseif ($params['status'] == Review::STATUS_APPROVED) {
                    $primaryKey = $orderId . ':' . (int)$review->order_item_id;
                    $hasPrimary = Review::where('order_id', $orderId)
                        ->where('order_item_id', (int)$review->order_item_id)
                        ->where('status', Review::STATUS_APPROVED)
                        ->where('is_primary', 1)
                        ->where('id', '<>', $reviewId)
                        ->lock(true)
                        ->count() > 0;
                    if ($hasPrimary) {
                        $updateData['is_primary'] = 0;
                        $updateData['primary_item_key'] = null;
                    } else {
                        $updateData['is_primary'] = 1;
                        $updateData['primary_item_key'] = $primaryKey;
                    }
                }

                $review->save($updateData);

                // 如果审核通过，更新人员统计（仅主评分计入统计权重）
                if ($params['status'] == Review::STATUS_APPROVED) {
                    StaffReviewStats::recalculate((int)$review->staff_id);
                }

                Db::commit();

                OrderNotificationService::notifyUserOnReviewAudited($reviewId);
                if ($approved) {
                    OrderNotificationService::notifyStaffOnNewReview($reviewId);
                }
                return true;
            } catch (\Exception $e) {
                Db::rollback();
                throw $e;
            }
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 批量审核
     * @param array $params
     * @return bool
     */
    public static function batchAudit(array $params): bool
    {
        $auditedReviewIds = [];
        $approved = (int)($params['status'] ?? 0) === Review::STATUS_APPROVED;

        try {
            Db::startTrans();
            try {
                $staffIds = [];
                foreach ($params['ids'] as $id) {
                    $lookup = Review::find($id);
                    if (!$lookup) {
                        continue;
                    }
                    if ((int)$lookup->order_id > 0) {
                        \app\common\model\order\Order::where('id', (int)$lookup->order_id)->lock(true)->find();
                    }
                    $review = Review::where('id', (int)$id)->lock(true)->find();
                    if ($review && (int)$review->status === Review::STATUS_PENDING) {
                        $saveData = [
                            'status' => $params['status'],
                            'admin_id' => $params['admin_id'],
                            'audit_time' => time(),
                            'reject_reason' => $params['reject_reason'] ?? '',
                        ];
                        if ((int)$params['status'] === Review::STATUS_APPROVED) {
                            $hasPrimary = Review::where('order_id', (int)$review->order_id)
                                ->where('order_item_id', (int)$review->order_item_id)
                                ->where('status', Review::STATUS_APPROVED)
                                ->where('is_primary', 1)
                                ->where('id', '<>', (int)$review->id)
                                ->lock(true)
                                ->count() > 0;
                            $saveData['is_primary'] = $hasPrimary ? 0 : 1;
                            $saveData['primary_item_key'] = $hasPrimary ? null : ((int)$review->order_id . ':' . (int)$review->order_item_id);
                        } else {
                            $saveData['is_primary'] = 0;
                            $saveData['primary_item_key'] = null;
                        }
                        $review->save($saveData);
                        $auditedReviewIds[] = (int)$review->id;
                        if ($params['status'] == Review::STATUS_APPROVED) {
                            $staffIds[] = (int)$review->staff_id;
                        }
                    }
                }

                // 更新相关人员统计
                $staffIds = array_unique($staffIds);
                foreach ($staffIds as $staffId) {
                    StaffReviewStats::recalculate($staffId);
                }

                Db::commit();

                foreach ($auditedReviewIds as $reviewId) {
                    OrderNotificationService::notifyUserOnReviewAudited($reviewId);
                    if ($approved) {
                        OrderNotificationService::notifyStaffOnNewReview($reviewId);
                    }
                }
                return true;
            } catch (\Exception $e) {
                Db::rollback();
                throw $e;
            }
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 置顶/取消置顶
     * @param int $id
     * @return bool
     */
    public static function toggleTop(int $id): bool
    {
        try {
            $review = Review::find($id);
            if (!$review) {
                self::setError('评价不存在');
                return false;
            }

            $review->save([
                'is_top' => $review->is_top ? 0 : 1,
                'top_time' => $review->is_top ? 0 : time(),
            ]);

            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 显示/隐藏评价
     * @param int $id
     * @return bool
     */
    public static function toggleShow(int $id): bool
    {
        try {
            $review = Review::find($id);
            if (!$review) {
                self::setError('评价不存在');
                return false;
            }

            $review->save([
                'is_show' => $review->is_show ? 0 : 1,
            ]);

            // 更新人员统计
            StaffReviewStats::recalculate($review->staff_id);

            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 删除评价
     * @param int $id
     * @return bool
     */
    public static function delete(int $id): bool
    {
        try {
            $review = Review::find($id);
            if (!$review) {
                self::setError('评价不存在');
                return false;
            }

            $staffId = $review->staff_id;
            $review->delete();

            // 更新人员统计
            StaffReviewStats::recalculate($staffId);

            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 商家回复
     * @param array $params
     * @return bool
     */
    public static function reply(array $params): bool
    {
        try {
            $review = Review::find($params['id']);
            if (!$review) {
                self::setError('评价不存在');
                return false;
            }

            ReviewReply::createReply([
                'review_id' => $params['id'],
                'admin_id' => $params['admin_id'],
                'reply_type' => ReviewReply::TYPE_MERCHANT,
                'content' => $params['content'],
                'status' => ReviewReply::STATUS_APPROVED,
            ]);

            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 评价统计
     * @param array $params
     * @return array
     */
    public static function statistics(array $params): array
    {
        $where = [];
        if (!empty($params['start_date']) && !empty($params['end_date'])) {
            $where[] = ['create_time', '>=', strtotime($params['start_date'])];
            $where[] = ['create_time', '<=', strtotime($params['end_date'] . ' 23:59:59')];
        }

        // 总评价数
        $totalCount = Review::where($where)->count();

        // 待审核数
        $pendingCount = Review::where($where)
            ->where('status', Review::STATUS_PENDING)
            ->count();

        // 已通过数
        $approvedCount = Review::where($where)
            ->where('status', Review::STATUS_APPROVED)
            ->count();

        // 好评数
        $goodCount = Review::where($where)
            ->where('status', Review::STATUS_APPROVED)
            ->where('score', '>=', 4)
            ->count();

        // 中评数
        $mediumCount = Review::where($where)
            ->where('status', Review::STATUS_APPROVED)
            ->where('score', '>=', 3)
            ->where('score', '<', 4)
            ->count();

        // 差评数
        $badCount = Review::where($where)
            ->where('status', Review::STATUS_APPROVED)
            ->where('score', '<', 3)
            ->count();

        // 有图评价数
        $imageCount = Review::where($where)
            ->where('status', Review::STATUS_APPROVED)
            ->where('images', '<>', '')
            ->where('images', '<>', '[]')
            ->count();

        // 有视频评价数
        $videoCount = Review::where($where)
            ->where('status', Review::STATUS_APPROVED)
            ->where('video', '<>', '')
            ->count();

        // 平均分
        $avgScore = Review::where($where)
            ->where('status', Review::STATUS_APPROVED)
            ->avg('score') ?? 0;

        // 好评率
        $goodRate = $approvedCount > 0 ? round($goodCount / $approvedCount * 100, 2) : 0;

        return [
            'total_count' => $totalCount,
            'pending_count' => $pendingCount,
            'approved_count' => $approvedCount,
            'good_count' => $goodCount,
            'medium_count' => $mediumCount,
            'bad_count' => $badCount,
            'image_count' => $imageCount,
            'video_count' => $videoCount,
            'avg_score' => round($avgScore, 2),
            'good_rate' => $goodRate,
        ];
    }

    /**
     * @notes 人员评价排行
     * @param array $params
     * @return array
     */
    public static function staffRanking(array $params): array
    {
        $limit = $params['limit'] ?? 10;
        $orderBy = $params['order_by'] ?? 'avg_score';

        return StaffReviewStats::with(['staff'])
            ->where('total_count', '>', 0)
            ->order($orderBy, 'desc')
            ->limit($limit)
            ->select()
            ->toArray();
    }

    /**
     * @notes 评分分布统计
     * @param array $params
     * @return array
     */
    public static function scoreDistribution(array $params): array
    {
        $where = [['status', '=', Review::STATUS_APPROVED]];
        if (!empty($params['staff_id'])) {
            $where[] = ['staff_id', '=', $params['staff_id']];
        }

        $distribution = [];
        for ($i = 1; $i <= 5; $i++) {
            $count = Review::where($where)
                ->whereRaw('ROUND(score) = ' . $i)
                ->count();
            $distribution[] = [
                'score' => $i,
                'count' => $count,
                'label' => $i . '星',
            ];
        }

        return $distribution;
    }

    /**
     * @notes 热门标签统计
     * @param array $params
     * @return array
     */
    public static function hotTags(array $params): array
    {
        $limit = $params['limit'] ?? 20;

        return ReviewTag::where('status', 1)
            ->order('use_count', 'desc')
            ->limit($limit)
            ->select()
            ->toArray();
    }

    /**
     * @notes 构建前端展示标签
     */
    private static function buildDisplayTags(array $review): array
    {
        $tags = [];
        foreach (($review['tags'] ?? []) as $tag) {
            if (!empty($tag['name'])) {
                $tags[] = $tag;
            }
        }

        $customTags = $review['custom_tags'] ?? [];
        if (is_string($customTags)) {
            $decoded = json_decode($customTags, true);
            $customTags = is_array($decoded) ? $decoded : [];
        }

        foreach ($customTags as $index => $name) {
            $name = trim((string)$name);
            if ($name === '') {
                continue;
            }
            $tags[] = [
                'id' => 'custom_' . $index,
                'name' => $name,
                'is_custom' => 1,
            ];
        }

        return $tags;
    }
}
