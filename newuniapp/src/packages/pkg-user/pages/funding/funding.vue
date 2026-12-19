<template>
    <page-shell
        title="我的出资"
        bg="page"
        :show-back="true"
        :pull-refresh="true"
        @refresh="onRefresh"
    >
        <view class="page-wrap funding">
            <!-- 出资保护总览卡 -->
            <view class="funding__hero">
                <text class="funding__hero-label">本人历史出资与原路退款保障</text>
                <view class="funding__stats">
                    <view class="funding__stat">
                        <view v-if="heroSkeleton" class="funding__stat-sk" />
                        <text v-else class="funding__stat-val t-num">¥{{ formatMoney(data?.total_paid_amount || 0) }}</text>
                        <text class="funding__stat-k">累计本人支付</text>
                    </view>
                    <view class="funding__stat">
                        <view v-if="heroSkeleton" class="funding__stat-sk" />
                        <text v-else class="funding__stat-val t-num">¥{{ formatMoney(data?.total_refunded_amount || 0) }}</text>
                        <text class="funding__stat-k">累计原路退回</text>
                    </view>
                    <view class="funding__stat">
                        <view v-if="heroSkeleton" class="funding__stat-sk" />
                        <text v-else class="funding__stat-val t-num">{{ data?.active_refund_count || 0 }}</text>
                        <text class="funding__stat-k">处理中退款</text>
                    </view>
                </view>
                <text class="funding__hero-note">
                    即便关系解除或代办转交，你本人支付的每笔款项、退款进度与异议申诉权仍独立保留。
                </text>
            </view>

            <view v-if="loading" class="funding__sk">
                <base-skeleton :rows="4" />
            </view>

            <base-empty
                v-else-if="error"
                status="error"
                :error-kind="view?.errorKind || 'unknown'"
                :error-text="view?.title"
                :desc="view?.desc"
                :primary-action="view?.primaryAction"
                @primary="onPrimary"
                @retry="load()"
            />

            <base-empty
                v-else-if="!orders.length"
                status="empty"
                empty-icon="empty-order"
                empty-text="暂无本人支付记录"
                desc="当你完成微信支付或经核实的线下收款后，出资记录将集中展示在这里"
            />

            <view v-else class="funding__list">
                <base-card v-for="o in orders" :key="o.order_id">
                    <view class="fo__head">
                        <view class="fo__title-wrap">
                            <text class="fo__title ellipsis">{{ o.order_title || '婚庆服务订单' }}</text>
                            <text class="fo__sn t-num">{{ o.order_sn }} · {{ o.service_date || '档期待定' }}</text>
                        </view>
                        <status-tag
                            :label="o.fulfillment_text || o.order_status_desc"
                            tone="primary"
                            size="sm"
                            :dot="false"
                        />
                    </view>

                    <view class="fo__summary">
                        <text class="fo__sum-txt">
                            本人已付 <text class="t-num fo__strong">¥{{ formatMoney(o.my_paid_amount) }}</text>
                            <text v-if="Number(o.my_refunded_amount) > 0">
                                · 已退 <text class="t-num">¥{{ formatMoney(o.my_refunded_amount) }}</text>
                            </text>
                        </text>
                        <view class="fo__link hit-88" hover-class="is-pressed" @tap="goOrderDetail(o.order_id)">
                            <text class="fo__link-txt">查看订单</text>
                            <tn-icon name="right" :size="20" />
                        </view>
                    </view>

                    <!-- 本人付款明细 -->
                    <view v-if="o.payments.length" class="fo__subblock">
                        <text class="fo__sub-title">本人付款记录</text>
                        <view v-for="p in o.payments" :key="p.id" class="fo__row">
                            <view class="fo__row-left">
                                <text class="fo__row-main">{{ p.pay_type_desc }} · {{ p.pay_way_desc }}</text>
                                <text class="fo__row-sub t-num">{{ p.pay_time || p.payment_sn }}</text>
                            </view>
                            <view class="fo__row-right">
                                <text class="fo__row-amt t-num">¥{{ formatMoney(p.pay_amount) }}</text>
                                <text v-if="!p.payer_verified" class="fo__unverified">待财务核实</text>
                            </view>
                        </view>
                    </view>

                    <!-- 关联退款与一键提出异议 -->
                    <view v-if="o.refunds.length" class="fo__subblock">
                        <text class="fo__sub-title">退款记录</text>
                        <view v-for="r in o.refunds" :key="r.id" class="fo__refund">
                            <view class="fo__refund-top">
                                <text class="fo__row-main t-num">¥{{ formatMoney(r.refund_amount) }} · {{ r.refund_status_desc }}</text>
                                <status-tag
                                    v-if="r.objection_paused"
                                    label="异议暂停中"
                                    tone="warning"
                                    size="sm"
                                    :dot="false"
                                />
                            </view>
                            <text class="fo__row-sub t-num">退款单号 {{ r.refund_sn }} · {{ r.create_time }}</text>
                            <view v-if="r.can_object" class="fo__refund-op">
                                <base-button
                                    text="对本笔退款提出异议"
                                    variant="danger"
                                    size="sm"
                                    :block="false"
                                    @click="openObjection(r)"
                                />
                            </view>
                        </view>
                    </view>
                </base-card>
            </view>
        </view>

        <snap-sheet
            v-model="objectionVisible"
            title="提出退款异议"
            initial-snap="half"
            :enable-full="true"
            :close-on-mask="false"
            :has-foot="true"
        >
            <view class="fobs">
                <view class="fobs__alert">
                    <tn-icon name="warning" :size="26" />
                    <text class="fobs__alert-t">
                        提交后将立即暂停本笔退款审核与打款；客服工作时间内 2 工作小时首响、24 工作小时内核实，超时自动升级主管。
                    </text>
                </view>
                <text v-if="objectionTarget.refund_sn" class="fo__row-sub t-num">退款单号 {{ objectionTarget.refund_sn }}</text>
                <form-field
                    label="异议原因"
                    type="textarea"
                    layout="stack"
                    :required="true"
                    placeholder="请说明异议原因（不少于 4 个字）"
                    :maxlength="400"
                    count
                    :model-value="objectionReason"
                    @update:model-value="(v: string) => (objectionReason = v)"
                />
            </view>
            <template #foot>
                <view class="fobs__foot">
                    <view class="fobs__sub">
                        <base-button text="返回" variant="ghost" size="md" :disabled="objectionBusy" @click="objectionVisible = false" />
                    </view>
                    <view class="fobs__main">
                        <base-button text="提交异议并暂停退款" variant="danger" size="md" :loading="objectionBusy" @click="submitFundingObjection" />
                    </view>
                </view>
            </template>
        </snap-sheet>
        <app-toast />
    </page-shell>
