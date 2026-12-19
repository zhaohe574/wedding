<template>
    <div class="pv-user" :class="{ 'is-dark': previewTheme === 'dark' }">
        <div class="pv-user__nav">
            <span class="pv-user__title">我的</span>
        </div>

        <div class="pv-user__scroll">
            <!-- 用户信息：页面固定内容（/v2/me 驱动），不可装修 -->
            <div class="pv-user__profile">
                <div class="profile__avatar">{{ previewIdentity === 'staff' ? '王' : '林' }}</div>
                <div class="profile__txt">
                    <div class="profile__name">
                        {{ previewIdentity === 'staff' ? '王澈 · 服务人员' : '林晨' }}
                        <el-icon :size="12"><Edit /></el-icon>
                    </div>
                    <div class="profile__sub">
                        {{
                            previewIdentity === 'staff'
                                ? '主持人 · 今日有 1 场服务'
                                : effectiveHasWedding
                                  ? '准新人 · 婚期 2026-12-20'
                                  : '准新人 · 还没预约档期'
                        }}
                    </div>
                </div>
            </div>

            <!-- 婚期卡片：V11 规则 —— 已预约新人即使关闭倒计时装饰，系统入口与双人胶囊仍强制保留 -->
            <div
                class="pv-block pv-user__card-wrap"
                :class="{ 'is-active': isActive('wedding-countdown') }"
                @click="select('wedding-countdown')"
            >
                <span v-if="isActive('wedding-countdown')" class="pv-block__tag">婚期卡片</span>
                <div v-if="effectiveHasWedding || countdown.enabled === 1" class="cd">
                    <button v-if="previewIdentity === 'guest'" class="cd__toggle" @click.stop="toggleState">
                        {{ cardState === 'empty' ? '预览已预约' : '预览未预约' }}
                    </button>
                    <div v-if="effectiveHasWedding" class="cd__v11-couple">
                        <span>
                            {{
                                previewIdentity === 'solo'
                                    ? '林晨 · ＋ 邀请另一半'
                                    : '林晨 ∞ 陈曦 · 双人筹备'
                            }}
                        </span>
                        <span v-if="countdown.enabled === 0" class="cd__v11-lock">系统保留入口</span>
                    </div>
                    <div class="cd__label">
                        {{
                            previewIdentity === 'wedding_day'
                                ? 'WEDDING DAY · 今日仪式'
                                : countdown.label
                        }}
                    </div>

                    <template v-if="!effectiveHasWedding">
                        <div class="cd__empty-title">{{ countdown.empty_title }}</div>
                        <div class="cd__empty-desc">{{ countdown.empty_desc }}</div>
                        <div class="cd__action">{{ countdown.empty_action_text }}</div>
                    </template>

                    <template v-else>
                        <div v-if="previewIdentity === 'wedding_day'" class="cd__num-row">
                            <span class="cd__empty-title">就是今天</span>
                            <span class="cd__unit">点击查看今日流程与团队</span>
                        </div>
                        <div v-else-if="countdown.enabled === 1" class="cd__num-row">
                            <span class="cd__num">26</span>
                            <span class="cd__unit">{{ countdown.unit_text }}</span>
                        </div>
                        <div v-else class="cd__num-row">
                            <span class="cd__empty-title">我们的婚礼</span>
                            <span class="cd__unit">2026-12-20（倒计时装饰已关）</span>
                        </div>
                        <div v-if="countdown.show_progress === 1" class="cd__progress">
                            <div class="cd__progress-head">
                                <span>筹备进度</span>
                                <span class="cd__progress-value">60%</span>
                            </div>
                            <div class="cd__progress-bar">
                                <span
                                    v-for="seg in 5"
                                    :key="seg"
                                    class="cd__seg"
                                    :class="{ 'is-done': seg <= 3, 'is-current': seg === 4 }"
                                />
                            </div>
                            <div class="cd__nodes">
                                <span
                                    v-for="(step, index) in milestones"
                                    :key="step.label"
                                    class="cd__node"
                                    :class="{ 'is-done': index < 3, 'is-current': index === 3 }"
                                >
                                    <i class="cd__dot" />
                                    <span class="cd__node-label">{{ step.label }}</span>
                                    <span v-if="step.date" class="cd__node-date">{{ step.date }}</span>
                                </span>
                            </div>
                        </div>
                        <div class="cd__foot">
                            <span>还有 3 项待确认 ›</span>
                            <span class="cd__venue">云庭酒店</span>
                        </div>
                    </template>
                </div>
                <div v-else class="cd cd--hidden">已关闭：仅隐藏未预约引导，已预约新人入口仍保留</div>
            </div>

            <!-- 四格资产：页面固定内容 -->
            <div class="pv-user__metrics">
                <div v-for="m in metrics" :key="m.key" class="metric">
                    <span class="metric__value">{{ m.value }}</span>
                    <span class="metric__label">{{ m.label }}</span>
                </div>
            </div>

            <!-- 我的订单 -->
            <div class="panel">
                <div class="panel__head">
                    <span class="panel__title">我的订单</span>
                    <span class="panel__more">全部订单 ›</span>
                </div>
                <div class="orders">
                    <div v-for="o in orders" :key="o.key" class="order-cell">
                        <div class="order-cell__icon">
                            <el-icon :size="16"><component :is="o.icon" /></el-icon>
                            <span
                                v-if="o.count > 0"
                                class="order-cell__badge"
                                :class="{ 'order-cell__badge--urgent': o.urgent }"
                                >{{ o.count }}</span
                            >
                        </div>
                        <span class="order-cell__label">{{ o.label }}</span>
                    </div>
                </div>
                <div v-if="previewIdentity !== 'staff'" class="order-tip">
                    <span class="order-tip__text">有 1 项已完成服务待评价 · 去评价 ›</span>
                </div>
            </div>

            <!-- 我的服务：quick-entry 实时配置 -->
            <div
                v-if="quick.enabled === 1 && quickRows.length"
                class="pv-block panel pv-user__services"
                :class="{ 'is-active': isActive('quick-entry') }"
                @click="select('quick-entry')"
            >
                <span v-if="isActive('quick-entry')" class="pv-block__tag">快捷入口</span>
                <div class="panel__head">
                    <span class="panel__title">{{ quick.title }}</span>
                </div>
                <div
                    v-for="(row, i) in quickRows"
                    :key="row.key || row.title + i"
                    class="row"
                    :class="{ 'row--last': i === quickRows.length - 1 }"
                >
                    <div class="row__txt">
                        <span class="row__label">{{ row.title }}</span>
                        <span v-if="row.subtitle" class="row__sub">{{ row.subtitle }}</span>
                    </div>
                    <div class="row__right">
                        <span v-if="quickValue(row)" class="row__value">
                            {{ quickValue(row) }}
                        </span>
                        <span class="row__arrow">›</span>
                    </div>
                </div>
            </div>

            <div
                v-else
                class="pv-block pv-user__hidden"
                :class="{ 'is-active': isActive('quick-entry') }"
                @click="select('quick-entry')"
            >
                <span v-if="isActive('quick-entry')" class="pv-block__tag">快捷入口</span>
                已关闭或列表为空：真机不显示「{{ quick.title }}」面板
            </div>

            <!-- 更多 -->
            <div class="panel">
                <div class="panel__head">
                    <span class="panel__title">更多</span>
                </div>
                <div
                    v-for="(row, i) in moreRows"
                    :key="row.key"
                    class="row"
                    :class="{ 'row--last': i === moreRows.length - 1 }"
                >
                    <div class="row__txt">
                        <div class="row__head">
                            <span class="row__label">{{ row.label }}</span>
                            <span v-if="row.tag" class="row__tag">{{ row.tag }}</span>
                        </div>
                        <span v-if="row.sub" class="row__sub">{{ row.sub }}</span>
                    </div>
                    <div class="row__right">
                        <span v-if="row.badge && row.badge > 0" class="row__badge">
                            {{ row.badge > 99 ? '99+' : row.badge }}
                        </span>
                        <span class="row__arrow">›</span>
                    </div>
                </div>
            </div>

            <div class="pv-user__ver">{{ brand?.name || '婚礼纪' }} · V1.0.0</div>
        </div>

        <!-- 自定义 tabbar -->
        <div class="pv-user__tabbar">
            <div v-for="tab in tabs" :key="tab.key" class="tab" :class="{ 'tab--active': tab.active }">
                <el-icon :size="18"><component :is="tab.icon" /></el-icon>
                <span class="tab__label">{{ tab.label }}</span>
            </div>
        </div>
    </div>
