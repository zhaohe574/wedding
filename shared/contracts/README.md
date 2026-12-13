# shared/contracts

跨端接口与状态契约的轻量共享目录。

当前策略：

- `core.ts`、`dto.ts` 与 `generated/` 作为 `admin`、`newuniapp`（及必要时的 `pc`）TypeScript 类型的单一参考来源；旧包 `uniapp/` 已冻结。
- `generated/status.ts`：由后端状态枚举同步生成。
- `generated/endpoints.json`：由后端路由/控制器同步生成。

契约生成与校验命令（以根目录 `package.json` 实际脚本为准）：

- 一键生成状态 + 端点契约：`npm run contracts:gen`（等价依次执行 `node scripts/contracts/export-status.mjs` 与 `node scripts/contracts/export-endpoints.mjs`）。
- 一致性校验：`npm run contracts:check`（或单跑 `node scripts/contracts/export-status.mjs --check` / `node scripts/contracts/export-endpoints.mjs --check`）。
- 状态报告与端点审计：`npm run contracts:report`、`npm run endpoints:audit`。
- 跨端契约使用守卫（状态硬编码 `STATUS-001` 与金额 `FORMAT-001`）：`node scripts/check-contract-usage.mjs`。
- 修改状态或金额字段时必须同步契约脚本与回归断言。
- 新增/修改核心接口时，先更新 `docs/contracts/openapi-core.yaml`，再同步 `core.ts` 与 `dto.ts`。
