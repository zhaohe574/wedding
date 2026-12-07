import {
    aiRequest,
    buildQueryString,
    createWeddingSkill,
    errResult,
    okResult,
    resolveWeddingDictionary
} from '../../_shared/runtime'
import { makeHandoff } from '../../_shared/types'

const DATE_RE = /^\d{4}-\d{2}-\d{2}$/
const SORTS = ['default', 'price_asc', 'price_desc', 'rating']

function isRealDate(value: string): boolean {
    if (!DATE_RE.test(value)) return false
    const [y, m, d] = value.split('-').map(Number)
    const date = new Date(y, m - 1, d)
    return (
        date.getFullYear() === y &&
        date.getMonth() === m - 1 &&
        date.getDate() === d
    )
}

function stripHtml(input: any): string {
    return String(input ?? '')
        .replace(/<[^>]*>/g, ' ')
        .replace(/&nbsp;/gi, ' ')
        .replace(/\s+/g, ' ')
        .trim()
}

function truncate(text: string, max: number): string {
    return text.length > max ? `${text.slice(0, max - 1)}…` : text
}

function pickList(data: any): any[] {
    if (Array.isArray(data)) return data
    if (!data || typeof data !== 'object') return []
    for (const key of ['lists', 'list', 'dataLists', 'data', 'items', 'rows']) {
        const value = (data as any)[key]
        if (Array.isArray(value)) return value
    }
    return []
}

function pickTotal(data: any, fallback: number): number {
    if (!data || typeof data !== 'object') return fallback
    const raw = Number((data as any).count ?? (data as any).total ?? (data as any).total_count)
    return Number.isFinite(raw) && raw >= 0 ? raw : fallback
}

function toNumberOrNull(value: any): number | null {
    if (value === null || value === undefined || value === '') return null
    const num = Number(value)
    return Number.isFinite(num) ? num : null
}

function displayCategory(raw: string): string {
    const category = raw.trim()
    if (!category) return '婚礼服务'
    return category.startsWith('婚礼') ? category : `婚礼${category}`
}

function staffTitleOf(row: any): string {
    const name = String(row?.name || row?.staff_name || '').trim()
    const category = String(row?.category_name || row?.categoryName || '').trim()
    if (name) return `${name} · ${displayCategory(category)}`
    return `老师 ${row?.id || ''}`.trim()
}

function staffDetailPath(staffId: number, date?: string): string {
    const base = `packages/pkg-catalog/pages/staff-detail/staff-detail?id=${staffId}`
    return date ? `${base}&date=${encodeURIComponent(date)}` : base
}

function bookingPath(staffId: number, packageId: number, date?: string): string {
    const base = `packages/pkg-catalog/pages/booking/booking?staff_id=${staffId}&package_id=${packageId}`
    return date ? `${base}&date=${encodeURIComponent(date)}` : base
}

function packageHighlights(pkg: any): string[] {
    if (Array.isArray(pkg?.includes)) {
        return pkg.includes.map((item: any) => String(item).trim()).filter(Boolean).slice(0, 3)
    }
    const source = String(pkg?.description || pkg?.desc || '').trim()
    if (!source) return []
    return stripHtml(source)
        .split(/[、,，;；\n]/)
        .map((item) => item.trim())
        .filter(Boolean)
        .slice(0, 3)
}

const { registerAPI } = createWeddingSkill('packages/pkg-ai-skills/catalogSkill', [])

/* ------------------------------------------------------------------ */
/* 1. searchWeddingStaff                                               */
/* ------------------------------------------------------------------ */

