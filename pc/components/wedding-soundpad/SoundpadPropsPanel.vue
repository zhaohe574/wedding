<template>
    <section class="props">
        <div class="props__head">
            <span class="props__title">贵重道具核销</span>
            <span class="props__summary">已收 {{ receivedCount }} · 已还 {{ returnedCount }}</span>
        </div>

        <div v-if="!items.length" class="props__empty">本场暂无贵重道具</div>

        <div v-for="item in items" :key="item.id" class="prop" :class="`is-${item.handover_status}`">
            <div class="prop__head">
                <span class="prop__name">{{ item.item_name }}</span>
                <span class="prop__status">{{ handoverLabel(item.handover_status) }}</span>
            </div>

            <div class="prop__meta">
                <span>{{ item.quantity_text || '1 件' }}</span>
                <span>保管人：{{ item.keeper_name || '未登记' }}</span>
                <span v-if="item.received_at" class="prop__ts">点收 {{ formatStamp(item.received_at) }}</span>
                <span v-if="item.returned_at" class="prop__ts">归还 {{ formatStamp(item.returned_at) }}</span>
            </div>

            <div v-if="item.handover_status === 'with_keeper'" class="prop__ops">
                <button type="button" class="pbtn pbtn--gold" @click="emit('receive', item)">
                    督导点收
                </button>
            </div>

            <div v-else-if="item.handover_status === 'director_received'" class="prop__return">
                <input
                    v-model="returnNames[item.id]"
                    class="prop__input"
                    placeholder="签收人姓名"
                    @keyup.enter="submitReturn(item)"
                />
                <button
                    v-if="item.keeper_name && !returnNames[item.id]"
                    type="button"
                    class="pbtn pbtn--fill"
                    @click="returnNames[item.id] = item.keeper_name"
                >
                    填 {{ item.keeper_name }}
                </button>
                <button type="button" class="pbtn pbtn--gold" @click="submitReturn(item)">
                    确认归还
                </button>
            </div>
        </div>
    </section>
</template>

<script setup lang="ts">
import { computed, reactive } from 'vue'
import type { WeddingMaterialPropDto, WeddingPropHandoverStatus } from '@shared/contracts'

const props = defineProps<{
    items: WeddingMaterialPropDto[]
}>()

const emit = defineEmits<{
    (e: 'receive', item: WeddingMaterialPropDto): void
    (e: 'return', item: WeddingMaterialPropDto, name: string): void
}>()

const returnNames = reactive<Record<number, string>>({})

const HANDOVER_LABEL: Record<string, string> = {
    with_keeper: '保管人处',
    director_received: '督导已收',
    returned: '已归还'
}

const receivedCount = computed(
    () => props.items.filter((i) => i.handover_status === 'director_received').length
)
const returnedCount = computed(
    () => props.items.filter((i) => i.handover_status === 'returned').length
)

function handoverLabel(status: WeddingPropHandoverStatus) {
    return HANDOVER_LABEL[status] || status
}

function formatStamp(ts: number) {
    if (!ts) return ''
    return new Date(ts * 1000).toLocaleTimeString('zh-CN', { hour12: false, hour: '2-digit', minute: '2-digit' })
}

function submitReturn(item: WeddingMaterialPropDto) {
    const name = String(returnNames[item.id] || '').trim()
    emit('return', item, name)
    if (name) returnNames[item.id] = ''
}
</script>

<style scoped>
.props {
    padding: 14px 16px;
    border-radius: 16px;
    background: #1c1916;
    border: 1px solid rgba(243, 237, 227, 0.1);
    display: flex;
    flex-direction: column;
    gap: 10px;
}

.props__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.props__title {
    font-size: 14px;
    font-weight: 600;
    color: #f3ede3;
}

.props__summary {
    font-size: 12px;
    color: #dbb977;
    font-variant-numeric: tabular-nums;
}

.props__empty {
    padding: 18px 0;
    text-align: center;
    font-size: 12px;
    color: rgba(243, 237, 227, 0.45);
}

.prop {
    padding: 11px 12px;
    border-radius: 12px;
    background: #25211d;
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.prop__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}

.prop__name {
    font-size: 13px;
    font-weight: 600;
    color: #f3ede3;
}

.prop__status {
    padding: 2px 8px;
    border-radius: 999px;
    font-size: 11px;
    color: #e5b96c;
    background: rgba(229, 185, 108, 0.14);
}

.prop.is-director_received .prop__status {
    color: #ead19d;
    background: rgba(219, 185, 119, 0.16);
}

.prop.is-returned .prop__status {
    color: #8fc294;
    background: rgba(143, 194, 148, 0.16);
}

.prop__meta {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    font-size: 11px;
    color: rgba(243, 237, 227, 0.56);
}

.prop__ts {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
}

.prop__ops,
.prop__return {
    display: flex;
    gap: 6px;
}

.prop__input {
    flex: 1;
    min-width: 0;
    height: 32px;
    padding: 0 10px;
    border-radius: 8px;
    background: #1c1916;
    border: 1px solid rgba(219, 185, 119, 0.3);
    color: #f3ede3;
    font-size: 12px;
}

.pbtn {
    height: 32px;
    padding: 0 12px;
    border-radius: 8px;
    border: 1px solid rgba(243, 237, 227, 0.14);
    background: #1c1916;
    color: #f3ede3;
    font-size: 12px;
    font-weight: 500;
    cursor: pointer;
    flex-shrink: 0;
}

.pbtn--gold {
    background: linear-gradient(135deg, #ead19d 0%, #c8a056 100%);
    border-color: transparent;
    color: #181410;
    font-weight: 600;
}

.pbtn--fill {
    background: rgba(219, 185, 119, 0.14);
    border-color: rgba(219, 185, 119, 0.36);
    color: #ead19d;
}
</style>
