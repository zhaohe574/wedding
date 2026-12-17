<template>
    <div class="soundpad">
        <!-- 非阻塞演播室提示条（彻底取代 window.alert） -->
        <div v-if="notice.text" class="studio-toast" :class="`is-${notice.tone}`" role="status" aria-live="polite">
            <span class="studio-toast__dot" />
            <span>{{ notice.text }}</span>
        </div>

        <SoundpadGate
            v-if="mode === 'locked'"
            v-model="gateInput"
            :unlocking="unlocking"
            :error="loadError"
            :locked-error="lockedError"
            @unlock="unlock(false)"
        />

        <div v-else-if="loading" class="state">
            <div class="state__title">正在接入现场演播台…</div>
        </div>

        <div v-else-if="!snapshot" class="state">
            <div class="state__title">音控台暂时打不开</div>
            <div class="state__desc">{{ loadError }}</div>
            <button type="button" class="state__btn" @click="backToGate">重新输入场控码</button>
        </div>

        <template v-else>
            <!-- 紧凑演播顶栏（单行 < 10% 视口高） -->
            <header class="topbar">
                <div class="topbar__left">
                    <div class="topbar__brand">
                        <span class="topbar__dot" :class="{ 'is-on': isPlaying }" />
                        <span class="topbar__live">
                            LIVE {{ activeSceneNo ? `NO.${padNo(activeSceneNo)}` : '待起播' }}
                        </span>
                    </div>
                    <h1 class="topbar__title">{{ coupleNames }}</h1>
                    <div class="topbar__meta">
                        <span v-if="serviceDate">{{ serviceDate }}</span>
                        <span v-if="serviceVenue" class="topbar__venue">{{ serviceVenue }}</span>
                    </div>
                </div>

                <div class="topbar__right">
                    <!-- 内存预载状态与一键预载 -->
                    <button
                        type="button"
                        class="tool-btn"
                        :class="{ 'is-ready': cachedCount >= totalTracks && totalTracks > 0 }"
                        :disabled="preloading || !totalTracks"
                        @click="preloadAll"
                    >
                        <span class="tool-btn__dot" />
                        <span>{{
                            preloading
                                ? `预载 ${preloadPercent}%`
                                : cachedCount >= totalTracks && totalTracks > 0
                                ? `本地就绪 ${cachedCount}/${totalTracks}`
                                : `预载音轨 ${cachedCount}/${totalTracks}`
                        }}</span>
                    </button>

                    <button
                        v-if="versionChanged"
                        type="button"
                        class="tool-btn"
                        @click="refreshVersion"
                    >
                        执行版已变化，暂停推进 · 刷新
                    </button>
                    <span v-else class="sync-pill" :class="`is-${syncStatus}`">
                        <span class="sync-pill__dot" />
                        {{ syncStatus === 'offline' ? '离线' : '同频' }}
                    </span>

                    <button
                        v-if="wakeLockSupported"
                        type="button"
                        class="tool-btn"
                        :class="{ 'is-ready': wakeLockActive }"
                        @click="toggleWakeLock"
                    >
                        {{ wakeLockActive ? '防息屏开' : '防息屏' }}
                    </button>

                    <button type="button" class="tool-btn tool-btn--accent" @click="openWeddingScreen">
                        现场大屏 ↗
                    </button>

                    <button type="button" class="tool-btn" @click="toggleFullscreen">
                        {{ isFullscreen ? '退出全屏' : '全屏演播' }}
                    </button>

                    <button type="button" class="tool-btn tool-btn--ghost" @click="backToGate">
                        切场控码
                    </button>
                </div>
            </header>

            <!-- 双栏演播工作区：左 Deck + Mixer / 右 Monitor + Props -->
            <div class="studio-grid">
                <main class="studio-main">
                    <SoundpadDeck
                        :scenes="scenes"
                        :selected-act="selectedAct"
                        :active-scene-no="activeSceneNo"
                        :next-scene-no="nextSceneNo"
                        :blob-map="deckBlobMap"
                        @update:selected-act="selectedAct = $event"
                        @trigger="playScene"
                    />

                    <SoundpadMixer
                        :is-playing="isPlaying"
                        :track-title="currentScene?.track_title || ''"
                        :current-sec="currentSec"
                        :duration-sec="durationSec"
                        :volume-percent="volumePercent"
                        :vu-levels="vuLevels"
                        @toggle="togglePlay"
                        @seek="seekTo"
                        @set-volume="setManualVolume"
                        @duck="padMix"
                        @swell="pushClimax"
                        @fade-only="fadeOutOnly"
                        @fade-next="fadeOutNext"
                        @replay="replayCurrentCue"
                        @prev="movePrev"
                        @next="moveNext"
                    />
                </main>

                <aside class="studio-side">
                    <SoundpadStageMonitor
                        :taboo-alerts="tabooAlerts"
                        :current-scene="currentScene"
                        :next-scene="nextScene"
                    />

                    <SoundpadPropsPanel
                        :items="criticalProps"
                        @receive="receiveProp"
                        @return="returnProp"
                    />
                </aside>
            </div>
        </template>
    </div>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, reactive, ref } from 'vue'
