<template>
    <div
        class="sc-card"
        :class="{
            'is-open': expanded,
            'is-comment': Boolean(scene.couple_comment),
            'is-confirmed': scene.confirm_status === 'locked'
        }"
    >
        <!-- 折叠摘要头：一行看清序号、标题、Cue 点、新人状态与督导指令摘要 -->
        <div class="sc-card__head" @click="emit('toggle')">
            <span class="sc-card__no">{{ padNo(scene.scene_no) }}</span>

            <span class="sc-card__title">
                {{ scene.title || '未命名环节' }}
            </span>

            <span class="sc-card__cue">
                {{ formatSec(scene.cue_sec) }}
                <template v-if="scene.cue_button_label"> · {{ scene.cue_button_label }}</template>
            </span>

            <el-tag
                v-if="scene.couple_comment"
                size="small"
                type="danger"
                effect="light"
            >
                有批注
            </el-tag>
            <el-tag
                v-else-if="scene.confirm_status !== 'pending'"
                size="small"
                :type="scene.confirm_status === 'locked' ? 'success' : 'warning'"
                effect="plain"
            >
                {{ confirmLabel(scene.confirm_status) }}
            </el-tag>

            <span v-if="directorSummary" class="sc-card__dir">{{ directorSummary }}</span>

            <div class="sc-card__ops" @click.stop>
                <el-button link size="small" :disabled="index === 0" @click="emit('move', -1)">
                    ↑
                </el-button>
                <el-button link size="small" :disabled="index === total - 1" @click="emit('move', 1)">
                    ↓
                </el-button>
                <el-button link size="small" type="primary" @click="emit('toggle')">
                    {{ expanded ? '收起' : '编辑' }}
                </el-button>
                <el-button link size="small" type="danger" @click="emit('remove')">
                    删
                </el-button>
            </div>
        </div>

        <!-- 新人批注醒目横条（折叠态也可见，绝不漏处理） -->
        <div v-if="scene.couple_comment" class="sc-card__comment">
            <span>新人批注：{{ scene.couple_comment }}</span>
        </div>

        <!-- 展开态结构化编辑面板 -->
        <div v-if="expanded" class="sc-card__body">
            <div class="sc-row">
                <el-input
                    v-model="scene.title"
                    size="small"
                    class="sc-row__title"
                    placeholder="环节标题（如 父亲交接）"
                />
                <el-input-number
                    v-model="scene.cue_sec"
                    :min="0"
                    :controls="false"
                    size="small"
                    class="sc-row__sec"
                    placeholder="Cue 秒"
                />
                <el-input
                    v-model="scene.cue_button_label"
                    size="small"
                    class="sc-row__cue-label"
                    placeholder="Cue 芯片文案（如 父亲托付）"
                />
            </div>

            <!-- 一键引用主曲预设 Cue 点 -->
            <div v-if="trackCues.length" class="preset-cues">
                <span class="preset-cues__label">曲目预设 Cue：</span>
                <button
                    v-for="(cue, idx) in trackCues"
                    :key="`${cue.sec}-${idx}`"
                    type="button"
                    class="preset-chip"
                    :class="{ 'is-active': Number(scene.cue_sec) === Number(cue.sec) }"
                    @click="applyPresetCue(cue)"
                >
                    {{ formatSec(cue.sec) }} {{ cue.label || '片段' }}
                </button>
            </div>

            <el-input
                v-model="scene.action_prompt"
                type="textarea"
                :rows="2"
                size="small"
                placeholder="动作与走位提示（如 伴娘整理裙摆，追光切至大门）"
            />

            <div class="mc-box">
                <div class="mc-box__head">
                    <span class="mc-box__label">主持设计文案</span>
                    <div class="mc-box__vars">
                        <button
                            v-for="v in templateVariables"
                            :key="v"
                            type="button"
                            class="var-chip"
                            @click="scene.mc_design = `${scene.mc_design || ''}${v}`"
                        >
                            +{{ v.replace(/[{}]/g, '') }}
                        </button>
                    </div>
                </div>
                <el-input
                    v-model="scene.mc_design"
                    type="textarea"
                    :rows="3"
                    size="small"
                    placeholder="主持词设计，点击上方芯片插入变量"
                />
            </div>

            <div class="dir-grid">
                <el-input
                    v-model="scene.director_cue.standby_tip"
                    size="small"
                    placeholder="催场 / 候场指令"
                />
                <el-input
                    v-model="scene.director_cue.light_tip"
                    size="small"
                    placeholder="追光 / 灯光指令"
                />
                <el-input
                    v-model="scene.director_cue.mic_tip"
                    size="small"
                    placeholder="麦位指令"
                />
                <el-select
                    v-model="scene.director_cue.prop_tags"
                    size="small"
                    multiple
                    filterable
                    allow-create
                    default-first-option
                    placeholder="道具标签（回车新增）"
                />
            </div>

            <div class="mood-row">
                <span class="mood-row__label">情绪底图</span>
                <material-picker v-model="scene.mood_image_url" :limit="1" />
            </div>
        </div>
    </div>
