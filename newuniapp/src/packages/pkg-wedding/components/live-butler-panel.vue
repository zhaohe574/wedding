<template>
    <view class="butler">
        <!-- Now & Next 当前聚焦大卡 -->
        <view v-if="focusNode" class="card card--focus">
            <view class="focus__head">
                <text class="focus__tag">NOW · 下一节点</text>
                <text v-if="focusNode.delay_offset_min !== 0" class="focus__delay t-num">{{
                    focusNode.delay_offset_min > 0
                        ? `顺延 +${focusNode.delay_offset_min}分`
                        : `提前 ${focusNode.delay_offset_min}分`
                }}</text>
            </view>
            <view class="focus__main">
                <text class="focus__time t-num">{{ focusNode.effective_time }}</text>
                <view class="focus__info">
                    <text class="focus__title">{{ focusNode.title }}</text>
                    <text v-if="focusNode.location_name" class="focus__loc ellipsis">{{
                        focusNode.location_name
                    }}</text>
                </view>
            </view>
            <text v-if="focusNode.role_tips?.butler" class="focus__tip">{{
                focusNode.role_tips.butler
            }}</text>
            <view class="focus__ops">
                <view
                    class="focus__btn focus__btn--gold press-spring"
                    @tap="emit('toggle-node', focusNode)"
                >
                    <tn-icon name="check" :size="24" />
                    <text class="focus__btn-text focus__btn-text--dark">完成打卡</text>
                </view>
                <view
                    v-if="focusNode.address || focusNode.latitude"
                    class="focus__btn press-spring"
                    @tap="emit('open-location', focusNode)"
                >
                    <tn-icon name="map" :size="24" />
                    <text class="focus__btn-text">导航</text>
                </view>
            </view>
        </view>

        <!-- 堵车 / 超时顺延控制器（含归零） -->
        <view class="card">
            <view class="sec-head">
                <text class="sec-head__title">动态顺延</text>
                <text class="sec-head__sub ellipsis">{{ shiftFromLabel }}</text>
            </view>

            <view class="shift-grid">
                <view
                    v-for="delta in SHIFT_DELTAS"
                    :key="delta"
                    class="shift-btn press-spring"
                    :class="{ 'is-back': delta < 0, 'is-busy': shifting }"
                    @tap="emit('shift', delta)"
                >
                    <text class="shift-btn__text t-num">{{ delta > 0 ? `+${delta}分` : `${delta}分` }}</text>
                </view>
            </view>

            <view v-if="hasActiveDelay" class="reset-row">
                <text class="reset-row__info">存在未完成顺延偏移</text>
                <view class="reset-btn press-spring" @tap="emit('reset-delay')">
                    <text class="reset-btn__text">归零恢复基准</text>
                </view>
            </view>
        </view>

        <!-- 全天时间轴 -->
        <view class="card">
            <view class="sec-head">
                <text class="sec-head__title">全天时间轴</text>
                <view class="sec-head__right">
                    <text class="sec-head__stat t-num">{{ doneCount }}/{{ timeline.length }}</text>
                    <view
                        v-if="doneCount > 0"
                        class="fold-pill"
                        @tap="hideDone = !hideDone"
                    >
                        <text class="fold-pill__text">{{ hideDone ? '显示已打卡' : '收起已打卡' }}</text>
                    </view>
                </view>
            </view>

            <view v-if="visibleTimeline.length" class="tl-groups">
                <view
                    v-for="group in timelineGroups"
                    :key="`day-${group.offset}`"
                    class="tl-day"
                >
                    <view v-if="showDayHeaders" class="tl-day__head">
                        <text class="tl-day__t">{{ group.label }}</text>
                        <text class="tl-day__n t-num">{{ group.nodes.length }}</text>
                    </view>
                    <view class="tl">
                        <view
                            v-for="node in group.nodes"
                            :key="node.id"
                            class="tl-row"
                            :class="{
                                'is-done': Number(node.is_done) === 1,
                                'is-from': node.id === shiftFromId
                            }"
                            @tap="emit('toggle-node', node)"
                        >
                            <view
                                class="tl-row__check"
                                :class="{ 'is-on': Number(node.is_done) === 1 }"
                            >
                                <tn-icon
                                    v-if="Number(node.is_done) === 1"
                                    name="check"
                                    :size="20"
                                />
                            </view>
                            <view class="tl-row__time">
                                <text class="tl-row__eff t-num">{{ node.effective_time }}</text>
                                <text
                                    v-if="Number(node.delay_offset_min || 0) !== 0"
                                    class="tl-row__off t-num"
                                    >{{ node.delay_offset_min > 0 ? '+' : ''
                                    }}{{ node.delay_offset_min }}m</text
                                >
                            </view>
                            <view class="tl-row__main">
                                <view class="tl-row__line">
                                    <text class="tl-row__title">{{ node.title }}</text>
                                    <text
                                        v-if="node.party_side === 'groom'"
                                        class="tl-row__side tl-row__side--groom"
                                        >男方</text
                                    >
                                    <text
                                        v-else-if="node.party_side === 'bride'"
                                        class="tl-row__side tl-row__side--bride"
                                        >女方</text
                                    >
                                </view>
                                <text v-if="node.location_name" class="tl-row__loc ellipsis">{{
                                    node.location_name
                                }}</text>
                                <view
                                    v-if="node.linked_materials && node.linked_materials.length"
                                    class="tl-row__links"
                                >
                                    <view
                                        v-for="mat in node.linked_materials"
                                        :key="mat.id"
                                        class="tl-link"
                                    >
                                        <view
                                            class="tl-link__dot"
                                            :class="{ 'is-ready': mat.prepare_status === 'ready' }"
                                        />
                                        <text class="tl-link__t">{{ mat.item_name }}</text>
                                        <text v-if="mat.keeper_name" class="tl-link__k"
                                            >· {{ mat.keeper_name }}</text
                                        >
                                    </view>
                                </view>
                            </view>
                            <view class="tl-row__ops">
                                <view class="mini-op hit-88" @tap.stop="emit('open-location', node)">
                                    <tn-icon name="map" :size="22" />
                                </view>
                                <view
                                    class="mini-op mini-op--tag"
                                    :class="{ 'is-on': node.id === shiftFromId }"
                                    @tap.stop="emit('set-shift-from', node)"
                                >
                                    <text class="mini-op__text">起点</text>
                                </view>
                            </view>
                        </view>
                    </view>
                </view>
            </view>
            <text v-else class="quiet">本场时间轴尚未编排</text>
        </view>

        <!-- 现场直拨矩阵 -->
        <view class="card">
            <view class="sec-head">
                <text class="sec-head__title">应急直拨</text>
                <text class="sec-head__stat t-num">{{ dialEntries.length }} 人</text>
            </view>
            <view v-if="dialEntries.length" class="dial-list">
                <view
                    v-for="entry in dialEntries"
                    :key="entry.key"
                    class="dial-row press-spring"
                    @tap="emit('dial', entry.mobile)"
                >
                    <view class="dial-row__avatar">
                        <image
                            v-if="entry.avatar"
                            class="dial-row__img"
                            :src="imgUrl(entry.avatar)"
                            mode="aspectFill"
                        />
                        <text v-else class="dial-row__init">{{ entry.name.slice(0, 1) }}</text>
                    </view>
                    <view class="dial-row__main">
                        <text class="dial-row__name">{{ entry.name }}</text>
                        <text class="dial-row__role ellipsis">{{ entry.role }}</text>
                    </view>
                    <view class="dial-row__btn">
                        <tn-icon name="phone" :size="22" />
                        <text class="dial-row__btn-text">拨号</text>
                    </view>
                </view>
            </view>
            <text v-else class="quiet">暂无可直拨联系人</text>
        </view>

        <!-- 4 类亲友卡现场快捷预览 -->
        <view v-if="shareToken" class="card">
            <view class="sec-head">
                <text class="sec-head__title">亲友切片卡</text>
                <view class="kin-side">
                    <view
                        v-for="opt in KIN_SIDE_OPTIONS"
                        :key="opt.value"
                        class="kin-side__item"
                        :class="{ 'is-on': kinSide === opt.value }"
                        @tap="kinSide = opt.value"
                    >
                        <text class="kin-side__t">{{ opt.label }}</text>
                    </view>
                </view>
            </view>
            <view class="kin-chips">
                <view
                    v-for="item in KIN_ROLES"
                    :key="item.role"
                    class="kin-chip"
                >
                    <view
                        class="kin-chip__main press-spring"
                        @tap="emit('open-kin', item.role, kinSide)"
                    >
                        <text class="kin-chip__text">{{ item.label }}</text>
                        <tn-icon name="right" :size="18" />
                    </view>
                    <button
                        class="kin-chip__share press-spring"
                        open-type="share"
                        data-share-kind="kin"
                        :data-share-role="item.role"
                        :data-share-side="kinSide"
                        @tap.stop
                    >
                        转发
                    </button>
                </view>
            </view>
        </view>

        <!-- 婚礼声音纪念卡（默认按状态收放，支持删除单张误传照） -->
        <view class="card">
            <view class="sec-head" @tap="memorialOpen = !memorialOpen">
                <text class="sec-head__title">婚礼声音纪念卡</text>
                <view class="sec-head__right">
                    <text class="mem-badge" :class="`is-${memorialStatus}`">{{ memorialStatusLabel }}</text>
                    <tn-icon :name="memorialOpen ? 'up' : 'down'" :size="22" />
                </view>
            </view>

            <view v-if="memorialOpen" class="mem-body">
                <view class="mem-grid">
                    <view
                        v-for="(photo, idx) in memorialPhotos"
                        :key="`${photo}-${idx}`"
                        class="mem-photo"
                    >
                        <image
                            class="mem-photo__img"
                            :src="imgUrl(photo)"
                            mode="aspectFill"
                            @tap="emit('preview-photo', idx)"
                        />
                        <view class="mem-photo__del" @tap.stop="emit('remove-photo', idx)">
                            <tn-icon name="close" :size="16" />
                        </view>
                    </view>
                    <view
                        v-if="memorialPhotos.length < 9"
                        class="mem-photo mem-photo--add press-spring"
                        @tap="emit('pick-photos')"
                    >
                        <tn-icon name="add" :size="28" />
                        <text class="mem-photo__add-text">{{ uploading ? '上传中' : '补美照' }}</text>
                    </view>
                </view>

                <view class="mem-ops">
                    <view
                        class="mem-btn mem-btn--gold press-spring"
                        :class="{ 'is-busy': publishing }"
                        @tap="emit('publish-memorial')"
                    >
                        <text class="mem-btn__text mem-btn__text--dark">{{
                            publishing ? '点亮中' : memorialStatus === 'published' ? '重新点亮' : '一键点亮'
                        }}</text>
                    </view>
                    <view class="mem-btn press-spring" @tap="emit('preview-memorial')">
                        <text class="mem-btn__text">预览</text>
                    </view>
                    <button
                        v-if="memorialStatus === 'published' && shareToken"
                        class="mem-btn mem-btn--share press-spring"
                        open-type="share"
                        data-share-kind="memorial"
                    >
                        <text class="mem-btn__text">转发</text>
                    </button>
                </view>
            </view>
        </view>
    </view>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import type { WeddingDayTimelineNodeDto, WeddingKinRole, WeddingMemorialStatus } from '@shared/contracts'
