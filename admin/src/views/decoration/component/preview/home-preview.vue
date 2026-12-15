<template>
    <div class="pv-home" :class="{ 'is-dark': previewTheme === 'dark' }">
        <div v-if="!heroImageVisible" class="pv-home__nav">
            <span class="pv-home__nav-title">{{ brand.name }}</span>
        </div>
        <!-- V11 系统锁定业务区：单人/双人备婚、婚礼当天与服务/管理预览示意 -->
        <div v-if="showSystemWeddingCard" class="pv-v11-card">
            <div class="pv-v11-card__top">
                <span class="pv-v11-card__pill">
                    {{
                        previewIdentity === 'solo'
                            ? '林晨 · ＋ 邀请另一半'
                            : previewIdentity === 'wedding_day'
                              ? '林晨 ∞ 陈曦 · 今日仪式'
                              : '林晨 ∞ 陈曦 · 双人备婚'
                    }}
                </span>
                <span class="pv-v11-card__lock">系统锁定区</span>
            </div>
            <div class="pv-v11-card__main">
                <span class="pv-v11-card__title">
                    {{ previewIdentity === 'wedding_day' ? '就是今天 · 查看今日流程' : '我们的婚礼 · 距婚期 26 天' }}
                </span>
                <span class="pv-v11-card__sub">12 月 20 日 · 云庭酒店 · 仪式终版待确认 ›</span>
            </div>
        </div>
        <div v-else-if="previewIdentity === 'staff'" class="pv-v11-staff">
            <span>工作台快捷入口 · 今日有 1 场婚礼待服务</span>
            <span class="pv-v11-card__lock">系统区</span>
        </div>
        <!-- ============ 首屏（banner） ============ -->
        <div
            class="pv-block"
            :class="{ 'is-active': selected === indexOf('banner') }"
            @click="select('banner')"
        >
            <span class="pv-block__tag">首屏主图</span>
            <div
                v-if="heroImageVisible || hasHeroCopy"
                class="hero"
                :class="{ 'hero--plain': !heroImageVisible }"
                :style="heroStyle"
            >
                <template v-if="heroImageVisible">
                    <img v-if="heroImage" class="hero__media" :src="heroImage" alt="" />
                    <div v-else class="hero__media hero__media--empty">
                        <el-icon :size="28"><Picture /></el-icon>
                        <span>未上传首屏图，真机回落到内置主图</span>
                    </div>
                    <div class="hero__scrim" />
                </template>

                <!-- 左上角不设品牌位：与真机一致，主图铺满到状态栏下，只留系统胶囊 -->
                <div v-if="hasHeroCopy" class="hero__copy">
                    <div v-if="heroText.showSlogan" class="hero__eyebrow" :style="sloganStyle">
                        {{ heroText.slogan }}
                    </div>
                    <div v-if="heroText.showTitle" class="hero__title">
                        <span v-for="(line, i) in heroText.titleLines" :key="i" :style="heroTitleStyle">
                            {{ line }}
                        </span>
                    </div>
                    <div
                        v-if="heroText.showSubtitle"
                        class="hero__scope"
                        :style="heroSubtitleStyle"
                    >
                        {{ heroText.subtitle }}
                    </div>
                    <div
                        v-if="heroText.showPrimary || heroText.showSecondary"
                        class="hero__cta"
                        :class="{ 'hero__cta--full': heroText.showPrimary && heroPrimaryFull }"
                    >
                        <div
                            v-if="heroText.showPrimary"
                            class="hero__primary"
                            :class="{ 'hero__primary--full': heroPrimaryFull }"
                            :style="heroPrimaryStyle"
                        >
                            <span>{{ heroText.primaryText }}</span>
                            <el-icon :size="heroPrimaryIconSize"><ArrowRight /></el-icon>
                        </div>
                        <div
                            v-if="heroText.showSecondary"
                            class="hero__ghost"
                            :class="{ 'hero__ghost--centered': heroText.showPrimary && heroPrimaryFull }"
                            :style="heroSecondaryStyle"
                        >
                            {{ heroText.secondaryText }}
                        </div>
                    </div>
                </div>
            </div>
            <div v-else class="hero-hidden">首屏主图与文案均已隐藏（点击配置）</div>
        </div>

        <!-- ============ 数据条（home-brand） ============ -->
        <div
            class="pv-block"
            :class="{ 'is-active': selected === indexOf('home-brand') }"
            @click="select('home-brand')"
        >
            <span class="pv-block__tag">数据条</span>
            <div
                v-if="stats.length"
                class="stats"
                :class="[`stats--${brandStyle}`, { 'stats--standalone': !heroImageVisible }]"
            >
                <div v-for="(s, i) in stats" :key="i" class="stats__item">
                    <span class="stats__value">{{ s.value }}</span>
                    <span class="stats__label">{{ s.label }}</span>
                </div>
            </div>
            <div v-else class="pv-empty">未配置统计数据，真机整块不渲染</div>
            <div v-if="isHidden('home-brand')" class="pv-hidden-mask">该组件已隐藏</div>
        </div>

        <!-- ============ 图文视频橱窗（home-media-showcase） ============ -->
        <div
            class="pv-block"
            :class="{ 'is-active': selected === indexOf('home-media-showcase') }"
            @click="select('home-media-showcase')"
        >
            <span class="pv-block__tag">图文视频橱窗</span>
            <div v-if="mediaShowcaseItems.length" class="media-showcase">
                <div
                    class="media-showcase__stage"
                    :style="{ height: `calc(${mediaShowcaseHeight} * var(--pv-rpx, 0.5px))` }"
                >
                    <img
                        v-if="currentMediaItem && currentMediaItem.image"
                        class="media-showcase__media"
                        :src="currentMediaItem.image"
                        alt=""
                    />
                    <div v-else class="media-showcase__media media-showcase__media--blank" />

                    <template v-if="currentMediaItem && currentMediaItem.type === 'video'">
                        <div class="media-showcase__scrim" />
                        <div class="media-showcase__play">
                            <div class="media-showcase__play-tri" />
                        </div>
                        <span v-if="currentMediaItem.duration" class="media-showcase__duration">
                            {{ currentMediaItem.duration }}
                        </span>
                    </template>

                    <div v-if="mediaShowcaseItems.length > 1" class="media-showcase__dots">
                        <span
                            v-for="(item, i) in mediaShowcaseItems"
                            :key="item.key"
                            class="media-showcase__dot"
                            :class="{ 'is-active': i === mediaShowcaseIndex }"
                            @click.stop="mediaShowcaseIndex = i"
                        />
                    </div>
                </div>
            </div>
            <div v-else class="pv-empty">未配置图片或视频，真机不显示本区块</div>
            <div v-if="isHidden('home-media-showcase')" class="pv-hidden-mask">该组件已隐藏</div>
        </div>

        <!-- ============ 四宫格（home-service-categories） ============ -->
        <div
            class="pv-block"
            :class="{ 'is-active': selected === indexOf('home-service-categories') }"
            @click="select('home-service-categories')"
        >
            <span class="pv-block__tag">四宫格入口</span>
            <div
                v-if="quickEntries.length"
                class="tile-grid"
                :class="[
                    `tile-grid--${categoryLayout}`,
                    { 'tile-grid--after-showcase': mediaShowcaseVisible }
                ]"
            >
                <div
                    v-for="(entry, i) in quickEntries"
                    :key="i"
                    class="tile"
                    :class="[
                        categoryLayout === 'bento' ? `tile--${entry.size}` : '',
                        { 'tile--no-image': !entry.image }
                    ]"
                    :style="tileStyleOf(entry)"
                >
                    <img v-if="entry.image" class="tile__image" :src="entry.image" alt="" />
                    <div class="tile__scrim" />
                    <div
                        class="tile__copy"
                        :class="[
                            `tile__copy--${entry.textPosition}`,
                            `tile__copy--align-${entry.textAlign}`
                        ]"
                    >
                        <div class="tile__title">{{ entry.title }}</div>
                        <span v-if="entry.subtitle" class="tile__subtitle">{{ entry.subtitle }}</span>
                        <div class="tile__line" />
                    </div>
                </div>
            </div>
            <div v-else class="pv-empty">没有可显示的入口，真机不显示本区块</div>
            <div v-if="isHidden('home-service-categories')" class="pv-hidden-mask">
                该组件已隐藏
            </div>
        </div>

        <!-- ============ 本期推荐（home-recommend） ============ -->
        <div
            class="pv-block"
            :class="{ 'is-active': selected === indexOf('home-recommend') }"
            @click="select('home-recommend')"
        >
            <span class="pv-block__tag">本期推荐</span>
            <div class="pv-section">本期推荐</div>
            <div class="pv-placeholder pv-placeholder--cards">
                <div v-for="n in 2" :key="n" class="pv-card">
                    <div class="pv-card__ph" />
                    <div class="pv-card__line" />
                    <div class="pv-card__line pv-card__line--short" />
                </div>
                <span class="pv-placeholder__note">推荐人员来自接口；关闭或无数据时整块不渲染（含区块标题）</span>
            </div>
            <div v-if="isHidden('home-recommend')" class="pv-hidden-mask">该组件已隐藏</div>
        </div>

        <!-- ============ 近期吉日（home-lucky-days） ============ -->
        <div
            class="pv-block"
            :class="{ 'is-active': selected === indexOf('home-lucky-days') }"
            @click="select('home-lucky-days')"
        >
            <span class="pv-block__tag">近期吉日</span>
            <div class="pv-section">近期吉日 · 可约情况</div>
            <div class="pv-placeholder">
                <div class="pv-darkcard">
                    <span class="pv-placeholder__note">档期数据来自接口；关闭或无数据时整块不渲染（含区块标题）</span>
                </div>
            </div>
            <div v-if="isHidden('home-lucky-days')" class="pv-hidden-mask">该组件已隐藏</div>
        </div>

        <!-- ============ 服务承诺（home-flow） ============ -->
        <div
            class="pv-block"
            :class="{ 'is-active': selected === indexOf('home-flow') }"
            @click="select('home-flow')"
        >
            <span class="pv-block__tag">服务承诺 · 时间轴</span>
            <template v-if="flowVisible">
                <div class="pv-section">{{ flowTitle }}</div>
                <div class="promise">
                    <div v-for="(it, i) in flowItems" :key="i" class="promise__row">
                        <span class="promise__tag">{{ it.tag }}</span>
                        <div class="promise__body">
                            <span class="promise__title">{{ it.title }}</span>
                            <span v-if="it.desc" class="promise__desc">{{ it.desc }}</span>
                        </div>
                    </div>
                </div>
            </template>
            <!-- 无内容时仍保留可点选区块，否则运营在预览里找不到这个组件 -->
            <div v-else class="pv-placeholder">
                <span class="pv-placeholder__note">未配置步骤或已隐藏，真机整块不渲染</span>
            </div>
            <div v-if="isHidden('home-flow')" class="pv-hidden-mask">该组件已隐藏</div>
        </div>

        <!-- ============ 页脚 ============ -->
        <div class="foot">
            <div class="foot__rule" />
            <span class="foot__text">{{ brand.slogan || brand.name }}</span>
        </div>

        <!-- ============ 弹窗广告（home-popup-ad） ============ -->
        <div
            class="pv-block pv-block--popup"
            :class="{ 'is-active': selected === indexOf('home-popup-ad') }"
            @click="select('home-popup-ad')"
        >
            <span class="pv-block__tag">首页弹窗广告</span>
            <div class="popup-card">
                <div class="popup-card__head">
                    <span class="popup-card__title">弹窗广告</span>
                    <el-tag v-if="previewIdentity === 'wedding_day'" size="small" type="warning">
                        婚礼当天自动压制
                    </el-tag>
                    <el-tag v-else-if="popupEnabled" size="small" type="success">已启用</el-tag>
                    <el-tag v-else size="small" type="info">未启用</el-tag>
                </div>
                <p class="popup-card__desc">
                    真机在首页加载后按频次弹出，会盖住整屏；这里以卡片形式展示内容，
                    避免遮挡其他组件的编辑。
                </p>
                <el-button
                    v-if="popupEnabled"
                    size="small"
                    @click.stop="emit('preview-popup')"
                    >预览弹窗效果</el-button
                >
            </div>
        </div>
    </div>
