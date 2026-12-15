<template>
    <snap-sheet
        :model-value="modelValue"
        title="提出退款异议"
        initial-snap="half"
        :enable-full="true"
        :close-on-mask="false"
        :has-foot="true"
        @update:model-value="onClose"
    >
        <view class="obs">
            <view class="obs__alert">
                <tn-icon name="warning" :size="26" />
                <view class="obs__alert-body">
                    <text class="obs__alert-title">提交后将立即暂停本笔退款审核与打款</text>
                    <text class="obs__alert-desc">
                        客服将在工作时间内 2 个工作小时内首次响应、24 个工作小时内核实反馈（非工作时间顺延，超时升级主管，绝不自动放行打款）。
                    </text>
                </view>
            </view>
            <text v-if="refundSn" class="obs__sn t-num">退款单号 {{ refundSn }}</text>
            <form-field
                label="异议原因"
                type="textarea"
                layout="stack"
                :required="true"
                placeholder="请说明你的异议原因（例如：尚未协商一致、付款渠道需核实）"
                :maxlength="400"
                count
                :model-value="reason"
                @update:model-value="(v: string) => (reason = v)"
            />
        </view>
        <template #foot>
            <view class="obs__foot">
                <view class="obs__foot-sub">
                    <base-button text="返回" variant="ghost" size="md" :disabled="busy" @click="onClose(false)" />
                </view>
                <view class="obs__foot-main">
                    <base-button text="提交异议并暂停退款" variant="danger" size="md" :loading="busy" @click="onSubmit" />
                </view>
            </view>
        </template>
    </snap-sheet>
</template>

<script setup lang="ts">
import { ref, watch } from 'vue'
import { submitRefundObjection } from '@/api/wedding-relation'
import { toast } from '@/composables/useToast'
import { haptic } from '@/utils/haptics'

const props = withDefaults(defineProps<{ modelValue: boolean; refundId?: number; refundSn?: string }>(), {
    refundId: 0,
    refundSn: ''
})
const emit = defineEmits<{ (e: 'update:modelValue', v: boolean): void; (e: 'submitted'): void }>()

const reason = ref('')
const busy = ref(false)

watch(() => props.modelValue, (open) => {
    if (open) reason.value = ''
})

function onClose(v: boolean) {
    if (!busy.value) emit('update:modelValue', v)
}

async function onSubmit() {
    if (busy.value || !props.refundId) return
    const text = reason.value.trim()
    if (text.length < 4) {
        toast.info('请填写不少于 4 个字的异议原因')
        return
    }
    busy.value = true
    try {
        haptic('medium', 'refund-objection')
        await submitRefundObjection({ refund_id: props.refundId, reason: text })
        toast.success('已提出异议，本笔退款已暂停')
        emit('submitted')
        emit('update:modelValue', false)
    } catch (e: any) {
        toast.error(e?.message || '提交异议失败')
    } finally {
        busy.value = false
    }
}
</script>

<style lang="scss" scoped>
.obs { display: flex; flex-direction: column; gap: var(--sp-3); padding-bottom: var(--sp-3); }
.obs__alert { display: flex; align-items: flex-start; gap: var(--sp-2); padding: var(--sp-3); border-radius: var(--r-md); background: var(--c-warning-bg); border: 1rpx solid var(--c-warning-border); color: var(--c-warning); }
.obs__alert-body { flex: 1; display: flex; flex-direction: column; gap: var(--sp-1); }
.obs__alert-title { font-size: var(--fs-md); font-weight: var(--fw-semibold); }
.obs__alert-desc { font-size: var(--fs-xs); line-height: var(--lh-body); }
.obs__sn { font-size: var(--fs-xs); color: var(--c-ink-3); }
.obs__foot { display: flex; gap: var(--sp-2); }
.obs__foot-sub { width: 36%; }
.obs__foot-main { flex: 1; }
</style>
