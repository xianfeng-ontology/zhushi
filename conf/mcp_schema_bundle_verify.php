<?php
/**
 * 铸实 · D4 MCP inputSchema + D5 批量导入导出专项判据
 * V1 getRules→JSON Schema / V2 MCP 路由接入 / V3 导出再导入 diff=0 / V4 副本导入幂等 / V5 无敏感字段
 */
$base = dirname(__DIR__);
require_once $base . '/core/Database.php';
require_once $base . '/app/Api/BaseApi.php';
require_once $base . '/app/Api/InputSchemaGenerator.php';
require_once $base . '/app/Services/ConfigBundleService.php';

use App\Api\InputSchemaGenerator;
use App\Services\ConfigBundleService;

$res = [];
function ck(string $id, string $name, bool $pass, string $raw): void {
    global $res; $res[] = compact('id', 'name', 'pass', 'raw');
}
$pdo = Database::pdo();
$svc = new ConfigBundleService($pdo);
$prefix = 'vf' . strtolower(bin2hex(random_bytes(2)));
try {
    // V1 真实 schema 生成
    $s1 = InputSchemaGenerator::forService('ConfigApi', 'get');
    $s2 = InputSchemaGenerator::forService('DemoApi', 'echo');
    $s3 = InputSchemaGenerator::forService('ConfigApi', 'list');
    $a1 = json_decode(json_encode($s1), true);
    $a2 = json_decode(json_encode($s2), true);
    $a3 = json_decode(json_encode($s3), true);
    $v1 = ($a1['properties']['code']['type'] ?? '') === 'string'
          && in_array('code', $a1['required'] ?? [], true)
          && isset($a2['properties']['times']['minimum'], $a2['properties']['times']['maximum'])
          && in_array('text', $a2['required'] ?? [], true)
          && ($a3['properties'] ?? null) === [];
    ck('V1', 'getRules 生成真实 JSON Schema（含 required/约束）', $v1,
       'config.get=' . json_encode($s1) . ' demo.echo=' . json_encode($s2));

    // V2 MCP 路由确实使用生成器（代码证据，非空壳）
    $mcp = (string) @file_get_contents($base . '/routes/mcp_server.php');
    $v2 = str_contains($mcp, 'InputSchemaGenerator::forService')
          && !str_contains($mcp, "'properties' => new stdClass()");
    ck('V2', 'MCP tools/list 接入生成器', $v2, 'use_generator=' . var_export(str_contains($mcp, 'forService'), true));

    // V3 导出 → dry-run 导入 diff=0
    $bundle = $svc->export(['tasks', 'apis', 'clean_rules']);
    $dry = $svc->import($bundle, true);
    $diff = $dry['diff'] ?? [];
    $v3 = !empty($bundle['hash']) && !empty($dry['ok'])
          && count($diff['added'] ?? []) === 0 && count($diff['changed'] ?? []) === 0
          && count($diff['unchanged'] ?? []) > 0;
    ck('V3', '导出再 dry-run 导入：diff 全 unchanged', $v3,
       'hash=' . $bundle['hash'] . ' tasks=' . count($bundle['tasks']) . ' diff=' . json_encode($diff));

    // V4 副本实际导入幂等（prefix 隔离，不覆盖生产）
    $mini = ['version' => 1, 'tasks' => [[
        'code' => 'BUNDLE_VF', 'name' => 'BUNDLE', 'source_id' => 0, 'trigger_type' => 'manual',
        'cron' => '', 'status' => 'draft', 'version' => 1, 'owner' => '', 'note' => '',
        'steps' => [['seq' => 1, 'type' => 'extract', 'name' => 'E',
                     'config_json' => '{"connector":"sqlite"}', 'depends_on' => '[]', 'enabled' => 1]],
        'rules' => [],
    ]], 'apis' => [], 'clean_rules' => []];
    $r1 = $svc->import($mini, false, $prefix);
    $exists = (bool) $pdo->query("SELECT count(*) FROM etl_task WHERE code='" . $prefix . "BUNDLE_VF'")->fetchColumn();
    $r2 = $svc->import($mini, false, $prefix);
    $v4 = !empty($r1['ok']) && $exists && !empty($r2['ok'])
          && count($r2['diff']['added'] ?? []) === 0 && count($r2['diff']['changed'] ?? []) === 0;
    ck('V4', '副本导入幂等：第二次无新增且生产 code 未覆盖', $v4,
       'r1=' . json_encode($r1) . ' exists=' . var_export($exists, true) . ' r2=' . json_encode($r2));

    // V5 不导出凭据
    $json = json_encode($bundle);
    $v5 = !str_contains($json, 'token_hash') && !str_contains($json, 'secret_hash')
          && !str_contains($json, 'secret_ref');
    ck('V5', '导入包不含凭据字段', $v5, 'len=' . strlen($json));
} catch (Throwable $e) {
    ck('EX', '脚本异常', false, get_class($e) . ': ' . $e->getMessage());
} finally {
    try {
        require_once $base . '/app/Etl/EtlRepository.php';
        (new \App\Etl\EtlRepository($pdo))->deleteTask($prefix . 'BUNDLE_VF');
    } catch (Throwable $ignore) {}
}
$pass = 0;
foreach ($res as $r) {
    echo ($r['pass'] ? 'PASS ' : 'FAIL ') . $r['id'] . '  ' . $r['name'] . PHP_EOL;
    if ($r['pass']) { $pass++; }
    echo '     raw: ' . $r['raw'] . PHP_EOL;
}
echo 'RESULT ' . $pass . '/' . count($res) . ' ' . ($pass === count($res) ? 'ALL PASS' : 'HAS FAIL') . PHP_EOL;
exit($pass === count($res) ? 0 : 1);
