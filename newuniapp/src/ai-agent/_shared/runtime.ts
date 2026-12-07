/**
 * 微信 AI 开发模式 —— 独立分包共享运行时
 * ---------------------------------------------------------------
 * 独立分包不允许依赖主包代码，所以这里：
 *   · 不 import uni，也不 import @/request；
 *   · 全部能力基于 (globalThis as any).wx；
 *   · token 存储格式与主包 src/utils/cache.ts 对齐（key: app_token）。
 *
 * 构建时由 esbuild define 注入：
 *   __AI_API_BASE_URL__ / __AI_APP_VERSION__
 */

import type {
    AgentApiHandler,
    AgentApiResult,
    AgentMiddleware,
    DictionaryResolveInput,
    DictionaryResolveResult,
    HandoffData,
    HandoffResolver,
    ApiCallSpec,
    RegionSelection,
    WxSkillInstance
} from './types'

declare const __AI_API_BASE_URL__: string
declare const __AI_APP_VERSION__: string

export const API_BASE_URL: string =
    typeof __AI_API_BASE_URL__ !== 'undefined' ? __AI_API_BASE_URL__ : 'https://www.gelinshe.com'

export const APP_VERSION: string =
    typeof __AI_APP_VERSION__ !== 'undefined' ? __AI_APP_VERSION__ : '1.9.4'

const TOKEN_KEY = 'app_token'
const DICT_TTL_MS = 15 * 60 * 1000

function getWx(): any {
    return (globalThis as any).wx
}

function nowSeconds(): number {
    return Math.round(Date.now() / 1000)
}

/* ------------------------------------------------------------------ */
/* Storage Token（与主包 cache.ts 的 app_token 结构一致）              */
/* ------------------------------------------------------------------ */

export function readStoredToken(): string {
    const wx = getWx()
    if (!wx || typeof wx.getStorageSync !== 'function') return ''
    try {
        const raw = wx.getStorageSync(TOKEN_KEY)
        if (!raw) return ''
        if (typeof raw !== 'string') {
            return raw && typeof raw === 'object' && raw.value ? String(raw.value) : ''
        }
        const trimmed = raw.trim()
        if (!trimmed) return ''
        if (!trimmed.startsWith('{')) return raw // 纯字符串兜底
        let parsed: any
        try {
            parsed = JSON.parse(trimmed)
        } catch (e) {
            return raw
        }
        if (!parsed || typeof parsed !== 'object') return raw
        const expire = Number(parsed.expire)
        if (expire > 0 && expire < nowSeconds()) {
            clearStoredToken()
            return ''
        }
        return parsed.value ? String(parsed.value) : ''
    } catch (e) {
        return ''
    }
}

export function writeStoredToken(token: string): void {
    const wx = getWx()
    if (!wx || typeof wx.setStorageSync !== 'function') return
    try {
        wx.setStorageSync(TOKEN_KEY, JSON.stringify({ expire: '', value: token }))
    } catch (e) {
        /* 存储失败不阻断主流程 */
    }
}

export function clearStoredToken(): void {
    const wx = getWx()
    if (!wx || typeof wx.removeStorageSync !== 'function') return
    try {
        wx.removeStorageSync(TOKEN_KEY)
    } catch (e) {
        /* ignore */
    }
}

/* ------------------------------------------------------------------ */
/* wx 回调 / Promise 双兼容调用                                        */
/* ------------------------------------------------------------------ */

function wxInvoke<T = any>(
    executor: (handlers: { success: (res: T) => void; fail: (err: any) => void }) => any,
    timeoutMs = 20000
): Promise<T> {
    return new Promise<T>((resolveFn, rejectFn) => {
        let settled = false
        let timer: any = null
        const finish = (fn: () => void) => {
            if (settled) return
            settled = true
            if (timer) clearTimeout(timer)
            fn()
        }
        const done = (res: T) => finish(() => resolveFn(res))
        const fail = (err: any) => finish(() => rejectFn(err))
        timer = setTimeout(() => fail({ errMsg: 'timeout' }), timeoutMs)
        try {
            const maybe = executor({ success: done, fail })
            if (maybe && typeof maybe.then === 'function') {
                maybe.then(done, fail)
            }
        } catch (err) {
            fail(err)
        }
    })
}

