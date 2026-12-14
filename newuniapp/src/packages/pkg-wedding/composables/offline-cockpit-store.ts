/**
 * 督导音控台离线执行快照引擎（纯 TS，零 Vue / uni / 浏览器依赖）
 * ------------------------------------------------------------------
 * 地下宴会厅断网 + 微信回收小程序进程（冷启动重进）时，
 * 服务端 load() 必然失败：只靠音频文件缓存无法重建播放清单。
 *
 * 这里把「本场最小可执行清单」落盘到 Storage，并负责：
 *   1. 隔离：服务人员按 userId + orderId 隔离（换账号绝不串看他人婚礼）；
 *      场控口令按 FNV-1a 指纹隔离（storage key 绝不出现明文 8 位口令）。
 *   2. 裁剪：只保留断网演播与现场应急所需字段，严控 uni.setStorageSync 体积。
 *   3. 生命周期：默认 7 天 TTL；场控口令模式额外受 pad_console_expire_at 上限约束，
 *      过期自动删键，防止撤销的口令长期保留离线访问。
 *   4. 安全：shouldUseOfflineFallback 绝不允许鉴权 / 口令撤销 / 权限拦截走离线兜底。
 *
 * 语法约束：只用可被 Node 原生类型擦除的语法（禁止 enum、禁止构造函数参数属性）。
 */

export const OFFLINE_COCKPIT_PREFIX = 'wedding_offline_cockpit_v1_'
export const OFFLINE_COCKPIT_DEFAULT_TTL_DAYS = 7

const DAY_MS = 86400000
const PAD_CODE_PATTERN = /^[A-Za-z0-9]{8}$/

export interface OfflineStorageAdapter {
    getSync: (key: string) => unknown
    setSync: (key: string, value: unknown) => void
    removeSync: (key: string) => void
    listKeysSync: () => string[]
}

export type OfflineCockpitScope =
    | { mode: 'staff'; userId: number; orderId: number }
    | { mode: 'pad'; padCode: string }

export interface OfflineCockpitRecord<TCockpit = any> {
    schema_version: 1
    scope_key: string
    mode: 'staff' | 'pad'
    user_id: number
    order_id: number
    workspace_id: number
    program_version_no: number
    last_live_scene_no: number
    cached_at: number
    expires_at: number
    cockpit: TCockpit
}

export interface OfflineCockpitSaveOptions {
    ttlDays?: number
    lastLiveSceneNo?: number
}

/* ------------------------------------------------------------------ */
/* 哈希与隔离键                                                         */
/* ------------------------------------------------------------------ */

/** FNV-1a 32 位：确定性、无依赖 */
function fnv1a32(input: string, offsetBasis: number): number {
    let hash = offsetBasis >>> 0
    for (let i = 0; i < input.length; i += 1) {
        hash ^= input.charCodeAt(i) & 0xff
        hash = Math.imul(hash, 0x01000193) >>> 0
    }
    return hash >>> 0
}

/**
 * 场控口令 → 16 位十六进制指纹（双 32 位 FNV-1a，不同 offset basis 拼接）。
 * 只用于 storage key 命名，绝不可逆回明文口令。
 */
export function hashPadCode(padCode: string): string {
    const code = String(padCode || '')
    const high = fnv1a32(code, 0x811c9dc5)
    const low = fnv1a32(code, 0x9e3779b9)
    return `${high.toString(16).padStart(8, '0')}${low.toString(16).padStart(8, '0')}`
}

/**
 * 计算 scope 对应的 storage key；参数不合法返回 null。
 * - staff：必须 userId > 0 且 orderId > 0（严格按登录用户 + 订单隔离）
 * - pad：必须是 8 位字母数字口令，且 key 中只出现哈希指纹
 */
export function buildOfflineCockpitStorageKey(scope: OfflineCockpitScope): string | null {
    if (!scope || typeof scope !== 'object') return null

    if (scope.mode === 'staff') {
        const userId = Math.floor(Number(scope.userId) || 0)
        const orderId = Math.floor(Number(scope.orderId) || 0)
        if (userId <= 0 || orderId <= 0) return null
        return `${OFFLINE_COCKPIT_PREFIX}u_${userId}_o_${orderId}`
    }

    if (scope.mode === 'pad') {
        const padCode = String(scope.padCode || '')
        if (!PAD_CODE_PATTERN.test(padCode)) return null
        return `${OFFLINE_COCKPIT_PREFIX}pad_${hashPadCode(padCode)}`
    }

    return null
}

