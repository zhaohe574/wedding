<template>
    <view class="lucky-root">
        <!-- 等待态：候奖集福气互动卡 -->
        <view v-if="phase === 'waiting'" class="lucky-card lucky-card--waiting">
            <view class="lucky-card__head">
                <view class="lucky-pill">
                    <text class="lucky-pill__text">{{ drawModeLabel }}</text>
                </view>
                <text v-if="prizeName" class="lucky-card__prize ellipsis">奖品 · {{ prizeName }}</text>
            </view>

            <text class="lucky-card__title">点亮好运 · 静候星河开奖</text>
            <text class="lucky-card__desc">{{ waitingSubText }}</text>

            <view class="bless-stage">
                <view
                    v-for="fx in floaters"
                    :key="fx.id"
                    class="bless-floater"
                    :style="{ left: fx.leftPct + '%' }"
                >
                    <text class="bless-floater__text">{{ fx.text }}</text>
                </view>

                <view
                    class="bless-orb press-spring"
                    :class="{ 'is-pulse': orbPulse }"
                    @tap="onTapBless"
                >
                    <view class="bless-orb__ring bless-orb__ring--outer" />
                    <view class="bless-orb__ring bless-orb__ring--inner" />
                    <view class="bless-orb__core">
                        <text class="bless-orb__tag">BLESS</text>
                        <text class="bless-orb__main">集福气</text>
                        <text v-if="blessCount > 0" class="bless-orb__count t-num">+{{ blessCount }}</text>
                    </view>
                </view>
            </view>

            <text class="lucky-card__hint">{{ blessHintText }}</text>
        </view>

        <!-- 滚屏态：大屏开奖祈福动效 -->
        <view v-else-if="phase === 'running'" class="lucky-card lucky-card--rolling">
            <text class="lucky-eyebrow">GALAXY DRAWING</text>
            <text class="lucky-card__title">星河滚屏开奖中</text>
            <text v-if="prizeName" class="lucky-card__prize-hero ellipsis">{{ prizeName }}</text>

            <view class="galaxy-stage">
                <view class="galaxy-orbit galaxy-orbit--outer" />
                <view class="galaxy-orbit galaxy-orbit--mid" />
                <view class="galaxy-orbit galaxy-orbit--inner" />
                <view class="galaxy-core">
                    <template v-if="drawMode === 'table_no'">
                        <text class="galaxy-core__sub">幸运桌号</text>
                        <text class="galaxy-core__table t-num">{{ rollingTableDisplay }}</text>
                        <text class="galaxy-core__unit">桌</text>
                    </template>
                    <template v-else-if="drawMode === 'blind_box'">
                        <view class="mini-box-grid">
                            <view
                                v-for="idx in miniBoxPreviewList"
                                :key="idx"
                                class="mini-box"
                                :class="{ 'is-glow': idx === activePulseBox }"
                            >
                                <text class="mini-box__num t-num">{{ idx + 1 }}</text>
                            </view>
                        </view>
                    </template>
                    <template v-else>
                        <image
                            v-if="guestAvatar"
                            class="galaxy-core__avatar"
                            :src="guestAvatar"
                            mode="aspectFill"
                        />
                        <view v-else class="galaxy-core__avatar galaxy-core__avatar--init">
                            <text class="galaxy-core__init">{{ guestInitial }}</text>
                        </view>
                        <text class="galaxy-core__nick ellipsis">{{ guestNickname || '好运降临中' }}</text>
                    </template>
                </view>
            </view>

            <view class="rolling-bless-btn press-spring" @tap="onTapBless">
                <text class="rolling-bless-btn__text"
                    >为全场送福{{ blessCount > 0 ? ` · 已集 ${blessCount} 福` : '' }}</text
                >
            </view>
        </view>

        <!-- 开奖结果态 -->
        <view v-else class="lucky-card lucky-card--result">
            <!-- 1. 幸运桌号模式 -->
            <template v-if="drawMode === 'table_no'">
                <text class="lucky-eyebrow">LUCKY TABLE</text>
                <text class="lucky-card__title">本轮幸运桌号已揭晓</text>
                <text v-if="prizeName" class="lucky-card__prize-hero ellipsis">{{ prizeName }}</text>

                <view v-if="winningTables.length" class="table-result-grid">
                    <view v-for="tNo in winningTables" :key="tNo" class="table-badge">
                        <text class="table-badge__prefix">第</text>
                        <text class="table-badge__num t-num">{{ tNo }}</text>
                        <text class="table-badge__prefix">桌</text>
                    </view>
                </view>
                <text v-else class="lucky-card__desc">幸运桌号同步中，请留意主大屏揭晓</text>
                <text class="lucky-card__hint">请对应桌号宾客举手示意，迎接喜庆好礼</text>
            </template>

            <!-- 2. 个人中奖金光卡（头像星河 / 烫金盲盒） -->
            <template v-else-if="isWinner && claimCode">
                <view class="win-banner">
                    <text class="win-banner__eyebrow">CONGRATULATIONS</text>
                    <text class="win-banner__title">恭喜中奖 · 天选锦鲤</text>
                    <text v-if="prizeName" class="win-banner__prize">{{ prizeName }}</text>
                </view>

                <view class="gold-voucher press-spring" @tap="$emit('open-voucher')">
                    <view class="gold-voucher__notch gold-voucher__notch--l" />
                    <view class="gold-voucher__notch gold-voucher__notch--r" />
                    <text class="gold-voucher__label">专属 4 位领奖码</text>
                    <text class="gold-voucher__code t-num">{{ claimCode }}</text>
                    <text class="gold-voucher__status">{{
                        prizeVerified ? '已核销 · 祝您好运常伴' : '轻触放大领奖码 · 凭码找工作人员领奖'
                    }}</text>
                </view>

                <view class="lucky-cta lucky-cta--gold press-spring" @tap="$emit('open-voucher')">
                    <text class="lucky-cta__text lucky-cta__text--dark">出示领奖码</text>
                </view>
            </template>

            <!-- 3. 盲盒揭晓进度（未中奖或等待翻盒） -->
            <template v-else-if="drawMode === 'blind_box'">
                <text class="lucky-eyebrow">BLIND BOX REVEAL</text>
                <text class="lucky-card__title">{{
                    openedBoxes.length >= boxCount ? '全部礼盒已揭晓' : '烫金盲盒正在逐个揭晓'
                }}</text>
                <text class="lucky-card__desc">已翻开 {{ openedBoxes.length }} / {{ boxCount }} 个礼盒</text>

                <view class="box-result-grid">
                    <view
                        v-for="idx in fullBoxList"
                        :key="idx"
                        class="box-cell"
                        :class="{ 'is-open': openedBoxSet.has(idx) }"
                    >
                        <text class="box-cell__num t-num">{{ idx + 1 }}</text>
                        <text class="box-cell__state">{{ openedBoxSet.has(idx) ? '已翻开' : '待揭晓' }}</text>
                    </view>
                </view>
            </template>

            <!-- 4. 头像星河未中奖 -->
            <template v-else>
                <text class="lucky-eyebrow">LUCKY DRAW RESULT</text>
                <text class="lucky-card__title">{{
                    alreadyWonBefore ? '你已获过奖 · 把好运传递给大家' : '感谢参与 · 好运正在路上'
                }}</text>
                <text class="lucky-card__desc">本轮星河开奖已揭晓，敬请期待下一轮惊喜大奖</text>
                <view
                    v-if="hasVoucher"
                    class="lucky-cta lucky-cta--ghost press-spring"
                    @tap="$emit('open-voucher')"
                >
                    <text class="lucky-cta__text">查看我的领奖码</text>
                </view>
            </template>

            <view class="lucky-cta press-spring" @tap="$emit('next-round')">
                <text class="lucky-cta__text">准备下一轮</text>
            </view>
        </view>
    </view>
