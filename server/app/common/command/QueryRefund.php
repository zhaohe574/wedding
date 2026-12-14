<?php
// +----------------------------------------------------------------------
// | likeadmin快速开发前后端分离管理后台（PHP版）
// +----------------------------------------------------------------------

namespace app\common\command;

use app\common\enum\CrontabEnum;
use app\common\enum\user\UserTerminalEnum;
use app\common\model\order\Payment;
use app\common\model\order\Refund;
use app\common\model\order\RefundItem;
use app\common\service\OrderRefundService;
use app\common\service\pay\WeChatPayService;
use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\facade\Log;

class QueryRefund extends Command
{
    protected function configure()
    {
        $this->setName('query_refund')
            ->setDescription('订单退款状态处理');
    }

    protected function execute(Input $input, Output $output)
    {
        $totalFailed = 0;
        $errors = [];

        // 阶段 1：执行已审核预约退款（逐笔隔离，单笔失败不阻断其余退款）
        try {
            $approved = Refund::where('refund_status', Refund::STATUS_APPROVED)->limit(100)->select();
            $queue = $approved->all();
            if (RefundItem::isTableReady()) {
                $pendingIds = OrderRefundService::pendingWechatRefundIds();
                if ($pendingIds) {
                    $queue = array_merge($queue, Refund::whereIn('id', $pendingIds)->select()->all());
                }
            }
            foreach ($queue as $refund) {
                try {
                    $execResult = OrderRefundService::executeApprovedRefund($refund);
                    $success = (bool)($execResult[0] ?? false);
                    $message = (string)($execResult[1] ?? '');
                    $notifyCompleted = (bool)($execResult[2] ?? false);
                    $notifyFailed = (bool)($execResult[3] ?? false);
                    if (!$success) {
                        $totalFailed++;
                        if ($message !== '') {
                            Log::warning('定时执行已审核退款失败 refund_id=' . (int)$refund->id . ' message=' . $message);
                        }
                        if (count($errors) < 3 && $message !== '') {
                            $errors[] = '退款 ' . (int)$refund->id . '：' . $message;
                        }
                    }
                    try {
                        OrderRefundService::dispatchRefundNotifications((int)$refund->id, $notifyCompleted, $notifyFailed);
                    } catch (\Throwable $notifyErr) {
                        Log::error('定时退款通知发送失败 refund_id=' . (int)$refund->id . ' error=' . $notifyErr->getMessage());
                    }
                } catch (\Throwable $e) {
                    $totalFailed++;
                    Log::error('定时执行已审核退款异常 refund_id=' . (int)$refund->id . ' error=' . $e->getMessage());
                    if (count($errors) < 3) {
                        $errors[] = '退款 ' . (int)$refund->id . '：' . $e->getMessage();
                    }
                }
            }
        } catch (\Throwable $e) {
            $totalFailed++;
            Log::error('定时执行已审核退款阶段失败：' . $e->getMessage());
            if (count($errors) < 3) {
                $errors[] = '已审核退款阶段：' . $e->getMessage();
            }
        }

        // 阶段 2：抽成补偿退款
        try {
            \app\common\service\StaffSettlementRepayService::processCompensationRefunds();
        } catch (\Throwable $e) {
            $totalFailed++;
            Log::error('定时抽成补偿退款阶段失败：' . $e->getMessage());
            if (count($errors) < 3) {
                $errors[] = '抽成补偿退款阶段：' . $e->getMessage();
            }
        }

        // 阶段 3：活动报名退款
        try {
            \app\common\service\ActivityRegistrationService::processRefunds();
        } catch (\Throwable $e) {
            $totalFailed++;
            Log::error('定时活动报名退款阶段失败：' . $e->getMessage());
            if (count($errors) < 3) {
                $errors[] = '活动报名退款阶段：' . $e->getMessage();
            }
        }

        // 阶段 4：预约订单微信退款查单
        try {
            $orderRefundResult = $this->handleOrderRefunds();
            $totalFailed += $orderRefundResult['failed'];
            foreach ($orderRefundResult['errors'] as $err) {
                if (count($errors) < 3) {
                    $errors[] = $err;
                }
            }
        } catch (\Throwable $e) {
            $totalFailed++;
            Log::error('定时预约订单退款查单阶段失败：' . $e->getMessage());
            if (count($errors) < 3) {
                $errors[] = '预约退款查单阶段：' . $e->getMessage();
            }
        }

        // 汇总积压数
        $backlog = $this->countBacklog();

        $output->writeln('CRONTAB_META:' . json_encode(['backlog' => $backlog, 'failed' => $totalFailed], JSON_UNESCAPED_UNICODE));

        if ($totalFailed > 0) {
            $output->writeln('退款查询部分失败：' . $totalFailed . ' 项待重试' . ($errors ? '，摘要：' . implode('；', $errors) : ''));
            return CrontabEnum::EXIT_PARTIAL_FAIL;
        }

        return CrontabEnum::EXIT_OK;
    }