/* ------------------------------------------------------------------ */
/* 安全兜底判定                                                         */
/* ------------------------------------------------------------------ */

const NETWORK_KEYWORDS = ['request:fail', 'timeout', 'network', 'offline', '断网']

/**
 * 是否允许进入离线兜底模式。
 *
 * 绝不允许（返回 false）：
 *   - 鉴权失效：TOKEN_EXPIRED / retryStrategy=relogin / HTTP 401 / 403
 *   - 后端明确业务拒绝：HTTP 200 且信封 code === 0（口令无效 / 口令过期 / 无权访问 / 订单不存在）
 *
 * 允许（返回 true）：
 *   - errorCode === 'NETWORK_ERROR' 或 code === -99
 *   - HTTP 5xx
 *   - 无 HTTP 响应的网络层错误（request:fail / timeout / network / offline / 断网，
 *     或既没有 statusCode 也没有业务 code === 0）
 */
export function shouldUseOfflineFallback(error: unknown): boolean {
    if (!error || typeof error !== 'object') return false

    const err = error as Record<string, any>
    const errorCode = String(err.errorCode || '')
    const retryStrategy = String(err.retryStrategy || '')
    const rawStatus = Number(err.statusCode)
    const hasStatus = Number.isFinite(rawStatus) && rawStatus > 0
    const rawCode = Number(err.code)
    const hasCode = Number.isFinite(rawCode)

    // 鉴权 / 权限：离线缓存绝不能绕过
    if (errorCode === 'TOKEN_EXPIRED' || retryStrategy === 'relogin') return false
    if (hasStatus && (rawStatus === 401 || rawStatus === 403)) return false

    // 后端明确业务拒绝（口令撤销 / 无权访问 / 订单不存在）：必须按报错处理
    if (hasStatus && rawStatus === 200 && hasCode && rawCode === 0) return false

    if (errorCode === 'NETWORK_ERROR') return true
    if (hasCode && rawCode === -99) return true
    if (hasStatus && rawStatus >= 500) return true

    const text = `${err.errMsg || ''} ${err.message || ''}`.toLowerCase()
    for (const keyword of NETWORK_KEYWORDS) {
        if (text.includes(keyword)) return true
    }

    // 无 HTTP 响应、且不是业务 code === 0 的明确拒绝：按网络层失败兜底
    if (!hasStatus && !(hasCode && rawCode === 0)) return true

    return false
}

/* ------------------------------------------------------------------ */
/* 最小可执行快照裁剪                                                   */
/* ------------------------------------------------------------------ */

const WORKSPACE_FIELDS = [
    'id',
    'order_id',
    'groom_name',
    'groom_pinyin',
    'bride_name',
    'bride_pinyin',
    'taboo_alerts',
    'vip_titles',
    'ceremony_status',
    'published_version',
    'confirmed_version',
    'live_version',
    'pad_console_expire_at',
    'program_rev',
    'timeline_rev',
    'props_rev'
]

const ORDER_FIELDS = [
    'id',
    'order_sn',
    'service_date',
    'service_address',
    'order_status',
    'order_status_text'
]

const PROGRAM_FIELDS = ['id', 'version_no', 'title', 'current_live_scene_no', 'is_locked_snapshot']

function pickFields(source: any, fields: string[]): Record<string, any> {
    const out: Record<string, any> = {}
    if (!source || typeof source !== 'object') return out
    for (const field of fields) {
        if (source[field] !== undefined) out[field] = source[field]
    }
    return out
}

function toArray(value: unknown): any[] {
    return Array.isArray(value) ? value : []
}

/**
 * 裁剪出断网演播 + 现场应急所需的最小结构。
 *
 * 刻意不保存冗余的 program.acts 全量树：现场播放完全依赖 scenes_flat 与
 * offline_audio_manifest，单条 Storage 上限 1MB，必须留足余量。
 */
