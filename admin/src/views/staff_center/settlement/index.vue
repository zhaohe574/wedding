<template>
    <admin-page-shell class="staff-center-settlement" title="我的结算">
        <div class="settlement-summary">
            <div class="settlement-summary__card">
                <span class="settlement-summary__label">累计实结金额</span>
                <strong class="settlement-summary__value">
                    ¥{{ formatMoney(summary.total_actual_amount) }}
                </strong>
                <span class="settlement-summary__sub">共 {{ summary.total_count }} 笔</span>
            </div>
            <div
                class="settlement-summary__card settlement-summary__card--clickable"
                :class="{ 'is-active': Number(queryParams.status) === 4 && Number(queryParams.only_due) === 0 }"
                @click="applyStatusFilter(4)"
            >
                <span class="settlement-summary__label">待确认收款</span>
                <strong class="settlement-summary__value is-primary">
                    {{ summary.wait_confirm_count }} 笔
                </strong>
            </div>
            <div
                class="settlement-summary__card settlement-summary__card--clickable"
                :class="{ 'is-active': Number(queryParams.status) === 1 && Number(queryParams.only_due) === 0 }"
                @click="applyStatusFilter(1)"
            >
                <span class="settlement-summary__label">已结算金额</span>
                <strong class="settlement-summary__value is-success">
                    ¥{{ formatMoney(summary.settled_amount) }}
                </strong>
                <span class="settlement-summary__sub">{{ summary.settled_count }} 笔已结算</span>
            </div>
            <div
                class="settlement-summary__card settlement-summary__card--clickable"
                :class="{ 'is-active': Number(queryParams.only_due) === 1 }"
                @click="toggleDueFilter"
            >
                <span class="settlement-summary__label">待补平台</span>
                <strong class="settlement-summary__value" :class="{ 'is-danger': Number(summary.due_left_amount) > 0 }">
                    ¥{{ formatMoney(summary.due_left_amount) }}
                </strong>
                <span class="settlement-summary__sub">{{ summary.repay_count }} 笔待补</span>
            </div>
        </div>

        <el-alert
            title="这里展示本人名下的全部结算账单。如需在微信端确认收款或线上补交平台抽成，请前往小程序「服务人员工作台 → 我的结算」操作。"
            type="info"
            :closable="false"
            show-icon
        />

        <search-panel>
            <el-form class="mb-[-16px]" :model="queryParams" :inline="true">
                <el-form-item class="w-[180px]" label="结算单号">
                    <el-input
                        v-model="queryParams.settlement_sn"
                        placeholder="输入结算单号"
                        clearable
                        @keyup.enter="handleSearch"
                    />
                </el-form-item>
                <el-form-item class="w-[180px]" label="订单号">
                    <el-input
                        v-model="queryParams.order_sn"
                        placeholder="输入订单号"
                        clearable
                        @keyup.enter="handleSearch"
                    />
                </el-form-item>
                <el-form-item class="w-[150px]" label="状态">
                    <el-select v-model="queryParams.status" placeholder="全部" clearable>
                        <el-option label="全部" value="" />
                        <el-option label="待结算" :value="0" />
                        <el-option label="转账中/待确认" :value="4" />
                        <el-option label="已结算" :value="1" />
                        <el-option label="结算失败" :value="3" />
                        <el-option label="已取消" :value="2" />
                    </el-select>
                </el-form-item>
                <el-form-item>
                    <el-checkbox v-model="onlyDue">仅看待补平台</el-checkbox>
                </el-form-item>
                <el-form-item class="w-[320px]" label="创建时间">
                    <el-date-picker
                        v-model="dateRange"
                        type="daterange"
                        start-placeholder="开始日期"
                        end-placeholder="结束日期"
                        value-format="YYYY-MM-DD"
                    />
                </el-form-item>
                <el-form-item>
                    <el-button type="primary" @click="handleSearch">查询</el-button>
                    <el-button @click="handleReset">重置</el-button>
                </el-form-item>
            </el-form>
        </search-panel>

        <el-card class="!border-none" shadow="never">
            <el-table :data="tableData" v-loading="loading" size="large">
                <el-table-column prop="settlement_sn" label="结算单号" min-width="170" />
                <el-table-column label="关联订单" min-width="200">
                    <template #default="{ row }">
                        <div>{{ row.order?.order_sn || row.order_sn || '-' }}</div>
                        <div class="text-xs text-gray-400">{{ row.order?.service_date || '-' }}</div>
                        <div class="text-xs text-gray-400">{{ getOrderItem(row).package_name || '-' }}</div>
                    </template>
                </el-table-column>
                <el-table-column label="订单金额 / 平台抽成" width="150">
                    <template #default="{ row }">
                        <div>¥{{ formatMoney(row.order_amount) }}</div>
                        <div class="text-xs text-gray-400">抽成 ¥{{ formatMoney(row.platform_commission_amount) }}</div>
                    </template>
                </el-table-column>
                <el-table-column label="实结金额" width="120">
                    <template #default="{ row }">
                        <span class="text-primary font-bold">¥{{ formatMoney(row.actual_amount) }}</span>
                    </template>
                </el-table-column>
                <el-table-column label="待补平台" width="130">
                    <template #default="{ row }">
                        <template v-if="Number(row.staff_due_left_amount) > 0">
                            <div class="text-warning font-bold">¥{{ formatMoney(row.staff_due_left_amount) }}</div>
                            <div class="text-xs text-gray-400">{{ row.staff_due_collect_status_text || '-' }}</div>
                        </template>
                        <span v-else>-</span>
                    </template>
                </el-table-column>
                <el-table-column prop="settle_way_text" label="结算方式" width="110" />
                <el-table-column label="状态" width="140">
                    <template #default="{ row }">
                        <el-tag :type="getStatusTagType(Number(row.status))">{{ row.status_text }}</el-tag>
                        <el-tag v-if="Number(row.is_refund_blocked) === 1" type="danger" size="small" class="ml-1">
                            退款阻断
                        </el-tag>
                    </template>
                </el-table-column>
                <el-table-column label="结算时间" width="165">
                    <template #default="{ row }">{{ displayDateTime(row.settle_time || row.create_time) }}</template>
                </el-table-column>
                <el-table-column label="操作" width="140" fixed="right">
                    <template #default="{ row }">
                        <el-button type="primary" link @click="openDetail(row)">详情</el-button>
                        <el-button
                            v-if="Number(row.status) === 4"
                            type="primary"
                            link
                            :loading="syncingId === Number(row.id)"
                            @click="handleSync(row)"
                        >
                            同步状态
                        </el-button>
                    </template>
                </el-table-column>
            </el-table>
            <div class="flex justify-end mt-4">
                <el-pagination
                    v-model:current-page="queryParams.page_no"
                    v-model:page-size="queryParams.page_size"
                    :total="total"
                    :page-sizes="[10, 20, 50]"
                    layout="total, sizes, prev, pager, next"
                    @size-change="handleSearch"
                    @current-change="fetchLists"
                />
            </div>
        </el-card>

        <el-drawer v-model="detailVisible" title="结算详情" size="600px">
            <div v-loading="detailLoading" class="settlement-detail">
                <template v-if="detail">
                    <el-alert
                        v-if="Number(detail.is_refund_blocked) === 1"
                        class="mb-4"
                        title="关联订单存在退款流程，结算/补交已暂停"
                        type="error"
                        :closable="false"
                        show-icon
                    />
                    <el-alert
                        v-if="detail.can_receive || detail.can_repay_platform"
                        class="mb-4"
                        title="请前往小程序「服务人员工作台 → 我的结算」完成微信确认收款或补交平台抽成。"
                        type="info"
                        :closable="false"
                        show-icon
                    />

                    <el-descriptions :column="2" border>
                        <el-descriptions-item label="结算单号">{{ detail.settlement_sn || '-' }}</el-descriptions-item>
                        <el-descriptions-item label="状态">
                            <el-tag :type="getStatusTagType(Number(detail.status))">{{ detail.status_text || '-' }}</el-tag>
                        </el-descriptions-item>
                        <el-descriptions-item label="关联订单">
                            {{ detail.order?.order_sn || detail.order_sn || '-' }}
                        </el-descriptions-item>
                        <el-descriptions-item label="服务日期">{{ detail.order?.service_date || '-' }}</el-descriptions-item>
                        <el-descriptions-item label="订单金额">¥{{ formatMoney(detail.order_amount) }}</el-descriptions-item>
                        <el-descriptions-item label="平台抽成">
                            ¥{{ formatMoney(detail.platform_commission_amount) }}
                        </el-descriptions-item>
                        <el-descriptions-item label="平台实收">
                            ¥{{ formatMoney(detail.platform_paid_share_amount) }}
                        </el-descriptions-item>
                        <el-descriptions-item label="实结金额">
                            <span class="text-primary font-bold">¥{{ formatMoney(detail.actual_amount) }}</span>
                        </el-descriptions-item>
                        <el-descriptions-item label="应补平台">
                            ¥{{ formatMoney(detail.staff_due_platform_amount) }}
                        </el-descriptions-item>
                        <el-descriptions-item label="已补平台">
                            ¥{{ formatMoney(detail.staff_due_collected_amount) }}
                        </el-descriptions-item>
                        <el-descriptions-item label="待补平台">
                            <span :class="{ 'text-warning font-bold': Number(detail.staff_due_left_amount) > 0 }">
                                ¥{{ formatMoney(detail.staff_due_left_amount) }}
                            </span>
                        </el-descriptions-item>
                        <el-descriptions-item label="结算方式">{{ detail.settle_way_text || '-' }}</el-descriptions-item>
                        <el-descriptions-item label="创建时间">{{ displayDateTime(detail.create_time) }}</el-descriptions-item>
                        <el-descriptions-item label="结算时间">{{ displayDateTime(detail.settle_time) }}</el-descriptions-item>
                        <el-descriptions-item label="备注" :span="2">{{ detail.remark || '-' }}</el-descriptions-item>
                    </el-descriptions>

                    <template v-if="detail.transfers?.length">
                        <div class="settlement-detail__section-title">微信转账流水</div>
                        <el-table :data="detail.transfers" size="small" border>
                            <el-table-column label="转账单号" min-width="160" show-overflow-tooltip>
                                <template #default="{ row }">
                                    {{ row.transfer_bill_no || row.out_bill_no || '-' }}
                                </template>
                            </el-table-column>
                            <el-table-column label="金额" width="100">
                                <template #default="{ row }">¥{{ formatMoney(row.amount) }}</template>
                            </el-table-column>
                            <el-table-column label="状态" width="100">
                                <template #default="{ row }">
                                    {{ row.status_text || getTransferStatusText(Number(row.status)) }}
                                </template>
                            </el-table-column>
                            <el-table-column label="时间" width="160">
                                <template #default="{ row }">
                                    {{ displayDateTime(row.send_time || row.create_time) }}
                                </template>
                            </el-table-column>
                            <el-table-column label="失败原因" min-width="150" show-overflow-tooltip>
                                <template #default="{ row }">{{ row.fail_reason || '-' }}</template>
                            </el-table-column>
                        </el-table>
                    </template>
                </template>
            </div>
        </el-drawer>
    </admin-page-shell>
