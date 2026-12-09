<template>
    <page-shell
        title="现场作战舱"
        bg="transparent"
        :show-back="true"
        nav-variant="transparent"
        nav-title-color="#f6efe2"
        nav-tone="light"
    >
        <view class="stage" :style="{ paddingTop: navPx + 'px' }">
            <!-- 加载 -->
            <view v-if="loading" class="state">
                <view class="state__sk state__sk--title" />
                <view class="state__sk state__sk--panel" />
                <view class="state__sk state__sk--panel" />
            </view>

            <!-- 加载失败 -->
            <view v-else-if="loadError && !cockpit" class="state state--center">
                <text class="state__title">作战舱暂时打不开</text>
                <text class="state__desc">{{ loadError }}</text>
                <view class="state__btn" hover-class="is-pressed" @tap="load">
                    <text class="state__btn-text">重新加载</text>
                </view>
            </view>

            <template v-else-if="cockpit">
                <!-- 场次头 -->
                <view class="head">
                    <text class="head__eyebrow">WEDDING LIVE COCKPIT</text>
                    <text class="head__title">{{ coupleNames }}</text>
                    <view class="head__meta">
                        <text v-if="serviceDate" class="head__meta-text t-num">{{ serviceDate }}</text>
                        <text v-if="serviceVenue" class="head__meta-text ellipsis">{{
                            serviceVenue
                        }}</text>
                    </view>
                </view>

                <!-- 顶部固定：三视图切换 + 主持人避讳红线 -->
                <view class="topdock" :style="{ top: navPx + 'px' }">
                    <view class="switch">
                        <view
                            v-for="tab in ROLE_TABS"
                            :key="tab.key"
                            class="switch__item"
                            :class="{ 'is-on': activeRole === tab.key }"
                            hover-class="is-pressed"
                            @tap="switchRole(tab.key)"
                        >
                            <text class="switch__text">{{ tab.label }}</text>
                        </view>
                    </view>

                    <view v-if="activeRole === 'mc' && tabooAlerts.length" class="taboo">
                        <view class="taboo__head">
                            <view class="taboo__dot" />
                            <text class="taboo__label">避讳红线 · 全程禁用</text>
                        </view>
                        <view v-for="(alert, idx) in tabooAlerts" :key="idx" class="taboo__row">
                            <text v-if="alert.title" class="taboo__title">{{ alert.title }}</text>
                            <text class="taboo__content">{{ alert.content }}</text>
                        </view>
                    </view>
                </view>

                <!-- ============ 视角 1：主持人极暗护眼卡 ============ -->
                <view v-if="activeRole === 'mc'" class="mc">
                    <view class="names">
                        <view class="names__row">
                            <view class="names__block">
                                <text class="names__label">新郎</text>
                                <text class="names__name">{{ workspace?.groom_name || '待补姓名' }}</text>
                                <text v-if="workspace?.groom_pinyin" class="names__pinyin">{{
                                    workspace.groom_pinyin
                                }}</text>
                            </view>
                            <text class="names__amp">&</text>
                            <view class="names__block names__block--right">
                                <text class="names__label">新娘</text>
                                <text class="names__name">{{ workspace?.bride_name || '待补姓名' }}</text>
                                <text v-if="workspace?.bride_pinyin" class="names__pinyin">{{
                                    workspace.bride_pinyin
                                }}</text>
                            </view>
                        </view>

                        <view class="names__parents">
                            <view class="parent">
                                <text class="parent__label">男方父母</text>
                                <text class="parent__value">{{
                                    workspace?.groom_parents || '未填写'
                                }}</text>
                            </view>
                            <view class="parent">
                                <text class="parent__label">女方父母</text>
                                <text class="parent__value">{{
                                    workspace?.bride_parents || '未填写'
                                }}</text>
                            </view>
                        </view>
                    </view>

                    <view v-if="vipTitles.length" class="vip">
                        <text class="vip__title">VIP 称呼注音</text>
                        <view class="vip__list">
                            <view v-for="(vip, idx) in vipTitles" :key="idx" class="vip__item">
                                <text class="vip__name">{{ vip.name }}</text>
                                <text v-if="vip.title" class="vip__role">{{ vip.title }}</text>
                                <text v-if="vip.pinyin" class="vip__pinyin">{{ vip.pinyin }}</text>
                            </view>
                        </view>
                    </view>

                    <view class="live-card">
                        <view class="live-card__head">
                            <view class="live-card__tag">
                                <text class="live-card__tag-text">{{
                                    currentScene ? 'LIVE · NO.' + padNo(liveSceneNo) : '待推进'
                                }}</text>
                            </view>
                            <text class="live-card__title">{{
                                currentScene?.title || '尚未推进到第一个环节'
                            }}</text>
                        </view>

                        <text v-if="currentScene?.action_prompt" class="live-card__action">{{
                            currentScene.action_prompt
                        }}</text>

                        <view v-if="currentScene?.mc_design" class="live-card__design">
                            <text class="live-card__design-label">主持设计文案</text>
                            <text class="live-card__design-text">{{ currentScene.mc_design }}</text>
                        </view>
                        <text v-else class="live-card__quiet">本环节暂无主持设计文案</text>

                        <view class="live-card__next">
                            <text class="live-card__next-label">下一环</text>
                            <text class="live-card__next-title ellipsis">{{
                                nextScene ? `NO.${padNo(nextScene.scene_no)} ${nextScene.title}` : '已是最后一环'
                            }}</text>
                        </view>

                        <view class="live-card__ops">
                            <view
                                class="pill-btn"
                                :class="{ 'is-off': !prevScene || sceneBusy }"
                                hover-class="is-pressed"
                                @tap="goPrevScene"
                            >
                                <text class="pill-btn__text">上一环</text>
                            </view>
                            <view
                                class="pill-btn pill-btn--gold"
                                :class="{ 'is-off': !nextScene || sceneBusy }"
                                hover-class="is-pressed"
                                @tap="goNextScene"
                            >
                                <text class="pill-btn__text pill-btn__text--dark">{{
                                    sceneBusy ? '同步中' : '推进下一环'
                                }}</text>
                            </view>
                        </view>

                        <view class="vow-btn" hover-class="is-pressed" @tap="openSpeech">
                            <tn-icon name="notebook" :size="26" />
                            <text class="vow-btn__text">电子誓言 / 父母致辞兜底</text>
                        </view>
                    </view>
                </view>

                <!-- ============ 视角 2：管家全天动态调度台 ============ -->
                <view v-else-if="activeRole === 'butler'" class="butler">
                    <view class="shift">
                        <view class="shift__head">
                            <text class="shift__title">堵车 / 超时一键顺延</text>
                            <text class="shift__from ellipsis">{{ shiftFromLabel }}</text>
                        </view>
                        <view class="shift__ops">
                            <view
                                v-for="delta in SHIFT_DELTAS"
                                :key="delta"
                                class="shift__btn"
                                :class="{ 'is-back': delta < 0, 'is-busy': shifting }"
                                hover-class="is-pressed"
                                @tap="shiftTimeline(delta)"
                            >
                                <text class="shift__btn-text">{{
                                    delta > 0 ? `+${delta}分` : `${delta}分`
                                }}</text>
                            </view>
                        </view>
                    </view>

                    <view class="block">
                        <view class="block__head">
                            <text class="block__title">全天时间轴</text>
                            <text class="block__meta t-num"
                                >{{ doneCount }}/{{ timeline.length }} 已打卡</text
                            >
                        </view>

                        <view v-if="timeline.length" class="timeline">
                            <view
                                v-for="node in timeline"
                                :key="node.id"
                                class="node"
                                :class="{
                                    'is-done': Number(node.is_done) === 1,
                                    'is-from': node.id === shiftFromId
                                }"
                                hover-class="is-pressed"
                                @tap="toggleNode(node)"
                            >
                                <view class="node__check" :class="{ 'is-on': Number(node.is_done) === 1 }">
                                    <tn-icon
                                        v-if="Number(node.is_done) === 1"
                                        name="check"
                                        :size="20"
                                    />
                                </view>
                                <view class="node__time">
                                    <text class="node__effective t-num">{{ node.effective_time }}</text>
                                    <text
                                        v-if="Number(node.delay_offset_min || 0) !== 0"
                                        class="node__delay t-num"
                                        >{{ node.delay_offset_min > 0 ? '+' : ''
                                        }}{{ node.delay_offset_min }}分</text
                                    >
                                </view>
                                <view class="node__main">
                                    <text class="node__title">{{ node.title }}</text>
                                    <text v-if="node.location_name" class="node__loc ellipsis">{{
                                        node.location_name
                                    }}</text>
                                    <text v-if="node.role_tips?.butler" class="node__tip ellipsis">{{
                                        node.role_tips.butler
                                    }}</text>
                                </view>
                                <view class="node__ops">
                                    <view
                                        class="node__mini"
                                        hover-class="is-pressed"
                                        @tap.stop="openNodeLocation(node)"
                                    >
                                        <tn-icon name="map" :size="22" />
                                    </view>
                                    <view
                                        class="node__mini node__mini--text"
                                        hover-class="is-pressed"
                                        @tap.stop="setShiftFrom(node)"
                                    >
                                        <text class="node__mini-text">顺延起点</text>
                                    </view>
                                </view>
                            </view>
                        </view>
                        <text v-else class="empty-text">本场时间轴尚未编排</text>
                    </view>

                    <view class="block">
                        <view class="block__head">
                            <text class="block__title">现场直拨矩阵</text>
                            <text class="block__meta">{{ dialEntries.length }} 人</text>
                        </view>

                        <view v-if="dialEntries.length" class="dial-list">
                            <view
                                v-for="entry in dialEntries"
                                :key="entry.key"
                                class="dial-row"
                                hover-class="is-pressed"
                                @tap="dialPhone(entry.mobile)"
                            >
                                <image
                                    v-if="entry.avatar"
                                    class="dial-row__avatar"
                                    :src="imgUrl(entry.avatar)"
                                    mode="aspectFill"
                                />
                                <view v-else class="dial-row__avatar dial-row__avatar--text">
                                    <text class="dial-row__initial">{{ entry.name.slice(0, 1) }}</text>
                                </view>
                                <view class="dial-row__main">
                                    <text class="dial-row__name">{{ entry.name }}</text>
                                    <text class="dial-row__role ellipsis">{{ entry.role }}</text>
                                </view>
                                <view class="dial-row__btn">
                                    <tn-icon name="phone" :size="24" />
                                    <text class="dial-row__btn-text">直拨</text>
                                </view>
                            </view>
                        </view>
                        <text v-else class="empty-text">暂无可直拨的联系人</text>
                    </view>

                    <view class="block memorial">
                        <view class="block__head">
                            <text class="block__title">婚礼声音纪念卡</text>
                            <text class="memorial__status" :class="`is-${memorialStatus}`">{{
                                memorialStatusLabel
                            }}</text>
                        </view>
                        <text class="memorial__desc">{{ memorialDesc }}</text>

                        <view class="memorial__photos">
                            <view
                                v-for="(photo, idx) in memorialPhotos"
                                :key="`${photo}-${idx}`"
                                class="memorial__photo"
                                @tap="previewMemorialPhoto(idx)"
                            >
                                <image class="memorial__img" :src="imgUrl(photo)" mode="aspectFill" />
                            </view>
                            <view
                                v-if="memorialPhotos.length < 9"
                                class="memorial__add"
                                :class="{ 'is-busy': uploading }"
                                hover-class="is-pressed"
                                @tap="pickMemorialPhotos"
                            >
                                <view class="memorial__add-inner">
                                    <tn-icon name="add" :size="30" />
                                    <text class="memorial__add-text">{{
                                        uploading ? '上传中' : '补现场美照'
                                    }}</text>
                                </view>
                            </view>
                        </view>

                        <view class="memorial__ops">
                            <view
                                class="memorial__btn memorial__btn--gold"
                                :class="{ 'is-busy': publishing }"
                                hover-class="is-pressed"
                                @tap="publishMemorial"
                            >
                                <text class="memorial__btn-text memorial__btn-text--dark">{{
                                    publishing ? '点亮中' : '一键点亮声音纪念卡'
                                }}</text>
                            </view>
                            <view class="memorial__btn" hover-class="is-pressed" @tap="openMemorialPreview">
                                <text class="memorial__btn-text">预览纪念卡</text>
                            </view>
                        </view>
                    </view>
                </view>

                <!-- ============ 视角 3：督导场控与道具核销 ============ -->
                <view v-else class="director">
                    <view class="quick">
                        <view class="quick__act" hover-class="is-pressed" @tap="openSoundpad">
                            <tn-icon name="music-fill" :size="34" />
                            <text class="quick__title">进入离线音控台</text>
                            <text class="quick__sub">Cue 垫片 · 离线音轨</text>
                        </view>
                        <view
                            class="quick__act quick__act--gold"
                            :class="{ 'is-busy': generatingCode }"
                            hover-class="is-pressed"
                            @tap="generatePadCode"
                        >
                            <tn-icon name="lock" :size="34" />
                            <text class="quick__title">{{
                                generatingCode ? '生成中' : '生成 8 位场控码'
                            }}</text>
                            <text class="quick__sub">Web / Pad 免登录</text>
                        </view>
                    </view>

                    <view v-if="padCode" class="pad-code" hover-class="is-pressed" @tap="copyPadCode">
                        <text class="pad-code__label">场控口令 · 区分大小写 · 点击复制</text>
                        <view class="pad-code__digits">
                            <text
                                v-for="(digit, idx) in padCode.split('')"
                                :key="idx"
                                class="pad-code__digit t-num"
                                >{{ digit }}</text
                            >
                        </view>
                        <text v-if="padExpireText" class="pad-code__expire"
                            >有效至 {{ padExpireText }}</text
                        >
                    </view>

                    <view class="cue-card">
                        <view class="cue-card__head">
                            <text class="cue-card__title">现场预警</text>
                            <text class="cue-card__live t-num">{{
                                currentScene ? 'NO.' + padNo(liveSceneNo) : '待推进'
                            }}</text>
                        </view>

                        <view class="cue-block">
                            <text class="cue-block__label">当前 · {{ currentScene?.title || '未开始' }}</text>
                            <view v-if="currentCueChips.length" class="cue-block__chips">
                                <text v-for="chip in currentCueChips" :key="chip.key" class="cue-chip" :class="chip.className">{{
                                    chip.label
                                }}</text>
                            </view>
                            <text v-else class="cue-block__quiet">当前环节无特殊指令</text>
                        </view>

                        <view class="cue-block cue-block--next">
                            <text class="cue-block__label"
                                >下一环 ·
                                {{ nextScene ? `NO.${padNo(nextScene.scene_no)} ${nextScene.title}` : '已是最后一环' }}</text
                            >
                            <view v-if="nextCueChips.length" class="cue-block__chips">
                                <text v-for="chip in nextCueChips" :key="chip.key" class="cue-chip" :class="chip.className">{{
                                    chip.label
                                }}</text>
                            </view>
                            <text v-else class="cue-block__quiet">下一环无特殊指令</text>
                        </view>
                    </view>

                    <view class="block">
                        <view class="block__head">
                            <text class="block__title">贵重道具核销</text>
                            <text class="block__meta t-num"
                                >{{ handledPropCount }}/{{ criticalProps.length }} 已核销</text
                            >
                        </view>

                        <view v-if="criticalProps.length" class="props">
                            <view v-for="prop in criticalProps" :key="prop.id" class="prop">
                                <view class="prop__head">
                                    <text class="prop__name ellipsis">{{ prop.item_name }}</text>
                                    <text
                                        class="prop__status"
                                        :class="`is-${prop.handover_status}`"
                                        >{{ handoverLabel(prop) }}</text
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
                                    v-if="prop.keeper_mobile"
                                    class="prop__dial"
                                    hover-class="is-pressed"
                                    @tap="dialPhone(prop.keeper_mobile)"
                                >
                                    <tn-icon name="phone" :size="22" />
                                    <text class="prop__dial-text">拨打保管人</text>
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
                                        :class="{ 'is-busy': propBusyId === prop.id }"
                                        hover-class="is-pressed"
                                        @tap="updateProp(prop, 'return')"
                                    >
                                        <text class="prop__btn-text prop__btn-text--dark"
                                            >归还核销</text
                                        >
                                    </view>
                                </view>

                                <view class="prop__ops">
                                    <view
                                        v-if="prop.handover_status === 'with_keeper'"
                                        class="prop__btn"
                                        :class="{ 'is-busy': propBusyId === prop.id }"
                                        hover-class="is-pressed"
                                        @tap="updateProp(prop, 'receive')"
                                    >
                                        <text class="prop__btn-text">督导点收</text>
                                    </view>
                                    <view
                                        v-if="
                                            prop.handover_status === 'director_received' ||
                                            prop.handover_status === 'returned'
                                        "
                                        class="prop__btn prop__btn--ghost"
                                        hover-class="is-pressed"
                                        @tap="resetProp(prop)"
                                    >
                                        <text class="prop__btn-text">重置</text>
                                    </view>
                                </view>
                            </view>
                        </view>
                        <text v-else class="empty-text">本场没有标记贵重的道具</text>
                    </view>
                </view>

                <view class="foot-space" />
            </template>
        </view>

        <!-- 电子誓言 / 父母致辞兜底 -->
        <view v-if="speechVisible" class="sheet">
            <view class="sheet__mask" @tap="closeSpeech" />
            <view class="sheet__panel">
                <view class="sheet__head">
                    <view class="sheet__head-meta">
                        <text class="sheet__title">致辞兜底</text>
                        <text class="sheet__sub">已提报正文优先，未提报展示母版兜底</text>
                    </view>
                    <view class="sheet__close hit-88" @tap="closeSpeech">
                        <tn-icon name="close" :size="26" />
                    </view>
                </view>

                <scroll-view class="sheet__body" scroll-y>
                    <view v-if="speechSlots.length" class="speeches">
                        <view v-for="slot in speechSlots" :key="slot.speech_role" class="speech">
                            <view class="speech__head">
                                <text class="speech__role">{{
                                    WEDDING_SPEECH_ROLE_LABEL[slot.speech_role] || '致辞'
                                }}</text>
                                <text class="speech__speaker">{{ slot.speaker_name || '未署名' }}</text>
                            </view>
                            <text v-if="speechText(slot)" class="speech__content">{{
                                speechText(slot)
                            }}</text>
                            <text v-else class="speech__empty">尚未提报正文，请现场口头兜底</text>

                            <view v-if="slot.image_urls?.length" class="speech__images">
                                <view
                                    v-for="(url, idx) in slot.image_urls"
                                    :key="`${url}-${idx}`"
                                    class="speech__image"
                                    @tap="previewSpeechImage(slot, idx)"
                                >
                                    <image class="speech__img" :src="imgUrl(url)" mode="aspectFill" />
                                </view>
                            </view>
                        </view>
                    </view>
                    <view v-else class="empty empty--sheet">
                        <text class="empty__title">暂无致辞提报</text>
                        <text class="empty__desc">新人可在备婚空间补交誓言与父母致辞</text>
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
 * 现场作战舱（Batch 10）：铁三角同源三视图。
 *
 * 主持暗场 / 管家调度 / 督导场控共用同一份 cockpit 快照；
 * 视角按 role_context.default_role 自动进入，允许自由切换顶岗。
 * 现场断网时不阻塞本地推进，服务端同步失败只提示、不打断操作。
 */