import { formatWeddingDayLabel } from '@shared/utils/wedding-day'

export interface ButlerDialEntry {
    key: string
    name: string
    mobile: string
    role: string
    avatar: string
}

const props = defineProps<{
    timeline: WeddingDayTimelineNodeDto[]
    serviceDate: string
    shiftFromId: number
    shiftFromLabel: string
    shifting: boolean
    dialEntries: ButlerDialEntry[]
    shareToken: string
    memorialPhotos: string[]
    memorialStatus: WeddingMemorialStatus
    memorialStatusLabel: string
    uploading: boolean
    publishing: boolean
    imgUrl: (url?: string) => string
}>()

const emit = defineEmits<{
    (e: 'shift', delta: number): void
    (e: 'reset-delay'): void
    (e: 'toggle-node', node: WeddingDayTimelineNodeDto): void
    (e: 'set-shift-from', node: WeddingDayTimelineNodeDto): void
    (e: 'open-location', node: WeddingDayTimelineNodeDto): void
    (e: 'dial', mobile: string): void
    (e: 'open-kin', role: WeddingKinRole, side?: 'all' | 'groom' | 'bride'): void
    (e: 'pick-photos'): void
    (e: 'preview-photo', index: number): void
    (e: 'remove-photo', index: number): void
    (e: 'publish-memorial'): void
    (e: 'preview-memorial'): void
}>()

