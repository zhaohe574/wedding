<template>
    <!--
        11 新人问卷（设计稿 2999–3094） / 12 问卷已提交（3094–3165，同页状态）
        设计意图：让填问卷像聊天，不像交作业——每道题一句说明，进度与草稿让用户敢退出。

        三条实现口径：
        1. 可填条件 = can_submit===1 或 status ∈ [0,3]。只看 status===0 会让用户点开一次后再也交不了
           （后端把「点开」记为已查看）——这是契约测试明令禁止的写法。
        2. 评分题按后端 5 星渲染（F-32：后端无 1–10 刻度），设计稿的两端标注保留
        3. 草稿存本地（F-34：后端无草稿接口）；提交幂等键在成功前复用同一个
    -->
    <page-shell :title="detail.title_snapshot || '新人问卷'" bg="page" :show-back="true">
        <view v-if="loading" class="pad">
            <base-skeleton :rows="5" />
        </view>

        <base-empty
            v-else-if="error"
            status="error"
            :error-kind="view?.errorKind || 'unknown'"
            :error-text="view?.title"
            :desc="view?.desc"
            :primary-action="view?.primaryAction"
            fixed
            @primary="onPrimary"
            @retry="load"
        />

        <!-- 12 问卷已提交：同页状态，不新建页面 -->
        <view v-else-if="submitted && !reviewMode" class="done">
            <view class="done__seal">
                <brand-seal :size="123" round label="S" variant="light" />
            </view>
            <text class="done__title">问卷已提交</text>
            <text class="done__sub">
                {{ submittedTime ? `${submittedTime} 已提交` : '已提交' }} · 策划师会在 3
                个工作日内给出台本初稿
            </text>

            <view class="done__card">
                <view class="done__row">
                    <text class="done__k">问卷版本</text>
                    <text class="done__v t-num">第 {{ detail.version_no || 1 }} 版</text>
                </view>
                <view class="done__row">
                    <text class="done__k">已答题目</text>
                    <text class="done__v t-num">{{ questions.length }} 题</text>
                </view>
                <view v-if="detail.staff?.name || detail.staff_name" class="done__row done__row--last">
                    <text class="done__k">策划师</text>
                    <text class="done__v">{{ detail.staff?.name || detail.staff_name }}</text>
                </view>
            </view>

            <view class="done__acts">
                <base-button
                    text="查看我的答案"
                    variant="ghost"
                    size="lg"
                    @click="reviewMode = true"
                />
                <base-button text="返回" variant="ink" size="lg" @click="goBack" />
            </view>
        </view>

        <template v-else>
            <!-- 进度条 + 草稿状态 -->
            <view class="qbar">
                <view class="qbar__top">
                    <text class="qbar__text t-num">
                        已完成 <text class="qbar__num t-num">{{ answeredCount }}</text> /
                        {{ questions.length }} 题
                    </text>
                    <view class="qbar__draft">
                        <view class="qbar__dot" :class="{ 'is-off': !draftSaved }" />
                        <text class="qbar__draft-text">{{
                            draftSaved ? '草稿已保存' : '未保存'
                        }}</text>
                    </view>
                </view>
                <view class="qbar__track">
                    <view class="qbar__fill" :style="{ width: `${progress}%` }" />
                </view>
            </view>

            <view v-if="!editable" class="locked">
                <tn-icon name="tips" :size="24" class="ic-ink-3" />
                <text class="locked__text">{{ lockedText }}</text>
            </view>

            <!-- V11 P0-06 双人分体问卷切换（共同结构化档案 + 新郎专属 + 新娘专属） -->
            <view v-if="splitDetail" class="split-box">
                <view class="split-tabs">
                    <view
                        v-for="tab in SPLIT_TABS"
                        :key="tab.key"
                        class="split-tab"
                        :class="{ 'is-active': activeSplitTab === tab.key }"
                        hover-class="is-pressed"
                        @tap="activeSplitTab = tab.key"
                    >
                        <text class="split-tab__t">{{ tab.label }}</text>
                    </view>
                </view>

                <!-- 共同结构化资料（SSOT + 乐观并发锁） -->
                <view v-if="activeSplitTab === 'public'" class="split-card">
                    <view v-if="splitConflicts.length" class="split-conflict">
                        <text class="split-conflict__title">检测到另一半刚更新了以下字段</text>
                        <view v-for="c in splitConflicts" :key="c.field_key" class="split-conflict__row">
                            <text class="split-conflict__k">{{ conflictLabel(c.field_key) }}</text>
                            <text class="split-conflict__v">对方：{{ c.server_value || '空' }} ｜ 我：{{ c.client_value || '空' }}</text>
                        </view>
                        <view class="split-conflict__ops">
                            <base-button text="采用对方内容" variant="ghost" size="sm" :block="false" @click="applyServerConflict" />
                            <base-button text="保留我的覆盖" variant="ink" size="sm" :block="false" :loading="splitSaving" @click="saveSplit('public', true, true)" />
                        </view>
                    </view>

                    <base-input v-model="splitPublic['groom.name']" label="新郎姓名" placeholder="同步婚礼共同档案" :maxlength="30" />
                    <base-input v-model="splitPublic['bride.name']" label="新娘姓名" placeholder="同步婚礼共同档案" :maxlength="30" />
                    <base-input v-model="splitPublic['groom.parents']" label="男方父母称呼" placeholder="如：林爸爸、王妈妈" :maxlength="60" />
                    <base-input v-model="splitPublic['bride.parents']" label="女方父母称呼" placeholder="如：陈爸爸、李妈妈" :maxlength="60" />
                    <base-input v-model="splitPublic['venue.name']" label="婚宴场地" placeholder="酒店及宴会厅名称" :maxlength="80" />
                    <base-input v-model="splitPublic['ceremony.taboo']" label="婚礼避讳" placeholder="逗号分隔，直达主持人红线提示" :maxlength="200" />
                    <view class="split-card__ops">
                        <base-button text="存云草稿" variant="ghost" size="sm" :block="false" :loading="splitSaving" @click="saveSplit('public', true)" />
                        <base-button text="保存共同档案" variant="ink" size="sm" :block="false" :loading="splitSaving" @click="saveSplit('public', false)" />
                    </view>
                </view>

                <!-- 新郎 / 新娘专属个人页（含对伴侣保密开关 + 伴侣隔离态） -->
                <view v-else class="split-card">
                    <view v-if="currentPrivateBlocked" class="split-locked">
                        <tn-icon name="lock" :size="32" />
                        <text class="split-locked__t">对方已将此内容设为保密（惊喜模式），仅本人与获授权服务人员可见。</text>
                    </view>
                    <template v-else>
                        <view class="split-priv-row">
                            <view class="split-priv-row__body">
                                <text class="split-priv-row__title">对伴侣保密（惊喜模式）</text>
                                <text class="split-priv-row__sub">开启后另一半不可查看正文，换服务人员时须你本人重新授权</text>
                            </view>
                            <elastic-switch
                                :model-value="activeSplitTab === 'groom_private' ? splitSecret.groom : splitSecret.bride"
                                aria-label="对伴侣保密"
                                @change="onSecretToggle"
                            />
                        </view>
                        <form-field
                            label="想对另一半说的话 / 专属惊喜安排"
                            type="textarea"
                            layout="stack"
                            placeholder="写下你的个人故事、专属惊喜或给主持人的悄悄话"
                            :maxlength="500"
                            count
                            :model-value="activeSplitTab === 'groom_private' ? splitPrivate.groom.story : splitPrivate.bride.story"
                            @update:model-value="onPrivateStoryInput"
                        />
                        <view class="split-card__ops">
                            <base-button text="存云草稿" variant="ghost" size="sm" :block="false" :loading="splitSaving" @click="saveSplit(activeSplitTab, true)" />
                            <base-button text="提交专属回答" variant="ink" size="sm" :block="false" :loading="splitSaving" @click="saveSplit(activeSplitTab, false)" />
                        </view>
                    </template>
                </view>
            </view>

            <!-- 题目 -->
            <view v-for="(q, qi) in questions" :key="keyOf(q)" class="qblock">
                <view class="qblock__h">
                    <text class="qblock__idx">{{ String(qi + 1).padStart(2, '0') }}</text>
                    <text class="qblock__title">{{ q.title }}</text>
                    <text v-if="Number(q.required) === 1" class="qblock__req">必填</text>
                    <text v-else-if="q.type === 'multiple'" class="qblock__hint">可多选</text>
                </view>
                <text v-if="q.hint" class="qblock__note">{{ q.hint }}</text>

                <!-- 单选 -->
                <view v-if="q.type === 'single'" class="chips">
                    <view
                        v-for="opt in q.options || []"
                        :key="opt"
                        class="chip hit-88"
                        :class="{ 'is-on': answers[keyOf(q)] === opt, 'is-lock': !editable }"
                        hover-class="is-pressed"
                        @tap="pickSingle(q, opt)"
                    >
                        <text class="chip__text">{{ opt }}</text>
                    </view>
                </view>

                <!-- 多选 -->
                <view v-else-if="q.type === 'multiple'" class="chips">
                    <view
                        v-for="opt in q.options || []"
                        :key="opt"
                        class="chip hit-88"
                        :class="{ 'is-on': isPicked(q, opt), 'is-lock': !editable }"
                        hover-class="is-pressed"
                        @tap="toggleMulti(q, opt)"
                    >
                        <text class="chip__text">{{ opt }}</text>
                    </view>
                </view>

                <!-- 评分：后端固定 5 星（F-32），两端含义保留 -->
                <view v-else-if="q.type === 'rating'" class="score">
                    <view class="score__row">
                        <view
                            v-for="n in ratingMax(q)"
                            :key="n"
                            class="score__item hit-88"
                            :class="{ 'is-on': Number(answers[keyOf(q)] || 0) >= n }"
                            hover-class="is-pressed"
                            @tap="pickRating(q, n)"
                        >
                            <!-- 第 7 处评分星：未选星原 --c-line-strong 仅 1.60:1（看不出有几颗星）→ --c-ink-3，
                                 与 publish×2 / callback-detail / complaint-detail / ticket-detail / staff-detail 统一 -->
                            <tn-icon
                                :name="Number(answers[keyOf(q)] || 0) >= n ? 'star-fill' : 'star'"
                                :size="40"
                                class="ic-star"
                                :class="{ 'is-on': Number(answers[keyOf(q)] || 0) >= n }"
                            />
                        </view>
                    </view>
                    <view v-if="ratingLabels(q)" class="score__labels">
                        <text class="score__label">{{ ratingLabels(q)!.min }}</text>
                        <text class="score__label">{{ ratingLabels(q)!.max }}</text>
                    </view>
                </view>

                <!-- 长文本 / 短文本 -->
                <view v-else class="ta-wrap">
                    <textarea
                        :value="String(answers[keyOf(q)] || '')"
                        class="ta"
                        :disabled="!editable"
                        :maxlength="q.type === 'textarea' ? 500 : 60"
                        :placeholder="
                            q.placeholder || (q.type === 'textarea' ? '写几句就好' : '请输入')
                        "
                        placeholder-class="ta__ph"
                        :auto-height="q.type === 'textarea'"
                        @input="onTextInput(q, $event)"
                    />
                    <text v-if="q.type === 'textarea'" class="ta__count">
                        {{ String(answers[keyOf(q)] || '').length }} / 500
                    </text>
                </view>
            </view>

            <view class="qfoot">
                <text class="qfoot__text">问卷内容只用于台本编排，不会对外展示</text>
            </view>
        </template>

        <template #bottom>
            <!-- 吸底提交栏：未完成时把原因写在按钮上，不装死 -->
            <view v-if="!loading && !error && !submitted && editable" class="bar">
                <view class="bar__in">
                    <view class="bar__left">
                        <text class="bar__label">进度</text>
                        <text class="bar__value t-num"
                            >{{ answeredCount }} / {{ questions.length }}</text
                        >
                    </view>
                    <view
                        class="bar__btn"
                        :class="{ 'is-off': missingRequired.length > 0 }"
                        hover-class="is-pressed"
                        @tap="onSubmitTap"
                    >
                        <text class="bar__btn-text">
                            {{
                                submitting
                                    ? '提交中…'
                                    : missingRequired.length
                                    ? `还差 ${missingRequired.length} 题`
                                    : '提交问卷'
                            }}
                        </text>
                    </view>
                </view>
            </view>
            <app-toast />
        </template>
    </page-shell>
