<template>
    <div class="soundpad">
        <!-- 8 位场控口令门禁 -->
        <div v-if="mode === 'locked'" class="gate">
            <div class="gate__panel">
                <NuxtLink to="/" class="gate__back">← 返回官网</NuxtLink>
                <div class="gate__eyebrow">DIRECTOR SOUNDPAD</div>
                <div class="gate__title">输入 8 位场控口令</div>
                <input
                    v-model="gateInput"
                    class="gate__input"
                    type="text"
                    maxlength="8"
                    autocomplete="off"
                    autocapitalize="off"
                    spellcheck="false"
                    placeholder="请输入 8 位数字/字母口令（区分大小写）"
                    @keyup.enter="unlock"
                />
                <button class="gate__btn" :disabled="unlocking" @click="unlock">
                    {{ unlocking ? '解锁中' : '解锁音控台' }}
                </button>
                <div v-if="loadError" class="gate__error" :class="{ 'is-locked': lockedError }">
                    <div class="gate__error-title">{{ loadError }}</div>
                    <div v-if="lockedError" class="gate__error-tip">
                        请稍后再试，或联系现场管家 / 督导重新生成新口令
                    </div>
                </div>
                <div class="gate__hint">免微信登录 · 酒店电脑浏览器直接接入调音台</div>
            </div>
        </div>

        <div v-else-if="loading" class="state">
            <div class="state__title">正在接入现场…</div>
        </div>

        <div v-else-if="!snapshot" class="state">
            <div class="state__title">音控台暂时打不开</div>
            <div class="state__desc">{{ loadError }}</div>
            <button class="gate__btn" @click="backToGate">重新输入场控码</button>
        </div>

        <template v-else>
            <!-- 顶栏 -->
            <header class="head">
                <div class="head__main">
                    <div class="head__eyebrow">DIRECTOR SOUNDPAD · WEB</div>
                    <div class="head__title">{{ coupleNames }}</div>
                    <div class="head__meta">
                        <span v-if="serviceDate">{{ serviceDate }}</span>
                        <span v-if="serviceVenue" class="head__venue">{{ serviceVenue }}</span>
                    </div>
                </div>
                <div class="head__side">
                    <div class="head__live">
                        <span class="head__dot" :class="{ 'is-on': isPlaying }" />
                        <span class="head__live-text">
                            LIVE {{ activeSceneNo ? 'NO.' + padNo(activeSceneNo) : '待起播' }}
                        </span>
                    </div>
                    <button class="head__lock" @click="backToGate">切换场控码</button>
                </div>
            </header>

            <!-- 零延迟内存预载 -->
            <section class="offline">
                <div class="offline__info">
                    <span class="offline__dot" :class="{ 'is-ready': cachedCount >= totalTracks && totalTracks > 0 }" />
                    <span class="offline__label">本地内存</span>
                    <span class="offline__count">{{ cachedCount }}</span>
                    <span class="offline__total">/ {{ totalTracks }} 首</span>
                    <span v-if="preloading" class="offline__current">{{ preloadTitle }}</span>
                </div>
                <div class="offline__progress" v-if="preloading">
                    <div class="offline__bar">
                        <div class="offline__fill" :style="{ width: preloadPercent + '%' }" />
                    </div>
                    <span class="offline__percent">{{ preloadPercent }}%</span>
                </div>
                <button class="offline__btn" :disabled="preloading || !totalTracks" @click="preloadAll">
                    一键预载全部音轨到本地内存
                </button>
            </section>

            <div class="grid">
                <!-- 左：Cue 大热区 + 推子 -->
                <main class="stage">
                    <div class="stage__head">
                        <span class="stage__title">环节 Cue 垫片</span>
                        <span class="stage__now">{{ currentScene ? currentScene.title || '未命名环节' : '未选中环节' }}</span>
                    </div>

                    <div class="cues">
                        <button
                            v-for="scene in scenes"
                            :key="scene.scene_no"
                            class="cue"
                            :class="{
                                'is-active': scene.scene_no === activeSceneNo,
                                'is-next': scene.scene_no === nextSceneNo
                            }"
                            @click="playScene(scene)"
                        >
                            <span class="cue__no">{{ padNo(scene.scene_no) }}</span>
                            <span class="cue__title">{{ scene.title || '未命名环节' }}</span>
                            <span class="cue__label">{{ scene.cue_button_label || '下一环节' }}</span>
                            <span class="cue__track">{{ scene.track_title || '无音轨' }}</span>
                        </button>
                        <div v-if="!scenes.length" class="cues__empty">仪式流程尚未编排</div>
                    </div>

                    <div class="mixer">
                        <div class="mixer__top">
                            <button class="mixer__play" @click="togglePlay">
                                {{ isPlaying ? '暂停' : '播放' }}
                            </button>
                            <div class="mixer__now">
                                <div class="mixer__now-title">
                                    {{ currentScene?.track_title || '暂无音轨' }}
                                    <span class="mixer__clock">{{ clockText }}</span>
                                </div>
                                <div class="mixer__bar">
                                    <div class="mixer__bar-fill" :style="{ width: progressPercent + '%' }" />
                                </div>
                            </div>
                            <div class="mixer__volume">
                                <span class="mixer__volume-num">{{ volumePercent }}%</span>
                                <span class="mixer__volume-label">音量</span>
                            </div>
                        </div>

                        <div class="mixer__actions">
                            <button class="pad-btn" @click="padMix">
                                <span class="pad-btn__key">D</span>
                                <span class="pad-btn__text">压垫乐 28%</span>
                                <span class="pad-btn__hint">1.5s</span>
                            </button>
                            <button class="pad-btn pad-btn--climax" @click="pushClimax">
                                <span class="pad-btn__key">U</span>
                                <span class="pad-btn__text">推高潮 100%</span>
                                <span class="pad-btn__hint">0.8s</span>
                            </button>
                            <button class="pad-btn pad-btn--fade" @click="fadeOutNext">
                                <span class="pad-btn__key">F</span>
                                <span class="pad-btn__text">淡出切下一环</span>
                                <span class="pad-btn__hint">3s</span>
                            </button>
                            <button class="pad-btn pad-btn--ghost" @click="moveNext">
                                <span class="pad-btn__key">→</span>
                                <span class="pad-btn__text">下一环节游标</span>
                                <span class="pad-btn__hint">同步催场</span>
                            </button>
                        </div>

                        <div class="mixer__keys">
                            Space 播放/暂停 · D 压垫乐 · U 推高潮 · F 淡出切下一环 · → 下一环节
                        </div>
                    </div>
                </main>

                <!-- 右：预警条 + 道具核销 -->
                <aside class="side">
                    <div class="alertbar" :class="{ 'is-live': Boolean(nextScene) }">
                        <div class="alertbar__head">
                            <span class="alertbar__title">下一环预警</span>
                            <span class="alertbar__scene">{{ nextScene?.title || '已到最后一环' }}</span>
                        </div>
                        <div v-if="nextScene" class="alertbar__chips">
                            <span v-if="nextCue.standby_tip" class="alertbar__chip alertbar__chip--standby">
                                催场 · {{ nextCue.standby_tip }}
                            </span>
                            <span v-if="nextCue.light_tip" class="alertbar__chip alertbar__chip--light">
                                追光 · {{ nextCue.light_tip }}
                            </span>
                            <span v-if="nextCue.mic_tip" class="alertbar__chip alertbar__chip--mic">
                                麦位 · {{ nextCue.mic_tip }}
                            </span>
                            <span
                                v-for="tag in nextCue.prop_tags"
                                :key="tag"
                                class="alertbar__chip alertbar__chip--prop"
                            >
                                道具 · {{ tag }}
                            </span>
                        </div>
                        <div v-else class="alertbar__empty">全场环节已走完，准备收尾</div>
                    </div>

                    <div class="props">
                        <div class="props__head">
                            <span class="props__title">贵重道具交接</span>
                            <span class="props__summary">
                                已收 {{ receivedCount }} · 已还 {{ returnedCount }}
                            </span>
                        </div>
                        <div v-if="!criticalProps.length" class="props__empty">本场暂无贵重道具</div>
                        <div v-for="item in criticalProps" :key="item.id" class="prop" :class="`is-${item.handover_status}`">
                            <div class="prop__head">
                                <span class="prop__name">{{ item.item_name }}</span>
                                <span class="prop__qty">{{ item.quantity_text }}</span>
                                <span class="prop__status">{{ handoverLabel(item.handover_status) }}</span>
                            </div>
                            <div class="prop__keeper">
                                保管人：{{ item.keeper_name || '未登记' }}
                                <span v-if="item.received_at" class="prop__time">点收 {{ formatStamp(item.received_at) }}</span>
                                <span v-if="item.returned_at" class="prop__time">归还 {{ formatStamp(item.returned_at) }}</span>
                            </div>
                            <div class="prop__actions">
                                <button
                                    class="prop__btn"
                                    :disabled="item.handover_status !== 'with_keeper'"
                                    @click="receiveProp(item)"
                                >
                                    督导点收
                                </button>
                                <input
                                    v-model="returnNames[item.id]"
                                    class="prop__input"
                                    placeholder="签收人姓名"
                                    :disabled="item.handover_status !== 'director_received'"
                                />
                                <button
                                    class="prop__btn prop__btn--return"
                                    :disabled="item.handover_status !== 'director_received'"
                                    @click="returnProp(item)"
                                >
                                    确认归还
                                </button>
                            </div>
                        </div>
                    </div>
                </aside>
            </div>
        </template>
    </div>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'

