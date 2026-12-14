<template>
    <page-shell
        title="督导离线音控台"
        bg="transparent"
        :show-back="true"
        nav-variant="transparent"
        nav-tone="light"
    >
        <view class="stage" :style="{ paddingTop: navPx + 'px' }">
            <!-- 8 位场控口令解锁门禁 -->
            <view v-if="mode === 'locked'" class="gate">
                <view class="gate__panel">
                    <text class="gate__eyebrow">DIRECTOR SOUNDPAD</text>
                    <text class="gate__title">输入 8 位场控口令</text>
                    <input
                        v-model="padInput"
                        class="gate__input t-num"
                        type="text"
                        maxlength="8"
                        confirm-type="done"
                        placeholder="区分大小写 · 8 位字母数字"
                        placeholder-class="ph"
                        @confirm="unlock"
                    />
                    <view
                        class="gate__btn press-spring"
                        :class="{ 'is-busy': unlocking }"
                        @tap="unlock"
                    >
                        <text class="gate__btn-text">{{ unlocking ? '解锁中' : '解锁音控台' }}</text>
                    </view>
                    <text v-if="loadError" class="gate__error">{{ loadError }}</text>
                </view>
            </view>

            <view v-else-if="loading" class="state">
                <view class="sk sk--head" />
                <view class="sk sk--card" />
                <view class="sk sk--card" />
            </view>

            <view v-else-if="loadError && !cockpit" class="state state--center">
                <text class="state__title">音控台暂时打不开</text>
                <text class="state__desc">{{ loadError }}</text>
                <view
                    class="state__btn press-spring"
                    @tap="mode === 'pad' ? backToGate() : load()"
                >
                    <text class="state__btn-text">{{
                        mode === 'pad' ? '重新输入场控码' : '重新加载'
                    }}</text>
                </view>
            </view>

            <template v-else-if="cockpit">
                <button v-if="versionChanged" @tap="confirmVersionChange">
                    执行版已变化，已暂停推进，点此核对新版
                </button>
                <!-- 紧凑演播顶眉 -->
                <view class="head">
                    <view class="head__left">
                        <text class="head__title ellipsis">{{ coupleNames }}</text>
                        <view class="head__live">
                            <view class="head__dot" :class="{ 'is-on': player.playing }" />
                            <text class="head__live-t t-num">
                                LIVE {{ liveSceneNo ? `NO.${padNo(liveSceneNo)}` : '待起播' }}
                            </text>
                            <text v-if="currentScene" class="head__scene ellipsis">{{
                                currentScene.title
                            }}</text>
                        </view>
                    </view>
                    <view class="head__badges">
                        <view class="badge" :class="`is-${sync.status.value}`" @tap="sync.tick()">
                            <view class="badge__dot" />
                            <text class="badge__t">{{ syncLabel }}</text>
                        </view>
                        <view
                            class="badge"
                            :class="{ 'is-keep': screenKeep.keepOn.value }"
                            @tap="toggleKeepScreen"
                        >
                            <text class="badge__t">{{ screenKeep.keepOn.value ? '常亮' : '息屏' }}</text>
                        </view>
                    </view>
                </view>

                <!-- 离线缓存条 -->
                <view class="offline">
                    <view v-if="isOfflineFallback" class="offline__fallback">
                        <text class="offline__fallback-t"
                            >离线兜底 · V{{ offlineVersionNo || 1 }} ·
                            {{ offlineReady ? '清单与音轨已校验' : '资料不完整' }}</text
                        >
                        <view class="offline__reconnect press-spring" @tap="load()">
                            <text class="offline__reconnect-t">重连</text>
                        </view>
                    </view>
                    <view class="offline__row">
                        <view class="offline__info">
                            <view
                                class="offline__dot"
                                :class="{ 'is-ready': offlineReady && !versionChanged }"
                            />
                            <text class="offline__label"
                                >V{{ executionVersion }} ·
                                {{
                                    offlineReady && !versionChanged ? '离线就绪' : '离线音轨'
                                }}</text
                            >
                            <text class="offline__num t-num">{{ cachedCount }}/{{ totalTracks }}</text>
                            <text v-if="cacheSizeLabel" class="offline__size t-num">{{ cacheSizeLabel }}</text>
                        </view>
                        <view class="offline__ops">
                            <view
                                v-if="cachedCount > 0 && !downloading"
                                class="offline__clear"
                                @tap="clearCache"
                            >
                                <text class="offline__clear-t">清缓存</text>
                            </view>
                            <view
                                class="offline__btn press-spring"
                                :class="{ 'is-busy': downloading }"
                                @tap="startOfflineCache"
                            >
                                <text class="offline__btn-t">{{
                                    downloading
                                        ? `${downloadInfo.percent}%`
                                        : offlineReady && !versionChanged
                                        ? '校验缓存'
                                        : '离线缓存本场'
                                }}</text>
                            </view>
                        </view>
                    </view>
                    <view v-if="downloading" class="offline__bar">
                        <view class="offline__fill" :style="{ width: downloadInfo.percent + '%' }" />
                    </view>
                </view>

                <!-- 主演播台：手机单栏 / 平板横屏双栏 -->
                <view class="console">
                    <view class="side" :style="{ top: navPx + 'px' }">
                        <soundpad-mixer
                            :playing="player.playing"
                            :track-title="player.currentTrackTitle"
                            :current-time="player.currentTime"
                            :duration="player.duration"
                            :volume="player.volume"
                            :fading="fading"
                            @toggle="togglePlay"
                            @seek="onSeek"
                            @seek-delta="onSeekDelta"
                            @set-volume="onSetVolume"
                            @duck="duck"
                            @swell="swell"
                            @fade-only="fadeOnly"
                            @fade-next="fadeToNext"
                        />

                        <!-- 平板右栏：避讳速览 + 下一环预警 + 道具核销入口 -->
                        <view v-if="tabooAlerts.length" class="side-taboo">
                            <text class="side-taboo__k">避讳红线</text>
                            <text class="side-taboo__v ellipsis">{{
                                tabooAlerts.map((t) => t.content || t.title).join(' · ')
                            }}</text>
                        </view>

                        <view class="next-card">
                            <view class="next-card__head">
                                <text class="next-card__k">下一环预警</text>
                                <text class="next-card__no t-num">{{
                                    nextScene ? `NO.${padNo(nextScene.scene_no)}` : 'END'
                                }}</text>
                            </view>
                            <text class="next-card__title">{{
                                nextScene ? nextScene.title : '已是最后一环'
                            }}</text>
                            <view v-if="hasNextCue" class="next-chips">
                                <text v-if="nextCue.standby_tip" class="nchip nchip--standby"
                                    >催场 · {{ nextCue.standby_tip }}</text
                                >
                                <text v-if="nextCue.light_tip" class="nchip nchip--light"
                                    >追光 · {{ nextCue.light_tip }}</text
                                >
                                <text v-if="nextCue.mic_tip" class="nchip nchip--mic"
                                    >麦位 · {{ nextCue.mic_tip }}</text
                                >
                                <text
                                    v-for="tag in nextPropTags"
                                    :key="tag"
                                    class="nchip nchip--prop"
                                    >道具 · {{ tag }}</text
                                >
                            </view>
                            <text v-else class="next-quiet">无特殊提示</text>

                            <view class="prop-trigger press-spring" @tap="propVisible = true">
                                <text class="prop-trigger__t"
                                    >贵重道具核销 ({{ handledPropCount }}/{{ criticalProps.length }})</text
                                >
                            </view>
                        </view>
                    </view>

                    <view class="pads">
                        <soundpad-pad-grid
                            :scenes="scenes"
                            :live-scene-no="liveSceneNo"
                            :next-scene-no="nextScene?.scene_no || 0"
                            :cached-map="cachedMap"
                            @trigger="playScene"
                        />
                    </view>
                </view>

                <view class="foot-space" />
            </template>
        </view>

        <!-- 移动端底部固定预警 + 道具核销入口 -->
        <template #bottom>
            <view v-if="cockpit" class="alert-bar">
                <view class="alert-bar__dot" />
                <view class="alert-bar__main">
                    <view class="alert-bar__head">
                        <text class="alert-bar__tag t-num">
                            NEXT {{ nextScene ? `NO.${padNo(nextScene.scene_no)}` : 'END' }}
                        </text>
                        <text class="alert-bar__title ellipsis">{{
                            nextScene ? nextScene.title : '已是最后一环'
                        }}</text>
                    </view>
                    <scroll-view v-if="hasNextCue" class="alert-bar__scroll" scroll-x :show-scrollbar="false">
                        <view class="alert-bar__chips">
                            <text v-if="nextCue.standby_tip" class="achip">催场 {{ nextCue.standby_tip }}</text>
                            <text v-if="nextCue.light_tip" class="achip">追光 {{ nextCue.light_tip }}</text>
                            <text v-if="nextCue.mic_tip" class="achip">麦位 {{ nextCue.mic_tip }}</text>
                            <text v-for="tag in nextPropTags" :key="tag" class="achip achip--prop"
                                >道具 {{ tag }}</text
                            >
                        </view>
                    </scroll-view>
                </view>
                <view class="alert-bar__prop press-spring" @tap="propVisible = true">
                    <text class="alert-bar__prop-k">道具</text>
                    <text class="alert-bar__prop-v t-num">{{ handledPropCount }}/{{ criticalProps.length }}</text>
                </view>
            </view>
        </template>

        <soundpad-props-sheet
            v-model="propVisible"
            :critical-props="criticalProps"
            :prop-busy-id="propBusyId"
            @receive="(p) => updateProp(p, 'receive')"
            @return="(p, name) => updateProp(p, 'return', name)"
            @reset="resetProp"
        />
    </page-shell>
    <app-toast />
