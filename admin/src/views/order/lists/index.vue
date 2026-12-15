<template>
    <admin-page-shell class="order-lists" title="订单管理">
        <!-- 顶部搜索 -->
        <template #search>
            <order-search-form
                :params="queryParams"
                @search="resetPage"
                @reset="resetParams"
                @open-offline-drawer="handleOpenOfflineDrawer"
                @open-commercial-drawer="handleOpenCommercialDrawer"
            />
        </template>

        <!-- 状态指标统计卡片 -->
        <order-status-metrics
            :statistics="statistics"
            :active-status="queryParams.order_status"
            @select-status="handleSelectStatus"
        />

        <!-- 业务口径切换 -->
        <div class="mt-4">
            <el-radio-group v-model="queryParams.biz_scope" @change="handleBizScopeChange">
                <el-radio-button value="normal">正常订单 ({{ getBizCount('normal') }})</el-radio-button>
                <el-radio-button value="commercial">商单 ({{ getBizCount('commercial') }})</el-radio-button>
                <el-radio-button value="all">全部订单 ({{ getBizCount('all') }})</el-radio-button>
            </el-radio-group>
        </div>

        <!-- 订单主表格 -->
        <div class="admin-page-section mt-4">
            <el-table class="orders" v-loading="pager.loading" :data="pager.lists">
                <el-table-column label="订单" :min-width="17">
                    <template #default="{ row }">
                        <button class="cell-link" :title="row.order_sn" @click="handleDetail(row)">{{ row.order_sn }}</button>
                        <div class="secondary">{{ row.is_commercial ? '商单' : row.source_desc }} · {{ row.create_time }}</div>
                    </template>
                </el-table-column>
                <el-table-column label="新人或客户" :min-width="16">
                    <template #default="{ row }">
                        <button class="cell-link" @click="openWedding(row)">
                            {{ row.contact_name || row.user?.nickname || (row.is_commercial ? '商单客户' : '临时客户') }}
                        </button>
                        <div class="secondary">{{ row.contact_mobile || '—' }}</div>
                    </template>
                </el-table-column>
                <el-table-column label="婚期场地" :min-width="15">
                    <template #default="{ row }">
                        <div>{{ row.service_date || '待定' }}</div>
                        <div class="secondary" :title="row.service_address">{{ row.service_address || row.service_region_text || '场地待定' }}</div>
                    </template>
                </el-table-column>
                <el-table-column label="服务" :min-width="15">
                    <template #default="{ row }">
                        <div class="single" :title="row.main_package_name">{{ row.commercial_title || row.main_package_name || '—' }}</div>
                        <div class="secondary">{{ row.main_staff_name || '待安排' }}</div>
                    </template>
                </el-table-column>
                <el-table-column label="履约" :min-width="10">
                    <template #default="{ row }">
                        <div class="single">{{ row.fulfillment_text || row.order_status_desc }}</div>
                        <div class="secondary" v-if="row.order_status === 0">{{ getConfirmRemainText(row) }}</div>
                        <div class="secondary" v-else-if="row.order_status === 1 && row.pay_deadline_time > 0 && !row.receipt_pending">{{ getPayRemainText(row) }}</div>
                    </template>
                </el-table-column>
                <el-table-column label="款项" align="right" :min-width="15">
                    <template #default="{ row }">
                        <button class="cell-link amount" :title="'已付 ¥' + row.paid_amount + '，待付 ¥' + row.unpaid_amount" @click="openFlow(row)">¥{{ row.pay_amount }}</button>
                        <div class="secondary">{{ row.collection_text || row.pay_status_display_desc }}</div>
                    </template>
                </el-table-column>
                <el-table-column label="操作" align="center" :min-width="12">
                    <template #default="{ row }">
                        <el-button v-if="canAuditVoucher(row)" link type="primary" @click="handleAuditVoucher(row)">审凭证</el-button>
                        <el-button v-else-if="row.has_pending_confirm" link type="primary" @click="handleConfirm(row)">确认</el-button>
                        <el-button v-else-if="canConfirmOfflinePay(row)" link type="primary" @click="handleConfirmOfflinePay(row)">收款</el-button>
                        <el-button v-else link type="primary" @click="handleDetail(row)">详情</el-button>
                        <el-dropdown
                            trigger="click"
                            class="inline-block ml-2 align-middle"
                            @command="(cmd: string) => handleOrderCommand(cmd, row)"
                        >
                            <el-button type="primary" link>
                                更多
                            </el-button>
                            <template #dropdown>
                                <el-dropdown-menu>
                                    <el-dropdown-item command="detail">订单详情</el-dropdown-item>
                                    <el-dropdown-item
                                        v-if="!Number(row.is_commercial)"
                                        v-perms="['ops.wedding/detail']"
                                        command="wedding360"
                                    >
                                        婚礼 360° 档案
                                    </el-dropdown-item>
                                    <el-dropdown-item
                                        v-if="!Number(row.is_commercial)"
                                        v-perms="['ops.wedding/detail']"
                                        command="weddingRelation"
                                    >
                                        婚礼关系快抽
                                    </el-dropdown-item>
                                    <el-dropdown-item v-if="!Number(row.is_commercial)" @click="handleConfirmLetter(row)" :disabled="confirmLetterOpeningId === row.id">档期海报</el-dropdown-item>
                                    <el-dropdown-item v-if="row.can_upload_offline_voucher" command="upload">上传凭证</el-dropdown-item>
                                    <el-dropdown-item v-if="canConfirmOfflinePay(row) && canAuditVoucher(row)" command="collect">确认收款</el-dropdown-item>
                                    <el-dropdown-item
                                        v-if="!Number(row.is_commercial)"
                                        command="questionnaire"
                                    >
                                        问卷任务
                                    </el-dropdown-item>
                                    <el-dropdown-item
                                        v-if="row.can_edit_unpaid"
                                        command="editUnpaid"
                                    >
                                        编辑报价/信息
                                    </el-dropdown-item>
                                    <el-dropdown-item
                                        v-if="row.can_bind_user"
                                        command="bindUser"
                                    >
                                        绑定线上用户
                                    </el-dropdown-item>
                                    <el-dropdown-item
                                        v-if="Number(row.can_direct_reschedule || 0) === 1"
                                        command="reschedule"
                                    >
                                        改期
                                    </el-dropdown-item>
                                    <el-dropdown-item
                                        v-if="row.can_staff_start"
                                        command="startService"
                                    >
                                        开始服务
                                    </el-dropdown-item>
                                    <el-dropdown-item
                                        v-if="row.can_staff_complete"
                                        command="complete"
                                    >
                                        核对完工
                                    </el-dropdown-item>
                                    <el-dropdown-item
                                        v-if="row.can_admin_refund"
                                        command="refund"
                                        divided
                                    >
                                        退款
                                    </el-dropdown-item>
                                    <el-dropdown-item
                                        v-if="row.can_admin_cancel"
                                        command="cancel"
                                        divided
                                    >
                                        取消订单
                                    </el-dropdown-item>
                                    <el-dropdown-item
                                        v-if="row.order_status === 9"
                                        command="delete"
                                        divided
                                    >
                                        删除
                                    </el-dropdown-item>
                                </el-dropdown-menu>
                            </template>
                        </el-dropdown>
                    </template>
                </el-table-column>
            </el-table>
            <div class="flex justify-end mt-4">
                <pagination v-model="pager" @change="getLists" />
            </div>
        </div>

        <!-- 线下建单抽屉 -->
        <offline-order-drawer
            v-model="offlineDrawerVisible"
            :add-offline="orderAddOffline"
            :add-commercial="orderAddCommercial"
            :initial-entry-type="offlineDrawerEntryType"
            :estimate-offline="orderEstimateOffline"
            :offline-main-packages="orderOfflineMainPackages"
            :offline-role-candidates="orderOfflineRoleCandidates"
            :get-addon-config="staffGetAddonConfig"
            :load-staff-options="staffAll"
            @created="handleOfflineCreated"
        />

        <!-- 订单详情抽屉 (原 800px 弹窗已升级为专属右侧抽屉，解耦 1000+ 行服务卡片) -->
        <order-detail-drawer
            v-model="detailVisible"
            :order="currentOrder"
            @refund="handleRefund"
            @refresh="handleModalSuccess"
            @bind-user="handleBindUser"
            @upload-voucher="handleUploadVoucher"
            @edit-unpaid="handleEditUnpaid"
            @confirm-offline-pay="handleConfirmOfflinePay"
        />

        <!-- 订单操作弹窗池 -->
        <bind-order-user-modal
            v-model="bindUserVisible"
            :order-data="bindUserForm"
            @success="handleModalSuccess"
        />

        <upload-offline-voucher-modal
            v-model="uploadVoucherVisible"
            :order-data="uploadVoucherForm"
            @success="handleModalSuccess"
        />

        <edit-unpaid-order-modal
            v-model="editUnpaidVisible"
            :order-data="editUnpaidForm"
            @success="handleModalSuccess"
        />

        <!-- 档期确认海报生成对话框 -->
        <ConfirmLetterModal v-model="confirmLetterVisible" :order-data="currentOrder" />

        <!-- 独立解耦的业务弹窗池 -->
        <wedding-relation-drawer
            v-model="weddingRelationVisible"
            :order-id="weddingRelationOrderId"
            @updated="handleModalSuccess"
        />
        <voucher-audit-modal
            v-model="auditVisible"
            :order-data="auditForm"
            @success="handleModalSuccess"
        />

        <offline-pay-confirm-modal
            v-model="confirmPayVisible"
            :pay-data="confirmPayForm"
            @success="handleModalSuccess"
        />

        <order-cancel-modal
            v-model="cancelVisible"
            :order-id="cancelForm.id"
            :order-sn="cancelForm.order_sn"
            @success="handleModalSuccess"
        />

        <order-refund-modal
            v-model="refundVisible"
            :refund-data="refundForm"
            @success="handleRefundSuccess"
        />

        <reschedule-modal
            v-model="directRescheduleVisible"
            :order-data="directRescheduleForm"
            @success="handleRescheduleSuccess"
        />
    </admin-page-shell>
