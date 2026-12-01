# FDL 与 PhalApi 管理台 APP · 开发文档（2026-11-20）

状态：✅ 已实施（老路 11:32 拍板「带配置 CRUD 的管理台」；11:xx 冒烟 20/20 PASS + 原 6 判据/rawdata 8 判据回归 ALL PASS）

## 1 背景

11:21 盘点是实测结论：类 FDL 与类 PhalApi 的**后端发动机已造好大半，但工作台入口和前端管理页基本为零**。

| 线 | 后端 | 前端 | 数据/开关 | 进桌面 |
|---|---|---|---|---|
| 类 FDL | ✅ 6 表 + 5 连接器 + PipelineRunner + CLI | ❌ 0 页面 | ⚠️ `data_source`/`etl_task`/`dq_rule` 均 0 行 | ❌ |
| 类 PhalApi | ✅ 分发器/鉴权/文档+测试台 | 🟡 有 `/api/docs`，无发布管理页 | ⚠️ `api_registry` 0 行、`ZS_API_ENABLE=0` | ❌ |

目标：在工作台新增**两个带配置 CRUD 的管理台 APP**：
- **GF01 数据开发台**（类 FDL）：数据源注册、ETL 任务/DAG 配置、质量规则、运行监控，全部可增删改查。
- **GF02 接口服务台**（类 PhalApi）：接口注册 CRUD（配置化发布）、状态流转、跳转已有在线文档/测试台。

原则：**复用现有执行层**（`EtlRepository`/`PipelineRunner`/`ApiRegistry`/`ApiContract`），本轮只补 Web 壳 + CRUD 方法 + APP 注册，**不改执行逻辑、不开 API 总开关**。

## 2 架构

```
工作台首页(index.php) ──portal_apps 磁贴──> /fdl-console、/api-console
       │
       ├─ GF01 /fdl-console  ──> routes/fdl_console_page.php (页面)
       │                       routes/fdl_console.php     (/api/fdl/* CRUD)
       │                            └─> app/Etl/EtlRepository (复用+补 CRUD)
       │
       └─ GF02 /api-console  ──> routes/api_console_page.php (页面)
                               routes/api_console.php     (/api/api-console/* CRUD)
                                    └─> app/Api/ApiRegistry (复用)
                                    └─> /api/docs (已有测试台，跳转)
```

**APP 注册（两套表必须同步，否则磁贴点不开）**

| 表 | 作用 | 本轮写入 |
|---|---|---|
| `portal_apps` | 首页磁贴（`routes/users.php:384` 按 roles 过滤） | 2 行：GF01/GF02，url=`/fdl-console`、`/api-console`，roles=`admin`，category=数据/工具 |
| `app_defs` | 页签式 APP 定义（`appframe.php?code=`） | 2 行，url 直跳型（url 非空即跳转，见 appframe.php:23） |
| `app_grants` | 授权（`admin` 全可见，先建最小授权行） | 2 行 scope=`global`,target=`*`,mode=`allow` |

APP 编码：`appCodeValid()` 规则为「域首字母∈{Y,X,G,K,C,Z,F,R,B,T} + 字母 + 2 数字」。GF01/GF02 合规（G 域 + F + 序号）。

## 3 契约

### 3.1 FDL 管理接口（`routes/fdl_console.php`，路径前缀 `/api/fdl/`）

