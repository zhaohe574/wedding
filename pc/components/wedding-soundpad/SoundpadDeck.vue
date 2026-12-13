<template>
    <section class="deck">
        <div class="deck__head">
            <div class="deck__tabs" role="tablist" aria-label="幕次筛选">
                <button
                    type="button"
                    role="tab"
                    class="tab"
                    :class="{ 'is-on': selectedAct === '' }"
                    :aria-selected="selectedAct === ''"
                    @click="emit('update:selectedAct', '')"
                >
                    <span class="tab__key">0</span>
                    <span>全部 {{ scenes.length }}</span>
                </button>
                <button
                    v-for="(act, idx) in actTabs"
                    :key="act.code"
                    type="button"
                    role="tab"
                    class="tab"
                    :class="{ 'is-on': selectedAct === act.code }"
                    :aria-selected="selectedAct === act.code"
                    @click="emit('update:selectedAct', act.code)"
                >
                    <span class="tab__key">{{ idx + 1 }}</span>
                    <span>{{ act.label }}</span>
                </button>
            </div>
            <span class="deck__now">{{ currentTitle }}</span>
        </div>

        <div v-if="filteredScenes.length" class="pads">
            <button
                v-for="scene in filteredScenes"
                :key="scene.scene_no"
                type="button"
                class="pad"
                :class="{
                    'is-live': scene.scene_no === activeSceneNo,
                    'is-next': scene.scene_no === nextSceneNo,
                    'is-silent': !scene.audio_url
                }"
                @click="emit('trigger', scene)"
            >
                <div class="pad__top">
                    <span class="pad__no">{{ padNo(scene.scene_no) }}</span>
                    <div class="pad__flags">
                        <span v-if="scene.scene_no === activeSceneNo" class="badge badge--live">LIVE</span>
                        <span v-else-if="scene.scene_no === nextSceneNo" class="badge badge--next">NEXT</span>
                        <span
                            v-if="scene.audio_url"
                            class="dot"
                            :class="{ 'is-cached': Boolean(blobMap[scene.audio_url]) }"
                            :title="blobMap[scene.audio_url] ? '已预载本地内存' : '在线流'"
                        />
                        <span v-else class="silent-tag">静音环</span>
                    </div>
                </div>

                <div class="pad__title">{{ scene.title || '未命名环节' }}</div>

                <div class="pad__cue">
                    <span class="pad__sec">{{ scene.audio_url ? formatClock(scene.cue_sec) : '淡出停' }}</span>
                    <span class="pad__label">{{
                        scene.audio_url ? scene.cue_button_label || '整曲起播' : '仅推游标'
                    }}</span>
                </div>

                <div class="pad__track">{{ scene.track_title || '无配乐' }}</div>
            </button>
        </div>
        <div v-else class="deck__empty">当前幕次暂无编排环节</div>
    </section>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { WEDDING_ACT_LABEL } from '@shared/contracts'
import type { WeddingActCode, WeddingDirectorCue } from '@shared/contracts'

export interface StudioPadScene {
    scene_no: number
    title: string
    action_prompt: string
    cue_sec: number
    cue_button_label: string
    mood_image_url: string
    mc_design: string
    director_cue: WeddingDirectorCue
    act_code: string
    act_title: string
    track_id: number
    track_title: string
    audio_url: string
    start_sec: number
}

const props = defineProps<{
    scenes: StudioPadScene[]
    selectedAct: string
    activeSceneNo: number
    nextSceneNo: number
    blobMap: Record<string, string>
}>()

const emit = defineEmits<{
    (e: 'update:selectedAct', value: string): void
    (e: 'trigger', scene: StudioPadScene): void
}>()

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
    props.selectedAct
        ? props.scenes.filter((s) => String(s.act_code || 'act1') === props.selectedAct)
        : props.scenes
)