import type {
    WeddingDayTimelineNodeDto,
    WeddingLiveStateDto,
    WeddingLiveVersionsDto,
    WeddingMaterialPropDto,
    WeddingStageBriefDto,
    WeddingTabooAlertItem
} from '@shared/contracts'
import { createLiveSyncGuard } from '@shared/utils/live-sync-guard'
import { getApiPrefix, getApiUrl } from '~/utils/env'
import {
    buildSoundpadScopePrefix,
    buildSoundpadTrackCacheKey,
    countCurrentSessionCachedTracks,
    countUniqueManifestTracks,
    isAudioSourceBelongingToSession,
    resolveStepTargetSceneNo
} from '~/utils/soundpad-session'
import SoundpadGate from '~/components/wedding-soundpad/SoundpadGate.vue'
import SoundpadDeck from '~/components/wedding-soundpad/SoundpadDeck.vue'
import type { StudioPadScene } from '~/components/wedding-soundpad/SoundpadDeck.vue'
import SoundpadMixer from '~/components/wedding-soundpad/SoundpadMixer.vue'
import SoundpadStageMonitor from '~/components/wedding-soundpad/SoundpadStageMonitor.vue'
import SoundpadPropsPanel from '~/components/wedding-soundpad/SoundpadPropsPanel.vue'

definePageMeta({ layout: 'blank' })
useHead({
    title: '现场督导演播音控台',
    meta: [{ name: 'color-scheme', content: 'dark' }]
})

interface PadSnapshot {
    workspace: {
        id?: number
        groom_name: string
        bride_name: string
        pad_console_code: string
        pad_console_expire_at: number
        taboo_alerts?: WeddingTabooAlertItem[]
    }
    order: {
        order_sn: string
        service_date: string
        service_address: string
        order_status_text: string
    }
    program: { current_live_scene_no?: number; version_no?: number } | null
    scenes_flat: StudioPadScene[]
    offline_audio_manifest: Array<{ track_id: number; track_title: string; audio_url: string }>
    materials: { lists: WeddingMaterialPropDto[]; summary: Record<string, number> }
    timeline?: WeddingDayTimelineNodeDto[]
    pad_console: { code: string; expire_at: number; is_active: boolean }
    live_versions?: WeddingLiveVersionsDto
    stage_brief?: WeddingStageBriefDto
}

interface ApiEnvelope<T> {
    code: number
    data: T
    msg: string
}

const apiRoot = `${getApiUrl().replace(/\/$/, '')}${getApiPrefix().replace(/\/$/, '')}`
const API_BASE = `${apiRoot}/wedding_live`
const route = useRoute()

const mode = ref<'locked' | 'ready'>('locked')
const loading = ref(false)
const unlocking = ref(false)
const gateInput = ref('')
const padCode = ref('')
const loadError = ref('')
const snapshot = ref<PadSnapshot | null>(null)
const lockedError = computed(() => loadError.value.includes('已临时锁定'))

const selectedAct = ref('')
const blobMap = ref<Record<string, string>>({})
const preloading = ref(false)
const preloadDone = ref(0)
const preloadTotal = ref(0)

const audio = ref<HTMLAudioElement | null>(null)
const isPlaying = ref(false)
const activeSceneNo = ref(0)
const volumePercent = ref(100)
const currentSec = ref(0)
const durationSec = ref(0)
const audioSource = ref('')
const vuLevels = ref<number[]>([0.1, 0.1, 0.1, 0.1, 0.1, 0.1, 0.1, 0.1])

const versionChanged = ref(false)
function refreshVersion() {
    if (
        !window.confirm(
            '刷新执行版将停止当前音轨，请与现场团队确认。现在刷新吗？'
        )
    )
        return
    gateInput.value = padCode.value
    void unlock()
}

const syncStatus = ref<'live' | 'offline'>('live')
const wakeLockSupported = ref(false)
const wakeLockActive = ref(false)
const isFullscreen = ref(false)

const notice = reactive<{ text: string; tone: 'info' | 'success' | 'error' }>({
    text: '',
    tone: 'info'
})

let noticeTimer: number | null = null
let pendingSeekSec: number | null = null
let rampTimer: number | null = null
let syncTimer: number | null = null
let vuFrameId: number | null = null
let audioCtx: AudioContext | null = null
let analyser: AnalyserNode | null = null
let analyserData: Uint8Array | null = null
let mediaNodeBound = false
let wakeSentinel: any = null
let localMutatedAt = 0
let sessionSeq = 0
let syncInFlight = false

const liveSyncGuard = createLiveSyncGuard()

const currentWorkspaceId = computed(() => Number(snapshot.value?.workspace?.id || 0))
const currentProgramVersion = computed(() => Number(snapshot.value?.program?.version_no || 0))
const currentSessionAudioUrls = computed(() => {
    const urls = new Set<string>()
    for (const item of snapshot.value?.offline_audio_manifest || []) {
        const url = String(item?.audio_url || '').trim()
        if (url) urls.add(url)
    }
    for (const scene of snapshot.value?.scenes_flat || []) {
        const url = String(scene?.audio_url || '').trim()
        if (url) urls.add(url)
    }
    return Array.from(urls)
})

const scenes = computed<StudioPadScene[]>(() => snapshot.value?.scenes_flat || [])
const criticalProps = computed<WeddingMaterialPropDto[]>(() =>
    (snapshot.value?.materials?.lists || []).filter((item) => item.is_critical_prop === 1)
)
const tabooAlerts = computed<WeddingTabooAlertItem[]>(
    () => snapshot.value?.stage_brief?.taboo_alerts || snapshot.value?.workspace?.taboo_alerts || []
)