| 方法 | 路径 | 动作 | 复用/新增 |
|---|---|---|---|
| GET | `/api/fdl/sources` | 数据源列表 | `EtlRepository::listSources()` |
| POST | `/api/fdl/source/save` | 新增/改数据源 | `saveSource()` |
| POST | `/api/fdl/source/delete` | 删数据源（有任务引用则拒） | 🆕 `deleteSource()` |
| POST | `/api/fdl/source/test` | 连接测试 | 🆕 走连接器 `test()`，写 `markSourceTest()` |
| GET | `/api/fdl/tasks` | 任务列表 | `listTasks()` |
| GET | `/api/fdl/task/{code}` | 任务详情（含 steps + dq） | `getTask()`+`getSteps()`+🆕`getRules()` |
| POST | `/api/fdl/task/save` | 新增/改任务+DAG 步骤 | `saveTask()`（已支持整组替换+version++） |
| POST | `/api/fdl/task/delete` | 删任务（级联 steps/runs/checkpoints/dq） | 🆕 `deleteTask()` |
| POST | `/api/fdl/task/toggle` | 上下线（draft↔active） | 🆕 `setTaskStatus()` |
| POST | `/api/fdl/task/run` | 手工触发一次（同步跑，页面展示结果） | 🆕 调 `PipelineRunner::run()`，不改执行层 |
| GET | `/api/fdl/runs?task_code=` | 运行实例列表 | `listRuns()` |
| GET | `/api/fdl/dq/{taskCode}` | 质量规则列表 | `getRules()` |
| POST | `/api/fdl/dq/save` / `delete` | 质量规则 CRUD | 🆕 `saveRule()`/`deleteRule()` |

DAG 配置在任务保存页以一个 JSON 文本域编辑 `steps`（`seq/type/name/config/depends_on/enabled`），保存时前端组装数组提交；服务端只校验结构 + 引用数据源存在，不解释 config 内容（执行层原样消费）。

### 3.2 PhalApi 管理接口（`routes/api_console.php`，路径前缀 `/api/api-console/`）

| 方法 | 路径 | 动作 | 复用/新增 |
|---|---|---|---|
| GET | `/api/api-console/list` | 接口注册列表（含全部 status） | `ApiRegistry::list()` |
| GET | `/api/api-console/get?code=` | 单条详情 | `ApiRegistry::get()` |
| POST | `/api/api-console/save` | 新增/改接口配置 | `ApiRegistry::save()`（已校验 path/class/action） |
| POST | `/api/api-console/status` | 状态流转 draft/active/disabled | `setStatus()` |
| POST | `/api/api-console/delete` | 删接口配置（软：置 disabled 或物理删，见下） | 🆕 `delete()` |

**status 口径统一**：`engine.php:126-127` 旧代码写 `status='published'`，而分发器 `findByRoute()` 只认 `active`（ApiRegistry.php:39）→ 本轮把 `engine.php` 的写入值改为 `active`，与注册表/文档页一致。这是**唯一改动的既有生产逻辑**，改前备份、改后验证。

### 3.3 统一约定

- 两个路由文件都遵循现有模式：`if ($path !== '...') { /* 放行 */ } else { ... }`，放进 index.php 的 require 列表。
- 响应统一 `json_out(['ok'=>bool,'data'=>...,'error'=>...])`；写操作要求 `currentUser()` 且 role=admin（对齐 apps_manage.php）。
- 页面文件为 GET 独立 HTML（参照 `routes/lineage_page.php`），引用 `/assets/toast.js`，内联 CSS 保持轻量。

## 4 数据

- **不改表结构**：本轮所有 CRUD 复用现有 8 张表（data_source/etl_task/etl_step/etl_run/etl_checkpoint/dq_rule/api_registry + portal_apps/app_defs/app_grants）。
- `dq_rule` 现有列：`task_id,step_id,field,rule_type,threshold,severity,enabled,note,created_at`——CRUD 按此结构写，不扩列。
- `api_registry` status 枚举：**draft / active / disabled**（ApiRegistry::save 已校验）；旧 `published` 值本轮统一为 `active`。
- APP 注册 2+2+2 行（磁贴/app_defs/grants），`sort` 取现有最大值之后，不覆盖既有排序。
- 事务：`saveTask()` 已是事务+steps 整组替换；`deleteTask()` 新增时必须级联删 4 张子表且在同一事务。

## 5 安全