import { computed, reactive, ref } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import {
    WEDDING_CREW_ROLE_LABEL,
    WEDDING_PROP_HANDOVER_LABEL,
    WEDDING_SPEECH_ROLE_LABEL
} from '@shared/contracts'
import type {
    WeddingCrewRole,
    WeddingDayTimelineNodeDto,
    WeddingMaterialPropDto,
    WeddingProgramSceneItem
} from '@shared/contracts'
import {
    advanceWeddingLiveScene,
    generateWeddingPadCode,
    getWeddingLiveCockpit,
    publishWeddingMemorial,
    saveWeddingMemorialPhotos,
    shiftWeddingLiveTimeline,
    toggleWeddingLiveTimelineDone,
    updateWeddingPropHandover
} from '@/api/wedding-live'
import type { WeddingLiveCockpit, WeddingLiveSpeechSlot } from '@/api/wedding-live'
import { uploadImage } from '@/api/app'
import { chooseImages } from '@/composables/useChooseImage'
import { toast } from '@/composables/useToast'
import { getNavBarHeight } from '@/platform/device'
import { formatDate } from '@shared/utils/format'
import { haptic } from '@/utils/haptics'

type PropAction = 'receive' | 'return' | 'reset'
type CueChip = { key: string; label: string; className: string }

