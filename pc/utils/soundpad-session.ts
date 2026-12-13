/**
 * 演播音控台「场次会话」纯函数与状态机（零 DOM / Nuxt / Vue 依赖）。
 *
 * 为什么单独成模块：PC 演播音控台与小程序督导音控台都要做到「零错播、零跳环」，
 * 关键在于把「当前场次（workspace + program 版本）」当成一等公民：
 *   - 缓存键必须带场次前缀，否则上一场的内存 blob 会污染下一场；
 *   - 环节推进必须先固定目标编号再写入，避免读修改后的 computed 造成跳环；
 *   - 异步回调必须校验会话代次（sessionSeq），否则退场/切场后旧回调仍会落库或起播。
 *
 * 约束：仅使用可被 Node 原生类型擦除（type stripping）的语法，
 * 禁止 `enum` 与构造函数参数属性，确保 `node --test` 可直接加载本文件。
 */

export interface SoundpadSceneRef {
    scene_no: number
}

export interface SoundpadManifestRef {
    audio_url?: string
}

export interface SoundpadSessionState {
    sessionSeq: number
    padCode: string
    workspaceId: number
    versionNo: number
    activeSceneNo: number
    audioSourceKey: string
}

export function buildSoundpadScopePrefix(workspaceId: number, versionNo: number): string {
    return `ws:${Math.max(0, Number(workspaceId) || 0)}:v:${Math.max(0, Number(versionNo) || 0)}:`
}

export function buildSoundpadTrackCacheKey(
    workspaceId: number,
    versionNo: number,
    audioUrl: string
): string {
    return `${buildSoundpadScopePrefix(workspaceId, versionNo)}${String(audioUrl || '').trim()}`
}

/**
 * 按 scene_no 升序定位上/下一环的目标编号。
 * 不修改入参数组；找不到目标时返回 null，调用方必须直接放弃推进。
 */
export function resolveStepTargetSceneNo(
    scenes: SoundpadSceneRef[],
    activeSceneNo: number,
    direction: 'prev' | 'next'
): number | null {
    const list = Array.isArray(scenes) ? scenes.slice() : []
    const sorted = list.sort((a, b) => Number(a?.scene_no || 0) - Number(b?.scene_no || 0))
    const current = Number(activeSceneNo) || 0

    if (direction === 'next') {
        for (const scene of sorted) {
            const no = Number(scene?.scene_no || 0)
            if (no > current) return no
        }
        return null
    }

    for (let i = sorted.length - 1; i >= 0; i -= 1) {
        const no = Number(sorted[i]?.scene_no || 0)
        if (no < current) return no
    }
    return null
}

/** 统计去重后的非空 audio_url 数量（真正需要预载的曲目数） */
export function countUniqueManifestTracks(manifest: SoundpadManifestRef[]): number {
    const list = Array.isArray(manifest) ? manifest : []
    const unique = new Set<string>()
    for (const item of list) {
        const url = String(item?.audio_url || '').trim()
        if (url) unique.add(url)
    }
    return unique.size
}

/** 仅统计「当前场次」已命中内存缓存的曲目数，严禁把上一场或旧版本缓存算进来 */
export function countCurrentSessionCachedTracks(
    manifest: SoundpadManifestRef[],
    blobMap: Record<string, string>,
    workspaceId: number,
    versionNo: number
): number {
    const list = Array.isArray(manifest) ? manifest : []
    const map = blobMap || {}
    const unique = new Set<string>()
    for (const item of list) {
        const url = String(item?.audio_url || '').trim()
        if (url) unique.add(url)
    }
    let cached = 0
    unique.forEach((url) => {
        if (map[buildSoundpadTrackCacheKey(workspaceId, versionNo, url)]) cached += 1
    })
    return cached
}

/** 校验 audioSourceKey 是否属于当前场次且指向合法曲目 */
export function isAudioSourceBelongingToSession(
    audioSourceKey: string,
    workspaceId: number,
    versionNo: number,
    validUrls: string[]
): boolean {
    const key = String(audioSourceKey || '').trim()
    if (!key) return false

    const prefix = buildSoundpadScopePrefix(workspaceId, versionNo)
    if (!key.startsWith(prefix)) return false

    const url = key.slice(prefix.length)
    if (!url) return false

    const valid = new Set<string>()
    const list = Array.isArray(validUrls) ? validUrls : []
    for (const item of list) {
        const value = String(item || '').trim()
        if (value) valid.add(value)
    }
    return valid.has(url)
}

