<template>
    <div class="smart-preview">
        <!-- 预览视角胶囊（默认随中栏 Tab 自动同步，也可手动切换） -->
        <div class="mode-bar">
            <button
                v-for="tab in MODE_TABS"
                :key="tab.key"
                type="button"
                class="mode-btn"
                :class="{ 'is-on': previewMode === tab.key }"
                @click="previewMode = tab.key"
            >
                {{ tab.label }}
            </button>
        </div>

        <!-- 视角 1：听觉彩排黑金手机预览 -->
        <PhoneRehearsalPreview
            v-if="previewMode === 'program'"
            :workspace="workspace"
            :order-summary="orderSummary"
            :acts="acts"
            :program-title="programTitle"
            :cover-url="rehearsalCoverUrl"
        />

        <!-- 视角 2：4 类亲友切片卡所见即所得仿真预览 -->
        <div v-else-if="previewMode === 'timeline'" class="phone phone--light">
            <header class="phone__head">
                <div class="phone__title">亲友切片卡预览</div>
                <div class="kin-pills">
                    <button
                        v-for="r in KIN_ROLES"
                        :key="r.key"
                        type="button"
                        class="kin-pill"
                        :class="{ 'is-on': previewKinRole === r.key }"
                        @click="previewKinRole = r.key"
                    >
                        {{ r.label }}
                    </button>
                </div>
                <div class="kin-sides">
                    <button
                        v-for="s in SIDE_FILTERS"
                        :key="s.key"
                        type="button"
                        class="kin-side"
                        :class="{ 'is-on': kinSideFilter === s.key }"
                        @click="kinSideFilter = s.key"
                    >
                        {{ s.label }}
                    </button>
                </div>
            </header>

            <div class="phone__body" :class="{ 'is-large': previewKinRole === 'parents' }">
                <div class="kin-hero">
                    <div class="kin-hero__names">{{ coupleNames }}</div>
                    <div class="kin-hero__date">
                        {{ orderSummary?.service_date || '婚期待定' }} · {{ activeKinLabel }}
                    </div>
                </div>

                <div v-if="!filteredKinNodes.length" class="phone__empty">
                    暂无对「{{ activeKinLabel }}」可见的节点
                </div>

                <div v-for="group in kinDayGroups" :key="group.dayOffset" class="kin-day">
                    <div v-if="kinMultiDay" class="kin-day__head">{{ group.label }}</div>
                    <div
                        v-for="node in group.nodes"
                        :key="node.id || node.title"
                        class="kin-node"
                    >
                        <div class="kin-node__time">
                            <strong>{{ node.effective_time || node.base_time }}</strong>
                            <span v-if="node.delay_offset_min" class="kin-node__off">
                                {{ node.delay_offset_min > 0 ? `+${node.delay_offset_min}m` : `${node.delay_offset_min}m` }}
                            </span>
                        </div>
                        <div class="kin-node__main">
                            <div class="kin-node__title">
                                {{ node.title || '未命名节点' }}
                                <span v-if="node.party_side === 'groom'" class="kin-node__side">
                                    男方
                                </span>
                                <span v-else-if="node.party_side === 'bride'" class="kin-node__side">
                                    女方
                                </span>
                            </div>
                            <div v-if="node.location_name" class="kin-node__loc">{{ node.location_name }}</div>
                            <div v-if="node.role_tips?.[previewKinRole]" class="kin-node__tip">
                                {{ node.role_tips[previewKinRole] }}
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- 视角 3：新人物资与致辞完成度手机预览 -->
        <div v-else class="phone phone--light">
            <header class="phone__head">
                <div class="phone__title">备婚物资与致辞预览</div>
                <div class="phone__sub">{{ coupleNames }}</div>
            </header>

            <div class="phone__body">
                <div class="ms-card">
                    <div class="ms-card__head">
                        <span>备婚物资</span>
                        <strong>{{ readyCount }}/{{ materials.length }}</strong>
                    </div>
                    <div class="ms-bar">
                        <div class="ms-bar__fill" :style="{ width: `${readyPct}%` }" />
                    </div>
                    <div class="ms-card__sub">
                        贵重道具 {{ criticalProps.length }} 件 · 已绑保管人 {{ criticalBoundCount }} 件
                    </div>
                </div>

                <div v-if="criticalProps.length" class="ms-list">
                    <div class="ms-list__title">贵重道具保管责任人</div>
                    <div v-for="p in criticalProps" :key="p.id || p.item_name" class="ms-row">
                        <span class="ms-row__name">{{ p.item_name || '未命名道具' }}</span>
                        <span
                            class="ms-row__keeper"
                            :class="{ 'is-missing': !p.keeper_name }"
                        >
                            {{ p.keeper_name || '待新人绑定' }}
                        </span>
                    </div>
                </div>

                <div class="ms-list">
                    <div class="ms-list__title">致辞与誓言提报 ({{ submittedSpeechCount }}/5)</div>
                    <div v-for="s in speeches" :key="s.speech_role" class="ms-row">
                        <span class="ms-row__name">{{ s.role_label }}</span>
                        <span class="ms-row__keeper" :class="{ 'is-done': s.submitted }">
                            {{ s.submitted ? s.speaker_name || '已提报' : '待提报' }}
                        </span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup lang="ts">
