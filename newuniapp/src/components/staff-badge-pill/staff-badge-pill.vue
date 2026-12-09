<template>
    <view
        class="btag"
        :class="[
            `btag--${size}`,
            kind === 'team' ? `btag--team-${teamRole}` : `btag--${resolvedStyleKey}`,
            { 'btag--tappable': clickable, 'btag--elevated': elevated }
        ]"
        :aria-role="clickable ? 'button' : undefined"
        :hover-class="clickable ? 'is-pressed' : 'none'"
        @tap="onTap"
    >
        <view
            v-if="resolvedIcon"
            class="btag__ic"
            :class="`btag__ic--${resolvedIcon}`"
            aria-hidden="true"
        />
        <text class="btag__label">{{ label }}</text>
        <tn-icon v-if="clickable" name="right" :size="arrowSize" class="btag__arr" aria-hidden="true" />
    </view>
</template>

<script setup lang="ts">
import { computed } from 'vue'

const STYLE_KEYS = [
    'obsidian_gold',
    'champagne_filled',
    'champagne_outline',
    'jade_seal',
    'cinnabar_warm',
    'ivory_minimal'
] as const

const ICON_KEYS = ['crown', 'star', 'medal', 'shield', 'fire', 'sparkles'] as const

const props = withDefaults(
    defineProps<{
        kind?: 'admin' | 'team'
        label: string
        styleKey?: string
        iconKey?: string
        teamRole?: 'leader' | 'member'
        size?: 'xs' | 'sm' | 'md'
        clickable?: boolean
        elevated?: boolean
    }>(),
    {
        kind: 'admin',
        styleKey: 'obsidian_gold',
        iconKey: '',
        teamRole: 'member',
        size: 'sm',
        clickable: false,
        elevated: false
    }
)

const emit = defineEmits<{
    (e: 'tap'): void
}>()

const resolvedStyleKey = computed(() => {
    const key = String(props.styleKey || '').trim()
    return (STYLE_KEYS as readonly string[]).includes(key) ? key : 'obsidian_gold'
})

/** 团队身份自带语义图标；官方头衔只认已登记 iconKey，非法值一律不渲染 */
const resolvedIcon = computed(() => {
    if (props.kind === 'team') return props.teamRole === 'leader' ? 'leader' : ''
    const key = String(props.iconKey || '').trim()
    return (ICON_KEYS as readonly string[]).includes(key) ? key : ''
})

const arrowSize = computed(() => {
    if (props.size === 'md') return 24
    if (props.size === 'sm') return 22
    return 20
})

function onTap() {
    if (!props.clickable) return
    emit('tap')
}
</script>

<style lang="scss" scoped>
.btag {
    display: inline-flex;
    align-items: center;
    gap: 7rpx;
    max-width: 100%;
    box-sizing: border-box;
    border-radius: var(--r-10);
    border: 1rpx solid transparent;
    font-weight: var(--fw-semibold);
    line-height: var(--lh-none);
    letter-spacing: 0.04em;
    vertical-align: middle;
}

.btag--xs {
    padding: 8rpx 14rpx;
    font-size: var(--fs-22);
}

.btag--sm {
    gap: 8rpx;
    padding: 9rpx 18rpx;
    font-size: var(--fs-xs);
}

.btag--md {
    gap: 8rpx;
    padding: 11rpx 22rpx;
    font-size: var(--fs-26);
}

.btag--elevated {
    box-shadow: 0 4rpx 14rpx rgba(24, 22, 20, 0.22);
}

.btag--tappable {
    transition: opacity var(--dur-fast) var(--ease-out);
}

.btag__label {
    min-width: 0;
    overflow: hidden;
    white-space: nowrap;
    text-overflow: ellipsis;
}

.btag__arr {
    flex: none;
    color: inherit;
    opacity: 0.72;
}

/* ---- 官方头衔 6 套风格 ---- */
.btag--obsidian_gold {
    background-color: var(--c-dark-2);
    background-image: linear-gradient(135deg, var(--c-dark-1) 0%, var(--c-dark-2) 100%);
    color: var(--c-brand-soft);
    border: 1rpx solid rgba(217, 190, 130, 0.56);
    box-shadow: inset 0 1rpx 0 rgba(255, 244, 218, 0.16);

    &.btag--elevated {
        box-shadow:
            inset 0 1rpx 0 rgba(255, 244, 218, 0.18),
            0 6rpx 16rpx rgba(24, 22, 20, 0.3);
    }
}

.btag--champagne_filled {
    background-color: var(--c-brand);
    color: var(--c-on-brand);
    border: 1rpx solid var(--c-brand);
}

.btag--champagne_outline {
    background-color: var(--c-brand-bg);
    color: var(--c-brand-text);
    border: 1rpx solid var(--c-primary-border);
}

.btag--jade_seal {
    background-color: var(--c-success-bg);
    color: var(--c-success);
    border: 1rpx solid var(--c-success-border);
}

.btag--cinnabar_warm {
    background-color: var(--c-danger-bg);
    color: var(--c-danger);
    border: 1rpx solid var(--c-danger-border);
}