1. 所有写接口 admin-only（`currentUser()` role 校验），非 admin 返回 `DENY`。
2. 全部 SQL 参数化；`task_code`/`app code`/`path` 走白名单正则（复用 `appCodeValid` + `ApiRegistry::save` 内校验）。
3. `task/run` 只跑已存在的任务码，不接受任意 SQL/脚本注入；config 内容执行层已有白名单正则防护（不改）。
4. **API 总开关保持 `ZS_API_ENABLE=0`**：管理台只配置接口，不启用对外服务；要联调由老路单独拍板开。
5. 数据源 `config_ref` 只存 secrets.ini 键名，页面不回显任何口令（沿用凭据外置纪律）。
6. 改生产代码先备份：`Database.php` 不改；`engine.php`、`routes/api_docs.php`（若动）、index.php 改前 `.bak-before-console-20261120`。

## 6 验证

1. **L1**：所有新增/修改 PHP 文件 `php -l` 零错。
2. **页面 200**：`/fdl-console`、`/api-console` GET 200（admin 会话）。
3. **CRUD 往返**：
   - FDL：建数据源 → 建任务(含 2 steps+dq) → 读详情一致 → 改 → 版本号+1 → 删 → 子表归零。
   - PhalApi：建 draft 接口 → status=active → `findByRoute()` 命中 → 改 disabled → 不命中 → 删。
   - APP 三表：GF01/GF02 在 portal_apps/app_defs/app_grants 各有 1 行且 url 一致。
4. **口径回归**：`engine.php` 写入 status 已为 `active`；`/api/docs` 仍能列出服务；API 开关仍为 0（未授权请求 403 不变）。
5. **无回归**：原 6 判据 + rawdata 8 判据复跑 ALL PASS；清理所有验证数据（任务/接口/APP 注册若用测试码则删）。

### 实施验证记录（2026-11-20）
- **新增文件**：`routes/fdl_console.php`（FDL CRUD API）、`routes/fdl_console_page.php`（数据开发台页）、`routes/api_console.php`（接口 CRUD API）、`routes/api_console_page.php`（接口服务台页）；webroot 外 `conf/console_apps_register.php`（APP 三表注册）、`conf/console_smoke.php` + `conf/console_page_probe.php`（冒烟）。
- **补齐的仓储方法**：`EtlRepository` 加 `deleteSource`（有任务引用拒绝）/`setTaskStatus`/`deleteTask`（级联 4 子表事务）/`saveRule`/`deleteRule`；`ApiRegistry` 加 `delete()`。执行层 `PipelineRunner`/`ConnectorFactory` 零改动。
- **既有逻辑唯一改动**：`routes/engine.php:127` 的 `status='published'`→`'active'`（与分发器 `findByRoute` 口径统一，改前已备份 `.bak-before-console-20261120`）。
- **路由接入**：`index.php` require 列表加 4 行（2 API 在 auth 前、2 页面在末尾）。
- **APP 注册**：GF01/GF02 各写 portal_apps + app_defs + app_grants，url `/fdl-console`、`/api-console`，sort 99/100，roles=admin；回读三表一致。
- **验证（20/20 PASS）**：页面 200（1.3万B/6千B）、数据源/任务(2 steps)/质量规则 CRUD 往返、version++、有引用拒删源、setStatus、API save(active)→findByRoute 命中→disable 不命中→delete、任务级联删、APP 三表一致、API 开关仍为 0；数据残留清零（smoke_* 均 0）。
- **回归**：原 6 判据 ALL PASS、rawdata 8 判据 ALL_PASS=true；9 文件 L1 零错。
- **踩坑**：冒烟脚本直接 require 页面 route 被其末尾 `exit` 截断，改为子进程探测（`console_page_probe.php`）后全流程跑通。

## 7 回滚

- 备份：`routes/engine.php.bak-before-console-20261120`、`index.php.bak-before-console-20261120`（新增文件删除即可）。
- 数据回滚：`DELETE FROM portal_apps WHERE code IN ('GF01','GF02')`；同理 app_defs/app_grants；验证任务/接口按 code 删。
- 执行层零改动，回滚不涉及 PipelineRunner/EtlRepository 核心逻辑。