</template>

<script setup lang="ts">
import { isOfflineCockpitReady } from '../../composables/offline-cockpit-store'
import { computed, onMounted, ref } from 'vue'
import { onHide, onLoad, onShow, onUnload } from '@dcloudio/uni-app'
import type { WeddingDirectorCue, WeddingMaterialPropDto } from '@shared/contracts'
import {
    advanceWeddingLiveScene,
    advanceWeddingPadScene,
    getWeddingLiveCockpit,
    getWeddingLiveState,
    getWeddingPadLiveState,
    getWeddingPadSnapshot,
    updateWeddingPadProp,
    updateWeddingPropHandover
} from '@/api/wedding-live'
import type { WeddingLiveCockpit, WeddingLiveScene } from '@/api/wedding-live'
import { toast } from '@/composables/useToast'
import { getNavBarHeight } from '@/platform/device'
import { useUserStore } from '@/stores/user'
import { haptic } from '@/utils/haptics'
import { useWeddingAudioEngine } from '../../composables/useWeddingAudioEngine'
import { useOfflineAudioCache } from '../../composables/useOfflineAudioCache'
import type { OfflineAudioProgress } from '../../composables/useOfflineAudioCache'
import {
    shouldUseOfflineFallback,
    useOfflineCockpitCache
} from '../../composables/useOfflineCockpitCache'
import type { OfflineCockpitScope } from '../../composables/offline-cockpit-store'
import { useKeepScreenOn } from '../../composables/useKeepScreenOn'
import { useLiveSync } from '../../composables/useLiveSync'
import SoundpadMixer from '../../components/soundpad-mixer.vue'
import SoundpadPadGrid from '../../components/soundpad-pad-grid.vue'
import SoundpadPropsSheet from '../../components/soundpad-props-sheet.vue'

