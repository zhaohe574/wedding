<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\model\auth\Admin;
use app\common\model\order\Order;
use app\common\model\order\Payment;
use app\common\model\staff\Staff;
use app\common\model\user\User;
use think\facade\Cache;
use think\facade\Db;

/** 本人录单边界，所有工作身份与金额均由服务端确定。 */
class StaffManualOrderService
{
    public static function identity(int $userId, bool $lock = false): Staff
    {
        $user = User::where('id', $userId)->where('is_disable', 0)->lock($lock)->find();
        $admin = Admin::where('user_id', $userId)->where('disable', 0)->lock($lock)->find();
        $staff = $admin ? Staff::where('user_id', $userId)->where('admin_id', (int)$admin->id)
            ->where('status', 1)->lock($lock)->find() : null;
        if (!$user || !$staff) throw new \RuntimeException('工作身份已失效，请联系管理员');
        return $staff;
    }

    public static function customers(int $userId, string $mobile): array
    {
        $staff = self::identity($userId);
        $rows = \app\adminapi\logic\order\OrderCustomerLogic::options($mobile, (int)$staff->admin_id);
        return array_map(static function ($row) use ($userId, $staff) {
            $token = bin2hex(random_bytes(24));
            Cache::set('staff_customer:' . hash('sha256', $token), [
                'operator' => $userId, 'staff_id' => (int)$staff->id, 'customer_id' => (int)$row['id'],
            ], 1800);
            return ['selection_token' => $token, 'nickname' => $row['nickname'],
                'mobile' => substr((string)$row['mobile'], 0, 3) . '****' . substr((string)$row['mobile'], -4)];
        }, $rows);
    }

