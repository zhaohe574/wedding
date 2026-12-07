#!/usr/bin/env node
/**
 * AI SKILL 沙箱冒烟测试
 * ---------------------------------------------------------------
 * 零外部依赖：直接读取 dist/build/mp-weixin/app.json 的 agent.skills，
 * 用 Node 的 createRequire 加载 5 个编译产物，注入模拟 globalThis.wx，
 * 跑通 13 个原子接口的关键路径并断言返回结构。
 *
 * 运行：node scripts/smoke-ai-skills.mjs
 * 必须先执行 npm run build:mp-weixin（产物不存在会直接失败）。
 */

import { createRequire } from 'node:module'
import { existsSync, readFileSync } from 'node:fs'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const require = createRequire(import.meta.url)
const __dirname = dirname(fileURLToPath(import.meta.url))
const ROOT = resolve(__dirname, '..')
const DIST = join(ROOT, 'dist/build/mp-weixin')
const APP_JSON = join(DIST, 'app.json')

/* ------------------------------------------------------------------ */
/* 断言与统计                                                          */
/* ------------------------------------------------------------------ */

const failures = []
let checks = 0

function check(cond, label) {
    checks += 1
    if (!cond) {
        failures.push(label)
        console.error(`  ✗ ${label}`)
    }
    return Boolean(cond)
}

function assertEqual(actual, expected, label) {
    return check(actual === expected, `${label}（期望 ${expected}，实际 ${actual}）`)
}

/* ------------------------------------------------------------------ */
/* 模拟 globalThis.wx                                                  */
/* ------------------------------------------------------------------ */

const storage = new Map()
/** skillPath -> Map<apiName, handler> */
const skills = new Map()
/** 每次请求的快照：{ path, method, query, data, header } */
const requests = []
let getPhoneNumberCalls = 0
let loginCalls = 0

const REGION_TREE = [
    {
        province_code: '330000',
        province_name: '浙江省',
        cities: [
            {
                province_code: '330000',
                province_name: '浙江省',
                city_code: '330100',
                city_name: '杭州市',
                districts: [
                    {
                        province_code: '330000',
                        province_name: '浙江省',
                        city_code: '330100',
                        city_name: '杭州市',
                        district_code: '330106',
                        district_name: '西湖区'
                    },
                    {
                        province_code: '330000',
                        province_name: '浙江省',
                        city_code: '330100',
                        city_name: '杭州市',
                        district_code: '330108',
                        district_name: '滨江区'
                    }
                ]
            }
        ]
    },
    {
        province_code: '130000',
        province_name: '河北省',
        cities: [
            {
                province_code: '130000',
                province_name: '河北省',
                city_code: '131100',
                city_name: '衡水市',
                districts: [
                    {
                        province_code: '130000',
                        province_name: '河北省',
                        city_code: '131100',
                        city_name: '衡水市',
                        district_code: '131102',
                        district_name: '桃城区'
                    }
                ]
            }
        ]
    }
]

const STAFF_ROW = {
    id: 12,
    name: '王主持',
    category_name: '主持人',
    price: 2880,
    rating: 4.9,
    tags: ['中式', '沉稳'],
    schedule_available: 1,
    admin_badges: [{ name: '金牌主持' }],
    team_badge: { label: '西湖队' },
    experience_years: 8
}

const ORDER_ROW = {
    id: 100,
    order_sn: 'GL20261220001',
    order_status: 2,
    service_date: '2026-12-20',
    total_amount: 5000,
    paid_amount: 1000,
    need_pay_amount: 4000,
    current_pay_stage: 'balance',
    items: [
        {
            item_status: 1,
            item_type: 1,
            item_meta: { role_label: '主持人' },
            staff: { name: '王主持' },
            package: { name: '金牌主持套餐' }
        }
    ]
}

