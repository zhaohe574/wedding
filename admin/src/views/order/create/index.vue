<template>
    <admin-page-shell class="order-create-page" :title="pageTitle">
        <template #extra>
            <el-button @click="goOrderList">返回订单列表</el-button>
        </template>

        <div v-if="!created" class="order-create-page__form">
            <order-entry-form
                ref="entryFormRef"
                layout="page"
                :active="true"
                :initial-entry-type="initialEntryType"
                :add-offline="orderAddOffline"
                :add-commercial="orderAddCommercial"
                :estimate-offline="orderEstimateOffline"
                :offline-main-packages="orderOfflineMainPackages"
                :offline-role-candidates="orderOfflineRoleCandidates"
                :get-addon-config="staffGetAddonConfig"
                :load-staff-options="staffAll"
                @created="handleCreated"
                @update:entry-type="handleEntryTypeChange"
            />
        </div>

        <div v-else class="order-create-success">
            <div class="success-card">
                <div class="success-card__icon">
                    <icon name="el-icon-Check" :size="30" />
                </div>
                <h2 class="success-card__title">订单已创建 · 档期已预占</h2>
                <p class="success-card__no">
                    订单编号
                    <span class="success-card__sn">{{ created.order_sn || '—' }}</span>
                    <el-button
                        v-if="created.order_sn"
                        link
                        type="primary"
                        size="small"
                        @click="copyOrderSn"
                    >
                        <icon name="el-icon-CopyDocument" :size="14" />
                        <span class="ml-1">复制</span>
                    </el-button>
                </p>

                <div class="success-grid">
                    <div class="success-item">
                        <span class="success-item__k">订单状态</span>
                        <span class="success-item__v">
                            <em class="success-tag">待付款 · 档期已预占 · 未收款</em>
                        </span>
                    </div>
                    <div class="success-item">
                        <span class="success-item__k">服务日期</span>
                        <span class="success-item__v">{{ created.service_date || '—' }}</span>
                    </div>
                    <div class="success-item">
                        <span class="success-item__k">服务人员</span>
                        <span class="success-item__v">{{ created.staff_name || '—' }}</span>
                    </div>
                    <div class="success-item">
                        <span class="success-item__k">联系人 / 绑定状态</span>
                        <span class="success-item__v">{{ customerText }}</span>
                    </div>
                    <div class="success-item">
                        <span class="success-item__k">应付总额</span>
                        <span class="success-item__v">¥{{ formatAmount(created.pay_amount) }}</span>
                    </div>
                    <div class="success-item">
                        <span class="success-item__k">
                            {{ created.entry_type === 'commercial' ? '商单名称' : '定金 / 尾款' }}
                        </span>
                        <span class="success-item__v">{{ tailText }}</span>
                    </div>
                </div>

                <div class="success-note">
                    <icon name="el-icon-InfoFilled" :size="14" />
                    <span>
                        录单不收款。可在订单详情邀请客户微信支付或补传线下收款凭证；提交线下凭证审核期间将挂起线上支付。
                    </span>
                </div>

                <div class="success-actions">
                    <el-button type="primary" class="success-btn success-btn--primary" @click="goDetail">
                        查看订单详情
                    </el-button>
                    <el-button class="success-btn" @click="handleCreateAgain">继续录入下一单</el-button>
                    <el-button class="success-btn success-btn--text" @click="goOrderList">
                        返回订单列表
                    </el-button>
                </div>
            </div>
        </div>
    </admin-page-shell>
</template>

<script lang="ts" setup name="OrderCreatePage">
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'

import {
    orderAddCommercial,
    orderAddOffline,
    orderEstimateOffline,
    orderOfflineMainPackages,
    orderOfflineRoleCandidates
} from '@/api/order'
import { staffAll, staffGetAddonConfig } from '@/api/staff'
import OrderEntryForm from '@/components/order/OrderEntryForm.vue'
import feedback from '@/utils/feedback'
import { formatMoney } from '@shared/utils/format'

type EntryType = 'normal' | 'commercial'

interface CreatedOrderSummary {
    order_id: number
    order_sn: string
    order_status: number
    entry_type: EntryType
    service_date: string
    pay_amount: number
    deposit_amount: number
    balance_amount: number
    contact_name: string
    contact_mobile: string
    is_bound_user: boolean
    matched_user_label?: string
    main_title: string
    staff_name: string
    region_text: string
}

const route = useRoute()
const router = useRouter()

const entryFormRef = ref<InstanceType<typeof OrderEntryForm>>()
const created = ref<CreatedOrderSummary | null>(null)
const currentEntryType = ref<EntryType>(route.query.type === 'commercial' ? 'commercial' : 'normal')

const pageTitle = computed(() => {
    if (created.value) {
        return created.value.entry_type === 'commercial' ? '商单登记成功' : '订单创建成功'
    }
    return currentEntryType.value === 'commercial' ? '录入商单' : '新建订单'
})

const initialEntryType = computed<EntryType>(() =>
    route.query.type === 'commercial' ? 'commercial' : 'normal'
)

const formatAmount = (value: unknown) => {
    const num = Number(value || 0)
    return formatMoney(Number.isFinite(num) ? Math.round(num * 100) / 100 : 0)
}

const customerText = computed(() => {
    if (!created.value) return '—'
    const name = created.value.contact_name || '—'
    const mobile = created.value.contact_mobile || ''
    const bind = created.value.is_bound_user
        ? `平台账号${created.value.matched_user_label ? ` · ${created.value.matched_user_label}` : ''}`
        : created.value.entry_type === 'commercial'
          ? '商单客户'
          : '临时客户'
    return `${name}${mobile ? `（${mobile}）` : ''} · ${bind}`
})

