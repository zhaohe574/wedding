<template>
    <section class="monitor">
        <!-- 避讳红线置顶警示 -->
        <div v-if="tabooAlerts.length" class="taboo">
            <div class="taboo__head">
                <span class="taboo__dot" />
                <span class="taboo__title">避讳红线 · 全场禁提</span>
            </div>
            <div v-for="(item, idx) in tabooAlerts" :key="idx" class="taboo__item">
                <strong v-if="item.title">{{ item.title }}：</strong>{{ item.content }}
            </div>
        </div>

        <!-- 当前环监视器 -->
        <div class="panel">
            <div class="panel__head">
                <span class="panel__tag panel__tag--live">ON AIR · 当前环</span>
                <span class="panel__no">{{ currentScene ? `NO.${padNo(currentScene.scene_no)}` : '待起场' }}</span>
            </div>
            <div class="panel__title">{{ currentScene?.title || '尚未选中环节' }}</div>
            <p v-if="currentScene?.action_prompt" class="panel__action">{{ currentScene.action_prompt }}</p>
            <div v-if="currentCueChips.length" class="chips">
                <span
                    v-for="chip in currentCueChips"
                    :key="chip.key"
                    class="chip"
                    :class="chip.cls"
                    >{{ chip.label }}</span
                >
            </div>
        </div>

        <!-- 下一环脉冲预警 -->
        <div class="panel panel--next" :class="{ 'is-armed': Boolean(nextScene) }">
            <div class="panel__head">
                <span class="panel__tag panel__tag--next">STANDBY · 下一环预警</span>
                <span class="panel__no">{{ nextScene ? `NO.${padNo(nextScene.scene_no)}` : 'END' }}</span>
            </div>
            <div class="panel__title">{{ nextScene?.title || '已到最后一环，准备收尾' }}</div>
            <div v-if="nextCueChips.length" class="chips">
                <span
                    v-for="chip in nextCueChips"
                    :key="chip.key"
                    class="chip"
                    :class="chip.cls"
                    >{{ chip.label }}</span
                >
            </div>
            <div v-else-if="nextScene" class="panel__quiet">下一环无特殊声光电提示</div>
        </div>
    </section>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import type { WeddingDirectorCue, WeddingTabooAlertItem } from '@shared/contracts'
import type { StudioPadScene } from './SoundpadDeck.vue'

const props = defineProps<{
    tabooAlerts: WeddingTabooAlertItem[]
    currentScene: StudioPadScene | null
    nextScene: StudioPadScene | null
}>()

function buildChips(cue?: WeddingDirectorCue) {
    const chips: Array<{ key: string; label: string; cls: string }> = []
    if (!cue) return chips
    if (cue.standby_tip) chips.push({ key: 'standby', label: `催场 · ${cue.standby_tip}`, cls: 'is-standby' })
    if (cue.light_tip) chips.push({ key: 'light', label: `追光 · ${cue.light_tip}`, cls: 'is-light' })
    if (cue.mic_tip) chips.push({ key: 'mic', label: `麦位 · ${cue.mic_tip}`, cls: 'is-mic' })
    for (const [idx, tag] of (cue.prop_tags || []).entries()) {
        chips.push({ key: `prop-${idx}`, label: `道具 · ${tag}`, cls: 'is-prop' })
    }
    return chips
}

const currentCueChips = computed(() => buildChips(props.currentScene?.director_cue))
const nextCueChips = computed(() => buildChips(props.nextScene?.director_cue))

function padNo(n: number) {
    return String(Math.max(0, Math.floor(Number(n) || 0))).padStart(2, '0')
}
</script>

<style scoped>
.monitor {
    display: flex;
    flex-direction: column;
    gap: 12px;
}

.taboo {
    padding: 12px 14px;
    border-radius: 14px;
    background: rgba(240, 139, 125, 0.12);
    border: 1px solid rgba(240, 139, 125, 0.38);
    display: flex;
    flex-direction: column;
    gap: 6px;
}

.taboo__head {
    display: flex;
    align-items: center;
    gap: 8px;
}

.taboo__dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: #f08b7d;
}

.taboo__title {
    font-size: 12px;
    font-weight: 600;
    color: #f08b7d;
}

.taboo__item {
    font-size: 12px;
    color: #f3ede3;
    line-height: 1.5;
}

.panel {
    padding: 14px 16px;
    border-radius: 16px;
    background: #1c1916;
    border: 1px solid rgba(243, 237, 227, 0.1);
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.panel--next.is-armed {
    border-color: rgba(229, 185, 108, 0.45);
    box-shadow: 0 0 0 1px rgba(229, 185, 108, 0.15);
}

.panel__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.panel__tag {
    font-size: 11px;
    font-weight: 600;
    letter-spacing: 0.06em;
}

.panel__tag--live {
    color: #dbb977;
}

.panel__tag--next {
    color: #e5b96c;
}

.panel__no {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
    font-size: 12px;
    color: rgba(243, 237, 227, 0.65);
}

.panel__title {
    font-size: 15px;
    font-weight: 600;
    color: #f3ede3;
}

.panel__action {
    margin: 0;
    font-size: 12px;
    color: #ead19d;
    line-height: 1.5;
}

.panel__quiet {
    font-size: 12px;
    color: rgba(243, 237, 227, 0.46);
}

.chips {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}

.chip {
    padding: 4px 9px;
    border-radius: 8px;
    font-size: 12px;
    border: 1px solid transparent;
}

.chip.is-standby {
    color: #e5b96c;
    background: rgba(229, 185, 108, 0.14);
    border-color: rgba(229, 185, 108, 0.34);
}

.chip.is-light {
    color: #ead19d;
    background: rgba(219, 185, 119, 0.14);
    border-color: rgba(219, 185, 119, 0.34);
}

.chip.is-mic {
    color: #93b6db;
    background: rgba(147, 182, 219, 0.14);
    border-color: rgba(147, 182, 219, 0.34);
}

.chip.is-prop {
    color: #f08b7d;
    background: rgba(240, 139, 125, 0.14);
    border-color: rgba(240, 139, 125, 0.34);
}
</style>
