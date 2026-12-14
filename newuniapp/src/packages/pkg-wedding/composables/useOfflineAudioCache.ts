/**
 * 婚礼督导离线音频缓存 & 7 天配额回收。
 *
 * 地下宴会厅经常没有信号：出车前把本场配乐逐首落到小程序本地，
 * 现场 Cue 直接从 savedFilePath 起播，做到零缓冲。
 *
 * 存储约定（每个场次一条）：
 *   key   wedding_offline_audio_${workspaceId}
 *   value { updated_at: number, files: { [remoteUrl]: savedFilePath } }
 *
 * 小程序本地文件配额约 200MB，场次结束 7 天后自动回收，
 * 避免长期占满导致后续场次下载失败。
 */

export interface OfflineAudioManifestItem {
    track_id: number
    track_title: string
    audio_url: string
}

export interface OfflineAudioProgress {
    done: number
    total: number
    percent: number
    currentTitle: string
}

export interface OfflineAudioDownloadResult {
    cachedCount: number
    failedCount: number
    unsupported?: boolean
}

export interface OfflineAudioCacheStats {
    cachedCount: number
    totalBytes: number
    formattedSize: string
}

interface OfflineAudioCacheRecord {
    updated_at: number
    files: Record<string, string>
}

const CACHE_KEY_PREFIX = 'wedding_offline_audio_'
const DEFAULT_MAX_AGE_DAYS = 7

function storageKey(workspaceId: number): string {
    return `${CACHE_KEY_PREFIX}${Math.max(0, Number(workspaceId) || 0)}`
}

/** 取文件系统管理器；H5 等环境没有则返回 null，走在线播放降级 */
function getFileSystem(): any | null {
    try {
        if (typeof uni.getFileSystemManager !== 'function') return null
        return uni.getFileSystemManager()
    } catch {
        return null
    }
}

function readRecordByKey(key: string): OfflineAudioCacheRecord | null {
    let raw: unknown
    try {
        raw = uni.getStorageSync(key)
    } catch {
        return null
    }
    if (!raw) return null

    let value: any = raw
    if (typeof raw === 'string') {
        try {
            value = JSON.parse(raw)
        } catch {
            return null
        }
    }
    if (!value || typeof value !== 'object') return null

    const files: Record<string, string> = {}
    const source = (value as any).files
    if (source && typeof source === 'object') {
        for (const [remoteUrl, localPath] of Object.entries(source as Record<string, unknown>)) {
            if (typeof localPath === 'string' && localPath) {
                files[remoteUrl] = localPath
            }
        }
    }

    return {
        updated_at: Number((value as any).updated_at) || 0,
        files
    }
}

function writeRecord(workspaceId: number, files: Record<string, string>): void {
    const record: OfflineAudioCacheRecord = {
        updated_at: Date.now(),
        files
    }
    try {
        uni.setStorageSync(storageKey(workspaceId), record)
    } catch {
        /* 存储写满时静默失败：本次仍可播放已下载成功的文件 */
    }
}

function fileExists(fs: any, filePath: string): boolean {
    if (!filePath) return false
    try {
        fs.accessSync(filePath)
        const stat = fs.statSync(filePath)
        return stat.isFile() && Number(stat.size) > 0
    } catch {
        return false
    }
}

function removeSavedFileQuietly(fs: any, filePath: string): void {
    if (!filePath) return
    try {
        fs.removeSavedFile({
            filePath,
            success: () => undefined,
            fail: () => undefined
        })
    } catch {
        /* 文件已被系统回收：忽略 */
    }
}

/** 相对资源地址补全域名（downloadFile 必须是完整 URL） */
function normalizeRemoteUrl(url: string): string {
    const value = String(url || '').trim()
    if (!value) return ''
    if (/^https?:/i.test(value)) return value
    let domain = ''
    try {
        domain = String(uni.getStorageSync('domain') || '').trim()
    } catch {
        domain = ''
    }
    if (!domain) return value
    return `${domain.replace(/\/+$/, '')}${value.startsWith('/') ? value : `/${value}`}`
}

