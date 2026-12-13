<template>
    <div class="flow-builder">
        <div
            v-for="(act, actIndex) in modelValue"
            :key="act.act_code"
            class="flow-act-card"
        >
            <div class="flow-act-card__head">
                <div class="flow-act-card__left">
                    <span class="flow-act-card__badge">第 {{ actIndex + 1 }} 幕</span>
                    <el-tag effect="plain" size="small">{{ actLabel(act.act_code) }}</el-tag>
                    <el-input
                        v-model="act.act_title"
                        size="small"
                        placeholder="幕次标题（可选）"
                        class="flow-act-card__title-input"
                    />
                </div>
                <div class="flow-act-card__right">
                    <span class="flow-act-card__stat">
                        {{ act.audio_blocks.length }} 音轨 · {{ actSceneCount(act) }} 环节
                    </span>
                    <el-button size="small" type="primary" plain @click="addBlock(act)">
                        + 添加音频块
                    </el-button>
                </div>
            </div>

            <div v-if="!act.audio_blocks.length" class="flow-act-card__empty">
                暂无音频块，点击右上角添加配乐与环节积木
            </div>

            <div v-else class="flow-act-card__blocks">
                <div
                    v-for="(block, blockIndex) in act.audio_blocks"
                    :key="`${act.act_code}-${blockIndex}`"
                    class="flow-block-card"
                >
                    <div class="flow-block-card__row">
                        <span class="flow-block-card__num">#{{ blockIndex + 1 }}</span>
                        <el-select
                            v-model="block.track_id"
                            filterable
                            clearable
                            size="small"
                            placeholder="选择配乐"
                            class="flow-block-card__track"
                            @change="(val) => onTrackChange(block, Number(val) || 0)"
                        >
                            <el-option
                                v-for="track in tracks"
                                :key="track.id"
                                :label="track.title"
                                :value="track.id"
                            />
                        </el-select>
                        <el-button
                            v-if="findTrack(block.track_id)?.audio_url"
                            size="small"
                            circle
                            title="试听该块 Cue 点"
                            @click="auditionBlock(block)"
                        >
                            ▶
                        </el-button>
                        <el-input-number
                            v-model="block.cue_sec"
                            :min="0"
                            size="small"
                            controls-position="right"
                            class="flow-block-card__sec"
                        />
                        <el-input
                            v-model="block.cue_button_label"
                            size="small"
                            placeholder="Cue 按钮文案（如 进场高潮）"
                            class="flow-block-card__cue-label"
                        />
                        <div class="flow-block-card__ops">
                            <el-button
                                link
                                size="small"
                                :disabled="blockIndex === 0"
                                @click="moveBlock(act, blockIndex, -1)"
                            >
                                ↑
                            </el-button>
                            <el-button
                                link
                                size="small"
                                :disabled="blockIndex === act.audio_blocks.length - 1"
                                @click="moveBlock(act, blockIndex, 1)"
                            >
                                ↓
                            </el-button>
                            <el-button
                                link
                                size="small"
                                type="danger"
                                @click="act.audio_blocks.splice(blockIndex, 1)"
                            >
                                移除
                            </el-button>
                        </div>
                    </div>

                    <div
                        v-if="trackCues(block.track_id).length"
                        class="flow-block-card__cues"
                    >
                        <span class="flow-block-card__cue-hint">预设 Cue：</span>
                        <button
                            v-for="(cue, cueIndex) in trackCues(block.track_id)"
                            :key="cueIndex"
                            type="button"
                            class="cue-pill"
                            :class="{ 'is-active': block.cue_sec === cue.sec }"
                            @click="pickPresetCue(block, cue)"
                        >
                            {{ formatSec(cue.sec) }} {{ cue.label }}
                        </button>
                    </div>

                    <div class="flow-block-card__scenes">
                        <el-select
                            v-model="block.block_titles"
                            multiple
                            filterable
                            size="small"
                            placeholder="绑定本首配乐下的仪式环节积木（按顺序一曲贯通）"
                            class="flow-block-card__blocks-select"
                        >
                            <el-option
                                v-for="blockOption in blocks"
                                :key="blockOption.id"
                                :label="blockOption.block_title"
                                :value="blockOption.block_title"
                            />
                        </el-select>

                        <div v-if="block.block_titles.length" class="flow-block-card__order">
                            <span
                                v-for="(title, titleIndex) in block.block_titles"
                                :key="`${title}-${titleIndex}`"
                                class="scene-chip"
                            >
                                <span class="scene-chip__idx">{{ titleIndex + 1 }}</span>
                                <span>{{ title }}</span>
                                <el-button
                                    link
                                    size="small"
                                    :disabled="titleIndex === 0"
                                    @click="moveBlockTitle(block, titleIndex, -1)"
                                >
                                    ←
                                </el-button>
                                <el-button
                                    link
                                    size="small"
                                    :disabled="titleIndex === block.block_titles.length - 1"
                                    @click="moveBlockTitle(block, titleIndex, 1)"
                                >
                                    →
                                </el-button>
                            </span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup lang="ts">
import type {
    WeddingActCode,
    WeddingCeremonyBlockTplDto,
    WeddingMusicCue,
    WeddingMusicTrackDto
} from '@shared/contracts'
import { WEDDING_ACT_LABEL } from '@shared/contracts'

export interface FlowSchemaAudioBlock {
    track_id: number
    block_titles: string[]
    cue_sec: number
    cue_button_label: string
}

export interface FlowSchemaAct {
    act_code: WeddingActCode
    act_title: string
    audio_blocks: FlowSchemaAudioBlock[]
}

const props = defineProps<{
    modelValue: FlowSchemaAct[]
    tracks: WeddingMusicTrackDto[]
    blocks: WeddingCeremonyBlockTplDto[]
}>()

