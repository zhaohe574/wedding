<template>
    <tn-popup
        v-model="visible"
        open-direction="bottom"
        bg-color="transparent"
        :radius="0"
        :safe-area-inset-bottom="false"
    >
        <view class="djs">
            <view class="djs__head">
                <view class="djs__seg">
                    <view
                        class="djs__seg-item"
                        :class="{ 'is-on': mode === 'solar' }"
                        hover-class="is-pressed"
                        aria-role="button"
                        aria-label="公历"
                        @tap="switchMode('solar')"
                    >
                        <text class="djs__seg-text">公历</text>
                    </view>
                    <view
                        class="djs__seg-item"
                        :class="{ 'is-on': mode === 'lunar' }"
                        hover-class="is-pressed"
                        aria-role="button"
                        aria-label="农历"
                        @tap="switchMode('lunar')"
                    >
                        <text class="djs__seg-text">农历</text>
                    </view>
                </view>
                <view
                    class="djs__close hit-88"
                    hover-class="is-pressed"
                    aria-role="button"
                    aria-label="关闭"
                    @tap="close"
                >
                    <tn-icon name="close" :size="28" />
                </view>
            </view>

            <!-- 公历 / 农历拆成两个 picker-view（v-if / v-else）：
                 同实例换列会让 mp-weixin 残留上一次的 column index，拆开渲染最稳。 -->
            <picker-view
                v-if="mode === 'solar'"
                class="djs__pv"
                :indicator-style="PICKER_INDICATOR_STYLE"
                :mask-style="PICKER_MASK_STYLE"
                :value="solarValue"
                @change="onSolarChange"
                @pickstart="picking = true"
                @pickend="picking = false"
            >
                <picker-view-column>
                    <view v-for="y in solarYears" :key="y" class="djs__pv-item">{{ y }}年</view>
                </picker-view-column>
                <picker-view-column>
                    <view v-for="m in 12" :key="m" class="djs__pv-item">{{ m }}月</view>
                </picker-view-column>
                <picker-view-column>
                    <view v-for="d in solarDayCount" :key="d" class="djs__pv-item">{{ d }}日</view>
                </picker-view-column>
            </picker-view>
            <picker-view
                v-else
                class="djs__pv"
                :indicator-style="PICKER_INDICATOR_STYLE"
                :mask-style="PICKER_MASK_STYLE"
                :value="lunarValue"
                @change="onLunarChange"
                @pickstart="picking = true"
                @pickend="picking = false"
            >
                <picker-view-column>
                    <view
                        v-for="(label, i) in lunarYearLabels"
                        :key="lunarYears[i]"
                        class="djs__pv-item"
                    >
                        {{ label }}
                    </view>
                </picker-view-column>
                <picker-view-column>
                    <view
                        v-for="(m, i) in lunarMonths"
                        :key="`${m.month}-${m.isLeap ? 1 : 0}-${i}`"
                        class="djs__pv-item"
                    >
                        {{ m.label }}
                    </view>
                </picker-view-column>
                <picker-view-column>
                    <view v-for="d in lunarDayCount" :key="d" class="djs__pv-item">
                        {{ lunarDayName(d) }}
                    </view>
                </picker-view-column>
            </picker-view>

            <view class="djs__preview">
                <text class="djs__preview-text" :class="{ 'is-warn': outOfRange }">
                    {{ rangeHint || previewText }}
                </text>
            </view>

            <view class="djs__foot">
                <base-button
                    text="定位到该日"
                    variant="ink"
                    size="lg"
                    block
                    :disabled="outOfRange || picking || !currentSolarDate"
                    @click="onConfirm"
                />
            </view>
        </view>
    </tn-popup>
</template>

<script setup lang="ts">
/**
 * 查档期 · 日期定位抽屉。
 *
 * 公历 / 农历共用一个三列滚轮，切换历法时把当前指向的那一天换算过去，同一天不跳丢。
 * 只负责「选到哪一天」，范围校验在提交前给出提示并禁用按钮；
 * 真正的可选性（提前期 / 已满）仍由页面与月历判断。
 */
