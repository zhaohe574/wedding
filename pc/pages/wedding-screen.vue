<template>
    <div class="screen-page" :class="`is-${accessType}`">
        <!-- 非阻塞提示条 -->
        <div v-if="notice.text" class="screen-toast" :class="`is-${notice.tone}`" role="status" aria-live="polite">
            <span class="screen-toast__dot" />
            <span>{{ notice.text }}</span>
        </div>

        <!-- 场控码门禁（console / stage 且无有效本地会话） -->
        <div v-if="view === 'gate'" class="screen-gate">
            <SoundpadGate
                v-model="gateInput"
                :unlocking="gateLoading"
                :error="gateError"
                :locked-error="gateError.includes('已临时锁定')"
                eyebrow="WEDDING INTERACT · LIVE SCREEN"
                button-text="进入互动投屏控制台"
                unlocking-text="正在接入互动大屏…"
                footer-hint="区分大小写 · 酒店笔记本免登录直连大屏控制台"
                @unlock="submitGate"
            />
        </div>

        <!-- 加载中 -->
        <div v-else-if="view === 'loading'" class="screen-state">
            <div class="screen-state__title">正在接入现场投屏…</div>
        </div>

        <!-- 启动失败 -->
        <div v-else-if="view === 'error'" class="screen-state">
            <div class="screen-state__title">投屏暂时无法打开</div>
            <div class="screen-state__desc">{{ bootError }}</div>
            <button v-if="accessType !== 'slave_token'" type="button" class="screen-state__btn" @click="switchPadCode">
                重新输入场控码
            </button>
            <button v-else type="button" class="screen-state__btn" @click="retryBoot">重试</button>
        </div>

        <!-- 导播主控台（console） -->
        <template v-else-if="isConsole">
            <header class="console-bar">
                <div class="console-bar__left">
                    <span class="conn-pill" :class="connClass">
                        <span class="conn-pill__dot" />
                        {{ connLabel }}
                    </span>
                    <button
                        v-if="!wsConnected && (wsConnState === 'auth_failed' || wsConnState === 'degraded' || wsConnState === 'stopped' || usingHttpFallback)"
                        type="button"
                        class="bar-btn bar-btn--ghost"
                        @click="manualReconnectWs"
                    >
                        重新连接
                    </button>
                    <h1 class="console-bar__title">
                        <span v-if="brandShowcase?.name" class="console-bar__brand">{{ brandShowcase.name }}</span>
                        <span>{{ coupleDisplayTitle }}</span>
                    </h1>
                    <span v-if="isRehearsal" class="console-bar__rehearsal">彩排</span>
                </div>

                <div class="console-bar__right">
                    <span class="bar-stat">
                        在线 <strong>{{ onlineGuests }}</strong> · 已加入 <strong>{{ joinedCount }}</strong>
                    </span>
                    <button
                        type="button"
                        class="bar-btn"
                        :class="{ 'is-on': audioEnabled && !audioSuspended }"
                        :aria-label="stageAudioLabel"
                        @click="toggleAudio"
                    >
                        {{ stageAudioLabel }}
                    </button>
                    <button type="button" class="bar-btn" @click="toggleFullscreen">
                        {{ isFullscreen ? '退出全屏' : '全屏' }}
                    </button>
                    <button type="button" class="bar-btn bar-btn--ghost" @click="switchPadCode">切场控码</button>
                </div>
            </header>

            <div class="console-body">
                <aside class="program-rail">
                    <h2>节目单</h2>
                    <button v-for="item in rounds" :key="item.id" :class="{ chosen: item.id === activeRoundId }"
                        @click="director?.selectProgram(item.id)">
                        <small>第 {{ item.round_no }} 轮 · {{ item.id === activeRoundId ? '当前舞台' : item.status === 'waiting' ? '待开场' : item.status === 'cancelled' ? '已作废' : '已结束' }}</small>
                        <strong>{{ item.title }}</strong>
                    </button>
                </aside>
                <div class="console-stage">
                    <ScreenStageCanvas
                        :skin-theme="skinTheme"
                        :bg-image-url="bgImageUrl"
                        :bg-opacity="bgOpacity"
                        :brand-showcase="brandShowcase"
                        :led-safe-margin-pct="safeMarginPct"
                        :is-rehearsal="isRehearsal"
                        :screen-role="canvasRole"
                        :screen-scene="screenScene"
                        :phase="phase"
                        :couple-names="coupleDisplayTitle"
                        :service-date="serviceDate"
                        :service-address="serviceAddress"
                        :current-round-title="currentRoundTitle"
                        :current-prize-name="currentPrizeName"
                        :joined-count="joinedCount"
                        :online-guests="onlineGuests"
                        :qrcode="qrcodeView"
                        :recent-guests="recentGuests"
                        :top-rows="topRows"
                        :final-snapshot="finalSnapshot"
                        :countdown-label="countdown.label"
                        :remaining-ms="countdown.remainingMs"
                        :progress-ratio="countdown.progressRatio"
                        :active-game-type="activeGameType"
                        :active-game-config="activeGameConfig"
                        :active-game-state="activeGameState"
                        :draw-candidates="drawCandidates"
                        :latest-jackpot="latestJackpot"
                        :locked-count="lockedCount"
                        :latest-cheer="latestCheer"
                        :blessings="blessings"
                        :round-start-ms="Number(stateMeta?.round_start_ms || 0)"
                        :server-now-offset-ms="serverNowOffsetMs"
                        :now-ms="nowMs"
                        :can-control="canControlStage"
                        :compact="true"
                        @open-box="onStageOpenBox"
                    />
                </div>

                <ScreenConsoleDrawer ref="director"
                    :clock-offset="serverNowOffsetMs"
                    :pad-code="activePadCode"
                    :config="config"
                    :rounds="rounds"
                    :state="stateData"
                    :qrcode="qrcode"
                    :slave-tokens="boot?.slave_screen_tokens || null"
                    :global-max-players="globalMaxPlayers"
                    :origin="pageOrigin"
                    :base-url="pageBaseUrl"
                    :active-game-type="activeGameType"
                    :active-game-config="activeGameConfig"
                    :active-game-state="activeGameState"
                    :locked-count="lockedCount"
                    :blessings="blessings"
                    :request="interactRequest"
                    :upload="interactUpload"
                    @notice="showNotice"
                    @reload-boot="reloadBoot()"
                    @config-updated="applyConfigPatch"
                    @records-refresh="refreshStateNow"
                    @open-stage="openStageWindow"
                    @refresh-qrcode="loadQrcode(true)"
                    @game-control-result="onGameControlResult"
                    @hide-blessing="onHideBlessing"
                />
            </div>
        </template>

        <!-- 纯净投屏（stage / main / mirror / qr） -->
        <template v-else>
            <div class="stage-full">
                <ScreenStageCanvas
                    :skin-theme="skinTheme"
                    :bg-image-url="bgImageUrl"
                    :bg-opacity="bgOpacity"
                    :brand-showcase="brandShowcase"
                    :led-safe-margin-pct="safeMarginPct"
                    :is-rehearsal="isRehearsal"
                    :screen-role="canvasRole"
                    :screen-scene="screenScene"
                    :phase="phase"
                    :couple-names="coupleDisplayTitle"
                    :service-date="serviceDate"
                    :service-address="serviceAddress"
                    :current-round-title="currentRoundTitle"
                    :current-prize-name="currentPrizeName"
                    :joined-count="joinedCount"
                    :online-guests="onlineGuests"
                    :qrcode="qrcodeView"
                    :recent-guests="recentGuests"
                    :top-rows="topRows"
                    :final-snapshot="finalSnapshot"
                    :countdown-label="countdown.label"
                    :remaining-ms="countdown.remainingMs"
                    :progress-ratio="countdown.progressRatio"
                    :active-game-type="activeGameType"
                    :active-game-config="activeGameConfig"
                    :active-game-state="activeGameState"
                    :draw-candidates="drawCandidates"
                    :latest-jackpot="latestJackpot"
                    :locked-count="lockedCount"
                    :latest-cheer="latestCheer"
                    :blessings="blessings"
                    :round-start-ms="Number(stateMeta?.round_start_ms || 0)"
                    :server-now-offset-ms="serverNowOffsetMs"
                    :now-ms="nowMs"
                    :can-control="false"
                    :compact="false"
                    @open-box="onStageOpenBox"
                />

                <div
                    class="stage-float"
                    :class="{ 'is-visible': floatVisible }"
                >
                    <button
                        v-if="canToggleStageAudio"
                        type="button"
                        class="stage-float__btn"
                        :class="{ 'is-on': audioEnabled && !audioSuspended, 'stage-float__btn--warn': audioNeedsUnlock }"
                        :aria-label="stageAudioLabel"
                        @click="toggleAudio"
                    >
                        {{ stageAudioLabel }}
                    </button>
                    <button type="button" class="stage-float__btn" @click="toggleFullscreen">
                        {{ isFullscreen ? '退出全屏' : '全屏' }}
                    </button>
                </div>
            </div>
        </template>
    </div>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, reactive, ref, watch } from 'vue'
import { getApiPrefix, getApiUrl } from '~/utils/env'
import {
    buildStageWindowUrl,
    deriveStageCountdownMs,
    findMissingProfileOpenids,
    getDefaultGameConfig,
    isWsTicketNearExpiry,
    mergeTopWithProfiles,
    normalizeInteractGameType,
    normalizeScreenSkinTheme,
    resolveGuestKey,
    resolveRoundGameType,
    resolveScreenAccess,
    resolveWsReconnectDecision,
    shouldIgnorePhaseRegression,
    shouldTriggerAutoSettle,
    type BlessingItem,
    type BrandShowcase,
    type InteractGameType,
    type InteractRound,
    type RainJackpotNotice,
    type RpsCheerNotice,
    type ScreenBootData,
    type ScreenConfig,
    type ScreenMetaLike,
    type ScreenProfile,
    type ScreenSkinTheme,
    type ScreenQrcodeData,
    type ScreenStateData,
    type ScreenTopItem
} from '~/utils/wedding-screen-protocol'
import SoundpadGate from '~/components/wedding-soundpad/SoundpadGate.vue'
import ScreenStageCanvas from '~/components/wedding-screen/ScreenStageCanvas.vue'
import ScreenConsoleDrawer from '~/components/wedding-screen/ScreenConsoleDrawer.vue'

definePageMeta({ layout: 'blank' })
useHead({
    title: '婚礼现场大屏 · 导播主控台',
    meta: [{ name: 'color-scheme', content: 'dark' }],
    link: [{ rel: 'icon', href: '/pc/favicon.ico' }]
})

interface ApiEnvelope<T> {
    code: number
    data: T
    msg: string
}

const apiRoot = `${getApiUrl().replace(/\/$/, '')}${getApiPrefix().replace(/\/$/, '')}`
const INTERACT_API = `${apiRoot}/wedding_interact`
const PAD_STORAGE_KEY = 'gelinshe_wedding_soundpad_session'

const route = useRoute()

const access = resolveScreenAccess((route.query || {}) as Record<string, unknown>)
const accessType = access.accessType
const screenToken = access.screenToken

const view = ref<'gate' | 'loading' | 'error' | 'ready'>('loading')
const gateInput = ref('')
const gateLoading = ref(false)
const gateError = ref('')
const bootError = ref('')
const activePadCode = ref('')

const boot = ref<ScreenBootData | null>(null)
const qrcode = ref<ScreenQrcodeData | null>(null)

const director = ref<{ selectProgram: (id: number) => Promise<void> } | null>(null)
const phase = ref('waiting')
const stateMeta = ref<ScreenMetaLike | null>(null)
const joinedCount = ref(0)
const onlineGuests = ref(0)
const topRaw = ref<ScreenTopItem[]>([])
const finalSnapshot = ref<any>(null)
const guestProfileMap = ref<Record<string, ScreenProfile>>({})
const recentGuests = ref<Array<{ guest_key: string; display_nickname: string; display_avatar: string; seq_no?: number }>>([])
const stateGameType = ref<string>('')
const stateGameConfig = ref<Record<string, unknown> | null>(null)
const activeGameState = ref<Record<string, unknown> | null>(null)
const drawCandidates = ref<ScreenTopItem[]>([])
const latestJackpot = ref<RainJackpotNotice | null>(null)
const lockedCount = ref(0)
const latestCheer = ref<RpsCheerNotice | null>(null)
const blessings = ref<BlessingItem[]>([])
let jackpotTimer: number | null = null
let jackpotSeq = 0
let cheerTimer: number | null = null
let cheerSeq = 0
let openBoxInFlight = false
let lastBlessingsLoadedKey = ''
const serverNowOffsetMs = ref(0)
const nowMs = ref(Date.now())

const wsConnected = ref(false)
const usingHttpFallback = ref(false)
const wsUrl = ref('')
type WsConnState = 'connecting' | 'connected' | 'reconnecting' | 'degraded' | 'auth_failed' | 'stopped'
const wsConnState = ref<WsConnState>('connecting')
let wsHandshakeFailures = 0

const audioEnabled = ref(false)
const audioSuspended = ref(false)
const isFullscreen = ref(false)
const floatVisible = ref(false)

const notice = reactive<{ text: string; tone: 'info' | 'success' | 'error' }>({
    text: '',
    tone: 'info'
})

// ---------------- 基础派生 ----------------

const isConsole = computed(() => accessType === 'console')