const ROLE_TABS: Array<{ key: WeddingCrewRole; label: string }> = [
    { key: 'mc', label: '主持暗场' },
    { key: 'butler', label: '管家调度' },
    { key: 'director', label: '督导场控' }
]
const SHIFT_DELTAS = [10, 15, 30, -10] as const
const MAX_MEMORIAL_PHOTOS = 9

const navPx = getNavBarHeight()
const orderId = ref(0)
const cockpit = ref<WeddingLiveCockpit | null>(null)
const loading = ref(true)
const loadError = ref('')

const activeRole = ref<WeddingCrewRole>('mc')
const liveSceneNo = ref(0)
const sceneBusy = ref(false)

const shiftFromId = ref(0)
const shifting = ref(false)
const nodeBusyId = ref(0)

const propBusyId = ref(0)
const returnNames = reactive<Record<number, string>>({})

const generatingCode = ref(false)
const generatedCode = ref('')
const generatedExpireAt = ref(0)

const uploading = ref(false)
const publishing = ref(false)
const speechVisible = ref(false)

const workspace = computed(() => cockpit.value?.workspace || null)
const scenes = computed(() => cockpit.value?.scenes_flat || [])
const timeline = computed(() => cockpit.value?.timeline || [])
const crewMembers = computed(() => cockpit.value?.role_context?.crew_members || [])
const tabooAlerts = computed(() => workspace.value?.taboo_alerts || [])
const vipTitles = computed(() => workspace.value?.vip_titles || [])
const speechSlots = computed(() => cockpit.value?.speeches?.submissions || [])
const memorialPhotos = computed(() => workspace.value?.memorial_photos || [])
const memorialStatus = computed(() => workspace.value?.memorial_status || 'none')
const memorialStatusLabel = computed(() => {
    if (memorialStatus.value === 'draft') return '待补照草稿'
    if (memorialStatus.value === 'published') return '已点亮'
    return '未创建'
})

const coupleNames = computed(() => {
    const names = [workspace.value?.groom_name, workspace.value?.bride_name]
        .map((name) => String(name || '').trim())
        .filter(Boolean)
    return names.join(' & ') || cockpit.value?.order?.order_sn || '婚礼现场'
})
const serviceDate = computed(() => String(cockpit.value?.order?.service_date || ''))
const serviceVenue = computed(() => String(cockpit.value?.order?.service_address || ''))

const currentScene = computed<WeddingProgramSceneItem | null>(
    () => scenes.value.find((scene) => Number(scene.scene_no) === liveSceneNo.value) || null
)
const nextScene = computed<WeddingProgramSceneItem | null>(
    () => scenes.value.find((scene) => Number(scene.scene_no) > liveSceneNo.value) || null
)
const prevScene = computed<WeddingProgramSceneItem | null>(() => {
    const list = scenes.value
    for (let i = list.length - 1; i >= 0; i -= 1) {
        if (Number(list[i].scene_no) < liveSceneNo.value) return list[i]
    }
    return null
})

const criticalProps = computed(() =>
    (cockpit.value?.materials?.lists || []).filter((prop) => Number(prop.is_critical_prop) === 1)
)
const handledPropCount = computed(
    () =>
        criticalProps.value.filter(
            (prop) =>
                prop.handover_status === 'director_received' || prop.handover_status === 'returned'
        ).length
)

const doneCount = computed(
    () => timeline.value.filter((node) => Number(node.is_done) === 1).length
)

const shiftFromNode = computed(
    () => timeline.value.find((node) => node.id === shiftFromId.value) || null
)
const shiftFromLabel = computed(() =>
    shiftFromNode.value
        ? `起点 ${shiftFromNode.value.effective_time} · ${shiftFromNode.value.title}`
        : '默认从首个未打卡节点顺延'
)