import { computed, ref, watch } from 'vue'
import {
    getLunarMonthsOfYear,
    lunarToSolar,
    solarStrToLunar,
    solarToLunar,
    type LunarMonthOption
} from '@/utils/lunar'

const props = withDefaults(
    defineProps<{
        open: boolean
        initialMode?: 'solar' | 'lunar'
        /** 当前已选公历日期 YYYY-MM-DD */
        selected: string
        /** 最早可订日 YYYY-MM-DD */
        minSelectable: string
        /** 最晚可查日 YYYY-MM-DD */
        maxDate: string
    }>(),
    {
        initialMode: 'solar'
    }
)

const emit = defineEmits<{
    (e: 'update:open', v: boolean): void
    (e: 'pick', date: string): void
}>()

const WEEK = ['周日', '周一', '周二', '周三', '周四', '周五', '周六']
const PICKER_INDICATOR_STYLE =
    'height: 84rpx; border-top: 1rpx solid var(--c-line-strong); border-bottom: 1rpx solid var(--c-line-strong);'
const PICKER_MASK_STYLE =
    'background-image: linear-gradient(180deg, rgba(var(--c-surface-float-rgb), 0.96), rgba(var(--c-surface-float-rgb), 0.42)), linear-gradient(0deg, rgba(var(--c-surface-float-rgb), 0.96), rgba(var(--c-surface-float-rgb), 0.42));'
const DAY_NAMES = [
    '初一',
    '初二',
    '初三',
    '初四',
    '初五',
    '初六',
    '初七',
    '初八',
    '初九',
    '初十',
    '十一',
    '十二',
    '十三',
    '十四',
    '十五',
    '十六',
    '十七',
    '十八',
    '十九',
    '二十',
    '廿一',
    '廿二',
    '廿三',
    '廿四',
    '廿五',
    '廿六',
    '廿七',
    '廿八',
    '廿九',
    '三十'
]

const visible = computed({
    get: () => props.open,
    set: (v: boolean) => emit('update:open', v)
})

const mode = ref<'solar' | 'lunar'>('solar')
const picking = ref(false)
const solarValue = ref<number[]>([0, 0, 0])
const lunarValue = ref<number[]>([0, 0, 0])

function pad(n: number) {
    return String(n).padStart(2, '0')
}

function clamp(n: number, min: number, max: number) {
    return Math.min(max, Math.max(min, n))
}

function parseSolar(date: string): { y: number; m: number; d: number } | null {
    const hit = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(date || ''))
    if (!hit) return null
    return { y: Number(hit[1]), m: Number(hit[2]), d: Number(hit[3]) }
}

/** 1 起算的月份 → 该月天数 */
function daysInSolarMonth(y: number, m: number) {
    return new Date(Date.UTC(y, m, 0)).getUTCDate()
}

const minSolarYear = computed(() => parseSolar(props.minSelectable)?.y ?? new Date().getUTCFullYear())
const maxSolarYear = computed(() => parseSolar(props.maxDate)?.y ?? minSolarYear.value)
const solarYears = computed(() => {
    const list: number[] = []
    for (let y = minSolarYear.value; y <= maxSolarYear.value; y++) list.push(y)
    return list.length ? list : [minSolarYear.value]
})

const minLunarYear = computed(
    () => solarStrToLunar(props.minSelectable)?.year ?? minSolarYear.value
)
const maxLunarYear = computed(() => solarStrToLunar(props.maxDate)?.year ?? minLunarYear.value)
const lunarYears = computed(() => {
    const list: number[] = []
    for (let y = minLunarYear.value; y <= maxLunarYear.value; y++) list.push(y)
    return list.length ? list : [minLunarYear.value]
})
/** 年列文案一次算好：干支年取自该农历年年中，避免滚动时逐项重复换算 */
const lunarYearLabels = computed(() =>
    lunarYears.value.map((y) => `${y}年 ${solarToLunar(y, 6, 1)?.gzYear || ''}`.trim())
)