</template>

<script setup lang="ts">
import type { WeddingMusicCue, WeddingProgramSceneItem } from '@shared/contracts'
import { computed } from 'vue'

const props = defineProps<{
    scene: WeddingProgramSceneItem
    index: number
    total: number
    expanded: boolean
    trackCues: WeddingMusicCue[]
    templateVariables: string[]
}>()

const emit = defineEmits<{
    (e: 'toggle'): void
    (e: 'move', delta: number): void
    (e: 'remove'): void
}>()

const CONFIRM_LABEL: Record<string, string> = {
    pending: '待确认',
    locked: '已满意',
    swapped: '已换曲',
    comment: '有批注'
}

const directorSummary = computed(() => {
    const c = props.scene.director_cue
    if (!c) return ''
    const parts = [c.standby_tip, c.light_tip, c.mic_tip, ...(c.prop_tags || [])].filter(Boolean)
    return parts.slice(0, 2).join(' · ')
})

function padNo(n: number) {
    return String(Math.max(0, Math.floor(Number(n) || 0))).padStart(2, '0')
}

function formatSec(sec: number) {
    const safe = Math.max(0, Math.floor(Number(sec) || 0))
    const m = Math.floor(safe / 60)
    const s = safe % 60
    return `${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`
}

function confirmLabel(status: string) {
    return CONFIRM_LABEL[status] || status
}

function applyPresetCue(cue: WeddingMusicCue) {
    props.scene.cue_sec = Math.max(0, Number(cue.sec) || 0)
    if (cue.label) props.scene.cue_button_label = cue.label
    if (cue.action_tip && !props.scene.action_prompt) {
        props.scene.action_prompt = cue.action_tip
    }
}
</script>

<style scoped lang="scss">
.sc-card {
    border-radius: 10px;
    border: 1px solid #e6ebf2;
    background: #ffffff;
    overflow: hidden;
    transition: border-color 0.15s ease, box-shadow 0.15s ease;

    &.is-open {
        border-color: #c6a15b;
        box-shadow: 0 4px 16px rgba(198, 161, 91, 0.12);
    }

    &.is-comment {
        border-color: #f59e0b;
    }
}

.sc-card__head {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 9px 12px;
    cursor: pointer;
    user-select: none;
    background: #fafbfc;

    &:hover {
        background: #f5f7fa;
    }
}

.sc-card__no {
    width: 26px;
    height: 22px;
    border-radius: 6px;
    background: rgba(198, 161, 91, 0.16);
    color: #8a6424;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
    font-size: 12px;
    font-weight: 600;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}

.sc-card__title {
    font-size: 13px;
    font-weight: 600;
    color: #1f2937;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    max-width: 180px;
}

.sc-card__cue {
    padding: 2px 8px;
    border-radius: 999px;
    background: #f3ede1;
    color: #8a6424;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
    font-size: 11px;
    flex-shrink: 0;
}

.sc-card__dir {
    flex: 1;
    min-width: 0;
    font-size: 11px;
    color: #667085;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.sc-card__ops {
    margin-left: auto;
    display: inline-flex;
    align-items: center;
    gap: 2px;
    flex-shrink: 0;
}

.sc-card__comment {
    padding: 6px 12px;
    background: #fffbeb;
    border-top: 1px solid #fde68a;
    color: #b45309;
    font-size: 12px;
}

.sc-card__body {
    padding: 12px;
    border-top: 1px solid #eef2f6;
    display: flex;
    flex-direction: column;
    gap: 10px;
}

.sc-row {
    display: grid;
    grid-template-columns: 1fr 90px 1fr;
    gap: 8px;
}

.preset-cues {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px;
}

.preset-cues__label {
    font-size: 11px;
    color: #667085;
}

.preset-chip {
    padding: 3px 9px;
    border-radius: 999px;
    border: 1px solid rgba(198, 161, 91, 0.38);
    background: #faf6ee;
    color: #8a6424;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 11px;
    cursor: pointer;

    &.is-active,
    &:hover {
        background: #c6a15b;
        color: #181410;
        border-color: #c6a15b;
    }
}

.mc-box {
    display: flex;
    flex-direction: column;
    gap: 6px;
}

.mc-box__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    flex-wrap: wrap;
}

.mc-box__label {
    font-size: 12px;
    font-weight: 500;
    color: #475467;
}

.mc-box__vars {
    display: flex;
    flex-wrap: wrap;
    gap: 4px;
}

.var-chip {
    padding: 2px 7px;
    border-radius: 6px;
    border: 1px solid #e2e8f0;
    background: #f8fafc;
    color: #475467;
    font-size: 11px;
    cursor: pointer;

    &:hover {
        border-color: #c6a15b;
        color: #8a6424;
    }
}

.dir-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 8px;
}

.mood-row {
    display: flex;
    align-items: center;
    gap: 10px;
}

.mood-row__label {
    font-size: 12px;
    color: #667085;
}
</style>
