<template>
    <page-shell
        title="督导离线音控台"
        :show-back="true"
        nav-variant="transparent"
        nav-background="#0b0b0f"
        nav-title-color="#f6efe2"
        nav-tone="light"
    >
        <!-- 导航走 transparent：page-shell 的 nav-background 只认 surface / page，
             深色 #0b0b0f 实际由本页 stage 底色承载，标题色保持暖白 -->
        <view class="stage" :style="{ paddingTop: navPx + 'px' }">
            <!-- 未带参数：居中的 8 位场控口令解锁面板 -->
            <view v-if="mode === 'locked'" class="gate">
                <view class="gate__panel">
                    <text class="gate__eyebrow">DIRECTOR SOUNDPAD</text>
                    <text class="gate__title">输入 8 位场控口令</text>
                    <input
                        v-model="padInput"
                        class="gate__input"
                        type="text"
                        maxlength="8"
                        confirm-type="done"
                        placeholder="请输入 8 位字母数字口令（区分大小写）"
                        placeholder-style="font-size: 26rpx; letter-spacing: 0.02em; color: rgba(214, 178, 110, 0.26)"
                        @confirm="unlock"
                    />
                    <view
                        class="gate__btn"
                        :class="{ 'is-busy': unlocking }"
                        hover-class="is-pressed"
                        @tap="unlock"
                    >
                        <text class="gate__btn-text">{{
                            unlocking ? '解锁中' : '解锁音控台'
                        }}</text>
                    </view>
                    <text v-if="loadError" class="gate__error">{{ loadError }}</text>
                </view>
            </view>

            <!-- 加载 -->
            <view v-else-if="loading" class="state">
                <view class="state__sk state__sk--title" />
                <view class="state__sk state__sk--panel" />
                <view class="state__sk state__sk--panel" />
            </view>

            <!-- 加载失败 -->
            <view v-else-if="loadError && !cockpit" class="state state--center">
                <text class="state__title">音控台暂时打不开</text>
                <text class="state__desc">{{ loadError }}</text>
                <view v-if="mode === 'pad'" class="state__btn" hover-class="is-pressed" @tap="backToGate">
                    <text class="state__btn-text">重新输入场控码</text>
                </view>
                <view v-else class="state__btn" hover-class="is-pressed" @tap="load">
                    <text class="state__btn-text">重新加载</text>
                </view>
            </view>

            <template v-else-if="cockpit">
                <!-- 场次头 -->
                <view class="head">
                    <view class="head__top">
                        <text class="head__eyebrow">DIRECTOR SOUNDPAD</text>
                        <view class="head__mode">
                            <text class="head__mode-text">{{
                                mode === 'pad' ? '场控码链路' : '作战舱链路'
                            }}</text>
                        </view>
                    </view>
                    <text class="head__title">{{ coupleNames }}</text>
                    <view class="head__meta">
                        <text v-if="serviceDate" class="head__meta-text">{{ serviceDate }}</text>
                        <text v-if="serviceVenue" class="head__meta-text ellipsis">{{
                            serviceVenue
                        }}</text>
                    </view>
                    <view class="head__live">
                        <view class="head__live-dot" :class="{ 'is-on': player.playing }" />
                        <text class="head__live-label"
                            >LIVE {{ liveSceneNo ? 'NO.' + padNo(liveSceneNo) : '待起播' }}</text
                        >
                        <text v-if="currentScene" class="head__live-scene ellipsis">{{
                            currentScene.title
                        }}</text>
                    </view>
                </view>

                <view class="console">
                    <!-- 离线缓存条 -->
                    <view class="offline">
                        <view class="offline__head">
                            <view class="offline__status">
                                <view
                                    class="offline__dot"
                                    :class="{ 'is-ready': totalTracks > 0 && cachedCount >= totalTracks }"
                                />
                                <text class="offline__label">已离线</text>
                                <text class="offline__count t-num">{{ cachedCount }}</text>
                                <text class="offline__total">/ {{ totalTracks }} 首</text>
                            </view>
                            <view
                                class="offline__btn"
                                :class="{ 'is-busy': downloading }"
                                hover-class="is-pressed"
                                @tap="startOfflineCache"
                            >
                                <text class="offline__btn-text">{{
                                    downloading ? '缓存中' : '离线缓存本场'
                                }}</text>
                            </view>
                        </view>
                        <view v-if="downloading" class="offline__progress">
                            <view class="offline__bar">
                                <view
                                    class="offline__bar-fill"
                                    :style="{ width: downloadInfo.percent + '%' }"
                                />
                            </view>
                            <view class="offline__progress-meta">
                                <text class="offline__percent t-num"
                                    >{{ downloadInfo.percent }}%</text
                                >
                                <text class="offline__current ellipsis">{{
                                    downloadInfo.currentTitle || '准备中'
                                }}</text>
                            </view>
                        </view>
                    </view>

                    <!-- 控音推子（移动端吸顶 / 平板右栏） -->
                    <view class="side" :style="{ top: navPx + 'px' }">
                    <view class="mixer">
                        <view class="mixer__player">
                            <view class="mixer__toggle" hover-class="is-pressed" @tap="togglePlay">
                                <view v-if="player.playing" class="mixer__pause">
                                    <view class="mixer__pause-bar" />
                                    <view class="mixer__pause-bar" />
                                </view>
                                <tn-icon v-else name="play-fill" :size="26" />
                            </view>
                            <view class="mixer__now">
                                <text class="mixer__track ellipsis">{{
                                    player.currentTrackTitle || '待起播'
                                }}</text>
                                <view class="mixer__bar">
                                    <view
                                        class="mixer__bar-fill"
                                        :style="{ width: progressPct + '%' }"
                                    />
                                </view>
                            </view>
                            <view class="mixer__readout">
                                <text class="mixer__volume t-num">{{ volumePct }}%</text>
                                <text class="mixer__time t-num">{{
                                    fmtTime(player.currentTime)
                                }}</text>
                            </view>
                        </view>

                        <view class="mixer__keys">
                            <view
                                class="mixer-key mixer-key--duck"
                                hover-class="is-pressed"
                                @tap="duck"
                            >
                                <text class="mixer-key__title">压垫乐</text>
                                <text class="mixer-key__value t-num">28%</text>
                            </view>
                            <view
                                class="mixer-key mixer-key--swell"
                                hover-class="is-pressed"
                                @tap="swell"
                            >
                                <text class="mixer-key__title">推高潮</text>
                                <text class="mixer-key__value t-num">100%</text>
                            </view>
                            <view
                                class="mixer-key mixer-key--fade"
                                :class="{ 'is-busy': fading }"
                                hover-class="is-pressed"
                                @tap="fadeToNext"
                            >
                                <text class="mixer-key__title">{{
                                    fading ? '淡出中' : '淡出切下一环'
                                }}</text>
                                <text class="mixer-key__value t-num">3s</text>
                            </view>
                        </view>
                    </view>

                    <!-- 平板右栏：下一环预警 -->
                    <view class="next-card">
                        <view class="next-card__head">
                            <text class="next-card__label">下一环预警</text>
                            <text class="next-card__no t-num">{{
                                nextScene ? 'NO.' + padNo(nextScene.scene_no) : 'END'
                            }}</text>
                        </view>
                        <text class="next-card__title">{{
                            nextScene ? nextScene.title : '已是最后一环'
                        }}</text>
                        <view class="next-card__chips">
                            <text v-if="nextCue.standby_tip" class="next-chip"
                                >催场 · {{ nextCue.standby_tip }}</text
                            >
                            <text v-if="nextCue.light_tip" class="next-chip"
                                >追光 · {{ nextCue.light_tip }}</text
                            >
                            <text v-if="nextCue.mic_tip" class="next-chip"
                                >麦位 · {{ nextCue.mic_tip }}</text
                            >
                            <text
                                v-for="tag in nextPropTags"
                                :key="tag"
                                class="next-chip next-chip--prop"
                                >道具 · {{ tag }}</text
                            >
                            <text v-if="!hasNextCue" class="next-chip next-chip--quiet"
                                >无特殊提示</text
                            >
                        </view>
                    </view>

                    <!-- 平板右栏：贵重道具核销入口 -->
                    <view class="props-card">
                        <view class="props-card__head">
                            <text class="props-card__title">贵重道具</text>
                            <text class="props-card__count t-num"
                                >{{ handledPropCount }}/{{ criticalProps.length }}</text
                            >
                        </view>
                        <view v-if="criticalProps.length" class="props-card__list">
                            <view
                                v-for="prop in criticalProps.slice(0, 4)"
                                :key="prop.id"
                                class="props-card__row"
                            >
                                <text class="props-card__name ellipsis">{{
                                    prop.item_name
                                }}</text>
                                <text
                                    class="props-card__status"
                                    :class="`is-${prop.handover_status}`"
                                    >{{ propLabel(prop) }}</text
                                >
                            </view>
                        </view>
                        <text v-else class="props-card__empty">本场没有标记贵重的道具</text>
                        <view
                            class="props-card__btn"
                            hover-class="is-pressed"
                            @tap="openProps"
                        >
                            <text class="props-card__btn-text"
                                >道具点收 ({{ handledPropCount }}/{{ criticalProps.length }})</text
                            >
                        </view>
                    </view>
                    </view>

                    <!-- 超大 Cue 垫片矩阵 -->
                    <view class="cues">
                        <view class="cues__head">
                            <text class="cues__title">CUE 触发垫</text>
                            <text class="cues__count">{{ scenes.length }} 个环节</text>
                        </view>

                        <view v-if="scenes.length" class="cues__grid">
                            <view
                                v-for="scene in scenes"
                                :key="scene.scene_no"
                                class="pad"
                                :class="{ 'is-live': isLive(scene) }"
                                hover-class="is-pressed"
                                @tap="playScene(scene)"
                            >
                                <view class="pad__top">
                                    <text class="pad__no">{{ padNo(scene.scene_no) }}</text>
                                    <view class="pad__flags">
                                        <view
                                            v-if="scene.audio_url"
                                            class="pad__ready"
                                            :class="{ 'is-ready': isCached(scene) }"
                                        />
                                        <text v-else class="pad__muted">无配乐</text>
                                    </view>
                                </view>
                                <text class="pad__title">{{ scene.title }}</text>
                                <view class="pad__cue">
                                    <text class="pad__cue-time t-num">{{
                                        fmtTime(scene.cue_sec)
                                    }}</text>
                                    <text class="pad__cue-label ellipsis">{{
                                        scene.cue_button_label || '整曲起播'
                                    }}</text>
                                </view>
                                <text class="pad__track ellipsis">{{
                                    scene.track_title || '—'
                                }}</text>
                                <view v-if="isLive(scene)" class="pad__live-tag">
                                    <text class="pad__live-text">LIVE</text>
                                </view>
                            </view>
                        </view>

                        <view v-else class="empty">
                            <text class="empty__title">仪式流程尚未编排</text>
                            <text class="empty__desc"
                                >铁三角完成流程后，这里会出现可触发的 Cue 垫片</text
                            >
                        </view>
                    </view>
                </view>
            </template>
        </view>

        <!-- 移动端底部固定预警条 -->
        <template #bottom>
            <view v-if="cockpit" class="alert">
                <view class="alert__pulse" />
                <view class="alert__main">
                    <view class="alert__head">
                        <text class="alert__label"
                            >下一环
                            {{ nextScene ? 'NO.' + padNo(nextScene.scene_no) : 'END' }}</text
                        >
                        <text class="alert__title ellipsis">{{
                            nextScene ? nextScene.title : '已是最后一环'
                        }}</text>
                    </view>
                    <scroll-view
                        v-if="hasNextCue"
                        class="alert__scroll"
                        scroll-x
                        :show-scrollbar="false"
                    >
                        <view class="alert__chips">
                            <text v-if="nextCue.standby_tip" class="alert__chip"
                                >催场 {{ nextCue.standby_tip }}</text
                            >
                            <text v-if="nextCue.light_tip" class="alert__chip"
                                >追光 {{ nextCue.light_tip }}</text
                            >
                            <text v-if="nextCue.mic_tip" class="alert__chip"
                                >麦位 {{ nextCue.mic_tip }}</text
                            >
                            <text
                                v-for="tag in nextPropTags"
                                :key="tag"
                                class="alert__chip alert__chip--prop"
                                >道具 {{ tag }}</text
                            >
                        </view>
                    </scroll-view>
                    <text v-else class="alert__quiet">下一环无特殊提示</text>
                </view>
                <view class="alert__prop" hover-class="is-pressed" @tap="openProps">
                    <text class="alert__prop-label">道具点收</text>
                    <text class="alert__prop-count t-num"
                        >{{ handledPropCount }}/{{ criticalProps.length }}</text
                    >
                </view>
            </view>
        </template>

        <!-- 贵重道具核销抽屉 -->
        <view v-if="propVisible" class="sheet">
            <view class="sheet__mask" @tap="closeProps" />
            <view class="sheet__panel">
                <view class="sheet__head">
                    <view class="sheet__head-meta">
                        <text class="sheet__title">贵重道具核销</text>
                        <text class="sheet__sub"
                            >点收 {{ receivedPropCount }} · 已还 {{ returnedPropCount }} / 共
                            {{ criticalProps.length }} 件</text
                        >
                    </view>
                    <view class="sheet__close hit-88" @tap="closeProps">
                        <tn-icon name="close" :size="26" />
                    </view>
                </view>

                <scroll-view class="sheet__body" scroll-y>
                    <view v-for="prop in criticalProps" :key="prop.id" class="prop">
                        <view class="prop__head">
                            <text class="prop__name ellipsis">{{ prop.item_name }}</text>
                            <text
                                class="prop__status"
                                :class="`is-${prop.handover_status}`"
                                >{{ propLabel(prop) }}</text
                            >
                        </view>
                        <view class="prop__meta">
                            <text class="prop__meta-text">{{ prop.quantity_text || '1 件' }}</text>
                            <text v-if="prop.keeper_name" class="prop__meta-text"
                                >保管人 {{ prop.keeper_name }}</text
                            >
                            <text v-if="propTime(prop)" class="prop__meta-text t-num">{{
                                propTime(prop)
                            }}</text>
                        </view>

                        <view
                            v-if="prop.handover_status === 'director_received'"
                            class="prop__return"
                        >
                            <input
                                v-model="returnNames[prop.id]"
                                class="prop__input"
                                maxlength="20"
                                placeholder="签收人姓名"
                                placeholder-style="color: rgba(246, 239, 226, 0.28)"
                            />
                            <view
                                class="prop__btn prop__btn--gold"
                                hover-class="is-pressed"
                                @tap="updateProp(prop, 'return')"
                            >
                                <text class="prop__btn-text prop__btn-text--dark">已归还</text>
                            </view>
                        </view>

                        <view class="prop__ops">
                            <view
                                v-if="prop.handover_status === 'with_keeper'"
                                class="prop__btn"
                                hover-class="is-pressed"
                                @tap="updateProp(prop, 'receive')"
                            >
                                <text class="prop__btn-text">督导点收</text>
                            </view>
                            <view
                                v-if="prop.handover_status === 'director_received'"
                                class="prop__btn prop__btn--ghost"
                                hover-class="is-pressed"
                                @tap="resetProp(prop)"
                            >
                                <text class="prop__btn-text">重置</text>
                            </view>
                            <view
                                v-if="prop.handover_status === 'returned'"
                                class="prop__btn"
                                hover-class="is-pressed"
                                @tap="resetProp(prop)"
                            >
                                <text class="prop__btn-text">重置</text>
                            </view>
                        </view>
                    </view>

                    <view v-if="!criticalProps.length" class="empty empty--sheet">
                        <text class="empty__title">本场没有标记贵重的道具</text>
                        <text class="empty__desc">在物资清单标记「贵重道具」后会出现在这里</text>
                    </view>
                    <view class="sheet__space" />
                </scroll-view>
            </view>
        </view>
    </page-shell>
    <app-toast />