import type {
    WeddingDayTimelineNodeDto,
    WeddingKinRole,
    WeddingMaterialPropDto,
    WeddingProgramActItem,
    WeddingWorkspaceDto
} from '@shared/contracts'
import { formatWeddingDayLabel, matchesPartySide } from '@shared/utils/wedding-day'
import { computed, ref, watch } from 'vue'

import PhoneRehearsalPreview from './PhoneRehearsalPreview.vue'

interface PreviewSpeechSlot {
    speech_role: string
    role_label: string
    speaker_name?: string
    submitted?: boolean
}

const props = defineProps<{
    activeTab: string
    workspace: WeddingWorkspaceDto | null
    orderSummary: Record<string, any> | null
    acts: WeddingProgramActItem[]
    programTitle: string
    rehearsalCoverUrl?: string
    timelineNodes: WeddingDayTimelineNodeDto[]
    materials: WeddingMaterialPropDto[]
    speeches: PreviewSpeechSlot[]
}>()

const MODE_TABS = [
    { key: 'program', label: '听觉彩排' },
    { key: 'timeline', label: '亲友切片卡' },
    { key: 'materials', label: '物资与致辞' }
] as const

const KIN_ROLES: Array<{ key: WeddingKinRole; label: string }> = [
    { key: 'parents', label: '父母大字' },
    { key: 'car_captain', label: '车队长' },
    { key: 'bridesmaid', label: '伴娘' },
    { key: 'chief', label: '总管' }
]

const SIDE_FILTERS = [
    { key: 'all', label: '全部' },
    { key: 'groom', label: '男方' },
    { key: 'bride', label: '女方' }
] as const

const previewMode = ref<'program' | 'timeline' | 'materials'>('program')
const previewKinRole = ref<WeddingKinRole>('parents')
const kinSideFilter = ref<'all' | 'groom' | 'bride'>('all')

watch(
    () => props.activeTab,
    (tab) => {
        if (tab === 'timeline' || tab === 'materials' || tab === 'program') {
            previewMode.value = tab
        }
    },
    { immediate: true }
)

const coupleNames = computed(() => {
    const g = props.workspace?.groom_name || ''
    const b = props.workspace?.bride_name || ''
    return [g, b].filter(Boolean).join(' & ') || props.orderSummary?.customer_name || '新人'
})

const activeKinLabel = computed(
    () => KIN_ROLES.find((r) => r.key === previewKinRole.value)?.label || '亲友'
)

const filteredKinNodes = computed(() =>
    props.timelineNodes.filter(
        (n) =>
            (n.visible_roles || []).includes(previewKinRole.value) &&
            matchesPartySide(n.party_side, kinSideFilter.value)
    )
)

interface KinDayGroup {
    dayOffset: number
    label: string
    nodes: WeddingDayTimelineNodeDto[]
}

const kinDayGroups = computed<KinDayGroup[]>(() => {
    const groups: KinDayGroup[] = []
    filteredKinNodes.value.forEach((node) => {
        const dayOffset = Number(node.day_offset) || 0
        let group = groups.find((item) => item.dayOffset === dayOffset)
        if (!group) {
            group = {
                dayOffset,
                label: formatWeddingDayLabel(
                    String(props.orderSummary?.service_date || ''),
                    dayOffset
                ),
                nodes: []
            }
            groups.push(group)
        }
        group.nodes.push(node)
    })
    return groups
})

const kinMultiDay = computed(() => kinDayGroups.value.length > 1)

const readyCount = computed(
    () => props.materials.filter((m) => m.prepare_status === 'ready').length
)
const readyPct = computed(() =>
    props.materials.length ? Math.round((readyCount.value / props.materials.length) * 100) : 0
)
const criticalProps = computed(() =>
    props.materials.filter((m) => Number(m.is_critical_prop) === 1)
)
const criticalBoundCount = computed(
    () => criticalProps.value.filter((m) => Boolean(m.keeper_name)).length
)
const submittedSpeechCount = computed(() => props.speeches.filter((s) => s.submitted).length)
</script>

<style scoped lang="scss">
.smart-preview {
    display: flex;
    flex-direction: column;
    gap: 10px;
}

.mode-bar {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 4px;
    padding: 4px;
    border-radius: 12px;
    background: #eef2f8;
}

.mode-btn {
    padding: 6px 8px;
    border-radius: 9px;
    border: none;
    background: transparent;
    color: #667085;
    font-size: 12px;
    font-weight: 500;
    cursor: pointer;

    &.is-on {
        background: #ffffff;
        color: #1f2937;
        font-weight: 600;
        box-shadow: 0 2px 6px rgba(16, 24, 40, 0.08);
    }
}

