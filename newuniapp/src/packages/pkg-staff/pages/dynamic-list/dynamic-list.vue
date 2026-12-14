<template>
    <page-shell
        title="我的动态"
        bg="page"
        :show-back="true"
        :pull-refresh="true"
        @refresh="onRefresh"
        @reach-bottom="onReachBottomLoad"
    >
        <staff-guard
            v-if="!guardAllowed"
            :phase="guardPhase"
            :reason="guardReason"
            :error="guardError"
            @retry="onGuardRetry"
            @action="onGuardAction"
        />

        <view v-else class="page-wrap dyn">
            <view class="sum">
                <view v-for="s in summaryRows" :key="s.key" class="sum__item">
                    <text class="sum__num t-num">{{ s.value }}</text>
                    <text class="sum__label">{{ s.label }}</text>
                </view>
            </view>

            <!-- 发布入口：放内容区而不是 nav-right（message.vue 踩过窄屏压字坑，别挪回导航）；
                 灰度关闭（feature_switch.staff_center_write=0）时整个隐藏 -->
            <view v-if="canWrite" class="action page-pad">
                <view
                    hover-class="is-pressed"
                    class="action__btn"
                    aria-role="button"
                    aria-label="发布动态"
                    @tap="goPublish"
                >
                    <tn-icon name="add" :size="24" class="action__icon" />
                    <text class="action__text">发布动态</text>
                </view>
            </view>
            <view v-else class="gate page-pad">
                <text class="gate__text">内容发布功能灰度中，暂未开放</text>
            </view>

            <view class="tabs page-pad">
                <chip-group
                    :items="TABS.map((t) => ({ label: t.label, value: t.key }))"
                    :model-value="active"
                    @change="switchTab"
                />
            </view>

            <view v-if="phase === 'loading' || phase === 'idle'" class="page-pad">
                <base-skeleton :rows="3" variant="card" />
            </view>

            <base-empty
                v-else-if="phase === 'error'"
                status="error"
                :error-kind="view?.errorKind || 'unknown'"
                :error-text="view?.title"
                :desc="view?.desc"
                :primary-action="view?.primaryAction"
                fixed
                @primary="onPrimary"
                @retry="reload"
            />

            <base-empty
                v-else-if="phase === 'empty'"
                status="empty"
                empty-text="还没有发布动态"
                desc="点击上方「发布动态」，审核通过后展示在小程序动态页"
                fixed
            />

            <view v-else class="page-pad list">
                <view class="list__items" :class="{ stagger: staggerIn, 'is-in': staggerIn }">
                    <base-card
                        v-for="(item, index) in list"
                        :key="item.id"
                        compact
                        :style="{ '--i': index }"
                    >
                        <view class="head">
                            <text class="head__type">{{ item.dynamic_type_desc || '动态' }}</text>
                            <status-tag
                                :label="statusLabel(item)"
                                :tone="statusTone(item.status)"
                                size="sm"
                            />
                        </view>
                        <text class="content ellipsis-2">{{ item.content || '（无正文）' }}</text>
                        <view class="foot">
                            <text class="foot__time t-num">{{ item.create_time || '' }}</text>
                            <text class="foot__hint">{{ item.status_hint || '' }}</text>
                        </view>
                        <text v-if="rejectText(item)" class="reason">{{ rejectText(item) }}</text>
                        <!-- 卡片操作：待审/已发布可编辑；删除全状态可用（showModal 二次确认）。
                             灰度关闭时写操作隐藏，但已发布动态仍可转发 -->
                        <view v-if="canWrite || canShareDynamic(item)" class="ops">
                            <view
                                v-if="canWrite && canEdit(item)"
                                hover-class="is-pressed"
                                class="ops__btn"
                                :aria-label="`编辑动态：${item.title || ''}`"
                                @tap="goEdit(item)"
                            >
                                <text class="ops__text">编辑</text>
                            </view>
                            <view
                                v-if="canWrite"
                                hover-class="is-pressed"
                                class="ops__btn"
                                :aria-label="`删除动态：${item.title || ''}`"
                                @tap="onDelete(item)"
                            >
                                <text class="ops__text ops__text--danger">删除</text>
                            </view>
                            <button
                                v-if="canShareDynamic(item)"
                                class="ops__btn ops__btn--share"
                                open-type="share"
                                :data-dynamic-id="item.id"
                                :data-dynamic-title="item.title || item.content || ''"
                                :data-dynamic-cover="dynamicCover(item)"
                                @tap.stop
                            >
                                <tn-icon name="share" :size="22" />
                                <text class="ops__text ops__text--brand">转发</text>
                            </button>
                        </view>
                    </base-card>
                </view>

                <load-more :status="loadMoreStatus" @retry="loadMore" />
            </view>
        </view>
        <app-toast />
    </page-shell>
