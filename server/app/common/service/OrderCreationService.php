<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\model\order\Order;
use app\common\model\order\OrderItem;
use app\common\model\order\OrderItemAddon;
use app\common\model\order\OrderLog;
use app\common\model\package\PackageBooking;
use app\common\model\schedule\Schedule;
use app\common\model\schedule\Waitlist;
use app\common\model\service\ServicePackage;
use app\common\model\staff\Staff;
use think\facade\Db;
use think\facade\Log;

/**
 * 全端统一建单与核价引擎（C 端小程序 / 服务人员双端 / 管理员后台共用）。
 *
 * 核心不变量：
 * 1. 主服务与协作服务落 la_order_item（TYPE_SERVICE=1 / TYPE_RELATED_STAFF=3）；
 *    附加项统一落 la_order_item_addon，不再写入 TYPE_CUSTOM_OPTION=2；
 * 2. addon_amount 仅统计附加项，不再混入协作服务金额；
 * 3. 客户绑定与收款方式解耦：user_id > 0 可选 online_pending 或 offline_voucher，
 *    临时客户仅 offline_voucher，线上与线下均按平台定金配置统一拆分定金与尾款；
 * 4. 锁档按入口分流：C 端自助单释放 15 分钟临时锁、首笔实收到账锁档；
 *    人工建单（管理员/服务人员）建单即预占 STATUS_RESERVED，首笔实收到账升 STATUS_BOOKED。
 */
class OrderCreationService
{
    public const PAYMENT_ENTRY_MODE_ONLINE_PENDING = 'online_pending';
    public const PAYMENT_ENTRY_MODE_OFFLINE_VOUCHER = 'offline_voucher';

    /**
     * 解析付款录入模式（严格模式用于建单校验，宽松模式用于试算预览）。
     */
    public static function resolvePaymentEntryMode(
        array $params,
        int $userId,
        int $source = Order::SOURCE_ADMIN,
        bool $strict = false
    ): string {
        if ($source === Order::SOURCE_MINIAPP) {
            return self::PAYMENT_ENTRY_MODE_ONLINE_PENDING;
        }

        $requested = trim((string)($params['payment_entry_mode'] ?? ''));
        $bindMode = trim((string)($params['bind_mode'] ?? ''));
        $isTemp = $bindMode === 'temp' || ($userId <= 0 && $bindMode !== 'user');

        if (!$isTemp && $userId > 0) {
            if (
                $strict
                && $requested !== ''
                && !in_array($requested, [
                    self::PAYMENT_ENTRY_MODE_ONLINE_PENDING,
                    self::PAYMENT_ENTRY_MODE_OFFLINE_VOUCHER,
                ], true)
            ) {
                throw new \InvalidArgumentException('已关联用户订单仅支持「待线上支付」或「线下收款凭证」模式');
            }

            return $requested === self::PAYMENT_ENTRY_MODE_OFFLINE_VOUCHER
                ? self::PAYMENT_ENTRY_MODE_OFFLINE_VOUCHER
                : self::PAYMENT_ENTRY_MODE_ONLINE_PENDING;
        }

        if ($strict && $requested !== '' && $requested !== self::PAYMENT_ENTRY_MODE_OFFLINE_VOUCHER) {
            throw new \InvalidArgumentException('临时客户订单仅支持线下收款凭证模式，建单后请提交收款凭证审核');
        }

        return self::PAYMENT_ENTRY_MODE_OFFLINE_VOUCHER;
    }

    public static function getPaymentEntryModeDesc(string $entryMode): string
    {
        return match ($entryMode) {
            self::PAYMENT_ENTRY_MODE_ONLINE_PENDING => '待线上支付',
            self::PAYMENT_ENTRY_MODE_OFFLINE_VOUCHER => '线下收款（待提审凭证）',
            default => '待支付',
        };
    }

    public static function resolveRegionContext(array $params): array
    {
        return PackageRegionPriceService::validateEnabledRegion([
            'province_code' => (string)($params['province_code'] ?? ''),
            'province_name' => (string)($params['province_name'] ?? ''),
            'city_code' => (string)($params['city_code'] ?? ''),
            'city_name' => (string)($params['city_name'] ?? ''),
            'district_code' => (string)($params['district_code'] ?? ''),
            'district_name' => (string)($params['district_name'] ?? ''),
        ]);
    }

    /**
     * 统一选品、地区价解析、角色包含规则与档期可用性校验。
     *
     * @param array $params 兼容 C 端（staff_id/package_id/date）与后台（main_staff_id/main_package_id/service_date）参数名
     * @param array $options [source, user_id, allow_collaborators, check_package_booking]
     */
    public static function buildSelection(array $params, array $options = []): array
    {
        $source = (int)($options['source'] ?? Order::SOURCE_ADMIN);
        $userId = (int)($options['user_id'] ?? 0);
        $allowCollaborators = (bool)($options['allow_collaborators'] ?? ($source !== Order::SOURCE_STAFF));
        $checkPackageBooking = (bool)($options['check_package_booking'] ?? true);

        $serviceDate = trim((string)($params['service_date'] ?? $params['date'] ?? ''));
        $mainStaffId = (int)($params['main_staff_id'] ?? $params['staff_id'] ?? 0);
        $mainPackageId = (int)($params['main_package_id'] ?? $params['package_id'] ?? 0);

        if ($serviceDate === '') {
            throw new \InvalidArgumentException('请选择服务日期');
        }
        $parsedDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $serviceDate);
        if (!$parsedDate || $parsedDate->format('Y-m-d') !== $serviceDate) {
            throw new \InvalidArgumentException('请选择有效的服务日期');
        }
        if ($mainStaffId <= 0) {
            throw new \InvalidArgumentException('请选择主服务人员');
        }
        if ($mainPackageId <= 0) {
            throw new \InvalidArgumentException('请选择主套餐');
        }

