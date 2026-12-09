<template>
    <page-shell title="专属备婚空间" bg="page" :show-back="true">
        <view v-if="loading" class="hub hub--skeleton">
            <view class="sk sk--hero" />
            <view class="sk sk--card" />
            <view class="sk sk--duo" />
        </view>

        <view v-else-if="errorText && !hub" class="hub hub--empty">
            <text class="empty__title">空间暂时打不开</text>
            <text class="empty__desc">{{ errorText }}</text>
            <view class="empty__btn" hover-class="is-pressed" @tap="load">重新加载</view>
        </view>

        <view v-else class="hub">
            <!-- 婚礼信息卡 -->
            <view class="hero">
                <text class="hero__eyebrow">OUR WEDDING DAY</text>
                <view class="hero__names">
                    <text class="hero__name">{{ groomName }}</text>
                    <text class="hero__amp">&</text>
                    <text class="hero__name">{{ brideName }}</text>
                </view>

                <view class="hero__date-row">
                    <text class="hero__date">{{ dateText || '婚期待定' }}</text>
                    <text v-if="daysLeft !== null" class="hero__count">{{
                        daysLeft > 0 ? `还有 ${daysLeft} 天` : '就是今天'
                    }}</text>
                </view>

                <view v-if="venue" class="hero__venue">
                    <tn-icon name="location" :size="24" class="hero__venue-ic" />
                    <text class="hero__venue-text">{{ venue }}</text>
                </view>

                <view v-if="team.length" class="team">
                    <view v-for="member in team" :key="member.staff_id || member.role" class="team__i">
                        <image
                            v-if="member.avatar"
                            class="team__avatar"
                            :src="imgUrl(member.avatar)"
                            mode="aspectFill"
                        />
                        <view v-else class="team__avatar team__avatar--text">
                            <text class="team__initial">{{ (member.name || '师').slice(0, 1) }}</text>
                        </view>
                        <text class="team__name ellipsis">{{ member.name || '待定' }}</text>
                        <text class="team__role">{{ member.role_label }}</text>
                    </view>
                </view>
            </view>

            <!-- 听觉彩排 & 仪式定稿 -->
            <view class="entry" hover-class="is-pressed" @tap="goRehearsal">
                <view class="entry__top">
                    <view class="entry__icon">
                        <tn-icon name="headset" :size="36" />
                    </view>
                    <view class="entry__body">
                        <text class="entry__title">听觉彩排 & 仪式定稿</text>
                        <text class="entry__desc">{{ rehearsalDesc }}</text>
                    </view>
                    <view class="entry__badge" :class="`is-${ceremonyStatus}`">
                        <text class="entry__badge-text">{{ rehearsalBadge }}</text>
                    </view>
                </view>
                <view class="entry__foot">
                    <text class="entry__stat">{{ sceneCount }} 个环节 · {{ trackCount }} 首配乐</text>
                    <tn-icon name="right" :size="22" class="entry__arrow" />
                </view>
            </view>

            <!-- 物资 / 致辞 -->
            <view class="duo">
                <view class="mini" hover-class="is-pressed" @tap="goMaterials">
                    <view class="mini__head">
                        <tn-icon name="receipt" :size="30" class="mini__ic" />
                        <text class="mini__title">备婚物资 & 贵重道具</text>
                    </view>
                    <view class="mini__num">
                        <text class="mini__num-main">{{ materialPercent }}</text>
                        <text class="mini__num-unit">%</text>
                    </view>
                    <view class="mini__bar">
                        <view class="mini__bar-fill" :style="{ width: materialPercent + '%' }" />
                    </view>
                    <text class="mini__desc"
                        >贵重道具 {{ criticalTotal }} 件 · 已绑定 {{ criticalBound }}</text
                    >
                </view>

                <view class="mini" hover-class="is-pressed" @tap="goSpeech">
                    <view class="mini__head">
                        <tn-icon name="comment" :size="30" class="mini__ic" />
                        <text class="mini__title">父母致辞 & 誓言箱</text>
                    </view>
                    <view class="mini__num">
                        <text class="mini__num-main">{{ speechSubmitted }}</text>
                        <text class="mini__num-unit">/ {{ speechTotal }}</text>
                    </view>
                    <view class="mini__bar">
                        <view class="mini__bar-fill" :style="{ width: speechPercent + '%' }" />
                    </view>
                    <text class="mini__desc">已提报份数</text>
                </view>
            </view>

            <!-- 全天时间轴进度 -->
            <view v-if="timelineTotal > 0" class="timeline-mini">
                <view class="timeline-mini__head">
                    <tn-icon name="clock" :size="26" class="timeline-mini__ic" />
                    <text class="timeline-mini__title">全天时间轴</text>
                    <text class="timeline-mini__stat"
                        >已完成 {{ timelineDone }} / {{ timelineTotal }}</text
                    >
                </view>
                <view class="mini__bar">
                    <view class="mini__bar-fill" :style="{ width: timelinePercent + '%' }" />
                </view>
            </view>

            <!-- 4 类免登录亲友切片卡 -->
            <view class="kin">
                <view class="kin__head">
                    <text class="kin__title">亲友专属卡</text>
                    <text class="kin__hint">转发或预览</text>
                </view>
                <view class="kin__grid">
                    <view v-for="card in kinCards" :key="card.role" class="kin__cell">
                        <button
                            class="kin__item"
                            open-type="share"
                            :data-role="card.role"
                            @click="pendingShareRole = card.role"
                        >
                            <text class="kin__mark">{{ card.mark }}</text>
                            <text class="kin__label">{{ card.label }}</text>
                        </button>
                        <view
                            class="kin__preview"
                            hover-class="is-pressed"
                            @tap="previewKin(card.role)"
                        >
                            <tn-icon name="eye" :size="18" />
                            <text class="kin__preview-text">预览</text>
                        </view>
                    </view>
                </view>
            </view>

            <view class="foot-space" />
        </view>
    </page-shell>
    <app-toast />