</template>

<script setup lang="ts">
/**
 * 服务人员：我的动态。
 *
 * P0 已开放动态的发布/编辑/删除（/staff_center/dynamicAdd|dynamicEdit|dynamicDelete），
 * 内容均走审核流：提交后为待审核态，删除需二次确认。
 * 写入口受 feature_switch.staff_center_write 灰度控制（关闭时隐藏入口与操作行）。
 * 用户端「浏览」动态的页面在 pkg-catalog/case-list；这里管理的是自己发布的。
 */
import { computed, onUnmounted, ref, watch } from 'vue'
import { onLoad, onShareAppMessage, onShow } from '@dcloudio/uni-app'
import { DynamicStatus, DYNAMIC_STATUS_NAME_MAP } from '@shared/contracts'
import { getStaffDynamicList, staffDynamicDelete } from '@/api/staff-center'
import StaffGuard from '../../components/staff-guard/staff-guard.vue'
import { useStaffGuard } from '@/composables/useStaffGuard'
import { usePagedList } from '@/composables/usePagedList'
import { useStaffWriteGate } from '@/composables/useStaffWriteGate'
import { resolveErrorView } from '@/utils/resolveErrorView'
import { navigate } from '@/utils/link'
import { toast } from '@/composables/useToast'
import { haptic } from '@/utils/haptics'
import { schemeColor } from '@/utils/scheme-color'
import { buildShare } from '@/utils/share'
import { STAFF_DETAIL_PATH } from '@/utils/share-lock'

const TABS = [
    { key: '', label: '全部' },
    { key: DynamicStatus.PENDING, label: '待审核' },
    { key: DynamicStatus.PUBLISHED, label: '已发布' },
    { key: DynamicStatus.OFFLINE, label: '已下架' },
    { key: DynamicStatus.REJECTED, label: '已拒绝' }
]

const STATUS_TONE: Record<DynamicStatus, 'warning' | 'success' | 'neutral' | 'danger'> = {
    [DynamicStatus.PENDING]: 'warning',
    [DynamicStatus.PUBLISHED]: 'success',
    [DynamicStatus.OFFLINE]: 'neutral',
    [DynamicStatus.REJECTED]: 'danger'
}

/** 可编辑状态：待审（改后重新排队）与已发布（改后重新审核）；已拒绝回编辑页重提也常见，一并放开 */
const EDITABLE_STATUS: ReadonlySet<DynamicStatus> = new Set([
    DynamicStatus.PENDING,
    DynamicStatus.PUBLISHED
])

const { canWrite } = useStaffWriteGate()
const {
    guardPhase,
    guardReason,
    guardError,
    guardAllowed,
    guardStaffId,
    verify,
    onGuardRetry,
    onGuardAction
} = useStaffGuard(() => init(true))

const active = ref<string | number>('')
const rawError = ref<unknown>(null)
const view = computed(() => resolveErrorView(rawError.value as any, { hasForm: false }))

const summary = ref<Record<string, number>>({})
const summaryRows = computed(() => [
    { key: 'total', label: '总数', value: summary.value.total ?? 0 },
    { key: 'published', label: '已发布', value: summary.value.published_count ?? 0 },
    { key: 'pending', label: '待审核', value: summary.value.pending_count ?? 0 },
    { key: 'offline', label: '已下架', value: summary.value.offline_count ?? 0 }
])

const targetId = ref(0)
const query = computed(() => ({
    target_id: targetId.value || undefined,
    status: active.value === '' ? '' : Number(active.value)
}))

const { list, phase, loadMoreStatus, reload, loadMore, refresh } = usePagedList<any>({
    fetcher: async (q) => {
        const res: any = await getStaffDynamicList(q as any)
        if (Number((q as any).page) === 1 && res?.summary) summary.value = res.summary
        return res
    },
    query,
    onError: (e) => {
        rawError.value = e
    }
})

function statusTone(v: number) {
    return (
        (STATUS_TONE as Record<number, 'success' | 'warning' | 'danger' | 'neutral'>)[Number(v)] ||
        'warning'
    )
}

/** 状态文案：后端 status_desc 优先，缺省用契约 NAME_MAP（新状态后端先行时前端不显示 undefined） */
function statusLabel(item: any) {
    return (
        item?.status_desc ||
        (DYNAMIC_STATUS_NAME_MAP as Record<number, string>)[Number(item?.status)] ||
        '待审核'
    )
}