</template>

<script setup lang="ts">
/**
 * 新人问卷。
 *
 * 幂等：提交失败后重试必须复用同一个 idempotencyKey（请求层默认一次调用一个 key，
 * 「失败→再点一次」是两次调用，会拿到两个 key）。key 存在页面变量 + 本地，
 * 提交成功后才清。
 */
import { computed, reactive, ref, watch } from 'vue'
import { onLoad, onUnload } from '@dcloudio/uni-app'
import {
    getQuestionnaireDetail,
    saveSplitQuestionnaireSection,
    submitQuestionnaire
} from '@/api/questionnaire'
import { toast } from '@/composables/useToast'
import { resolveErrorView } from '@/utils/resolveErrorView'
import { report } from '@/platform/report'
import { preloadSubscribeTemplates, requestSubscribe } from '@/platform/subscribe'
import { remindBeforeOaAction } from '@/utils/oa-reminder'
import { haptic } from '@/utils/haptics'

const id = ref(0)
const detail = ref<any>({})
const questions = computed<any[]>(() =>
    Array.isArray(detail.value.questions) ? detail.value.questions : []
)
const loading = ref(true)
const rawError = ref<unknown>(null)
const error = computed(() => !!rawError.value)
const view = computed(() => resolveErrorView(rawError.value as any, { hasForm: true }))

