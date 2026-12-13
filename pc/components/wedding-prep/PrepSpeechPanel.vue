<template>
    <section class="speech-workbench">
        <aside class="slot-col">
            <div class="slot-list">
                <button
                    v-for="slot in slots"
                    :key="slot.speech_role"
                    type="button"
                    class="slot-card"
                    :class="{ 'is-active': slot.speech_role === activeRole }"
                    @click="selectRole(slot.speech_role)"
                >
                    <span class="slot-card__dot" :class="{ 'is-done': slot.submitted }" />
                    <span class="slot-card__body">
                        <span class="slot-card__label">{{ slot.role_label }}</span>
                        <span class="slot-card__meta">{{ slot.summary }}</span>
                    </span>
                    <span v-if="isDirty(slot.speech_role)" class="slot-card__dirty">未保存</span>
                </button>
            </div>

            <button type="button" class="copy-all" @click="copyAll">复制全部已填致辞</button>
        </aside>

        <section class="editor-col">
            <header class="editor-head">
                <div class="editor-head__title">
                    <h2>{{ activeSubmission.role_label }}</h2>
                    <span class="editor-head__stat">{{ charCount }} 字 · {{ readingTime }}</span>
                </div>
                <div class="editor-head__actions">
                    <button type="button" class="btn btn--ghost" @click="copyMyLink">
                        复制本人链接
                    </button>
                    <button type="button" class="btn btn--ghost" @click="openHandout">
                        打印大字手卡
                    </button>
                    <button type="button" class="btn btn--ghost" @click="drawerVisible = true">
                        参考范本
                    </button>
                    <button
                        type="button"
                        class="btn btn--gold"
                        :disabled="saving || !canSubmit"
                        @click="submit"
                    >
                        {{ saving ? '保存中…' : '保存提报' }}
                    </button>
                </div>
            </header>

            <label class="field">
                <span class="field__label">发言人</span>
                <input
                    v-model="draft.speaker_name"
                    class="field__input"
                    type="text"
                    maxlength="20"
                    placeholder="填写致辞人姓名"
                />
            </label>

            <div class="editor-body">
                <textarea
                    v-model="draft.content_text"
                    class="editor-text"
                    maxlength="2000"
                    spellcheck="false"
                    placeholder="在这里写下致辞与誓言，也可以先粘贴手机里的草稿…"
                />
                <span class="editor-body__count">{{ draft.content_text.length }}/2000</span>
            </div>

            <div class="photo-block">
                <div class="photo-block__head">
                    <span class="photo-block__title">手写稿照片</span>
                    <span class="photo-block__count">{{ draft.image_urls.length }}/6</span>
                </div>

                <div class="photo-grid">
                    <div
                        v-for="(url, index) in draft.image_urls"
                        :key="`${url}-${index}`"
                        class="photo-item"
                    >
                        <el-image
                            :src="url"
                            :preview-src-list="draft.image_urls"
                            :initial-index="index"
                            fit="cover"
                            class="photo-item__img"
                            preview-teleported
                        />
                        <button
                            type="button"
                            class="photo-item__remove"
                            aria-label="删除照片"
                            @click="removeImage(index)"
                        >
                            ×
                        </button>
                    </div>

                    <label
                        v-if="draft.image_urls.length < 6"
                        class="photo-add"
                        :class="{ 'is-busy': uploading }"
                        @dragover.prevent
                        @drop.prevent="onDrop"
                    >
                        <input type="file" accept="image/*" multiple hidden @change="onPick" />
                        <span class="photo-add__plus">+</span>
                        <span class="photo-add__text">{{ uploading ? '上传中…' : '拖拽或点击上传' }}</span>
                    </label>
                </div>
            </div>

            <p class="editor-shortcut">Ctrl / Cmd + S 快速保存</p>
        </section>

        <el-drawer v-model="drawerVisible" title="参考范本" size="420px" append-to-body>
            <div class="sample-list">
                <article v-for="sample in orderedSamples" :key="sample.id" class="sample-card">
                    <header class="sample-card__head">
                        <strong>{{ sample.tpl_name }}</strong>
                        <span v-if="matchesActiveRole(sample)" class="sample-card__match">本角色</span>
                    </header>
                    <p class="sample-card__text">{{ sampleContent(sample) || '暂无正文' }}</p>
                    <p v-if="sampleTips(sample)" class="sample-card__tips">{{ sampleTips(sample) }}</p>
                    <button
                        type="button"
                        class="btn btn--gold"
                        :disabled="!sampleContent(sample)"
                        @click="fillSample(sample)"
                    >
                        填入正文
                    </button>
                </article>
                <p v-if="!orderedSamples.length" class="sample-empty">暂无参考范本</p>
            </div>
        </el-drawer>

        <el-dialog
            v-model="handoutVisible"
            title="大字手卡"
            width="760px"
            append-to-body
            class="handout-dialog"
        >
            <div class="handout-toolbar">
                <el-radio-group v-model="handoutScope" size="small">
                    <el-radio-button label="current">仅当前一篇</el-radio-button>
                    <el-radio-button label="all">全部已填致辞</el-radio-button>
                </el-radio-group>
                <el-radio-group v-model="handoutPaper" size="small">
                    <el-radio-button label="a5">A5</el-radio-button>
                    <el-radio-button label="a4">A4</el-radio-button>
                </el-radio-group>
            </div>

            <div class="handout-preview">
                <div
                    class="handout-print-area handout-paper"
                    :class="handoutPaper === 'a4' ? 'is-a4' : 'is-a5'"
                >
                    <header class="handout-head">
                        <p class="handout-couple">{{ coupleTitle || '致辞手卡' }}</p>
                        <p v-if="serviceDate" class="handout-date">{{ serviceDate }}</p>
                    </header>

                    <article v-for="item in handoutItems" :key="item.role" class="handout-article">
                        <h3 class="handout-role">{{ item.role_label }}</h3>
                        <p class="handout-meta">
                            <span>发言人：{{ item.speaker || '待填写' }}</span>
                            <span>预计朗读 {{ item.reading_time }}</span>
                        </p>
                        <p v-for="(paragraph, index) in item.paragraphs" :key="index" class="handout-text">
                            {{ paragraph }}
                        </p>
                    </article>

                    <p v-if="!handoutItems.length" class="handout-empty">当前还没有可打印的致辞正文</p>
                </div>
            </div>

            <template #footer>
                <div class="dialog-foot">
                    <button type="button" class="btn" @click="handoutVisible = false">关闭</button>
                    <button type="button" class="btn btn--gold" :disabled="!handoutItems.length" @click="printHandout">
                        立即打印
                    </button>
                </div>
            </template>
        </el-dialog>
    </section>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { ElMessageBox } from 'element-plus'