</template>

<script setup lang="ts">
/**
 * 新人专属备婚空间（免登录分享入口）。
 *
 * 访问凭证二选一：分享链接的 token（免登录）或本人订单 order_id（登录态）。
 * 页面只做入口聚合，真正的听觉彩排与定稿在 audio-rehearsal 分包页完成。
 */
import { computed, ref } from 'vue'
import { onLoad, onShareAppMessage } from '@dcloudio/uni-app'
import type { WeddingCeremonyProgramDto, WeddingKinRole } from '@shared/contracts'
import { formatDate, parseDateValue } from '@shared/utils/format'
import { getWeddingCoupleHub, getWeddingProgramDetail } from '@/api/wedding-workspace'
import type { WeddingCoupleHub } from '@/api/wedding-workspace'
import { toast } from '@/composables/useToast'

interface KinCardConfig {
    role: WeddingKinRole
    label: string
    mark: string
}

const KIN_CARDS: KinCardConfig[] = [
    { role: 'parents', label: '父母大字卡', mark: '父母' },
    { role: 'car_captain', label: '车队长导航卡', mark: '车队' },
    { role: 'bridesmaid', label: '伴娘伴郎卡', mark: '伴娘' },
    { role: 'chief', label: '亲友总管卡', mark: '总管' }
]

const token = ref('')
const orderId = ref(0)
const loading = ref(true)
const errorText = ref('')
const hub = ref<WeddingCoupleHub | null>(null)
const program = ref<WeddingCeremonyProgramDto | null>(null)
const pendingShareRole = ref<WeddingKinRole | ''>('')

const kinCards = KIN_CARDS

const groomName = computed(() => hub.value?.workspace?.groom_name || '新郎')
const brideName = computed(() => hub.value?.workspace?.bride_name || '新娘')
const venue = computed(() => hub.value?.order?.service_address || '')
const team = computed(() => hub.value?.team_cards || [])

const dateText = computed(() => {
    const date = parseDateValue(hub.value?.order?.service_date)
    if (!date) return ''
    const week = ['周日', '周一', '周二', '周三', '周四', '周五', '周六'][date.getDay()]
    return `${formatDate(date, 'YYYY.MM.DD')} ${week}`
})

