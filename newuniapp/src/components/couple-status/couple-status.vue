<template>
    <view v-if="summary" class="cs-wrap" @tap.stop>
        <view
            class="cs-pill"
            :class="[`cs-pill--${surface}`, `cs-pill--${stageTone}`, { 'cs-pill--compact': compact }]"
            hover-class="is-pressed"
            aria-role="button"
            @tap="onTap"
        >
            <view class="cs-pill__avs">
                <view class="cs-av" :class="{ 'cs-av--empty': !primaryMember }">
                    <text class="cs-av__t">{{ initialOf(primaryMember) }}</text>
                </view>
                <tn-icon :name="stageIcon" :size="20" class="cs-ic" />
                <view class="cs-av" :class="{ 'cs-av--empty': !secondaryMember }">
                    <text class="cs-av__t">{{ secondaryMember ? initialOf(secondaryMember) : '+' }}</text>
                </view>
            </view>

            <view class="cs-pill__main">
                <text class="cs-pill__names ellipsis">{{ pillNames }}</text>
                <text v-if="!compact" class="cs-pill__stage">{{ summary.binding_stage_text || '单人筹备' }}</text>
            </view>

            <view class="cs-pill__cta">
                <text class="cs-pill__cta-t">{{ ctaLabel }}</text>
                <tn-icon name="right" :size="20" />
            </view>
        </view>
    </view>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import type { WeddingMemberDto, WeddingSummaryDto } from '@shared/contracts'
import { navigate } from '@/utils/link'

const props = withDefaults(
    defineProps<{
        summary?: WeddingSummaryDto | null
        orderId?: number
        surface?: 'light' | 'dark'
        compact?: boolean
        readonly?: boolean
    }>(),
    { summary: null, orderId: 0, surface: 'light', compact: false, readonly: false }
)

const primaryMember = computed<WeddingMemberDto | null>(() => {
    const s = props.summary
    if (!s) return null
    return s.groom || s.bride || s.proxy || (s.members || []).find((m) => m.member_status !== 'exited') || null
})

const secondaryMember = computed<WeddingMemberDto | null>(() => {
    const s = props.summary
    if (!s) return null
    if (s.groom && s.bride) return s.bride
    if (s.proxy && (s.groom || s.bride)) return s.groom || s.bride
    return null
})

const stageTone = computed(() => {
    const st = props.summary?.binding_stage
    if (st === 'disputed') return 'danger'
    if (st === 'invited') return 'warning'
    if (st === 'proxy_pending' || st === 'proxy_partial') return 'info'
    if (st === 'exited') return 'neutral'
    return 'brand'
})

const stageIcon = computed(() => {
    const st = props.summary?.binding_stage
    if (st === 'bound') return 'link'
    if (st === 'invited') return 'clock'
    if (st === 'disputed') return 'lock'
    if (st === 'proxy_pending' || st === 'proxy_partial') return 'my-simple'
    if (st === 'exited') return 'close'
    return 'add'
})

const pillNames = computed(() => {
    const s = props.summary
    if (!s) return ''
    if (s.groom && s.bride) return `${s.groom.display_name || '新郎'} & ${s.bride.display_name || '新娘'}`
    if (s.binding_stage === 'proxy_pending' && s.proxy) return `${s.proxy.display_name || '代办人'}代办`
    return primaryMember.value?.display_name || primaryMember.value?.seat_role_label || s.title || '我们的婚礼'
})

const ctaLabel = computed(() => {
    const st = props.summary?.binding_stage
    if (st === 'solo') return '邀请另一半'
    if (st === 'invited') return '等待加入'
    if (st === 'proxy_pending' || st === 'proxy_partial') return '发认领卡'
    if (st === 'disputed') return '查看进度'
    if (st === 'exited') return '我的出资'
    return '成员'
})

function initialOf(m?: WeddingMemberDto | null) {
    const n = String(m?.display_name || m?.seat_role_label || '').trim()
    return n ? n.slice(0, 1) : '新'
}

function onTap() {
    if (!props.summary) return
    if (props.summary.binding_stage === 'exited') {
        navigate({ path: '/packages/pkg-user/pages/funding/funding' })
        return
    }
    navigate({
        path: '/packages/pkg-wedding/pages/claim/claim',
        query: {
            mode: 'manage',
            wedding_id: props.summary.id,
            ...(props.orderId ? { order_id: props.orderId } : {})
        }
    })
}
</script>

<style lang="scss" scoped>
.cs-pill {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
    padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-pill);
    min-height: 88rpx;
    box-sizing: border-box;
    &--compact { min-height: 76rpx; padding: var(--sp-1) var(--sp-2); }
    &--light { background: var(--c-surface); border: 1rpx solid var(--c-line); box-shadow: var(--shadow-card); color: var(--c-ink); }
    &--dark { background: var(--c-on-dark-fill-2); border: 1rpx solid var(--c-on-dark-fill-3); color: var(--c-on-dark); }
    &--danger.cs-pill--light { background: var(--c-danger-bg); border-color: var(--c-danger-border); color: var(--c-danger); }
    &--danger.cs-pill--dark { background: var(--c-stage-danger-bg); border-color: var(--c-stage-danger-border); color: var(--c-stage-danger); }
    &--warning.cs-pill--light { background: var(--c-warning-bg); border-color: var(--c-warning-border); }
    &--info.cs-pill--light { background: var(--c-info-bg); border-color: var(--c-info-border); }
    &__avs { display: flex; align-items: center; gap: var(--sp-1); flex-shrink: 0; }
    &__main { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: var(--sp-1); }
    &__names { font-size: var(--fs-md); font-weight: var(--fw-semibold); line-height: var(--lh-tight); }
    &__stage { font-size: var(--fs-xs); opacity: 0.78; line-height: var(--lh-tight); }
    &__cta { display: flex; align-items: center; gap: var(--sp-1); flex-shrink: 0; color: var(--c-brand-text); }
    &--dark &__cta { color: var(--c-brand-soft); }
    &__cta-t { font-size: var(--fs-xs); font-weight: var(--fw-medium); }
}
.cs-av {
    width: 48rpx; height: 48rpx; border-radius: var(--r-pill); background: var(--c-brand); color: var(--c-on-brand);
    display: flex; align-items: center; justify-content: center;
    &--empty { background: transparent; border: 1rpx dashed var(--c-brand-soft); color: var(--c-brand-soft); }
    &__t { font-size: var(--fs-xs); font-weight: var(--fw-semibold); line-height: var(--lh-none); }
}
.cs-ic { color: var(--c-brand-soft); }
</style>
