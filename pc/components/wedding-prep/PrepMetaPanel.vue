<template>
    <section class="meta-panel">
        <header class="meta-head">
            <div class="meta-head__identity">
                <h2>信息与避讳</h2>
            </div>
            <button type="button" class="btn btn--gold" :disabled="saving" @click="submit">
                {{ saving ? '保存中…' : '保存核对' }}
            </button>
        </header>

        <div class="meta-grid">
            <div class="meta-col">
                <section class="block">
                    <div class="block__head">
                        <span class="block__title">新人姓名与生僻字注音</span>
                    </div>
                    <div class="name-grid">
                        <label class="field">
                            <span class="field__label">新郎姓名</span>
                            <el-input v-model="form.groom_name" size="small" maxlength="20" placeholder="新郎姓名" />
                        </label>
                        <label class="field">
                            <span class="field__label">新郎注音</span>
                            <el-input v-model="form.groom_pinyin" size="small" maxlength="40" placeholder="Zhang Wei" />
                        </label>
                        <label class="field">
                            <span class="field__label">新娘姓名</span>
                            <el-input v-model="form.bride_name" size="small" maxlength="20" placeholder="新娘姓名" />
                        </label>
                        <label class="field">
                            <span class="field__label">新娘注音</span>
                            <el-input v-model="form.bride_pinyin" size="small" maxlength="40" placeholder="Li Na" />
                        </label>
                    </div>
                </section>

                <section class="block">
                    <div class="block__head">
                        <span class="block__title">双方父母称呼</span>
                    </div>
                    <div class="parents-grid">
                        <label class="field">
                            <span class="field__label">男方父母</span>
                            <el-input v-model="form.groom_parents" size="small" maxlength="40" placeholder="父母姓名 / 称呼" />
                        </label>
                        <label class="field">
                            <span class="field__label">女方父母</span>
                            <el-input v-model="form.bride_parents" size="small" maxlength="40" placeholder="父母姓名 / 称呼" />
                        </label>
                    </div>
                </section>

                <section class="block">
                    <div class="block__head">
                        <span class="block__title">重要嘉宾 / 证婚人头衔</span>
                        <button type="button" class="link-btn" @click="addVip">+ 添加嘉宾</button>
                    </div>
                    <p v-if="!form.vip_titles.length" class="block__empty">还没有添加嘉宾</p>
                    <div v-for="(item, index) in form.vip_titles" :key="index" class="vip-row">
                        <el-input v-model="item.name" size="small" maxlength="20" placeholder="姓名" />
                        <el-input v-model="item.title" size="small" maxlength="40" placeholder="头衔" />
                        <el-input v-model="item.pinyin" size="small" maxlength="40" placeholder="注音（选填）" />
                        <button
                            type="button"
                            class="row-remove"
                            aria-label="删除嘉宾"
                            @click="form.vip_titles.splice(index, 1)"
                        >
                            ×
                        </button>
                    </div>
                </section>
            </div>

            <div class="meta-col">
                <section class="block block--taboo">
                    <div class="block__head">
                        <span class="block__title">避讳红线</span>
                        <span class="block__sub">同步司仪提词卡与现场音控台</span>
                        <button type="button" class="link-btn" @click="addTaboo">+ 添加避讳</button>
                    </div>

                    <div class="quick-chips">
                        <button
                            v-for="chip in TABOO_CHIPS"
                            :key="chip"
                            type="button"
                            class="quick-chip"
                            @click="applyChip(chip)"
                        >
                            {{ chip }}
                        </button>
                    </div>

                    <p v-if="!form.taboo_alerts.length" class="block__empty">还没有设置避讳项</p>
                    <div
                        v-for="(item, index) in form.taboo_alerts"
                        :key="index"
                        class="taboo-row"
                        :class="{ 'is-highlight': item.highlight }"
                    >
                        <div class="taboo-row__head">
                            <el-input v-model="item.title" size="small" maxlength="30" placeholder="避讳标题" />
                            <label class="taboo-row__pin">
                                <span>置顶红线</span>
                                <el-switch v-model="item.highlight" size="small" />
                            </label>
                            <button
                                type="button"
                                class="row-remove"
                                aria-label="删除避讳"
                                @click="form.taboo_alerts.splice(index, 1)"
                            >
                                ×
                            </button>
                        </div>
                        <el-input
                            v-model="item.content"
                            type="textarea"
                            :rows="2"
                            size="small"
                            maxlength="200"
                            placeholder="禁提内容与替代说法"
                        />
                    </div>
                </section>
            </div>
        </div>
    </section>
