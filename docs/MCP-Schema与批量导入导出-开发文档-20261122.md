# 铸实 · MCP inputSchema 与批量导入导出 · 开发文档

> 日期：2026-11-22　|　依据：FDL doc-1199（MCP 工具契约）、doc-553/1167/1192（任务/API/质量配置导入导出）
> 纪律：文档先行 → 备份 → 改一验一

## 1 D4 MCP inputSchema
- 新增 `app/Api/InputSchemaGenerator.php`：根据 API 服务的 `getRules()`（PhalApi 契约）生成 JSON Schema：
  - `type` 映射 string/int/float/bool/array/object；
  - `required` 汇总；`min/max/default/desc` 映射为 `minimum/maximum/default/description`；
  - 类文件白名单 `app/Api/{Service}Api.php`，不加载任意类。
- `routes/mcp_server.php` 的 `tools/list` 用生成器替换空 `properties`；无规则接口仍返回空 object（诚实）。
- 判据：`tools/list` 返回的目标工具 schema 含真实 `properties` 与 `required`，且可从 getRules 复算一致。

## 2 D5 批量导入导出
- 新增 `app/Services/ConfigBundleService.php`：
  - `export(array $kinds): array`：导出 tasks（etl_task + etl_step + dq_rule）、apis（api_registry）、clean_rules；规范化排序后算 `hash`。
  - `import(array $bundle, bool $dryRun, string $prefix): array`：逐对象比对现有配置，输出 `added/changed/unchanged` diff；`dry_run=true` 零写入；`prefix` 支持导入副本（新 code = prefix + 原 code）。
  - 幂等：同一 bundle 导入两次，第二次全部 `unchanged`（或副本同名覆盖内容一致）。
- API：`GET /api/fdl/bundle/export?kinds=tasks,apis,clean_rules`、`POST /api/fdl/bundle/import`。
- 判据：导出 bundle → dry-run import diff 全部 unchanged → 实际导入副本 → 二次导出内容 hash 与原 bundle 一致（忽略 code 前缀）。

## 3 边界
- 不导出 secrets / token / IP 白名单中的敏感项之外的凭据；导入不发布接口（status 保持原值，由人确认后发布）。
- 备份 `*.bak-before-bundle-20261122`。