</template>

<script setup lang="ts" name="staffCenterSettlement">
import { formatDateTime, formatMoney } from '@shared/utils/format'
import { computed, onMounted, reactive, ref } from 'vue'

import { mySettlementDetail, mySettlementLists, mySettlementSync } from '@/api/staff-center'
import feedback from '@/utils/feedback'

type TagType = 'primary' | 'success' | 'warning' | 'info' | 'danger'

const queryParams = reactive({
    page_no: 1,
    page_size: 15,
    settlement_sn: '',
    order_sn: '',
    status: '' as number | string,
    only_due: 0,
    start_date: '',
    end_date: ''
})

const tableData = ref<any[]>([])
const total = ref(0)
const loading = ref(false)
const syncingId = ref(0)
const summary = reactive({
    total_count: 0,
    total_actual_amount: 0,
    settled_count: 0,
    settled_amount: 0,
    wait_confirm_count: 0,
    repay_count: 0,
    due_left_amount: 0
})

const detailVisible = ref(false)
const detailLoading = ref(false)
const detail = ref<any>(null)

const onlyDue = computed<boolean>({
    get: () => Number(queryParams.only_due) === 1,
    set: (value) => {
        queryParams.only_due = value ? 1 : 0
    }
})

const dateRange = computed<string[]>({
    get: () => {
        if (!queryParams.start_date || !queryParams.end_date) {
            return []
        }
        return [queryParams.start_date, queryParams.end_date]
    },
    set: (value) => {
        queryParams.start_date = value?.[0] || ''
        queryParams.end_date = value?.[1] || ''
    }
})

