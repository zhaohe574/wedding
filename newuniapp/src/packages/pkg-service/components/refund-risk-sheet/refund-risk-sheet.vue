<template>
    <snap-sheet
        :model-value="modelValue"
        title="确认申请退款"
        initial-snap="half"
        :enable-full="true"
        :close-on-mask="false"
        :has-foot="true"
        @update:model-value="onClose"
    >
        <view class="ors">
            <view v-if="loading" class="ors__sk">
                <base-skeleton :rows="4" />
            </view>

            <view v-else-if="loadError" class="ors__err">
                <text class="ors__err-txt">{{ loadError }}</text>
                <base-button text="重试核对" variant="ghost" size="sm" :block="false" @click="loadPreview" />
            </view>

            <template v-else-if="preview">
                <view class="ors__head">
                    <text class="ors__title">{{ preview.order_title || '婚庆服务订单' }}</text>
                    <text class="ors__sn t-num">订单编号 {{ preview.order_sn }}</text>
                </view>

                <view v-if="preview.existing_refund_id > 0" class="ors__alert ors__alert--info">
                    <tn-icon name="tips" :size="26" />
                    <view class="ors__alert-body">
                        <text class="ors__alert-title">本单已有进行中的退款申请</text>
                        <text class="ors__alert-desc">无需重复提交，请返回订单详情查看当前审核与退款进度。</text>
                    </view>
                </view>

                <view class="ors__amount-box">
                    <text class="ors__amount-label">预计可退金额</text>
                    <text class="ors__amount-val t-num">¥{{ formatMoney(preview.refundable_amount) }}</text>
                </view>

                <view class="ors__block">
                    <view class="ors__block-head">
                        <text class="ors__block-title">退款去向（按原支付笔数拆分）</text>
                        <status-tag v-if="preview.has_non_self_payer" label="含他人付款" tone="warning" size="sm" :dot="false" />
                    </view>
                    <view v-for="item in preview.destinations" :key="item.payment_id" class="ors__dest">
                        <view class="ors__dest-top">
                            <text class="ors__dest-amt t-num">¥{{ formatMoney(item.amount) }}</text>
                            <text class="ors__dest-payer">{{ item.payer_name }}{{ item.is_self_paid ? '（本人）' : '' }}</text>
                        </view>
                        <text class="ors__dest-desc">{{ item.destination_desc }}</text>
                    </view>
                    <view v-if="preview.has_unverified_payer" class="ors__alert ors__alert--warn">
                        <tn-icon name="warning" :size="24" />
                        <text class="ors__alert-desc">部分线下付款人待财务核实，审核期间不会自动打款，将以实际原付款渠道为准。</text>
                    </view>
                </view>

                <view v-if="preview.notify_partner" class="ors__partner">
                    <tn-icon name="notice" :size="26" />
                    <view class="ors__partner-body">
                        <text class="ors__partner-title">此次退款将实时通知伴侣</text>
                        <text class="ors__partner-sub">
                            {{ preview.notify_partner.display_name }} · {{ preview.notify_partner.seat_role_label }}（对方可随时在打款前提出异议暂停退款）
                        </text>
                    </view>
                </view>
            </template>
        </view>

        <template #foot>
            <view class="ors__foot">
                <view class="ors__foot-sub">
                    <base-button text="返回修改" variant="ghost" size="md" :disabled="submitting" @click="onClose(false)" />
                </view>
                <view class="ors__foot-main">
                    <base-button
                        :text="preview?.existing_refund_id ? '已知晓' : '确认提交退款'"
                        :variant="preview?.existing_refund_id ? 'ink' : 'danger'"
                        size="md"
                        :loading="submitting"
                        :disabled="loading || !!loadError"
                        @click="onConfirmRefund"
                    />
                </view>
            </view>
        </template>
    </snap-sheet>
</template>

<script setup lang="ts">
import { ref, watch } from 'vue'
import type { RefundPreviewDto } from '@shared/contracts'
import { formatMoney } from '@shared/utils/format'
import { getRefundPreview } from '@/api/wedding-relation'

const props = withDefaults(defineProps<{ modelValue: boolean; orderId?: number; submitting?: boolean }>(), {
    orderId: 0,
    submitting: false
})
const emit = defineEmits<{ (e: 'update:modelValue', v: boolean): void; (e: 'confirmRefund', p: RefundPreviewDto): void }>()

