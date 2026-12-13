<template>
    <view class="scheme-dark">
        <snap-sheet
            :model-value="modelValue"
            title="换一首试听"
            initial-snap="half"
            @update:model-value="emit('update:modelValue', $event)"
        >
            <view class="list">
                <view
                    v-for="track in candidates"
                    :key="track.id"
                    class="cand"
                    :class="{ 'is-current': track.id === currentTrackId }"
                >
                    <view class="cand__top">
                        <view
                            class="cand__play press-spring"
                            @tap.stop="emit('preview', track, track.default_cues?.[0]?.sec || 0)"
                        >
                            <view class="cand__tri">
                                <tn-icon name="play-fill" :size="22" />
                            </view>
                        </view>

                        <view class="cand__meta">
                            <text class="cand__title ellipsis">{{ track.title }}</text>
                            <text v-if="track.subtitle" class="cand__sub ellipsis">{{ track.subtitle }}</text>
                        </view>

                        <view
                            class="cand__pick press-spring"
                            :class="{ 'is-busy': swappingId === track.id, 'is-cur': track.id === currentTrackId }"
                            @tap.stop="emit('choose', track)"
                        >
                            <text class="cand__pick-t">{{
                                swappingId === track.id
                                    ? '更换中'
                                    : track.id === currentTrackId
                                    ? '当前曲'
                                    : '选定'
                            }}</text>
                        </view>
                    </view>

                    <!-- 多 Cue 点直跳试听芯片 -->
                    <view v-if="track.default_cues?.length" class="cues">
                        <view
                            v-for="(cue, idx) in track.default_cues.slice(0, 4)"
                            :key="`${track.id}-${idx}`"
                            class="cue-chip press-spring"
                            @tap.stop="emit('preview', track, cue.sec)"
                        >
                            <text class="cue-chip__sec t-num">{{ fmtTime(cue.sec) }}</text>
                            <text class="cue-chip__label">{{ cue.label || '片段' }}</text>
                        </view>
                    </view>
                </view>
            </view>
        </snap-sheet>
    </view>
</template>

<script setup lang="ts">
import type { WeddingMusicTrackDto } from '@shared/contracts'

defineProps<{
    modelValue: boolean
    candidates: WeddingMusicTrackDto[]
    currentTrackId: number
    swappingId: number
}>()

const emit = defineEmits<{
    (e: 'update:modelValue', value: boolean): void
    (e: 'preview', track: WeddingMusicTrackDto, sec: number): void
    (e: 'choose', track: WeddingMusicTrackDto): void
}>()

function fmtTime(sec: number) {
    const s = Math.max(0, Math.floor(Number(sec) || 0))
    const m = Math.floor(s / 60)
    const r = s % 60
    return `${String(m).padStart(2, '0')}:${String(r).padStart(2, '0')}`
}
</script>

<style lang="scss" scoped>
.list {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
    padding-bottom: var(--sp-5);
}

.cand {
    padding: var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.cand.is-current {
    border-color: var(--c-stage-gold-border);
    background: var(--c-stage-gold-bg);
}

.cand__top {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.cand__play {
    flex-shrink: 0;
    width: 68rpx;
    height: 68rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
    color: var(--c-stage-gold-soft);
    display: flex;
    align-items: center;
    justify-content: center;
}

.cand__tri {
    transform: translateX(2rpx);
}

.cand__meta {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 4rpx;
}

.cand__title {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.cand__sub {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-3);
}

.cand__pick {
    flex-shrink: 0;
    padding: 12rpx var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
}

.cand__pick.is-cur {
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-gold-border);
}

.cand__pick.is-busy {
    opacity: 0.5;
}

.cand__pick-t {
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-on-gold);
}

.cand__pick.is-cur .cand__pick-t {
    color: var(--c-stage-gold-soft);
}

.cues {
    display: flex;
    flex-wrap: wrap;
    gap: var(--sp-1);
}

.cue-chip {
    display: inline-flex;
    align-items: center;
    gap: 6rpx;
    padding: 6rpx var(--sp-2);
    border-radius: var(--r-pill);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line);
}

.cue-chip__sec {
    font-size: var(--fs-20);
    color: var(--c-stage-gold-soft);
}

.cue-chip__label {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-2);
}
</style>