</template>

<script lang="ts" setup>
/**
 * 首页装修预览（后台自绘版）。
 *
 * 与小程序 `pages/index/index.vue` 的关系：
 *   - **几何参数同源**：所有尺寸直接抄小程序的 rpx 数字，用 `rpx()` 换算成 px；
 *   - **装驱动的部分**：banner(首屏含上浮文字) / home-brand(数据条) /
 *     home-media-showcase(图文视频橱窗，可切换素材) /
 *     home-service-categories(四宫格，含单卡高度) / home-recommend(本期推荐，仅显隐) /
 *     home-lucky-days(近期吉日，仅显隐) / home-flow(服务承诺) / home-popup-ad(弹窗)；
 *   - **兜底文案同源**：首屏文案与断行规则来自 `shared/contracts/decorate.ts`，
 *     不再在这里维护第二份 `FIXED_COPY`；
 *   - **接口内容用占位块表示**：本期推荐 / 近期吉日的内容来自接口，
 *     装修只控制「显示本区块」开关；关闭或无数据时真机整块不渲染（含标题），预览沿用同一口径。
 *   - **首屏左上角无品牌位**：与真机一致（2026-11-19 真机已移除 logo 与牌面底衬），
 *     这里也不画；品牌仍出现在首屏文案与页脚。
 *
 * 已知差异（可接受，见 docs §11）：
 *   1. 字体回落到后台所在系统的字体栈，不做 webfont；
 *   2. 不做真实图片裁切（object-fit 与小程序 aspectFill 的裁剪基准略有差异）；
 *   3. 弹窗以卡片展示，不真的盖屏；
 *   4. 所有点击不跳转（预览不产生业务行为）。
 */