/** 按路径返回后端风格 { code:1, data } 中的 data 部分 */
function route(path, ctx) {
    const q = ctx.query || {}
    const d = ctx.data || {}
    switch (path) {
        case '/api/schedule/rule':
            return {
                today: '2026-12-07',
                advance_days: 0,
                min_selectable_date: '2026-12-08',
                max_selectable_date: '2028-12-31'
            }
        case '/api/schedule/luckyDays':
            return {
                count: 2,
                lists: [
                    { event_date: '2026-12-12', lunar_date: '冬月初四', lucky_events: '嫁娶 出行' },
                    { event_date: '2026-12-18', lunar_date: '冬月初十', lucky_events: '嫁娶' }
                ]
            }
        case '/api/schedule/availabilityOverview':
            return {
                days: [
                    { date: '2026-12-12', available_count: 3 },
                    { date: '2026-12-13', available_count: 1 }
                ]
            }
        case '/api/schedule/joinWaitlist':
            return { waitlist_id: 9001, batch_no: 'B001' }
        case '/api/service/categoryTree':
            return {
                list: [
                    { id: 1, name: '主持人' },
                    { id: 2, name: '统筹师' },
                    { id: 3, name: '婚礼管家' },
                    { id: 4, name: '现场督导' }
                ]
            }
        case '/api/region/serviceTree':
            return REGION_TREE
        case '/api/service/tags':
            return { list: [{ id: 11, name: '中式' }, { id: 12, name: '户外' }] }
        case '/api/staff/lists':
            return { count: 1, lists: [STAFF_ROW] }
        case '/api/staff/detail':
            return { ...STAFF_ROW, intro: '十二年婚礼主持经验，风格沉稳大气。' }
        case '/api/staff/packages':
            return {
                lists: [{ package_id: 501, package: { name: '金牌主持套餐', price: 2999 } }]
            }
        case '/api/staff/addons':
            return { lists: [{ id: 601, name: '开场灯光', price: 200 }] }
        case '/api/v2/staff':
            return {
                staff: { ...STAFF_ROW, intro: '十二年婚礼主持经验，风格沉稳大气。' },
                packages: [
                    {
                        id: 501,
                        name: '金牌主持套餐',
                        price: 2999,
                        duration: 4,
                        duration_desc: '4 小时',
                        includes: ['主持', '彩排', '串词定制']
                    }
                ],
                addons: [{ id: 601, name: '开场灯光', price: 200 }]
            }
        case '/api/schedule/checkAvailable':
            return { is_available: true, status_desc: '可预约' }
        case '/api/schedule/staffSchedule':
            return {
                days: [
                    { date: '2026-12-12', is_available: true },
                    { date: '2026-12-13', is_available: true }
                ]
            }
        case '/api/dynamic/lists':
            return {
                count: 1,
                lists: [
                    {
                        id: 301,
                        title: '西湖草坪婚礼',
                        summary: '户外草坪 + 中式仪式',
                        tags: '户外,清新',
                        like_count: 12,
                        user: { nickname: '格林社' }
                    }
                ]
            }
        case '/api/article/lists':
            return {
                count: 1,
                lists: [
                    { id: 401, title: '备婚时间线怎么排', desc: '从订婚到婚礼的完整节奏', cid: 7, click: 88 }
                ]
            }
        case '/api/article/cate':
            return { list: [{ id: 7, name: '备婚攻略' }] }
        case '/api/order/lists':
            return { count: 1, lists: [ORDER_ROW] }
        case '/api/v2/order':
            return {
                order: {
                    id: 100,
                    order_sn: 'GL20261220001',
                    order_status: 2,
                    service_date: '2026-12-20',
                    total_amount: 5000,
                    paid_amount: 1000,
                    need_pay_amount: 4000,
                    current_pay_stage: 'balance'
                },
                items: ORDER_ROW.items,
                pay: { need_pay_amount: 4000, current_pay_stage: 'balance' },
                payments: [{ pay_status: 1, pay_amount: 1000, pay_time: '2026-12-01 10:00:00' }],
                pending_questionnaire: { is_issued: 1 }
            }
        case '/api/order_change/checkCanChange':
            if (String(q.order_id) === '999') {
                return {
                    can_change: 0,
                    message: '订单已暂停，暂不支持自助改期',
                    order: { order_sn: 'GL20261220001', service_date: '2026-12-20' }
                }
            }
            return {
                can_change: true,
                order: { order_sn: 'GL20261220001', service_date: '2026-12-20' }
            }
        case '/api/schedule/myWaitlist':
            return {
                lists: [
                    {
                        id: 7001,
                        notify_status: 0,
                        staff: { name: '王主持' },
                        package: { name: '金牌主持套餐' },
                        schedule_date: '2026-12-12',
                        status_hint: '候补中',
                        can_book_now: 0,
                        expire_time_text: ''
                    }
                ]
            }
        case '/api/couple_questionnaire/lists':
            return {
                lists: [
                    {
                        id: 8001,
                        status: 3,
                        can_submit: 0,
                        title_snapshot: '新人沟通问卷',
                        status_desc: '待填写',
                        order: { order_sn: 'GL20261220001' }
                    }
                ]
            }
        case '/api/customer_service/startConsult':
            return {
                entry_type: 'advisor',
                contact: {
                    name: '王顾问',
                    role: '专属婚礼顾问',
                    mobile: '13800138000',
                    service_time: '09:00-21:00',
                    online: 1
                }
            }
        case '/api/customer_service/submitIntention':
            return { customer_id: 55, advisor_id: 66, advisor_name: '王顾问' }
        case '/api/user/info':
            return { mobile: '' }
        case '/api/user/getMobileByMnp':
            return { mobile: '13800000000' }
        case '/api/login/mnpLogin':
            return { token: 'mock-token-1' }
        default:
            return {}
    }
}