</template>

<script setup lang="ts">
import { computed, onUnmounted, ref, watch } from 'vue'
import type { LuckyDrawMode } from '@/api/wedding-interact'

const props = withDefaults(
    defineProps<{
        phase: 'waiting' | 'running' | 'finished'
        gameConfig?: Record<string, any> | null
        gameState?: Record<string, any> | null
        roundTitle?: string
        prizeName?: string
        guestNickname?: string
        guestAvatar?: string
        joined?: boolean
        isWinner?: boolean
        claimCode?: string
        prizeVerified?: boolean
        alreadyWonBefore?: boolean
        hasVoucher?: boolean
    }>(),
    {
        gameConfig: () => ({}),
        gameState: null,
        roundTitle: '',
        prizeName: '',
        guestNickname: '',
        guestAvatar: '',
        joined: false,
        isWinner: false,
        claimCode: '',
        prizeVerified: false,
        alreadyWonBefore: false,
        hasVoucher: false
    }
)

const emit = defineEmits<{
    (e: 'bless-tap'): void
    (e: 'open-voucher'): void
    (e: 'next-round'): void
}>()

interface BlessFloater {
    id: number
    text: string
    leftPct: number
}

const BLESS_TEXTS = ['+1 福气', '好运 +1', '锦鲤附体', '喜气盈门', '中大奖!']