import { ArrowRight, Picture } from '@element-plus/icons-vue'
import {
    type DecoratePreviewIdentity,
    HOME_FLOW_DEFAULTS,
    HOME_SERVICE_CATEGORIES_DEFAULTS,
    isDecorateLinkConfigured,
    isHomeMediaShowcaseItemValid,
    normalizeHomeMediaShowcaseContent,
    normalizeHomeServiceCategoryItem,
    resolveHomeHeroHeight,
    resolveHomeHeroPrimarySpec,
    resolveHomeHeroText
} from '@shared/contracts/decorate'
import { computed, ref, watch } from 'vue'

const props = defineProps<{
    /** 当前页的组件列表（编辑态草稿） */
    widgets: any[]
    /** 当前选中的组件下标 */
    selected: number
    /** 站点品牌（来自后台「网站信息」，用于首屏文案与页脚；首屏品牌位已移除） */
    brand: { name: string; logo: string; slogan?: string }
    /** 文件域名，用于把相对路径补成可访问地址 */
    domain: string
    /** V11 五态预览身份（仅模拟展示，不修改配置） */
    previewIdentity?: DecoratePreviewIdentity
    /** V11 深浅视觉切换 */
    previewTheme?: 'light' | 'dark'
}>()

const showSystemWeddingCard = computed(
    () =>
        props.previewIdentity === 'solo' ||
        props.previewIdentity === 'dual' ||
        props.previewIdentity === 'wedding_day'
)