/** 拒绝原因：优先 status_reason，兜底 audit_remark（两端字段名历史上不一致） */
function rejectText(item: any) {
    return String(item?.status_reason || item?.audit_remark || '')
}

function canEdit(item: any) {
    return EDITABLE_STATUS.has(Number(item?.status))
}

/** 已发布动态才允许转发（待审 / 已下架 / 已拒绝不对外） */
function canShareDynamic(item: any): boolean {
    return Number(item?.status) === DynamicStatus.PUBLISHED
}

/** 动态封面：显式封面 > 视频封面 > 媒体封面 > 图文首图 */
function dynamicCover(item: any): string {
    return (
        item?.cover ||
        item?.video_cover ||
        item?.media_cover ||
        (Array.isArray(item?.images) ? item.images[0] : '') ||
        ''
    )
}

function goPublish() {
    if (!guardAllowed.value) return
    navigate({ path: '/packages/pkg-staff/pages/dynamic-publish/dynamic-publish' })
}

function goEdit(item: any) {
    if (!guardAllowed.value) return
    if (!item?.id) {
        toast.warning('动态编号缺失，请刷新后重试')
        return
    }
    navigate({
        path: '/packages/pkg-staff/pages/dynamic-publish/dynamic-publish',
        query: { id: item.id }
    })
}

function onDelete(item: any) {
    if (!guardAllowed.value) return
    if (!item?.id) {
        toast.warning('动态编号缺失，请刷新后重试')
        return
    }
    uni.showModal({
        title: '删除动态',
        content: '删除后不可恢复，确认删除这条动态？',
        confirmText: '删除',
        cancelText: '取消',
        // 删除属不可逆操作，uni.showModal 居中确认弹窗保持原生居中形态
        confirmColor: schemeColor('danger'),
        success: async (r) => {
            if (!r.confirm) return
            haptic('heavy', 'dyn-delete')
            try {
                await staffDynamicDelete({ id: Number(item.id) })
                toast.success('已删除')
                // refresh 保留旧列表直到新数据回来，不闪空屏；summary 在第 1 页响应里顺带更新
                await refresh()
            } catch (e: any) {
                // 灰度关闭 / 内容安全命中 / 其他业务拒绝：后端 msg 直接展示（写封装 silent:true）
                toast.error(String(e?.message || '删除失败，请稍后重试'))
            }
        }
    })
}

function switchTab(key: string | number) {
    if (!guardAllowed.value) return
    targetId.value = 0
    active.value = key
    reload()
}

function onPrimary() {
    const kind = view.value?.primaryAction?.kind
    if (kind === 'retry' || kind === 'refresh') {
        reload()
        return
    }
    if (kind === 'reselect' || kind === 'back') {
        uni.navigateBack()
        return
    }
    if (kind === 'login') {
        uni.navigateTo({ url: '/pages/login/login' })
    }
}

/* ---- 列表错峰入场（§3.3）：先挂 .stagger，下一拍再放 .is-in，动画才有起点 ---- */
const staggerIn = ref(false)
let staggerTimer: ReturnType<typeof setTimeout> | null = null

function playStagger(): void {
    if (staggerIn.value || staggerTimer) return
    staggerTimer = setTimeout(() => {
        staggerTimer = null
        staggerIn.value = true
    }, 40)
}

watch(
    () => list.value.length,
    (len) => {
        if (len) playStagger()
    }
)

onUnmounted(() => {
    if (staggerTimer) clearTimeout(staggerTimer)
})

let hasLoaded = false

async function init(forceGuard = false) {
    if (!(await verify(forceGuard))) return
    await reload()
    hasLoaded = true
}

onLoad((options) => {
    targetId.value = Number(options?.id || 0)
    void init()
})

onShareAppMessage((res: any) => {
    const ds = res?.target?.dataset || {}
    const dynamicId = Number(ds.dynamicId || 0)
    if (res?.from === 'button' && dynamicId > 0) {
        return buildShare({
            title: String(ds.dynamicTitle || ''),
            suffix: ' · 婚礼动态',
            path: '/packages/pkg-catalog/pages/feed-detail/feed-detail',
            query: { id: dynamicId },
            imageUrls: [String(ds.dynamicCover || '')],
            pageKey: 'feed_detail'
        })
    }
    if (guardStaffId.value <= 0) {
        return buildShare({ path: '/pages/index/index' })
    }
    return buildShare({
        path: STAFF_DETAIL_PATH,
        query: { id: guardStaffId.value, share: '1' },
        pageKey: 'staff_detail'
    })
})