type SoundpadMode = 'locked' | 'staff' | 'pad'
type PropAction = 'receive' | 'return' | 'reset'

const navPx = getNavBarHeight()
const engine = useWeddingAudioEngine()
const player = engine.state
const audioCache = useOfflineAudioCache()
const cockpitCache = useOfflineCockpitCache()
const screenKeep = useKeepScreenOn()
const userStore = useUserStore()

const mode = ref<SoundpadMode>('locked')
const orderId = ref(0)
const padCode = ref('')
const padInput = ref('')
const unlocking = ref(false)
const loading = ref(false)
const loadError = ref('')

const cockpit = ref<WeddingLiveCockpit | null>(null)
const liveSceneNo = ref(0)
const fading = ref(false)

/** 断网冷启动兜底态：本地清单 + 本地音轨继续播 */
const isOfflineFallback = ref(false)
const offlineCachedAt = ref(0)
const offlineVersionNo = ref(0)

const cachedMap = ref<Record<string, string>>({})
const cacheSizeLabel = ref('')
const downloading = ref(false)
const downloadInfo = ref<OfflineAudioProgress>({ done: 0, total: 0, percent: 0, currentTitle: '' })

const propVisible = ref(false)
const propBusyId = ref(0)

/** 会话代次：切场 / 退场 / 卸载时递增，异步返回后据此丢弃过期结果 */
let sessionGen = 0

const versionChanged = ref(false)
const executionVersion = computed(() => Number(cockpit.value?.program?.version_no || 0))

function confirmVersionChange() {
    uni.showModal({
        title: '更新现场执行版',
        content:
            '当前为 V' +
            executionVersion.value +
            '。请与团队核对，刷新后按最新环节继续。刷新将停止正在播放的音轨。',
        confirmText: '刷新版本',
        success: ({ confirm }) => {
            if (!confirm || !versionChanged.value) return
            engine.reset()
            void load()
        }
    })
}

const sync = useLiveSync({
    intervalMs: 4000,
    fetchState: ({ programRev, timelineRev, propsRev, timelineAt, propsAt }) => {
        if (mode.value === 'staff' && orderId.value > 0) {
            return getWeddingLiveState({
                order_id: orderId.value,
                since_program_rev: programRev,
                since_timeline_rev: timelineRev,
                since_props_rev: propsRev,
                since_timeline_at: timelineAt,
                since_props_at: propsAt
            })
        }
        if (mode.value === 'pad' && padCode.value) {
            return getWeddingPadLiveState({
                pad_code: padCode.value,
                since_program_rev: programRev,
                since_timeline_rev: timelineRev,
                since_props_rev: propsRev,
                since_timeline_at: timelineAt,
                since_props_at: propsAt
            })
        }
        return Promise.resolve(null)
    },
    onState: (state) => {
        if (!cockpit.value) return
        if (
            state.execution_version != null &&
            Number(state.execution_version) !== executionVersion.value
        ) {
            versionChanged.value = true
            return
        }
        if (versionChanged.value) return
        // 心跳成功即退出离线兜底：播音完全不中断，环节 / 道具已通过本回调同步
        if (isOfflineFallback.value) isOfflineFallback.value = false
        const remoteScene = Number(state.current_live_scene_no || 0)
        if (remoteScene !== liveSceneNo.value) {
            liveSceneNo.value = remoteScene
        }
        if (state.materials && Array.isArray(state.materials.lists)) {
            const nextMaterials = { ...cockpit.value.materials, lists: state.materials.lists }
            if (state.materials.summary) {
                nextMaterials.summary = {
                    ...nextMaterials.summary,
                    ...state.materials.summary
                } as typeof nextMaterials.summary
            }
            cockpit.value.materials = nextMaterials
        }
    }
})

