<?php
/* ═══════════════════════════════════════════════════════════
   GF03 MCP 应用台 · 配置 CRUD
   GET  /api/mcp-console/list | /api/mcp-console/get?code=
   POST /api/mcp-console/save|delete|rotate
   依据：docs/MCP应用与API授权流控开发文档-20261120.md
   ⚠ token 明文仅创建/轮换时返回一次，不落库、不回显
   ═══════════════════════════════════════════════════════════ */
if (!str_starts_with((string) $path, '/api/mcp-console/')) { /* 放行 */ } else {
    require_once __DIR__ . '/../core/Database.php';
    require_once __DIR__ . '/../app/Api/ApiMcpApp.php';
    require_once __DIR__ . '/../app/Api/ApiRegistry.php';

    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    if (!in_array($me['role'] ?? '', ['admin'], true)) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }
    $repo = new \App\Api\ApiMcpApp();
    $reg = new \App\Api\ApiRegistry();

    if (($method ?? 'GET') === 'GET') {
        if ($path === '/api/mcp-console/list') {
            json_out(['ok' => true, 'data' => $repo->list()]);
        } elseif ($path === '/api/mcp-console/get') {
            $row = $repo->get(trim((string) ($_GET['code'] ?? '')));
            json_out(['ok' => $row !== null, 'data' => $row, 'error' => $row ? null : '应用不存在']);
        } elseif ($path === '/api/mcp-console/apis') {
            json_out(['ok' => true, 'data' => $reg->list('active')]);
        } else { json_out(['ok' => false, 'error' => '未知读取路径']); }
        exit;
    }

    $body = json_decode((string) file_get_contents('php://input'), true) ?: [];
    try {
        if ($path === '/api/mcp-console/save') {
            [$ok, $row, $plain] = $repo->save($body);
            json_out(['ok' => $ok, 'data' => $ok ? $row : null, 'token' => $plain, 'error' => $ok ? null : $row]);
        } elseif ($path === '/api/mcp-console/rotate') {
            $body['rotate_token'] = true;
            [$ok, $row, $plain] = $repo->save($body);
            json_out(['ok' => $ok, 'data' => $ok ? $row : null, 'token' => $plain, 'error' => $ok ? null : $row]);
        } elseif ($path === '/api/mcp-console/delete') {
            $ok = $repo->delete((string) ($body['code'] ?? ''));
            json_out(['ok' => $ok, 'error' => $ok ? null : '删除失败']);
        } else { json_out(['ok' => false, 'error' => '未知动作']); }
    } catch (\Throwable $e) {
        json_out(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}