import type {
    WeddingSpeechRole,
    WeddingSpeechSubmissionDto,
    WeddingDayPlanTplDto
} from '@shared/contracts'

interface SpeechDraft {
    speaker_name: string
    content_text: string
    image_urls: string[]
}

const ROLE_ORDER: WeddingSpeechRole[] = [
    'groom_vow',
    'bride_vow',
    'groom_parent',
    'bride_parent',
    'witness'
]

const ROLE_LABELS: Record<WeddingSpeechRole, string> = {
    groom_vow: '新郎誓言',
    bride_vow: '新娘誓言',
    groom_parent: '新郎父母致辞',
    bride_parent: '新娘父母致辞',
    witness: '证婚人致辞'
}

const props = defineProps<{
    submissions: Array<WeddingSpeechSubmissionDto & { role_label: string; submitted: boolean }>
    samples: WeddingDayPlanTplDto[]
    saving: boolean
    uploading: boolean
    uploadImage: (file: File) => Promise<string>
    initialRole?: WeddingSpeechRole | ''
    coupleTitle?: string
    serviceDate?: string
    shareBaseUrl?: string
}>()

const emit = defineEmits<{
    (
        e: 'save',
        payload: {
            speech_role: WeddingSpeechRole
            speaker_name: string
            content_text: string
            image_urls: string[]
        }
    ): void
    (e: 'notify', payload: { text: string; tone?: 'info' | 'success' | 'error' }): void
}>()

