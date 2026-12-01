<?php
/**
 * GF05 数据源管理台 · 独立 API（/api/datasource/*）
 * 只读 resolve/refs 供其他 APP 引用；写操作限 admin。
 * 复用 EtlRepository / ConnectorFactory / DataSourceTypes，不改表结构。
 */
if (!str_starts_with((string) $path, '/api/datasource/')) { /* 非本路由放行 */ } else {
    require_once __DIR__ . '/../core/Database.php';
    require_once __DIR__ . '/../app/Etl/EtlRepository.php';
    require_once __DIR__ . '/../app/Etl/ConnectorFactory.php';
    require_once __DIR__ . '/../app/Services/FeatureGate.php';

    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $role = (string) ($me['role'] ?? '');
    $userId = (string) ($me['id'] ?? $me['user_id'] ?? '');
    $admin = ($role === 'admin');
    $repo = new \App\Etl\EtlRepository();
    $body = json_decode((string) file_get_contents('php://input'), true) ?: [];
    $sub = substr((string) parse_url((string) $path, PHP_URL_PATH), strlen('/api/datasource/'));

    /** 递归剔除明文凭据，只保留 *_key / *_ref 引用名 */
    if (!function_exists('dsa_safe_config')) {
        function dsa_safe_config($v)
        {
            if (!is_array($v)) { return $v; }
            $out = [];
            foreach ($v as $k => $x) {
                $kl = strtolower((string) $k);
                if (in_array($kl, ['password', 'passwd', 'pass', 'secret', 'api_key', 'apikey',
                                   'token', 'access_token', 'private_key'], true)) { continue; }
                if (preg_match('/(password|passwd|secret|token)$/', $kl)
                    && !str_ends_with($kl, '_key') && !str_ends_with($kl, '_ref')) { continue; }
                $out[$k] = is_array($x) ? dsa_safe_config($x) : $x;
            }
            return $out;
        }
    }

    /** 扫描任务步骤配置里的 connection 引用（递归，只认字符串值） */
    if (!function_exists('dsa_collect_conns')) {
        function dsa_collect_conns($node, string $code, array &$hits, array $where): void
        {
            if (!is_array($node)) { return; }
            foreach ($node as $k => $v) {
                if (is_array($v)) { dsa_collect_conns($v, $code, $hits, $where); continue; }
                if ((string) $k === 'connection' && is_string($v) && $v === $code) {
                    $hits[] = $where;
                }
            }
        }
    }

    if ($method === 'GET') {
        if ($sub === 'meta') {
            $types = \App\Connectors\DataSourceTypes::all();
            $groups = [
                'db' => ['label' => '数据库 DB', 'types' => ['pgsql', 'mssql', 'mysql', 'sqlite', 'mongo']],
                'api' => ['label' => '接口 API', 'types' => ['restful', 'odata']],
                'dataset' => ['label' => '数据集', 'types' => ['dataset']],
            ];
            json_out(['ok' => true, 'groups' => $groups, 'types' => $types,
                      'aliases' => \App\Connectors\DataSourceTypes::ALIASES]);
        } elseif ($sub === 'list') {
            $rows = $repo->listSources();
            if (!$admin) {
                $rows = array_values(array_filter($rows, function ($r) use ($userId, $role) {
                    return \App\Services\FeatureGate::connLevel((string) $r['code'], $userId, $role) !== '';
                }));
            }
            foreach ($rows as &$r) {
                $cfg = $r['config_json'] ?? '{}';
                $r['config'] = dsa_safe_config(is_string($cfg) ? (json_decode($cfg, true) ?: []) : $cfg);
                unset($r['config_json']);
            }
            unset($r);
            json_out(['ok' => true, 'data' => $rows]);
        } elseif ($sub === 'resolve') {
            // 跨 APP 引用契约：只读、脱敏、按 data_conn_perm 授权
            $code = trim((string) ($_GET['code'] ?? ''));
            if ($code === '') { json_out(['ok' => false, 'error' => 'code 必填']); }
            if (!\App\Services\FeatureGate::can($code, $userId, $role, 'use')) {
                json_out(['ok' => false, 'error' => 'DENY：无该数据连接的使用权限']);
            }
            $src = $repo->getSource($code);
            if (!$src) { json_out(['ok' => false, 'error' => '数据源不存在: ' . $code]); }
            $type = \App\Connectors\DataSourceTypes::normalize((string) ($src['type'] ?? '')) ?? (string) $src['type'];
            $cfg = $repo->sourceConfig($code);
            json_out(['ok' => true, 'data' => [
                'code' => $src['code'], 'name' => $src['name'], 'type' => $type,
                'driver' => $src['driver'], 'status' => $src['status'],
                'capability' => \App\Connectors\DataSourceTypes::capability($type),
                'config' => dsa_safe_config($cfg),
                'rules' => \App\Connectors\DataSourceTypes::rules($type),
                'usage' => ['task_config' => 'source.connection = "' . $src['code'] . '"',
                            'api' => '/api/datasource/resolve?code=' . $src['code']],
            ]]);
        } elseif ($sub === 'refs') {
            $code = trim((string) ($_GET['code'] ?? ''));
            if ($code === '') { json_out(['ok' => false, 'error' => 'code 必填']); }
            $src = $repo->getSource($code);
            if (!$src) { json_out(['ok' => false, 'error' => '数据源不存在: ' . $code]); }
            $hits = [];
            try {
                $q = \Database::pdo()->query('SELECT s.seq,s.name,s.type,s.config_json,t.code AS task_code,t.name AS task_name
                    FROM etl_step s JOIN etl_task t ON t.id=s.task_id');
                foreach ($q as $row) {
                    $cfg = json_decode((string) $row['config_json'], true) ?: [];
                    dsa_collect_conns($cfg, $code, $hits, [
                        'task_code' => $row['task_code'], 'task_name' => $row['task_name'],
                        'seq' => (int) $row['seq'], 'node' => $row['name'], 'type' => $row['type'],
                    ]);
                }
            } catch (\Throwable $e) { json_out(['ok' => false, 'error' => '引用扫描失败: ' . $e->getMessage()]); }
            json_out(['ok' => true, 'data' => ['code' => $code, 'count' => count($hits), 'refs' => $hits]]);
        }
        json_out(['ok' => false, 'error' => '未知 GET 路由: ' . $sub]);
    }

    if ($method === 'POST') {
        if (!$admin) { json_out(['ok' => false, 'error' => 'DENY：写操作需 admin']); }
        if ($sub === 'ai-suggest') {
            // GF05：AI 只产出建议，服务端清洗+校验，不写库、不测试连接
            require_once __DIR__ . '/../app/Services/DatasourceAiService.php';
            json_out(\App\Services\DatasourceAiService::suggest(
                (string) ($body['type'] ?? ''), (string) ($body['description'] ?? '')));
        }
        if ($sub === 'map-config') {
            // GF05：FDL 配置片段 → 本地 schema 建议；敏感值服务端先脱敏，不写库
            require_once __DIR__ . '/../app/Services/DatasourceAiService.php';
            json_out(\App\Services\DatasourceAiService::mapConfig(
                (string) ($body['type'] ?? ''), (string) ($body['text'] ?? '')));
        }
        if ($sub === 'save') {
            $code = trim((string) ($body['code'] ?? ''));
            if ($code === '') { json_out(['ok' => false, 'error' => 'code 必填']); }
            try {
                $id = $repo->saveSource([
                    'code' => $code, 'name' => (string) ($body['name'] ?? $code),
                    'type' => (string) ($body['type'] ?? ''), 'driver' => (string) ($body['driver'] ?? ''),
                    'config_json' => $body['config_json'] ?? [],
                    'config_ref' => (string) ($body['config_ref'] ?? ''),
                    'base_url' => (string) ($body['base_url'] ?? ''),
                    'note' => (string) ($body['note'] ?? ''),
                ]);
                json_out(['ok' => true, 'data' => ['id' => $id, 'code' => $code]]);
            } catch (\Throwable $e) { json_out(['ok' => false, 'error' => $e->getMessage()]); }
        } elseif ($sub === 'test') {
            $code = trim((string) ($body['code'] ?? ''));
            $src = $repo->getSource($code);
            if (!$src) { json_out(['ok' => false, 'error' => '数据源不存在']); }
            $map = \App\Etl\ConnectorFactory::map();
            $driver = (string) ($src['driver'] ?? '');
            if (!isset($map[$driver])) { json_out(['ok' => false, 'error' => '未知驱动: ' . $driver]); }
            $res = $map[$driver]->test($repo->sourceConfig($code));
            $ok = !empty($res['ok']);
            $repo->markSourceTest($code, $ok, $ok ? 'GF05 测试通过' : (string) ($res['error'] ?? '测试失败'));
            json_out(['ok' => $ok, 'data' => $res, 'error' => $ok ? null : (string) ($res['error'] ?? '测试失败')]);
        } elseif ($sub === 'delete') {
            $code = trim((string) ($body['code'] ?? ''));
            // GF05：删除前查引用关系，有引用则拒绝（与 FDL「引用关系」意图一致）
            $refHits = [];
            $qRef = \Database::pdo()->query('SELECT s.config_json FROM etl_step s');
            foreach ($qRef as $rr) {
                dsa_collect_conns(json_decode((string) $rr['config_json'], true) ?: [], $code, $refHits, []);
            }
            if ($refHits) { json_out(['ok' => false, 'error' => '该数据源被 ' . count($refHits) . ' 个任务步骤引用，不能删除']); }
            try {
                [$ok, $err] = $repo->deleteSource($code);
                json_out(['ok' => $ok, 'error' => $ok ? null : $err]);
            } catch (\Throwable $e) { json_out(['ok' => false, 'error' => $e->getMessage()]); }
        } elseif ($sub === 'copy') {
            $code = trim((string) ($body['code'] ?? ''));
            $src = $repo->getSource($code);
            if (!$src) { json_out(['ok' => false, 'error' => '数据源不存在']); }
            $newCode = $code;
            $n = 1;
            while ($repo->getSource($newCode)) { $newCode = $code . '_copy' . $n++; }
            try {
                $id = $repo->saveSource([
                    'code' => $newCode, 'name' => (string) $src['name'] . ' 副本',
                    'type' => (string) $src['type'], 'driver' => (string) $src['driver'],
                    'config_json' => dsa_safe_config(json_decode((string) ($src['config_json'] ?? '{}'), true) ?: []),
                    'config_ref' => (string) ($src['config_ref'] ?? ''),
                    'base_url' => (string) ($src['base_url'] ?? ''),
                    'note' => '复制自 ' . $code,
                ]);
                json_out(['ok' => true, 'data' => ['id' => $id, 'code' => $newCode]]);
            } catch (\Throwable $e) { json_out(['ok' => false, 'error' => $e->getMessage()]); }
        }
        json_out(['ok' => false, 'error' => '未知 POST 路由: ' . $sub]);
    }
    json_out(['ok' => false, 'error' => '不支持的方法']);
}