registerAPI('searchWeddingStaff', async (args) => {
    const rawDate = String(args?.weddingDate || '').trim()
    const weddingDate = isRealDate(rawDate) ? rawDate : ''
    const province = String(args?.province || '').trim()
    const city = String(args?.city || '').trim()
    const district = String(args?.district || '').trim()
    const categoryName = String(args?.categoryName || '').trim()
    const keyword = String(args?.keyword || '').trim()
    const styleKeywords = Array.isArray(args?.styleKeywords)
        ? args.styleKeywords.map((item: any) => String(item)).filter(Boolean)
        : []
    const rawSort = String(args?.sort || '').trim()
    const sort = SORTS.includes(rawSort) ? rawSort : 'default'
    const rawLimit = Number(args?.limit || 6) || 6
    const limit = Math.min(8, Math.max(1, Math.floor(rawLimit)))

    if (rawDate && !weddingDate) {
        return errResult({
            fact: '婚期格式不正确，需要 YYYY-MM-DD。',
            nextAction: '请让用户重新确认婚礼日期。',
            forbidRepeat: true
        })
    }

    const dict = await resolveWeddingDictionary({
        province,
        city,
        district,
        categoryName,
        styleKeywords
    })
    const region = dict.region
    const tagIds = (dict.tag_ids || []).map((id) => String(id)).join(',')

    const params: Record<string, any> = {
        page_no: 1,
        page_size: limit,
        date: weddingDate || undefined,
        keyword: keyword || undefined,
        sort
    }
    if (region) {
        params.province_code = region.province_code
        params.city_code = region.city_code
        params.district_code = region.district_code
    }
    if (dict.category_id) params.category_id = dict.category_id
    if (tagIds) params.tag_ids = tagIds

    const listRes = await aiRequest<any>({
        url: '/staff/lists',
        method: 'GET',
        authMode: 'optional',
        data: params
    })

    if (!listRes.ok) {
        return errResult({
            fact: `老师查询失败：${listRes.message}`,
            nextAction: '稍后重试，或打开老师列表页面手动筛选。',
            forbidRepeat: true
        })
    }

    const rows = pickList(listRes.data)
    const resolvedCategoryName = dict.category_name || ''
    const items = rows.slice(0, 6).map((row: any) => {
        const staffId = Number(row?.id || 0)
        const rowCategory = String(row?.category_name || '').trim()
        const category = rowCategory || resolvedCategoryName
        const badges: string[] = Array.isArray(row?.admin_badges)
            ? row.admin_badges
                  .map((badge: any) => String(badge?.name || '').trim())
                  .filter(Boolean)
            : []
        const teamLabel = String(row?.team_badge?.label || '').trim()
        if (teamLabel) badges.push(teamLabel)

        const item: Record<string, unknown> = {
            staffId,
            staffTitle: staffTitleOf({
                id: staffId,
                name: row?.name,
                category_name: category
            }),
            categoryName: category,
            minPrice: toNumberOrNull(row?.price),
            rating: toNumberOrNull(row?.rating),
            tags: Array.isArray(row?.tags)
                ? row.tags.map((tag: any) => String(tag)).filter(Boolean).slice(0, 3)
                : [],
            badgeNames: badges.slice(0, 3),
            detailPath: staffDetailPath(staffId, weddingDate)
        }
        if (weddingDate && row?.schedule_available !== undefined) {
            item.available = Boolean(row.schedule_available)
        }
        return item
    })

    const total = pickTotal(listRes.data, items.length)

    if (!items.length) {
        return okResult({
            fact: '当前条件下没有找到合适的老师。',
            nextAction: '可以放宽地区、品类、风格或婚期后再试，或打开老师列表浏览全部。',
            structuredContent: { items: [], total: 0, weddingDate, categoryName: resolvedCategoryName },
            handoff: makeHandoff({
                query: buildQueryString({
                    from: 'ai',
                    date: weddingDate,
                    category_id: dict.category_id,
                    category_name: resolvedCategoryName,
                    keyword,
                    sort,
                    tag_ids: tagIds
                }),
                payload: { source: 'ai', prefetchedItems: [], total: 0 }
            })
        })
    }

    return okResult({
        fact: `按当前条件找到 ${total} 位老师，先展示最匹配的 ${items.length} 位。`,
        nextAction: '可以介绍其中 2-3 位，或让用户点开详情继续看套餐。',
        structuredContent: {
            items,
            total,
            weddingDate,
            categoryName: resolvedCategoryName
        },
        handoff: makeHandoff({
            query: buildQueryString({
                from: 'ai',
                date: weddingDate,
                category_id: dict.category_id,
                category_name: resolvedCategoryName,
                keyword,
                sort,
                tag_ids: tagIds,
                province_code: region?.province_code,
                province_name: region?.province_name,
                city_code: region?.city_code,
                city_name: region?.city_name,
                district_code: region?.district_code,
                district_name: region?.district_name
            }),
            payload: { source: 'ai', prefetchedItems: items, total }
        })
    })
})

/* ------------------------------------------------------------------ */
/* 2. getStaffAndPackages                                              */
/* ------------------------------------------------------------------ */