import type {
    WeddingDirectorCue,
    WeddingMaterialPropDto,
    WeddingPropHandoverStatus
} from '@shared/contracts'

import { getApiPrefix, getApiUrl } from '~/utils/env'

definePageMeta({ layout: 'blank' })
useHead({ title: '现场督导 Web 音控台' })

interface PadScene {
    scene_no: number
    title: string
    action_prompt: string
    cue_sec: number
    cue_button_label: string
    mood_image_url: string
    mc_design: string
    director_cue: WeddingDirectorCue
    act_code: string
    act_title: string
    track_id: number
    track_title: string
    audio_url: string
    start_sec: number
}

type PadProp = WeddingMaterialPropDto

interface PadSnapshot {
    workspace: {
        groom_name: string
        bride_name: string
        pad_console_code: string
        pad_console_expire_at: number
    }
    order: {
        order_sn: string
        service_date: string
        service_address: string
        order_status_text: string
    }
    program: { current_live_scene_no?: number } | null
    scenes_flat: PadScene[]
    offline_audio_manifest: Array<{ track_id: number; track_title: string; audio_url: string }>
    materials: { lists: PadProp[]; summary: Record<string, number> }
    pad_console: { code: string; expire_at: number; is_active: boolean }
}

interface ApiEnvelope<T> {
    code: number
    data: T
    msg: string
}

