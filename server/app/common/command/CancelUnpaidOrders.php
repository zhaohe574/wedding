<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 超时未支付订单自动取消命令
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\command;

use app\common\model\order\Order;
use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\facade\Log;

class CancelUnpaidOrders extends Command
{
    protected function configure()
    {
        $this->setName('cancel_unpaid_orders')
            ->setDescription('超时未支付订单自动取消');
    }

    protected function execute(Input $input, Output $output)
    {
        try {
            if (!Order::isUnpaidAutoCancelEnabled()) {
                $output->writeln('unpaid auto cancel disabled');
                return 0;
            }

            $handled = 0;
            $lastId = 0;
            while (true) {
                $orderIds = Order::where('id', '>', $lastId)
                    ->where('order_status', Order::STATUS_PENDING_PAY)
                    ->where('pay_status', Order::PAY_STATUS_UNPAID)
                    ->whereNotIn('source', [Order::SOURCE_ADMIN, Order::SOURCE_STAFF])
                    ->where('pay_deadline_time', '>', 0)
                    ->where('pay_deadline_time', '<=', time())
                    ->where(function ($query) {
                        $query->where(function ($subQuery) {
                            $subQuery->where('deposit_amount', '>', 0)
                                ->where('deposit_paid', 0);
                        })->whereOr(function ($subQuery) {
                            $subQuery->where('deposit_amount', '<=', 0)
                                ->whereRaw('(pay_amount - IFNULL(paid_amount, 0)) > 0');
                        });
                    })
                    ->where(function ($query) {
                        $query->where('pay_voucher', '=', '')
                            ->whereOr('pay_voucher_status', '<>', Order::VOUCHER_STATUS_PENDING);
                    })
                    ->order('id', 'asc')
                    ->limit(100)
                    ->column('id');

                if (empty($orderIds)) {
                    break;
                }

                $lastId = (int)end($orderIds);
                foreach ($orderIds as $orderId) {
                    [$success, ] = Order::autoHandleExpiredPendingPay((int)$orderId);
                    if ($success) {
                        $handled++;
                    }
                }
            }

            $output->writeln('cancelled orders: ' . $handled);
            return 0;
        } catch (\Throwable $e) {
            Log::write('超时未支付订单自动取消失败：' . $e->getMessage());
            $output->writeln('cancel_unpaid_orders failed: ' . $e->getMessage());
            return 1;
        }
    }
}
