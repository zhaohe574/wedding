# 铁三角（主持人 · 管家 · 督导）备婚交付与现场场控系统 · 任务规划单

> [!IMPORTANT]
> **核心边界与架构铁律**
> 1. **零 AI 确定性驱动**：全程不依赖大模型生成，采用 **「积木式母版装配 + `{动态变量}` 问卷自动套入 + 预切 Cue 点曲库 + 同源多视角状态机 + 规则化时间顺延」**，确保婚礼高压场景 100% 稳定、零幻觉、秒级出稿。
> 2. **角色精准聚焦**：仅围绕 **主持人（MC）+ 婚礼管家（Butler）+ 现场督导（Stage Director）** 执行铁三角，以及 **新人 + 核心亲友（父母/车队长/伴娘伴郎/总管）** 的交付与协同闭环。
> 3. **仓库与分包红线**：小程序唯一开发目标为 `newuniapp/`（不动冻结目录 `uniapp/`），新建独立分包 `newuniapp/src/packages/pkg-wedding/` 承载重交互页面，避免撑爆 `pkg-staff` 主工作台分包（微信 2MB 上限）；视觉严格遵循 [tokens.css](file:///d:/2025-10-31/wedding-management/newuniapp/src/styles/tokens.css) 与极简信息层级规范。

---

## 一、 全链路业务与数据同源架构图

```mermaid
flowchart TB
    subgraph L1["1. 积木与资产母版库 (Admin 门店公共库 + 个人私有库)"]
        A1["音频曲库 (预切多 Cue 点 + 氛围底图)"]
        A2["仪式环节积木 (主持文案变量 + 备选曲 + 督导声光电道具指令)"]
        A3["管家模块母版 (全天时间模块 + 联动婚品清单 + 致辞范本)"]
    end

    subgraph L2["2. 订单婚礼协同主舱 (一单一舱 · Single Source of Truth)"]
        B1["吸取已有新人问卷 (姓名/父母称呼/避讳红线高亮)"]
        B2["60 秒勾选装配 (全天时间轴 + 仪式流程 + 配乐 + 物资表)"]
        B3["同场权限绑定 (同订单 OrderItem 自动协同 + 额外增派队员 + 场控口令)"]
    end

    subgraph L3["3. 对外交互交付层 (新人 & 亲友小程序视图)"]
        C1["听觉彩排 & 仪式定稿页 (一曲贯通秒播 + 预置备选曲自助换歌 + 锁定终版)"]
        C2["备婚物资 & 贵重道具保管人绑定 + 致辞/誓言提报箱"]
        C3["4 类免登录亲友切片卡 (父母 1.5x 大字卡 / 车队长导航卡 / 伴娘卡 / 总管卡)"]
    end

    subgraph L4["4. 婚礼当日执行层 (铁三角同源三视图作战台)"]
        D1["督导视图: 离线缓存音控台 (Cue 瞬跳 / 1.5s 压垫乐 30% / 推高潮 / 3s 淡出) + 催场预警 + 道具点收归还核销"]
        D2["主持人视图: 极暗黑金护眼卡 (生僻字注音 + 避讳永久锁顶 + 环节联动 + 电子誓言兜底)"]
        D3["管家视图: 全天打卡时间轴 + 堵车/超时一键顺延 (全组与亲友卡实时重算) + 直拨矩阵"]
    end

    subgraph L5["5. 婚后沉淀与口碑裂变"]
        E1["完单自动生成《婚礼声音纪念卡》 (永久回听配乐 + 底部铁三角联名名片引流)"]
        E2["高光环节组合一键反存为个人母版"]
    end

    L1 --> L2
    L2 <--> L3
    L3 --> L4
    L2 --> L4
    L4 --> L5
    E2 -.-> L1
```

---

## 二、 数据库增量表规划（共 9 张表，`la_` 前缀）

沿用现有 [20261120_staff_workbench_p3_tables.php](file:///d:/2025-10-31/wedding-management/server/database/migrations/20261120_staff_workbench_p3_tables.php) 的幂等 CLI 迁移规范（默认预检、`--apply` 落库）：

### 2.1 母版与资产域（4 张表）

| 表名 | 用途 | 核心字段设计 |
| :--- | :--- | :--- |
| `la_staff_music_track` | 婚礼配乐曲库（门店免版权公共库 + 个人私有上传库隔离） | `id`, `owner_type`(`platform`/`staff`), `staff_id`, `title`, `subtitle`, `audio_url`, `duration_sec`, `mood_image_url`, `default_cues_json`(`[{sec, label, action_tip}]`), `scene_tags`, `sort`, `status`, `timestamps` |
| `la_staff_ceremony_block_tpl` | 仪式单个环节积木母版（三端指令合一） | `id`, `owner_type`, `staff_id`, `act_code`(`act1`~`act4`), `block_title`, `action_prompt`, `mc_design_tpl`(支持 `{groom_name}`、`{bride_name}`、`{groom_parents}`、`{bride_parents}` 变量), `mood_image_url`, `default_track_id`, `candidate_track_ids_json`(预置 3~5 首备选曲 ID), `director_cue_json`(`{standby_tip, light_tip, mic_tip, prop_tags}`), `linked_material_keys_json` |
| `la_staff_ceremony_flow_tpl` | 整场仪式组合母版（草坪/暗场/中式/晚宴） | `id`, `owner_type`, `staff_id`, `tpl_name`, `style_tag`, `acts_schema_json`(幕次结构与默认积木序列，支持多积木共用同一曲配置「一曲贯通」), `is_default`, `status` |
| `la_staff_day_plan_tpl` | 管家全天模块、联动婚品与致辞范本库 | `id`, `owner_type`, `staff_id`, `tpl_type`(`timeline_module`/`material_pack`/`speech_sample`), `module_key`(`pickup_home`/`first_look`/`tea_ceremony`/`rehearsal`/`banquet`), `tpl_name`, `content_json`, `sort` |

### 2.2 订单协同与现场执行域（5 张表）

| 表名 | 用途 | 核心字段设计 |
| :--- | :--- | :--- |
| `la_order_wedding_workspace` | 订单婚礼协同主舱（一单一舱，`order_id` 唯一索引） | `id`, `order_id`, `lead_staff_id`, `extra_collaborators_json`(主创增派的同队管家/督导 `staff_id` 及分工角色), `groom_name`, `groom_pinyin`, `bride_name`, `bride_pinyin`, `vip_titles_json`(证婚人/领导头衔与注音), `taboo_alerts_json`(从问卷同步并加固的置顶红线), `couple_share_token`, `pad_console_code`(6 位离线音控口令+过期时间), `ceremony_status`(`draft`/`published`/`confirmed`), `confirmed_version`, `confirmed_at`, `memorial_status`, `memorial_photos_json` |
| `la_order_ceremony_program` | 仪式流程与「听觉彩排」版本数据（支持一曲贯通与定稿快照） | `id`, `workspace_id`, `version_no`, `summary_json`(`{act_count, scene_count, track_count, est_minutes}`), `acts_json`(内含 `audio_blocks[]`：单曲绑定 `1~N` 个 `scenes[]` 子环节，含各自 `cue_sec`、`cue_button_label`、`mood_image`、`mc_design`、`director_cue`、备选曲快照及新人逐项确认状态 `pending`/`locked`/`swapped`/`comment`), `current_live_scene_no`(现场实时推进游标), `is_locked_snapshot` |
| `la_order_day_timeline` | 管家全天动态时间轴与亲友角色切片节点 | `id`, `workspace_id`, `module_key`, `base_time`(`HH:mm`), `delay_offset_min`(顺延分钟数), `effective_time`(`HH:mm`), `title`, `location_name`, `address`, `latitude`, `longitude`, `visible_roles_json`(`['butler','mc','director','parents','car_captain','bridesmaid','chief']`), `role_tips_json`(各角色差异化提醒文案), `contacts_json`, `is_done`, `done_time`, `sort` |
| `la_order_material_prop` | 备婚物资核对与现场贵重道具点收/归还留痕表 | `id`, `workspace_id`, `category`, `item_name`, `source_party`(`couple`/`hotel`/`team`), `is_critical_prop`(真假戒指/誓言卡/交杯酒/主红包标记), `prepare_status`(`todo`/`ready`), `keeper_name`, `keeper_mobile`, `handover_status`(`with_keeper`/`director_received`/`returned`), `received_by_staff_id`, `received_at`, `returned_to_name`, `returned_at`, `remark` |
| `la_order_speech_submission` | 父母致辞与新人誓言提报箱 | `id`, `workspace_id`, `speech_role`(`groom_vow`/`bride_vow`/`groom_parent`/`bride_parent`/`witness`), `speaker_name`, `content_text`, `image_urls_json`, `updated_by_role`, `update_time` |

---

## 三、 多端目录与页面落位规划

### 3.1 电脑管理后台（`admin/src/views/`）
服务人员在电脑端拥有最高效的音频试听打点与积木编排体验：
* **服务人员端（`staff_center/` 新增 2 个核心工作页 + 订单抽屉联动）**：
  1. `staff_center/wedding_arsenal/index.vue` —— **我的婚礼军火库**（Tab 1 私人配乐与 Cue 点打标器；Tab 2 仪式环节积木与整场母版；Tab 3 管家时间轴/物资/致辞母版）。
  2. `staff_center/wedding_workspace/index.vue` —— **订单婚礼方案装配台**（左侧吸取订单问卷与避讳要点，中部 60 秒拖拽拼装仪式与听觉彩排 / 全天时间轴 / 物资表，右侧实时预览手机黑金「听觉彩排」效果并一键发布给新人 / 导出 A4 杂志级打印版 PDF）。
* **门店运营端（`ops/wedding_preset/` 新增 1 个公共库维护页）**：
  * 维护全店共享的免版权氛围配乐库、标准仪式母版、标准全天时间模块与致辞范本，赋能新入驻人员开箱即用。

### 3.2 小程序端（`newuniapp/src/packages/pkg-wedding/` 独立新分包）
通过独立分包彻底隔离音频控制与现场大屏代码体积，并在现有 [couple-detail.vue](file:///d:/2025-10-31/wedding-management/newuniapp/src/packages/pkg-staff/pages/couple-detail/couple-detail.vue)、[service-day.vue](file:///d:/2025-10-31/wedding-management/newuniapp/src/packages/pkg-staff/pages/service-day/service-day.vue) 与客户端订单详情页挂载轻量跳转入口：

| 页面路径（`pkg-wedding/pages/...`） | 面向人群 | 核心交互设计 |
| :--- | :--- | :--- |
| `couple-hub/couple-hub.vue` | 新人 | **专属备婚空间总入口**：4 张进度卡片（听觉彩排定稿状态、婚品与道具保管人绑定进度、致辞誓言提报、一键转发 4 类亲友角色卡）。 |
| `audio-rehearsal/audio-rehearsal.vue` | 新人 / 团队预览 | **听觉彩排 & 仪式定稿页**：暗黑暖金毛玻璃视觉；顶部幕次目录直达；单环节情绪背景图 + 主持设计；**「一曲贯通」多 Cue 点芯片秒跳**；全局吸底 Mini-Player；环节内**「换一首试听（从预置备选曲秒切）」**、批注留言与底部**「签署锁定终版」**。 |
| `materials-speech/materials-speech.vue` | 新人 | **婚品清单 & 致辞提报页**：分阶段勾选婚品、填写贵重道具当天保管人姓名电话；查看致辞范本并录入文字或拍照上传手写誓言稿。 |
| `kin-role-card/kin-role-card.vue` | 双方父母 / 车队长 / 伴娘 / 总管 | **免登录亲友切片任务卡**：按 URL `role` 参数渲染极简视图；`role=parents` 自动开启 **1.5 倍适老大字模式**；`role=car_captain` 提供多站点 `uni.openLocation` 一键地图导航与管家直拨。 |
| `live-cockpit/live-cockpit.vue` | 主持 / 管家 / 督导 | **铁三角同源三视图作战舱**：顶栏秒切 **`督导场控` / `主持暗场` / `管家调度`** 三种模式；内置贵重道具「点收 / 归还」时间戳核销抽屉与管家「超时一键顺延 `+N` 分钟」重算器。 |
| `director-soundpad/director-soundpad.vue` | 现场督导 / 音控 | **离线零延迟横屏/Pad 音控台**：一键全曲本地离线下载（进度与空间校验）；超大防误触 Cue 点触发键；**`压垫乐 (30%)` / `推高潮 (100%)` / `3s 淡出切下一环`** 三大专用控音键；底部固定闪烁 `[下一环催场 / 追光 / 道具预警条]`。 |
| `memorial-card/memorial-card.vue` | 新人 / 朋友圈访客 | **《婚礼声音纪念卡》裂变页**：永久重温婚礼当天章节与入场配乐 + 现场精选照片轮播；底部展示本场 **主持人 × 管家 × 督导联名小程序名片**（一键跳往人员主页查档期预约）。 |

---

## 四、 关键深水区专项技术方案

> [!TIP]
> 以下 4 项工程机制提前规避微信生态与宴会厅现场的最常见翻车点：

1. **音频精准 Seek 与丝滑推拉音量（Ducking 曲线插值）**
   * 封装全局唯一单例 `useWeddingAudioEngine`（严禁多组件各自实例化 `InnerAudioContext` 导致串音）。
   * **iOS 未就绪跳秒修复**：当音频尚未触发 `onCanplay` 时记录 `pendingSeekSec`，待解码就绪后立即执行 `seek(pendingSeekSec)` 再 `play()`，确保点击 `00:46 父亲托付` 误差小于 `0.2s`。
   * **硬件级丝滑推拉**：不用突兀跳变音量，通过 `50ms` 步进余弦插值控制 `ctx.volume`：`压垫乐`（`1.5s` 内平滑从 `1.0 → 0.28`）、`推高潮`（`0.8s` 内从 `0.28 → 1.0`）、`淡出切歌`（`2.8s` 内降至 `0` 后暂停并自动预载下一环节首帧）。
2. **地下宴会厅断网 100% 可播（离线缓存包机制）**
   * 彩排前督导点击「一键离线缓存本场（共 N 首）」，按序执行 `uni.downloadFile` + `FileSystemManager.saveFile` 落盘本地映射表（Storage Key: `wedding_offline_audio_{workspaceId}`）；播放时优先命中本地 `savedFilePath`，断网飞行模式下零缓冲瞬播；服务完成后超过 7 天自动回收旧场次本地音频文件释放小程序 200MB 存储配额。
3. **音频版权合规隔离**
   * `owner_type = 'platform'` 仅允许上传免版权纯音乐/古典/环境配乐；服务人员自行上传的 `owner_type = 'staff'` 私有音频仅本人可见、仅关联本人履约订单通过临时签名/空间令牌读取，严禁进入任何公域搜索或跨账号下载。
4. **同场铁三角零配置权限打通**
   * 统一封装 `WeddingWorkspaceAccessService::resolveRole($staffId, $orderId)`：
     * 自动识别同一 `order_id` 下所有有效 `OrderItem` 的 `staff_id`，并根据其服务分类默认匹配 `mc` / `butler` / `director` 初始视角；
     * 若客户仅下单了主持人单人套餐，主持人可在作战舱一键从 `StaffTeamMember`（我的团队）勾选本场搭档的管家/督导共同协同，无需拆改财务订单。

---

## 五、 里程碑与分批施工拆解（4 大阶段 · 10 个独立验收批次）

> [!WARNING]
> 为保证每批次变更可控、可独立编译验收，严格按 **每批 4~8 个文件（复杂前端工作台每批 ≤ 2 个页面）** 推进，上一批通过校验后再进入下一批。

### 阶段 M1：数据契约底座与「军火库（曲库 + 积木母版）」后台
* **Batch 1：数据库迁移与跨端共享契约**
  * 产出：迁移脚本 `server/database/migrations/20261209_wedding_execution_suite.php`（9 张表结构与索引）、`shared/contracts/` 新增协同状态/角色/道具交接枚举与 DTO，执行 `npm run contracts:gen && npm run contracts:check`。
* **Batch 2：军火库后端服务与接口（曲库 + 仪式积木 + 管家母版）**
  * 产出：4 个母版 Model、`WeddingArsenalService.php`（公共库与私有库合并读取、变量占位符解析校验）、`adminapi` 与小程序 `api` 只读/管理控制器及 PHP 单元测试。
* **Batch 3：电脑后台「我的婚礼军火库」与门店公共母版页**
  * 产出：`menu_manifest.php` 菜单注册（通过 `npm run menu:check`）、`admin/src/views/staff_center/wedding_arsenal/index.vue`（含波形/时间轴试听打 Cue 点交互与积木绑定器）及 `ops/wedding_preset/index.vue`；通过 `cd admin && npm run type-check`。

### 阶段 M2：订单方案 60 秒装配与新人「听觉彩排 & 在线定稿」
* **Batch 4：订单协同主舱与仪式编排后端 + 后台装配页**
  * 产出：`WeddingWorkspaceService.php`（自动吸取 `CoupleQuestionnaire` 姓名与避讳项、60 秒套用母版、版本发布、自助换歌、定稿快照锁定）、`admin/src/views/staff_center/wedding_workspace/index.vue`（桌面装配与 A4 仪式流程单打印/PDF 导出视图）。
* **Batch 5：小程序 `pkg-wedding` 分包初始化与「听觉彩排 & 定稿页」**
  * 产出：注册 `pkg-wedding` 分包、封装 `useWeddingAudioEngine.ts`、落地 `couple-hub.vue` 与核心爆点页 `audio-rehearsal.vue`（黑金毛玻璃、幕次直达、一曲贯通 Cue 芯片、吸底播放器、自助换歌抽屉、定稿签署），挂载客户端订单详情入口；通过 `cd newuniapp && npm run type-check && npm run build:mp-weixin && npm run validate:dist`。

### 阶段 M3：管家全链路交付（时间轴 + 物资保管绑定 + 致辞箱 + 4 类亲友卡）
* **Batch 6：管家时间轴顺延算法、物资道具与亲友切片后端 + 后台配置**
  * 产出：`WeddingTimelineService.php`（节点增删、弹性顺延 `+N` 分钟级联重算、按角色脱敏切片查询）、物资责任人与致辞提报 API，以及后台装配台中的「全天时间轴 & 物资」页签。
* **Batch 7：小程序「物资保管 & 致辞提报页」与「4 类免登录亲友切片卡」**
  * 产出：`materials-speech.vue`（婚品勾选、贵重道具保管人录入、誓言致辞图文提报）与 `kin-role-card.vue`（父母 `1.5x` 适老大字走位卡、车队长多点一键地图导航卡、伴娘伴郎卡、总管卡）。

### 阶段 M4：婚礼当日铁三角「同源三视图 + 离线音控台」与婚后裂变
* **Batch 8：现场执行实时联动与完单《声音纪念卡》后端**
  * 产出：现场环节游标推进、贵重道具「督导点收 / 归还核销」时间戳记录、6 位临时音控口令鉴权、完单自动封装《婚礼声音纪念卡》数据与「一键反存为个人母版」接口。
* **Batch 9：督导「离线缓存音控 & 催场道具一体台」**
  * 产出：离线音频下载与配额回收管理器、`director-soundpad.vue`（横屏/Pad 适配、大热区 Cue 点键、1.5s 压垫乐 / 推高潮 / 3s 淡出、下一环催场追光预警条、道具点收归还弹窗）。
* **Batch 10：主持暗场卡、管家现场顺延面板、工作台入口打通与《声音纪念卡》裂变页**
  * 产出：`live-cockpit.vue`（主持极暗黑金锁顶注音避讳卡 + 管家动态顺延直拨卡）、打通现有 [service-day.vue](file:///d:/2025-10-31/wedding-management/newuniapp/src/packages/pkg-staff/pages/service-day/service-day.vue) 与 [couple-detail.vue](file:///d:/2025-10-31/wedding-management/newuniapp/src/packages/pkg-staff/pages/couple-detail/couple-detail.vue) 快捷入口、落地 `memorial-card.vue`（带铁三角联名小程序名片引流）+ 全栈契约/构建/测试收口与操作手册更新。

---

## 六、 开工前需您拍板的 3 个小决策

1. **督导离线音控台的终端覆盖**：
   * **方案 A（推荐首期）**：先做在**小程序内（完美适配手机竖屏 + iPad/平板微信横屏大按钮离线缓存模式）**，督导微信扫码或点工作台直达，零额外部署成本；
   * **方案 B**：除小程序外，同步在 Web 端额外做一个**免微信浏览器直开页（凭 6 位场控码进入）**，方便习惯用 Windows/Mac 笔记本电脑接酒店调音台的团队。
2. **铁三角现场视角切换权限**：
   * 是否采用 **「按老师自身分类自动进默认视角（主持进暗场卡 / 督导进音控台 / 管家进时间轴），同时允许顶栏自由切换到另外两个视角查看/救场」**？（方便小场次主持人兼管家，或管家兼现场督导顶岗）。
3. **婚后《婚礼声音纪念卡》发送方式**：
   * **方式 A**：点击 `完成服务` 后**先生成待发草稿**，允许管家/主持人补传 3~6 张当天手机抓拍的现场氛围美照后再一键点亮发给新人（视觉质感最好，最容易刺激新人晒朋友圈裂变）；
   * **方式 B**：点击 `完成服务` 时**全自动立即点亮**（无现场照时默认使用本场仪式情绪氛围图兜底，后续也可随时补传照片更新）。