const dialEntries = computed(() => {
    const entries: Array<{ key: string; name: string; mobile: string; role: string; avatar: string }> =
        []
    for (const member of crewMembers.value) {
        if (!member.mobile) continue
        entries.push({
            key: `crew-${member.staff_id}`,
            name: member.name,
            mobile: member.mobile,
            role: member.category_name || WEDDING_CREW_ROLE_LABEL[member.role] || '铁三角',
            avatar: member.avatar || ''
        })
    }
    for (const prop of criticalProps.value) {
        if (!prop.keeper_mobile) continue
        entries.push({
            key: `keeper-${prop.id}`,
            name: prop.keeper_name || '道具保管人',
            mobile: prop.keeper_mobile,
            role: `贵重道具 · ${prop.item_name}`,
            avatar: ''
        })
    }
    return entries
})

const currentCueChips = computed<CueChip[]>(() =>
    buildCueChips(currentScene.value?.director_cue || {})
)
const nextCueChips = computed<CueChip[]>(() => buildCueChips(nextScene.value?.director_cue || {}))

const padCode = computed(() => {
    if (generatedCode.value) return generatedCode.value
    const console = cockpit.value?.pad_console
    return console?.is_active ? String(console.code || '') : ''
})
const padExpireAt = computed(() => {
    if (generatedExpireAt.value > 0) return generatedExpireAt.value
    return Number(cockpit.value?.pad_console?.expire_at || 0)
})
const padExpireText = computed(() =>
    padExpireAt.value > 0 ? formatDate(padExpireAt.value, 'MM.DD HH:mm') : ''
)

const memorialDesc = computed(() => {
    if (memorialStatus.value === 'published') {
        return '已点亮，亲友可凭分享链接回听本场声音与配乐'
    }
    if (memorialStatus.value === 'draft') {
        return '草稿待补照：补足现场氛围美照后一键点亮'
    }
    return '完单后自动生成草稿，先补照片再点亮'
})

function padNo(value: number): string {
    return String(Math.max(0, Number(value) || 0)).padStart(2, '0')
}

function imgUrl(url?: string): string {
    if (!url) return ''
    if (/^https?:/.test(url)) return url
    const domain = (uni.getStorageSync('domain') as string) || ''
    return domain ? `${domain}${url}` : url
}

function normalizeRole(role: string): WeddingCrewRole {
    return role === 'butler' || role === 'director' ? role : 'mc'
}

function buildCueChips(cue: WeddingProgramSceneItem['director_cue']): CueChip[] {
    const chips: CueChip[] = []
    if (cue?.standby_tip) {
        chips.push({ key: 'standby', label: `候场 · ${cue.standby_tip}`, className: 'is-standby' })
    }
    if (cue?.light_tip) {
        chips.push({ key: 'light', label: `追光 · ${cue.light_tip}`, className: 'is-light' })
    }
    if (cue?.mic_tip) {
        chips.push({ key: 'mic', label: `麦位 · ${cue.mic_tip}`, className: 'is-mic' })
    }
    for (const [idx, tag] of (cue?.prop_tags || []).entries()) {
        chips.push({ key: `prop-${idx}`, label: `道具 · ${tag}`, className: 'is-prop' })
    }
    return chips
}

function switchRole(role: WeddingCrewRole): void {
    if (activeRole.value === role) return
    activeRole.value = role
    haptic('light', 'wedding-cockpit-role')
}

function ensureShiftFrom(): void {
    const list = timeline.value
    if (!list.length) {
        shiftFromId.value = 0
        return
    }
    if (list.some((node) => node.id === shiftFromId.value)) return
    const firstUndone = list.find((node) => Number(node.is_done) !== 1)
    shiftFromId.value = (firstUndone || list[0]).id
}

function handoverLabel(prop: WeddingMaterialPropDto): string {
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

function speechText(slot: WeddingLiveSpeechSlot): string {
    return String(slot.content_text || slot.fallback_content || '').trim()
}

/* ---------------- 数据加载 ---------------- */

async function load(): Promise<void> {
    if (orderId.value <= 0) {
        loading.value = false
        loadError.value = '缺少订单参数，请从服务人员工作台进入'
        return
    }
    loading.value = true
    loadError.value = ''
    try {
        const data = await getWeddingLiveCockpit({ order_id: orderId.value })
        cockpit.value = data
        liveSceneNo.value = Number(data.program?.current_live_scene_no || 0)
        activeRole.value = normalizeRole(String(data.role_context?.default_role || 'mc'))
        ensureShiftFrom()
    } catch (err: any) {
        cockpit.value = null
        loadError.value = String(err?.message || '加载失败，请稍后重试')
    } finally {
        loading.value = false
    }
}

/* ---------------- 主持人视角 ---------------- */

async function advanceTo(sceneNo: number): Promise<void> {
    if (sceneBusy.value) return
    sceneBusy.value = true
    try {
        const result = await advanceWeddingLiveScene({ order_id: orderId.value, scene_no: sceneNo })
        const current = Number(result?.current_live_scene_no)
        liveSceneNo.value = Number.isFinite(current) ? current : sceneNo
        if (cockpit.value?.program) {
            cockpit.value.program.current_live_scene_no = liveSceneNo.value
        }
    } catch (err: any) {
        toast.error(String(err?.message || '环节推进失败'))
    } finally {
        sceneBusy.value = false
    }
}

function goPrevScene(): void {
    if (!prevScene.value || sceneBusy.value) {
        if (!prevScene.value) toast.info('已是第一个环节')
        return
    }
    void advanceTo(Number(prevScene.value.scene_no))
}

function goNextScene(): void {
    if (!nextScene.value || sceneBusy.value) {
        if (!nextScene.value) toast.info('已是最后一环')
        return
    }
    haptic('light', 'wedding-scene-next')
    void advanceTo(Number(nextScene.value.scene_no))
}

/* ---------------- 管家视角 ---------------- */

async function shiftTimeline(delta: number): Promise<void> {
    if (shifting.value) return
    if (!timeline.value.length) {
        toast.info('本场时间轴尚未编排')
        return
    }
    ensureShiftFrom()
    const fromNode = shiftFromNode.value || timeline.value[0]
    if (!fromNode) return

    shifting.value = true
    try {
        const result = await shiftWeddingLiveTimeline({
            order_id: orderId.value,
            from_node_id: fromNode.id,
            delta_minutes: delta
        })
        if (cockpit.value) cockpit.value.timeline = result.timeline
        if (!result.timeline.some((node) => node.id === shiftFromId.value)) {
            shiftFromId.value = result.timeline[0]?.id || 0
        }
        haptic('light', 'wedding-timeline-shift')
        toast.success(
            `${delta > 0 ? '顺延' : '提前'} ${Math.abs(delta)} 分钟 · ${result.affected_count} 个节点`
        )
    } catch (err: any) {
        toast.error(String(err?.message || '顺延失败，请重试'))
    } finally {
        shifting.value = false
    }
}

async function toggleNode(node: WeddingDayTimelineNodeDto): Promise<void> {
    if (nodeBusyId.value) return
    nodeBusyId.value = node.id
    try {
        const result = await toggleWeddingLiveTimelineDone({
            order_id: orderId.value,
            node_id: node.id,
            is_done: Number(node.is_done) === 1 ? 0 : 1
        })
        if (cockpit.value) cockpit.value.timeline = result.timeline
        haptic('light', 'wedding-timeline-done')
    } catch (err: any) {
        toast.error(String(err?.message || '打卡失败，请重试'))
    } finally {
        nodeBusyId.value = 0
    }
}

function setShiftFrom(node: WeddingDayTimelineNodeDto): void {
    shiftFromId.value = node.id
    toast.info(`顺延起点：${node.effective_time} ${node.title}`)
}

function openNodeLocation(node: WeddingDayTimelineNodeDto): void {
    const latitude = Number(node.latitude)
    const longitude = Number(node.longitude)
    if (Number.isFinite(latitude) && Number.isFinite(longitude) && latitude !== 0 && longitude !== 0) {
        uni.openLocation({
            latitude,
            longitude,
            name: node.location_name || node.title,
            address: node.address || '',
            scale: 18,
            fail: () => toast.info('暂时无法打开地图')
        })
        return
    }
    if (node.address) {
        uni.setClipboardData({
            data: node.address,
            success: () => toast.success('地址已复制')
        })
        return
    }
    toast.info('该节点未填写地址')
}

/* ---------------- 纪念卡 ---------------- */

async function pickMemorialPhotos(): Promise<void> {
    if (uploading.value) return
    const remain = MAX_MEMORIAL_PHOTOS - memorialPhotos.value.length
    if (remain <= 0) {
        toast.info('最多上传 9 张现场美照')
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
            toast.error('图片上传失败，请重试')
            return
        }
        const next = [...memorialPhotos.value, ...urls].slice(0, MAX_MEMORIAL_PHOTOS)
        const result = await saveWeddingMemorialPhotos({
            order_id: orderId.value,
            photos: next
        })
        if (cockpit.value) cockpit.value.workspace = result.workspace
        toast.success('现场美照已保存')
    } catch (err: any) {
        toast.error(String(err?.message || '照片保存失败，请重试'))
    } finally {
        uploading.value = false
    }
}

