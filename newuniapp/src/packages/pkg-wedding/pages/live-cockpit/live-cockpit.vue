<template>
    <page-shell
        title="现场作战舱"
        bg="transparent"
        :show-back="true"
        nav-variant="transparent"
        nav-tone="light"
    >
        <view class="stage" :style="{ paddingTop: navPx + 'px' }">
            <view v-if="loading" class="state">
                <view class="sk sk--head" />
                <view class="sk sk--card" />
                <view class="sk sk--card" />
            </view>

            <view v-else-if="loadError && !cockpit" class="state state--center">
                <text class="state__title">作战舱暂时打不开</text>
                <text class="state__desc">{{ loadError }}</text>
                <view class="state__btn press-spring" @tap="load">
                    <text class="state__btn-text">重新加载</text>
                </view>
            </view>

            <template v-else-if="cockpit">
                <button v-if="versionChanged" @tap="confirmVersionChange">
                    执行版已变化，已暂停推进，点此核对新版
                </button>
                <!-- 紧凑场次顶眉 + 同步呼吸态 + 防息屏开关 -->
                <view class="head">
                    <view class="head__left">
                        <text class="head__title ellipsis">{{ coupleNames }}</text>
                        <view class="head__meta">
                            <text v-if="serviceDate" class="head__meta-t t-num">{{ serviceDate }}</text>
                            <text v-if="serviceVenue" class="head__meta-t ellipsis">{{ serviceVenue }}</text>
                        </view>
                    </view>
                    <view class="head__badges">
                        <view class="pill-status" :class="`is-${sync.status.value}`" @tap="manualRefresh">
                            <view class="pill-status__dot" />
                            <text class="pill-status__text">{{ syncLabel }}</text>
                        </view>
                        <view
                            class="pill-status"
                            :class="{ 'is-keep': screenKeep.keepOn.value }"
                            @tap="toggleKeepScreen"
                        >
                            <text class="pill-status__text">{{ screenKeep.keepOn.value ? '常亮' : '息屏' }}</text>
                        </view>
                    </view>
                </view>

                <!-- 吸顶单行三视图胶囊 + 主持人避讳红线锁顶条 -->
                <view class="dock-top" :style="{ top: navPx + 'px' }">
                    <view class="seg">
                        <view
                            v-for="tab in ROLE_TABS"
                            :key="tab.key"
                            class="seg__item"
                            :class="{ 'is-on': activeRole === tab.key }"
                            @tap="switchRole(tab.key)"
                        >
                            <text class="seg__text">{{ tab.label }}</text>
                        </view>
                    </view>

                    <view v-if="tabooAlerts.length" class="taboo" @tap="tabooExpanded = !tabooExpanded">
                        <view class="taboo__head">
                            <view class="taboo__dot" />
                            <text class="taboo__label">避讳红线 ({{ tabooAlerts.length }})</text>
                            <text v-if="!tabooExpanded" class="taboo__brief ellipsis">{{
                                tabooAlerts[0].content || tabooAlerts[0].title
                            }}</text>
                            <tn-icon :name="tabooExpanded ? 'up' : 'down'" :size="20" />
                        </view>
                        <view v-if="tabooExpanded" class="taboo__list">
                            <view v-for="(alert, idx) in tabooAlerts" :key="idx" class="taboo__row">
                                <text v-if="alert.title" class="taboo__title">{{ alert.title }}</text>
                                <text class="taboo__content">{{ alert.content }}</text>
                            </view>
                        </view>
                    </view>
                </view>

                <!-- 三视图核心区 -->
                <view class="body">
                    <live-mc-panel
                        v-if="activeRole === 'mc'"
                        :workspace="workspace"
                        :live-scene-no="liveSceneNo"
                        :total-scenes="scenes.length"
                        :current-scene="currentScene"
                        :prev-scene="prevScene"
                        :next-scene="nextScene"
                        :scene-busy="sceneBusy"
                        @prev="goPrevScene"
                        @next="goNextScene"
                        @open-drawer="drawerVisible = true"
                        @open-speech="speechVisible = true"
                    />

                    <live-butler-panel
                        v-else-if="activeRole === 'butler'"
                        :timeline="timeline"
                        :service-date="serviceDate"
                        :shift-from-id="shiftFromId"
                        :shift-from-label="shiftFromLabel"
                        :shifting="shifting"
                        :dial-entries="dialEntries"
                        :share-token="workspace?.couple_share_token || ''"
                        :memorial-photos="memorialPhotos"
                        :memorial-status="memorialStatus"
                        :memorial-status-label="memorialStatusLabel"
                        :uploading="uploading"
                        :publishing="publishing"
                        :img-url="imgUrl"
                        @shift="shiftTimeline"
                        @reset-delay="resetDelay"
                        @toggle-node="toggleNode"
                        @set-shift-from="setShiftFrom"
                        @open-location="openNodeLocation"
                        @dial="dialPhone"
                        @open-kin="openKinCard"
                        @pick-photos="pickMemorialPhotos"
                        @preview-photo="previewMemorialPhoto"
                        @remove-photo="removeMemorialPhoto"
                        @publish-memorial="publishMemorial"
                        @preview-memorial="openMemorialPreview"
                    />

                    <live-director-panel
                        v-else
                        :live-scene-no="liveSceneNo"
                        :current-scene="currentScene"
                        :next-scene="nextScene"
                        :critical-props="criticalProps"
                        :prop-busy-id="propBusyId"
                        :pad-code="padCode"
                        :pad-expire-text="padExpireText"
                        :generating-code="generatingCode"
                        @open-soundpad="openSoundpad"
                        @open-interact="openInteractConsole"
                        @generate-code="generatePadCode"
                        @copy-code="copyPadCode"
                        @open-drawer="drawerVisible = true"
                        @receive-prop="(prop) => updateProp(prop, 'receive')"
                        @open-return="openReturnSheet"
                        @reset-prop="resetProp"
                        @dial="dialPhone"
                    />
                </view>

                <view class="foot-space" />
            </template>
        </view>

        <!-- 全局环节目录抽屉 -->
        <live-scene-drawer
            v-model="drawerVisible"
            :scenes="scenes"
            :live-scene-no="liveSceneNo"
            @select="advanceTo"
        />

        <!-- 电子誓言 / 父母致辞兜底抽屉 -->
        <live-speech-sheet
            v-model="speechVisible"
            :slots="speechSlots"
            :img-url="imgUrl"
        />

        <!-- 贵重道具归还签收抽屉 -->
        <view class="scheme-dark">
            <snap-sheet
                v-model="returnSheetVisible"
                :title="returnTarget ? `归还 · ${returnTarget.item_name}` : '归还核销'"
                initial-snap="half"
                :enable-full="false"
            >
                <view class="return-sheet">
                    <view v-if="returnQuickNames.length" class="quick-names">
                        <view
                            v-for="name in returnQuickNames"
                            :key="name"
                            class="quick-chip"
                            :class="{ 'is-on': returnNameInput === name }"
                            @tap="returnNameInput = name"
                        >
                            <text class="quick-chip__text">{{ name }}</text>
                        </view>
                    </view>
                    <input
                        v-model="returnNameInput"
                        class="return-input"
                        maxlength="20"
                        placeholder="输入或点选签收人姓名"
                        placeholder-class="ph"
                    />
                    <view
                        class="return-submit press-spring"
                        :class="{ 'is-busy': propBusyId > 0 }"
                        @tap="confirmReturnProp"
                    >
                        <text class="return-submit__text">确认已归还</text>
                    </view>
                </view>
            </snap-sheet>
        </view>
    </page-shell>
    <app-toast />
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { onHide, onLoad, onShareAppMessage, onShow, onUnload } from '@dcloudio/uni-app'
import { WEDDING_CREW_ROLE_LABEL } from '@shared/contracts'
import type {
    WeddingCrewRole,
    WeddingDayTimelineNodeDto,
    WeddingKinRole,
    WeddingMaterialPropDto
} from '@shared/contracts'
import { formatDate } from '@shared/utils/format'
import {
    advanceWeddingLiveScene,
    generateWeddingPadCode,
    getWeddingLiveCockpit,
    getWeddingLiveState,
    publishWeddingMemorial,
    resetWeddingLiveTimelineDelay,
    saveWeddingMemorialPhotos,
    shiftWeddingLiveTimeline,
    toggleWeddingLiveTimelineDone,
    updateWeddingPropHandover
} from '@/api/wedding-live'
import type { WeddingLiveCockpit, WeddingLiveScene } from '@/api/wedding-live'
import { uploadImage } from '@/api/app'
import { chooseImages } from '@/composables/useChooseImage'
import { toast } from '@/composables/useToast'
import { getNavBarHeight } from '@/platform/device'
import { haptic } from '@/utils/haptics'
import { buildWeddingSharePayload } from '@/utils/wedding-share'
import type { WeddingKinSide } from '@/utils/wedding-share'
import { useKeepScreenOn } from '../../composables/useKeepScreenOn'
import { useLiveSync } from '../../composables/useLiveSync'
import LiveMcPanel from '../../components/live-mc-panel.vue'
import LiveButlerPanel from '../../components/live-butler-panel.vue'
import type { ButlerDialEntry } from '../../components/live-butler-panel.vue'
import LiveDirectorPanel from '../../components/live-director-panel.vue'
import LiveSceneDrawer from '../../components/live-scene-drawer.vue'
import LiveSpeechSheet from '../../components/live-speech-sheet.vue'