onShow(() => {
    if (hasLoaded && guardAllowed.value) {
        void refresh()
    }
})

function onReachBottomLoad() {
    if (guardAllowed.value) loadMore()
}

async function onRefresh(done: () => void) {
    try {
        if (await verify(true)) await refresh()
    } finally {
        done()
    }
}
</script>

<style lang="scss" scoped>
.dyn {
    padding-bottom: calc(var(--sp-5) + var(--safe-bottom));
}

.sum {
    display: flex;
    margin: var(--sp-2) var(--sp-4) 0;
    /* 汇总条按卡片表面渲染：浅色暖影分层、暗色由 --c-card-border 描边 */
    background: var(--c-surface);
    border: 1rpx solid var(--c-card-border);
    border-radius: var(--r-md);
    box-shadow: var(--shadow-card);
    overflow: hidden;

    &__item {
        flex: 1;
        min-width: 0;
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: var(--sp-1);
        padding: var(--sp-3) 0;

        & + & {
            border-left: 1rpx solid var(--c-line);
        }
    }

    &__num {
        font-family: var(--font-serif);
        font-size: var(--fs-xl);
        font-weight: var(--fw-semibold);
        line-height: var(--lh-tight);
        color: var(--c-brand-text);
        font-variant-numeric: tabular-nums;
    }

    &__label {
        font-size: var(--fs-xs);
        color: var(--c-ink-2);
        white-space: nowrap;
    }
}

.tabs {
    padding-top: var(--sp-2);
    padding-bottom: var(--sp-2);
}

/* 发布入口行：右对齐文字按钮，88rpx 热区由 padding 保证 */
.action {
    display: flex;
    justify-content: flex-end;
    padding-top: var(--sp-1);

    &__btn {
        display: flex;
        align-items: center;
        justify-content: center;
        gap: var(--sp-1);
        min-height: 88rpx;
        padding: 0 var(--sp-3);
        border-radius: var(--r-pill);
        background: var(--c-brand-bg);
        transition: transform var(--dur-press) var(--ease-out);

        &.is-pressed {
            transform: scale(0.96);
        }
    }

    &__icon {
        color: var(--c-brand-text);
    }

    &__text {
        font-size: var(--fs-xs);
        color: var(--c-brand-text);
    }
}

/* 灰度关闭时的占位说明（入口隐藏，但让用户知道这块为什么没了） */
.gate {
    padding-top: var(--sp-1);

    &__text {
        display: block;
        text-align: right;
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
    }
}

.list {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.list__items {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);

    &__type {
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
    }
}

.content {
    display: block;
    margin-top: var(--sp-2);
    font-size: var(--fs-md);
    line-height: var(--lh-body);
    color: var(--c-ink);
}

.foot {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
    margin-top: var(--sp-2);

    &__time {
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
    }

    &__hint {
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
    }
}

.reason {
    display: block;
    margin-top: var(--sp-2);
    font-size: var(--fs-xs);
    line-height: var(--lh-body);
    color: var(--c-danger);
}

/* 卡片操作行：编辑在左，删除靠右；文字按钮热区由 min-height + padding 保证 */
.ops {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: var(--sp-2);
    margin-top: var(--sp-2);
    padding-top: var(--sp-2);
    border-top: 1rpx solid var(--c-line);

    &__btn {
        /* 相邻小按钮不叠加 .hit-88（伪元素会互相覆盖），直接把盒高做到 88rpx */
        min-height: 88rpx;
        padding: 0 var(--sp-3);
        border-radius: var(--r-pill);
        display: flex;
        align-items: center;
        justify-content: center;
        transition: transform var(--dur-press) var(--ease-out);

        &.is-pressed {
            transform: scale(0.96);
        }
    }

    &__text {
        font-size: var(--fs-xs);
        color: var(--c-ink-2);

        &--danger {
            color: var(--c-danger);
        }

        &--brand {
            color: var(--c-brand-text);
        }
    }

    /* 原生转发按钮：抹平微信默认边框与底色，与文字按钮同高同形 */
    &__btn--share {
        gap: var(--sp-1);
        margin: 0;
        border: none;
        background: transparent;
        color: var(--c-brand-text);
        line-height: var(--lh-none);

        &::after {
            border: none;
        }
    }
}

/* v10 §3.13：减弱动效下按压不缩放 */
@media (prefers-reduced-motion: reduce) {
    .action__btn,
    .ops__btn {
        transition: none;
    }

    .action__btn.is-pressed,
    .ops__btn.is-pressed {
        transform: none;
    }
}
</style>
