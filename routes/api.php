<?php
/**
 * 铸实 · RESTful API 分发器（PhalApi 模式借鉴）
 * 依据：docs/RESTful-API数据服务设计方案-20261119.md
 * ⚠ 必须在 auth.php 之前 require（否则被登录拦截重定向）
 *
 * 路由：/api/v1/{Service}/{Action} 与 ?s=App.X.Y
 * 响应：{ret,data,msg} 统一信封
 */

use App\Core\Api\ApiAuth;
use App\Core\Api\ApiResponse;

/* ── D1 数据接收 API（FDL doc-909）：反向入口，端点 token 校验，不走 HMAC ── */
if (preg_match('#^/api/ingest/([A-Za-z0-9_.-]{1,40})$#', (string) $path, $__im)
    && strtoupper((string) ($method ?? 'GET')) === 'POST') {
    require_once __DIR__ . '/../core/Database.php';
    $__pdo = \Database::pdo();
    $__q = $__pdo->prepare('SELECT * FROM ingest_endpoint WHERE code=? AND enabled=1');
    $__q->execute([$__im[1]]);
    $__ep = $__q->fetch(\PDO::FETCH_ASSOC);
    $__ingestOut = function (int $status, array $body): void {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($body, JSON_UNESCAPED_UNICODE);
        exit;
    };
    if (!$__ep) { $__ingestOut(404, ['ok' => false, 'error' => '接收端点不存在或已停用']); }
    $__tok = (string) ($_SERVER['HTTP_X_INGEST_TOKEN'] ?? '');
    if ($__tok === '' || !hash_equals((string) $__ep['token_hash'], hash('sha256', $__tok))) {
        $__ingestOut(401, ['ok' => false, 'error' => 'INVALID_TOKEN']);
    }
    $__raw = (string) file_get_contents('php://input');
    if (strlen($__raw) > 262144) { $__ingestOut(413, ['ok' => false, 'error' => 'PAYLOAD_TOO_LARGE']); }
    $__payload = json_decode($__raw, true);
    if (!is_array($__payload)) { $__ingestOut(400, ['ok' => false, 'error' => 'INVALID_JSON']); }
    $__items = isset($__payload[0]) ? $__payload : [$__payload];
    $__ins = $__pdo->prepare("INSERT INTO ingest_message(endpoint_code,payload_json,status) VALUES(?,?,'pending')");
    $__n = 0;
    foreach ($__items as $__item) {
        if (!is_array($__item)) { continue; }
        $__ins->execute([$__im[1], json_encode($__item, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)]);
        $__n++;
    }
    $__ingestOut(200, ['ok' => true, 'data' => ['accepted' => $__n]]);
}

/* 仅在匹配到 API 路径时处理，其余交给后续路由 */
$__apiMatched = false;
$__service = '';
$__action = '';

if (preg_match('#^/api/v1/([A-Za-z][A-Za-z0-9_]*)/([A-Za-z][A-Za-z0-9_]*)$#', $path, $m)) {
    $__service = $m[1];
    $__action = $m[2];
    $__apiMatched = true;
} elseif (isset($_GET['s']) && preg_match('/^App\.([A-Za-z][A-Za-z0-9_]*)\.([A-Za-z][A-Za-z0-9_]*)$/', $_GET['s'], $m)) {
    $__service = $m[1];
    $__action = $m[2];
    $__apiMatched = true;
}