const coupleNames = computed(() => {
    const ws = snapshot.value?.workspace
    if (!ws) return ''
    return [ws.groom_name, ws.bride_name].filter(Boolean).join(' & ') || snapshot.value?.order.order_sn || ''
})
const serviceDate = computed(() => snapshot.value?.order?.service_date || '')
const serviceVenue = computed(() => snapshot.value?.order?.service_address || '')

const currentScene = computed(
    () => scenes.value.find((s) => s.scene_no === activeSceneNo.value) || null
)
const nextScene = computed(
    () => scenes.value.find((s) => s.scene_no > activeSceneNo.value) || null
)
const nextSceneNo = computed(() => nextScene.value?.scene_no || 0)

const totalTracks = computed(() => countUniqueManifestTracks(snapshot.value?.offline_audio_manifest || []))
const cachedCount = computed(() =>
    countCurrentSessionCachedTracks(
        snapshot.value?.offline_audio_manifest || [],
        blobMap.value,
        currentWorkspaceId.value,
        currentProgramVersion.value
    )
)
const preloadPercent = computed(() =>
    preloadTotal.value ? Math.round((preloadDone.value / preloadTotal.value) * 100) : 0
)

/** 仅暴露当前场次作用域内的缓存（按原始 audio_url 索引），供 Deck 标记「已预载」 */
const deckBlobMap = computed(() => {
    const map: Record<string, string> = {}
    const prefix = buildSoundpadScopePrefix(currentWorkspaceId.value, currentProgramVersion.value)
    for (const [key, url] of Object.entries(blobMap.value)) {
        if (key.startsWith(prefix)) map[key.slice(prefix.length)] = url
    }
    return map
})

function padNo(value: number) {
    return String(Math.max(0, Math.floor(value || 0))).padStart(2, '0')
}

function showNotice(text: string, tone: 'info' | 'success' | 'error' = 'info') {
    notice.text = text
    notice.tone = tone
    if (noticeTimer !== null) window.clearTimeout(noticeTimer)
    noticeTimer = window.setTimeout(() => {
        notice.text = ''
    }, 2800)
}

const PAD_STORAGE_KEY = 'gelinshe_wedding_soundpad_session'

function savePadSession(code: string, expireAt: number) {
    try {
        window.localStorage.setItem(
            PAD_STORAGE_KEY,
            JSON.stringify({ code, expireAt: Number(expireAt || 0) })
        )
    } catch {
        // 无痕模式或存储受限时静默忽略
    }
}

function readPadSession(): { code: string; expireAt: number } | null {
    try {
        const raw = window.localStorage.getItem(PAD_STORAGE_KEY)
        if (!raw) return null
        const parsed = JSON.parse(raw) as { code?: unknown; expireAt?: unknown }
        const code = String(parsed?.code || '').trim()
        const expireAt = Number(parsed?.expireAt || 0)
        if (!/^[A-Za-z0-9]{8}$/.test(code)) {
            window.localStorage.removeItem(PAD_STORAGE_KEY)
            return null
        }
        if (expireAt > 0 && expireAt * 1000 <= Date.now()) {
            window.localStorage.removeItem(PAD_STORAGE_KEY)
            return null
        }
        return { code, expireAt }
    } catch {
        return null
    }
}

function clearPadSession() {
    try {
        window.localStorage.removeItem(PAD_STORAGE_KEY)
    } catch {
        // ignore
    }
}

async function padRequest<T>(action: string, payload: Record<string, unknown>): Promise<T> {
    const response = await fetch(`${API_BASE}/${action}`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
    })
    const result = (await response.json()) as ApiEnvelope<T>
    if (result.code !== 1) throw new Error(result.msg || '请求失败')
    return result.data
}

// ---------------- 门禁与 4s 心跳同步 ----------------

/**
 * 彻底重置本场音频会话：递增代次、停轮询、停淡出、释放防息屏、
 * 卸载 audio src、释放全部内存 blob 并归零演播状态。
 * 任何切场 / 退场 / 卸载都必须先走这里，杜绝上一场残音与缓存串场。
 */
function resetAudioSession() {
    sessionSeq += 1
    stopLiveSync()
    stopVuLoop()
    clearRamp()
    releaseWakeLock()

    const el = audio.value
    if (el) {
        el.pause()
        el.removeAttribute('src')
        el.load()
        el.volume = 1
    }

    Object.values(blobMap.value).forEach((url) => URL.revokeObjectURL(url))
    blobMap.value = {}

    audioSource.value = ''
    pendingSeekSec = null
    isPlaying.value = false
    currentSec.value = 0
    durationSec.value = 0
    volumePercent.value = 100
    activeSceneNo.value = 0
    selectedAct.value = ''
    preloading.value = false
    preloadDone.value = 0
    preloadTotal.value = 0
    localMutatedAt = 0
    liveSyncGuard.reset()
    syncInFlight = false
}

