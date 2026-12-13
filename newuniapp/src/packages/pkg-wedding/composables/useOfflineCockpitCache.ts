/**
 * uni 本地存储 ↔ 离线执行快照引擎的绑定层。
 *
 * 只做三件事：用 uni.*Sync 实现 OfflineStorageAdapter、包一层 createOfflineCockpitStore、
 * 对外导出 useOfflineCockpitCache 与 shouldUseOfflineFallback。
 * 纯逻辑全部在 offline-cockpit-store.ts（零 uni 依赖，可直接在 Node 里跑单测）。
 */

import {
    createOfflineCockpitStore,
    shouldUseOfflineFallback
} from './offline-cockpit-store'
import type { OfflineStorageAdapter } from './offline-cockpit-store'

export { shouldUseOfflineFallback }

function createUniStorageAdapter(): OfflineStorageAdapter {
    return {
        getSync: (key: string) => {
            try {
                return uni.getStorageSync(key)
            } catch {
                return undefined
            }
        },
        setSync: (key: string, value: unknown) => {
            uni.setStorageSync(key, value)
        },
        removeSync: (key: string) => {
            try {
                uni.removeStorageSync(key)
            } catch {
                /* 存储异常静默忽略 */
            }
        },
        listKeysSync: () => {
            try {
                const info = uni.getStorageInfoSync() as any
                return Array.isArray(info?.keys) ? (info.keys as string[]) : []
            } catch {
                return []
            }
        }
    }
}

export function useOfflineCockpitCache() {
    return createOfflineCockpitStore(createUniStorageAdapter())
}