const answers = reactive<Record<string, any>>({})
const submitting = ref(false)
const submitted = ref(false)
const reviewMode = ref(false)
const draftSaved = ref(false)
const submittedTime = ref('')

// V11 第三期：双人分体问卷状态
const SPLIT_TABS = [
    { key: 'public' as const, label: '共同资料' },
    { key: 'groom_private' as const, label: '新郎专属' },
    { key: 'bride_private' as const, label: '新娘专属' }
]
const splitDetail = ref<any>(null)
const activeSplitTab = ref<'public' | 'groom_private' | 'bride_private'>('public')
const splitSaving = ref(false)
const splitPublic = reactive<Record<string, string>>({
    'groom.name': '',
    'bride.name': '',
    'groom.parents': '',
    'bride.parents': '',
    'venue.name': '',
    'ceremony.taboo': ''
})
const splitPublicVersions = ref<Record<string, number>>({})
const splitConflicts = ref<any[]>([])
const splitPrivate = reactive({
    groom: { story: '' },
    bride: { story: '' }
})
const splitSecret = reactive({ groom: false, bride: false })
const currentPrivateBlocked = computed(() => {
    if (activeSplitTab.value === 'public') return false
    const sec = splitDetail.value?.sections?.[activeSplitTab.value]
    return Boolean(sec && sec.secret_from_partner && sec.can_view_content === false)
})