async function unlock(fromAutoRestore = false) {
    const code = gateInput.value.trim() || padCode.value
    if (!/^[A-Za-z0-9]{8}$/.test(code)) {
        loadError.value = '请输入完整的 8 位字母/数字场控口令（区分大小写）'
        return
    }
    padCode.value = code
    unlocking.value = true
    loadError.value = ''

    // 直接切入新场次时，先彻底清空上一场的音频 / 缓存 / 轮询，绝不残留
    resetAudioSession()
    const unlockSeq = sessionSeq

    try {
        const result = await padRequest<PadSnapshot>('padSnapshot', { pad_code: code })
        if (unlockSeq !== sessionSeq) return
        versionChanged.value = false
        snapshot.value = result
        const live = Number(result.program?.current_live_scene_no) || 0
        const first = result.scenes_flat?.[0]?.scene_no || 0
        activeSceneNo.value = live > 0 ? live : first
        liveSyncGuard.seedFromVersions(result.live_versions)
        syncStatus.value = 'live'
        mode.value = 'ready'
        savePadSession(
            code,
            Number(result.pad_console?.expire_at || result.workspace?.pad_console_expire_at || 0)
        )
        initAudio()
        startLiveSync()
        void requestWakeLock()
        showNotice(
            fromAutoRestore ? '已自动恢复本场演播音控台' : '演播音控台已就绪，建议先点右上角预载音轨',
            'success'
        )
    } catch (error) {
        if (unlockSeq !== sessionSeq) return
        if (fromAutoRestore) {
            clearPadSession()
            gateInput.value = ''
            padCode.value = ''
            loadError.value = '上次使用的场控口令已过期或失效，请重新输入'
        } else {
            loadError.value = error instanceof Error ? error.message : '场控口令无效或已过期'
        }
        snapshot.value = null
        mode.value = 'locked'
    } finally {
        if (unlockSeq === sessionSeq) unlocking.value = false
    }
}

function openWeddingScreen() {
    // 仅新开独立标签页，绝不触碰音频会话或当前路由（卸载会触发 resetAudioSession）
    const config = useRuntimeConfig()
    const baseRaw = String(config?.app?.baseURL || '/')
    const base = baseRaw.endsWith('/') ? baseRaw : `${baseRaw}/`
    const url = `${base}wedding-screen/?mode=console`
    if (padCode.value && /^[A-Za-z0-9]{8}$/.test(padCode.value)) {
        savePadSession(padCode.value, readPadSession()?.expireAt || 0)
    }
    window.open(url, '_blank', 'noopener')
}

function backToGate() {
    resetAudioSession()
    clearPadSession()
    mode.value = 'locked'
    snapshot.value = null
    padCode.value = ''
    gateInput.value = ''
    loadError.value = ''
}

function startLiveSync() {
    stopLiveSync()
    const runSeq = sessionSeq
    const codeSnapshot = padCode.value
    syncTimer = window.setInterval(async () => {
        if (mode.value !== 'ready' || !padCode.value || document.hidden) return
        if (syncInFlight) return
        if (Date.now() - localMutatedAt < 1500) return
        syncInFlight = true
        try {
            const ticket = liveSyncGuard.beginRequest()
            const state = await padRequest<WeddingLiveStateDto>('padLiveState', {
                pad_code: codeSnapshot,
                ...liveSyncGuard.getRequestParams()
            })
            if (runSeq !== sessionSeq || padCode.value !== codeSnapshot || mode.value !== 'ready') return
            syncStatus.value = 'live'
            if (Date.now() - localMutatedAt < 1500) return
            // 先成功应用状态，再推进水位；乱序旧包 / 切场旧请求一律拒收
            liveSyncGuard.applyResponse(ticket, state, (nextState) => {
                if (
                    nextState.execution_version != null &&
                    nextState.execution_version !== currentProgramVersion.value
                ) {
                    versionChanged.value = true
                    return
                }
                if (versionChanged.value) return
                const remoteScene = Number(nextState.current_live_scene_no || 0)
                if (remoteScene > 0 && remoteScene !== activeSceneNo.value) {
                    activeSceneNo.value = remoteScene
                }
                if (nextState.materials && Array.isArray(nextState.materials.lists) && snapshot.value) {
                    snapshot.value.materials.lists = nextState.materials.lists
                    if (nextState.materials.summary) {
                        snapshot.value.materials.summary = {
                            ...snapshot.value.materials.summary,
                            ...nextState.materials.summary
                        }
                    }
                }
                if (Array.isArray(nextState.timeline) && snapshot.value) {
                    snapshot.value.timeline = nextState.timeline
                }
            })
        } catch {
            if (runSeq === sessionSeq) syncStatus.value = 'offline'
        } finally {
            if (runSeq === sessionSeq) syncInFlight = false
        }
    }, 4000)
}

function stopLiveSync() {
    if (syncTimer !== null) {
        window.clearInterval(syncTimer)
        syncTimer = null
    }
}

// ---------------- 演播音频引擎 + Web Audio VU ----------------

function initAudio() {
    if (audio.value) return
    const el = new Audio()
    el.preload = 'auto'
    el.volume = 1
    volumePercent.value = 100

    el.addEventListener('loadedmetadata', () => {
        durationSec.value = el.duration || 0
        if (pendingSeekSec !== null) {
            el.currentTime = pendingSeekSec
            pendingSeekSec = null
        }
    })
    el.addEventListener('timeupdate', () => {
        currentSec.value = el.currentTime || 0
        if (el.duration) durationSec.value = el.duration
    })
    el.addEventListener('play', () => {
        isPlaying.value = true
        startVuLoop()
    })
    el.addEventListener('pause', () => {
        isPlaying.value = false
        stopVuLoop()
    })
    el.addEventListener('ended', () => {
        isPlaying.value = false
        stopVuLoop()
    })
    audio.value = el
}