</template>

<script setup lang="ts">
/**
 * 督导离线音控台（Batch 9A）。
 *
 * 入口两条链路：
 *  - order_id：服务人员从工作台 / 作战舱直达，走登录态 cockpit；
 *  - pad_code：8 位场控口令免登录进入，走 padSnapshot。
 *
 * 音控复用 useWeddingAudioEngine 全局单例；离线缓存命中时把本地
 * savedFilePath 交给引擎，断网也能零缓冲起播。游标上报全部静默，
 * 失败绝不打断现场播音。
 */
import { computed, onMounted, reactive, ref } from 'vue'
import { onLoad, onUnload } from '@dcloudio/uni-app'
import { WEDDING_PROP_HANDOVER_LABEL } from '@shared/contracts'
import type { WeddingDirectorCue, WeddingMaterialPropDto } from '@shared/contracts'
import {
    advanceWeddingLiveScene,
    advanceWeddingPadScene,
    getWeddingLiveCockpit,
    getWeddingPadSnapshot,
    updateWeddingPadProp,
    updateWeddingPropHandover
} from '@/api/wedding-live'
import type { WeddingLiveCockpit, WeddingLiveScene } from '@/api/wedding-live'
import { useOfflineAudioCache } from '@/packages/pkg-wedding/composables/useOfflineAudioCache'
import { useWeddingAudioEngine } from '@/packages/pkg-wedding/composables/useWeddingAudioEngine'
import { getNavBarHeight } from '@/platform/device'
import { formatDate } from '@shared/utils/format'
import { haptic } from '@/utils/haptics'
import { toast } from '@/composables/useToast'