const HANDOVER_LABEL: Record<string, string> = {
    with_keeper: '保管人处',
    director_received: '督导已点收',
    returned: '已归还'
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

const blobMap = ref<Record<string, string>>({})
const preloading = ref(false)
const preloadDone = ref(0)
const preloadTotal = ref(0)
const preloadTitle = ref('')

const audio = ref<HTMLAudioElement | null>(null)
const isPlaying = ref(false)
const activeSceneNo = ref(0)
const volumePercent = ref(28)
const currentSec = ref(0)
const durationSec = ref(0)
const audioSource = ref('')

const returnNames = ref<Record<number, string>>({})

let pendingSeekSec: number | null = null
let rampTimer: number | null = null

const scenes = computed<PadScene[]>(() => snapshot.value?.scenes_flat || [])
const criticalProps = computed<PadProp[]>(() =>
    (snapshot.value?.materials?.lists || []).filter((item) => item.is_critical_prop === 1)
)

const coupleNames = computed(() => {
    const workspace = snapshot.value?.workspace
    if (!workspace) return ''
    return [workspace.groom_name, workspace.bride_name].filter(Boolean).join(' & ') || snapshot.value?.order.order_sn || ''
})
const serviceDate = computed(() => snapshot.value?.order?.service_date || '')
const serviceVenue = computed(() => snapshot.value?.order?.service_address || '')

const currentScene = computed(
    () => scenes.value.find((scene) => scene.scene_no === activeSceneNo.value) || null
)
const nextScene = computed(
    () => scenes.value.find((scene) => scene.scene_no > activeSceneNo.value) || null
)
const nextSceneNo = computed(() => nextScene.value?.scene_no || 0)
const nextCue = computed<WeddingDirectorCue>(() => nextScene.value?.director_cue || {})

const totalTracks = computed(() => snapshot.value?.offline_audio_manifest?.length || 0)
const cachedCount = computed(() => Object.keys(blobMap.value).length)
const preloadPercent = computed(() =>
    preloadTotal.value ? Math.round((preloadDone.value / preloadTotal.value) * 100) : 0
)

const receivedCount = computed(
    () => criticalProps.value.filter((item) => item.handover_status === 'director_received').length
)
const returnedCount = computed(
    () => criticalProps.value.filter((item) => item.handover_status === 'returned').length
)

const progressPercent = computed(() =>
    durationSec.value ? Math.min(100, (currentSec.value / durationSec.value) * 100) : 0
)
const clockText = computed(
    () => `${formatClock(currentSec.value)} / ${formatClock(durationSec.value)}`
)

function padNo(value: number) {
    return String(value || 0).padStart(2, '0')
}

function formatClock(value: number) {
    if (!Number.isFinite(value) || value <= 0) return '00:00'
    const total = Math.floor(value)
    const minutes = Math.floor(total / 60)
    const seconds = total % 60
    return `${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`
}

function formatStamp(timestamp: number) {
    if (!timestamp) return ''
    return new Date(timestamp * 1000).toLocaleTimeString('zh-CN', { hour12: false })
}

function handoverLabel(status: WeddingPropHandoverStatus) {
    return HANDOVER_LABEL[status] || status
}

async function padRequest<T>(action: string, payload: Record<string, unknown>): Promise<T> {
    const response = await fetch(`${API_BASE}/${action}`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
    })
    const result = (await response.json()) as ApiEnvelope<T>
    if (result.code !== 1) {
        throw new Error(result.msg || '请求失败')
    }
    return result.data
}

// ---------------- 门禁 ----------------