const workspaceId = computed(() => Number(cockpit.value?.workspace?.id || 0))
const scenes = computed<WeddingLiveScene[]>(() => cockpit.value?.scenes_flat || [])
const manifest = computed(() => cockpit.value?.offline_audio_manifest || [])
const tabooAlerts = computed(() => cockpit.value?.workspace?.taboo_alerts || [])

const coupleNames = computed(() => {
    const ws = cockpit.value?.workspace
    const names = [ws?.groom_name, ws?.bride_name].map((v) => String(v || '').trim()).filter(Boolean)
    return names.join(' & ') || cockpit.value?.order?.order_sn || '现场音控台'
})

const syncLabel = computed(() => {
    if (sync.status.value === 'offline') return '离线'
    if (sync.status.value === 'syncing') return '同步中'
    return '同频'
})

const currentScene = computed(
    () => scenes.value.find((s) => Number(s.scene_no) === liveSceneNo.value) || null
)
const nextScene = computed(
    () => scenes.value.find((s) => Number(s.scene_no) > liveSceneNo.value) || null
)
const nextCue = computed<WeddingDirectorCue>(() => nextScene.value?.director_cue || {})
const nextPropTags = computed(() =>
    Array.isArray(nextCue.value.prop_tags) ? nextCue.value.prop_tags.filter(Boolean) : []
)
const hasNextCue = computed(() =>
    Boolean(
        nextCue.value.standby_tip ||
            nextCue.value.light_tip ||
            nextCue.value.mic_tip ||
            nextPropTags.value.length
    )
)

const totalTracks = computed(() => manifest.value.length)
const cachedCount = computed(() => {
    const map = cachedMap.value
    return manifest.value.filter((item) => Boolean(item.audio_url && map[item.audio_url])).length
})

const criticalProps = computed(() =>
    (cockpit.value?.materials?.lists || []).filter((p) => Number(p.is_critical_prop) === 1)
)
const handledPropCount = computed(
    () =>
        criticalProps.value.filter(
            (p) => p.handover_status === 'director_received' || p.handover_status === 'returned'
        ).length
)

function padNo(n: number) {
    return String(Math.max(0, Math.floor(Number(n) || 0))).padStart(2, '0')
}

/** 当前离线快照隔离范围：登录服务人员按 userId+orderId，场控口令按口令哈希 */
function resolveCurrentScope(): OfflineCockpitScope | null {
    if (mode.value === 'staff' && userStore.userId > 0 && orderId.value > 0) {
        return { mode: 'staff', userId: userStore.userId, orderId: orderId.value }
    }
    if (mode.value === 'pad' && /^[A-Za-z0-9]{8}$/.test(padCode.value)) {
        return { mode: 'pad', padCode: padCode.value }
    }
    return null
}

const offlineReady = ref(false)

function refreshCacheStats() {
    if (workspaceId.value <= 0) return
    cachedMap.value = audioCache.getCachedMap(workspaceId.value)
    const scope = resolveCurrentScope()
    offlineReady.value = isOfflineCockpitReady(
        scope ? cockpitCache.loadSnapshot(scope) : null,
        cockpit.value,
        cachedMap.value
    )
    cacheSizeLabel.value = audioCache.getCacheStats(workspaceId.value).formattedSize
}

function toggleKeepScreen() {
    screenKeep.toggle()
    haptic('light', 'soundpad-screen')
    toast.info(screenKeep.keepOn.value ? '已开启常亮' : '已关闭常亮')
}