    private static function parameters(Staff $staff, array $input): array
    {
        $params = array_intersect_key($input, array_flip([
            'service_date', 'service_address', 'province_code', 'province_name', 'city_code', 'city_name',
            'district_code', 'district_name', 'contact_name', 'contact_mobile', 'admin_remark',
            'main_package_id', 'addon_ids', 'payment_entry_mode', 'bind_mode',
        ]));
        $params['main_staff_id'] = (int)$staff->id;
        $params['admin_id'] = (int)$staff->admin_id;
        $params['discount_amount'] = 0;

        // 服务人员仅能录入本人服务：忽略并清除任何外部伪造的协作人员参数（与 main_staff_id / discount_amount 同口径白名单过滤）
        foreach (['butler_staff_id', 'butler_package_id', 'butler_needed', 'director_staff_id', 'director_package_id', 'director_needed'] as $collaboratorKey) {
            unset($params[$collaboratorKey]);
        }

        // 客户绑定与收款方式解耦：有客户凭据/绑定线上用户时可预览线上或线下凭证两种录入方式
        $hasToken = trim((string)($input['selection_token'] ?? '')) !== '';
        $rawBindMode = trim((string)($input['bind_mode'] ?? ''));
        $rawPayMode = trim((string)($input['payment_entry_mode'] ?? ''));
        $isOnlineUser = $hasToken || $rawBindMode === 'user';
        $params['bind_mode'] = $isOnlineUser ? 'user' : 'temp';
        if ($isOnlineUser) {
            $params['payment_entry_mode'] = in_array($rawPayMode, [
                OrderCreationService::PAYMENT_ENTRY_MODE_ONLINE_PENDING,
                OrderCreationService::PAYMENT_ENTRY_MODE_OFFLINE_VOUCHER,
            ], true) ? $rawPayMode : OrderCreationService::PAYMENT_ENTRY_MODE_ONLINE_PENDING;
        } else {
            $params['payment_entry_mode'] = OrderCreationService::PAYMENT_ENTRY_MODE_OFFLINE_VOUCHER;
        }
        $date = (string)($params['service_date'] ?? '');
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date || $date < date('Y-m-d')) {
            throw new \InvalidArgumentException('请选择有效的未来服务日期');
        }
        return $params;
    }

    public static function options(int $userId, array $input): array
    {
        $staff = self::identity($userId);
        $params = self::parameters($staff, $input);
        return ['staff_id' => (int)$staff->id, 'staff_name' => (string)$staff->name,
            'packages' => ManualOrderService::getOfflineMainPackages($params),
            'addons' => BookingFlowService::getStaffBookingAddons((int)$staff->id, (int)($params['main_package_id'] ?? 0))];
    }

    private static function quote(array $params): array
    {
        $selection = OrderCreationService::buildSelection($params, [
            'source' => Order::SOURCE_STAFF,
            'user_id' => (int)($params['user_id'] ?? 0),
            'allow_collaborators' => false,
            'check_package_booking' => true,
        ]);
        $entryMode = trim((string)($params['payment_entry_mode'] ?? ''));
        if ($entryMode === '') {
            $entryMode = OrderCreationService::PAYMENT_ENTRY_MODE_ONLINE_PENDING;
        }

        return OrderCreationService::buildQuote($selection, 0.0, $entryMode, Order::SOURCE_STAFF);
    }

    public static function preview(int $userId, array $input): array
    {
        return self::quote(self::parameters(self::identity($userId), $input));
    }

    public static function submitKey(int $userId, string $key): string
    {
        if (!preg_match('/^[a-zA-Z0-9_-]{16,80}$/', $key)) throw new \InvalidArgumentException('提交标识无效，请重新进入录单页面');
        return hash('sha256', $userId . ':' . $key);
    }

    public static function create(int $userId, array $input): array
    {
        $rawPayMode = trim((string)($input['payment_entry_mode'] ?? ''));
        $staff = self::identity($userId, true);
        self::submitKey($userId, (string)($input['submit_key'] ?? ''));
        $params = self::parameters($staff, $input);
        foreach (['contact_name' => 50, 'service_address' => 255, 'admin_remark' => 500] as $field => $limit) {
            $params[$field] = trim((string)($params[$field] ?? ''));
            if (($field !== 'admin_remark' && $params[$field] === '') || mb_strlen($params[$field]) > $limit) {
                throw new \InvalidArgumentException('请检查联系人、详细地址和备注长度');
            }
        }
        if (!preg_match('/^1[3-9]\d{9}$/', (string)($params['contact_mobile'] ?? ''))) throw new \InvalidArgumentException('请填写有效联系电话');
        $token = trim((string)($input['selection_token'] ?? ''));
        $params['bind_mode'] = 'temp';
        $params['user_id'] = 0;
        if ($token !== '') {
            $selection = Cache::get('staff_customer:' . hash('sha256', $token));
            if (!$selection || (int)$selection['operator'] !== $userId || (int)$selection['staff_id'] !== (int)$staff->id) {
                throw new \RuntimeException('客户选择已过期，请重新查询并选择');
            }
            $customer = User::where('id', $selection['customer_id'])->where('is_disable', 0)->find();
            if (!$customer) throw new \RuntimeException('客户账号不可用，请重新选择');
            $params['user_id'] = (int)$customer->id;
            $params['bind_mode'] = 'user';
        }

        $hasReceipt = !empty($input['receipt']) && is_array($input['receipt']);
        if ((int)$params['user_id'] > 0) {
            $params['bind_mode'] = 'user';
            if ($rawPayMode === OrderCreationService::PAYMENT_ENTRY_MODE_OFFLINE_VOUCHER) {
                $params['payment_entry_mode'] = OrderCreationService::PAYMENT_ENTRY_MODE_OFFLINE_VOUCHER;
            } else {
                if ($hasReceipt) {
                    throw new \InvalidArgumentException('待线上支付模式不支持同时提交线下收款凭证');
                }
                $params['payment_entry_mode'] = OrderCreationService::PAYMENT_ENTRY_MODE_ONLINE_PENDING;
            }
        } else {
            if ($rawPayMode !== '' && $rawPayMode !== OrderCreationService::PAYMENT_ENTRY_MODE_OFFLINE_VOUCHER) {
                throw new \InvalidArgumentException('临时客户订单仅支持线下凭证模式，建单后请上传凭证并等待后台审核');
            }
            $params['bind_mode'] = 'temp';
            $params['payment_entry_mode'] = OrderCreationService::PAYMENT_ENTRY_MODE_OFFLINE_VOUCHER;
        }

        $result = OrderCreationService::createNormalOrder($params, [
            'source' => Order::SOURCE_STAFF,
            'user_id' => (int)$params['user_id'],
            'creator_user_id' => $userId,
            'admin_id' => (int)$staff->admin_id,
            'allow_collaborators' => false,
            'discount_amount' => 0.0,
            'verify_quote_hash' => (string)($input['quote_hash'] ?? ''),
            'submit_key' => (string)($input['submit_key'] ?? ''),
            'submit_hash_salt' => [$input['selection_token'] ?? ''],
            'receipt' => $hasReceipt ? $input['receipt'] : null,
            'staff_model' => $staff,
        ]);

        if (!empty($result['quote_changed'])) {
            return ['quote_changed' => true, 'quote' => $result['quote'] ?? null];
        }

        $order = Order::where('id', (int)$result['order_id'])->find();
        return $order ? self::result($order) : $result;
    }

    public static function createCommercial(int $userId, array $input): array
    {
        $rawPayMode = trim((string)($input['commercial_pay_mode'] ?? 'pending'));
        if ($rawPayMode !== '' && $rawPayMode !== 'pending') {
            throw new \InvalidArgumentException('商单录入仅支持登记为待收款，不能直接建立已收款订单');
        }

        $serviceDate = trim((string)($input['service_date'] ?? ''));
        $parsedDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $serviceDate);
        if (!$parsedDate || $parsedDate->format('Y-m-d') !== $serviceDate || $serviceDate < date('Y-m-d')) {
            throw new \InvalidArgumentException('请选择有效的未来服务日期');
        }

        $staff = self::identity($userId);
        $key = self::submitKey($userId, (string)($input['submit_key'] ?? ''));

        $params = array_intersect_key($input, array_flip([
            'commercial_title', 'service_date', 'province_code', 'province_name', 'city_code', 'city_name',
            'district_code', 'district_name', 'service_address', 'contact_name', 'contact_mobile',
            'pay_amount', 'admin_remark',
        ]));
        foreach ($params as $field => $value) {
            if (is_string($value)) {
                $params[$field] = trim($value);
            }
        }
        if (mb_strlen((string)($params['service_address'] ?? '')) > 255) {
            throw new \InvalidArgumentException('服务地址最多255个字符');
        }
        if (mb_strlen((string)($params['admin_remark'] ?? '')) > 500) {
            throw new \InvalidArgumentException('备注最多500个字符');
        }
        $params['staff_id'] = (int)$staff->id;
        $params['main_staff_id'] = (int)$staff->id;
        $params['commercial_pay_mode'] = 'pending';
        $params['pay_amount'] = round((float)($input['pay_amount'] ?? 0), 2);

        $hash = hash('sha256', json_encode([$params, $input['receipt'] ?? null], JSON_THROW_ON_ERROR));
        $lockKey = 'commercial_schedule:' . (int)$staff->id . ':' . $serviceDate;
        $lockToken = RedisLockService::acquire($lockKey, 10);
        try {
            return Db::transaction(static function () use ($userId, $input, $params, $key, $hash) {
                $lockedStaff = self::identity($userId, true);
                $existing = Order::where('staff_submit_key', $key)->lock(true)->find();
                if ($existing) {
                    if (!hash_equals((string)$existing->staff_submit_hash, $hash)) {
                        throw new \RuntimeException('该提交已完成，不能使用同一标识更改订单');
                    }
                    return self::result($existing);
                }

                $result = ManualOrderService::createCommercial(
                    $params,
                    (int)$lockedStaff->admin_id,
                    Order::SOURCE_STAFF,
                    $userId,
                    false
                );
                $order = Order::where('id', (int)$result['order_id'])->lock(true)->find();
                $order->save(['staff_submit_key' => $key, 'staff_submit_hash' => $hash]);
                if (!empty($input['receipt'])) {
                    OrderReceiptService::submitLocked(
                        $order,
                        array_merge((array)$input['receipt'], [
                            'pay_type' => Payment::TYPE_FULL,
                            'submit_key' => (string)($input['submit_key'] ?? ''),
                        ]),
                        OrderReceiptService::SUBMIT_ROLE_STAFF,
                        $userId,
                        (int)$lockedStaff->admin_id,
                        (int)$lockedStaff->id
                    );
                }
                return self::result($order);
            });
        } finally {
            if ($lockToken !== false && $lockToken !== '') {
                RedisLockService::release($lockKey, (string)$lockToken);
            }
        }
    }

    public static function bindUser(int $userId, array $input): array
    {
        $staff = self::identity($userId);
        $orderId = (int)($input['order_id'] ?? $input['id'] ?? 0);
        if ($orderId <= 0) {
            throw new \InvalidArgumentException('订单参数无效');
        }
        if (!Order::isWholeOrderOwnedByStaff($orderId, (int)$staff->id)) {
            throw new \RuntimeException('只能为本人完整负责的订单绑定线上用户');
        }

        $token = trim((string)($input['selection_token'] ?? ''));
        if ($token === '') {
            throw new \InvalidArgumentException('请先查询并选择要绑定的线上用户');
        }
        $selection = Cache::get('staff_customer:' . hash('sha256', $token));
        if (!$selection || (int)$selection['operator'] !== $userId || (int)$selection['staff_id'] !== (int)$staff->id) {
            throw new \RuntimeException('客户选择已过期，请重新查询并选择');
        }

        return ManualOrderService::bindTempOrderToUser(
            $orderId,
            (int)$selection['customer_id'],
            \app\common\model\order\OrderLog::OPERATOR_USER,
            $userId,
            !empty($input['sync_contact']),
            !empty($input['switch_to_online_pay'])
        );
    }

    private static function result(Order $order): array
    {
        return ['order_id' => (int)$order->id, 'order_sn' => (string)$order->order_sn,
            'order_status' => (int)$order->order_status,
            'receipt' => OrderReceiptService::history((int)$order->id)[0] ?? null];
    }
}
