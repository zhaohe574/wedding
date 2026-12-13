/**
 * 婚礼现场「单调修订号增量同步」守卫（零 Vue / 浏览器 / Node 依赖）。
 *
 * 为什么单独成模块：小程序督导音控台 / 作战舱与 PC 演播音控台都要做到
 * 「不丢更新、不被旧包覆盖」，关键在于三条硬约束：
 *   1. 先成功执行业务应用回调，再推进水位（回调抛错时绝不推进，下次心跳自动重拉）；
 *   2. 请求序号 + 修订号倒退保护（网络乱序回包不得覆盖新状态）；
 *   3. 切场必须 reset() 递增 epoch（在途旧请求自动失效，新场次低修订号不被污染）。
 *
 * 约束：仅使用可被 Node 原生类型擦除（type stripping）的语法，
 * 禁止 `enum` 与构造函数参数属性，确保 `node --test` 可直接加载本文件。
 */

export interface LiveSyncWatermarks {
    programRev: number
    timelineRev: number
    propsRev: number
    timelineAt: number
    propsAt: number
}

export interface LiveSyncTicket {
    readonly epoch: number
    readonly seq: number
}

export interface LiveSyncStateEnvelope {
    program_rev?: number
    timeline_rev?: number
    props_rev?: number
    timeline_updated_at?: number
    props_updated_at?: number
}

export interface LiveSyncApplyResult {
    applied: boolean
    reason: 'ok' | 'stale_epoch' | 'stale_seq' | 'stale_revision'
    watermarks: LiveSyncWatermarks
}

function toNonNegativeInt(value: unknown): number {
    return Math.max(0, Math.floor(Number(value) || 0))
}

export function normalizeLiveSyncWatermarks(
    versions?: {
        program_rev?: number
        timeline_rev?: number
        props_rev?: number
        timeline_updated_at?: number
        props_updated_at?: number
    } | null
): LiveSyncWatermarks {
    return {
        programRev: toNonNegativeInt(versions?.program_rev),
        timelineRev: toNonNegativeInt(versions?.timeline_rev),
        propsRev: toNonNegativeInt(versions?.props_rev),
        timelineAt: toNonNegativeInt(versions?.timeline_updated_at),
        propsAt: toNonNegativeInt(versions?.props_updated_at)
    }
}

export function createLiveSyncGuard(initial?: Partial<LiveSyncWatermarks>) {
    let epoch = 0
    let requestSeq = 0
    let lastAppliedSeq = 0
    let watermarks: LiveSyncWatermarks = normalizeLiveSyncWatermarks({
        program_rev: initial?.programRev,
        timeline_rev: initial?.timelineRev,
        props_rev: initial?.propsRev,
        timeline_updated_at: initial?.timelineAt,
        props_updated_at: initial?.propsAt
    })

    function getWatermarks(): LiveSyncWatermarks {
        return { ...watermarks }
    }

    /** 切场 / 首次加载快照时必须调用：递增 epoch，使在途旧请求全部失效 */
    function reset(next?: Partial<LiveSyncWatermarks>) {
        epoch += 1
        requestSeq = 0
        lastAppliedSeq = 0
        watermarks = normalizeLiveSyncWatermarks({
            program_rev: next?.programRev,
            timeline_rev: next?.timelineRev,
            props_rev: next?.propsRev,
            timeline_updated_at: next?.timelineAt,
            props_updated_at: next?.propsAt
        })
    }

    function seedFromVersions(
        versions?: {
            program_rev?: number
            timeline_rev?: number
            props_rev?: number
            timeline_updated_at?: number
            props_updated_at?: number
        } | null
    ) {
        reset(normalizeLiveSyncWatermarks(versions))
    }

    function getRequestParams() {
        return {
            since_program_rev: watermarks.programRev,
            since_timeline_rev: watermarks.timelineRev,
            since_props_rev: watermarks.propsRev,
            since_timeline_at: watermarks.timelineAt,
            since_props_at: watermarks.propsAt
        }
    }

    function beginRequest(): LiveSyncTicket {
        requestSeq += 1
        return { epoch, seq: requestSeq }
    }

    function isStaleRevision(state: LiveSyncStateEnvelope): boolean {
        if (typeof state.program_rev === 'number' && state.program_rev < watermarks.programRev) {
            return true
        }
        if (typeof state.timeline_rev === 'number' && state.timeline_rev < watermarks.timelineRev) {
            return true
        }
        if (typeof state.props_rev === 'number' && state.props_rev < watermarks.propsRev) {
            return true
        }
        return false
    }

    function applyResponse<T extends LiveSyncStateEnvelope>(
        ticket: LiveSyncTicket,
        state: T,
        applyFn: (nextState: T) => void
    ): LiveSyncApplyResult {
        if (ticket.epoch !== epoch) {
            return { applied: false, reason: 'stale_epoch', watermarks: getWatermarks() }
        }
        if (ticket.seq <= lastAppliedSeq) {
            return { applied: false, reason: 'stale_seq', watermarks: getWatermarks() }
        }
        if (isStaleRevision(state)) {
            return { applied: false, reason: 'stale_revision', watermarks: getWatermarks() }
        }

        // 先执行业务应用回调；抛错则向外传播，绝不推进 lastAppliedSeq 与水位
        applyFn(state)

        // applyFn 内部可能触发切场 reset()
        if (ticket.epoch !== epoch) {
            return { applied: false, reason: 'stale_epoch', watermarks: getWatermarks() }
        }

        lastAppliedSeq = ticket.seq
        if (typeof state.program_rev === 'number' && state.program_rev >= 0) {
            watermarks.programRev = Math.max(watermarks.programRev, state.program_rev)
        }
        if (typeof state.timeline_rev === 'number' && state.timeline_rev >= 0) {
            watermarks.timelineRev = Math.max(watermarks.timelineRev, state.timeline_rev)
        }
        if (typeof state.props_rev === 'number' && state.props_rev >= 0) {
            watermarks.propsRev = Math.max(watermarks.propsRev, state.props_rev)
        }
        watermarks.timelineAt = Math.max(watermarks.timelineAt, Number(state.timeline_updated_at || 0))
        watermarks.propsAt = Math.max(watermarks.propsAt, Number(state.props_updated_at || 0))

        return { applied: true, reason: 'ok', watermarks: getWatermarks() }
    }

    return {
        reset,
        seedFromVersions,
        getWatermarks,
        getRequestParams,
        beginRequest,
        applyResponse
    }
}
