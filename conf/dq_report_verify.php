<?php
/**
 * 质量报告专项判据（盲测驱动补齐）
 * V1 聚合与直接 SQL 一致 / V2 六维和=total / V3 close_rate 可复现且关闭后上升
 * V4 同数据集两次 build hash 一致 / V5 task_code 过滤生效
 * 临时问题用 task_id=-1 隔离，finally 清理，不污染生产。
 */
$base = dirname(__DIR__);
require_once $base . '/core/Database.php';
require_once $base . '/app/Etl/EtlRepository.php';
require_once $base . '/app/Services/DqReportService.php';

use App\Services\DqReportService;
use App\Etl\EtlRepository;

$res = [];
function ck(string $id, string $name, bool $pass, string $raw): void
{
    global $res; $res[] = compact('id', 'name', 'pass', 'raw');
}
$pdo = Database::pdo();
$repo = new EtlRepository();
$svc = new DqReportService($pdo);
$tmpIds = [];

try {
    // V1 聚合与直接 SQL 一致
    $r = $svc->build(null, 10);
    $totalSql = (int) $pdo->query('SELECT count(*) FROM dq_issue')->fetchColumn();
    $errSql = (int) $pdo->query("SELECT count(*) FROM dq_issue WHERE severity='error'")->fetchColumn();
    $v1 = ($r['overview']['total'] === $totalSql) && ($r['overview']['by_severity']['error'] === $errSql);
    ck('V1', '聚合与直接 SQL 计数一致', $v1,
       'total=' . $r['overview']['total'] . '/' . $totalSql . ' error=' . $r['overview']['by_severity']['error'] . '/' . $errSql);

    // V2 六维分布之和 = total
    $sum = array_sum(array_column($r['dimensions'], 'count'));
    ck('V2', '六维分布之和等于 total', $sum === $r['overview']['total'],
       'sum=' . $sum . ' total=' . $r['overview']['total']);

    // V3 close_rate 可复现：造两条临时问题，关闭一条后 close_rate 上升
    $pdo->exec('INSERT INTO dq_issue(task_id,run_id,dimension,rule_type,severity,field,row_index,raw_value,detail,status,created_at,updated_at)
                VALUES(-1,\'dq_report_tmp\',\'completeness\',\'not_null\',\'error\',\'tmpfield\',0,\'\',\'tmp\',\'open\',CURRENT_TIMESTAMP,CURRENT_TIMESTAMP),
                      (-1,\'dq_report_tmp\',\'completeness\',\'not_null\',\'warn\',\'tmpfield\',1,\'\',\'tmp\',\'open\',CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)');
    $rid = (int) $pdo->query("SELECT id FROM dq_issue WHERE run_id='dq_report_tmp' AND severity='error' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $before = $svc->build(-1, 10);
    $repo->closeIssue($rid, 'closed');
    $after = $svc->build(-1, 10);
    $v3 = ($before['overview']['close_rate'] === 0.0) && ($after['overview']['close_rate'] > 0.0);
    ck('V3', 'close_rate 关闭后上升（可复现）', $v3,
       'before=' . $before['overview']['close_rate'] . ' after=' . $after['overview']['close_rate'] . ' total=' . $after['overview']['total']);

    // V4 同数据集两次 build 结果 hash 一致
    $h1 = md5(json_encode($svc->build(null, 10), JSON_UNESCAPED_UNICODE));
    $h2 = md5(json_encode($svc->build(null, 10), JSON_UNESCAPED_UNICODE));
    ck('V4', '同数据集两次 build 结果一致', $h1 === $h2, 'h1=' . $h1 . ' h2=' . $h2);

    // V5 task_code 过滤生效
    $code = 'zs_dqreport_' . getmypid();
    $pdo->prepare('INSERT INTO etl_task(code,name,trigger_type,cron,status,version,created_at,updated_at) VALUES(?,?,?,?,?,?,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)')
        ->execute([$code, 'report-tmp', 'manual', '', 'draft', 1]);
    $tid = (int) $pdo->query("SELECT id FROM etl_task WHERE code='$code'")->fetchColumn();
    $pdo->exec("INSERT INTO dq_issue(task_id,run_id,dimension,rule_type,severity,field,row_index,raw_value,detail,status,created_at,updated_at)
                VALUES($tid,'dq_report_tid','accuracy','range','error','onlyfield',0,'','tmp','open',CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)");
    $filtered = $svc->build($tid, 10);
    $v5 = $filtered['overview']['total'] === 1 && count($filtered['objects']) === 1
          && $filtered['objects'][0]['field'] === 'onlyfield';
    ck('V5', 'task_id 过滤生效（对象清单仅本任务）', $v5,
       'total=' . $filtered['overview']['total'] . ' objects=' . json_encode($filtered['objects'], JSON_UNESCAPED_UNICODE));

} catch (Throwable $e) {
    ck('EX', '异常', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    $pdo->exec("DELETE FROM dq_issue WHERE run_id IN ('dq_report_tmp','dq_report_tid')");
    if (isset($code)) { $pdo->exec("DELETE FROM etl_task WHERE code='$code'"); }
}

$pass = 0;
foreach ($res as $r) {
    echo ($r['pass'] ? 'PASS' : 'FAIL'), '  ', $r['id'], '  ', $r['name'], "\n", '     raw: ', $r['raw'], "\n";
    if ($r['pass']) { $pass++; }
}
echo 'RESULT ' . $pass . '/' . count($res) . ' ' . ($pass === count($res) ? 'ALL PASS' : 'HAS FAIL') . "\n";