type SoundpadMode = 'staff' | 'pad' | 'locked'
type PropAction = 'receive' | 'return' | 'reset'

const navPx = getNavBarHeight()
const audioCache = useOfflineAudioCache()
const engine = useWeddingAudioEngine()
const player = engine.state

const mode = ref<SoundpadMode>('locked')
const orderId = ref(0)
const padCode = ref('')
const padInput = ref('')
const unlocking = ref(false)

const cockpit = ref<WeddingLiveCockpit | null>(null)
const loading = ref(false)
const loadError = ref('')

const liveSceneNo = ref(0)
const playingSceneNo = ref(0)
const fading = ref(false)

const downloading = ref(false)
const downloadInfo = ref({ done: 0, total: 0, percent: 0, currentTitle: '' })
const cachedMap = ref<Record<string, string>>({})

const propVisible = ref(false)
const propBusyId = ref(0)
const returnNames = reactive<Record<number, string>>({})

const workspaceId = computed(() => Number(cockpit.value?.workspace.id || 0))
const scenes = computed<WeddingLiveScene[]>(() => cockpit.value?.scenes_flat || [])
const manifest = computed(() => cockpit.value?.offline_audio_manifest || [])
const totalTracks = computed(() => manifest.value.length)

const cachedCount = computed(
    () => manifest.value.filter((track) => Boolean(cachedMap.value[track.audio_url])).length
)

const coupleNames = computed(() => {
    const workspace = cockpit.value?.workspace
    if (!workspace) return ''
    const names = [workspace.groom_name, workspace.bride_name]
        .map((name) => String(name || '').trim())
        .filter(Boolean)
    return names.join(' & ') || cockpit.value?.order.order_sn || '婚礼现场'
})
const serviceDate = computed(() => String(cockpit.value?.order.service_date || ''))
const serviceVenue = computed(() => String(cockpit.value?.order.service_address || ''))

const currentScene = computed(
    () => scenes.value.find((scene) => scene.scene_no === liveSceneNo.value) || null
)
const nextScene = computed(
    () => scenes.value.find((scene) => scene.scene_no > liveSceneNo.value) || null
)
const nextCue = computed<WeddingDirectorCue>(() => nextScene.value?.director_cue || {})
const nextPropTags = computed(() =>
    Array.isArray(nextCue.value.prop_tags) ? nextCue.value.prop_tags : []
)
const hasNextCue = computed(() => {
    const cue = nextCue.value
    return Boolean(
        cue.standby_tip ||
            cue.light_tip ||
            cue.mic_tip ||
            (Array.isArray(cue.prop_tags) && cue.prop_tags.length > 0)
    )
})

const criticalProps = computed(() =>
    (cockpit.value?.materials.lists || []).filter((prop) => Number(prop.is_critical_prop) === 1)
)
const receivedPropCount = computed(
    () =>
        criticalProps.value.filter((prop) => prop.handover_status === 'director_received').length
)
const returnedPropCount = computed(
    () => criticalProps.value.filter((prop) => prop.handover_status === 'returned').length
)
const handledPropCount = computed(() => receivedPropCount.value + returnedPropCount.value)

const volumePct = computed(() => Math.round(Number(player.volume || 0) * 100))
const progressPct = computed(() => {
    const duration = Number(player.duration || 0)
    if (duration <= 0) return 0
    return Math.min(100, Math.max(0, (Number(player.currentTime || 0) / duration) * 100))
})

