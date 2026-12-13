<template>
    <div class="gate">
        <div class="gate-card">
            <NuxtLink to="/" class="gate-card__back">← 返回官网</NuxtLink>

            <div class="gate-card__eyebrow">COUPLE PREP STUDIO</div>
            <h1 class="gate-card__title">新人备婚工作台</h1>

            <div class="gate-card__input">
                <input
                    :value="modelValue"
                    type="text"
                    autocomplete="off"
                    autocapitalize="off"
                    spellcheck="false"
                    placeholder="粘贴小程序复制的电脑链接或 32 位令牌"
                    aria-label="电脑链接或新人协同令牌"
                    @input="onInput"
                    @keyup.enter="unlock"
                />
                <button
                    type="button"
                    class="gate-card__submit"
                    :disabled="unlocking || !modelValue.trim()"
                    @click="unlock"
                >
                    {{ unlocking ? '正在进入…' : '进入工作台' }}
                </button>
            </div>

            <div v-if="error" class="gate-card__error" role="alert">{{ error }}</div>

            <ol class="gate-steps">
                <li class="gate-step">
                    <span class="gate-step__no">01</span>
                    <span class="gate-step__label">小程序备婚空间</span>
                </li>
                <li class="gate-step__arrow" aria-hidden="true">→</li>
                <li class="gate-step">
                    <span class="gate-step__no">02</span>
                    <span class="gate-step__label">复制电脑链接</span>
                </li>
                <li class="gate-step__arrow" aria-hidden="true">→</li>
                <li class="gate-step">
                    <span class="gate-step__no">03</span>
                    <span class="gate-step__label">粘贴此处进入</span>
                </li>
            </ol>
        </div>
    </div>
</template>

<script setup lang="ts">
const props = defineProps<{
    modelValue: string
    unlocking: boolean
    error: string
}>()

const emit = defineEmits<{
    (e: 'update:modelValue', value: string): void
    (e: 'unlock'): void
}>()

function onInput(event: Event) {
    emit('update:modelValue', (event.target as HTMLInputElement).value)
}

function unlock() {
    if (props.unlocking || !props.modelValue.trim()) return
    emit('unlock')
}
</script>

<style scoped>
.gate {
    min-height: 100vh;
    display: grid;
    place-items: center;
    padding: 48px 20px;
    background:
        radial-gradient(circle at 16% 8%, rgba(198, 161, 91, 0.16), transparent 46%),
        radial-gradient(circle at 88% 94%, rgba(198, 161, 91, 0.1), transparent 42%),
        var(--c-bg, #faf6ee);
    color: var(--c-ink, #181614);
}

.gate-card {
    width: min(560px, 100%);
    display: flex;
    flex-direction: column;
    gap: 18px;
    padding: 40px 42px 34px;
    border-radius: 22px;
    background: var(--c-surface, #fffdf8);
    border: 1px solid var(--c-line, #e7e0d3);
    box-shadow:
        0 1px 0 rgba(255, 255, 255, 0.9) inset,
        0 24px 60px rgba(80, 62, 34, 0.1);
}

.gate-card__back {
    align-self: flex-start;
    font-size: 13px;
    color: var(--c-ink-3, #6b655c);
    text-decoration: none;
    transition: color 0.16s ease;
}

.gate-card__back:hover {
    color: var(--c-brand-text, #8a6424);
}

.gate-card__eyebrow {
    margin-top: 6px;
    font-size: 11px;
    font-weight: 600;
    letter-spacing: 0.24em;
    color: var(--c-brand-text, #8a6424);
}

.gate-card__title {
    margin: -8px 0 2px;
    font-family: var(--font-serif, Georgia, 'Songti SC', serif);
    font-size: 30px;
    font-weight: 600;
    letter-spacing: 0.02em;
    line-height: 1.3;
}

.gate-card__input {
    display: flex;
    gap: 10px;
}

.gate-card__input input {
    flex: 1;
    min-width: 0;
    height: 48px;
    padding: 0 16px;
    border-radius: 12px;
    border: 1px solid var(--c-line-strong, #d8c9ad);
    background: var(--c-surface-2, #f3ede1);
    color: var(--c-ink, #181614);
    font-size: 14px;
    outline: none;
    transition: border-color 0.16s ease, box-shadow 0.16s ease, background 0.16s ease;
}

.gate-card__input input::placeholder {
    color: var(--c-ink-3, #6b655c);
    opacity: 0.62;
}

.gate-card__input input:focus {
    background: var(--c-surface, #fffdf8);
    border-color: var(--c-brand, #c6a15b);
    box-shadow: 0 0 0 3px rgba(198, 161, 91, 0.18);
}

.gate-card__submit {
    flex-shrink: 0;
    height: 48px;
    padding: 0 22px;
    border: none;
    border-radius: 12px;
    background: var(--c-brand, #c6a15b);
    color: var(--c-ink, #181614);
    font-size: 14px;
    font-weight: 600;
    letter-spacing: 0.02em;
    cursor: pointer;
    transition: background 0.16s ease, transform 0.12s ease, opacity 0.16s ease;
}

.gate-card__submit:hover:not(:disabled) {
    background: var(--c-brand-soft, #d9be82);
    transform: translateY(-1px);
}

.gate-card__submit:disabled {
    opacity: 0.42;
    cursor: not-allowed;
}

.gate-card__error {
    padding: 11px 14px;
    border-radius: 10px;
    background: #fbeee9;
    border: 1px solid #ecc9c0;
    color: #a4432f;
    font-size: 13px;
    line-height: 1.5;
}

.gate-steps {
    display: flex;
    align-items: center;
    gap: 10px;
    margin: 8px 0 0;
    padding: 18px 0 0;
    border-top: 1px solid var(--c-line, #e7e0d3);
    list-style: none;
}

.gate-step {
    display: flex;
    flex-direction: column;
    gap: 5px;
    min-width: 0;
}

.gate-step__no {
    font-family: var(--font-serif, Georgia, 'Songti SC', serif);
    font-size: 12px;
    font-weight: 600;
    color: var(--c-brand-text, #8a6424);
    letter-spacing: 0.08em;
}

.gate-step__label {
    font-size: 12px;
    color: var(--c-ink-2, #5a554e);
    white-space: nowrap;
}

.gate-step__arrow {
    flex-shrink: 0;
    color: var(--c-line-strong, #d8c9ad);
    font-size: 13px;
    padding-top: 14px;
}

@media (max-width: 560px) {
    .gate-card {
        padding: 30px 24px 26px;
    }

    .gate-card__input {
        flex-direction: column;
    }

    .gate-card__submit {
        width: 100%;
    }

    .gate-steps {
        gap: 7px;
    }

    .gate-step__label {
        font-size: 11px;
    }
}
</style>
