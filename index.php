<?php
/**
 * 铸实 · 企业工作台（Portal @8080）
 * 登录即桌面：APP 图标网格（按权限）→ 页签系统（iframe 单主屏）→ 顶部工具条（扫码/待办/命令/头像）
 */

error_reporting(E_ALL & ~E_DEPRECATED);
/* 🛡 2026-09-24 掘其用 · 输出缓冲（配合 json_out 的 ob_end_clean）：
   任何 Warning/Notice 先落进缓冲区，json_out 时统一丢弃 ⇒ 一处 Warning 不再污染整个 JSON 响应。 */
if (!ob_get_level()) { ob_start(); }
session_start();

/* 🔒 会话超时闸（掘其用 2026-09-22 · 老路令）：让 sys_config.session_timeout 真生效
   —— 原配置项可改但**三引擎均无实现**（"配置中心在撒谎"）。
   口径：读不到配置⇒默认 24h；0=不限；超时⇒清会话+留痕+重定向（AJAX/API 回 401 JSON）。 */
require_once __DIR__ . '/core/SessionGuard.php';

require_once __DIR__ . '/core/EngineAuth.php';
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Config.php';

/* 🔒 会话超时闸（掘其用 2026-09-22）：让 sys_config.session_timeout 真生效。
   ⚠️ **必须放在 Database/Config 加载之后** —— 本闸内部会调 Config::get()，
      若在 Config 就绪前执行，会触发配置缓存被写成空数组，导致**配置中心整页丢失**（P0 教训）。 */
SessionGuard::enforce();
require_once __DIR__ . '/core/ModelRouter.php';
require_once __DIR__ . '/app/Services/LlmClient.php';
require_once __DIR__ . '/app/Services/DocFetcher.php';
require_once __DIR__ . '/app/Services/IntegrationBrainService.php';
require_once __DIR__ . '/app/Services/TransformService.php';
require_once __DIR__ . '/app/Services/ChangePackageService.php';
require_once __DIR__ . '/app/Services/LineageService.php';
require_once __DIR__ . '/app/Services/SuperviseService.php';
require_once __DIR__ . '/app/Services/ExternalInboxService.php';
require_once __DIR__ . '/app/Services/QueryStudioService.php';

/* ===== 引擎互访地址（2026-12-01 端口归一）====================================
 * 五引擎统一 http:8080 / https:8443，靠 host 区分（10.2.16.0/24）。
 * SSOT = D:/wnmp/config/platforms.ini，经 core/EnginePeers.php 解析。
 * 协议跟随入口：入口 https(443/8443) → 8443；入口 http → 8080（防混合内容）。
 * ⚠️ host 留空 = 引擎未部署，base 为空串；前端/服务端须降级，禁止硬填旧端口。
 * ========================================================================== */
require_once __DIR__ . '/core/EnginePeers.php';
$isHttps      = EnginePeers::isHttps();
$entryHost    = (string) parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? '127.0.0.1'), PHP_URL_HOST);
$entryHost    = $entryHost !== '' ? $entryHost : '127.0.0.1';
$_peerCfg     = EnginePeers::cfg();
$_peerBases   = EnginePeers::peers($isHttps);
$PLATFORMS    = [];
foreach (EnginePeers::KEYS as $pk) {
    $c = $_peerCfg[$pk];
    $PLATFORMS[$pk] = [
        'host' => $c['host'], 'http_port' => $c['http_port'], 'https_port' => $c['https_port'],
        'port' => EnginePeers::port($isHttps), 'proto' => $isHttps ? 'https' : 'http',
        'base' => $_peerBases[$pk],
    ];
}
/* 浏览器地址：host 取各引擎配置（不再复用入口 host），协议跟随入口 */
$ENGINES = [
    'zhiwei' => $_peerBases['zhiwei'],
    'ceyuan' => $_peerBases['ceyuan'],
    /* portal.js 历史键名 plm = 智味（此前 undefined 导致静默回落硬编码 8082） */
    'plm'    => $_peerBases['zhiwei'],
];
/* 服务端内部调用（签名鉴权）：同样走 SSOT + 入口协议，未部署则空串 */
$ENGINE_INTERNAL = ['zhiwei' => $_peerBases['zhiwei'], 'ceyuan' => $_peerBases['ceyuan']];

$DB = null;
function db(): PDO
{
    return Database::pdo();
}

function json_out(array $d): void
{
    /* 🛡 2026-09-24 掘其用：清空缓冲区里已产生的 Warning/Notice，防其污染 JSON 响应体
       （实例：/api/apps 因缺列抛 Warning ⇒ 前端 r.json() 解析失败 ⇒ 桌面 APP 全带不出来） */
    while (ob_get_level() > 0) { @ob_end_clean(); }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($d, JSON_UNESCAPED_UNICODE);
    exit;
}

function e(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

function redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}

function currentUser(): ?array
{
    $u = $_SESSION['portal_user'] ?? null;
    // 兼容：补充多角色列表（session 无 roles 时按单 role 兜底）
    if ($u && empty($u['roles'])) {
        $u['roles'] = [$u['role']];
    }
    return $u;
}

