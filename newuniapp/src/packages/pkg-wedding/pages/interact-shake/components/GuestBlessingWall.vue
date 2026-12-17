<template>
    <view class="bw-root">
        <!-- 仪式感顶部祝福邀请抬头 -->
        <view class="bw-hero">
            <view class="bw-hero__seal">
                <text class="bw-hero__glyph">囍</text>
            </view>
            <view class="bw-hero__copy">
                <text class="bw-hero__eyebrow">WEDDING WISHES</text>
                <text class="bw-hero__title">执笔送祝福 · 实时上大屏</text>
            </view>
        </view>

        <!-- 预设婚礼吉祥话一键上墙 -->
        <view class="bw-card">
            <view class="bw-card__head">
                <text class="bw-card__title">一键送吉祥话</text>
                <text class="bw-card__sub">{{ cooldownLeft > 0 ? `${cooldownLeft}s 后可再发` : '轻触即刻飞上大屏' }}</text>
            </view>
            <view class="preset-grid">
                <view
                    v-for="(phrase, idx) in presetList"
                    :key="idx"
                    class="preset-chip press-spring"
                    :class="{ 'is-disabled': sending || cooldownLeft > 0 }"
                    @tap="onQuickPreset(phrase)"
                >
                    <text class="preset-chip__spark">✦</text>
                    <text class="preset-chip__text">{{ phrase }}</text>
                </view>
            </view>
        </view>

        <!-- 手写专属祝福信笺（纯净文字祝福，无照片与金光冗余项） -->
        <view class="bw-card bw-card--composer">
            <view class="bw-card__head">
                <text class="bw-card__title">写下专属祝福</text>
                <view class="bw-card__head-right">
                    <text
                        v-if="content.length > 0 && !sending"
                        class="bw-clear"
                        @tap="content = ''"
                    >清空</text>
                    <text class="bw-card__count t-num">{{ content.length }}/100</text>
                </view>
            </view>

            <view class="bw-letter-box">
                <text class="bw-letter-box__mark">“</text>
                <textarea
                    v-model="content"
                    class="bw-textarea"
                    :maxlength="100"
                    :auto-height="false"
                    placeholder="写下对新人的真挚祝福，即刻化作暖心弹幕浪漫上墙…"
                    placeholder-class="bw-textarea__ph"
                />
            </view>

            <view
                class="bw-submit press-spring"
                :class="{ 'is-disabled': sending || cooldownLeft > 0 || !content.trim() }"
                @tap="onSubmitCustom"
            >
                <text class="bw-submit__text">{{
                    sending
                        ? '正在送上大屏…'
                        : cooldownLeft > 0
                          ? `发送冷却中（${cooldownLeft}s）`
                          : '送上祝福上大屏'
                }}</text>
            </view>
        </view>

        <!-- 我的祝福记录 -->
        <view v-if="myBlessings.length" class="bw-card">
            <view class="bw-card__head">
                <text class="bw-card__title">我的祝福寄语</text>
                <text class="bw-card__sub t-num">共 {{ myBlessings.length }} 条</text>
            </view>
            <view class="my-list">
                <view v-for="item in myBlessings" :key="item.localKey" class="my-row">
                    <view class="my-row__head">
                        <text class="my-row__status" :class="`is-${item.audit_status}`">{{
                            statusLabel(item.audit_status)
                        }}</text>
                    </view>
                    <text class="my-row__content">“{{ item.content }}”</text>
                    <text v-if="item.audit_status === 'rejected'" class="my-row__err">
                        未通过内容安全检测，请调整文案后重试
                    </text>
                </view>
            </view>
        </view>
    </view>
</template>

<script setup lang="ts">
import { computed, onUnmounted, ref, watch } from 'vue'
import { DEFAULT_BLESSING_PRESETS, interactGuestGameAction } from '@/api/wedding-interact'
import type { InteractBlessingItemDto } from '@/api/wedding-interact'
import { toast } from '@/composables/useToast'

interface LocalBlessingItem {
    localKey: string
    id: number
    content: string
    audit_status: string
}

const props = withDefaults(
    defineProps<{
        roundId: number
        gameConfig?: Record<string, any> | null
        ticket: string
        latestPublishedBlessing?: InteractBlessingItemDto | null
        latestHiddenBlessingId?: number
    }>(),
    {
        gameConfig: () => ({}),
        latestPublishedBlessing: null,
        latestHiddenBlessingId: 0
    }
)

const emit = defineEmits<{
    (e: 'blessing-sent', item: InteractBlessingItemDto): void
}>()

const cooldownSec = computed(() => {
    const n = Number(props.gameConfig?.cooldown_sec || 5)
    return Number.isFinite(n) && n >= 2 ? Math.min(30, Math.floor(n)) : 5
})
const presetList = computed<string[]>(() => {
    const raw = props.gameConfig?.preset_blessings
    if (Array.isArray(raw) && raw.length > 0) {
        return raw.map((s) => String(s || '').trim()).filter(Boolean)
    }
    return [...DEFAULT_BLESSING_PRESETS]
})