</template>

<script lang="ts" setup>
import {
    Calendar,
    ChatDotRound,
    CircleCheck,
    Clock,
    Edit,
    Headset,
    HomeFilled,
    UserFilled,
    Wallet
} from '@element-plus/icons-vue'
import {
    type DecoratePreviewIdentity,
    isDecorateLinkConfigured,
    normalizeQuickEntryContent,
    normalizeWeddingCountdownContent
} from '@shared/contracts/decorate'
import { computed, ref } from 'vue'

const props = defineProps<{
    /** 当前页的组件数据（编辑态草稿） */
    widgets: any[]
    /** 当前选中的组件下标 */
    selected?: number
    /** 品牌名，用于底部版本串 */
    brand?: { name?: string } | null
    /** V11 五态预览身份 */
    previewIdentity?: DecoratePreviewIdentity
    /** V11 深浅视觉切换 */
    previewTheme?: 'light' | 'dark'
}>()

const emit = defineEmits<{ (e: 'select', index: number): void }>()

const indexOf = (name: string) => props.widgets.findIndex((item) => item?.name === name)
const isActive = (name: string) => indexOf(name) === props.selected

function select(name: string) {
    const index = indexOf(name)
    if (index >= 0) emit('select', index)
}

const weddingWidget = computed(() =>
    props.widgets.find((item) => item?.name === 'wedding-countdown')
)
const countdown = computed(() => normalizeWeddingCountdownContent(weddingWidget.value?.content))