</template>

<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { onShow } from '@dcloudio/uni-app'
import type { MyFundingResponseDto } from '@shared/contracts'
import { formatMoney } from '@shared/utils/format'
import { getMyFunding, submitRefundObjection } from '@/api/wedding-relation'
import { navigate } from '@/utils/link'
import { toast } from '@/composables/useToast'
import { haptic } from '@/utils/haptics'
import { resolveErrorView } from '@/utils/resolveErrorView'

const loading = ref(true)
const rawError = ref<unknown>(null)
const error = computed(() => !!rawError.value)
const view = computed(() => resolveErrorView(rawError.value as any, { hasForm: false }))
const data = ref<MyFundingResponseDto | null>(null)
const objectionVisible = ref(false)
const objectionBusy = ref(false)
const objectionReason = ref('')
const objectionTarget = reactive({ id: 0, refund_sn: '' })

const orders = computed(() => data.value?.orders || [])
/** 首屏尚未拿到数据时的汇总位骨架占位，避免先闪三个 ¥0 / 0 */
const heroSkeleton = computed(() => loading.value && !data.value)

async function load(silent = false) {
    if (!silent) {
        loading.value = true
        rawError.value = null
    }
    try {
        data.value = await getMyFunding()
        rawError.value = null
    } catch (e) {
        if (silent) {
            // 下拉刷新/回访静默失败仅轻提示，不清屏
            toast.error('刷新失败，请稍后重试')
            return
        }
        rawError.value = e
    } finally {
        if (!silent) loading.value = false
    }
}

function onPrimary() {
    const kind = view.value?.primaryAction?.kind
    if (kind === 'retry' || kind === 'refresh') {
        void load()
        return
    }
    if (kind === 'login') {
        navigate({ path: '/pages/login/login' })
        return
    }
    if (kind === 'reselect' || kind === 'back') uni.navigateBack()
}

function goOrderDetail(orderId: number) {
    navigate({ path: '/packages/pkg-order/pages/detail/detail', query: { id: orderId } })
}

function openObjection(r: { id: number; refund_sn: string }) {
    objectionTarget.id = r.id
    objectionTarget.refund_sn = r.refund_sn
    objectionReason.value = ''
    objectionVisible.value = true
}

