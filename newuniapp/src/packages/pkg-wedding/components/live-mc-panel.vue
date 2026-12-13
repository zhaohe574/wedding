<template>
    <view class="mc">
        <!-- 紧凑新人称呼 & 注音卡（父母 / VIP 折叠收放，省首屏给提词） -->
        <view class="card card--names">
            <view class="names__row">
                <view class="names__side">
                    <text class="names__role">新郎</text>
                    <text class="names__val">{{ workspace?.groom_name || '待补' }}</text>
                    <text v-if="workspace?.groom_pinyin" class="names__py">{{ workspace.groom_pinyin }}</text>
                </view>
                <text class="names__amp">&</text>
                <view class="names__side names__side--right">
                    <text class="names__role">新娘</text>
                    <text class="names__val">{{ workspace?.bride_name || '待补' }}</text>
                    <text v-if="workspace?.bride_pinyin" class="names__py">{{ workspace.bride_pinyin }}</text>
                </view>
            </view>

            <view v-if="hasFamilyOrVip" class="names__fold" @tap="familyOpen = !familyOpen">
                <text class="names__fold-label">
                    父母与 VIP 注音{{ vipTitles.length ? ` (${vipTitles.length})` : '' }}
                </text>
                <tn-icon :name="familyOpen ? 'up' : 'down'" :size="22" />
            </view>

            <view v-if="familyOpen && hasFamilyOrVip" class="family">
                <view class="family__grid">
                    <view class="family__cell">
                        <text class="family__k">男方父母</text>
                        <text class="family__v">{{ workspace?.groom_parents || '—' }}</text>
                    </view>
                    <view class="family__cell">
                        <text class="family__k">女方父母</text>
                        <text class="family__v">{{ workspace?.bride_parents || '—' }}</text>
                    </view>
                </view>
                <view v-if="vipTitles.length" class="vip">
                    <view v-for="(vip, idx) in vipTitles" :key="idx" class="vip__row">
                        <text class="vip__name">{{ vip.name }}</text>
                        <text v-if="vip.pinyin" class="vip__py">{{ vip.pinyin }}</text>
                        <text v-if="vip.title" class="vip__title ellipsis">{{ vip.title }}</text>
                    </view>
                </view>
            </view>
        </view>

        <!-- 主舞台暗场提词卡 -->
        <view class="card card--stage" :class="{ 'is-large': largeTeleprompter }">
            <view class="stage__top">
                <view class="stage__badge">
                    <view class="stage__dot" />
                    <text class="stage__badge-text t-num">{{
                        currentScene ? `LIVE · NO.${padNo(liveSceneNo)}` : '待起场'
                    }}</text>
                </view>

                <view class="stage__tools">
                    <text v-if="currentScene" class="stage__timer t-num">{{ elapsedText }}</text>
                    <view
                        class="tool-chip hit-88"
                        :class="{ 'is-on': largeTeleprompter }"
                        @tap="largeTeleprompter = !largeTeleprompter"
                    >
                        <text class="tool-chip__text">{{ largeTeleprompter ? '标准字' : '大字词' }}</text>
                    </view>
                    <view class="tool-chip hit-88" @tap="emit('open-drawer')">
                        <text class="tool-chip__text">目录 {{ totalScenes }}</text>
                    </view>
                </view>
            </view>

            <text class="stage__title t-balance">{{
                currentScene?.title || '点击推进开始第一幕'
            }}</text>

            <!-- 当前配乐与 Cue 提示，让主持与督导同频 -->
            <view v-if="currentScene?.track_title" class="stage__music">
                <tn-icon name="music-fill" :size="22" />
                <text class="stage__music-title ellipsis">{{ currentScene.track_title }}</text>
                <text class="stage__music-cue t-num">{{ fmtSec(currentScene.cue_sec) }}</text>
            </view>

            <text v-if="currentScene?.action_prompt" class="stage__action">{{
                currentScene.action_prompt
            }}</text>

            <view v-if="currentScene?.mc_design" class="script">
                <text class="script__text">{{ currentScene.mc_design }}</text>
            </view>
            <text v-else class="script__empty">本环节无预设主持词</text>

            <!-- 下一环预告 -->
            <view class="next-strip">
                <text class="next-strip__tag">NEXT</text>
                <text class="next-strip__title ellipsis">{{
                    nextScene ? `NO.${padNo(nextScene.scene_no)} ${nextScene.title}` : '已是最后一环'
                }}</text>
                <text v-if="nextPropHint" class="next-strip__prop ellipsis">{{ nextPropHint }}</text>
            </view>

            <!-- 超大防误触无缝推进栏 -->
            <view class="stage__ops">
                <view
                    class="op-btn op-btn--prev press-spring"
                    :class="{ 'is-off': !prevScene || sceneBusy }"
                    @tap="emit('prev')"
                >
                    <tn-icon name="left" :size="24" />
                    <text class="op-btn__text">上一环</text>
                </view>
                <view
                    class="op-btn op-btn--next press-spring"
                    :class="{ 'is-off': !nextScene || sceneBusy }"
                    @tap="emit('next')"
                >
                    <text class="op-btn__text op-btn__text--dark">{{
                        sceneBusy ? '同步中' : currentScene ? '推进下一环' : '开始第一环'
                    }}</text>
                    <tn-icon name="right" :size="24" />
                </view>
            </view>

            <view class="speech-entry press-spring" @tap="emit('open-speech')">
                <tn-icon name="notebook" :size="24" />
                <text class="speech-entry__text">电子誓言 / 父母致辞兜底</text>
                <tn-icon name="right" :size="20" />
            </view>
        </view>
    </view>
