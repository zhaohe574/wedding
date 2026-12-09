<template>
    <el-dialog
        v-model="visible"
        class="ceremony-print-dialog"
        width="1040px"
        top="4vh"
        append-to-body
        destroy-on-close
    >
        <template #header>
            <div class="dialog-head print-hide">
                <span class="dialog-head__title">仪式流程单</span>
                <el-button type="primary" size="small" @click="handlePrint">
                    打印 / 导出 PDF
                </el-button>
            </div>
        </template>

        <div class="ceremony-print-sheet">
            <header class="sheet-head">
                <div class="sheet-head__eyebrow">
                    WEDDING CEREMONY FLOW
                </div>
                <div class="sheet-head__names">
                    <div class="sheet-name">
                        <span class="sheet-name__role">新郎</span>
                        <span class="sheet-name__main">{{ workspace?.groom_name || '—' }}</span>
                        <span v-if="workspace?.groom_pinyin" class="sheet-name__pinyin">
                            {{ workspace.groom_pinyin }}
                        </span>
                    </div>
                    <span class="sheet-head__amp">&amp;</span>
                    <div class="sheet-name">
                        <span class="sheet-name__role">新娘</span>
                        <span class="sheet-name__main">{{ workspace?.bride_name || '—' }}</span>
                        <span v-if="workspace?.bride_pinyin" class="sheet-name__pinyin">
                            {{ workspace.bride_pinyin }}
                        </span>
                    </div>
                </div>
                <div class="sheet-head__meta">
                    <span>{{ orderSummary?.service_date || '婚期待定' }}</span>
                    <span class="sheet-head__dot">·</span>
                    <span>{{ orderSummary?.service_address || '酒店地址待定' }}</span>
                    <span class="sheet-head__dot">·</span>
                    <span>方案 V{{ program?.version_no || 0 }}</span>
                    <span class="sheet-head__dot">·</span>
                    <span>{{ ceremonyStatusText }}</span>
                    <template v-if="workspace?.confirmed_by_name">
                        <span class="sheet-head__dot">·</span>
                        <span>确认人 {{ workspace.confirmed_by_name }}</span>
                    </template>
                </div>
            </header>

            <section v-if="tabooAlerts.length" class="sheet-taboo">
                <div class="sheet-taboo__title">避讳红线 · 全程禁提</div>
                <ul class="sheet-taboo__list">
                    <li v-for="(item, index) in tabooAlerts" :key="index">
                        <strong>{{ item.title }}</strong>
                        <span>{{ item.content }}</span>
                    </li>
                </ul>
            </section>

            <section v-if="vipTitles.length" class="sheet-vip">
                <span class="sheet-vip__label">VIP 头衔</span>
                <span v-for="(item, index) in vipTitles" :key="index" class="sheet-vip__item">
                    {{ item.name }}<template v-if="item.pinyin">（{{ item.pinyin }}）</template>
                    {{ item.title }}<template v-if="item.note"> · {{ item.note }}</template>
                </span>
            </section>

            <section class="sheet-program">
                <div class="sheet-program__title">
                    {{ program?.title || '仪式流程' }}
                </div>
                <table class="sheet-table">
                    <thead>
                        <tr>
                            <th class="col-no">序号</th>
                            <th class="col-scene">环节与动作提示</th>
                            <th class="col-music">配乐与 Cue 秒</th>
                            <th class="col-mc">主持文案设计</th>
                            <th class="col-director">督导声光电 / 道具</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template v-for="act in printableActs" :key="act.act_code">
                            <tr class="act-row">
                                <td :colspan="5">
                                    {{ actLabel(act.act_code) }}
                                    <span v-if="act.act_title">· {{ act.act_title }}</span>
                                </td>
                            </tr>
                            <template
                                v-for="(block, blockIndex) in act.audio_blocks"
                                :key="`${act.act_code}-${blockIndex}`"
                            >
                                <tr
                                    v-for="scene in block.scenes"
                                    :key="scene.scene_no"
                                    class="scene-row"
                                >
                                    <td class="col-no">{{ scene.scene_no }}</td>
                                    <td class="col-scene">
                                        <div class="scene-title">{{ scene.title || '—' }}</div>
                                        <div v-if="scene.action_prompt" class="scene-sub">
                                            {{ scene.action_prompt }}
                                        </div>
                                    </td>
                                    <td class="col-music">
                                        <div class="music-title">{{ block.track_title || '未绑定曲目' }}</div>
                                        <div v-if="scene.cue_button_label || scene.cue_sec" class="music-cue">
                                            {{ formatSec(scene.cue_sec) }}
                                            {{ scene.cue_button_label }}
                                        </div>
                                    </td>
                                    <td class="col-mc">{{ scene.mc_design || '—' }}</td>
                                    <td class="col-director">{{ directorText(scene.director_cue) }}</td>
                                </tr>
                            </template>
                        </template>
                        <tr v-if="!printableActs.length">
                            <td :colspan="5" class="empty-row">尚未编排仪式流程</td>
                        </tr>
                    </tbody>
                </table>
            </section>

            <footer class="sheet-foot">
                <span>
                    共 {{ program?.summary?.act_count || printableActs.length }} 幕 ·
                    {{ program?.summary?.scene_count || sceneCount }} 个环节 ·
                    预估 {{ program?.summary?.est_minutes || 0 }} 分钟
                </span>
                <span>订单 {{ orderSummary?.order_sn || '—' }}</span>
            </footer>
        </div>
    </el-dialog>
