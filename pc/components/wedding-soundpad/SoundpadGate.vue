<template>
    <div class="gate">
        <div class="gate__panel">
            <NuxtLink to="/" class="gate__back">← 返回品牌官网</NuxtLink>

            <div class="gate__eyebrow">{{ eyebrow }}</div>
            <h1 class="gate__title">输入 8 位场控口令</h1>

            <!-- 8 格视觉反馈 + 隐藏交互输入框，支持直接键盘输入与一键粘贴 -->
            <label class="gate__slots" for="pad-code-input">
                <input
                    id="pad-code-input"
                    ref="inputRef"
                    :value="modelValue"
                    class="gate__native"
                    type="text"
                    maxlength="8"
                    autocomplete="off"
                    autocapitalize="off"
                    spellcheck="false"
                    aria-label="8 位场控口令（区分大小写）"
                    @input="onInput"
                    @keyup.enter="emit('unlock')"
                />
                <span
                    v-for="idx in 8"
                    :key="idx"
                    class="gate__slot"
                    :class="{
                        'is-filled': Boolean(chars[idx - 1]),
                        'is-cursor': chars.length === idx - 1
                    }"
                >
                    {{ chars[idx - 1] || '' }}
                </span>
            </label>

            <button
                type="button"
                class="gate__btn"
                :disabled="unlocking || chars.length < 8"
                @click="emit('unlock')"
            >
                {{ unlocking ? unlockingText : buttonText }}
            </button>

            <div v-if="error" class="gate__error" :class="{ 'is-locked': lockedError }" role="alert">
                <div class="gate__error-title">{{ error }}</div>
                <div v-if="lockedError" class="gate__error-tip">
                    请等待解锁，或联系现场管家 / 督导重新生成新口令
                </div>
            </div>

            <div class="gate__meta">{{ footerHint }}</div>
        </div>
    </div>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'

const props = withDefaults(
    defineProps<{
        modelValue: string
        unlocking: boolean
        error: string
        lockedError: boolean
        eyebrow?: string
        buttonText?: string
        unlockingText?: string
        footerHint?: string
    }>(),
    {
        eyebrow: 'DIRECTOR SOUNDPAD · STUDIO',
        buttonText: '解锁现场音控台',
        unlockingText: '正在接入演播台…',
        footerHint: '区分大小写 · 酒店笔记本免微信登录直连调音台'
    }
)

const emit = defineEmits<{
    (e: 'update:modelValue', value: string): void
    (e: 'unlock'): void
}>()

const inputRef = ref<HTMLInputElement | null>(null)
const chars = computed(() => props.modelValue.slice(0, 8).split(''))

function onInput(event: Event) {
    const val = (event.target as HTMLInputElement).value.replace(/[^A-Za-z0-9]/g, '').slice(0, 8)
    emit('update:modelValue', val)
}

onMounted(() => {
    inputRef.value?.focus()
})
</script>

<style scoped>
.gate {
    min-height: 100vh;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 32px 20px;
}

.gate__panel {
    width: 100%;
    max-width: 520px;
    padding: 40px 36px;
    border-radius: 24px;
    background: #1c1916;
    border: 1px solid rgba(219, 185, 119, 0.28);
    box-shadow: 0 24px 64px rgba(0, 0, 0, 0.55);
    display: flex;
    flex-direction: column;
    gap: 20px;
}

.gate__back {
    align-self: flex-start;
    font-size: 13px;
    color: rgba(243, 237, 227, 0.56);
    text-decoration: none;
    transition: color 0.16s ease;
}

.gate__back:hover {
    color: #ead19d;
}

.gate__eyebrow {
    font-size: 11px;
    letter-spacing: 0.2em;
    color: #dbb977;
    font-weight: 600;
}

.gate__title {
    margin: -8px 0 0;
    font-size: 26px;
    font-weight: 600;
    color: #f3ede3;
    line-height: 1.25;
}

.gate__slots {
    position: relative;
    display: grid;
    grid-template-columns: repeat(8, 1fr);
    gap: 8px;
    cursor: text;
}

.gate__native {
    position: absolute;
    inset: 0;
    opacity: 0;
    width: 100%;
    height: 100%;
    cursor: text;
}

.gate__slot {
    height: 58px;
    border-radius: 12px;
    background: #25211d;
    border: 1px solid rgba(243, 237, 227, 0.14);
    display: flex;
    align-items: center;
    justify-content: center;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
    font-size: 22px;
    font-weight: 600;
    color: #ead19d;
    transition: border-color 0.15s ease, background 0.15s ease;
}

.gate__slot.is-filled {
    border-color: rgba(219, 185, 119, 0.45);
    background: rgba(219, 185, 119, 0.1);
}

.gate__slots:focus-within .gate__slot.is-cursor {
    border-color: #dbb977;
    box-shadow: 0 0 0 2px rgba(219, 185, 119, 0.22);
}

.gate__btn {
    height: 50px;
    border-radius: 999px;
    border: none;
    background: linear-gradient(135deg, #ead19d 0%, #c8a056 100%);
    color: #181410;
    font-size: 15px;
    font-weight: 600;
    cursor: pointer;
    transition: transform 0.12s ease, opacity 0.15s ease;
}

.gate__btn:hover:not(:disabled) {
    transform: translateY(-1px);
}

.gate__btn:disabled {
    opacity: 0.42;
    cursor: not-allowed;
}

.gate__error {
    padding: 12px 14px;
    border-radius: 12px;
    background: rgba(240, 139, 125, 0.12);
    border: 1px solid rgba(240, 139, 125, 0.36);
    color: #f08b7d;
    font-size: 13px;
}

.gate__error-tip {
    margin-top: 4px;
    font-size: 12px;
    color: rgba(243, 237, 227, 0.72);
}

.gate__meta {
    font-size: 12px;
    color: rgba(243, 237, 227, 0.46);
    text-align: center;
}
</style>
