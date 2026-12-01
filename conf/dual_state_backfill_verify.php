<?php
/**
 * 铸实 · B6 双态发布 + B5 补数专项判据
 * V1 草稿隔离 / V2 发布生效 / V3 重复发布被拒 / V4 窗口补数幂等 / V5 边界拒绝
 * 全程临时任务 + 临时表，finally 清理，不污染生产。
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
$map = ConnectorFactory::map();
$scheduler = new Scheduler($repo, new PipelineRunner($repo, $map));
$suffix = date('YmdHis') . '_' . bin2hex(random_bytes(2));
$code = '__DSBF_' . $suffix;
$codeNoTc = '__DSBF_NTC_' . $suffix;
$fx = sys_get_temp_dir() . '/zs_dsbf_' . getmypid() . '.sqlite';
$tbl = 'public.dsbf_target';
$bfIds = [];
try {
    @unlink($fx);
    $s = new PDO('sqlite:' . $fx);
    $s->exec('CREATE TABLE items(id INTEGER PRIMARY KEY, name TEXT, last_change TEXT)');
    $s->exec("INSERT INTO items VALUES
        (1,'a','2026-11-20 01:00:00'),(2,'b','2026-11-20 02:00:00'),
        (3,'c','2026-11-20 03:00:00'),(4,'d','2026-11-25 01:00:00')");
    $s->exec('CREATE TABLE plain(id INTEGER PRIMARY KEY, name TEXT)');
    $s->exec("INSERT INTO plain VALUES(1,'x'),(2,'y')");
    unset($s);

    $pdo->exec("DROP TABLE IF EXISTS $tbl");
    $pdo->exec("CREATE TABLE $tbl(id INTEGER PRIMARY KEY, name TEXT, last_change TEXT)");
    $steps = [
        ['seq'=>1, 'type'=>'extract', 'name'=>'E', 'config'=>['connector'=>'sqlite','time_column'=>'last_change',
            'config'=>['path'=>$fx,'table'=>'items']], 'depends_on'=>[]],
        ['seq'=>2, 'type'=>'load', 'name'=>'L', 'config'=>['target'=>'pg:'.$tbl,'write_mode'=>'upsert','pk'=>['id']], 'depends_on'=>[1]],
    ];
    $repo->saveTask(['code'=>$code,'name'=>'ORIGINAL','trigger_type'=>'manual','status'=>'active'], $steps);
    $before = $repo->getTask($code);
    $beforeSteps = count($repo->getSteps((int) $before['id']));

    // V1 草稿隔离
    $draftSteps = $steps;
    $draftSteps[] = ['seq'=>3, 'type'=>'script', 'name'=>'S', 'config'=>['code'=>''], 'depends_on'=>[2]];
    $repo->saveDraft($code, ['code'=>$code,'name'=>'DRAFT_EDIT','trigger_type'=>'manual','status'=>'active'], $draftSteps);
    $after = $repo->getTask($code);
    $d = $repo->getDraft($code);
    $v1 = $after['name'] === 'ORIGINAL' && (int) $after['version'] === (int) $before['version']
          && $after['updated_at'] === $before['updated_at']
          && count($repo->getSteps((int) $after['id'])) === $beforeSteps
          && ($d['task']['name'] ?? '') === 'DRAFT_EDIT' && count($d['steps']) === 3;
    ck('V1', '草稿隔离：saveDraft 后生产零变化', $v1,
       'prod_name=' . $after['name'] . ' prod_ver=' . $after['version'] . ' draft_name=' . ($d['task']['name'] ?? '') . ' draft_steps=' . count($d['steps']));

    // V2 发布生效
    $pub = $repo->publishDraft($code, 'verify', 'V2');
    $prod = $repo->getTask($code);
    $logs = $pdo->query("SELECT * FROM etl_publish_log WHERE task_code='$code'")->fetchAll(PDO::FETCH_ASSOC);
    $v2 = !empty($pub['ok']) && $prod['name'] === 'DRAFT_EDIT'
          && (int) $prod['version'] === (int) $before['version'] + 1
          && count($repo->getSteps((int) $prod['id'])) === 3 && count($logs) === 1
          && ($d['status'] ?? '') === 'draft';
    ck('V2', '发布生效：草稿提升到生产且版本递增', $v2,
       'pub=' . json_encode($pub) . ' prod_name=' . $prod['name'] . ' ver=' . $prod['version'] . ' steps=' . count($repo->getSteps((int) $prod['id'])) . ' logs=' . count($logs));

    // V3 重复发布被拒
    $again = $repo->publishDraft($code, 'verify', 'V3');
    $prod2 = $repo->getTask($code);
    $v3 = empty($again['ok']) && (int) $prod2['version'] === (int) $prod['version'];
    ck('V3', '重复发布被拒且版本不变', $v3, 'again=' . json_encode($again) . ' ver=' . $prod2['version']);

    // V4 窗口补数幂等（跑两次）
    $win = ['start'=>'2026-11-20 00:00:00', 'end'=>'2026-11-20 23:59:59'];
    $snaps = []; $bfResults = [];
    for ($i=0; $i<2; $i++) {
        $r = $scheduler->backfill($code, $win['start'], $win['end']);
        $bfResults[] = $r;
        $bfIds[] = (int) ($r['id'] ?? 0);
        $rows = $pdo->query("SELECT id,name,last_change FROM $tbl ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        $snaps[] = ['count'=>count($rows), 'hash'=>md5(json_encode($rows))];
    }
    $v4 = !empty($bfResults[0]['ok']) && !empty($bfResults[1]['ok'])
          && (int) $bfResults[0]['rows_in'] === 3 && (int) $bfResults[1]['rows_in'] === 3
          && $snaps[0]['count'] === 3 && $snaps[0]['hash'] === $snaps[1]['hash'];
    ck('V4', '窗口补数：只取窗口内 3 行且重跑 hash 不变', $v4,
       'runs=' . json_encode($bfResults) . ' snaps=' . json_encode($snaps));

    // V5 边界拒绝：非法窗口 + 无时间列任务
    $badOrder = EtlRepository::validWindow('2026-11-21 00:00:00', '2026-11-20 00:00:00');
    $badSpan = EtlRepository::validWindow('2025-01-01 00:00:00', '2027-01-01 00:00:00');
    $stepsNtc = [
        ['seq'=>1, 'type'=>'extract', 'name'=>'E', 'config'=>['connector'=>'sqlite','config'=>['path'=>$fx,'table'=>'plain']], 'depends_on'=>[]],
        ['seq'=>2, 'type'=>'load', 'name'=>'L', 'config'=>['target'=>'pg:'.$tbl,'write_mode'=>'upsert','pk'=>['id']], 'depends_on'=>[1]],
    ];
    $repo->saveTask(['code'=>$codeNoTc,'name'=>'NTC','trigger_type'=>'manual','status'=>'active'], $stepsNtc);
    $rNtc = $scheduler->backfill($codeNoTc, $win['start'], $win['end']);
    $bfIds[] = (int) ($rNtc['id'] ?? 0);
    $v5 = $badOrder !== null && $badSpan !== null && empty($rNtc['ok'])
          && str_contains((string) ($rNtc['error'] ?? ''), '时间列');
    ck('V5', '边界拒绝：倒序/超跨度/无时间列均被拒', $v5,
       'order=' . $badOrder . ' span=' . $badSpan . ' ntc=' . json_encode($rNtc));
} catch (Throwable $e) {
    ck('EX', '脚本异常', false, get_class($e) . ': ' . $e->getMessage());
} finally {
    try { $pdo->exec("DROP TABLE IF EXISTS $tbl"); } catch (Throwable $ignore) {}
    foreach ([$code, $codeNoTc] as $c) { try { $repo->deleteTask($c); } catch (Throwable $ignore) {} }
    try { $pdo->exec("DELETE FROM etl_task_draft WHERE task_code IN ('$code','$codeNoTc')"); } catch (Throwable $ignore) {}
    try { $pdo->exec("DELETE FROM etl_publish_log WHERE task_code IN ('$code','$codeNoTc')"); } catch (Throwable $ignore) {}
    if ($bfIds) { try { $pdo->exec('DELETE FROM etl_backfill WHERE id IN (' . implode(',', array_filter($bfIds)) . ')'); } catch (Throwable $ignore) {} }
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