</template>

<script setup lang="ts">
import {
    WEDDING_ACT_LABEL,
    WEDDING_CEREMONY_STATUS_LABEL
} from '@shared/contracts'
import type {
    WeddingCeremonyProgramDto,
    WeddingCeremonyStatus,
    WeddingDirectorCue,
    WeddingProgramActItem,
    WeddingWorkspaceDto
} from '@shared/contracts'
import { computed } from 'vue'

const props = defineProps<{
    modelValue: boolean
    workspace: WeddingWorkspaceDto | null
    orderSummary: Record<string, any> | null
    program: WeddingCeremonyProgramDto | null
    acts: WeddingProgramActItem[]
}>()

const emit = defineEmits<{ (event: 'update:modelValue', value: boolean): void }>()

const visible = computed({
    get: () => props.modelValue,
    set: (value: boolean) => emit('update:modelValue', value)
})

const printableActs = computed(() => props.acts || [])

const tabooAlerts = computed(() => props.workspace?.taboo_alerts || [])

const vipTitles = computed(() => props.workspace?.vip_titles || [])

const ceremonyStatusText = computed(
    () =>
        WEDDING_CEREMONY_STATUS_LABEL[
            String(props.workspace?.ceremony_status || 'draft') as WeddingCeremonyStatus
        ] || '草稿'
)

const sceneCount = computed(() =>
    printableActs.value.reduce(
        (total, act) =>
            total +
            act.audio_blocks.reduce((sum, block) => sum + (block.scenes?.length || 0), 0),
        0
    )
)

const formatSec = (sec: number) => {
    const safe = Math.max(0, Math.floor(Number(sec) || 0))
    return `${String(Math.floor(safe / 60)).padStart(2, '0')}:${String(safe % 60).padStart(2, '0')}`
}

const actLabel = (code: string) => (WEDDING_ACT_LABEL as Record<string, string>)[code] || code

const directorText = (cue: WeddingDirectorCue | undefined) => {
    if (!cue) return '—'
    const tips = [
        cue.standby_tip ? `候场：${cue.standby_tip}` : '',
        cue.light_tip ? `灯光：${cue.light_tip}` : '',
        cue.mic_tip ? `麦克风：${cue.mic_tip}` : '',
        cue.prop_tags?.length ? `道具：${cue.prop_tags.join('、')}` : ''
    ].filter(Boolean)
    return tips.length ? tips.join('；') : '—'
}

const handlePrint = () => {
    window.print()
}
</script>

<style scoped lang="scss">
.dialog-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.dialog-head__title {
    font-size: 15px;
    font-weight: 600;
    color: var(--el-text-color-primary);
}

.ceremony-print-sheet {
    padding: 34px 38px 26px;
    font-family: 'Songti SC', 'STSong', 'Noto Serif SC', serif;
    color: #2b2622;
    background: #fdfbf6;
    border: 1px solid #e8e0d0;
    box-shadow: 0 12px 36px rgba(43, 38, 34, 0.12);
    -webkit-print-color-adjust: exact;
    print-color-adjust: exact;
}

.sheet-head {
    padding-bottom: 14px;
    text-align: center;
    border-bottom: 2px solid #b9975a;
}

.sheet-head__eyebrow {
    font-family: Georgia, 'Times New Roman', serif;
    font-size: 10px;
    letter-spacing: 0.42em;
    color: #a98b55;
}

.sheet-head__names {
    display: flex;
    gap: 18px;
    align-items: baseline;
    justify-content: center;
    margin: 10px 0 8px;
}

.sheet-name {
    display: flex;
    gap: 10px;
    align-items: baseline;
}

.sheet-name__role {
    font-size: 12px;
    letter-spacing: 0.2em;
    color: #8c7a5c;
}

.sheet-name__main {
    font-size: 30px;
    font-weight: 600;
    letter-spacing: 0.14em;
}

.sheet-name__pinyin {
    font-family: Georgia, serif;
    font-size: 12px;
    font-style: italic;
    color: #8c7a5c;
}