    /**
     * @notes 查询预约订单微信退款结果（逐笔隔离，单笔失败不中断循环）
     * @return array ['failed' => int, 'errors' => string[]]
     */
    protected function handleOrderRefunds(): array
    {
        $failed = 0;
        $errors = [];

        if (!RefundItem::isTableReady()) {
            return ['failed' => 0, 'errors' => []];
        }

        $refundItems = RefundItem::alias('ri')
            ->join('refund r', 'r.id = ri.refund_id')
            ->join('payment p', 'p.id = ri.payment_id')
            ->join('order o', 'o.id = ri.order_id')
            ->field([
                'ri.id' => 'refund_item_id',
                'ri.out_refund_no',
                'ri.pay_terminal',
                'p.pay_way',
                'o.source',
            ])
            ->where('ri.refund_status', RefundItem::STATUS_PROCESSING)
            ->where('ri.pay_way', Payment::WAY_WECHAT)
            ->select()
            ->toArray();

        foreach ($refundItems as $item) {
            try {
                $terminal = (int)($item['pay_terminal'] ?? 0) > 0 ? (int)$item['pay_terminal'] : UserTerminalEnum::WECHAT_MMP;
                $result = (new WeChatPayService($terminal))
                    ->queryRefund((string)$item['out_refund_no']);
                $result['refund_status'] = $result['status'] ?? '';
                OrderRefundService::handleWechatRefundCallback($result);
            } catch (\Throwable $e) {
                $failed++;
                $msg = 'refund_item_id=' . (int)($item['refund_item_id'] ?? 0)
                    . ' out_refund_no=' . (string)($item['out_refund_no'] ?? '')
                    . ' error=' . $e->getMessage();
                Log::error('预约订单退款查询失败：' . $msg);
                try {
                    OrderRefundService::flagUnverifiedDispatch((int)$item['refund_item_id'], (string)$item['out_refund_no']);
                } catch (\Throwable $flagError) {
                    Log::error('标记退款待核对失败：' . $flagError->getMessage());
                }
                if (count($errors) < 3) {
                    $errors[] = $msg;
                }
            }
        }

        return ['failed' => $failed, 'errors' => $errors];
    }


    /**
     * @notes 统计待处理退款积压数（表未就绪时安全返回 0）
     * @return int
     */
    protected function countBacklog(): int
    {
        $backlog = 0;

        try {
            $backlog += (int)Refund::where('refund_status', Refund::STATUS_APPROVED)->count();
        } catch (\Throwable $e) {
            Log::error('统计已审核退款积压失败：' . $e->getMessage());
        }

        if (RefundItem::isTableReady()) {
            try {
                $backlog += (int)RefundItem::where('refund_status', RefundItem::STATUS_PROCESSING)->count();
            } catch (\Throwable $e) {
                Log::error('统计处理中退款子项积压失败：' . $e->getMessage());
            }
        }

        return $backlog;
    }
}