function padNo(value: number): string {
    return String(Math.max(0, Number(value) || 0)).padStart(2, '0')
}

function fmtTime(sec: number): string {
    const total = Math.max(0, Math.floor(Number(sec) || 0))
    return `${String(Math.floor(total / 60)).padStart(2, '0')}:${String(total % 60).padStart(
        2,
        '0'
    )}`
}

function isCached(scene: WeddingLiveScene): boolean {
    return Boolean(cachedMap.value[scene.audio_url])
}

function isLive(scene: WeddingLiveScene): boolean {
    return player.playing && playingSceneNo.value === scene.scene_no
}

function propLabel(prop: WeddingMaterialPropDto): string {
    return WEDDING_PROP_HANDOVER_LABEL[prop.handover_status] || '保管人持有'
}

function formatStamp(timestamp: number): string {
    const value = Number(timestamp || 0)
    return value > 0 ? formatDate(value, 'MM.DD HH:mm') : ''
}

function propTime(prop: WeddingMaterialPropDto): string {
    if (prop.handover_status === 'returned') return formatStamp(prop.returned_at)
    if (prop.handover_status === 'director_received') return formatStamp(prop.received_at)
    return ''
}

/* ---------------- 数据加载 ---------------- */

async function load() {
    if (mode.value === 'staff' && orderId.value <= 0) return
    if (mode.value === 'pad' && !/^[A-Za-z0-9]{8}$/.test(padCode.value)) return

    loading.value = true
    loadError.value = ''
    try {
        const data =
            mode.value === 'pad'
                ? await getWeddingPadSnapshot({ pad_code: padCode.value })
                : await getWeddingLiveCockpit({ order_id: orderId.value })
        cockpit.value = data
        liveSceneNo.value = Number(data.program?.current_live_scene_no || 0)
        cachedMap.value = audioCache.getCachedMap(Number(data.workspace.id || 0))
    } catch (err: any) {
        cockpit.value = null
        loadError.value = String(err?.message || '加载失败，请稍后重试')
    } finally {
        loading.value = false
    }
}

async function unlock() {
    if (unlocking.value) return
    const code = padInput.value.trim().slice(0, 8)
    padInput.value = code
    if (!/^[A-Za-z0-9]{8}$/.test(code)) {
        toast.info('请输入完整的 8 位场控口令（区分大小写）')
        return
    }

    unlocking.value = true
    padCode.value = code
    mode.value = 'pad'
    await load()
    unlocking.value = false
}

function backToGate() {
    mode.value = 'locked'
    cockpit.value = null
    padInput.value = ''
    padCode.value = ''
    loadError.value = ''
    loading.value = false
}

/* ---------------- 播音 ---------------- */

function playScene(scene: WeddingLiveScene) {
    if (!scene.audio_url) {
        toast.info('该环节暂未配置音乐')
        return
    }

    haptic('light', 'wedding-cue')
    playingSceneNo.value = scene.scene_no
    engine.playCue({
        url: scene.audio_url,
        title: scene.track_title,
        sceneNo: scene.scene_no,
        cueSec: Number(scene.cue_sec || 0),
        resolveLocalSrc: (url) => audioCache.resolveLocalSrc(workspaceId.value, url)
    })
    void reportLiveScene(scene.scene_no)
}

function togglePlay() {
    if (!player.currentUrl) {
        const first = currentScene.value || scenes.value[0]
        if (first) playScene(first)
        else toast.info('当前还没有可播放的环节')
        return
    }
    engine.togglePlay()
}

function duck() {
    haptic('light', 'wedding-duck')
    engine.duckTo(0.28, 1500)
}

function swell() {
    haptic('light', 'wedding-swell')
    engine.swellTo(1.0, 800)
}

async function fadeToNext() {
    if (fading.value) return
    fading.value = true
    try {
        await engine.fadeOutAndPause(2800)
        const next = nextScene.value
        if (next) {
            playScene(next)
        } else {
            toast.info('已是最后一环')
        }
    } finally {
        fading.value = false
    }
}

/** 静默上报现场游标：断网失败只在本地推进，不打断播音 */
async function reportLiveScene(sceneNo: number) {
    liveSceneNo.value = sceneNo
    try {
        const result =
            mode.value === 'pad'
                ? await advanceWeddingPadScene({ pad_code: padCode.value, scene_no: sceneNo })
                : await advanceWeddingLiveScene({ order_id: orderId.value, scene_no: sceneNo })
        const current = Number(result?.current_live_scene_no)
        if (Number.isFinite(current)) liveSceneNo.value = current
    } catch {
        /* 现场断网：保持本地游标，播放不受影响 */
    }
}

/* ---------------- 离线缓存 ---------------- */

async function startOfflineCache() {
    if (downloading.value || workspaceId.value <= 0) return
    if (!manifest.value.length) {
        toast.info('本场暂未配置配乐')
        return
    }

    downloading.value = true
    downloadInfo.value = {
        done: 0,
        total: manifest.value.length,
        percent: 0,
        currentTitle: ''
    }
    try {
        const result = await audioCache.downloadAllTracks(
            workspaceId.value,
            manifest.value,
            (info) => {
                downloadInfo.value = info
            }
        )
        cachedMap.value = audioCache.getCachedMap(workspaceId.value)
        if (result.failedCount > 0) {
            toast.info(`已缓存 ${result.cachedCount} 首，${result.failedCount} 首失败`)
        } else {
            toast.success('本场配乐已全部离线')
        }
    } catch {
        toast.info('离线缓存失败，可继续在线播放')
    } finally {
        downloading.value = false
    }
}

/* ---------------- 道具核销 ---------------- */

function openProps() {
    propVisible.value = true
}

function closeProps() {
    propVisible.value = false
}

async function updateProp(prop: WeddingMaterialPropDto, action: PropAction) {
    if (propBusyId.value) return
    const returnedToName = action === 'return' ? String(returnNames[prop.id] || '').trim() : ''
    if (action === 'return' && !returnedToName) {
        toast.info('请填写签收人姓名')
        return
    }

    propBusyId.value = prop.id
    try {
        const payload = {
            prop_id: prop.id,
            action,
            ...(returnedToName ? { returned_to_name: returnedToName } : {})
        }
        const result =
            mode.value === 'pad'
                ? await updateWeddingPadProp({ pad_code: padCode.value, ...payload })
                : await updateWeddingPropHandover({ order_id: orderId.value, ...payload })
        if (cockpit.value) cockpit.value.materials = result.materials
        if (action === 'return') returnNames[prop.id] = ''
        toast.success(action === 'receive' ? '已点收' : action === 'return' ? '已归还' : '已重置')
    } catch (err: any) {
        toast.info(String(err?.message || '道具交接更新失败'))
    } finally {
        propBusyId.value = 0
    }
}

function resetProp(prop: WeddingMaterialPropDto) {
    uni.showModal({
        title: '重置道具状态',
        content: `将「${prop.item_name}」重置为保管人持有？`,
        success: (res) => {
            if (res.confirm) void updateProp(prop, 'reset')
        }
    })
}