const SHIFT_DELTAS = [5, 10, 15, 30, -10] as const
const KIN_ROLES: Array<{ role: WeddingKinRole; label: string }> = [
    { role: 'parents', label: '父母大字卡' },
    { role: 'car_captain', label: '车队导航卡' },
    { role: 'bridesmaid', label: '伴娘伴郎卡' },
    { role: 'chief', label: '亲友总管卡' }
]
const KIN_SIDE_OPTIONS: Array<{ value: 'all' | 'groom' | 'bride'; label: string }> = [
    { value: 'all', label: '全部' },
    { value: 'groom', label: '男方' },
    { value: 'bride', label: '女方' }
]

const hideDone = ref(false)
const memorialOpen = ref(props.memorialStatus !== 'none')
const kinSide = ref<'all' | 'groom' | 'bride'>('all')

const doneCount = computed(
    () => props.timeline.filter((node) => Number(node.is_done) === 1).length
)
const focusNode = computed(
    () => props.timeline.find((node) => Number(node.is_done) !== 1) || null
)
const hasActiveDelay = computed(() =>
    props.timeline.some((node) => Number(node.is_done) !== 1 && Number(node.delay_offset_min || 0) !== 0)
)
const visibleTimeline = computed(() =>
    hideDone.value ? props.timeline.filter((n) => Number(n.is_done) !== 1) : props.timeline
)
const showDayHeaders = computed(() =>
    props.timeline.some((node) => Number(node.day_offset || 0) !== 0)
)
const timelineGroups = computed(() => {
    const map = new Map<number, WeddingDayTimelineNodeDto[]>()
    for (const node of visibleTimeline.value) {
        const offset = Number(node.day_offset || 0)
        if (!map.has(offset)) map.set(offset, [])
        map.get(offset)!.push(node)
    }
    return Array.from(map.entries())
        .sort((a, b) => a[0] - b[0])
        .map(([offset, nodes]) => ({
            offset,
            label: formatWeddingDayLabel(props.serviceDate, offset),
            nodes
        }))
})
</script>

