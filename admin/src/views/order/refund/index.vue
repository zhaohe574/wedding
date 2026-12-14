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
                </el-form-item>
                </el-form>
            </search-panel>
        </template>

        <template #stats>
            <stat-panel :items="refundStatItems" :columns="6" />
        </template>

        <div class="admin-page-section">
            <el-card class="!border-none" shadow="never">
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
                <el-table-column label="退款状态" width="100">
                    <template #default="{ row }">
                        <el-tag :type="getStatusType(row.refund_status)">
                            {{ row.refund_status_desc }}
                        </el-tag>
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
                            @click="handleAudit(row, true)"
                        >通过</el-button>
                        <el-button 
                            v-if="row.refund_status === 0" 
                            type="danger" 
                            link 
                            @click="handleAudit(row, false)"
                        >拒绝</el-button>
                        <el-button
                            v-if="[2, 5].includes(row.refund_status) && !row.can_confirm_offline"
                            v-perms="['ops.refund/retry']"
                            type="primary" link @click="handleRetry(row)"
                        >重试</el-button>
                        <el-button
                            v-if="canConfirmOffline(row)"
                            type="warning"
                            link
                            @click="handleConfirm(row)"
                        >确认退款</el-button>
                    </template>
                </el-table-column>
                </el-table>
                <div class="flex justify-end mt-4">
                    <pagination v-model="pager" @change="getLists" />
                </div>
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
    </admin-page-shell>
</template>

<script lang="ts" setup name="refundLists">
import { useRouteFilters } from '@/hooks/useRouteFilters'
import { formatMoney } from '@shared/utils/format'
import { computed } from 'vue'

import { refundAudit, refundConfirm, refundDetail, refundLists, refundRetry, refundStatistics } from '@/api/order'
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

getLists()
getStatistics()
</script>
