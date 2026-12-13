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
                <div class="dialog-head__left">
                    <span class="dialog-head__title">婚礼执行三合一打印单</span>
                    <div class="dialog-head__checks">
                        <el-checkbox v-model="showProgram" size="small">
                            仪式流程与声光电 ({{ sceneCount }})
                        </el-checkbox>
                        <el-checkbox v-model="showTimeline" size="small">
                            全天执行时间轴 ({{ printableTimeline.length }})
                        </el-checkbox>
                        <el-checkbox v-model="showProps" size="small">
                            贵重道具点收归还签字表 ({{ printableProps.length }})
                        </el-checkbox>
                    </div>
                </div>
                <el-button
                    type="primary"
                    size="small"
                    :disabled="!showProgram && !showTimeline && !showProps"
                    @click="handlePrint"
                >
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

            <section v-if="showProgram" class="sheet-program">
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

            <section v-if="showTimeline" class="sheet-section">
                <div class="sheet-program__title">全天执行时间轴</div>
                <table class="sheet-table sheet-table--timeline">
                    <thead>
                        <tr>
                            <th class="col-time">执行时间</th>
                            <th class="col-tl-title">环节与地点</th>
                            <th class="col-roles">执行角色</th>
                            <th class="col-contact">对接联系人</th>
                            <th class="col-check">完成打钩</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template v-for="(node, index) in printableTimeline" :key="node.id || index">
                            <tr v-if="showDayHeader(index)" class="day-row">
                                <td :colspan="5">{{ timelineDayLabel(node) }}</td>
                            </tr>
                            <tr class="scene-row">
                                <td class="col-time">
                                    <div class="time-main">{{ node.effective_time || node.base_time || '—' }}</div>
                                    <div v-if="hasMultiDayTimeline" class="time-day">
                                        {{ formatWeddingDayShort(node.day_offset) }}
                                    </div>
                                    <div v-if="node.delay_offset_min" class="time-delay">
                                        {{ node.delay_offset_min > 0 ? `+${node.delay_offset_min}` : node.delay_offset_min }}分
                                    </div>
                                </td>
                                <td class="col-tl-title">
                                    <div class="scene-title">
                                        {{ node.title || '—' }}
                                        <span v-if="partySideLabel(node.party_side)" class="side-badge">
                                            {{ partySideLabel(node.party_side) }}
                                        </span>
                                    </div>
                                    <div v-if="node.location_name || node.address" class="scene-sub">
                                        {{ [node.location_name, node.address].filter(Boolean).join(' · ') }}
                                    </div>
                                </td>
                                <td class="col-roles">{{ formatTimelineRoles(node.visible_roles) }}</td>
                                <td class="col-contact">{{ formatContacts(node.contacts) }}</td>
                                <td class="col-check">
                                    <span class="check-box">{{ node.is_done ? '☑' : '☐' }}</span>
                                </td>
                            </tr>
                        </template>
                        <tr v-if="!printableTimeline.length">
                            <td :colspan="5" class="empty-row">尚未配置全天执行时间轴</td>
                        </tr>
                    </tbody>
                </table>
            </section>

            <section v-if="showProps" class="sheet-section">
                <div class="sheet-program__title">贵重道具点收与归还签字表</div>
                <table class="sheet-table sheet-table--props">
                    <thead>
                        <tr>
                            <th class="col-prop-name">贵重道具名称</th>
                            <th class="col-prop-qty">数量 / 来源</th>
                            <th class="col-prop-keeper">保管人及电话</th>
                            <th class="col-prop-status">当前状态</th>
                            <th class="col-prop-sign">督导点收签字 / 时间</th>
                            <th class="col-prop-sign">宴后归还签字 / 时间</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="prop in printableProps"
                            :key="prop.id"
                            class="scene-row"
                        >
                            <td class="col-prop-name">
                                <div class="scene-title">{{ prop.item_name || '—' }}</div>
                                <div v-if="prop.remark" class="scene-sub">{{ prop.remark }}</div>
                            </td>
                            <td class="col-prop-qty">
                                <div>{{ prop.quantity_text || '1份' }} · {{ sourcePartyLabel(prop.source_party) }}</div>
                                <div
                                    v-if="ownerSideLabel(prop.owner_side) || bringStageLabel(prop.bring_stage)"
                                    class="prop-flags"
                                >
                                    <span v-if="ownerSideLabel(prop.owner_side)" class="side-badge">
                                        {{ ownerSideLabel(prop.owner_side) }}
                                    </span>
                                    <span v-if="bringStageLabel(prop.bring_stage)" class="side-badge">
                                        {{ bringStageLabel(prop.bring_stage) }}
                                    </span>
                                </div>
                            </td>
                            <td class="col-prop-keeper">
                                {{ prop.keeper_name || '待指定' }}
                                <div v-if="prop.keeper_mobile" class="scene-sub">
                                    {{ prop.keeper_mobile }}
                                </div>
                            </td>
                            <td class="col-prop-status">
                                {{ handoverLabel(prop.handover_status) }}
                            </td>
                            <td class="col-prop-sign">
                                <div class="sign-line" />
                            </td>
                            <td class="col-prop-sign">
                                <div class="sign-line">
                                    <span v-if="prop.returned_to_name" class="scene-sub">
                                        {{ prop.returned_to_name }}
                                    </span>
                                </div>
                            </td>
                        </tr>
                        <tr v-if="!printableProps.length">
                            <td :colspan="6" class="empty-row">当前暂无标记为贵重道具的物资</td>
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
    WEDDING_CEREMONY_STATUS_LABEL,
    WEDDING_CREW_ROLE_LABEL,
    WEDDING_KIN_ROLE_LABEL,
    WEDDING_PROP_HANDOVER_LABEL
} from '@shared/contracts'
import type {
    WeddingCeremonyProgramDto,
    WeddingCeremonyStatus,
    WeddingDayTimelineNodeDto,
    WeddingDirectorCue,
    WeddingMaterialPropDto,
    WeddingProgramActItem,
    WeddingWorkspaceDto
} from '@shared/contracts'
import {
    WEDDING_BRING_STAGE_LABEL,
    WEDDING_OWNER_SIDE_LABEL,
    WEDDING_PARTY_SIDE_LABEL,
    formatWeddingDayLabel,
    formatWeddingDayShort
} from '@shared/utils/wedding-day'
import { computed, ref } from 'vue'

