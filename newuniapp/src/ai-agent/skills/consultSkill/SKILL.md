# 专属顾问 Skill · 联系方式 / 留资回电

## 适用场景

用户想联系专属婚礼顾问、找人工客服、咨询订单售后、要求电话回电，或愿意留下称呼与婚期让顾问跟进时使用。支持按首页、老师详情、订单详情、售后、套餐详情等场景分配顾问。

不适用：查吉日与档期（scheduleSkill）、找老师与套餐（catalogSkill）、案例攻略（inspirationSkill）、订单与候补查询（myWeddingSkill）。

## 原子接口

### 1. getAdvisorContact

获取当前用户的专属顾问或平台兜底客服，免登录也能返回兜底联系方式。

- `scene`：home / staff_detail / order_detail / aftersale / package_detail，默认 home。
- `staffId`：场景为 staff_detail 时必传；`orderId`：场景为 order_detail 时必传。
- 可选 `weddingDate`、`city`、`district` 补充分配背景。

返回 `advisorName`、`roleLabel`、`wechat`、`mobile`、`serviceTime`、`isOnline`、`entryType`（advisor 为专属顾问、fallback 为统一客服），以及「打开客服管家页面」蓝链。回复时说清是谁、是否在线、怎么联系；没有电话就引导进客服管家页，不要编造号码或微信号。

### 2. submitConsultIntention

提交专属顾问回电留资，是写接口，需要登录。

- 必填意向：称呼、婚期、城市、预算、服务需求按用户实际提供填写，缺的不要猜。
- 首次调用不要传 `userConfirmed`：接口只返回待确认摘要，此时先向用户复述称呼、婚期、城市、预算与需求，取得明确同意后再带 `userConfirmed: true` 调用。
- 手机号：用户提供时必须是 11 位大陆手机号；未提供时先读账号绑定手机号，必要时拉起微信原生手机号授权，仍拿不到就请用户口述或去客服页填写。
- 备注：未单独提供时，自动取本轮咨询原文前 200 字作为顾问回电背景，不需要向用户重复确认原文。
- 提交成功返回客户与顾问 ID、顾问称呼，以及「查看专属顾问联系方式」蓝链。

## 业务边界

- 顾问姓名、电话、在线状态、分配结果只能来自接口真实返回；`entryType=fallback` 时不要暗示已有专属顾问。
- 留资属于用户主动授权行为：未取得明确同意不得提交，不得替用户编造手机号、婚期、预算或需求。
- 提交成功后不要重复调用；用户要修改需求时，引导到客服管家页面。
- 涉及退款、合同、投诉等敏感诉求，先安抚并转人工顾问，不要自行承诺处理结果。