const blessCount = ref(0)
const orbPulse = ref(false)
const floaters = ref<BlessFloater[]>([])
const rollingTableDisplay = ref('08')
const activePulseBox = ref(0)

let floaterSeq = 0
let lastEmitAt = 0
let pulseTimer: ReturnType<typeof setTimeout> | null = null
let rollTimer: ReturnType<typeof setInterval> | null = null
const floaterTimers = new Set<ReturnType<typeof setTimeout>>()

const drawMode = computed<LuckyDrawMode>(() => {
    const raw = String(props.gameState?.draw_mode || props.gameConfig?.draw_mode || 'avatar_galaxy')
    return raw === 'table_no' || raw === 'blind_box' ? raw : 'avatar_galaxy'
})

const drawModeLabel = computed(() => {
    if (drawMode.value === 'table_no') return '幸运桌号抽奖'
    if (drawMode.value === 'blind_box') return '烫金盲盒抽奖'
    return '大屏星河抽奖'
})

const tableCount = computed(() =>
    Math.max(2, Math.min(200, Number(props.gameState?.table_count || props.gameConfig?.table_count || 30)))
)

const boxCount = computed(() =>
    Math.max(3, Math.min(16, Number(props.gameState?.box_count || props.gameConfig?.box_count || 9)))
)

const miniBoxPreviewList = computed(() => {
    const n = Math.min(9, boxCount.value)
    return Array.from({ length: n }, (_, i) => i)
})

const fullBoxList = computed(() => Array.from({ length: boxCount.value }, (_, i) => i))

const openedBoxes = computed<number[]>(() => {
    const raw = Array.isArray(props.gameState?.opened_boxes) ? props.gameState!.opened_boxes : []
    return raw.map((n: unknown) => Number(n)).filter((n: number) => Number.isInteger(n) && n >= 0)
})

const openedBoxSet = computed(() => new Set(openedBoxes.value))

const winningTables = computed<number[]>(() => {
    const raw = Array.isArray(props.gameState?.winning_tables) ? props.gameState!.winning_tables : []
    return raw.map((n: unknown) => Number(n)).filter((n: number) => Number.isInteger(n) && n > 0)
})

const guestInitial = computed(() => {
    const n = String(props.guestNickname || '').trim()
    return n ? n.slice(0, 1) : '福'
})

const waitingSubText = computed(() => {
    if (drawMode.value === 'table_no') {
        return '从本轮有效桌号中抽取，集福不影响中奖机会'
    }
    if (drawMode.value === 'blind_box') {
        return `现场共有 ${boxCount.value} 个烫金礼盒等待揭晓，轻触送福不影响中奖机会`
    }
    return props.joined
        ? '已报名，静候大屏揭晓'
        : '报名后参与本轮抽奖'
})