const ROLE_TABS: Array<{ key: WeddingCrewRole; label: string }> = [
    { key: 'mc', label: '主持暗场' },
    { key: 'butler', label: '管家调度' },
    { key: 'director', label: '督导场控' }
]
const MAX_MEMORIAL_PHOTOS = 9

const navPx = getNavBarHeight()
const screenKeep = useKeepScreenOn()

const orderId = ref(0)
const cockpit = ref<WeddingLiveCockpit | null>(null)
const loading = ref(true)
const loadError = ref('')

const activeRole = ref<WeddingCrewRole>('mc')
const tabooExpanded = ref(true)
const liveSceneNo = ref(0)
const sceneBusy = ref(false)
const drawerVisible = ref(false)
const speechVisible = ref(false)

const shiftFromId = ref(0)
const shifting = ref(false)
const nodeBusyId = ref(0)

const propBusyId = ref(0)
const returnSheetVisible = ref(false)
const returnTarget = ref<WeddingMaterialPropDto | null>(null)
const returnNameInput = ref('')

const generatingCode = ref(false)
const generatedCode = ref('')
const generatedExpireAt = ref(0)

const uploading = ref(false)
const publishing = ref(false)

const versionChanged = ref(false)
const executionVersion = computed(() => Number(cockpit.value?.program?.version_no || 0))