const daysLeft = computed<number | null>(() => {
    const date = parseDateValue(hub.value?.order?.service_date)
    if (!date) return null
    const today = new Date()
    today.setHours(0, 0, 0, 0)
    const target = new Date(date.getFullYear(), date.getMonth(), date.getDate())
    const diff = Math.round((target.getTime() - today.getTime()) / 86400000)
    return diff >= 0 ? diff : null
})

const ceremonyStatus = computed(() => hub.value?.rehearsal?.ceremony_status || 'draft')

const rehearsalBadge = computed(() => {
    const status = ceremonyStatus.value
    if (status === 'confirmed') {
        const version = hub.value?.rehearsal?.confirmed_version || hub.value?.rehearsal?.latest_version_no || 0
        return version > 0 ? `已定稿 v${version}` : '已定稿'
    }
    if (status === 'published') return '待确认'
    return '草稿'
})

const rehearsalDesc = computed(() => {
    if (!program.value) return '铁三角正在编排，稍后可来试听'
    if (ceremonyStatus.value === 'confirmed') return '方案已签署锁定，可随时重温'
    if (ceremonyStatus.value === 'published') return '方案已发布，等待你确认定稿'
    return '逐幕试听与换歌，满意后再锁定终版'
})

const sceneCount = computed(() => program.value?.summary?.scene_count || 0)
const trackCount = computed(() => program.value?.summary?.track_count || 0)

const materialPercent = computed(() => {
    const total = Number(hub.value?.materials_summary?.total || 0)
    if (total <= 0) return 0
    const ready = Number(hub.value?.materials_summary?.ready_count || 0)
    return Math.max(0, Math.min(100, Math.round((ready / total) * 100)))
})
const criticalTotal = computed(() => Number(hub.value?.materials_summary?.critical_count || 0))
const criticalBound = computed(() =>
    Number(hub.value?.materials_summary?.critical_keeper_bound_count || 0)
)

const speechSubmitted = computed(() =>
    Number(hub.value?.speeches_summary?.submitted_count || 0)
)
const speechTotal = computed(() => Number(hub.value?.speeches_summary?.total_roles || 0))
const speechPercent = computed(() => {
    const total = speechTotal.value
    if (total <= 0) return 0
    return Math.round((speechSubmitted.value / total) * 100)
})

const timelineTotal = computed(() => Number(hub.value?.timeline_summary?.total || 0))
const timelineDone = computed(() => Number(hub.value?.timeline_summary?.done_count || 0))
const timelinePercent = computed(() => {
    const total = timelineTotal.value
    if (total <= 0) return 0
    return Math.round((timelineDone.value / total) * 100)
})

function imgUrl(url?: string) {
    if (!url) return ''
    if (/^https?:/.test(url)) return url
    const domain = (uni.getStorageSync('domain') as string) || ''
    return domain ? `${domain}${url}` : url
}

function params() {
    const payload: { token?: string; order_id?: number } = {}
    if (token.value) payload.token = token.value
    if (orderId.value) payload.order_id = orderId.value
    return payload
}

async function load() {
    loading.value = true
    try {
        hub.value = await getWeddingCoupleHub(params())
        try {
            const detail = await getWeddingProgramDetail(params())
            program.value = detail?.program || null
        } catch {
            program.value = null
        }
    } catch (err: any) {
        errorText.value = String(err?.message || '加载失败，请稍后重试')
    } finally {
        loading.value = false
    }
}

function goRehearsal() {
    const query = token.value
        ? `token=${encodeURIComponent(token.value)}`
        : `order_id=${orderId.value}`
    uni.navigateTo({
        url: `/packages/pkg-wedding/pages/audio-rehearsal/audio-rehearsal?${query}`
    })
}

function workspaceQuery() {
    return token.value
        ? `token=${encodeURIComponent(token.value)}`
        : `order_id=${orderId.value}`
}

function goMaterials() {
    uni.navigateTo({
        url: `/packages/pkg-wedding/pages/materials-speech/materials-speech?${workspaceQuery()}`
    })
}