const wx = {
    modelContext: {
        createSkill(skillPath) {
            const apis = new Map()
            skills.set(skillPath, apis)
            return {
                use() {
                    /* 测试不执行中间件，鉴权由 registerAPI 包装层覆盖 */
                },
                registerAPI(name, handler) {
                    apis.set(name, handler)
                },
                onAgentReply() {
                    /* no-op */
                }
            }
        }
    },
    request(opts) {
        let url
        try {
            url = new URL(opts.url)
        } catch {
            url = new URL(opts.url, 'https://www.gelinshe.com')
        }
        const query = {}
        for (const [key, value] of url.searchParams.entries()) query[key] = value
        const snapshot = {
            path: url.pathname,
            method: String(opts.method || 'GET').toUpperCase(),
            query,
            data: opts.data,
            header: opts.header || {}
        }
        requests.push(snapshot)
        const result = route(url.pathname, snapshot)
        if (typeof opts.success === 'function') {
            opts.success({ statusCode: 200, data: { code: 1, msg: 'ok', data: result } })
        }
        return { abort() {} }
    },
    getStorageSync(key) {
        return storage.has(key) ? storage.get(key) : ''
    },
    setStorageSync(key, value) {
        storage.set(key, value)
    },
    removeStorageSync(key) {
        storage.delete(key)
    },
    login(handlers) {
        loginCalls += 1
        if (handlers && typeof handlers.success === 'function') {
            handlers.success({ code: 'mock-login-code' })
        }
    },
    requestAgentPrivacyAuthorization() {
        return Promise.resolve({ authorized: true })
    },
    getPhoneNumber(handlers) {
        getPhoneNumberCalls += 1
        if (handlers && typeof handlers.success === 'function') {
            handlers.success({ code: 'mock-phone-code' })
        }
    }
}

globalThis.wx = wx

/* ------------------------------------------------------------------ */
/* 加载编译产物                                                        */
/* ------------------------------------------------------------------ */

function readJson(file) {
    return JSON.parse(readFileSync(file, 'utf-8'))
}