function syncSplitState(split: any) {
    splitDetail.value = split || null
    if (!split) return
    const prof = split.profile || {}
    const pub = split.sections?.public?.answers || {}
    splitPublic['groom.name'] = String(pub['groom.name'] ?? prof.groom_name ?? '')
    splitPublic['bride.name'] = String(pub['bride.name'] ?? prof.bride_name ?? '')
    splitPublic['groom.parents'] = String(pub['groom.parents'] ?? prof.groom_parents ?? '')
    splitPublic['bride.parents'] = String(pub['bride.parents'] ?? prof.bride_parents ?? '')
    splitPublic['venue.name'] = String(pub['venue.name'] ?? prof.venue_name ?? '')
    splitPublic['ceremony.taboo'] = String(
        pub['ceremony.taboo'] ?? (Array.isArray(prof.taboo_alerts) ? prof.taboo_alerts.join('，') : '')
    )
    splitPublicVersions.value = split.sections?.public?.field_versions || {}

    const gSec = split.sections?.groom_private
    if (gSec) {
        splitSecret.groom = Boolean(gSec.secret_from_partner)
        splitPrivate.groom.story = String(gSec.answers?.story ?? '')
    }
    const bSec = split.sections?.bride_private
    if (bSec) {
        splitSecret.bride = Boolean(bSec.secret_from_partner)
        splitPrivate.bride.story = String(bSec.answers?.story ?? '')
    }
}

function conflictLabel(k: string) {
    const map: Record<string, string> = {
        'groom.name': '新郎姓名',
        'bride.name': '新娘姓名',
        'groom.parents': '男方父母称呼',
        'bride.parents': '女方父母称呼',
        'venue.name': '婚宴场地',
        'ceremony.taboo': '婚礼避讳'
    }
    return map[k] || k
}

function onSecretToggle(val: boolean) {
    if (activeSplitTab.value === 'groom_private') splitSecret.groom = !!val
    else if (activeSplitTab.value === 'bride_private') splitSecret.bride = !!val
}

function onPrivateStoryInput(val: string) {
    if (activeSplitTab.value === 'groom_private') splitPrivate.groom.story = val
    else if (activeSplitTab.value === 'bride_private') splitPrivate.bride.story = val
}

function applyServerConflict() {
    for (const c of splitConflicts.value) {
        splitPublic[c.field_key] = String(c.server_value ?? '')
        splitPublicVersions.value[c.field_key] = Number(c.server_version || 0)
    }
    splitConflicts.value = []
    toast.info('已采用对方最新修改')
}

async function saveSplit(sectionKey: 'public' | 'groom_private' | 'bride_private', isDraft: boolean, forceOverwrite = false) {
    if (splitSaving.value || !id.value) return
    splitSaving.value = true
    try {
        const payloadAnswers =
            sectionKey === 'public'
                ? { ...splitPublic }
                : { story: sectionKey === 'groom_private' ? splitPrivate.groom.story : splitPrivate.bride.story }
        const res = await saveSplitQuestionnaireSection({
            id: id.value,
            section_key: sectionKey,
            answers: payloadAnswers,
            is_draft: isDraft,
            secret_from_partner:
                sectionKey === 'groom_private'
                    ? splitSecret.groom
                    : sectionKey === 'bride_private'
                      ? splitSecret.bride
                      : false,
            expected_field_versions: sectionKey === 'public' ? splitPublicVersions.value : undefined,
            force_overwrite: forceOverwrite
        })
        if (res?.conflict) {
            splitConflicts.value = Array.isArray(res.conflicts) ? res.conflicts : []
            if (res.server_field_versions) splitPublicVersions.value = res.server_field_versions
            toast.info('检测到并发修改，请核对保留项')
            return
        }
        splitConflicts.value = []
        if (sectionKey === 'public' && res?.field_versions) {
            splitPublicVersions.value = res.field_versions
        }
        toast.success(isDraft ? '云草稿已保存' : '分区内容已保存')
    } catch (e: any) {
        toast.error(e?.message || '保存失败')
    } finally {
        splitSaving.value = false
    }
}

