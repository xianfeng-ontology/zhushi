<?php
/**
 * 铸实 · 质量门禁专项判据（C2 / FDL doc-978）
 *   PRE 上游强规则失败落 open+error 问题
 *   V1  上游 open 问题存在 → 下游 startNow 被拒，且不产生 etl_run
 *   V2  关闭上游问题后 → 下游可正常派发，etl_run 产生
 *   V3  未配置门禁的存量任务 → 行为不变（零回归）
 * 全程临时任务 + 临时 issue + 临时表，finally 清理。
 */
$base = dirname(__DIR__);
require_once $base . '/core/Database.php';
require_once $base . '/app/Etl/EtlRepository.php';
require_once $base . '/app/Etl/PipelineRunner.php';
require_once $base . '/app/Scheduler/InstanceState.php';
require_once $base . '/app/Scheduler/CronParser.php';
require_once $base . '/app/Scheduler/Scheduler.php';
require_once $base . '/app/Etl/ConnectorFactory.php';
require_once $base . '/app/Connectors/ConnectorInterface.php';
require_once $base . '/app/Connectors/ConnectorTrait.php';
require_once $base . '/app/Connectors/DataSourceTypes.php';
require_once $base . '/app/Connectors/DbSourceConnector.php';

use App\Etl\EtlRepository;
use App\Etl\PipelineRunner;
use App\Etl\ConnectorFactory;
use App\Scheduler\Scheduler;

$res = [];
function ck(string $id, string $name, bool $pass, string $raw): void {
    global $res; $res[] = compact('id', 'name', 'pass', 'raw');
}
function runCount(PDO $pdo, int $taskId): int {
    $q = $pdo->prepare('SELECT count(*) FROM etl_run WHERE task_id=?');
    $q->execute([$taskId]);
    return (int) $q->fetchColumn();
}