function tryBindAnalyser(el: HTMLAudioElement, isBlobSource: boolean) {
    if (mediaNodeBound || !isBlobSource) return
    try {
        const AudioCtx = window.AudioContext || (window as any).webkitAudioContext
        if (!AudioCtx) return
        audioCtx = new AudioCtx()
        const src = audioCtx.createMediaElementSource(el)
        analyser = audioCtx.createAnalyser()
        analyser.fftSize = 64
        analyserData = new Uint8Array(analyser.frequencyBinCount)
        src.connect(analyser)
        analyser.connect(audioCtx.destination)
        mediaNodeBound = true
    } catch {
        analyser = null
        analyserData = null
    }
}

function startVuLoop() {
    stopVuLoop()
    const step = () => {
        if (!isPlaying.value) {
            vuLevels.value = [0.08, 0.08, 0.08, 0.08, 0.08, 0.08, 0.08, 0.08]
            return
        }
        const volScale = Math.max(0.05, volumePercent.value / 100)
        if (analyser && analyserData) {
            analyser.getByteFrequencyData(analyserData)
            const next: number[] = []
            const stride = Math.max(1, Math.floor(analyserData.length / 8))
            for (let i = 0; i < 8; i += 1) {
                const raw = analyserData[i * stride] / 255
                next.push(Math.min(1, Math.max(0.08, raw * volScale)))
            }
            vuLevels.value = next
        } else {
            const t = performance.now() / 160
            vuLevels.value = Array.from({ length: 8 }, (_, i) => {
                const wave = 0.42 + 0.38 * Math.abs(Math.sin(t + i * 0.7))
                return Math.min(1, Math.max(0.08, wave * volScale))
            })
        }
        vuFrameId = window.requestAnimationFrame(step)
    }
    vuFrameId = window.requestAnimationFrame(step)
}

function stopVuLoop() {
    if (vuFrameId !== null) {
        window.cancelAnimationFrame(vuFrameId)
        vuFrameId = null
    }
    vuLevels.value = [0.08, 0.08, 0.08, 0.08, 0.08, 0.08, 0.08, 0.08]
}

function clearRamp() {
    if (rampTimer !== null) {
        window.clearInterval(rampTimer)
        rampTimer = null
    }
}

async function playScene(scene: StudioPadScene) {
    if (versionChanged.value)
        return showNotice('执行版本已变化，请核对后刷新', 'info')
    const runSeq = sessionSeq
    localMutatedAt = Date.now()
    activeSceneNo.value = scene.scene_no
    reportAdvance(scene.scene_no)

    // 无配乐环节：自动平滑淡出暂停上一曲，绝不让上一首盖过证婚人或誓言发言
    if (!scene.audio_url) {
        if (isPlaying.value) {
            rampVolume(0, 1.2, () => {
                if (runSeq !== sessionSeq || mode.value !== 'ready') return
                const el = audio.value
                if (el) {
                    el.pause()
                    el.volume = 1
                    volumePercent.value = 100
                }
            })
        }
        showNotice(`NO.${padNo(scene.scene_no)} 无配乐 · 已静音推进`, 'info')
        return
    }

    initAudio()
    const el = audio.value
    if (!el) return
    clearRamp()
    if (audioCtx && audioCtx.state === 'suspended') {
        void audioCtx.resume().catch(() => undefined)
    }

    const cacheKey = buildSoundpadTrackCacheKey(
        currentWorkspaceId.value,
        currentProgramVersion.value,
        scene.audio_url
    )
    const blobSrc = blobMap.value[cacheKey]
    const source = blobSrc || scene.audio_url
    tryBindAnalyser(el, Boolean(blobSrc))

    if (audioSource.value !== cacheKey) {
        audioSource.value = cacheKey
        pendingSeekSec = scene.cue_sec || scene.start_sec || 0
        el.src = source
    } else if (pendingSeekSec === null) {
        el.currentTime = scene.cue_sec || 0
    }

    if (el.volume <= 0.02) {
        el.volume = 1
        volumePercent.value = 100
    }
    try {
        await el.play()
    } catch {
        if (runSeq !== sessionSeq) return
        showNotice('浏览器拦截自动播放，请点击播放键确认', 'error')
    }
}

async function togglePlay() {
    initAudio()
    const el = audio.value
    if (!el) return
    if (isPlaying.value) {
        el.pause()
        return
    }
    if (
        !audioSource.value ||
        !isAudioSourceBelongingToSession(
            audioSource.value,
            currentWorkspaceId.value,
            currentProgramVersion.value,
            currentSessionAudioUrls.value
        )
    ) {
        if (currentScene.value) {
            await playScene(currentScene.value)
            return
        }
        const firstWithAudio = scenes.value.find((s) => Boolean(s.audio_url))
        if (firstWithAudio) {
            await playScene(firstWithAudio)
            return
        }
        showNotice('当前无可播放曲目', 'error')
        return
    }
    if (audioCtx && audioCtx.state === 'suspended') {
        void audioCtx.resume().catch(() => undefined)
    }
    try {
        await el.play()
    } catch {
        showNotice('音频尚未就绪，请点选任意 Cue 垫片', 'error')
    }
}

function seekTo(sec: number) {
    const el = audio.value
    if (!el || !Number.isFinite(sec)) return
    el.currentTime = Math.max(0, Math.min(durationSec.value || sec, sec))
    currentSec.value = el.currentTime
}

function setManualVolume(percent: number) {
    clearRamp()
    const clamped = Math.max(0, Math.min(100, Math.round(percent)))
    volumePercent.value = clamped
    if (audio.value) audio.value.volume = clamped / 100
}

