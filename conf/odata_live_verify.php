<?php
/**
 * 铸实 · 真连 OData 只读链路专项判据（L0-L5）
 * 依据：docs/真连OData只读链路与缺陷补齐-开发文档-20261123.md §5
 * 用法：php conf/odata_live_verify.php
 * 真连只读：只发 GET，不写 SAP、不写 zhushi 业务表；临时草稿在 finally 清理。
 */
$base = dirname(__DIR__);
require_once $base . '/core/Database.php';
require_once $base . '/core/HttpClient.php';
foreach (['DataSourceTypes', 'ConnectorInterface', 'ConnectorTrait',
          'SapODataConnector', 'OdataConnector', 'RestApiConnector', 'RestfulConnector',
          'DbSourceConnector', 'DbConnector', 'MongoConnector', 'IngestConnector',
          'FileConnector', 'FromRawConnector'] as $f) {
    $p = $base . '/app/Connectors/' . $f . '.php';
    if (is_file($p)) { require_once $p; }
}
require_once $base . '/app/Etl/EtlRepository.php';
require_once $base . '/app/Etl/ConnectorFactory.php';
require_once $base . '/app/Etl/ParamResolver.php';
require_once $base . '/app/Etl/SqlScriptExecutor.php';
require_once $base . '/app/Etl/PipelineRunner.php';

use App\Connectors\SapODataConnector;
use App\Core\HttpClient\Client;
use App\Etl\ConnectorFactory;
use App\Etl\EtlRepository;
use App\Etl\PipelineRunner;

$taskCode = 'ZS_SAMPLE_ODATA_LIVE_READONLY';
$pfx = 'ZS_LIVEW_' . bin2hex(random_bytes(3));
$pdo = Database::pdo();
$repo = new EtlRepository();
$res = [];
function ck(string $id, string $name, bool $pass, string $raw): void
{
    global $res; $res[] = compact('id', 'name', 'pass', 'raw');
}
function purge(array $codes): void
{
    global $pdo;
    foreach (array_unique($codes) as $c) {
        $q = $pdo->prepare('SELECT id FROM etl_task WHERE code=?');
        $q->execute([$c]);
        $tid = (int) $q->fetchColumn();
        if ($tid > 0) {
            $pdo->prepare('DELETE FROM etl_run WHERE task_id=?')->execute([$tid]);
            $pdo->prepare('DELETE FROM etl_step WHERE task_id=?')->execute([$tid]);
        }
        foreach ([
            ['DELETE FROM etl_task_event WHERE task_code=?', $c],
            ['DELETE FROM etl_task_param WHERE task_code=?', $c],
            ['DELETE FROM etl_task_draft WHERE task_code=?', $c],
            ['DELETE FROM etl_publish_log WHERE task_code=?', $c],
            ['DELETE FROM etl_task WHERE code=?', $c],
        ] as [$sql, $arg]) { $pdo->prepare($sql)->execute([$arg]); }
    }
}
$tmpCodes = [];