let draftTimer: ReturnType<typeof setTimeout> | null = null
let idemKey = ''

const DRAFT_KEY = () => `q_draft_${id.value}`

/**
 * 可填条件：can_submit===1 或 status ∈ [0,3]（0=待填写，3=已查看；1=已填写，2=已取消，4=已过期）。
 * 后端把「点开」记为已查看（status=3），只认 status===0 会让用户点开一次后再也交不了。
 */
const editable = computed(() => {
    if (submitted.value || reviewMode.value) return false
    const d = detail.value || {}
    if (Number(d.can_submit) === 1) return true
    const st = Number(d.status)
    return [0, 3].includes(st)
})

const lockedText = computed(() => {
    const st = Number(detail.value?.status ?? -1)
    if (st === 2) return '这份问卷任务已取消，当前仅供查看'
    if (st === 4) return '这份问卷已过填写期限，当前仅供查看'
    return '这份问卷已提交，以下内容不可修改'
})

function keyOf(q: any) {
    return q.key || String(q.id)
}

function ratingMax(q: any) {
    const n = Number(q?.rating?.max || 0)
    return n > 0 ? n : 5
}

function ratingLabels(q: any) {
    const r = q?.rating
    if (!r) return null
    const min = r.min_label || '平静'
    const max = r.max_label || '热烈'
    return { min, max }
}

function isQuestionAnswered(q: any, value: any): boolean {
    if (q?.type === 'rating') {
        return Number(value || 0) >= 1
    }
    if (Array.isArray(value)) {
        return value.length > 0
    }
    return value !== undefined && value !== null && String(value).trim() !== ''
}

const answeredCount = computed(() => {
    let n = 0
    questions.value.forEach((q) => {
        if (isQuestionAnswered(q, answers[keyOf(q)])) n += 1
    })
    return n
})

const progress = computed(() => {
    const total = questions.value.length || 1
    return Math.min(100, Math.round((answeredCount.value / total) * 100))
})

/** 未完成的必填题（用于「还差 N 题」） */
const missingRequired = computed(() => {
    return questions.value.filter((q) => {
        if (Number(q.required) !== 1) return false
        return !isQuestionAnswered(q, answers[keyOf(q)])
    })
})

function onPrimary() {
    const kind = view.value?.primaryAction?.kind
    if (kind === 'retry' || kind === 'refresh') {
        load()
        return
    }
    if (kind === 'login') {
        uni.navigateTo({ url: '/pages/login/login' })
        return
    }
    if (kind === 'reselect' || kind === 'back') uni.navigateBack()
}

function pickSingle(q: any, opt: string) {
    if (!editable.value) return
    answers[keyOf(q)] = answers[keyOf(q)] === opt ? '' : opt
    onInput()
}

function isPicked(q: any, opt: string) {
    const v = answers[keyOf(q)]
    return Array.isArray(v) && v.includes(opt)
}

function toggleMulti(q: any, opt: string) {
    if (!editable.value) return
    const k = keyOf(q)
    const cur = Array.isArray(answers[k]) ? [...answers[k]] : []
    const i = cur.indexOf(opt)
    if (i > -1) cur.splice(i, 1)
    else {
        const max = Number(q.max_select || 0)
        if (max > 0 && cur.length >= max) {
            toast.info(`最多选 ${max} 项`)
            return
        }
        cur.push(opt)
    }
    answers[k] = cur
    onInput()
}

function pickRating(q: any, n: number) {
    if (!editable.value) return
    answers[keyOf(q)] = answers[keyOf(q)] === n ? 0 : n
    onInput()
}

/** 输入即存草稿（600ms 防抖），让用户随时敢退出 */
function onTextInput(q: any, e: any) {
    if (!editable.value) return
    answers[keyOf(q)] = e?.detail?.value ?? ''
    onInput()
}

function onInput() {
    if (draftTimer) clearTimeout(draftTimer)
    draftSaved.value = false
    draftTimer = setTimeout(() => {
        saveDraft()
    }, 600)
}

function saveDraft() {
    try {
        const payload: Record<string, any> = {}
        questions.value.forEach((q) => {
            const v = answers[keyOf(q)]
            if (isQuestionAnswered(q, v)) {
                payload[keyOf(q)] = v
            }
        })
        uni.setStorageSync(DRAFT_KEY(), { answers: payload, saved_at: Date.now() })
        draftSaved.value = true
    } catch {
        draftSaved.value = false
    }
}

function restoreDraft() {
    try {
        const saved: any = uni.getStorageSync(DRAFT_KEY())
        if (saved && saved.answers && typeof saved.answers === 'object') {
            Object.keys(saved.answers).forEach((k) => {
                answers[k] = saved.answers[k]
            })
            draftSaved.value = true
        }
    } catch {
        // 忽略损坏草稿
    }
}