const curSolarYear = computed(() => solarYears.value[solarValue.value[0]] ?? minSolarYear.value)
const curSolarMonth = computed(() => clamp((solarValue.value[1] ?? 0) + 1, 1, 12))
const solarDayCount = computed(() => daysInSolarMonth(curSolarYear.value, curSolarMonth.value))
const curSolarDay = computed(() => clamp((solarValue.value[2] ?? 0) + 1, 1, solarDayCount.value))

const curLunarYear = computed(() => lunarYears.value[lunarValue.value[0]] ?? minLunarYear.value)
const lunarMonths = computed<LunarMonthOption[]>(() => getLunarMonthsOfYear(curLunarYear.value))
const curLunarMonth = computed<LunarMonthOption | undefined>(
    () => lunarMonths.value[clamp(lunarValue.value[1] ?? 0, 0, Math.max(0, lunarMonths.value.length - 1))]
)
const lunarDayCount = computed(() => curLunarMonth.value?.days ?? 29)
const curLunarDay = computed(() => clamp((lunarValue.value[2] ?? 0) + 1, 1, lunarDayCount.value))

const currentSolarDate = computed(() => {
    if (mode.value === 'solar') {
        return `${curSolarYear.value}-${pad(curSolarMonth.value)}-${pad(curSolarDay.value)}`
    }
    const month = curLunarMonth.value
    if (!month) return ''
    return lunarToSolar(curLunarYear.value, month.month, curLunarDay.value, month.isLeap)?.date || ''
})

const currentSolar = computed(() => parseSolar(currentSolarDate.value))

const weekdayText = computed(() => {
    const p = currentSolar.value
    if (!p) return ''
    return WEEK[new Date(Date.UTC(p.y, p.m - 1, p.d)).getUTCDay()]
})

const previewText = computed(() => {
    const p = currentSolar.value
    if (!p) return ''
    if (mode.value === 'solar') {
        const lunar = solarStrToLunar(currentSolarDate.value)
        if (!lunar) return ''
        return `农历 ${lunar.gzYear}年 ${lunar.monthName}${lunar.dayName} · ${weekdayText.value}`
    }
    return `公历 ${p.y}年${p.m}月${p.d}日 ${weekdayText.value}`
})

const rangeHint = computed(() => {
    const date = currentSolarDate.value
    if (!date) return ''
    if (date < props.minSelectable) {
        const p = parseSolar(props.minSelectable)
        return p ? `早于最早可订日 ${p.m}.${p.d}` : ''
    }
    if (date > props.maxDate) {
        const p = parseSolar(props.maxDate)
        return p ? `晚于最晚可查日 ${p.y}.${p.m}.${p.d}` : ''
    }
    return ''
})

const outOfRange = computed(() => !!rangeHint.value)

function lunarDayName(day: number): string {
    return DAY_NAMES[day - 1] || ''
}

function indexOfClamped(list: number[], value: number): number {
    const idx = list.indexOf(value)
    if (idx >= 0) return idx
    if (!list.length) return 0
    return value < list[0] ? 0 : list.length - 1
}

function solarValueOf(date: string): number[] {
    const p = parseSolar(date) || parseSolar(props.minSelectable) || { y: minSolarYear.value, m: 1, d: 1 }
    const yi = indexOfClamped(solarYears.value, p.y)
    const y = solarYears.value[yi] ?? minSolarYear.value
    const mi = clamp(p.m - 1, 0, 11)
    const di = clamp(p.d - 1, 0, daysInSolarMonth(y, mi + 1) - 1)
    return [yi, mi, di]
}

function lunarValueOf(date: string): number[] {
    const lunar = solarStrToLunar(date)
    if (!lunar) return [0, 0, 0]
    const yi = indexOfClamped(lunarYears.value, lunar.year)
    const months = getLunarMonthsOfYear(lunarYears.value[yi])
    let mi = months.findIndex((m) => m.month === lunar.month && m.isLeap === lunar.isLeap)
    if (mi < 0) mi = 0
    const di = clamp(lunar.day - 1, 0, (months[mi]?.days ?? 29) - 1)
    return [yi, mi, di]
}