<style lang="scss" scoped>
.butler {
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}

.card {
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line);
    border-radius: var(--r-lg);
    padding: var(--sp-4);
    box-shadow: var(--shadow-stage-card);
}

.card--focus {
    border-color: var(--c-stage-gold-border);
    box-shadow: var(--shadow-stage-gold);
}

.focus__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.focus__tag {
    font-size: var(--fs-20);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
    letter-spacing: 0.06em;
}

.focus__delay {
    padding: 4rpx var(--sp-2);
    border-radius: var(--r-pill);
    font-size: var(--fs-20);
    color: var(--c-stage-warning);
    background: var(--c-stage-warning-bg);
    border: 1rpx solid var(--c-stage-warning-border);
}

.focus__main {
    margin-top: var(--sp-2);
    display: flex;
    align-items: baseline;
    gap: var(--sp-3);
}

.focus__time {
    font-size: var(--fs-52);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
    line-height: var(--lh-none);
}

.focus__info {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 4rpx;
}

.focus__title {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.focus__loc {
    font-size: var(--fs-xs);
    color: var(--c-stage-ink-2);
}

.focus__tip {
    display: block;
    margin-top: var(--sp-2);
    font-size: var(--fs-xs);
    color: var(--c-stage-gold-soft);
    line-height: var(--lh-body);
}

.focus__ops {
    margin-top: var(--sp-3);
    display: flex;
    gap: var(--sp-2);
}

.focus__btn {
    height: 84rpx;
    padding: 0 var(--sp-4);
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
    color: var(--c-stage-ink);
    display: flex;
    align-items: center;
    justify-content: center;
    gap: var(--sp-1);
}

.focus__btn--gold {
    flex: 1;
    background: var(--c-stage-gold-grad);
    border-color: transparent;
    color: var(--c-stage-on-gold);
}

.focus__btn-text {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
}

.focus__btn-text--dark {
    color: var(--c-stage-on-gold);
}

.sec-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
    color: var(--c-stage-ink-2);
}