registerAPI('getStaffAndPackages', async (args) => {
    let staffId = Number(args?.staffId || 0) || 0
    const staffName = String(args?.staffName || '').trim()

    if (staffId <= 0) {
        if (!staffName) {
            return errResult({
                fact: '查询老师详情需要老师 ID 或姓名。',
                nextAction: '请先让用户指定具体老师。',
                forbidRepeat: true
            })
        }
        const listRes = await aiRequest<any>({
            url: '/staff/lists',
            method: 'GET',
            authMode: 'none',
            data: { keyword: staffName, page_no: 1, page_size: 5 }
        })
        if (!listRes.ok) {
            return errResult({
                fact: `老师检索失败：${listRes.message}`,
                nextAction: '稍后重试，或打开老师列表页面。',
                forbidRepeat: true
            })
        }
        const rows = pickList(listRes.data)
        if (!rows.length) {
            return okResult({
                fact: `没有找到名为「${staffName}」的老师。`,
                nextAction: '可以换一个姓名，或让用户浏览老师列表。',
                structuredContent: { staffId: 0, packages: [], addons: [] }
            })
        }
        const exact = rows.find(
            (row: any) => String(row?.name || '').trim() === staffName
        )
        staffId = Number((exact || rows[0])?.id || 0)
    }

    if (staffId <= 0) {
        return errResult({
            fact: '没有定位到有效的老师 ID。',
            nextAction: '请让用户重新指定老师。',
            forbidRepeat: true
        })
    }

    const rawDate = String(args?.weddingDate || '').trim()
    const weddingDate = isRealDate(rawDate) ? rawDate : ''
    const province = String(args?.province || '').trim()
    const city = String(args?.city || '').trim()
    const district = String(args?.district || '').trim()

    const dict = await resolveWeddingDictionary({ province, city, district })
    const region = dict.region

    const v2Res = await aiRequest<any>({
        url: '/v2/staff',
        method: 'GET',
        authMode: 'optional',
        data: {
            id: staffId,
            date: weddingDate || undefined,
            province_code: region?.province_code,
            city_code: region?.city_code,
            district_code: region?.district_code
        }
    })

    let staff: any = null
    let packages: any[] = []
    let addons: any[] = []

    if (v2Res.ok && v2Res.data && v2Res.data.staff) {
        staff = v2Res.data.staff
        packages = Array.isArray(v2Res.data.packages) ? v2Res.data.packages : []
        addons = Array.isArray(v2Res.data.addons) ? v2Res.data.addons : []
    } else {
        const [detailRes, packagesRes, addonsRes] = await Promise.all([
            aiRequest<any>({
                url: '/staff/detail',
                method: 'GET',
                authMode: 'optional',
                data: {
                    id: staffId,
                    date: weddingDate || undefined,
                    province_code: region?.province_code,
                    city_code: region?.city_code,
                    district_code: region?.district_code
                }
            }),
            aiRequest<any>({
                url: '/staff/packages',
                method: 'GET',
                authMode: 'none',
                data: { staff_id: staffId }
            }),
            aiRequest<any>({
                url: '/staff/addons',
                method: 'GET',
                authMode: 'none',
                data: { staff_id: staffId }
            })
        ])

        if (!detailRes.ok || !detailRes.data) {
            return errResult({
                fact: `老师详情查询失败：${detailRes.ok ? '老师不存在或已下架' : detailRes.message}`,
                nextAction: '稍后重试，或打开老师详情页查看。',
                forbidRepeat: true
            })
        }

        const source = detailRes.data
        staff = source?.staff && source.staff.id ? source.staff : source
        packages = Array.isArray(source?.packages)
            ? source.packages
            : pickList(packagesRes.ok ? packagesRes.data : null)
        addons = Array.isArray(source?.addons)
            ? source.addons
            : pickList(addonsRes.ok ? addonsRes.data : null)
    }

    const staffTitle = staffTitleOf(staff)
    const categoryName = String(staff?.category_name || '').trim()
    const intro = truncate(
        stripHtml(staff?.intro || staff?.profile || staff?.list_intro),
        200
    )
    const trimmedPackages = packages
        .map((item: any) => {
            const pkg =
                item?.package && typeof item.package === 'object' ? item.package : item
            const packageId = Number(item?.package_id || pkg?.id || 0)
            if (packageId <= 0) return null
            const duration =
                String(pkg?.duration_desc || '').trim() ||
                (Number(pkg?.duration) > 0 ? `${Number(pkg.duration)} 小时` : '')
            return {
                packageId,
                packageTitle: String(pkg?.name || item?.name || '').trim(),
                price: toNumberOrNull(pkg?.price ?? item?.price) ?? 0,
                duration,
                highlights: packageHighlights(pkg),
                bookingPath: bookingPath(staffId, packageId, weddingDate)
            }
        })
        .filter(Boolean)
        .slice(0, 8)

    const trimmedAddons = addons
        .map((item: any) => ({
            addonId: Number(item?.id || 0),
            name: String(item?.name || '').trim(),
            price: toNumberOrNull(item?.price) ?? 0
        }))
        .filter((item) => item.addonId > 0)
        .slice(0, 6)

    if (!staff) {
        return errResult({
            fact: '没有获取到老师的有效资料。',
            nextAction: '稍后重试，或打开老师列表重新选择。',
            forbidRepeat: true
        })
    }

    return okResult({
        fact: `已获取${staffTitle}的档案和 ${trimmedPackages.length} 个套餐。`,
        nextAction: '可以先概括老师的风格与经验，再对比 2-3 个套餐的差异，引导用户打开预约页。',
        structuredContent: {
            staffId,
            staffTitle,
            categoryName,
            intro,
            experienceYears: Number(staff?.experience_years || 0) || 0,
            rating: toNumberOrNull(staff?.rating),
            packages: trimmedPackages,
            addons: trimmedAddons,
            staffDetailPath: staffDetailPath(staffId, weddingDate)
        },
        handoff: makeHandoff({
            query: buildQueryString({ id: staffId, date: weddingDate, from: 'ai' }),
            payload: { source: 'ai', staffId, date: weddingDate }
        })
    })
})
