import { onActivated, onDeactivated } from 'vue'
import { useRoute } from 'vue-router'

/** 首次请求前同步待办筛选，再次进入缓存页面时清除上轮搜索条件，保留数值 0。 */
export function useRouteFilters(
    params: Record<string, unknown>, keys: string[], reload: () => void
) {
    const route = useRoute()
    // 主布局按完整地址缓存，每个实例只负责自身的筛选条件。
    const defaults = { ...params }
    function sync() {
        const filters: Record<string, string | number> = {}
        for (const key of keys) {
            const raw = route.query[key]
            if (typeof raw !== 'string' || !raw.trim()) continue
            if (key === 'order_sn') filters[key] = raw.trim()
            else if (key === 'biz_scope' && ['all', 'normal', 'commercial'].includes(raw)) filters[key] = raw
            else if (key === 'payment_mode' && ['full', 'deposit'].includes(raw)) filters[key] = raw
            else if (key === 'status' && ['active', 'expiring', 'notified', 'pending_order'].includes(raw)) filters[key] = raw
            else if (/^\d+$/.test(raw)) filters[key] = Number(raw)
        }
        if (Object.keys(filters).length) Object.assign(params, defaults, filters)
    }
    sync()
    let returning = false
    onDeactivated(() => { returning = true })
    onActivated(() => {
        if (!returning) return
        returning = false
        sync()
        reload()
    })
}
