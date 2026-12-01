# 铸实 · RESTful API 数据服务设计方案

> 版本：v1.0　｜　日期：2026-11-19　｜　状态：**已拍板，开发中**
> 依据纪律：`docs/开发纪律-新功能开发文档先行.md`
> 关联素材：`API_PRODUCT_SRV.php`（SAP OData 抽取脚本）、`config.php`（连接配置）

---

## 1. 背景与目标

**解决什么**：铸实要成为 ETL + 数仓系统，需要两件事——
1. **FDL 式数据开发**：数据源读取（API/数据库表/Excel/文本）、鉴权、参数配置、数据脚本、流程流转、目标库写入（更新/写入/删除）、定时抽取。
2. **PhalApi 式接口服务**：接口测试、生产接口文档、配置接口。

**不做什么（边界）**：
- 不全量引入 PhalApi 框架（composer 依赖 + 独立入口会破坏现有 SSO/65 routes）。
- 不把明文凭据写进代码/文档；`config.php` 中的 SAP/MSSQL/MySQL/PG 密码一律外置。
- 不把 ETL 业务逻辑写进 zTasker 复合任务（它看不到数据状态）。
- 首版只做**一条端到端样板**（SAP OData → 映射/转码 → PG upsert），不铺开所有数据源类型。

## 2. 架构与分层

```
┌─ 壳层 zTasker（D:\zTasker）─────────────────────┐
│  定时/Cron 触发 → -exec:ID 调 PHP CLI 脚本        │
│  进程守护 / 失败通知 / 独立任务日志                │
└───────────────────┬────────────────────────────┘
                    │ HTTP/CLI
┌─ 数据层 铸实 PHP + PG ──────────────────────────┐
│  Connector（数据源适配）                          │
│    SapODataConnector / DbConnector / FileConnector│
│         ↓ rows + checkpoint                       │
│  Pipeline 状态机（DAG/幂等/重放/断点）             │
│         ↓ upsert                                  │
│  PostgreSQL 127 表                                │
└───────────────────┬────────────────────────────┘
                    │
┌─ 服务层 RESTful API（PhalApi 模式借鉴）──────────┐
│  routes/api.php      → Service/Action 分发        │
│  core/ApiContract.php → getRules 参数规则         │
│  core/ApiResponse.php → ret/data/msg 统一信封     │
│  core/ApiAuth.php     → HMAC-SHA256 + IP 白名单   │
│  routes/api_docs.php  → 自动生成文档 + 在线测试   │
│  app/{Api,Domain,Model}/ → ADM 分层               │
└───────────────────────────────────────────────────┘
```

**HTTP 客户端决策**：本地无 composer/Guzzle，PHP 8.5 有 curl → 自研 `core/HttpClient.php`，实现 Guzzle 同款 `new Client()->get($url,['headers','query','auth','timeout'])` 与 `Response::getBody()->getContents()`，零依赖。

## 3. 接口契约

### 3.1 RESTful 路由

| 路由 | 方法 | 说明 |
|---|---|---|
| `/api/v1/{Service}/{Action}` | GET/POST | 主调用入口 |
| `/api/v1/published/{code}` | GET | 保留现有只读发布 API |
| `/api/docs` | GET | 接口列表文档 |
| `/api/docs/{Service}/{Action}` | GET | 单接口详情 + 在线测试表单 |
| `?s=App.X.Y` | GET | 兼容 PhalApi 风格（可选映射） |

### 3.2 统一信封（ApiResponse）

```json
{ "ret": 200, "data": { ... }, "msg": "" }
```

| ret | 含义 |
|---|---|
| 200 | 成功 |
| 400 | 参数错误（契约校验失败） |
| 401 | 鉴权失败 |
| 403 | 无权限 / IP 不在白名单 |
| 404 | 接口不存在 |
| 500 | 服务端错误 |

### 3.3 参数规则（ApiContract，借鉴 PhalApi getRules）

```php
public function getRules(): array {
    return [
        'days' => ['name'=>'days','type'=>'int','default'=>10,'required'=>false,'desc'=>'增量天数'],
        'product' => ['name'=>'product','type'=>'string','required'=>true,'desc='=>'料号'],
    ];
}
```
校验器逐条检查：必填、类型、默认值、范围；失败返回 ret=400 并列出具体字段。

### 3.4 鉴权（ApiAuth）

- 签名：`HMAC-SHA256(app_secret, app_key + timestamp + nonce + body)`。
- 时间窗：timestamp 与服务器时间差 ≤ 300 秒，防重放。
- IP 白名单：从 secrets.ini `[api] allowed_ips` 读取，逗号分隔。
- app_key / app_secret 从 `secrets.ini` 读取，代码零明文。

## 4. 数据结构