const quickWidget = computed(() => props.widgets.find((item) => item?.name === 'quick-entry'))
const quick = computed(() => normalizeQuickEntryContent(quickWidget.value?.content))
const quickRows = computed(() =>
    quick.value.data.filter(
        (item) => item.is_show === '1' && item.title.trim() && isDecorateLinkConfigured(item.link)
    )
)

/** 快捷入口路径归一化：去 query 后优先按路由识别业务语义，兼容正式机拼音 key */
function normalizeQuickPath(path?: string) {
    return String(path || '').split('?')[0].trim()
}

/**
 * 路径优先的语义归一：先按归一化路由匹配，匹配不到再回退 row.key。
 * 与真机 resolveEntryKey 同口径，正式机拼音 key（pingjia / shouhou / shezhi）也能命中样例统计。
 */
function resolveQuickKey(row: { key?: string; link?: { path?: string } }) {
    const p = normalizeQuickPath(row.link?.path)
    if (p === '/packages/pkg-order/pages/review/list') return 'review'
    if (p === '/packages/pkg-service/pages/aftersale/index') return 'aftersale'
    if (p === '/packages/pkg-user/pages/favorite/favorite') return 'favorite'
    if (p === '/packages/pkg-user/pages/activity/activity') return 'activity'
    if (p === '/packages/pkg-order/pages/waitlist/waitlist') return 'waitlist'
    if (p === '/pages/order/order') return 'schedule'
    if (p === '/packages/pkg-service/pages/questionnaire/detail') return 'questionnaire'
    if (p === '/packages/pkg-user/pages/settings/settings') return 'settings'
    if (p === '/pages/message/message') return 'message'
    return String(row.key || '')
        .trim()
        .toLowerCase()
}