const blessHintText = computed(() => {
    if (blessCount.value <= 0) return '轻触送上好运，集福不影响中奖机会'
    if (blessCount.value < 10) return '福气汇聚中，大屏开奖即将开启'
    if (blessCount.value < 30) return '谢谢你的祝福，请看向大屏'
    return '满场祝福，静候揭晓'
})

function startRollingEffect() {
    stopRollingEffect()
    rollTimer = setInterval(() => {
        if (drawMode.value === 'table_no') {
            const tables = props.gameState?.available_tables
            if (props.gameConfig?.rules_version === 12 && !tables?.length) {
                rollingTableDisplay.value = '—'
                return
            }
            const num = tables?.length ? Number(tables[Math.floor(Math.random() * tables.length)]) : Math.floor(Math.random() * tableCount.value) + 1
            rollingTableDisplay.value = num < 10 ? `0${num}` : String(num)
        } else if (drawMode.value === 'blind_box') {
            activePulseBox.value = (activePulseBox.value + 1) % Math.max(1, miniBoxPreviewList.value.length)
        }
    }, 95)
}

function stopRollingEffect() {
    if (rollTimer) {
        clearInterval(rollTimer)
        rollTimer = null
    }
}

watch(
    () => props.phase,
    (next) => {
        if (next === 'running') {
            startRollingEffect()
        } else {
            stopRollingEffect()
        }
    },
    { immediate: true }
)

function onTapBless() {
    blessCount.value += 1
    orbPulse.value = true
    if (pulseTimer) clearTimeout(pulseTimer)
    pulseTimer = setTimeout(() => {
        orbPulse.value = false
    }, 180)

    try {
        if (typeof uni?.vibrateShort === 'function') {
            uni.vibrateShort({ type: 'light' } as any)
        }
    } catch {
        // ignore
    }

    const id = ++floaterSeq
    const text = BLESS_TEXTS[id % BLESS_TEXTS.length]
    const leftPct = 28 + ((id * 17) % 44)
    floaters.value = [...floaters.value.slice(-5), { id, text, leftPct }]
    const ft = setTimeout(() => {
        floaterTimers.delete(ft)
        floaters.value = floaters.value.filter((item) => item.id !== id)
    }, 750)
    floaterTimers.add(ft)

    const now = Date.now()
    if (now - lastEmitAt >= 1200) {
        lastEmitAt = now
        emit('bless-tap')
    }
}

onUnmounted(() => {
    stopRollingEffect()
    if (pulseTimer) {
        clearTimeout(pulseTimer)
        pulseTimer = null
    }
    floaterTimers.forEach((t) => clearTimeout(t))
    floaterTimers.clear()
})
</script>

<style lang="scss" scoped>
.lucky-root {
    position: relative;
    z-index: 1;
    width: 100%;
}

.lucky-card {
    position: relative;
    padding: var(--sp-4);
    border-radius: var(--r-lg);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-gold-border);
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: var(--sp-3);
    text-align: center;
}

.lucky-card__head {
    width: 100%;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}

.lucky-pill {
    padding: 6rpx 18rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg-strong);
    border: 1rpx solid var(--c-stage-gold-border);
    flex-shrink: 0;
}