.sec-head__title {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.sec-head__sub {
    flex: 1;
    min-width: 0;
    text-align: right;
    font-size: var(--fs-xs);
    color: var(--c-stage-ink-3);
}

.sec-head__right {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.sec-head__stat {
    font-size: var(--fs-xs);
    color: var(--c-stage-gold-soft);
}

.fold-pill {
    padding: 6rpx var(--sp-2);
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
}

.fold-pill__text {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-2);
}

.shift-grid {
    margin-top: var(--sp-3);
    display: flex;
    gap: var(--sp-1);
}

.shift-btn {
    flex: 1;
    height: 76rpx;
    border-radius: var(--r-sm);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
    display: flex;
    align-items: center;
    justify-content: center;
}

.shift-btn.is-back {
    border-color: var(--c-stage-success-border);
    background: var(--c-stage-success-bg);
}

.shift-btn.is-busy {
    opacity: 0.5;
}

.shift-btn__text {
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.shift-btn.is-back .shift-btn__text {
    color: var(--c-stage-success);
}

.reset-row {
    margin-top: var(--sp-2);
    padding-top: var(--sp-2);
    border-top: 1rpx solid var(--c-stage-line);
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.reset-row__info {
    font-size: var(--fs-22);
    color: var(--c-stage-warning);
}

.reset-btn {
    padding: 8rpx var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-stage-warning-bg);
    border: 1rpx solid var(--c-stage-warning-border);
}

.reset-btn__text {
    font-size: var(--fs-22);
    color: var(--c-stage-warning);
    font-weight: var(--fw-medium);
}

.tl-groups {
    margin-top: var(--sp-3);
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}

.tl-day {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.tl-day__head {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    padding: 0 4rpx;
}

.tl-day__t {
    font-size: var(--fs-20);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.tl-day__n {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-3);
}

.tl {
    margin-top: var(--sp-3);
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.tl-day .tl {
    margin-top: 0;
}

.tl-row {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
    padding: var(--sp-2);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx solid transparent;
}

.tl-row.is-from {
    border-color: var(--c-stage-gold-border);
}

.tl-row.is-done {
    opacity: 0.52;
}

.tl-row__check {
    width: 40rpx;
    height: 40rpx;
    flex-shrink: 0;
    border-radius: var(--r-pill);
    border: 2rpx solid var(--c-stage-line-strong);
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--c-stage-on-gold);
}

.tl-row__check.is-on {
    background: var(--c-stage-success);
    border-color: var(--c-stage-success);
}

.tl-row__time {
    width: 96rpx;
    flex-shrink: 0;
    display: flex;
    flex-direction: column;
}

.tl-row__eff {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.tl-row__off {
    font-size: var(--fs-20);
    color: var(--c-stage-warning);
}

.tl-row__main {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 2rpx;
}

.tl-row__title {
    font-size: var(--fs-md);
    color: var(--c-stage-ink);
    font-weight: var(--fw-medium);
}

.tl-row__line {
    display: flex;
    align-items: center;
    gap: var(--sp-1);
    flex-wrap: wrap;
}

.tl-row__side {
    padding: 2rpx 8rpx;
    border-radius: var(--r-pill);
    font-size: var(--fs-18);
    font-weight: var(--fw-medium);
}

.tl-row__side--groom {
    color: var(--c-stage-gold-soft);
    background: var(--c-stage-gold-bg);
}

.tl-row__side--bride {
    color: var(--c-stage-warning);
    background: var(--c-stage-warning-bg);
}

.tl-row__links {
    display: flex;
    flex-wrap: wrap;
    gap: 4rpx;
}

.tl-link {
    display: inline-flex;
    align-items: center;
    gap: 4rpx;
    padding: 2rpx 8rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface);
    max-width: 100%;
}

.tl-link__dot {
    width: 8rpx;
    height: 8rpx;
    flex-shrink: 0;
    border-radius: var(--r-pill);
    background: var(--c-stage-ink-3);
}

.tl-link__dot.is-ready {
    background: var(--c-stage-success);
}

.tl-link__t {
    font-size: var(--fs-18);
    color: var(--c-stage-ink-2);
}

.tl-link__k {
    font-size: var(--fs-18);
    color: var(--c-stage-ink-3);
}

.tl-row__loc {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-3);
}

.tl-row__ops {
    display: flex;
    align-items: center;
    gap: var(--sp-1);
}

.mini-op {
    padding: 8rpx 12rpx;
    border-radius: var(--r-xs);
    background: var(--c-stage-surface);
    color: var(--c-stage-ink-2);
}

.mini-op--tag.is-on {
    background: var(--c-stage-gold-bg);
    color: var(--c-stage-gold-soft);
}

.mini-op__text {
    font-size: var(--fs-20);
}

.dial-list {
    margin-top: var(--sp-3);
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.dial-row {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
    padding: var(--sp-2);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
}

.dial-row__avatar {
    width: 68rpx;
    height: 68rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg);
    overflow: hidden;
    display: flex;
    align-items: center;
    justify-content: center;
}

.dial-row__img {
    width: 100%;
    height: 100%;
}

.dial-row__init {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.dial-row__main {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 2rpx;
}

.dial-row__name {
    font-size: var(--fs-md);
    color: var(--c-stage-ink);
    font-weight: var(--fw-medium);
}

.dial-row__role {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-3);
}

.dial-row__btn {
    padding: 10rpx var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg);
    color: var(--c-stage-gold-soft);
    display: flex;
    align-items: center;
    gap: 6rpx;
}

.dial-row__btn-text {
    font-size: var(--fs-xs);
    font-weight: var(--fw-medium);
}

.kin-side {
    display: flex;
    gap: 4rpx;
    padding: 4rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
}

.kin-side__item {
    padding: 4rpx var(--sp-2);
    border-radius: var(--r-pill);
}

.kin-side__item.is-on {
    background: var(--c-stage-gold-grad);
}

.kin-side__t {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-2);
}

