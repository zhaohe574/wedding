<template>
    <view class="director">
        <!-- 音控主入口 + 8 位场控码 -->
        <view class="launch">
            <view class="launch__main press-spring" @tap="emit('open-soundpad')">
                <view class="launch__icon">
                    <tn-icon name="music-fill" :size="32" />
                </view>
                <view class="launch__body">
                    <text class="launch__title">进入离线音控台</text>
                    <text class="launch__sub">Cue 垫片 · 离线音轨 · 推子</text>
                </view>
                <tn-icon name="right" :size="24" />
            </view>

            <view class="launch__main launch__main--interact press-spring" @tap="emit('open-interact')">
                <view class="launch__icon launch__icon--interact">
                    <tn-icon name="share" :size="32" />
                </view>
                <view class="launch__body">
                    <text class="launch__title launch__title--interact">现场互动 · 控场与投屏链接</text>
                    <text class="launch__sub launch__sub--interact">实时榜单 · 大屏投屏 · 中奖核销</text>
                </view>
                <tn-icon name="right" :size="24" />
            </view>

            <view class="pad-box">
                <view class="pad-box__top">
                    <text class="pad-box__label">PC / Pad 场控码</text>
                    <view
                        class="pad-box__gen press-spring"
                        :class="{ 'is-busy': generatingCode }"
                        @tap="emit('generate-code')"
                    >
                        <text class="pad-box__gen-text">{{
                            generatingCode ? '生成中' : padCode ? '刷新口令' : '生成 8 位口令'
                        }}</text>
                    </view>
                </view>

                <view v-if="padCode" class="pad-box__code" @tap="emit('copy-code')">
                    <view class="pad-box__digits">
                        <text v-for="(ch, idx) in padCode.split('')" :key="idx" class="pad-box__ch t-num">{{
                            ch
                        }}</text>
                    </view>
                    <view class="pad-box__meta">
                        <text class="pad-box__exp">{{ padExpireText ? `有效至 ${padExpireText}` : '区分大小写' }}</text>
                        <text class="pad-box__copy">轻触复制</text>
                    </view>
                </view>
            </view>
        </view>

        <!-- 双段舞台声光电预警卡 -->
        <view class="card">
            <view class="sec-head">
                <text class="sec-head__title">舞台声光电预警</text>
                <view class="sec-head__tools">
                    <text class="sec-head__live t-num">{{
                        currentScene ? `NO.${padNo(liveSceneNo)}` : '待起场'
                    }}</text>
                    <view class="dir-pill" @tap="emit('open-drawer')">
                        <text class="dir-pill__text">目录</text>
                    </view>
                </view>
            </view>

            <view class="cue-block">
                <text class="cue-block__head">当前 · {{ currentScene?.title || '未开始' }}</text>
                <view v-if="currentCueChips.length" class="chips">
                    <text
                        v-for="chip in currentCueChips"
                        :key="chip.key"
                        class="chip"
                        :class="chip.className"
                        >{{ chip.label }}</text
                    >
                </view>
                <text v-else class="quiet">无特殊指令</text>
            </view>

            <view class="cue-block cue-block--next">
                <text class="cue-block__head">
                    下一环 ·
                    {{ nextScene ? `NO.${padNo(nextScene.scene_no)} ${nextScene.title}` : '已是最后一环' }}
                </text>
                <view v-if="nextCueChips.length" class="chips">
                    <text
                        v-for="chip in nextCueChips"
                        :key="chip.key"
                        class="chip"
                        :class="chip.className"
                        >{{ chip.label }}</text
                    >
                </view>
                <text v-else class="quiet">无特殊指令</text>
            </view>
        </view>

        <!-- 贵重道具点收与归还核销 -->
        <view class="card">
            <view class="sec-head">
                <text class="sec-head__title">贵重道具核销</text>
                <text class="sec-head__live t-num">{{ handledPropCount }}/{{ criticalProps.length }}</text>
            </view>

            <view v-if="criticalProps.length" class="props">
                <view v-for="prop in criticalProps" :key="prop.id" class="prop">
                    <view class="prop__head">
                        <text class="prop__name ellipsis">{{ prop.item_name }}</text>
                        <text class="prop__status" :class="`is-${prop.handover_status}`">{{
                            handoverLabel(prop)
                        }}</text>
                    </view>

                    <view class="prop__meta">
                        <text class="prop__meta-t">{{ prop.quantity_text || '1 件' }}</text>
                        <text v-if="prop.keeper_name" class="prop__meta-t">保管 {{ prop.keeper_name }}</text>
                        <text v-if="propTime(prop)" class="prop__meta-t t-num">{{ propTime(prop) }}</text>
                    </view>

                    <view class="prop__ops">
                        <view
                            v-if="prop.handover_status === 'with_keeper'"
                            class="prop-btn prop-btn--gold press-spring"
                            :class="{ 'is-busy': propBusyId === prop.id }"
                            @tap="emit('receive-prop', prop)"
                        >
                            <text class="prop-btn__text prop-btn__text--dark">督导点收</text>
                        </view>

                        <view
                            v-if="prop.handover_status === 'director_received'"
                            class="prop-btn prop-btn--gold press-spring"
                            :class="{ 'is-busy': propBusyId === prop.id }"
                            @tap="emit('open-return', prop)"
                        >
                            <text class="prop-btn__text prop-btn__text--dark">归还签收</text>
                        </view>

                        <view
                            v-if="prop.keeper_mobile"
                            class="prop-btn press-spring"
                            @tap="emit('dial', prop.keeper_mobile)"
                        >
                            <tn-icon name="phone" :size="20" />
                            <text class="prop-btn__text">保管人</text>
                        </view>

                        <view
                            v-if="prop.handover_status !== 'with_keeper'"
                            class="prop-btn prop-btn--ghost press-spring"
                            @tap="emit('reset-prop', prop)"
                        >
                            <text class="prop-btn__text">重置</text>
                        </view>
                    </view>
                </view>
            </view>
            <text v-else class="quiet">本场暂无贵重道具</text>
        </view>
    </view>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { WEDDING_PROP_HANDOVER_LABEL } from '@shared/contracts'