.sheet-head__amp {
    font-family: Georgia, serif;
    font-size: 22px;
    color: #b9975a;
}

.sheet-head__meta {
    font-size: 12px;
    letter-spacing: 0.06em;
    color: #5c5142;
}

.sheet-head__dot {
    margin: 0 6px;
    color: #b9975a;
}

.sheet-taboo {
    margin-top: 14px;
    padding: 10px 14px;
    background: #fbeceb;
    border: 1px solid #d96b63;
    border-left: 4px solid #c0392b;
}

.sheet-taboo__title {
    margin-bottom: 4px;
    font-size: 13px;
    font-weight: 700;
    letter-spacing: 0.14em;
    color: #a3251b;
}

.sheet-taboo__list {
    padding-left: 16px;
    margin: 0;
    font-size: 12px;
    line-height: 1.7;
    color: #7d2a22;
}

.sheet-taboo__list strong {
    margin-right: 6px;
}

.sheet-vip {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    align-items: baseline;
    padding: 8px 14px;
    margin-top: 10px;
    font-size: 12px;
    background: #f6f0e3;
    border: 1px solid #e2d5ba;
}

.sheet-vip__label {
    font-weight: 700;
    letter-spacing: 0.14em;
    color: #8c6f3c;
}

.sheet-vip__item {
    color: #4c4233;
}

.sheet-program {
    margin-top: 16px;
}

.sheet-program__title {
    margin-bottom: 8px;
    font-size: 16px;
    font-weight: 600;
    letter-spacing: 0.22em;
    text-align: center;
}

.sheet-table {
    width: 100%;
    font-size: 11px;
    line-height: 1.6;
    border-collapse: collapse;
    table-layout: fixed;
}

.sheet-table th {
    padding: 6px 6px;
    font-size: 10px;
    font-weight: 600;
    letter-spacing: 0.12em;
    color: #fdfbf6;
    background: #4b4034;
    border: 1px solid #4b4034;
}

.sheet-table td {
    padding: 6px 6px;
    vertical-align: top;
    border: 1px solid #d9cebb;
    word-break: break-word;
}

.col-no {
    width: 34px;
    text-align: center;
}

.col-scene {
    width: 22%;
}

.col-music {
    width: 18%;
}

.col-mc {
    width: 34%;
}

.col-director {
    width: 22%;
}

.act-row td {
    font-size: 12px;
    font-weight: 700;
    letter-spacing: 0.16em;
    color: #5c4a2f;
    background: #efe7d6;
}

.scene-row:nth-child(even) td {
    background: #fcf9f2;
}

.scene-title {
    font-size: 12px;
    font-weight: 600;
}

.scene-sub {
    font-size: 10px;
    color: #6a5f4f;
}

.music-title {
    font-size: 11px;
}

.music-cue {
    font-family: ui-monospace, 'Courier New', monospace;
    font-size: 10px;
    color: #8c6f3c;
}

.empty-row {
    padding: 24px;
    color: #8c7a5c;
    text-align: center;
}

.sheet-foot {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding-top: 10px;
    margin-top: 14px;
    font-size: 10px;
    letter-spacing: 0.08em;
    color: #8c7a5c;
    border-top: 1px solid #d9cebb;
}
</style>

<style lang="scss">
@media print {
    @page {
        size: A4 portrait;
        margin: 12mm;
    }

    html,
    body {
        height: auto !important;
        overflow: visible !important;
        background: #fff !important;
    }

    body * {
        visibility: hidden !important;
    }

    .ceremony-print-sheet,
    .ceremony-print-sheet * {
        visibility: visible !important;
    }

    .el-overlay,
    .el-overlay-dialog {
        position: absolute !important;
        height: auto !important;
        overflow: visible !important;
        background: transparent !important;
    }

    .ceremony-print-dialog {
        position: static !important;
        width: auto !important;
        margin: 0 !important;
        box-shadow: none !important;
    }

    .ceremony-print-dialog .el-dialog__header,
    .ceremony-print-dialog .el-dialog__footer {
        display: none !important;
    }

    .ceremony-print-dialog .el-dialog__body {
        padding: 0 !important;
    }

    .ceremony-print-sheet {
        position: absolute !important;
        top: 0 !important;
        left: 0 !important;
        width: 186mm !important;
        padding: 0 !important;
        margin: 0 !important;
        background: #fff !important;
        border: none !important;
        border-radius: 0 !important;
        box-shadow: none !important;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }

    .print-hide {
        display: none !important;
    }

    .sheet-table thead {
        display: table-header-group;
    }

    .sheet-table tr,
    .sheet-taboo {
        page-break-inside: avoid;
    }
}
</style>
