<template>
    <view class="scheme-dark">
        <snap-sheet
            :model-value="modelValue"
            title="贵重道具核销"
            initial-snap="half"
            @update:model-value="emit('update:modelValue', $event)"
        >
            <view class="props">
                <view v-for="prop in criticalProps" :key="prop.id" class="prop">
                    <view class="prop__head">
                        <text class="prop__name ellipsis">{{ prop.item_name }}</text>
                        <text class="prop__status" :class="`is-${prop.handover_status}`">{{
                            propLabel(prop)
                        }}</text>
                    </view>

                    <view class="prop__meta">
                        <text class="prop__meta-t">{{ prop.quantity_text || '1 件' }}</text>
                        <text v-if="prop.keeper_name" class="prop__meta-t">保管 {{ prop.keeper_name }}</text>
                        <text v-if="propTime(prop)" class="prop__meta-t t-num">{{ propTime(prop) }}</text>
                    </view>

                    <view v-if="prop.handover_status === 'director_received'" class="ret">
                        <view class="ret__row">
                            <input
                                v-model="returnNames[prop.id]"
                                class="ret__input"
                                maxlength="20"
                                placeholder="签收人姓名"
                                placeholder-class="ph"
                            />
                            <view
                                v-if="prop.keeper_name && !returnNames[prop.id]"
                                class="ret__fill"
                                @tap="returnNames[prop.id] = prop.keeper_name"
                            >
                                <text class="ret__fill-t">填 {{ prop.keeper_name }}</text>
                            </view>
                        </view>
                        <view
                            class="btn btn--gold press-spring"
                            :class="{ 'is-busy': propBusyId === prop.id }"
                            @tap="submitReturn(prop)"
                        >
                            <text class="btn__text btn__text--dark">确认已归还</text>
                        </view>
                    </view>

                    <view class="ops">
                        <view
                            v-if="prop.handover_status === 'with_keeper'"
                            class="btn btn--gold press-spring"
                            :class="{ 'is-busy': propBusyId === prop.id }"
                            @tap="emit('receive', prop)"
                        >
                            <text class="btn__text btn__text--dark">督导点收</text>
                        </view>
                        <view
                            v-if="prop.handover_status !== 'with_keeper'"
                            class="btn press-spring"
                            @tap="emit('reset', prop)"
                        >
                            <text class="btn__text">重置状态</text>
                        </view>
                    </view>
                </view>

                <view v-if="!criticalProps.length" class="empty">
                    <text class="empty__t">本场暂无标记贵重的道具</text>
                </view>
            </view>
        </snap-sheet>
    </view>
</template>

<script setup lang="ts">
import { reactive } from 'vue'
import { WEDDING_PROP_HANDOVER_LABEL } from '@shared/contracts'
import type { WeddingMaterialPropDto } from '@shared/contracts'
import { formatDate } from '@shared/utils/format'

defineProps<{
    modelValue: boolean
    criticalProps: WeddingMaterialPropDto[]
    propBusyId: number
}>()

const emit = defineEmits<{
    (e: 'update:modelValue', value: boolean): void
    (e: 'receive', prop: WeddingMaterialPropDto): void
    (e: 'return', prop: WeddingMaterialPropDto, name: string): void
    (e: 'reset', prop: WeddingMaterialPropDto): void
}>()

const returnNames = reactive<Record<number, string>>({})

function propLabel(prop: WeddingMaterialPropDto) {
    return WEDDING_PROP_HANDOVER_LABEL[prop.handover_status] || '保管人持有'
}

function propTime(prop: WeddingMaterialPropDto) {
    const ts = prop.handover_status === 'returned' ? prop.returned_at : prop.received_at
    return Number(ts || 0) > 0 ? formatDate(Number(ts), 'HH:mm') : ''
}

function submitReturn(prop: WeddingMaterialPropDto) {
    const name = String(returnNames[prop.id] || '').trim()
    emit('return', prop, name)
    if (name) returnNames[prop.id] = ''
}
</script>

<style lang="scss" scoped>
.props {
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
    padding-bottom: var(--sp-5);
}

.prop {
    padding: var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.prop__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}

.prop__name {
    flex: 1;
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.prop__status {
    padding: 4rpx var(--sp-2);
    border-radius: var(--r-pill);
    font-size: var(--fs-20);
    color: var(--c-stage-warning);
    background: var(--c-stage-warning-bg);
}

.prop__status.is-director_received {
    color: var(--c-stage-gold-soft);
    background: var(--c-stage-gold-bg);
}

.prop__status.is-returned {
    color: var(--c-stage-success);
    background: var(--c-stage-success-bg);
}

.prop__meta {
    display: flex;
    flex-wrap: wrap;
    gap: var(--sp-2);
}

.prop__meta-t {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-3);
}

.ret {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.ret__row {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.ret__input {
    flex: 1;
    height: 76rpx;
    padding: 0 var(--sp-2);
    border-radius: var(--r-sm);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line-strong);
    color: var(--c-stage-ink);
    font-size: var(--fs-xs);
}

.ret__fill {
    flex-shrink: 0;
    padding: 12rpx var(--sp-2);
    border-radius: var(--r-sm);
    background: var(--c-stage-gold-bg);
}

.ret__fill-t {
    font-size: var(--fs-20);
    color: var(--c-stage-gold-soft);
}

.ops {
    display: flex;
    gap: var(--sp-2);
}

.btn {
    flex: 1;
    height: 76rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line);
    display: flex;
    align-items: center;
    justify-content: center;
}

.btn--gold {
    background: var(--c-stage-gold-grad);
    border-color: transparent;
}

.btn.is-busy {
    opacity: 0.5;
}

.btn__text {
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink-2);
}

.btn__text--dark {
    color: var(--c-stage-on-gold);
}

.empty {
    padding: var(--sp-6) 0;
    text-align: center;
}

.empty__t {
    font-size: var(--fs-md);
    color: var(--c-stage-ink-3);
}
</style>