</template>

<script setup lang="ts">
import { reactive, watch } from 'vue'

interface VipTitleItem {
    name: string
    title: string
    pinyin?: string
}

interface TabooAlertItem {
    title: string
    content: string
    highlight?: boolean
}

interface MetaWorkspace {
    groom_name: string
    groom_pinyin: string
    bride_name: string
    bride_pinyin: string
    groom_parents: string
    bride_parents: string
    vip_titles: VipTitleItem[]
    taboo_alerts: TabooAlertItem[]
}

const props = defineProps<{
    workspace: MetaWorkspace | null
    saving: boolean
}>()

const emit = defineEmits<{
    (
        e: 'save',
        payload: {
            groom_name: string
            groom_pinyin: string
            bride_name: string
            bride_pinyin: string
            groom_parents: string
            bride_parents: string
            vip_titles: VipTitleItem[]
            taboo_alerts: TabooAlertItem[]
        }
    ): void
}>()

const TABOO_CHIPS = ['长辈不便上台', '家庭称呼注意', '勿开低俗玩笑', '饮食过敏忌口', '宾客席位避讳']

const form = reactive<{
    groom_name: string
    groom_pinyin: string
    bride_name: string
    bride_pinyin: string
    groom_parents: string
    bride_parents: string
    vip_titles: VipTitleItem[]
    taboo_alerts: TabooAlertItem[]
}>({
    groom_name: '',
    groom_pinyin: '',
    bride_name: '',
    bride_pinyin: '',
    groom_parents: '',
    bride_parents: '',
    vip_titles: [],
    taboo_alerts: []
})

function syncFromWorkspace(workspace: MetaWorkspace | null) {
    form.groom_name = String(workspace?.groom_name || '')
    form.groom_pinyin = String(workspace?.groom_pinyin || '')
    form.bride_name = String(workspace?.bride_name || '')
    form.bride_pinyin = String(workspace?.bride_pinyin || '')
    form.groom_parents = String(workspace?.groom_parents || '')
    form.bride_parents = String(workspace?.bride_parents || '')
    form.vip_titles = (workspace?.vip_titles || []).map((item) => ({
        name: String(item.name || ''),
        title: String(item.title || ''),
        pinyin: String(item.pinyin || '')
    }))
    form.taboo_alerts = (workspace?.taboo_alerts || []).map((item) => ({
        title: String(item.title || ''),
        content: String(item.content || ''),
        highlight: Boolean(item.highlight)
    }))
}

watch(() => props.workspace, syncFromWorkspace, { immediate: true })

function addVip() {
    form.vip_titles.push({ name: '', title: '', pinyin: '' })
}

function addTaboo() {
    form.taboo_alerts.push({ title: '', content: '', highlight: false })
}

function applyChip(chip: string) {
    if (form.taboo_alerts.some((item) => item.title.trim() === chip)) return
    form.taboo_alerts.push({ title: chip, content: '', highlight: false })
}

function submit() {
    if (props.saving) return
    emit('save', {
        groom_name: form.groom_name.trim(),
        groom_pinyin: form.groom_pinyin.trim(),
        bride_name: form.bride_name.trim(),
        bride_pinyin: form.bride_pinyin.trim(),
        groom_parents: form.groom_parents.trim(),
        bride_parents: form.bride_parents.trim(),
        vip_titles: form.vip_titles
            .filter((item) => item.name.trim() || item.title.trim())
            .map((item) => ({
                name: item.name.trim(),
                title: item.title.trim(),
                pinyin: item.pinyin?.trim() || ''
            })),
        taboo_alerts: form.taboo_alerts
            .filter((item) => item.title.trim() || item.content.trim())
            .map((item) => ({
                title: item.title.trim(),
                content: item.content.trim(),
                highlight: Boolean(item.highlight)
            }))
    })
}
</script>

<style scoped>
.meta-panel {
    display: flex;
    flex-direction: column;
    gap: 18px;
    padding: 22px 24px 24px;
    border-radius: 18px;
    border: 1px solid var(--c-line);
    background: var(--c-surface);
}

.meta-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    padding-bottom: 16px;
    border-bottom: 1px solid var(--c-line);
}

.meta-head__identity {
    display: flex;
    align-items: baseline;
    gap: 12px;
    min-width: 0;
}

.meta-head__identity h2 {
    margin: 0;
    font-family: var(--font-serif);
    font-size: 20px;
    font-weight: 600;
    letter-spacing: 0.01em;
}

.meta-grid {
    display: grid;
    grid-template-columns: minmax(0, 1.05fr) minmax(0, 1fr);
    gap: 16px;
    align-items: start;
}

