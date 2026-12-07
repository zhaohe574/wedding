/**
 * 微信 AI 开发模式 —— 共享类型
 * ---------------------------------------------------------------
 * 对齐微信官方小程序 AI 协议（integration.md）：
 *   · 技能实例由 wx.modelContext.createSkill(skillPath) 创建；
 *   · registerAPI(name, handler) 只有两个参数；
 *   · 中间件上下文用 name / skillPath / arguments。
 *
 * 独立分包（packages/pkg-ai-skills）内所有 SKILL 共用这一份定义，
 * 不依赖 uni-app / 主包任何模块。
 */

/** AI 回复给模型的一段文本 */
export interface TextContent {
    type: 'text'
    text: string
}

/** 结果里附带的一次接口调用建议 */
export interface ApiCallSpec {
    /** 原子接口名，对应 mcp.json 的 apis[].name */
    name: string
    arguments?: Record<string, unknown>
}

/** 交接回小程序页面/原生能力的载荷 */
export interface HandoffData {
    /** 目标页面路径 */
    path?: string
    /** 页面参数（query string） */
    query?: string
    /** 透传给页面的结构化数据 */
    payload?: Record<string, unknown>
}

/** 微信把接口结果交给 handoff 解析器，解析器返回跳转数据 */
export type HandoffResolver = (data: {
    result: {
        isError: boolean
        content: TextContent[]
        structuredContent?: Record<string, unknown>
    }
}) => HandoffData

/** 构造一个固定返回同一份 handoff 数据的解析器 */
export function makeHandoff(data: HandoffData): HandoffResolver {
    return () => data
}

/** 原子接口统一返回结构 */
export interface AgentApiResult {
    content: TextContent[]
    structuredContent?: Record<string, unknown>
    isError?: boolean
    handoff?: HandoffResolver | HandoffData
    apiCalls?: ApiCallSpec[]
}

/** 中间件上下文（微信字段为 name，不是 apiName） */
export interface MiddlewareContext {
    name: string
    skillPath: string
    arguments: Record<string, any>
}

/** 中间件：可拦截、改写或兜底接口执行 */
export type AgentMiddleware = (
    ctx: MiddlewareContext,
    next: () => Promise<void>
) => Promise<void>

/** 原子接口处理器 */
export type AgentApiHandler = (
    args: Record<string, any>,
    context?: { query?: string }
) => Promise<AgentApiResult> | AgentApiResult

/** wx.modelContext.createSkill 返回的技能实例 */
export interface WxSkillInstance {
    use(middleware: AgentMiddleware): void
    registerAPI(name: string, handler: AgentApiHandler): void
    onAgentReply?(cb: (params: Record<string, any>) => void): void
}

/** 模型上下文（由微信 AI 框架注入） */
export interface WxModelContext {
    createSkill(skillPath: string): WxSkillInstance
    [key: string]: any
}

/** 全局 wx 上本项目实际用到的 AI / 隐私能力 */
export interface GlobalWxAgent {
    modelContext?: WxModelContext
    requestAgentPrivacyAuthorization?(options: {
        privacyAgreements: Array<{ name: string; path: string }>
    }): Promise<{ authorized?: boolean }>
    [key: string]: any
}

/** 已确定的行政区选择（省 / 市 / 区县各含编码与名称） */
export interface RegionSelection {
    province_code: string
    province_name: string
    city_code: string
    city_name: string
    district_code: string
    district_name: string
}

/** 自然语言字典解析入参（categoryName / styleKeywords 兼容模型参数透传） */
export interface DictionaryResolveInput {
    /** 整句自然语言，如「杭州西湖区想找司仪」 */
    text?: string
    /** 省 / 市 / 区县 / 整段区域描述 */
    region?: string
    province?: string
    city?: string
    district?: string
    /** 品类描述，如「主持人」「跟妆」 */
    category?: string
    /** 品类描述别名（模型常以 categoryName 透传） */
    categoryName?: string
    /** 风格标签关键词 */
    tags?: string[]
    /** 风格标签关键词别名（模型常以 styleKeywords 透传） */
    styleKeywords?: string[]
}

/** 自然语言字典解析结果 */
export interface DictionaryResolveResult {
    /** 已匹配到具体区县时的完整六字段 */
    region?: RegionSelection
    /** 仅匹配到城市时的信息 */
    cityMatched?: {
        province_code: string
        province_name: string
        city_code: string
        city_name: string
    }
    /** 城市下可选的服务区县 */
    districtOptions?: Array<{ code: string; name: string }>
    /** 平台已开通服务的城市列表（兜底引导用） */
    availableCities?: string[]
    /** 品类 */
    category_id?: string | number
    category_name?: string
    /** 风格标签 */
    tag_ids?: Array<string | number>
    matched_tags?: string[]
}