function loadSkills() {
    if (!existsSync(APP_JSON)) {
        console.error(`找不到构建产物：${APP_JSON}\n请先执行 npm run build:mp-weixin`)
        process.exit(1)
    }
    const app = readJson(APP_JSON)
    const list = (app.agent && Array.isArray(app.agent.skills) && app.agent.skills) || []
    if (!list.length) {
        console.error('app.json 未声明 agent.skills')
        process.exit(1)
    }

    const meta = []
    for (const skill of list) {
        const name = String(skill.name || '')
        const rel = String(skill.path || '')
        const dir = join(DIST, rel.split('/').join('/'))
        const indexJs = join(dir, 'index.js')
        check(!!name, `SKILL 条目缺少 name：${JSON.stringify(skill)}`)
        check(existsSync(indexJs), `缺少编译产物：${rel}/index.js`)
        if (!existsSync(indexJs)) continue
        try {
            require(indexJs)
        } catch (e) {
            check(false, `SKILL ${name} 加载异常：${e && e.message}`)
            continue
        }
        check(skills.has(rel), `SKILL ${name} 未注册到 wx.modelContext.createSkill`)
        meta.push({ name, rel, dir })
    }
    return meta
}

function apiMapOf(rel) {
    return skills.get(rel) || new Map()
}

function call(rel, apiName, args = {}, context = {}) {
    const handler = apiMapOf(rel).get(apiName)
    if (!handler) throw new Error(`未找到接口 ${rel} / ${apiName}`)
    return Promise.resolve(handler(args, context))
}

function readHandoff(result) {
    if (!result || !result.handoff) return null
    if (typeof result.handoff === 'function') {
        return result.handoff({
            result: {
                isError: Boolean(result.isError),
                content: result.content || [],
                structuredContent: result.structuredContent
            }
        })
    }
    return result.handoff
}

const PATHS = {
    schedule: 'packages/pkg-ai-skills/scheduleSkill',
    catalog: 'packages/pkg-ai-skills/catalogSkill',
    inspiration: 'packages/pkg-ai-skills/inspirationSkill',
    myWedding: 'packages/pkg-ai-skills/myWeddingSkill',
    consult: 'packages/pkg-ai-skills/consultSkill'
}

/* ------------------------------------------------------------------ */
/* 冒烟用例                                                            */
/* ------------------------------------------------------------------ */