/* ---------------- 生命周期 ---------------- */

onLoad((options: any) => {
    const targetOrderId = Number(options?.order_id || 0)
    const targetPadCode = String(options?.pad_code || '')
        .trim()
        .slice(0, 8)

    if (targetOrderId > 0) {
        orderId.value = targetOrderId
        mode.value = 'staff'
        void load()
        return
    }
    if (/^[A-Za-z0-9]{8}$/.test(targetPadCode)) {
        padCode.value = targetPadCode
        mode.value = 'pad'
        void load()
        return
    }

    padInput.value = targetPadCode
    mode.value = 'locked'
})

onMounted(() => {
    audioCache.cleanupExpiredCaches(7)
})

onUnload(() => {
    engine.pause()
})
</script>

<style lang="scss" scoped>
.stage {
    --wd-bg: #0b0b0f;
    --wd-panel: #14141b;
    --wd-panel-2: #1b1b24;
    --wd-gold: #d6b26e;
    --wd-gold-fill: rgba(214, 178, 110, 0.14);
    --wd-gold-line: rgba(214, 178, 110, 0.32);
    --wd-green: #34d399;
    --wd-amber: #f59e0b;
    --wd-ivory: #f6efe2;
    --wd-ivory-2: rgba(246, 239, 226, 0.66);
    --wd-ivory-3: rgba(246, 239, 226, 0.4);
    --wd-line: rgba(246, 239, 226, 0.1);
    --wd-line-gold: rgba(214, 178, 110, 0.2);

    min-height: 100vh;
    box-sizing: border-box;
    padding-left: 32rpx;
    padding-right: 32rpx;
    padding-bottom: 320rpx;
    background:
        radial-gradient(120% 42% at 50% 0%, rgba(214, 178, 110, 0.12) 0%, rgba(11, 11, 15, 0) 60%),
        linear-gradient(180deg, #111117 0%, var(--wd-bg) 30%, var(--wd-bg) 100%);
    color: var(--wd-ivory);
}

/* ========== 场控码解锁 ========== */
.gate {
    display: flex;
    justify-content: center;
    padding-top: 180rpx;

    &__panel {
        width: 100%;
        max-width: 560rpx;
        padding: 56rpx 40rpx 44rpx;
        border-radius: 32rpx;
        border: 1rpx solid var(--wd-gold-line);
        background: linear-gradient(180deg, rgba(27, 27, 36, 0.96) 0%, rgba(15, 15, 21, 0.98) 100%);
        box-shadow: 0 30rpx 80rpx rgba(0, 0, 0, 0.55);
        text-align: center;
    }

    &__eyebrow {
        display: block;
        font-family: var(--font-serif);
        font-size: var(--fs-18);
        letter-spacing: 0.3em;
        color: var(--wd-gold);
    }

    &__title {
        display: block;
        margin-top: 18rpx;
        font-family: var(--font-serif);
        font-size: var(--fs-37);
        font-weight: var(--fw-medium);
        color: var(--wd-ivory);
    }

    &__input {
        width: 100%;
        box-sizing: border-box;
        height: 128rpx;
        margin-top: 40rpx;
        border-radius: 24rpx;
        border: 1rpx solid var(--wd-gold-line);
        background: rgba(11, 11, 15, 0.72);
        font-family: var(--font-serif);
        font-size: 44rpx;
        letter-spacing: 0.12em;
        text-align: center;
        color: var(--wd-gold);
    }

    &__btn {
        margin-top: 32rpx;
        padding: 24rpx 0;
        border-radius: var(--r-pill);
        background: linear-gradient(135deg, #ecd49c 0%, #c9a35c 100%);
        box-shadow: 0 0 30rpx rgba(214, 178, 110, 0.3);

        &.is-busy {
            opacity: 0.6;
        }
    }

    &__btn-text {
        font-size: var(--fs-xs);
        font-weight: var(--fw-semibold);
        color: #1a1510;
    }

    &__error {
        display: block;
        margin-top: 24rpx;
        font-size: var(--fs-22);
        line-height: var(--lh-body);
        color: #f0a6a0;
    }
}

/* ========== 加载 / 异常 ========== */
.state {
    padding-top: 40rpx;

    &--center {
        display: flex;
        flex-direction: column;
        align-items: center;
        padding-top: 200rpx;
    }

    &__sk {
        border-radius: 24rpx;
        background: rgba(246, 239, 226, 0.06);

        &--title {
            height: 130rpx;
        }

        &--panel {
            height: 220rpx;
            margin-top: 24rpx;
        }
    }

    &__title {
        font-family: var(--font-serif);
        font-size: var(--fs-lg);
        color: var(--wd-ivory);
    }

    &__desc {
        margin-top: var(--sp-2);
        padding: 0 var(--sp-5);
        font-size: var(--fs-xs);
        line-height: var(--lh-body);
        color: var(--wd-ivory-2);
        text-align: center;
    }

    &__btn {
        margin-top: var(--sp-4);
        padding: 18rpx 52rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid var(--wd-gold-line);
        background: var(--wd-gold-fill);
    }

    &__btn-text {
        font-size: var(--fs-xs);
        color: var(--wd-gold);
    }
}

/* ========== 场次头 ========== */
.head {
    padding-top: 10rpx;

    &__top {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: var(--sp-2);
    }

    &__eyebrow {
        font-family: var(--font-serif);
        font-size: var(--fs-18);
        letter-spacing: 0.28em;
        color: var(--wd-gold);
    }

    &__mode {
        padding: 6rpx 16rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid var(--wd-line-gold);
        background: var(--wd-gold-fill);
    }

    &__mode-text {
        font-size: var(--fs-18);
        color: var(--wd-gold);
    }

    &__title {
        display: block;
        margin-top: 14rpx;
        font-family: var(--font-serif);
        font-size: var(--fs-46);
        font-weight: var(--fw-medium);
        line-height: var(--lh-tight);
        color: var(--wd-ivory);
    }

    &__meta {
        display: flex;
        align-items: center;
        gap: 14rpx;
        margin-top: 12rpx;
        min-width: 0;
    }

    &__meta-text {
        flex: none;
        font-size: var(--fs-20);
        color: var(--wd-ivory-3);

        &.ellipsis {
            flex: 1;
            min-width: 0;
        }
    }

    &__live {
        display: flex;
        align-items: center;
        gap: 12rpx;
        margin-top: 18rpx;
        padding: 14rpx 20rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid var(--wd-line);
        background: rgba(20, 20, 27, 0.72);
        min-width: 0;
    }

    &__live-dot {
        flex: none;
        width: 12rpx;
        height: 12rpx;
        border-radius: var(--r-pill);
        background: rgba(246, 239, 226, 0.24);

        &.is-on {
            background: var(--wd-green);
            box-shadow: 0 0 16rpx rgba(52, 211, 153, 0.9);
        }
    }

    &__live-label {
        flex: none;
        font-family: var(--font-serif);
        font-size: var(--fs-20);
        letter-spacing: 0.06em;
        color: var(--wd-gold);
    }

    &__live-scene {
        flex: 1;
        min-width: 0;
        font-size: var(--fs-20);
        color: var(--wd-ivory-2);
    }
}

/* ========== 控制台骨架 ========== */
.console {
    margin-top: var(--sp-3);
}

/* ========== 离线缓存条 ========== */
.offline {
    padding: 22rpx 24rpx;
    border-radius: 24rpx;
    border: 1rpx solid var(--wd-line);
    background: var(--wd-panel);

    &__head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: var(--sp-2);
    }

    &__status {
        display: flex;
        align-items: baseline;
        gap: 10rpx;
        min-width: 0;
    }

    &__dot {
        align-self: center;
        flex: none;
        width: 12rpx;
        height: 12rpx;
        border-radius: var(--r-pill);
        background: rgba(246, 239, 226, 0.22);

        &.is-ready {
            background: var(--wd-green);
            box-shadow: 0 0 16rpx rgba(52, 211, 153, 0.9);
        }
    }

    &__label {
        font-size: var(--fs-22);
        color: var(--wd-ivory-2);
    }

    &__count {
        font-family: var(--font-serif);
        font-size: var(--fs-34);
        color: var(--wd-ivory);
    }

    &__total {
        font-size: var(--fs-20);
        color: var(--wd-ivory-3);
    }

    &__btn {
        flex: none;
        padding: 14rpx 24rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid var(--wd-gold-line);
        background: var(--wd-gold-fill);

        &.is-busy {
            opacity: 0.55;
        }
    }

    &__btn-text {
        font-size: var(--fs-20);
        color: var(--wd-gold);
    }

    &__progress {
        margin-top: 18rpx;
    }

    &__bar {
        height: 8rpx;
        border-radius: var(--r-pill);
        background: rgba(246, 239, 226, 0.1);
        overflow: hidden;
    }

    &__bar-fill {
        height: 100%;
        border-radius: var(--r-pill);
        background: linear-gradient(90deg, #34d399 0%, #d6b26e 100%);
        transition: width 0.2s ease;
    }

    &__progress-meta {
        display: flex;
        align-items: center;
        gap: 14rpx;
        margin-top: 10rpx;
        min-width: 0;
    }

    &__percent {
        flex: none;
        font-family: var(--font-serif);
        font-size: var(--fs-20);
        color: var(--wd-green);
    }

    &__current {
        flex: 1;
        min-width: 0;
        font-size: var(--fs-18);
        color: var(--wd-ivory-3);
    }
}

/* ========== 控音推子 ========== */
.side {
    position: sticky;
    z-index: 30;
}

.mixer {
    margin-top: 18rpx;
    padding: 20rpx;
    border-radius: 26rpx;
    border: 1rpx solid var(--wd-gold-line);
    background: rgba(20, 20, 27, 0.94);
    backdrop-filter: blur(20px);
    box-shadow: 0 16rpx 48rpx rgba(0, 0, 0, 0.45);

    &__player {
        display: flex;
        align-items: center;
        gap: 16rpx;
    }

    &__toggle {
        flex: none;
        width: 80rpx;
        height: 80rpx;
        border-radius: var(--r-pill);
        display: flex;
        align-items: center;
        justify-content: center;
        color: #1a1510;
        background: linear-gradient(135deg, #ecd49c 0%, #c9a35c 100%);
        box-shadow: 0 0 24rpx rgba(214, 178, 110, 0.34);
    }

    &__pause {
        display: flex;
        align-items: center;
        gap: 8rpx;
    }

    &__pause-bar {
        width: 8rpx;
        height: 28rpx;
        border-radius: var(--r-pill);
        background: #1a1510;
    }

    &__now {
        flex: 1;
        min-width: 0;
    }

    &__track {
        display: block;
        font-size: var(--fs-22);
        font-weight: var(--fw-medium);
        color: var(--wd-ivory);
    }

    &__bar {
        height: 6rpx;
        margin-top: 12rpx;
        border-radius: var(--r-pill);
        background: rgba(246, 239, 226, 0.12);
        overflow: hidden;
    }

    &__bar-fill {
        height: 100%;
        border-radius: var(--r-pill);
        background: var(--wd-gold);
    }

    &__readout {
        flex: none;
        display: flex;
        flex-direction: column;
        align-items: flex-end;
        gap: 6rpx;
    }

    &__volume {
        font-family: var(--font-serif);
        font-size: var(--fs-30);
        color: var(--wd-green);
    }

    &__time {
        font-size: var(--fs-18);
        color: var(--wd-ivory-3);
    }

    &__keys {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 12rpx;
        margin-top: 18rpx;
    }
}

.mixer-key {
    min-height: 104rpx;
    padding: 14rpx 10rpx;
    border-radius: 18rpx;
    border: 1rpx solid var(--wd-line);
    background: var(--wd-panel-2);
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 6rpx;

    &__title {
        font-size: var(--fs-20);
        color: var(--wd-ivory-2);
        text-align: center;
    }

    &__value {
        font-family: var(--font-serif);
        font-size: var(--fs-30);
        color: var(--wd-ivory);
    }

    &--duck {
        border-color: rgba(52, 211, 153, 0.32);

        .mixer-key__value {
            color: var(--wd-green);
        }
    }

    &--swell {
        border-color: var(--wd-gold-line);
        background: var(--wd-gold-fill);

        .mixer-key__title {
            color: var(--wd-gold);
        }

        .mixer-key__value {
            color: var(--wd-gold);
        }
    }

    &--fade {
        border-color: rgba(245, 158, 11, 0.36);

        .mixer-key__value {
            color: var(--wd-amber);
        }

        &.is-busy {
            opacity: 0.6;
        }
    }
}

/* ========== Cue 垫片 ========== */
.cues {
    margin-top: var(--sp-3);

    &__head {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        gap: var(--sp-2);
    }

    &__title {
        font-family: var(--font-serif);
        font-size: var(--fs-30);
        font-weight: var(--fw-medium);
        color: var(--wd-ivory);
    }

    &__count {
        font-size: var(--fs-18);
        color: var(--wd-ivory-3);
    }

    &__grid {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 16rpx;
        margin-top: 18rpx;
    }
}

.pad {
    position: relative;
    min-height: 208rpx;
    padding: 22rpx;
    box-sizing: border-box;
    border-radius: 24rpx;
    border: 1rpx solid var(--wd-line);
    background:
        radial-gradient(120% 90% at 20% 0%, rgba(214, 178, 110, 0.08) 0%, rgba(20, 20, 27, 0) 60%),
        var(--wd-panel);
    display: flex;
    flex-direction: column;
    overflow: hidden;

    &__top {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10rpx;
    }

    &__no {
        font-family: var(--font-serif);
        font-size: var(--fs-26);
        letter-spacing: 0.08em;
        color: var(--wd-gold);
    }

    &__flags {
        display: flex;
        align-items: center;
        gap: 8rpx;
    }

    &__ready {
        width: 12rpx;
        height: 12rpx;
        border-radius: var(--r-pill);
        background: rgba(246, 239, 226, 0.2);

        &.is-ready {
            background: var(--wd-green);
            box-shadow: 0 0 14rpx rgba(52, 211, 153, 0.9);
        }
    }

    &__muted {
        font-size: var(--fs-18);
        color: var(--wd-ivory-3);
    }

    &__title {
        display: block;
        margin-top: 14rpx;
        font-family: var(--font-serif);
        font-size: var(--fs-34);
        font-weight: var(--fw-medium);
        line-height: var(--lh-tight);
        color: var(--wd-ivory);
    }

    &__cue {
        display: flex;
        align-items: center;
        gap: 12rpx;
        margin-top: 14rpx;
        min-width: 0;
    }

    &__cue-time {
        flex: none;
        padding: 4rpx 12rpx;
        border-radius: 10rpx;
        border: 1rpx solid var(--wd-gold-line);
        background: var(--wd-gold-fill);
        font-family: var(--font-serif);
        font-size: var(--fs-22);
        color: var(--wd-gold);
    }

    &__cue-label {
        flex: 1;
        min-width: 0;
        font-size: var(--fs-20);
        color: var(--wd-ivory-2);
    }

    &__track {
        display: block;
        margin-top: auto;
        padding-top: 14rpx;
        font-size: var(--fs-18);
        color: var(--wd-ivory-3);
    }

    &__live-tag {
        position: absolute;
        top: 18rpx;
        right: 18rpx;
        padding: 4rpx 12rpx;
        border-radius: var(--r-pill);
        background: var(--wd-gold);
        box-shadow: 0 0 18rpx rgba(214, 178, 110, 0.5);
    }

    &__live-text {
        font-family: var(--font-serif);
        font-size: var(--fs-16);
        letter-spacing: 0.14em;
        color: #1a1510;
    }

    &.is-live {
        border-color: var(--wd-gold);
        box-shadow:
            0 0 0 1rpx rgba(214, 178, 110, 0.36),
            0 0 42rpx rgba(214, 178, 110, 0.24);
        animation: pad-breathe 1.9s ease-in-out infinite;
    }
}

.empty {
    margin-top: 18rpx;
    padding: 56rpx 28rpx;
    border-radius: 24rpx;
    border: 1rpx dashed var(--wd-line);
    text-align: center;

    &__title {
        display: block;
        font-family: var(--font-serif);
        font-size: var(--fs-29);
        color: var(--wd-ivory-2);
    }

    &__desc {
        display: block;
        margin-top: 10rpx;
        font-size: var(--fs-20);
        line-height: var(--lh-body);
        color: var(--wd-ivory-3);
    }

    &--sheet {
        margin-top: 0;
    }
}

/* ========== 平板右栏：下一环 / 道具 ========== */
.next-card,
.props-card {
    display: none;
}

.next-card {
    padding: 22rpx;
    border-radius: 24rpx;
    border: 1rpx solid rgba(245, 158, 11, 0.36);
    background: rgba(28, 22, 12, 0.86);

    &__head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10rpx;
    }

    &__label {
        font-size: var(--fs-18);
        letter-spacing: 0.16em;
        color: var(--wd-amber);
    }

    &__no {
        font-family: var(--font-serif);
        font-size: var(--fs-20);
        color: var(--wd-amber);
    }

    &__title {
        display: block;
        margin-top: 10rpx;
        font-family: var(--font-serif);
        font-size: var(--fs-34);
        font-weight: var(--fw-medium);
        color: var(--wd-ivory);
    }

    &__chips {
        display: flex;
        flex-wrap: wrap;
        gap: 10rpx;
        margin-top: 16rpx;
    }
}

.next-chip {
    padding: 8rpx 14rpx;
    border-radius: 10rpx;
    border: 1rpx solid rgba(245, 158, 11, 0.24);
    background: rgba(245, 158, 11, 0.1);
    font-size: var(--fs-18);
    line-height: var(--lh-body);
    color: #f3c26b;

    &--prop {
        border-color: var(--wd-gold-line);
        background: var(--wd-gold-fill);
        color: var(--wd-gold);
    }

    &--quiet {
        border-color: var(--wd-line);
        background: transparent;
        color: var(--wd-ivory-3);
    }
}

.props-card {
    padding: 22rpx;
    border-radius: 24rpx;
    border: 1rpx solid var(--wd-line);
    background: var(--wd-panel);

    &__head {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
    }

    &__title {
        font-family: var(--font-serif);
        font-size: var(--fs-29);
        color: var(--wd-ivory);
    }

    &__count {
        font-family: var(--font-serif);
        font-size: var(--fs-26);
        color: var(--wd-gold);
    }

    &__list {
        margin-top: 14rpx;
    }

    &__row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12rpx;
        padding: 12rpx 0;
        border-bottom: 1rpx solid rgba(246, 239, 226, 0.06);
    }

    &__name {
        flex: 1;
        min-width: 0;
        font-size: var(--fs-20);
        color: var(--wd-ivory-2);
    }

    &__status {
        flex: none;
        font-size: var(--fs-18);
        color: var(--wd-ivory-3);

        &.is-director_received {
            color: var(--wd-gold);
        }

        &.is-returned {
            color: var(--wd-green);
        }
    }

    &__empty {
        display: block;
        margin-top: 14rpx;
        font-size: var(--fs-20);
        color: var(--wd-ivory-3);
    }

    &__btn {
        margin-top: 18rpx;
        padding: 16rpx 0;
        border-radius: var(--r-pill);
        border: 1rpx solid var(--wd-gold-line);
        background: var(--wd-gold-fill);
        text-align: center;
    }

    &__btn-text {
        font-size: var(--fs-20);
        color: var(--wd-gold);
    }
}

/* ========== 底部固定预警条 ========== */
.alert {
    position: fixed;
    left: 20rpx;
    right: 20rpx;
    bottom: calc(16rpx + env(safe-area-inset-bottom));
    z-index: 80;
    display: flex;
    align-items: center;
    gap: 14rpx;
    padding: 16rpx 18rpx;
    border-radius: 24rpx;
    border: 1rpx solid rgba(245, 158, 11, 0.42);
    background: rgba(20, 17, 10, 0.95);
    backdrop-filter: blur(22px);
    box-shadow:
        0 16rpx 48rpx rgba(0, 0, 0, 0.6),
        0 0 0 1rpx rgba(245, 158, 11, 0.08);

    &__pulse {
        flex: none;
        width: 12rpx;
        height: 12rpx;
        border-radius: var(--r-pill);
        background: var(--wd-amber);
        box-shadow: 0 0 16rpx rgba(245, 158, 11, 0.9);
        animation: alert-blink 1.4s ease-in-out infinite;
    }

    &__main {
        flex: 1;
        min-width: 0;
    }

    &__head {
        display: flex;
        align-items: baseline;
        gap: 10rpx;
        min-width: 0;
    }

    &__label {
        flex: none;
        font-family: var(--font-serif);
        font-size: var(--fs-18);
        letter-spacing: 0.1em;
        color: var(--wd-amber);
    }

    &__title {
        flex: 1;
        min-width: 0;
        font-size: var(--fs-22);
        font-weight: var(--fw-medium);
        color: var(--wd-ivory);
    }

    &__scroll {
        width: 100%;
        margin-top: 8rpx;
        white-space: nowrap;
    }

    &__chips {
        display: inline-flex;
        align-items: center;
        gap: 10rpx;
        padding-right: 8rpx;
    }

    &__chip {
        flex: none;
        padding: 4rpx 12rpx;
        border-radius: 8rpx;
        background: rgba(245, 158, 11, 0.12);
        font-size: var(--fs-18);
        color: #f3c26b;

        &--prop {
            background: var(--wd-gold-fill);
            color: var(--wd-gold);
        }
    }

    &__quiet {
        display: block;
        margin-top: 6rpx;
        font-size: var(--fs-18);
        color: var(--wd-ivory-3);
    }

    &__prop {
        flex: none;
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 2rpx;
        padding: 12rpx 18rpx;
        border-radius: 16rpx;
        border: 1rpx solid var(--wd-gold-line);
        background: var(--wd-gold-fill);
    }

    &__prop-label {
        font-size: var(--fs-18);
        color: var(--wd-gold);
    }

    &__prop-count {
        font-family: var(--font-serif);
        font-size: var(--fs-25);
        color: var(--wd-gold);
    }
}

/* ========== 道具核销抽屉 ========== */
.sheet {
    position: fixed;
    top: 0;
    left: 0;
    right: 0;
    bottom: 0;
    z-index: 120;
    display: flex;
    align-items: flex-end;

    &__mask {
        position: absolute;
        top: 0;
        left: 0;
        right: 0;
        bottom: 0;
        background: rgba(0, 0, 0, 0.68);
    }

    &__panel {
        position: relative;
        width: 100%;
        max-height: 78vh;
        display: flex;
        flex-direction: column;
        border-radius: 32rpx 32rpx 0 0;
        border-top: 1rpx solid var(--wd-gold-line);
        background: var(--wd-panel);
        padding-bottom: env(safe-area-inset-bottom);
        box-shadow: 0 -20rpx 60rpx rgba(0, 0, 0, 0.55);
    }

    &__head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: var(--sp-2);
        padding: var(--sp-3) var(--sp-3) var(--sp-2) var(--sp-4);
    }

    &__head-meta {
        flex: 1;
        min-width: 0;
    }

    &__title {
        display: block;
        font-family: var(--font-serif);
        font-size: var(--fs-30);
        color: var(--wd-ivory);
    }

    &__sub {
        display: block;
        margin-top: 6rpx;
        font-size: var(--fs-18);
        color: var(--wd-ivory-3);
    }

    &__close {
        display: flex;
        align-items: center;
        justify-content: flex-end;
        color: var(--wd-ivory-2);
    }

    &__body {
        flex: 1;
        min-height: 0;
        max-height: 58vh;
    }

    &__space {
        height: var(--sp-4);
    }
}