function replayCurrentCue() {
    if (!currentScene.value) return
    void playScene(currentScene.value)
}

function reportAdvance(sceneNo: number) {
    if (versionChanged.value)
        return showNotice('执行版本已变化，请核对后刷新', 'info')
    if (!padCode.value) return
    const runSeq = sessionSeq
    void padRequest('padAdvanceScene', {
        pad_code: padCode.value,
        scene_no: sceneNo,
        expected_version_no: currentProgramVersion.value
    }).catch(() => {
        if (runSeq === sessionSeq) syncStatus.value = 'offline'
    })
}

function rampVolume(target: number, seconds: number, done?: () => void) {
    const el = audio.value
    if (!el) {
        done?.()
        return
    }
    clearRamp()
    const start = el.volume
    const startedAt = performance.now()
    rampTimer = window.setInterval(() => {
        const elapsed = (performance.now() - startedAt) / 1000
        const progress = Math.min(1, elapsed / seconds)
        const eased = (1 - Math.cos(Math.PI * progress)) / 2
        const vol = Math.min(1, Math.max(0, start + (target - start) * eased))
        el.volume = vol
        volumePercent.value = Math.round(vol * 100)
        if (progress >= 1) {
            clearRamp()
            done?.()
        }
    }, 45)
}

function padMix() {
    rampVolume(0.28, 1.5)
}

function pushClimax() {
    rampVolume(1, 0.8)
}

function fadeOutOnly() {
    const el = audio.value
    if (!el) return
    const runSeq = sessionSeq
    rampVolume(0, 1.8, () => {
        if (runSeq !== sessionSeq || mode.value !== 'ready') return
        el.pause()
        el.volume = 1
        volumePercent.value = 100
    })
}

function fadeOutNext() {
    if (versionChanged.value)
        return showNotice('执行版本已变化，请核对后刷新', 'info')
    const el = audio.value
    if (!el) return
    const runSeq = sessionSeq
    rampVolume(0, 2.8, () => {
        if (runSeq !== sessionSeq || mode.value !== 'ready') return
        el.pause()
        el.volume = 1
        volumePercent.value = 100
        const next = nextScene.value
        if (next) void playScene(next)
        else showNotice('已是最后一环', 'info')
    })
}

function movePrev() {
    if (versionChanged.value)
        return showNotice('执行版本已变化，请核对后刷新', 'info')
    const targetSceneNo = resolveStepTargetSceneNo(scenes.value, activeSceneNo.value, 'prev')
    if (targetSceneNo === null) return
    localMutatedAt = Date.now()
    activeSceneNo.value = targetSceneNo
    reportAdvance(targetSceneNo)
}

function moveNext() {
    if (versionChanged.value)
        return showNotice('执行版本已变化，请核对后刷新', 'info')
    const targetSceneNo = resolveStepTargetSceneNo(scenes.value, activeSceneNo.value, 'next')
    if (targetSceneNo === null) return
    localMutatedAt = Date.now()
    activeSceneNo.value = targetSceneNo
    reportAdvance(targetSceneNo)
}

// ---------------- 内存预载 ----------------

async function preloadAll() {
    const runSeq = sessionSeq
    const wsId = currentWorkspaceId.value
    const verNo = currentProgramVersion.value
    const manifest = snapshot.value?.offline_audio_manifest || []

    const uniqueItems: Array<{ audio_url: string }> = []
    const seen = new Set<string>()
    for (const item of manifest) {
        const url = String(item?.audio_url || '').trim()
        if (!url || seen.has(url)) continue
        seen.add(url)
        uniqueItems.push({ audio_url: url })
    }

    preloadTotal.value = uniqueItems.length
    preloadDone.value = countCurrentSessionCachedTracks(manifest, blobMap.value, wsId, verNo)
    preloading.value = true
    let failed = 0
    try {
        for (const item of uniqueItems) {
            const cacheKey = buildSoundpadTrackCacheKey(wsId, verNo, item.audio_url)
            if (blobMap.value[cacheKey]) continue
            try {
                const res = await fetch(item.audio_url)
                if (runSeq !== sessionSeq) return
                if (!res.ok) throw new Error('HTTP error')
                const blob = await res.blob()
                if (runSeq !== sessionSeq) return
                const blobUrl = URL.createObjectURL(blob)
                if (runSeq !== sessionSeq) {
                    URL.revokeObjectURL(blobUrl)
                    return
                }
                blobMap.value[cacheKey] = blobUrl
            } catch {
                if (runSeq !== sessionSeq) return
                failed += 1
            }
            if (runSeq !== sessionSeq) return
            preloadDone.value += 1
        }
        if (runSeq !== sessionSeq) return
        showNotice(
            failed > 0 ? `内存预载完成，${failed} 首回退在线流` : '本场全部音轨已零延迟预载到内存',
            failed > 0 ? 'info' : 'success'
        )
    } finally {
        if (runSeq === sessionSeq) preloading.value = false
    }
}

// ---------------- 道具核销（零 window.alert） ----------------

async function receiveProp(item: WeddingMaterialPropDto) {
    await updateProp(item, 'receive')
}

async function returnProp(item: WeddingMaterialPropDto, name: string) {
    if (!name.trim()) {
        showNotice('请先填写道具签收人姓名', 'error')
        return
    }
    await updateProp(item, 'return', name.trim())
}