async function unlock() {
    const code = gateInput.value.trim() || padCode.value
    if (!/^[A-Za-z0-9]{8}$/.test(code)) {
        loadError.value = '请输入 8 位数字/字母场控口令（区分大小写）'
        return
    }
    padCode.value = code
    unlocking.value = true
    loadError.value = ''
    try {
        const result = await padRequest<PadSnapshot>('padSnapshot', { pad_code: code })
        snapshot.value = result
        const live = Number(result.program?.current_live_scene_no) || 0
        const first = result.scenes_flat?.[0]?.scene_no || 0
        activeSceneNo.value = live > 0 ? live : first
        mode.value = 'ready'
        initAudio()
    } catch (error) {
        loadError.value = error instanceof Error ? error.message : '场控口令无效或已过期'
        mode.value = 'locked'
    } finally {
        unlocking.value = false
    }
}

function backToGate() {
    pauseAudio()
    mode.value = 'locked'
    snapshot.value = null
    gateInput.value = padCode.value
}

// ---------------- 播放器 ----------------

function initAudio() {
    if (audio.value) return
    const element = new Audio()
    element.preload = 'auto'
    element.volume = 0.28
    element.addEventListener('loadedmetadata', () => {
        durationSec.value = element.duration || 0
        if (pendingSeekSec !== null) {
            element.currentTime = pendingSeekSec
            pendingSeekSec = null
        }
    })
    element.addEventListener('timeupdate', () => {
        currentSec.value = element.currentTime || 0
        if (element.duration) durationSec.value = element.duration
    })
    element.addEventListener('play', () => {
        isPlaying.value = true
    })
    element.addEventListener('pause', () => {
        isPlaying.value = false
    })
    audio.value = element
}

function pauseAudio() {
    audio.value?.pause()
}

function promoteAudioToElement(): HTMLAudioElement | null {
    initAudio()
    return audio.value
}

async function playScene(scene: PadScene) {
    activeSceneNo.value = scene.scene_no
    reportAdvance(scene.scene_no)
    if (!scene.audio_url) return

    const element = promoteAudioToElement()
    if (!element) return
    const source = blobMap.value[scene.audio_url] || scene.audio_url
    if (audioSource.value !== scene.audio_url) {
        audioSource.value = scene.audio_url
        pendingSeekSec = scene.cue_sec || scene.start_sec || 0
        element.src = source
    } else if (pendingSeekSec === null) {
        element.currentTime = scene.cue_sec || 0
    }
    if (element.volume <= 0.01) {
        element.volume = 0.28
        volumePercent.value = 28
    }
    try {
        await element.play()
    } catch {
        // 浏览器自动播放限制或断网：不阻断现场操作
    }
}

async function togglePlay() {
    const element = promoteAudioToElement()
    if (!element) return
    if (isPlaying.value) {
        element.pause()
        return
    }
    if (!audioSource.value && currentScene.value) {
        await playScene(currentScene.value)
        return
    }
    try {
        await element.play()
    } catch {
        // 忽略自动播放限制
    }
}

function reportAdvance(sceneNo: number) {
    if (!padCode.value) return
    void padRequest('padAdvanceScene', { pad_code: padCode.value, scene_no: sceneNo }).catch(() => {
        // 断网不阻断播放
    })
}

function rampVolume(target: number, seconds: number, done?: () => void) {
    const element = audio.value
    if (!element) {
        if (done) done()
        return
    }
    if (rampTimer !== null) {
        window.clearInterval(rampTimer)
        rampTimer = null
    }
    const start = element.volume
    const startedAt = performance.now()
    rampTimer = window.setInterval(() => {
        const elapsed = (performance.now() - startedAt) / 1000
        const progress = Math.min(1, elapsed / seconds)
        const eased = (1 - Math.cos(Math.PI * progress)) / 2
        const volume = start + (target - start) * eased
        element.volume = Math.min(1, Math.max(0, volume))
        volumePercent.value = Math.round(element.volume * 100)
        if (progress >= 1) {
            if (rampTimer !== null) window.clearInterval(rampTimer)
            rampTimer = null
            done?.()
        }
    }, 50)
}

function padMix() {
    rampVolume(0.28, 1.5)
}

function pushClimax() {
    rampVolume(1, 0.8)
}

function fadeOutNext() {
    const element = audio.value
    if (!element) return
    rampVolume(0, 3, () => {
        element.pause()
        element.volume = 0.28
        volumePercent.value = 28
        moveNext()
    })
}

function moveNext() {
    if (!nextScene.value) return
    activeSceneNo.value = nextScene.value.scene_no
    reportAdvance(nextScene.value.scene_no)
}

// ---------------- 零延迟内存预载 ----------------

