<template>
    <admin-page-shell class="staff-center-order" title="订单管理">
        <search-panel>
            <el-form class="mb-[-16px]" :model="queryParams" :inline="true">
                <el-form-item class="w-[180px]" label="订单编号">
                    <el-input v-model="queryParams.order_sn" placeholder="输入订单编号" clearable @keyup.enter="resetPage" />
                </el-form-item>
                <el-form-item class="w-[150px]" label="联系人">
                    <el-input
                        v-model="queryParams.contact_name"
                        placeholder="输入联系人"
                        clearable
                        @keyup.enter="resetPage"
                    />
                </el-form-item>
                <el-form-item class="w-[150px]" label="联系电话">
                    <el-input
                        v-model="queryParams.contact_mobile"
                        placeholder="输入联系电话"
                        clearable
                        @keyup.enter="resetPage"
                    />
                </el-form-item>
                <el-form-item class="w-[150px]" label="订单状态">
                    <el-select v-model="queryParams.order_status" placeholder="选择状态" clearable>
                        <el-option label="全部" value="" />
                        <el-option label="待确认" :value="0" />
                        <el-option label="待支付" :value="1" />
                        <el-option label="待服务" :value="2" />
                        <el-option label="服务中" :value="3" />
                        <el-option label="已完成" :value="4" />
                        <el-option label="已评价" :value="5" />
                        <el-option label="已取消" :value="6" />
                        <el-option label="已暂停" :value="7" />
                        <el-option label="退款中" :value="10" />
                        <el-option label="已退款" :value="8" />
                        <el-option label="用户已删除" :value="9" />
                    </el-select>
                </el-form-item>
                <el-form-item class="w-[320px]" label="创建时间">
                    <el-date-picker
                        v-model="createTimeRange"
                        type="daterange"
                        start-placeholder="开始日期"
                        end-placeholder="结束日期"
                        value-format="YYYY-MM-DD"
                    />
                </el-form-item>
                <el-form-item>
                    <el-button type="primary" @click="resetPage">查询</el-button>
                    <el-button @click="resetParams">重置</el-button>
                    <el-button plain @click="filterPendingConfirmOrders">待我确认</el-button>
                    <el-button type="success" @click="handleOpenOfflineDrawer('normal')">新建订单</el-button>
                    <el-button type="warning" plain @click="handleOpenOfflineDrawer('commercial')">录入商单</el-button>
                </el-form-item>
            </el-form>
        </search-panel>

        <div class="staff-center-order__scope-bar">
            <el-radio-group v-model="queryParams.biz_scope" size="small" @change="handleBizScopeChange">
                <el-radio-button value="all">全部</el-radio-button>
                <el-radio-button value="normal">婚庆单</el-radio-button>
                <el-radio-button value="commercial">商单</el-radio-button>
            </el-radio-group>
        </div>

        <div class="staff-center-order__status-strip">
            <button
                v-for="item in compactStatusItems"
                :key="item.label"
                class="staff-center-order__status-item"
                :class="{ 'is-active': queryParams.order_status !== '' && Number(queryParams.order_status) === item.status }"
                type="button"
                @click="applyOrderStatusFilter(item.status)"
            >
                <span>{{ item.label }}</span>
                <strong :class="item.valueClass">{{ item.count }}</strong>
            </button>
        </div>

        <el-card class="!border-none mt-4" shadow="never">
            <el-table size="large" v-loading="pager.loading" :data="pager.lists">
                <el-table-column label="订单编号" prop="order_sn" min-width="180" />
                <el-table-column label="用户信息" min-width="150">
                    <template #default="{ row }">
                        <div class="flex items-center" v-if="row.user">
                            <el-avatar :src="row.user.avatar" :size="32" />
                            <span class="ml-2">{{ row.user.nickname }}</span>
                        </div>
                        <span v-else>-</span>
                    </template>
                </el-table-column>
                <el-table-column label="联系信息" min-width="140">
                    <template #default="{ row }">
                        <div>{{ row.contact_name || row.user?.nickname || '-' }}</div>
                        <div class="text-gray-400 text-xs">{{ row.contact_mobile || row.user?.mobile || '-' }}</div>
                    </template>
                </el-table-column>
                <el-table-column label="可见金额" width="140">
                    <template #default="{ row }">
                        <div class="text-red-500 font-bold">¥{{ formatAmount(row.pay_amount) }}</div>
                        <div class="text-gray-400 text-xs">{{ row.payment_mode_desc || '全款支付' }}</div>
                    </template>
                </el-table-column>
                <el-table-column label="支付进度" width="150">
                    <template #default="{ row }">
                        <div>已付：¥{{ formatAmount(row.paid_amount) }}</div>
                        <div class="text-gray-400 text-xs">待付：¥{{ formatAmount(row.unpaid_amount) }}</div>
                    </template>
                </el-table-column>
                <el-table-column label="付款渠道" width="110">
                    <template #default="{ row }">
                        <el-tag :type="Number(row.payment_channel || 1) === 2 ? 'success' : 'primary'" size="small">
                            {{ row.payment_channel_desc || '线上支付' }}
                        </el-tag>
                    </template>
                </el-table-column>
                <el-table-column label="订单状态" width="100">
                    <template #default="{ row }">
                        <el-tag :type="getStatusType(row.order_status)">
                            {{ row.order_status_desc }}
                        </el-tag>
                    </template>
                </el-table-column>
                <el-table-column label="剩余确认时间" width="160">
                    <template #default="{ row }">
                        <span>{{ getConfirmRemainText(row) }}</span>
                    </template>
                </el-table-column>
                <el-table-column label="超时处理" width="110">
                    <template #default="{ row }">
                        <span>{{ row.confirm_timeout_action_desc || '-' }}</span>
                    </template>
                </el-table-column>
                <el-table-column label="剩余支付时间" width="160">
                    <template #default="{ row }">
                        <span>{{ getPayRemainText(row) }}</span>
                    </template>
                </el-table-column>
                <el-table-column label="支付超时处理" width="110">
                    <template #default="{ row }">
                        <span>{{ row.pay_timeout_action_desc || '-' }}</span>
                    </template>
                </el-table-column>
                <el-table-column label="支付状态" width="100">
                    <template #default="{ row }">
                        <el-tag
                            :type="getPayStatusType(row.pay_status_display_key, row.pay_status)"
                            size="small"
                        >
                            {{ row.pay_status_display_desc || row.pay_status_desc }}
                        </el-tag>
                    </template>
                </el-table-column>
                <el-table-column label="服务日期" prop="service_date" width="120" />
                <el-table-column label="来源" width="110">
                    <template #default="{ row }">
                        <span>{{ row.source_desc || '-' }}</span>
                    </template>
                </el-table-column>
                <el-table-column label="创建时间" prop="create_time" width="170" />
                <el-table-column label="操作" width="440" fixed="right">
                    <template #default="{ row }">
                        <el-button type="primary" link @click="handleDetail(row)">详情</el-button>
                        <el-button type="primary" link @click="handleQuestionnaireTasks(row)">问卷任务</el-button>
                        <el-button type="primary" link @click="handleWeddingWorkspace(row)">婚礼方案</el-button>
                        <el-button
                            type="warning"
                            link
                            :loading="confirmLetterOpeningId === Number(row.id || 0)"
                            @click="handleConfirmLetter(row)"
                        >
                            档期海报
                        </el-button>
                        <el-button
                            v-if="row.order_status === 0 && row.pending_confirm_count > 0"
                            type="success"
                            link
                            @click="handleConfirm(row)"
                        >
                            确认全部预约项
                        </el-button>
                        <el-button
                            v-if="Number(row.can_staff_start || 0) === 1"
                            type="warning"
                            link
                            @click="handleStartService(row)"
                        >
                            开始服务
                        </el-button>
                        <el-button
                            v-if="Number(row.can_staff_complete || 0) === 1"
                            type="success"
                            link
                            @click="handleComplete(row)"
                        >
                            核对完工
                        </el-button>
                        <el-button
                            v-if="Number(row.can_direct_reschedule || 0) === 1"
                            type="primary"
                            link
                            @click="handleDirectReschedule(row)"
                        >
                            改期
                        </el-button>
                        <el-button
                            v-if="Number(row.can_upload_offline_voucher || 0) === 1"
                            type="warning"
                            link
                            @click="handleUploadVoucher(row)"
                        >
                            提交凭证
                        </el-button>
                        <el-button
                            v-if="Number(row.can_bind_user || 0) === 1"
                            type="primary"
                            link
                            @click="handleBindUser(row)"
                        >
                            绑定用户
                        </el-button>
                        <el-button
                            v-if="Number(row.can_staff_cancel || 0) === 1"
                            type="danger"
                            link
                            @click="handleCancelOrder(row)"
                        >
                            取消订单
                        </el-button>
                    </template>
                </el-table-column>
            </el-table>
            <div class="flex justify-end mt-4">
                <pagination v-model="pager" @change="getLists" />
            </div>
        </el-card>

        <offline-order-drawer
            v-model="offlineDrawerVisible"
            :add-offline="myOrderAddOffline"
            :add-commercial="myOrderAddCommercial"
            :initial-entry-type="offlineDrawerEntryType"
            :estimate-offline="myOrderEstimateOffline"
            :offline-main-packages="myOrderOfflineMainPackages"
            :offline-role-candidates="myOrderOfflineRoleCandidates"
            :get-addon-config="myOrderAddonConfig"
            :fixed-main-staff="currentStaffMainOption"
            @created="refreshOrderData"
        />

        <upload-offline-voucher-modal
            v-model="voucherModalVisible"
            :order-data="voucherOrder"
            :submit-api="myOrderUploadOfflineVoucher"
            :default-collection-owner="2"
            @success="refreshOrderData"
        />

        <bind-order-user-modal
            v-model="bindUserModalVisible"
            :order-data="bindUserOrder"
            :submit-api="myOrderBindUser"
            @success="refreshOrderData"
        />

        <el-dialog v-model="detailVisible" title="订单详情" width="820px">
            <div v-if="currentOrder" class="order-detail">
                <div
                    v-if="canCurrentUploadVoucher || currentOrder.can_bind_user || currentOrder.can_staff_cancel"
                    class="flex justify-end gap-2 mb-3"
                >
                    <el-button
                        v-if="canCurrentUploadVoucher"
                        type="warning"
                        plain
                        size="small"
                        @click="handleUploadVoucher(currentOrder)"
                    >
                        提交凭证
                    </el-button>
                    <el-button
                        v-if="currentOrder.can_bind_user"
                        type="primary"
                        plain
                        size="small"
                        @click="handleBindUser(currentOrder)"
                    >
                        绑定用户
                    </el-button>
                    <el-button
                        v-if="currentOrder.can_staff_cancel"
                        type="danger"
                        plain
                        size="small"
                        @click="handleCancelOrder(currentOrder)"
                    >
                        取消订单
                    </el-button>
                </div>
                <el-descriptions :column="2" border>
                    <el-descriptions-item label="订单编号">{{ currentOrder.order_sn }}</el-descriptions-item>
                    <el-descriptions-item label="订单状态">
                        <el-tag :type="getStatusType(currentOrder.order_status)">
                            {{ currentOrder.order_status_desc }}
                        </el-tag>
                    </el-descriptions-item>
                    <el-descriptions-item label="剩余确认时间">{{ getConfirmRemainText(currentOrder) }}</el-descriptions-item>
                    <el-descriptions-item label="超时处理">{{ currentOrder.confirm_timeout_action_desc || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="联系人">{{ getDisplayContactName(currentOrder) }}</el-descriptions-item>
                    <el-descriptions-item label="联系电话">{{ getDisplayContactMobile(currentOrder) }}</el-descriptions-item>
                    <el-descriptions-item label="服务日期">{{ getDisplayServiceDate(currentOrder) }}</el-descriptions-item>
                    <el-descriptions-item label="服务地区">{{ currentOrder.service_region_text || currentOrder.service_address || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="主服务金额">¥{{ formatAmount(currentOrder.service_amount) }}</el-descriptions-item>
                    <el-descriptions-item label="订单总额（本人）">¥{{ formatAmount(currentOrder.total_amount) }}</el-descriptions-item>
                    <el-descriptions-item label="优惠金额（本人）">¥{{ formatAmount(currentOrder.discount_amount) }}</el-descriptions-item>
                    <el-descriptions-item label="应付金额（本人）">¥{{ formatAmount(currentOrder.pay_amount) }}</el-descriptions-item>
                    <el-descriptions-item label="已付金额">
                        <span class="text-red-500 font-bold">¥{{ getDisplayPaidAmount(currentOrder) }}</span>
                    </el-descriptions-item>
                    <el-descriptions-item label="支付模式">{{ currentOrder.payment_mode_desc || '全款支付' }}</el-descriptions-item>
                    <el-descriptions-item label="付款渠道">{{ currentOrder.payment_channel_desc || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="来源">{{ currentOrder.source_desc || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="当前待支付">{{ currentOrder.need_pay_label || '无需支付' }}</el-descriptions-item>
                    <el-descriptions-item label="剩余支付时间">{{ getPayRemainText(currentOrder) }}</el-descriptions-item>
                    <el-descriptions-item label="支付超时处理">{{ currentOrder.pay_timeout_action_desc || '-' }}</el-descriptions-item>
                    <el-descriptions-item v-if="Number(currentOrder.deposit_amount || 0) > 0" label="定金金额">¥{{ formatAmount(currentOrder.deposit_amount) }}</el-descriptions-item>
                    <el-descriptions-item v-if="Number(currentOrder.balance_amount || 0) > 0" label="尾款金额">¥{{ formatAmount(currentOrder.balance_amount) }}</el-descriptions-item>
                    <el-descriptions-item label="待付金额">¥{{ formatAmount(currentOrder.unpaid_amount) }}</el-descriptions-item>
                    <el-descriptions-item label="支付方式">{{ currentOrder.pay_type_desc || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="支付状态">
                        {{ currentOrder.pay_status_display_desc || currentOrder.pay_status_desc || '-' }}
                    </el-descriptions-item>
                    <el-descriptions-item label="线下凭证" :span="2">
                        <el-image
                            v-if="currentOrder.pay_voucher"
                            :src="currentOrder.pay_voucher"
                            fit="contain"
                            style="width: 100%; max-height: 260px"
                        />
                        <span v-else>-</span>
                    </el-descriptions-item>
                    <el-descriptions-item label="凭证状态">{{ currentOrder.pay_voucher_status_desc || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="审核备注">{{ currentOrder.pay_voucher_audit_remark || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="用户备注" :span="2">{{ currentOrder.user_remark || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="管理备注" :span="2">{{ currentOrder.admin_remark || '-' }}</el-descriptions-item>
                </el-descriptions>

                <div v-if="currentOrder.receipt_requests?.length" class="mt-4">
                    <h4 class="font-bold mb-2">收款凭证与审核记录</h4>
                    <el-table :data="currentOrder.receipt_requests" border size="small">
                        <el-table-column prop="phase_desc" label="阶段" width="80" />
                        <el-table-column label="金额" width="100">
                            <template #default="{ row }">¥{{ formatAmount(row.amount) }}</template>
                        </el-table-column>
                        <el-table-column label="收款归属" width="110">
                            <template #default="{ row }">
                                <el-tag size="small" :type="row.collection_owner === 1 ? 'primary' : 'warning'">
                                    {{ row.collection_owner === 1 ? '平台收款' : '人员代收' }}
                                </el-tag>
                            </template>
                        </el-table-column>
                        <el-table-column label="来源" width="110">
                            <template #default="{ row }">{{ row.submit_role_desc || '-' }}</template>
                        </el-table-column>
                        <el-table-column label="凭证" width="80">
                            <template #default="{ row }">
                                <el-image
                                    v-if="row.pay_voucher"
                                    :src="row.pay_voucher"
                                    :preview-src-list="[row.pay_voucher]"
                                    preview-teleported
                                    style="width: 48px; height: 48px; border-radius: 4px"
                                />
                                <span v-else class="text-gray-400">-</span>
                            </template>
                        </el-table-column>
                        <el-table-column label="状态" width="90">
                            <template #default="{ row }">
                                <el-tag size="small" :type="getReceiptStatusType(row.status)">
                                    {{ row.status_desc }}
                                </el-tag>
                            </template>
                        </el-table-column>
                        <el-table-column prop="reason" label="处理备注" min-width="140" />
                    </el-table>
                </div>

                <div class="confirm-letter-entry mt-4">
                    <div class="confirm-letter-entry__main">
                        <div class="confirm-letter-entry__title">档期确认函</div>
                        <div class="confirm-letter-entry__desc">{{ currentOrderConfirmLetterHint }}</div>
                    </div>
                    <el-button type="warning" plain @click="openConfirmLetterForCurrentOrder">
                        打开档期确认函
                    </el-button>
                </div>

                <div class="confirm-letter-entry mt-4">
                    <div class="confirm-letter-entry__main">
                        <div class="confirm-letter-entry__title">婚礼方案装配台</div>
                        <div class="confirm-letter-entry__desc">问卷吸取、母版套用、听觉彩排与 A4 流程单。</div>
                    </div>
                    <el-button type="primary" plain @click="handleWeddingWorkspace(currentOrder)">
                        打开婚礼方案
                    </el-button>
                </div>

                <div class="service-project-panel mt-4">
                    <div class="service-project-panel__header">
                        <div>
                            <h4 class="service-project-panel__title">服务项目</h4>
                            <div class="service-project-panel__summary">{{ currentServiceSummaryText }}</div>
                        </div>
                    </div>

                    <div v-if="currentPrimaryItem" class="service-project-main">
                        <div class="service-project-main__header">
                            <div class="service-project-main__copy">
                                <div class="service-project-main__label">主套餐</div>
                                <div class="service-project-main__title">{{ currentPrimaryTitle }}</div>
                            </div>
                            <div class="service-project-main__aside">
                                <div class="service-project-main__price">{{ currentPrimaryPriceText }}</div>
                                <el-tag
                                    size="small"
                                    :type="getItemStatusType(Number(currentPrimaryItem?.item_status || 0))"
                                >
                                    {{ getItemStatusText(Number(currentPrimaryItem?.item_status || 0)) }}
                                </el-tag>
                            </div>
                        </div>

                        <div class="service-project-main__meta-grid">
                            <div
                                v-for="meta in currentPrimaryMetaList"
                                :key="meta.label"
                                class="service-project-main__meta-card"
                            >
                                <span class="service-project-main__meta-label">{{ meta.label }}</span>
                                <strong class="service-project-main__meta-value">{{ meta.value }}</strong>
                            </div>
                        </div>

                        <div v-if="currentPrimaryDescription" class="service-project-main__desc">
                            {{ currentPrimaryDescription }}
                        </div>

                        <div class="service-project-main__address">
                            <span>服务地址</span>
                            <strong>{{ currentPrimaryAddress }}</strong>
                        </div>
                    </div>
                    <div v-else class="service-project-empty">当前订单暂无主套餐信息</div>

                    <div v-if="currentAddonRows.length" class="service-project-group">
                        <div class="service-project-group__header">
                            <span class="service-project-group__title">附加服务</span>
                            <span class="service-project-group__count">{{ currentAddonRows.length }} 项</span>
                        </div>
                        <div class="service-project-grid">
                            <div
                                v-for="row in currentAddonRows"
                                :key="row.key"
                                class="service-sub-card service-sub-card--addon"
                            >
                                <div class="service-sub-card__header">
                                    <div class="service-sub-card__title-row">
                                        <span class="service-sub-card__title">{{ row.title }}</span>
                                        <el-tag size="small" :type="row.typeTagType">{{ row.typeText }}</el-tag>
                                    </div>
                                    <span class="service-sub-card__price">{{ row.priceText }}</span>
                                </div>
                                <div v-if="row.metaText" class="service-sub-card__meta">{{ row.metaText }}</div>
                                <div v-if="row.description" class="service-sub-card__desc">{{ row.description }}</div>
                            </div>
                        </div>
                    </div>

                    <div v-if="currentRelatedRows.length" class="service-project-group">
                        <div class="service-project-group__header">
                            <span class="service-project-group__title">协作服务</span>
                            <span class="service-project-group__count">{{ currentRelatedRows.length }} 项</span>
                        </div>
                        <div class="service-project-grid">
                            <div
                                v-for="row in currentRelatedRows"
                                :key="row.key"
                                class="service-sub-card service-sub-card--related"
                            >
                                <div class="service-sub-card__header">
                                    <div class="service-sub-card__title-row">
                                        <span class="service-sub-card__title">{{ row.title }}</span>
                                        <el-tag size="small" :type="row.typeTagType">{{ row.typeText }}</el-tag>
                                        <el-tag
                                            v-if="row.statusText"
                                            size="small"
                                            :type="row.statusType || 'info'"
                                        >
                                            {{ row.statusText }}
                                        </el-tag>
                                    </div>
                                    <span class="service-sub-card__price">{{ row.priceText }}</span>
                                </div>
                                <div v-if="row.metaText" class="service-sub-card__meta">{{ row.metaText }}</div>
                                <div v-if="row.description" class="service-sub-card__desc">{{ row.description }}</div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="mt-4" v-if="currentOrder.payments && currentOrder.payments.length > 0">
                    <h4 class="font-bold mb-2">支付记录</h4>
                    <el-table :data="currentOrder.payments" border size="small">
                        <el-table-column label="流水号" prop="payment_sn" min-width="180" />
                        <el-table-column label="支付阶段" min-width="90">
                            <template #default="{ row }">{{ row.pay_type_desc || '-' }}</template>
                        </el-table-column>
                        <el-table-column label="支付方式" min-width="100">
                            <template #default="{ row }">{{ row.pay_way_desc || '-' }}</template>
                        </el-table-column>
                        <el-table-column label="支付金额" min-width="100">
                            <template #default="{ row }">¥{{ row.pay_amount }}</template>
                        </el-table-column>
                        <el-table-column label="支付状态" min-width="100">
                            <template #default="{ row }">{{ row.pay_status_desc || '-' }}</template>
                        </el-table-column>
                        <el-table-column label="支付时间" min-width="160">
                            <template #default="{ row }">{{ formatPayTime(row.pay_time) }}</template>
                        </el-table-column>
                    </el-table>
                </div>

                <div class="mt-4" v-if="currentOrder.logs && currentOrder.logs.length > 0">
                    <h4 class="font-bold mb-2">操作日志</h4>
                    <el-timeline>
                        <el-timeline-item v-for="log in currentOrder.logs" :key="log.id" :timestamp="log.create_time" placement="top">
                            <span class="text-gray-500">[{{ log.operator_type_desc }}]</span>
                            {{ log.content }}
                        </el-timeline-item>
                    </el-timeline>
                </div>
            </div>
        </el-dialog>

        <el-dialog v-model="directRescheduleVisible" title="订单改期" width="520px">
            <el-form
                ref="directRescheduleFormRef"
                :model="directRescheduleForm"
                :rules="directRescheduleRules"
                label-width="96px"
            >
                <el-form-item label="订单编号">
                    <span>{{ directRescheduleForm.order_sn || '-' }}</span>
                </el-form-item>
                <el-form-item label="当前日期">
                    <span>{{ directRescheduleForm.current_service_date || '-' }}</span>
                </el-form-item>
                <el-form-item label="新服务日期" prop="service_date">
                    <el-date-picker
                        v-model="directRescheduleForm.service_date"
                        type="date"
                        value-format="YYYY-MM-DD"
                        placeholder="请选择新服务日期"
                        :disabled-date="disableTodayAndPastDate"
                        class="w-full"
                    />
                </el-form-item>
                <el-form-item label="改期原因" prop="reason">
                    <el-input
                        v-model="directRescheduleForm.reason"
                        type="textarea"
                        :rows="3"
                        maxlength="255"
                        show-word-limit
                        placeholder="请输入改期原因"
                    />
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="directRescheduleVisible = false">取消</el-button>
                <el-button type="primary" :loading="directRescheduleSubmitting" @click="submitDirectReschedule">
                    确认改期
                </el-button>
            </template>
        </el-dialog>

        <confirm-letter-modal
            v-model="confirmLetterVisible"
            :order-data="confirmLetterOrder"
            :staff-mode="true"
            :fetch-history-api="myScheduleConfirmLetterHistory"
            :generate-api="myScheduleConfirmLetterGenerate"
            :fetch-detail-api="myScheduleConfirmLetterDetail"
            :regenerate-assets-api="myScheduleConfirmLetterAssets"
            @changed="refreshOrderData"
        />
    </admin-page-shell>
</template>

<script setup lang="ts" name="staffCenterOrder">
import { formatMoney } from '@shared/utils/format'
import type { FormInstance, FormRules } from 'element-plus'
import { ElMessageBox } from 'element-plus'
import { computed, onActivated, onDeactivated, onUnmounted, reactive, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { confirmHandover } from '@/components/order/confirm-handover'

import {
    myOrderAddCommercial,
    myOrderAddOffline,
    myOrderAddonConfig,
    myOrderBindUser,
    myOrderCancel,
    myOrderComplete,
    myOrderConfirm,
    myOrderDetail,
    myOrderDirectReschedule,
    myOrderEstimateOffline,
    myOrderOfflineMainPackages,
    myOrderOfflineRoleCandidates,
    myOrders,
    myOrderStartService,
    myOrderStatistics,
    myOrderUploadOfflineVoucher,
    myProfile,
    myScheduleConfirmLetterAssets,
    myScheduleConfirmLetterDetail,
    myScheduleConfirmLetterGenerate,
    myScheduleConfirmLetterHistory
} from '@/api/staff-center'
import OfflineOrderDrawer from '@/components/order/offline-order-drawer.vue'
import { getOrderStatusTagType } from '@/enums/orderEnums'
import { usePaging } from '@/hooks/usePaging'
import { getRoutePath } from '@/router'
import feedback from '@/utils/feedback'
import { timeFormat } from '@/utils/util'
import BindOrderUserModal from '@/views/order/lists/components/dialogs/BindOrderUserModal.vue'
import ConfirmLetterModal from '@/views/order/lists/components/dialogs/ConfirmLetterModal.vue'
import UploadOfflineVoucherModal from '@/views/order/lists/components/dialogs/UploadOfflineVoucherModal.vue'

const router = useRouter()
const questionnairePath = computed(() => getRoutePath('ops.staff/myCoupleQuestionnaireConfig') || '/staff-center/couple-questionnaire')
const weddingWorkspacePath = computed(
    () => getRoutePath('ops.weddingWorkspace/orderLists') || '/staff-center/wedding-workspace'
)

const queryParams = reactive({
    order_sn: '',
    contact_name: '',
    contact_mobile: '',
    order_status: '' as number | string,
    biz_scope: 'all',
    start_time: '',
    end_time: ''
})

const createTimeRange = computed<string[]>({
    get: () => {
        if (!queryParams.start_time || !queryParams.end_time) {
            return []
        }
        return [queryParams.start_time, queryParams.end_time]
    },
    set: (value) => {
        queryParams.start_time = value?.[0] || ''
        queryParams.end_time = value?.[1] || ''
    }
})

const statistics = ref<any>({})
const detailVisible = ref(false)
const currentOrder = ref<any>(null)
const confirmLetterVisible = ref(false)
const confirmLetterOpeningId = ref(0)
const confirmLetterOrder = ref<any>(null)
const countdownNowTs = ref(Date.now())
const offlineDrawerVisible = ref(false)
const offlineDrawerEntryType = ref<'normal' | 'commercial'>('normal')
const voucherModalVisible = ref(false)
const voucherOrder = ref<any>(null)
const bindUserModalVisible = ref(false)
const bindUserOrder = ref<any>(null)
const currentStaffMainOption = ref<{ id: number; name: string } | null>(null)
const directRescheduleVisible = ref(false)
const directRescheduleSubmitting = ref(false)
const directRescheduleFormRef = ref<FormInstance>()
const directRescheduleForm = reactive({
    id: 0,
    order_sn: '',
    current_service_date: '',
    service_date: '',
    reason: ''
})
const directRescheduleRules = reactive<FormRules>({
    service_date: [{ required: true, message: '请选择新服务日期', trigger: 'change' }],
    reason: [{ max: 255, message: '改期原因最多255个字符', trigger: 'blur' }]
})
let countdownTimer: ReturnType<typeof setInterval> | null = null
let countdownRefreshing = false

const { pager, getLists, resetPage, resetParams } = usePaging({
    fetchFun: myOrders,
    params: queryParams
})

const compactStatusItems = computed(() => [
    { label: '待确认', status: 0, count: getStatusCount(0), valueClass: 'text-yellow-500' },
    { label: '待支付', status: 1, count: getStatusCount(1), valueClass: 'text-orange-500' },
    { label: '待服务', status: 2, count: getStatusCount(2), valueClass: 'text-blue-500' },
    { label: '服务中', status: 3, count: getStatusCount(3), valueClass: 'text-purple-500' },
    { label: '已完成', status: 4, count: getStatusCount(4), valueClass: 'text-green-500' },
    { label: '已评价', status: 5, count: getStatusCount(5), valueClass: 'text-emerald-500' },
    { label: '已取消', status: 6, count: getStatusCount(6), valueClass: 'text-gray-500' },
    { label: '退款中', status: 10, count: getStatusCount(10), valueClass: 'text-cyan-500' },
    { label: '已退款', status: 8, count: getStatusCount(8), valueClass: 'text-red-500' }
])

const getStatistics = async () => {
    statistics.value = (await myOrderStatistics({ biz_scope: queryParams.biz_scope })) || {}
}

const handleBizScopeChange = () => {
    resetPage()
    getStatistics()
}

const loadCurrentStaffMainOption = async () => {
    if (Number(currentStaffMainOption.value?.id || 0) > 0) {
        return
    }
    const profile = await myProfile()
    const staffId = Number(profile?.id || 0)
    if (staffId <= 0) {
        feedback.msgError('当前账号未绑定服务人员档案')
        return
    }
    currentStaffMainOption.value = {
        id: staffId,
        name: String(profile?.name || `服务人员${staffId}`)
    }
}

const getStatusCount = (status: number) => {
    const item = statistics.value?.status_counts?.find((s: any) => s.status === status)
    if (item) return item.count

    const keyMap: Record<number, string> = {
        0: 'pending_confirm',
        1: 'pending_pay',
        2: 'paid',
        3: 'in_service',
        4: 'completed',
        5: 'reviewed',
        6: 'cancelled',
        7: 'paused',
        8: 'refunded',
        9: 'user_deleted',
        10: 'refunding'
    }

    const key = keyMap[status]
    return key && statistics.value && statistics.value[key] !== undefined ? Number(statistics.value[key] || 0) : 0
}

const getStatusType = (
    status: number
): 'warning' | 'primary' | 'info' | 'success' | 'danger' => getOrderStatusTagType(status)

const formatPayTime = (ts: number | string | undefined) => {
    const val = Number(ts || 0)
    return val > 0 ? timeFormat(val, 'yyyy-mm-dd hh:MM:ss') : '-'
}

const getPayStatusType = (
    statusKey: string,
    payStatus?: number
): 'warning' | 'primary' | 'info' | 'success' | 'danger' => {
    const keyTypes: Record<string, 'warning' | 'primary' | 'info' | 'success' | 'danger'> = {
        unpaid: 'info',
        deposit_paid: 'warning',
        paid: 'success',
        partial_refund: 'warning',
        full_refund: 'danger'
    }

    const normalizedKey = String(statusKey || '').trim()
    if (normalizedKey && keyTypes[normalizedKey]) {
        return keyTypes[normalizedKey]
    }

    const payStatusTypes: Record<number, 'warning' | 'primary' | 'info' | 'success' | 'danger'> = {
        0: 'info',
        1: 'success',
        2: 'warning',
        3: 'danger'
    }

    return payStatusTypes[Number(payStatus ?? 0)] || 'info'
}

const getDisplayContactName = (order: any) => {
    return order?.contact_name || order?.user?.nickname || '-'
}

const getDisplayContactMobile = (order: any) => {
    return order?.contact_mobile || order?.user?.mobile || '-'
}

const getDisplayServiceDate = (order: any) => {
    if (order?.service_date) return order.service_date
    const dates = (order?.items || [])
        .map((item: any) => item.service_date || item.schedule_date)
        .filter(Boolean)
    return dates.length ? Array.from(new Set(dates)).join('、') : '-'
}

const getDisplayPaidAmount = (order: any) => {
    return formatMoney(order?.paid_amount)
}

const formatAmount = (amount: number | string | undefined) => {
    return formatMoney(amount)
}

const getItemQuantity = (item: any) => Math.max(Number(item?.quantity || 1), 1)

const getItemDisplayAmount = (item: any) => {
    const subtotal = Number(item?.subtotal)
    if (Number.isFinite(subtotal) && subtotal >= 0) {
        return subtotal
    }

    return Math.max(Number(item?.price || 0) * getItemQuantity(item), 0)
}

const formatCountdown = (seconds: number | string | undefined) => {
    const total = Math.max(Number(seconds || 0), 0)
    if (total <= 0) return '已超时，等待系统处理'
    const hours = Math.floor(total / 3600)
    const minutes = Math.floor((total % 3600) / 60)
    const remainSeconds = total % 60
    return `${String(hours).padStart(2, '0')}:${String(minutes).padStart(2, '0')}:${String(remainSeconds).padStart(2, '0')}`
}

const buildExpireAt = (deadlineTime: number | string | undefined, remainSeconds: number | string | undefined) => {
    if (Number(deadlineTime || 0) <= 0) return 0
    return Date.now() + Math.max(Number(remainSeconds || 0), 0) * 1000
}

const syncRowCountdownTargets = (row: any) => {
    if (!row) return
    row.__confirmExpireAt = buildExpireAt(row.confirm_deadline_time, row.confirm_remain_seconds)
    row.__payExpireAt = buildExpireAt(row.pay_deadline_time, row.pay_remain_seconds)
}

const ensureRowCountdownTargets = (row: any) => {
    if (!row) return
    if (Number(row?.confirm_deadline_time || 0) > 0 && typeof row.__confirmExpireAt !== 'number') {
        row.__confirmExpireAt = buildExpireAt(row.confirm_deadline_time, row.confirm_remain_seconds)
    }
    if (Number(row?.pay_deadline_time || 0) > 0 && typeof row.__payExpireAt !== 'number') {
        row.__payExpireAt = buildExpireAt(row.pay_deadline_time, row.pay_remain_seconds)
    }
}

const getLiveRemainSeconds = (row: any, deadlineField: 'confirm_deadline_time' | 'pay_deadline_time', expireField: '__confirmExpireAt' | '__payExpireAt') => {
    void countdownNowTs.value
    ensureRowCountdownTargets(row)
    if (Number(row?.[deadlineField] || 0) <= 0) return 0
    const expireAt = Number(row?.[expireField] || 0)
    if (expireAt <= 0) return 0
    return Math.max(Math.ceil((expireAt - countdownNowTs.value) / 1000), 0)
}

const hasActiveCountdown = (row: any) =>
    getLiveRemainSeconds(row, 'confirm_deadline_time', '__confirmExpireAt') > 0 ||
    getLiveRemainSeconds(row, 'pay_deadline_time', '__payExpireAt') > 0

const hasExpiredCountdown = (row: any) =>
    (Number(row?.confirm_deadline_time || 0) > 0 &&
        getLiveRemainSeconds(row, 'confirm_deadline_time', '__confirmExpireAt') <= 0) ||
    (Number(row?.pay_deadline_time || 0) > 0 &&
        getLiveRemainSeconds(row, 'pay_deadline_time', '__payExpireAt') <= 0)

const clearCountdownTimer = () => {
    if (countdownTimer) {
        clearInterval(countdownTimer)
        countdownTimer = null
    }
}

const refreshCountdownDrivenData = async () => {
    if (countdownRefreshing) return
    countdownRefreshing = true
    try {
        await Promise.all([getLists(), getStatistics()])
        if (detailVisible.value && Number(currentOrder.value?.id || 0) > 0) {
            currentOrder.value = await myOrderDetail({ id: currentOrder.value.id })
        }
    } finally {
        countdownRefreshing = false
    }
}

const hasAnyActiveCountdown = () =>
    (pager.lists || []).some((row: any) => hasActiveCountdown(row)) || hasActiveCountdown(currentOrder.value)

const hasAnyExpiredCountdown = () =>
    (pager.lists || []).some((row: any) => hasExpiredCountdown(row)) || hasExpiredCountdown(currentOrder.value)

const startCountdownTimer = () => {
    clearCountdownTimer()
    countdownNowTs.value = Date.now()

    if (hasAnyExpiredCountdown()) {
        refreshCountdownDrivenData()
        return
    }

    if (!hasAnyActiveCountdown()) {
        return
    }

    countdownTimer = setInterval(() => {
        countdownNowTs.value = Date.now()

        if (hasAnyExpiredCountdown()) {
            clearCountdownTimer()
            refreshCountdownDrivenData()
            return
        }

        if (!hasAnyActiveCountdown()) {
            clearCountdownTimer()
        }
    }, 1000)
}

const getConfirmRemainText = (row: any) => {
    if (Number(row?.confirm_deadline_time || 0) <= 0) return '-'
    return formatCountdown(getLiveRemainSeconds(row, 'confirm_deadline_time', '__confirmExpireAt'))
}

const getPayRemainText = (row: any) => {
    if (Number(row?.pay_deadline_time || 0) <= 0) return '-'
    return formatCountdown(getLiveRemainSeconds(row, 'pay_deadline_time', '__payExpireAt'))
}

const isMaskedItem = (item: any) => {
    return item?.package_name === '--'
}

const getItemStatusText = (status: number) => {
    const map: Record<number, string> = { 0: '待服务', 1: '服务中', 2: '已完成', 3: '已取消' }
    return map[status] || '-'
}

const getItemStatusType = (status: number): 'warning' | 'primary' | 'success' | 'info' | 'danger' => {
    const map: Record<number, 'warning' | 'primary' | 'success' | 'info' | 'danger'> = {
        0: 'warning',
        1: 'primary',
        2: 'success',
        3: 'info'
    }
    return map[status] || 'info'
}

type ServiceDetailRow = {
    key: string
    title: string
    typeText: string
    typeTagType: 'warning' | 'success' | 'primary' | 'info'
    description: string
    metaText: string
    priceText: string
    statusText?: string
    statusType?: 'warning' | 'primary' | 'success' | 'info' | 'danger'
}

const currentOrderItems = computed(() => {
    const items = currentOrder.value?.items
    return Array.isArray(items) ? items : []
})

const currentPrimaryItem = computed(() =>
    currentOrderItems.value.find((item: any) => Number(item?.item_type || 1) === 1) || null
)

const currentPrimaryMasked = computed(() => isMaskedItem(currentPrimaryItem.value))

const currentPrimaryTitle = computed(() => {
    if (currentPrimaryMasked.value) return '已脱敏服务项'
    return (
        String(
            currentPrimaryItem.value?.package_name || currentPrimaryItem.value?.package?.name || '待确认主套餐'
        ).trim() || '待确认主套餐'
    )
})

const currentPrimaryPriceText = computed(() =>
    currentPrimaryMasked.value ? '--' : `¥${formatAmount(getItemDisplayAmount(currentPrimaryItem.value))}`
)

const currentPrimaryDescription = computed(() => {
    if (currentPrimaryMasked.value) {
        return '仅展示履约结构，具体服务内容已脱敏。'
    }

    return String(
        currentPrimaryItem.value?.package_description || currentPrimaryItem.value?.package?.description || ''
    ).trim()
})

const currentPrimaryMetaList = computed(() => [
    {
        label: '服务人员',
        value: String(currentPrimaryItem.value?.staff_name || currentPrimaryItem.value?.staff?.name || '待分配服务人员').trim() || '待分配服务人员'
    },
    {
        label: '服务日期',
        value: currentPrimaryItem.value?.service_date || currentOrder.value?.service_date || '-'
    },
    {
        label: '服务地区',
        value: currentOrder.value?.service_region_text || currentOrder.value?.service_address || '-'
    },
    {
        label: '数量',
        value: currentPrimaryMasked.value ? '--' : `x${getItemQuantity(currentPrimaryItem.value)}`
    }
])

const currentPrimaryAddress = computed(() =>
    currentPrimaryMasked.value ? '--' : currentOrder.value?.service_address || currentOrder.value?.service_region_text || '-'
)

const getDetailItemDescription = (item: any, masked = false) => {
    if (masked) {
        return '仅展示履约结构，具体明细已脱敏。'
    }

    const parts: string[] = []
    const description = String(item?.package_description || item?.package?.description || '').trim()
    if (description) {
        parts.push(description)
    }

    const quantity = getItemQuantity(item)
    if (quantity > 1) {
        parts.push(`数量 x${quantity}`)
    }

    return parts.join(' · ')
}

const buildServiceRowKey = (
    kind: string,
    title: string,
    amount: number,
    quantity: number,
    extra = ''
) => `${kind}:${String(title || '').trim()}:${formatAmount(amount)}:${quantity}:${extra}`

const currentRelatedRows = computed<ServiceDetailRow[]>(() =>
    currentOrderItems.value
        .filter((item: any) => Number(item?.item_type || 1) === 3)
        .map((item: any) => {
            const masked = isMaskedItem(item)
            const amount = getItemDisplayAmount(item)
            const quantity = getItemQuantity(item)
            const staffName = String(item?.staff_name || item?.staff?.name || '').trim()
            const roleLabel = String(item?.item_meta?.role_label || '').trim() || '协作服务'
            return {
                key: buildServiceRowKey('related', `${roleLabel}:${staffName}`, amount, quantity, item?.service_date || ''),
                title: masked ? '已脱敏协作服务' : staffName ? `${roleLabel} · ${staffName}` : roleLabel,
                typeText: '协作服务',
                typeTagType: 'success',
                description: getDetailItemDescription(item, masked),
                metaText: masked ? '已脱敏' : [item?.service_date, `数量 x${quantity}`].filter(Boolean).join(' · '),
                priceText: masked ? '--' : `¥${formatAmount(amount)}`,
                statusText: getItemStatusText(Number(item?.item_status || 0)),
                statusType: getItemStatusType(Number(item?.item_status || 0))
            }
        })
)

const currentAddonRows = computed<ServiceDetailRow[]>(() => {
    const rows: ServiceDetailRow[] = []
    currentOrderItems.value.forEach((item: any) => {
        const masked = isMaskedItem(item)
        if (masked) return
        if (Number(item?.item_type || 1) === 2) {
            const price = Number(item?.price || 0)
            const quantity = getItemQuantity(item)
            rows.push({
                key: `legacy-addon-${item.id || 0}`,
                title: String(item?.package_name || item?.item_meta?.label || '附加项').trim() || '附加项',
                typeText: '附加项',
                typeTagType: 'warning',
                description: getDetailItemDescription(item, false),
                metaText: `数量 x${quantity} · 单价 ¥${formatAmount(price)}`,
                priceText: `¥${formatAmount(item?.subtotal || price * quantity)}`
            })
            return
        }
        if (!Array.isArray(item?.addons)) return
        item.addons.forEach((addon: any, idx: number) => {
            const price = Number(addon?.price || 0)
            const qty = Math.max(Number(addon?.quantity || 1), 1)
            const amount = Number(addon?.subtotal ?? price * qty)
            rows.push({
                key: `addon-${item.id || 0}-${addon?.id || idx}`,
                title: String(addon?.addon_name || addon?.name || '附加服务'),
                typeText: '附加项',
                typeTagType: 'warning',
                description: String(addon?.description || ''),
                metaText: `数量 x${qty} · 单价 ¥${formatAmount(price)}`,
                priceText: `¥${formatAmount(amount)}`
            })
        })
    })
    return rows
})

const currentServiceSummaryText = computed(() => {
    const parts = [currentPrimaryItem.value ? '1 个主套餐' : '0 个主套餐']

    if (currentAddonRows.value.length) {
        parts.push(`${currentAddonRows.value.length} 个附加项`)
    }

    if (currentRelatedRows.value.length) {
        parts.push(`${currentRelatedRows.value.length} 个协作服务`)
    }

    return parts.join(' · ')
})

const canCurrentUploadVoucher = computed(() => {
    const order = currentOrder.value
    return Boolean(order?.can_upload_offline_voucher || order?.can_submit_receipt)
})

const getReceiptStatusType = (status: number): 'warning' | 'success' | 'danger' => {
    const map: Record<number, 'warning' | 'success' | 'danger'> = { 0: 'warning', 1: 'success', 2: 'danger' }
    return map[Number(status)] || 'warning'
}

const openOrderDetail = async (id: number) => {
    if (!id) return
    currentOrder.value = await myOrderDetail({ id })
    detailVisible.value = true
}

const handleDetail = async (row: any) => {
    await openOrderDetail(Number(row.id || 0))
}

const handleQuestionnaireTasks = (row?: any) => {
    router.push({
        path: questionnairePath.value,
        query: {
            tab: 'tasks',
            ...(row?.order_sn ? { keyword: String(row.order_sn) } : {})
        }
    })
}

const handleWeddingWorkspace = (row?: any) => {
    const orderId = Number(row?.id || row?.order_id || 0)
    if (orderId <= 0) {
        return
    }
    router.push({
        path: weddingWorkspacePath.value,
        query: { order_id: orderId }
    })
}

const currentOrderConfirmLetterHint = computed(() => {
    const candidates = currentOrder.value?.schedule_confirm_letter?.candidates
    const versions = Array.isArray(candidates) ? candidates[0]?.versions : []
    if (Array.isArray(versions) && versions.length > 0) {
        return `可用海报名片模板 ${versions.length} 个，可直接按当前订单生成朋友圈档期确认函。`
    }
    return '打开后可使用你已启用的海报模板版本生成档期确认函。'
})

const handleConfirmLetter = async (row: any) => {
    const orderId = Number(row?.id || 0)
    if (orderId <= 0) {
        return
    }
    confirmLetterOpeningId.value = orderId
    try {
        confirmLetterOrder.value = await myOrderDetail({ id: orderId })
        confirmLetterVisible.value = true
    } finally {
        confirmLetterOpeningId.value = 0
    }
}

const openConfirmLetterForCurrentOrder = () => {
    if (!currentOrder.value) {
        return
    }
    confirmLetterOrder.value = currentOrder.value
    confirmLetterVisible.value = true
}

const handleOpenOfflineDrawer = async (entryType: 'normal' | 'commercial' = 'normal') => {
    await loadCurrentStaffMainOption()
    if (Number(currentStaffMainOption.value?.id || 0) <= 0) {
        return
    }
    offlineDrawerEntryType.value = entryType
    offlineDrawerVisible.value = true
}

const handleUploadVoucher = (row: any) => {
    voucherOrder.value = row
    voucherModalVisible.value = true
}

const handleBindUser = (row: any) => {
    bindUserOrder.value = row
    bindUserModalVisible.value = true
}

const handleCancelOrder = async (row: any) => {
    let reason = ''
    try {
        const result = await ElMessageBox.prompt('可填写取消原因（选填）', '取消订单', {
            confirmButtonText: '确认取消',
            cancelButtonText: '暂不取消',
            inputType: 'textarea',
            inputPlaceholder: '取消原因（选填）'
        })
        reason = String(result.value || '').trim()
    } catch {
        return
    }
    await myOrderCancel({ id: row.id, reason })
    feedback.msgSuccess('订单已取消，预占档期已释放')
    await refreshOrderData()
}

const handleConfirm = async (row: any) => {
    await feedback.confirm('确认该订单后，将确认当前服务人员名下的全部待确认项目，是否继续？')
    await myOrderConfirm({ id: row.id })
    feedback.msgSuccess('确认成功')
    await refreshOrderData()
}

const filterPendingConfirmOrders = () => {
    queryParams.order_status = 0
    resetPage()
}

const applyOrderStatusFilter = (status: number) => {
    if (queryParams.order_status !== '' && Number(queryParams.order_status) === status) {
        queryParams.order_status = ''
    } else {
        queryParams.order_status = status
    }
    resetPage()
}

const refreshOrderData = async () => {
    await Promise.all([getLists(), getStatistics()])
    if (detailVisible.value && Number(currentOrder.value?.id || 0) > 0) {
        currentOrder.value = await myOrderDetail({ id: currentOrder.value.id })
    }
}

const handleStartService = async (row: any) => {
    await feedback.confirm('确定要开始服务吗？')
    await myOrderStartService({ id: row.id })
    feedback.msgSuccess('操作成功')
    getLists()
    getStatistics()
}

const handleComplete = async (row: any) => {
    const handover = await confirmHandover(await myOrderDetail({ id: row.id }))
    if (!handover) return
    await myOrderComplete(handover)
    feedback.msgSuccess('操作成功')
    getLists()
    getStatistics()
}

const disableTodayAndPastDate = (date: Date) => {
    const today = new Date()
    today.setHours(0, 0, 0, 0)
    return date.getTime() <= today.getTime()
}

const handleDirectReschedule = (row: any) => {
    directRescheduleForm.id = Number(row.id || 0)
    directRescheduleForm.order_sn = row.order_sn || ''
    directRescheduleForm.current_service_date = row.service_date || ''
    directRescheduleForm.service_date = ''
    directRescheduleForm.reason = ''
    directRescheduleVisible.value = true
    directRescheduleFormRef.value?.clearValidate()
}

const submitDirectReschedule = async () => {
    await directRescheduleFormRef.value?.validate()
    if (directRescheduleForm.service_date === directRescheduleForm.current_service_date) {
        feedback.msgError('新服务日期不能与当前服务日期相同')
        return
    }

    directRescheduleSubmitting.value = true
    try {
        await myOrderDirectReschedule({
            id: directRescheduleForm.id,
            service_date: directRescheduleForm.service_date,
            reason: directRescheduleForm.reason
        })
        feedback.msgSuccess('改期成功')
        directRescheduleVisible.value = false
        await Promise.all([getLists(), getStatistics()])
        if (detailVisible.value && Number(currentOrder.value?.id || 0) === directRescheduleForm.id) {
            currentOrder.value = await myOrderDetail({ id: directRescheduleForm.id })
        }
    } finally {
        directRescheduleSubmitting.value = false
    }
}

onActivated(() => {
    getLists()
    getStatistics()
    loadCurrentStaffMainOption()
    startCountdownTimer()
})

onDeactivated(() => {
    clearCountdownTimer()
})

onUnmounted(() => {
    clearCountdownTimer()
})

watch(
    () => pager.lists,
    (lists) => {
        ;(lists || []).forEach((row: any) => syncRowCountdownTargets(row))
        startCountdownTimer()
    },
    { deep: false }
)

watch(
    currentOrder,
    (value) => {
        syncRowCountdownTargets(value)
        startCountdownTimer()
    },
    { deep: false }
)

getLists()
getStatistics()
</script>

<style scoped>
.staff-center-order__scope-bar {
    display: flex;
    justify-content: flex-end;
    margin-top: 10px;
}

.staff-center-order__status-strip {
    display: grid;
    grid-template-columns: repeat(9, minmax(0, 1fr));
    gap: 8px;
    margin-top: 10px;
    padding: 10px 12px;
    border: 1px solid #e5edf8;
    border-radius: 8px;
    background: #fff;
}

.staff-center-order__status-item {
    min-width: 0;
    height: 40px;
    padding: 0 10px;
    border: 0;
    border-right: 1px solid #edf2f7;
    background: transparent;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    cursor: pointer;
}

.staff-center-order__status-item:last-child {
    border-right: 0;
}

.staff-center-order__status-item span {
    font-size: 12px;
    color: #667085;
    white-space: nowrap;
}

.staff-center-order__status-item strong {
    font-size: 16px;
    line-height: 1;
}

.staff-center-order__status-item:hover {
    border-radius: 6px;
    background: #f8fafc;
}

.staff-center-order__status-item.is-active {
    border-radius: 6px;
    background: #eff6ff;
    box-shadow: inset 0 0 0 1px #93c5fd;
}

.staff-center-order__status-item.is-active span {
    color: #1d4ed8;
    font-weight: 600;
}

@media (max-width: 1024px) {
    .staff-center-order__status-strip {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }
}

.order-detail :deep(.el-descriptions__label) {
    width: 100px;
}

.service-project-panel {
    display: flex;
    flex-direction: column;
    gap: 16px;
}

.service-project-panel__header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}

.service-project-panel__title {
    margin: 0;
    font-size: 16px;
    font-weight: 700;
    color: #1f2937;
}

.service-project-panel__summary {
    margin-top: 4px;
    font-size: 12px;
    color: #6b7280;
}

.service-project-main {
    border: 1px solid #dbeafe;
    border-radius: 18px;
    padding: 18px;
    background: linear-gradient(180deg, #f8fbff 0%, #ffffff 100%);
    display: flex;
    flex-direction: column;
    gap: 16px;
}

.service-project-main__header {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 16px;
}

.service-project-main__copy {
    min-width: 0;
    flex: 1;
}

.service-project-main__label {
    display: inline-flex;
    align-items: center;
    min-height: 26px;
    padding: 0 10px;
    border-radius: 999px;
    background: #e0f2fe;
    color: #1d4ed8;
    font-size: 12px;
    font-weight: 600;
}

.service-project-main__title {
    margin-top: 10px;
    font-size: 20px;
    line-height: 1.5;
    font-weight: 700;
    color: #111827;
}

.service-project-main__aside {
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    gap: 8px;
}

.service-project-main__price {
    font-size: 24px;
    line-height: 1.2;
    font-weight: 700;
    color: #2563eb;
}

.service-project-main__meta-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
    gap: 12px;
}

.service-project-main__meta-card {
    padding: 12px 14px;
    border-radius: 14px;
    background: rgba(255, 255, 255, 0.92);
    border: 1px solid #e5edf9;
    display: flex;
    flex-direction: column;
    gap: 6px;
}

.service-project-main__meta-label {
    font-size: 12px;
    color: #9ca3af;
}

.service-project-main__meta-value {
    font-size: 14px;
    line-height: 1.6;
    color: #1f2937;
    word-break: break-word;
}

.service-project-main__desc {
    padding: 14px 16px;
    border-radius: 14px;
    background: #ffffff;
    border: 1px dashed #d9e7fb;
    font-size: 13px;
    line-height: 1.8;
    color: #6b7280;
    white-space: pre-wrap;
}

.service-project-main__address {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    font-size: 13px;
    line-height: 1.8;
    color: #6b7280;
}

.service-project-main__address strong {
    color: #374151;
    font-weight: 600;
}

.service-project-group {
    display: flex;
    flex-direction: column;
    gap: 12px;
}

.service-project-group__header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}

.service-project-group__title {
    font-size: 14px;
    font-weight: 700;
    color: #1f2937;
}

.service-project-group__count {
    font-size: 12px;
    color: #9ca3af;
}

.service-project-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
    gap: 12px;
}

.service-sub-card {
    border: 1px solid #e7edf5;
    border-radius: 16px;
    padding: 16px;
    background: #fff;
    display: flex;
    flex-direction: column;
    gap: 10px;
}

.service-sub-card--related {
    border-color: #d7f0e2;
    background: linear-gradient(180deg, #f6fffa 0%, #ffffff 100%);
}

.service-sub-card__header {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 12px;
}

.service-sub-card__title-row {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
    min-width: 0;
    flex: 1;
}

.service-sub-card__title {
    font-size: 15px;
    line-height: 1.5;
    font-weight: 600;
    color: #111827;
    word-break: break-word;
}

.service-sub-card__price {
    flex-shrink: 0;
    font-size: 18px;
    line-height: 1.4;
    font-weight: 700;
    color: #2563eb;
}

.service-sub-card__meta {
    font-size: 12px;
    line-height: 1.7;
    color: #6b7280;
}

.service-sub-card__desc {
    font-size: 13px;
    line-height: 1.8;
    color: #4b5563;
    white-space: pre-wrap;
}

.service-project-empty {
    border-radius: 14px;
    padding: 18px 20px;
    background: #f9fafb;
    border: 1px dashed #e5e7eb;
    font-size: 13px;
    color: #9ca3af;
}

.service-project-empty--sub {
    padding: 14px 16px;
}

.confirm-letter-entry {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    padding: 14px 16px;
    border: 1px solid var(--admin-color-border);
    border-radius: var(--admin-radius-sm);
    background: var(--admin-surface-card);
}

.confirm-letter-entry__main {
    min-width: 0;
}

.confirm-letter-entry__title {
    font-size: 14px;
    font-weight: 600;
    color: var(--admin-color-title);
}

.confirm-letter-entry__desc {
    margin-top: 4px;
    font-size: 12px;
    line-height: 1.6;
    color: var(--admin-color-muted);
}

@media (max-width: 640px) {
    .confirm-letter-entry {
        flex-direction: column;
        align-items: flex-start;
    }
}
</style>
