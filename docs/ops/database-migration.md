# 数据库迁移规范

本文约定婚庆服务预约系统（`server/`，ThinkPHP 8.1.4 多应用，表前缀 `la_`）的数据库变更流程。
`server/app/common/service/RequestContextService.php` 等代码中的注释引用本文，说明「可选落表」时的做法。

## 1. 三处一致（迁移脚本 + `like.sql` + `migrations_manifest.php`）

| 来源 | 用途 | 位置 |
| --- | --- | --- |
| 安装 SQL | 全新部署时一次性建库建表、写入初始菜单与权限 | `server/public/install/db/like.sql` |
| 迁移脚本 | 存量环境升级（可重复执行） | `server/database/migrations/*.php` |
| 迁移清单 | 声明全部有效迁移及其依赖拓扑顺序 | `server/database/migrations_manifest.php` |

**硬性要求**：任何新增表 / 列 / 索引 / 后台菜单权限，必须**同时**登记这三处，并通过 `npm run schema:check` 零库校验逐表逐列一致。

- 只改安装 SQL：存量环境升级后功能不可用（表不存在 / 菜单 403）。
- 只改迁移脚本：全新安装后功能不可用（同上）。
- 未登记进 `migrations_manifest.php`：`schema:migrate` 不会执行，`schema:check` 会报结构差异。
- 迁移脚本头部需写明「与 `like.sql`、`migrations_manifest.php` 保持同步」的注释，便于后续维护者发现关联。

现有样例：`server/database/migrations/20260922_mnp_subscribe_notification_init.php`
（微信小程序订阅消息模板表 + 发送日志表），其表结构、默认场景数据与后台菜单
`notification.mnpNotification/*` 均已在 `like.sql` 中同步。

## 2. 迁移脚本写法约定

1. **幂等**：所有 DDL 使用 `CREATE TABLE IF NOT EXISTS`；数据初始化先查后写（`where(...)->find()` 再决定 `insert` / `update`）。
2. **默认只读**：不带 `--apply` 时仅打印将要执行的变更（Dry Run），便于评审与上线前预检。
3. **禁止破坏性语句**：不在迁移中执行 `DROP TABLE` / `DROP COLUMN` / 无 `WHERE` 的 `UPDATE` / `DELETE`。
   确需删列时，先新增新列并双写，再在后续版本单独下线旧列。
4. **表前缀**：脚本内通过 `config('database.connections.mysql.prefix')` 取前缀并做 `^[a-zA-Z0-9_]*$` 校验，
   不得硬编码 `la_`。
5. **测试库隔离**：连接测试库的参数需带独立库名（如 `--test-database=wedding_binding_xxx`）且端口不得为 3306，
   防止误连生产。
6. **菜单与权限**：新增后台页面时，`la_system_menu` 的 `perms` 必须与控制器实际 `action` 名一致
   （形如 `notification.mnpNotification/templateList`），并同步 `la_system_role_menu` 中对应角色的授权记录。
   未登记权限的接口在 `AuthMiddleware` 下会被默认拒绝。

## 2.1 后台菜单：从「手改数据」改为「声明清单 + 同步命令」

菜单结构不再靠手工改 `la_system_menu`，唯一事实源是：

```
server/database/menu/menu_manifest.php     # 声明式菜单树（M / C 节点，key 为稳定身份）
server/database/menu/legacy_id_map.php     # 库内 id → key 对照（排查用）
server/database/menu/snapshots/*.json      # 库导出快照（对账 / 回滚）
```

变更流程：

```bash
# 1) 改清单（menu_manifest.php），不要直接改库
# 2) 看差异（只读）
php server/think admin_menu:sync
# 3) 落库（自动快照，可回滚；永不物理删除，退役用 retired=true）
php server/think admin_menu:sync --apply --batch=20261108B2
# 4) 校验（CI 必跑）
php server/think admin_menu:check --strict
# 回滚
php server/think admin_menu:sync --rollback=20261108B2
```

三条硬规则：

1. **`menu_key IS NULL` 的行是「未托管」，同步命令永不改写。**
   运营手工加的菜单、A 型按钮权限、历史残留都落在这个桶里，不会被清单覆盖。
   确需纳管时用 `php server/think admin_menu:sync --adopt=<id>:<key>` 显式认领。