export function buildMinimalExecutableCockpit(cockpit: any): Record<string, any> {
    const source = cockpit && typeof cockpit === 'object' ? cockpit : {}
    const program = source.program && typeof source.program === 'object' ? source.program : null
    const materials = source.materials && typeof source.materials === 'object' ? source.materials : null
    const padConsole = source.pad_console && typeof source.pad_console === 'object' ? source.pad_console : null
    const liveVersions =
        source.live_versions && typeof source.live_versions === 'object' ? source.live_versions : null

    return {
        workspace: pickFields(source.workspace, WORKSPACE_FIELDS),
        order: pickFields(source.order, ORDER_FIELDS),
        program: program ? pickFields(program, PROGRAM_FIELDS) : null,
        scenes_flat: toArray(source.scenes_flat),
        offline_audio_manifest: toArray(source.offline_audio_manifest),
        materials: materials
            ? {
                  lists: toArray(materials.lists),
                  summary: materials.summary ?? null
              }
            : null,
        live_versions: liveVersions,
        // 绝不落明文口令：只留过期时间与启用状态
        pad_console: padConsole
            ? {
                  expire_at: Number(padConsole.expire_at) || 0,
                  is_active: padConsole.is_active
              }
            : null
    }
}

/* ------------------------------------------------------------------ */
/* 存储读写                                                             */
/* ------------------------------------------------------------------ */

/** 文件索引与实际回读的执行快照必须同时覆盖当前场次。 */
export function isOfflineCockpitReady(
    record: OfflineCockpitRecord | null,
    current: any,
    files: Record<string, string>
): boolean {
    const version = Number(current?.program?.version_no || 0)
    const manifest = toArray(current?.offline_audio_manifest)
    if (!record || !version || !manifest.length || !current?.scenes_flat?.length) return false
    if (
        record.workspace_id !== Number(current.workspace?.id) ||
        record.program_version_no !== version
    )
        return false
    const saved = record.cockpit
    if (
        Number(saved.workspace?.id) !== record.workspace_id ||
        Number(saved.program?.version_no) !== version
    )
        return false
    if (JSON.stringify(saved.scenes_flat) !== JSON.stringify(current.scenes_flat)) return false
    if (JSON.stringify(saved.offline_audio_manifest) !== JSON.stringify(manifest)) return false
    return (
        manifest.every((item) => !!item.audio_url && !!files[item.audio_url]) &&
        saved.scenes_flat.every((scene: any) => !scene.audio_url || !!files[scene.audio_url])
    )
}

function parseStoredValue(raw: unknown): any | null {
    if (raw === null || raw === undefined || raw === '') return null
    let value: any = raw
    if (typeof raw === 'string') {
        try {
            value = JSON.parse(raw)
        } catch {
            return null
        }
    }
    if (!value || typeof value !== 'object') return null
    return value
}

function readRecord(storage: OfflineStorageAdapter, key: string): any | null {
    let raw: unknown
    try {
        raw = storage.getSync(key)
    } catch {
        return null
    }
    return parseStoredValue(raw)
}

function isValidRecord(value: any, key: string): boolean {
    if (!value || typeof value !== 'object') return false
    if (Number(value.schema_version) !== 1) return false
    if (String(value.scope_key || '') !== key) return false
    if (!(Number(value.workspace_id) > 0)) return false
    if (!Array.isArray(value.cockpit?.scenes_flat)) return false
    return true
}

function removeQuietly(storage: OfflineStorageAdapter, key: string): void {
    try {
        storage.removeSync(key)
    } catch {
        /* 存储异常静默忽略：不影响页面 */
    }
}

function toPositiveInt(value: unknown): number {
    const n = Math.floor(Number(value) || 0)
    return n > 0 ? n : 0
}

/* ------------------------------------------------------------------ */
/* 工厂                                                                 */
/* ------------------------------------------------------------------ */

export interface OfflineCockpitStore {
    saveSnapshot: (
        scope: OfflineCockpitScope,
        cockpit: any,
        options?: OfflineCockpitSaveOptions
    ) => OfflineCockpitRecord | null
    loadSnapshot: (scope: OfflineCockpitScope) => OfflineCockpitRecord | null
    updateLastLiveScene: (scope: OfflineCockpitScope, sceneNo: number) => boolean
    removeSnapshot: (scope: OfflineCockpitScope) => void
    cleanupExpiredSnapshots: (maxAgeDays?: number) => number
}