.prop {
    margin: 0 var(--sp-3) 14rpx;
    padding: 20rpx;
    border-radius: 20rpx;
    border: 1rpx solid var(--wd-line);
    background: var(--wd-panel-2);

    &__head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12rpx;
    }

    &__name {
        flex: 1;
        min-width: 0;
        font-size: var(--fs-26);
        font-weight: var(--fw-medium);
        color: var(--wd-ivory);
    }

    &__status {
        flex: none;
        padding: 4rpx 12rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid var(--wd-line);
        font-size: var(--fs-18);
        color: var(--wd-ivory-3);

        &.is-director_received {
            border-color: var(--wd-gold-line);
            background: var(--wd-gold-fill);
            color: var(--wd-gold);
        }

        &.is-returned {
            border-color: rgba(52, 211, 153, 0.4);
            background: rgba(52, 211, 153, 0.12);
            color: var(--wd-green);
        }
    }

    &__meta {
        display: flex;
        flex-wrap: wrap;
        gap: 12rpx;
        margin-top: 10rpx;
    }

    &__meta-text {
        font-size: var(--fs-18);
        color: var(--wd-ivory-3);
    }

    &__return {
        display: flex;
        align-items: center;
        gap: 12rpx;
        margin-top: 16rpx;
    }

    &__input {
        flex: 1;
        min-width: 0;
        height: 72rpx;
        padding: 0 18rpx;
        border-radius: 14rpx;
        border: 1rpx solid var(--wd-line);
        background: rgba(11, 11, 15, 0.6);
        font-size: var(--fs-22);
        color: var(--wd-ivory);
    }

    &__ops {
        display: flex;
        gap: 12rpx;
        margin-top: 16rpx;
    }

    &__btn {
        min-width: 150rpx;
        padding: 14rpx 26rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid var(--wd-gold-line);
        background: var(--wd-gold-fill);
        text-align: center;

        &--gold {
            background: linear-gradient(135deg, #ecd49c 0%, #c9a35c 100%);
        }

        &--ghost {
            border-color: var(--wd-line);
            background: transparent;
        }
    }

    &__btn-text {
        font-size: var(--fs-20);
        color: var(--wd-gold);

        &--dark {
            font-weight: var(--fw-semibold);
            color: #1a1510;
        }
    }
}

