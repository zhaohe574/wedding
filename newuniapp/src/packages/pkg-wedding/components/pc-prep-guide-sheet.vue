<template>
    <view class="pc-prep">
        <view v-if="!compact" class="pc-bar press-spring" @tap="openSheet">
            <view class="pc-bar__ic">
                <tn-icon name="computer" :size="26" />
            </view>
            <text class="pc-bar__t">电脑版填写</text>
            <view class="pc-bar__go">
                <text class="pc-bar__link">链接</text>
                <tn-icon name="right" :size="18" />
            </view>
        </view>

        <view v-else class="pc-cap press-spring" @tap="openSheet">
            <tn-icon name="computer" :size="22" />
            <text class="pc-cap__t">电脑版</text>
        </view>

        <snap-sheet v-model="visible" title="电脑版同步填写" initial-snap="half" :enable-full="false">
            <view class="pc-sheet">
                <view class="pc-steps">
                    <view class="pc-step">
                        <view class="pc-step__ic">
                            <tn-icon name="copy" :size="30" />
                        </view>
                        <text class="pc-step__n t-num">1</text>
                        <text class="pc-step__t">复制链接</text>
                    </view>
                    <view class="pc-step__arrow">
                        <tn-icon name="right" :size="18" />
                    </view>
                    <view class="pc-step">
                        <view class="pc-step__ic">
                            <tn-icon name="wechat" :size="30" />
                        </view>
                        <text class="pc-step__n t-num">2</text>
                        <text class="pc-step__t">微信发给自己</text>
                    </view>
                    <view class="pc-step__arrow">
                        <tn-icon name="right" :size="18" />
                    </view>
                    <view class="pc-step">
                        <view class="pc-step__ic">
                            <tn-icon name="computer" :size="30" />
                        </view>
                        <text class="pc-step__n t-num">3</text>
                        <text class="pc-step__t">电脑打开</text>
                    </view>
                </view>

                <view class="pc-link">
                    <text class="pc-link__t ellipsis">{{ link }}</text>
                </view>

                <view class="pc-copy press-spring" @tap="copyLink">
                    <text class="pc-copy__t">复制电脑版链接</text>
                </view>
            </view>
        </snap-sheet>
    </view>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { useAppStore } from '@/stores/app'
import { toast } from '@/composables/useToast'
import { haptic } from '@/utils/haptics'

const props = withDefaults(
    defineProps<{
        pcUrl?: string
        pcPath?: string
        tab?: 'timeline' | 'materials' | 'speech'
        compact?: boolean
    }>(),
    { pcUrl: '', pcPath: '', tab: undefined, compact: false }
)

const appStore = useAppStore()
const visible = ref(false)

const link = computed(() => {
    const raw = String(props.pcUrl || '').trim() || String(props.pcPath || '').trim()
    if (!raw) return ''
    let url = raw
    if (!/^https?:\/\//i.test(raw)) {
        const domain = String(appStore.config?.domain || '').replace(/\/$/, '')
        if (domain) url = `${domain}${props.pcPath || raw}`
    }
    const tab = props.tab
    if (tab && ['timeline', 'materials', 'speech'].includes(tab) && !/[?&]tab=/.test(url)) {
        url += `${url.includes('?') ? '&' : '?'}tab=${tab}`
    }
    return url
})

function openSheet() {
    if (!link.value) {
        toast.info('电脑版链接暂不可用')
        return
    }
    visible.value = true
}

function copyLink() {
    if (!link.value) return
    uni.setClipboardData({
        data: link.value,
        success: () => {
            haptic('medium')
            visible.value = false
            toast.success('已复制，发到微信文件传输助手即可在电脑打开')
        },
        fail: () => toast.error('复制失败')
    })
}
</script>

<style lang="scss" scoped>
.pc-prep {
    display: flex;
    align-items: center;
}

.pc-bar {
    flex: 1;
    min-width: 0;
    display: flex;
    align-items: center;
    gap: var(--sp-2);
    padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-lg);
    background: var(--c-surface);
    border: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-card);
}

.pc-bar__ic {
    width: 56rpx;
    height: 56rpx;
    border-radius: var(--r-16);
    background: var(--c-brand-bg);
    color: var(--c-brand-text);
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}

.pc-bar__t {
    flex: 1;
    min-width: 0;
    font-size: var(--fs-md);
    font-weight: var(--fw-medium);
    color: var(--c-ink);
}

.pc-bar__go {
    display: flex;
    align-items: center;
    gap: 4rpx;
    color: var(--c-ink-3);
    flex-shrink: 0;
}

.pc-bar__link {
    font-size: var(--fs-22);
    color: var(--c-ink-3);
}

.pc-cap {
    display: inline-flex;
    align-items: center;
    gap: 6rpx;
    padding: 10rpx var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-brand-bg);
    color: var(--c-brand-text);
}

.pc-cap__t {
    font-size: var(--fs-22);
    font-weight: var(--fw-medium);
    color: var(--c-brand-text);
}

.pc-sheet {
    display: flex;
    flex-direction: column;
    gap: var(--sp-4);
    padding-bottom: var(--sp-5);
}

.pc-steps {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: var(--sp-1);
}

.pc-step {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 6rpx;
}

.pc-step__ic {
    width: 84rpx;
    height: 84rpx;
    border-radius: var(--r-20);
    background: var(--c-surface-2);
    color: var(--c-brand-text);
    display: flex;
    align-items: center;
    justify-content: center;
}

.pc-step__n {
    font-size: var(--fs-20);
    color: var(--c-ink-3);
}

.pc-step__t {
    font-size: var(--fs-xs);
    color: var(--c-ink-2);
    text-align: center;
}

.pc-step__arrow {
    padding-top: 26rpx;
    color: var(--c-ink-3);
}

.pc-link {
    padding: var(--sp-3);
    border-radius: var(--r-sm);
    background: var(--c-surface-2);
}

.pc-link__t {
    display: block;
    font-size: var(--fs-22);
    color: var(--c-ink-2);
}

.pc-copy {
    height: 88rpx;
    border-radius: var(--r-pill);
    background: var(--c-action-bg);
    display: flex;
    align-items: center;
    justify-content: center;
}

.pc-copy__t {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-action-fg);
}
</style>