</template>

<script lang="ts" setup name="orderLists">
import { onDeactivated, onUnmounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'

import {
    orderAddCommercial,
    orderAddOffline,
    orderComplete,
    orderConfirm,
    orderDelete,
    orderDetail,
    orderEstimateOffline,
    orderLists,
    orderOfflineMainPackages,
    orderOfflineRoleCandidates,
    orderStartService,
    orderStatistics
} from '@/api/order'
import { staffAll, staffGetAddonConfig } from '@/api/staff'
import OfflineOrderDrawer from '@/components/order/offline-order-drawer.vue'
import { confirmHandover } from '@/components/order/confirm-handover'
import { useRouteFilters } from '@/hooks/useRouteFilters'
import { usePaging } from '@/hooks/usePaging'
import { getMenuPath, getRoutePath } from '@/router'
import feedback from '@/utils/feedback'

import BindOrderUserModal from './components/dialogs/BindOrderUserModal.vue'
import ConfirmLetterModal from './components/dialogs/ConfirmLetterModal.vue'
import EditUnpaidOrderModal from './components/dialogs/EditUnpaidOrderModal.vue'
import OfflinePayConfirmModal from './components/dialogs/OfflinePayConfirmModal.vue'
import OrderCancelModal from './components/dialogs/OrderCancelModal.vue'
import OrderRefundModal from './components/dialogs/OrderRefundModal.vue'
import RescheduleModal from './components/dialogs/RescheduleModal.vue'
import UploadOfflineVoucherModal from './components/dialogs/UploadOfflineVoucherModal.vue'
import VoucherAuditModal from './components/dialogs/VoucherAuditModal.vue'
import OrderDetailDrawer from './components/OrderDetailDrawer.vue'
import OrderSearchForm from './components/OrderSearchForm.vue'
import OrderStatusMetrics from './components/OrderStatusMetrics.vue'
import WeddingRelationDrawer from './components/WeddingRelationDrawer.vue'

const route = useRoute()
const router = useRouter()

const queryParams = reactive({
    order_sn: '',
    contact_name: '',
    contact_mobile: '',
    order_status: '' as string | number,
    payment_mode: '',
    deposit_paid: '' as string | number,
    balance_paid: '' as string | number,
    has_voucher_pending: '' as string | number,
    near_service: '' as string | number,
    start_time: '',
    end_time: '',
    biz_scope: 'normal' as 'normal' | 'commercial' | 'all'
})

const statistics = ref<Record<string, any>>({})
const detailVisible = ref(false)
const currentOrder = ref<any>(null)
const offlineDrawerVisible = ref(false)
const offlineDrawerEntryType = ref<'normal' | 'commercial'>('normal')
const weddingRelationVisible = ref(false)
const weddingRelationOrderId = ref(0)

// 档期海报状态
const confirmLetterVisible = ref(false)
const confirmLetterOpeningId = ref(0)

// 倒计时刷新
const countdownNowTs = ref(Date.now())
let countdownTimer: ReturnType<typeof setInterval> | null = null
let countdownRefreshing = false

const { pager, getLists, resetPage, resetParams } = usePaging({
    fetchFun: orderLists,
    params: queryParams
})

// 弹窗状态与表单
const auditVisible = ref(false)
const auditForm = reactive({
    id: 0,
    receipt_id: 0,
    order_sn: '',
    pay_amount: 0 as number | string,
    voucher: '',
    phase_desc: '',
    collection_owner: undefined as number | undefined,
    remark: ''
})

const confirmPayVisible = ref(false)
const confirmPayForm = reactive({
    id: 0,
    order_sn: '',
    pay_type: 3 as 2 | 3,
    pay_amount: 0 as number | string,
    pay_label: '全款',
    collection_owner: undefined as 1 | 2 | undefined,
    voucher: '',
    voucherRequired: true
})

const bindUserVisible = ref(false)
const bindUserForm = reactive<any>({ id: 0, order_sn: '' })

const uploadVoucherVisible = ref(false)
const uploadVoucherForm = reactive<any>({ id: 0, order_sn: '' })

const editUnpaidVisible = ref(false)
const editUnpaidForm = reactive<any>({ id: 0, order_sn: '' })

const cancelVisible = ref(false)
const cancelForm = reactive({
    id: 0,
    order_sn: ''
})

const refundVisible = ref(false)
const refundForm = reactive({
    order_id: 0,
    order_sn: '',
    order_status: 0,
    refundable_amount: 0 as number | string
})

const directRescheduleVisible = ref(false)
const directRescheduleForm = reactive({
    id: 0,
    order_sn: '',
    service_date: ''
})

// 状态与计算
const getBizCount = (scope: 'normal' | 'commercial' | 'all') =>
    Number(statistics.value?.biz_summary?.[scope]?.orders || 0)

function openWedding(row: any) {
    if (!Number(row.is_commercial)) {
        const path360 = getMenuPath('page.order.wedding_detail') || getRoutePath('ops.wedding/detail')
        if (path360) return router.push({ path: path360, query: { order_id: row.id } })
        const wsPath = getRoutePath('ops.weddingWorkspace/orderLists')
        if (wsPath) return router.push({ path: wsPath, query: { order_id: row.id } })
    }
    return handleDetail(row)
}

function openFlow(row: any) {
    const path = getRoutePath('finance.flow/lists')
    if (path) return router.push({ path, query: { order_id: row.id } })
    return handleDetail(row)
}

const canAuditVoucher = (row: any) =>
    !!row?.receipt_pending ||
    (Number(row?.order_status || 0) === 1 &&
        Number(row?.payment_channel || 1) === 2 &&
        !!row?.pay_voucher &&
        Number(row?.pay_voucher_status) === 0)

const canConfirmOfflinePay = (row: any) => Boolean(row?.can_confirm_offline_pay)

// 倒计时核心算法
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

const getLiveRemainSeconds = (
    row: any,
    deadlineField: 'confirm_deadline_time' | 'pay_deadline_time',
    expireField: '__confirmExpireAt' | '__payExpireAt'
) => {
    ensureRowCountdownTargets(row)
    if (Number(row?.[deadlineField] || 0) <= 0) return 0
    const expireAt = Number(row?.[expireField] || 0)
    if (expireAt <= 0) return 0
    return Math.max(Math.ceil((expireAt - countdownNowTs.value) / 1000), 0)
}

const formatCountdown = (totalSeconds: number) => {
    const total = Math.max(Number(totalSeconds || 0), 0)
    if (total <= 0) return '已超时，等待系统处理'
    const hours = Math.floor(total / 3600)
    const minutes = Math.floor((total % 3600) / 60)
    const remainSeconds = total % 60
    return `${String(hours).padStart(2, '0')}:${String(minutes).padStart(2, '0')}:${String(remainSeconds).padStart(2, '0')}`
}

const getConfirmRemainText = (row: any) => {
    if (Number(row?.confirm_deadline_time || 0) <= 0) return '-'
    return formatCountdown(getLiveRemainSeconds(row, 'confirm_deadline_time', '__confirmExpireAt'))
}

const getPayRemainText = (row: any) => {
    if (Number(row?.pay_deadline_time || 0) <= 0) return '-'
    return formatCountdown(getLiveRemainSeconds(row, 'pay_deadline_time', '__payExpireAt'))
}

const hasActiveCountdown = (row: any) =>
    getLiveRemainSeconds(row, 'confirm_deadline_time', '__confirmExpireAt') > 0 ||
    getLiveRemainSeconds(row, 'pay_deadline_time', '__payExpireAt') > 0

const hasExpiredCountdown = (row: any) =>
    (Number(row?.confirm_deadline_time || 0) > 0 && getLiveRemainSeconds(row, 'confirm_deadline_time', '__confirmExpireAt') <= 0) ||
    (Number(row?.pay_deadline_time || 0) > 0 && getLiveRemainSeconds(row, 'pay_deadline_time', '__payExpireAt') <= 0)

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
            await openOrderDetail(Number(currentOrder.value.id))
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

// 档期海报：先拉取订单详情（含候选服务人员/模板），再交给确认函弹窗渲染
const handleConfirmLetter = async (row: any) => {
    const orderId = Number(row?.id || 0)
    if (!orderId) return
    confirmLetterOpeningId.value = orderId
    try {
        const res = await orderDetail({ id: orderId })
        currentOrder.value = res
        confirmLetterVisible.value = true
    } finally {
        confirmLetterOpeningId.value = 0
    }
}

// 统计与事件
const getStatistics = async () => {
    const res = await orderStatistics({ biz_scope: queryParams.biz_scope })
    statistics.value = res || {}
}

const handleBizScopeChange = () => {
    queryParams.order_status = ''
    resetPage()
    getStatistics()
}

const handleSelectStatus = (status: number) => {
    queryParams.order_status = queryParams.order_status === status ? '' : status
    resetPage()
}

const handleOpenOfflineDrawer = () => {
    offlineDrawerEntryType.value = 'normal'
    offlineDrawerVisible.value = true
}

const handleOpenCommercialDrawer = () => {
    offlineDrawerEntryType.value = 'commercial'
    offlineDrawerVisible.value = true
}

const handleOfflineCreated = () => {
    getLists()
    getStatistics()
}

const handleBindUser = (row: any) => {
    Object.assign(bindUserForm, row || {})
    bindUserVisible.value = true
}

const handleUploadVoucher = (row: any) => {
    Object.assign(uploadVoucherForm, row || {})
    uploadVoucherVisible.value = true
}

const handleEditUnpaid = (row: any) => {
    Object.assign(editUnpaidForm, row || {})
    editUnpaidVisible.value = true
}

const clearDetailQuery = () => {
    if (!route.query.detail_id) return
    const nextQuery = { ...route.query }
    delete nextQuery.detail_id
    router.replace({ path: route.path, query: nextQuery })
}

const openOrderDetail = async (id: number, clearQuery = false) => {
    if (!id) return
    const res = await orderDetail({ id })
    currentOrder.value = res
    detailVisible.value = true
    if (clearQuery) clearDetailQuery()
}

const refreshCurrentOrderDetail = async (orderId: number) => {
    if (!detailVisible.value || Number(currentOrder.value?.id || 0) !== Number(orderId || 0)) {
        return
    }
    currentOrder.value = await orderDetail({ id: orderId })
}

const handleDetail = async (row: any) => {
    await openOrderDetail(Number(row.id))
}

const handleAuditVoucher = (row: any) => {
    auditForm.id = Number(row.id || 0)
    auditForm.order_sn = row.order_sn || ''
    const pendingReceipt = row.pending_receipt || null
    auditForm.receipt_id = Number(pendingReceipt?.id || 0)
    auditForm.pay_amount = Number(pendingReceipt?.amount || row.need_pay_amount || row.pay_amount || 0)
    auditForm.voucher = pendingReceipt?.pay_voucher || row.pay_voucher || ''
    auditForm.phase_desc = pendingReceipt?.phase_desc || ''
    auditForm.collection_owner = pendingReceipt?.collection_owner || (row.collection_owner ? Number(row.collection_owner) : undefined)
    auditForm.remark = ''
    auditVisible.value = true
}

const handleConfirmOfflinePay = (row: any) => {
    const isCommercial = Number(row?.is_commercial) === 1
    const suggestedAmount = Number(row.need_pay_amount || row.pay_amount || 0)
    if (!isCommercial && row.need_pay === 'deposit') {
        feedback.msgError('定金必须通过微信支付')
        return
    }
    confirmPayForm.id = Number(row.id || 0)
    confirmPayForm.order_sn = row.order_sn || ''
    confirmPayForm.pay_type = !isCommercial && row.need_pay === 'balance' ? 2 : 3
    confirmPayForm.pay_amount = suggestedAmount
    confirmPayForm.collection_owner = undefined
    confirmPayForm.pay_label = !isCommercial && row.need_pay === 'balance' ? '尾款' : '全款'
    confirmPayForm.voucher = ''
    confirmPayForm.voucherRequired = !isCommercial
    confirmPayVisible.value = true
}

const handleDirectReschedule = (row: any) => {
    directRescheduleForm.id = Number(row.id || 0)
    directRescheduleForm.order_sn = row.order_sn || ''
    directRescheduleForm.service_date = row.service_date || ''
    directRescheduleVisible.value = true
}

const handleStartService = async (row: any) => {
    await feedback.confirm('确定要开始服务吗？')
    await orderStartService({ id: row.id })
    feedback.msgSuccess('操作成功')
    getLists()
    getStatistics()
}

const handleComplete = async (row: any) => {
    const handover = await confirmHandover(await orderDetail({ id: row.id }))
    if (!handover) return
    await orderComplete(handover)
    feedback.msgSuccess('操作成功')
    getLists()
    getStatistics()
}

const handleRefund = (row: any) => {
    const refundableAmount = Number(row.refundable_amount || 0)
    refundForm.order_id = Number(row.id || row.order_id || 0)
    refundForm.order_sn = row.order_sn || ''
    refundForm.order_status = Number(row.order_status || 0)
    refundForm.refundable_amount = refundableAmount
    refundVisible.value = true
}

const handleCancel = (row: any) => {
    cancelForm.id = Number(row.id || 0)
    cancelForm.order_sn = row.order_sn || ''
    cancelVisible.value = true
}

const handleDelete = async (row: any) => {
    await feedback.confirm('确认彻底删除该订单吗？此操作仅用于用户已删除订单。')
    await orderDelete({ id: row.id })
    feedback.msgSuccess('订单已删除')
    getLists()
    getStatistics()
}

const handleConfirm = async (row: any) => {
    await feedback.confirm('确认后将处理当前账号可确认的待确认服务项，是否继续？')
    await orderConfirm({ id: row.id })
    feedback.msgSuccess('确认成功')
    await Promise.all([getLists(), getStatistics(), refreshCurrentOrderDetail(Number(row.id || 0))])
}

const handleQuestionnaireTasks = (row: any) => {
    const hubPath = getMenuPath('page.questionnaire.hub')
    const keyword = String(row.order_sn || row.id || '').trim()
    if (hubPath) {
        router.push({
            path: hubPath,
            query: {
                tab: 'tasks',
                ...(keyword ? { keyword } : {})
            }
        })
        return
    }
    const targetPath =
        getMenuPath('page.questionnaire.couple_questionnaire_task') ||
        getRoutePath('growth.coupleQuestionnaire/tasks') ||
        '/couple-questionnaire/tasks'
    router.push({
        path: targetPath,
        query: {
            ...(keyword ? { keyword } : {})
        }
    })
}

const handleOrderCommand = (command: string, row: any) => {
    switch (command) {
        case 'detail': return handleDetail(row)
        case 'wedding360': return openWedding(row)
        case 'weddingRelation':
            weddingRelationOrderId.value = Number(row.id || 0)
            weddingRelationVisible.value = true
            break
        case 'upload': return handleUploadVoucher(row)
        case 'collect': return handleConfirmOfflinePay(row)
        case 'questionnaire':
            handleQuestionnaireTasks(row)
            break
        case 'editUnpaid':
            handleEditUnpaid(row)
            break
        case 'bindUser':
            handleBindUser(row)
            break
        case 'reschedule':
            handleDirectReschedule(row)
            break
        case 'startService':
            handleStartService(row)
            break
        case 'complete':
            handleComplete(row)
            break
        case 'refund':
            handleRefund(row)
            break
        case 'cancel':
            handleCancel(row)
            break
        case 'delete':
            handleDelete(row)
            break
    }
}

const handleModalSuccess = () => {
    getLists()
    getStatistics()
    if (currentOrder.value?.id) {
        refreshCurrentOrderDetail(Number(currentOrder.value.id))
    }
}

const handleRefundSuccess = (orderId: number) => {
    getLists()
    getStatistics()
    refreshCurrentOrderDetail(orderId)
}

const handleRescheduleSuccess = (orderId: number) => {
    getLists()
    getStatistics()
    refreshCurrentOrderDetail(orderId)
}

watch(() => pager.lists, (lists) => {
    ;(lists || []).forEach((row: any) => syncRowCountdownTargets(row))
    startCountdownTimer()
}, { deep: false })

watch(currentOrder, (value) => {
    syncRowCountdownTargets(value)
    startCountdownTimer()
}, { deep: false })

const detailId = Number(route.query.detail_id || 0)
if (detailId) void openOrderDetail(detailId, true)

useRouteFilters(queryParams, [
    'biz_scope', 'order_sn', 'order_status', 'payment_mode', 'deposit_paid', 'balance_paid',
    'has_voucher_pending', 'near_service'
], () => {
    resetPage()
    getStatistics()
})

onDeactivated(() => {
    clearCountdownTimer()
})

onUnmounted(() => {
    clearCountdownTimer()
})

getLists()
getStatistics()
</script>

<style lang="scss" scoped>
.orders {
    :deep(.el-table__row) { height: 68px; }
    :deep(.cell) { padding: 0 6px; line-height: 22px; white-space: nowrap; }
    .single, .secondary, .cell-link {
        max-width: 100%;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }
    .cell-link {
        display: block;
        background: transparent;
        border: 0;
        padding: 0;
        cursor: pointer;
        color: var(--el-color-primary);
        font-size: 13px;
        line-height: 22px;
    }
    .amount { margin-left: auto; font-variant-numeric: tabular-nums; font-weight: 600; }
    .secondary { font-size: 12px; color: var(--el-text-color-secondary); }
    :deep(.el-button) { font-size: 13px; padding: 0; }
}
</style>