try {
    /* L0 真连可达 + 无 PHP 8.5 deprecation */
    $ini = parse_ini_file(dirname($base, 2) . '/conf/secrets.ini', true, INI_SCANNER_RAW) ?: [];
    $baseUrl = rtrim((string) ($ini['sap']['ZS_SAP_BASE_URL'] ?? ''), '/');
    $warns = [];
    set_error_handler(function ($no, $str) use (&$warns) {
        if (str_contains((string) $str, 'curl_close')) { $warns[] = (string) $str; }
        return true;
    });
    $status = 0;
    try {
        $r0 = (new Client())->get($baseUrl . '/sap/opu/odata/sap/API_PRODUCT_SRV/A_Product', [
            'query' => ['$top' => 1, '$format' => 'json'],
            'headers' => ['Accept' => 'application/json', 'FDLTimeout' => '600'],
            'auth' => [$ini['sap']['ZS_SAP_AUTH_USER'] ?? '', $ini['sap']['ZS_SAP_AUTH_PASS'] ?? ''],
            'timeout' => 20,
        ]);
        $status = $r0->getStatusCode();
    } catch (\Throwable $e) {
        $status = 0;
    }
    restore_error_handler();
    ck('L0', 'SAP OData 真连可达且无 curl_close deprecation',
       $status === 200 && !$warns, 'status=' . $status . ' deprecations=' . count($warns));

    /* L1 service/entity：任务端到端只读抽取 */
    $t = $repo->getTask($taskCode);
    $out = $t ? (new PipelineRunner($repo, ConnectorFactory::map()))->run($taskCode, ['run_id' => $pfx . '_live']) : [];
    $extracted = (int) ($out['steps'][0]['result']['extracted'] ?? 0);
    ck('L1', 'service/entity 真连抽取返回数据',
       !empty($out['ok']) && $extracted >= 2,
       'ok=' . (int)!empty($out['ok']) . ' extracted=' . $extracted . ' err=' . ($out['error'] ?? ''));

    /* L2 headers：mergeHeaders 输出 + 可选本地 echo 回显 */
    // PHP 8.1+ 反射默认可调用私有方法，setAccessible() 在 8.5 已废弃
    $m = new \ReflectionMethod(SapODataConnector::class, 'mergeHeaders');
    $headers = $m->invoke(new SapODataConnector(), ['headers' => ['FDLTimeout' => '600', 'Accept' => 'application/json']]);
    $echoOk = null;
    $echoPort = (int) (getenv('ZS_ECHO_PORT') ?: 0);
    if ($echoPort > 0) {
        $ch = curl_init('http://127.0.0.1:' . $echoPort . '/');
        $wire = [];
        foreach ($headers as $k => $v) { $wire[] = $k . ': ' . $v; }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $wire, CURLOPT_TIMEOUT => 5]);
        $body = (string) curl_exec($ch);
        // PHP 8.5：curl_close() 已废弃且无效果，句柄随作用域自动释放
        $j = json_decode($body, true) ?: [];
        $echoOk = (($j['headers']['FDLTimeout'] ?? '') === '600');
    }
    ck('L2', 'headers 合并生效且不含明文凭据',
       ($headers['FDLTimeout'] ?? '') === '600' && ($headers['Accept'] ?? '') === 'application/json'
       && !isset($headers['Authorization']) && ($echoOk === null || $echoOk)
       && $status === 200,
       'headers=' . implode(',', array_keys($headers))
       . ' echo=' . ($echoOk === null ? 'skip' : (int) $echoOk));

    /* L3 分页：$top/$skip 两页且行不重复 */
    $c = new SapODataConnector();
    $fresh = $c->fetch([
        'base_url' => $baseUrl, 'service' => 'API_PRODUCT_SRV', 'entity' => 'A_Product',
        'fields' => ['Product', 'BaseUnit', 'NetWeight', 'WeightUnit'],
        'days' => 365, 'page_size' => 1, 'max_pages' => 2,
        'headers' => ['FDLTimeout' => '600'],
    ], []);
    $rows = $fresh['rows'] ?? [];
    $products = array_column($rows, 'Product');
    $unique = array_unique(array_filter($products));
    ck('L3', 'page_size=1 拉到两页且无重复行',
       count($rows) >= 2 && count($unique) === count($rows),
       'rows=' . count($rows) . ' unique=' . count($unique));

    /* L4 保存闸门：明文 Authorization 被拒，合法键名可存 */
    $badCode = $pfx . '_BAD';
    $goodCode = $pfx . '_GOOD';
    $tmpCodes = [$badCode, $goodCode];
    $payload = [[
        'seq' => 1, 'type' => 'extract', 'name' => 'x', 'enabled' => 1, 'depends_on' => [],
        'config' => ['connector' => 'sap_odata', 'headers' => ['Authorization' => 'Bearer abcdef123456']],
    ]];
    $blocked = false;
    try {
        $repo->saveDraft($badCode, ['code' => $badCode, 'name' => 'x'], $payload);
    } catch (\Throwable $e) { $blocked = str_contains($e->getMessage(), '明文凭据'); }
    $good = [[
        'seq' => 1, 'type' => 'extract', 'name' => 'x', 'enabled' => 1, 'depends_on' => [],
        'config' => ['connector' => 'sap_odata', 'headers' => ['FDLTimeout' => '600'],
                     'auth_user_key' => 'ZS_SAP_AUTH_USER'],
    ]];
    $okSave = false;
    try {
        $repo->saveDraft($goodCode, ['code' => $goodCode, 'name' => 'x'], $good);
        $okSave = (bool) $repo->getDraft($goodCode);
    } catch (\Throwable $e) { $okSave = false; }
    ck('L4', '草稿保存拒绝明文头、放行 secrets 键名', $blocked && $okSave,
       'blocked=' . (int) $blocked . ' allowed=' . (int) $okSave);

    /* L5 发布闸门：遗留明文草稿发布前被拦，不进快照 */
    $legacy = $pfx . '_LEGACY';
    $tmpCodes[] = $legacy;
    $legPayload = json_encode(['task' => ['code' => $legacy, 'name' => 'legacy'],
        'steps' => [['seq' => 1, 'type' => 'extract', 'name' => 'x', 'enabled' => 1,
                     'depends_on' => [], 'config' => ['connector' => 'sap_odata',
                     'headers' => ['Authorization' => 'Basic YWJjOmRlZg==']]]]], JSON_UNESCAPED_UNICODE);
    $pdo->prepare("INSERT INTO etl_task_draft(task_code,config_json,version,status,note) VALUES(?,?,1,'draft','legacy')")
        ->execute([$legacy, $legPayload]);
    $pub = $repo->publishDraft($legacy, 'verify', 'legacy');
    $sq = $pdo->prepare('SELECT COUNT(*) FROM etl_publish_log WHERE task_code=?');
    $sq->execute([$legacy]);
    $snap = (int) $sq->fetchColumn();
    ck('L5', '发布前闸门拦截遗留明文配置且不落快照',
       empty($pub['ok']) && str_contains((string) ($pub['error'] ?? ''), '明文凭据') && $snap === 0,
       'ok=' . (int)!empty($pub['ok']) . ' error=' . mb_substr((string) ($pub['error'] ?? ''), 0, 80)
       . ' snapshots=' . $snap);

} catch (Throwable $e) {
    ck('EX', '专项脚本异常', false, get_class($e) . ': ' . $e->getMessage());
} finally {
    purge($tmpCodes);
}

$fail = array_values(array_filter($res, fn($r) => !$r['pass']));
foreach ($res as $r) {
    echo ($r['pass'] ? 'PASS ' : 'FAIL ') . $r['id'] . ' ' . $r['name'] . "\n    raw: " . $r['raw'] . "\n";
}
echo 'RESULT ' . (count($res) - count($fail)) . '/' . count($res) . ' ' . ($fail ? 'FAILED' : 'ALL PASS') . "\n";
exit($fail ? 1 : 0);