        $staffQuery = Staff::where('id', $mainStaffId)
            ->where('status', Staff::STATUS_ENABLE)
            ->whereNull('delete_time');
        if ($source === Order::SOURCE_MINIAPP) {
            $staffQuery->where('audit_status', Staff::AUDIT_PASS);
        }
        $staff = $staffQuery->find();
        if (!$staff) {
            throw new \InvalidArgumentException('服务人员不存在或已下线');
        }

        [$available, $reason] = Schedule::checkAvailabilityForUserWithReason(
            $mainStaffId,
            $serviceDate,
            $userId,
            Schedule::TIME_SLOT_ALL
        );
        if (!$available) {
            throw new \InvalidArgumentException($reason ?: '主服务档期不可用');
        }

        $regionContext = self::resolveRegionContext($params);
        $package = ServicePackage::where('id', $mainPackageId)
            ->where('staff_id', $mainStaffId)
            ->where('is_show', 1)
            ->whereNull('delete_time')
            ->find();
        if (!$package) {
            throw new \InvalidArgumentException('主套餐不存在、已下架或不属于当前服务人员');
        }

        $resolvedPrice = PackageRegionPriceService::resolvePackagePrice($mainPackageId, $regionContext);
        if (!($resolvedPrice['available'] ?? false)) {
            throw new \InvalidArgumentException('当前套餐暂不支持所选服务地区');
        }

        if ($checkPackageBooking) {
            self::assertPackageBookingAvailable($mainPackageId, $serviceDate, $mainStaffId, $userId, '主套餐已被占用');
        }

        $mainPrice = round((float)($resolvedPrice['price'] ?? 0), 2);
        $mainConfirmStatus = self::resolveInitialItemConfirmStatus($source, 'main');
        $mainItem = [
            'staff_id' => $mainStaffId,
            'package_id' => $mainPackageId,
            'schedule_id' => 0,
            'service_date' => $serviceDate,
            'schedule_date' => $serviceDate,
            'time_slot' => Schedule::TIME_SLOT_ALL,
            'staff_name' => (string)$staff->name,
            'package_name' => (string)$package->name,
            'package_description' => (string)($package->description ?? ''),
            'price' => $mainPrice,
            'quantity' => 1,
            'item_type' => OrderItem::TYPE_SERVICE,
            'item_meta' => [
                'role_key' => '',
                'role_label' => '',
            ],
            'confirm_status' => $mainConfirmStatus,
            'remark' => trim((string)($params['remark'] ?? '')),
            'region_context' => $regionContext,
            'staff' => [
                'id' => (int)$staff->id,
                'name' => (string)$staff->name,
                'avatar' => (string)($staff->avatar ?? ''),
                'category_id' => (int)($staff->category_id ?? 0),
            ],
            'package' => [
                'id' => (int)$package->id,
                'name' => (string)$package->name,
                'category_id' => (int)($package->category_id ?? 0),
                'price' => $mainPrice,
                'original_price' => round((float)($package->original_price ?? 0), 2),
                'description' => (string)($package->description ?? ''),
                'image' => (string)($package->image ?? ''),
                'include_butler' => (int)($package->include_butler ?? 0),
                'include_director' => (int)($package->include_director ?? 0),
            ],
            'addons' => [],
        ];

        $addonIds = BookingFlowService::normalizeAddonIds($params['addon_ids'] ?? []);
        $addons = BookingFlowService::resolveSelectedAddons($mainStaffId, $mainPackageId, $addonIds);

        $roleInputs = [
            BookingFlowService::ROLE_BUTLER => [
                'staff_id' => (int)($params['butler_staff_id'] ?? 0),
                'package_id' => (int)($params['butler_package_id'] ?? 0),
                'needed' => (int)($params['butler_needed'] ?? 0) === 1,
                'included' => (int)($package->include_butler ?? 0) === 1,
            ],
            BookingFlowService::ROLE_DIRECTOR => [
                'staff_id' => (int)($params['director_staff_id'] ?? 0),
                'package_id' => (int)($params['director_package_id'] ?? 0),
                'needed' => (int)($params['director_needed'] ?? 0) === 1,
                'included' => (int)($package->include_director ?? 0) === 1,
            ],
        ];

        if (!$allowCollaborators) {
            foreach ($roleInputs as $roleInput) {
                if ($roleInput['staff_id'] > 0 || $roleInput['package_id'] > 0 || $roleInput['needed']) {
                    throw new \InvalidArgumentException('服务人员建单仅支持录入本人服务，多人员协作单请由客户下单或联系管理员');
                }
            }
        }

