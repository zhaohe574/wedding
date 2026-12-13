<template>
    <view class="scheme-dark">
        <snap-sheet
            :model-value="modelValue"
            title="誓言与父母致辞"
            initial-snap="full"
            @update:model-value="emit('update:modelValue', $event)"
        >
            <view class="sheet-body">
                <scroll-view v-if="slots.length" class="tabs" scroll-x :show-scrollbar="false">
                    <view class="tabs__row">
                        <view
                            v-for="slot in slots"
                            :key="slot.speech_role"
                            class="tab"
                            :class="{ 'is-on': activeRole === slot.speech_role }"
                            @tap="activeRole = slot.speech_role"
                        >
                            <text class="tab__text">{{ roleLabel(slot.speech_role) }}</text>
                            <view v-if="slot.content_text || slot.image_urls?.length" class="tab__dot" />
                        </view>
                    </view>
                </scroll-view>

                <view v-if="activeSlot" class="panel" :class="{ 'is-large': largeFont }">
                    <view class="panel__head">
                        <view class="panel__meta">
                            <text class="panel__speaker">{{
                                activeSlot.speaker_name || roleLabel(activeSlot.speech_role)
                            }}</text>
                            <text class="panel__tag">{{
                                activeSlot.content_text ? '新人提报' : '母版兜底'
                            }}</text>
                        </view>
                        <view class="size-btn" @tap="largeFont = !largeFont">
                            <text class="size-btn__text">{{ largeFont ? '标准字' : '大字' }}</text>
                        </view>
                    </view>

                    <text v-if="activeContent" class="panel__text">{{ activeContent }}</text>
                    <text v-else class="panel__empty">尚未提报正文</text>

                    <view v-if="activeSlot.image_urls?.length" class="imgs">
                        <view
                            v-for="(url, idx) in activeSlot.image_urls"
                            :key="`${url}-${idx}`"
                            class="img-wrap"
                            @tap="previewImage(idx)"
                        >
                            <image class="img-wrap__el" :src="imgUrl(url)" mode="aspectFill" />
                        </view>
                    </view>
                </view>
            </view>
        </snap-sheet>
    </view>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { WEDDING_SPEECH_ROLE_LABEL } from '@shared/contracts'
import type { WeddingSpeechRole } from '@shared/contracts'
import type { WeddingLiveSpeechSlot } from '@/api/wedding-live'

const props = defineProps<{
    modelValue: boolean
    slots: WeddingLiveSpeechSlot[]
    imgUrl: (url?: string) => string
}>()

const emit = defineEmits<{
    (e: 'update:modelValue', value: boolean): void
}>()

const activeRole = ref<WeddingSpeechRole>('groom_vow')
const largeFont = ref(false)

watch(
    () => props.slots,
    (list) => {
        if (!list.length) return
        if (!list.some((s) => s.speech_role === activeRole.value)) {
            activeRole.value = list[0].speech_role
        }
    },
    { immediate: true }
)

const activeSlot = computed(
    () => props.slots.find((s) => s.speech_role === activeRole.value) || props.slots[0] || null
)

const activeContent = computed(() =>
    String(activeSlot.value?.content_text || activeSlot.value?.fallback_content || '').trim()
)

function roleLabel(role: WeddingSpeechRole) {
    return WEDDING_SPEECH_ROLE_LABEL[role] || '致辞'
}

function previewImage(index: number) {
    const urls = (activeSlot.value?.image_urls || []).map((u) => props.imgUrl(u)).filter(Boolean)
    if (!urls.length) return
    uni.previewImage({ urls, current: urls[index] })
}
</script>

<style lang="scss" scoped>
.sheet-body {
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
    padding-bottom: var(--sp-5);
}

.tabs {
    white-space: nowrap;
}

.tabs__row {
    display: inline-flex;
    gap: var(--sp-2);
}

.tab {
    display: inline-flex;
    align-items: center;
    gap: 8rpx;
    padding: 12rpx var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
}

.tab.is-on {
    background: var(--c-stage-gold-bg);
    border-color: var(--c-stage-gold-border);
}

.tab__text {
    font-size: var(--fs-xs);
    color: var(--c-stage-ink-2);
}

.tab.is-on .tab__text {
    color: var(--c-stage-gold-soft);
    font-weight: var(--fw-semibold);
}

.tab__dot {
    width: 10rpx;
    height: 10rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-success);
}

.panel {
    padding: var(--sp-4);
    border-radius: var(--r-lg);
    background: var(--c-stage-surface-2);
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}

.panel__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.panel__meta {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.panel__speaker {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.panel__tag {
    padding: 4rpx var(--sp-2);
    border-radius: var(--r-pill);
    font-size: var(--fs-20);
    color: var(--c-stage-gold-soft);
    background: var(--c-stage-gold-bg);
}

.size-btn {
    padding: 8rpx var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line);
}

.size-btn__text {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.panel__text {
    font-size: var(--fs-lg);
    color: var(--c-stage-ink);
    line-height: var(--lh-loose);
    white-space: pre-wrap;
}

.panel.is-large .panel__text {
    font-size: var(--fs-42);
}

.panel__empty {
    font-size: var(--fs-md);
    color: var(--c-stage-ink-3);
}

.imgs {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: var(--sp-2);
}

.img-wrap {
    height: 150rpx;
    border-radius: var(--r-sm);
    overflow: hidden;
    background: var(--c-stage-surface);
}

.img-wrap__el {
    width: 100%;
    height: 100%;
}
</style>