const canvasRole = computed<'console' | 'stage' | 'main' | 'mirror' | 'qr'>(() => {
    if (accessType === 'slave_token') {
        const r = String(boot.value?.screen_role || 'mirror')
        if (r === 'main' || r === 'mirror' || r === 'qr') return r
        return 'mirror'
    }
    if (accessType === 'stage') return 'stage'
    return 'console'
})

const config = computed<ScreenConfig>(() => {
    if (boot.value?.config) return boot.value.config
    return {
        id: 0,
        enabled: 0,
        current_mode: 'live',
        skin_theme: 'red_gold',
        led_safe_margin_pct: 0,
        join_mode: 'profile_first',
        max_players: 500,
        live_screen_scene: 'welcome',
        rehearsal_screen_scene: 'welcome'
    }
})

const isRehearsal = computed(() => String(config.value.current_mode || 'live') === 'rehearsal')

const skinTheme = computed<ScreenSkinTheme>(() => normalizeScreenSkinTheme(config.value.skin_theme))

const bgImageUrl = computed(() => String(config.value.bg_image_url || '').trim())

const bgOpacity = computed(() => {
    const n = Number(config.value.bg_opacity)
    return Number.isFinite(n) ? Math.min(85, Math.max(0, Math.round(n))) : 45
})

const brandShowcase = computed<BrandShowcase | null>(() => boot.value?.brand_showcase || null)

const safeMarginPct = computed<0 | 3 | 5>(() => {
    const n = Number(config.value.led_safe_margin_pct)
    return n === 3 || n === 5 ? n : 0
})

const workspace = computed(() => boot.value?.workspace_summary || {})

const coupleDisplayTitle = computed(() => {
    const ws = workspace.value
    const names = [ws.groom_name, ws.bride_name].filter(Boolean).join(' & ')
    return names || ws.order_sn || '婚礼现场互动'
})

const serviceDate = computed(() => String(workspace.value.service_date || ''))
const serviceAddress = computed(() => String(workspace.value.service_address || ''))

const rounds = computed<InteractRound[]>(() => {
    if (!boot.value) return []
    return (isRehearsal.value ? boot.value.rehearsal_rounds : boot.value.live_rounds) || []
})

const activeRoundId = computed(() => {
    const metaId = Number(stateMeta.value?.active_round_id || 0)
    return metaId
})

const currentRound = computed<InteractRound | null>(() => {
    const list = rounds.value
    if (!list.length) return null
    if (activeRoundId.value > 0) {
        const found = list.find((r) => Number(r.id) === activeRoundId.value)
        if (found) return found
    }
    return list.find((r) => r.status === 'waiting') || list[0]
})

const currentRoundTitle = computed(() => String(currentRound.value?.title || ''))
const currentPrizeName = computed(() => String(currentRound.value?.prize_name || ''))

const canControlStage = computed(
    () => !boot.value?.read_only && accessType !== 'slave_token' && Boolean(activePadCode.value)
)

const activeGameType = computed<InteractGameType>(() => {
    const p = String(phase.value || 'waiting').toLowerCase()
    if (p === 'waiting' || p === 'idle') {
        return resolveRoundGameType(currentRound.value, stateGameType.value || stateMeta.value?.game_type)
    }
    if (stateGameType.value) return normalizeInteractGameType(stateGameType.value)
    if (stateMeta.value?.game_type) return normalizeInteractGameType(stateMeta.value.game_type)
    return resolveRoundGameType(currentRound.value)
})

const activeGameConfig = computed<Record<string, unknown>>(() => {
    const type = activeGameType.value
    const defaults = getDefaultGameConfig(type)
    const p = String(phase.value || 'waiting').toLowerCase()
    const roundCfg =
        currentRound.value?.game_config && typeof currentRound.value.game_config === 'object'
            ? currentRound.value.game_config
            : null
    const metaCfg =
        stateMeta.value?.game_config && typeof stateMeta.value.game_config === 'object'
            ? stateMeta.value.game_config
            : null
    const source =
        p === 'waiting' || p === 'idle'
            ? roundCfg || stateGameConfig.value || metaCfg
            : stateGameConfig.value || metaCfg || roundCfg
    return {
        ...defaults,
        ...(source || {})
    }
})

const screenScene = computed<'welcome' | 'waiting' | 'race' | 'result'>(() => {
    const raw = String(
        isRehearsal.value ? config.value.rehearsal_screen_scene : config.value.live_screen_scene
    )
    if (raw === 'waiting' || raw === 'race' || raw === 'result') return raw
    return 'welcome'
})

const countdown = computed(() => deriveStageCountdownMs(stateMeta.value, nowMs.value, phase.value))

const qrcodeView = computed(() => {
    const q = qrcode.value
    if (!q) return null
    return {
        ok: Boolean(q.ok),
        url: String(q.url || ''),
        scene: String(q.scene || ''),
        reason: String(q.reason || '')
    }
})

const topRows = computed(() =>
    mergeTopWithProfiles(topRaw.value, guestProfileMap.value as Record<string, { display_nickname?: string; display_avatar?: string }>)
)

const globalMaxPlayers = computed(() => Number(boot.value?.global_max_active_players || 0))

const stateData = computed<ScreenStateData>(() => ({
    config_id: config.value.id,
    is_rehearsal: isRehearsal.value ? 1 : 0,
    phase: phase.value,
    status: phase.value,
    state_rev: Number(stateMeta.value?.state_rev || 0),
    active_round_id: activeRoundId.value,
    active_run_instance_id: String(stateMeta.value?.active_run_instance_id || ''),
    joined_count: joinedCount.value,
    online_guests: onlineGuests.value,
    game_type: activeGameType.value,
    game_config: activeGameConfig.value,
    game_state: activeGameState.value,
    draw_candidates: drawCandidates.value,
    locked_count: lockedCount.value,
    meta: stateMeta.value,
    top: topRows.value,
    final_snapshot: finalSnapshot.value
}))

const connLabel = computed(() => {
    if (wsConnected.value) return '实时同步'
    if (wsConnState.value === 'auth_failed') return '凭据失效'
    if (wsConnState.value === 'degraded' || wsConnState.value === 'stopped') return '实时降级 · HTTP 兜底'
    if (usingHttpFallback.value) return '重连中 · HTTP 兜底'
    return '连接中'
})

const connClass = computed(() => ({
    'is-ws': wsConnected.value,
    'is-error': !wsConnected.value && wsConnState.value === 'auth_failed',
    'is-http':
        !wsConnected.value &&
        (wsConnState.value === 'degraded' || wsConnState.value === 'stopped' || usingHttpFallback.value),
    'is-wait':
        !wsConnected.value &&
        wsConnState.value !== 'auth_failed' &&
        wsConnState.value !== 'degraded' &&
        wsConnState.value !== 'stopped' &&
        !usingHttpFallback.value
}))

const canToggleStageAudio = computed(() => canvasRole.value === 'main' || canvasRole.value === 'stage')
const audioNeedsUnlock = computed(() => canToggleStageAudio.value && audioEnabled.value && audioSuspended.value)
const stageAudioLabel = computed(() => {
    if (!audioEnabled.value) return '音效关'
    if (audioSuspended.value) return '点击解锁音效'
    return '音效开'
})

const pageOrigin = computed(() => {
    if (typeof window === 'undefined') return ''
    return window.location.origin
})

const pageBaseUrl = computed(() => {
    const cfg = useRuntimeConfig()
    return String((cfg?.app as any)?.baseURL || '/')
})

// ---------------- 网络请求 ----------------

type InteractErrorKind = 'auth' | 'transient' | 'business'

class InteractHttpError extends Error {
    readonly kind: InteractErrorKind
    readonly httpStatus: number

    constructor(message: string, kind: InteractErrorKind, httpStatus: number) {
        super(message)
        this.name = 'InteractHttpError'
        this.kind = kind
        this.httpStatus = httpStatus
    }
}

const AUTH_ERROR_KEYWORD_RE = /口令|凭据|令牌|已过期|已失效|签名校验失败|未授权/

async function parseInteractResponse<T>(response: Response, fallbackMsg: string): Promise<T> {
    if (response.status === 413) {
        throw new InteractHttpError('上传文件过大，超出服务器限制', 'business', 413)
    }
    if (response.status === 401 || response.status === 403) {
        throw new InteractHttpError('投屏凭据已失效，请重新连接', 'auth', response.status)
    }
    if (response.status >= 500 || !response.ok) {
        throw new InteractHttpError('服务正在维护或重启，请稍后重试', 'transient', response.status)
    }
    const contentType = String(response.headers.get('content-type') || '').toLowerCase()
    if (contentType && !contentType.includes('json')) {
        throw new InteractHttpError('服务正在维护或重启，请稍后重试', 'transient', response.status)
    }
    let result: ApiEnvelope<T>
    try {
        result = (await response.json()) as ApiEnvelope<T>
    } catch {
        throw new InteractHttpError('服务响应异常，请稍后重试', 'transient', response.status)
    }
    if (!result || typeof result !== 'object') {
        throw new InteractHttpError('服务响应异常，请稍后重试', 'transient', response.status)
    }
    if (result.code !== 1) {
        const msg = String(result.msg || fallbackMsg)
        const kind: InteractErrorKind = AUTH_ERROR_KEYWORD_RE.test(msg) ? 'auth' : 'business'
        throw new InteractHttpError(msg, kind, response.status)
    }
    return result.data
}

async function interactRequest<T>(action: string, payload: Record<string, unknown>): Promise<T> {
    let response: Response
    try {
        response = await fetch(`${INTERACT_API}/${action}`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        })
    } catch {
        throw new InteractHttpError('网络连接异常，请稍后重试', 'transient', 0)
    }
    return parseInteractResponse<T>(response, '请求失败')
}