.phone--light {
    width: 332px;
    height: 620px;
    border-radius: 28px;
    background: #faf6ee;
    border: 6px solid #1f2937;
    box-shadow: 0 18px 42px rgba(16, 24, 40, 0.16);
    display: flex;
    flex-direction: column;
    overflow: hidden;
}

.phone__head {
    padding: 14px 14px 10px;
    background: #fffdf8;
    border-bottom: 1px solid #e7e0d3;
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.phone__title {
    font-size: 14px;
    font-weight: 600;
    color: #181614;
}

.phone__sub {
    font-size: 12px;
    color: #6b655c;
}

.kin-pills {
    display: flex;
    gap: 6px;
}

.kin-pill {
    flex: 1;
    padding: 5px 4px;
    border-radius: 999px;
    border: 1px solid #d8c9ad;
    background: #faf6ee;
    color: #5a554e;
    font-size: 11px;
    cursor: pointer;

    &.is-on {
        background: #181614;
        border-color: #181614;
        color: #f5eddd;
        font-weight: 600;
    }
}

.kin-sides {
    display: flex;
    gap: 4px;
}

.kin-side {
    padding: 2px 10px;
    border-radius: 999px;
    border: 1px solid transparent;
    background: #f3ede1;
    color: #6b655c;
    font-size: 10px;
    cursor: pointer;

    &.is-on {
        border-color: #c6a15b;
        background: #fffdf8;
        color: #8a6424;
        font-weight: 600;
    }
}

.phone__body {
    flex: 1;
    overflow-y: auto;
    padding: 12px;
    display: flex;
    flex-direction: column;
    gap: 10px;
}

.phone__body.is-large {
    .kin-node__time strong,
    .kin-node__title {
        font-size: 16px;
    }
    .kin-node__tip {
        font-size: 13px;
    }
}

.kin-hero {
    padding: 12px;
    border-radius: 14px;
    background: linear-gradient(135deg, #211d19 0%, #14110f 100%);
    color: #f3ede3;
}

.kin-hero__names {
    font-size: 16px;
    font-weight: 600;
}

.kin-hero__date {
    margin-top: 4px;
    font-size: 11px;
    color: #d9be82;
}

.phone__empty {
    padding: 36px 0;
    text-align: center;
    font-size: 12px;
    color: #6b655c;
}

.kin-day {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.kin-day__head {
    padding: 4px 10px;
    border-radius: 999px;
    background: #efe7d6;
    color: #7d6740;
    font-size: 10px;
    letter-spacing: 0.08em;
    align-self: flex-start;
}

.kin-node {
    padding: 10px 12px;
    border-radius: 12px;
    background: #fffdf8;
    border: 1px solid #e7e0d3;
    display: flex;
    gap: 10px;
}

.kin-node__time {
    width: 48px;
    flex-shrink: 0;
    display: flex;
    flex-direction: column;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
    font-size: 13px;
    color: #181614;
}

.kin-node__off {
    font-size: 10px;
    color: #8a5a16;
}

.kin-node__main {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 3px;
}

.kin-node__title {
    font-size: 13px;
    font-weight: 600;
    color: #181614;
}

.kin-node__side {
    display: inline-block;
    padding: 0 5px;
    margin-left: 4px;
    font-size: 9px;
    font-weight: 500;
    color: #8a6424;
    background: #faf3e4;
    border-radius: 999px;
    vertical-align: 1px;
}

.kin-node__loc {
    font-size: 11px;
    color: #6b655c;
}

.kin-node__tip {
    font-size: 11px;
    color: #8a6424;
    line-height: 1.4;
}

.ms-card {
    padding: 12px;
    border-radius: 14px;
    background: #fffdf8;
    border: 1px solid #e7e0d3;
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.ms-card__head {
    display: flex;
    justify-content: space-between;
    font-size: 13px;
    color: #181614;
}

.ms-bar {
    height: 6px;
    border-radius: 999px;
    background: #f3ede1;
    overflow: hidden;
}

.ms-bar__fill {
    height: 100%;
    background: #c6a15b;
}

.ms-card__sub {
    font-size: 11px;
    color: #6b655c;
}

.ms-list {
    padding: 12px;
    border-radius: 14px;
    background: #fffdf8;
    border: 1px solid #e7e0d3;
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.ms-list__title {
    font-size: 12px;
    font-weight: 600;
    color: #181614;
}

.ms-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    font-size: 12px;
    padding-top: 6px;
    border-top: 1px solid #f3ede1;
}

.ms-row__name {
    color: #181614;
}

.ms-row__keeper {
    color: #6b655c;

    &.is-missing {
        color: #a33b2c;
        font-weight: 600;
    }

    &.is-done {
        color: #48644b;
        font-weight: 500;
    }
}
</style>
