<?php
/* ═══════════════════════════════════════════════════════════
   GF02 接口服务台 · 配置 CRUD（类 PhalApi）
   GET  /api/api-console/list | /api/api-console/get?code=
   POST /api/api-console/save|status|delete
   依据：docs/FDL与PhalApi管理台APP开发文档-20261120.md §3.2
   ⚠ 只配置接口，不启用对外服务（ZS_API_ENABLE 保持 0）
   ═══════════════════════════════════════════════════════════ */
if (!str_starts_with((string) $path, '/api/api-console/')) { /* 非本路由放行 */ } else {
    require_once __DIR__ . '/../core/Database.php';
    require_once __DIR__ . '/../core/ApiContract.php';
    require_once __DIR__ . '/../core/ApiResponse.php';
    require_once __DIR__ . '/../app/Api/BaseApi.php';
    require_once __DIR__ . '/../app/Api/ApiRegistry.php';
    require_once __DIR__ . '/../app/Api/ApiAppGuard.php';

    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $admin = in_array($me['role'] ?? '', ['admin'], true);
    $reg = new \App\Api\ApiRegistry();
    $guard = new \App\Api\ApiAppGuard();

    if (($method ?? 'GET') === 'GET') {
        if ($path === '/api/api-console/list') {
            json_out(['ok' => true, 'data' => $reg->list()]);
        } elseif ($path === '/api/api-console/get') {
            $code = trim((string) ($_GET['code'] ?? ''));
            $row = $code === '' ? null : $reg->get($code);
            json_out(['ok' => $row !== null, 'data' => $row, 'error' => $row ? null : '接口不存在']);
        } elseif ($path === '/api/api-console/apps') {
            json_out(['ok' => true, 'data' => $guard->list()]);
        } elseif ($path === '/api/api-console/grants') {
            $code = trim((string) ($_GET['app'] ?? ''));
            json_out(['ok' => true, 'data' => $guard->grants($code)]);
        } else {
            json_out(['ok' => false, 'error' => '未知读取路径']);
        }
        exit;
    }

    if (!$admin) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $body = json_decode((string) file_get_contents('php://input'), true) ?: [];
    try {
        if ($path === '/api/api-console/save') {
            [$ok, $res] = $reg->save($body);
            json_out(['ok' => $ok, 'data' => $ok ? $res : null, 'error' => $ok ? null : $res]);
        } elseif ($path === '/api/api-console/status') {
            $ok = $reg->setStatus((string) ($body['code'] ?? ''), (string) ($body['status'] ?? ''));
            json_out(['ok' => $ok, 'error' => $ok ? null : '状态非法或接口不存在']);
        } elseif ($path === '/api/api-console/delete') {
            $ok = $reg->delete((string) ($body['code'] ?? ''));
            json_out(['ok' => $ok, 'error' => $ok ? null : '删除失败']);
        } elseif ($path === '/api/api-console/app-save') {
            [$ok, $res] = $guard->save($body);
            json_out(['ok' => $ok, 'data' => $ok ? $res : null, 'error' => $ok ? null : $res]);
        } elseif ($path === '/api/api-console/app-delete') {
            $ok = $guard->delete((string) ($body['code'] ?? ''));
            json_out(['ok' => $ok, 'error' => $ok ? null : '删除应用失败']);
        } elseif ($path === '/api/api-console/grant-set') {
            $ok = $guard->setGrant((string) ($body['app'] ?? ''), (string) ($body['api'] ?? ''), !empty($body['enabled']));
            json_out(['ok' => $ok, 'error' => $ok ? null : '绑定失败']);
        } elseif ($path === '/api/api-console/grant-del') {
            $ok = $guard->unsetGrant((string) ($body['app'] ?? ''), (string) ($body['api'] ?? ''));
            json_out(['ok' => $ok, 'error' => $ok ? null : '解绑失败']);
        } else {
            json_out(['ok' => false, 'error' => '未知动作']);
        }
    } catch (\Throwable $e) {
        json_out(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}