async function load() {
    if (mode.value === 'staff' && orderId.value <= 0) return
    if (mode.value === 'pad' && !/^[A-Za-z0-9]{8}$/.test(padCode.value)) return
    const loadGen = ++sessionGen
    downloading.value = false
    const prevWorkspaceId = workspaceId.value
    sync.stop()
    loading.value = true
    loadError.value = ''
    try {
        const data =
            mode.value === 'pad'
                ? await getWeddingPadSnapshot({ pad_code: padCode.value })
                : await getWeddingLiveCockpit({ order_id: orderId.value })
        if (loadGen !== sessionGen) return
        // 进入新场次或切场：统一清空全局单例音频引擎，杜绝彩排页或上一场残音
        if (Number(data.workspace?.id || 0) !== prevWorkspaceId) {
            engine.reset()
        }
        cockpit.value = data
        versionChanged.value = false
        liveSceneNo.value = Number(data.program?.current_live_scene_no || 0)
        isOfflineFallback.value = false
        refreshCacheStats()
        // 切场必须归零旧水位，避免上一场高水位污染新场次
        sync.resetWatermarks(data.live_versions)
        sync.start(false)
        // 联网成功即刷新本地最小可执行清单，保证断网冷启动有据可依
        const scope = resolveCurrentScope()
        if (scope) {
            cockpitCache.saveSnapshot(scope, data, { lastLiveSceneNo: liveSceneNo.value })
            refreshCacheStats()
        }
    } catch (err: any) {
        if (loadGen !== sessionGen) return
        const scope = resolveCurrentScope()
        const cached = scope && shouldUseOfflineFallback(err) ? cockpitCache.loadSnapshot(scope) : null
        if (cached) {
            // 断网冷启动：本地清单 + 本地音轨继续播，绝不落空白报错页
            if (Number(cached.cockpit?.workspace?.id || 0) !== prevWorkspaceId) {
                engine.reset()
            }
            cockpit.value = cached.cockpit as WeddingLiveCockpit
            liveSceneNo.value =
                cached.last_live_scene_no || Number(cached.cockpit?.program?.current_live_scene_no || 0)
            isOfflineFallback.value = true
            offlineCachedAt.value = cached.cached_at
            offlineVersionNo.value = cached.program_version_no
            loadError.value = ''
            refreshCacheStats()
            // 进入后台轻量探测：网络恢复即自动退出兜底，不弹窗打断播音
            sync.resetWatermarks(cached.cockpit?.live_versions)
            sync.start(false)
            toast.info(
                offlineReady.value ? '已进入离线模式，可继续本地播音' : '离线资料不完整，请联网校验'
            )
            return
        }
        cockpit.value = null
        isOfflineFallback.value = false
        loadError.value = String(err?.message || '加载失败，请重试')
    } finally {
        if (loadGen === sessionGen) loading.value = false
    }
}

async function unlock() {
    if (unlocking.value) return
    const code = padInput.value.trim().slice(0, 8)
    padInput.value = code
    if (!/^[A-Za-z0-9]{8}$/.test(code)) {
        toast.info('请输入 8 位场控口令（区分大小写）')
        return
    }
    unlocking.value = true
    padCode.value = code
    mode.value = 'pad'
    await load()
    unlocking.value = false
}

function backToGate() {
    sessionGen += 1
    downloading.value = false
    versionChanged.value = false
    engine.reset()
    sync.stop()
    liveSceneNo.value = 0
    fading.value = false
    mode.value = 'locked'
    cockpit.value = null
    padInput.value = ''
    padCode.value = ''
    loadError.value = ''
    isOfflineFallback.value = false
    offlineCachedAt.value = 0
    offlineVersionNo.value = 0
}

/** 触发环节 Cue：无配乐环节自动平滑淡出上一曲并推进同步游标，绝不卡死 */
function playScene(scene: WeddingLiveScene) {
    if (versionChanged.value) return confirmVersionChange()
    haptic('medium')
    sync.markLocalMutation()
    void reportLiveScene(scene.scene_no)

    if (!scene.audio_url) {
        if (player.playing) {
            void engine.fadeOutOnly(1200)
        }
        toast.info(`NO.${padNo(scene.scene_no)} 无配乐 · 已静音推进`)
        return
    }

    engine.playCue({
        url: scene.audio_url,
        title: scene.track_title,
        sceneNo: scene.scene_no,
        cueSec: Number(scene.cue_sec || 0),
        resolveLocalSrc: (url) => audioCache.resolveLocalSrc(workspaceId.value, url)
    })
}

function togglePlay() {
    if (!player.currentUrl) {
        const first = currentScene.value || scenes.value.find((s) => Boolean(s.audio_url))
        if (first) playScene(first)
        else toast.info('当前无可播放曲目')
        return
    }
    engine.togglePlay()
}

function onSeek(sec: number) {
    engine.seek(sec)
}

function onSeekDelta(delta: number) {
    haptic('light', 'soundpad-nudge')
    engine.seekByDelta(delta)
}

function onSetVolume(vol: number) {
    engine.setVolume(vol)
}

function duck() {
    haptic('light', 'soundpad-duck')
    engine.duckTo(0.28, 1500)
}

function swell() {
    haptic('light', 'soundpad-swell')
    engine.swellTo(1.0, 800)
}

async function fadeOnly() {
    if (fading.value) return
    fading.value = true
    haptic('medium')
    try {
        await engine.fadeOutOnly(1800)
    } finally {
        fading.value = false
    }
}

async function fadeToNext() {
    if (versionChanged.value) return confirmVersionChange()
    if (fading.value) return
    fading.value = true
    haptic('medium')
    const gen = sessionGen
    try {
        const finished = await engine.fadeOutAndPause(2800)
        if (!finished || gen !== sessionGen || mode.value === 'locked') return
        const next = nextScene.value
        if (next) playScene(next)
        else toast.info('已是最后一环')
    } finally {
        if (gen === sessionGen) fading.value = false
    }
}