const emit = defineEmits<{
    (event: 'select', index: number): void
    (event: 'preview-popup'): void
}>()

function indexOf(name: string) {
    return props.widgets.findIndex((w) => w?.name === name)
}

function contentOf(name: string): any {
    const index = indexOf(name)
    return index >= 0 ? props.widgets[index]?.content || {} : null
}

function isHidden(name: string) {
    const content = contentOf(name)
    return !!content && Number(content.enabled) === 0
}

function select(name: string) {
    const index = indexOf(name)
    if (index >= 0) emit('select', index)
}

/** 相对路径补域名；绝对地址原样返回 */
function toUrl(url?: string): string {
    const value = String(url || '').trim()
    if (!value) return ''
    if (/^https?:/i.test(value)) return value
    return props.domain ? `${props.domain.replace(/\/+$/, '')}/${value.replace(/^\/+/, '')}` : value
}

/* ---------------- banner ---------------- */
const heroImageVisible = computed(() => !isHidden('banner'))

const bannerItem = computed<any>(() => {
    const content = contentOf('banner')
    if (!content) return null
    const list = Array.isArray(content.data) ? content.data : []
    // 首屏只有一张图；关闭主图时仍要读取文案与配色，不能整块置空
    return list[0] || null
})

const heroImage = computed(() => toUrl(bannerItem.value?.image))
/** 开关 + 兜底文案 + 样式一次性解析，与小程序调用同一个纯函数 */
const heroText = computed(() =>
    resolveHomeHeroText(bannerItem.value, {
        brandName: props.brand?.name,
        brandSlogan: props.brand?.slogan
    })
)
/** 关闭首屏主图后，只要有任一文案/按钮可见，就保留纯底排版区块 */
const hasHeroCopy = computed(
    () =>
        heroText.value.showSlogan ||
        heroText.value.showTitle ||
        heroText.value.showSubtitle ||
        heroText.value.showPrimary ||
        heroText.value.showSecondary
)
/** 主标题：字号来自装修 title_font_size，颜色非空时一并覆盖 */
const heroTitleStyle = computed(() => {
    const style: Record<string, string> = {
        fontSize: `calc(${heroText.value.style.title_font_size} * var(--pv-rpx, 0.5px))`
    }
    if (heroText.value.style.title_color) style.color = heroText.value.style.title_color
    return style
})
const heroSubtitleStyle = computed(() =>
    heroText.value.style.subtitle_color ? { color: heroText.value.style.subtitle_color } : undefined
)
const sloganStyle = computed(() =>
    heroText.value.style.slogan_color ? { color: heroText.value.style.slogan_color } : undefined
)

/** 主按钮：三档几何与真机同源（resolveHomeHeroPrimarySpec），经 --pv-rpx 换算 */
const heroPrimarySpec = computed(() =>
    resolveHomeHeroPrimarySpec(heroText.value.style.primary_size)
)
const heroPrimaryFull = computed(() => heroText.value.style.primary_width === 'full')
const heroPrimaryStyle = computed(() => {
    const spec = heroPrimarySpec.value
    const style: Record<string, string> = {
        height: `calc(${spec.height} * var(--pv-rpx, 0.5px))`,
        padding: heroPrimaryFull.value
            ? `0 calc(${spec.paddingRight} * var(--pv-rpx, 0.5px))`
            : `0 calc(${spec.paddingRight} * var(--pv-rpx, 0.5px)) 0 calc(${spec.paddingLeft} * var(--pv-rpx, 0.5px))`,
        gap: `calc(${spec.gap} * var(--pv-rpx, 0.5px))`,
        fontSize: `calc(${spec.fontSize} * var(--pv-rpx, 0.5px))`
    }
    if (heroText.value.style.primary_bg_color) {
        style.backgroundColor = heroText.value.style.primary_bg_color
    }
    if (heroText.value.style.primary_text_color) {
        style.color = heroText.value.style.primary_text_color
    }
    return style
})
const heroPrimaryIconSize = computed(() => Math.round(heroPrimarySpec.value.iconSize * 0.5))
const heroSecondaryStyle = computed(() => {
    const color = heroText.value.style.secondary_color
    return color ? { color, borderBottomColor: color } : undefined
})

/**
 * 首屏高度：有图时与真机共用 resolveHomeHeroHeight；
 * 无图时按内容自适应，仅铺装修配置的背景色（留空跟随页面底色）。
 */
const heroHeight = computed(() => resolveHomeHeroHeight(contentOf('banner')))
const heroStyle = computed(() => {
    if (heroImageVisible.value) {
        return { height: `calc(${heroHeight.value} * var(--pv-rpx, 0.5px))` }
    }
    return heroText.value.style.bg_color
        ? { backgroundColor: heroText.value.style.bg_color }
        : undefined
})

/* ---------------- home-brand ---------------- */
/** 数据条材质：glass 磨砂浮层 / card 暖白卡片，与真机同字段 */
const brandStyle = computed(() => (contentOf('home-brand')?.style === 'card' ? 'card' : 'glass'))

const stats = computed<Array<{ value: string; label: string }>>(() => {
    const content = contentOf('home-brand')
    if (!content || Number(content.enabled) !== 1) return []
    const list = Array.isArray(content.stats) ? content.stats : []
    return list
        .filter((s: any) => s && s.value !== undefined && s.value !== null && s.value !== '')
        .slice(0, 3)
})