.lucky-pill__text {
    font-size: var(--fs-20);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.lucky-card__prize {
    font-size: var(--fs-22);
    color: var(--c-stage-gold-soft);
    min-width: 0;
}

.lucky-card__prize-hero {
    padding: 8rpx 24rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
    max-width: 100%;
}

.lucky-eyebrow {
    font-size: var(--fs-20);
    letter-spacing: 0.16em;
    color: var(--c-stage-gold-soft);
    font-weight: var(--fw-semibold);
}

.lucky-card__title {
    font-size: var(--fs-xl);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.lucky-card__desc {
    font-size: var(--fs-xs);
    color: var(--c-stage-ink-2);
    line-height: 1.5;
}

.lucky-card__hint {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.bless-stage {
    position: relative;
    width: 100%;
    height: 300rpx;
    display: flex;
    align-items: center;
    justify-content: center;
    overflow: hidden;
}

.bless-floater {
    position: absolute;
    top: 44%;
    z-index: 4;
    pointer-events: none;
    animation: bless-float-up 0.72s ease-out forwards;
}

.bless-floater__text {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
    text-shadow: 0 4rpx 14rpx rgba(0, 0, 0, 0.45);
}

.bless-orb {
    position: relative;
    width: 240rpx;
    height: 240rpx;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: transform 0.16s ease;
}

.bless-orb.is-pulse {
    transform: scale(0.92);
}

.bless-orb__ring {
    position: absolute;
    inset: 0;
    border-radius: var(--r-pill);
    border: 2rpx solid var(--c-stage-gold-border);
}

.bless-orb__ring--outer {
    animation: lucky-breathe 2.4s ease-in-out infinite;
}

.bless-orb__ring--inner {
    inset: 16rpx;
    border-style: dashed;
    opacity: 0.75;
    animation: lucky-spin 12s linear infinite;
}

.bless-orb__core {
    width: 184rpx;
    height: 184rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
    box-shadow: 0 12rpx 32rpx rgba(212, 162, 76, 0.35);
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 4rpx;
}

.bless-orb__tag {
    font-size: 18rpx;
    letter-spacing: 0.14em;
    color: var(--c-stage-on-gold);
    opacity: 0.75;
}

.bless-orb__main {
    font-size: var(--fs-xl);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-on-gold);
}

.bless-orb__count {
    font-size: var(--fs-22);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-on-gold);
}

.galaxy-stage {
    position: relative;
    width: 400rpx;
    height: 400rpx;
    display: flex;
    align-items: center;
    justify-content: center;
    margin: var(--sp-2) 0;
}

.galaxy-orbit {
    position: absolute;
    border-radius: var(--r-pill);
    border: 2rpx solid var(--c-stage-gold-border);
}

.galaxy-orbit--outer {
    inset: 0;
    border-style: dashed;
    animation: lucky-spin 9s linear infinite;
}

.galaxy-orbit--mid {
    inset: 30rpx;
    border-color: var(--c-stage-gold-soft);
    opacity: 0.55;
    animation: lucky-spin-rev 6s linear infinite;
}

.galaxy-orbit--inner {
    inset: 62rpx;
    background: radial-gradient(circle, var(--c-stage-gold-bg-strong) 0%, transparent 72%);
    animation: lucky-breathe 1.6s ease-in-out infinite;
}

.galaxy-core {
    position: relative;
    z-index: 2;
    width: 240rpx;
    height: 240rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 2rpx solid var(--c-stage-gold-border);
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 8rpx;
    padding: 16rpx;
    box-sizing: border-box;
}

.galaxy-core__sub {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-2);
}