function goSpeech() {
    uni.navigateTo({
        url: `/packages/pkg-wedding/pages/materials-speech/materials-speech?tab=speech&${workspaceQuery()}`
    })
}

/** 分享路径里可能带着 token（登录态进入时本地没有 token） */
function tokenFromSharePath(role: WeddingKinRole): string {
    const path = hub.value?.share_paths?.[role]?.path || ''
    const matched = /[?&]token=([^&]+)/.exec(path)
    return matched ? decodeURIComponent(matched[1]) : ''
}

function previewKin(role: WeddingKinRole) {
    const previewToken = token.value || tokenFromSharePath(role)
    if (!previewToken) {
        toast.info('当前没有分享令牌，请用「转发」生成卡片后再预览')
        return
    }
    uni.navigateTo({
        url: `/packages/pkg-wedding/pages/kin-role-card/kin-role-card?token=${encodeURIComponent(
            previewToken
        )}&role=${role}`
    })
}

function sharePathFor(role: WeddingKinRole): string {
    const item = hub.value?.share_paths?.[role]
    if (item?.path) return item.path
    return defaultSharePath()
}

function defaultSharePath(): string {
    const rehearsalPath = hub.value?.rehearsal?.share_path
    if (rehearsalPath) return rehearsalPath
    if (token.value) {
        return `/packages/pkg-wedding/pages/couple-hub/couple-hub?token=${encodeURIComponent(token.value)}`
    }
    return '/pages/index/index'
}

onLoad((options: any) => {
    token.value = String(options?.token || '').trim()
    orderId.value = Number(options?.order_id || 0)
    if (!token.value && !orderId.value) {
        errorText.value = '缺少访问凭证，请从订单详情或分享链接进入'
        loading.value = false
        return
    }
    load()
})

onShareAppMessage((res: any) => {
    const role = (res?.target?.dataset?.role || pendingShareRole.value) as WeddingKinRole | ''
    const card = KIN_CARDS.find((item) => item.role === role)
    const title = card
        ? `${groomName.value} & ${brideName.value} 的婚礼 · ${card.label}`
        : `${groomName.value} & ${brideName.value} 的婚礼邀请`
    return {
        title,
        path: role ? sharePathFor(role) : defaultSharePath()
    }
})
</script>

<style lang="scss" scoped>
.hub {
    padding: var(--sp-3) var(--page-gutter) 0;

    &--skeleton {
        padding-top: var(--sp-3);
    }
}

.sk {
    border-radius: var(--r-md);
    background: var(--c-surface-2);

    &--hero {
        height: 420rpx;
    }

    &--card {
        height: 190rpx;
        margin-top: var(--sp-3);
    }

    &--duo {
        height: 240rpx;
        margin-top: var(--sp-3);
    }
}

.hub--empty {
    display: flex;
    flex-direction: column;
    align-items: center;
    padding-top: 180rpx;
}

.empty {
    &__title {
        font-size: var(--fs-lg);
        font-weight: var(--fw-semibold);
        color: var(--c-ink);
    }

    &__desc {
        margin-top: var(--sp-2);
        padding: 0 var(--sp-5);
        font-size: var(--fs-xs);
        line-height: var(--lh-body);
        color: var(--c-ink-3);
        text-align: center;
    }

    &__btn {
        margin-top: var(--sp-4);
        padding: 18rpx 56rpx;
        border-radius: var(--r-pill);
        background: var(--c-ink);
        color: var(--c-ink-inverse);
        font-size: var(--fs-xs);
    }
}