.btag--ivory_minimal {
    background-color: var(--c-surface-2);
    color: var(--c-ink-2);
    border: 1rpx solid var(--c-line-strong);
}

/* ---- 团队身份双层 ---- */
.btag--team-leader,
.btag--team-member {
    border-radius: var(--r-pill);

    &.btag--xs {
        padding-left: 16rpx;
        padding-right: 16rpx;
    }

    &.btag--sm {
        padding-left: 20rpx;
        padding-right: 20rpx;
    }

    &.btag--md {
        padding-left: 24rpx;
        padding-right: 24rpx;
    }
}

.btag--team-leader {
    background-color: var(--c-warning-bg);
    color: var(--c-warning);
    border: 1rpx solid var(--c-warning-border);
    font-weight: var(--fw-semibold);
}

.btag--team-member {
    background-color: var(--c-neutral-bg);
    color: var(--c-neutral);
    border: 1rpx solid var(--c-neutral-border);
    font-weight: var(--fw-medium);
}

/* ---- 前置微图标：currentColor + mask，零网络请求并继承明暗文字色 ---- */
.btag__ic {
    flex: none;
    width: 1.12em;
    height: 1.12em;
    background-color: currentColor;
}

.btag__ic--leader,
.btag__ic--crown {
    -webkit-mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Cpath fill='%23000' d='M2.5 7.5L7 11.5L12 4L17 11.5L21.5 7.5L19.5 19.5H4.5L2.5 7.5Z'/%3E%3C/svg%3E") no-repeat center / contain;
    mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Cpath fill='%23000' d='M2.5 7.5L7 11.5L12 4L17 11.5L21.5 7.5L19.5 19.5H4.5L2.5 7.5Z'/%3E%3C/svg%3E") no-repeat center / contain;
}

.btag__ic--star {
    -webkit-mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Cpath fill='%23000' d='M12 2.5l2.9 6.1 6.7.9-4.9 4.6 1.2 6.6L12 17.6 6.1 20.7l1.2-6.6L2.4 9.5l6.7-.9L12 2.5z'/%3E%3C/svg%3E") no-repeat center / contain;
    mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Cpath fill='%23000' d='M12 2.5l2.9 6.1 6.7.9-4.9 4.6 1.2 6.6L12 17.6 6.1 20.7l1.2-6.6L2.4 9.5l6.7-.9L12 2.5z'/%3E%3C/svg%3E") no-repeat center / contain;
}

.btag__ic--medal {
    -webkit-mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Ccircle cx='12' cy='9' r='6' fill='%23000'/%3E%3Cpath fill='%23000' d='M8 13.5L6 22l6-3.5L18 22l-2-8.5z'/%3E%3C/svg%3E") no-repeat center / contain;
    mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Ccircle cx='12' cy='9' r='6' fill='%23000'/%3E%3Cpath fill='%23000' d='M8 13.5L6 22l6-3.5L18 22l-2-8.5z'/%3E%3C/svg%3E") no-repeat center / contain;
}

.btag__ic--shield {
    -webkit-mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Cpath fill='%23000' d='M12 2l8 3v6.2c0 4.8-3.3 8.9-8 10.8-4.7-1.9-8-6-8-10.8V5l8-3z'/%3E%3C/svg%3E") no-repeat center / contain;
    mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Cpath fill='%23000' d='M12 2l8 3v6.2c0 4.8-3.3 8.9-8 10.8-4.7-1.9-8-6-8-10.8V5l8-3z'/%3E%3C/svg%3E") no-repeat center / contain;
}

.btag__ic--fire {
    -webkit-mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Cpath fill='%23000' d='M12 2c.8 3.6 4.8 5.6 4.8 10A4.8 4.8 0 0112 17a4.8 4.8 0 01-4.8-5c0-2.2 1-3.9 2.5-5.4C10.6 7.7 11.4 4.9 12 2z'/%3E%3C/svg%3E") no-repeat center / contain;
    mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Cpath fill='%23000' d='M12 2c.8 3.6 4.8 5.6 4.8 10A4.8 4.8 0 0112 17a4.8 4.8 0 01-4.8-5c0-2.2 1-3.9 2.5-5.4C10.6 7.7 11.4 4.9 12 2z'/%3E%3C/svg%3E") no-repeat center / contain;
}

.btag__ic--sparkles {
    -webkit-mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Cpath fill='%23000' d='M12 2l1.8 5.2L19 9l-5.2 1.8L12 16l-1.8-5.2L5 9l5.2-1.8L12 2z'/%3E%3Cpath fill='%23000' d='M18.5 14l.9 2.6 2.6.9-2.6.9-.9 2.6-.9-2.6-2.6-.9 2.6-.9.9-2.6z'/%3E%3C/svg%3E") no-repeat center / contain;
    mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Cpath fill='%23000' d='M12 2l1.8 5.2L19 9l-5.2 1.8L12 16l-1.8-5.2L5 9l5.2-1.8L12 2z'/%3E%3Cpath fill='%23000' d='M18.5 14l.9 2.6 2.6.9-2.6.9-.9 2.6-.9-2.6-2.6-.9 2.6-.9.9-2.6z'/%3E%3C/svg%3E") no-repeat center / contain;
}
</style>