/** 样例数量只看认识的语义，避免给自定义入口编数据 */
function quickValue(row: { key?: string; link?: { path?: string } }) {
    const semantic = resolveQuickKey(row)
    if (semantic === 'review') return '1 项待评'
    if (semantic === 'aftersale') return '1 条处理中'
    if (semantic === 'favorite') return '12'
    if (semantic === 'activity') return '3 场待参加'
    if (semantic === 'waitlist') return '1'
    if (semantic === 'schedule') return effectiveHasWedding.value ? '12.20 已锁档' : ''
    if (semantic === 'questionnaire') return '1 份待填'
    if (semantic === 'settings') return props.previewTheme === 'dark' ? '深色模式' : ''
    if (semantic === 'message') return '2 条未读'
    return ''
}

/** 预览专用：在「未填婚期 / 有婚期」两种真实状态间切换 */
const cardState = ref<'empty' | 'filled'>('empty')
function toggleState() {
    cardState.value = cardState.value === 'empty' ? 'filled' : 'empty'
}
const effectiveHasWedding = computed(() => {
    if (
        props.previewIdentity === 'solo' ||
        props.previewIdentity === 'dual' ||
        props.previewIdentity === 'wedding_day'
    ) {
        return true
    }
    if (props.previewIdentity === 'staff') return false
    return cardState.value === 'filled'
})

/** 与真机同序的 5 个里程碑（带精简日期）；示例完成 3 个（60%） */
const milestones = [
    { label: '锁定档期', date: '09.12' },
    { label: '新人问卷', date: '09.20' },
    { label: '尾款结清', date: '10.18' },
    { label: '婚礼当天', date: '12.20' },
    { label: '服务完成', date: '' }
]

/** 四格与订单、服务行都是页面固定内容；数值用样例，不代表真实用户 */
const metrics = [
    { key: 'favorite', label: '收藏', value: '12' },
    { key: 'waitlist', label: '候补', value: '1' },
    { key: 'activity', label: '活动', value: '3' },
    { key: 'message', label: '消息', value: '2' }
]

const orders = [
    { key: 'confirm', label: '待确认', count: 1, urgent: false, icon: Clock },
    { key: 'pay', label: '待支付', count: 1, urgent: true, icon: Wallet },
    { key: 'service', label: '待服务', count: 2, urgent: false, icon: Calendar },
    { key: 'doing', label: '服务中', count: 1, urgent: false, icon: CircleCheck },
    { key: 'refund', label: '售后', count: 0, urgent: false, icon: Headset }
]

const INTERACT_ENTRY_PATH = '/packages/pkg-wedding/pages/interact-shake/index'
const WALLET_PATH = '/packages/pkg-user/pages/wallet/wallet'
const SETTINGS_PATH = '/packages/pkg-user/pages/settings/settings'

interface MoreRow {
    key: string
    label: string
    sub?: string
    tag?: string
    badge?: number
}

/** 「更多」清单与真机 moreRows 同构：按装修配置去重，设置入口始终兜底 */
const moreRows = computed<MoreRow[]>(() => {
    const rows: MoreRow[] = []
    const quickPaths =
        quick.value.enabled === 1
            ? quickRows.value.map((item) => normalizeQuickPath(item.link?.path))
            : []

    if (props.previewIdentity === 'staff') {
        rows.push({ key: 'workbench', label: '服务人员工作台', tag: '工作人员', badge: 3 })
    }

    rows.push({
        key: 'wedding-claim',
        label: '认领 / 加入婚礼',
        sub:
            props.previewIdentity === 'dual'
                ? '已绑定共同婚礼 · 查看成员'
                : effectiveHasWedding.value
                  ? '单人筹备 · 管理或邀请'
                  : '输入伴侣或代办邀请口令'
    })

    if (!quickPaths.includes(INTERACT_ENTRY_PATH)) {
        rows.push({
            key: 'wedding-interact',
            label: '婚礼现场互动',
            sub: '扫码入场 · 查看中奖领奖码'
        })
    }

    if (!quickPaths.includes(WALLET_PATH)) {
        rows.push({ key: 'wallet', label: '我的钱包' })
    }

    rows.push({ key: 'notice', label: '通知与提醒', badge: 2 })

    if (quick.value.enabled !== 1 || !quickPaths.includes(SETTINGS_PATH)) {
        rows.push({ key: 'settings', label: '设置' })
    }

    rows.push(
        { key: 'service', label: '客服与帮助' },
        { key: 'about', label: '关于' + (props.brand?.name || '婚礼纪') }
    )

    return rows
})

