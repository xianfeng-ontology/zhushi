<?php
/**
 * 铸实 · B4 容错重跑 + B7 并发控制专项判据
 * V1 失败自动重跑 / V2 超时中断 / V3 kill 协作中止 / V4 并发闸门 / V5 优先级
 */
$base = dirname(__DIR__);
require_once $base . '/core/Database.php';
require_once $base . '/app/Etl/EtlRepository.php';
require_once $base . '/app/Etl/PipelineRunner.php';
require_once $base . '/app/Etl/ConnectorFactory.php';
require_once $base . '/app/Scheduler/InstanceState.php';
require_once $base . '/app/Scheduler/CronParser.php';
require_once $base . '/app/Scheduler/Scheduler.php';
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
$pdo = Database::pdo();
$repo = new EtlRepository();
$runner = new PipelineRunner($repo, ConnectorFactory::map());
$scheduler = new Scheduler($repo, $runner);
$suffix = date('YmdHis') . '_' . bin2hex(random_bytes(2));
$codes = [];
$fx = sys_get_temp_dir() . '/zs_fc_' . getmypid() . '.sqlite';
$tbl = 'public.fc_target';
try {
    @unlink($fx);
    $s = new PDO('sqlite:' . $fx);
    $s->exec('CREATE TABLE items(id INTEGER PRIMARY KEY, name TEXT)');
    $s->exec("INSERT INTO items VALUES(1,'a')");
    unset($s);
    $pdo->exec("DROP TABLE IF EXISTS $tbl");
    $pdo->exec("CREATE TABLE $tbl(id INTEGER PRIMARY KEY, name TEXT)");

    $okSteps = [
        ['seq'=>1, 'type'=>'extract', 'name'=>'E', 'config'=>['connector'=>'sqlite','config'=>['path'=>$fx,'table'=>'items']], 'depends_on'=>[]],
        ['seq'=>2, 'type'=>'load', 'name'=>'L', 'config'=>['target'=>'pg:'.$tbl,'write_mode'=>'upsert','pk'=>['id']], 'depends_on'=>[1]],
    ];

    // V1 失败自动重跑：未知连接器必失败，max_attempts=3
    $failCode = '__FC_FAIL_' . $suffix; $codes[] = $failCode;
    $repo->saveTask(['code'=>$failCode,'name'=>'FAIL','trigger_type'=>'manual','status'=>'active','priority'=>0],
        [['seq'=>1,'type'=>'extract','name'=>'BAD','config'=>['connector'=>'__NO_SUCH__'],'depends_on'=>[]]]);
    $repo->setTaskSchedule($failCode, 1, '* * * * *', 3, 30);
    $now = new DateTimeImmutable();
    $out1 = $scheduler->tick($now);
    $insts = $repo->listInstances((int) $repo->getTask($failCode)['id'], null, 10);
    $retries = $repo->listRetries($insts[0]['instance_id'] ?? '__NONE__');
    $v1 = count($insts) === 1 && (int) $insts[0]['attempt'] === 3
          && $insts[0]['status'] === 'failed' && count($retries) === 2;
    ck('V1', '失败自动重跑：2 次重跑留痕且终态 failed', $v1,
       'inst=' . json_encode($insts[0] ?? null) . ' retries=' . count($retries) . ' tick=' . json_encode($out1['dispatched']));

    $repo->setTaskSchedule($failCode, 0, '', 3, 30); // 停用，避免干扰后续 V4/V5

    // V2 超时中断：script 用 sleep(2) + timeout_sec=1
    $toCode = '__FC_TO_' . $suffix; $codes[] = $toCode;
    $toSteps = $okSteps;
    $toSteps[1] = ['seq'=>2,'type'=>'script','name'=>'S','config'=>['code'=>'sleep(2)'],'depends_on'=>[1]];
    $repo->saveTask(['code'=>$toCode,'name'=>'TIMEOUT','trigger_type'=>'manual','status'=>'active'], $toSteps);
    $r2 = $runner->run($toCode, ['run_id'=>'fc_to_'.$suffix, 'timeout_sec'=>1]);
    $v2 = empty($r2['ok']) && str_contains((string) ($r2['error'] ?? ''), '超时');
    ck('V2', '超时中断：超过 timeout_sec 即失败', $v2, 'r=' . json_encode($r2));

    // V3 kill 协作中止：实例置 killed 后 runner 提前退出，目标 0 写入
    $killCode = '__FC_KILL_' . $suffix; $codes[] = $killCode;
    $repo->saveTask(['code'=>$killCode,'name'=>'KILL','trigger_type'=>'manual','status'=>'active'], $okSteps);
    [$kInst] = $repo->dispatchInstance((int) $repo->getTask($killCode)['id'], date('Y-m-d H:i:s'), 'api', 'fc_kill_'.$suffix, 'running');
    $repo->transitInstance($kInst['instance_id'], 'killed');
    $pdo->exec("TRUNCATE TABLE $tbl");
    $r3 = $runner->run($killCode, ['run_id'=>'fc_k3_'.$suffix, 'instance_id'=>$kInst['instance_id']]);
    $written = (int) $pdo->query("SELECT count(*) FROM $tbl")->fetchColumn();
    $v3 = empty($r3['ok']) && str_contains((string) ($r3['error'] ?? ''), 'killed') && $written === 0;
    ck('V3', 'kill 协作中止：后续步骤不执行', $v3, 'err=' . ($r3['error'] ?? '') . ' written=' . $written);

    // V4 并发闸门：global=1 且已有 running 实例，两个到期任务均被拒（不超跑）
    // 说明：当前执行器为同步模型，闸门在派发前检查；异步常驻守护是后续边界，不假验。
    $pdo->exec("UPDATE etl_concurrency SET max_parallel=1 WHERE scope='global'");
    $pdo->exec("TRUNCATE TABLE etl_instance");
    $pdo->exec("TRUNCATE TABLE etl_run");
    $a = '__FC_A_' . $suffix; $b = '__FC_B_' . $suffix; $codes[] = $a; $codes[] = $b;
    $repo->saveTask(['code'=>$a,'name'=>'A','trigger_type'=>'manual','status'=>'active','priority'=>1], $okSteps);
    $repo->saveTask(['code'=>$b,'name'=>'B','trigger_type'=>'manual','status'=>'active','priority'=>10], $okSteps);
    // 加慢步骤让实例在执行期间保持 running，才能实证并发闸门（同步执行器边界）
    $slowSteps = $okSteps;
    $slowSteps[] = ['seq'=>3,'type'=>'script','name'=>'SLOW','config'=>['code'=>'sleep(1)'],'depends_on'=>[2]];
    $repo->saveTask(['code'=>$a,'name'=>'A','trigger_type'=>'manual','status'=>'active','priority'=>1], $slowSteps);
    $repo->saveTask(['code'=>$b,'name'=>'B','trigger_type'=>'manual','status'=>'active','priority'=>10], $slowSteps);
    $repo->setTaskSchedule($a, 1, '* * * * *', 1, 30);
    $repo->setTaskSchedule($b, 1, '* * * * *', 1, 30);
    [$holder] = $repo->dispatchInstance((int) $repo->getTask($a)['id'], '2000-01-01 00:00:00', 'api', 'fc_holder_'.$suffix, 'running');
    $csBlocked = $repo->concurrencyStatus((int) $repo->getTask($a)['id']);
    $out4 = $scheduler->tick(new DateTimeImmutable('2026-11-22 13:00:00'));
    $lim = array_values(array_filter($out4['skipped'], fn($x) => ($x['reason'] ?? '') === 'concurrency_limit'));
    $v4 = $csBlocked['allowed'] === false && $csBlocked['reason'] === 'global_limit'
          && count($out4['dispatched']) === 0 && count($lim) === 2;
    ck('V4', '并发闸门：达上限时拒绝派发（不超跑）', $v4,
       'status=' . json_encode($csBlocked) . ' dispatched=' . json_encode($out4['dispatched']) . ' limited=' . count($lim));

    // V5 优先级：dry-run 验证派发顺序，高优先级在前（不产生实例）
    $pdo->exec("UPDATE etl_concurrency SET max_parallel=4 WHERE scope='global'");
    $pdo->exec("TRUNCATE TABLE etl_instance");
    $pdo->exec("TRUNCATE TABLE etl_run");
    $out5 = $scheduler->tick(new DateTimeImmutable('2026-11-22 14:00:00'), true);
    $codesOut = array_column($out5['dispatched'], 'code');
    $v5 = count($codesOut) === 2 && $codesOut[0] === $b && $codesOut[1] === $a;
    ck('V5', '优先级：priority=10 的任务先派发', $v5, 'dispatched=' . json_encode($out5['dispatched']));
} catch (Throwable $e) {
    ck('EX', '脚本异常', false, get_class($e) . ': ' . $e->getMessage());
} finally {
    $pdo->exec("UPDATE etl_concurrency SET max_parallel=4 WHERE scope='global'");
    try { $pdo->exec("DROP TABLE IF EXISTS $tbl"); } catch (Throwable $ignore) {}
    foreach ($codes as $c) { try { $repo->deleteTask($c); } catch (Throwable $ignore) {} }
    try { $pdo->exec("DELETE FROM etl_retry_log WHERE instance_id LIKE 'fc_%'"); } catch (Throwable $ignore) {}
    @unlink($fx);
}
$pass = 0;
foreach ($res as $r) {
    echo ($r['pass'] ? 'PASS ' : 'FAIL ') . $r['id'] . '  ' . $r['name'] . PHP_EOL;
    if ($r['pass']) { $pass++; }
    echo '     raw: ' . $r['raw'] . PHP_EOL;
}
echo 'RESULT ' . $pass . '/' . count($res) . ' ' . ($pass === count($res) ? 'ALL PASS' : 'HAS FAIL') . PHP_EOL;
exit($pass === count($res) ? 0 : 1);