const emit = defineEmits<{
    (event: 'audition', track: WeddingMusicTrackDto, sec: number, label: string): void
}>()

const actLabel = (code: string) =>
    (WEDDING_ACT_LABEL as Record<string, string>)[code] || code

const actSceneCount = (act: FlowSchemaAct) =>
    act.audio_blocks.reduce((sum, blk) => sum + (blk.block_titles?.length || 0), 0)

const findTrack = (trackId: number) =>
    props.tracks.find((item) => item.id === trackId)

const trackCues = (trackId: number): WeddingMusicCue[] =>
    findTrack(trackId)?.default_cues || []

const formatSec = (sec: number) => {
    const safe = Math.max(0, Math.floor(Number(sec) || 0))
    return `${String(Math.floor(safe / 60)).padStart(2, '0')}:${String(safe % 60).padStart(2, '0')}`
}

const addBlock = (act: FlowSchemaAct) => {
    act.audio_blocks.push({
        track_id: 0,
        block_titles: [],
        cue_sec: 0,
        cue_button_label: ''
    })
}

const moveBlock = (act: FlowSchemaAct, index: number, delta: number) => {
    const target = index + delta
    if (target < 0 || target >= act.audio_blocks.length) return
    const next = [...act.audio_blocks]
    ;[next[index], next[target]] = [next[target], next[index]]
    act.audio_blocks = next
}

const moveBlockTitle = (block: FlowSchemaAudioBlock, index: number, delta: number) => {
    const target = index + delta
    if (target < 0 || target >= block.block_titles.length) return
    const next = [...block.block_titles]
    ;[next[index], next[target]] = [next[target], next[index]]
    block.block_titles = next
}

const onTrackChange = (block: FlowSchemaAudioBlock, trackId: number) => {
    const cues = trackCues(trackId)
    if (cues.length && !block.cue_sec && !block.cue_button_label) {
        block.cue_sec = Number(cues[0].sec) || 0
        block.cue_button_label = cues[0].label || ''
    }
}

const pickPresetCue = (block: FlowSchemaAudioBlock, cue: WeddingMusicCue) => {
    block.cue_sec = Number(cue.sec) || 0
    block.cue_button_label = cue.label || ''
    const track = findTrack(block.track_id)
    if (track) {
        emit('audition', track, block.cue_sec, block.cue_button_label)
    }
}

const auditionBlock = (block: FlowSchemaAudioBlock) => {
    const track = findTrack(block.track_id)
    if (!track) return
    emit('audition', track, block.cue_sec || 0, block.cue_button_label || '')
}
</script>

<style scoped lang="scss">
.flow-builder {
    display: flex;
    flex-direction: column;
    gap: 12px;
}

.flow-act-card {
    padding: 12px 14px;
    background: var(--el-fill-color-blank);
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 10px;
}

.flow-act-card__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 10px;
    flex-wrap: wrap;
}

.flow-act-card__left {
    display: flex;
    align-items: center;
    gap: 8px;
    flex: 1;
    min-width: 240px;
}

.flow-act-card__badge {
    font-size: 12px;
    font-weight: 600;
    color: var(--el-color-primary);
    white-space: nowrap;
}

.flow-act-card__title-input {
    max-width: 240px;
}

.flow-act-card__right {
    display: flex;
    align-items: center;
    gap: 10px;
}

.flow-act-card__stat {
    font-size: 12px;
    color: var(--el-text-color-secondary);
    font-variant-numeric: tabular-nums;
}

.flow-act-card__empty {
    padding: 12px;
    font-size: 12px;
    color: var(--el-text-color-placeholder);
    text-align: center;
    background: var(--el-fill-color-lighter);
    border-radius: 8px;
}

.flow-act-card__blocks {
    display: flex;
    flex-direction: column;
    gap: 10px;
}

.flow-block-card {
    padding: 10px 12px;
    background: var(--el-fill-color-lighter);
    border: 1px solid var(--el-border-color-extra-light);
    border-radius: 8px;
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.flow-block-card__row {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}

.flow-block-card__num {
    font-size: 11px;
    font-weight: 600;
    color: var(--el-text-color-secondary);
    font-variant-numeric: tabular-nums;
    width: 22px;
}

.flow-block-card__track {
    width: 210px;
}

.flow-block-card__sec {
    width: 96px;
}

.flow-block-card__cue-label {
    flex: 1;
    min-width: 140px;
}

.flow-block-card__ops {
    display: flex;
    align-items: center;
    gap: 2px;
}

.flow-block-card__cues {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
    padding-left: 30px;
}

.flow-block-card__cue-hint {
    font-size: 11px;
    color: var(--el-text-color-secondary);
}

.cue-pill {
    padding: 2px 8px;
    font-size: 11px;
    font-variant-numeric: tabular-nums;
    color: var(--el-color-primary);
    background: var(--el-color-primary-light-9);
    border: 1px solid var(--el-color-primary-light-7);
    border-radius: 999px;
    cursor: pointer;
    transition: all 0.15s;

    &:hover,
    &.is-active {
        color: #fff;
        background: var(--el-color-primary);
        border-color: var(--el-color-primary);
    }
}

.flow-block-card__scenes {
    padding-left: 30px;
    display: flex;
    flex-direction: column;
    gap: 6px;
}

.flow-block-card__blocks-select {
    width: 100%;
}

.flow-block-card__order {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}

.scene-chip {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 2px 8px;
    font-size: 12px;
    background: var(--el-bg-color);
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 999px;
}

.scene-chip__idx {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 16px;
    height: 16px;
    font-size: 10px;
    font-weight: 600;
    color: var(--el-color-primary);
    background: var(--el-color-primary-light-9);
    border-radius: 50%;
}
</style>