const tabs = [
    { key: 'home', label: '首页', icon: HomeFilled, active: false },
    { key: 'feed', label: '动态', icon: ChatDotRound, active: false },
    { key: 'query', label: '档期', icon: Calendar, active: false },
    { key: 'user', label: '我的', icon: UserFilled, active: true }
]
</script>

<style lang="scss" scoped>
@use './preview-tokens.scss' as *;

.pv-user {
    --pv-rpx: 0.5px;
    position: absolute;
    inset: 0;
    display: flex;
    flex-direction: column;
    overflow: hidden;
    /* 顶部暖渐变与背景自然融合，Profile 不再压在白卡上 */
    background: linear-gradient(180deg, #f5eddd 0%, #faf6ee 220px);
    font-family: $font-sans;
    -webkit-font-smoothing: antialiased;

    &__nav {
        position: sticky;
        top: 0;
        z-index: 6;
        display: flex;
        align-items: center;
        justify-content: center;
        height: 88px;
        padding: 44px 94px 0;
        box-sizing: border-box;
        background: linear-gradient(180deg, rgba(245, 237, 221, 0.96) 0%, rgba(245, 237, 221, 0.72) 100%);
        backdrop-filter: blur(10px);
    }

    &__title {
        font-size: $fs-lg;
        font-weight: 600;
        line-height: 1.25;
        color: $ink;
    }

    &__scroll {
        flex: 1;
        min-height: 0;
        overflow-y: auto;
        padding-bottom: 12px;
    }

    &__profile {
        display: flex;
        align-items: center;
        gap: 12px;
        padding: 18px 21px 8px;
    }

    &__card-wrap {
        padding: 8px 21px 0;
    }

    &__metrics {
        display: grid;
        grid-template-columns: repeat(4, 1fr);
        margin: 14px 21px 0;
        padding: 4px 0 2px;
    }

    &__ver {
        margin: 18px 0 8px;
        text-align: center;
        font-size: 10px;
        color: $ink-3;
    }

    &__hidden {
        margin: 12px 21px 0;
        padding: 16px;
        border: 1px dashed $line-strong;
        border-radius: $r-md;
        background: rgba(24, 22, 20, 0.04);
        font-size: 12px;
        color: $ink-2;
    }

    &__tabbar {
        flex: none;
        z-index: 7;
        display: grid;
        grid-template-columns: repeat(4, 1fr);
        height: 56px;
        border-top: 1px solid $line;
        background: rgba(255, 253, 248, 0.98);
        backdrop-filter: blur(10px);
    }
}

/* ---------------- 选中态 ---------------- */
.pv-block {
    position: relative;

    &::after {
        content: '';
        position: absolute;
        inset: 0;
        border: 1px dashed transparent;
        pointer-events: none;
        z-index: 8;
    }

    &:hover::after {
        border-color: rgba(64, 158, 255, 0.65);
    }

    &.is-active::after {
        border: 1px solid #409eff;
    }

    &__tag {
        position: absolute;
        top: 4px;
        right: 6px;
        z-index: 9;
        padding: 1px 6px;
        border-radius: 4px;
        background: #409eff;
        color: #fff;
        font-size: 10px;
        line-height: 16px;
    }
}

.profile {
    &__avatar {
        display: flex;
        align-items: center;
        justify-content: center;
        width: 48px;
        height: 48px;
        border-radius: 50%;
        background: $surface-2;
        color: $ink;
        font-family: $font-serif;
        font-size: 20px;
    }

    &__txt {
        min-width: 0;
    }

    &__name {
        display: flex;
        align-items: center;
        gap: 4px;
        font-size: 18px;
        font-weight: 600;
        color: $ink;
    }

    &__sub {
        margin-top: 4px;
        font-size: 12px;
        color: $ink-2;
    }
}

.cd {
    position: relative;
    padding: 18px;
    border: 1px solid $line-strong;
    border-radius: $r-md;
    background: $ink;

    &__toggle {
        position: absolute;
        top: 8px;
        right: 8px;
        padding: 2px 8px;
        border: 1px solid rgba(255, 255, 255, 0.28);
        border-radius: $r-pill;
        background: rgba(255, 255, 255, 0.08);
        color: $on-dark-2;
        font-size: 10px;
        cursor: pointer;
    }

    &__label {
        padding-right: 58px;
        font-family: $font-serif;
        font-size: 12px;
        letter-spacing: 0.2em;
        color: $on-dark-2;
    }

    &__num-row {
        display: flex;
        align-items: baseline;
        gap: 6px;
        margin-top: 9px;
    }

    &__num {
        font-family: $font-serif;
        font-size: 36px;
        line-height: 1;
        color: $on-dark;
        font-variant-numeric: tabular-nums;
    }

    &__unit {
        font-size: 12px;
        letter-spacing: 0.06em;
        color: $on-dark-2;
    }

    &__foot {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        margin-top: 12px;
        font-size: 12px;
        color: $on-dark-2;
    }

    &__progress {
        margin-top: 14px;
        padding-top: 12px;
        border-top: 1px solid rgba(255, 255, 255, 0.1);
    }

    &__progress-head {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        gap: 8px;
        font-size: 10px;
        letter-spacing: 0.08em;
        color: rgba(255, 255, 255, 0.55);
    }

    &__progress-value {
        font-family: $font-serif;
        font-size: 16px;
        color: $brand-soft;
        font-variant-numeric: tabular-nums;
    }

    &__progress-bar {
        display: flex;
        gap: 4px;
        margin-top: 8px;
    }

    &__seg {
        flex: 1;
        height: 3px;
        border-radius: $r-pill;
        background: rgba(255, 255, 255, 0.14);

        &.is-done {
            background: $brand-soft;
        }

        &.is-current {
            background: linear-gradient(90deg, $brand-soft 0%, rgba(217, 190, 130, 0.4) 100%);
        }
    }

    &__nodes {
        display: flex;
        justify-content: space-between;
        gap: 3px;
        margin-top: 8px;
    }

    &__node {
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 2px;
        font-size: 9px;
        line-height: 1.3;
        white-space: nowrap;
        color: rgba(255, 255, 255, 0.35);

        &.is-done {
            color: rgba(217, 190, 130, 0.85);
        }

        &.is-current {
            color: $brand-soft;
        }
    }

    &__dot {
        width: 4px;
        height: 4px;
        border-radius: $r-pill;
        background: currentColor;
        flex: none;
    }

    &__node-label {
        line-height: 1.3;
    }

    &__node-date {
        font-family: $font-serif;
        font-size: 8px;
        line-height: 1.2;
        letter-spacing: 0.02em;
        color: currentColor;
        opacity: 0.7;
        white-space: nowrap;
        font-variant-numeric: tabular-nums;
    }

    &__venue {
        flex: none;
        color: $brand-soft;
    }

    &__empty-title {
        margin-top: 8px;
        font-size: 16px;
        font-weight: 500;
        color: $on-dark;
    }

    &__empty-desc {
        margin-top: 6px;
        font-size: 12px;
        line-height: 1.6;
        color: $on-dark-2;
    }

    &__action {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        margin-top: 10px;
        padding: 0 14px;
        height: 30px;
        border-radius: $r-pill;
        background: $brand;
        color: $ink;
        font-size: 12px;
        font-weight: 500;
    }

    &--hidden {
        display: flex;
        align-items: center;
        justify-content: center;
        height: 88px;
        border-style: dashed;
        background: rgba(24, 22, 20, 0.06);
        color: $ink-2;
        font-size: 12px;
    }
}

.metric {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 3px;

    &__value {
        font-family: $font-serif;
        font-size: 20px;
        color: $ink;
        font-variant-numeric: tabular-nums;
    }

    &__label {
        font-size: 11px;
        color: $ink-2;
    }
}

.panel {
    margin: 12px 21px 0;
    border: 1px solid $line;
    border-radius: $r-md;
    background: $surface;

    &__head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        padding: 13px 14px 0;
    }

    &__head + .row {
        margin-top: 8px;
    }

    &__title {
        font-size: 14px;
        font-weight: 600;
        color: $ink;
    }

    &__more {
        font-size: 11px;
        color: $ink-3;
    }
}