/* ---------------- home-media-showcase ---------------- */
/** 橱窗整体：高度与条目；关闭或无有效素材时整块不显示，与真机同口径 */
const mediaShowcaseContent = computed(() =>
    normalizeHomeMediaShowcaseContent(contentOf('home-media-showcase'))
)
const mediaShowcaseItems = computed(() => {
    const content = mediaShowcaseContent.value
    return content.data
        .filter(isHomeMediaShowcaseItemValid)
        .map((item, index) => ({
            key: `ms-${index}-${item.type}`,
            type: item.type,
            // 视频封面留空时回落到 image，与真机一致
            image: toUrl(item.type === 'video' ? item.poster || item.image : item.image),
            duration: item.duration
        }))
})
const mediaShowcaseHeight = computed(() => mediaShowcaseContent.value.height)
const mediaShowcaseIndex = ref(0)
const currentMediaItem = computed(
    () => mediaShowcaseItems.value[mediaShowcaseIndex.value] || mediaShowcaseItems.value[0] || null
)
const mediaShowcaseVisible = computed(
    () => mediaShowcaseContent.value.enabled === 1 && mediaShowcaseItems.value.length > 0
)

/** 列表变化（删素材/改类型）时把预览下标夹回有效范围，避免预览空白 */
watch(
    () => mediaShowcaseItems.value.length,
    (len) => {
        const max = Math.max(0, len - 1)
        if (mediaShowcaseIndex.value > max) mediaShowcaseIndex.value = max
    }
)

/* ---------------- home-service-categories ---------------- */
/** 四宫格布局：bento 错落 / grid 均分双列，与真机同字段 */
const categoryLayout = computed(() =>
    contentOf('home-service-categories')?.layout === 'grid' ? 'grid' : 'bento'
)

/** 单卡高度（rpx → 壳内 px）：0 = 跟随版式默认 */
function tileStyleOf(entry: { height: number }) {
    return entry.height > 0
        ? {
              height: `calc(${entry.height} * var(--pv-rpx, 0.5px))`,
              minHeight: '0',
              alignSelf: 'start'
          }
        : undefined
}

const quickEntries = computed(() => {
    const content = contentOf('home-service-categories')
    // 组件缺失 → 用契约默认四条兜底（与真机 QUICK_FALLBACK 同文案同路由）；
    // 显式关闭 → 整块不渲染，不能再回落
    if (!content) {
        return HOME_SERVICE_CATEGORIES_DEFAULTS.data.map((item) => ({
            title: item.title,
            subtitle: item.subtitle,
            image: '',
            size: item.size,
            textPosition: item.text_position,
            textAlign: item.text_align,
            height: 0
        }))
    }
    if (Number(content.enabled) !== 1) return []

    const list: any[] = Array.isArray(content.data) ? content.data : []
    return list
        .map((item) => normalizeHomeServiceCategoryItem(item))
        .filter(
            (item) => item.is_show === '1' && item.title && isDecorateLinkConfigured(item.link)
        )
        .map((item) => ({
            title: item.title,
            subtitle: item.subtitle,
            image: toUrl(item.image),
            size: item.size,
            textPosition: item.text_position,
            textAlign: item.text_align,
            height: item.height
        }))
})

/* ---------------- home-flow ---------------- */
const flowContent = computed<any>(() => contentOf('home-flow') || {})
const flowTitle = computed(
    () => String(flowContent.value.title || '').trim() || HOME_FLOW_DEFAULTS.title
)
const flowItems = computed<Array<{ tag: string; title: string; desc: string }>>(() => {
    if (Number(flowContent.value.enabled) === 0) return []
    const list = Array.isArray(flowContent.value.data) ? flowContent.value.data : []
    return list
        .filter(
            (item: any) =>
                item && String(item.is_show ?? '1') === '1' && String(item.title || '').trim()
        )
        .slice(0, 6)
        .map((item: any) => ({
            tag: String(item.tag || '').trim(),
            title: String(item.title || '').trim(),
            desc: String(item.desc || '').trim()
        }))
})
const flowVisible = computed(() => flowItems.value.length > 0)

/* ---------------- home-popup-ad ---------------- */
const popupEnabled = computed(() => Number(contentOf('home-popup-ad')?.enabled) === 1)
</script>

<style lang="scss" scoped>
@use './preview-tokens.scss' as *;

.pv-home {
    --pv-rpx: 0.5px;
    position: absolute;
    inset: 0;
    overflow-y: auto;
    background: $bg;
    font-family: $font-sans;
    -webkit-font-smoothing: antialiased;
}

/* 关闭首屏主图时的顶栏：与真机 nav-bar 居中常规形态同源 */
.pv-home__nav {
    display: flex;
    align-items: center;
    justify-content: center;
    height: 88px;
    padding: 44px 94px 0;
    background: $bg;
    border-bottom: 1px solid $line;
    box-sizing: border-box;
}

.pv-home__nav-title {
    font-size: $fs-lg;
    font-weight: 600;
    line-height: 1.25;
    color: $ink;
    text-align: center;
    overflow: hidden;
    white-space: nowrap;
    text-overflow: ellipsis;
}