/* ------------------------------------------------------------------ */
/* 隐私授权                                                           */
/* ------------------------------------------------------------------ */

export async function ensurePrivacyAuthorized(): Promise<boolean> {
    const wx = getWx()
    if (!wx || typeof wx.requestAgentPrivacyAuthorization !== 'function') return true
    try {
        const res: any = await wx.requestAgentPrivacyAuthorization({
            privacyAgreements: [
                { name: '用户服务协议', path: 'pages/agreement/agreement?type=service' },
                { name: '隐私政策', path: 'pages/agreement/agreement?type=privacy' }
            ]
        })
        return Boolean(res && res.authorized)
    } catch (e) {
        return false
    }
}

/* ------------------------------------------------------------------ */
/* 登录 / 手机号绑定                                                  */
/* ------------------------------------------------------------------ */

export async function loginSilently(): Promise<{ ok: boolean; token?: string; reason?: string }> {
    const authorized = await ensurePrivacyAuthorized()
    if (!authorized) return { ok: false, reason: 'privacy_not_authorized' }

    const wx = getWx()
    if (!wx || typeof wx.login !== 'function') return { ok: false, reason: 'wx_unavailable' }

    let code = ''
    try {
        code = String((await wxInvoke<any>((h) => wx.login(h), 15000))?.code || '')
    } catch (e) {
        return { ok: false, reason: 'login_failed' }
    }
    if (!code) return { ok: false, reason: 'no_code' }

    const res = await aiRequest<{ token?: string }>({
        url: '/api/login/mnpLogin',
        method: 'POST',
        data: { code },
        authMode: 'none'
    })
    if (!res.ok) return { ok: false, reason: res.message }

    const token = String((res.data as any)?.token || '')
    if (!token) return { ok: false, reason: 'no_token' }
    writeStoredToken(token)
    return { ok: true, token }
}

export async function bindPhoneInteractive(
    token: string
): Promise<{ ok: boolean; mobile?: string; reason?: string }> {
    const authorized = await ensurePrivacyAuthorized()
    if (!authorized) return { ok: false, reason: 'privacy_not_authorized' }

    const wx = getWx()
    if (!wx || typeof wx.getPhoneNumber !== 'function') return { ok: false, reason: 'wx_unavailable' }

    let code = ''
    try {
        const res: any = await wxInvoke<any>((h) => wx.getPhoneNumber(h), 30000)
        code = String(res?.code || res?.detail?.code || '')
    } catch (e) {
        return { ok: false, reason: 'phone_cancelled' }
    }
    if (!code) return { ok: false, reason: 'no_phone_code' }

    const res = await aiRequest<{ mobile?: string }>({
        url: '/api/user/getMobileByMnp',
        method: 'POST',
        data: { code },
        authMode: 'none',
        token
    })
    if (!res.ok) return { ok: false, reason: res.message }

    // 后端 code=1 即视为绑定成功；data 可能为空，mobile 允许为空字符串
    const mobile = String((res.data as any)?.mobile || '')
    return { ok: true, mobile }
}

/* ------------------------------------------------------------------ */
/* 统一请求封装                                                        */
/* ------------------------------------------------------------------ */

export interface AiRequestOptions {
    url: string
    method?: 'GET' | 'POST'
    data?: Record<string, any>
    authMode?: 'none' | 'optional' | 'required'
    idempotent?: boolean
    timeout?: number
    /** 内部使用：显式指定 token（如手机号绑定），默认取本地存储 */
    token?: string
}

export interface AiRequestSuccess<T = any> {
    ok: true
    data: T
    code?: number
}

export interface AiRequestFailure {
    ok: false
    message: string
    code?: number
    needBindMobile?: boolean
    authRejected?: boolean
}

export type AiRequestResult<T = any> = AiRequestSuccess<T> | AiRequestFailure