function previewMemorialPhoto(index: number): void {
    const urls = memorialPhotos.value.map((url) => imgUrl(url))
    if (!urls.length) return
    uni.previewImage({ urls, current: urls[index] })
}

async function publishMemorial(): Promise<void> {
    if (publishing.value) return
    publishing.value = true
    try {
        const result = await publishWeddingMemorial({ order_id: orderId.value })
        if (cockpit.value) cockpit.value.workspace = result.workspace
        haptic('light', 'wedding-memorial-publish')
        toast.success('声音纪念卡已点亮')
    } catch (err: any) {
        toast.error(String(err?.message || '点亮失败，请稍后重试'))
    } finally {
        publishing.value = false
    }
}

function openMemorialPreview(): void {
    uni.navigateTo({
        url: `/packages/pkg-wedding/pages/memorial-card/memorial-card?order_id=${orderId.value}`
    })
}

/* ---------------- 督导视角 ---------------- */

function openSoundpad(): void {
    uni.navigateTo({
        url: `/packages/pkg-wedding/pages/director-soundpad/director-soundpad?order_id=${orderId.value}`
    })
}

async function generatePadCode(): Promise<void> {
    if (generatingCode.value) return
    generatingCode.value = true
    try {
        const result = await generateWeddingPadCode({ order_id: orderId.value })
        generatedCode.value = String(result.pad_console_code || '')
        generatedExpireAt.value = Number(result.pad_console_expire_at || 0)
        if (cockpit.value) {
            cockpit.value.pad_console = {
                code: generatedCode.value,
                expire_at: generatedExpireAt.value,
                is_active: true
            }
        }
        haptic('light', 'wedding-pad-code')
        toast.success('8 位场控码已生成')
    } catch (err: any) {
        toast.error(String(err?.message || '场控码生成失败'))
    } finally {
        generatingCode.value = false
    }
}

function copyPadCode(): void {
    if (!padCode.value) return
    uni.setClipboardData({
        data: padCode.value,
        success: () => toast.success('场控码已复制')
    })
}

async function updateProp(prop: WeddingMaterialPropDto, action: PropAction): Promise<void> {
    if (propBusyId.value) return
    const returnedToName = action === 'return' ? String(returnNames[prop.id] || '').trim() : ''
    if (action === 'return' && !returnedToName) {
        toast.info('请填写签收人姓名')
        return
    }

    propBusyId.value = prop.id
    try {
        const result = await updateWeddingPropHandover({
            order_id: orderId.value,
            prop_id: prop.id,
            action,
            ...(returnedToName ? { returned_to_name: returnedToName } : {})
        })
        if (cockpit.value) cockpit.value.materials = result.materials
        if (action === 'return') returnNames[prop.id] = ''
        toast.success(action === 'receive' ? '已点收' : action === 'return' ? '已归还' : '已重置')
    } catch (err: any) {
        toast.info(String(err?.message || '道具交接更新失败'))
    } finally {
        propBusyId.value = 0
    }
}

function resetProp(prop: WeddingMaterialPropDto): void {
    uni.showModal({
        title: '重置道具状态',
        content: `将「${prop.item_name}」重置为保管人持有？`,
        success: (res) => {
            if (res.confirm) void updateProp(prop, 'reset')
        }
    })
}

function dialPhone(mobile: string): void {
    if (!mobile) return
    uni.makePhoneCall({ phoneNumber: mobile, fail: () => undefined })
}

/* ---------------- 致辞兜底 ---------------- */

function openSpeech(): void {
    speechVisible.value = true
}

function closeSpeech(): void {
    speechVisible.value = false
}

function previewSpeechImage(slot: WeddingLiveSpeechSlot, index: number): void {
    const urls = (slot.image_urls || []).map((url) => imgUrl(url)).filter(Boolean)
    if (!urls.length) return
    uni.previewImage({ urls, current: urls[index] })
}

/* ---------------- 生命周期 ---------------- */

onLoad((options: any) => {
    orderId.value = Number(options?.order_id || 0)
    void load()
})
</script>