const content = ref('')
const sending = ref(false)
const cooldownLeft = ref(0)
const myBlessings = ref<LocalBlessingItem[]>([])

let cooldownTimer: ReturnType<typeof setInterval> | null = null
let seq = 0

watch(
    () => props.latestPublishedBlessing,
    (bl) => {
        if (!bl || !bl.id) return
        const bid = Number(bl.id)
        myBlessings.value = myBlessings.value.map((row) =>
            row.id === bid ? { ...row, audit_status: 'approved' } : row
        )
    }
)

watch(
    () => props.latestHiddenBlessingId,
    (bid) => {
        if (!bid) return
        myBlessings.value = myBlessings.value.map((row) =>
            row.id === bid ? { ...row, audit_status: 'hidden' } : row
        )
    }
)

watch(
    () => props.roundId,
    () => {
        content.value = ''
        myBlessings.value = []
    }
)

function statusLabel(status: string): string {
    if (status === 'approved') return '已浪漫上墙'
    if (status === 'rejected') return '审核未通过'
    if (status === 'hidden') return '已撤回'
    return '已发送'
}

function startCooldown(sec: number) {
    const s = Math.max(1, Math.ceil(sec))
    cooldownLeft.value = s
    if (cooldownTimer) clearInterval(cooldownTimer)
    cooldownTimer = setInterval(() => {
        if (cooldownLeft.value <= 1) {
            cooldownLeft.value = 0
            if (cooldownTimer) {
                clearInterval(cooldownTimer)
                cooldownTimer = null
            }
        } else {
            cooldownLeft.value -= 1
        }
    }, 1000)
}

async function sendBlessing(text: string) {
    if (sending.value || cooldownLeft.value > 0 || !props.ticket) return
    const trimmed = String(text || '').trim()
    if (!trimmed) {
        toast.info('请输入祝福语或轻触上方吉祥话')
        return
    }
    if (trimmed.length > 100) {
        toast.info('祝福语请控制在 100 字以内')
        return
    }
    sending.value = true
    try {
        const res = await interactGuestGameAction(
            props.ticket,
            {
                game_type: 'blessing_wall',
                action: 'blessing_send',
                round_id: props.roundId,
                content: trimmed,
                style_type: 'normal'
            },
            { timeout: 5000 }
        )
        if (res?.code === 'COOLDOWN') {
            const retrySec = Number(res.retry_after_sec || cooldownSec.value)
            startCooldown(retrySec)
            toast.info(String(res.message || `请 ${retrySec} 秒后再发祝福`))
            return
        }
        if (res?.code === 'TEXT_RISKY' || res?.audit_status === 'rejected') {
            myBlessings.value = [
                {
                    localKey: `rej_${++seq}`,
                    id: Number(res.blessing_id || 0),
                    content: trimmed,
                    audit_status: 'rejected'
                },
                ...myBlessings.value
            ].slice(0, 20)
            toast.error(String(res.message || '祝福内容未通过安全检测，请修改后重试'))
            return
        }
        if (res?.accepted || res?.ok) {
            const auditStatus = String(res.audit_status || 'approved')
            const blObj =
                res.blessing && typeof res.blessing === 'object'
                    ? (res.blessing as InteractBlessingItemDto)
                    : null
            myBlessings.value = [
                {
                    localKey: `ok_${++seq}`,
                    id: Number(res.blessing_id || blObj?.id || 0),
                    content: String(blObj?.content || trimmed),
                    audit_status: auditStatus
                },
                ...myBlessings.value
            ].slice(0, 20)
            if (blObj) emit('blessing-sent', blObj)
            startCooldown(cooldownSec.value)
            try {
                if (typeof uni?.vibrateShort === 'function') uni.vibrateShort({ type: 'light' } as any)
            } catch {
                // ignore
            }
            toast.success('祝福已飞上主大屏！')
            content.value = ''
            return
        }
        toast.error(String(res?.message || '发送失败，请重试'))
    } catch (err: any) {
        toast.error(String(err?.message || '发送失败，请稍后重试'))
    } finally {
        sending.value = false
    }
}

function onQuickPreset(phrase: string) {
    if (sending.value || cooldownLeft.value > 0) return
    void sendBlessing(phrase)
}

function onSubmitCustom() {
    if (sending.value || cooldownLeft.value > 0) return
    void sendBlessing(content.value)
}

onUnmounted(() => {
    if (cooldownTimer) {
        clearInterval(cooldownTimer)
        cooldownTimer = null
    }
})
</script>

<style lang="scss" scoped>
.bw-root {
    position: relative;
    z-index: 2;
    width: 100%;
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
    padding-bottom: var(--sp-5);
}

.bw-hero {
    display: flex;
    align-items: center;
    gap: 22rpx;
    padding: 24rpx 28rpx;
    border-radius: var(--r-lg);
    background: linear-gradient(145deg, rgba(52, 22, 24, 0.86) 0%, rgba(28, 18, 16, 0.9) 100%);
    border: 1rpx solid var(--c-stage-gold-border);
    box-shadow: 0 12rpx 32rpx rgba(0, 0, 0, 0.3), inset 0 1rpx 0 rgba(255, 232, 178, 0.16);
}

