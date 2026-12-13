<template>
    <view class="scheme-dark">
        <snap-sheet
            :model-value="modelValue"
            title="全部仪式环节"
            initial-snap="half"
            @update:model-value="emit('update:modelValue', $event)"
        >
            <view class="drawer">
                <view v-for="group in actGroups" :key="group.code" class="group">
                    <text class="group__title">{{ group.title }}</text>
                    <view
                        v-for="scene in group.scenes"
                        :key="scene.scene_no"
                        class="row press-spring"
                        :class="{ 'is-live': scene.scene_no === liveSceneNo }"
                        @tap="pick(scene.scene_no)"
                    >
                        <text class="row__no t-num">{{ padNo(scene.scene_no) }}</text>
                        <view class="row__body">
                            <text class="row__title ellipsis">{{ scene.title }}</text>
                            <text v-if="scene.track_title" class="row__track ellipsis">{{
                                scene.track_title
                            }}</text>
                        </view>
                        <text v-if="scene.scene_no === liveSceneNo" class="row__live">LIVE</text>
                    </view>
                </view>
                <view v-if="!actGroups.length" class="empty">
                    <text class="empty__text">仪式流程尚未编排</text>
                </view>
            </view>
        </snap-sheet>
    </view>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { WEDDING_ACT_LABEL } from '@shared/contracts'
import type { WeddingActCode } from '@shared/contracts'
import type { WeddingLiveScene } from '@/api/wedding-live'

const props = defineProps<{
    modelValue: boolean
    scenes: WeddingLiveScene[]
    liveSceneNo: number
}>()

const emit = defineEmits<{
    (e: 'update:modelValue', value: boolean): void
    (e: 'select', sceneNo: number): void
}>()

const actGroups = computed(() => {
    const map = new Map<string, { code: string; title: string; scenes: WeddingLiveScene[] }>()
    for (const scene of props.scenes) {
        const code = String(scene.act_code || 'act1')
        if (!map.has(code)) {
            const actLabel = WEDDING_ACT_LABEL[code as WeddingActCode] || code
            const title = scene.act_title ? `${actLabel} · ${scene.act_title}` : actLabel
            map.set(code, { code, title, scenes: [] })
        }
        map.get(code)!.scenes.push(scene)
    }
    return Array.from(map.values())
})

function padNo(n: number) {
    return String(Math.max(0, Math.floor(Number(n) || 0))).padStart(2, '0')
}

function pick(sceneNo: number) {
    emit('select', sceneNo)
    emit('update:modelValue', false)
}
</script>

<style lang="scss" scoped>
.drawer {
    display: flex;
    flex-direction: column;
    gap: var(--sp-4);
    padding-bottom: var(--sp-5);
}

.group {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.group__title {
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
    letter-spacing: 0.04em;
}

.row {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
    padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx solid transparent;
}

.row.is-live {
    background: var(--c-stage-gold-bg);
    border-color: var(--c-stage-gold-border);
}

.row__no {
    width: 48rpx;
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.row__body {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 2rpx;
}

.row__title {
    font-size: var(--fs-md);
    color: var(--c-stage-ink);
    font-weight: var(--fw-medium);
}

.row__track {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-3);
}

.row__live {
    padding: 4rpx var(--sp-2);
    border-radius: var(--r-pill);
    font-size: var(--fs-20);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-on-gold);
    background: var(--c-stage-gold);
}

.empty {
    padding: var(--sp-6) 0;
    text-align: center;
}

.empty__text {
    font-size: var(--fs-xs);
    color: var(--c-stage-ink-3);
}
</style>