async function runCases() {
    /* ---- scheduleSkill ---- */
    console.log('\n[1/5] scheduleSkill')

    const lucky = await call(PATHS.schedule, 'queryLuckyDays', { year: 2026, month: 12 })
    check(!!lucky && !lucky.isError, 'queryLuckyDays 正常返回')
    check(
        Array.isArray(lucky.structuredContent?.luckyDays) &&
            lucky.structuredContent.luckyDays.length > 0,
        'queryLuckyDays 返回吉日列表'
    )
    const luckyHandoff = readHandoff(lucky)
    check(
        !!luckyHandoff && Array.isArray(luckyHandoff.payload?.luckyDays),
        'queryLuckyDays 带 handoff.payload.luckyDays'
    )

    const nearDistrict = await call(PATHS.schedule, 'checkAreaAvailability', {
        startDate: '2026-12-12',
        city: '杭州市'
    })
    check(
        nearDistrict.structuredContent?.needDistrict === true,
        'checkAreaAvailability 仅传城市时 needDistrict=true'
    )
    check(
        Array.isArray(nearDistrict.structuredContent?.districtOptions) &&
            nearDistrict.structuredContent.districtOptions.length > 0,
        'checkAreaAvailability 缺区县时返回候选区县'
    )
    check(!!readHandoff(nearDistrict), 'checkAreaAvailability 缺区县时仍带 handoff')

    const fullArea = await call(PATHS.schedule, 'checkAreaAvailability', {
        startDate: '2026-12-12',
        province: '浙江省',
        city: '杭州市',
        district: '西湖区'
    })
    check(
        fullArea.structuredContent?.needDistrict === false,
        'checkAreaAvailability 完整省市区时 needDistrict=false'
    )
    check(
        Array.isArray(fullArea.structuredContent?.availabilityDays) &&
            fullArea.structuredContent.availabilityDays.length > 0,
        'checkAreaAvailability 完整省市区时返回余量'
    )
    const areaHandoff = readHandoff(fullArea)
    check(
        !!areaHandoff?.payload?.region?.district_code,
        'checkAreaAvailability 完整省市区时 handoff 带完整 region'
    )

    const needPackage = await call(PATHS.schedule, 'submitWaitlist', {
        staffId: 12,
        date: '2026-12-12'
    })
    check(
        needPackage.structuredContent?.needSelectPackage === true,
        'submitWaitlist 缺 packageId 时拉套餐并拦截'
    )
    check(
        Array.isArray(needPackage.structuredContent?.packages) &&
            needPackage.structuredContent.packages.length > 0,
        'submitWaitlist 缺 packageId 时返回套餐列表'
    )

    const needConfirm = await call(PATHS.schedule, 'submitWaitlist', {
        staffId: 12,
        date: '2026-12-12',
        packageId: 501
    })
    check(needConfirm.structuredContent?.needConfirm === true, 'submitWaitlist 未确认时拦截')

    storage.delete('app_token')
    const reqBeforeWaitlist = requests.length
    const waitlistOk = await call(PATHS.schedule, 'submitWaitlist', {
        staffId: 12,
        date: '2026-12-12',
        packageId: 501,
        userConfirmed: true
    })
    check(!!waitlistOk && !waitlistOk.isError, 'submitWaitlist 确认后提交成功')
    check(
        Number(waitlistOk.structuredContent?.waitlistId) > 0,
        'submitWaitlist 确认后返回候补单号'
    )
    const waitlistWindow = requests.slice(reqBeforeWaitlist)
    check(
        waitlistWindow.some((item) => item.path === '/api/login/mnpLogin'),
        'submitWaitlist 确认后走一次静默登录'
    )
    const joinRequest = waitlistWindow.find((item) => item.path === '/api/schedule/joinWaitlist')
    check(
        !!joinRequest && !!joinRequest.header['Idempotency-Key'],
        'submitWaitlist 提交带 Idempotency-Key 幂等头'
    )
    check(!!readHandoff(waitlistOk), 'submitWaitlist 成功后带 handoff')

    /* ---- catalogSkill ---- */
    console.log('\n[2/5] catalogSkill')

    const staff = await call(PATHS.catalog, 'searchWeddingStaff', {
        weddingDate: '2026-12-12',
        categoryName: '主持人',
        province: '浙江省',
        city: '杭州市',
        district: '西湖区'
    })
    check(!!staff && !staff.isError, 'searchWeddingStaff 正常返回')
    check(
        Array.isArray(staff.structuredContent?.items) && staff.structuredContent.items.length > 0,
        'searchWeddingStaff 返回精简人员项'
    )
    check(
        String(staff.structuredContent?.items?.[0]?.detailPath || '').startsWith(
            'packages/pkg-catalog/pages/staff-detail/staff-detail'
        ),
        'searchWeddingStaff 返回真实 page-link 详情路径'
    )

    const staffPkg = await call(PATHS.catalog, 'getStaffAndPackages', { staffId: 12 })
    check(!!staffPkg && !staffPkg.isError, 'getStaffAndPackages 正常返回')
    check(
        Array.isArray(staffPkg.structuredContent?.packages) &&
            staffPkg.structuredContent.packages.length > 0,
        'getStaffAndPackages 返回套餐',
    )
    check(
        String(staffPkg.structuredContent?.packages?.[0]?.bookingPath || '').startsWith(
            'packages/pkg-catalog/pages/booking/booking'
        ),
        'getStaffAndPackages 返回真实 page-link 预约路径'
    )
    check(!!readHandoff(staffPkg), 'getStaffAndPackages 带 handoff')

    /* ---- inspirationSkill ---- */
    console.log('\n[3/5] inspirationSkill')

    const cases = await call(PATHS.inspiration, 'searchWeddingCases', { keyword: '户外' })
    check(!!cases && !cases.isError, 'searchWeddingCases 正常返回')
    check(
        Array.isArray(cases.structuredContent?.items) && cases.structuredContent.items.length > 0,
        'searchWeddingCases 返回案例列表'
    )
    check(
        String(cases.structuredContent?.items?.[0]?.casePath || '').includes('feed-detail'),
        'searchWeddingCases 返回案例详情路径'
    )

    const reqBeforeGuides = requests.length
    const guides = await call(PATHS.inspiration, 'searchWeddingGuides', { keyword: '时间线' })
    check(!!guides && !guides.isError, 'searchWeddingGuides 正常返回')
    check(
        Array.isArray(guides.structuredContent?.items) &&
            guides.structuredContent.items.length > 0,
        'searchWeddingGuides 返回攻略列表'
    )
    const articleReq = requests
        .slice(reqBeforeGuides)
        .find((item) => item.path === '/api/article/lists')
    check(!!articleReq && articleReq.query.page_no === '1', '/article/lists 传 page_no')
    check(!!articleReq && articleReq.query.page === undefined, '/article/lists 不传 page')

    /* ---- myWeddingSkill ---- */
    console.log('\n[4/5] myWeddingSkill')
    storage.set('app_token', JSON.stringify({ expire: '', value: 'mock-token-1' }))

    const orders = await call(PATHS.myWedding, 'getMyOrders', {})
    check(!!orders && !orders.isError, 'getMyOrders 正常返回')
    check(
        Array.isArray(orders.structuredContent?.orders) &&
            orders.structuredContent.orders.length === 1,
        'getMyOrders 返回订单'
    )
    check(!!readHandoff(orders), 'getMyOrders 带 handoff')

    const canChange = await call(PATHS.myWedding, 'precheckOrderDateChange', {
        orderId: 100,
        newDate: '2026-12-28'
    })
    check(canChange.structuredContent?.canChange === true, 'precheckOrderDateChange can_change=true 接力')
    check(!!readHandoff(canChange), 'precheckOrderDateChange 可改期时带 handoff')

    const cannotChange = await call(PATHS.myWedding, 'precheckOrderDateChange', {
        orderId: 999,
        newDate: '2026-12-28'
    })
    check(
        cannotChange.structuredContent?.canChange === false,
        'precheckOrderDateChange can_change=false'
    )
    check(
        String(cannotChange.structuredContent?.consultPath || '').includes('customer-service'),
        'precheckOrderDateChange 不可改期时引导顾问'
    )
    check(!readHandoff(cannotChange), 'precheckOrderDateChange 不可改期时不接力')

    const tasks = await call(PATHS.myWedding, 'getMyWaitlistAndTasks', {})
    check(!!tasks && !tasks.isError, 'getMyWaitlistAndTasks 正常返回')
    check(
        Array.isArray(tasks.structuredContent?.tasks) && tasks.structuredContent.tasks.length > 0,
        'getMyWaitlistAndTasks 返回问卷待办'
    )
    check(
        tasks.structuredContent?.tasks?.[0]?.canSubmit === true,
        'getMyWaitlistAndTasks status=3 仍判 canSubmit=true'
    )

    /* ---- consultSkill ---- */
    console.log('\n[5/5] consultSkill')

    const contactRes = await call(PATHS.consult, 'getAdvisorContact', { scene: 'home' })
    check(!!contactRes && !contactRes.isError, 'getAdvisorContact 正常返回')
    check(
        contactRes.structuredContent?.advisorName === '王顾问',
        'getAdvisorContact 返回顾问名片'
    )
    check(!!readHandoff(contactRes), 'getAdvisorContact 带 handoff')

    const needConfirmConsult = await call(PATHS.consult, 'submitConsultIntention', {
        customerName: '林小姐'
    })
    check(
        needConfirmConsult.structuredContent?.needConfirm === true,
        'submitConsultIntention 未确认时拦截'
    )

    const ctxQuery = '?from=ai&scene=detail'
    const reqBeforeConfirm = requests.length
    const consultOk = await call(
        PATHS.consult,
        'submitConsultIntention',
        { customerName: '林小姐', customerMobile: '13800138000', userConfirmed: true },
        { query: ctxQuery }
    )
    check(!!consultOk && !consultOk.isError, 'submitConsultIntention 确认后提交成功')
    const submitReq = requests
        .slice(reqBeforeConfirm)
        .find((item) => item.path === '/api/customer_service/submitIntention')
    check(
        !!submitReq && submitReq.data?.remark === ctxQuery,
        'submitConsultIntention 透传 context.query 作为备注'
    )
    check(!!readHandoff(consultOk), 'submitConsultIntention 成功后带 handoff')

    getPhoneNumberCalls = 0
    const reqBeforePhone = requests.length
    const phoneOk = await call(PATHS.consult, 'submitConsultIntention', {
        customerName: '张先生',
        userConfirmed: true
    })
    check(!!phoneOk && !phoneOk.isError, 'submitConsultIntention 无手机号时补全成功')
    check(getPhoneNumberCalls >= 1, 'submitConsultIntention 调用 wx.getPhoneNumber 补全手机号')
    const phoneSubmit = requests
        .slice(reqBeforePhone)
        .find((item) => item.path === '/api/customer_service/submitIntention')
    check(
        !!phoneSubmit && phoneSubmit.data?.customer_mobile === '13800000000',
        'submitConsultIntention 提交补全后的手机号'
    )
}