if ($__apiMatched) {
    require_once __DIR__ . '/../core/ApiAuth.php';
    require_once __DIR__ . '/../core/ApiContract.php';
    require_once __DIR__ . '/../core/ApiResponse.php';
    require_once __DIR__ . '/../app/Api/BaseApi.php';
    require_once __DIR__ . '/../app/Api/ApiAppGuard.php';
    require_once __DIR__ . '/../app/Api/ApiCallLogger.php';

    /* 开关：默认关闭，避免未验证即暴露 */
    if (!ApiAuth::enabled()) {
        ApiResponse::fail(ApiResponse::FORBIDDEN, 'RESTful API 未启用（ZS_API_ENABLE=0）');
    }

    /* 鉴权：读原始 body（签名用） */
    $__body = file_get_contents('php://input');
    if ($__body === false) { $__body = ''; }
    $__ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    [$__ok, $__authErr, $__appRow] = ApiAuth::verify(getallheaders() ?: [], $__body, $__ip);
    if (!$__ok) {
        \App\Api\ApiCallLogger::deny('', (string) ($__appRow['code'] ?? ''), $__ip,
            (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), (string) ($_SERVER['REQUEST_URI'] ?? ''),
            ApiResponse::UNAUTHORIZED, (string) $__authErr);
        ApiResponse::fail(ApiResponse::UNAUTHORIZED, $__authErr);
    }
    $GLOBALS['__zs_api_t0'] = microtime(true);

    /* ── 配置化分发（PhalApi 式：注册表优先，硬编码兜底）──
       依据 docs/PhalApi式接口服务设计方案-20261119.md §4.1：发布接口从写代码变填表。
       安全：service_class 只允许 app/Api/{Service}Api.php 或 App\Api\{Service}Api，防任意类加载。 */
    require_once __DIR__ . '/../core/Database.php';
    require_once __DIR__ . '/../app/Api/ApiRegistry.php';
    $__currentPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    $__registry = new \App\Api\ApiRegistry();
    $__reg = $__registry->findByRoute((string) $__currentPath, $_SERVER['REQUEST_METHOD'] ?? 'GET');

    $__class = null;
    $__method = null;
    if ($__reg) {
        // ── 应用授权闸门（配置即生效；无 api_app 记录时 ApiAuth 返回 null，向后兼容）──
        if (is_array($__appRow)) {
            $__guard = new \App\Api\ApiAppGuard();
            $__deny = $__guard->authorize($__appRow, (string) $__reg['code'], $__ip, (int) ($__reg['rate_limit'] ?? 0));
            if ($__deny !== null) {
                $__code = str_contains($__deny, '超限') ? 429 : ApiResponse::FORBIDDEN;
                \App\Api\ApiCallLogger::deny((string) ($__reg['code'] ?? $__service . '/' . $__action),
                    (string) ($__appRow['code'] ?? ''), $__ip,
                    (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), (string) ($_SERVER['REQUEST_URI'] ?? ''),
                    $__code, (string) $__deny);
                ApiResponse::fail($__code, $__deny);
            }
        }
        // 注册表命中：service_class 必须匹配本服务白名单模式
        $__sc = (string) $__reg['service_class'];
        $__expectFile = dirname(__DIR__) . '/app/Api/' . $__service . 'Api.php';
        if ($__sc === 'app/Api/' . $__service . 'Api.php' || $__sc === 'App\\Api\\' . $__service . 'Api') {
            $__class = '\\App\\Api\\' . $__service . 'Api';
            $__method = (string) ($__reg['action'] ?: $__action);
        } else {
            ApiResponse::fail(ApiResponse::FORBIDDEN, '注册表的 service_class 与当前服务不匹配');
        }
    } else {
        // 兜底白名单（保留首版 Demo + 管理接口）
        $__allowed = ['Demo' => \App\Api\DemoApi::class, 'Config' => \App\Api\ConfigApi::class];
        if (!isset($__allowed[$__service])) {
            ApiResponse::fail(ApiResponse::NOT_FOUND, '服务不存在：' . $__service);
        }
        $__class = $__allowed[$__service];
        $__method = ['echo' => 'echoText'][$__action] ?? $__action;
    }
    if (!is_file(dirname(__DIR__) . '/app/Api/' . $__service . 'Api.php')) {
        ApiResponse::fail(ApiResponse::NOT_FOUND, '服务文件不存在：' . $__service);
    }
    require_once dirname(__DIR__) . '/app/Api/' . $__service . 'Api.php';
    if (!class_exists($__class)) { ApiResponse::fail(ApiResponse::SERVER_ERROR, '类不存在: ' . $__class); }
    $__api = new $__class();
    if (!method_exists($__api, $__method)) {
        ApiResponse::fail(ApiResponse::NOT_FOUND, '接口不存在：' . $__service . '/' . $__method);
    }

    /* 入参：GET 用 query，POST 用 body(JSON) + query 合并 */
    $__input = array_merge($_GET, $_POST);
    if (strpos(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'application/json') !== false && $__body !== '') {
        $__json = json_decode($__body, true);
        if (is_array($__json)) { $__input = array_merge($__input, $__json); }
    }

    $__logId = \App\Api\ApiCallLogger::start(
        (string) ($__reg['code'] ?? $__service . '/' . $__method),
        (string) ($__appRow['code'] ?? ''), $__ip,
        (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), (string) ($_SERVER['REQUEST_URI'] ?? ''),
        $__input, (string) ($__reg['service_class'] ?? '')
    );
    try {
        $__api->$__method($__input);
        \App\Api\ApiCallLogger::finish($__logId, 200, ['ret' => 0, 'msg' => 'ok']);
    } catch (\Throwable $e) {
        \App\Api\ApiCallLogger::finish($__logId, ApiResponse::SERVER_ERROR, ['ret' => ApiResponse::SERVER_ERROR, 'msg' => $e->getMessage()]);
        ApiResponse::fail(ApiResponse::SERVER_ERROR, '服务端错误：' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
    }
    exit;
}