const activeRole = ref<WeddingSpeechRole>('groom_vow')
const drawerVisible = ref(false)
const handoutVisible = ref(false)
const handoutScope = ref<'current' | 'all'>('current')
const handoutPaper = ref<'a5' | 'a4'>('a5')
const drafts = reactive<Record<WeddingSpeechRole, SpeechDraft>>({} as Record<WeddingSpeechRole, SpeechDraft>)
const baselines = reactive<Record<WeddingSpeechRole, SpeechDraft>>({} as Record<WeddingSpeechRole, SpeechDraft>)

const draft = computed(() => drafts[activeRole.value])

const activeSubmission = computed(() => {
    const found = props.submissions.find((item) => item.speech_role === activeRole.value)
    return {
        role_label: found?.role_label || ROLE_LABELS[activeRole.value]
    }
})

const slots = computed(() =>
    ROLE_ORDER.map((role) => {
        const submission = props.submissions.find((item) => item.speech_role === role)
        const current = drafts[role]
        const speaker = (current?.speaker_name || submission?.speaker_name || '').trim()
        const chars = current ? current.content_text.trim().length : 0
        return {
            speech_role: role,
            role_label: submission?.role_label || ROLE_LABELS[role],
            submitted: Boolean(submission?.submitted),
            summary: `${speaker || '待填写'} · ${chars} 字`
        }
    })
)

const charCount = computed(() => draft.value?.content_text.trim().length || 0)

function formatReadingTime(chars: number): string {
    if (!chars) return '约 0 秒'
    const seconds = Math.max(1, Math.round((chars / 220) * 60))
    const minute = Math.floor(seconds / 60)
    const rest = seconds % 60
    return minute > 0 ? `约 ${minute} 分 ${rest} 秒` : `约 ${rest} 秒`
}

const readingTime = computed(() => formatReadingTime(charCount.value))

interface HandoutItem {
    role: WeddingSpeechRole
    role_label: string
    speaker: string
    reading_time: string
    paragraphs: string[]
}

const handoutItems = computed<HandoutItem[]>(() => {
    const roles = handoutScope.value === 'current' ? [activeRole.value] : ROLE_ORDER
    return roles
        .map((role) => {
            const current = drafts[role]
            const text = (current?.content_text || '').trim()
            if (!text) return null
            return {
                role,
                role_label: ROLE_LABELS[role],
                speaker: (current?.speaker_name || '').trim(),
                reading_time: formatReadingTime(text.length),
                paragraphs: text
                    .split(/\n+/)
                    .map((paragraph) => paragraph.trim())
                    .filter(Boolean)
            }
        })
        .filter((item): item is HandoutItem => item !== null)
})

async function copyMyLink() {
    if (!props.shareBaseUrl) {
        notify('链接尚未生成，请稍后重试', 'info')
        return
    }
    const url = `${props.shareBaseUrl}&tab=speech&role=${activeRole.value}`
    try {
        await navigator.clipboard.writeText(url)
        notify('已复制，发给发言人电脑打开即可直达本页', 'success')
    } catch {
        notify('复制失败，请手动复制地址栏链接', 'error')
    }
}

function openHandout() {
    handoutScope.value = 'current'
    handoutVisible.value = true
}

watch(handoutVisible, (open) => {
    if (typeof document === 'undefined') return
    document.body.classList.toggle('handout-printing', open)
})

function printHandout() {
    if (!handoutItems.value.length) return
    window.print()
}

const canSubmit = computed(() => {
    if (!draft.value) return false
    return Boolean(draft.value.content_text.trim()) || draft.value.image_urls.length > 0
})

const orderedSamples = computed(() => {
    const matched: WeddingDayPlanTplDto[] = []
    const rest: WeddingDayPlanTplDto[] = []
    props.samples.forEach((sample) => {
        if (matchesActiveRole(sample)) matched.push(sample)
        else rest.push(sample)
    })
    return [...matched, ...rest]
})