/** 多角色判断：用户任一角色命中即放行；'*' 表示所有人 */
function hasRole(array $u, string $role): bool
{
    return $role === '*' || in_array($role, (array) ($u['roles'] ?? [$u['role'] ?? '']), true);
}
/** 用户是否管理员（任一角色含 admin） */
function isAdmin(array $u): bool
{
    return in_array('admin', (array) ($u['roles'] ?? [$u['role'] ?? '']), true);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = rtrim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');
if ($path === '') {
    $path = '/';
}

/* ==================== RESTful API 与自动文档（2026-11-19 新增 · 必须在 auth 之前） ==================== */
require __DIR__ . '/routes/api.php';
require __DIR__ . '/routes/api_docs.php';
require __DIR__ . '/routes/fdl_console.php';     /* 🧩 GF01 数据开发台（类 FDL 配置 CRUD · 2026-11-20） */
require __DIR__ . '/routes/api_console.php';     /* 🔌 GF02 接口服务台（类 PhalApi 配置 CRUD · 2026-11-20） */
require __DIR__ . '/routes/mcp_server.php';      /* 🤖 MCP 服务端（JSON-RPC 2.0 · 2026-11-20） */
require __DIR__ . '/routes/mcp_console.php';     /* 🤖 GF03 MCP 应用台（配置 CRUD · 2026-11-20） */
require __DIR__ . '/routes/datasource_api.php';  /* 🔗 GF05 数据源管理台 API（/api/datasource/* · 2026-11-23） */
require __DIR__ . '/routes/timed_task_api.php';  /* ⏰ GF06 定时数据开发 API（/api/timed-task/* · 2026-11-23） */

/* ==================== 路由分发（2026-08-10 巨石拆分：32 域 → routes/ 按原顺序 require） ==================== */
require __DIR__ . '/routes/auth.php';
require __DIR__ . '/routes/security.php';
require __DIR__ . '/routes/security_center.php';
require __DIR__ . '/routes/form_designer.php';
require __DIR__ . '/routes/knowledge.php';
require __DIR__ . '/routes/reference.php';
require __DIR__ . '/routes/bills.php';
require __DIR__ . '/routes/node_form.php';
require __DIR__ . '/routes/contracts.php';
require __DIR__ . '/routes/expiry.php';
require __DIR__ . '/routes/users.php';
require __DIR__ . '/routes/engine.php';
require __DIR__ . '/routes/org.php';
require __DIR__ . '/routes/emps.php';
require __DIR__ . '/routes/assistant.php';
require __DIR__ . '/routes/integration.php';
require __DIR__ . '/routes/sandbox.php';
require __DIR__ . '/routes/config.php';
require __DIR__ . '/routes/sql_page.php';
require __DIR__ . '/routes/health.php';
require __DIR__ . '/routes/reportstudio.php';
require __DIR__ . '/routes/lineage.php';
require __DIR__ . '/routes/publish.php';
require __DIR__ . '/routes/reportstudio_page.php';
require __DIR__ . '/routes/models.php';
require __DIR__ . '/routes/agents.php';
require __DIR__ . '/routes/dept_agents.php';   /* 🏢 部门级 Agent 交付面试点（只代理策元 API，不建运行时 · 2026-10-24） */
require __DIR__ . '/routes/evolve.php';
require __DIR__ . '/routes/ai_gateway.php';
require __DIR__ . '/routes/forms.php';
require __DIR__ . '/routes/ontology.php';
require __DIR__ . '/routes/flows.php';
require __DIR__ . '/routes/ask.php';
require __DIR__ . '/routes/backup.php';
require __DIR__ . '/routes/label_check.php';
require __DIR__ . '/routes/label_sync.php';
require __DIR__ . '/routes/nutrition.php';
require __DIR__ . '/routes/vector.php';
require __DIR__ . '/routes/docx.php';
require __DIR__ . '/routes/material_match.php';
require __DIR__ . '/routes/insight.php';
require __DIR__ . '/routes/recipe_calc.php';
require __DIR__ . '/routes/reports.php';
require __DIR__ . '/routes/appframe.php';
require __DIR__ . '/routes/devcenter.php';
require __DIR__ . '/routes/fields.php';
require __DIR__ . '/routes/dicts.php';
require __DIR__ . '/routes/entities.php';
require __DIR__ . '/routes/apps_manage.php';
require __DIR__ . '/routes/features.php';
require __DIR__ . '/routes/shortcut.php';
require __DIR__ . '/routes/out.php';
require __DIR__ . '/routes/sysconfig.php';
require_once __DIR__ . '/routes/dbadmin.php';   /* 🗄 查询分析器（2026-09-23 掘其用） */
require __DIR__ . '/routes/sysconfig_page.php';
require __DIR__ . '/routes/masterdata.php';
require __DIR__ . '/routes/lineage_page.php';
require __DIR__ . '/routes/sandbox_page.php';
require __DIR__ . '/routes/voice.php';
/* 🧬 智能录入 API（平台共享：ceyuan 权威路由文件直接复用——voice-fill/extract/sub-import/lookup，平台基础能力一致性铁律） */
require __DIR__ . '/routes/smart.php';
/* 🗣️ AI 对话助手 API（铸实自有：/api/chat/ask——指令导航+知识库/本体检索解答） */
require __DIR__ . '/routes/chat.php';
require __DIR__ . '/routes/doc.php';
require __DIR__ . '/routes/kb.php';
require __DIR__ . '/routes/desktop.php';
require __DIR__ . '/routes/fdl_console_page.php';   /* 🧩 GF01 数据开发台页面 */
require __DIR__ . '/routes/capability_console_page.php'; /* 🗺️ GF04 能力地图（配置入口总览 · 2026-11-22） */
require __DIR__ . '/routes/datasource_page.php';   /* 🔗 GF05 数据源管理台页面（/datasource-console · 2026-11-23） */
require __DIR__ . '/routes/timed_task_page.php';   /* ⏰ GF06 定时数据开发页面（/timed-task-console · 2026-11-23） */
require __DIR__ . '/routes/api_console_page.php';   /* 🔌 GF02 接口服务台页面 */
require __DIR__ . '/routes/mcp_console_page.php';   /* 🤖 GF03 MCP 应用台页面 */


http_response_code(404);
echo '404';