async function interactUpload<T>(action: string, formData: FormData): Promise<T> {
    let response: Response
    try {
        response = await fetch(`${INTERACT_API}/${action}`, {
            method: 'POST',
            body: formData
        })
    } catch {
        throw new InteractHttpError('网络连接异常，请稍后重试', 'transient', 0)
    }
    return parseInteractResponse<T>(response, '上传失败')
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

function savePadSession(code: string, expireAt: number) {
    try {
        window.localStorage.setItem(PAD_STORAGE_KEY, JSON.stringify({ code, expireAt: Number(expireAt || 0) }))
    } catch {
        // 存储受限时忽略
    }
}

function clearPadSession() {
    try {
        window.localStorage.removeItem(PAD_STORAGE_KEY)
    } catch {
        // ignore
    }
}

// ---------------- 通知 ----------------

let noticeTimer: number | null = null
function showNotice(text: string, tone: 'info' | 'success' | 'error' = 'info') {
    notice.text = text
    notice.tone = tone
    if (noticeTimer !== null) window.clearTimeout(noticeTimer)
    noticeTimer = window.setTimeout(() => {
        notice.text = ''
    }, 2800)
}

// ---------------- 启动流程 ----------------

let bootSeq = 0

function clearJackpotNotice() {
    if (jackpotTimer !== null) {
        window.clearTimeout(jackpotTimer)
        jackpotTimer = null
    }
    latestJackpot.value = null
}

function triggerJackpotNotice(raw: any) {
    if (!raw || typeof raw !== 'object') return
    const key = resolveGuestKey(raw)
    const cached = key ? guestProfileMap.value[key] : undefined
    const nickname =
        String(raw.display_nickname || cached?.display_nickname || '').trim() || '幸运宾客'
    const avatar = String(raw.display_avatar || cached?.display_avatar || '').trim()
    const bonus = Math.max(0, Math.round(Number(raw.bonus) || 0))
    const jackpotCount = Math.max(1, Math.round(Number(raw.jackpot_count) || 1))
    jackpotSeq += 1
    latestJackpot.value = {
        id: `jp_${Date.now()}_${jackpotSeq}`,
        guest_key: key,
        display_nickname: nickname,
        display_avatar: avatar,
        bonus,
        jackpot_count: jackpotCount,
        at_ms: Date.now()
    }
    if (jackpotTimer !== null) window.clearTimeout(jackpotTimer)
    jackpotTimer = window.setTimeout(() => {
        latestJackpot.value = null
        jackpotTimer = null
    }, 4000)
    if (canPlayAudio()) {
        playTone(1046.5, 0, 0.12, 0.06, 'triangle')
        playTone(1318.5, 0.1, 0.18, 0.07, 'triangle')
    }
}

function applyOpenedBoxes(rawOpened: unknown, fallbackBoxIndex?: unknown) {
    const set = new Set<number>()
    if (Array.isArray(rawOpened)) {
        for (const item of rawOpened) {
            const n = Math.round(Number(item))
            if (Number.isFinite(n) && n >= 0) set.add(n)
        }
    } else {
        const prevOpened = activeGameState.value?.opened_boxes
        if (Array.isArray(prevOpened)) {
            for (const item of prevOpened as unknown[]) {
                const n = Math.round(Number(item))
                if (Number.isFinite(n) && n >= 0) set.add(n)
            }
        }
    }
    if (fallbackBoxIndex !== undefined && fallbackBoxIndex !== null) {
        const idx = Math.round(Number(fallbackBoxIndex))
        if (Number.isFinite(idx) && idx >= 0) set.add(idx)
    }
    const nextOpened = Array.from(set)
    activeGameState.value = {
        ...(activeGameState.value || { draw_mode: 'blind_box', rolling: false }),
        opened_boxes: nextOpened
    }
}

function normalizeCandidateList(rawList: any[]): ScreenTopItem[] {
    rememberProfilesFromTop(rawList)
    return rawList.map((item: any, idx: number) => {
        const key = resolveGuestKey(item)
        const cached = key ? guestProfileMap.value[key] : undefined
        return {
            guest_key: key,
            seq_no: Number(item?.seq_no || cached?.seq_no || 0) || undefined,
            score: Number(item?.score) || 0,
            rank: Number(item?.rank) || idx + 1,
            display_nickname:
                String(item?.display_nickname || cached?.display_nickname || '').trim() || '幸运宾客',
            display_avatar: String(item?.display_avatar || cached?.display_avatar || '').trim()
        }
    })
}

function clearCheerNotice() {
    if (cheerTimer !== null) {
        window.clearTimeout(cheerTimer)
        cheerTimer = null
    }
    latestCheer.value = null
}

function triggerCheerNotice(raw: any) {
    if (!raw || typeof raw !== 'object') return
    const key = resolveGuestKey(raw)
    const cached = key ? guestProfileMap.value[key] : undefined
    const nickname =
        String(raw.display_nickname || cached?.display_nickname || '').trim() || '幸运宾客'
    const avatar = String(raw.display_avatar || cached?.display_avatar || '').trim()
    const phrase = String(raw.phrase || '').trim()
    if (!phrase) return
    cheerSeq += 1
    latestCheer.value = {
        id: `ch_${Date.now()}_${cheerSeq}`,
        guest_key: key,
        display_nickname: nickname,
        display_avatar: avatar,
        phrase,
        phrase_index: Math.max(0, Math.round(Number(raw.phrase_index) || 0)),
        at_ms: Date.now()
    }
    if (cheerTimer !== null) window.clearTimeout(cheerTimer)
    cheerTimer = window.setTimeout(() => {
        latestCheer.value = null
        cheerTimer = null
    }, 3000)
}

function normalizeBlessingItem(raw: any): BlessingItem | null {
    if (!raw || typeof raw !== 'object') return null
    const id = Math.round(Number(raw.id || 0))
    if (!Number.isFinite(id) || id <= 0) return null
    const key = resolveGuestKey(raw)
    const cached = key ? guestProfileMap.value[key] : undefined
    return {
        id,
        config_id: raw.config_id != null ? Number(raw.config_id) : undefined,
        is_rehearsal: raw.is_rehearsal != null ? Number(raw.is_rehearsal) : undefined,
        round_id: Math.max(0, Math.round(Number(raw.round_id || 0))),
        guest_key: key,
        seq_no: Number(raw.seq_no || cached?.seq_no || 0) || undefined,
        display_nickname:
            String(raw.display_nickname || cached?.display_nickname || '').trim() || '幸运宾客',
        display_avatar: String(raw.display_avatar || cached?.display_avatar || '').trim(),
        content: String(raw.content || '').trim(),
        image_url: String(raw.image_url || '').trim(),
        style_type: String(raw.style_type || 'normal'),
        audit_status: raw.audit_status ? String(raw.audit_status) : 'approved',
        is_drawn_winner: Number(raw.is_drawn_winner || 0),
        create_time: Number(raw.create_time || 0)
    }
}

function upsertBlessing(raw: any) {
    const item = normalizeBlessingItem(raw)
    if (!item) return
    const filtered = blessings.value.filter((b) => b.id !== item.id)
    blessings.value = [item, ...filtered].slice(0, 100)
}

function removeBlessingById(rawId: unknown) {
    const id = Math.round(Number(rawId || 0))
    if (!Number.isFinite(id) || id <= 0) return
    blessings.value = blessings.value.filter((b) => b.id !== id)
}

async function loadScreenBlessings(force = false) {
    if (view.value !== 'ready' || !boot.value) return
    if (activeGameType.value !== 'blessing_wall') return
    const roundId = activeRoundId.value || Number(currentRound.value?.id || 0)
    const key = `${config.value.id}:${isRehearsal.value ? 1 : 0}:${roundId}`
    if (!force && lastBlessingsLoadedKey === key) return
    lastBlessingsLoadedKey = key
    try {
        const payload: Record<string, unknown> =
            accessType === 'slave_token'
                ? { screen_token: screenToken, round_id: roundId, limit: 100 }
                : { pad_code: activePadCode.value, round_id: roundId, limit: 100 }
        const res = await interactRequest<{ total?: number; lists?: any[] }>('screenBlessings', payload)
        const list = Array.isArray(res?.lists) ? res.lists : []
        const normalized: BlessingItem[] = []
        const seen = new Set<number>()
        for (const row of list) {
            const item = normalizeBlessingItem(row)
            if (item && !seen.has(item.id)) {
                seen.add(item.id)
                normalized.push(item)
            }
        }
        blessings.value = normalized.slice(0, 100)
    } catch {
        // 祝福历史拉取失败不阻塞大屏主流程
        lastBlessingsLoadedKey = ''
    }
}

async function onHideBlessing(blessingId: number) {
    if (!canControlStage.value || blessingId <= 0) return
    const roundId = activeRoundId.value || Number(currentRound.value?.id || 0)
    try {
        const res = await interactRequest<Record<string, unknown>>('screenControl', {
            pad_code: activePadCode.value,
            action: 'blessing_hide',
            round_id: roundId,
            blessing_id: blessingId
        })
        if (res && res.ok === false) {
            showNotice(String(res.code || '撤回祝福失败'), 'error')
            return
        }
        removeBlessingById(blessingId)
        showNotice('已撤回该条祝福', 'success')
    } catch (error) {
        showNotice(error instanceof Error ? error.message : '撤回祝福失败', 'error')
    }
}

function handleGameEventPayload(frame: any, eventRoundId = 0) {
    const ge = String(frame?.game_event || frame?.event || '').trim()
    if (!ge) return
    if (ge === 'rain_jackpot' && frame.jackpot) {
        triggerJackpotNotice(frame.jackpot)
    } else if (ge === 'draw_box_opened') {
        applyOpenedBoxes(frame.opened_boxes ?? frame.game_state?.opened_boxes, frame.box_index)
        void refreshStateNow()
    } else if (ge === 'draw_rolling') {
        if (eventRoundId > 0) patchLocalRoundStatus(eventRoundId, 'running')
    } else if (ge === 'heartbeat_locked') {
        if (frame.locked_count != null) {
            lockedCount.value = Math.max(0, Math.round(Number(frame.locked_count) || 0))
        }
    } else if (ge === 'rps_sub_started' || ge === 'rps_host_locked' || ge === 'rps_sub_revealed' || ge === 'rps_revived') {
        const nextGs = frame.game_state ?? frame.sub_state
        if (nextGs && typeof nextGs === 'object') {
            activeGameState.value = { ...(nextGs as Record<string, unknown>) }
        }
        if (ge === 'rps_sub_started' && eventRoundId > 0) {
            patchLocalRoundStatus(eventRoundId, 'running')
        }
    } else if (ge === 'rps_cheer' && frame.cheer) {
        triggerCheerNotice(frame.cheer)
    } else if (ge === 'blessing_published' && frame.blessing) {
        upsertBlessing(frame.blessing)
    } else if (ge === 'blessing_hidden') {
        removeBlessingById(frame.blessing_id ?? frame.blessing?.id)
    }
}

function isSameJsonSnapshot(a: unknown, b: unknown): boolean {
    if (a === b) return true
    if (!a || !b || typeof a !== 'object' || typeof b !== 'object') return false
    try {
        return JSON.stringify(a) === JSON.stringify(b)
    } catch {
        return false
    }
}

function syncGamePayload(payload: any) {
    if (!payload || typeof payload !== 'object') return
    const rawType = payload.game_type ?? payload.meta?.game_type
    if (rawType !== undefined && rawType !== null && String(rawType).trim() !== '') {
        const nextType = normalizeInteractGameType(rawType)
        if (stateGameType.value !== nextType) stateGameType.value = nextType
    }
    const rawConfig = payload.game_config ?? payload.meta?.game_config
    if (rawConfig && typeof rawConfig === 'object' && !isSameJsonSnapshot(rawConfig, stateGameConfig.value)) {
        stateGameConfig.value = { ...(rawConfig as Record<string, unknown>) }
    }
    if ('game_state' in payload) {
        const nextGs =
            payload.game_state && typeof payload.game_state === 'object'
                ? (payload.game_state as Record<string, unknown>)
                : null
        if (!isSameJsonSnapshot(nextGs, activeGameState.value)) {
            activeGameState.value = nextGs ? { ...nextGs } : null
        }
    } else if (payload.sub_state && typeof payload.sub_state === 'object') {
        if (!isSameJsonSnapshot(payload.sub_state, activeGameState.value)) {
            activeGameState.value = { ...(payload.sub_state as Record<string, unknown>) }
        }
    } else if (payload.meta && typeof payload.meta === 'object' && 'game_state' in payload.meta) {
        const nextGs =
            payload.meta.game_state && typeof payload.meta.game_state === 'object'
                ? (payload.meta.game_state as Record<string, unknown>)
                : null
        if (!isSameJsonSnapshot(nextGs, activeGameState.value)) {
            activeGameState.value = nextGs ? { ...nextGs } : null
        }
    }
    if (payload.locked_count != null) {
        lockedCount.value = Math.max(0, Math.round(Number(payload.locked_count) || 0))
    }
    const rawCandidates = Array.isArray(payload.draw_candidates)
        ? payload.draw_candidates
        : payload.game_state?.draw_candidates ?? payload.meta?.draw_candidates ?? null
    if (rawCandidates) {
        drawCandidates.value = normalizeCandidateList(rawCandidates)
    }
}

async function onStageOpenBox(boxIndex: number) {
    if (!canControlStage.value || openBoxInFlight) return
    const roundId = activeRoundId.value || Number(currentRound.value?.id || 0)
    if (roundId <= 0) return
    openBoxInFlight = true
    try {
        const res = await interactRequest<Record<string, unknown>>('screenControl', {
            pad_code: activePadCode.value,
            action: 'draw_open_box',
            round_id: roundId,
            expected_state_rev: Number(stateMeta.value?.state_rev || 0),
            box_index: boxIndex
        })
        if (res && res.ok === false) {
            showNotice(String(res.code || '翻开盲盒失败'), 'error')
            return
        }
        if (res && typeof res === 'object') {
            syncGamePayload(res)
            applyOpenedBoxes(res.opened_boxes ?? (res.game_state as any)?.opened_boxes, boxIndex)
        }
    } catch (error) {
        showNotice(error instanceof Error ? error.message : '翻开盲盒失败', 'error')
    } finally {
        openBoxInFlight = false
    }
}

function onGameControlResult(action: string, res: Record<string, unknown>) {
    if (!res || typeof res !== 'object') return
    syncGamePayload(res)
    const roundId = Number(res.round_id || activeRoundId.value || currentRound.value?.id || 0)
    if (action === 'draw_start') {
        applyStateRevAndMeta({
            phase: 'running',
            status: 'running',
            state_rev: res.state_rev != null ? Number(res.state_rev) : undefined,
            active_round_id: roundId || undefined,
            active_run_instance_id: res.run_instance_id ? String(res.run_instance_id) : undefined
        })
        if (roundId > 0) patchLocalRoundStatus(roundId, 'running')
    } else if (action === 'draw_pick') {
        applyStateRevAndMeta({
            phase: 'finished',
            status: 'finished',
            state_rev: res.state_rev != null ? Number(res.state_rev) : undefined,
            active_round_id: roundId || undefined,
            active_run_instance_id: res.run_instance_id ? String(res.run_instance_id) : undefined,
            final_snapshot: res.top_snapshot || res.final_snapshot
        })
        if (roundId > 0) patchLocalRoundStatus(roundId, 'finished')
        syncSceneOnFinished('result')
    } else if (action === 'draw_open_box') {
        applyOpenedBoxes(res.opened_boxes ?? (res.game_state as any)?.opened_boxes, res.box_index)
    } else if (action === 'rps_start' || action === 'rps_next_sub') {
        applyStateRevAndMeta({
            phase: 'running',
            status: 'running',
            state_rev: res.state_rev != null ? Number(res.state_rev) : undefined,
            active_round_id: roundId || undefined,
            active_run_instance_id: res.run_instance_id ? String(res.run_instance_id) : undefined
        })
        if (roundId > 0) patchLocalRoundStatus(roundId, 'running')
    } else if (action === 'rps_host_move') {
        if (res.deferred || res.code === 'HOST_MOVE_LOCKED') {
            if (res.game_state && typeof res.game_state === 'object') {
                activeGameState.value = { ...(res.game_state as Record<string, unknown>) }
            }
            return
        }
        const nextStatus = String(res.status || 'running').toLowerCase()
        applyStateRevAndMeta({
            phase: nextStatus,
            status: nextStatus,
            state_rev: res.state_rev != null ? Number(res.state_rev) : undefined,
            active_round_id: roundId || undefined,
            active_run_instance_id: res.run_instance_id ? String(res.run_instance_id) : undefined,
            final_snapshot: res.top_snapshot || res.final_snapshot
        })
        if (nextStatus === 'finished') {
            if (roundId > 0) patchLocalRoundStatus(roundId, 'finished')
            syncSceneOnFinished('result')
        }
    } else if (action === 'blessing_draw_winners') {
        applyStateRevAndMeta({
            phase: 'finished',
            status: 'finished',
            state_rev: res.state_rev != null ? Number(res.state_rev) : undefined,
            active_round_id: roundId || undefined,
            active_run_instance_id: res.run_instance_id ? String(res.run_instance_id) : undefined,
            final_snapshot: res.top_snapshot || res.final_snapshot
        })
        if (roundId > 0) patchLocalRoundStatus(roundId, 'finished')
        syncSceneOnFinished('result')
    } else if (action === 'blessing_hide') {
        removeBlessingById(res.blessing_id)
    }
}

function clearModeScopedData() {
    recentGuests.value = []
    guestProfileMap.value = {}
    topRaw.value = []
    finalSnapshot.value = null
    stateGameType.value = ''
    stateGameConfig.value = null
    activeGameState.value = null
    drawCandidates.value = []
    lockedCount.value = 0
    blessings.value = []
    lastBlessingsLoadedKey = ''
    clearJackpotNotice()
    clearCheerNotice()
    settledInstances.clear()
    settlingInFlight.clear()
    settleRetryCount.clear()
    clearSettleTimers()
    onlineGuests.value = 0
    stateMeta.value = null
    phase.value = 'waiting'
    lastSoundedPhase = ''
    lastSoundedSecond = -1
}

async function performBoot(credentials: { pad_code: string } | { screen_token: string }) {
    const seq = ++bootSeq
    const prevMode = boot.value?.config ? String(boot.value.config.current_mode || 'live') : ''
    const data = await interactRequest<ScreenBootData>('screenBoot', credentials)
    if (seq !== bootSeq) return null
    const nextMode = String(data.config?.current_mode || 'live')
    if (prevMode && prevMode !== nextMode) {
        clearModeScopedData()
    }
    boot.value = data
    wsUrl.value = String(data.ws_url || '')
    const modeIsRehearsal = nextMode === 'rehearsal'
    // 初始计数
    joinedCount.value = Number(
        (modeIsRehearsal ? data.guest_count_rehearsal : data.guest_count_live) || 0
    )
    return data
}

async function startFromPadCode(code: string) {
    activePadCode.value = code
    gateError.value = ''
    bootError.value = ''
    view.value = 'loading'
    try {
        const data = await performBoot({ pad_code: code })
        if (!data) return
        // readPadSession 与 soundpad 共享 localStorage，expireAt 统一以 Unix 秒存储
        const serverExpireAt = Number(data.workspace_summary?.pad_console_expire_at || 0)
        const expireAt = serverExpireAt > 0 ? serverExpireAt : readPadSession()?.expireAt || 0
        savePadSession(code, expireAt)
        await afterBootReady()
    } catch (error) {
        const message = error instanceof Error ? error.message : '场控口令无效或已过期'
        bootError.value = message
        view.value = 'error'
    }
}

async function startFromToken(token: string) {
    bootError.value = ''
    view.value = 'loading'
    try {
        const data = await performBoot({ screen_token: token })
        if (!data) return
        await afterBootReady()
    } catch (error) {
        bootError.value = error instanceof Error ? error.message : '投屏链接无效或已失效'
        view.value = 'error'
    }
}

async function afterBootReady() {
    view.value = 'ready'
    const role = String(boot.value?.screen_role || '')
    // mirror / qr 强制静音；main 默认开启礼仪音效并探测自动播放权限
    if (canvasRole.value === 'mirror' || canvasRole.value === 'qr') {
        audioEnabled.value = false
        audioSuspended.value = false
    } else if (canvasRole.value === 'main' || canvasRole.value === 'stage') {
        audioEnabled.value = true
        const ctx = ensureAudioContext()
        if (ctx) {
            syncAudioState(ctx)
            if (ctx.state === 'suspended') {
                void ctx.resume().then(() => syncAudioState(ctx)).catch(() => syncAudioState(ctx))
            }
        }
    } else {
        audioEnabled.value = false
        audioSuspended.value = false
    }

    await Promise.all([loadQrcode(false), refreshStateNow()])
    connectWs()
    startTickLoop()
    void role
}

async function loadQrcode(refresh: boolean) {
    try {
        const payload: Record<string, unknown> =
            accessType === 'slave_token' ? { screen_token: screenToken } : { pad_code: activePadCode.value }
        if (refresh) payload.refresh = 1
        const res = await interactRequest<ScreenQrcodeData>('screenQrcode', payload)
        qrcode.value = res
    } catch {
        // 二维码失败不阻断大屏展示
    }
}

async function submitGate() {
    const code = gateInput.value.trim()
    if (!/^[A-Za-z0-9]{8}$/.test(code)) {
        gateError.value = '请输入完整的 8 位字母/数字场控口令（区分大小写）'
        return
    }
    gateLoading.value = true
    gateError.value = ''
    try {
        await startFromPadCode(code)
        if (view.value === 'error') {
            gateError.value = bootError.value || '场控口令无效或已过期'
            view.value = 'gate'
        }
    } finally {
        gateLoading.value = false
    }
}

async function retryBoot() {
    if (accessType === 'slave_token') {
        await startFromToken(screenToken)
        return
    }
    if (activePadCode.value) {
        await startFromPadCode(activePadCode.value)
    }
}

let reloadBootInFlight: Promise<void> | null = null
let reloadBootInFlightReconnect = false
let reloadBootUpgradeToReconnect = false

async function reloadBoot(options?: { reconnectWs?: boolean }) {
    const wantReconnect = options?.reconnectWs !== false
    if (reloadBootInFlight) {
        if (wantReconnect && !reloadBootInFlightReconnect) {
            reloadBootUpgradeToReconnect = true
        }
        return reloadBootInFlight
    }

    reloadBootInFlightReconnect = wantReconnect
    reloadBootUpgradeToReconnect = false

    const run = (async () => {
        const prevMode = String(boot.value?.config?.current_mode || 'live')
        const prevTicket = String(boot.value?.screen_ws_ticket || '')
        const prevWsUrl = String(boot.value?.ws_url || wsUrl.value || '')
        let data: ScreenBootData | null = null
        try {
            if (accessType === 'slave_token') {
                if (!screenToken) return
                data = await performBoot({ screen_token: screenToken })
            } else {
                if (!activePadCode.value) return
                data = await performBoot({ pad_code: activePadCode.value })
            }
        } catch {
            // 忽略瞬时失败，等待下一次事件
            return
        }
        if (!data) return // 已被更新的 boot 取代

        const nextMode = String(data.config?.current_mode || 'live')
        const nextTicket = String(data.screen_ws_ticket || '')
        const nextWsUrl = String(data.ws_url || '')
        const modeChanged = prevMode !== nextMode
        const wsUrlChanged = Boolean(nextWsUrl && nextWsUrl !== prevWsUrl)
        const ticketNewlyIssued = !prevTicket && Boolean(nextTicket)

        const needQrReload = accessType === 'slave_token' || !qrcode.value?.ok
        if (needQrReload) {
            await Promise.all([loadQrcode(false), refreshStateNow()])
        } else {
            await refreshStateNow()
        }

        if (wantReconnect || reloadBootUpgradeToReconnect || modeChanged || wsUrlChanged || ticketNewlyIssued) {
            connectWs(true)
        }
    })()

    reloadBootInFlight = run
    try {
        await run
    } finally {
        reloadBootInFlight = null
        reloadBootInFlightReconnect = false
        reloadBootUpgradeToReconnect = false
    }
}

type TicketRefreshResult = 'ok' | 'auth_failed' | 'transient' | 'superseded'

async function refreshBootTicketOnly(): Promise<TicketRefreshResult> {
    try {
        if (accessType === 'slave_token') {
            if (!screenToken) return 'auth_failed'
            const data = await performBoot({ screen_token: screenToken })
            return data ? 'ok' : 'superseded'
        }
        if (!activePadCode.value) return 'auth_failed'
        const data = await performBoot({ pad_code: activePadCode.value })
        return data ? 'ok' : 'superseded'
    } catch (error) {
        if (error instanceof InteractHttpError && error.kind === 'auth') {
            return 'auth_failed'
        }
        return 'transient'
    }
}

function switchPadCode() {
    teardownRealtime()
    stopTickLoop()
    closeAudio()
    clearPadSession()
    clearModeScopedData()
    boot.value = null
    qrcode.value = null
    joinedCount.value = 0
    activePadCode.value = ''
    gateInput.value = ''
    gateError.value = ''
    bootError.value = ''
    wsConnected.value = false
    usingHttpFallback.value = false
    wsHandshakeFailures = 0
    wsConnState.value = 'connecting'
    view.value = 'gate'
}

function openStageWindow() {
    window.open(buildStageWindowUrl(pageOrigin.value, pageBaseUrl.value), '_blank', 'noopener')
}

// ---------------- 状态应用 ----------------

function applyServerClock(serverNowMs: unknown) {
    const n = Number(serverNowMs)
    if (!Number.isFinite(n) || n <= 0) return
    serverNowOffsetMs.value = n - Date.now()
    nowMs.value = Date.now() + serverNowOffsetMs.value
}

function rememberProfilesFromTop(top: any[]) {
    if (!Array.isArray(top)) return
    const map = { ...guestProfileMap.value }
    let changed = false
    for (const item of top) {
        const key = resolveGuestKey(item)
        if (!key) continue
        const nickname = String(item?.display_nickname || '').trim()
        const avatar = String(item?.display_avatar || '').trim()
        const seqNo = Number(item?.seq_no || 0)
        if (!nickname && !avatar && map[key]) continue
        const existing = map[key] || {}
        const next = {
            ...existing,
            ...(nickname ? { display_nickname: nickname } : {}),
            ...(avatar ? { display_avatar: avatar } : {}),
            ...(seqNo > 0 ? { seq_no: seqNo } : {})
        }
        if (
            next.display_nickname !== existing.display_nickname ||
            next.display_avatar !== existing.display_avatar ||
            next.seq_no !== existing.seq_no
        ) {
            map[key] = next
            changed = true
        }
    }
    if (changed) guestProfileMap.value = map
}

function rememberSnapshotProfiles(snapshot: any) {
    if (!snapshot || typeof snapshot !== 'object') return
    if (Array.isArray(snapshot.top10)) rememberProfilesFromTop(snapshot.top10)
    if (Array.isArray(snapshot.winners)) rememberProfilesFromTop(snapshot.winners)
}

function applyPhaseIfNotRegressing(
    nextPhaseRaw: unknown,
    nextRoundIdRaw: unknown,
    nextStateRevRaw: unknown
): boolean {
    const nextPhase = String(nextPhaseRaw || '').toLowerCase()
    if (!nextPhase) return false
    const curRound = Number(stateMeta.value?.active_round_id || 0)
    const curRev = Number(stateMeta.value?.state_rev || 0)
    const nextRound = Number(nextRoundIdRaw ?? curRound) || 0
    const nextRev = Number(nextStateRevRaw ?? curRev) || 0
    if (shouldIgnorePhaseRegression(phase.value, curRound, curRev, nextPhase, nextRound, nextRev)) {
        return false
    }
    phase.value = nextPhase
    return true
}

function patchLocalRoundStatus(roundId: number, status: string) {
    const rid = Number(roundId || 0)
    if (!boot.value || rid <= 0 || !status) return
    const listKey = isRehearsal.value ? 'rehearsal_rounds' : 'live_rounds'
    const list = boot.value[listKey]
    if (!Array.isArray(list) || !list.length) return
    let changed = false
    const nextList = list.map((round) => {
        if (Number(round.id) === rid && round.status !== status) {
            changed = true
            return { ...round, status }
        }
        return round
    })
    if (changed) {
        boot.value = { ...boot.value, [listKey]: nextList }
    }
}

function syncSceneOnFinished(frameScene?: unknown) {
    if (!boot.value?.config) return
    const cfg = boot.value.config
    const sceneKey = isRehearsal.value ? 'rehearsal_screen_scene' : 'live_screen_scene'
    const curScene = String(cfg[sceneKey] || '').toLowerCase()
    const explicitScene = String(frameScene || '').trim().toLowerCase()
    const targetScene =
        explicitScene && explicitScene !== 'race'
            ? explicitScene
            : curScene === 'race' || !curScene
              ? 'result'
              : curScene
    if (targetScene !== curScene) {
        boot.value = {
            ...boot.value,
            config: {
                ...cfg,
                [sceneKey]: targetScene
            }
        }
    }
}

function applyStateRevAndMeta(payload: {
    phase?: string
    status?: string
    meta?: ScreenMetaLike | null
    state_rev?: number
    active_round_id?: number
    active_run_instance_id?: string
    final_snapshot?: any
    server_now_ms?: number
}) {
    applyServerClock(payload.server_now_ms)
    const curRound = Number(stateMeta.value?.active_round_id || 0)
    const curRev = Number(stateMeta.value?.state_rev || 0)
    const nextRound = Number(payload.active_round_id ?? payload.meta?.active_round_id ?? curRound) || 0
    const nextRev = Number(payload.state_rev ?? payload.meta?.state_rev ?? curRev) || 0
    const isStaleRev = curRound > 0 && nextRound === curRound && curRev > 0 && nextRev > 0 && nextRev < curRev
    if (isStaleRev) return

    const nextPhase = String(payload.phase || payload.status || payload.meta?.status || '').toLowerCase()
    applyPhaseIfNotRegressing(nextPhase, nextRound, nextRev)

    const meta = payload.meta && typeof payload.meta === 'object' ? { ...payload.meta } : null
    if (meta) {
        if (payload.state_rev != null) meta.state_rev = Number(payload.state_rev)
        if (payload.active_round_id != null) meta.active_round_id = Number(payload.active_round_id)
        if (payload.active_run_instance_id != null) {
            meta.active_run_instance_id = String(payload.active_run_instance_id)
        }
        stateMeta.value = meta
    } else if (stateMeta.value) {
        const patch: Partial<ScreenMetaLike> = {}
        if (payload.state_rev != null) patch.state_rev = Number(payload.state_rev)
        if (payload.active_round_id != null) patch.active_round_id = Number(payload.active_round_id)
        if (payload.active_run_instance_id != null) {
            patch.active_run_instance_id = String(payload.active_run_instance_id)
        }
        stateMeta.value = { ...stateMeta.value, ...patch }
    }
    if (payload.final_snapshot && typeof payload.final_snapshot === 'object') {
        finalSnapshot.value = payload.final_snapshot
        rememberSnapshotProfiles(payload.final_snapshot)
    }
}

let lastStateFetchAt = 0
let stateFetchInFlight = false

async function refreshStateNow() {
    if (stateFetchInFlight) return
    if (!boot.value && view.value !== 'ready') return
    stateFetchInFlight = true
    lastStateFetchAt = Date.now()
    try {
        const payload: Record<string, unknown> =
            accessType === 'slave_token'
                ? { screen_token: screenToken, limit: 10 }
                : { pad_code: activePadCode.value, limit: 10 }
        if (canvasRole.value === 'main' || canvasRole.value === 'stage') {
            Object.assign(payload, {
                stage_check: 1, view: canvasRole.value, qr_ready: qrLoaded.value,
                audio_ready: audioEnabled.value && audioCtx?.state === 'running',
                photo_ready: photoLoaded.value
            })
        }
        const state = await interactRequest<ScreenStateData>('screenState', payload)
        if (!state || typeof state !== 'object') return
        applyServerClock(state.server_now_ms)

        const curRound = Number(stateMeta.value?.active_round_id || 0)
        const curRev = Number(stateMeta.value?.state_rev || 0)
        const nextRound = Number(state.active_round_id ?? state.meta?.active_round_id ?? curRound) || 0
        const nextRev = Number(state.state_rev ?? state.meta?.state_rev ?? curRev) || 0
        const isStaleRev = curRound > 0 && nextRound === curRound && curRev > 0 && nextRev > 0 && nextRev < curRev

        const nextPhase = String(state.phase || state.status || state.meta?.status || '').toLowerCase()
        if (!isStaleRev) {
            applyPhaseIfNotRegressing(nextPhase, nextRound, nextRev)
            if (state.meta && typeof state.meta === 'object') {
                stateMeta.value = {
                    ...state.meta,
                    state_rev: Number(state.state_rev ?? state.meta.state_rev ?? 0),
                    active_round_id: Number(state.active_round_id ?? state.meta.active_round_id ?? 0),
                    active_run_instance_id: String(
                        state.active_run_instance_id ?? state.meta.active_run_instance_id ?? ''
                    )
                }
            } else if (state.active_round_id != null || state.state_rev != null) {
                const raw: any = state as any
                stateMeta.value = {
                    ...(stateMeta.value || {}),
                    state_rev: state.state_rev != null ? Number(state.state_rev) : Number(stateMeta.value?.state_rev || 0),
                    active_round_id:
                        state.active_round_id != null
                            ? Number(state.active_round_id)
                            : Number(stateMeta.value?.active_round_id || 0),
                    active_run_instance_id: String(
                        state.active_run_instance_id ?? raw.run_instance_id ?? stateMeta.value?.active_run_instance_id ?? ''
                    ),
                    prepare_start_ms:
                        raw.prepare_start_ms != null ? Number(raw.prepare_start_ms) : stateMeta.value?.prepare_start_ms,
                    countdown_start_ms:
                        raw.countdown_start_ms != null ? Number(raw.countdown_start_ms) : stateMeta.value?.countdown_start_ms,
                    round_start_ms:
                        raw.round_start_ms != null ? Number(raw.round_start_ms) : stateMeta.value?.round_start_ms,
                    round_end_ms: raw.round_end_ms != null ? Number(raw.round_end_ms) : stateMeta.value?.round_end_ms,
                    settle_at_ms: raw.settle_at_ms != null ? Number(raw.settle_at_ms) : stateMeta.value?.settle_at_ms,
                    status: phase.value || nextPhase || stateMeta.value?.status
                }
            }
        }
        if (boot.value?.config) {
            const cfg = boot.value.config
            let cfgChanged = false
            const nextCfg: ScreenConfig = { ...cfg }
            if (state.screen_scene) {
                const scene = String(state.screen_scene)
                const cur = isRehearsal.value ? cfg.rehearsal_screen_scene : cfg.live_screen_scene
                if (cur !== scene) {
                    if (isRehearsal.value) nextCfg.rehearsal_screen_scene = scene
                    else nextCfg.live_screen_scene = scene
                    cfgChanged = true
                }
            }
            if (state.bg_image_url !== undefined && String(state.bg_image_url || '') !== String(cfg.bg_image_url || '')) {
                nextCfg.bg_image_url = String(state.bg_image_url || '')
                cfgChanged = true
            }
            if (state.bg_opacity != null && Number(state.bg_opacity) !== Number(cfg.bg_opacity ?? 45)) {
                nextCfg.bg_opacity = Number(state.bg_opacity)
                cfgChanged = true
            }
            if (cfgChanged) {
                boot.value = { ...boot.value, config: nextCfg }
            }
        }
        if (phase.value === 'finished') {
            syncSceneOnFinished(state.screen_scene)
        }
        if (state.joined_count != null) joinedCount.value = Number(state.joined_count) || 0
        if (state.online_guests != null) onlineGuests.value = Number(state.online_guests) || 0
        if (Array.isArray(state.top)) {
            rememberProfilesFromTop(state.top)
            topRaw.value = state.top.map((item, idx) => ({
                guest_key: String(item?.guest_key || item?.openid || ''),
                seq_no: Number(item?.seq_no || 0) || undefined,
                score: Number(item?.score) || 0,
                rank: Number(item?.rank) || idx + 1,
                display_nickname: String(item?.display_nickname || ''),
                display_avatar: String(item?.display_avatar || '')
            }))
        }
        if (state.final_snapshot && typeof state.final_snapshot === 'object') {
            finalSnapshot.value = state.final_snapshot
            rememberSnapshotProfiles(state.final_snapshot)
        }
        syncGamePayload(state)
        if (phase.value === 'waiting' && !state.game_state) {
            activeGameState.value = null
            drawCandidates.value = []
            lockedCount.value = 0
        }
        if (activeGameType.value === 'blessing_wall') {
            void loadScreenBlessings()
        }
        if (!wsConnected.value && (wsConnState.value === 'degraded' || wsConnState.value === 'stopped')) {
            triggerQuickWsRecovery(10_000)
        }
    } catch {
        // 兜底轮询失败不打断，等待下一轮
    } finally {
        stateFetchInFlight = false
    }
}

// ---------------- WebSocket 实时连接 ----------------

let ws: WebSocket | null = null
let wsGeneration = 0
let reconnectTimer: number | null = null
let reconnectDelayMs = 1500
let pingTimer: number | null = null
let fallbackTimer: number | null = null
let lastQuickRecoveryAt = 0
let disposed = false

function clearReconnectTimer() {
    if (reconnectTimer !== null) {
        window.clearTimeout(reconnectTimer)
        reconnectTimer = null
    }
}

function clearPingTimer() {
    if (pingTimer !== null) {
        window.clearInterval(pingTimer)
        pingTimer = null
    }
}

function startFallbackPoll() {
    if (fallbackTimer !== null) return
    usingHttpFallback.value = true
    fallbackTimer = window.setInterval(() => {
        if (document.hidden) return
        void refreshStateNow()
    }, 1500)
}

function stopFallbackPoll() {
    if (fallbackTimer !== null) {
        window.clearInterval(fallbackTimer)
        fallbackTimer = null
    }
    usingHttpFallback.value = false
}

function scheduleHandshakeFailureReconnect(generation: number) {
    if (disposed || view.value !== 'ready' || generation !== wsGeneration) return
    wsHandshakeFailures += 1
    const decision = resolveWsReconnectDecision(false, wsHandshakeFailures)
    if (decision.action === 'probe') {
        if (wsConnState.value !== 'degraded') {
            showNotice('实时通道暂时降级，已切换 HTTP 兜底并将每分钟自动探活', 'info')
        }
        wsConnState.value = 'degraded'
    } else {
        wsConnState.value = 'reconnecting'
    }
    clearReconnectTimer()
    reconnectTimer = window.setTimeout(async () => {
        reconnectTimer = null
        if (generation !== wsGeneration || disposed || view.value !== 'ready') return
        if (decision.refreshTicket) {
            const refreshResult = await refreshBootTicketOnly()
            if (refreshResult === 'superseded') return
            if (refreshResult === 'auth_failed') {
                if (generation === wsGeneration && !disposed && view.value === 'ready') {
                    wsConnState.value = 'auth_failed'
                    clearReconnectTimer()
                    showNotice('投屏凭据已失效，请重新连接或刷新页面', 'error')
                }
                return
            }
            if (refreshResult === 'transient') {
                // 5xx / 网络波动 / 非 JSON：保持 HTTP 兜底，继续按退避/60s 慢探活恢复
                scheduleHandshakeFailureReconnect(generation)
                return
            }
        }
        if (generation === wsGeneration && !disposed && view.value === 'ready') {
            openWs()
        }
    }, decision.delayMs)
}

function triggerQuickWsRecovery(minIntervalMs = 5000) {
    if (disposed || view.value !== 'ready') return
    if (wsConnected.value) return
    if (wsConnState.value === 'auth_failed' || wsConnState.value === 'connecting') return
    const now = Date.now()
    if (now - lastQuickRecoveryAt < minIntervalMs) return
    lastQuickRecoveryAt = now

    void (async () => {
        const gen = ++wsGeneration
        closeWsSocket()
        clearReconnectTimer()
        clearPingTimer()
        wsConnState.value = 'reconnecting'
        const refreshResult = await refreshBootTicketOnly()
        if (disposed || view.value !== 'ready' || gen !== wsGeneration) return
        if (refreshResult === 'superseded') return
        if (refreshResult === 'auth_failed') {
            wsConnState.value = 'auth_failed'
            clearReconnectTimer()
            showNotice('投屏凭据已失效，请重新连接或刷新页面', 'error')
            return
        }
        if (refreshResult === 'transient') {
            scheduleHandshakeFailureReconnect(gen)
            return
        }
        wsHandshakeFailures = 0
        reconnectDelayMs = 1500
        openWs()
    })()
}

async function manualReconnectWs() {
    const gen = ++wsGeneration
    closeWsSocket()
    clearReconnectTimer()
    clearPingTimer()
    wsHandshakeFailures = 0
    reconnectDelayMs = 1500
    wsConnState.value = 'connecting'
    const result = await refreshBootTicketOnly()
    if (disposed || view.value !== 'ready' || gen !== wsGeneration) return
    if (result === 'superseded') return
    if (result === 'auth_failed') {
        wsConnState.value = 'auth_failed'
        showNotice('投屏凭据已失效，请重新连接或刷新页面', 'error')
        return
    }
    if (result === 'transient') {
        wsConnState.value = 'reconnecting'
        startFallbackPoll()
        showNotice('服务暂时不可用，已保持 HTTP 兜底并将在后台重连', 'info')
        scheduleHandshakeFailureReconnect(gen)
        return
    }
    connectWs(true)
}

function connectWs(force = false) {
    if (force) {
        wsGeneration += 1
        closeWsSocket()
        clearReconnectTimer()
        clearPingTimer()
        reconnectDelayMs = 1500
    }
    openWs()
}

function closeWsSocket() {
    const socket = ws
    ws = null
    if (socket) {
        socket.onopen = null
        socket.onmessage = null
        socket.onerror = null
        socket.onclose = null
        try {
            socket.close()
        } catch {
            // ignore
        }
    }
}

function openWs() {
    if (view.value !== 'ready') return
    const generation = ++wsGeneration
    const url = String(boot.value?.ws_url || wsUrl.value || '').trim()
    const ticket = String(boot.value?.screen_ws_ticket || '').trim()
    if (!url || !ticket) {
        wsConnected.value = false
        startFallbackPoll()
        scheduleHandshakeFailureReconnect(generation)
        return
    }
    closeWsSocket()
    clearPingTimer()

    let openedOnce = false
    let socket: WebSocket
    try {
        socket = new WebSocket(`${url}?ticket=${encodeURIComponent(ticket)}`)
    } catch {
        wsConnected.value = false
        startFallbackPoll()
        scheduleHandshakeFailureReconnect(generation)
        return
    }
    ws = socket

    socket.onopen = () => {
        if (generation !== wsGeneration) return
        openedOnce = true
        wsHandshakeFailures = 0
        wsConnState.value = 'connected'
        wsConnected.value = true
        reconnectDelayMs = 1500
        stopFallbackPoll()
        clearReconnectTimer()
        try {
            socket.send(JSON.stringify({ type: 'sync_state' }))
        } catch {
            // ignore
        }
        clearPingTimer()
        pingTimer = window.setInterval(() => {
            if (generation !== wsGeneration) return
            if (socket.readyState === WebSocket.OPEN) {
                try {
                    socket.send(JSON.stringify({ type: 'ping', client_ts: Date.now() }))
                } catch {
                    // ignore
                }
            }
        }, 25000)
    }

    socket.onmessage = (event) => {
        if (generation !== wsGeneration) return
        let frame: any
        try {
            frame = JSON.parse(String(event.data || '{}'))
        } catch {
            return
        }
        if (frame && typeof frame === 'object') handleWsFrame(frame)
    }

    socket.onerror = () => {
        // onclose 会跟随触发并进入兜底与重连
    }

    socket.onclose = () => {
        if (generation !== wsGeneration) return
        ws = null
        wsConnected.value = false
        clearPingTimer()
        if (disposed || view.value !== 'ready') return
        startFallbackPoll()
        if (openedOnce) {
            wsHandshakeFailures = 0
            wsConnState.value = 'reconnecting'
            const decision = resolveWsReconnectDecision(true, 0, { normalDelayMs: reconnectDelayMs })
            clearReconnectTimer()
            const delay = decision.delayMs
            reconnectDelayMs = Math.min(8000, Math.max(1500, reconnectDelayMs * 2))
            const currentTicket = String(boot.value?.screen_ws_ticket || '').trim()
            const needRefreshTicket =
                decision.refreshTicket || !currentTicket || isWsTicketNearExpiry(currentTicket)
            reconnectTimer = window.setTimeout(async () => {
                reconnectTimer = null
                if (generation !== wsGeneration || disposed || view.value !== 'ready') return
                if (needRefreshTicket) {
                    const refreshResult = await refreshBootTicketOnly()
                    if (refreshResult === 'superseded') return
                    if (refreshResult === 'auth_failed') {
                        if (generation === wsGeneration && !disposed && view.value === 'ready') {
                            wsConnState.value = 'auth_failed'
                            clearReconnectTimer()
                            showNotice('投屏凭据已失效，请重新连接或刷新页面', 'error')
                        }
                        return
                    }
                    if (refreshResult === 'transient') {
                        scheduleHandshakeFailureReconnect(generation)
                        return
                    }
                }
                if (generation === wsGeneration && !disposed && view.value === 'ready') {
                    openWs()
                }
            }, delay)
            return
        }
        // 握手失败（含 401 票据过期 / 503 重启，onclose 前从未进入 onopen）
        scheduleHandshakeFailureReconnect(generation)
    }
}

function handleWsFrame(frame: any) {
    const type = String(frame?.type || '')
    if (type === 'hello' || type === 'room_state') {
        applyStateRevAndMeta({
            phase: frame.phase,
            meta: frame.meta,
            state_rev: frame.state_rev,
            active_round_id: frame.active_round_id,
            active_run_instance_id: frame.active_run_instance_id,
            final_snapshot: frame.final_snapshot,
            server_now_ms: frame.server_now_ms
        })
        syncGamePayload(frame)
        if (Array.isArray(frame.top)) {
            rememberProfilesFromTop(frame.top)
            topRaw.value = frame.top.map((item: any, idx: number) => ({
                guest_key: String(item?.guest_key || item?.openid || ''),
                seq_no: Number(item?.seq_no || 0) || undefined,
                score: Number(item?.score) || 0,
                rank: Number(item?.rank) || idx + 1,
                display_nickname: String(item?.display_nickname || ''),
                display_avatar: String(item?.display_avatar || '')
            }))
        }
        return
    }

    if (type === 'screen_rank') {
        applyServerClock(frame.server_now_ms)
        const curRound = Number(stateMeta.value?.active_round_id || 0)
        const curRev = Number(stateMeta.value?.state_rev || 0)
        const nextRound = Number(frame.active_round_id ?? curRound) || 0
        const nextRev = Number(frame.state_rev ?? curRev) || 0
        const isStaleRev = curRound > 0 && nextRound === curRound && curRev > 0 && nextRev > 0 && nextRev < curRev
        if (isStaleRev || (nextRound !== curRound && nextRev <= curRev)) return
        if (!isStaleRev) {
            if (frame.game_state) syncGamePayload(frame)
            const framePhase = String(frame.phase || '').toLowerCase()
            applyPhaseIfNotRegressing(framePhase, nextRound, nextRev)
            if (stateMeta.value) {
                const nextMetaRev = frame.state_rev != null ? Number(frame.state_rev) : stateMeta.value.state_rev
                const nextMetaRound =
                    frame.active_round_id != null ? Number(frame.active_round_id) : stateMeta.value.active_round_id
                const nextMetaRun =
                    frame.active_run_instance_id != null
                        ? String(frame.active_run_instance_id)
                        : stateMeta.value.active_run_instance_id
                if (
                    nextMetaRev !== stateMeta.value.state_rev ||
                    nextMetaRound !== stateMeta.value.active_round_id ||
                    nextMetaRun !== stateMeta.value.active_run_instance_id
                ) {
                    stateMeta.value = {
                        ...stateMeta.value,
                        state_rev: nextMetaRev,
                        active_round_id: nextMetaRound,
                        active_run_instance_id: nextMetaRun
                    }
                }
            }
        }
        if (frame.joined_count != null) joinedCount.value = Number(frame.joined_count) || 0
        if (frame.online_guests != null) onlineGuests.value = Number(frame.online_guests) || 0
        if (Array.isArray(frame.top)) {
            const top: ScreenTopItem[] = frame.top.map((item: any, idx: number) => ({
                guest_key: String(item?.guest_key || item?.openid || ''),
                seq_no: Number(item?.seq_no || 0) || undefined,
                score: Number(item?.score) || 0,
                rank: Number(item?.rank) || idx + 1
            }))
            topRaw.value = top
            const missing = findMissingProfileOpenids(top, guestProfileMap.value)
            if (missing.length > 0 && Date.now() - lastStateFetchAt >= 1500) {
                void refreshStateNow()
            }
        }
        return
    }

    if (type === 'screen_finished') {
        applyServerClock(frame.server_now_ms)
        const curRound = Number(stateMeta.value?.active_round_id || 0)
        const curRev = Number(stateMeta.value?.state_rev || 0)
        const finishedRoundId = Number(frame.active_round_id || frame.round_id || curRound || 0)
        const nextRev = Number(frame.state_rev ?? curRev) || 0
        if (curRound > 0 && finishedRoundId === curRound && curRev > 0 && nextRev > 0 && nextRev < curRev) {
            return
        }
        applyPhaseIfNotRegressing('finished', finishedRoundId, frame.state_rev)
        syncSceneOnFinished(frame.screen_scene)
        patchLocalRoundStatus(finishedRoundId, 'finished')
        if (frame.final_snapshot && typeof frame.final_snapshot === 'object') {
            finalSnapshot.value = frame.final_snapshot
            rememberSnapshotProfiles(frame.final_snapshot)
        }
        syncGamePayload(frame)
        if (stateMeta.value && frame.state_rev != null) {
            stateMeta.value = { ...stateMeta.value, state_rev: Number(frame.state_rev) }
        }
        return
    }

    if (type === 'game_event') {
        applyServerClock(frame.server_now_ms)
        syncGamePayload(frame)
        const ge = String(frame.game_event || frame.event || '').trim()
        const eventRoundId = Number(frame.round_id || frame.active_round_id || activeRoundId.value || 0)
        if (ge === 'draw_rolling' || ge === 'rps_sub_started') {
            applyStateRevAndMeta({
                phase: frame.phase || frame.status || 'running',
                meta: frame.meta,
                state_rev: frame.state_rev,
                active_round_id: frame.active_round_id ?? frame.round_id,
                active_run_instance_id: frame.active_run_instance_id ?? frame.run_instance_id,
                server_now_ms: frame.server_now_ms
            })
        }
        handleGameEventPayload(frame, eventRoundId)
        return
    }

    if (type === 'room_event') {
        handleRoomEvent(frame)
    }
}

function handleRoomEvent(frame: any) {
    const eventName = String(frame.event || '')

    // 模式切换优先处理（仅信任 frame.current_mode，避免旧通道 frame.is_rehearsal 反向覆盖）
    if (eventName === 'mode_switched') {
        const nextMode = String(frame.current_mode || '').trim()
        if (!nextMode || nextMode !== String(config.value.current_mode || 'live')) {
            void reloadBoot({ reconnectWs: true })
        }
        return
    }
    if (frame.current_mode && String(frame.current_mode) !== String(config.value.current_mode || 'live')) {
        void reloadBoot({ reconnectWs: true })
        return
    }

    if (eventName === 'rehearsal_cleared') {
        clearModeScopedData()
        joinedCount.value = 0
        if (boot.value?.config && frame.screen_scene) {
            const nextCfg: ScreenConfig = { ...boot.value.config }
            if (isRehearsal.value) nextCfg.rehearsal_screen_scene = String(frame.screen_scene)
            else nextCfg.live_screen_scene = String(frame.screen_scene)
            boot.value = { ...boot.value, config: nextCfg }
        }
        void reloadBoot({ reconnectWs: false })
        return
    }

    applyStateRevAndMeta({
        phase: frame.phase || frame.status,
        meta: frame.meta,
        state_rev: frame.state_rev,
        active_round_id: frame.active_round_id ?? frame.round_id,
        active_run_instance_id: frame.active_run_instance_id ?? frame.run_instance_id,
        final_snapshot: frame.final_snapshot,
        server_now_ms: frame.server_now_ms
    })
    syncGamePayload(frame)

    if (frame.joined_count != null) joinedCount.value = Number(frame.joined_count) || 0

    // 房间配置实时同步（绝不从 frame.is_rehearsal 覆盖 config.current_mode）
    if (boot.value && frame.config_id != null) {
        const cfg = boot.value.config
        let cfgChanged = false
        const nextCfg: ScreenConfig = { ...cfg }
        if (frame.skin_theme && frame.skin_theme !== cfg.skin_theme) {
            nextCfg.skin_theme = String(frame.skin_theme)
            cfgChanged = true
        }
        if (frame.bg_image_url !== undefined && String(frame.bg_image_url || '') !== String(cfg.bg_image_url || '')) {
            nextCfg.bg_image_url = String(frame.bg_image_url || '')
            cfgChanged = true
        }
        if (frame.bg_opacity != null && Number(frame.bg_opacity) !== Number(cfg.bg_opacity ?? 45)) {
            nextCfg.bg_opacity = Number(frame.bg_opacity)
            cfgChanged = true
        }
        if (frame.led_safe_margin_pct != null && Number(frame.led_safe_margin_pct) !== Number(cfg.led_safe_margin_pct)) {
            nextCfg.led_safe_margin_pct = Number(frame.led_safe_margin_pct)
            cfgChanged = true
        }
        if (frame.join_mode && frame.join_mode !== cfg.join_mode) {
            nextCfg.join_mode = String(frame.join_mode)
            cfgChanged = true
        }
        if (frame.screen_scene) {
            if (String(cfg.current_mode) === 'rehearsal') {
                if (nextCfg.rehearsal_screen_scene !== frame.screen_scene) {
                    nextCfg.rehearsal_screen_scene = String(frame.screen_scene)
                    cfgChanged = true
                }
            } else if (nextCfg.live_screen_scene !== frame.screen_scene) {
                nextCfg.live_screen_scene = String(frame.screen_scene)
                cfgChanged = true
            }
        }
        if (cfgChanged) {
            boot.value = { ...boot.value, config: nextCfg }
        }
    }

    // 宾客头像过审补丁（原地更新资料与已展示列表，不伪造新入场）
    if (eventName === 'guest_avatar_updated' && frame.guest && typeof frame.guest === 'object') {
        const g = frame.guest
        const key = resolveGuestKey(g)
        if (key) {
            const existing = guestProfileMap.value[key] || {}
            const nickname = String(g.display_nickname || '').trim() || existing.display_nickname || '幸运宾客'
            const avatar =
                g.display_avatar !== undefined
                    ? String(g.display_avatar || '').trim()
                    : String(existing.display_avatar || '')
            const seqNo = Number(g.seq_no || existing.seq_no || 0)
            guestProfileMap.value = {
                ...guestProfileMap.value,
                [key]: {
                    ...existing,
                    display_nickname: nickname,
                    display_avatar: avatar,
                    ...(seqNo > 0 ? { seq_no: seqNo } : {})
                }
            }
            recentGuests.value = recentGuests.value.map((item) =>
                item.guest_key === key
                    ? {
                          ...item,
                          display_nickname: nickname,
                          display_avatar: avatar,
                          ...(seqNo > 0 ? { seq_no: seqNo } : {})
                      }
                    : item
            )
        }
    } else if (frame.guest && typeof frame.guest === 'object') {
        // 入场宾客
        const g = frame.guest
        const key = String(g.guest_key || g.openid || '').trim()
        const seqNo = Number(g.seq_no || 0)
        if (key) {
            const nickname = String(g.display_nickname || '').trim() || '幸运宾客'
            const avatar = String(g.display_avatar || '').trim()
            guestProfileMap.value = {
                ...guestProfileMap.value,
                [key]: {
                    ...(guestProfileMap.value[key] || {}),
                    display_nickname: nickname,
                    display_avatar: avatar,
                    ...(seqNo > 0 ? { seq_no: seqNo } : {})
                }
            }
            const rest = recentGuests.value.filter((item) => item.guest_key !== key)
            recentGuests.value = [
                {
                    guest_key: key,
                    display_nickname: nickname,
                    display_avatar: avatar,
                    ...(seqNo > 0 ? { seq_no: seqNo } : {})
                },
                ...rest
            ].slice(0, 12)
        }
    }

    const eventRoundId = Number(frame.round_id || frame.active_round_id || activeRoundId.value || 0)
    if (eventName === 'game_event') {
        handleGameEventPayload(frame, eventRoundId)
    } else if (eventName === 'round_started') {
        lockedCount.value = 0
        patchLocalRoundStatus(eventRoundId, 'preparing')
    } else if (eventName === 'round_finished') {
        patchLocalRoundStatus(eventRoundId, 'finished')
        syncSceneOnFinished(frame.screen_scene)
    } else if (eventName === 'round_cancelled') {
        patchLocalRoundStatus(eventRoundId, 'cancelled')
    } else if (eventName === 'countdown_cancelled') {
        patchLocalRoundStatus(eventRoundId, 'waiting')
    } else if (eventName === 'phase_tick') {
        const tickPhase = String(frame.phase || frame.status || '').toLowerCase()
        if (tickPhase === 'finished') {
            patchLocalRoundStatus(eventRoundId, 'finished')
            syncSceneOnFinished(frame.screen_scene)
        }
    }

    // guest_joined 已通过事件直接更新 joined_count 与 guestProfileMap，绝不再发起 HTTP 避免 500 人入场风暴
    if (eventName === 'round_switched') {
        const nextStatus = String(frame.status || frame.phase || '').toLowerCase()
        if (nextStatus === 'waiting') {
            topRaw.value = []
            activeGameState.value = null
            drawCandidates.value = []
            lockedCount.value = 0
            clearJackpotNotice()
            clearCheerNotice()
        }
        if (!frame.game_type && !frame.meta?.game_type) {
            stateGameType.value = ''
            stateGameConfig.value = null
        }
        if (nextStatus !== 'finished' && !frame.final_snapshot) {
            finalSnapshot.value = null
        }
        lastBlessingsLoadedKey = ''
        if (activeGameType.value === 'blessing_wall') {
            void loadScreenBlessings(true)
        }
    }
    if (eventName === 'round_finished' && (!frame.final_snapshot || typeof frame.final_snapshot !== 'object')) {
        void refreshStateNow()
    }
    if (eventName === 'rounds_updated') {
        void reloadBoot({ reconnectWs: false })
    }
}

function teardownRealtime() {
    wsGeneration += 1
    clearReconnectTimer()
    clearPingTimer()
    closeWsSocket()
    stopFallbackPoll()
    wsConnected.value = false
    wsHandshakeFailures = 0
    wsConnState.value = 'connecting'
}

// ---------------- 100ms 本地时钟推进 + 自动结算 ----------------

let tickTimer: number | null = null
let tickGeneration = 0
const settledInstances = new Set<string>()
const settlingInFlight = new Set<string>()
const settleRetryCount = new Map<string, number>()
const settleRetryTimers = new Map<string, number>()
const TERMINAL_SETTLE_CODES = new Set(['ALREADY_FINISHED', 'ROUND_CANCELLED', 'ALREADY_ANOMALY'])
const MAX_SETTLE_RETRIES = 5

function clearSettleTimers() {
    for (const timer of settleRetryTimers.values()) {
        window.clearTimeout(timer)
    }
    settleRetryTimers.clear()
}

const qrLoaded = ref(false)
const photoLoaded = ref(false)
function probeStageImage(url: string, done: (ok: boolean) => void) {
    done(false)
    if (!url || !import.meta.client || (canvasRole.value !== 'main' && canvasRole.value !== 'stage')) return
    const img = new Image()
    img.onload = () => done(true)
    img.src = url
}
watch(() => qrcodeView.value?.ok ? qrcodeView.value.url : '', url => {
    probeStageImage(url, ok => { if (url === (qrcodeView.value?.url || '')) qrLoaded.value = ok })
})
watch(bgImageUrl, url => {
    probeStageImage(url, ok => { if (url === bgImageUrl.value) photoLoaded.value = ok })
})

function startTickLoop() {
    if (tickTimer !== null) return
    const gen = ++tickGeneration
    tickTimer = window.setInterval(() => {
        if (gen !== tickGeneration) return
        nowMs.value = Date.now() + serverNowOffsetMs.value
        maybeAutoSettle()
        if ((canvasRole.value === 'main' || canvasRole.value === 'stage') &&
            view.value === 'ready' && Date.now() - lastStateFetchAt > 10000) void refreshStateNow()
    }, 100)
}

function stopTickLoop() {
    tickGeneration += 1
    clearSettleTimers()
    if (tickTimer !== null) {
        window.clearInterval(tickTimer)
        tickTimer = null
    }
}

function scheduleAutoSettleRetry(runId: string, roundId: number) {
    if (disposed || view.value !== 'ready' || !isConsole.value) return
    const attempts = settleRetryCount.get(runId) || 0
    if (attempts >= MAX_SETTLE_RETRIES) return
    if (settleRetryTimers.has(runId)) return
    settleRetryCount.set(runId, attempts + 1)
    const timer = window.setTimeout(() => {
        settleRetryTimers.delete(runId)
        if (disposed || view.value !== 'ready' || !isConsole.value) return
        if (settledInstances.has(runId) || settlingInFlight.has(runId)) return
        const curMeta = stateMeta.value
        const curRunId = String(curMeta?.active_run_instance_id || '').trim()
        if (phase.value !== 'settling' || curRunId !== runId) return
        runAutoSettleForRun(runId, Number(curMeta?.active_round_id || roundId || 0))
    }, 1000)
    settleRetryTimers.set(runId, timer)
}

function runAutoSettleForRun(runId: string, roundId: number) {
    if (!runId || settledInstances.has(runId) || settlingInFlight.has(runId)) return
    settlingInFlight.add(runId)
    void interactRequest<{ ok?: boolean; code?: string }>('screenSettle', {
        pad_code: activePadCode.value,
        round_id: roundId
    })
        .then((res) => {
            const code = String(res?.code || '')
            if (res?.ok === true || TERMINAL_SETTLE_CODES.has(code)) {
                settledInstances.add(runId)
                settleRetryCount.delete(runId)
                return
            }
            if (code === 'SETTLE_WINDOW_NOT_REACHED' || !res?.ok) {
                scheduleAutoSettleRetry(runId, roundId)
            }
        })
        .catch((error) => {
            if (error instanceof InteractHttpError && error.kind === 'auth') {
                return
            }
            scheduleAutoSettleRetry(runId, roundId)
        })
        .finally(() => {
            settlingInFlight.delete(runId)
        })
}

function maybeAutoSettle() {
    if (!isConsole.value) return
    const meta = stateMeta.value
    const currentNow = nowMs.value
    if (!shouldTriggerAutoSettle(meta, currentNow, true, settledInstances)) return
    const runId = String(meta?.active_run_instance_id || '').trim()
    if (!runId) return
    if (settlingInFlight.has(runId) || settleRetryTimers.has(runId)) return
    if ((settleRetryCount.get(runId) || 0) >= MAX_SETTLE_RETRIES) return
    const roundId = Number(meta?.active_round_id || activeRoundId.value || 0)
    runAutoSettleForRun(runId, roundId)
}

// ---------------- 礼仪音效（Web Audio） ----------------

let audioCtx: AudioContext | null = null

function syncAudioState(ctx: AudioContext | null) {
    audioSuspended.value = Boolean(ctx && ctx.state === 'suspended')
}

function ensureAudioContext(): AudioContext | null {
    if (typeof window === 'undefined') return null
    const Ctor = window.AudioContext || (window as any).webkitAudioContext
    if (!Ctor) return null
    if (!audioCtx) {
        try {
            audioCtx = new Ctor()
            audioCtx.onstatechange = () => syncAudioState(audioCtx)
            syncAudioState(audioCtx)
        } catch {
            audioCtx = null
            audioSuspended.value = false
        }
    }
    return audioCtx
}

function canPlayAudio() {
    if (!audioEnabled.value) return false
    const role = canvasRole.value
    if (role === 'mirror' || role === 'qr') return false
    return role === 'main' || accessType === 'stage' || (accessType === 'console' && audioEnabled.value)
}

function playTone(freq: number, startOffset: number, duration: number, gainValue = 0.08, type: OscillatorType = 'sine') {
    const ctx = ensureAudioContext()
    if (!ctx) return
    if (ctx.state === 'suspended') {
        void ctx.resume().then(() => syncAudioState(ctx)).catch(() => syncAudioState(ctx))
    }
    const t0 = ctx.currentTime + startOffset
    const osc = ctx.createOscillator()
    const gain = ctx.createGain()
    osc.type = type
    osc.frequency.setValueAtTime(freq, t0)
    gain.gain.setValueAtTime(0.0001, t0)
    gain.gain.exponentialRampToValueAtTime(gainValue, t0 + 0.02)
    gain.gain.exponentialRampToValueAtTime(0.0001, t0 + duration)
    osc.connect(gain)
    gain.connect(ctx.destination)
    osc.start(t0)
    osc.stop(t0 + duration + 0.05)
}

let lastSoundedPhase = ''
let lastSoundedSecond = -1

function maybePlayPhaseSound() {
    if (!canPlayAudio()) {
        lastSoundedPhase = phase.value
        return
    }
    const current = phase.value
    if (current !== lastSoundedPhase) {
        const prev = lastSoundedPhase
        lastSoundedPhase = current
        if (current === 'countdown') {
            lastSoundedSecond = Math.max(1, Math.ceil(countdown.value.remainingMs / 1000))
            playTone(880, 0, 0.12, 0.06, 'triangle')
        } else if (current === 'running') {
            playTone(660, 0, 0.16, 0.08, 'triangle')
            playTone(990, 0.14, 0.22, 0.08, 'triangle')
            lastSoundedSecond = 0
        } else if (current === 'finished' || (prev === 'running' && current === 'draining')) {
            if (current === 'finished') {
                playTone(660, 0, 0.18, 0.08, 'triangle')
                playTone(880, 0.16, 0.18, 0.08, 'triangle')
                playTone(1320, 0.32, 0.42, 0.09, 'triangle')
            }
        }
        return
    }
    if (current === 'countdown') {
        const remaining = Math.max(0, Math.ceil(countdown.value.remainingMs / 1000))
        if (remaining >= 1 && remaining <= 3 && remaining !== lastSoundedSecond) {
            lastSoundedSecond = remaining
            playTone(880, 0, 0.1, 0.06, 'triangle')
        }
    } else if (current === 'running' && activeGameType.value !== 'heartbeat_stop') {
        const remaining = Math.max(0, Math.ceil(countdown.value.remainingMs / 1000))
        if (remaining >= 1 && remaining <= 3 && remaining !== lastSoundedSecond) {
            lastSoundedSecond = remaining
            playTone(760, 0, 0.08, 0.05, 'sine')
        }
    }
}

function toggleAudio() {
    if (canvasRole.value === 'mirror' || canvasRole.value === 'qr') {
        showNotice('副屏与扫码屏强制静音', 'info')
        return
    }
    if (audioEnabled.value && audioSuspended.value) {
        const ctx = ensureAudioContext()
        if (ctx) {
            void ctx
                .resume()
                .then(() => {
                    syncAudioState(ctx)
                    showNotice('礼仪音效已解锁', 'success')
                })
                .catch(() => {
                    syncAudioState(ctx)
                    showNotice('浏览器阻止了音效解锁，请再次点击', 'info')
                })
        }
        return
    }
    audioEnabled.value = !audioEnabled.value
    if (audioEnabled.value) {
        const ctx = ensureAudioContext()
        if (ctx) {
            syncAudioState(ctx)
            if (ctx.state === 'suspended') {
                void ctx.resume().then(() => syncAudioState(ctx)).catch(() => syncAudioState(ctx))
            }
        }
        showNotice('礼仪音效已开启', 'success')
    } else {
        audioSuspended.value = false
        showNotice('礼仪音效已关闭', 'info')
    }
}

function closeAudio() {
    if (audioCtx) {
        audioCtx.onstatechange = null
        try {
            void audioCtx.close()
        } catch {
            // ignore
        }
        audioCtx = null
    }
    audioSuspended.value = false
}

watch(phase, () => {
    maybePlayPhaseSound()
})

watch(
    () => [view.value, activeGameType.value, activeRoundId.value || Number(currentRound.value?.id || 0), isRehearsal.value],
    ([curView, curGameType]) => {
        if (curView === 'ready' && curGameType === 'blessing_wall') {
            void loadScreenBlessings()
        }
    }
)

// 本地阶段推进：当服务端时间越过阶段时间戳且未收到新事件时，本地平滑切到下一阶段
watch(nowMs, (value) => {
    const meta = stateMeta.value
    if (!meta) return
    const currentPhase = phase.value
    if (currentPhase === 'preparing') {
        const cs = Number(meta.countdown_start_ms || 0)
        if (cs > 0 && value >= cs) phase.value = 'countdown'
    } else if (currentPhase === 'countdown') {
        const rs = Number(meta.round_start_ms || 0)
        if (rs > 0 && value >= rs) phase.value = 'running'
    } else if (currentPhase === 'running') {
        const re = Number(meta.round_end_ms || 0)
        if (re > 0 && value >= re) phase.value = 'draining'
    } else if (currentPhase === 'draining') {
        const sa = Number(meta.settle_at_ms || 0)
        if (sa > 0 && value >= sa) phase.value = 'settling'
    }
    maybePlayPhaseSound()
})

// ---------------- 全屏与悬浮栏 ----------------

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

let floatHideTimer: number | null = null
function revealFloatBar() {
    floatVisible.value = true
    if (floatHideTimer !== null) window.clearTimeout(floatHideTimer)
    floatHideTimer = window.setTimeout(() => {
        floatVisible.value = false
    }, 4000)
}

// ---------------- 配置更新（抽屉回调） ----------------

function applyConfigPatch(next: ScreenConfig) {
    if (!boot.value) return
    const prevMode = String(boot.value.config?.current_mode || 'live')
    const merged = { ...boot.value.config, ...next }
    const nextMode = String(merged.current_mode || 'live')
    if (prevMode !== nextMode) {
        clearModeScopedData()
    }
    boot.value = { ...boot.value, config: merged }
}

// ---------------- 生命周期 ----------------

async function bootstrap() {
    if (accessType === 'slave_token') {
        if (!screenToken) {
            bootError.value = '投屏链接缺少令牌'
            view.value = 'error'
            return
        }
        await startFromToken(screenToken)
        return
    }

    if (accessType === 'stage') {
        // 独立舞台窗复用本机场控码，缺失时回退门禁输入
        const saved = readPadSession()
        if (saved) {
            gateInput.value = saved.code
            await startFromPadCode(saved.code)
            if (view.value === 'error') {
                gateError.value = bootError.value || '场控口令无效或已过期'
                gateInput.value = ''
                view.value = 'gate'
            }
            return
        }
        view.value = 'gate'
        return
    }

    // console
    const saved = readPadSession()
    if (saved) {
        gateInput.value = saved.code
        await startFromPadCode(saved.code)
        if (view.value === 'error') {
            clearPadSession()
            gateInput.value = ''
            gateError.value = '上次使用的场控口令已过期或失效，请重新输入'
            view.value = 'gate'
        }
        return
    }
    view.value = 'gate'
}

function onWindowPointerActivity() {
    revealFloatBar()
}

function onWindowOnline() {
    triggerQuickWsRecovery(3000)
}

function onDocumentVisibilityChange() {
    if (document.hidden) return
    if (!wsConnected.value && wsConnState.value !== 'auth_failed') {
        triggerQuickWsRecovery(3000)
    }
}

function isEditableElement(target: EventTarget | null): boolean {
    if (!(target instanceof HTMLElement)) return false
    const tag = target.tagName
    if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') return true
    if (target.isContentEditable) return true
    return Boolean(target.closest('input, textarea, select, [contenteditable=""], [contenteditable="true"]'))
}

function onWindowKeydown(event: KeyboardEvent) {
    if (view.value !== 'ready') return
    if (event.repeat || event.metaKey || event.ctrlKey || event.altKey) return
    if (isEditableElement(event.target) || isEditableElement(document.activeElement)) return
    if (document.querySelector('dialog[open], [role="dialog"][aria-modal="true"]')) return

    const key = event.key.toLowerCase()
    if (key === 'f') {
        event.preventDefault()
        void toggleFullscreen()
        return
    }
    if (key === 'm' && (isConsole.value || canvasRole.value === 'main' || canvasRole.value === 'stage')) {
        event.preventDefault()
        toggleAudio()
    }
}

onMounted(() => {
    document.addEventListener('fullscreenchange', onFullscreenChange)
    document.addEventListener('visibilitychange', onDocumentVisibilityChange)
    window.addEventListener('online', onWindowOnline)
    window.addEventListener('keydown', onWindowKeydown)
    if (!isConsole.value) {
        window.addEventListener('pointermove', onWindowPointerActivity)
        window.addEventListener('pointerdown', onWindowPointerActivity)
    }
    void bootstrap().catch((error) => {
        bootError.value = error instanceof Error ? error.message : '初始化失败'
        view.value = 'error'
    })
})

onUnmounted(() => {
    disposed = true
    bootSeq += 1
    teardownRealtime()
    stopTickLoop()
    closeAudio()
    if (noticeTimer !== null) window.clearTimeout(noticeTimer)
    if (floatHideTimer !== null) window.clearTimeout(floatHideTimer)
    clearJackpotNotice()
    clearCheerNotice()
    document.removeEventListener('fullscreenchange', onFullscreenChange)
    document.removeEventListener('visibilitychange', onDocumentVisibilityChange)
    window.removeEventListener('online', onWindowOnline)
    window.removeEventListener('keydown', onWindowKeydown)
    if (!isConsole.value) {
        window.removeEventListener('pointermove', onWindowPointerActivity)
        window.removeEventListener('pointerdown', onWindowPointerActivity)
    }
})
</script>

<style scoped>
.screen-page {
    color-scheme: dark;
    position: relative;
    width: 100dvw;
    height: 100dvh;
    overflow: hidden;
    background: #0b0907;
    color: #f3ede3;
    font-family: -apple-system, BlinkMacSystemFont, 'PingFang SC', 'Microsoft YaHei', sans-serif;
}

.screen-toast {
    position: fixed;
    top: 56px;
    left: 50%;
    transform: translateX(-50%);
    z-index: 200;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 9px 18px;
    border-radius: 999px;
    background: rgba(28, 25, 22, 0.96);
    border: 1px solid rgba(219, 185, 119, 0.4);
    box-shadow: 0 12px 32px rgba(0, 0, 0, 0.55);
    font-size: 13px;
    color: #f3ede3;
    pointer-events: none;
}

.screen-toast__dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: #dbb977;
}