/* ---------------- 选中态（不参与排版，只是覆盖一层描边） ---------------- */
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
        top: 0;
        left: 0;
        z-index: 9;
        padding: 1px 6px;
        font-size: 11px;
        line-height: 18px;
        color: #fff;
        background: #409eff;
        border-bottom-right-radius: 6px;
        opacity: 0;
        transition: opacity 0.15s;
        pointer-events: none;
    }

    &:hover &__tag,
    &.is-active &__tag {
        opacity: 1;
    }
}

.pv-hidden-mask {
    position: absolute;
    inset: 0;
    z-index: 7;
    display: flex;
    align-items: center;
    justify-content: center;
    background: rgba(0, 0, 0, 0.45);
    color: #fff;
    font-size: 12px;
    pointer-events: none;
}

/* ---------------- 首屏 ---------------- */
.hero-hidden {
    margin: rpx(20) rpx(38) 0;
    height: 36px;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: $r-sm;
    border: 1px dashed $line-strong;
    background: rgba(24, 22, 20, 0.03);
    color: $ink-3;
    font-size: 12px;
}

.hero {
    position: relative;
    height: rpx(1054);
    padding: 0 rpx(42);
    display: flex;
    flex-direction: column;
    justify-content: flex-end;
    overflow: hidden;
    background: $ink;

    &__media {
        position: absolute;
        inset: 0;
        width: 100%;
        height: 100%;
        object-fit: cover;

        &--empty {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 8px;
            background: #2a2622;
            color: rgba(255, 255, 255, 0.5);
            font-size: 11px;
        }
    }

    &__scrim {
        position: absolute;
        inset: 0;
        background: linear-gradient(
            180deg,
            rgba(24, 22, 20, 0.58) 0%,
            rgba(24, 22, 20, 0.16) 26%,
            rgba(24, 22, 20, 0.48) 58%,
            rgba(24, 22, 20, 0.94) 100%
        );
    }

    &__copy {
        position: relative;
        z-index: 2;
        padding-bottom: rpx(100);
    }

    &__eyebrow {
        display: block;
        font-family: $font-serif;
        font-size: $fs-xs;
        letter-spacing: 0.24em;
        color: $brand-soft;
    }

    &__title {
        margin-top: rpx(27);

        span {
            display: block;
            font-size: $fs-52;
            line-height: 1.52;
            font-weight: 500;
            letter-spacing: 0.01em;
            color: $on-dark;
        }
    }

    &__scope {
        margin-top: rpx(23);
        font-size: $fs-xs;
        letter-spacing: 0.08em;
        color: $on-dark-2;
    }

    &__cta {
        display: flex;
        align-items: center;
        gap: rpx(34);
        margin-top: rpx(50);

        &--full {
            flex-direction: column;
            align-items: stretch;
            gap: rpx(20);
        }
    }

    &__primary {
        height: rpx(88);
        padding: 0 rpx(34) 0 rpx(46);
        display: inline-flex;
        align-items: center;
        gap: rpx(12);
        border-radius: $r-pill;
        background: $surface;
        color: $ink;
        font-size: $fs-md;
        font-weight: 600;
        letter-spacing: 0.04em;

        &--full {
            display: flex;
            width: 100%;
            box-sizing: border-box;
            justify-content: center;
        }
    }

    &__ghost {
        height: rpx(85);
        display: inline-flex;
        align-items: center;
        padding: 0 rpx(8);
        font-size: $fs-xs;
        letter-spacing: 0.06em;
        color: $on-dark;
        border-bottom: 1px solid $on-dark-2;

        &--centered {
            align-self: center;
            height: rpx(64);
        }
    }

    /* 无主图模式：与小程序 1:1 对齐，纯底自适应排版 */
    &--plain {
        height: auto;
        padding: rpx(40) rpx(42) rpx(36);
        justify-content: flex-start;
        overflow: visible;
        background: $bg;

        .hero__copy {
            padding-bottom: 0;
        }

        .hero__eyebrow {
            color: $brand-text;
        }

        .hero__title {
            margin-top: 0;
        }

        .hero__eyebrow + .hero__title {
            margin-top: rpx(20);
        }

        .hero__title span {
            color: $ink;
        }

        .hero__scope {
            color: $ink-2;
        }

        .hero__cta {
            margin-top: rpx(40);
        }

        .hero__primary {
            background: $ink;
            color: #ffffff;
        }

        .hero__ghost {
            color: $ink;
            border-bottom-color: $line-strong;
        }
    }
}

/* ---------------- 数据条 ---------------- */
.stats {
    position: relative;
    z-index: 6;
    margin: rpx(-65) rpx(38) 0;
    display: flex;
    align-items: center;
    padding: rpx(35) rpx(12);
    border-radius: $r-md;
    /* 磨砂浮层：叠压首屏，靠暖调柔影而不是 1px 灰线分层 */
    background: rgba(255, 253, 248, 0.72);
    backdrop-filter: blur(18px) saturate(1.1);
    box-shadow: $shadow-glass;

    &--card {
        background: $surface;
        backdrop-filter: none;
        box-shadow: $shadow-card;
    }

    &--standalone {
        margin-top: rpx(24);
    }

    &__item {
        position: relative;
        flex: 1;
        text-align: center;

        & + &::before {
            content: '';
            position: absolute;
            left: 0;
            top: rpx(12);
            bottom: rpx(12);
            width: 1px;
            background: rgba(64, 48, 28, 0.1);
        }
    }

    &__value {
        display: block;
        font-family: $font-serif;
        font-size: $fs-40;
        font-weight: 500;
        letter-spacing: 0.01em;
        color: $ink;
        font-variant-numeric: tabular-nums;
    }

    &__label {
        display: block;
        margin-top: rpx(10);
        font-size: $fs-xs;
        color: $ink-2;
    }
}