async function load() {
    loading.value = true
    rawError.value = null
    try {
        const res: any = await getQuestionnaireDetail({ id: id.value })
        detail.value = res || {}
        syncSplitState(detail.value.split)
        submittedTime.value = detail.value.submitted_time || detail.value.submit_time || ''

        // 已提交（status=1）：进入 12 屏状态，答案直接展示（不可编辑）
        const st = Number(detail.value.status)
        const snap = detail.value.answer
        if (snap && Array.isArray(snap.answers) && snap.answers.length) {
            snap.answers.forEach((a: any) => {
                answers[a.key] = a.value
            })
        }
        submitted.value = st === 1

        // 初始化答案容器
        questions.value.forEach((q) => {
            const k = keyOf(q)
            if (answers[k] === undefined) answers[k] = q.type === 'multiple' ? [] : ''
        })

        // 未提交时恢复本地草稿
        if (!submitted.value) restoreDraft()
    } catch (e) {
        rawError.value = e
        report('api_error', { endpoint: 'couple_questionnaire.detail', message: '问卷加载失败' })
    } finally {
        loading.value = false
    }
}

function onSubmitTap() {
    if (submitting.value) return
    if (missingRequired.value.length) {
        const first = questions.value.findIndex((q) => missingRequired.value.includes(q))
        toast.info(`请先完成第 ${first + 1} 题`)
        return
    }
    doSubmit()
}

async function doSubmit() {
    if (submitting.value) return
    submitting.value = true
    haptic('medium', 'q-submit')
    if (!idemKey) idemKey = `q-${id.value}-${Date.now()}`
    try {
        // 必填校验已在 onSubmitTap 通过：先同步拉起订阅授权（缓存由 onLoad 预热），
        // 再走服务号提醒，最后才提交。顺序不能反 —— requestSubscribe 必须在点击的同步栈内。
        await requestSubscribe(['questionnaire_update'])
        if (!(await remindBeforeOaAction())) return
        const payload = questions.value.map((q) => {
            const raw = answers[keyOf(q)]
            const value = q.type === 'rating' && Number(raw || 0) < 1 ? '' : raw
            return { key: keyOf(q), value }
        })
        await submitQuestionnaire({ id: id.value, answers: payload as any }, idemKey)
        // 成功才清草稿与幂等键
        try {
            uni.removeStorageSync(DRAFT_KEY())
        } catch {
            // 忽略
        }
        idemKey = ''
        submitted.value = true
        submittedTime.value = new Date().toISOString().slice(0, 16).replace('T', ' ')
        toast.success('提交成功')
    } catch (e: any) {
        // 失败保留 key，下次重试复用，避免重复提交
        toast.error(e?.message || '提交失败，请重试')
        report('api_error', { endpoint: 'couple_questionnaire.submit', message: '问卷提交失败' })
    } finally {
        submitting.value = false
    }
}

function goBack() {
    uni.navigateBack()
}

onLoad((options: any) => {
    id.value = Number(options?.id || 0)
    if (!id.value) {
        rawError.value = { code: 'PARAM', message: '缺少问卷 id' }
        loading.value = false
        return
    }
    // 提前预热模板缓存：用户点提交时 requestSubscribe 才能留在手势同步栈里
    void preloadSubscribeTemplates(['questionnaire_update'])
    load()
})

onUnload(() => {
    if (draftTimer) clearTimeout(draftTimer)
    // 离开前落一次草稿，避免最后 600ms 的输入丢失
    if (!submitted.value && editable.value) saveDraft()
})

watch(answeredCount, () => {
    // 答题变化后重新计时保存（onInput 已覆盖，这里兜住评分/多选路径）
})
</script>

<style lang="scss" scoped>
.pad {
    padding: var(--sp-4);
}

.qbar {
    padding: 26rpx 42rpx 0;

    &__top {
        display: flex;
        align-items: center;
        justify-content: space-between;
    }

    &__text {
        font-size: var(--fs-22);
        color: var(--c-ink-3);
    }

    &__num {
        font-family: var(--font-serif);
        font-size: var(--fs-md);
        color: var(--c-brand-text);
    }

    &__draft {
        display: flex;
        align-items: center;
        gap: 8rpx;
    }

    &__dot {
        width: 12rpx;
        height: 12rpx;
        border-radius: var(--r-pill);
        background: var(--c-success);

        &.is-off {
            background: var(--c-ink-3);
        }
    }

    &__draft-text {
        font-size: var(--fs-19);
        color: var(--c-ink-3);
    }

    &__track {
        margin-top: 14rpx;
        height: 6rpx;
        border-radius: var(--r-pill);
        background: var(--c-line);
        overflow: hidden;
    }

    &__fill {
        height: 100%;
        border-radius: var(--r-pill);
        background: var(--c-ink);
        transition: width 240ms var(--ease-out);
    }
}

