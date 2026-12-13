<template>
    <view class="cues">
        <view class="cues__bar">
            <scroll-view class="acts" scroll-x :show-scrollbar="false">
                <view class="acts__row">
                    <view
                        class="act-tab"
                        :class="{ 'is-on': selectedAct === '' }"
                        @tap="selectedAct = ''"
                    >
                        <text class="act-tab__t">全部 {{ scenes.length }}</text>
                    </view>
                    <view
                        v-for="act in actTabs"
                        :key="act.code"
                        class="act-tab"
                        :class="{ 'is-on': selectedAct === act.code }"
                        @tap="selectedAct = act.code"
                    >
                        <text class="act-tab__t">{{ act.label }}</text>
                    </view>
                </view>
            </scroll-view>
        </view>

        <view v-if="filteredScenes.length" class="grid">
            <view
                v-for="scene in filteredScenes"
                :key="scene.scene_no"
                class="pad press-spring"
                :class="{
                    'is-live': scene.scene_no === liveSceneNo,
                    'is-next': scene.scene_no === nextSceneNo,
                    'is-silent': !scene.audio_url
                }"
                @tap="emit('trigger', scene)"
            >
                <view class="pad__top">
                    <text class="pad__no t-num">{{ padNo(scene.scene_no) }}</text>
                    <view class="pad__flags">
                        <text v-if="scene.scene_no === liveSceneNo" class="pad__badge pad__badge--live">LIVE</text>
                        <text v-else-if="scene.scene_no === nextSceneNo" class="pad__badge pad__badge--next">NEXT</text>
                        <view
                            v-if="scene.audio_url"
                            class="pad__dot"
                            :class="{ 'is-cached': isCached(scene.audio_url) }"
                        />
                        <text v-else class="pad__mute">静音环</text>
                    </view>
                </view>

                <text class="pad__title">{{ scene.title || '未命名环节' }}</text>

                <view class="pad__cue">
                    <text class="pad__sec t-num">{{ scene.audio_url ? fmtTime(scene.cue_sec) : '淡出停' }}</text>
                    <text class="pad__label ellipsis">{{
                        scene.audio_url ? scene.cue_button_label || '整曲起播' : '仅推游标'
                    }}</text>
                </view>

                <text class="pad__track ellipsis">{{ scene.track_title || '无配乐' }}</text>
            </view>
        </view>

        <view v-else class="empty">
            <text class="empty__title">暂无可触发的 Cue 垫片</text>
        </view>
    </view>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { WEDDING_ACT_LABEL } from '@shared/contracts'
import type { WeddingActCode } from '@shared/contracts'
import type { WeddingLiveScene } from '@/api/wedding-live'

const props = defineProps<{
    scenes: WeddingLiveScene[]
    liveSceneNo: number
    nextSceneNo: number
    cachedMap: Record<string, string>
}>()

const emit = defineEmits<{
    (e: 'trigger', scene: WeddingLiveScene): void
}>()

const selectedAct = ref('')

const actTabs = computed(() => {
    const seen = new Set<string>()
    const list: Array<{ code: string; label: string }> = []
    for (const s of props.scenes) {
        const code = String(s.act_code || 'act1')
        if (seen.has(code)) continue
        seen.add(code)
        list.push({
            code,
            label: WEDDING_ACT_LABEL[code as WeddingActCode] || code
        })
    }
    return list
})

const filteredScenes = computed(() =>
    selectedAct.value
        ? props.scenes.filter((s) => String(s.act_code || 'act1') === selectedAct.value)
        : props.scenes
)

function padNo(n: number) {
    return String(Math.max(0, Math.floor(Number(n) || 0))).padStart(2, '0')
}

function fmtTime(sec: number) {
    const s = Math.max(0, Math.floor(Number(sec) || 0))
    const m = Math.floor(s / 60)
    const r = s % 60
    return `${String(m).padStart(2, '0')}:${String(r).padStart(2, '0')}`
}

function isCached(url: string) {
    return Boolean(url && props.cachedMap[url])
}
</script>

<style lang="scss" scoped>
.cues {
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}

.acts {
    white-space: nowrap;
}

.acts__row {
    display: inline-flex;
    gap: var(--sp-2);
}

.act-tab {
    padding: 10rpx var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line);
}

.act-tab.is-on {
    background: var(--c-stage-gold-bg);
    border-color: var(--c-stage-gold-border);
}

.act-tab__t {
    font-size: var(--fs-xs);
    color: var(--c-stage-ink-2);
}

.act-tab.is-on .act-tab__t {
    color: var(--c-stage-gold-soft);
    font-weight: var(--fw-semibold);
}

.grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: var(--sp-2);
}

.pad {
    min-height: 176rpx;
    padding: var(--sp-3);
    border-radius: var(--r-lg);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line);
    display: flex;
    flex-direction: column;
    gap: var(--sp-1);
    box-shadow: var(--shadow-stage-card);
}

.pad.is-live {
    background: var(--c-stage-gold-bg);
    border-color: var(--c-stage-gold);
    box-shadow: var(--shadow-stage-gold);
}

.pad.is-next {
    border-color: var(--c-stage-warning-border);
}

.pad.is-silent {
    border-style: dashed;
}

.pad__top {
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.pad__no {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.pad__flags {
    display: flex;
    align-items: center;
    gap: 8rpx;
}

.pad__badge {
    padding: 2rpx 10rpx;
    border-radius: var(--r-pill);
    font-size: var(--fs-18);
    font-weight: var(--fw-semibold);
}

.pad__badge--live {
    background: var(--c-stage-gold);
    color: var(--c-stage-on-gold);
}

.pad__badge--next {
    background: var(--c-stage-warning-bg);
    color: var(--c-stage-warning);
}

.pad__dot {
    width: 12rpx;
    height: 12rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-line-strong);
}

.pad__dot.is-cached {
    background: var(--c-stage-success);
}

.pad__mute {
    font-size: var(--fs-18);
    color: var(--c-stage-ink-3);
}

.pad__title {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
    line-height: var(--lh-tight);
}

.pad__cue {
    margin-top: auto;
    padding-top: var(--sp-1);
    display: flex;
    align-items: center;
    gap: var(--sp-1);
}

.pad__sec {
    padding: 2rpx 8rpx;
    border-radius: var(--r-xs);
    font-size: var(--fs-20);
    color: var(--c-stage-gold-soft);
    background: var(--c-stage-surface-2);
}

.pad__label {
    flex: 1;
    min-width: 0;
    font-size: var(--fs-20);
    color: var(--c-stage-ink-2);
}

.pad__track {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-3);
}

.empty {
    padding: var(--sp-6) 0;
    text-align: center;
}

.empty__title {
    font-size: var(--fs-md);
    color: var(--c-stage-ink-3);
}

@media (min-width: 720px) {
    .grid {
        grid-template-columns: repeat(3, 1fr);
    }
}
</style>