function makeDraft(source?: Partial<SpeechDraft> | null): SpeechDraft {
    const images = source?.image_urls
    return {
        speaker_name: String(source?.speaker_name || ''),
        content_text: String(source?.content_text || ''),
        image_urls: Array.isArray(images) ? [...images] : []
    }
}

function snapshot(value: SpeechDraft): string {
    return JSON.stringify({
        speaker_name: value.speaker_name,
        content_text: value.content_text,
        image_urls: value.image_urls
    })
}

function isDirty(role: WeddingSpeechRole): boolean {
    const current = drafts[role]
    const baseline = baselines[role]
    if (!current || !baseline) return false
    return snapshot(current) !== snapshot(baseline)
}

function syncFromProps() {
    ROLE_ORDER.forEach((role) => {
        const submission = props.submissions.find((item) => item.speech_role === role)
        const previous = baselines[role]
        const wasClean = !previous || !drafts[role] || snapshot(drafts[role]) === snapshot(previous)
        const nextServer = makeDraft(submission)
        baselines[role] = nextServer
        if (wasClean) drafts[role] = makeDraft(nextServer)
        else if (!drafts[role]) drafts[role] = makeDraft(nextServer)
    })
}

watch(() => props.submissions, syncFromProps, { immediate: true })

function notify(text: string, tone: 'info' | 'success' | 'error' = 'info') {
    emit('notify', { text, tone })
}

function selectRole(role: WeddingSpeechRole) {
    if (role === activeRole.value) return
    if (!isDirty(activeRole.value)) {
        activeRole.value = role
        return
    }

    ElMessageBox.confirm('当前角色的致辞尚未保存，切换后未保存的修改将丢失。', '切换角色', {
        confirmButtonText: '保存并切换',
        cancelButtonText: '放弃切换',
        distinguishCancelAndClose: true,
        type: 'warning'
    })
        .then(() => {
            if (canSubmit.value && !props.saving) emitSave()
            activeRole.value = role
        })
        .catch((action: string) => {
            if (action === 'cancel') activeRole.value = role
        })
}

function emitSave() {
    const current = draft.value
    if (!current) return
    current.speaker_name = current.speaker_name.trim()
    current.content_text = current.content_text.trim()
    emit('save', {
        speech_role: activeRole.value,
        speaker_name: current.speaker_name,
        content_text: current.content_text,
        image_urls: [...current.image_urls]
    })
}

function submit() {
    if (props.saving) return
    if (!canSubmit.value) {
        notify('请先填写正文或上传手写稿照片', 'info')
        return
    }
    emitSave()
}

function removeImage(index: number) {
    draft.value.image_urls.splice(index, 1)
}

async function handleFiles(files: FileList | null) {
    if (!files || !files.length) return
    const role = activeRole.value
    for (const file of Array.from(files)) {
        if (!file.type.startsWith('image/')) continue
        if (drafts[role].image_urls.length >= 6) {
            notify('手写稿照片最多 6 张', 'info')
            break
        }
        try {
            const url = await props.uploadImage(file)
            if (url) drafts[role].image_urls.push(url)
        } catch (error) {
            notify(error instanceof Error ? error.message : '图片上传失败', 'error')
        }
    }
}

function onPick(event: Event) {
    const input = event.target as HTMLInputElement
    void handleFiles(input.files)
    input.value = ''
}

function onDrop(event: DragEvent) {
    void handleFiles(event.dataTransfer?.files || null)
}

function sampleContent(sample: WeddingDayPlanTplDto): string {
    const content = sample.content as Record<string, unknown> | null | undefined
    if (!content || typeof content !== 'object') return ''
    return String(content.content_text || '').trim()
}

function sampleTips(sample: WeddingDayPlanTplDto): string {
    const content = sample.content as Record<string, unknown> | null | undefined
    if (!content || typeof content !== 'object') return ''
    const tips = content.tips
    if (Array.isArray(tips)) return tips.map((item) => String(item)).filter(Boolean).join('；')
    return String(tips || '').trim()
}

function matchesActiveRole(sample: WeddingDayPlanTplDto): boolean {
    return String(sample.module_key || '') === activeRole.value
}