async function preloadAll() {
    const manifest = snapshot.value?.offline_audio_manifest || []
    preloadTotal.value = manifest.length
    preloadDone.value = Object.keys(blobMap.value).filter((url) =>
        manifest.some((item) => item.audio_url === url)
    ).length
    preloading.value = true
    try {
        for (const item of manifest) {
            if (!item.audio_url || blobMap.value[item.audio_url]) continue
            preloadTitle.value = item.track_title || item.audio_url
            try {
                const response = await fetch(item.audio_url)
                const blob = await response.blob()
                blobMap.value[item.audio_url] = URL.createObjectURL(blob)
            } catch {
                // 单首失败不影响其余音轨
            }
            preloadDone.value += 1
        }
    } finally {
        preloading.value = false
        preloadTitle.value = ''
    }
}

// ---------------- 道具交接 ----------------

async function receiveProp(item: PadProp) {
    await updateProp(item, 'receive')
}

async function returnProp(item: PadProp) {
    const name = (returnNames.value[item.id] || '').trim()
    if (!name) {
        window.alert('请填写道具签收人姓名')
        return
    }
    await updateProp(item, 'return', name)
}

async function updateProp(item: PadProp, action: 'receive' | 'return', returnedToName = '') {
    if (!snapshot.value) return
    try {
        const result = await padRequest<{ item: PadProp; materials: { lists: PadProp[] } }>(
            'padUpdateProp',
            {
                pad_code: padCode.value,
                prop_id: item.id,
                action,
                returned_to_name: returnedToName
            }
        )
        snapshot.value.materials.lists = result.materials?.lists || snapshot.value.materials.lists
        if (action === 'return') {
            returnNames.value[item.id] = ''
        }
    } catch (error) {
        window.alert(error instanceof Error ? error.message : '道具状态更新失败')
    }
}

// ---------------- 快捷键 ----------------

function isTypingTarget(target: EventTarget | null) {
    const element = target as HTMLElement | null
    if (!element) return false
    const tag = element.tagName
    return tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || element.isContentEditable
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
        case 'KeyF':
            event.preventDefault()
            fadeOutNext()
            break
        case 'ArrowRight':
            event.preventDefault()
            moveNext()
            break
        default:
            break
    }
}

onMounted(() => {
    window.addEventListener('keydown', handleKeydown)
    const queryCode = Array.isArray(route.query.code) ? route.query.code[0] : route.query.code
    const code = String(queryCode || '').trim()
    if (/^[A-Za-z0-9]{8}$/.test(code)) {
        gateInput.value = code
        void unlock()
    }
})

onUnmounted(() => {
    window.removeEventListener('keydown', handleKeydown)
    if (rampTimer !== null) {
        window.clearInterval(rampTimer)
        rampTimer = null
    }
    const element = audio.value
    if (element) {
        element.pause()
        element.removeAttribute('src')
        audio.value = null
    }
    Object.values(blobMap.value).forEach((url) => URL.revokeObjectURL(url))
    blobMap.value = {}
})
</script>

<style scoped>
.soundpad {
    position: fixed;
    inset: 0;
    z-index: 3000;
    display: flex;
    flex-direction: column;
    gap: 14px;
    padding: 20px 22px 26px;
    overflow: auto;
    font-family: 'PingFang SC', 'Microsoft YaHei', system-ui, sans-serif;
    color: #f5ead3;
    color-scheme: only dark;
    background: #0b0c10;
}

/* ---------------- 门禁 ---------------- */
.gate {
    display: flex;
    flex: 1;
    align-items: center;
    justify-content: center;
}

.gate__panel {
    display: flex;
    flex-direction: column;
    gap: 14px;
    width: 100%;
    max-width: 380px;
    padding: 36px 32px;
    text-align: center;
    background: #12141a;
    border: 1px solid rgba(214, 178, 110, 0.22);
    border-radius: 16px;
}

.gate__back {
    align-self: flex-start;
    font-size: 12px;
    color: rgba(245, 234, 211, 0.44);
    text-decoration: none;
    transition: color 0.15s ease;
}

.gate__back:hover {
    color: #d6b26e;
}

.gate__eyebrow {
    font-size: 11px;
    letter-spacing: 0.32em;
    color: rgba(214, 178, 110, 0.62);
}

.gate__title {
    font-size: 20px;
    font-weight: 600;
    color: #f5ead3;
}

.gate__input {
    width: 100%;
    padding: 14px 0;
    font-family: 'SFMono-Regular', 'JetBrains Mono', Consolas, 'Courier New', monospace;
    font-size: 28px;
    font-weight: 700;
    letter-spacing: 0.18em;
    text-align: center;
    color: #d6b26e;
    background: #0b0c10;
    border: 1px solid rgba(214, 178, 110, 0.3);
    border-radius: 10px;
    outline: none;
}

.gate__input::placeholder {
    font-family: 'PingFang SC', 'Microsoft YaHei', system-ui, sans-serif;
    font-size: 13px;
    font-weight: 400;
    letter-spacing: 0.02em;
    color: rgba(214, 178, 110, 0.24);
}

.gate__input:focus {
    border-color: #d6b26e;
}