const props = defineProps<{
    modelValue: boolean
    workspace: WeddingWorkspaceDto | null
    orderSummary: Record<string, any> | null
    program: WeddingCeremonyProgramDto | null
    acts: WeddingProgramActItem[]
    timelineNodes?: WeddingDayTimelineNodeDto[]
    criticalProps?: WeddingMaterialPropDto[]
}>()

const emit = defineEmits<{ (event: 'update:modelValue', value: boolean): void }>()

const showProgram = ref(true)
const showTimeline = ref(true)
const showProps = ref(true)

const visible = computed({
    get: () => props.modelValue,
    set: (value: boolean) => emit('update:modelValue', value)
})

const printableActs = computed(() => props.acts || [])
const printableTimeline = computed(() =>
    [...(props.timelineNodes || [])].sort((a, b) => {
        const dayA = Number(a.day_offset) || 0
        const dayB = Number(b.day_offset) || 0
        if (dayA !== dayB) return dayA - dayB
        return String(a.effective_time || a.base_time || '').localeCompare(
            String(b.effective_time || b.base_time || '')
        )
    })
)
const printableProps = computed(() => props.criticalProps || [])

const hasMultiDayTimeline = computed(
    () => new Set(printableTimeline.value.map((node) => Number(node.day_offset) || 0)).size > 1
)

