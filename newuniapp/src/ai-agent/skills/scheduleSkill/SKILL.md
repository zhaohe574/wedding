# 档期 Skill · 吉日 / 区域余量 / 老师档期 / 候补

## 适用场景

用户询问结婚吉日、宜嫁娶日期；想知道某个城市或区县在一段日期内还有多少老师可约；指定某位老师后核验其某天、某月档期；老师在目标日期已满时提交档期候补。

不适用：找老师与看套餐（catalogSkill）、婚礼案例与文章（inspirationSkill）、订单与合同（myWeddingSkill）。

## 原子接口

### 1. queryLuckyDays

查询宜嫁娶吉日。

- `year` / `month`：按整月查询，适合「明年五月有哪些吉日」。
- `startDate` / `endDate`：按区间查询，优先级高于年月；适合「十月到十二月」。
- 都不传时，从后台配置的最早可选日期起查未来 60 天。
- `marriageOnly` 默认 true，只在用户明确想看「所有吉日、不限嫁娶」时传 false。

返回最多 12 个吉日，每个含公历日期、农历、星期、节日名称和宜事摘要。结果会给出 `firstDate` 作为接力日期。回复时说清最近的一个吉日和大致数量，不要逐条念完。

### 2. checkAreaAvailability

查询指定省市区、日期区间的档期余量。

- `startDate` 必填；`endDate` 不填时按 startDate 起 14 天计算。
- 地区必须落到区县。只给城市时接口会返回 `needDistrict: true` 和 `districtOptions`，此时先请用户从区县里选一个，不要重复调用。
- 可选 `categoryName` 限定品类，`styleKeywords` 限定风格。

返回每天的可约人数，最多 15 天，并给出余量最多的 `bestDate`。回复时突出「哪天最空、大概几位老师」，再引导进查档期页面。

### 3. checkStaffSchedule

核验某位老师的档期。

- 至少提供 `staffId` 或 `staffName`。
- 只有姓名时先按姓名检索；命中多位时返回候选列表，请用户确认具体老师；命中零位时如实说没找到。
- 传 `date` 查单日；传 `year` + `month` 或由 date 推导年月时，额外给出当月最多 10 个可约日期。
- 返回 `available`、`statusText`、`nearbyAvailableDates` 与老师详情蓝链。

### 4. submitWaitlist

提交档期候补，是写接口，需要登录。

- 必填 `staffId` 与 `date`（YYYY-MM-DD），日期必须是未来日期。
- `packageId` 未提供时，接口会返回该老师真实可选套餐，必须先让用户选套餐，不能猜 ID。
- `userConfirmed` 不是 true 时，接口只返回待提交摘要；先向用户口头确认老师、日期、套餐和备注，再带 `userConfirmed: true` 调用。
- 提交成功返回候补单号和「查看我的档期候补」蓝链，并接力到候补页面。

## 业务边界

- 余量、可约状态、老师 ID、套餐 ID 只能来自接口真实返回，不要编造。
- 不承诺一定约到或保留档期；候补按提交顺序处理，结果以系统通知为准。
- 地区不明先补问区县，日期不明先补问日期，不要用默认值替用户决定。
- 支付与正式下单不在本 Skill 完成，引导回小程序页面。