async function reportLiveScene(sceneNo: number) {
    if (versionChanged.value) return
    const gen = sessionGen
    liveSceneNo.value = sceneNo
    // 离线或在线推进环节都把游标刷回本地快照：二次强杀冷启动仍回到准确环节
    const scope = resolveCurrentScope()
    if (scope) cockpitCache.updateLastLiveScene(scope, sceneNo)
    try {
        const res =
            mode.value === 'pad'
                ? await advanceWeddingPadScene({
                      pad_code: padCode.value,
                      scene_no: sceneNo,
                      expected_version_no: executionVersion.value
                  })
                : await advanceWeddingLiveScene({
                      order_id: orderId.value,
                      scene_no: sceneNo,
                      expected_version_no: executionVersion.value
                  })
        if (gen !== sessionGen || versionChanged.value) return
        const cur = Number(res?.current_live_scene_no)
        if (Number.isFinite(cur)) liveSceneNo.value = cur
    } catch {
        /* 断网保持本地游标，不打断播音 */
    }
}

async function startOfflineCache() {
    if (downloading.value || workspaceId.value <= 0) return
    if (!manifest.value.length) {
        toast.info('本场暂未配置配乐')
        return
    }
    if (versionChanged.value) return confirmVersionChange()
    const generation = sessionGen
    const scope = resolveCurrentScope()
    const current = cockpit.value
    if (!scope || !current) return toast.info('场次信息不完整，请刷新后再试')
    downloading.value = true
    downloadInfo.value = { done: 0, total: manifest.value.length, percent: 0, currentTitle: '' }
    try {
        const res = await audioCache.downloadAllTracks(workspaceId.value, manifest.value, (info) => {
                if (generation === sessionGen) downloadInfo.value = info
        })
        if (generation !== sessionGen || current !== cockpit.value || versionChanged.value) return
        refreshCacheStats()
        if (res.unsupported) {
            toast.info('当前环境不支持本地缓存，将在线播音')
        } else {
            const saved = cockpitCache.saveSnapshot(scope, current, {
                lastLiveSceneNo: liveSceneNo.value
            })
            refreshCacheStats()
            if (!saved || !offlineReady.value) {
                offlineReady.value = false
                toast.info('执行清单或音频校验失败，请检查存储空间并重新缓存')
            } else if (res.failedCount > 0) {
                toast.info(`已离线 ${res.cachedCount} 首，${res.failedCount} 首失败`)
            } else {
                haptic('medium')
                toast.success('本场配乐已全部离线就绪')
            }
        }
    } catch {
        if (generation === sessionGen) toast.info('离线缓存异常，可继续在线播音')
    } finally {
        if (generation === sessionGen) downloading.value = false
    }
}

function clearCache() {
    if (workspaceId.value <= 0) return
    uni.showModal({
        title: '清理离线缓存',
        content: '清理后将在播音时重新拉取远端音频，确认清理？',
        success: (res) => {
            if (!res.confirm) return
            audioCache.clearWorkspaceCache(workspaceId.value)
            const scope = resolveCurrentScope()
            if (scope) cockpitCache.removeSnapshot(scope)
            refreshCacheStats()
            toast.success('缓存已清理')
        }
    })
}

async function updateProp(prop: WeddingMaterialPropDto, action: PropAction, returnedToName = '') {
    if (propBusyId.value) return
    if (action === 'return' && !returnedToName.trim()) {
        toast.info('请填写签收人姓名')
        return
    }
    propBusyId.value = prop.id
    sync.markLocalMutation()
    try {
        const payload = {
            prop_id: prop.id,
            action,
            ...(returnedToName.trim() ? { returned_to_name: returnedToName.trim() } : {})
        }
        const res =
            mode.value === 'pad'
                ? await updateWeddingPadProp({ pad_code: padCode.value, ...payload })
                : await updateWeddingPropHandover({ order_id: orderId.value, ...payload })
        if (cockpit.value) cockpit.value.materials = res.materials
        haptic('medium')
        toast.success(action === 'receive' ? '已点收' : action === 'return' ? '已归还核销' : '已重置')
    } catch (err: any) {
        toast.error(String(err?.message || '道具状态更新失败'))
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

onLoad((options: any) => {
    screenKeep.enable()
    const oid = Number(options?.order_id || 0)
    const code = String(options?.pad_code || '').trim().slice(0, 8)
    if (oid > 0) {
        orderId.value = oid
        mode.value = 'staff'
        void load()
        return
    }
    if (/^[A-Za-z0-9]{8}$/.test(code)) {
        padCode.value = code
        mode.value = 'pad'
        void load()
        return
    }
    padInput.value = code
    mode.value = 'locked'
})

onMounted(() => {
    audioCache.cleanupExpiredCaches(7)
    cockpitCache.cleanupExpiredSnapshots(7)
})

onShow(() => {
    screenKeep.enable()
    if (cockpit.value) {
        refreshCacheStats()
        sync.start(true)
    }
})

onHide(() => {
    sync.stop()
    screenKeep.disable()
})

onUnload(() => {
    sessionGen += 1
    engine.reset()
    sync.stop()
    screenKeep.disable()
})
</script>

<style lang="scss" scoped>
.stage {
    min-height: 100vh;
    background: linear-gradient(180deg, var(--c-stage-bg-top) 0%, var(--c-stage-bg) 32%, var(--c-stage-bg) 100%);
    color: var(--c-stage-ink);
}

.gate {
    min-height: 75vh;
    padding: var(--sp-5) var(--page-gutter);
    display: flex;
    align-items: center;
    justify-content: center;
}

.gate__panel {
    width: 100%;
    padding: var(--sp-5) var(--sp-4);
    border-radius: var(--r-xl);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line-strong);
    box-shadow: var(--shadow-stage-gold);
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}

.gate__eyebrow {
    font-size: var(--fs-20);
    color: var(--c-stage-gold);
    letter-spacing: 0.14em;
}

.gate__title {
    font-size: var(--fs-2xl);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.gate__input {
    height: 96rpx;
    padding: 0 var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line-strong);
    color: var(--c-stage-gold-soft);
    font-size: var(--fs-xl);
    text-align: center;
    letter-spacing: 0.16em;
}

.gate__btn {
    height: 92rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
    display: flex;
    align-items: center;
    justify-content: center;
}

.gate__btn.is-busy {
    opacity: 0.5;
}

.gate__btn-text {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-on-gold);
}