/* ========== 婚礼信息卡 ========== */
.hero {
    padding: var(--sp-5) var(--sp-4);
    border-radius: var(--r-lg);
    background: linear-gradient(150deg, var(--c-dark-1) 0%, var(--c-dark-2) 70%, var(--c-dark-3) 100%);
    box-shadow: var(--shadow-card);
    position: relative;
    overflow: hidden;

    &__eyebrow {
        display: block;
        font-family: var(--font-serif);
        font-size: var(--fs-18);
        letter-spacing: 0.24em;
        color: var(--c-brand-soft);
    }

    &__names {
        display: flex;
        align-items: baseline;
        flex-wrap: wrap;
        gap: 12rpx;
        margin-top: var(--sp-3);
    }

    &__name {
        font-family: var(--font-serif);
        font-size: var(--fs-40);
        font-weight: var(--fw-medium);
        color: var(--c-on-dark);
    }

    &__amp {
        font-family: var(--font-serif);
        font-size: var(--fs-26);
        color: var(--c-brand-soft);
    }

    &__date-row {
        display: flex;
        align-items: center;
        gap: var(--sp-2);
        margin-top: var(--sp-2);
    }

    &__date {
        font-size: var(--fs-xs);
        letter-spacing: 0.04em;
        color: var(--c-on-dark-2);
    }

    &__count {
        padding: 4rpx 14rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid rgba(214, 178, 110, 0.34);
        color: var(--c-brand-soft);
        font-size: var(--fs-18);
    }

    &__venue {
        display: flex;
        align-items: center;
        gap: 10rpx;
        margin-top: var(--sp-3);
    }

    &__venue-ic {
        flex: none;
        color: var(--c-brand-soft);
    }

    &__venue-text {
        flex: 1;
        min-width: 0;
        font-size: var(--fs-xs);
        line-height: var(--lh-body);
        color: var(--c-on-dark-2);
    }
}

.team {
    display: flex;
    gap: var(--sp-4);
    margin-top: var(--sp-4);
    padding-top: var(--sp-4);
    border-top: 1rpx solid var(--c-on-dark-fill-3);

    &__i {
        display: flex;
        flex-direction: column;
        align-items: center;
        width: 120rpx;
    }

    &__avatar {
        width: 84rpx;
        height: 84rpx;
        border-radius: var(--r-pill);
        background: var(--c-dark-3);
        border: 1rpx solid rgba(214, 178, 110, 0.34);

        &--text {
            display: flex;
            align-items: center;
            justify-content: center;
        }
    }

    &__initial {
        font-family: var(--font-serif);
        font-size: var(--fs-lg);
        color: var(--c-brand-soft);
    }

    &__name {
        max-width: 120rpx;
        margin-top: 10rpx;
        font-size: var(--fs-20);
        color: var(--c-on-dark);
        text-align: center;
    }

    &__role {
        margin-top: 4rpx;
        font-size: var(--fs-18);
        color: var(--c-on-dark-2);
    }
}

/* ========== 听觉彩排入口 ========== */
.entry {
    margin-top: var(--sp-3);
    padding: var(--sp-4);
    border-radius: var(--r-lg);
    background: var(--c-surface);
    border: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-card);

    &__top {
        display: flex;
        align-items: flex-start;
        gap: var(--sp-3);
    }

    &__icon {
        flex: none;
        width: 84rpx;
        height: 84rpx;
        border-radius: var(--r-24);
        display: flex;
        align-items: center;
        justify-content: center;
        background: var(--c-brand-bg);
        color: var(--c-brand-text);
    }

    &__body {
        flex: 1;
        min-width: 0;
    }

    &__title {
        display: block;
        font-size: var(--fs-md);
        font-weight: var(--fw-semibold);
        color: var(--c-ink);
    }

    &__desc {
        display: block;
        margin-top: 8rpx;
        font-size: var(--fs-20);
        line-height: var(--lh-body);
        color: var(--c-ink-3);
    }

    &__badge {
        flex: none;
        padding: 8rpx 16rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid var(--c-primary-border);
        background: var(--c-brand-bg);
    }

    &__badge.is-published {
        border-color: var(--c-warning-border);
        background: var(--c-warning-bg);
    }

    &__badge.is-confirmed {
        border-color: var(--c-success-border);
        background: var(--c-success-bg);
    }

    &__badge-text {
        font-size: var(--fs-18);
        color: var(--c-brand-text);
    }

    &__badge.is-published &__badge-text {
        color: var(--c-warning);
    }

    &__badge.is-confirmed &__badge-text {
        color: var(--c-success);
    }

    &__foot {
        display: flex;
        align-items: center;
        justify-content: space-between;
        margin-top: var(--sp-3);
        padding-top: var(--sp-3);
        border-top: 1rpx solid var(--c-line);
    }

    &__stat {
        font-size: var(--fs-20);
        color: var(--c-ink-3);
    }

    &__arrow {
        color: var(--c-ink-3);
    }
}