const showDayHeader = (index: number) => {
    if (!hasMultiDayTimeline.value) return false
    const current = Number(printableTimeline.value[index]?.day_offset) || 0
    if (index === 0) return true
    const previous = Number(printableTimeline.value[index - 1]?.day_offset) || 0
    return current !== previous
}

const timelineDayLabel = (node: WeddingDayTimelineNodeDto) =>
    formatWeddingDayLabel(String(props.orderSummary?.service_date || ''), Number(node.day_offset) || 0)

const partySideLabel = (side?: string) => {
    if (side === 'groom' || side === 'bride') return WEDDING_PARTY_SIDE_LABEL[side]
    return ''
}

const ownerSideLabel = (side?: string) => {
    if (side === 'groom' || side === 'bride') return WEDDING_OWNER_SIDE_LABEL[side]
    return ''
}

const bringStageLabel = (stage?: string) =>
    stage === 'pre_hotel' ? WEDDING_BRING_STAGE_LABEL.pre_hotel : ''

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

const ROLE_LABELS: Record<string, string> = {
    ...WEDDING_CREW_ROLE_LABEL,
    ...WEDDING_KIN_ROLE_LABEL
}

const formatTimelineRoles = (roles: string[] | undefined) => {
    if (!roles?.length) return '全员'
    return roles.map((r) => ROLE_LABELS[r] || r).join(' / ')
}

const formatContacts = (
    contacts: Array<{ name: string; mobile?: string }> | undefined
) => {
    if (!contacts?.length) return '—'
    return contacts
        .map((c) => [c.name, c.mobile].filter(Boolean).join(' '))
        .filter(Boolean)
        .join('；')
}

const sourcePartyLabel = (party: string) => {
    if (party === 'couple') return '新人自备'
    if (party === 'hotel') return '酒店提供'
    return '团队携带'
}

const handoverLabel = (status: string) =>
    (WEDDING_PROP_HANDOVER_LABEL as Record<string, string>)[status] || status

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
    gap: 16px;
    flex-wrap: wrap;
}

.dialog-head__left {
    display: flex;
    align-items: center;
    gap: 16px;
    flex-wrap: wrap;
}

.dialog-head__title {
    font-size: 15px;
    font-weight: 600;
    color: var(--el-text-color-primary);
}

.dialog-head__checks {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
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

.sheet-section {
    margin-top: 22px;
    page-break-inside: avoid;
}

.col-time {
    width: 72px;
    text-align: center;
    font-variant-numeric: tabular-nums;
}

.time-main {
    font-size: 12px;
    font-weight: 600;
}

.time-delay {
    font-size: 10px;
    color: #9e3d33;
}

.time-day {
    font-size: 9px;
    letter-spacing: 0.08em;
    color: #8c6f3c;
}

.day-row td {
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 0.18em;
    color: #7d6740;
    background: #f4ecdc;
}

.side-badge {
    display: inline-block;
    padding: 0 5px;
    margin-left: 4px;
    font-size: 9px;
    font-weight: 500;
    letter-spacing: 0.06em;
    color: #5c5142;
    background: #efe7d6;
    border: 1px solid #d9cebb;
}

.prop-flags {
    display: flex;
    flex-wrap: wrap;
    gap: 3px;
    margin-top: 2px;
}

.col-tl-title {
    width: 30%;
}

.col-roles {
    width: 24%;
}

.col-contact {
    width: 24%;
}

.col-check {
    width: 58px;
    text-align: center;
}

.check-box {
    font-size: 14px;
    color: #4b4034;
}

.col-prop-name {
    width: 20%;
}

.col-prop-qty {
    width: 14%;
}

.col-prop-keeper {
    width: 18%;
}

.col-prop-status {
    width: 12%;
    text-align: center;
}

.col-prop-sign {
    width: 18%;
}

.sign-line {
    min-height: 26px;
    border-bottom: 1px dashed #b9975a;
    display: flex;
    align-items: flex-end;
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