2. **退役不删除。** 清单里标 `'retired' => true`，同步时置 `is_disable=1, is_show=0`，
   保留 `la_system_role_menu` 授权以便回滚（`MenuValidate` 也禁止删除已授权菜单）。
3. **新增页面仍要同时改两处**：视图 + `menu_manifest.php`。
   `like.sql` 的菜单块不再手写，全新部署后执行一次 `admin_menu:sync --apply` 即可把清单刷进库。

`component` 字段必须与 `admin/src/views` 下的相对路径完全一致：前端 `loadRouteView` 用的是
`includes()` 模糊匹配，写错不会报错，只会渲染空白页。`admin_menu:check` 会校验「恰好命中一个文件」。

## 2.2 统一迁移台账与执行命令（`schema:migrate`）

- 权威清单：`server/database/migrations_manifest.php`，按依赖拓扑顺序管理全部有效迁移（含 `in_baseline` 标记）。
- 执行台账表：`la_schema_migrations`；全新安装器 `installModel::registerBaselineMigrations()` 自动登记全部基线项。
- 统一命令：

```bash
php server/think schema:migrate --status         # 只读查看已执行/待执行项
php server/think schema:migrate                  # 默认 dry-run 预检
php server/think schema:migrate --apply          # 顺序幂等执行未登记迁移
php server/think schema:migrate --verify         # 只读检查必需表、字段、索引及头衔菜单
```

存量库禁止批量补登基线。先在备份副本演练。如预检提示缺少隐私政策，请先在后台保存经确认的政策正文。已误补登的库要对照缺项逐项核实迁移和数据，禁止直接清空台账。结构检查不覆盖字段类型、默认值及历史数据。

- 零库结构差异守卫：`npm run schema:check`（`scripts/audit/check-schema-parity.mjs`，逐表逐列比对 `like.sql`、`migrations_manifest.php` 与 `migrations/*.php`）。

## 3. 上线流程

优先使用统一迁移命令：

```bash
# 1) 查看台账状态（只读）
php server/think schema:migrate --status

# 2) 预检（只读 dry-run）
php server/think schema:migrate

# 3) 备份（生产必做）
mysqldump --single-transaction --routines -u<user> -p <db> > backup_$(date +%Y%m%d%H%M).sql

# 4) 顺序幂等执行 + 结构/调度校验
php server/think schema:migrate --apply
npm run schema:check
php server/think crontab:health
# 后台菜单同步（如本次涉及菜单）
php server/think admin_menu:sync --apply
```

仍需保留单脚本手工预检方式（排查单个历史脚本时）：

```bash
php server/database/migrations/<脚本名>.php
php server/database/migrations/<脚本名>.php --apply
mysql -u<user> -p -e "SHOW TABLES LIKE 'la_wechat_mnp%'" <db>
```

全新部署则直接导入 `like.sql`，随后用非超管账号验证新菜单可见、接口不返回 403。

## 4. `request_id` 相关表（可选）

`RequestContextService` 目前只依赖请求头 `X-Request-Id` 与日志，**不需要任何数据库变更**，旧库可直接上线。
若后续需要把 `request_id` 独立落表用于链路追踪，按以下规范执行：

```sql
CREATE TABLE IF NOT EXISTS `la_request_trace` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `request_id` varchar(64) NOT NULL DEFAULT '' COMMENT '链路追踪ID',
  `app` varchar(32) NOT NULL DEFAULT '' COMMENT '应用（adminapi/api/index）',
  `uri` varchar(255) NOT NULL DEFAULT '' COMMENT '请求路径',
  `user_type` varchar(16) NOT NULL DEFAULT '' COMMENT 'admin/user/guest',
  `user_id` int(10) unsigned NOT NULL DEFAULT '0',
  `create_time` int(10) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `idx_request_id` (`request_id`),
  KEY `idx_create_time` (`create_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='请求链路追踪';
```

同时：① 追加到 `like.sql` 末尾；② 新建对应迁移脚本；③ 配置定时清理（建议保留 7 天），
避免该表无限增长。

## 5. 回滚

迁移脚本不提供自动回滚。回滚方式是「用上线前的备份还原 + 回退代码」，因此：

- 上线前必须备份；
- 破坏性变更（删列、改类型）必须拆成多个版本分批上线；
- 迁移执行记录写进 `docs/线上部署记录-*.md`，包含脚本名、执行时间、校验结果。