</template>

<script setup lang="ts">
import { computed, onUnmounted, ref, watch } from 'vue'
import type { WeddingWorkspaceDto } from '@shared/contracts'
import type { WeddingLiveScene } from '@/api/wedding-live'

const props = defineProps<{
    workspace: WeddingWorkspaceDto | null
    liveSceneNo: number
    totalScenes: number
    currentScene: WeddingLiveScene | null
    prevScene: WeddingLiveScene | null
    nextScene: WeddingLiveScene | null
    sceneBusy: boolean
}>()

const emit = defineEmits<{
    (e: 'prev'): void
    (e: 'next'): void
    (e: 'open-drawer'): void
    (e: 'open-speech'): void
}>()

const familyOpen = ref(false)
const largeTeleprompter = ref(false)
const elapsedSec = ref(0)
let timer: ReturnType<typeof setInterval> | null = null

const vipTitles = computed(() => props.workspace?.vip_titles || [])
const hasFamilyOrVip = computed(
    () =>
        Boolean(props.workspace?.groom_parents || props.workspace?.bride_parents) ||
        vipTitles.value.length > 0
)

const nextPropHint = computed(() => {
    const cue = props.nextScene?.director_cue
    if (!cue) return ''
    if (cue.prop_tags?.length) return cue.prop_tags[0]
    if (cue.standby_tip) return cue.standby_tip
    return ''
})

const elapsedText = computed(() => fmtSec(elapsedSec.value))

function padNo(n: number) {
    return String(Math.max(0, Math.floor(Number(n) || 0))).padStart(2, '0')
}

function fmtSec(sec: number) {
    const s = Math.max(0, Math.floor(Number(sec) || 0))
    const m = Math.floor(s / 60)
    const r = s % 60
    return `${String(m).padStart(2, '0')}:${String(r).padStart(2, '0')}`
}

function restartTimer() {
    if (timer) {
        clearInterval(timer)
        timer = null
    }
    elapsedSec.value = 0
    if (props.liveSceneNo > 0) {
        timer = setInterval(() => {
            elapsedSec.value += 1
        }, 1000)
    }
}

watch(
    () => props.liveSceneNo,
    () => restartTimer(),
    { immediate: true }
)

onUnmounted(() => {
    if (timer) clearInterval(timer)
})
</script>

<style lang="scss" scoped>
.mc {
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}

.card {
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line);
    border-radius: var(--r-lg);
    padding: var(--sp-4);
    box-shadow: var(--shadow-stage-card);
}

.card--stage {
    border-color: var(--c-stage-line-strong);
}

.names__row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}

.names__side {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 4rpx;
}

.names__side--right {
    align-items: flex-end;
    text-align: right;
}

.names__role {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-3);
    letter-spacing: 0.08em;
}

.names__val {
    font-size: var(--fs-xl);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
    line-height: var(--lh-tight);
}

.names__py {
    font-size: var(--fs-xs);
    color: var(--c-stage-gold-soft);
    line-height: var(--lh-tight);
}

.names__amp {
    font-family: var(--font-serif);
    font-size: var(--fs-2xl);
    color: var(--c-stage-gold);
    opacity: 0.65;
}

.names__fold {
    margin-top: var(--sp-3);
    padding-top: var(--sp-2);
    border-top: 1rpx solid var(--c-stage-line);
    display: flex;
    align-items: center;
    justify-content: space-between;
    color: var(--c-stage-ink-3);
    font-size: var(--fs-xs);
}

.family {
    margin-top: var(--sp-2);
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.family__grid {
    display: flex;
    gap: var(--sp-2);
}

.family__cell {
    flex: 1;
    padding: var(--sp-2);
    background: var(--c-stage-surface-2);
    border-radius: var(--r-sm);
    display: flex;
    flex-direction: column;
    gap: 4rpx;
}

.family__k {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-3);
}