/* ------------------------------------------------------------------ */
/* 主流程                                                              */
/* ------------------------------------------------------------------ */

async function main() {
    console.log('AI SKILL 沙箱冒烟测试\n' + '='.repeat(48))

    const meta = loadSkills()
    check(meta.length === 5, `加载 SKILL 数量为 5（实际 ${meta.length}）`)

    let totalApis = 0
    for (const item of meta) {
        const mcpFile = join(item.dir, 'mcp.json')
        check(existsSync(mcpFile), `SKILL ${item.name} 缺少 mcp.json`)
        if (!existsSync(mcpFile)) continue
        const expected = (readJson(mcpFile).apis || []).map((api) => String(api.name)).sort()
        const actual = [...apiMapOf(item.rel).keys()].sort()
        totalApis += expected.length
        check(
            expected.length === actual.length && expected.every((n, i) => n === actual[i]),
            `SKILL ${item.name} 注册接口与 mcp.json 完全一致（期望 ${expected.join(
                '/'
            )}，实际 ${actual.join('/')}）`
        )
    }
    check(totalApis === 13, `原子接口总数为 13（实际 ${totalApis}）`)

    try {
        await runCases()
    } catch (e) {
        check(false, `冒烟用例执行异常：${e && (e.stack || e.message || e)}`)
    }

    console.log('\n' + '='.repeat(48))
    if (failures.length) {
        console.error(`冒烟失败：${failures.length} 项未通过（共 ${checks} 项断言）`)
        for (const failure of failures) console.error(` - ${failure}`)
        process.exit(1)
    }
    console.log(
        `冒烟通过：SKILL ${meta.length} 个 / 原子接口 ${totalApis} 个 / 断言 ${checks} 项全部通过`
    )
    console.log(`请求路由命中 ${requests.length} 次，静默登录 ${loginCalls} 次，手机号补全 ${getPhoneNumberCalls} 次`)
    process.exit(0)
}

main()