.galaxy-core__table {
    font-size: 80rpx;
    line-height: 1;
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.galaxy-core__unit {
    font-size: var(--fs-22);
    color: var(--c-stage-gold-soft);
}

.galaxy-core__avatar {
    width: 112rpx;
    height: 112rpx;
    border-radius: var(--r-pill);
    border: 3rpx solid var(--c-stage-gold-border);
}

.galaxy-core__avatar--init {
    background: var(--c-stage-gold-bg-strong);
    display: flex;
    align-items: center;
    justify-content: center;
}

.galaxy-core__init {
    font-size: 44rpx;
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.galaxy-core__nick {
    max-width: 180rpx;
    font-size: var(--fs-22);
    color: var(--c-stage-ink);
}

.mini-box-grid {
    display: grid;
    grid-template-columns: repeat(3, 46rpx);
    gap: 10rpx;
}

.mini-box {
    width: 46rpx;
    height: 46rpx;
    border-radius: 10rpx;
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
    display: flex;
    align-items: center;
    justify-content: center;
    transition: transform 0.15s ease, background 0.15s ease;
}

.mini-box.is-glow {
    background: var(--c-stage-gold-grad);
    transform: scale(1.12);
}

.mini-box__num {
    font-size: var(--fs-20);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.mini-box.is-glow .mini-box__num {
    color: var(--c-stage-on-gold);
}

.rolling-bless-btn {
    padding: 16rpx 36rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg-strong);
    border: 1rpx solid var(--c-stage-gold-border);
}

.rolling-bless-btn__text {
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.table-result-grid {
    width: 100%;
    display: flex;
    flex-wrap: wrap;
    justify-content: center;
    gap: var(--sp-2);
    margin: var(--sp-2) 0;
}

.table-badge {
    min-width: 190rpx;
    padding: 20rpx 28rpx;
    border-radius: var(--r-lg);
    background: var(--c-stage-gold-grad);
    display: inline-flex;
    align-items: baseline;
    justify-content: center;
    gap: 6rpx;
    box-shadow: 0 10rpx 28rpx rgba(212, 162, 76, 0.3);
}

.table-badge__prefix {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-on-gold);
}

.table-badge__num {
    font-size: 64rpx;
    line-height: 1;
    font-weight: var(--fw-semibold);
    color: var(--c-stage-on-gold);
}

.win-banner {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 8rpx;
}

.win-banner__eyebrow {
    font-size: var(--fs-20);
    letter-spacing: 0.16em;
    color: var(--c-stage-gold-soft);
}

.win-banner__title {
    font-size: 40rpx;
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.win-banner__prize {
    font-size: var(--fs-md);
    color: var(--c-stage-ink);
}

.gold-voucher {
    position: relative;
    width: 100%;
    box-sizing: border-box;
    padding: var(--sp-4) var(--sp-3);
    border-radius: var(--r-lg);
    background: linear-gradient(135deg, rgba(235, 193, 108, 0.24) 0%, rgba(212, 162, 76, 0.12) 100%);
    border: 2rpx solid var(--c-stage-gold-border);
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 10rpx;
}

.gold-voucher__notch {
    position: absolute;
    top: 50%;
    width: 24rpx;
    height: 24rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-bg);
    transform: translateY(-50%);
}

.gold-voucher__notch--l {
    left: -12rpx;
}

.gold-voucher__notch--r {
    right: -12rpx;
}

.gold-voucher__label {
    font-size: var(--fs-22);
    color: var(--c-stage-gold-soft);
}

.gold-voucher__code {
    font-size: 72rpx;
    line-height: 1.05;
    font-weight: var(--fw-semibold);
    letter-spacing: 0.16em;
    color: var(--c-stage-ink);
}

.gold-voucher__status {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.box-result-grid {
    width: 100%;
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: var(--sp-2);
}

.box-cell {
    padding: 20rpx 12rpx;
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 4rpx;
}

.box-cell.is-open {
    background: var(--c-stage-gold-bg-strong);
    border-color: var(--c-stage-gold-border);
}

.box-cell__num {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.box-cell.is-open .box-cell__num {
    color: var(--c-stage-gold-soft);
}

.box-cell__state {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-2);
}

.lucky-cta {
    width: 100%;
    min-height: 88rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
    display: flex;
    align-items: center;
    justify-content: center;
}

.lucky-cta--gold {
    background: var(--c-stage-gold-grad);
    border-color: transparent;
}

.lucky-cta--ghost {
    background: var(--c-stage-gold-bg);
    border-color: var(--c-stage-gold-border);
}

.lucky-cta__text {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.lucky-cta__text--dark {
    color: var(--c-stage-on-gold);
}

@keyframes bless-float-up {
    0% {
        opacity: 0;
        transform: translate3d(-50%, 10rpx, 0) scale(0.85);
    }
    25% {
        opacity: 1;
        transform: translate3d(-50%, -26rpx, 0) scale(1.06);
    }
    100% {
        opacity: 0;
        transform: translate3d(-50%, -110rpx, 0) scale(1);
    }
}

@keyframes lucky-spin {
    from {
        transform: rotate(0deg);
    }
    to {
        transform: rotate(360deg);
    }
}

@keyframes lucky-spin-rev {
    from {
        transform: rotate(360deg);
    }
    to {
        transform: rotate(0deg);
    }
}

@keyframes lucky-breathe {
    0%,
    100% {
        opacity: 0.55;
        transform: scale(0.96);
    }
    50% {
        opacity: 1;
        transform: scale(1.04);
    }
}
</style>