import type { WeddingMaterialPropDto, WeddingProgramSceneItem } from '@shared/contracts'
import { formatDate } from '@shared/utils/format'
import type { WeddingLiveScene } from '@/api/wedding-live'

type CueChip = { key: string; label: string; className: string }

const props = defineProps<{
    liveSceneNo: number
    currentScene: WeddingLiveScene | null
    nextScene: WeddingLiveScene | null
    criticalProps: WeddingMaterialPropDto[]
    propBusyId: number
    padCode: string
    padExpireText: string
    generatingCode: boolean
}>()

const emit = defineEmits<{
    (e: 'open-soundpad'): void
    (e: 'open-interact'): void
    (e: 'generate-code'): void
    (e: 'copy-code'): void
    (e: 'open-drawer'): void
    (e: 'receive-prop', prop: WeddingMaterialPropDto): void
    (e: 'open-return', prop: WeddingMaterialPropDto): void
    (e: 'reset-prop', prop: WeddingMaterialPropDto): void
    (e: 'dial', mobile: string): void
}>()

const handledPropCount = computed(
    () =>
        props.criticalProps.filter(
            (p) => p.handover_status === 'director_received' || p.handover_status === 'returned'
        ).length
)

const currentCueChips = computed(() => buildCueChips(props.currentScene?.director_cue || {}))
const nextCueChips = computed(() => buildCueChips(props.nextScene?.director_cue || {}))

function padNo(n: number) {
    return String(Math.max(0, Math.floor(Number(n) || 0))).padStart(2, '0')
}

function buildCueChips(cue: WeddingProgramSceneItem['director_cue']): CueChip[] {
    const chips: CueChip[] = []
    if (cue?.standby_tip) chips.push({ key: 'standby', label: `候场 · ${cue.standby_tip}`, className: 'is-standby' })
    if (cue?.light_tip) chips.push({ key: 'light', label: `追光 · ${cue.light_tip}`, className: 'is-light' })
    if (cue?.mic_tip) chips.push({ key: 'mic', label: `麦位 · ${cue.mic_tip}`, className: 'is-mic' })
    for (const [idx, tag] of (cue?.prop_tags || []).entries()) {
        chips.push({ key: `prop-${idx}`, label: `道具 · ${tag}`, className: 'is-prop' })
    }
    return chips
}

function handoverLabel(prop: WeddingMaterialPropDto) {
    return WEDDING_PROP_HANDOVER_LABEL[prop.handover_status] || '保管人持有'
}

function propTime(prop: WeddingMaterialPropDto) {
    const ts = prop.handover_status === 'returned' ? prop.returned_at : prop.received_at
    return Number(ts || 0) > 0 ? formatDate(Number(ts), 'HH:mm') : ''
}
</script>

<style lang="scss" scoped>
.director {
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}

.launch {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.launch__main {
    padding: var(--sp-4);
    border-radius: var(--r-lg);
    background: var(--c-stage-gold-grad);
    color: var(--c-stage-on-gold);
    display: flex;
    align-items: center;
    gap: var(--sp-3);
    box-shadow: var(--shadow-stage-gold);
}

.launch__icon {
    width: 72rpx;
    height: 72rpx;
    border-radius: var(--r-md);
    background: rgba(24, 20, 16, 0.14);
    display: flex;
    align-items: center;
    justify-content: center;
}

.launch__body {
    flex: 1;
    display: flex;
    flex-direction: column;
    gap: 4rpx;
}

.launch__title {
    font-size: var(--fs-xl);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-on-gold);
}