/* ---------------- 图文视频橱窗 ---------------- */
.media-showcase {
    padding: rpx(36) rpx(42) 0;

    &__stage {
        position: relative;
        width: 100%;
        overflow: hidden;
        border-radius: $r-md;
        background: $ink;
        box-shadow: $shadow-card;
    }

    &__media {
        position: absolute;
        inset: 0;
        display: block;
        width: 100%;
        height: 100%;
        object-fit: cover;

        &--blank {
            background: linear-gradient(135deg, #211d19 0%, #14110f 100%);
        }
    }

    &__scrim {
        position: absolute;
        inset: 0;
        background: linear-gradient(180deg, rgba(24, 22, 20, 0) 42%, rgba(24, 22, 20, 0.34) 100%);
        pointer-events: none;
    }

    &__play {
        position: absolute;
        left: 50%;
        top: 50%;
        transform: translate(-50%, -50%);
        display: flex;
        align-items: center;
        justify-content: center;
        width: rpx(104);
        height: rpx(104);
        border-radius: $r-pill;
        background: rgba(20, 17, 15, 0.28);
        backdrop-filter: blur(3px);
    }

    &__play-tri {
        width: 0;
        height: 0;
        margin-left: rpx(8);
        border-left: rpx(28) solid rgba(255, 255, 255, 0.92);
        border-top: rpx(16) solid transparent;
        border-bottom: rpx(16) solid transparent;
    }

    &__duration {
        position: absolute;
        right: rpx(22);
        bottom: rpx(20);
        padding: rpx(4) rpx(12);
        border-radius: 4px;
        background: rgba(20, 17, 15, 0.42);
        font-size: 10px;
        line-height: 1;
        color: $on-dark;
    }

    &__dots {
        position: absolute;
        left: 50%;
        bottom: rpx(18);
        transform: translateX(-50%);
        display: flex;
        align-items: center;
        gap: rpx(8);
    }

    &__dot {
        width: rpx(10);
        height: rpx(10);
        border-radius: $r-pill;
        background: rgba(255, 255, 255, 0.44);
        cursor: pointer;

        &.is-active {
            width: rpx(28);
            background: rgba(255, 255, 255, 0.96);
        }
    }
}

/* ---------------- 四宫格图文入口 ---------------- */
.tile-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    align-items: start;
    gap: rpx(18);
    padding: rpx(36) rpx(42) 0;

    /* 上方有橱窗时收紧节奏，与真机 padding-top: 20rpx 一致 */
    &--after-showcase {
        padding-top: rpx(20);
    }

    /* 均分双列：所有入口同尺寸，不再按 size 跨行跨列 */
    &--grid .tile {
        grid-row: span 1;
        grid-column: span 1;
        align-self: start;
        height: rpx(168);
        min-height: 0;
    }
}