async function submitFundingObjection() {
    if (objectionBusy.value || !objectionTarget.id) return
    const text = objectionReason.value.trim()
    if (text.length < 4) {
        toast.info('请填写不少于 4 个字的异议原因')
        return
    }
    objectionBusy.value = true
    try {
        haptic('medium', 'funding-objection')
        await submitRefundObjection({ refund_id: objectionTarget.id, reason: text })
        toast.success('已提出异议，本笔退款已暂停')
        objectionVisible.value = false
        await load()
    } catch (e: any) {
        toast.error(e?.message || '提交异议失败')
    } finally {
        objectionBusy.value = false
    }
}

function onRefresh(done: () => void) {
    void load(true).finally(done)
}

/** 首次由 onShow 走首屏加载；后续回访静默刷新，不闪整屏骨架 */
let firstShown = false

onShow(() => {
    if (!firstShown) {
        firstShown = true
        void load(false)
        return
    }
    void load(true)
})
</script>

<style lang="scss" scoped>
.funding {
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
    padding: var(--sp-3) var(--page-gutter) var(--sp-6);
}

.funding__hero {
    padding: var(--sp-4);
    border-radius: var(--r-lg);
    background: linear-gradient(145deg, var(--c-dark-1) 0%, var(--c-dark-2) 100%);
    color: var(--c-on-dark);
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
    box-shadow: var(--shadow-card);
}

.funding__hero-label {
    font-size: var(--fs-xs);
    color: var(--c-brand-soft);
    letter-spacing: 1rpx;
}

.funding__stats {
    display: flex;
    gap: var(--sp-2);
}

.funding__stat {
    flex: 1;
    display: flex;
    flex-direction: column;
    gap: var(--sp-1);
}

.funding__stat-val {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-on-dark);
}

.funding__stat-sk {
    width: 72%;
    height: 40rpx;
    border-radius: var(--r-xs);
    background: var(--c-on-dark-fill-3);
}

.funding__stat-k {
    font-size: var(--fs-xs);
    color: var(--c-on-dark-2);
}

.funding__hero-note {
    font-size: var(--fs-xs);
    color: var(--c-on-dark-2);
    line-height: var(--lh-body);
}

.funding__sk {
    padding: var(--sp-2) 0;
}

.funding__list {
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}

.fo__head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: var(--sp-2);
    padding-bottom: var(--sp-2);
    border-bottom: 1rpx solid var(--c-line);
}

.fo__title-wrap {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: var(--sp-1);
}

.fo__title {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
}

.fo__sn {
    font-size: var(--fs-xs);
    color: var(--c-ink-3);
}

.fo__summary {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: var(--sp-2) 0;
}

.fo__sum-txt {
    font-size: var(--fs-xs);
    color: var(--c-ink-2);
}

.fo__strong {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
}

.fo__link {
    display: flex;
    align-items: center;
    gap: var(--sp-1);
    color: var(--c-brand-text);
}

.fo__link-txt {
    font-size: var(--fs-xs);
    font-weight: var(--fw-medium);
}

.fo__subblock {
    margin-top: var(--sp-2);
    padding-top: var(--sp-2);
    border-top: 1rpx solid var(--c-line);
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.fo__sub-title {
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: var(--c-ink-2);
}

.fo__row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}

.fo__row-left {
    display: flex;
    flex-direction: column;
    gap: var(--sp-1);
}

.fo__row-right {
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    gap: var(--sp-1);
}

.fo__row-main {
    font-size: var(--fs-md);
    color: var(--c-ink);
    font-weight: var(--fw-medium);
}

.fo__row-sub {
    font-size: var(--fs-xs);
    color: var(--c-ink-3);
}

.fo__row-amt {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
}

.fo__unverified {
    font-size: var(--fs-xs);
    color: var(--c-warning);
}

.fo__refund {
    padding: var(--sp-2);
    border-radius: var(--r-sm);
    background: var(--c-surface-2);
    display: flex;
    flex-direction: column;
    gap: var(--sp-1);
}

.fo__refund-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}

.fo__refund-op {
    margin-top: var(--sp-1);
}
.fobs { display: flex; flex-direction: column; gap: var(--sp-3); padding-bottom: var(--sp-3); }
.fobs__alert { display: flex; align-items: flex-start; gap: var(--sp-2); padding: var(--sp-3); border-radius: var(--r-md); background: var(--c-warning-bg); border: 1rpx solid var(--c-warning-border); color: var(--c-warning); }
.fobs__alert-t { flex: 1; font-size: var(--fs-xs); line-height: var(--lh-body); }
.fobs__foot { display: flex; gap: var(--sp-2); }
.fobs__sub { width: 36%; }
.fobs__main { flex: 1; }
</style>