.launch__sub {
    font-size: var(--fs-22);
    color: var(--c-stage-on-gold);
    opacity: 0.78;
}

.launch__main--interact {
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-gold-border);
    box-shadow: var(--shadow-stage-card);
}

.launch__icon--interact {
    background: var(--c-stage-gold-bg);
    color: var(--c-stage-gold-soft);
}

.launch__title--interact {
    color: var(--c-stage-ink);
}

.launch__sub--interact {
    color: var(--c-stage-ink-3);
    opacity: 1;
}

.pad-box {
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line);
    border-radius: var(--r-lg);
    padding: var(--sp-3) var(--sp-4);
    box-shadow: var(--shadow-stage-card);
}

.pad-box__top {
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.pad-box__label {
    font-size: var(--fs-md);
    font-weight: var(--fw-medium);
    color: var(--c-stage-ink);
}

.pad-box__gen {
    padding: 8rpx var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
}

.pad-box__gen-text {
    font-size: var(--fs-xs);
    color: var(--c-stage-gold-soft);
    font-weight: var(--fw-medium);
}

.pad-box__code {
    margin-top: var(--sp-3);
    padding-top: var(--sp-3);
    border-top: 1rpx solid var(--c-stage-line);
}

.pad-box__digits {
    display: grid;
    grid-template-columns: repeat(8, 1fr);
    gap: var(--sp-1);
}

.pad-box__ch {
    height: 68rpx;
    border-radius: var(--r-sm);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line-strong);
    color: var(--c-stage-gold-soft);
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    display: flex;
    align-items: center;
    justify-content: center;
}

.pad-box__meta {
    margin-top: var(--sp-2);
    display: flex;
    justify-content: space-between;
    font-size: var(--fs-20);
    color: var(--c-stage-ink-3);
}

.pad-box__copy {
    color: var(--c-stage-gold-soft);
}

.card {
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line);
    border-radius: var(--r-lg);
    padding: var(--sp-4);
    box-shadow: var(--shadow-stage-card);
}

.sec-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.sec-head__title {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.sec-head__tools {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.sec-head__live {
    font-size: var(--fs-xs);
    color: var(--c-stage-gold-soft);
    font-weight: var(--fw-semibold);
}

.dir-pill {
    padding: 6rpx var(--sp-2);
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
}

.dir-pill__text {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-2);
}

.cue-block {
    margin-top: var(--sp-3);
    padding: var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
}

.cue-block--next {
    border: 1rpx solid var(--c-stage-warning-border);
}

.cue-block__head {
    display: block;
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.chips {
    margin-top: var(--sp-2);
    display: flex;
    flex-wrap: wrap;
    gap: var(--sp-1);
}

.chip {
    padding: 6rpx var(--sp-2);
    border-radius: var(--r-xs);
    font-size: var(--fs-22);
    color: var(--c-stage-ink);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line);
}

.chip.is-standby {
    color: var(--c-stage-warning);
    background: var(--c-stage-warning-bg);
    border-color: var(--c-stage-warning-border);
}

.chip.is-light {
    color: var(--c-stage-gold-soft);
    background: var(--c-stage-gold-bg);
    border-color: var(--c-stage-gold-border);
}

.chip.is-mic {
    color: var(--c-stage-info);
    background: var(--c-stage-info-bg);
    border-color: var(--c-stage-info-border);
}

.chip.is-prop {
    color: var(--c-stage-danger);
    background: var(--c-stage-danger-bg);
    border-color: var(--c-stage-danger-border);
}

.props {
    margin-top: var(--sp-3);
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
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

.prop__ops {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.prop-btn {
    height: 68rpx;
    padding: 0 var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line);
    color: var(--c-stage-ink);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6rpx;
}

.prop-btn--gold {
    flex: 1;
    background: var(--c-stage-gold-grad);
    border-color: transparent;
}

.prop-btn--ghost {
    color: var(--c-stage-ink-3);
}

.prop-btn__text {
    font-size: var(--fs-xs);
    font-weight: var(--fw-medium);
}

.prop-btn__text--dark {
    color: var(--c-stage-on-gold);
    font-weight: var(--fw-semibold);
}

.quiet {
    display: block;
    margin-top: var(--sp-2);
    font-size: var(--fs-xs);
    color: var(--c-stage-ink-3);
}
</style>