.tile {
    position: relative;
    min-width: 0;
    height: rpx(168);
    overflow: hidden;
    border-radius: $r-md;
    background: $ink;
    box-shadow: $shadow-card;
    box-sizing: border-box;

    &--large {
        grid-row: span 2;
        align-self: stretch;
        height: 100%;
        min-height: rpx(354);
    }

    &--wide {
        grid-column: span 2;
    }

    &--no-image {
        background: linear-gradient(135deg, #211d19 0%, #14110f 100%);
    }

    &__image {
        position: absolute;
        inset: 0;
        width: 100%;
        height: 100%;
        object-fit: cover;
        display: block;
    }

    &__scrim {
        position: absolute;
        inset: 0;
        background: linear-gradient(180deg, rgba(24, 22, 20, 0.2) 0%, rgba(24, 22, 20, 0.68) 100%);
        pointer-events: none;
    }

    &__copy {
        position: absolute;
        left: rpx(24);
        right: rpx(24);
        z-index: 2;
        display: flex;
        flex-direction: column;
        gap: rpx(8);

        &--top {
            top: rpx(24);
        }

        &--middle {
            top: 50%;
            transform: translateY(-50%);
        }

        &--bottom {
            bottom: rpx(22);
        }

        &--align-left {
            align-items: flex-start;
            text-align: left;
        }

        &--align-center {
            align-items: center;
            text-align: center;
        }

        &--align-right {
            align-items: flex-end;
            text-align: right;
        }
    }

    &__title {
        max-width: 100%;
        font-size: rpx(30);
        line-height: 1.25;
        font-weight: 600;
        color: $on-dark;
        overflow: hidden;
        display: -webkit-box;
        -webkit-line-clamp: 2;
        -webkit-box-orient: vertical;
        word-break: break-word;
    }

    &__subtitle {
        max-width: 100%;
        font-size: rpx(18);
        line-height: 1.25;
        font-weight: 500;
        letter-spacing: 0.06em;
        color: $brand-soft;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    &__line {
        width: rpx(42);
        height: 1px;
        border-radius: $r-pill;
        background: $brand;
    }
}

/* ---------------- 接口内容占位 ---------------- */
.pv-section {
    padding: rpx(40) rpx(42) rpx(20);
    font-size: $fs-lg;
    font-weight: 500;
    color: $ink;
}

.pv-placeholder {
    position: relative;
    margin: 0 rpx(38) rpx(20);
    padding: rpx(24);
    border: 1px dashed $line-strong;
    border-radius: $r-md;
    background: rgba(255, 253, 248, 0.6);

    &__note {
        display: block;
        margin-top: rpx(12);
        font-size: 11px;
        color: $ink-3;
        text-align: center;
    }

    &--cards {
        display: flex;
        gap: rpx(16);
        flex-wrap: wrap;
    }
}

.pv-card {
    flex: 1;
    min-width: 0;
    padding: rpx(10);
    border-radius: $r-md;
    background: $surface;
    box-shadow: $shadow-card;
    box-sizing: border-box;

    &__ph {
        height: rpx(150);
        border-radius: $r-sm;
        background: $surface-2;
    }

    &__line {
        height: rpx(14);
        margin-top: rpx(12);
        border-radius: 4px;
        background: $surface-2;

        &--short {
            width: 60%;
        }
    }
}

.pv-darkcard {
    padding: rpx(28);
    border-radius: $r-md;
    background: linear-gradient(180deg, #211d19 0%, #14110f 100%);
    box-shadow: 0 rpx(18) rpx(40) rpx(-18) rgba(0, 0, 0, 0.5);

    .pv-placeholder__note {
        margin-top: 0;
        color: rgba(255, 255, 255, 0.5);
    }
}

/* ---------------- 服务承诺（home-flow） ---------------- */
.promise {
    margin: 0 rpx(38);
    padding: 0 rpx(4);

    &__row {
        display: flex;
        gap: rpx(18);
        padding: rpx(24) 0;
        border-bottom: 1px solid $line;

        &:last-child {
            border-bottom: 0;
        }
    }

    &__tag {
        width: rpx(88);
        flex: none;
        padding-top: 2px;
        font-family: $font-serif;
        font-size: $fs-xs;
        letter-spacing: 0.08em;
        color: $brand-text;
        font-variant-numeric: tabular-nums;
    }

    &__body {
        display: flex;
        flex-direction: column;
        min-width: 0;
    }

    &__title {
        font-size: $fs-md;
        font-weight: 500;
        color: $ink;
    }

    &__desc {
        margin-top: rpx(8);
        font-size: $fs-xs;
        line-height: 1.7;
        color: $ink-2;
    }
}

/* ---------------- 页脚 ---------------- */
.foot {
    padding: rpx(50) rpx(42) rpx(16);
    text-align: center;

    &__rule {
        width: rpx(42);
        height: 1px;
        margin: 0 auto rpx(23);
        background: $brand;
    }

    &__text {
        font-family: $font-serif;
        font-size: $fs-xs;
        letter-spacing: 0.28em;
        color: $ink-3;
    }
}

/* ---------------- 弹窗卡片 ---------------- */
.pv-block--popup {
    margin: 0 rpx(38) rpx(40);
}

.popup-card {
    padding: rpx(24);
    border: 1px solid $line;
    border-radius: $r-md;
    background: $surface;

    &__head {
        display: flex;
        align-items: center;
        gap: 8px;
    }

    &__title {
        font-size: $fs-md;
        font-weight: 600;
        color: $ink;
    }

    &__desc {
        margin: 8px 0 10px;
        font-size: 11px;
        line-height: 1.7;
        color: $ink-3;
    }
}

.pv-empty {
    margin: 0 rpx(38);
    padding: rpx(24);
    border: 1px dashed $line-strong;
    border-radius: $r-md;
    font-size: 11px;
    color: $ink-3;
    text-align: center;
}

.pv-home.is-dark {
    background: #141210;
    color: #f4efe6;
}

.pv-v11-card {
    margin: 10px 14px;
    padding: 12px 14px;
    border-radius: 10px;
    background: #181614;
    border: 1px solid #d8c9ad;
    color: #fff;

    &__top {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 6px;
        margin-bottom: 8px;
    }

    &__pill {
        font-size: 11px;
        color: #d9be82;
    }

    &__lock {
        padding: 1px 6px;
        border-radius: 999px;
        background: rgba(217, 190, 130, 0.18);
        color: #d9be82;
        font-size: 10px;
    }

    &__main {
        display: flex;
        flex-direction: column;
        gap: 3px;
    }

    &__title {
        font-size: 14px;
        font-weight: 600;
    }

    &__sub {
        font-size: 11px;
        color: rgba(255, 255, 255, 0.72);
    }
}

.pv-v11-staff {
    margin: 10px 14px;
    padding: 10px 12px;
    border-radius: 8px;
    background: #1f4d7a;
    color: #fff;
    display: flex;
    align-items: center;
    justify-content: space-between;
    font-size: 11px;
}
</style>