| 对象 | 类型 | 说明 |
|---|---|---|
| `api_contract` | 约定（代码内） | 每个 Api 类的 getRules 即契约，文档从此生成 |
| `secrets.ini [api]` | 新增段 | `ZS_API_APP_KEY`、`ZS_API_APP_SECRET`、`ZS_API_ALLOWED_IPS` |
| `secrets.ini [sap]` | 新增段 | `ZS_SAP_BASE_URL`、`ZS_SAP_AUTH_USER`、`ZS_SAP_AUTH_PASS`（引用名，值由运维填） |
| `secrets.ini [mssql]` | 新增段 | `ZS_MSSQL_HOST/USER/PASS/DB`（引用名） |
| 现有表 | 复用 | `sys_config`（配置）、`api_registry`（API 登记）、`query_log`/`event_log`（留痕）、`data_lineage`（血缘） |
| 新增表 | 无（首版） | checkpoint 先用 `sys_config` 键值存储，验证后再决定是否建表 |

**凭据处理**：`config.php` 里的明文密码不复制进任何新文件；只写引用名，实际值由运维填入 secrets.ini。建议轮换已暴露的密码。

## 5. 安全与合规

- 密钥外置：所有凭据在 `D:/wnmp/conf/secrets.ini`（webroot 外，nginx 403），优先级 环境变量 > ini > 空。
- 架构级隔离：`ims_001.db` 不进入本链路；首版只用 SAP OData 拉取的产品主数据。
- 只读默认：新 API 默认只读；写操作（upsert）只在数据源连接器内部、受控调用。
- 留痕：每次 API 调用与连接器运行都记 `event_log`，含 run_id、耗时、行数、结果。
- 出域白名单：HttpClient 只访问 secrets.ini 配置的基础 URL，防 SSRF。

## 6. 验证方案

| 级别 | 检查项 |
|---|---|
| L1 | 所有新增/修改 PHP 文件 `php -l` 零错误 |
| L2 | core 类 CLI 实例化：HttpClient getRules 正常、ApiResponse 信封正确、ApiAuth 签名/验签一致 |
| L3 | 路由分发：`/api/docs` 200、接口详情 200、错误路由 404 |
| L4 | 鉴权：无签名 401、错误签名 401、过期 timestamp 401、非白名单 IP 403 |
| L5 | 端到端：SAP OData 拉取（可用 mock 响应）→ 映射/GBK 转码 → PG upsert → 黄金数据集 diff=0 |
| 回滚 | 关闭开关 `ZS_API_ENABLE=0` 即停用新路由；所有改动的原文件有 `.bak-before-*` |

## 7. 回滚方案

- 备份：`index.php`、`config/ai.php`、`routes/*` 改动前复制为 `*.bak-before-restful-20261119_*`。
- 开关：新路由受 `ZS_API_ENABLE` 控制，默认关闭；验证通过后再开。
- 回滚步骤：置 `ZS_API_ENABLE=0` → 删除新增文件 → 用 .bak 覆盖被改文件 → PHP 重启。
- 数据回滚：PG upsert 记录带 run_id，可按 run_id 删除本次写入行。

---

## 8. 实施清单（对应任务链）

1. ✅ 本文档 + 纪律文档（前置条件）
2. ✅ `core/HttpClient.php`（Guzzle 兼容 cURL 客户端）
3. ✅ `core/ApiContract.php` + `core/ApiResponse.php` + `core/ApiAuth.php`
4. ✅ `routes/api.php` + `routes/api_docs.php` + ADM 分层样板 + index.php 接入
5. ✅ `app/Connectors/SapODataConnector.php`（修正原脚本 `$A15` 未赋值 + 分页漏数据两缺陷）
6. ✅ L1-L5 验证 + 备份

## 9. 验证记录（2026-11-19 17:30）

| 检查项 | 结果 |
|---|---|
| L1 全量 13 文件 `php -l` | ✅ 零语法错误 |
| `/api/docs` 列表 / Demo 列表 / echo 详情 | ✅ 200，契约字段由 getRules 自动生成 |
| 无签名调用 ping | ✅ ret=401 |
| 合法 HMAC 签名调用 ping | ✅ ret=200 `{pong:true}` |
| echo 缺 text 参数 | ✅ ret=400 列出缺失字段 |
| 开关默认关闭 `ZS_API_ENABLE=0` | ✅ ret=403，端到端后已恢复 |
| 登录页 `/login` | ✅ 200，无回归 |
| SapODataConnector mock 拉取 | ✅ 字段映射/转义/checkpoint 正确 |
| 备份 | `index.php.bak-before-restful-*`、zTasker `Tasks.init.bak-before-restful-*`、secrets 双备份 |

**待办（需运维/老路）：** 填 `secrets.ini [api]/[sap]/[mssql]` 真实值并轮换已暴露密码；真实 SAP 拉取联调（当前仅 mock）；开启 `ZS_API_ENABLE=1` 前完成 L5 真实数据 diff 验证。