export function createSoundpadSessionController(hooks?: {
    revokeUrl?: (blobUrl: string) => void
}) {
    const state: SoundpadSessionState = {
        sessionSeq: 0,
        padCode: '',
        workspaceId: 0,
        versionNo: 0,
        activeSceneNo: 0,
        audioSourceKey: ''
    }

    const blobMap: Record<string, string> = {}

    function clearBlobs() {
        const urls = Object.values(blobMap)
        for (const url of urls) {
            try {
                hooks?.revokeUrl?.(url)
            } catch {
                /* 释放失败不影响切场 */
            }
        }
        for (const key of Object.keys(blobMap)) {
            delete blobMap[key]
        }
    }

    function getState(): Readonly<SoundpadSessionState> {
        return state
    }

    function getBlobMap(): Readonly<Record<string, string>> {
        return blobMap
    }

    function enterSession(params: {
        padCode: string
        workspaceId: number
        versionNo: number
        initialSceneNo: number
    }): number {
        clearBlobs()
        state.sessionSeq += 1
        state.audioSourceKey = ''
        state.padCode = String(params?.padCode || '')
        state.workspaceId = Math.max(0, Number(params?.workspaceId) || 0)
        state.versionNo = Math.max(0, Number(params?.versionNo) || 0)
        state.activeSceneNo = Number(params?.initialSceneNo) || 0
        return state.sessionSeq
    }

    function leaveSession(): number {
        state.sessionSeq += 1
        clearBlobs()
        state.padCode = ''
        state.workspaceId = 0
        state.versionNo = 0
        state.activeSceneNo = 0
        state.audioSourceKey = ''
        return state.sessionSeq
    }

    function isCurrentSession(seq: number, padCodeSnapshot?: string): boolean {
        if (Number(seq) !== state.sessionSeq) return false
        if (padCodeSnapshot === undefined) return true
        return state.padCode === padCodeSnapshot && state.padCode !== ''
    }

    function step(
        scenes: SoundpadSceneRef[],
        direction: 'prev' | 'next'
    ): { changed: boolean; targetSceneNo: number | null; previousSceneNo: number } {
        const targetSceneNo = resolveStepTargetSceneNo(scenes, state.activeSceneNo, direction)
        if (targetSceneNo === null) {
            return { changed: false, targetSceneNo: null, previousSceneNo: state.activeSceneNo }
        }
        const previousSceneNo = state.activeSceneNo
        state.activeSceneNo = targetSceneNo
        return { changed: true, targetSceneNo, previousSceneNo }
    }

    function setCachedBlob(seq: number, audioUrl: string, blobUrl: string): boolean {
        if (Number(seq) !== state.sessionSeq) {
            try {
                hooks?.revokeUrl?.(blobUrl)
            } catch {
                /* 忽略 */
            }
            return false
        }
        blobMap[buildSoundpadTrackCacheKey(state.workspaceId, state.versionNo, audioUrl)] = blobUrl
        return true
    }

    function resolvePlayableSource(audioUrl: string): {
        cacheKey: string
        src: string
        isBlob: boolean
    } {
        const url = String(audioUrl || '').trim()
        const cacheKey = buildSoundpadTrackCacheKey(state.workspaceId, state.versionNo, url)
        const blobSrc = blobMap[cacheKey]
        return {
            cacheKey,
            src: blobSrc || url,
            isBlob: Boolean(blobSrc)
        }
    }

    function setAudioSourceKey(cacheKey: string): void {
        state.audioSourceKey = String(cacheKey || '')
    }

    function isCurrentAudioSourceValid(validUrls: string[]): boolean {
        return isAudioSourceBelongingToSession(
            state.audioSourceKey,
            state.workspaceId,
            state.versionNo,
            validUrls
        )
    }

    return {
        getState,
        getBlobMap,
        enterSession,
        leaveSession,
        isCurrentSession,
        step,
        setCachedBlob,
        resolvePlayableSource,
        setAudioSourceKey,
        isCurrentAudioSourceValid
    }
}