function confirmVersionChange() {
    uni.showModal({
        title: '更新现场执行版',
        content: '当前为 V' + executionVersion.value + '。请与团队核对，刷新后按最新环节继续。',
        confirmText: '刷新版本',
        success: ({ confirm }) => {
            if (!confirm || !versionChanged.value) return
            void load()
        }
    })
}

const sync = useLiveSync({
    intervalMs: 4000,
    fetchState: ({ programRev, timelineRev, propsRev, timelineAt, propsAt }) => {
        if (orderId.value <= 0) return Promise.resolve(null)
        return getWeddingLiveState({
            order_id: orderId.value,
            since_program_rev: programRev,
            since_timeline_rev: timelineRev,
            since_props_rev: propsRev,
            since_timeline_at: timelineAt,
            since_props_at: propsAt
        })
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
        const remoteScene = Number(state.current_live_scene_no || 0)
        if (remoteScene !== liveSceneNo.value) {
            liveSceneNo.value = remoteScene
            if (cockpit.value.program) {
                cockpit.value.program.current_live_scene_no = remoteScene
            }
        }
        if (Array.isArray(state.timeline)) {
            cockpit.value.timeline = state.timeline
            ensureShiftFrom()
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

const workspace = computed(() => cockpit.value?.workspace || null)
const scenes = computed<WeddingLiveScene[]>(() => cockpit.value?.scenes_flat || [])
const timeline = computed(() => cockpit.value?.timeline || [])
const crewMembers = computed(() => cockpit.value?.role_context?.crew_members || [])
const tabooAlerts = computed(() => workspace.value?.taboo_alerts || [])
const speechSlots = computed(() => cockpit.value?.speeches?.submissions || [])
const memorialPhotos = computed(() => workspace.value?.memorial_photos || [])
const memorialStatus = computed(() => workspace.value?.memorial_status || 'none')
const memorialStatusLabel = computed(() => {
    if (memorialStatus.value === 'published') return '已点亮'
    if (memorialStatus.value === 'draft') return '待补照'
    return '未创建'
})

const syncLabel = computed(() => {
    if (sync.status.value === 'offline') return '离线'
    if (sync.status.value === 'syncing') return '同步中'
    return '同频'
})

const coupleNames = computed(() => {
    const names = [workspace.value?.groom_name, workspace.value?.bride_name]
        .map((n) => String(n || '').trim())
        .filter(Boolean)
    return names.join(' & ') || cockpit.value?.order?.order_sn || '婚礼现场'
})
const serviceDate = computed(() => String(cockpit.value?.order?.service_date || ''))
const serviceVenue = computed(() => String(cockpit.value?.order?.service_address || ''))

const currentScene = computed<WeddingLiveScene | null>(
    () => scenes.value.find((s) => Number(s.scene_no) === liveSceneNo.value) || null
)
const nextScene = computed<WeddingLiveScene | null>(
    () => scenes.value.find((s) => Number(s.scene_no) > liveSceneNo.value) || null
)
const prevScene = computed<WeddingLiveScene | null>(() => {
    const list = scenes.value
    for (let i = list.length - 1; i >= 0; i -= 1) {
        if (Number(list[i].scene_no) < liveSceneNo.value) return list[i]
    }
    return null
})

const criticalProps = computed(() =>
    (cockpit.value?.materials?.lists || []).filter((p) => Number(p.is_critical_prop) === 1)
)

const shiftFromNode = computed(
    () => timeline.value.find((n) => n.id === shiftFromId.value) || null
)
const shiftFromLabel = computed(() =>
    shiftFromNode.value ? `起点 ${shiftFromNode.value.effective_time} ${shiftFromNode.value.title}` : '首个未打卡节点起'
)

const dialEntries = computed<ButlerDialEntry[]>(() => {
    const entries: ButlerDialEntry[] = []
    for (const m of crewMembers.value) {
        if (!m.mobile) continue
        entries.push({
            key: `crew-${m.staff_id}`,
            name: m.name,
            mobile: m.mobile,
            role: m.category_name || WEDDING_CREW_ROLE_LABEL[m.role] || '铁三角',
            avatar: m.avatar || ''
        })
    }
    for (const p of criticalProps.value) {
        if (!p.keeper_mobile) continue
        entries.push({
            key: `keeper-${p.id}`,
            name: p.keeper_name || '保管人',
            mobile: p.keeper_mobile,
            role: `贵重道具 · ${p.item_name}`,
            avatar: ''
        })
    }
    return entries
})

const padCode = computed(() => {
    if (generatedCode.value) return generatedCode.value
    const c = cockpit.value?.pad_console
    return c?.is_active ? String(c.code || '') : ''
})
const padExpireText = computed(() => {
    const ts = generatedExpireAt.value > 0 ? generatedExpireAt.value : Number(cockpit.value?.pad_console?.expire_at || 0)
    return ts > 0 ? formatDate(ts, 'MM.DD HH:mm') : ''
})

const returnQuickNames = computed(() => {
    const set = new Set<string>()
    if (returnTarget.value?.keeper_name) set.add(returnTarget.value.keeper_name)
    if (workspace.value?.groom_name) set.add(workspace.value.groom_name)
    if (workspace.value?.bride_name) set.add(workspace.value.bride_name)
    set.add('伴娘')
    set.add('父母')
    return Array.from(set).filter(Boolean)
})

function imgUrl(url?: string): string {
    if (!url) return ''
    if (/^https?:/.test(url)) return url
    const domain = (uni.getStorageSync('domain') as string) || ''
    return domain ? `${domain}${url}` : url
}

function normalizeRole(role: string): WeddingCrewRole {
    return role === 'butler' || role === 'director' ? role : 'mc'
}

function switchRole(role: WeddingCrewRole) {
    if (activeRole.value === role) return
    activeRole.value = role
    tabooExpanded.value = role === 'mc'
}

function toggleKeepScreen() {
    screenKeep.toggle()
    haptic('light', 'wedding-screen-on')
    toast.info(screenKeep.keepOn.value ? '已开启暗场常亮' : '已关闭常亮')
}

function manualRefresh() {
    void sync.tick()
    if (versionChanged.value) confirmVersionChange()
}

function ensureShiftFrom() {
    const list = timeline.value
    if (!list.length) {
        shiftFromId.value = 0
        return
    }
    if (list.some((n) => n.id === shiftFromId.value)) return
    const firstUndone = list.find((n) => Number(n.is_done) !== 1)
    shiftFromId.value = (firstUndone || list[0]).id
}

async function load() {
    if (orderId.value <= 0) {
        loading.value = false
        loadError.value = '缺少订单参数'
        return
    }
    sync.stop()
    loading.value = true
    loadError.value = ''
    try {
        const data = await getWeddingLiveCockpit({ order_id: orderId.value })
        cockpit.value = data
        versionChanged.value = false
        liveSceneNo.value = Number(data.program?.current_live_scene_no || 0)
        const defRole = normalizeRole(String(data.role_context?.default_role || 'mc'))
        activeRole.value = defRole
        tabooExpanded.value = defRole === 'mc'
        ensureShiftFrom()
        // 切场必须归零旧水位，避免上一场高水位污染新场次
        sync.resetWatermarks(data.live_versions)
        sync.start(false)
    } catch (err: any) {
        cockpit.value = null
        loadError.value = String(err?.message || '加载失败，请重试')
    } finally {
        loading.value = false
    }
}

async function advanceTo(sceneNo: number) {
    if (versionChanged.value) return confirmVersionChange()
    if (sceneBusy.value) return
    sceneBusy.value = true
    sync.markLocalMutation()
    const prev = liveSceneNo.value
    liveSceneNo.value = sceneNo
    if (cockpit.value?.program) cockpit.value.program.current_live_scene_no = sceneNo
    try {
        const res = await advanceWeddingLiveScene({
            order_id: orderId.value,
            scene_no: sceneNo,
            expected_version_no: executionVersion.value
        })
        const cur = Number(res?.current_live_scene_no)
        liveSceneNo.value = Number.isFinite(cur) ? cur : sceneNo
        if (cockpit.value?.program) cockpit.value.program.current_live_scene_no = liveSceneNo.value
    } catch (err: any) {
        liveSceneNo.value = prev
        if (cockpit.value?.program) cockpit.value.program.current_live_scene_no = prev
        toast.error(String(err?.message || '推进同步失败'))
    } finally {
        sceneBusy.value = false
    }
}

function goPrevScene() {
    if (!prevScene.value || sceneBusy.value) return
    haptic('light', 'wedding-scene-prev')
    void advanceTo(Number(prevScene.value.scene_no))
}

function goNextScene() {
    if (!nextScene.value || sceneBusy.value) return
    haptic('medium')
    void advanceTo(Number(nextScene.value.scene_no))
}

async function shiftTimeline(delta: number) {
    if (shifting.value || !timeline.value.length) return
    ensureShiftFrom()
    const fromNode = shiftFromNode.value || timeline.value[0]
    if (!fromNode) return
    shifting.value = true
    sync.markLocalMutation()
    try {
        const res = await shiftWeddingLiveTimeline({
            order_id: orderId.value,
            from_node_id: fromNode.id,
            delta_minutes: delta
        })
        if (cockpit.value) cockpit.value.timeline = res.timeline
        ensureShiftFrom()
        haptic('medium')
        toast.success(`${delta > 0 ? '顺延' : '提前'} ${Math.abs(delta)} 分 · 影响 ${res.affected_count} 项`)
    } catch (err: any) {
        toast.error(String(err?.message || '顺延失败'))
    } finally {
        shifting.value = false
    }
}

function resetDelay() {
    uni.showModal({
        title: '归零顺延偏移',
        content: '将所有未打卡节点恢复为基准时刻？',
        success: async (res) => {
            if (!res.confirm) return
            shifting.value = true
            sync.markLocalMutation()
            try {
                const data = await resetWeddingLiveTimelineDelay({ order_id: orderId.value, from_node_id: 0 })
                if (cockpit.value) cockpit.value.timeline = data.timeline
                ensureShiftFrom()
                haptic('medium')
                toast.success('已恢复基准时刻')
            } catch (err: any) {
                toast.error(String(err?.message || '归零失败'))
            } finally {
                shifting.value = false
            }
        }
    })
}

async function toggleNode(node: WeddingDayTimelineNodeDto) {
    if (nodeBusyId.value) return
    nodeBusyId.value = node.id
    sync.markLocalMutation()
    try {
        const res = await toggleWeddingLiveTimelineDone({
            order_id: orderId.value,
            node_id: node.id,
            is_done: Number(node.is_done) === 1 ? 0 : 1
        })
        if (cockpit.value) cockpit.value.timeline = res.timeline
        ensureShiftFrom()
        haptic('light', 'wedding-timeline-done')
    } catch (err: any) {
        toast.error(String(err?.message || '打卡失败'))
    } finally {
        nodeBusyId.value = 0
    }
}

function setShiftFrom(node: WeddingDayTimelineNodeDto) {
    shiftFromId.value = node.id
    toast.info(`顺延起点：${node.effective_time} ${node.title}`)
}

function openNodeLocation(node: WeddingDayTimelineNodeDto) {
    const lat = Number(node.latitude)
    const lng = Number(node.longitude)
    if (Number.isFinite(lat) && Number.isFinite(lng) && lat !== 0 && lng !== 0) {
        uni.openLocation({
            latitude: lat,
            longitude: lng,
            name: node.location_name || node.title,
            address: node.address || '',
            scale: 18,
            fail: () => toast.info('暂时无法打开地图')
        })
        return
    }
    if (node.address) {
        uni.setClipboardData({ data: node.address, success: () => toast.success('地址已复制') })
        return
    }
    toast.info('该节点未填地址')
}

function openKinCard(role: WeddingKinRole, side: WeddingKinSide = 'all') {
    const token = workspace.value?.couple_share_token || ''
    if (!token) return
    uni.navigateTo({
        url: `/packages/pkg-wedding/pages/kin-role-card/kin-role-card?token=${encodeURIComponent(token)}&role=${role}${
            side && side !== 'all' ? `&side=${side}` : ''
        }`
    })
}

async function pickMemorialPhotos() {
    if (uploading.value) return
    const remain = MAX_MEMORIAL_PHOTOS - memorialPhotos.value.length
    if (remain <= 0) {
        toast.info('最多 9 张美照')
        return
    }
    const files = await chooseImages({ count: remain })
    if (!files.length) return
    uploading.value = true
    try {
        const urls: string[] = []
        for (const filePath of files) {
            const uploaded: any = await uploadImage(filePath)
            const url = String(uploaded?.url || uploaded?.uri || uploaded?.path || '').trim()
            if (url) urls.push(url)
        }
        if (!urls.length) {
            toast.error('图片上传失败')
            return
        }
        const next = [...memorialPhotos.value, ...urls].slice(0, MAX_MEMORIAL_PHOTOS)
        const res = await saveWeddingMemorialPhotos({ order_id: orderId.value, photos: next })
        if (cockpit.value) cockpit.value.workspace = res.workspace
        haptic('light', 'wedding-mem-upload')
        toast.success('已保存现场美照')
    } catch (err: any) {
        toast.error(String(err?.message || '保存失败'))
    } finally {
        uploading.value = false
    }
}

async function removeMemorialPhoto(index: number) {
    const next = memorialPhotos.value.filter((_, i) => i !== index)
    try {
        const res = await saveWeddingMemorialPhotos({ order_id: orderId.value, photos: next })
        if (cockpit.value) cockpit.value.workspace = res.workspace
        toast.success('已移除')
    } catch (err: any) {
        toast.error(String(err?.message || '移除失败'))
    }
}

function previewMemorialPhoto(index: number) {
    const urls = memorialPhotos.value.map((u) => imgUrl(u))
    if (urls.length) uni.previewImage({ urls, current: urls[index] })
}

async function publishMemorial() {
    if (publishing.value) return
    publishing.value = true
    try {
        const res = await publishWeddingMemorial({ order_id: orderId.value })
        if (cockpit.value) cockpit.value.workspace = res.workspace
        haptic('medium')
        toast.success('声音纪念卡已点亮')
    } catch (err: any) {
        toast.error(String(err?.message || '点亮失败'))
    } finally {
        publishing.value = false
    }
}

function openMemorialPreview() {
    uni.navigateTo({
        url: `/packages/pkg-wedding/pages/memorial-card/memorial-card?order_id=${orderId.value}`
    })
}

function openSoundpad() {
    uni.navigateTo({
        url: `/packages/pkg-wedding/pages/director-soundpad/director-soundpad?order_id=${orderId.value}`
    })
}

function openInteractConsole() {
    uni.navigateTo({
        url: `/packages/pkg-wedding/pages/interact-console/interact-console?order_id=${orderId.value}`
    })
}

async function generatePadCode() {
    if (generatingCode.value) return
    generatingCode.value = true
    try {
        const res = await generateWeddingPadCode({ order_id: orderId.value })
        generatedCode.value = String(res.pad_console_code || '')
        generatedExpireAt.value = Number(res.pad_console_expire_at || 0)
        if (cockpit.value) {
            cockpit.value.pad_console = {
                code: generatedCode.value,
                expire_at: generatedExpireAt.value,
                is_active: true
            }
        }
        haptic('medium')
        toast.success('场控码已生成')
    } catch (err: any) {
        toast.error(String(err?.message || '生成失败'))
    } finally {
        generatingCode.value = false
    }
}

function copyPadCode() {
    if (!padCode.value) return
    uni.setClipboardData({ data: padCode.value, success: () => toast.success('场控码已复制') })
}

function openReturnSheet(prop: WeddingMaterialPropDto) {
    returnTarget.value = prop
    returnNameInput.value = prop.keeper_name || ''
    returnSheetVisible.value = true
}

async function confirmReturnProp() {
    const prop = returnTarget.value
    const name = returnNameInput.value.trim()
    if (!prop) return
    if (!name) {
        toast.info('请填写签收人姓名')
        return
    }
    const ok = await updateProp(prop, 'return', name)
    if (ok) {
        returnSheetVisible.value = false
        returnTarget.value = null
        returnNameInput.value = ''
    }
}

async function updateProp(
    prop: WeddingMaterialPropDto,
    action: 'receive' | 'return' | 'reset',
    returnedToName = ''
): Promise<boolean> {
    if (propBusyId.value) return false
    propBusyId.value = prop.id
    sync.markLocalMutation()
    try {
        const res = await updateWeddingPropHandover({
            order_id: orderId.value,
            prop_id: prop.id,
            action,
            ...(returnedToName ? { returned_to_name: returnedToName } : {})
        })
        if (cockpit.value) cockpit.value.materials = res.materials
        haptic('medium')
        toast.success(action === 'receive' ? '已点收' : action === 'return' ? '已归还核销' : '已重置')
        return true
    } catch (err: any) {
        toast.error(String(err?.message || '道具状态更新失败'))
        return false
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

function dialPhone(mobile: string) {
    if (mobile) uni.makePhoneCall({ phoneNumber: mobile, fail: () => undefined })
}

onShareAppMessage((res: any) => {
    const ds = res?.from === 'button' ? res?.target?.dataset || {} : {}
    const tk = String(workspace.value?.couple_share_token || '').trim()
    const baseCtx = {
        token: tk,
        orderId: orderId.value,
        groomName: workspace.value?.groom_name,
        brideName: workspace.value?.bride_name,
        coverUrl: workspace.value?.rehearsal_cover_url,
        imageUrls: workspace.value?.memorial_photos
    }
    if (ds.shareKind === 'kin' && ds.shareRole) {
        return buildWeddingSharePayload('kin_card', {
            ...baseCtx,
            kinRole: ds.shareRole as WeddingKinRole,
            kinSide: (ds.shareSide || 'all') as WeddingKinSide
        })
    }
    if (ds.shareKind === 'memorial') {
        return buildWeddingSharePayload('memorial_card', baseCtx)
    }
    return buildWeddingSharePayload('couple_hub', baseCtx)
})

onLoad((options: any) => {
    orderId.value = Number(options?.order_id || 0)
    screenKeep.enable()
    void load()
})

onShow(() => {
    screenKeep.enable()
    if (cockpit.value) sync.start(true)
})

onHide(() => {
    sync.stop()
    screenKeep.disable()
})

onUnload(() => {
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
    height: 300rpx;
}

.head {
    padding: var(--sp-2) var(--page-gutter) var(--sp-3);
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

.head__meta {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.head__meta-t {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-3);
}

.head__badges {
    flex-shrink: 0;
    display: flex;
    align-items: center;
    gap: var(--sp-1);
}

.pill-status {
    display: inline-flex;
    align-items: center;
    gap: 6rpx;
    padding: 8rpx var(--sp-2);
    border-radius: var(--r-pill);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line);
}

.pill-status__dot {
    width: 10rpx;
    height: 10rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-success);
}

.pill-status.is-offline .pill-status__dot {
    background: var(--c-stage-danger);
}

.pill-status.is-syncing .pill-status__dot {
    background: var(--c-stage-gold);
}

.pill-status.is-keep {
    border-color: var(--c-stage-gold-border);
    background: var(--c-stage-gold-bg);
}

.pill-status__text {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-2);
}

.pill-status.is-keep .pill-status__text {
    color: var(--c-stage-gold-soft);
}

.dock-top {
    position: sticky;
    z-index: 25;
    padding: var(--sp-2) var(--page-gutter);
    background: var(--c-stage-dock-bg);
    backdrop-filter: blur(16px);
    -webkit-backdrop-filter: blur(16px);
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.seg {
    display: flex;
    padding: 6rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line);
}

.seg__item {
    flex: 1;
    height: 68rpx;
    border-radius: var(--r-pill);
    display: flex;
    align-items: center;
    justify-content: center;
    transition: background var(--dur-base) var(--ease-out);
}

.seg__item.is-on {
    background: var(--c-stage-gold-grad);
}

.seg__text {
    font-size: var(--fs-md);
    font-weight: var(--fw-medium);
    color: var(--c-stage-ink-2);
}

.seg__item.is-on .seg__text {
    color: var(--c-stage-on-gold);
    font-weight: var(--fw-semibold);
}

.taboo {
    padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-danger-bg);
    border: 1rpx solid var(--c-stage-danger-border);
    color: var(--c-stage-danger);
}

.taboo__head {
    display: flex;
    align-items: center;
    gap: var(--sp-1);
}

.taboo__dot {
    width: 12rpx;
    height: 12rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-danger);
    flex-shrink: 0;
}

.taboo__label {
    flex-shrink: 0;
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-danger);
}

.taboo__brief {
    flex: 1;
    min-width: 0;
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.taboo__list {
    margin-top: var(--sp-2);
    display: flex;
    flex-direction: column;
    gap: var(--sp-1);
}

.taboo__row {
    display: flex;
    flex-direction: column;
    gap: 2rpx;
}

.taboo__title {
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-danger);
}

.taboo__content {
    font-size: var(--fs-xs);
    color: var(--c-stage-ink);
    line-height: var(--lh-body);
}

.body {
    padding: var(--sp-3) var(--page-gutter) 0;
}

.foot-space {
    height: calc(var(--sp-6) + var(--safe-bottom));
}

.return-sheet {
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
    padding-bottom: var(--sp-4);
}

.quick-names {
    display: flex;
    flex-wrap: wrap;
    gap: var(--sp-2);
}

.quick-chip {
    padding: 10rpx var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
}

.quick-chip.is-on {
    background: var(--c-stage-gold-bg);
    border-color: var(--c-stage-gold-border);
}

.quick-chip__text {
    font-size: var(--fs-xs);
    color: var(--c-stage-ink);
}

.quick-chip.is-on .quick-chip__text {
    color: var(--c-stage-gold-soft);
}

.return-input {
    height: 88rpx;
    padding: 0 var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line-strong);
    color: var(--c-stage-ink);
    font-size: var(--fs-md);
}

.return-submit {
    height: 88rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
    display: flex;
    align-items: center;
    justify-content: center;
}

.return-submit.is-busy {
    opacity: 0.5;
}

.return-submit__text {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-on-gold);
}
</style>
