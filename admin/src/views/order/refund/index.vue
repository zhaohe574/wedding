<template>
    <admin-page-shell class="refund-lists" title="退款管理">
        <template #search>
            <search-panel>
                <el-form ref="formRef" class="mb-[-16px]" :model="queryParams" :inline="true">
                <el-form-item class="w-[180px]" label="退款编号">
                    <el-input
                        v-model="queryParams.refund_sn"
                        placeholder="输入退款编号"
                        clearable
                        @keyup.enter="resetPage"
                    />
                </el-form-item>
                <el-form-item class="w-[150px]" label="退款状态">
                    <el-select v-model="queryParams.refund_status" placeholder="选择状态" clearable>
                        <el-option label="全部" value="" />
                        <el-option label="待审核" :value="0" />
                        <el-option label="审核通过" :value="1" />
                        <el-option label="退款中" :value="2" />
                        <el-option label="已退款" :value="3" />
                        <el-option label="已拒绝" :value="4" />
                        <el-option label="退款失败" :value="5" />
                    </el-select>
                </el-form-item>
                <el-form-item class="w-[320px]" label="申请时间">
                    <el-date-picker
                        v-model="createTimeRange"
                        type="daterange"
                        start-placeholder="开始日期"
                        end-placeholder="结束日期"
                        value-format="YYYY-MM-DD"
                        clearable
                    />
                </el-form-item>
                <el-form-item>
                    <el-button type="primary" @click="resetPage">查询</el-button>
                    <el-button @click="resetParams">重置</el-button>
                    <el-button
                        v-perms="['ops.refund/slaConfig']"
                        plain
                        @click="openSlaDialog"
                    >
                        客服班次 SLA 配置
                    </el-button>
                </el-form-item>
                </el-form>
            </search-panel>
        </template>

        <template #stats>
            <stat-panel :items="refundStatItems" :columns="6" />
        </template>

        <div class="admin-page-section">
            <el-card class="!border-none" shadow="never">
                <el-tabs v-model="activeTab" class="mb-3" @tab-change="onTabChange">
                    <el-tab-pane label="退款记录" name="refunds" />
                    <el-tab-pane
                        v-if="hasObjectionPerm"
                        :label="`退款异议核实${objectionCount > 0 ? ` (${objectionCount})` : ''}`"
                        name="objections"
                    />
                </el-tabs>

                <template v-if="activeTab === 'refunds'">
                <el-table size="large" v-loading="pager.loading" :data="pager.lists">
                <el-table-column label="退款编号" prop="refund_sn" min-width="180" />
                <el-table-column label="订单编号" min-width="180">
                    <template #default="{ row }">
                        <span v-if="row.order">{{ row.order.order_sn }}</span>
                        <span v-else>-</span>
                    </template>
                </el-table-column>
                <el-table-column label="用户" min-width="120">
                    <template #default="{ row }">
                        <span v-if="row.order && row.order.user">{{ row.order.user.nickname }}</span>
                        <span v-else>-</span>
                    </template>
                </el-table-column>
                <el-table-column label="退款金额" width="120">
                    <template #default="{ row }">
                        <span class="text-red-500 font-bold">¥{{ row.refund_amount }}</span>
                    </template>
                </el-table-column>
                <el-table-column label="退款类型" width="100">
                    <template #default="{ row }">
                        <el-tag size="small">{{ row.refund_type_desc }}</el-tag>
                    </template>
                </el-table-column>
                <el-table-column label="退款状态" width="140">
                    <template #default="{ row }">
                        <div class="flex flex-col gap-1 items-start">
                            <el-tag :type="getStatusType(row.refund_status)">
                                {{ row.refund_status_desc }}
                            </el-tag>
                            <el-tag v-if="Number(row.objection_paused) === 1" type="danger" size="small">
                                异议暂停中
                            </el-tag>
                        </div>
                    </template>
                </el-table-column>
                <el-table-column label="退款原因" prop="refund_reason" min-width="150" show-overflow-tooltip />
                <el-table-column label="申请时间" prop="create_time" width="170" />
                <el-table-column label="操作" width="180" fixed="right">
                    <template #default="{ row }">
                        <el-button type="primary" link @click="handleDetail(row)">详情</el-button>
                        <el-button 
                            v-if="row.refund_status === 0" 
                            type="success" 
                            link
                            :disabled="Number(row.objection_paused) === 1"
                            @click="handleAudit(row, true)"
                        >通过</el-button>
                        <el-button 
                            v-if="row.refund_status === 0" 
                            type="danger" 
                            link
                            :disabled="Number(row.objection_paused) === 1"
                            @click="handleAudit(row, false)"
                        >拒绝</el-button>
                        <el-button
                            v-if="[2, 5].includes(row.refund_status) && !row.can_confirm_offline"
                            v-perms="['ops.refund/retry']"
                            type="primary"
                            link
                            :disabled="Number(row.objection_paused) === 1"
                            @click="handleRetry(row)"
                        >重试</el-button>
                        <el-button
                            v-if="canConfirmOffline(row)"
                            type="warning"
                            link
                            :disabled="Number(row.objection_paused) === 1"
                            @click="handleConfirm(row)"
                        >确认退款</el-button>
                    </template>
                </el-table-column>
                </el-table>
                <div class="flex justify-end mt-4">
                    <pagination v-model="pager" @change="getLists" />
                </div>
                </template>

                <template v-else>
                    <el-table size="large" v-loading="objectionLoading" :data="objectionRows">
                        <el-table-column label="异议单号" prop="objection_sn" min-width="160" />
                        <el-table-column label="退款单 / 订单" min-width="150">
                            <template #default="{ row }">
                                <div>退款#{{ row.refund_id }}</div>
                                <div class="text-xs text-tx-secondary">订单#{{ row.order_id }}</div>
                            </template>
                        </el-table-column>
                        <el-table-column label="异议状态" width="130">
                            <template #default="{ row }">
                                <div class="flex flex-col gap-1 items-start">
                                    <el-tag :type="getObjectionTagType(row.status)" size="small">
                                        {{ row.status_text }}
                                    </el-tag>
                                    <el-tag v-if="row.is_overdue" type="danger" size="small">超时已升级</el-tag>
                                </div>
                            </template>
                        </el-table-column>
                        <el-table-column label="异议原因" prop="reason" min-width="200" show-overflow-tooltip />
                        <el-table-column label="客服工作时限" min-width="180">
                            <template #default="{ row }">
                                <div class="text-xs">首响截止：{{ formatTimestamp(row.first_response_deadline) }}</div>
                                <div class="text-xs text-tx-secondary">核实截止：{{ formatTimestamp(row.verify_deadline) }}</div>
                            </template>
                        </el-table-column>
                        <el-table-column label="核实结论" prop="resolution_note" min-width="150" show-overflow-tooltip />
                        <el-table-column label="操作" width="220" fixed="right">
                            <template #default="{ row }">
                                <el-button
                                    v-if="row.status === 'pending'"
                                    v-perms="['ops.refund/objectionRespond']"
                                    type="primary"
                                    link
                                    @click="handleObjectionRespond(row)"
                                >
                                    首次响应
                                </el-button>
                                <el-button
                                    v-if="['pending', 'verifying', 'escalated'].includes(row.status)"
                                    v-perms="['ops.refund/objectionResolve']"
                                    type="success"
                                    link
                                    @click="openResolveDialog(row, 'resume')"
                                >
                                    解除暂停
                                </el-button>
                                <el-button
                                    v-if="['pending', 'verifying', 'escalated'].includes(row.status)"
                                    v-perms="['ops.refund/objectionResolve']"
                                    type="danger"
                                    link
                                    @click="openResolveDialog(row, 'reject_refund')"
                                >
                                    异议成立
                                </el-button>
                            </template>
                        </el-table-column>
                    </el-table>
                </template>
            </el-card>
        </div>

        <!-- 退款详情弹窗 -->
        <el-dialog v-model="detailVisible" title="退款详情" width="820px">
            <div v-if="currentRefund">
                <el-descriptions :column="2" border>
                    <el-descriptions-item label="退款编号">{{ currentRefund.refund_sn }}</el-descriptions-item>
                    <el-descriptions-item label="退款状态">
                        <el-tag :type="getStatusType(currentRefund.refund_status)">
                            {{ currentRefund.refund_status_desc }}
                        </el-tag>
                    </el-descriptions-item>
                    <el-descriptions-item label="订单编号">
                        {{ currentRefund.order?.order_sn || '-' }}
                    </el-descriptions-item>
                    <el-descriptions-item label="退款金额">
                        <span class="text-red-500 font-bold">¥{{ currentRefund.refund_amount }}</span>
                    </el-descriptions-item>
                    <el-descriptions-item label="实际退款金额">
                        <span class="text-red-500 font-bold">¥{{ formatAmount(currentRefund.actual_refund_amount || 0) }}</span>
                    </el-descriptions-item>
                    <el-descriptions-item label="退款方式">
                        {{ currentRefund.can_confirm_offline ? '线下人工确认' : '系统自动退款' }}
                    </el-descriptions-item>
                    <el-descriptions-item label="退款类型">{{ currentRefund.refund_type_desc }}</el-descriptions-item>
                    <el-descriptions-item label="申请时间">{{ currentRefund.create_time }}</el-descriptions-item>
                    <el-descriptions-item label="退款原因" :span="2">{{ currentRefund.refund_reason }}</el-descriptions-item>
                    <el-descriptions-item label="审核时间">{{ formatTimestamp(currentRefund.audit_time) }}</el-descriptions-item>
                    <el-descriptions-item label="退款时间">{{ formatTimestamp(currentRefund.refund_time) }}</el-descriptions-item>
                    <el-descriptions-item label="退款流水号" :span="2">{{ currentRefund.refund_transaction_id || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="审核备注" :span="2">{{ currentRefund.audit_remark || '-' }}</el-descriptions-item>
                </el-descriptions>
                <div class="mt-4">
                    <div class="mb-3 text-base font-medium text-tx-primary">退款拆分明细</div>
                    <el-table :data="currentRefund.refund_items || []" size="small" border>
                        <el-table-column label="支付流水号" min-width="160">
                            <template #default="{ row }">
                                {{ row.payment?.payment_sn || row.payment?.order_sn || '-' }}
                            </template>
                        </el-table-column>
                        <el-table-column label="支付方式" min-width="100">
                            <template #default="{ row }">
                                {{ getPayWayText(Number(row.pay_way || 0)) }}
                            </template>
                        </el-table-column>
                        <el-table-column label="实际付款人" min-width="110">
                            <template #default="{ row }">
                                {{ row.payer_name || (row.payer_user_id ? `用户#${row.payer_user_id}` : '-') }}
                            </template>
                        </el-table-column>
                        <el-table-column label="退款金额" min-width="100">
                            <template #default="{ row }">
                                ¥{{ formatAmount(row.refund_amount || 0) }}
                            </template>
                        </el-table-column>
                        <el-table-column label="子项状态" min-width="100">
                            <template #default="{ row }">
                                <el-tag :type="getRefundItemStatusType(Number(row.refund_status || 0))" size="small">
                                    {{ getRefundItemStatusText(Number(row.refund_status || 0)) }}
                                </el-tag>
                            </template>
                        </el-table-column>
                        <el-table-column label="退款单号" prop="out_refund_no" min-width="180" />
                        <el-table-column label="第三方退款单号" min-width="180">
                            <template #default="{ row }">
                                {{ row.third_refund_no || '-' }}
                            </template>
                        </el-table-column>
                        <el-table-column label="付款凭证" min-width="90">
                            <template #default="{ row }">
                                <el-image v-if="row.refund_voucher" :src="row.refund_voucher"
                                    :preview-src-list="[row.refund_voucher]" preview-teleported
                                    style="width: 48px; height: 48px" fit="cover" />
                            </template>
                        </el-table-column>
                        <el-table-column label="处理说明" min-width="200" show-overflow-tooltip>
                            <template #default="{ row }">
                                {{ row.refund_msg || '-' }}
                            </template>
                        </el-table-column>
                    </el-table>
                </div>
            </div>
            <template #footer>
                <el-button @click="detailVisible = false">关闭</el-button>
                <el-button
                    v-if="canConfirmOffline(currentRefund)"
                    type="warning"
                    @click="handleConfirm(currentRefund)"
                >
                    确认退款
                </el-button>
            </template>
        </el-dialog>

        <!-- 审核弹窗 -->
        <el-dialog v-model="auditVisible" :title="auditForm.approved ? '审核通过' : '审核拒绝'" width="500px">
            <el-form :model="auditForm" label-width="100px">
                <el-form-item label="审核备注">
                    <el-input 
                        v-model="auditForm.remark" 
                        type="textarea" 
                        :rows="3" 
                        placeholder="请输入审核备注（可选）"
                    />
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="auditVisible = false">取消</el-button>
                <el-button :type="auditForm.approved ? 'success' : 'danger'" :loading="auditLoading" @click="submitAudit">
                    {{ auditForm.approved ? '确认通过' : '确认拒绝' }}
                </el-button>
            </template>
        </el-dialog>
        <el-dialog v-model="confirmVisible" title="登记线下退款" width="520px">
            <el-form label-width="100px">
                <el-form-item label="退款流水号" required>
                    <el-input v-model="confirmForm.transaction_id" maxlength="64" />
                </el-form-item>
                <el-form-item label="付款凭证" required>
                    <material-picker v-model="confirmForm.refund_voucher" :limit="1" />
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="confirmVisible = false">取消</el-button>
                <el-button type="primary" :loading="confirmLoading" @click="submitConfirm">确认已退款</el-button>
            </template>
        </el-dialog>

        <!-- 异议裁决弹窗 -->
        <el-dialog
            v-model="resolveVisible"
            :title="resolveForm.decision === 'resume' ? '异议核实不成立 · 解除暂停' : '异议成立 · 退回退款申请'"
            width="500px"
        >
            <el-form label-width="100px">
                <el-form-item label="核实结论" required>
                    <el-input
                        v-model="resolveForm.note"
                        type="textarea"
                        :rows="3"
                        placeholder="请输入与双方核实后的明确结论"
                    />
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="resolveVisible = false">取消</el-button>
                <el-button
                    :type="resolveForm.decision === 'resume' ? 'success' : 'danger'"
                    :loading="resolveLoading"
                    @click="submitResolveObjection"
                >
                    确认提交结论
                </el-button>
            </template>
        </el-dialog>

        <!-- 客服班次 SLA 配置弹窗 -->
        <el-dialog v-model="slaVisible" title="客服工作时间与退款异议 SLA 配置" width="540px">
            <el-form v-loading="slaLoading" label-width="130px">
                <el-form-item label="启用工作时间顺延">
                    <el-switch v-model="slaForm.enabled" :active-value="1" :inactive-value="0" />
                </el-form-item>
                <el-form-item label="每周工作日">
                    <el-checkbox-group v-model="slaForm.workdays">
                        <el-checkbox :value="1">周一</el-checkbox>
                        <el-checkbox :value="2">周二</el-checkbox>
                        <el-checkbox :value="3">周三</el-checkbox>
                        <el-checkbox :value="4">周四</el-checkbox>
                        <el-checkbox :value="5">周五</el-checkbox>
                        <el-checkbox :value="6">周六</el-checkbox>
                        <el-checkbox :value="7">周日</el-checkbox>
                    </el-checkbox-group>
                </el-form-item>
                <el-form-item label="班次开始时间">
                    <el-input v-model="slaForm.shift_start" placeholder="09:00" class="w-[140px]" />
                </el-form-item>
                <el-form-item label="班次结束时间">
                    <el-input v-model="slaForm.shift_end" placeholder="18:00" class="w-[140px]" />
                </el-form-item>
                <el-form-item label="首响时限(工作小时)">
                    <el-input-number v-model="slaForm.first_response_hours" :min="1" :max="48" />
                </el-form-item>
                <el-form-item label="核实时限(工作小时)">
                    <el-input-number v-model="slaForm.verify_hours" :min="2" :max="120" />
                </el-form-item>
                <el-form-item label="法定节假日">
                    <el-input
                        v-model="slaHolidaysText"
                        type="textarea"
                        :rows="2"
                        placeholder="逗号分隔 YYYY-MM-DD，如 2026-10-01,2026-10-02"
                    />
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="slaVisible = false">取消</el-button>
                <el-button v-perms="['ops.refund/saveSlaConfig']" type="primary" :loading="slaSaving" @click="submitSlaConfig">
                    保存配置
                </el-button>
            </template>
        </el-dialog>
    </admin-page-shell>
</template>

<script lang="ts" setup name="refundLists">
import { useRouteFilters } from '@/hooks/useRouteFilters'
import { formatMoney } from '@shared/utils/format'
import { computed } from 'vue'

import {
    refundAudit,
    refundConfirm,
    refundDetail,
    refundLists,
    refundObjectionLists,
    refundObjectionResolve,
    refundObjectionRespond,
    refundRetry,
    refundSaveSlaConfig,
    refundSlaConfig,
    refundStatistics
} from '@/api/order'
import useUserStore from '@/stores/modules/user'
import MaterialPicker from '@/components/material/picker.vue'
import { usePaging } from '@/hooks/usePaging'
import feedback from '@/utils/feedback'
import { timeFormat } from '@/utils/util'

const queryParams = reactive({
    refund_sn: '',
    refund_status: '',
    start_time: '',
    end_time: ''
})

const createTimeRange = computed<string[]>({
    get: () => {
        if (!queryParams.start_time || !queryParams.end_time) return []
        return [queryParams.start_time, queryParams.end_time]
    },
    set: (value) => {
        queryParams.start_time = value?.[0] || ''
        queryParams.end_time = value?.[1] || ''
    }
})

const formatTimestamp = (ts: number | string | undefined) => {
    const val = Number(ts || 0)
    return val > 0 ? timeFormat(val, 'yyyy-mm-dd hh:MM:ss') : '-'
}

const statistics = ref<any>({})
const userStore = useUserStore()
const hasObjectionPerm = computed(() => {
    const perms: string[] = userStore.perms || []
    return perms.includes('*') || perms.includes('ops.refund/objectionLists')
})
const activeTab = ref<'refunds' | 'objections'>('refunds')
const objectionLoading = ref(false)
const objectionRows = ref<any[]>([])
const objectionCount = ref(0)
const resolveVisible = ref(false)
const resolveLoading = ref(false)
const resolveForm = reactive({ id: 0, decision: 'resume' as 'resume' | 'reject_refund', note: '' })
const slaVisible = ref(false)
const slaLoading = ref(false)
const slaSaving = ref(false)
const slaHolidaysText = ref('')
const slaForm = reactive({
    enabled: 1,
    workdays: [1, 2, 3, 4, 5, 6] as number[],
    shift_start: '09:00',
    shift_end: '18:00',
    first_response_hours: 2,
    verify_hours: 24
})
const detailVisible = ref(false)
const currentRefund = ref<any>(null)
const confirmVisible = ref(false)
const confirmLoading = ref(false)
const confirmForm = reactive({ id: 0, transaction_id: '', refund_voucher: '' })
const auditVisible = ref(false)
const auditLoading = ref(false)
const auditForm = reactive({
    id: 0,
    approved: true,
    remark: ''
})

const { pager, getLists, resetPage, resetParams } = usePaging({
    fetchFun: refundLists,
    params: queryParams
})

const getStatistics = async () => {
    const res = await refundStatistics()
    statistics.value = res
}

const getStatusCount = (status: number) => {
    if (!statistics.value.status_counts) return 0
    const item = statistics.value.status_counts.find((s: any) => s.status === status)
    return item ? item.count : 0
}

type StatAccent = 'primary' | 'success' | 'warning' | 'danger' | 'muted'
type StatusTagType = 'success' | 'warning' | 'info' | 'primary' | 'danger'

interface RefundStatItem {
    label: string
    value: number
    accent: StatAccent
}

const refundStatItems = computed<RefundStatItem[]>(() => [
    {
        label: '待审核',
        value: getStatusCount(0),
        accent: 'warning'
    },
    {
        label: '审核通过',
        value: getStatusCount(1),
        accent: 'primary'
    },
    {
        label: '退款中',
        value: getStatusCount(2),
        accent: 'muted'
    },
    {
        label: '已退款',
        value: getStatusCount(3),
        accent: 'success'
    },
    {
        label: '已拒绝',
        value: getStatusCount(4),
        accent: 'danger'
    },
    {
        label: '退款失败',
        value: getStatusCount(5),
        accent: 'danger'
    }
])

const getStatusType = (status: number): StatusTagType => {
    const types: Record<number, StatusTagType> = {
        0: 'warning',
        1: 'primary',
        2: 'info',
        3: 'success',
        4: 'danger',
        5: 'danger'
    }
    return types[status] || 'info'
}

const getRefundItemStatusType = (status: number): StatusTagType => {
    const types: Record<number, StatusTagType> = {
        0: 'warning',
        1: 'info',
        2: 'success',
        3: 'danger'
    }
    return types[status] || 'info'
}

const getRefundItemStatusText = (status: number) => {
    if (status === 0) return "待执行"
    if (status === 1) return "处理中"
    if (status === 2) return "已完成"
    if (status === 3) return "失败"
    return "未知"
}

const getPayWayText = (payWay: number) => {
    if (payWay === 1) return "微信支付"
    if (payWay === 4) return "线下支付"
    return "未知"
}

const formatAmount = (value: number | string) => formatMoney(value)

const canConfirmOffline = (refund: any) =>
    !!refund?.can_confirm_offline && (refund.refund_status === 1 || refund.refund_status === 2)

const handleDetail = async (row: any) => {
    const res = await refundDetail({ id: row.id })
    currentRefund.value = res
    detailVisible.value = true
}

const handleAudit = (row: any, approved: boolean) => {
    auditForm.id = row.id
    auditForm.approved = approved
    auditForm.remark = ''
    auditVisible.value = true
}

const submitAudit = async () => {
    if (auditLoading.value) return
    auditLoading.value = true
    try {
        await refundAudit({
            id: auditForm.id,
            approved: auditForm.approved ? 1 : 0,
            remark: auditForm.remark
        })
        feedback.msgSuccess('审核成功')
        auditVisible.value = false
        getLists()
        getStatistics()
    } finally {
        auditLoading.value = false
    }
}

const handleRetry = async (row: any) => {
    await feedback.confirm(`确认重新发起退款单 ${row.refund_sn || ''} 吗？`)
    await refundRetry({ id: row.id })
    feedback.msgSuccess('已重新发起退款')
    getLists()
    getStatistics()
}

const handleConfirm = (row: any) => {
    Object.assign(confirmForm, { id: row.id, transaction_id: '', refund_voucher: '' })
    confirmVisible.value = true
}

const submitConfirm = async () => {
    if (!confirmForm.transaction_id.trim() || !confirmForm.refund_voucher) {
        feedback.msgWarning('请填写实际退款流水号并上传付款凭证')
        return
    }
    confirmLoading.value = true
    try {
        await refundConfirm(confirmForm)
        confirmVisible.value = false
        feedback.msgSuccess('线下退款已登记')
        await getLists()
        getStatistics()
        if (detailVisible.value && currentRefund.value?.id === confirmForm.id) {
            currentRefund.value = await refundDetail({ id: confirmForm.id })
        }
    } finally {
        confirmLoading.value = false
    }
}

useRouteFilters(queryParams, ['refund_status'], () => {
    resetPage()
    getStatistics()
})

const getObjectionTagType = (status: string): StatusTagType => {
    if (status === 'escalated') return 'danger'
    if (status === 'pending' || status === 'verifying') return 'warning'
    if (status === 'resolved_resume') return 'success'
    return 'info'
}

const loadObjections = async () => {
    if (!hasObjectionPerm.value) return
    objectionLoading.value = true
    try {
        const res = await refundObjectionLists({ page_no: 1, page_size: 50 })
        objectionRows.value = Array.isArray(res?.lists) ? res.lists : []
        objectionCount.value = Number(res?.count ?? objectionRows.value.length)
    } finally {
        objectionLoading.value = false
    }
}

const onTabChange = (tab: string | number) => {
    if (tab === 'objections') void loadObjections()
}

const handleObjectionRespond = async (row: any) => {
    await feedback.confirm(`确认登记异议单 ${row.objection_sn} 已首次响应吗？`)
    await refundObjectionRespond({ id: row.id, note: '客服已接单核实' })
    feedback.msgSuccess('已登记首次响应')
    await loadObjections()
}

const openResolveDialog = (row: any, decision: 'resume' | 'reject_refund') => {
    resolveForm.id = row.id
    resolveForm.decision = decision
    resolveForm.note = ''
    resolveVisible.value = true
}

const submitResolveObjection = async () => {
    if (!resolveForm.note.trim()) {
        feedback.msgWarning('请填写核实结论')
        return
    }
    resolveLoading.value = true
    try {
        await refundObjectionResolve({
            id: resolveForm.id,
            decision: resolveForm.decision,
            note: resolveForm.note.trim()
        })
        resolveVisible.value = false
        feedback.msgSuccess('已提交核实结论')
        await Promise.all([loadObjections(), getLists(), getStatistics()])
    } finally {
        resolveLoading.value = false
    }
}

const openSlaDialog = async () => {
    slaVisible.value = true
    slaLoading.value = true
    try {
        const cfg = await refundSlaConfig()
        if (cfg) {
            slaForm.enabled = Number(cfg.enabled ?? 1)
            slaForm.workdays = Array.isArray(cfg.workdays) ? cfg.workdays.map(Number) : [1, 2, 3, 4, 5, 6]
            slaForm.shift_start = String(cfg.shift_start || '09:00')
            slaForm.shift_end = String(cfg.shift_end || '18:00')
            slaForm.first_response_hours = Number(cfg.first_response_hours || 2)
            slaForm.verify_hours = Number(cfg.verify_hours || 24)
            slaHolidaysText.value = Array.isArray(cfg.holidays) ? cfg.holidays.join(',') : ''
        }
    } finally {
        slaLoading.value = false
    }
}

const submitSlaConfig = async () => {
    slaSaving.value = true
    try {
        const holidays = slaHolidaysText.value
            .split(/[,，\n\s]+/)
            .map((s) => s.trim())
            .filter(Boolean)
        await refundSaveSlaConfig({
            ...slaForm,
            holidays
        })
        slaVisible.value = false
        feedback.msgSuccess('客服班次 SLA 配置已保存')
    } finally {
        slaSaving.value = false
    }
}

getLists()
getStatistics()
if (hasObjectionPerm.value) void loadObjections()
</script>