.bw-hero__seal {
    width: 74rpx;
    height: 74rpx;
    border-radius: 50%;
    background: var(--c-stage-gold-bg);
    border: 2rpx solid var(--c-stage-gold);
    display: flex;
    align-items: center;
    justify-content: center;
    box-shadow: 0 0 24rpx rgba(219, 185, 119, 0.28);
    flex-shrink: 0;
}

.bw-hero__glyph {
    font-family: var(--font-serif);
    font-size: 36rpx;
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
    line-height: 1;
}

.bw-hero__copy {
    display: flex;
    flex-direction: column;
    gap: 4rpx;
    min-width: 0;
}

.bw-hero__eyebrow {
    font-size: var(--fs-18);
    letter-spacing: 4rpx;
    color: var(--c-stage-gold);
}

.bw-hero__title {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
    letter-spacing: 1rpx;
}

.bw-card {
    padding: 28rpx;
    border-radius: var(--r-lg);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line-strong);
    box-shadow: var(--shadow-stage-card);
    display: flex;
    flex-direction: column;
    gap: 20rpx;
}

.bw-card--composer {
    background: linear-gradient(165deg, rgba(38, 28, 22, 0.92) 0%, rgba(26, 21, 18, 0.96) 100%);
    border-color: var(--c-stage-gold-border);
}

.bw-card__head {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: var(--sp-2);
}

.bw-card__head-right {
    display: flex;
    align-items: center;
    gap: 16rpx;
}

.bw-card__title {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
    letter-spacing: 1rpx;
}

.bw-card__sub,
.bw-card__count {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-3);
}

.bw-clear {
    font-size: var(--fs-22);
    color: var(--c-stage-gold);
}

.preset-grid {
    display: flex;
    flex-wrap: wrap;
    gap: 14rpx;
}

.preset-chip {
    display: inline-flex;
    align-items: center;
    gap: 8rpx;
    padding: 15rpx 22rpx;
    border-radius: var(--r-pill);
    background: linear-gradient(135deg, rgba(219, 185, 119, 0.14) 0%, rgba(219, 185, 119, 0.06) 100%);
    border: 1rpx solid var(--c-stage-gold-border);
}

.preset-chip.is-disabled {
    opacity: 0.42;
}

.preset-chip__spark {
    font-size: 20rpx;
    color: var(--c-stage-gold);
}

.preset-chip__text {
    font-size: var(--fs-xs);
    color: var(--c-stage-gold-soft);
    font-weight: var(--fw-medium);
}

.bw-letter-box {
    position: relative;
    border-radius: var(--r-md);
    background: rgba(14, 10, 9, 0.56);
    border: 1rpx solid var(--c-stage-line-strong);
    padding: 20rpx 22rpx;
}

.bw-letter-box__mark {
    position: absolute;
    top: 6rpx;
    left: 16rpx;
    font-family: var(--font-serif);
    font-size: 56rpx;
    line-height: 1;
    color: var(--c-stage-gold);
    opacity: 0.24;
    pointer-events: none;
}

.bw-textarea {
    width: 100%;
    height: 176rpx;
    box-sizing: border-box;
    padding: 12rpx 8rpx 4rpx 28rpx;
    background: transparent;
    color: var(--c-stage-ink);
    font-size: var(--fs-md);
    line-height: 1.6;
}

.bw-textarea__ph {
    color: var(--c-stage-ink-3);
}

.bw-submit {
    min-height: 92rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
    display: flex;
    align-items: center;
    justify-content: center;
    box-shadow: 0 10rpx 28rpx rgba(219, 185, 119, 0.28);
}

.bw-submit.is-disabled {
    opacity: 0.48;
    box-shadow: none;
}

.bw-submit__text {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-on-gold);
    letter-spacing: 2rpx;
}

.my-list {
    display: flex;
    flex-direction: column;
    gap: 14rpx;
}

.my-row {
    padding: 20rpx 22rpx;
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
    display: flex;
    flex-direction: column;
    gap: 10rpx;
}

.my-row__head {
    display: flex;
    align-items: center;
    gap: 12rpx;
}

.my-row__status {
    padding: 4rpx 14rpx;
    border-radius: var(--r-pill);
    font-size: var(--fs-20);
    font-weight: var(--fw-semibold);
    background: var(--c-stage-surface-float);
    color: var(--c-stage-ink-2);
}

.my-row__status.is-approved {
    background: var(--c-stage-success-bg);
    color: var(--c-stage-success);
}

.my-row__status.is-rejected,
.my-row__status.is-hidden {
    background: var(--c-stage-danger-bg);
    color: var(--c-stage-danger);
}

.my-row__content {
    font-size: var(--fs-md);
    color: var(--c-stage-ink);
    line-height: 1.55;
}

.my-row__err {
    font-size: var(--fs-20);
    color: var(--c-stage-danger);
}
</style>
