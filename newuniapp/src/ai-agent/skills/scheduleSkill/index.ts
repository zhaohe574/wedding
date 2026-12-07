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
const WEEKDAYS = ['周日', '周一', '周二', '周三', '周四', '周五', '周六']

function pad2(n: number): string {
    return n < 10 ? `0${n}` : String(n)
}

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

function addDays(value: string, days: number): string {
    const [y, m, d] = value.split('-').map(Number)
    const date = new Date(y, m - 1, d)
    date.setDate(date.getDate() + days)
    return `${date.getFullYear()}-${pad2(date.getMonth() + 1)}-${pad2(date.getDate())}`
}

function weekdayOf(value: string): string {
    if (!isRealDate(value)) return ''
    const [y, m, d] = value.split('-').map(Number)
    return WEEKDAYS[new Date(y, m - 1, d).getDay()] || ''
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

function staffTitleOf(row: any): string {
    const name = String(row?.name || row?.staff_name || '').trim()
    const category = String(row?.category_name || row?.categoryName || '').trim()
    if (name && category) return `${name} · ${category}`
    if (name) return name
    return `老师 ${row?.id || ''}`.trim()
}

function staffDetailPath(staffId: number, date?: string): string {
    const base = `packages/pkg-catalog/pages/staff-detail/staff-detail?id=${staffId}`
    return date ? `${base}&date=${encodeURIComponent(date)}` : base
}

const { registerAPI } = createWeddingSkill('packages/pkg-ai-skills/scheduleSkill', [
    'submitWaitlist'
])

/* ------------------------------------------------------------------ */
/* 1. queryLuckyDays                                                   */
/* ------------------------------------------------------------------ */

registerAPI('queryLuckyDays', async (args) => {
    const year = Number(args?.year || 0) || 0
    const month = Number(args?.month || 0) || 0
    const startDate = String(args?.startDate || '').trim()
    const endDate = String(args?.endDate || '').trim()
    const marriageOnly = args?.marriageOnly !== false
    const marriageFlag = marriageOnly ? 1 : 0

    const explicitStart = isRealDate(startDate) ? startDate : ''
    const explicitEnd = isRealDate(endDate) ? endDate : ''
    const useRange = Boolean(explicitStart && explicitEnd)
    const useMonth = !useRange && year > 0 && month >= 1 && month <= 12

    const rulePromise = aiRequest<any>({
        url: '/schedule/rule',
        method: 'GET',
        authMode: 'none'
    })

    const luckyPromise = (async () => {
        const params: Record<string, any> = { marriage_only: marriageFlag }
        if (useRange) {
            params.start_date = explicitStart
            params.end_date = explicitEnd
        } else if (useMonth) {
            params.year = year
            params.month = month
        } else {
            const ruleRes = await rulePromise
            const rule = ruleRes.ok ? ruleRes.data : null
            const today = new Date()
            const fallbackStart = `${today.getFullYear()}-${pad2(today.getMonth() + 1)}-${pad2(
                today.getDate()
            )}`
            const start = String(rule?.min_selectable_date || fallbackStart)
            params.start_date = start
            params.end_date = addDays(start, 60)
        }
        return aiRequest<any>({
            url: '/schedule/luckyDays',
            method: 'GET',
            authMode: 'none',
            data: params
        })
    })()

    const [ruleRes, luckyRes] = await Promise.all([rulePromise, luckyPromise])

    if (!luckyRes.ok) {
        return errResult({
            fact: `吉日查询失败：${luckyRes.message}`,
            nextAction: '稍后重试，或直接打开查档期页面查看日历。',
            forbidRepeat: true
        })
    }

    const rows = pickList(luckyRes.data)
    const luckyDays = rows
        .map((row: any) => {
            const date = String(row?.event_date || row?.date || '').trim()
            return {
                date,
                lunarDate: String(row?.lunar_date || '').trim(),
                weekday: weekdayOf(date),
                holidayName: String(row?.holiday_name || '').trim(),
                suit: truncate(stripHtml(row?.lucky_events ?? row?.suit), 40)
            }
        })
        .filter((item) => isRealDate(item.date))
        .slice(0, 12)

    if (!luckyDays.length) {
        return okResult({
            fact: '所选时间段内暂无宜嫁娶吉日。',
            nextAction: '可以换一个日期区间，或直接查看哪些日期还有档期。',
            structuredContent: { luckyDays: [], total: 0 }
        })
    }

    const first = luckyDays[0]
    const rangeText = useRange
        ? `${explicitStart} 至 ${explicitEnd}`
        : useMonth
          ? `${year} 年 ${month} 月`
          : '未来 60 天'
    const firstExtra = [first.lunarDate, first.holidayName].filter(Boolean).join('，')

    return okResult({
        fact: `${rangeText}共找到 ${luckyDays.length} 个${marriageOnly ? '宜嫁娶' : ''}吉日，最近的是 ${
            first.date
        }（${first.weekday}${firstExtra ? `，${firstExtra}` : ''}）。`,
        nextAction:
            '如果这个日期合适，可以继续查询当天在用户所在城市的档期余量；也可以打开查档期页面查看完整日历。',
        structuredContent: {
            luckyDays,
            firstDate: first.date,
            total: luckyDays.length
        },
        handoff: makeHandoff({
            query: buildQueryString({ date: first.date, from: 'ai' }),
            payload: { source: 'ai', date: first.date, luckyDays }
        })
    })
})

/* ------------------------------------------------------------------ */
/* 2. checkAreaAvailability                                            */
/* ------------------------------------------------------------------ */

registerAPI('checkAreaAvailability', async (args) => {
    const startDate = String(args?.startDate || '').trim()
    if (!isRealDate(startDate)) {
        return errResult({
            fact: '查询档期余量需要有效的开始日期（YYYY-MM-DD）。',
            nextAction: '请先向用户确认婚期或想查询的日期。',
            forbidRepeat: true
        })
    }

    const rawEnd = String(args?.endDate || '').trim()
    const endDate = isRealDate(rawEnd) ? rawEnd : addDays(startDate, 14)
    const province = String(args?.province || '').trim()
    const city = String(args?.city || '').trim()
    const district = String(args?.district || '').trim()
    const categoryName = String(args?.categoryName || '').trim()
    const styleKeywords = Array.isArray(args?.styleKeywords)
        ? args.styleKeywords.map((item: any) => String(item)).filter(Boolean)
        : []

    const dict = await resolveWeddingDictionary({
        province,
        city,
        district,
        categoryName,
        styleKeywords
    })

    if (!dict.region) {
        const districtOptions = (dict.districtOptions || []).slice(0, 15)
        const availableCities = (dict.availableCities || []).slice(0, 15)
        const cityMatched = dict.cityMatched
        const cityName = cityMatched?.city_name || city
        const structuredContent: Record<string, unknown> = {
            startDate,
            endDate,
            needDistrict: true,
            districtOptions: districtOptions.map((item) => item.name),
            availableCities,
            cityName
        }

        const query = buildQueryString({
            date: startDate,
            city_code: cityMatched?.city_code,
            city_name: cityMatched?.city_name,
            from: 'ai'
        })

        if (districtOptions.length) {
            return okResult({
                fact: `已识别到${cityName || '该城市'}，还需要具体区县才能查询档期余量。可选区县：${districtOptions
                    .map((item) => item.name)
                    .join('、')}。`,
                nextAction: '请让用户从这些区县里选一个，再重新查询档期。',
                structuredContent,
                handoff: makeHandoff({
                    query,
                    payload: {
                        source: 'ai',
                        date: startDate,
                        cityMatched: cityMatched || null,
                        districtOptions: districtOptions.map((item) => item.name)
                    }
                })
            })
        }

        return okResult({
            fact: availableCities.length
                ? `暂未在已开通服务城市中匹配到「${city || district || '该区域'}」。当前支持查询的城市：${availableCities.join('、')}。`
                : '还没有识别到可查询的服务城市和区县。',
            nextAction: availableCities.length
                ? '请从以上已开通城市中选择并补充区县，严禁推荐列表之外的城市。'
                : '请补充省份、城市和区县，例如「浙江省杭州市西湖区」。',
            structuredContent,
            handoff: makeHandoff({
                query,
                payload: { source: 'ai', date: startDate }
            })
        })
    }

    const region = dict.region!
    const tagIds = (dict.tag_ids || []).map((id) => String(id)).join(',')
    const overviewRes = await aiRequest<any>({
        url: '/schedule/availabilityOverview',
        method: 'GET',
        authMode: 'none',
        data: {
            start_date: startDate,
            end_date: endDate,
            province_code: region.province_code,
            city_code: region.city_code,
            district_code: region.district_code,
            category_id: dict.category_id,
            tag_ids: tagIds || undefined
        }
    })

    if (!overviewRes.ok) {
        return errResult({
            fact: `档期余量查询失败：${overviewRes.message}`,
            nextAction: '稍后重试，或打开查档期页面手动选择日期。',
            forbidRepeat: true
        })
    }

    const rawDays: any[] = Array.isArray(overviewRes.data?.days)
        ? overviewRes.data.days
        : []
    const availabilityDays: Array<{ date: string; availableCount: number }> = []
    for (const row of rawDays) {
        const dayDate = String(row?.date || '').trim()
        const availableCount = Math.max(
            0,
            Math.floor(Number(row?.available_count) || 0)
        )
        if (!isRealDate(dayDate) || availableCount <= 0) continue
        availabilityDays.push({ date: dayDate, availableCount })
        if (availabilityDays.length >= 15) break
    }

    const best = availabilityDays.reduce(
        (acc, item) => (item.availableCount > acc.availableCount ? item : acc),
        { date: '', availableCount: 0 }
    )
    const bestDate = best.date || startDate
    const regionText = `${region.province_name}${region.city_name}${region.district_name}`

    const structuredContent = {
        startDate,
        endDate,
        needDistrict: false,
        districtOptions: [] as string[],
        bestDate: best.date,
        availabilityDays,
        region,
        categoryId: dict.category_id ? String(dict.category_id) : '',
        categoryName: dict.category_name || ''
    }

    const handoff = makeHandoff({
        query: buildQueryString({
            date: bestDate,
            province_code: region.province_code,
            city_code: region.city_code,
            district_code: region.district_code,
            category_id: dict.category_id,
            tag_ids: tagIds,
            from: 'ai'
        }),
        payload: {
            source: 'ai',
            date: bestDate,
            region,
            categoryId: dict.category_id ? String(dict.category_id) : '',
            categoryName: dict.category_name || '',
            availabilityDays
        }
    })

    if (!availabilityDays.length) {
        return okResult({
            fact: `${regionText}在 ${startDate} 至 ${endDate} 暂无可约档期。`,
            nextAction: '可以让用户换一段日期，或选择老师后提交档期候补。',
            structuredContent,
            handoff
        })
    }

    return okResult({
        fact: `${regionText}在 ${startDate} 至 ${endDate} 有 ${availabilityDays.length} 天还有余量，最充裕的是 ${
            best.date
        }（${best.availableCount} 位老师可约）。`,
        nextAction: '可以打开查档期页面查看每天的余量，或按这个日期继续筛选老师。',
        structuredContent,
        handoff
    })
})

/* ------------------------------------------------------------------ */
/* 3. checkStaffSchedule                                               */
/* ------------------------------------------------------------------ */

registerAPI('checkStaffSchedule', async (args) => {
    let staffId = Number(args?.staffId || 0) || 0
    let staffTitle = ''

    if (staffId <= 0) {
        const staffName = String(args?.staffName || '').trim()
        if (!staffName) {
            return errResult({
                fact: '核验老师档期需要老师 ID 或姓名。',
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
                nextAction: '稍后重试，或直接打开老师列表页面。',
                forbidRepeat: true
            })
        }

        const rows = pickList(listRes.data)
        if (!rows.length) {
            return okResult({
                fact: `没有找到名为「${staffName}」的老师。`,
                nextAction: '可以换一个姓名，或让用户浏览老师列表。',
                structuredContent: { candidates: [] }
            })
        }

        const exact = rows.find(
            (row: any) => String(row?.name || '').trim() === staffName
        )
        if (exact) {
            staffId = Number(exact.id || 0)
            staffTitle = staffTitleOf(exact)
        } else if (rows.length === 1) {
            staffId = Number(rows[0].id || 0)
            staffTitle = staffTitleOf(rows[0])
        } else {
            const candidates = rows.slice(0, 5).map((row: any) => ({
                staffId: Number(row?.id || 0),
                staffTitle: staffTitleOf(row),
                detailPath: staffDetailPath(Number(row?.id || 0))
            }))
            return okResult({
                fact: `找到 ${rows.length} 位相关老师，需要确认具体是哪一位。`,
                nextAction: '请让用户确认老师姓名，或直接点开候选人详情。',
                structuredContent: { candidates }
            })
        }
    } else {
        const detailRes = await aiRequest<any>({
            url: '/staff/detail',
            method: 'GET',
            authMode: 'none',
            data: { id: staffId }
        })
        staffTitle =
            detailRes.ok && detailRes.data
                ? staffTitleOf(detailRes.data)
                : `老师 ${staffId}`
    }

    if (staffId <= 0) {
        return errResult({
            fact: '没有定位到有效的老师 ID。',
            nextAction: '请让用户重新指定老师。',
            forbidRepeat: true
        })
    }

    const rawDate = String(args?.date || '').trim()
    const date = isRealDate(rawDate) ? rawDate : ''
    if (rawDate && !date) {
        return errResult({
            fact: '日期格式不正确，需要 YYYY-MM-DD。',
            nextAction: '请让用户重新提供日期。',
            forbidRepeat: true
        })
    }

    let year = Number(args?.year || 0) || 0
    let month = Number(args?.month || 0) || 0
    if ((year <= 0 || month <= 0) && date) {
        const parts = date.split('-').map(Number)
        year = parts[0]
        month = parts[1]
    }
    const monthValid = year > 0 && month >= 1 && month <= 12

    const availPromise: Promise<any> = date
        ? aiRequest<any>({
              url: '/schedule/checkAvailable',
              method: 'GET',
              authMode: 'optional',
              data: { staff_id: staffId, date }
          })
        : Promise.resolve(null)
    const monthPromise: Promise<any> = monthValid
        ? aiRequest<any>({
              url: '/schedule/staffSchedule',
              method: 'GET',
              authMode: 'none',
              data: { staff_id: staffId, year, month }
          })
        : Promise.resolve(null)

    const [availRes, monthRes] = await Promise.all([availPromise, monthPromise])

    if (availRes && !availRes.ok) {
        return errResult({
            fact: `档期核验失败：${availRes.message}`,
            nextAction: '稍后重试，或打开老师详情页查看日历。',
            forbidRepeat: true
        })
    }

    let available: boolean | undefined
    let statusText = ''
    if (availRes && availRes.ok) {
        available = Boolean(availRes.data?.is_available)
        statusText = String(
            availRes.data?.status_desc ||
                availRes.data?.message ||
                (available ? '可预约' : '不可预约')
        ).trim()
    }

    const nearbyAvailableDates: string[] = []
    if (monthRes && monthRes.ok) {
        const rawDays = monthRes.data?.days
        const dayRows: any[] = Array.isArray(rawDays)
            ? rawDays
            : rawDays && typeof rawDays === 'object'
              ? Object.keys(rawDays).map((key) => ({ date: key, ...rawDays[key] }))
              : []
        for (const row of dayRows) {
            const dayDate = String(row?.date || '').trim()
            if (!isRealDate(dayDate)) continue
            if (row?.is_available !== true) continue
            if (!nearbyAvailableDates.includes(dayDate)) nearbyAvailableDates.push(dayDate)
            if (nearbyAvailableDates.length >= 10) break
        }
    }

    const detailPath = staffDetailPath(staffId, date)
    const facts: string[] = []
    if (date) {
        facts.push(
            `${staffTitle}在 ${date} ${available ? '有档期，可以预约' : '暂不可约'}${
                statusText && statusText !== (available ? '可预约' : '不可预约')
                    ? `（${statusText}）`
                    : ''
            }。`
        )
    } else {
        facts.push(`已定位到${staffTitle}，还没有指定要核验的日期。`)
    }
    if (nearbyAvailableDates.length) {
        facts.push(
            `当月还有 ${nearbyAvailableDates.length} 个可约日期，最近的是 ${nearbyAvailableDates[0]}。`
        )
    }

    return okResult({
        fact: facts.join(''),
        nextAction: date
            ? available
                ? '可以继续查看这位老师的套餐并预约，或打开老师详情页。'
                : '可以让用户换一个日期，或提交档期候补。'
            : '请让用户补充要查询的具体日期或月份。',
        structuredContent: {
            staffId,
            staffTitle,
            date,
            available,
            statusText: statusText || (date ? '' : '未指定日期'),
            nearbyAvailableDates,
            staffDetailPath: detailPath
        },
        handoff: makeHandoff({
            query: buildQueryString({ id: staffId, date, from: 'ai' }),
            payload: { source: 'ai', staffId, date }
        })
    })
})

/* ------------------------------------------------------------------ */
/* 4. submitWaitlist                                                   */
/* ------------------------------------------------------------------ */

registerAPI('submitWaitlist', async (args) => {
    const staffId = Number(args?.staffId || 0) || 0
    const date = String(args?.date || '').trim()
    const packageId = Number(args?.packageId || 0) || 0
    const remark = String(args?.remark || '').trim()
    const mobile = String(args?.mobile || '').trim()

    if (staffId <= 0) {
        return errResult({
            fact: '提交候补需要有效的老师 ID。',
            nextAction: '请先让用户选中具体老师。',
            forbidRepeat: true
        })
    }
    if (!isRealDate(date)) {
        return errResult({
            fact: '候补日期格式不正确，需要 YYYY-MM-DD。',
            nextAction: '请让用户重新确认候补日期。',
            forbidRepeat: true
        })
    }

    if (packageId <= 0) {
        const packagesRes = await aiRequest<any>({
            url: '/staff/packages',
            method: 'GET',
            authMode: 'none',
            data: { staff_id: staffId }
        })
        if (!packagesRes.ok) {
            return errResult({
                fact: `套餐查询失败：${packagesRes.message}`,
                nextAction: '稍后重试，或打开老师详情页选择套餐。',
                forbidRepeat: true
            })
        }

        const packages = pickList(packagesRes.data)
            .map((item: any) => {
                const pkg =
                    item?.package && typeof item.package === 'object' ? item.package : item
                const price = Number(pkg?.price ?? item?.price ?? 0)
                return {
                    packageId: Number(item?.package_id || pkg?.id || 0),
                    name: String(pkg?.name || item?.name || '').trim(),
                    price: Number.isFinite(price) && price > 0 ? price : 0
                }
            })
            .filter((item) => item.packageId > 0)

        if (!packages.length) {
            return okResult({
                fact: '这位老师暂未配置可用于候补的套餐。',
                nextAction: '可以让用户换一位老师，或联系客服确认。',
                structuredContent: { needSelectPackage: true, packages: [] }
            })
        }

        return okResult({
            fact: `提交候补前需要先选套餐，这位老师有 ${packages.length} 个可选套餐。`,
            nextAction: '请把套餐名称和价格告诉用户，让用户选定后再提交。',
            structuredContent: {
                needSelectPackage: true,
                packages,
                staffId,
                date
            }
        })
    }

    if (args?.userConfirmed !== true) {
        return okResult({
            fact: `即将为老师在 ${date} 提交档期候补，套餐 ID 为 ${packageId}${
                remark ? `，备注：${remark}` : ''
            }。`,
            nextAction:
                '请先向用户口头确认老师、日期、套餐和备注，确认后带上 userConfirmed: true 再次调用。',
            structuredContent: {
                needConfirm: true,
                staffId,
                date,
                packageId,
                remark
            }
        })
    }

    const submitRes = await aiRequest<any>({
        url: '/schedule/joinWaitlist',
        method: 'POST',
        authMode: 'required',
        idempotent: true,
        data: {
            staff_id: staffId,
            date,
            package_id: packageId,
            remark: remark || undefined,
            mobile: mobile || undefined
        }
    })

    if (!submitRes.ok) {
        return errResult({
            fact: `候补提交失败：${submitRes.message}`,
            nextAction: '稍后重试，或打开候补页面手动提交。',
            forbidRepeat: true
        })
    }

    const data = submitRes.data || {}
    if (data.success === false) {
        return errResult({
            fact: `候补提交失败：${String(data.message || '系统未受理')}`,
            nextAction: '可以让用户换一个日期，或联系客服。',
            forbidRepeat: true
        })
    }

    const waitlistId = Number(data.waitlist_id || 0) || 0
    const batchNo = String(data.batch_no || '').trim()
    const waitlistTitle = '查看我的档期候补'
    const waitlistPath = 'packages/pkg-order/pages/waitlist/waitlist'

    return okResult({
        fact: `候补申请已提交${waitlistId ? `，候补单号 ${waitlistId}` : ''}${
            batchNo ? `，批次 ${batchNo}` : ''
        }。`,
        nextAction: '可以打开候补页面查看处理状态；有档期释放时会按顺序通知。',
        structuredContent: {
            waitlistId,
            batchNo,
            waitlistTitle,
            waitlistPath,
            staffId,
            date,
            packageId
        },
        handoff: makeHandoff({
            path: '/packages/pkg-order/pages/waitlist/waitlist',
            query: buildQueryString({ from: 'ai' }),
            payload: { source: 'ai', waitlistId, batchNo }
        })
    })
})
