<template>
    <snap-sheet
        :model-value="modelValue"
        :title="sheetTitle"
        :has-foot="true"
        @update:model-value="emit('update:modelValue', $event)"
    >
        <view v-if="teamRemark" class="troster__remark">
            <text class="troster__remark-text">{{ teamRemark }}</text>
        </view>

        <view v-if="loading && !members.length" class="troster__sk">
            <base-skeleton :rows="3" variant="card" />
        </view>

        <view v-else-if="!members.length" class="troster__empty">
            <text>暂无同队成员</text>
        </view>

        <view v-else class="troster__list">
            <view
                v-for="m in members"
                :key="m.id"
                class="troster__item"
                :class="{ 'is-current': isCurrent(m) }"
                hover-class="is-pressed"
                @tap="onMemberTap(m)"
            >
                <image
                    v-if="m.avatar && !avatarFailed[m.id]"
                    class="troster__av"
                    :src="avatarUrl(m.avatar)"
                    mode="aspectFill"
                    @error="markAvatarFailed(m.id)"
                />
                <view v-else class="troster__av troster__av--txt">
                    <text class="troster__initial">{{ (m.name || '·').slice(0, 1) }}</text>
                </view>

                <view class="troster__main">
                    <view class="troster__row">
                        <text class="troster__name ellipsis">{{ m.name }}</text>
                        <staff-badge-pill
                            v-if="isLeader(m)"
                            kind="team"
                            team-role="leader"
                            label="队长"
                            size="xs"
                        />
                        <staff-badge-pill
                            v-if="m.admin_badges?.[0]"
                            :label="m.admin_badges[0].name"
                            :style-key="m.admin_badges[0].style_key"
                            :icon-key="m.admin_badges[0].icon_key"
                            size="xs"
                        />
                    </view>
                    <text v-if="memberMeta(m)" class="troster__meta ellipsis">{{
                        memberMeta(m)
                    }}</text>
                </view>

                <view class="troster__side">
                    <template v-if="isCurrent(m)">
                        <text class="troster__current">当前查看</text>
                    </template>
                    <template v-else>
                        <text v-if="memberPrice(m)" class="troster__price t-num">{{
                            memberPrice(m)
                        }}</text>
                        <view v-if="date" class="troster__state">
                            <view
                                class="troster__dot"
                                :class="{ 'is-full': m.schedule_available === false }"
                            />
                            <text>{{ m.schedule_available === false ? '已满' : '可约' }}</text>
                            <tn-icon name="right" :size="18" class="troster__arr" />
                        </view>
                    </template>
                </view>
            </view>
        </view>

        <template #foot>
            <base-button text="查看全队可约人员" variant="ink" size="md" @click="goTeamList" />
        </template>
    </snap-sheet>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { formatMoney } from '@shared/utils/format'
import { getStaffTeamRoster } from '@/api/catalog'
import type { StaffTeamRosterVO, StaffTeamRosterMemberVO } from '@/api/types/catalog'
import { regionCodeParams, regionParams, type RegionContext } from '@/utils/region'
import { saveBookingContext } from '@/utils/booking-context'
import { navigate } from '@/utils/link'
import { useAppStore } from '@/stores/app'

const props = defineProps<{
    modelValue: boolean
    teamId: number
    teamLabel?: string
    currentStaffId: number
    date: string
    region: RegionContext
}>()

const emit = defineEmits<{
    (e: 'update:modelValue', v: boolean): void
}>()

const appStore = useAppStore()

const roster = ref<StaffTeamRosterVO | null>(null)
const loading = ref(false)
const avatarFailed = ref<Record<string | number, boolean>>({})

let requestSeq = 0

const members = computed<StaffTeamRosterMemberVO[]>(() =>
    Array.isArray(roster.value?.members) ? roster.value!.members : []
)

const sheetTitle = computed(
    () => roster.value?.team?.display_name || props.teamLabel || '服务团队'
)

const teamRemark = computed(() => String(roster.value?.team?.remark || '').trim())

async function loadRoster() {
    if (!props.modelValue) return
    if (!(props.teamId > 0)) {
        roster.value = null
        loading.value = false
        return
    }
    if (roster.value && Number(roster.value.team?.id) !== Number(props.teamId)) {
        roster.value = null
    }
    const seq = ++requestSeq
    loading.value = true
    try {
        const res = await getStaffTeamRoster({
            team_id: props.teamId,
            ...(props.date ? { date: props.date } : {}),
            ...regionCodeParams(props.region)
        })
        if (seq !== requestSeq) return
        roster.value = res || null
    } catch {
        if (seq === requestSeq) roster.value = null
    } finally {
        if (seq === requestSeq) loading.value = false
    }
}

watch(
    () => [
        props.modelValue,
        props.teamId,
        props.date,
        props.region?.province_code,
        props.region?.city_code,
        props.region?.district_code
    ],
    () => {
        void loadRoster()
    },
    { immediate: true }
)