.orders {
    display: grid;
    grid-template-columns: repeat(5, 1fr);
    padding: 14px 4px 16px;
}

.order-tip {
    display: flex;
    align-items: center;
    justify-content: center;
    margin: -6px 12px 12px;
    padding: 8px 10px;
    border: 1px solid $line-strong;
    border-radius: $r-sm;
    background: $brand-bg;

    &__text {
        font-size: 11px;
        line-height: 1.4;
        letter-spacing: 0.02em;
        color: $brand-text;
    }
}

.order-cell {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 6px;

    &__icon {
        position: relative;
        display: flex;
        align-items: center;
        justify-content: center;
        width: 28px;
        height: 28px;
        color: $ink-2;
    }

    &__badge {
        position: absolute;
        top: -5px;
        right: -2px;
        min-width: 0;
        height: auto;
        padding: 0 1px;
        border-radius: 0;
        background: transparent;
        color: $brand-text;
        font-size: 9px;
        font-weight: 600;
        line-height: 1.2;
        text-align: center;

        &--urgent {
            background: transparent;
            color: #a33b2c;
        }
    }

    &__label {
        font-size: 11px;
        color: $ink-2;
    }
}

.row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 8px 14px;
    min-height: 46px;
    box-sizing: border-box;
    border-top: 1px solid $line;

    &:first-of-type {
        margin-top: 10px;
    }

    &--last {
        border-bottom: none;
    }

    &__txt {
        display: flex;
        flex-direction: column;
        gap: 2px;
        min-width: 0;
    }

    &__head {
        display: flex;
        align-items: center;
        gap: 6px;
        min-width: 0;
    }

    &__label {
        font-size: 13px;
        color: $ink;
    }

    &__tag {
        flex: none;
        height: 15px;
        padding: 0 5px;
        border: 1px solid $line-strong;
        border-radius: 3px;
        background: $brand-bg;
        color: $brand-text;
        font-size: 10px;
        line-height: 13px;
        letter-spacing: 0.05em;
    }

    &__sub {
        font-size: 11px;
        line-height: 1.3;
        color: $ink-3;
    }

    &__right {
        display: flex;
        align-items: center;
        gap: 8px;
        flex: none;
    }

    &__value {
        font-size: 11px;
        color: $ink-3;
    }

    &__badge {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 17px;
        height: 17px;
        padding: 0 5px;
        box-sizing: border-box;
        border-radius: $r-pill;
        background: #a33b2c;
        color: #ffffff;
        font-size: 10px;
        font-weight: 600;
        line-height: 1;
        font-variant-numeric: tabular-nums;
    }

    &__arrow {
        font-size: 18px;
        line-height: 1;
        color: $ink-3;
    }
}

.tab {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 3px;
    color: $ink-3;

    &--active {
        color: $ink;
    }

    &__label {
        font-size: 10px;
    }
}

.pv-user.is-dark {
    background: #141210;
    color: #f4efe6;

    .pv-user__nav {
        background: linear-gradient(180deg, rgba(20, 18, 16, 0.96) 0%, rgba(20, 18, 16, 0.78) 100%);
    }

    .pv-user__title {
        color: #f4efe6;
    }

    .row__tag {
        background: #2d2518;
        border-color: #614e2e;
        color: #e0c180;
    }

    .row__badge {
        background: #f08b7d;
        color: #181614;
    }

    .cd__node-date {
        opacity: 0.75;
    }

    .order-tip {
        background: #2d2518;
        border-color: #614e2e;
    }

    .order-tip__text {
        color: #e0c180;
    }
}

.cd__v11-couple {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 6px;
    margin-bottom: 8px;
    font-size: 11px;
    color: #d9be82;
}

.cd__v11-lock {
    padding: 1px 6px;
    border-radius: 999px;
    background: rgba(217, 190, 130, 0.18);
    font-size: 10px;
}
</style>