        $relatedItems = [];
        if ($allowCollaborators) {
            foreach ($roleInputs as $roleKey => $selection) {
                $explicit = $selection['staff_id'] > 0 && $selection['package_id'] > 0;
                $partial = ($selection['staff_id'] > 0) !== ($selection['package_id'] > 0);
                if ($partial) {
                    throw new \InvalidArgumentException('协作角色请选择完整的人员与套餐');
                }

                if ($selection['included']) {
                    if ($source !== Order::SOURCE_MINIAPP && $explicit) {
                        throw new \InvalidArgumentException(
                            '所选主套餐已包含' . BookingFlowService::getRoleLabel($roleKey) . '，无需重复加购协作套餐'
                        );
                    }
                    continue;
                }

                $selfPickEnabled = BookingFlowService::isRoleSelfPickEnabled($roleKey);
                if ($source === Order::SOURCE_MINIAPP) {
                    if (!$selfPickEnabled) {
                        if (!$selection['needed'] && !$explicit) {
                            continue;
                        }
                        $candidate = BookingFlowService::resolveUniformRoleItem($mainStaffId, $roleKey);
                        $assignMode = 'uniform_price';
                    } elseif (!$explicit) {
                        if (!$selection['needed']) {
                            continue;
                        }
                        $candidate = BookingFlowService::resolveAutoRoleCandidate(
                            $mainStaffId,
                            $roleKey,
                            $regionContext,
                            $serviceDate,
                            $userId
                        );
                        $assignMode = 'auto';
                    } else {
                        $candidate = BookingFlowService::resolveSelectedRoleCandidate(
                            $mainStaffId,
                            $roleKey,
                            $selection['staff_id'],
                            $selection['package_id'],
                            $regionContext,
                            $serviceDate,
                            $userId
                        );
                        $assignMode = 'manual';
                    }
                } else {
                    if (!$explicit) {
                        if (!$selfPickEnabled && $selection['needed']) {
                            $candidate = BookingFlowService::resolveUniformRoleItem($mainStaffId, $roleKey);
                            $assignMode = 'uniform_price';
                        } else {
                            continue;
                        }
                    } else {
                        $candidate = BookingFlowService::resolveSelectedRoleCandidate(
                            $mainStaffId,
                            $roleKey,
                            $selection['staff_id'],
                            $selection['package_id'],
                            $regionContext,
                            $serviceDate,
                            $userId
                        );
                        $assignMode = 'manual';
                    }
                }

                $candidateStaffId = (int)($candidate['staff_id'] ?? 0);
                $candidatePackageId = (int)($candidate['package_id'] ?? 0);
                if ($candidateStaffId > 0) {
                    [$relAvail, $relReason] = Schedule::checkAvailabilityForUserWithReason(
                        $candidateStaffId,
                        $serviceDate,
                        $userId,
                        Schedule::TIME_SLOT_ALL
                    );
                    if (!$relAvail) {
                        throw new \InvalidArgumentException($relReason ?: '所选协作人员档期不可用');
                    }
                    if ($checkPackageBooking && $candidatePackageId > 0) {
                        self::assertPackageBookingAvailable(
                            $candidatePackageId,
                            $serviceDate,
                            $candidateStaffId,
                            $userId,
                            '协作角色套餐已被占用'
                        );
                    }
                }

                $relatedItems[] = [
                    'staff_id' => $candidateStaffId,
                    'package_id' => $candidatePackageId,
                    'schedule_id' => 0,
                    'service_date' => $serviceDate,
                    'schedule_date' => $serviceDate,
                    'time_slot' => Schedule::TIME_SLOT_ALL,
                    'staff_name' => (string)($candidate['name'] ?? ''),
                    'package_name' => (string)($candidate['package_name'] ?? ''),
                    'package_description' => (string)($candidate['package_description'] ?? ''),
                    'price' => round((float)($candidate['price'] ?? 0), 2),
                    'quantity' => 1,
                    'item_type' => OrderItem::TYPE_RELATED_STAFF,
                    'item_meta' => [
                        'role_key' => $roleKey,
                        'role_label' => (string)($candidate['role_label'] ?? BookingFlowService::getRoleLabel($roleKey)),
                        'assign_mode' => $assignMode,
                    ],
                    'confirm_status' => self::resolveInitialItemConfirmStatus($source, $assignMode),
                    'remark' => '',
                    'region_context' => $regionContext,
                    'staff' => [
                        'id' => $candidateStaffId,
                        'name' => (string)($candidate['name'] ?? ''),
                        'avatar' => (string)($candidate['avatar'] ?? ''),
                        'category_id' => (int)($candidate['category_id'] ?? 0),
                    ],
                    'package' => [
                        'id' => $candidatePackageId,
                        'name' => (string)($candidate['package_name'] ?? ''),
                        'category_id' => (int)($candidate['category_id'] ?? 0),
                        'price' => round((float)($candidate['price'] ?? 0), 2),
                        'original_price' => round((float)($candidate['original_price'] ?? 0), 2),
                        'description' => (string)($candidate['package_description'] ?? ''),
                        'image' => '',
                    ],
                    'addons' => [],
                ];
            }
        }

        $selectedItems = array_merge([$mainItem], $relatedItems);
        $mainAmount = $mainPrice;
        $relatedAmount = round(array_reduce($relatedItems, static function (float $carry, array $item): float {
            return $carry + round((float)($item['price'] ?? 0), 2);
        }, 0.0), 2);
        $addonAmount = round(array_reduce($addons, static function (float $carry, array $addon): float {
            return $carry + round((float)($addon['price'] ?? 0), 2);
        }, 0.0), 2);
        $serviceAmount = round($mainAmount + $relatedAmount, 2);
        $totalAmount = round($serviceAmount + $addonAmount, 2);

        $previewMain = $mainItem;
        $previewMain['addons'] = array_map(static function (array $addon): array {
            $price = round((float)($addon['price'] ?? 0), 2);
            return [
                'addon_id' => (int)($addon['id'] ?? 0),
                'addon_name' => (string)($addon['name'] ?? ''),
                'price' => $price,
                'quantity' => 1,
                'subtotal' => $price,
                'description' => (string)($addon['description'] ?? ''),
            ];
        }, $addons);