.gate__error {
    font-size: var(--fs-xs);
    color: var(--c-stage-danger);
    text-align: center;
}

.state {
    padding: var(--sp-4);
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}

.state--center {
    padding-top: var(--sp-7);
    align-items: center;
    text-align: center;
}

.state__title {
    font-size: var(--fs-xl);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.state__desc {
    font-size: var(--fs-md);
    color: var(--c-stage-ink-2);
}

.state__btn {
    margin-top: var(--sp-2);
    padding: var(--sp-2) var(--sp-5);
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
}

.state__btn-text {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-on-gold);
}

.sk {
    border-radius: var(--r-lg);
    background: var(--c-stage-surface);
}

.sk--head {
    height: 96rpx;
}

.sk--card {
    height: 260rpx;
}

.head {
    padding: var(--sp-2) var(--page-gutter) var(--sp-2);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}

.head__left {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 4rpx;
}

.head__title {
    font-size: var(--fs-xl);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.head__live {
    display: flex;
    align-items: center;
    gap: var(--sp-1);
}

.head__dot {
    width: 12rpx;
    height: 12rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-ink-3);
}

.head__dot.is-on {
    background: var(--c-stage-gold);
}

.head__live-t {
    font-size: var(--fs-20);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.head__scene {
    flex: 1;
    min-width: 0;
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.head__badges {
    flex-shrink: 0;
    display: flex;
    gap: var(--sp-1);
}

.badge {
    display: inline-flex;
    align-items: center;
    gap: 6rpx;
    padding: 8rpx var(--sp-2);
    border-radius: var(--r-pill);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line);
}

.badge__dot {
    width: 10rpx;
    height: 10rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-success);
}

.badge.is-offline .badge__dot {
    background: var(--c-stage-danger);
}

.badge.is-keep {
    background: var(--c-stage-gold-bg);
    border-color: var(--c-stage-gold-border);
}

.badge__t {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-2);
}

.badge.is-keep .badge__t {
    color: var(--c-stage-gold-soft);
}

.offline {
    margin: 0 var(--page-gutter) var(--sp-3);
    padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line);
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.offline__row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}

.offline__fallback {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
    padding: 8rpx var(--sp-2);
    border-radius: var(--r-xs);
    background: var(--c-stage-warning-bg);
    border: 1rpx solid var(--c-stage-warning-border);
}

.offline__fallback-t {
    flex: 1;
    min-width: 0;
    font-size: var(--fs-20);
    color: var(--c-stage-warning);
}

.offline__reconnect {
    flex-shrink: 0;
    padding: 4rpx var(--sp-2);
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
}

.offline__reconnect-t {
    font-size: var(--fs-20);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.offline__info {
    display: flex;
    align-items: center;
    gap: var(--sp-1);
}

.offline__dot {
    width: 12rpx;
    height: 12rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-warning);
}

.offline__dot.is-ready {
    background: var(--c-stage-success);
}

.offline__label {
    font-size: var(--fs-xs);
    color: var(--c-stage-ink-2);
}

.offline__num {
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.offline__size {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-3);
}

.offline__ops {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.offline__clear {
    padding: 8rpx var(--sp-2);
}

.offline__clear-t {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-3);
}

.offline__btn {
    padding: 10rpx var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
}

.offline__btn.is-busy {
    opacity: 0.6;
}

.offline__btn-t {
    font-size: var(--fs-22);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.offline__bar {
    height: 6rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-line);
    overflow: hidden;
}

.offline__fill {
    height: 100%;
    background: var(--c-stage-gold-grad);
}

.console {
    padding: 0 var(--page-gutter);
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}

