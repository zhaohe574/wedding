import { ref } from 'vue'

/**
 * 婚礼暗场防息屏控制（作战舱 / 离线音控台专用）。
 *
 * 进入页面自动开启常亮，离页或切后台自动释放；
 * 在不支持该 API 的 H5 环境下静默降级，不报错。
 */
export function useKeepScreenOn() {
    const keepOn = ref(false)

    function apply(enabled: boolean) {
        keepOn.value = enabled
        try {
            if (typeof uni?.setKeepScreenOn === 'function') {
                uni.setKeepScreenOn({ keepScreenOn: enabled })
            }
        } catch {
            /* H5 或受限容器忽略 */
        }
    }

    function enable() {
        apply(true)
    }

    function disable() {
        apply(false)
    }

    function toggle() {
        apply(!keepOn.value)
    }

    return {
        keepOn,
        enable,
        disable,
        toggle
    }
}
