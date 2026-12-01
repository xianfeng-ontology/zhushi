<?php
/**
 * 铸实 · E1-E5 可观测面专项判据
 * V1 指标重算 / V2 失败通知节流 / V3 SLO 错误预算 / V4 DDL 变更检测 / V5 功能点三级权限
 */
$base = dirname(__DIR__);
require_once $base . '/core/Database.php';
require_once $base . '/app/Etl/EtlRepository.php';
require_once $base . '/app/Services/OpsMetricsService.php';
require_once $base . '/app/Services/FeatureGate.php';

use App\Etl\EtlRepository;
use App\Services\OpsMetricsService;
use App\Services\FeatureGate;

$res = [];
function ck(string $id, string $name, bool $pass, string $raw): void {
    global $res; $res[] = compact('id', 'name', 'pass', 'raw');
}
$pdo = Database::pdo();
$repo = new EtlRepository($pdo);
$ops = new OpsMetricsService($pdo);
$suffix = strtolower(bin2hex(random_bytes(3)));
$code = '__OPS_' . $suffix;
$tid = 0;
try {
    $tid = $repo->saveTask(['code'=>$code,'name'=>'OPS','trigger_type'=>'manual','status'=>'active'], []);
    $baseTotal = (int) $pdo->query('SELECT count(*) FROM etl_run')->fetchColumn();
    $baseFailed = (int) $pdo->query("SELECT count(*) FROM etl_run WHERE status='failed'")->fetchColumn();
    // 造 5 条：3 success 2 failed
    foreach (['success','success','failed','success','failed'] as $i => $st) {
        $rid = 'ops_' . $suffix . '_' . $i;
        $id = $repo->startRun($tid, $rid, 1);
        $repo->finishRun($id, $st, ['rows_in'=>1,'rows_out'=>1,'elapsed_ms'=>100 + $i]);
    }
    // V1
    $ov = $ops->overview();
    $mine = null;
    foreach ($ov['by_fail_rate'] as $row) { if ($row['code'] === $code) { $mine = $row; } }
    $v1 = (int) $ov['total'] - $baseTotal >= 5 && (int) $ov['failed'] - $baseFailed >= 2
          && $mine && (int) $mine['total'] === 5 && (float) $mine['fail_pct'] === 40.0
          && !empty($ov['gantt']) && is_array($ov['dirty_rank']);
    ck('V1', '运维指标：失败率/排行/甘特从原始记录重算', $v1,
       'delta_total=' . ((int) $ov['total'] - $baseTotal) . ' mine=' . json_encode($mine) . ' p95=' . $ov['p95_ms']);

    // V2 通知节流
    $n1 = $ops->notifyFailure($code, 'ins_ops_' . $suffix, 'boom');
    $n2 = $ops->notifyFailure($code, 'ins_ops_' . $suffix, 'boom again');
    $cnt = (int) $pdo->query("SELECT count(*) FROM task_alert_log WHERE task_code='$code'")->fetchColumn();
    $v2 = $n1 === true && $n2 === false && $cnt === 1;
    ck('V2', '失败通知：同一实例只报一次', $v2, 'n1=' . var_export($n1,true) . ' n2=' . var_export($n2,true) . ' rows=' . $cnt);

    // V3 SLO：同任务再造 1 成功 1 失败（窗口内共 6 条，4 成功）
    $rid = 'ops_slo_' . $suffix;
    $id = $repo->startRun($tid, $rid, 1); $repo->finishRun($id, 'success', ['elapsed_ms'=>10]);
    $rid2 = 'ops_slo2_' . $suffix;
    $id2 = $repo->startRun($tid, $rid2, 1); $repo->finishRun($id2, 'failed', ['elapsed_ms'=>10]);
    $pdo->prepare('INSERT INTO slo_config(scope,code,target_pct,window_days) VALUES(?,?,?,?)')
        ->execute(['task', $code, 90, 7]);
    $slo = $ops->sloStatus('task', $code);
    $v3 = !empty($slo['configured']) && (int) $slo['runs'] === 7 && (int) $slo['success'] === 4
          && $slo['met'] === false && abs((float) $slo['error_budget'] - (0.1 * 7 - 3)) < 0.01
          && array_key_exists('freshness_sec', $slo);
    ck('V3', 'SLO：达标判定与错误预算可复现', $v3, 'slo=' . json_encode($slo));

    // V4 DDL：建临时表采集 → 加列 → detect 产生事件
    $probe = 'ops_ddl_' . $suffix;
    $pdo->exec("CREATE TABLE $probe(id int, v text)");
    $ops->captureDdl(false);
    $beforeEvents = (int) $pdo->query('SELECT count(*) FROM ddl_change_event')->fetchColumn();
    $pdo->exec("ALTER TABLE $probe ADD COLUMN extra text");
    $cap = $ops->captureDdl(true);
    $afterEvents = (int) $pdo->query("SELECT count(*) FROM ddl_change_event WHERE table_name='$probe' AND kind='add_column'")->fetchColumn();
    $v4 = $afterEvents === 1 && count($cap['changes']) >= 1;
    ck('V4', 'DDL 检测：加列触发 add_column 事件', $v4,
       'events_before=' . $beforeEvents . ' after=' . $afterEvents . ' changes=' . json_encode($cap['changes']));

    // V5 功能点注册 + 次级管理员 + 三级权限
    $fp = 'vf.feature.' . $suffix;
    $pdo->prepare('INSERT INTO feature_point(code,name,module,enabled) VALUES(?,?,?,1)')->execute([$fp,'VF','vfmod']);
    $allowedUser = FeatureGate::allowed($fp, 'u1', 'user');
    $denyUnknown = FeatureGate::allowed('never.registered.' . $suffix, 'u1', 'user');
    $pdo->prepare('INSERT INTO sub_admin(user_id,scope) VALUES(?,?)')->execute(['u2_' . $suffix, 'other_scope']);
    $denySub = FeatureGate::allowed($fp, 'u2_' . $suffix, 'subadmin');
    $pdo->prepare('INSERT INTO data_conn_perm(conn_code,user_id,level) VALUES(?,?,?)')->execute(['conn_' . $suffix, 'u3_' . $suffix, 'use']);
    $canUse = FeatureGate::can('conn_' . $suffix, 'u3_' . $suffix, 'user', 'use');
    $denyManage = FeatureGate::can('conn_' . $suffix, 'u3_' . $suffix, 'user', 'manage');
    $adminGrant = FeatureGate::can('conn_' . $suffix, 'admin_' . $suffix, 'admin', 'grant');
    $v5 = $allowedUser && !$denyUnknown && !$denySub && $canUse && !$denyManage && $adminGrant;
    ck('V5', '功能点注册/次级管理员/连接三级权限边界', $v5,
       json_encode(compact('allowedUser','denyUnknown','denySub','canUse','denyManage','adminGrant')));
} catch (Throwable $e) {
    ck('EX', '脚本异常', false, get_class($e) . ': ' . $e->getMessage());
} finally {
    try { $repo->deleteTask($code); } catch (Throwable $ignore) {}
    try { $pdo->exec("DELETE FROM task_alert_log WHERE task_code='$code'"); } catch (Throwable $ignore) {}
    try { $pdo->exec("DELETE FROM slo_config WHERE code='$code'"); } catch (Throwable $ignore) {}
    try { $pdo->exec("DROP TABLE IF EXISTS ops_ddl_$suffix"); } catch (Throwable $ignore) {}
    try { $pdo->exec("DELETE FROM ddl_change_event WHERE table_name LIKE 'ops_ddl_%'"); } catch (Throwable $ignore) {}
    try { $pdo->exec("DELETE FROM feature_point WHERE code LIKE 'vf.feature.%'"); } catch (Throwable $ignore) {}
    try { $pdo->exec("DELETE FROM sub_admin WHERE user_id LIKE 'u2_%'"); } catch (Throwable $ignore) {}
    try { $pdo->exec("DELETE FROM data_conn_perm WHERE conn_code LIKE 'conn_%'"); } catch (Throwable $ignore) {}
    try { $ops->captureDdl(false); } catch (Throwable $ignore) {}
}
$pass = 0;
foreach ($res as $r) {
    echo ($r['pass'] ? 'PASS ' : 'FAIL ') . $r['id'] . '  ' . $r['name'] . PHP_EOL;
    if ($r['pass']) { $pass++; }
    echo '     raw: ' . $r['raw'] . PHP_EOL;
}
echo 'RESULT ' . $pass . '/' . count($res) . ' ' . ($pass === count($res) ? 'ALL PASS' : 'HAS FAIL') . PHP_EOL;
exit($pass === count($res) ? 0 : 1);