function fillSample(sample: WeddingDayPlanTplDto) {
    const content = sampleContent(sample)
    if (!content) return
    draft.value.content_text = content
    drawerVisible.value = false
    notify('已填入范本', 'success')
}

async function copyAll() {
    const blocks = ROLE_ORDER.map((role) => {
        const current = drafts[role]
        if (!current || !current.content_text.trim()) return ''
        const speaker = current.speaker_name.trim()
        const header = speaker
            ? `【${ROLE_LABELS[role]}】${speaker}`
            : `【${ROLE_LABELS[role]}】`
        return `${header}\n${current.content_text.trim()}`
    }).filter(Boolean)

    if (!blocks.length) {
        notify('还没有填写任何致辞', 'info')
        return
    }

    try {
        await navigator.clipboard.writeText(blocks.join('\n\n'))
        notify(`已复制 ${blocks.length} 段致辞`, 'success')
    } catch {
        notify('复制失败，请手动选择正文', 'error')
    }
}

function onKeydown(event: KeyboardEvent) {
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
        event.preventDefault()
        submit()
    }
}

onMounted(() => {
    window.addEventListener('keydown', onKeydown)
    if (props.initialRole && ROLE_ORDER.includes(props.initialRole)) {
        activeRole.value = props.initialRole
    }
})

onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKeydown)
    document.body.classList.remove('handout-printing')
})
</script>

<style scoped>
.speech-workbench {
    display: grid;
    grid-template-columns: 286px minmax(0, 1fr);
    gap: 18px;
    align-items: start;
}

.slot-col {
    position: sticky;
    top: 82px;
    display: flex;
    flex-direction: column;
    gap: 10px;
}