        return [
            'service_date' => $serviceDate,
            'region_context' => $regionContext,
            'main_package' => $mainItem['package'],
            'main_item' => $mainItem,
            'related_items' => $relatedItems,
            'selected_items' => $selectedItems,
            'preview_items' => array_merge([$previewMain], $relatedItems),
            'addons' => $addons,
            'addon_ids' => $addonIds,
            'summary' => [
                'main_amount' => $mainAmount,
                'related_amount' => $relatedAmount,
                'service_amount' => $serviceAmount,
                'addon_amount' => $addonAmount,
                'total_amount' => $totalAmount,
            ],
        ];
    }

    /**
     * 统一核价并生成跨端一致的 quote_hash。
     */
    public static function buildQuote(
        array $selection,
        float $discountAmount = 0.0,
        string $entryMode = self::PAYMENT_ENTRY_MODE_ONLINE_PENDING,
        int $source = Order::SOURCE_ADMIN
    ): array {
        $summary = $selection['summary'];
        $discountAmount = round(max($discountAmount, 0.0), 2);
        $totalAmount = round((float)($summary['total_amount'] ?? 0), 2);
        $payAmount = round(max($totalAmount - $discountAmount, 0.0), 2);
        $paymentSplit = Order::calculatePaymentSplit($payAmount);
        $depositAmount = round((float)$paymentSplit['deposit_amount'], 2);
        $balanceAmount = round((float)$paymentSplit['balance_amount'], 2);
        $depositModeEnabled = (int)$paymentSplit['deposit_mode_enabled'];
        $initialStatus = self::resolveInitialOrderStatus($selection['selected_items'], $source);

        if ($source === Order::SOURCE_MINIAPP) {
            $policyState = [
                'source' => $source,
                'total_amount' => $totalAmount,
                'pay_amount' => $payAmount,
                'deposit_amount' => $depositAmount,
                'balance_amount' => $balanceAmount,
                'paid_amount' => 0,
                'order_status' => $initialStatus,
                'pay_status' => Order::PAY_STATUS_UNPAID,
                'deposit_paid' => 0,
                'balance_paid' => 0,
                'payment_channel' => Order::PAYMENT_CHANNEL_ONLINE,
                'pay_type' => Order::PAY_WAY_NONE,
                'deposit_remark_snapshot' => (string)$paymentSplit['deposit_remark'],
            ];
            $paymentChannel = Order::resolvePaymentChannelByOfflineCollectionPolicy(
                $policyState,
                Order::PAYMENT_CHANNEL_ONLINE
            );
            $paymentSummary = Order::buildPaymentSummaryFromState($policyState + ['payment_channel' => $paymentChannel]);
        } else {
            $paymentChannel = $entryMode === self::PAYMENT_ENTRY_MODE_ONLINE_PENDING
                ? Order::PAYMENT_CHANNEL_ONLINE
                : Order::PAYMENT_CHANNEL_OFFLINE;
            $paymentSummary = Order::buildPaymentSummaryFromState([
                'source' => $source,
                'total_amount' => $totalAmount,
                'pay_amount' => $payAmount,
                'deposit_amount' => $depositAmount,
                'balance_amount' => $balanceAmount,
                'paid_amount' => 0,
                'order_status' => Order::STATUS_PENDING_PAY,
                'pay_status' => Order::PAY_STATUS_UNPAID,
                'deposit_paid' => 0,
                'balance_paid' => 0,
                'payment_channel' => $paymentChannel,
                'pay_type' => Order::PAY_WAY_NONE,
                'deposit_remark_snapshot' => (string)$paymentSplit['deposit_remark'],
            ]);
        }

        $paymentMode = $depositModeEnabled === 1 ? 'deposit' : 'full';
        $paymentModeDesc = $depositModeEnabled === 1 ? '定金支付' : '全款支付';
        $depositRemark = (string)$paymentSplit['deposit_remark'];
        if ($source !== Order::SOURCE_MINIAPP && $entryMode === self::PAYMENT_ENTRY_MODE_OFFLINE_VOUCHER && $depositRemark === '') {
            $depositRemark = $depositModeEnabled === 1
                ? '线下收款可先提交定金凭证审核锁档，服务完成后提交尾款凭证，也可首笔直接提交全款凭证'
                : '建单后进入待支付并预占档期，提交线下收款凭证经后台审核通过后正式锁档';
        }

        $quoteHash = self::computeQuoteHash($selection, $discountAmount, $entryMode, $payAmount, $depositAmount, $balanceAmount);

        return array_merge($paymentSummary, [
            'main_amount' => round((float)($summary['main_amount'] ?? 0), 2),
            'related_amount' => round((float)($summary['related_amount'] ?? 0), 2),
            'service_amount' => round((float)($summary['service_amount'] ?? 0), 2),
            'addon_amount' => round((float)($summary['addon_amount'] ?? 0), 2),
            'total_amount' => $totalAmount,
            'discount_amount' => $discountAmount,
            'pay_amount' => $payAmount,
            'payment_entry_mode' => $entryMode,
            'payment_entry_mode_desc' => self::getPaymentEntryModeDesc($entryMode),
            'payment_channel' => $paymentChannel,
            'payment_channel_desc' => Order::getPaymentChannelText($paymentChannel),
            'payment_mode' => $paymentMode,
            'payment_mode_desc' => $paymentModeDesc,
            'deposit_mode_enabled' => $depositModeEnabled,
            'deposit_type' => (string)$paymentSplit['deposit_type'],
            'deposit_value' => round((float)$paymentSplit['deposit_value'], 2),
            'deposit_amount' => $depositAmount,
            'balance_amount' => $balanceAmount,
            'deposit_remark' => $depositRemark,
            'initial_order_status' => $initialStatus,
            'need_confirm' => $initialStatus === Order::STATUS_PENDING_CONFIRM ? 1 : 0,
            'quote_hash' => $quoteHash,
        ]);
    }

    /**
     * 统一创建正常婚庆订单（支持 C 端自助单、管理员后台单、服务人员小程序/电脑端单）。
     *
     * @param array $params 业务表单参数
     * @param array $context [
     *   'source' => Order::SOURCE_*,
     *   'user_id' => int,
     *   'creator_user_id' => int,
     *   'admin_id' => int,
     *   'allow_collaborators' => bool,
     *   'discount_amount' => float,
     *   'verify_quote_hash' => string, // 传入非空时校验报价指纹，不匹配返回 quote_changed=true
     *   'submit_key' => string,        // 可选幂等键（原始 key，将按操作人哈希落 staff_submit_key）
     *   'submit_hash_salt' => mixed,   // 幂等内容摘要附加数据
     *   'receipt' => array|null,       // 可选首笔线下收款凭证（仅 offline_voucher 模式允许）
     *   'staff_model' => Staff|null,   // 服务人员端调用时传入已锁/已验证 Staff
     * ]
     */
    public static function createNormalOrder(array $params, array $context): array
    {
        $key = trim((string)($context['submit_key'] ?? ''));
        if ($key === '') {
            return self::createWithSubmissionLock($params, $context);
        }
        // 临时客户没有用户档期锁，同一操作人的相同提交仍须串行，避免锁空行死锁。
        $owner = (int)($context['creator_user_id'] ?? 0) ?: ((int)($context['admin_id'] ?? 0) ?: (int)($context['user_id'] ?? 0));
        $scope = ($context['source'] ?? Order::SOURCE_ADMIN) . ':' . $owner . ':' . $key;
        $locks = UserBookingConflictService::acquireLocks(['submit:' . sha1($scope)]);
        try {
            return self::createWithSubmissionLock($params, $context);
        } finally {
            UserBookingConflictService::releaseLocks($locks);
        }
    }

    private static function createWithSubmissionLock(array $params, array $context): array
    {
        $source = (int)($context['source'] ?? Order::SOURCE_ADMIN);
        $userId = (int)($context['user_id'] ?? 0);
        $creatorUserId = (int)($context['creator_user_id'] ?? 0);
        $adminId = (int)($context['admin_id'] ?? 0);
        $allowCollaborators = (bool)($context['allow_collaborators'] ?? ($source !== Order::SOURCE_STAFF));
        $discountAmount = $source === Order::SOURCE_ADMIN
            ? round(max((float)($context['discount_amount'] ?? ($params['discount_amount'] ?? 0)), 0.0), 2)
            : 0.0;
        $verifyQuoteHash = trim((string)($context['verify_quote_hash'] ?? ''));
        if (!empty($params['waitlist_id']) && $verifyQuoteHash === '') {
            throw new \InvalidArgumentException('候补预约请先核对最新报价');
        }
        $rawSubmitKey = trim((string)($context['submit_key'] ?? ''));
        $receiptInput = !empty($context['receipt']) && is_array($context['receipt']) ? $context['receipt'] : null;

        $entryMode = self::resolvePaymentEntryMode($params, $userId, $source, true);
        if ($receiptInput !== null && $entryMode !== self::PAYMENT_ENTRY_MODE_OFFLINE_VOUCHER) {
            throw new \InvalidArgumentException('仅线下收款模式支持建单时提交收款凭证');
        }

        $submitKeyHash = '';
        $submitContentHash = $legacyHash = '';
        $details = [
            'contact_name' => trim((string)($params['contact_name'] ?? '')),
            'contact_mobile' => trim((string)($params['contact_mobile'] ?? '')),
            'service_address' => trim((string)($params['service_address'] ?? '')),
            'admin_remark' => trim((string)($params['admin_remark'] ?? '')),
        ];
        if (!empty($params['waitlist_id'])) $details['waitlist_id'] = (int)$params['waitlist_id'];
        if ($rawSubmitKey !== '') {
            $ownerKey = $creatorUserId > 0 ? $creatorUserId : ($adminId > 0 ? $adminId : $userId);
            $submitKeyHash = hash('sha256', $source . ':' . $ownerKey . ':' . $rawSubmitKey);
            $legacyHash = hash('sha256', json_encode([
                $source,
                $userId,
                $entryMode,
                $discountAmount,
                trim((string)($params['service_date'] ?? $params['date'] ?? '')),
                self::resolveRegionContext($params),
                (int)($params['main_staff_id'] ?? $params['staff_id'] ?? 0),
                (int)($params['main_package_id'] ?? $params['package_id'] ?? 0),
                BookingFlowService::normalizeAddonIds($params['addon_ids'] ?? []),
                $context['submit_hash_salt'] ?? null,
                $receiptInput,
            ], JSON_THROW_ON_ERROR));
            $roles = [];
            if ($allowCollaborators) {
                foreach (['butler', 'director'] as $role) {
                    foreach (['staff_id', 'package_id', 'needed'] as $field) {
                        $roles[] = (int)($params[$role . '_' . $field] ?? 0);
                    }
                }
            }
            $submitContentHash = hash('sha256', json_encode([$legacyHash, $details, $roles], JSON_THROW_ON_ERROR));
            // 已完成的重试优先于占档检查。事务内仍要复核，处理并发提交。
            $existing = Order::where('staff_submit_key', $submitKeyHash)->find();
            if ($existing) {
                self::assertSameSubmission($existing, $submitContentHash, $legacyHash, $details);
                return self::buildCreateResult($existing, null, false);
            }
        }

        $selection = self::buildSelection($params, [
            'source' => $source,
            'user_id' => $userId,
            'allow_collaborators' => $allowCollaborators,
            'check_package_booking' => true,
        ]);

        $guardLocks = [];
        $transactionStarted = false;
        $order = null;
        $initialStatus = Order::STATUS_PENDING_PAY;
        $quote = [];

        try {
            $guardLocks = UserBookingConflictService::acquireForItems($userId, $selection['selected_items']);

            Db::startTrans();
            $transactionStarted = true;

            if ($submitKeyHash !== '') {
                $existing = Order::where('staff_submit_key', $submitKeyHash)->lock(true)->find();
                if ($existing) {
                    self::assertSameSubmission($existing, $submitContentHash, $legacyHash, $details);
                    Db::commit();
                    $transactionStarted = false;
                    return self::buildCreateResult($existing, null, false);
                }
            }

            // 锁定套餐与区域价格/附加项快照行，防止报价与落库之间并发调价
            $mainPackageId = (int)$selection['main_item']['package_id'];
            ServicePackage::where('id', $mainPackageId)->lock(true)->find();
            Db::name('service_package_region_price')->where('package_id', $mainPackageId)->lock(true)->select();
            Db::name('service_package_addon')->where('package_id', $mainPackageId)->lock(true)->select();
            if (!empty($selection['addon_ids'])) {
                Db::name('service_addon')->whereIn('id', $selection['addon_ids'])->lock(true)->select();
            }

            // 事务内重新选品与核价（确保拿锁后价格与档期仍一致）
            $selection = self::buildSelection($params, [
                'source' => $source,
                'user_id' => $userId,
                'allow_collaborators' => $allowCollaborators,
                'check_package_booking' => true,
            ]);
            $quote = self::buildQuote($selection, $discountAmount, $entryMode, $source);
            if ($verifyQuoteHash !== '' && !hash_equals((string)$quote['quote_hash'], $verifyQuoteHash)) {
                Db::rollback();
                $transactionStarted = false;
                return [
                    'quote_changed' => true,
                    'quote' => $quote,
                    'order_id' => 0,
                    'order_sn' => '',
                    'order_status' => 0,
                ];
            }

            $scopeOrderIds = UserBookingConflictService::lockUserScope($userId);
            UserBookingConflictService::assertItemsBookable($userId, $selection['selected_items'], 0, '创建预约', $scopeOrderIds);

            $now = time();
            $initialStatus = (int)$quote['initial_order_status'];
            $region = $selection['region_context'];

            $orderPayload = [
                'order_sn' => Order::generateOrderSn(),
                'user_id' => $userId,
                'order_type' => Order::TYPE_NORMAL,
                'order_status' => $initialStatus,
                'pay_status' => Order::PAY_STATUS_UNPAID,
                'paid_amount' => 0,
                'total_amount' => round((float)$quote['total_amount'], 2),
                'addon_amount' => round((float)$quote['addon_amount'], 2),
                'discount_amount' => $discountAmount,
                'pay_amount' => round((float)$quote['pay_amount'], 2),
                'deposit_amount' => round((float)$quote['deposit_amount'], 2),
                'balance_amount' => round((float)$quote['balance_amount'], 2),
                'deposit_mode_enabled' => (int)$quote['deposit_mode_enabled'],
                'deposit_type_snapshot' => (string)$quote['deposit_type'],
                'deposit_value_snapshot' => (float)$quote['deposit_value'],
                'deposit_remark_snapshot' => (string)$quote['deposit_remark'],
                'deposit_paid' => 0,
                'balance_paid' => 0,
                'service_date' => $selection['service_date'],
                'service_time_slot' => Schedule::TIME_SLOT_ALL,
                'service_address' => trim((string)($params['service_address'] ?? '')),
                'service_province_code' => (string)($region['province_code'] ?? ''),
                'service_province' => (string)($region['province_name'] ?? ''),
                'service_city_code' => (string)($region['city_code'] ?? ''),
                'service_city' => (string)($region['city_name'] ?? ''),
                'service_district_code' => (string)($region['district_code'] ?? ''),
                'service_district' => (string)($region['district_name'] ?? ''),
                'contact_name' => trim((string)($params['contact_name'] ?? '')),
                'contact_mobile' => trim((string)($params['contact_mobile'] ?? '')),
                'user_remark' => $source === Order::SOURCE_MINIAPP ? trim((string)($params['remark'] ?? '')) : '',
                'admin_remark' => $source !== Order::SOURCE_MINIAPP ? trim((string)($params['admin_remark'] ?? '')) : '',
                'source' => $source,
                'booking_role' => in_array(trim((string)($params['booking_role'] ?? '')), ['groom', 'bride', 'proxy'], true)
                    ? trim((string)($params['booking_role'] ?? ''))
                    : '',
                'proxy_user_id' => trim((string)($params['booking_role'] ?? '')) === 'proxy' ? $userId : 0,
                'creator_user_id' => $creatorUserId,
                'pay_type' => Order::PAY_WAY_NONE,
                'pay_voucher' => '',
                'pay_voucher_status' => null,
                'pay_voucher_audit_admin_id' => 0,
                'pay_voucher_audit_time' => 0,
                'payment_channel' => (int)$quote['payment_channel'],
                'pay_time' => 0,
                'confirm_deadline_time' => $initialStatus === Order::STATUS_PENDING_CONFIRM
                    ? Order::buildConfirmDeadlineTime($now)
                    : 0,
                'pay_deadline_time' => 0,
                'create_time' => $now,
                'update_time' => $now,
            ];
            if ($submitKeyHash !== '') {
                $orderPayload['staff_submit_key'] = $submitKeyHash;
                $orderPayload['staff_submit_hash'] = $submitContentHash;
            }

            /** @var Order $order */
            $order = Order::create($orderPayload);
            WeddingAccessService::ensureWeddingForOrder($order, [
                'booking_role' => (string)($orderPayload['booking_role'] ?? ''),
                'wedding_id' => (int)($params['wedding_id'] ?? 0),
                'source' => $source === Order::SOURCE_MINIAPP ? 'booking' : ($source === Order::SOURCE_STAFF ? 'staff_claim' : 'admin_invite'),
                'admin_id' => $adminId,
            ]);

            $mainOrderItemId = 0;
            $createdItems = [];
            foreach ($selection['selected_items'] as $item) {
                $orderItem = OrderItem::create([
                    'order_id' => (int)$order->id,
                    'staff_id' => (int)($item['staff_id'] ?? 0),
                    'package_id' => (int)($item['package_id'] ?? 0),
                    'schedule_id' => 0,
                    'service_date' => (string)($item['service_date'] ?? $selection['service_date']),
                    'time_slot' => Schedule::TIME_SLOT_ALL,
                    'staff_name' => (string)($item['staff_name'] ?? ''),
                    'package_name' => (string)($item['package_name'] ?? ''),
                    'package_description' => OrderItem::resolvePackageDescription(
                        (int)($item['package_id'] ?? 0),
                        (string)($item['package_description'] ?? '')
                    ),
                    'price' => round((float)($item['price'] ?? 0), 2),
                    'quantity' => (int)($item['quantity'] ?? 1),
                    'subtotal' => round((float)($item['price'] ?? 0) * (int)($item['quantity'] ?? 1), 2),
                    'item_type' => (int)($item['item_type'] ?? OrderItem::TYPE_SERVICE),
                    'item_meta' => $item['item_meta'] ?? [],
                    'confirm_status' => (int)($item['confirm_status'] ?? 0),
                    'remark' => (string)($item['remark'] ?? ''),
                    'create_time' => $now,
                    'update_time' => $now,
                ]);
                $createdItems[] = $orderItem;
                if ((int)$orderItem->item_type === OrderItem::TYPE_SERVICE && $mainOrderItemId === 0) {
                    $mainOrderItemId = (int)$orderItem->id;
                }
            }

            if ($mainOrderItemId > 0 && !empty($selection['addons'])) {
                OrderItemAddon::createSnapshots(
                    (int)$order->id,
                    $mainOrderItemId,
                    $selection['addons'],
                    OrderItemAddon::SOURCE_ORDER
                );
            }

            // 人工建单（管理员/服务人员）统一建单即预占全部有效服务人员档期（STATUS_RESERVED）
            if ($source !== Order::SOURCE_MINIAPP) {
                foreach ($createdItems as $createdItem) {
                    $itemStaffId = (int)$createdItem->staff_id;
                    $itemDate = trim((string)$createdItem->service_date);
                    if ($itemStaffId <= 0 || $itemDate === '') {
                        continue;
                    }
                    $reservedSchedule = Schedule::reserveForManualOrder(
                        $itemStaffId,
                        $itemDate,
                        (int)$order->id,
                        $source
                    );
                    $createdItem->schedule_id = (int)$reservedSchedule->id;
                    $createdItem->update_time = $now;
                    $createdItem->save();
                }
            }

            if ($initialStatus === Order::STATUS_PENDING_PAY) {
                Order::syncPendingPayDeadline($order, $now);
            }

            // 自助及代录使用同一候补归属校验，任何失败随建单事务回滚。
            $waitlistId = (int)($params['waitlist_id'] ?? 0);
            if ($waitlistId > 0) {
                [$consumed, $consumeMessage] = Waitlist::consumeForOrder(
                    $waitlistId,
                    (int)$order->id,
                    $userId,
                    (int)$selection['main_item']['staff_id'],
                    $selection['service_date']
                );
                if (!$consumed) {
                    throw new \RuntimeException($consumeMessage ?: '关联候补失败');
                }
                OrderLog::addLog(
                    (int)$order->id,
                    OrderLog::OPERATOR_SYSTEM,
                    0,
                    'waitlist_convert',
                    $initialStatus,
                    $initialStatus,
                    '候补已关联订单，候补ID：' . $waitlistId
                );
            }

            [$logOperatorType, $logOperatorId, $logAction, $logContent] = self::buildCreateLogMeta(
                $source,
                $userId,
                $creatorUserId,
                $adminId,
                $entryMode,
                $initialStatus
            );
            OrderLog::addLog(
                (int)$order->id,
                $logOperatorType,
                $logOperatorId,
                $logAction,
                0,
                $initialStatus,
                $logContent
            );

            // 若随单提交首笔线下凭证，纳入同一事务原子落库
            if ($receiptInput !== null) {
                $receiptPayload = array_merge($receiptInput, [
                    'submit_key' => (string)($receiptInput['submit_key'] ?? ($rawSubmitKey !== '' ? $rawSubmitKey : ('init_' . $order->order_sn))),
                ]);
                if ($source === Order::SOURCE_STAFF) {
                    $staffModel = $context['staff_model'] ?? Staff::where('id', (int)$selection['main_item']['staff_id'])->find();
                    if (!$staffModel) {
                        throw new \RuntimeException('服务人员档案不存在');
                    }
                    OrderReceiptService::submitLocked(
                        $order,
                        $receiptPayload,
                        OrderReceiptService::SUBMIT_ROLE_STAFF,
                        $creatorUserId,
                        $adminId,
                        (int)$staffModel->id
                    );
                } else {
                    OrderReceiptService::submitLocked(
                        $order,
                        $receiptPayload,
                        OrderReceiptService::SUBMIT_ROLE_ADMIN,
                        $creatorUserId,
                        $adminId,
                        (int)$selection['main_item']['staff_id']
                    );
                }
            }

            Db::commit();
            $transactionStarted = false;

            // 事务提交后立即释放命名锁
            UserBookingConflictService::releaseLocks($guardLocks);
            $guardLocks = [];

            // C 端下单成功后释放确认页 15 分钟临时锁，防止阻塞其他用户
            if ($source === Order::SOURCE_MINIAPP && $userId > 0) {
                self::releaseMiniappCreationHolds($selection['selected_items'], $userId);
            }

            // 事务外发送通知，失败不影响主流程
            self::dispatchPostCreateNotifications($order, $source, $entryMode, $initialStatus);

            return self::buildCreateResult($order, $quote, false);
        } catch (\Throwable $e) {
            if ($transactionStarted) {
                Db::rollback();
            }
            throw $e;
        } finally {
            UserBookingConflictService::releaseLocks($guardLocks);
        }
    }

    private static function assertSameSubmission(Order $order, string $hash, string $legacyHash, array $details): void
    {
        $stored = (string)$order->staff_submit_hash;
        if (hash_equals($stored, $hash)) {
            return;
        }
        if (hash_equals($stored, $legacyHash)) {
            foreach ($details as $field => $value) {
                if ((string)$order->getData($field) !== $value) {
                    throw new \RuntimeException('该提交已完成，不能使用同一标识更改订单');
                }
            }
            return;
        }
        throw new \RuntimeException('该提交已完成，不能使用同一标识更改订单');
    }

    protected static function assertPackageBookingAvailable(
        int $packageId,
        string $date,
        int $staffId,
        int $userId,
        string $defaultMessage
    ): void {
        $availability = PackageBooking::checkAvailability($packageId, $date, $staffId, 0);
        if ($availability['available'] ?? false) {
            return;
        }
        $booking = $availability['booking'] ?? null;
        if (
            is_array($booking)
            && $userId > 0
            && (int)($booking['status'] ?? 0) === PackageBooking::STATUS_TEMP_LOCK
            && (int)($booking['user_id'] ?? 0) === $userId
        ) {
            return;
        }

        throw new \InvalidArgumentException((string)($availability['message'] ?? $defaultMessage));
    }

    protected static function resolveInitialItemConfirmStatus(int $source, string $assignMode): int
    {
        if ($source !== Order::SOURCE_MINIAPP) {
            return 1;
        }
        if ($assignMode === 'uniform_price') {
            return 1;
        }
        if (Order::isCEndSkipConfirmEnabled() && in_array($assignMode, ['main', 'manual'], true)) {
            return 1;
        }

        return 0;
    }

    protected static function resolveInitialOrderStatus(array $selectedItems, int $source): int
    {
        if ($source !== Order::SOURCE_MINIAPP) {
            return Order::STATUS_PENDING_PAY;
        }
        if (!Order::isCEndSkipConfirmEnabled()) {
            return Order::STATUS_PENDING_CONFIRM;
        }
        foreach ($selectedItems as $item) {
            if ((int)($item['confirm_status'] ?? 0) !== 1) {
                return Order::STATUS_PENDING_CONFIRM;
            }
        }

        return Order::STATUS_PENDING_PAY;
    }

    protected static function computeQuoteHash(
        array $selection,
        float $discountAmount,
        string $entryMode,
        float $payAmount,
        float $depositAmount,
        float $balanceAmount
    ): string {
        $region = $selection['region_context'];
        $roles = array_map(static function (array $item): array {
            return [
                'role_key' => (string)($item['item_meta']['role_key'] ?? ''),
                'assign_mode' => (string)($item['item_meta']['assign_mode'] ?? ''),
                'staff_id' => (int)($item['staff_id'] ?? 0),
                'package_id' => (int)($item['package_id'] ?? 0),
                'price' => round((float)($item['price'] ?? 0), 2),
            ];
        }, $selection['related_items']);

        return hash('sha256', json_encode([
            (int)$selection['main_item']['staff_id'],
            (int)$selection['main_item']['package_id'],
            (string)$selection['service_date'],
            (string)($region['province_code'] ?? ''),
            (string)($region['city_code'] ?? ''),
            (string)($region['district_code'] ?? ''),
            $selection['addon_ids'],
            $roles,
            round($discountAmount, 2),
            $entryMode,
            round($payAmount, 2),
            round($depositAmount, 2),
            round($balanceAmount, 2),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    protected static function buildCreateLogMeta(
        int $source,
        int $userId,
        int $creatorUserId,
        int $adminId,
        string $entryMode,
        int $initialStatus
    ): array {
        if ($source === Order::SOURCE_MINIAPP) {
            $content = $initialStatus === Order::STATUS_PENDING_PAY
                ? '客户创建订单（免确认直达待支付）'
                : '创建订单';
            return [OrderLog::OPERATOR_USER, $userId, 'create', $content];
        }

        $isOnline = $entryMode === self::PAYMENT_ENTRY_MODE_ONLINE_PENDING;
        $action = $isOnline ? 'create_online_pending' : 'create_offline_voucher';
        if ($source === Order::SOURCE_STAFF) {
            $content = $isOnline
                ? '服务人员录入本人订单（已预占档期），待客户线上支付'
                : '服务人员录入本人订单（已预占档期），待提交线下收款凭证并审核';
            $opType = $creatorUserId > 0 ? OrderLog::OPERATOR_USER : OrderLog::OPERATOR_ADMIN;
            $opId = $creatorUserId > 0 ? $creatorUserId : $adminId;
            return [$opType, $opId, $action, $content];
        }

        $content = $isOnline
            ? '后台创建订单（已预占档期），待用户线上支付'
            : '后台创建线下收款订单（已预占档期），待提交收款凭证并审核';
        return [OrderLog::OPERATOR_ADMIN, $adminId, $action, $content];
    }

    protected static function releaseMiniappCreationHolds(array $selectedItems, int $userId): void
    {
        foreach ($selectedItems as $item) {
            $staffId = (int)($item['staff_id'] ?? 0);
            $date = trim((string)($item['service_date'] ?? $item['schedule_date'] ?? ''));
            if ($staffId <= 0 || $date === '') {
                continue;
            }
            try {
                ScheduleOccupancyService::releaseUserHold($staffId, $date, $userId);
            } catch (\Throwable $e) {
                Log::warning('下单后释放档期临时锁失败：' . $e->getMessage());
            }
        }
    }

    protected static function dispatchPostCreateNotifications(
        Order $order,
        int $source,
        string $entryMode,
        int $initialStatus
    ): void {
        $orderId = (int)$order->id;
        if ($orderId <= 0) {
            return;
        }
        try {
            if ($source === Order::SOURCE_MINIAPP) {
                if ($initialStatus === Order::STATUS_PENDING_PAY) {
                    OrderNotificationService::notifyUserOnOrderConfirmed(
                        $orderId,
                        '订单已创建，请尽快支付',
                        '订单%s已开放支付，首笔实收到账后锁定档期。',
                        '订单已创建，请尽快支付',
                        'order_created'
                    );
                } else {
                    OrderNotificationService::notifyUserOnOrderCreated($orderId);
                }
                OrderNotificationService::notifyStaffOnOrderCreated($orderId);
                return;
            }

            if ((int)$order->user_id <= 0) {
                return;
            }

            $isOnline = $entryMode === self::PAYMENT_ENTRY_MODE_ONLINE_PENDING;
            if ($source === Order::SOURCE_STAFF) {
                $title = '服务人员已为您录入订单';
                $statusText = $isOnline ? '已录入订单，待线上支付' : '已录入订单，待线下核验';
                $template = $isOnline
                    ? '订单%s已录入，请核对信息后完成线上支付。'
                    : '订单%s已录入，线下收款凭证待后台核实。';
            } else {
                $title = '后台已为您创建订单';
                $statusText = $isOnline ? '后台已创建订单，待线上支付' : '后台已创建订单，待线下核验';
                $template = $isOnline
                    ? '订单%s已创建，请尽快完成线上支付。'
                    : '订单%s已创建，线下收款凭证待后台核实。';
            }

            OrderNotificationService::notifyUserOnOrderConfirmed(
                $orderId,
                $statusText,
                $template,
                $title,
                'order_created'
            );
        } catch (\Throwable $e) {
            Log::error('订单创建通知发送失败 order_id=' . $orderId . ' error=' . $e->getMessage());
        }
    }

    protected static function buildCreateResult(Order $order, ?array $quote, bool $quoteChanged): array
    {
        $summary = Order::getPaymentSummary($order);
        return array_merge($summary, [
            'quote_changed' => $quoteChanged,
            'quote' => $quote,
            'order_id' => (int)$order->id,
            'order_sn' => (string)$order->order_sn,
            'order_status' => (int)$order->order_status,
            'need_confirm' => (int)$order->order_status === Order::STATUS_PENDING_CONFIRM ? 1 : 0,
            'receipt' => OrderReceiptService::history((int)$order->id)[0] ?? null,
        ]);
    }
}