.gate__btn {
    padding: 12px 18px;
    font-size: 14px;
    font-weight: 600;
    color: #0b0c10;
    cursor: pointer;
    background: #d6b26e;
    border: none;
    border-radius: 10px;
}

.gate__btn:disabled {
    cursor: default;
    opacity: 0.6;
}

.gate__error {
    font-size: 13px;
    line-height: 1.5;
    color: #f59e0b;
}

.gate__error.is-locked {
    padding: 10px 12px;
    color: #fecaca;
    text-align: left;
    background: rgba(220, 38, 38, 0.14);
    border: 1px solid rgba(248, 113, 113, 0.48);
    border-radius: 10px;
}

.gate__error-title {
    font-weight: 600;
}

.gate__error-tip {
    margin-top: 4px;
    font-size: 12px;
    color: rgba(254, 202, 202, 0.8);
}

.gate__hint {
    font-size: 11px;
    color: rgba(245, 234, 211, 0.36);
}

.state {
    display: flex;
    flex: 1;
    flex-direction: column;
    gap: 10px;
    align-items: center;
    justify-content: center;
}

.state__title {
    font-size: 18px;
    font-weight: 600;
}

.state__desc {
    font-size: 13px;
    color: rgba(245, 234, 211, 0.56);
}

/* ---------------- 顶栏 ---------------- */
.head {
    display: flex;
    flex: none;
    flex-wrap: wrap;
    gap: 12px;
    align-items: flex-end;
    justify-content: space-between;
    padding-bottom: 12px;
    border-bottom: 1px solid rgba(214, 178, 110, 0.16);
}

.head__eyebrow {
    font-size: 10px;
    letter-spacing: 0.3em;
    color: rgba(214, 178, 110, 0.56);
}

.head__title {
    margin-top: 4px;
    font-size: 22px;
    font-weight: 700;
    letter-spacing: 0.02em;
    color: #f5ead3;
}

.head__meta {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-top: 4px;
    font-size: 12px;
    color: rgba(245, 234, 211, 0.5);
}