const loading = ref(false)
const loadError = ref('')
const preview = ref<RefundPreviewDto | null>(null)

watch(() => [props.modelValue, props.orderId], ([open]) => {
    if (open && props.orderId > 0) void loadPreview()
})

async function loadPreview() {
    if (!props.orderId) return
    loading.value = true
    loadError.value = ''
    try {
        preview.value = await getRefundPreview(props.orderId)
    } catch (e: any) {
        loadError.value = e?.message || '退款去向核对失败，请重试'
    } finally {
        loading.value = false
    }
}

function onClose(v: boolean) {
    if (!props.submitting) emit('update:modelValue', v)
}

function onConfirmRefund() {
    if (!preview.value || props.submitting) return
    if (preview.value.existing_refund_id > 0) {
        emit('update:modelValue', false)
        return
    }
    emit('confirmRefund', preview.value)
}
</script>

<style lang="scss" scoped>
.ors { display: flex; flex-direction: column; gap: var(--sp-3); padding-bottom: var(--sp-3); }
.ors__sk, .ors__err { padding: var(--sp-4) 0; display: flex; flex-direction: column; align-items: center; gap: var(--sp-2); }
.ors__err-txt { font-size: var(--fs-md); color: var(--c-danger); }
.ors__head { display: flex; flex-direction: column; gap: var(--sp-1); }
.ors__title { font-size: var(--fs-lg); font-weight: var(--fw-semibold); color: var(--c-ink); }
.ors__sn { font-size: var(--fs-xs); color: var(--c-ink-3); }
.ors__amount-box { padding: var(--sp-3); border-radius: var(--r-md); background: var(--c-surface-2); display: flex; align-items: baseline; justify-content: space-between; }
.ors__amount-label { font-size: var(--fs-md); color: var(--c-ink-2); }
.ors__amount-val { font-size: var(--fs-xl); font-weight: var(--fw-semibold); color: var(--c-danger); }
.ors__block { display: flex; flex-direction: column; gap: var(--sp-2); }
.ors__block-head { display: flex; align-items: center; justify-content: space-between; gap: var(--sp-2); }
.ors__block-title { font-size: var(--fs-md); font-weight: var(--fw-semibold); color: var(--c-ink); }
.ors__dest { padding: var(--sp-3); border-radius: var(--r-md); background: var(--c-surface); border: 1rpx solid var(--c-line); display: flex; flex-direction: column; gap: var(--sp-1); }
.ors__dest-top { display: flex; align-items: center; justify-content: space-between; gap: var(--sp-2); }
.ors__dest-amt { font-size: var(--fs-md); font-weight: var(--fw-semibold); color: var(--c-ink); }
.ors__dest-payer { font-size: var(--fs-md); font-weight: var(--fw-medium); color: var(--c-ink-2); }
.ors__dest-desc { font-size: var(--fs-xs); color: var(--c-ink-3); line-height: var(--lh-body); }
.ors__partner { display: flex; align-items: flex-start; gap: var(--sp-2); padding: var(--sp-3); border-radius: var(--r-md); background: var(--c-info-bg); border: 1rpx solid var(--c-info-border); color: var(--c-info); }
.ors__partner-body { flex: 1; display: flex; flex-direction: column; gap: var(--sp-1); }
.ors__partner-title { font-size: var(--fs-md); font-weight: var(--fw-semibold); }
.ors__partner-sub { font-size: var(--fs-xs); line-height: var(--lh-body); }
.ors__alert { display: flex; align-items: flex-start; gap: var(--sp-2); padding: var(--sp-3); border-radius: var(--r-md); }
.ors__alert--warn { background: var(--c-warning-bg); border: 1rpx solid var(--c-warning-border); color: var(--c-warning); }
.ors__alert--info { background: var(--c-info-bg); border: 1rpx solid var(--c-info-border); color: var(--c-info); }
.ors__alert-body { flex: 1; display: flex; flex-direction: column; gap: var(--sp-1); }
.ors__alert-title { font-size: var(--fs-md); font-weight: var(--fw-semibold); }
.ors__alert-desc { font-size: var(--fs-xs); line-height: var(--lh-body); }
.ors__foot { display: flex; gap: var(--sp-2); }
.ors__foot-sub { width: 36%; }
.ors__foot-main { flex: 1; }
</style>