/* ========== 双小卡 ========== */
.duo {
    display: flex;
    gap: var(--sp-2);
    margin-top: var(--sp-3);
}

.mini {
    flex: 1;
    min-width: 0;
    padding: var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-surface);
    border: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-card);

    &__head {
        display: flex;
        align-items: center;
        gap: 10rpx;
    }

    &__ic {
        flex: none;
        color: var(--c-brand-text);
    }

    &__title {
        flex: 1;
        min-width: 0;
        font-size: var(--fs-20);
        font-weight: var(--fw-medium);
        color: var(--c-ink);
    }

    &__num {
        display: flex;
        align-items: baseline;
        gap: 4rpx;
        margin-top: var(--sp-2);
    }

    &__num-main {
        font-family: var(--font-serif);
        font-size: var(--fs-35);
        color: var(--c-ink);
    }

    &__num-unit {
        font-size: var(--fs-18);
        color: var(--c-ink-3);
    }

    &__bar {
        height: 6rpx;
        margin-top: 14rpx;
        border-radius: var(--r-pill);
        background: var(--c-surface-2);
        overflow: hidden;
    }

    &__bar-fill {
        height: 100%;
        border-radius: var(--r-pill);
        background: var(--c-brand);
        transition: width var(--dur-base) var(--ease-out);
    }

    &__desc {
        display: block;
        margin-top: 10rpx;
        font-size: var(--fs-18);
        color: var(--c-ink-3);
    }
}

/* ========== 全天时间轴 ========== */
.timeline-mini {
    margin-top: var(--sp-2);
    padding: var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-surface);
    border: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-card);

    &__head {
        display: flex;
        align-items: center;
        gap: 10rpx;
    }

    &__ic {
        flex: none;
        color: var(--c-brand-text);
    }

    &__title {
        flex: 1;
        min-width: 0;
        font-size: var(--fs-20);
        font-weight: var(--fw-medium);
        color: var(--c-ink);
    }

    &__stat {
        font-size: var(--fs-18);
        color: var(--c-ink-3);
    }
}

/* ========== 亲友卡 ========== */
.kin {    margin-top: var(--sp-3);
    padding: var(--sp-4) var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-surface);
    border: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-card);

    &__head {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        padding: 0 var(--sp-1);
    }

    &__title {
        font-size: var(--fs-md);
        font-weight: var(--fw-semibold);
        color: var(--c-ink);
    }

    &__hint {
        font-size: var(--fs-18);
        color: var(--c-ink-3);
    }

    &__grid {
        display: flex;
        gap: var(--sp-2);
        margin-top: var(--sp-3);
    }

    &__cell {
        flex: 1;
        min-width: 0;
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 8rpx;
    }

    &__item {
        width: 100%;
        box-sizing: border-box;
        display: flex;
        flex-direction: column;
        align-items: center;
        padding: 18rpx 8rpx;
        border-radius: var(--r-sm);
        background: var(--c-brand-bg);
        border: 1rpx solid var(--c-primary-border);
        line-height: 1.2;

        &::after {
            border: none;
        }
    }

    &__mark {
        font-family: var(--font-serif);
        font-size: var(--fs-25);
        color: var(--c-brand-text);
    }

    &__label {
        margin-top: 8rpx;
        font-size: var(--fs-18);
        color: var(--c-ink-2);
        text-align: center;
    }

    &__preview {
        display: inline-flex;
        align-items: center;
        gap: 4rpx;
        padding: 4rpx 12rpx;
        color: var(--c-ink-3);
    }

    &__preview-text {
        font-size: var(--fs-17);
    }
}

.foot-space {
    height: var(--sp-6);
}
</style>