const tailText = computed(() => {
    if (!created.value) return '—'
    if (created.value.entry_type === 'commercial') {
        return created.value.main_title || '—'
    }
    if (Number(created.value.deposit_amount || 0) > 0) {
        return `¥${formatAmount(created.value.deposit_amount)} / ¥${formatAmount(
            created.value.balance_amount
        )}`
    }
    return '全款支付'
})

const handleEntryTypeChange = (type: EntryType) => {
    currentEntryType.value = type === 'commercial' ? 'commercial' : 'normal'
}

const handleCreated = (summary: CreatedOrderSummary) => {
    created.value = summary
    currentEntryType.value = summary.entry_type
}

const copyOrderSn = async () => {
    const sn = created.value?.order_sn || ''
    if (!sn) return
    try {
        if (navigator.clipboard?.writeText) {
            await navigator.clipboard.writeText(sn)
            feedback.msgSuccess('订单编号已复制')
            return
        }
        throw new Error('clipboard unavailable')
    } catch (error) {
        try {
            const textarea = document.createElement('textarea')
            textarea.value = sn
            textarea.style.position = 'fixed'
            textarea.style.opacity = '0'
            document.body.appendChild(textarea)
            textarea.select()
            const ok = document.execCommand('copy')
            document.body.removeChild(textarea)
            if (ok) {
                feedback.msgSuccess('订单编号已复制')
                return
            }
        } catch (fallbackError) {
            // ignore
        }
        feedback.msgWarning('复制失败，请手动复制订单编号')
    }
}

const goOrderList = () => {
    router.push({ path: '/order/lists' })
}

const goDetail = () => {
    if (!created.value) {
        goOrderList()
        return
    }
    router.push({
        path: '/order/lists',
        query: {
            detail_id: created.value.order_id,
            biz_scope: created.value.entry_type === 'commercial' ? 'commercial' : 'normal'
        }
    })
}

const handleCreateAgain = () => {
    created.value = null
    currentEntryType.value = initialEntryType.value
    router.replace({
        path: '/order/create',
        query: { type: initialEntryType.value === 'commercial' ? 'commercial' : 'normal' }
    })
}

watch(
    () => route.query.type,
    (type) => {
        if (created.value) return
        currentEntryType.value = type === 'commercial' ? 'commercial' : 'normal'
    }
)
</script>

<style lang="scss" scoped>
.order-create-page {
    min-height: 100%;
}

.order-create-page__form {
    min-width: 0;
}

.order-create-success {
    padding: 8px 0 24px;
}

.success-card {
    max-width: 720px;
    margin: 12px auto 0;
    padding: 36px 40px 32px;
    background: var(--admin-surface-card);
    border: 1px solid var(--admin-color-border);
    border-radius: var(--admin-radius-lg);
    box-shadow: var(--admin-shadow-medium);
    text-align: center;
}

.success-card__icon {
    width: 64px;
    height: 64px;
    margin: 0 auto 14px;
    border-radius: 50%;
    display: grid;
    place-items: center;
    background: #e9f5ee;
    border: 1px solid #bfe0cc;
    color: #2f7a4f;
}

.success-card__title {
    margin: 0 0 6px;
    font-size: 20px;
    font-weight: 600;
    color: var(--admin-color-title);
}

.success-card__no {
    display: flex;
    align-items: center;
    justify-content: center;
    flex-wrap: wrap;
    gap: 6px;
    margin: 0 0 22px;
    font-size: 13px;
    color: var(--admin-color-muted);
}

.success-card__sn {
    color: #1f4d7a;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
}

.success-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px;
    margin-bottom: 16px;
    text-align: left;
}

.success-item {
    display: flex;
    flex-direction: column;
    gap: 4px;
    padding: 12px 14px;
    background: var(--admin-surface-soft);
    border: 1px solid #e9eef4;
    border-radius: 12px;
}

.success-item__k {
    font-size: 12px;
    color: var(--admin-color-muted);
}

.success-item__v {
    font-size: 14px;
    font-weight: 500;
    color: var(--admin-color-title);
    word-break: break-all;
}

.success-tag {
    font-style: normal;
    display: inline-block;
    padding: 1px 8px;
    border-radius: 999px;
    background: #fdf3e2;
    border: 1px solid #f0d7ad;
    color: #a15c07;
    font-size: 12px;
    font-weight: 500;
}

.success-note {
    display: flex;
    align-items: flex-start;
    gap: 8px;
    text-align: left;
    padding: 12px 14px;
    border-radius: 10px;
    background: #f5f8fb;
    border: 1px solid #e3ecf5;
    color: #4b5c72;
    font-size: 12px;
    line-height: 1.6;
}

.success-note :deep(.el-icon) {
    flex: none;
    margin-top: 3px;
    color: #1f4d7a;
}

.success-actions {
    display: flex;
    justify-content: center;
    gap: 10px;
    margin-top: 22px;
    flex-wrap: wrap;
}

.success-btn {
    height: 40px;
    padding: 0 20px;
    border-radius: 10px;
    font-size: 14px;
}

.success-btn--primary {
    --el-button-bg-color: #1f4d7a;
    --el-button-border-color: #1f4d7a;
    --el-button-hover-bg-color: #173d61;
    --el-button-hover-border-color: #173d61;
    --el-button-active-bg-color: #173d61;
    --el-button-active-border-color: #173d61;
    font-weight: 500;
}

.success-btn--text {
    border-color: transparent;
    background: transparent;
    color: #1f4d7a;
}

.success-btn--text:hover {
    background: #edf3f9;
    border-color: transparent;
    color: #1f4d7a;
}

@media (max-width: 720px) {
    .success-card {
        padding: 26px 18px 24px;
    }

    .success-grid {
        grid-template-columns: minmax(0, 1fr);
    }
}
</style>