/* ========== 平板 / iPad 横屏双栏 ========== */
@media (min-width: 720px) {
    .stage {
        padding-left: 48rpx;
        padding-right: 48rpx;
        padding-bottom: 60rpx;
    }

    .console {
        display: grid;
        grid-template-columns: minmax(0, 1.35fr) minmax(360px, 0.65fr);
        grid-template-areas:
            'offline offline'
            'cues side';
        gap: 20px;
        align-items: start;
    }

    .offline {
        grid-area: offline;
    }

    .side {
        grid-area: side;
    }

    .mixer {
        margin-top: 0;
    }

    .cues {
        grid-area: cues;
        margin-top: 0;
    }

    .next-card {
        display: block;
        margin-top: 20px;
    }

    .props-card {
        display: block;
        margin-top: 20px;
    }

    .cues__grid {
        grid-template-columns: repeat(auto-fill, minmax(230px, 1fr));
    }

    .pad {
        min-height: 200px;
    }

    .alert {
        display: none;
    }
}

@keyframes pad-breathe {
    0%,
    100% {
        box-shadow:
            0 0 0 1rpx rgba(214, 178, 110, 0.32),
            0 0 24rpx rgba(214, 178, 110, 0.18);
    }
    50% {
        box-shadow:
            0 0 0 2rpx rgba(214, 178, 110, 0.6),
            0 0 56rpx rgba(214, 178, 110, 0.4);
    }
}

@keyframes alert-blink {
    0%,
    100% {
        opacity: 1;
    }
    50% {
        opacity: 0.3;
    }
}

@media (prefers-reduced-motion: reduce) {
    .pad.is-live,
    .alert__pulse {
        animation: none;
    }
}
</style>