export function createOfflineCockpitStore(
    storage: OfflineStorageAdapter,
    nowFn: () => number = () => Date.now()
): OfflineCockpitStore {
    function saveSnapshot(
        scope: OfflineCockpitScope,
        cockpit: any,
        options: OfflineCockpitSaveOptions = {}
    ): OfflineCockpitRecord | null {
        const key = buildOfflineCockpitStorageKey(scope)
        if (!key) return null

        const workspaceId = toPositiveInt(cockpit?.workspace?.id)
        if (workspaceId <= 0) return null

        const now = Number(nowFn()) || 0
        const ttlDays = Math.max(1, Math.floor(Number(options.ttlDays) || OFFLINE_COCKPIT_DEFAULT_TTL_DAYS))
        let expiresAt = now + ttlDays * DAY_MS

        // 场控口令模式：不得越过口令本身的过期时间，防止撤销口令长期保留离线访问
        if (scope.mode === 'pad') {
            const padExpireSec =
                toPositiveInt(cockpit?.workspace?.pad_console_expire_at) ||
                toPositiveInt(cockpit?.pad_console?.expire_at)
            if (padExpireSec > 0) {
                expiresAt = Math.min(expiresAt, padExpireSec * 1000)
            }
        }

        if (expiresAt <= now) {
            removeQuietly(storage, key)
            return null
        }

        const lastLiveSceneNo = Number.isFinite(Number(options.lastLiveSceneNo))
            ? Math.max(0, Math.floor(Number(options.lastLiveSceneNo)))
            : Math.max(0, Math.floor(Number(cockpit?.program?.current_live_scene_no) || 0))

        const record: OfflineCockpitRecord = {
            schema_version: 1,
            scope_key: key,
            mode: scope.mode,
            user_id: scope.mode === 'staff' ? Math.floor(Number(scope.userId) || 0) : 0,
            order_id:
                scope.mode === 'staff'
                    ? Math.floor(Number(scope.orderId) || 0)
                    : toPositiveInt(cockpit?.order?.id) || toPositiveInt(cockpit?.workspace?.order_id),
            workspace_id: workspaceId,
            program_version_no: toPositiveInt(cockpit?.program?.version_no),
            last_live_scene_no: lastLiveSceneNo,
            cached_at: now,
            expires_at: expiresAt,
            cockpit: buildMinimalExecutableCockpit(cockpit)
        }

        try {
            storage.setSync(key, record)
        } catch {
            /* 存储写满时静默失败：本次仍可在线播音 */
            return null
        }

        return record
    }

    function loadSnapshot(scope: OfflineCockpitScope): OfflineCockpitRecord | null {
        const key = buildOfflineCockpitStorageKey(scope)
        if (!key) return null

        const value = readRecord(storage, key)
        if (!isValidRecord(value, key)) return null

        const now = Number(nowFn()) || 0
        if (now >= Number(value.expires_at)) {
            removeQuietly(storage, key)
            return null
        }

        return value as OfflineCockpitRecord
    }

    function updateLastLiveScene(scope: OfflineCockpitScope, sceneNo: number): boolean {
        const key = buildOfflineCockpitStorageKey(scope)
        if (!key) return false

        const value = readRecord(storage, key)
        if (!isValidRecord(value, key)) return false

        const now = Number(nowFn()) || 0
        if (now >= Number(value.expires_at)) {
            removeQuietly(storage, key)
            return false
        }

        const next = Math.max(0, Math.floor(Number(sceneNo) || 0))
        // 只刷新环节游标，绝不延长 expires_at
        const record: OfflineCockpitRecord = { ...(value as OfflineCockpitRecord), last_live_scene_no: next }
        try {
            storage.setSync(key, record)
        } catch {
            return false
        }
        return true
    }

    function removeSnapshot(scope: OfflineCockpitScope): void {
        const key = buildOfflineCockpitStorageKey(scope)
        if (!key) return
        removeQuietly(storage, key)
    }

    function cleanupExpiredSnapshots(maxAgeDays: number = OFFLINE_COCKPIT_DEFAULT_TTL_DAYS): number {
        const days = Math.max(1, Math.floor(Number(maxAgeDays) || OFFLINE_COCKPIT_DEFAULT_TTL_DAYS))
        const maxAgeMs = days * DAY_MS
        const now = Number(nowFn()) || 0

        let keys: string[] = []
        try {
            const listed = storage.listKeysSync()
            keys = Array.isArray(listed) ? listed : []
        } catch {
            return 0
        }

        let removed = 0
        for (const key of keys) {
            if (typeof key !== 'string' || !key.startsWith(OFFLINE_COCKPIT_PREFIX)) continue

            const value = readRecord(storage, key)
            const valid = isValidRecord(value, key)
            const expired = valid && now >= Number(value.expires_at)
            const tooOld = valid && now - Number(value.cached_at) > maxAgeMs

            if (!valid || expired || tooOld) {
                removeQuietly(storage, key)
                removed += 1
            }
        }

        return removed
    }

    return { saveSnapshot, loadSnapshot, updateLastLiveScene, removeSnapshot, cleanupExpiredSnapshots }
}
