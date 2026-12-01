<?php
/**
 * 铸实 · D1 接收API + D2 调用详情 + D3 流控报警 专项判据
 * V1 HTTP 投递鉴权(401/200) / V2 ingest 连接器读取变更 / V3 调用详情落库 / V4 流控 429 + 报警去重
 */
$base = dirname(__DIR__);
require_once $base . '/core/Database.php';
require_once $base . '/core/AlertPusher.php';
require_once $base . '/app/Etl/ConnectorFactory.php';
require_once $base . '/app/Api/ApiAppGuard.php';
require_once $base . '/app/Api/ApiCallLogger.php';

use App\Etl\ConnectorFactory;
use App\Api\ApiAppGuard;
use App\Api\ApiCallLogger;

$res = [];
function ck(string $id, string $name, bool $pass, string $raw): void {
    global $res; $res[] = compact('id', 'name', 'pass', 'raw');
}
$pdo = Database::pdo();
$suffix = strtolower(bin2hex(random_bytes(4)));
$epCode = 'ingest_verify_' . $suffix;
$token = 'tk_' . $suffix;
$port = (int) ($_SERVER['ZS_TEST_PORT'] ?? 18999);
try {
    $pdo->prepare('INSERT INTO ingest_endpoint(code,name,target_table,token_hash) VALUES(?,?,?,?)')
        ->execute([$epCode, 'VERIFY', 'ccr_target', hash('sha256', $token)]);

    // V1 真实 HTTP：无 token 401，带 token 200 且 accepted=2
    $bodyFile = sys_get_temp_dir() . '/zs_ingest_body';
    $url = 'http://127.0.0.1:' . $port . '/api/ingest/' . $epCode;
    $payload = '[{"id":1,"name":"alpha"},{"id":2,"name":"beta"}]';
    $post = function (string $url, string $body, string $tokenHeader) {
        $ch = curl_init($url);
        $headers = ['Content-Type: application/json'];
        if ($tokenHeader !== '') { $headers[] = 'X-Ingest-Token: ' . $tokenHeader; }
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        return [(string) $code, (string) $resp];
    };
    [$c1] = $post($url, $payload, '');
    [$c2, $b2] = $post($url, $payload, $token);
    $v1 = $c1 === '401' && $c2 === '200' && str_contains($b2, '"accepted":2');
    ck('V1', '接收 API：无 token 401，合法 token 200 接收 2 条', $v1,
       'no_token=' . $c1 . ' with_token=' . $c2 . ' body=' . $b2);

    // V2 ingest 连接器：读取 pending 变更并标记 processed
    $map = ConnectorFactory::map();
    $res2 = $map['ingest']->fetch(['endpoint' => $epCode, 'limit' => 100], []);
    $names = array_column($res2['rows'] ?? [], 'name');
    $left = (int) $pdo->query("SELECT count(*) FROM ingest_message WHERE endpoint_code='$epCode' AND status='pending'")->fetchColumn();
    $v2 = count($names) === 2 && in_array('alpha', $names, true) && in_array('beta', $names, true)
          && $left === 0 && ($res2['meta']['consumed'] ?? 0) === 2;
    ck('V2', '接收变更被读取：2 行输出且消息已消费', $v2,
       'rows=' . json_encode($names) . ' pending_left=' . $left . ' meta=' . json_encode($res2['meta'] ?? []));

    // V3 调用详情日志：start/finish/deny
    $lid = ApiCallLogger::start('verify.api', 'app_verify', '127.0.0.1', 'POST', '/api/v1/Verify/Test', ['q' => 1]);
    ApiCallLogger::finish($lid, 200, ['ret' => 0, 'msg' => 'ok']);
    ApiCallLogger::deny('verify.api', 'app_verify', '127.0.0.1', 'POST', '/api/v1/Verify/Test', 429, '调用频率超限');
    $q = $pdo->prepare('SELECT * FROM api_call_log WHERE api_code=? AND app_code=? ORDER BY id');
    $q->execute(['verify.api', 'app_verify']);
    $logs = $q->fetchAll(PDO::FETCH_ASSOC);
    $v3 = count($logs) === 2 && (int) $logs[0]['http_status'] === 200
          && str_contains((string) $logs[0]['response_json'], '"ret"')
          && (int) $logs[1]['http_status'] === 429;
    ck('V3', '调用详情：请求/响应/拒绝上下文可回溯', $v3, 'rows=' . json_encode($logs));

    // V4 流控报警：limit=1 连打 3 次，第 2 次起拒绝，报警事件 1 条
    $app = ['code' => 'rate_' . $suffix, 'status' => 'active', 'expires_at' => '',
            'ip_deny' => '', 'ip_allow' => '', 'rate_limit' => 1];
    $apiCode = 'rate_api_' . $suffix;
    $denies = [];
    for ($i = 0; $i < 3; $i++) {
        $denies[] = (new ApiAppGuard($pdo))->authorize($app, $apiCode, '127.0.0.1', 0);
    }
    $q2 = $pdo->prepare("SELECT count(*) FROM api_alert_event WHERE app_code=? AND api_code=? AND kind='rate_limit'");
    $q2->execute([$app['code'], $apiCode]);
    $alerts = (int) $q2->fetchColumn();
    $v4 = $denies[0] === null && str_contains((string) $denies[1], '超限')
          && str_contains((string) $denies[2], '超限') && $alerts === 1;
    ck('V4', '流控报警：超限拒绝且同分钟只报一次', $v4,
       'denies=' . json_encode($denies) . ' alerts=' . $alerts);
} catch (Throwable $e) {
    ck('EX', '脚本异常', false, get_class($e) . ': ' . $e->getMessage());
} finally {
    try { $pdo->exec("DELETE FROM ingest_message WHERE endpoint_code='$epCode'"); } catch (Throwable $ignore) {}
    try { $pdo->exec("DELETE FROM ingest_endpoint WHERE code='$epCode'"); } catch (Throwable $ignore) {}
    try { $pdo->exec("DELETE FROM api_call_log WHERE app_code='app_verify' OR app_code LIKE 'rate_%'"); } catch (Throwable $ignore) {}
    try { $pdo->exec("DELETE FROM api_alert_event WHERE app_code LIKE 'rate_%'"); } catch (Throwable $ignore) {}
    try { $pdo->exec("DELETE FROM api_rate_hit WHERE app_code LIKE 'rate_%'"); } catch (Throwable $ignore) {}
    @unlink(sys_get_temp_dir() . '/zs_ingest_body');
}
$pass = 0;
foreach ($res as $r) {
    echo ($r['pass'] ? 'PASS ' : 'FAIL ') . $r['id'] . '  ' . $r['name'] . PHP_EOL;
    if ($r['pass']) { $pass++; }
    echo '     raw: ' . $r['raw'] . PHP_EOL;
}
echo 'RESULT ' . $pass . '/' . count($res) . ' ' . ($pass === count($res) ? 'ALL PASS' : 'HAS FAIL') . PHP_EOL;
exit($pass === count($res) ? 0 : 1);