.locked {
    display: flex;
    align-items: center;
    gap: 10rpx;
    margin: 22rpx 42rpx 0;
    padding: 16rpx 20rpx;
    border-radius: var(--r-sm);
    background: var(--c-surface-2);

    &__text {
        font-size: var(--fs-20);
        color: var(--c-ink-3);
    }
}

.qblock {
    margin: 26rpx 42rpx 0;
    padding: 26rpx;
    border-radius: var(--r-md);
    background: var(--c-surface);
    border: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-card);

    &__h {
        display: flex;
        align-items: baseline;
        gap: 10rpx;
    }

    &__idx {
        font-family: var(--font-serif);
        font-size: var(--fs-19);
        color: var(--c-brand-text);
        letter-spacing: 0.08em;
    }

    &__title {
        flex: 1;
        font-size: var(--fs-md);
        font-weight: var(--fw-semibold);
        color: var(--c-ink);
        line-height: var(--lh-body);
    }

    &__req {
        font-size: var(--fs-18);
        color: var(--c-danger);
        background: var(--c-danger-bg);
        padding: 4rpx 10rpx;
        border-radius: var(--r-xs);
        flex: none;
    }

    &__hint {
        font-size: var(--fs-18);
        color: var(--c-ink-3);
        flex: none;
    }

    &__note {
        display: block;
        margin-top: 10rpx;
        font-size: var(--fs-20);
        line-height: var(--lh-body);
        color: var(--c-ink-3);
    }
}

.chips {
    display: flex;
    flex-wrap: wrap;
    gap: 14rpx;
    margin-top: 18rpx;
}

.chip {
    padding: 14rpx 24rpx;
    border-radius: var(--r-pill);
    /* 可点控件边界（模板 @tap="pickSingle/toggleMulti" + hover-class + is-on）：
       原 --c-line-strong 对白底 1.60:1 不可见，按 chip-group 既有注释改 --c-control-border 3.77:1。
       注：此处在视觉侧清单之外，按主理人"可点块残留应归零"这条验收标准一并处理。 */
    border: 1rpx solid var(--c-control-border);
    background: var(--c-surface);
    box-sizing: border-box;
    transition:
        background-color var(--dur-base) var(--ease-out),
        border-color var(--dur-base) var(--ease-out),
        color var(--dur-base) var(--ease-out);

    &__text {
        font-size: var(--fs-23);
        color: var(--c-ink-2);
    }

    &.is-on {
        background: var(--c-active-bg);
        border-color: var(--c-active-border);

        .chip__text {
            color: var(--c-active-fg);
        }
    }

    &.is-lock {
        opacity: 0.72;
    }
}

.score {
    margin-top: 18rpx;

    &__row {
        display: flex;
        gap: 10rpx;
    }

    &__item {
        flex: none;
        padding: 4rpx;
    }

    &__labels {
        display: flex;
        justify-content: space-between;
        margin-top: 10rpx;
    }

    &__label {
        font-size: var(--fs-19);
        color: var(--c-ink-3);
    }
}

.ta-wrap {
    margin-top: 18rpx;
}

.ta {
    width: 100%;
    min-height: 120rpx;
    padding: 20rpx;
    border-radius: var(--r-sm);
    background: var(--c-surface-2);
    border: 1rpx solid var(--c-control-border);
    font-size: var(--fs-25);
    line-height: var(--lh-loose);
    color: var(--c-ink);
    box-sizing: border-box;

    &__ph {
        color: var(--c-ink-3);
    }

    &__count {
        display: block;
        margin-top: 8rpx;
        text-align: right;
        font-size: var(--fs-18);
        color: var(--c-ink-3);
    }
}

.qfoot {
    padding: 30rpx 42rpx 180rpx;
    text-align: center;

    &__text {
        font-size: var(--fs-19);
        color: var(--c-ink-3);
    }
}

.bar {
    position: fixed;
    left: 0;
    right: 0;
    bottom: 0;
    z-index: 90;
    padding: 16rpx 42rpx calc(16rpx + var(--safe-bottom));
    /* 浮层第三层表面 + 抽屉投影：底部操作区压在滚动内容之上仍能分层 */
    background: rgba(var(--c-surface-float-rgb), 0.94);
    backdrop-filter: blur(20px);
    border-top: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-sheet);
    box-sizing: border-box;

    &__in {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 20rpx;
    }

    &__left {
        display: flex;
        flex-direction: column;
    }

    &__label {
        font-size: var(--fs-18);
        color: var(--c-ink-3);
    }

    &__value {
        font-family: var(--font-serif);
        font-size: var(--fs-md);
        color: var(--c-ink);
    }

    &__btn {
        height: 88rpx;
        padding: 0 44rpx;
        border-radius: var(--r-pill);
        background: var(--c-action-bg);
        color: var(--c-action-fg);
        display: flex;
        align-items: center;
        justify-content: center;
        box-sizing: border-box;

        &-text {
            font-size: var(--fs-26);
            font-weight: var(--fw-medium);
            color: var(--c-action-fg);
        }

        &.is-off {
            background: var(--c-surface-2);

            .bar__btn-text {
                color: var(--c-ink-3);
            }
        }
    }
}