.meta-col {
    display: flex;
    flex-direction: column;
    gap: 16px;
    min-width: 0;
}

.meta-col + .meta-col {
    padding-left: 20px;
    border-left: 1px solid var(--c-line);
}

.block {
    display: flex;
    flex-direction: column;
    gap: 12px;
    min-width: 0;
}

.block + .block {
    padding-top: 16px;
    border-top: 1px solid var(--c-line);
}

.block__head {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
}

.block__title {
    font-size: 13px;
    font-weight: 600;
    color: var(--c-ink);
    letter-spacing: 0.02em;
}

.block__sub {
    font-size: 11px;
    color: var(--c-ink-3);
    margin-right: auto;
}

.block__head .link-btn {
    margin-left: auto;
}

.block__empty {
    margin: 0;
    padding: 14px 0;
    font-size: 12px;
    color: var(--c-ink-3);
    text-align: center;
    border-radius: 10px;
    background: var(--c-surface-2);
}

.name-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px 12px;
}

.parents-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px 12px;
}

.field {
    display: flex;
    flex-direction: column;
    gap: 6px;
    min-width: 0;
}

.field__label {
    font-size: 11px;
    color: var(--c-ink-3);
}

.vip-row {
    display: grid;
    grid-template-columns: minmax(0, 0.9fr) minmax(0, 1.2fr) minmax(0, 0.9fr) 20px;
    gap: 8px;
    align-items: center;
}

.taboo-row {
    display: flex;
    flex-direction: column;
    gap: 8px;
    padding: 10px 12px;
    border-radius: 12px;
    border: 1px solid var(--c-line);
    background: var(--c-surface-2);
}

.taboo-row.is-highlight {
    border-color: var(--c-brand);
    background: var(--c-brand-bg);
    box-shadow: inset 3px 0 0 var(--c-brand);
}

.taboo-row__head {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto 20px;
    gap: 10px;
    align-items: center;
}

.taboo-row__pin {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-size: 11px;
    color: var(--c-ink-3);
    white-space: nowrap;
}

.quick-chips {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
}

.quick-chip {
    height: 26px;
    padding: 0 11px;
    border-radius: 999px;
    border: 1px solid var(--c-line);
    background: transparent;
    color: var(--c-ink-3);
    font-size: 11px;
    cursor: pointer;
    transition: border-color 0.16s ease, background 0.16s ease, color 0.16s ease;
}

.quick-chip:hover {
    border-color: var(--c-brand);
    background: var(--c-brand-bg);
    color: var(--c-brand-text);
}

.row-remove {
    width: 20px;
    height: 20px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border: none;
    border-radius: 50%;
    background: transparent;
    color: var(--c-ink-3);
    font-size: 15px;
    line-height: 1;
    cursor: pointer;
    transition: background 0.16s ease, color 0.16s ease;
}

.row-remove:hover {
    background: #fbeee9;
    color: #a4432f;
}

.link-btn {
    padding: 0;
    border: none;
    background: transparent;
    color: var(--c-brand-text);
    font-size: 11px;
    cursor: pointer;
    white-space: nowrap;
}

.link-btn:hover {
    color: var(--c-ink);
}

.btn {
    height: 34px;
    padding: 0 18px;
    border-radius: 9px;
    border: 1px solid var(--c-line);
    background: var(--c-surface);
    color: var(--c-ink-2);
    font-size: 12px;
    cursor: pointer;
    transition: border-color 0.16s ease, background 0.16s ease, color 0.16s ease, opacity 0.16s ease;
    white-space: nowrap;
}

.btn:disabled {
    opacity: 0.5;
    cursor: wait;
}

.btn--gold {
    border-color: var(--c-brand);
    background: var(--c-brand);
    color: var(--c-ink);
    font-weight: 600;
}

.btn--gold:hover:not(:disabled) {
    background: var(--c-brand-soft);
    border-color: var(--c-brand-soft);
}

@media (max-width: 1080px) {
    .meta-grid {
        grid-template-columns: minmax(0, 1fr);
    }

    .meta-col + .meta-col {
        padding-left: 0;
        border-left: none;
        padding-top: 16px;
        border-top: 1px solid var(--c-line);
    }
}

@media (max-width: 640px) {
    .name-grid,
    .parents-grid {
        grid-template-columns: minmax(0, 1fr);
    }

    .vip-row {
        grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) 20px;
    }

    .vip-row > :nth-child(3) {
        grid-column: 1 / 3;
    }
}
</style>
