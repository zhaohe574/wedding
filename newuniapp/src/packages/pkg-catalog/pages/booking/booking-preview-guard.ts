/**
 * 预约核价竞态守卫（纯 TS，零 Vue / uni / 浏览器依赖）
 * ------------------------------------------------------------------
 * 解决两类缺陷：
 * 1. 竞态：快速切套餐 / 附加项 / 日期时，旧请求晚到会把旧报价覆盖回页面，
 *    甚至把已被 invalidate 的状态重新置回 ready。这里用单调递增序号裁决，
 *    过期响应一律丢弃（绝不回调 onApplied / onFailed）。
 * 2. 无差别降级：旧实现 catch 掉所有错误后盲目调用 /order/preview，
 *    把业务校验错误、网络超时、登录失效、5xx 全部掩盖成「降级成功」。
 *    这里只在明确「v2 端点未部署 / 未实现」时才降级。
 *
 * 语法约束：只用可被 Node 原生类型擦除的语法（禁止 enum、禁止构造函数参数属性）。
 */

export interface BookingPreviewRunnerDeps<TParams, TRes> {
    previewV2: (params: TParams) => Promise<TRes>
    previewLegacy: (params: TParams) => Promise<TRes>
    onLoading: () => void
    onApplied: (res: TRes, meta: { usedLegacy: boolean; seq: number }) => void
    onFailed: (error: unknown, meta: { seq: number }) => void
    onInvalidate?: () => void
}

export interface BookingPreviewRunResult {
    applied: boolean
    stale: boolean
    usedLegacy: boolean
    seq: number
}

export interface BookingPreviewRunner<TParams, TRes> {
    run: (paramsSnapshot: TParams) => Promise<BookingPreviewRunResult>
    invalidate: () => number
    getSeq: () => number
}

/**
 * 仅当错误明确表明新版 /v2/bookingPreview 未部署 / 未实现时才允许降级到旧接口。
 *
 * 返回 true 的唯一两种特征：
 * - errorCode === 'V2_UNAVAILABLE'（request 层对 v2 404 的标准熔断错误码）
 * - HTTP 404 / 405 / 501
 *
 * 其余一律 false：业务校验错误（信封 code=0、档期冲突、套餐无效、地区不支持）、
 * 网络 / 超时、登录 / 权限失效、5xx 故障、普通 Error —— 降级只会掩盖真实报错并多打一次请求。
 */
export function shouldFallbackToLegacyPreview(error: unknown): boolean {
    if (!error || typeof error !== 'object') return false

    const err = error as Record<string, any>
    const errorCode = String(err.errorCode || '')
    const retryStrategy = String(err.retryStrategy || '')
    const statusCode = Number(err.statusCode)

    // 登录 / 权限失效：降级只会用旧接口再失败一次，掩盖跳登录的真实诉求
    if (errorCode === 'TOKEN_EXPIRED' || retryStrategy === 'relogin') return false
    if (statusCode === 401 || statusCode === 403) return false
    // 网络 / 超时：没有端点信息，不能当成「未部署」
    if (errorCode === 'NETWORK_ERROR') return false
    // 服务端故障：降级只会把故障扩散到旧接口（501 = 未实现，属「未部署」，不在此列）
    if (statusCode === 500 || statusCode === 502 || statusCode === 503 || statusCode === 504) {
        return false
    }

    if (errorCode === 'V2_UNAVAILABLE') return true
    return statusCode === 404 || statusCode === 405 || statusCode === 501
}

/**
 * 核价竞态执行器：单调序号 + 精准降级。
 *
 * - run()：立即快照参数并自增序号；v2 成功才应用，过期响应静默丢弃。
 * - invalidate()：自增序号并通知调用方复位状态，任何在途旧请求返回后一律作废。
 */
export function createBookingPreviewRunner<TParams, TRes>(
    deps: BookingPreviewRunnerDeps<TParams, TRes>
): BookingPreviewRunner<TParams, TRes> {
    let previewSeq = 0

    function invalidate(): number {
        previewSeq += 1
        deps.onInvalidate?.()
        return previewSeq
    }

    function getSeq(): number {
        return previewSeq
    }

    async function run(paramsSnapshot: TParams): Promise<BookingPreviewRunResult> {
        previewSeq += 1
        const seq = previewSeq
        deps.onLoading()

        let v2Res: TRes
        try {
            v2Res = await deps.previewV2(paramsSnapshot)
        } catch (v2Err) {
            // 请求已过期：静默丢弃，绝不降级、绝不破坏新报价
            if (seq !== previewSeq) {
                return { applied: false, stale: true, usedLegacy: false, seq }
            }
            if (!shouldFallbackToLegacyPreview(v2Err)) {
                deps.onFailed(v2Err, { seq })
                return { applied: false, stale: false, usedLegacy: false, seq }
            }

            // 明确未部署：用同一份快照降级，避免用过期参数再核一次
            try {
                const legacyRes = await deps.previewLegacy(paramsSnapshot)
                if (seq !== previewSeq) {
                    return { applied: false, stale: true, usedLegacy: true, seq }
                }
                deps.onApplied(legacyRes, { usedLegacy: true, seq })
                return { applied: true, stale: false, usedLegacy: true, seq }
            } catch (legacyErr) {
                if (seq !== previewSeq) {
                    return { applied: false, stale: true, usedLegacy: true, seq }
                }
                deps.onFailed(legacyErr, { seq })
                return { applied: false, stale: false, usedLegacy: true, seq }
            }
        }

        if (seq !== previewSeq) {
            return { applied: false, stale: true, usedLegacy: false, seq }
        }
        deps.onApplied(v2Res, { usedLegacy: false, seq })
        return { applied: true, stale: false, usedLegacy: false, seq }
    }

    return { run, invalidate, getSeq }
}