.slot-list {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.slot-card {
    display: flex;
    align-items: center;
    gap: 11px;
    padding: 13px 15px;
    border-radius: 13px;
    border: 1px solid var(--c-line, #e7e0d3);
    background: var(--c-surface, #fffdf8);
    color: var(--c-ink-2, #5a554e);
    text-align: left;
    cursor: pointer;
    transition: border-color 0.16s ease, background 0.16s ease, box-shadow 0.16s ease;
}

.slot-card:hover {
    border-color: var(--c-line-strong, #d8c9ad);
}

.slot-card.is-active {
    border-color: var(--c-brand, #c6a15b);
    background: var(--c-brand-bg, #f5eddd);
    box-shadow: 0 10px 24px rgba(138, 100, 36, 0.08);
}

.slot-card__dot {
    flex: none;
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: var(--c-line-strong, #d8c9ad);
}

.slot-card__dot.is-done {
    background: #6f9b62;
}

.slot-card__body {
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 3px;
    flex: 1;
}

.slot-card__label {
    font-size: 14px;
    font-weight: 600;
    color: var(--c-ink, #181614);
}

.slot-card__meta {
    font-size: 11px;
    color: var(--c-ink-3, #6b655c);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.slot-card__dirty {
    flex: none;
    font-size: 10px;
    padding: 2px 6px;
    border-radius: 5px;
    background: #fbeee9;
    border: 1px solid #e0b8ae;
    color: #a4432f;
}

.copy-all {
    height: 38px;
    border-radius: 11px;
    border: 1px solid var(--c-line, #e7e0d3);
    background: var(--c-surface-2, #f3ede1);
    color: var(--c-ink-2, #5a554e);
    font-size: 12px;
    cursor: pointer;
    transition: border-color 0.16s ease, color 0.16s ease;
}

.copy-all:hover {
    border-color: var(--c-brand, #c6a15b);
    color: var(--c-brand-text, #8a6424);
}

.editor-col {
    display: flex;
    flex-direction: column;
    gap: 14px;
    padding: 22px 24px 20px;
    border-radius: 18px;
    border: 1px solid var(--c-line, #e7e0d3);
    background: var(--c-surface, #fffdf8);
}

.editor-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    flex-wrap: wrap;
}

.editor-head__title {
    display: flex;
    align-items: baseline;
    gap: 12px;
    min-width: 0;
}

.editor-head__title h2 {
    margin: 0;
    font-family: var(--font-serif, Georgia, 'Songti SC', serif);
    font-size: 22px;
    font-weight: 600;
    letter-spacing: 0.01em;
}

.editor-head__stat {
    font-size: 12px;
    color: var(--c-ink-3, #6b655c);
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
}

.editor-head__actions {
    display: flex;
    align-items: center;
    gap: 8px;
}

.btn {
    height: 32px;
    padding: 0 15px;
    border-radius: 9px;
    border: 1px solid var(--c-line, #e7e0d3);
    background: var(--c-surface, #fffdf8);
    color: var(--c-ink-2, #5a554e);
    font-size: 12px;
    cursor: pointer;
    transition: border-color 0.16s ease, background 0.16s ease, color 0.16s ease, opacity 0.16s ease;
    white-space: nowrap;
}

.btn:hover:not(:disabled) {
    border-color: var(--c-line-strong, #d8c9ad);
    color: var(--c-ink, #181614);
}

.btn:disabled {
    opacity: 0.45;
    cursor: not-allowed;
}

.btn--ghost {
    border-color: transparent;
    background: transparent;
    color: var(--c-ink-3, #6b655c);
}

.btn--ghost:hover:not(:disabled) {
    border-color: var(--c-line, #e7e0d3);
    color: var(--c-ink, #181614);
}

.btn--gold {
    height: 36px;
    padding: 0 20px;
    border-color: var(--c-brand, #c6a15b);
    background: var(--c-brand, #c6a15b);
    color: var(--c-ink, #181614);
    font-weight: 600;
}

.btn--gold:hover:not(:disabled) {
    background: var(--c-brand-soft, #d9be82);
    border-color: var(--c-brand-soft, #d9be82);
    color: var(--c-ink, #181614);
}

.field {
    display: flex;
    flex-direction: column;
    gap: 6px;
}

.field__label {
    font-size: 11px;
    color: var(--c-ink-3, #6b655c);
    letter-spacing: 0.04em;
}

.field__input {
    height: 36px;
    padding: 0 12px;
    border-radius: 9px;
    border: 1px solid var(--c-line, #e7e0d3);
    background: var(--c-surface-2, #f3ede1);
    color: var(--c-ink, #181614);
    font-size: 13px;
    outline: none;
    transition: border-color 0.16s ease, background 0.16s ease;
}

.field__input:focus {
    border-color: var(--c-brand, #c6a15b);
    background: var(--c-surface, #fffdf8);
}

.field__input::placeholder {
    color: var(--c-ink-3, #6b655c);
    opacity: 0.7;
}

.editor-body {
    position: relative;
}

.editor-text {
    display: block;
    width: 100%;
    min-height: 340px;
    padding: 22px 24px 34px;
    border-radius: 14px;
    border: 1px solid var(--c-line, #e7e0d3);
    background: #fffcf5;
    color: var(--c-ink, #181614);
    font-family: var(--font-serif, Georgia, 'Songti SC', serif);
    font-size: 15.5px;
    line-height: 2;
    letter-spacing: 0.01em;
    resize: vertical;
    outline: none;
    transition: border-color 0.16s ease, box-shadow 0.16s ease;
}

.editor-text:focus {
    border-color: var(--c-brand, #c6a15b);
    box-shadow: 0 0 0 3px rgba(198, 161, 91, 0.12);
}

.editor-text::placeholder {
    color: var(--c-ink-3, #6b655c);
    opacity: 0.65;
}

.editor-body__count {
    position: absolute;
    right: 16px;
    bottom: 12px;
    font-size: 11px;
    color: var(--c-ink-3, #6b655c);
    font-variant-numeric: tabular-nums;
    pointer-events: none;
}

.photo-block {
    display: flex;
    flex-direction: column;
    gap: 10px;
}

.photo-block__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.photo-block__title {
    font-size: 12px;
    color: var(--c-ink-2, #5a554e);
    font-weight: 600;
}

.photo-block__count {
    font-size: 11px;
    color: var(--c-ink-3, #6b655c);
    font-variant-numeric: tabular-nums;
}

.photo-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 10px;
}

.photo-item {
    position: relative;
    aspect-ratio: 1 / 1;
    border-radius: 12px;
    overflow: hidden;
    border: 1px solid var(--c-line, #e7e0d3);
    background: var(--c-surface-2, #f3ede1);
    cursor: zoom-in;
}

.photo-item__img {
    width: 100%;
    height: 100%;
    display: block;
}

.photo-item__remove {
    position: absolute;
    top: 5px;
    right: 5px;
    width: 22px;
    height: 22px;
    border-radius: 50%;
    border: none;
    background: rgba(24, 22, 20, 0.62);
    color: #fff;
    font-size: 15px;
    line-height: 1;
    cursor: pointer;
    transition: background 0.16s ease;
}

.photo-item__remove:hover {
    background: rgba(164, 67, 47, 0.9);
}

.photo-add {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 4px;
    aspect-ratio: 1 / 1;
    border-radius: 12px;
    border: 1px dashed var(--c-line-strong, #d8c9ad);
    background: var(--c-surface-2, #f3ede1);
    color: var(--c-ink-3, #6b655c);
    cursor: pointer;
    transition: border-color 0.16s ease, background 0.16s ease, color 0.16s ease;
}

.photo-add:hover {
    border-color: var(--c-brand, #c6a15b);
    background: var(--c-brand-bg, #f5eddd);
    color: var(--c-brand-text, #8a6424);
}

.photo-add.is-busy {
    cursor: wait;
    opacity: 0.7;
}

.photo-add__plus {
    font-size: 20px;
    line-height: 1;
}

.photo-add__text {
    font-size: 11px;
}

.editor-shortcut {
    margin: 0;
    font-size: 11px;
    color: var(--c-ink-3, #6b655c);
    opacity: 0.7;
}

.sample-list {
    display: flex;
    flex-direction: column;
    gap: 12px;
}

.sample-card {
    display: flex;
    flex-direction: column;
    gap: 10px;
    padding: 16px 18px;
    border-radius: 13px;
    border: 1px solid var(--c-line, #e7e0d3);
    background: var(--c-surface, #fffdf8);
}

.sample-card__head {
    display: flex;
    align-items: center;
    gap: 8px;
}

.sample-card__head strong {
    font-size: 14px;
    color: var(--c-ink, #181614);
}

.sample-card__match {
    font-size: 10px;
    padding: 2px 7px;
    border-radius: 5px;
    background: var(--c-brand-bg, #f5eddd);
    border: 1px solid #ecd9b4;
    color: var(--c-brand-text, #8a6424);
    font-weight: 600;
}

.sample-card__text {
    margin: 0;
    font-family: var(--font-serif, Georgia, 'Songti SC', serif);
    font-size: 13px;
    line-height: 1.9;
    color: var(--c-ink-2, #5a554e);
    white-space: pre-wrap;
}

.sample-card__tips {
    margin: 0;
    font-size: 11px;
    color: var(--c-ink-3, #6b655c);
}

.sample-card .btn {
    align-self: flex-start;
}

.sample-empty {
    margin: 0;
    padding: 28px 0;
    text-align: center;
    font-size: 13px;
    color: var(--c-ink-3, #6b655c);
}

.handout-toolbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
    margin-bottom: 14px;
}

.handout-preview {
    max-height: 64vh;
    overflow: auto;
    padding: 16px;
    border-radius: 12px;
    background: var(--c-surface-2, #f3ede1);
}

.handout-paper {
    margin: 0 auto;
    padding: 30px 32px 34px;
    background: #fffcf5;
    border: 1px solid var(--c-line, #e7e0d3);
    border-radius: 4px;
    box-shadow: 0 14px 34px rgba(80, 62, 34, 0.12);
    font-family: var(--font-serif, Georgia, 'Songti SC', serif);
    color: var(--c-ink, #181614);
}

.handout-paper.is-a5 {
    width: 148mm;
    max-width: 100%;
}

.handout-paper.is-a4 {
    width: 210mm;
    max-width: 100%;
}

.handout-head {
    padding-bottom: 14px;
    margin-bottom: 22px;
    border-bottom: 1px solid var(--c-line, #e7e0d3);
    text-align: center;
}

.handout-couple {
    margin: 0;
    font-size: 20px;
    font-weight: 600;
    letter-spacing: 0.08em;
}

.handout-date {
    margin: 6px 0 0;
    font-size: 11px;
    letter-spacing: 0.18em;
    color: var(--c-ink-3, #6b655c);
}

.handout-article + .handout-article {
    margin-top: 26px;
    padding-top: 22px;
    border-top: 1px dashed var(--c-line, #e7e0d3);
}

.handout-role {
    margin: 0 0 8px;
    font-size: 16px;
    font-weight: 600;
    letter-spacing: 0.04em;
}

.handout-meta {
    display: flex;
    align-items: center;
    gap: 18px;
    flex-wrap: wrap;
    margin: 0 0 18px;
    font-family: var(--font-sans);
    font-size: 11px;
    color: var(--c-ink-3, #6b655c);
}

.handout-text {
    margin: 0 0 12px;
    font-size: 22px;
    line-height: 1.9;
    letter-spacing: 0.02em;
    white-space: pre-wrap;
    word-break: break-word;
}

.handout-text:last-child {
    margin-bottom: 0;
}

.handout-empty {
    margin: 0;
    padding: 46px 0;
    text-align: center;
    font-size: 14px;
    color: var(--c-ink-3, #6b655c);
}

.dialog-foot {
    display: flex;
    justify-content: flex-end;
    gap: 8px;
}

@media (max-width: 1180px) {
    .speech-workbench {
        grid-template-columns: 236px minmax(0, 1fr);
    }
}

@media (max-width: 900px) {
    .speech-workbench {
        grid-template-columns: minmax(0, 1fr);
    }

    .slot-col {
        position: static;
    }

    .slot-list {
        flex-direction: row;
        flex-wrap: wrap;
    }

    .slot-card {
        flex: 1 1 180px;
    }

    .photo-grid {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }
}

@media (max-width: 640px) {
    .editor-col {
        padding: 18px 16px;
    }

    .editor-text {
        min-height: 260px;
        padding: 16px 16px 32px;
    }

    .photo-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}
</style>

<style>
@media print {
    body.handout-printing {
        background: #fff;
    }

    body.handout-printing #__nuxt {
        display: none !important;
    }

    body.handout-printing * {
        visibility: hidden;
    }

    body.handout-printing .handout-print-area,
    body.handout-printing .handout-print-area * {
        visibility: visible;
    }

    body.handout-printing .handout-print-area {
        position: static;
        top: auto;
        left: auto;
        width: 100%;
        margin: 0;
        padding: 0;
        border: none;
        border-radius: 0;
        box-shadow: none;
        background: #fff;
    }

    body.handout-printing .el-overlay {
        position: static !important;
        overflow: visible !important;
        background: transparent !important;
    }

    body.handout-printing .el-overlay-dialog {
        position: static !important;
        overflow: visible !important;
    }

    body.handout-printing .handout-dialog {
        margin: 0 !important;
        box-shadow: none !important;
    }

    body.handout-printing .handout-dialog .el-dialog__header,
    body.handout-printing .handout-dialog .el-dialog__footer,
    body.handout-printing .handout-toolbar {
        display: none !important;
    }

    body.handout-printing .handout-dialog .el-dialog__body {
        padding: 0 !important;
    }

    body.handout-printing .handout-preview {
        max-height: none !important;
        overflow: visible !important;
        padding: 0 !important;
        background: transparent !important;
    }

    body.handout-printing .handout-paper {
        width: 100% !important;
        max-width: none !important;
        min-height: 0 !important;
        padding: 0 !important;
        border: none !important;
    }

    body.handout-printing .handout-article {
        break-inside: avoid;
    }

    body.handout-printing .handout-text {
        font-size: 22px !important;
        line-height: 1.9 !important;
    }
}

@page {
    margin: 12mm;
}
</style>