.kin-side__item.is-on .kin-side__t {
    color: var(--c-stage-on-gold);
    font-weight: var(--fw-semibold);
}

.kin-chips {
    margin-top: var(--sp-3);
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: var(--sp-2);
}

.kin-chip {
    padding: var(--sp-1) var(--sp-2) var(--sp-1) var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
    color: var(--c-stage-ink);
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.kin-chip__main {
    flex: 1;
    min-width: 0;
    padding: var(--sp-1) 0;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-1);
}

.kin-chip__text {
    font-size: var(--fs-xs);
    font-weight: var(--fw-medium);
}

.kin-chip__share {
    flex-shrink: 0;
    height: 52rpx;
    margin: 0;
    padding: 0 var(--sp-2);
    line-height: 1;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
    color: var(--c-stage-gold-soft);
    font-size: var(--fs-20);
    font-weight: var(--fw-medium);
    display: flex;
    align-items: center;
    justify-content: center;
}

.kin-chip__share::after {
    border: none;
}

.mem-badge {
    padding: 4rpx var(--sp-2);
    border-radius: var(--r-pill);
    font-size: var(--fs-20);
    color: var(--c-stage-ink-2);
    background: var(--c-stage-surface-2);
}

.mem-badge.is-published {
    color: var(--c-stage-success);
    background: var(--c-stage-success-bg);
}

.mem-badge.is-draft {
    color: var(--c-stage-gold-soft);
    background: var(--c-stage-gold-bg);
}

.mem-body {
    margin-top: var(--sp-3);
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}

.mem-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: var(--sp-2);
}

.mem-photo {
    position: relative;
    height: 150rpx;
    border-radius: var(--r-sm);
    overflow: hidden;
    background: var(--c-stage-surface-2);
}

.mem-photo__img {
    width: 100%;
    height: 100%;
}

.mem-photo__del {
    position: absolute;
    top: 8rpx;
    right: 8rpx;
    width: 36rpx;
    height: 36rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-mask);
    color: var(--c-stage-ink);
    display: flex;
    align-items: center;
    justify-content: center;
}

.mem-photo--add {
    border: 1rpx dashed var(--c-stage-line-strong);
    color: var(--c-stage-gold-soft);
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 6rpx;
}

.mem-photo__add-text {
    font-size: var(--fs-20);
}

.mem-ops {
    display: flex;
    gap: var(--sp-2);
}

.mem-btn {
    flex: 1;
    height: 80rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
    display: flex;
    align-items: center;
    justify-content: center;
}

.mem-btn--gold {
    flex: 2;
    background: var(--c-stage-gold-grad);
    border-color: transparent;
}

.mem-btn--share {
    margin: 0;
    padding: 0;
    line-height: 1;
    background: var(--c-stage-gold-bg);
    border-color: var(--c-stage-gold-border);
}

.mem-btn--share::after {
    border: none;
}

.mem-btn--share .mem-btn__text {
    color: var(--c-stage-gold-soft);
}

.mem-btn__text {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.mem-btn__text--dark {
    color: var(--c-stage-on-gold);
}

.quiet {
    display: block;
    margin-top: var(--sp-2);
    font-size: var(--fs-xs);
    color: var(--c-stage-ink-3);
}
</style>