<style lang="scss" scoped>
.stage {
    --wd-bg: #08080b;
    --wd-panel: #101016;
    --wd-panel-2: #16161e;
    --wd-gold: #d6b26e;
    --wd-gold-fill: rgba(214, 178, 110, 0.14);
    --wd-gold-line: rgba(214, 178, 110, 0.32);
    --wd-green: #34d399;
    --wd-amber: #f59e0b;
    --wd-red: #ef4444;
    --wd-ivory: #f6efe2;
    --wd-ivory-2: rgba(246, 239, 226, 0.66);
    --wd-ivory-3: rgba(246, 239, 226, 0.4);
    --wd-line: rgba(246, 239, 226, 0.1);

    min-height: 100vh;
    box-sizing: border-box;
    padding-left: 32rpx;
    padding-right: 32rpx;
    background-color: #08080b;
    background:
        radial-gradient(120% 40% at 50% 0%, rgba(214, 178, 110, 0.1) 0%, rgba(8, 8, 11, 0) 60%),
        linear-gradient(180deg, #0d0d12 0%, var(--wd-bg) 28%, var(--wd-bg) 100%);
    color: var(--wd-ivory);
}

/* ========== 加载 / 异常 ========== */
.state {
    padding-top: 40rpx;

    &--center {
        display: flex;
        flex-direction: column;
        align-items: center;
        padding-top: 220rpx;
    }

    &__sk {
        border-radius: 24rpx;
        background: rgba(246, 239, 226, 0.06);

        &--title {
            height: 140rpx;
        }

        &--panel {
            height: 260rpx;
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

    &__eyebrow {
        display: block;
        font-family: var(--font-serif);
        font-size: var(--fs-18);
        letter-spacing: 0.28em;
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
}

/* ========== 顶部固定切换与避讳 ========== */
.topdock {
    position: sticky;
    z-index: 40;
    margin: 20rpx -32rpx 0;
    padding: 12rpx 32rpx;
    background: rgba(8, 8, 11, 0.92);
    backdrop-filter: blur(20px);
}

.switch {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 8rpx;
    padding: 8rpx;
    border-radius: var(--r-pill);
    border: 1rpx solid var(--wd-line);
    background: rgba(255, 255, 255, 0.03);

    &__item {
        padding: 16rpx 0;
        border-radius: var(--r-pill);
        text-align: center;
        transition: background 0.2s ease;

        &.is-on {
            background: linear-gradient(135deg, #ecd49c 0%, #c9a35c 100%);
            box-shadow: 0 0 24rpx rgba(214, 178, 110, 0.28);

            .switch__text {
                color: #1a1510;
            }
        }
    }

    &__text {
        font-size: var(--fs-22);
        font-weight: var(--fw-medium);
        color: var(--wd-ivory-2);
    }
}

.taboo {
    margin-top: 12rpx;
    padding: 18rpx 20rpx;
    border-radius: 18rpx;
    border: 1rpx solid rgba(239, 68, 68, 0.55);
    background: linear-gradient(180deg, rgba(80, 12, 12, 0.92) 0%, rgba(40, 8, 8, 0.94) 100%);
    box-shadow: 0 0 30rpx rgba(239, 68, 68, 0.18);

    &__head {
        display: flex;
        align-items: center;
        gap: 10rpx;
    }

    &__dot {
        width: 12rpx;
        height: 12rpx;
        border-radius: var(--r-pill);
        background: #fca5a5;
        box-shadow: 0 0 14rpx rgba(239, 68, 68, 0.9);
        animation: taboo-blink 1.6s ease-in-out infinite;
    }

    &__label {
        font-size: var(--fs-19);
        letter-spacing: 0.1em;
        color: #fecaca;
    }

    &__row {
        margin-top: 10rpx;
    }

    &__title {
        display: block;
        font-family: var(--font-serif);
        font-size: var(--fs-27);
        font-weight: var(--fw-medium);
        color: #fff1f1;
    }

    &__content {
        display: block;
        margin-top: 4rpx;
        font-size: var(--fs-20);
        line-height: var(--lh-body);
        color: rgba(254, 226, 226, 0.82);
    }
}

@keyframes taboo-blink {
    0%,
    100% {
        opacity: 1;
    }
    50% {
        opacity: 0.35;
    }
}

/* ========== 主持人视角 ========== */
.mc {
    margin-top: var(--sp-3);
}

.names {
    padding: 30rpx 26rpx 24rpx;
    border-radius: 26rpx;
    border: 1rpx solid var(--wd-gold-line);
    background:
        radial-gradient(120% 100% at 30% 0%, rgba(214, 178, 110, 0.14) 0%, rgba(16, 16, 22, 0) 62%),
        var(--wd-panel);
    box-shadow: 0 20rpx 60rpx rgba(0, 0, 0, 0.4);

    &__row {
        display: flex;
        align-items: flex-start;
        gap: 18rpx;
    }

    &__block {
        flex: 1;
        min-width: 0;

        &--right {
            text-align: right;
        }
    }

    &__label {
        display: block;
        font-size: var(--fs-18);
        letter-spacing: 0.2em;
        color: var(--wd-gold);
    }

    &__name {
        display: block;
        margin-top: 10rpx;
        font-family: var(--font-serif);
        font-size: var(--fs-58);
        font-weight: var(--fw-medium);
        line-height: 1.1;
        color: var(--wd-ivory);
    }

    &__pinyin {
        display: block;
        margin-top: 8rpx;
        font-family: var(--font-serif);
        font-size: var(--fs-23);
        letter-spacing: 0.08em;
        color: var(--wd-ivory-2);
    }

    &__amp {
        align-self: center;
        padding-top: 26rpx;
        font-family: var(--font-serif);
        font-size: var(--fs-30);
        color: var(--wd-gold);
    }

    &__parents {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 14rpx;
        margin-top: 24rpx;
        padding-top: 20rpx;
        border-top: 1rpx solid var(--wd-line);
    }
}

.parent {
    &__label {
        display: block;
        font-size: var(--fs-18);
        color: var(--wd-ivory-3);
    }

    &__value {
        display: block;
        margin-top: 6rpx;
        font-size: var(--fs-25);
        color: var(--wd-ivory);
    }
}

.vip {
    margin-top: 16rpx;
    padding: 22rpx;
    border-radius: 22rpx;
    border: 1rpx solid var(--wd-line);
    background: var(--wd-panel);

    &__title {
        display: block;
        font-size: var(--fs-19);
        letter-spacing: 0.16em;
        color: var(--wd-gold);
    }

    &__list {
        margin-top: 14rpx;
    }

    &__item {
        display: flex;
        align-items: baseline;
        flex-wrap: wrap;
        gap: 12rpx;
        padding: 8rpx 0;
    }

    &__name {
        font-family: var(--font-serif);
        font-size: var(--fs-30);
        color: var(--wd-ivory);
    }

    &__role {
        font-size: var(--fs-20);
        color: var(--wd-ivory-2);
    }

    &__pinyin {
        font-family: var(--font-serif);
        font-size: var(--fs-22);
        letter-spacing: 0.06em;
        color: var(--wd-gold);
    }
}

.live-card {
    margin-top: 16rpx;
    padding: 26rpx 24rpx;
    border-radius: 26rpx;
    border: 1rpx solid var(--wd-gold-line);
    background: linear-gradient(180deg, rgba(24, 21, 15, 0.94) 0%, rgba(13, 13, 18, 0.96) 100%);
    box-shadow: 0 24rpx 70rpx rgba(0, 0, 0, 0.45);

    &__head {
        display: flex;
        flex-direction: column;
        gap: 12rpx;
    }

    &__tag {
        align-self: flex-start;
        padding: 6rpx 16rpx;
        border-radius: var(--r-pill);
        background: var(--wd-gold);
    }

    &__tag-text {
        font-family: var(--font-serif);
        font-size: var(--fs-18);
        letter-spacing: 0.1em;
        color: #1a1510;
    }

    &__title {
        font-family: var(--font-serif);
        font-size: var(--fs-42);
        font-weight: var(--fw-medium);
        line-height: var(--lh-tight);
        color: var(--wd-ivory);
    }

    &__action {
        display: block;
        margin-top: 12rpx;
        font-size: var(--fs-22);
        line-height: var(--lh-body);
        color: var(--wd-ivory-2);
    }

    &__design {
        margin-top: 18rpx;
        padding: 20rpx;
        border-radius: 18rpx;
        border-left: 6rpx solid var(--wd-gold);
        background: rgba(214, 178, 110, 0.07);
    }

    &__design-label {
        display: block;
        font-size: var(--fs-18);
        letter-spacing: 0.14em;
        color: var(--wd-gold);
    }

    &__design-text {
        display: block;
        margin-top: 10rpx;
        font-family: var(--font-serif);
        font-size: var(--fs-30);
        line-height: var(--lh-loose);
        color: var(--wd-ivory);
    }

    &__quiet {
        display: block;
        margin-top: 18rpx;
        font-size: var(--fs-20);
        color: var(--wd-ivory-3);
    }

    &__next {
        display: flex;
        align-items: center;
        gap: 14rpx;
        margin-top: 20rpx;
        padding-top: 18rpx;
        border-top: 1rpx solid var(--wd-line);
        min-width: 0;
    }

    &__next-label {
        flex: none;
        font-size: var(--fs-18);
        letter-spacing: 0.14em;
        color: var(--wd-amber);
    }

    &__next-title {
        flex: 1;
        min-width: 0;
        font-size: var(--fs-23);
        color: var(--wd-ivory-2);
    }

    &__ops {
        display: flex;
        gap: 14rpx;
        margin-top: 20rpx;
    }
}

.pill-btn {
    flex: 1;
    padding: 22rpx 0;
    border-radius: var(--r-pill);
    border: 1rpx solid var(--wd-line);
    background: rgba(255, 255, 255, 0.04);
    text-align: center;

    &--gold {
        border-color: transparent;
        background: linear-gradient(135deg, #ecd49c 0%, #c9a35c 100%);
        box-shadow: 0 0 28rpx rgba(214, 178, 110, 0.26);
    }

    &.is-off {
        opacity: 0.4;
    }

    &__text {
        font-size: var(--fs-xs);
        font-weight: var(--fw-semibold);
        color: var(--wd-ivory);

        &--dark {
            color: #1a1510;
        }
    }
}

.vow-btn {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 12rpx;
    margin-top: 16rpx;
    padding: 20rpx 0;
    border-radius: 18rpx;
    border: 1rpx dashed var(--wd-gold-line);
    background: rgba(214, 178, 110, 0.06);
    color: var(--wd-gold);

    &__text {
        font-size: var(--fs-22);
        color: var(--wd-gold);
    }
}

/* ========== 管家视角 ========== */
.butler {
    margin-top: var(--sp-3);
}

.shift {
    padding: 24rpx;
    border-radius: 24rpx;
    border: 1rpx solid rgba(245, 158, 11, 0.36);
    background: linear-gradient(180deg, rgba(34, 25, 12, 0.92) 0%, rgba(18, 16, 12, 0.94) 100%);

    &__head {
        display: flex;
        flex-direction: column;
        gap: 8rpx;
    }

    &__title {
        font-family: var(--font-serif);
        font-size: var(--fs-30);
        font-weight: var(--fw-medium);
        color: #f7e2b8;
    }

    &__from {
        font-size: var(--fs-19);
        color: rgba(247, 226, 184, 0.6);
    }

    &__ops {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        gap: 12rpx;
        margin-top: 18rpx;
    }

    &__btn {
        padding: 20rpx 0;
        border-radius: 16rpx;
        border: 1rpx solid rgba(245, 158, 11, 0.4);
        background: rgba(245, 158, 11, 0.14);
        text-align: center;

        &.is-back {
            border-color: var(--wd-gold-line);
            background: rgba(214, 178, 110, 0.08);
        }

        &.is-busy {
            opacity: 0.5;
        }
    }

    &__btn-text {
        font-family: var(--font-serif);
        font-size: var(--fs-27);
        color: #f3c26b;
    }
}

.block {
    margin-top: 20rpx;
    padding: 24rpx 22rpx;
    border-radius: 24rpx;
    border: 1rpx solid var(--wd-line);
    background: var(--wd-panel);

    &__head {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        gap: 16rpx;
    }

    &__title {
        font-family: var(--font-serif);
        font-size: var(--fs-30);
        font-weight: var(--fw-medium);
        color: var(--wd-ivory);
    }

    &__meta {
        flex: none;
        font-size: var(--fs-19);
        color: var(--wd-ivory-3);
    }
}

.timeline {
    margin-top: 16rpx;
}

.node {
    display: flex;
    align-items: flex-start;
    gap: 14rpx;
    padding: 18rpx 0;
    border-bottom: 1rpx solid rgba(246, 239, 226, 0.06);

    &:last-child {
        border-bottom: 0;
    }

    &.is-from {
        margin: 0 -12rpx;
        padding-left: 12rpx;
        padding-right: 12rpx;
        border-radius: 14rpx;
        background: rgba(214, 178, 110, 0.08);
    }

    &.is-done {
        .node__title {
            color: var(--wd-ivory-3);
            text-decoration: line-through;
        }

        .node__effective {
            color: var(--wd-green);
        }
    }

    &__check {
        flex: none;
        width: 44rpx;
        height: 44rpx;
        margin-top: 2rpx;
        border-radius: var(--r-pill);
        border: 2rpx solid rgba(246, 239, 226, 0.22);
        display: flex;
        align-items: center;
        justify-content: center;
        color: #1a1510;

        &.is-on {
            border-color: var(--wd-green);
            background: var(--wd-green);
        }
    }

    &__time {
        flex: none;
        width: 116rpx;
        display: flex;
        flex-direction: column;
        gap: 6rpx;
    }

    &__effective {
        font-family: var(--font-serif);
        font-size: var(--fs-26);
        color: var(--wd-ivory);
    }

    &__delay {
        align-self: flex-start;
        padding: 2rpx 10rpx;
        border-radius: 8rpx;
        background: rgba(245, 158, 11, 0.16);
        font-size: var(--fs-17);
        color: #f3c26b;
    }

    &__main {
        flex: 1;
        min-width: 0;
    }

    &__title {
        display: block;
        font-size: var(--fs-25);
        color: var(--wd-ivory);
    }

    &__loc {
        display: block;
        margin-top: 4rpx;
        font-size: var(--fs-19);
        color: var(--wd-ivory-2);
    }

    &__tip {
        display: block;
        margin-top: 4rpx;
        font-size: var(--fs-18);
        color: var(--wd-gold);
    }

    &__ops {
        flex: none;
        display: flex;
        flex-direction: column;
        align-items: flex-end;
        gap: 8rpx;
    }

    &__mini {
        min-width: 44rpx;
        padding: 8rpx;
        border-radius: 12rpx;
        border: 1rpx solid var(--wd-line);
        display: flex;
        align-items: center;
        justify-content: center;
        color: var(--wd-ivory-2);

        &--text {
            padding: 8rpx 12rpx;
        }
    }

    &__mini-text {
        font-size: var(--fs-17);
        color: var(--wd-ivory-2);
    }
}

.dial-list {
    margin-top: 14rpx;
}

.dial-row {
    display: flex;
    align-items: center;
    gap: 14rpx;
    padding: 16rpx 0;
    border-bottom: 1rpx solid rgba(246, 239, 226, 0.06);

    &:last-child {
        border-bottom: 0;
    }

    &__avatar {
        flex: none;
        width: 68rpx;
        height: 68rpx;
        border-radius: var(--r-pill);
        background: var(--wd-panel-2);

        &--text {
            display: flex;
            align-items: center;
            justify-content: center;
            border: 1rpx solid var(--wd-gold-line);
            background: var(--wd-gold-fill);
        }
    }

    &__initial {
        font-family: var(--font-serif);
        font-size: var(--fs-27);
        color: var(--wd-gold);
    }

    &__main {
        flex: 1;
        min-width: 0;
    }

    &__name {
        display: block;
        font-size: var(--fs-25);
        font-weight: var(--fw-medium);
        color: var(--wd-ivory);
    }

    &__role {
        display: block;
        margin-top: 4rpx;
        font-size: var(--fs-19);
        color: var(--wd-ivory-3);
    }

    &__btn {
        flex: none;
        display: flex;
        align-items: center;
        gap: 6rpx;
        padding: 12rpx 20rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid var(--wd-gold-line);
        background: var(--wd-gold-fill);
        color: var(--wd-gold);
    }

    &__btn-text {
        font-size: var(--fs-19);
        color: var(--wd-gold);
    }
}

.memorial {
    &__status {
        flex: none;
        padding: 4rpx 14rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid var(--wd-line);
        font-size: var(--fs-18);
        color: var(--wd-ivory-3);

        &.is-draft {
            border-color: rgba(245, 158, 11, 0.4);
            background: rgba(245, 158, 11, 0.12);
            color: #f3c26b;
        }

        &.is-published {
            border-color: rgba(52, 211, 153, 0.4);
            background: rgba(52, 211, 153, 0.12);
            color: var(--wd-green);
        }
    }

    &__desc {
        display: block;
        margin-top: 10rpx;
        font-size: var(--fs-19);
        line-height: var(--lh-body);
        color: var(--wd-ivory-3);
    }

    &__photos {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 10rpx;
        margin-top: 16rpx;
    }

    &__photo {
        position: relative;
        padding-top: 100%;
        border-radius: 14rpx;
        overflow: hidden;
        background: var(--wd-panel-2);
    }

    &__img {
        position: absolute;
        top: 0;
        left: 0;
        width: 100%;
        height: 100%;
    }

    &__add {
        position: relative;
        padding-top: 100%;
        border-radius: 14rpx;
        border: 1rpx dashed var(--wd-gold-line);
        background: rgba(214, 178, 110, 0.05);
        color: var(--wd-gold);

        &.is-busy {
            opacity: 0.55;
        }
    }

    &__add-inner {
        position: absolute;
        top: 0;
        left: 0;
        right: 0;
        bottom: 0;
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        gap: 8rpx;
    }

    &__add-text {
        font-size: var(--fs-17);
        text-align: center;
        color: var(--wd-ivory-3);
    }

    &__ops {
        display: flex;
        gap: 12rpx;
        margin-top: 18rpx;
    }

    &__btn {
        flex: 1;
        padding: 20rpx 0;
        border-radius: var(--r-pill);
        border: 1rpx solid var(--wd-gold-line);
        background: rgba(214, 178, 110, 0.08);
        text-align: center;

        &--gold {
            border-color: transparent;
            background: linear-gradient(135deg, #ecd49c 0%, #c9a35c 100%);
        }

        &.is-busy {
            opacity: 0.55;
        }
    }

    &__btn-text {
        font-size: var(--fs-20);
        font-weight: var(--fw-medium);
        color: var(--wd-gold);

        &--dark {
            color: #1a1510;
        }
    }
}

/* ========== 督导视角 ========== */
.director {
    margin-top: var(--sp-3);
}

.quick {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 14rpx;

    &__act {
        min-height: 176rpx;
        padding: 22rpx;
        box-sizing: border-box;
        border-radius: 22rpx;
        border: 1rpx solid var(--wd-line);
        background: var(--wd-panel);
        display: flex;
        flex-direction: column;
        gap: 8rpx;
        color: var(--wd-ivory);

        &--gold {
            border-color: var(--wd-gold-line);
            background:
                radial-gradient(120% 90% at 30% 0%, rgba(214, 178, 110, 0.18) 0%, rgba(16, 16, 22, 0) 62%),
                var(--wd-panel);
            color: var(--wd-gold);
        }

        &.is-busy {
            opacity: 0.6;
        }
    }

    &__title {
        font-size: var(--fs-25);
        font-weight: var(--fw-medium);
        color: inherit;
    }

    &__sub {
        font-size: var(--fs-18);
        color: var(--wd-ivory-3);
    }
}

.pad-code {
    margin-top: 16rpx;
    padding: 24rpx;
    border-radius: 24rpx;
    border: 1rpx solid var(--wd-gold-line);
    background: linear-gradient(180deg, rgba(30, 25, 14, 0.94) 0%, rgba(14, 14, 19, 0.96) 100%);
    text-align: center;

    &__label {
        display: block;
        font-size: var(--fs-18);
        letter-spacing: 0.16em;
        color: var(--wd-ivory-3);
    }

    &__digits {
        display: flex;
        flex-wrap: nowrap;
        justify-content: center;
        gap: 8rpx;
        margin-top: 16rpx;
    }

    &__digit {
        flex: none;
        width: 64rpx;
        height: 84rpx;
        line-height: 84rpx;
        border-radius: 14rpx;
        border: 1rpx solid var(--wd-gold-line);
        background: rgba(8, 8, 11, 0.7);
        font-family: var(--font-serif);
        font-size: var(--fs-44);
        color: var(--wd-gold);
    }

    &__expire {
        display: block;
        margin-top: 14rpx;
        font-size: var(--fs-19);
        color: var(--wd-ivory-3);
    }
}

.cue-card {
    margin-top: 20rpx;
    padding: 24rpx 22rpx;
    border-radius: 24rpx;
    border: 1rpx solid rgba(245, 158, 11, 0.36);
    background: rgba(26, 21, 12, 0.9);

    &__head {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
    }

    &__title {
        font-family: var(--font-serif);
        font-size: var(--fs-30);
        font-weight: var(--fw-medium);
        color: #f7e2b8;
    }

    &__live {
        font-family: var(--font-serif);
        font-size: var(--fs-22);
        color: var(--wd-amber);
    }
}

.cue-block {
    margin-top: 18rpx;
    padding-top: 16rpx;
    border-top: 1rpx solid rgba(245, 158, 11, 0.18);

    &--next {
        border-top-color: rgba(246, 239, 226, 0.08);
    }

    &__label {
        display: block;
        font-size: var(--fs-20);
        color: rgba(247, 226, 184, 0.78);
    }

    &__chips {
        display: flex;
        flex-wrap: wrap;
        gap: 10rpx;
        margin-top: 12rpx;
    }

    &__quiet {
        display: block;
        margin-top: 10rpx;
        font-size: var(--fs-19);
        color: var(--wd-ivory-3);
    }
}

.cue-chip {
    padding: 8rpx 14rpx;
    border-radius: 10rpx;
    font-size: var(--fs-18);
    line-height: var(--lh-body);

    &.is-standby {
        border: 1rpx solid rgba(245, 158, 11, 0.3);
        background: rgba(245, 158, 11, 0.12);
        color: #f3c26b;
    }

    &.is-light {
        border: 1rpx solid rgba(96, 165, 250, 0.3);
        background: rgba(96, 165, 250, 0.12);
        color: #93c5fd;
    }

    &.is-mic {
        border: 1rpx solid rgba(52, 211, 153, 0.3);
        background: rgba(52, 211, 153, 0.12);
        color: var(--wd-green);
    }

    &.is-prop {
        border: 1rpx solid var(--wd-gold-line);
        background: var(--wd-gold-fill);
        color: var(--wd-gold);
    }
}

.props {
    margin-top: 14rpx;
}

.prop {
    padding: 18rpx 0;
    border-bottom: 1rpx solid rgba(246, 239, 226, 0.06);

    &:last-child {
        border-bottom: 0;
    }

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
        margin-top: 8rpx;
    }

    &__meta-text {
        font-size: var(--fs-18);
        color: var(--wd-ivory-3);
    }

    &__dial {
        display: inline-flex;
        align-items: center;
        gap: 6rpx;
        margin-top: 12rpx;
        padding: 8rpx 16rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid var(--wd-line);
        color: var(--wd-ivory-2);
    }

    &__dial-text {
        font-size: var(--fs-18);
        color: var(--wd-ivory-2);
    }

    &__return {
        display: flex;
        align-items: center;
        gap: 12rpx;
        margin-top: 14rpx;
    }

    &__input {
        flex: 1;
        min-width: 0;
        height: 68rpx;
        padding: 0 16rpx;
        border-radius: 12rpx;
        border: 1rpx solid var(--wd-line);
        background: rgba(8, 8, 11, 0.6);
        font-size: var(--fs-22);
        color: var(--wd-ivory);
    }

    &__ops {
        display: flex;
        gap: 12rpx;
        margin-top: 14rpx;
    }

    &__btn {
        min-width: 140rpx;
        padding: 12rpx 24rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid var(--wd-gold-line);
        background: var(--wd-gold-fill);
        text-align: center;

        &--gold {
            border-color: transparent;
            background: linear-gradient(135deg, #ecd49c 0%, #c9a35c 100%);
        }

        &--ghost {
            border-color: var(--wd-line);
            background: transparent;
        }

        &.is-busy {
            opacity: 0.55;
        }
    }

    &__btn-text {
        font-size: var(--fs-20);
        color: var(--wd-gold);

        &--dark {
            color: #1a1510;
        }
    }
}

/* ========== 留白 / 空态 ========== */
.empty-text {
    display: block;
    padding: 34rpx 0 12rpx;
    font-size: var(--fs-20);
    color: var(--wd-ivory-3);
    text-align: center;
}

.foot-space {
    height: calc(80rpx + var(--safe-bottom));
}

/* ========== 致辞兜底抽屉 ========== */
.sheet {
    /* 抽屉挂在 .stage 之外，深色变量需在本作用域重新声明 */
    --wd-panel: #101016;
    --wd-panel-2: #16161e;
    --wd-gold: #d6b26e;
    --wd-gold-line: rgba(214, 178, 110, 0.32);
    --wd-ivory: #f6efe2;
    --wd-ivory-2: rgba(246, 239, 226, 0.66);
    --wd-ivory-3: rgba(246, 239, 226, 0.4);
    --wd-line: rgba(246, 239, 226, 0.1);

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
        background: rgba(0, 0, 0, 0.7);
    }

    &__panel {
        position: relative;
        width: 100%;
        max-height: 80vh;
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
        max-height: 60vh;
    }

    &__space {
        height: var(--sp-4);
    }
}

.speeches {
    padding: 0 var(--sp-3);
}

.speech {
    margin-bottom: 14rpx;
    padding: 20rpx;
    border-radius: 20rpx;
    border: 1rpx solid var(--wd-line);
    background: var(--wd-panel-2);

    &__head {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        gap: 12rpx;
    }

    &__role {
        font-family: var(--font-serif);
        font-size: var(--fs-27);
        color: var(--wd-gold);
    }

    &__speaker {
        font-size: var(--fs-19);
        color: var(--wd-ivory-3);
    }

    &__content {
        display: block;
        margin-top: 12rpx;
        font-size: var(--fs-23);
        line-height: var(--lh-loose);
        color: var(--wd-ivory);
        white-space: pre-wrap;
    }

    &__empty {
        display: block;
        margin-top: 12rpx;
        font-size: var(--fs-20);
        color: var(--wd-ivory-3);
    }

    &__images {
        display: flex;
        flex-wrap: wrap;
        gap: 10rpx;
        margin-top: 14rpx;
    }

    &__image {
        width: 148rpx;
        height: 148rpx;
        border-radius: 12rpx;
        overflow: hidden;
        background: rgba(8, 8, 11, 0.6);
    }

    &__img {
        width: 100%;
        height: 100%;
    }
}

.empty {
    margin: 0 var(--sp-3);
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
}

@media (prefers-reduced-motion: reduce) {
    .taboo__dot {
        animation: none;
    }
}
</style>
