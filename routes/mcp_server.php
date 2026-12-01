<?php
/* ═══════════════════════════════════════════════════════════
   GF03 · MCP 服务端（JSON-RPC 2.0 over HTTP）
   依据：docs/MCP应用与API授权流控开发文档-20261120.md §3.3
   路由：POST /mcp
   鉴权：Authorization: Bearer <mcp_token>（token 只存 SHA256，明文不入库）
   Tool 来源：mcp_app.api_codes ∩ api_registry(status=active)
   ⚠ 总开关 ZS_MCP_ENABLE 默认 0，关闭时所有请求返回 -32000
   ═══════════════════════════════════════════════════════════ */
if ((string) $path !== '/mcp') { /* 非本路由放行（精确匹配，避免吞掉 /mcp-console）*/ } else {
    require_once __DIR__ . '/../core/Database.php';
    require_once __DIR__ . '/../core/ApiContract.php';
    require_once __DIR__ . '/../core/ApiResponse.php';
    require_once __DIR__ . '/../app/Api/BaseApi.php';
    require_once __DIR__ . '/../app/Api/ApiRegistry.php';
    require_once __DIR__ . '/../app/Api/ApiMcpApp.php';
    require_once __DIR__ . '/../app/Api/InputSchemaGenerator.php';

    $__mcpEnabled = function (): bool {
        $f = dirname(__DIR__, 2) . '/conf/secrets.ini';
        $ini = is_file($f) ? (parse_ini_file($f, true, INI_SCANNER_RAW) ?: []) : [];
        $v = getenv('ZS_MCP_ENABLE');
        if ($v === false || $v === '') { $v = $ini['mcp']['ZS_MCP_ENABLE'] ?? '0'; }
        return strtolower((string) $v) === '1';
    };

    $__rpcOut = function (array $res): void {
        while (ob_get_level() > 0) { @ob_end_clean(); }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
        exit;
    };
    $__err = function ($id, int $code, string $msg) use ($__rpcOut): void {
        $__rpcOut(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $msg]]);
    };

    $__raw = (string) file_get_contents('php://input');
    $__req = json_decode($__raw, true);
    if (!is_array($__req) || !isset($__req['jsonrpc']) || $__req['jsonrpc'] !== '2.0') {
        $__err(null, -32600, 'Invalid Request');
    }
    $__id = $__req['id'] ?? null;
    $__method = (string) ($__req['method'] ?? '');

    if (!$__mcpEnabled()) { $__err($__id, -32000, 'MCP 服务未启用（ZS_MCP_ENABLE=0）'); }

    // ── Bearer token 校验（hash_equals 防时序攻击）──
    $__auth = '';
    $__headers = function_exists('getallheaders') ? (getallheaders() ?: []) : [];
    foreach ($__headers as $k => $v) {
        if (strcasecmp($k, 'Authorization') === 0) { $__auth = (string) $v; break; }
    }
    if ($__auth === '' && isset($_SERVER['HTTP_AUTHORIZATION'])) { $__auth = (string) $_SERVER['HTTP_AUTHORIZATION']; }
    if (!preg_match('/^Bearer\s+(.+)$/i', $__auth, $__mm)) { $__err($__id, -32001, '缺少 Bearer token'); }
    $__token = trim($__mm[1]);
    $__repo = new \App\Api\ApiMcpApp();
    $__app = $__repo->findByToken($__token);
    if (!$__app) { $__err($__id, -32001, 'token 无效或应用已停用'); }

    $__allowed = $__repo->allowedApis($__app);   // code => registry row（仅 active）
    $__reg = new \App\Api\ApiRegistry();

    if ($__method === 'initialize') {
        $__rpcOut([
            'jsonrpc' => '2.0', 'id' => $__id,
            'result' => [
                'protocolVersion' => '2024-11-05',
                'capabilities' => ['tools' => ['listChanged' => false]],
                'serverInfo' => ['name' => 'zhushi-mcp', 'version' => '1.0.0'],
            ],
        ]);
    } elseif ($__method === 'ping') {
        $__rpcOut(['jsonrpc' => '2.0', 'id' => $__id, 'result' => []]);
    } elseif ($__method === 'tools/list') {
        $__tools = [];
        foreach ($__allowed as $__code => $__row) {
            $__tools[] = [
                'name' => (string) $__code,
                'description' => trim((string)($__row['module'] ?? '') . ' ' . (string)($__row['method'] ?? '') . ' ' . (string)($__row['path'] ?? '')),
                // D4：以接口 getRules() 为参数真源生成真实契约（无规则接口仍为空 object）
                'inputSchema' => \App\Api\InputSchemaGenerator::forService(
                    (string) ($__row['service_class'] ?? ''), (string) ($__row['action'] ?? '')),
            ];
        }
        $__rpcOut(['jsonrpc' => '2.0', 'id' => $__id, 'result' => ['tools' => $__tools]]);
    } elseif ($__method === 'tools/call') {
        $__p = $__req['params'] ?? [];
        $__name = (string) ($__p['name'] ?? '');
        if ($__name === '' || !isset($__allowed[$__name])) { $__err($__id, -32602, 'Tool not found: ' . $__name); }
        $__row = $__allowed[$__name];
        $__arguments = (isset($__p['arguments']) && is_array($__p['arguments'])) ? $__p['arguments'] : [];
        $__svc = (string) $__row['service_class'];
        $__act = (string) ($__row['action'] ?: '');
        if ($__act === '' || !preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $__act)) { $__err($__id, -32602, '接口 action 非法'); }
        $__short = str_starts_with($__svc, 'App\\Api\\') ? substr($__svc, strlen('App\\Api\\')) : basename($__svc, '.php');
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $__short)) { $__err($__id, -32602, 'service_class 非法'); }
        $__file = dirname(__DIR__) . '/app/Api/' . $__short . '.php';
        if (!is_file($__file)) { $__err($__id, -32602, '服务文件不存在'); }
        require_once $__file;
        $__cls = '\\App\\Api\\' . $__short;
        if (!class_exists($__cls)) { $__err($__id, -32602, '服务类不存在'); }
        $__obj = new $__cls();
        if (!method_exists($__obj, $__act)) { $__err($__id, -32602, '方法不存在: ' . $__act); }
        // 捕获模式：ApiResponse::success/fail 不 exit，取 envelope 转 MCP 标准返回
        \App\Core\Api\ApiResponse::capture(true);
        try {
            $__obj->$__act($__arguments);
            $__env = \App\Core\Api\ApiResponse::lastEnvelope();
        } catch (\Throwable $e) {
            $__env = \App\Core\Api\ApiResponse::envelope(\App\Core\Api\ApiResponse::SERVER_ERROR, [], '服务端错误：' . $e->getMessage());
        } finally {
            \App\Core\Api\ApiResponse::capture(false);
        }
        $__isErr = (int) ($__env['ret'] ?? 500) !== \App\Core\Api\ApiResponse::OK;
        $__text = json_encode(['ret' => $__env['ret'] ?? 500, 'data' => $__env['data'] ?? [], 'msg' => $__env['msg'] ?? ''], JSON_UNESCAPED_UNICODE);
        $__rpcOut([
            'jsonrpc' => '2.0', 'id' => $__id,
            'result' => ['content' => [['type' => 'text', 'text' => $__text]], 'isError' => $__isErr],
        ]);
    } else {
        $__err($__id, -32601, 'Method not found: ' . $__method);
    }
    exit;
}
