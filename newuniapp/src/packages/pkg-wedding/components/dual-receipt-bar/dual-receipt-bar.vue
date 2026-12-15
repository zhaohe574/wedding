<template>
    <view v-if="receipt" class="drb" :class="{ 'drb--dark': dark }">
        <view class="drb__head">
            <view class="drb__title-row">
                <text class="drb__title">{{ titleText }}</text>
                <text class="drb__ver t-num">V{{ receipt.version_no }}</text>
            </view>
            <status-tag :label="badgeLabel" :tone="badgeTone" size="sm" />
        </view>

        <!-- 8.4 应急执行·待补确认警示条 -->
        <view v-if="receipt.emergency_execute" class="drb__alert drb__alert--warn">
            <tn-icon name="warning" :size="24" />
            <text class="drb__alert-t">
                应急执行·待补确认{{ receipt.emergency_remark ? `：${receipt.emergency_remark}` : '' }}
            </text>
        </view>

        <!-- 11.2 单人锁版后新增伴侣补确认提示 -->
        <view v-else-if="receipt.supplemental_confirm_required" class="drb__alert drb__alert--info">
            <tn-icon name="tips" :size="24" />
            <text class="drb__alert-t">
                当前执行版仍有效，请未确认方补充本人确认回执（下次新版本将执行双签）。
            </text>
        </view>

        <!-- 双方回执行 -->
        <view v-if="receipt.is_dual_wedding" class="drb__rows">
            <view class="drb__row">
                <text class="drb__role">新郎{{ receipt.groom_receipt?.signer_name ? ` · ${receipt.groom_receipt.signer_name}` : '' }}</text>
                <text class="drb__st" :class="statusClass(receipt.groom_receipt?.receipt_status)">
                    {{ receipt.groom_receipt?.receipt_status_text || '待确认' }}
                </text>
            </view>
            <view class="drb__row">
                <text class="drb__role">新娘{{ receipt.bride_receipt?.signer_name ? ` · ${receipt.bride_receipt.signer_name}` : '' }}</text>
                <text class="drb__st" :class="statusClass(receipt.bride_receipt?.receipt_status)">
                    {{ receipt.bride_receipt?.receipt_status_text || '待确认' }}
                </text>
            </view>
        </view>
        <view v-else class="drb__rows">
            <view class="drb__row">
                <text class="drb__role">确认状态</text>
                <text class="drb__st" :class="statusClass(receipt.solo_receipt?.receipt_status || receipt.my_receipt_status)">
                    {{ receipt.solo_receipt?.receipt_status_text || (receipt.is_locked ? '已确认锁版' : '待确认') }}
                </text>
            </view>
        </view>

        <view v-if="receipt.can_confirm_now" class="drb__foot">
            <base-button
                :text="confirmButtonText"
                :variant="dark ? 'gold' : 'ink'"
                size="sm"
                :block="false"
                :loading="busy"
                @click="emit('confirm')"
            />
        </view>
    </view>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import type { DualReceiptSummaryDto } from '@shared/contracts'

const props = withDefaults(
    defineProps<{
        receipt?: DualReceiptSummaryDto | null
        dark?: boolean
        busy?: boolean
    }>(),
    { receipt: null, dark: false, busy: false }
)

const emit = defineEmits<{ (e: 'confirm'): void }>()

const titleText = computed(() =>
    props.receipt?.doc_type === 'confirm_letter' ? '档期确认函回执' : '仪式终版回执'
)

const badgeLabel = computed(() => {
    const r = props.receipt
    if (!r) return ''
    if (r.emergency_execute) return '应急执行'
    if (r.sign_mode === 'verbal_staff_log') return '口头已确认'
    if (r.is_locked && !r.supplemental_confirm_required) return '已锁版'
    if (r.supplemental_confirm_required) return '待补确认'
    return r.requires_dual_sign ? '待双方确认' : '待确认'
})

const badgeTone = computed<'primary' | 'success' | 'warning' | 'info' | 'neutral'>(() => {
    const r = props.receipt
    if (!r) return 'neutral'
    if (r.emergency_execute) return 'warning'
    if (r.is_locked && !r.supplemental_confirm_required) return 'success'
    if (r.supplemental_confirm_required) return 'info'
    return 'primary'
})

const confirmButtonText = computed(() => {
    const r = props.receipt
    if (!r) return '确认'
    if (r.doc_type === 'confirm_letter') return `本人确认 V${r.version_no}`
    if (r.supplemental_confirm_required || r.emergency_execute) return `本人补确认 V${r.version_no}`
    return `确认 V${r.version_no} 终版`
})

function statusClass(status?: string) {
    if (status === 'confirmed' || status === 'verbal_confirmed') return 'is-ok'
    if (status === 'emergency_execute') return 'is-warn'
    return 'is-wait'
}
</script>

<style lang="scss" scoped>
.drb {
    padding: var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-surface);
    border: 1rpx solid var(--c-line);
    box-shadow: var(--shadow-card);
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);

    &--dark {
        background: var(--c-stage-surface);
        border-color: var(--c-stage-line-strong);
        box-shadow: var(--shadow-stage-card);

        .drb__title,
        .drb__role {
            color: var(--c-stage-ink);
        }

        .drb__ver {
            color: var(--c-stage-gold);
        }

        .drb__row {
            border-color: var(--c-stage-line);
        }
    }
}
.drb__head { display: flex; align-items: center; justify-content: space-between; gap: var(--sp-2); }
.drb__title-row { display: flex; align-items: center; gap: var(--sp-2); }
.drb__title { font-size: var(--fs-md); font-weight: var(--fw-semibold); color: var(--c-ink); }
.drb__ver { font-size: var(--fs-xs); font-weight: var(--fw-semibold); color: var(--c-brand-text); }
.drb__alert {
    display: flex; align-items: flex-start; gap: var(--sp-1); padding: var(--sp-2); border-radius: var(--r-sm);
    &--warn { background: var(--c-warning-bg); color: var(--c-warning); }
    &--info { background: var(--c-info-bg); color: var(--c-info); }
}
.drb__alert-t { flex: 1; font-size: var(--fs-xs); line-height: var(--lh-body); }
.drb__rows { display: flex; flex-direction: column; }
.drb__row {
    display: flex; align-items: center; justify-content: space-between; padding: var(--sp-2) 0;
    border-bottom: 1rpx solid var(--c-line);
    &:last-child { border-bottom: none; padding-bottom: 0; }
}
.drb__role { font-size: var(--fs-md); color: var(--c-ink-2); }
.drb__st {
    font-size: var(--fs-xs); font-weight: var(--fw-semibold);
    &.is-ok { color: var(--c-success); }
    &.is-warn { color: var(--c-warning); }
    &.is-wait { color: var(--c-ink-3); }
}
.drb__foot { display: flex; justify-content: flex-end; margin-top: var(--sp-1); }
</style>
