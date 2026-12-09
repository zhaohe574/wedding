<template>
    <view
        class="price t-num"
        :class="[`price--${size}`, { 'price--through': lineThrough }]"
        :style="rootStyle"
        :aria-label="ariaLabel"
    >
        <text class="price__prefix" :style="prefixStyle">{{ prefix }}</text>
        <text class="price__int" :style="mainStyle">{{ integer }}</text>
        <text v-if="decimals" class="price__dec" :style="minorStyle">{{ decimals }}</text>
        <text v-if="suffix" class="price__suffix" :style="prefixStyle">{{ suffix }}</text>
    </view>
</template>

<script setup lang="ts">
/**
 * 金额展示：整数与小数分字号。
 *
 * 字号只允许 4 档语义值，调用处不再传裸 rpx —— 之前 7 档裸值导致
 * 列表内嵌价 28rpx（14px）与正文同号，金额毫无权重。
 *   sm 28/20  列表卡内嵌价、人员卡起价
 *   md 36/24  卡片主价、订单行小计、套餐价
 *   lg 48/30  金额摘要「合计」、订单总额
 *   xl 64/40  支付结果大金额（仅 ≤6 位整数，超出由页面降 lg）
 */
import { computed } from 'vue'
import { formatMoney } from '@shared/utils/format'

const props = withDefaults(
    defineProps<{
        content: string | number
        /** 小数位，0 表示不显示小数 */
        prec?: number
        color?: string
        size?: 'sm' | 'md' | 'lg' | 'xl'
        lineThrough?: boolean
        fontWeight?: string
        prefix?: string
        suffix?: string
        /** 是否去掉小数末尾多余的 0；合计/应付/实收/支付结果（lg/xl）显式传 false 保留 2 位 */
        trimZeros?: boolean
    }>(),
    {
        prec: 2,
        color: '',
        size: 'md',
        lineThrough: false,
        fontWeight: '',
        prefix: '¥',
        suffix: '',
        trimZeros: true
    }
)

const SIZE_MAP: Record<'sm' | 'md' | 'lg' | 'xl', { main: string; minor: string }> = {
    sm: { main: '28rpx', minor: '20rpx' },
    md: { main: '36rpx', minor: '24rpx' },
    lg: { main: '48rpx', minor: '30rpx' },
    xl: { main: 'var(--fs-number)', minor: '40rpx' }
}

/** 划线原价字号自动收低一档，与现价拉开清晰层级 */
const THROUGH_SIZE_MAP: Record<
    'sm' | 'md' | 'lg' | 'xl',
    { main: string; minor: string; prefix: string }
> = {
    sm: { main: '24rpx', minor: '18rpx', prefix: '20rpx' },
    md: { main: '28rpx', minor: '20rpx', prefix: '22rpx' },
    lg: { main: '36rpx', minor: '24rpx', prefix: '24rpx' },
    xl: { main: '48rpx', minor: '30rpx', prefix: '28rpx' }
}

const scale = computed(() =>
    props.lineThrough
        ? THROUGH_SIZE_MAP[props.size] || THROUGH_SIZE_MAP.md
        : SIZE_MAP[props.size] || SIZE_MAP.md
)

const resolvedColor = computed(
    () => props.color || (props.lineThrough ? 'var(--c-ink-3)' : 'var(--c-ink)')
)

const resolvedWeight = computed(() => props.fontWeight || (props.lineThrough ? '400' : '600'))

const parts = computed(() => {
    // F2：shared/utils/format.ts 已支持 thousand / trimZeros，无需改共享层
    const fixed = formatMoney(props.content as any, {
        decimals: props.prec > 0 ? props.prec : 0,
        thousand: true,
        trimZeros: props.trimZeros
    })
    const [int, dec] = fixed.split('.')
    return { int, dec: dec ? `.${dec}` : '' }
})

const integer = computed(() => parts.value.int)
const decimals = computed(() => parts.value.dec)

/** 读屏：整组读「人民币 X 元」，划线原价说明「原价」 */
const ariaLabel = computed(() => {
    const value = `${parts.value.int}${parts.value.dec}`
    return `${props.lineThrough ? '原价，' : ''}人民币 ${value} 元${
        props.suffix ? `，${props.suffix}` : ''
    }`
})

/** 划线价容器色供贯穿删除线 ::after 复用 currentColor */
const rootStyle = computed(() =>
    props.lineThrough
        ? {
              color: resolvedColor.value
          }
        : undefined
)

const prefixStyle = computed(() => {
    if (!props.lineThrough) return undefined
    const s = THROUGH_SIZE_MAP[props.size] || THROUGH_SIZE_MAP.md
    return {
        fontSize: s.prefix,
        color: resolvedColor.value,
        fontWeight: resolvedWeight.value as any
    }
})

/** 字重是 CSS 联合类型，props 传 string 需要收窄 */
const mainStyle = computed(() => ({
    fontSize: scale.value.main,
    color: resolvedColor.value,
    fontWeight: resolvedWeight.value as any
}))

const minorStyle = computed(() => ({
    fontSize: scale.value.minor,
    color: resolvedColor.value,
    fontWeight: resolvedWeight.value as any
}))
</script>

<style lang="scss" scoped>
.price {
    display: inline-flex;
    align-items: baseline;
    font-weight: var(--fw-semibold);
    letter-spacing: -0.01em;
    font-variant-numeric: tabular-nums;
    font-feature-settings: "tnum" 1; /* 价目列表竖排对齐：整数/小数/千分位同宽 */
    white-space: nowrap;

    &__prefix,
    &__suffix {
        color: var(--c-ink-2);
        margin: 0 2rpx;
    }

    /* ¥ 按档位定字号（AC-A-06 白名单已登记 20/24/28/32rpx） */
    &--sm .price__prefix {
        font-size: 20rpx;
    }
    &--md .price__prefix {
        font-size: 24rpx;
    }
    &--lg .price__prefix {
        font-size: 28rpx;
    }
    &--xl .price__prefix {
        font-size: 32rpx;
    }

    &__suffix {
        font-size: var(--fs-xs);
    }

    &--through {
        position: relative;
        line-height: var(--lh-none);
        font-weight: var(--fw-regular);
        color: var(--c-ink-3); /* 去 opacity:.6，避免对比度被拉低 */
        text-decoration: none;

        /* inline-flex 容器的 text-decoration 不会传播到子项，且前缀/整数/小数分字号会导致断线；
           改用贯穿整组的居中横线，深浅主题均清晰可辨 */
        &::after {
            content: '';
            position: absolute;
            left: -2rpx;
            right: -2rpx;
            top: 50%;
            height: 2rpx;
            background-color: currentColor;
            transform: translateY(-50%);
            pointer-events: none;
        }
    }
}
</style>