/**
 * 读取本场已缓存映射，并通过 accessSync 过滤已被系统回收的失效文件。
 * H5 没有本地文件系统，直接返回空映射（在线播放）。
 */
export function getCachedMap(workspaceId: number): Record<string, string> {
    const key = storageKey(workspaceId)
    const record = readRecordByKey(key)
    if (!record) return {}

    const fs = getFileSystem()
    if (!fs) return {}

    const valid: Record<string, string> = {}
    let dirty = false
    for (const [remoteUrl, localPath] of Object.entries(record.files)) {
        if (fileExists(fs, localPath)) valid[remoteUrl] = localPath
        else dirty = true
    }

    if (dirty) {
        if (Object.keys(valid).length > 0) writeRecord(workspaceId, valid)
        else {
            try {
                uni.removeStorageSync(key)
            } catch {
                /* 忽略 */
            }
        }
    }

    return valid
}

/** 命中有效本地文件时返回本地路径，否则返回 null（调用方回退远端 url） */
export function resolveLocalSrc(workspaceId: number, remoteUrl: string): string | null {
    const url = String(remoteUrl || '').trim()
    if (!url) return null
    const cached = getCachedMap(workspaceId)
    const localPath = cached[url]
    if (!localPath) return null
    const fs = getFileSystem()
    if (!fs) return null
    return fileExists(fs, localPath) ? localPath : null
}

function downloadToTemp(url: string): Promise<string> {
    return new Promise((resolve, reject) => {
        if (!url) {
            reject(new Error('音频地址为空'))
            return
        }
        ;(uni as any).downloadFile({
            url,
            timeout: 60000,
            success: (res: any) => {
                if (Number(res?.statusCode) === 200 && res?.tempFilePath) {
                    resolve(String(res.tempFilePath))
                } else {
                    reject(new Error(`下载失败(${Number(res?.statusCode) || 0})`))
                }
            },
            fail: (err: any) => reject(new Error(String(err?.errMsg || '下载失败')))
        })
    })
}

function saveTempFile(fs: any, tempFilePath: string): Promise<string> {
    return new Promise((resolve, reject) => {
        fs.saveFile({
            tempFilePath,
            success: (res: any) => {
                const savedFilePath = String(res?.savedFilePath || '')
                if (savedFilePath) resolve(savedFilePath)
                else reject(new Error('保存本地文件失败'))
            },
            fail: (err: any) => reject(new Error(String(err?.errMsg || '保存本地文件失败')))
        })
    })
}

/**
 * 逐首顺序下载本场配乐。
 *
 * 已命中有效本地文件的直接跳过，不重复消耗流量；
 * 每首落盘后立即写 Storage，下载中途退出也能保住已完成部分。
 */
export async function downloadAllTracks(
    workspaceId: number,
    manifest: Array<{ track_id: number; track_title: string; audio_url: string }>,
    onProgress?: (info: OfflineAudioProgress) => void
): Promise<OfflineAudioDownloadResult> {
    const fs = getFileSystem()
    if (!fs) {
        return { cachedCount: 0, failedCount: 0, unsupported: true }
    }

    const unique: OfflineAudioManifestItem[] = []
    const seen = new Set<string>()
    for (const item of manifest || []) {
        const audioUrl = String(item?.audio_url || '').trim()
        if (!audioUrl || seen.has(audioUrl)) continue
        seen.add(audioUrl)
        unique.push({
            track_id: Number(item?.track_id) || 0,
            track_title: String(item?.track_title || ''),
            audio_url: audioUrl
        })
    }

    const total = unique.length
    const files = { ...getCachedMap(workspaceId) }
    let cachedCount = 0
    let failedCount = 0
    let done = 0

    const emit = (currentTitle: string) => {
        onProgress?.({
            done,
            total,
            percent: total > 0 ? Math.round((done / total) * 100) : 0,
            currentTitle
        })
    }

    emit('')

    for (const item of unique) {
        const title = item.track_title || '未命名曲目'
        const existing = files[item.audio_url]

        if (existing && fileExists(fs, existing)) {
            cachedCount += 1
            done += 1
            emit(title)
            continue
        }

        emit(title)
        try {
            const tempFilePath = await downloadToTemp(normalizeRemoteUrl(item.audio_url))
            const savedFilePath = await saveTempFile(fs, tempFilePath)
            files[item.audio_url] = savedFilePath
            writeRecord(workspaceId, files)
            cachedCount += 1
        } catch {
            failedCount += 1
        }
        done += 1
        emit(title)
    }

    return { cachedCount, failedCount }
}