const fetchLists = async () => {
    loading.value = true
    try {
        const res = await mySettlementLists({ ...queryParams })
        tableData.value = res?.lists || []
        total.value = Number(res?.count || 0)
        Object.assign(summary, res?.summary || {})
    } finally {
        loading.value = false
    }
}

const handleSearch = () => {
    queryParams.page_no = 1
    fetchLists()
}

const handleReset = () => {
    Object.assign(queryParams, {
        page_no: 1,
        settlement_sn: '',
        order_sn: '',
        status: '',
        only_due: 0,
        start_date: '',
        end_date: ''
    })
    fetchLists()
}

const applyStatusFilter = (status: number) => {
    const isActive = Number(queryParams.only_due) === 0 && queryParams.status !== '' && Number(queryParams.status) === status
    queryParams.only_due = 0
    queryParams.status = isActive ? '' : status
    handleSearch()
}

const toggleDueFilter = () => {
    queryParams.only_due = Number(queryParams.only_due) === 1 ? 0 : 1
    handleSearch()
}

const getOrderItem = (row: any) => row?.orderItem || row?.order_item || {}

const displayDateTime = (value: number | string | null | undefined) => {
    return formatDateTime(value, 'YYYY-MM-DD HH:mm:ss', '') || '-'
}

const getStatusTagType = (status: number): TagType => {
    const map: Record<number, TagType> = {
        0: 'warning',
        1: 'success',
        2: 'info',
        3: 'danger',
        4: 'primary',
        5: 'info'
    }
    return map[status] || 'info'
}