$pdo = Database::pdo();
$repo = new EtlRepository();
$runner = new PipelineRunner($repo, ConnectorFactory::map());
$sched = new Scheduler($repo, $runner);
$fx = sys_get_temp_dir() . '/zs_dqgate_' . getmypid() . '.sqlite';
$codes = []; $issueIds = []; $tables = [];
try {
    @unlink($fx);
    $s = new PDO('sqlite:' . $fx);
    $s->exec('CREATE TABLE items(id INTEGER PRIMARY KEY, v TEXT)');
    $s->exec("INSERT INTO items VALUES(1,'')"); // 空值触发 not_null 强规则
    unset($s);
    $extract = ['seq'=>1,'type'=>'extract','name'=>'E','config'=>['connector'=>'sqlite','config'=>['path'=>$fx,'table'=>'items']],'depends_on'=>[]];

    // ── 上游质量任务 Q：extract + dq(强规则 not_null) ──
    $qCode = '__DQG_Q_' . date('YmdHis') . '_' . bin2hex(random_bytes(2));
    $codes[] = $qCode;
    $repo->saveTask(['code'=>$qCode,'name'=>'GateQuality','trigger_type'=>'manual','status'=>'active'], [
        $extract,
        ['seq'=>2,'type'=>'dq','name'=>'Q','config'=>['inline'=>[
            ['field'=>'v','rule_type'=>'not_null','threshold'=>'','severity'=>'error','strength'=>'strong'],
        ]],'depends_on'=>[1]],
    ]);
    $qRun = $runner->run($qCode, ['run_id'=>'dqg_q_0']);
    $qId = (int) $repo->getTask($qCode)['id'];
    $open = $repo->listIssues($qId, 'open', 500);
    foreach ($open as $iss) { $issueIds[] = (int) $iss['id']; }
    ck('PRE', '上游强规则失败落 open+error 问题', !empty($open) && empty($qRun['ok']),
       'issues=' . count($open) . ' qblocked=' . var_export(empty($qRun['ok']), true));

    // ── 下游任务 D：extract + load，配置 gate=Q ──
    $dCode = '__DQG_D_' . date('YmdHis') . '_' . bin2hex(random_bytes(2));
    $codes[] = $dCode;
    $tbl = 'public.dqg_target';
    $tables[] = $tbl;
    $pdo->exec("DROP TABLE IF EXISTS $tbl");
    $pdo->exec("CREATE TABLE $tbl(id INTEGER PRIMARY KEY, v TEXT)");
    $repo->saveTask(['code'=>$dCode,'name'=>'GateDown','trigger_type'=>'manual','status'=>'active',
                     'dq_gate_task'=>$qCode,'dq_gate_window_min'=>60], [
        $extract,
        ['seq'=>2,'type'=>'load','name'=>'L','config'=>['target'=>'pg:'.$tbl,'write_mode'=>'upsert','pk'=>['id']],'depends_on'=>[1]],
    ]);
    $dId = (int) $repo->getTask($dCode)['id'];

    // V1：gateBlocked 判定 + startNow 被拒 + 无 etl_run
    $g = $repo->gateBlocked($dCode);
    $before = runCount($pdo, $dId);
    $r1 = $sched->startNow($dCode, 'manual');
    $after = runCount($pdo, $dId);
    ck('V1', '上游 open 强规则问题 → 下游被拒且无 etl_run',
       $g['blocked'] && empty($r1['ok']) && str_contains((string)($r1['error'] ?? ''), '质量门禁') && $before === $after,
       'blocked=' . var_export($g['blocked'],true) . ' issues=' . $g['issues'] .
       ' ok=' . var_export(empty($r1['ok']),true) . ' runs=' . $before . '->' . $after . ' err=' . ($r1['error'] ?? ''));

    // V2：关闭上游问题 → 下游可派发 + etl_run 产生
    foreach ($issueIds as $iid) { $repo->closeIssue($iid, 'resolved'); }
    $g2 = $repo->gateBlocked($dCode);
    $r2 = $sched->startNow($dCode, 'manual');
    $after2 = runCount($pdo, $dId);
    ck('V2', '关闭上游问题后下游正常派发 + etl_run 产生',
       !$g2['blocked'] && !empty($r2['ok']) && $after2 > $after,
       'blocked=' . var_export($g2['blocked'],true) . ' ok=' . var_export(!empty($r2['ok']),true) .
       ' runs=' . $after . '->' . $after2 . ' err=' . ($r2['error'] ?? ''));

    // V3：无门禁任务行为不变
    $nCode = '__DQG_N_' . date('YmdHis') . '_' . bin2hex(random_bytes(2));
    $codes[] = $nCode;
    $tbl2 = 'public.dqg_target2';
    $tables[] = $tbl2;
    $pdo->exec("DROP TABLE IF EXISTS $tbl2");
    $pdo->exec("CREATE TABLE $tbl2(id INTEGER PRIMARY KEY, v TEXT)");
    $repo->saveTask(['code'=>$nCode,'name'=>'NoGate','trigger_type'=>'manual','status'=>'active'], [
        $extract,
        ['seq'=>2,'type'=>'load','name'=>'L','config'=>['target'=>'pg:'.$tbl2,'write_mode'=>'upsert','pk'=>['id']],'depends_on'=>[1]],
    ]);
    $gn = $repo->gateBlocked($nCode);
    $rn = $sched->startNow($nCode, 'manual');
    ck('V3', '未配门禁的存量任务行为不变',
       !$gn['blocked'] && !empty($rn['ok']),
       'blocked=' . var_export($gn['blocked'],true) . ' ok=' . var_export(!empty($rn['ok']),true));
} catch (Throwable $e) {
    ck('EX', '脚本异常', false, get_class($e) . ': ' . $e->getMessage());
} finally {
    foreach ($tables as $t) { try { $pdo->exec("DROP TABLE IF EXISTS $t"); } catch (Throwable $ignore) {} }
    foreach ($issueIds as $iid) { try { $pdo->exec("DELETE FROM dq_issue WHERE id=$iid"); } catch (Throwable $ignore) {} }
    foreach ($codes as $c) { try { $repo->deleteTask($c); } catch (Throwable $ignore) {} }
    @unlink($fx);
}

$pass = 0;
foreach ($res as $r) {
    echo ($r['pass'] ? 'PASS' : 'FAIL'), '  ', $r['id'], '  ', $r['name'], "\n", '        raw: ', $r['raw'], "\n";
    if ($r['pass']) $pass++;
}
echo "\nRESULT PASS=$pass FAIL=" . (count($res) - $pass) . "\n";
exit($pass === count($res) ? 0 : 1);