.head__venue {
    max-width: 420px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.head__side {
    display: flex;
    gap: 14px;
    align-items: center;
}

.head__live {
    display: flex;
    gap: 8px;
    align-items: center;
    padding: 6px 12px;
    background: rgba(52, 211, 153, 0.08);
    border: 1px solid rgba(52, 211, 153, 0.24);
    border-radius: 999px;
}

.head__dot {
    width: 8px;
    height: 8px;
    background: rgba(245, 234, 211, 0.24);
    border-radius: 50%;
}

.head__dot.is-on {
    background: #34d399;
    box-shadow: 0 0 10px rgba(52, 211, 153, 0.8);
}

.head__live-text {
    font-size: 12px;
    font-weight: 600;
    letter-spacing: 0.08em;
    color: #34d399;
}

.head__lock {
    padding: 6px 12px;
    font-size: 12px;
    color: rgba(245, 234, 211, 0.6);
    cursor: pointer;
    background: transparent;
    border: 1px solid rgba(245, 234, 211, 0.16);
    border-radius: 999px;
}

/* ---------------- 内存预载 ---------------- */
.offline {
    display: flex;
    flex: none;
    flex-wrap: wrap;
    gap: 12px;
    align-items: center;
    padding: 10px 14px;
    background: #12141a;
    border: 1px solid rgba(214, 178, 110, 0.14);
    border-radius: 12px;
}

.offline__info {
    display: flex;
    gap: 8px;
    align-items: baseline;
    font-size: 12px;
    color: rgba(245, 234, 211, 0.52);
}

.offline__dot {
    width: 8px;
    height: 8px;
    background: rgba(245, 195, 67, 0.4);
    border-radius: 50%;
}

.offline__dot.is-ready {
    background: #34d399;
    box-shadow: 0 0 8px rgba(52, 211, 153, 0.7);
}

.offline__count {
    font-size: 16px;
    font-weight: 700;
    color: #d6b26e;
}

.offline__current {
    max-width: 220px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.offline__progress {
    display: flex;
    flex: 1;
    gap: 10px;
    align-items: center;
    min-width: 180px;
}

.offline__bar {
    flex: 1;
    height: 6px;
    overflow: hidden;
    background: rgba(214, 178, 110, 0.14);
    border-radius: 999px;
}

.offline__fill {
    height: 100%;
    background: #d6b26e;
    border-radius: 999px;
    transition: width 0.2s linear;
}

.offline__percent {
    font-size: 12px;
    color: #d6b26e;
}

.offline__btn {
    padding: 8px 14px;
    font-size: 12px;
    font-weight: 600;
    color: #0b0c10;
    cursor: pointer;
    background: #d6b26e;
    border: none;
    border-radius: 8px;
}

.offline__btn:disabled {
    cursor: default;
    opacity: 0.5;
}

/* ---------------- 布局 ---------------- */
.grid {
    display: grid;
    flex: 1;
    grid-template-columns: minmax(0, 1fr) 380px;
    gap: 16px;
    align-items: start;
}

.stage {
    display: flex;
    flex-direction: column;
    min-height: 0;
}

.stage__head {
    display: flex;
    gap: 12px;
    align-items: baseline;
    justify-content: space-between;
    margin-bottom: 10px;
}

.stage__title {
    font-size: 13px;
    font-weight: 600;
    letter-spacing: 0.08em;
    color: rgba(245, 234, 211, 0.7);
}

.stage__now {
    font-size: 12px;
    color: #d6b26e;
}

.cues {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(170px, 1fr));
    gap: 10px;
}

.cue {
    display: flex;
    flex-direction: column;
    gap: 4px;
    align-items: flex-start;
    min-height: 96px;
    padding: 12px;
    text-align: left;
    cursor: pointer;
    background: #12141a;
    border: 1px solid rgba(245, 234, 211, 0.1);
    border-radius: 12px;
    transition: border-color 0.15s ease, background 0.15s ease, transform 0.08s ease;
}

.cue:hover {
    border-color: rgba(214, 178, 110, 0.5);
    transform: translateY(-1px);
}

.cue.is-next {
    border-color: rgba(245, 158, 11, 0.7);
    box-shadow: 0 0 0 1px rgba(245, 158, 11, 0.2) inset;
}

.cue.is-active {
    background: rgba(214, 178, 110, 0.14);
    border-color: #d6b26e;
}

.cue__no {
    font-size: 11px;
    font-weight: 700;
    color: rgba(214, 178, 110, 0.72);
}

.cue__title {
    font-size: 15px;
    font-weight: 600;
    line-height: 1.3;
    color: #f5ead3;
}

.cue__label {
    padding: 2px 8px;
    font-size: 11px;
    color: #0b0c10;
    background: rgba(214, 178, 110, 0.85);
    border-radius: 999px;
}

.cue__track {
    width: 100%;
    overflow: hidden;
    font-size: 11px;
    color: rgba(245, 234, 211, 0.44);
    text-overflow: ellipsis;
    white-space: nowrap;
}

.cues__empty {
    grid-column: 1 / -1;
    padding: 26px;
    font-size: 13px;
    color: rgba(245, 234, 211, 0.4);
    text-align: center;
    background: #12141a;
    border: 1px dashed rgba(245, 234, 211, 0.14);
    border-radius: 12px;
}

/* ---------------- 推子 ---------------- */
.mixer {
    position: sticky;
    bottom: 0;
    display: flex;
    flex-direction: column;
    gap: 12px;
    padding: 14px;
    margin-top: 14px;
    background: #0f1116;
    border: 1px solid rgba(214, 178, 110, 0.2);
    border-radius: 14px;
    box-shadow: 0 -10px 30px rgba(0, 0, 0, 0.35);
}

.mixer__top {
    display: flex;
    gap: 14px;
    align-items: center;
}

.mixer__play {
    flex: none;
    width: 64px;
    height: 44px;
    font-size: 13px;
    font-weight: 700;
    color: #0b0c10;
    cursor: pointer;
    background: #34d399;
    border: none;
    border-radius: 10px;
}

.mixer__now {
    flex: 1;
    min-width: 0;
}

.mixer__now-title {
    display: flex;
    gap: 10px;
    align-items: baseline;
    justify-content: space-between;
    margin-bottom: 6px;
    overflow: hidden;
    font-size: 13px;
    font-weight: 600;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.mixer__clock {
    font-size: 11px;
    font-weight: 400;
    color: rgba(245, 234, 211, 0.44);
}

.mixer__bar {
    height: 5px;
    overflow: hidden;
    background: rgba(245, 234, 211, 0.1);
    border-radius: 999px;
}

.mixer__bar-fill {
    height: 100%;
    background: #d6b26e;
    border-radius: 999px;
}

.mixer__volume {
    display: flex;
    flex: none;
    flex-direction: column;
    align-items: flex-end;
}

.mixer__volume-num {
    font-size: 22px;
    font-weight: 700;
    color: #d6b26e;
}

.mixer__volume-label {
    font-size: 10px;
    color: rgba(245, 234, 211, 0.4);
}

.mixer__actions {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 10px;
}

.pad-btn {
    display: flex;
    flex-direction: column;
    gap: 3px;
    padding: 12px;
    text-align: left;
    cursor: pointer;
    background: #161922;
    border: 1px solid rgba(245, 234, 211, 0.12);
    border-radius: 10px;
}

.pad-btn__key {
    font-size: 11px;
    font-weight: 700;
    color: rgba(214, 178, 110, 0.66);
}

.pad-btn__text {
    font-size: 14px;
    font-weight: 600;
    color: #f5ead3;
}

.pad-btn__hint {
    font-size: 10px;
    color: rgba(245, 234, 211, 0.4);
}

.pad-btn--climax {
    border-color: rgba(245, 158, 11, 0.4);
}

.pad-btn--fade {
    border-color: rgba(214, 178, 110, 0.34);
}

.pad-btn--ghost {
    background: transparent;
}

.mixer__keys {
    font-size: 11px;
    color: rgba(245, 234, 211, 0.32);
}

/* ---------------- 右栏 ---------------- */
.side {
    display: flex;
    flex-direction: column;
    gap: 14px;
    min-width: 0;
}

.alertbar {
    padding: 14px;
    background: rgba(245, 158, 11, 0.06);
    border: 1px solid rgba(245, 158, 11, 0.32);
    border-radius: 14px;
}

.alertbar.is-live {
    animation: alertPulse 1.8s ease-in-out infinite;
}

@keyframes alertPulse {
    0%,
    100% {
        box-shadow: 0 0 0 0 rgba(245, 158, 11, 0);
    }

    50% {
        box-shadow: 0 0 0 3px rgba(245, 158, 11, 0.22);
    }
}

.alertbar__head {
    display: flex;
    gap: 10px;
    align-items: baseline;
    justify-content: space-between;
    margin-bottom: 10px;
}

.alertbar__title {
    font-size: 12px;
    font-weight: 700;
    letter-spacing: 0.12em;
    color: #f59e0b;
}

.alertbar__scene {
    font-size: 13px;
    font-weight: 600;
    color: #f5ead3;
}

.alertbar__chips {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}

.alertbar__chip {
    padding: 5px 10px;
    font-size: 12px;
    line-height: 1.4;
    border-radius: 999px;
}

.alertbar__chip--standby {
    color: #f5ead3;
    background: rgba(214, 178, 110, 0.16);
}

.alertbar__chip--light {
    color: #f59e0b;
    background: rgba(245, 158, 11, 0.14);
}

.alertbar__chip--mic {
    color: #34d399;
    background: rgba(52, 211, 153, 0.12);
}

.alertbar__chip--prop {
    color: #d6b26e;
    background: rgba(214, 178, 110, 0.12);
}

.alertbar__empty {
    font-size: 12px;
    color: rgba(245, 234, 211, 0.4);
}

.props {
    display: flex;
    flex-direction: column;
    gap: 10px;
    padding: 14px;
    background: #12141a;
    border: 1px solid rgba(214, 178, 110, 0.16);
    border-radius: 14px;
}

.props__head {
    display: flex;
    gap: 10px;
    align-items: baseline;
    justify-content: space-between;
}

.props__title {
    font-size: 13px;
    font-weight: 700;
    color: #f5ead3;
}

.props__summary {
    font-size: 11px;
    color: rgba(245, 234, 211, 0.44);
}

.props__empty {
    padding: 12px;
    font-size: 12px;
    color: rgba(245, 234, 211, 0.36);
    text-align: center;
}

.prop {
    display: flex;
    flex-direction: column;
    gap: 6px;
    padding: 10px;
    background: #0f1116;
    border: 1px solid rgba(245, 234, 211, 0.08);
    border-left: 3px solid rgba(214, 178, 110, 0.5);
    border-radius: 10px;
}

.prop.is-director_received {
    border-left-color: #34d399;
}

.prop.is-returned {
    border-left-color: rgba(245, 234, 211, 0.24);
}

.prop__head {
    display: flex;
    gap: 8px;
    align-items: baseline;
}

.prop__name {
    flex: 1;
    overflow: hidden;
    font-size: 13px;
    font-weight: 600;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.prop__qty {
    font-size: 11px;
    color: rgba(245, 234, 211, 0.44);
}

.prop__status {
    font-size: 11px;
    color: #d6b26e;
}

.prop.is-director_received .prop__status {
    color: #34d399;
}

.prop__keeper {
    font-size: 11px;
    color: rgba(245, 234, 211, 0.44);
}

.prop__time {
    margin-left: 6px;
    color: rgba(214, 178, 110, 0.7);
}

.prop__actions {
    display: flex;
    gap: 6px;
    align-items: center;
}

.prop__btn {
    padding: 6px 10px;
    font-size: 11px;
    color: #0b0c10;
    cursor: pointer;
    background: #d6b26e;
    border: none;
    border-radius: 6px;
}

.prop__btn--return {
    background: #34d399;
}

.prop__btn:disabled {
    cursor: default;
    color: rgba(245, 234, 211, 0.3);
    background: rgba(245, 234, 211, 0.08);
}

.prop__input {
    flex: 1;
    min-width: 0;
    padding: 6px 8px;
    font-size: 11px;
    color: #f5ead3;
    background: #0b0c10;
    border: 1px solid rgba(245, 234, 211, 0.14);
    border-radius: 6px;
    outline: none;
}

.prop__input:focus {
    border-color: #d6b26e;
}

@media (max-width: 1180px) {
    .grid {
        grid-template-columns: 1fr;
    }

    .mixer {
        position: static;
    }
}
</style>