.family__v {
    font-size: var(--fs-md);
    color: var(--c-stage-ink);
    font-weight: var(--fw-medium);
}

.vip {
    display: flex;
    flex-direction: column;
    gap: var(--sp-1);
}

.vip__row {
    display: flex;
    align-items: baseline;
    gap: var(--sp-2);
    padding: var(--sp-1) var(--sp-2);
    background: var(--c-stage-surface-2);
    border-radius: var(--r-sm);
}

.vip__name {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.vip__py {
    font-size: var(--fs-xs);
    color: var(--c-stage-gold-soft);
}

.vip__title {
    flex: 1;
    font-size: var(--fs-xs);
    color: var(--c-stage-ink-2);
    text-align: right;
}

.stage__top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}

.stage__badge {
    display: inline-flex;
    align-items: center;
    gap: var(--sp-1);
    padding: 6rpx var(--sp-2);
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
}

.stage__dot {
    width: 12rpx;
    height: 12rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold);
}

.stage__badge-text {
    font-size: var(--fs-20);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
    letter-spacing: 0.04em;
}

.stage__tools {
    display: flex;
    align-items: center;
    gap: var(--sp-1);
}

.stage__timer {
    font-size: var(--fs-xs);
    color: var(--c-stage-ink-2);
    padding-right: var(--sp-1);
}

.tool-chip {
    padding: 8rpx var(--sp-2);
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
}

.tool-chip.is-on {
    background: var(--c-stage-gold-bg);
    border-color: var(--c-stage-gold-border);
}

.tool-chip__text {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.tool-chip.is-on .tool-chip__text {
    color: var(--c-stage-gold-soft);
}

.stage__title {
    display: block;
    margin-top: var(--sp-3);
    font-size: var(--fs-2xl);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
    line-height: var(--lh-tight);
}

.stage__music {
    margin-top: var(--sp-2);
    display: flex;
    align-items: center;
    gap: var(--sp-1);
    padding: var(--sp-1) var(--sp-2);
    border-radius: var(--r-sm);
    background: var(--c-stage-surface-2);
    color: var(--c-stage-gold-soft);
}

.stage__music-title {
    flex: 1;
    min-width: 0;
    font-size: var(--fs-xs);
    color: var(--c-stage-ink-2);
}

.stage__music-cue {
    font-size: var(--fs-20);
    color: var(--c-stage-gold-soft);
}

.stage__action {
    display: block;
    margin-top: var(--sp-2);
    font-size: var(--fs-md);
    color: var(--c-stage-gold-soft);
    line-height: var(--lh-body);
}

.script {
    margin-top: var(--sp-3);
    padding: var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border-left: 4rpx solid var(--c-stage-gold);
}

.script__text {
    font-size: var(--fs-lg);
    color: var(--c-stage-ink);
    line-height: var(--lh-loose);
    white-space: pre-wrap;
}

.card--stage.is-large .script__text {
    font-size: var(--fs-42);
    line-height: var(--lh-loose);
}

.script__empty {
    display: block;
    margin-top: var(--sp-3);
    font-size: var(--fs-xs);
    color: var(--c-stage-ink-3);
}

.next-strip {
    margin-top: var(--sp-3);
    padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-sm);
    background: var(--c-stage-surface-2);
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.next-strip__tag {
    flex-shrink: 0;
    font-size: var(--fs-20);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold);
    letter-spacing: 0.08em;
}

.next-strip__title {
    flex: 1;
    min-width: 0;
    font-size: var(--fs-xs);
    color: var(--c-stage-ink-2);
}

.next-strip__prop {
    flex-shrink: 0;
    max-width: 140rpx;
    font-size: var(--fs-20);
    color: var(--c-stage-warning);
}

.stage__ops {
    margin-top: var(--sp-4);
    display: flex;
    gap: var(--sp-2);
}

.op-btn {
    height: 96rpx;
    border-radius: var(--r-pill);
    display: flex;
    align-items: center;
    justify-content: center;
    gap: var(--sp-1);
    color: var(--c-stage-ink);
}

.op-btn--prev {
    flex: 1;
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
}

.op-btn--next {
    flex: 2;
    background: var(--c-stage-gold-grad);
    color: var(--c-stage-on-gold);
}

.op-btn.is-off {
    opacity: 0.36;
}

.op-btn__text {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
}

.op-btn__text--dark {
    color: var(--c-stage-on-gold);
}

.speech-entry {
    margin-top: var(--sp-3);
    padding: var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
    display: flex;
    align-items: center;
    gap: var(--sp-2);
    color: var(--c-stage-gold-soft);
}

.speech-entry__text {
    flex: 1;
    font-size: var(--fs-md);
    font-weight: var(--fw-medium);
    color: var(--c-stage-ink);
}
</style>
