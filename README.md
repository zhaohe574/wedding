# 婚庆服务预约系统

小程序（`newuniapp/`）承载客户预约、支付、履约、问卷、售后、活动以及服务人员工作台与督导现场音控；管理后台（`admin/`）负责 CRM、内容、财务、档期海报与月报、婚礼装配工作台及曲库模板；PC 端（`pc/`）承载品牌展示、案例资讯，以及**新人备婚工作台（`/wedding-prep`）**与**婚礼现场免登音控台（`/wedding-soundpad`）**（不提供在线预约下单或支付入口）。

## 代码目录与开发范围

> 2026-11-11 起：**`uniapp/` 为旧包，已冻结；小程序只开发 `newuniapp/`。**

| 目录 | 定位 | 是否继续开发 |
|---|---|---|
| `newuniapp/` | 新版微信小程序（唯一开发目标） | ✅ 所有小程序需求 |
| `uniapp/` | 旧版微信小程序（legacy，已冻结） | ❌ 仅迁移对照；紧急线上修复需明确授权 |
| `admin/` | 运营后台 | ✅ 按需 |
| `pc/` | 品牌展示站 + 新人备婚工作台 + 婚礼现场音控台 | ✅ 按需 |
| `server/` | ThinkPHP 后端 | ✅ 按需 |
| `shared/` | 跨端契约与工具 | ✅ 按需（生成文件勿手改） |

后续对话提到「小程序」「小程序端」「新小程序」而未指定目录时，默认指 `newuniapp/`。

## 快速开始

1. 在 `server` 执行 `composer install`，将站点根目录指向 `server/public`，访问 `/install/install.php` 安装空数据库。安装器使用 `.example.env` 生成本机 `.env`、随机密码盐和管理员账号。
2. 在 `admin`、`newuniapp`、`pc` 各自将 `.env.example` 作为本机 `.env` 的起点，填写后端域名，执行 `npm ci`。
3. 在后台配置微信小程序、服务号、微信支付、存储和验证码短信；小程序 `newuniapp/src/manifest.json` 的 `mp-weixin.appid` 必须与后台小程序配置一致。
4. 按[部署配置与验收](docs/部署配置与验收.md)准备独立本机测试数据库，再执行 `npm run qa:all`。
5. 存量库先用 `php server/think schema:migrate --status` 查看待执行迁移，备份和演练后用 `php server/think schema:migrate --apply` 顺序执行。用 `php server/think schema:migrate --verify` 核对实际库，`npm run schema:check` 检查仓库内结构基线。禁止批量补登。
6. 质量门禁常用命令：`npm run contracts:check`（契约一致性）、`npm run schema:check`（零库结构差异）、`npm run qa:contracts`（契约回归）、`npm run qa:all`（全量回归，需独立非 3306 测试库）。

## 核心文档

- [现行功能](docs/现行功能.md)
- [业务状态与接口](docs/业务状态与接口.md)
- [部署配置与验收](docs/部署配置与验收.md)
- [变更记录](docs/变更记录.md)
- [核心状态机](docs/architecture/core-state-machine.md)
- [数据库迁移规范](docs/ops/database-migration.md)

服务号仅用于关注绑定和业务通知，业务页面统一跳转微信小程序；支付仅支持微信小程序支付和受控线下收款，验证码短信保留。