const getTransferStatusText = (status: number) => {
    const map: Record<number, string> = {
        0: '待发起',
        1: '转账中',
        2: '待确认收款',
        3: '已到账',
        4: '转账失败',
        5: '已关闭'
    }
    return map[status] || '-'
}

const openDetail = async (row: any) => {
    detailVisible.value = true
    detailLoading.value = true
    detail.value = null
    try {
        detail.value = await mySettlementDetail({ id: Number(row.id) })
    } finally {
        detailLoading.value = false
    }
}

const handleSync = async (row: any) => {
    syncingId.value = Number(row.id)
    try {
        await mySettlementSync({ id: Number(row.id) })
        feedback.msgSuccess('同步成功')
        await fetchLists()
    } finally {
        syncingId.value = 0
    }
}

onMounted(() => {
    fetchLists()
})
</script>

<style lang="scss" scoped>
.settlement-summary {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 12px;
}

.settlement-summary__card {
    display: flex;
    flex-direction: column;
    gap: 6px;
    align-items: flex-start;
    min-height: 92px;
    padding: 16px 18px;
    border: 1px solid var(--admin-color-border);
    border-radius: var(--admin-radius-md);
    background: var(--admin-surface-card);
}

.settlement-summary__card--clickable {
    cursor: pointer;
    transition: border-color 0.16s ease, box-shadow 0.16s ease;

    &:hover {
        border-color: var(--el-color-primary);
    }

    &.is-active {
        border-color: var(--el-color-primary);
        box-shadow: inset 0 0 0 1px var(--el-color-primary);
    }
}

.settlement-summary__label {
    font-size: 13px;
    color: var(--admin-color-muted);
}

.settlement-summary__value {
    font-size: 24px;
    font-weight: 600;
    line-height: 1.2;
    font-variant-numeric: tabular-nums;
    color: var(--admin-color-title);

    &.is-primary {
        color: var(--el-color-primary);
    }

    &.is-success {
        color: var(--el-color-success);
    }

    &.is-danger {
        color: var(--el-color-danger);
    }
}

.settlement-summary__sub {
    font-size: 12px;
    color: var(--admin-color-muted);
}

.settlement-detail {
    min-height: 200px;
}

.settlement-detail__section-title {
    margin: 18px 0 10px;
    font-size: 14px;
    font-weight: 600;
    color: var(--admin-color-title);
}

@media (max-width: 960px) {
    .settlement-summary {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}
</style>