async function updateProp(item: WeddingMaterialPropDto, action: 'receive' | 'return', returnedToName = '') {
    if (!snapshot.value) return
    localMutatedAt = Date.now()
    try {
        const result = await padRequest<{ item: WeddingMaterialPropDto; materials: { lists: WeddingMaterialPropDto[] } }>(
            'padUpdateProp',
            {
                pad_code: padCode.value,
                prop_id: item.id,
                action,
                returned_to_name: returnedToName
            }
        )
        snapshot.value.materials.lists = result.materials?.lists || snapshot.value.materials.lists
        showNotice(action === 'receive' ? `已点收「${item.item_name}」` : `已归还核销「${item.item_name}」`, 'success')
    } catch (error) {
        showNotice(error instanceof Error ? error.message : '道具交接更新失败', 'error')
    }
}

// ---------------- Wake Lock 与全屏演播 ----------------

async function requestWakeLock() {
    if (!('wakeLock' in navigator)) return
    wakeLockSupported.value = true
    try {
        wakeSentinel = await (navigator as any).wakeLock.request('screen')
        wakeLockActive.value = true
        wakeSentinel.addEventListener?.('release', () => {
            wakeLockActive.value = false
        })
    } catch {
        wakeLockActive.value = false
    }
}

function releaseWakeLock() {
    if (wakeSentinel) {
        void wakeSentinel.release?.().catch(() => undefined)
        wakeSentinel = null
    }
    wakeLockActive.value = false
}

function toggleWakeLock() {
    if (wakeLockActive.value) {
        releaseWakeLock()
        showNotice('已关闭防息屏', 'info')
    } else {
        void requestWakeLock().then(() => showNotice('已开启防息屏常亮', 'success'))
    }
}

async function toggleFullscreen() {
    try {
        if (!document.fullscreenElement) {
            await document.documentElement.requestFullscreen()
        } else {
            await document.exitFullscreen()
        }
    } catch {
        showNotice('当前浏览器限制全屏切换', 'info')
    }
}

function onFullscreenChange() {
    isFullscreen.value = Boolean(document.fullscreenElement)
}

function onVisibilityChange() {
    if (!document.hidden && mode.value === 'ready' && wakeLockSupported.value && !wakeLockActive.value) {
        void requestWakeLock()
    }
}

// ---------------- 全套演播快捷键 ----------------

function isTypingTarget(target: EventTarget | null) {
    const el = target as HTMLElement | null
    if (!el) return false
    const tag = el.tagName
    return tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || el.isContentEditable
}

function handleKeydown(event: KeyboardEvent) {
    if (mode.value !== 'ready' || isTypingTarget(event.target)) return
    switch (event.code) {
        case 'Space':
            event.preventDefault()
            void togglePlay()
            break
        case 'KeyD':
            event.preventDefault()
            padMix()
            break
        case 'KeyU':
            event.preventDefault()
            pushClimax()
            break
        case 'KeyX':
            event.preventDefault()
            fadeOutOnly()
            break
        case 'KeyF':
            event.preventDefault()
            fadeOutNext()
            break
        case 'KeyR':
            event.preventDefault()
            replayCurrentCue()
            break
        case 'ArrowLeft':
            event.preventDefault()
            movePrev()
            break
        case 'ArrowRight':
            event.preventDefault()
            moveNext()
            break
        case 'Digit0':
            selectedAct.value = ''
            break
        case 'Digit1':
        case 'Digit2':
        case 'Digit3':
        case 'Digit4': {
            const idx = Number(event.code.replace('Digit', '')) - 1
            const actCodes = Array.from(new Set(scenes.value.map((s) => String(s.act_code || 'act1'))))
            if (actCodes[idx]) selectedAct.value = actCodes[idx]
            break
        }
        default:
            break
    }
}

onMounted(() => {
    wakeLockSupported.value = typeof navigator !== 'undefined' && 'wakeLock' in navigator
    window.addEventListener('keydown', handleKeydown)
    document.addEventListener('fullscreenchange', onFullscreenChange)
    document.addEventListener('visibilitychange', onVisibilityChange)

    const queryCode = Array.isArray(route.query.code) ? route.query.code[0] : route.query.code
    const code = String(queryCode || '').trim()
    if (/^[A-Za-z0-9]{8}$/.test(code)) {
        gateInput.value = code
        void unlock(false)
        return
    }

    const saved = readPadSession()
    if (saved) {
        gateInput.value = saved.code
        void unlock(true)
    }
})

onUnmounted(() => {
    window.removeEventListener('keydown', handleKeydown)
    document.removeEventListener('fullscreenchange', onFullscreenChange)
    document.removeEventListener('visibilitychange', onVisibilityChange)
    resetAudioSession()
    if (noticeTimer !== null) window.clearTimeout(noticeTimer)
    if (audio.value) {
        audio.value = null
    }
    if (audioCtx) {
        void audioCtx.close().catch(() => undefined)
        audioCtx = null
    }
})
</script>