/** 打开时按 initialMode 定位，同时把另一历法也同步到同一天，首次切换不跳 */
watch(
    () => props.open,
    (open) => {
        if (!open) return
        mode.value = props.initialMode
        solarValue.value = solarValueOf(props.selected)
        lunarValue.value = lunarValueOf(props.selected)
        picking.value = false
    },
    { immediate: true }
)

function switchMode(next: 'solar' | 'lunar') {
    if (next === mode.value) return
    const date = currentSolarDate.value
    mode.value = next
    picking.value = false
    if (!date) return
    if (next === 'solar') solarValue.value = solarValueOf(date)
    else lunarValue.value = lunarValueOf(date)
}

function onSolarChange(e: any) {
    const raw = Array.isArray(e?.detail?.value) ? e.detail.value.map(Number) : []
    const yi = clamp(raw[0] ?? solarValue.value[0] ?? 0, 0, solarYears.value.length - 1)
    const y = solarYears.value[yi] ?? minSolarYear.value
    const mi = clamp(raw[1] ?? solarValue.value[1] ?? 0, 0, 11)
    const di = clamp(raw[2] ?? solarValue.value[2] ?? 0, 0, daysInSolarMonth(y, mi + 1) - 1)
    solarValue.value = [yi, mi, di]
}

function onLunarChange(e: any) {
    const raw = Array.isArray(e?.detail?.value) ? e.detail.value.map(Number) : []
    const yi = clamp(raw[0] ?? lunarValue.value[0] ?? 0, 0, lunarYears.value.length - 1)
    const months = getLunarMonthsOfYear(lunarYears.value[yi])
    const mi = clamp(raw[1] ?? lunarValue.value[1] ?? 0, 0, Math.max(0, months.length - 1))
    const di = clamp(raw[2] ?? lunarValue.value[2] ?? 0, 0, (months[mi]?.days ?? 29) - 1)
    lunarValue.value = [yi, mi, di]
}

function close() {
    emit('update:open', false)
}

function onConfirm() {
    const date = currentSolarDate.value
    if (!date || outOfRange.value) return
    emit('pick', date)
    close()
}
</script>

<style lang="scss" scoped>
.djs {
    background: var(--c-surface-float);
    border-radius: var(--r-48) var(--r-48) 0 0;
    box-shadow: var(--shadow-sheet);
    padding: var(--sp-2) var(--sp-4) calc(var(--sp-4) + var(--safe-bottom));

    &__head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        padding: var(--sp-2) 0;
    }

    &__seg {
        display: flex;
        align-items: center;
        padding: 6rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid var(--c-line);
        background: var(--c-bg);
    }

    &__seg-item {
        height: 56rpx;
        padding: 0 var(--sp-3);
        border-radius: var(--r-pill);
        border: 1rpx solid transparent;
        box-sizing: border-box;
        display: flex;
        align-items: center;
        justify-content: center;

        &.is-on {
            background: var(--c-active-bg);
            border-color: var(--c-active-border);
        }
    }

    &__seg-text {
        font-size: var(--fs-25);
        line-height: var(--lh-none);
        color: var(--c-ink-3);
    }

    &__seg-item.is-on &__seg-text {
        color: var(--c-active-fg);
        font-weight: var(--fw-semibold);
    }

    &__close {
        width: 56rpx;
        height: 56rpx;
        display: flex;
        align-items: center;
        justify-content: center;
        border-radius: var(--r-pill);
        color: var(--c-ink-3);
    }

    &__pv {
        height: 420rpx;
        background: var(--c-surface-float);
    }

    &__pv-item {
        height: 84rpx;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: var(--fs-26);
        line-height: var(--lh-none);
        color: var(--c-ink);
    }

    &__preview {
        min-height: 64rpx;
        padding: var(--sp-2) 0;
        display: flex;
        align-items: center;
        justify-content: center;
    }

    &__preview-text {
        font-size: var(--fs-23);
        line-height: var(--lh-body);
        color: var(--c-ink-2);
        text-align: center;

        &.is-warn {
            color: var(--c-warning);
        }
    }

    &__foot {
        padding-top: var(--sp-2);
    }
}
</style>