/**
 * 回收超过 maxAgeDays 天的旧场次缓存与本地文件，返回清理的场次数。
 * 在小程序冷启动 / 进入音控台时调用，守住 200MB 本地配额。
 */
export function cleanupExpiredCaches(maxAgeDays = DEFAULT_MAX_AGE_DAYS): number {
    const days = Math.max(1, Number(maxAgeDays) || DEFAULT_MAX_AGE_DAYS)
    const maxAgeMs = days * 24 * 60 * 60 * 1000
    const now = Date.now()
    const fs = getFileSystem()

    let keys: string[] = []
    try {
        const info = uni.getStorageInfoSync()
        keys = Array.isArray((info as any)?.keys) ? (info as any).keys : []
    } catch {
        return 0
    }

    let removed = 0
    for (const key of keys) {
        if (!key.startsWith(CACHE_KEY_PREFIX)) continue

        const record = readRecordByKey(key)
        if (!record) {
            try {
                uni.removeStorageSync(key)
                removed += 1
            } catch {
                /* 忽略 */
            }
            continue
        }

        if (now - record.updated_at <= maxAgeMs) continue

        if (fs) {
            for (const localPath of Object.values(record.files)) {
                removeSavedFileQuietly(fs, localPath)
            }
        }
        try {
            uni.removeStorageSync(key)
            removed += 1
        } catch {
            /* 忽略 */
        }
    }

    return removed
}

/** 手动清理本场缓存（本地文件 + Storage 记录） */
export function clearWorkspaceCache(workspaceId: number): void {
    const key = storageKey(workspaceId)
    const record = readRecordByKey(key)
    const fs = getFileSystem()
    if (fs && record) {
        for (const localPath of Object.values(record.files)) {
            removeSavedFileQuietly(fs, localPath)
        }
    }
    try {
        uni.removeStorageSync(key)
    } catch {
        /* 忽略 */
    }
}

export function getCacheStats(workspaceId: number): OfflineAudioCacheStats {
    const map = getCachedMap(workspaceId)
    const paths = Object.values(map)
    const fs = getFileSystem()
    let totalBytes = 0
    if (fs && typeof fs.statSync === 'function') {
        for (const p of paths) {
            try {
                const stat = fs.statSync(p)
                if (stat && Number.isFinite(Number(stat.size))) {
                    totalBytes += Number(stat.size)
                }
            } catch {
                /* 忽略单文件统计异常 */
            }
        }
    }
    const mb = totalBytes / (1024 * 1024)
    const formattedSize =
        totalBytes <= 0 ? '' : mb >= 1 ? `${mb.toFixed(1)} MB` : `${Math.max(1, Math.round(totalBytes / 1024))} KB`
    return {
        cachedCount: paths.length,
        totalBytes,
        formattedSize
    }
}

export function useOfflineAudioCache() {
    return {
        getCachedMap,
        getCacheStats,
        resolveLocalSrc,
        downloadAllTracks,
        cleanupExpiredCaches,
        clearWorkspaceCache
    }
}