<style scoped>
.soundpad {
    color-scheme: dark;
    min-height: 100vh;
    background: radial-gradient(circle at top left, #1d1813 0%, #12100e 42%, #12100e 100%);
    color: #f3ede3;
    font-family: -apple-system, BlinkMacSystemFont, 'PingFang SC', 'Microsoft YaHei', sans-serif;
    --sb-thumb: #4b433a;
    --sb-track: #181512;
    scrollbar-color: var(--sb-thumb) var(--sb-track);
}

@supports not (scrollbar-color: auto) {
    .soundpad {
        scrollbar-width: auto;
    }

    .soundpad::-webkit-scrollbar {
        width: 10px;
        height: 10px;
    }

    .soundpad::-webkit-scrollbar-thumb {
        background: var(--sb-thumb);
        border-radius: 999px;
    }

    .soundpad::-webkit-scrollbar-track {
        background: var(--sb-track);
    }
}

.studio-toast {
    position: fixed;
    top: 16px;
    left: 50%;
    transform: translateX(-50%);
    z-index: 100;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 10px 18px;
    border-radius: 999px;
    background: rgba(28, 25, 22, 0.96);
    border: 1px solid rgba(219, 185, 119, 0.4);
    box-shadow: 0 12px 32px rgba(0, 0, 0, 0.55);
    font-size: 13px;
    color: #f3ede3;
}

.studio-toast__dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: #dbb977;
}

.studio-toast.is-success .studio-toast__dot {
    background: #8fc294;
}

.studio-toast.is-error {
    border-color: rgba(240, 139, 125, 0.5);
}

.studio-toast.is-error .studio-toast__dot {
    background: #f08b7d;
}

.state {
    min-height: 100vh;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 14px;
    padding: 32px;
}

.state__title {
    font-size: 20px;
    font-weight: 600;
}

.state__desc {
    font-size: 14px;
    color: rgba(243, 237, 227, 0.65);
}

.state__btn {
    padding: 10px 24px;
    border-radius: 999px;
    border: none;
    background: linear-gradient(135deg, #ead19d 0%, #c8a056 100%);
    color: #181410;
    font-weight: 600;
    cursor: pointer;
}

.topbar {
    position: sticky;
    top: 0;
    z-index: 30;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    padding: 12px 24px;
    background: rgba(18, 16, 14, 0.9);
    border-bottom: 1px solid rgba(243, 237, 227, 0.1);
    backdrop-filter: blur(16px);
    flex-wrap: wrap;
}

.topbar__left {
    display: flex;
    align-items: center;
    gap: 14px;
    min-width: 0;
    flex-wrap: wrap;
}

.topbar__brand {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 5px 12px;
    border-radius: 999px;
    background: rgba(219, 185, 119, 0.14);
    border: 1px solid rgba(219, 185, 119, 0.36);
}

.topbar__dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: rgba(243, 237, 227, 0.35);
}

.topbar__dot.is-on {
    background: #dbb977;
    box-shadow: 0 0 8px rgba(219, 185, 119, 0.8);
}

.topbar__live {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
    font-size: 12px;
    font-weight: 600;
    color: #ead19d;
}

.topbar__title {
    margin: 0;
    font-size: 18px;
    font-weight: 600;
    color: #f3ede3;
}

.topbar__meta {
    display: flex;
    gap: 10px;
    font-size: 12px;
    color: rgba(243, 237, 227, 0.56);
}

.topbar__right {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}

.tool-btn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    height: 34px;
    padding: 0 12px;
    border-radius: 999px;
    background: #1c1916;
    border: 1px solid rgba(243, 237, 227, 0.14);
    color: rgba(243, 237, 227, 0.85);
    font-size: 12px;
    font-weight: 500;
    cursor: pointer;
}

.tool-btn:hover:not(:disabled) {
    border-color: rgba(219, 185, 119, 0.42);
}

.tool-btn.is-ready {
    background: rgba(143, 194, 148, 0.14);
    border-color: rgba(143, 194, 148, 0.38);
    color: #8fc294;
}

.tool-btn__dot {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: #e5b96c;
}

.tool-btn.is-ready .tool-btn__dot {
    background: #8fc294;
}

.tool-btn--ghost {
    color: rgba(243, 237, 227, 0.56);
}

.tool-btn--accent {
    background: linear-gradient(135deg, rgba(234, 209, 157, 0.2) 0%, rgba(200, 160, 86, 0.16) 100%);
    border-color: rgba(219, 185, 119, 0.58);
    color: #ead19d;
    box-shadow: 0 0 0 1px rgba(219, 185, 119, 0.12) inset, 0 4px 14px rgba(219, 185, 119, 0.12);
}

.tool-btn--accent:hover:not(:disabled) {
    border-color: #ead19d;
    background: linear-gradient(135deg, rgba(234, 209, 157, 0.28) 0%, rgba(200, 160, 86, 0.22) 100%);
}

.sync-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 6px 10px;
    border-radius: 999px;
    background: #1c1916;
    border: 1px solid rgba(243, 237, 227, 0.1);
    font-size: 12px;
    color: rgba(243, 237, 227, 0.72);
}

.sync-pill__dot {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: #8fc294;
}

.sync-pill.is-offline .sync-pill__dot {
    background: #f08b7d;
}

.studio-grid {
    max-width: 1520px;
    margin: 0 auto;
    padding: 20px 24px 36px;
    display: grid;
    grid-template-columns: minmax(0, 1fr) 360px;
    gap: 20px;
    align-items: start;
}

.studio-main {
    display: flex;
    flex-direction: column;
    gap: 18px;
    min-width: 0;
}

.studio-side {
    position: sticky;
    top: 72px;
    display: flex;
    flex-direction: column;
    gap: 16px;
}

@media (max-width: 1120px) {
    .studio-grid {
        grid-template-columns: 1fr;
    }

    .studio-side {
        position: static;
    }
}
</style>