function closeSheet() {
    emit('update:modelValue', false)
}

function isLeader(member: StaffTeamRosterMemberVO) {
    return Number(member.is_leader) === 1 || member.team_role === 'leader'
}

function isCurrent(member: StaffTeamRosterMemberVO) {
    return Number(member.id) === Number(props.currentStaffId)
}

function memberMeta(member: StaffTeamRosterMemberVO) {
    const parts: string[] = []
    if (member.category_name) parts.push(String(member.category_name))
    if (member.rating !== undefined && member.rating !== null && member.rating !== '') {
        parts.push(`★ ${member.rating}`)
    }
    if (Number(member.experience_years) > 0) parts.push(`${member.experience_years} 年`)
    return parts.join(' · ')
}

function memberPrice(member: StaffTeamRosterMemberVO) {
    if (!member.has_price) return ''
    const num = Number(member.price)
    if (!Number.isFinite(num) || num <= 0) return ''
    return `¥${formatMoney(num, { thousand: true, trimZeros: true, decimals: 0 })} 起`
}

function avatarUrl(url?: string) {
    const value = String(url || '').trim()
    if (!value) return ''
    if (/^https?:/i.test(value)) return value
    const domain = String((appStore.config && (appStore.config as any).domain) || '').replace(
        /\/+$/,
        ''
    )
    return domain ? `${domain}/${value.replace(/^\/+/, '')}` : value
}

function markAvatarFailed(id: number) {
    avatarFailed.value = { ...avatarFailed.value, [id]: true }
}

function onMemberTap(member: StaffTeamRosterMemberVO) {
    if (isCurrent(member)) {
        closeSheet()
        return
    }
    saveBookingContext({ date: props.date, region: props.region })
    closeSheet()
    navigate({
        path: '/packages/pkg-catalog/pages/staff-detail/staff-detail',
        query: {
            id: member.id,
            ...(props.date ? { date: props.date } : {}),
            ...regionParams(props.region)
        }
    })
}

function goTeamList() {
    closeSheet()
    navigate({
        path: '/packages/pkg-catalog/pages/staff-list/staff-list',
        query: {
            team_id: props.teamId,
            team_name: roster.value?.team?.display_name || '',
            ...(props.date ? { date: props.date } : {}),
            ...regionParams(props.region)
        }
    })
}
</script>

<style lang="scss" scoped>
.troster__remark {
    margin-bottom: var(--sp-3);
    padding: var(--sp-2);
    border-radius: var(--r-sm);
    background: var(--c-surface-2);
}

.troster__remark-text {
    display: -webkit-box;
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 2;
    overflow: hidden;
    font-size: var(--fs-22);
    line-height: var(--lh-body);
    color: var(--c-ink-2);
}

.troster__sk {
    padding: var(--sp-1) 0;
}

.troster__empty {
    padding: var(--sp-4) 0;
    text-align: center;
    font-size: var(--fs-xs);
    color: var(--c-ink-3);
}

.troster__list {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.troster__item {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
    padding: var(--sp-3);
    border-radius: var(--r-md);
    border: 1rpx solid var(--c-line);
    background: var(--c-surface);

    &.is-current {
        border-color: var(--c-primary-border);
        background: var(--c-brand-bg);
    }
}

.troster__av {
    flex: none;
    width: 84rpx;
    height: 84rpx;
    border-radius: var(--r-pill);
    background: var(--c-neutral-bg);

    &--txt {
        display: flex;
        align-items: center;
        justify-content: center;
        background: var(--c-brand-bg);
    }
}

.troster__initial {
    font-family: var(--font-serif);
    font-size: var(--fs-lg);
    color: var(--c-brand-text);
}

.troster__main {
    flex: 1;
    min-width: 0;
}

.troster__row {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8rpx;
}

.troster__name {
    max-width: 100%;
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
}

.troster__meta {
    display: block;
    margin-top: 8rpx;
    font-size: var(--fs-22);
    color: var(--c-ink-3);
}

.troster__side {
    flex: none;
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    gap: 6rpx;
    max-width: var(--size-compact-preview);
}

.troster__current {
    padding: 4rpx 12rpx;
    border-radius: var(--r-pill);
    background: var(--c-surface-2);
    font-size: var(--fs-21);
    color: var(--c-ink-3);
}

.troster__price {
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: var(--c-brand-text);
    white-space: nowrap;
}

.troster__state {
    display: flex;
    align-items: center;
    gap: 6rpx;
    font-size: var(--fs-21);
    color: var(--c-ink-3);
    white-space: nowrap;
}

.troster__dot {
    width: 10rpx;
    height: 10rpx;
    border-radius: var(--r-pill);
    background: var(--c-success);

    &.is-full {
        background: var(--c-neutral);
    }
}

.troster__arr {
    color: var(--c-ink-3);
}
</style>