.side {
    position: sticky;
    z-index: 20;
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.side-taboo,
.next-card {
    display: none;
}

.foot-space {
    height: calc(156rpx + var(--safe-bottom));
}

.alert-bar {
    position: fixed;
    left: var(--sp-3);
    right: var(--sp-3);
    bottom: calc(var(--sp-3) + var(--safe-bottom));
    z-index: 40;
    padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-lg);
    background: var(--c-stage-dock-bg);
    border: 1rpx solid var(--c-stage-warning-border);
    box-shadow: var(--shadow-stage-dock);
    backdrop-filter: blur(20px);
    -webkit-backdrop-filter: blur(20px);
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.alert-bar__dot {
    width: 12rpx;
    height: 12rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-warning);
    flex-shrink: 0;
}

.alert-bar__main {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 6rpx;
}

.alert-bar__head {
    display: flex;
    align-items: center;
    gap: var(--sp-1);
}

.alert-bar__tag {
    flex-shrink: 0;
    font-size: var(--fs-20);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-warning);
}

.alert-bar__title {
    flex: 1;
    min-width: 0;
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.alert-bar__scroll {
    white-space: nowrap;
}

.alert-bar__chips {
    display: inline-flex;
    gap: var(--sp-1);
}

.achip {
    padding: 4rpx 10rpx;
    border-radius: var(--r-xs);
    font-size: var(--fs-20);
    color: var(--c-stage-ink-2);
    background: var(--c-stage-surface-2);
}

.achip--prop {
    color: var(--c-stage-danger);
    background: var(--c-stage-danger-bg);
}

.alert-bar__prop {
    flex-shrink: 0;
    padding: var(--sp-2);
    border-radius: var(--r-md);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 2rpx;
}

.alert-bar__prop-k {
    font-size: var(--fs-18);
    color: var(--c-stage-gold-soft);
}

.alert-bar__prop-v {
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

@media (min-width: 720px) {
    .console {
        flex-direction: row-reverse;
        align-items: flex-start;
    }

    .pads {
        flex: 1;
        min-width: 0;
    }

    .side {
        width: 340px;
        flex-shrink: 0;
    }

    .side-taboo {
        display: flex;
        align-items: center;
        gap: var(--sp-2);
        padding: var(--sp-2) var(--sp-3);
        border-radius: var(--r-md);
        background: var(--c-stage-danger-bg);
        border: 1rpx solid var(--c-stage-danger-border);
    }

    .side-taboo__k {
        flex-shrink: 0;
        font-size: var(--fs-20);
        font-weight: var(--fw-semibold);
        color: var(--c-stage-danger);
    }

    .side-taboo__v {
        flex: 1;
        font-size: var(--fs-22);
        color: var(--c-stage-ink);
    }

    .next-card {
        display: flex;
        flex-direction: column;
        gap: var(--sp-2);
        padding: var(--sp-3);
        border-radius: var(--r-lg);
        background: var(--c-stage-surface);
        border: 1rpx solid var(--c-stage-warning-border);
    }

    .next-card__head {
        display: flex;
        justify-content: space-between;
        align-items: center;
    }

    .next-card__k {
        font-size: var(--fs-20);
        color: var(--c-stage-warning);
        font-weight: var(--fw-semibold);
    }

    .next-card__no {
        font-size: var(--fs-20);
        color: var(--c-stage-gold-soft);
    }

    .next-card__title {
        font-size: var(--fs-md);
        font-weight: var(--fw-semibold);
        color: var(--c-stage-ink);
    }

    .next-chips {
        display: flex;
        flex-wrap: wrap;
        gap: var(--sp-1);
    }

    .nchip {
        padding: 4rpx 10rpx;
        border-radius: var(--r-xs);
        font-size: var(--fs-20);
        color: var(--c-stage-ink);
        background: var(--c-stage-surface-2);
    }

    .nchip--standby {
        color: var(--c-stage-warning);
        background: var(--c-stage-warning-bg);
    }

    .nchip--light {
        color: var(--c-stage-gold-soft);
        background: var(--c-stage-gold-bg);
    }

    .nchip--mic {
        color: var(--c-stage-info);
        background: var(--c-stage-info-bg);
    }

    .nchip--prop {
        color: var(--c-stage-danger);
        background: var(--c-stage-danger-bg);
    }

    .next-quiet {
        font-size: var(--fs-22);
        color: var(--c-stage-ink-3);
    }

    .prop-trigger {
        margin-top: var(--sp-1);
        height: 76rpx;
        border-radius: var(--r-pill);
        background: var(--c-stage-gold-bg);
        border: 1rpx solid var(--c-stage-gold-border);
        display: flex;
        align-items: center;
        justify-content: center;
    }

    .prop-trigger__t {
        font-size: var(--fs-xs);
        font-weight: var(--fw-semibold);
        color: var(--c-stage-gold-soft);
    }

    .alert-bar {
        display: none;
    }

    .foot-space {
        height: var(--sp-6);
    }
}
</style>