const currentTitle = computed(() => {
    const cur = props.scenes.find((s) => s.scene_no === props.activeSceneNo)
    return cur ? `当前 · NO.${padNo(cur.scene_no)} ${cur.title}` : '待起播'
})

function padNo(n: number) {
    return String(Math.max(0, Math.floor(Number(n) || 0))).padStart(2, '0')
}

function formatClock(sec: number) {
    const s = Math.max(0, Math.floor(Number(sec) || 0))
    const m = Math.floor(s / 60)
    const r = s % 60
    return `${String(m).padStart(2, '0')}:${String(r).padStart(2, '0')}`
}
</script>

<style scoped>
.deck {
    display: flex;
    flex-direction: column;
    gap: 14px;
}

.deck__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
}

.deck__tabs {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
}

.tab {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 7px 14px;
    border-radius: 999px;
    background: #1c1916;
    border: 1px solid rgba(243, 237, 227, 0.12);
    color: rgba(243, 237, 227, 0.72);
    font-size: 13px;
    cursor: pointer;
    transition: border-color 0.15s ease, background 0.15s ease, color 0.15s ease;
}

.tab.is-on {
    background: rgba(219, 185, 119, 0.16);
    border-color: rgba(219, 185, 119, 0.45);
    color: #ead19d;
    font-weight: 600;
}

.tab__key {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 18px;
    height: 18px;
    border-radius: 5px;
    background: rgba(243, 237, 227, 0.08);
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 11px;
}

.deck__now {
    font-size: 13px;
    color: #dbb977;
    font-weight: 500;
}

.pads {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(195px, 1fr));
    gap: 12px;
}

.pad {
    text-align: left;
    min-height: 126px;
    padding: 14px;
    border-radius: 16px;
    background: #1c1916;
    border: 1px solid rgba(243, 237, 227, 0.1);
    color: #f3ede3;
    cursor: pointer;
    display: flex;
    flex-direction: column;
    gap: 8px;
    transition: transform 0.12s ease, border-color 0.16s ease, background 0.16s ease;
}

.pad:hover {
    border-color: rgba(219, 185, 119, 0.35);
    transform: translateY(-1px);
}

.pad:active {
    transform: scale(0.98);
}

.pad.is-live {
    background: rgba(219, 185, 119, 0.15);
    border-color: #dbb977;
    box-shadow: 0 0 0 1px rgba(219, 185, 119, 0.3), 0 10px 28px rgba(0, 0, 0, 0.4);
}

.pad.is-next {
    border-color: rgba(229, 185, 108, 0.48);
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
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
    font-size: 13px;
    font-weight: 600;
    color: #ead19d;
}

.pad__flags {
    display: flex;
    align-items: center;
    gap: 6px;
}

.badge {
    padding: 2px 7px;
    border-radius: 999px;
    font-size: 10px;
    font-weight: 600;
    letter-spacing: 0.06em;
}

.badge--live {
    background: #dbb977;
    color: #181410;
}

.badge--next {
    background: rgba(229, 185, 108, 0.18);
    color: #e5b96c;
}

.dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: rgba(243, 237, 227, 0.22);
}

.dot.is-cached {
    background: #8fc294;
}

.silent-tag {
    font-size: 11px;
    color: rgba(243, 237, 227, 0.46);
}

.pad__title {
    font-size: 15px;
    font-weight: 600;
    line-height: 1.3;
    color: #f3ede3;
}

.pad__cue {
    margin-top: auto;
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 12px;
}

.pad__sec {
    padding: 2px 6px;
    border-radius: 6px;
    background: #25211d;
    color: #ead19d;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
}

.pad__label {
    color: rgba(243, 237, 227, 0.72);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.pad__track {
    font-size: 11px;
    color: rgba(243, 237, 227, 0.46);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.deck__empty {
    padding: 48px 0;
    text-align: center;
    color: rgba(243, 237, 227, 0.45);
    font-size: 14px;
}
</style>
