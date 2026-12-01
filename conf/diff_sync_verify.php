<?php
/**
 * 铸实 · 比对更新专项判据（FDL doc-456）
 * V1 三类 diff / V2 应用落库 / V3 二次 diff 为空（幂等） / V4 流水线步骤端到端 / V5 dry-run 零写
 */
$base = dirname(__DIR__);
require_once $base . '/core/Database.php';
require_once $base . '/app/Etl/EtlRepository.php';
require_once $base . '/app/Etl/DiffSyncService.php';
require_once $base . '/app/Etl/ConnectorFactory.php';
require_once $base . '/app/Etl/PipelineRunner.php';
require_once $base . '/app/Connectors/ConnectorInterface.php';
require_once $base . '/app/Connectors/ConnectorTrait.php';
require_once $base . '/app/Connectors/DataSourceTypes.php';
require_once $base . '/app/Connectors/DbSourceConnector.php';

use App\Etl\DiffSyncService;
use App\Etl\EtlRepository;
use App\Etl\ConnectorFactory;
use App\Etl\PipelineRunner;

$res = [];
function ck(string $id, string $name, bool $pass, string $raw): void {
    global $res; $res[] = compact('id', 'name', 'pass', 'raw');
}
$pdo = Database::pdo();
$svc = new DiffSyncService($pdo);
$tbl = 'public.ds_verify_target';
$suffix = strtolower(bin2hex(random_bytes(3)));
$code = '__DS_' . $suffix;
$fx = sys_get_temp_dir() . '/zs_ds_' . getmypid() . '.sqlite';
try {
    $pdo->exec("DROP TABLE IF EXISTS $tbl");
    $pdo->exec("CREATE TABLE $tbl(id INTEGER PRIMARY KEY, name TEXT, v TEXT)");
    $src = [['id'=>1,'name'=>'a','v'=>'1'], ['id'=>2,'name'=>'b','v'=>'NEW'], ['id'=>3,'name'=>'c','v'=>'3']];
    $tgt0 = [['id'=>1,'name'=>'a','v'=>'1'], ['id'=>2,'name'=>'b','v'=>'OLD'], ['id'=>9,'name'=>'z','v'=>'9']];
    foreach ($tgt0 as $r) {
        $pdo->prepare("INSERT INTO $tbl(id,name,v) VALUES(?,?,?)")->execute([$r['id'],$r['name'],$r['v']]);
    }

    $d = $svc->compute($src, $tgt0, ['id']);
    $v1 = count($d['insert']) === 1 && count($d['update']) === 1 && count($d['delete']) === 1
          && $d['insert'][0]['row']['id'] == 3 && $d['update'][0]['row']['v'] === 'NEW'
          && $d['delete'][0]['row']['id'] == 9;
    ck('V1', '按主键计算 insert/update/delete 三类变更', $v1, json_encode($d));

    $st = $svc->run($code, 'sqlite.items', $tbl, $src, $tgt0, ['id'], false);
    $after = $pdo->query("SELECT id,name,v FROM $tbl ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    $logs = (int) $pdo->query("SELECT count(*) FROM diff_run WHERE task_code='$code'")->fetchColumn();
    $v2 = !empty($st['ok']) && $after === $src && $logs === 1;
    ck('V2', '应用变更：目标表与源逐行一致且留痕', $v2,
       'stat=' . json_encode($st['stat']) . ' after=' . json_encode($after) . ' logs=' . $logs);

    $d2 = $svc->compute($src, $after, ['id']);
    $v3 = !array_filter($d2);
    ck('V3', '二次比对三类变更全空（幂等）', $v3, json_encode($d2));

    // V4 流水线步骤：extract(sqlite) + diff_sync，两次运行结果不变
    @unlink($fx);
    $s = new PDO('sqlite:' . $fx);
    $s->exec('CREATE TABLE items(id INTEGER PRIMARY KEY, name TEXT, v TEXT)');
    foreach ($src as $r) {
        $s->prepare('INSERT INTO items(id,name,v) VALUES(?,?,?)')->execute([$r['id'],$r['name'],$r['v']]);
    }
    unset($s);
    $repo = new EtlRepository($pdo);
    $steps = [
        ['seq'=>1,'type'=>'extract','name'=>'E','config'=>['connector'=>'sqlite','config'=>['path'=>$fx,'table'=>'items']],'depends_on'=>[]],
        ['seq'=>2,'type'=>'diff_sync','name'=>'D','config'=>['target'=>'pg:'.$tbl,'pk'=>['id'],'task_code'=>$code],'depends_on'=>[1]],
    ];
    $repo->saveTask(['code'=>$code,'name'=>'DS','trigger_type'=>'manual','status'=>'active'], $steps);
    $runner = new PipelineRunner($repo, ConnectorFactory::map());
    $r1 = $runner->run($code, ['run_id'=>'ds_pipeline_1']);
    $snap1 = md5(json_encode($pdo->query("SELECT * FROM $tbl ORDER BY id")->fetchAll(PDO::FETCH_ASSOC)));
    $r2 = $runner->run($code, ['run_id'=>'ds_pipeline_2']);
    $snap2 = md5(json_encode($pdo->query("SELECT * FROM $tbl ORDER BY id")->fetchAll(PDO::FETCH_ASSOC)));
    $v4 = !empty($r1['ok']) && !empty($r2['ok']) && $snap1 === $snap2;
    ck('V4', '流水线 diff_sync 步骤端到端且重跑 hash 不变', $v4,
       'r1=' . json_encode($r1['steps'][1]['result'] ?? null) . ' r2=' . json_encode($r2['steps'][1]['result'] ?? null) .
       ' hash=' . $snap1 . '/' . $snap2);

    // V5 dry-run 不写
    $pdo->exec("DELETE FROM $tbl WHERE id=3");
    $drySt = $svc->run($code, 'sqlite.items', $tbl, $src, $pdo->query("SELECT * FROM $tbl")->fetchAll(PDO::FETCH_ASSOC), ['id'], true);
    $cnt = (int) $pdo->query("SELECT count(*) FROM $tbl WHERE id=3")->fetchColumn();
    $v5 = (int) $drySt['stat']['insert'] === 1 && $cnt === 0;
    ck('V5', 'dry-run：统计变更但零写入', $v5, 'stat=' . json_encode($drySt['stat']) . ' id3=' . $cnt);
} catch (Throwable $e) {
    ck('EX', '脚本异常', false, get_class($e) . ': ' . $e->getMessage());
} finally {
    try { $pdo->exec("DROP TABLE IF EXISTS $tbl"); } catch (Throwable $ignore) {}
    try { $pdo->exec("DELETE FROM diff_run WHERE task_code='$code'"); } catch (Throwable $ignore) {}
    try { (new EtlRepository($pdo))->deleteTask($code); } catch (Throwable $ignore) {}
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