function resolveUrl(url: string): string {
    if (/^https?:\/\//i.test(url)) return url
    let path = url.startsWith('/') ? url : `/${url}`
    // 后端路由统一挂在 /api 下：/service/categoryTree 等相对路径自动补齐前缀
    if (path !== '/api' && !path.startsWith('/api/')) path = `/api${path}`
    return `${API_BASE_URL}${path}`
}

function makeIdempotencyKey(): string {
    return `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}`
}

function parseJsonSafe(text: string): any {
    try {
        return JSON.parse(text)
    } catch (e) {
        return null
    }
}

export function buildQueryString(
    params: Record<string, string | number | undefined | null>
): string {
    const parts: string[] = []
    for (const key of Object.keys(params)) {
        const value = params[key]
        if (value === undefined || value === null || value === '') continue
        parts.push(`${encodeURIComponent(key)}=${encodeURIComponent(String(value))}`)
    }
    return parts.join('&')
}

function requestOnce<T>(opts: AiRequestOptions, token: string): Promise<AiRequestResult<T>> {
    return new Promise<AiRequestResult<T>>((resolveFn) => {
        const wx = getWx()
        if (!wx || typeof wx.request !== 'function') {
            resolveFn({ ok: false, message: '微信请求能力不可用' })
            return
        }

        const method = opts.method || 'GET'
        const header: Record<string, string> = {
            'Content-Type': 'application/json;charset=UTF-8',
            version: APP_VERSION
        }
        if (token) header.token = token
        if (opts.idempotent) header['Idempotency-Key'] = makeIdempotencyKey()

        let url = resolveUrl(opts.url)
        let data = opts.data
        if (method === 'GET' && data) {
            const query = buildQueryString(
                data as Record<string, string | number | undefined | null>
            )
            if (query) url += (url.includes('?') ? '&' : '?') + query
            data = undefined
        }

        wxInvoke<any>((handlers) =>
            wx.request({
                url,
                method,
                header,
                data,
                timeout: opts.timeout || 20000,
                dataType: 'json',
                success: handlers.success,
                fail: handlers.fail
            }),
            (opts.timeout || 20000) + 2000
        ).then(
            (response: any) => {
                const payload =
                    typeof response?.data === 'string'
                        ? parseJsonSafe(response.data)
                        : response?.data
                if (!payload || typeof payload !== 'object') {
                    resolveFn({
                        ok: false,
                        message: '响应格式异常',
                        code: Number(response?.statusCode || 0)
                    })
                    return
                }
                const code = Number(payload.code)
                if (code === 1 || code === 2) {
                    resolveFn({ ok: true, data: payload.data as T, code })
                    return
                }
                const message = String(payload.msg || payload.message || '请求失败')
                if (code === -1) {
                    resolveFn({
                        ok: false,
                        message,
                        code,
                        needBindMobile: Boolean(
                            payload.data && (payload.data as any).need_bind_mobile
                        ),
                        authRejected: true
                    })
                    return
                }
                resolveFn({ ok: false, message, code })
            },
            (error: any) => {
                resolveFn({
                    ok: false,
                    message: String(error?.errMsg || error?.message || '网络请求失败')
                })
            }
        )
    })
}

export async function aiRequest<T = any>(opts: AiRequestOptions): Promise<AiRequestResult<T>> {
    const authMode = opts.authMode || 'none'
    let token =
        opts.token !== undefined ? opts.token : authMode === 'none' ? '' : readStoredToken()

    try {
        if (authMode === 'required' && !token) {
            const login = await loginSilently()
            if (!login.ok || !login.token) {
                return {
                    ok: false,
                    message: login.reason || '登录失败',
                    authRejected: true
                }
            }
            token = login.token
        }

        const first = await requestOnce<T>(opts, token)
        if (first.ok) return first

        if (first.code === -1) {
            if (authMode === 'required') {
                if (first.needBindMobile) {
                    const bound = await bindPhoneInteractive(token)
                    if (!bound.ok) {
                        return {
                            ok: false,
                            message: bound.reason || '手机号绑定失败',
                            code: -1,
                            needBindMobile: true,
                            authRejected: true
                        }
                    }
                    return await requestOnce<T>(opts, token)
                }
                clearStoredToken()
                const login = await loginSilently()
                if (!login.ok || !login.token) {
                    return {
                        ok: false,
                        message: login.reason || '登录已失效',
                        code: -1,
                        authRejected: true
                    }
                }
                const retried = await requestOnce<T>(opts, login.token)
                // 重登后仍要求绑定手机号：继续走手机号绑定并重放一次
                if (!retried.ok && retried.code === -1 && retried.needBindMobile) {
                    const bound = await bindPhoneInteractive(login.token)
                    if (!bound.ok) {
                        return {
                            ok: false,
                            message: bound.reason || '手机号绑定失败',
                            code: -1,
                            needBindMobile: true,
                            authRejected: true
                        }
                    }
                    return await requestOnce<T>(opts, login.token)
                }
                return retried
            }
            if (authMode === 'optional' && token) {
                clearStoredToken()
                return await requestOnce<T>(opts, '')
            }
        }

        return first
    } catch (error: any) {
        return {
            ok: false,
            message: String(error?.message || error?.errMsg || '请求异常'),
            code: undefined
        }
    }
}

/* ------------------------------------------------------------------ */
/* 自然语言字典解析（内存缓存 + 单飞）                                 */
/* ------------------------------------------------------------------ */

interface DictionarySnapshot {
    categories: any[]
    region: any[]
    tags: any[]
    fetchedAt: number
}

let dictionaryCache: DictionarySnapshot | null = null
let dictionaryInflight: Promise<DictionarySnapshot> | null = null

function toDictionaryArray(value: any): any[] {
    if (Array.isArray(value)) return value
    if (!value || typeof value !== 'object') return []
    for (const key of ['list', 'items', 'data', 'rows', 'children', 'tree']) {
        if (Array.isArray((value as any)[key])) return (value as any)[key]
    }
    return []
}

function pickDictionaryArray(result: AiRequestResult<any>): any[] {
    if (!result.ok) return []
    return toDictionaryArray(result.data)
}

async function loadWeddingDictionary(): Promise<DictionarySnapshot> {
    const now = Date.now()
    if (dictionaryCache && now - dictionaryCache.fetchedAt < DICT_TTL_MS) {
        return dictionaryCache
    }
    if (dictionaryInflight) return dictionaryInflight

    const task = (async () => {
        const [categoryRes, regionRes, tagRes] = await Promise.all([
            aiRequest<any>({ url: '/service/categoryTree', method: 'GET', authMode: 'none' }),
            aiRequest<any>({ url: '/region/serviceTree', method: 'GET', authMode: 'none' }),
            aiRequest<any>({ url: '/service/tags', method: 'GET', authMode: 'none' })
        ])
        const snapshot: DictionarySnapshot = {
            categories: pickDictionaryArray(categoryRes),
            region: pickDictionaryArray(regionRes),
            tags: pickDictionaryArray(tagRes),
            fetchedAt: Date.now()
        }
        if (!snapshot.categories.length && !snapshot.region.length && dictionaryCache) {
            return dictionaryCache
        }
        dictionaryCache = snapshot
        return snapshot
    })()

    dictionaryInflight = task
    try {
        return await task
    } finally {
        dictionaryInflight = null
    }
}

function nodeName(node: any): string {
    if (!node || typeof node !== 'object') return ''
    for (const key of ['name', 'label', 'title', 'text']) {
        const value = (node as any)[key]
        if (typeof value === 'string' && value.trim()) return value.trim()
    }
    return ''
}

function nodeCode(node: any): string {
    if (!node || typeof node !== 'object') return ''
    for (const key of ['code', 'value', 'id', 'region_code', 'category_id', 'tag_id']) {
        const value = (node as any)[key]
        if (value !== undefined && value !== null && value !== '') return String(value)
    }
    return ''
}

function nodeChildren(node: any): any[] {
    if (!node || typeof node !== 'object') return []
    for (const key of ['children', 'child', 'list', 'items', 'sub']) {
        if (Array.isArray((node as any)[key])) return (node as any)[key]
    }
    return []
}

/** 去掉行政区后缀，便于「杭州市」与「杭州」互匹配 */
const REGION_SUFFIX_RE =
    /(壮族自治区|回族自治区|维吾尔自治区|内蒙古自治区|特别行政区|自治区|自治州|地区|盟|省|市|区|县|旗)$/

function normalizeRegionName(name: string): string {
    return String(name || '')
        .trim()
        .replace(REGION_SUFFIX_RE, '')
}

function normalizeRegionText(text: string): string {
    return String(text || '')
        .replace(
            /(壮族自治区|回族自治区|维吾尔自治区|内蒙古自治区|特别行政区|自治区|自治州|地区|盟|省|市|区|县|旗)/g,
            ''
        )
        .replace(/\s+/g, '')
}

interface FlatRegion {
    code: string
    name: string
    provinceCode: string
    provinceName: string
    cityCode: string
    cityName: string
}

function flattenRegion(tree: any[]): {
    provinces: FlatRegion[]
    cities: FlatRegion[]
    districts: FlatRegion[]
} {
    const provinces: FlatRegion[] = []
    const cities: FlatRegion[] = []
    const districts: FlatRegion[] = []

    const walk = (nodes: any[], depth: number, province?: any, city?: any): void => {
        for (const raw of nodes) {
            if (!raw || typeof raw !== 'object') continue
            if (depth === 0) {
                const name = String(raw.province_name || '').trim() || nodeName(raw)
                const code = String(raw.province_code || '').trim() || nodeCode(raw)
                if (!name) continue
                const children = Array.isArray(raw.cities) ? raw.cities : nodeChildren(raw)
                const item: FlatRegion = {
                    code,
                    name,
                    provinceCode: code,
                    provinceName: name,
                    cityCode: '',
                    cityName: ''
                }
                provinces.push(item)
                walk(children, 1, item, undefined)
            } else if (depth === 1) {
                const name = String(raw.city_name || '').trim() || nodeName(raw)
                const code = String(raw.city_code || '').trim() || nodeCode(raw)
                if (!name) continue
                const children = Array.isArray(raw.districts) ? raw.districts : nodeChildren(raw)
                const item: FlatRegion = {
                    code,
                    name,
                    provinceCode: String(raw.province_code || province?.code || ''),
                    provinceName: String(raw.province_name || province?.name || ''),
                    cityCode: code,
                    cityName: name
                }
                cities.push(item)
                walk(children, 2, province, item)
            } else {
                const name = String(raw.district_name || '').trim() || nodeName(raw)
                const code = String(raw.district_code || '').trim() || nodeCode(raw)
                if (!name) continue
                districts.push({
                    code,
                    name,
                    provinceCode: String(raw.province_code || province?.code || ''),
                    provinceName: String(raw.province_name || province?.name || ''),
                    cityCode: String(raw.city_code || city?.code || ''),
                    cityName: String(raw.city_name || city?.name || '')
                })
            }
        }
    }

    walk(tree, 0)
    return { provinces, cities, districts }
}

function flattenSimpleTree(nodes: any[], out: any[] = []): any[] {
    for (const raw of nodes) {
        if (!raw || typeof raw !== 'object') continue
        if (nodeName(raw)) out.push(raw)
        const children = nodeChildren(raw)
        if (children.length) flattenSimpleTree(children, out)
    }
    return out
}

/** 品类别名：左侧为标准词，右侧为可被用户输入的关键词 */
const CATEGORY_ALIASES: Array<{ canonical: string; keywords: string[] }> = [
    { canonical: '司仪', keywords: ['司仪', '主持', '主持人'] },
    { canonical: '督导', keywords: ['督导'] },
    { canonical: '管家', keywords: ['管家'] },
    { canonical: '统筹', keywords: ['统筹'] },
    { canonical: '化妆', keywords: ['化妆', '跟妆'] },
    { canonical: '摄影', keywords: ['摄影'] },
    { canonical: '摄像', keywords: ['摄像'] }
]

export async function resolveWeddingDictionary(
    input: DictionaryResolveInput
): Promise<DictionaryResolveResult> {
    const result: DictionaryResolveResult = {}
    let snapshot: DictionarySnapshot
    try {
        snapshot = await loadWeddingDictionary()
    } catch (e) {
        return result
    }

    /* 区域 */
    const { cities, districts } = flattenRegion(snapshot.region)
    if (cities.length) {
        result.availableCities = cities.map((c) => c.name).slice(0, 20)
    }
    const rawRegionText = [input.province, input.city, input.district, input.region, input.text]
        .filter((part) => typeof part === 'string' && part.trim())
        .join(' ')
    const regionText = normalizeRegionText(rawRegionText)

    let bestDistrict: FlatRegion | null = null
    let bestDistrictScore = -1
    if (regionText) {
        for (const district of districts) {
            const districtName = normalizeRegionName(district.name)
            const hitNormalized = districtName.length >= 2 && regionText.includes(districtName)
            const hitRaw = district.name.length >= 2 && rawRegionText.includes(district.name)
            if (!hitNormalized && !hitRaw) continue
            const cityHit = district.cityName
                ? regionText.includes(normalizeRegionName(district.cityName))
                : false
            const provinceHit = district.provinceName
                ? regionText.includes(normalizeRegionName(district.provinceName))
                : false
            const score =
                (cityHit ? 4 : 0) + (provinceHit ? 2 : 0) + districtName.length / 1000
            if (score > bestDistrictScore) {
                bestDistrictScore = score
                bestDistrict = district
            }
        }
    }

    if (bestDistrict) {
        const region: RegionSelection = {
            province_code: bestDistrict.provinceCode,
            province_name: bestDistrict.provinceName,
            city_code: bestDistrict.cityCode,
            city_name: bestDistrict.cityName,
            district_code: bestDistrict.code,
            district_name: bestDistrict.name
        }
        result.region = region
    } else if (regionText) {
        let bestCity: FlatRegion | null = null
        let bestCityScore = -1
        for (const city of cities) {
            const cityName = normalizeRegionName(city.name)
            if (cityName.length < 2 || !regionText.includes(cityName)) continue
            const provinceHit = city.provinceName
                ? regionText.includes(normalizeRegionName(city.provinceName))
                : false
            const score = (provinceHit ? 2 : 0) + cityName.length / 1000
            if (score > bestCityScore) {
                bestCityScore = score
                bestCity = city
            }
        }
        if (bestCity) {
            const matchedCity: FlatRegion = bestCity
            result.cityMatched = {
                province_code: matchedCity.provinceCode,
                province_name: matchedCity.provinceName,
                city_code: matchedCity.cityCode,
                city_name: matchedCity.cityName
            }
            result.districtOptions = districts
                .filter((district) => district.cityCode === matchedCity.cityCode)
                .map((district) => ({ code: district.code, name: district.name }))
        }
    }

    /* 品类 */
    const categories = flattenSimpleTree(snapshot.categories)
    const categoryText = [input.category, input.categoryName, input.text]
        .filter((part) => typeof part === 'string' && part.trim())
        .join(' ')
    if (categoryText) {
        for (const category of categories) {
            const categoryName = nodeName(category)
            if (!categoryName) continue
            let matched = categoryText.includes(categoryName)
            if (!matched) {
                for (const alias of CATEGORY_ALIASES) {
                    const nameHitsAlias =
                        categoryName.includes(alias.canonical) ||
                        alias.keywords.some((keyword) => categoryName.includes(keyword))
                    if (!nameHitsAlias) continue
                    if (alias.keywords.some((keyword) => categoryText.includes(keyword))) {
                        matched = true
                        break
                    }
                }
            }
            if (matched) {
                result.category_id = nodeCode(category)
                result.category_name = categoryName
                break
            }
        }
    }

    /* 风格标签 */
    const tags = flattenSimpleTree(snapshot.tags)
    const styleKeywords = input.styleKeywords || input.tags || []
    const tagText = [
        styleKeywords.join(' '),
        input.text,
        input.category,
        input.categoryName
    ]
        .filter((part) => typeof part === 'string' && part.trim())
        .join(' ')
    if (tagText) {
        const matchedTags: any[] = []
        for (const tag of tags) {
            const tagName = nodeName(tag)
            if (!tagName || !tagText.includes(tagName)) continue
            if (matchedTags.some((item) => nodeName(item) === tagName)) continue
            matchedTags.push(tag)
            if (matchedTags.length >= 5) break
        }
        if (matchedTags.length) {
            result.matched_tags = matchedTags.map((tag) => nodeName(tag))
            result.tag_ids = matchedTags.map((tag) => nodeCode(tag))
        }
    }

    return result
}

/* ------------------------------------------------------------------ */
/* 结果构造器                                                          */
/* ------------------------------------------------------------------ */

export interface OkResultInput {
    fact?: string
    nextAction?: string
    structuredContent?: Record<string, unknown>
    handoff?: HandoffResolver | HandoffData
    apiCalls?: ApiCallSpec[]
}

export function okResult(input: OkResultInput = {}): AgentApiResult {
    const lines: string[] = []
    if (input.fact && input.fact.trim()) lines.push(input.fact.trim())
    if (input.nextAction && input.nextAction.trim()) {
        lines.push(`下一步：${input.nextAction.trim()}`)
    }
    if (!lines.length) lines.push('已完成。')

    const result: AgentApiResult = {
        content: [{ type: 'text', text: lines.join('\n') }]
    }
    if (input.structuredContent) result.structuredContent = input.structuredContent
    if (input.handoff) result.handoff = input.handoff
    if (input.apiCalls && input.apiCalls.length) result.apiCalls = input.apiCalls
    return result
}

export interface ErrResultInput {
    fact?: string
    nextAction?: string
    forbidRepeat?: boolean
}

export function errResult(input: ErrResultInput = {}): AgentApiResult {
    const lines: string[] = [input.fact && input.fact.trim() ? input.fact.trim() : '操作未完成。']
    if (input.nextAction && input.nextAction.trim()) {
        lines.push(`下一步：${input.nextAction.trim()}`)
    }
    if (input.forbidRepeat !== false) {
        lines.push('请勿重复调用同一接口。')
    }
    return {
        content: [{ type: 'text', text: lines.join('\n') }],
        isError: true
    }
}

/* ------------------------------------------------------------------ */
/* SKILL 创建与鉴权                                                    */
/* ------------------------------------------------------------------ */

/**
 * 鉴权中间件：对 requireAuthApiNames 内的接口预确认 token 就绪。
 * 只做「尽力登录」，不返回结果、不抛错（未登录的硬拦截在 registerAPI 包装层），
 * 因此严格返回 Promise<void>。
 */
export function createSkillAuthMiddleware(requireAuthApiNames: string[]): AgentMiddleware {
    const requireAuth = new Set(requireAuthApiNames || [])
    return async (ctx, next) => {
        try {
            if (requireAuth.has(ctx.name) && !readStoredToken()) {
                await loginSilently()
            }
        } catch (e) {
            /* 交给 registerAPI 包装层兜底 */
        }
        await next()
    }
}

export interface WeddingSkill {
    skill: WxSkillInstance
    registerAPI(name: string, handler: AgentApiHandler): void
}

/**
 * 创建微信 AI 技能：wx.modelContext.createSkill(skillPath) + 自动挂载鉴权中间件。
 * registerAPI 包装层对 requireAuthApiNames 做前置登录校验，并兜底所有未捕获异常。
 */
export function createWeddingSkill(
    skillPath: string,
    requireAuthApiNames: string[] = []
): WeddingSkill {
    const wx = getWx()
    const modelContext = wx && wx.modelContext
    if (!modelContext || typeof modelContext.createSkill !== 'function') {
        throw new Error('[ai-agent] wx.modelContext.createSkill 不可用，请在微信 AI 运行环境内使用')
    }

    const skill: WxSkillInstance = modelContext.createSkill(skillPath)
    skill.use(createSkillAuthMiddleware(requireAuthApiNames))

    const requireAuth = new Set(requireAuthApiNames)
    const registerAPI = (name: string, handler: AgentApiHandler): void => {
        skill.registerAPI(name, async (args, context) => {
            try {
                if (requireAuth.has(name) && !readStoredToken()) {
                    const login = await loginSilently()
                    if (!login.ok || !login.token) {
                        return errResult({
                            fact: '当前操作需要登录后才能继续。',
                            nextAction: '请先在小程序内完成登录，然后重新发起请求。',
                            forbidRepeat: true
                        })
                    }
                }
                return await handler(args, context)
            } catch (error: any) {
                return errResult({
                    fact: `接口执行异常：${String(error?.message || error?.errMsg || error)}`,
                    nextAction: '稍后重试，或改用小程序页面手动完成。',
                    forbidRepeat: false
                })
            }
        })
    }

    return { skill, registerAPI }
}