.screen-toast.is-success .screen-toast__dot {
    background: #8fc294;
}

.screen-toast.is-error {
    border-color: rgba(240, 139, 125, 0.5);
}

.screen-toast.is-error .screen-toast__dot {
    background: #f08b7d;
}

.screen-gate {
    width: 100%;
    height: 100%;
    display: flex;
    align-items: center;
    justify-content: center;
    background: radial-gradient(circle at top left, #1d1813 0%, #12100e 42%, #12100e 100%);
    overflow-y: auto;
}

.screen-gate :deep(.gate) {
    min-height: 0;
    width: 100%;
}

.screen-state {
    width: 100%;
    height: 100%;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 14px;
    padding: 32px;
    text-align: center;
}

.screen-state__title {
    font-size: 20px;
    font-weight: 600;
}

.screen-state__desc {
    font-size: 14px;
    color: rgba(243, 237, 227, 0.65);
}

.screen-state__btn {
    padding: 10px 24px;
    border-radius: 999px;
    border: none;
    background: linear-gradient(135deg, #ead19d 0%, #c8a056 100%);
    color: #181410;
    font-weight: 600;
    cursor: pointer;
}

/* ---------------- 导播主控台 ---------------- */

.console-bar {
    height: 44px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 0 14px;
    background: #14110e;
    border-bottom: 1px solid rgba(243, 237, 227, 0.1);
}

.console-bar__left {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
}

.console-bar__title {
    margin: 0;
    font-size: clamp(13px, 1.15vw, 18px);
    font-weight: 600;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    max-width: 38vw;
}

.console-bar__brand {
    padding: 2px 8px;
    border-radius: 6px;
    background: rgba(219, 185, 119, 0.16);
    border: 1px solid rgba(219, 185, 119, 0.34);
    color: #ead19d;
    font-size: 11px;
    font-weight: 600;
    letter-spacing: 0.05em;
    flex-shrink: 0;
}

.console-bar__rehearsal {
    padding: 2px 9px;
    border-radius: 999px;
    background: rgba(240, 139, 125, 0.16);
    border: 1px solid rgba(240, 139, 125, 0.4);
    color: #f08b7d;
    font-size: 11px;
    font-weight: 600;
    white-space: nowrap;
}

.console-bar__right {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-shrink: 0;
}

.conn-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 3px 10px;
    border-radius: 999px;
    background: #1c1916;
    border: 1px solid rgba(243, 237, 227, 0.12);
    font-size: 11px;
    color: rgba(243, 237, 227, 0.76);
    white-space: nowrap;
}

.conn-pill__dot {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: #dbb977;
}

.conn-pill.is-ws .conn-pill__dot {
    background: #8fc294;
    box-shadow: 0 0 7px rgba(143, 194, 148, 0.7);
}

.conn-pill.is-http .conn-pill__dot {
    background: #e5b96c;
}

.conn-pill.is-wait .conn-pill__dot {
    background: rgba(243, 237, 227, 0.4);
}

.conn-pill.is-error {
    border-color: rgba(240, 139, 125, 0.42);
    color: #f08b7d;
}

.conn-pill.is-error .conn-pill__dot {
    background: #f08b7d;
    box-shadow: 0 0 7px rgba(240, 139, 125, 0.55);
}

.bar-stat {
    font-size: 11px;
    color: rgba(243, 237, 227, 0.62);
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
}

.bar-stat strong {
    color: #ead19d;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-weight: 600;
}

.bar-btn {
    height: 28px;
    padding: 0 11px;
    border-radius: 999px;
    background: #1c1916;
    border: 1px solid rgba(243, 237, 227, 0.14);
    color: rgba(243, 237, 227, 0.84);
    font-size: 11px;
    font-weight: 500;
    cursor: pointer;
    white-space: nowrap;
}

.bar-btn:hover {
    border-color: rgba(219, 185, 119, 0.45);
}

.bar-btn.is-on {
    background: rgba(219, 185, 119, 0.16);
    border-color: rgba(219, 185, 119, 0.5);
    color: #ead19d;
}

.bar-btn--ghost {
    color: rgba(243, 237, 227, 0.56);
}

.console-body {
    height: calc(100dvh - 44px);
    display: grid;
    grid-template-columns: minmax(0, 1fr) 380px;
    min-height: 0;
}

.console-stage {
    min-width: 0;
    min-height: 0;
    padding: 10px;
    background: #0b0907;
    box-sizing: border-box;
    overflow: hidden;
}

.console-stage > * {
    width: 100%;
    height: 100%;
}

/* ---------------- 纯净投屏 ---------------- */

.stage-full {
    position: relative;
    width: 100dvw;
    height: 100dvh;
    overflow: hidden;
}

.stage-full > :deep(.stage) {
    width: 100%;
    height: 100%;
}

.stage-float {
    position: fixed;
    top: 12px;
    right: 12px;
    z-index: 40;
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 5px 6px 5px 12px;
    border-radius: 999px;
    background: rgba(12, 10, 8, 0.62);
    border: 1px solid rgba(243, 237, 227, 0.16);
    opacity: 0;
    pointer-events: none;
    transition: opacity 0.25s ease;
}

.stage-float.is-visible,
.stage-float:hover,
.stage-float:focus-within {
    opacity: 1;
    pointer-events: auto;
}

.stage-float__conn {
    width: 9px;
    height: 9px;
    border-radius: 50%;
    background: rgba(243, 237, 227, 0.4);
}

.stage-float__conn.is-ws {
    background: #8fc294;
}

.stage-float__conn.is-http {
    background: #e5b96c;
}

.stage-float__conn.is-error {
    background: #f08b7d;
    box-shadow: 0 0 7px rgba(240, 139, 125, 0.55);
}

.stage-float__btn {
    height: 28px;
    padding: 0 12px;
    border-radius: 999px;
    background: rgba(28, 25, 22, 0.9);
    border: 1px solid rgba(219, 185, 119, 0.36);
    color: #ead19d;
    font-size: 11px;
    font-weight: 600;
    cursor: pointer;
    white-space: nowrap;
}

.stage-float__btn.is-on {
    background: rgba(219, 185, 119, 0.22);
    border-color: rgba(219, 185, 119, 0.65);
}

.stage-float__btn--warn {
    background: rgba(240, 139, 125, 0.18);
    border-color: rgba(240, 139, 125, 0.65);
    color: #ffd3cb;
}

@media (max-width: 1080px) {
    .console-body {
        grid-template-columns: minmax(0, 1fr) 340px;
    }

    .bar-stat {
        display: none;
    }
}

@media (max-width: 900px) {
    .screen-page.is-console {
        height: auto;
        min-height: 100dvh;
        overflow-y: auto;
        overflow-x: hidden;
    }

    .console-bar {
        height: auto;
        min-height: 44px;
        flex-wrap: wrap;
        padding: 8px 12px;
        gap: 8px;
    }

    .console-bar__left,
    .console-bar__right {
        flex-wrap: wrap;
        max-width: 100%;
    }

    .console-bar__title {
        max-width: 100%;
    }

    .console-body {
        height: auto;
        grid-template-columns: minmax(0, 1fr);
    }

    .console-stage {
        height: clamp(280px, 52vw, 440px);
    }
}

@media (prefers-reduced-motion: reduce) {
    .stage-float {
        transition: none;
    }
}
.program-rail { display:none; }
@media (min-width:1280px) {
    .console-body { grid-template-columns: 204px minmax(0, 1fr) 368px; }
    .program-rail { display:flex; flex-direction:column; gap:8px; background:#191613; padding:16px 12px; overflow:auto; }
    .program-rail h2 { color:#ebd7b4; margin:4px 10px 14px; font-size:16px; }
    .program-rail button { text-align:left; padding:16px 12px; color:#fffbf3; background:transparent; border:1px solid transparent; border-radius:12px; cursor:pointer; }
    .program-rail button:hover,.program-rail button.chosen { background:#332b21; border-color:#8e7451; }
    .program-rail small { display:block; color:#d8b884; margin-bottom:7px; }
}
</style>