.done {
    padding: 60rpx 42rpx calc(40rpx + var(--safe-bottom));
    display: flex;
    flex-direction: column;
    align-items: center;

    &__seal {
        margin-bottom: 26rpx;
    }

    &__title {
        font-size: var(--fs-34);
        font-weight: var(--fw-semibold);
        color: var(--c-ink);
    }

    &__sub {
        margin-top: 14rpx;
        text-align: center;
        font-size: var(--fs-22);
        line-height: var(--lh-loose);
        color: var(--c-ink-3);
    }

    &__card {
        width: 100%;
        margin-top: 34rpx;
        padding: 8rpx 26rpx;
        border-radius: var(--r-md);
        background: var(--c-surface);
        border: 1rpx solid var(--c-card-border);
        box-shadow: var(--shadow-card);
    }

    &__row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        padding: 22rpx 0;
        border-bottom: 1rpx solid var(--c-line);

        &--last {
            border-bottom: 0;
        }
    }

    &__k {
        font-size: var(--fs-22);
        color: var(--c-ink-3);
    }

    &__v {
        font-size: var(--fs-23);
        color: var(--c-ink);
    }

    &__acts {
        width: 100%;
        margin-top: 34rpx;
        display: flex;
        flex-direction: column;
        gap: 16rpx;
    }
}

/* tn-icon 颜色工具类（本地 scoped 版）：tn-icon 的 color prop 不认 var()，
   颜色必须靠 CSS 落在图标根节点上再由内部 <text> 继承。 */
.ic-ink-3 {
    color: var(--c-ink-3);
}

/* 动态图标颜色：状态由父级/自身的 is-on 表达，颜色留在 CSS（tn-icon 的 color prop 不认 var()） */
.ic-star {
    color: var(--c-ink-3);
}
.ic-star.is-on {
    color: var(--c-warning);
}

/* v10 §3.13：减弱动效下选项直接换色，不做过渡 */
.split-box {
    margin: 0 var(--page-gutter) var(--sp-3);
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}
.split-tabs {
    display: flex;
    gap: var(--sp-1);
    padding: var(--sp-1);
    border-radius: var(--r-pill);
    background: var(--c-surface-2);
}
.split-tab {
    flex: 1;
    min-height: 72rpx;
    border-radius: var(--r-pill);
    display: flex;
    align-items: center;
    justify-content: center;
    &.is-active { background: var(--c-surface); box-shadow: var(--shadow-card); }
    &__t { font-size: var(--fs-xs); font-weight: var(--fw-semibold); color: var(--c-ink); }
}
.split-card {
    padding: var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-surface);
    border: 1rpx solid var(--c-line);
    box-shadow: var(--shadow-card);
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
    &__ops { display: flex; justify-content: flex-end; gap: var(--sp-2); margin-top: var(--sp-1); }
}
.split-conflict {
    padding: var(--sp-2);
    border-radius: var(--r-sm);
    background: var(--c-warning-bg);
    border: 1rpx solid var(--c-warning-border);
    color: var(--c-warning);
    display: flex;
    flex-direction: column;
    gap: var(--sp-1);
    &__title { font-size: var(--fs-md); font-weight: var(--fw-semibold); }
    &__k { font-size: var(--fs-xs); font-weight: var(--fw-medium); }
    &__v { display: block; font-size: var(--fs-xs); color: var(--c-ink-2); }
    &__ops { display: flex; gap: var(--sp-2); margin-top: var(--sp-1); }
}
.split-priv-row {
    display: flex; align-items: center; justify-content: space-between; gap: var(--sp-2);
    &__body { flex: 1; display: flex; flex-direction: column; gap: var(--sp-1); }
    &__title { font-size: var(--fs-md); font-weight: var(--fw-semibold); color: var(--c-ink); }
    &__sub { font-size: var(--fs-xs); color: var(--c-ink-3); line-height: var(--lh-body); }
}
.split-locked {
    padding: var(--sp-4) var(--sp-2);
    display: flex; flex-direction: column; align-items: center; gap: var(--sp-2); color: var(--c-ink-3);
    &__t { font-size: var(--fs-xs); text-align: center; line-height: var(--lh-body); }
}
@media (prefers-reduced-motion: reduce) {
    .chip {
        transition: none;
    }
}
</style>
