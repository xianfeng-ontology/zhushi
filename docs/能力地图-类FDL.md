# 铸实 · 类 FDL 能力地图（成熟度分级）

> 版本：2026-11-22　|　依据：FDL 官方帮助文档原文 `doc-view-*`（一手）+ 本地逐文件审计
> 配套：`docs/类FDL能力建设-顶尖专家标准重构任务书-20261122.md`、`shell/verify_fdl_gap.php`
> 用途：**唯一能力真源**。所有「我们有没有某能力」以此表为准，不靠记忆、不靠 APP 磁贴。

## 1 成熟度分级定义（L0–L5）

| 级 | 含义 | 判据门槛 |
|---|---|---|
| L0 | 缺失 | 无任何代码/表痕迹 |
| L1 | 手工 | 有字段/表，但需人工操作，无自动化 |
| L2 | 可配置 | 有 CRUD + 配置存储，无编排 |
| L3 | 可编排 | 进入 DAG/状态机，自动执行 |
| L4 | 可观测 | 有指标/判据/告警，可证伪 |
| L5 | 自治 | 自愈、回滚、补数、优化闭环 |

## 2 能力地图（FDL 原子能力 × 铸实现状）

> 证据路径相对 `D:\wnmp\www\zhushi\`。等级为**当前实测**，非目标。

### 2.1 接得上（数据采集）

| # | 原子能力 | FDL 依据 | 等级 | 证据 / 缺口 |
|---|---|---|---|---|
| 1.1 | 7 类数据源注册 + 连接测试 | doc-39 | L3 | `app/Connectors/DataSourceTypes.php`、`conf/datasource_types_verify.php` 15/15 |
| 1.2 | pgsql/sqlite/mysql/mssql 真实联调 | doc-39 | L4 | `app/Connectors/DbSourceConnector.php`；判据含真实样本 |
| 1.3 | OData v2/v4 分页 + 双凭据组 | doc-746 | L3 | `app/Connectors/OdataConnector.php`、`SapODataConnector.php` |
| 1.4 | 增量 / 全量同步 | doc-121/746 | L3 | `PipelineRunner::doExtract()` since_column + upsert |
| 1.5 | **比对更新** + 数据比对算子 | doc-456 | **L3** | `app/Etl/DiffSyncService.php` 三类变更 + `diff_sync` 步骤；二次 diff 全空，`diff_sync_verify.php` 5/5 |
| 1.6 | **CDC / LogMiner / Binlog** | doc-2/555 | **L0** | 环境实测无 Kafka/Flink/binlog/容器（`docs/CDC边界核查-20261122.md`）；维持 gap 不假实现 |
| 1.7 | 分区表读写 / 存储过程调用 | doc-602/597 | L0 | 无 |

### 2.2 算得快（数据开发-定时任务）

| # | 原子能力 | FDL 依据 | 等级 | 证据 / 缺口 |
|---|---|---|---|---|
| 2.1 | 画布式开发（步骤流 + 数据流） | doc-746 | **L3** | `assets/dag-designer.js` 15 类节点 + 4 分组拖拽面板 + 底部多页签结构化配置；连线参与条件分支过滤（V11 实测） |
| 2.2 | DAG 拓扑排序 + 环检测 | doc-746 | L3 | `PipelineRunner::topoSort()`（412–437） |
| 2.3 | 算子库（上下合并/关联/JSON/XML/Spark SQL） | doc-10/746 | L1 | 节点扩至 15 类（含参数赋值/调用任务/通知/循环/比对），但转换算子仍无关联/合并/JSON/XML，维持 L1 |
| 2.4 | **调度器（cron 消费者）** | doc-619 | **L3** | `app/Scheduler/Scheduler.php` + `shell/scheduler_tick.php`；端到端 cron 自动拉起成功（2026-11-22 B1）。仍无常驻守护（靠外部心跳） |
| 2.5 | 时间/事件/触发三策略调度 | doc-619/746 | L2 | cron 已生效；`trigger_type` 支持 manual/api/event；事件源（Webhook）未接 |
| 2.6 | 任务优先级 / 日志级别 | doc-622 | **L3** | `etl_task.priority/log_level/retry_delay_sec/max_parallel`；派发按优先级降序 |
| 2.7 | 超时中断 / 失败自动重跑 / 脏数据容忍 | doc-620 | **L3** | 协作式超时+kill 检查 + `retryInstance()` 实际重跑 + `etl_retry_log`；专项 5/5 |
| 2.8 | **补数（指定范围重试）** | doc-623 | **L3** | `etl_backfill` + 时间窗过滤 + upsert 幂等，同窗口 hash 不变 |
| 2.9 | **开发/生产双态隔离 + 发布** | doc-678 | **L3** | `etl_task_draft` + `publishDraft()` 事务提升 + `etl_publish_log`；草稿隔离实测 |
| 2.10 | 事务控制（全成或全败） | doc-618 | L3 | `PipelineRunner` begin/commit/rollback |
| 2.11 | DDL 变化检测与通知 | doc-644 | **L3** | `OpsMetricsService::captureDdl()` 快照比对 + `ddl_change_event` + AlertPusher |
| 2.12 | 回收站 | doc-720 | **L3** | `recycle_bin` 软删/30 天内还原，任务+步骤+规则逐字段一致 |
| 2.13 | 参数赋值 + 任务参数 + `${任务.节点.字段}` | FDL 实机 doc | **L3** | `ParamResolver` + `etl_task_param` + `param_assignment`；重名裁决/内置变量/开发期默认值，SQL 走占位符绑定（V2/V3/V4E） |
| 2.14 | 节点级事件跟踪日志 | FDL 实机 doc | **L3** | `etl_task_event` 阶段/类型/级别过滤 + 版本水印 + 脏数据事件与 `dq_issue` 互查（V5/V6） |
| 2.15 | 版本管理 / 发布内容比对 / 回滚 | FDL 实机 doc | **L3** | `etl_publish_log.payload_json` 快照 + 结构化节点/连线/参数 diff + 一键回滚 + 保留策略（V8/V9） |
| 2.16 | 流程控制组件（调用任务/条件分支/循环/通知） | FDL 实机 doc | **L3** | dev/prod 双态调用 + 13 运算符分支随边回收 + 循环超限报错 + 通知渠道复用 AlertPusher（V10/V11/V12） |
| 2.17 | 数据同步高级配置（脏数据阈值/限流/DDL 探测） | FDL 实机 doc | **L2** | 限流按行数上限简化实现、脏阈值真实阻断、源结构事件；非令牌桶速率控制（V13，边界已标注） |

### 2.3 可相信（数据管理 / 数据质量 / 血缘）

| # | 原子能力 | FDL 依据 | 等级 | 证据 / 缺口 |
|---|---|---|---|---|
| 3.1 | 质量规则 CRUD（7 类型） | doc-832 | L2 | `dq_rule` + `EtlRepository::saveRule()`；实际仅 3 类生效 |
| 3.2 | 质量执行 + error 阻断 | doc-832 | L2 | `PipelineRunner::doDq()`；warn 不落库 |
| 3.3 | **强弱规则** | doc-832 | L3 | `dq_rule.strength`(strong/weak) + `PipelineRunner::doDq()` 强阻断弱跟踪；专项 V1-V4 |
| 3.4 | **问题清单 / 对象清单 / 质量报告** | doc-1084/1189 | L3 | `dq_issue` + CRUD；`DqReportService::build()` 只读聚合（六维/严重度/状态/任务排行/对象清单/关闭率），GET `dq/report`；专项 5/5，J4PASS+J21PASS（盲测驱动补齐） |
| 3.5 | 质量任务被定时任务调用并阻断下游 | doc-978 | L3 | `dq_gate_task` 门禁 + `Scheduler` 派发前检查，强规则 open 问题拒派发；专项 V1-V3 |
| 3.6 | 质量六性（完整/一致/准确/有效/唯一/及时） | doc-2 | L3 | `doDq()` 七类判定(含 timely 基准时间/accuracy 容差/consistency 参照字段)，J5 PASS |
| 3.7 | 字段级血缘（运行时写入） | doc-733 | L2 | `PipelineRunner::doLoad()` 按 field_map 写 `data_lineage` |
| 3.8 | **发布时 SQL 解析血缘 / 旁系 / 重置** | doc-733 | L3 | `app/Etl/LineageParser.php` parseSql/publish/reset；旁系+禁用节点不解析+重置幂等，J7 PASS |
| 3.9 | 库表管理（表结构级） | doc-663 | **L3** | `table_catalog_snapshot` 采集 public 系统目录，加列后 refresh 逐列一致 |
| 3.10 | 全局清洗规则 + 值替换算子 | doc-846 | **L3** | `clean_rule` 6 算子 + `clean` 步骤，多表可复现 |

### 2.4 广消费（数据服务 / MCP）

| # | 原子能力 | FDL 依据 | 等级 | 证据 / 缺口 |
|---|---|---|---|---|
| 4.1 | API 注册/发布/文档/在线测试 | doc-975 | L3 | `app/Api/ApiRegistry.php`、`routes/api_docs.php` |
| 4.2 | 应用绑定 + 授权有效期 + IP 黑白名单 | doc-975/247 | L3 | `ApiAppGuard::authorize()` |
| 4.3 | 流控（分钟桶）+ 429 | doc-951 | L3 | `api_rate_hit`；单机非集群 |
| 4.4 | MCP 应用 + token + Tool 白名单 | doc-1199 | L3 | `app/Api/ApiMcpApp.php`、`routes/mcp_server.php` 12/12 |
| 4.5 | MCP Tool inputSchema 真实契约 | doc-1199 | **L3** | `InputSchemaGenerator` 从 getRules 生成 required/min/max，无规则接口诚实返空 |
| 4.6 | **数据接收 API（反向入口）** | doc-909/975 | **L3** | `POST /api/ingest/{code}` token 校验 + `ingest_message` + `ingest` 连接器，HTTP 401/200 实测 |
| 4.7 | 调用详情（请求/返回/SQL） | doc-1090 | **L3** | `api_call_log` + `ApiCallLogger` 接入鉴权拒绝/429/成功路径 |
| 4.8 | API/任务 批量导入导出 | doc-1167/553 | **L3** | `ConfigBundleService` 导出/导入 diff + 前缀副本幂等，凭据不导出 |

### 2.5 可运维（运维中心 / 管理）

| # | 原子能力 | FDL 依据 | 等级 | 证据 / 缺口 |
|---|---|---|---|---|
| 5.1 | 运行记录（状态/耗时/触发方式） | doc-623 | **L3** | `etl_run` + `loadRuns()` + 管理台「节点事件日志」视图（类型/级别/run_id 过滤 + 问题详情跳转） |
| 5.2 | **运维概览指标**（失败率/耗时/甘特/脏数据排行） | doc-893 | **L3** | `OpsMetricsService::overview()` 从 etl_run/dq_issue 重算，失败率 40% 实测 |
| 5.3 | 控制面 OpenAPI（拉起/查状态/终止） | doc-535 | L3 | `/api/fdl/instance/start|status|kill` + `instance/start` 拉起（B1，J10 PASS） |
| 5.4 | 实例状态机（含 retrying/killed） | doc-623 | L3 | `app/Scheduler/InstanceState.php` 迁移守卫，非法迁移被拒（J9 PASS） |
| 5.5 | 并发控制 + 负载分配 | doc-627 | **L3** | `etl_concurrency` 全局/任务双闸 + `concurrencyStatus()`，达上限拒派发 |
| 5.6 | 结果通知多渠道 | doc-621 | **L3** | `AlertPusher` 三渠道 + `task_alert_log` 失败通知节流（同实例一次） |
| 5.7 | SLO / 错误预算 / 数据新鲜度 | 标准方法 | **L3** | `slo_config` + `sloStatus()` 成功率/预算/新鲜度可复现 |
| 5.8 | 功能点注册制 + 数据连接三级权限 | doc-212/176 | **L3** | `FeatureGate` 注册制 + 次级管理员 scope + use/manage/grant 边界实测 |
| 5.9 | DevOps 变更包在 PG 上可用 | 本地审计 | L3 | `ChangePackageService` 双分支：zhushi 走 schema 沙箱+事务快照(promotePg)，zhiwei/ceyuan 保留 SQLite；端到端 6/6（含失败回滚），J11 PASS |

## 3 统计摘要

| 维度 | 原子项 | L0 | L1 | L2 | L3 | L4 |
|---|---|---|---|---|---|---|
| 接得上 | 7 | 2 | 0 | 0 | 4 | 1 |
| 算得快 | 17 | 0 | 1 | 2 | 14 | 0 |
| 可相信 | 10 | 0 | 0 | 3 | 7 | 0 |
| 广消费 | 8 | 0 | 0 | 0 | 8 | 0 |
| 可运维 | 9 | 0 | 0 | 0 | 9 | 0 |
| **合计** | **51** | **2** | **1** | **5** | **42** | **1** |

✅ **FDL 定时开发模式仿制收口（2026-11-22 下午）**：L3 由 36→42，新增 2.13 参数体系、2.14 节点事件日志、2.15 版本比对回滚、2.16 流程控制组件；2.1 画布升 L3、5.1 运行记录升 L3；2.17 数据同步高级按 L2 标注（限流为行数上限简化实现）。专项 `conf/fdl_devmode_verify.php` **14/14 PASS**，金标准 21/21、13 项专项全绿。规格与边界见 `docs/FDL定时任务开发模式仿制-开发文档-20261122.md`。

✅ **全阶段收口：L0 由 14→2，L3 由 19→36**。本轮点亮：比对更新(1.5)、优先级/日志(2.6)、容错重跑(2.7)、补数(2.8)、双态发布(2.9)、DDL(2.11)、回收站(2.12)、库表字典(3.9)、全局清洗(3.10)、MCP schema(4.5)、接收 API(4.6)、调用详情(4.7)、批量导入导出(4.8)、运维指标(5.2)、并发(5.5)、通知(5.6)、SLO(5.7)、功能点权限(5.8) 共 18 项；金标准库扩至 **21/21 PASS**（J13–J21），12 项新专项 + 5 项历史专项全绿，全项目 268 个 PHP 文件零语法错。

✅ **第三方盲测已执行（2026-11-22）**：2 轮独立 agent、FDL 官方原文 + 真实行为证据、等级差全 ≤1（稳定）。盲测发现 3.4「质量报告」实现不全 → 补齐 `DqReportService` 聚合视图（J21 PASS，5/5）；Q5 MCP 差级核实为材料遗漏 mcp_app（非能力缺陷，等级不改）。详见 `docs/第三方盲测执行报告-20261122.md`。

⚠️ 剩余 2 项 L0：CDC/LogMiner(1.6) 经环境实测确认无 Kafka/Flink/binlog/容器，维持 gap 不假实现（`docs/CDC边界核查-20261122.md`）；分区表读写/存储过程(1.7) 未做。1 项 L1：算子库(2.3) 仍缺关联/合并/JSON/XML 等算子。

## 4 维护规则

1. 每项能力变更必须同步更新本表等级 + 证据路径。
2. 升级等级必须有 `shell/verify_fdl_gap.php` 对应判据 PASS，不允许口头升级。
3. L0 → L1 需开发文档先行；L3 → L4 需客观判据（幂等/对账/盲测）。
4. 本表是重构任务 A1 交付物；后续 Phase B/C/D/E 逐项回填。

## 5 工作台入口（GF04 能力地图 APP）

`GF04 能力地图`（`/capability-console`，工作台数据域磁贴）**直接解析本文件的 51 项表格**作为清单来源，不复制第二份能力描述；入口映射维护在 `config/feature_entries.php`，统计数字实时只读查库。

- 点击能力卡片 → 工作台页签直达 GF01（数据源 / 任务与发布 / 画布与参数 / 质量规则 / 运行与实例）、GF02 接口服务台、GF03 MCP 应用台。
- L0 项（1.6 CDC、1.7 分区表/存储过程）无配置入口，页面明确标注「环境未具备 / 规划中」。
- 本表新增或改编号时，必须同步补齐 `config/feature_entries.php` 映射；`conf/capability_console_verify.php` C3 判据会拦截未覆盖项。
- 实施细节见 `docs/能力地图APP-开发文档-20261122.md`。

## 6 实机实例驱动补强（料品中文_01）

FDL 实机任务「料品中文_01」逐节点/逐连线取证后，新增 5 项语义能力（不新增能力编号，归入现有项）：

| 归入编号 | 补强项 | 证据 |
|---|---|---|
| 2.1 / 2.2 | SQL脚本节点真实执行（白名单 DML、参数绑定、事务、allow_write） | `app/Etl/SqlScriptExecutor.php`、G1 |
| 2.1 / 2.5 | 连线 `lineCondition`（ON_SUCCESS/ON_FAILURE/ALWAYS）与失败路由 | `PipelineRunner::shouldSkip()`、G2 |
| 2.1 / 2.2 | FOREACH 参数循环 + 嵌套 body 步骤复用主派发 | `PipelineRunner::doForeach()`、G3 |
| 2.7 | 参数级条件路由（`conditionString`，不 eval） | `PipelineRunner::evalConditionString()`、G4 |
| 2.15 | writer 兼容 FDL 复合主键/字段映射/前后置 SQL/DDL 通知 | `PipelineRunner::doLoad()`、G5 |

取证与改造详见 `docs/FDL料品中文01实例-配置梳理与框架优化-20261122.md`；判据 `conf/fdl_instance_verify.php` 6/6。
