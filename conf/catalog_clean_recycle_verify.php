<?php
/**
 * 铸实 · C4 库表字典 + C5 全局清洗 + C7 回收站专项判据
 * V1 字典与系统目录一致 / V2 全局清洗可复现 / V3 软删还原一致 / V4 超期拒绝还原
 */
$base = dirname(__DIR__);
require_once $base . '/core/Database.php';
require_once $base . '/app/Etl/EtlRepository.php';
require_once $base . '/app/Etl/PipelineRunner.php';
require_once $base . '/app/Etl/ConnectorFactory.php';
require_once $base . '/app/Connectors/ConnectorInterface.php';
require_once $base . '/app/Connectors/ConnectorTrait.php';
require_once $base . '/app/Connectors/DataSourceTypes.php';
require_once $base . '/app/Connectors/DbSourceConnector.php';

use App\Etl\EtlRepository;
use App\Etl\PipelineRunner;
use App\Etl\ConnectorFactory;

$res = [];
function ck(string $id, string $name, bool $pass, string $raw): void {
    global $res; $res[] = compact('id', 'name', 'pass', 'raw');
}
$pdo = Database::pdo();
$repo = new EtlRepository();
$runner = new PipelineRunner($repo, ConnectorFactory::map());
$suffix = date('YmdHis') . '_' . bin2hex(random_bytes(2));
$probe = 'zs_catalog_probe';
$fx = sys_get_temp_dir() . '/zs_ccr_' . getmypid() . '.sqlite';
$tbl = 'public.ccr_target';
$codes = []; $cleanIds = []; $recycleIds = [];
try {
    // V1 库表字典：建临时表 → 采集 → 加列 → 再采集 → 与 information_schema 一致
    $pdo->exec("DROP TABLE IF EXISTS $probe");
    $pdo->exec("CREATE TABLE $probe(id INTEGER PRIMARY KEY, v TEXT)");
    $repo->captureCatalog();
    $cols1 = array_column($repo->listCatalog($probe), 'column_name');
    $pdo->exec("ALTER TABLE $probe ADD COLUMN extra TEXT");
    $repo->captureCatalog();
    $cols = $repo->listCatalog($probe);
    $cols2 = array_column($cols, 'column_name');
    $live = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema='public' AND table_name='$probe' ORDER BY ordinal_position")->fetchAll(PDO::FETCH_COLUMN);
    $v1 = !in_array('extra', $cols1, true) && in_array('extra', $cols2, true) && $cols2 === $live && count($cols) === count($live);
    ck('V1', '库表字典：采集结果与 PG 系统目录逐列一致', $v1,
       'before=' . json_encode($cols1) . ' after=' . json_encode($cols2) . ' live=' . json_encode($live));

    // V2 全局清洗：trim + replace + upper，两次结果 hash 不变
    @unlink($fx);
    $s = new PDO('sqlite:' . $fx);
    $s->exec('CREATE TABLE items(id INTEGER PRIMARY KEY, name TEXT)');
    $s->exec("INSERT INTO items VALUES(1,'  foo  '),(2,' bar ')");
    unset($s);
    $pdo->exec("DROP TABLE IF EXISTS $tbl");
    $pdo->exec("CREATE TABLE $tbl(id INTEGER PRIMARY KEY, name TEXT)");
    $cleanIds[] = $repo->saveCleanRule(['name'=>'trim','scope_table'=>'ccr_target','field'=>'name','op'=>'trim','priority'=>10]);
    $cleanIds[] = $repo->saveCleanRule(['name'=>'up','scope_table'=>'ccr_target','field'=>'name','op'=>'upper','priority'=>5]);
    $code = '__CCR_CLEAN_' . $suffix; $codes[] = $code;
    $steps = [
        ['seq'=>1,'type'=>'extract','name'=>'E','config'=>['connector'=>'sqlite','config'=>['path'=>$fx,'table'=>'items']],'depends_on'=>[]],
        ['seq'=>2,'type'=>'clean','name'=>'C','config'=>['scope_table'=>'ccr_target'],'depends_on'=>[1]],
        ['seq'=>3,'type'=>'load','name'=>'L','config'=>['target'=>'pg:'.$tbl,'write_mode'=>'upsert','pk'=>['id']],'depends_on'=>[2]],
    ];
    $repo->saveTask(['code'=>$code,'name'=>'CLEAN','trigger_type'=>'manual','status'=>'active'], $steps);
    $hashes = [];
    for ($i=0; $i<2; $i++) {
        $r = $runner->run($code, ['run_id'=>'ccr_clean_'.$suffix.'_'.$i]);
        $rows = $pdo->query("SELECT id,name FROM $tbl ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        $hashes[] = md5(json_encode($rows));
    }
    $names = array_column($pdo->query("SELECT name FROM $tbl ORDER BY id")->fetchAll(PDO::FETCH_ASSOC), 'name');
    $v2 = !empty($r['ok']) && $names === ['FOO','BAR'] && $hashes[0] === $hashes[1];
    ck('V2', '全局清洗：trim+upper 生效且重跑 hash 不变', $v2,
       'names=' . json_encode($names) . ' hashes=' . json_encode($hashes) . ' err=' . ($r['error'] ?? ''));

    // V3 回收站：软删 → 不可见 → 还原 → 名称/步骤/规则逐字段一致
    $rcCode = '__CCR_RC_' . $suffix; $codes[] = $rcCode;
    $rcSteps = [['seq'=>1,'type'=>'extract','name'=>'E','config'=>['connector'=>'sqlite','config'=>['path'=>$fx,'table'=>'items']],'depends_on'=>[]]];
    $repo->saveTask(['code'=>$rcCode,'name'=>'RC_ORIGINAL','trigger_type'=>'manual','status'=>'active'], $rcSteps);
    $repo->saveRule(['task_id'=>(int) $repo->getTask($rcCode)['id'],'field'=>'name','rule_type'=>'not_null','severity'=>'warn']);
    $orig = $repo->getTask($rcCode);
    $origSteps = $repo->getSteps((int) $orig['id']);
    $origRules = $repo->getRules((int) $orig['id']);
    $del = $repo->softDeleteTask($rcCode, 'verify');
    $recycleIds[] = (int) ($del['id'] ?? 0);
    $gone = $repo->getTask($rcCode) === null;
    $rest = $repo->restoreRecycle((int) ($del['id'] ?? 0));
    $back = $repo->getTask($rcCode);
    $again = $repo->restoreRecycle((int) ($del['id'] ?? 0));
    $v3 = $gone && !empty($rest['ok']) && $back && $back['name'] === 'RC_ORIGINAL'
          && count($repo->getSteps((int) $back['id'])) === count($origSteps)
          && count($repo->getRules((int) $back['id'])) === count($origRules) && empty($again['ok']);
    ck('V3', '回收站：软删后原样还原且不可重复还原', $v3,
       'gone=' . var_export($gone, true) . ' restore=' . json_encode($rest) . ' name=' . ($back['name'] ?? '') .
       ' steps=' . count($repo->getSteps((int) ($back['id'] ?? 0))) . ' again=' . json_encode($again));

    // V4 超 30 天拒绝还原
    $oldCode = '__CCR_OLD_' . $suffix; $codes[] = $oldCode;
    $repo->saveTask(['code'=>$oldCode,'name'=>'OLD','trigger_type'=>'manual','status'=>'active'], $rcSteps);
    $del2 = $repo->softDeleteTask($oldCode, 'verify');
    $recycleIds[] = (int) ($del2['id'] ?? 0);
    $pdo->exec("UPDATE recycle_bin SET deleted_at=CURRENT_TIMESTAMP - INTERVAL '31 days' WHERE id=" . (int) $del2['id']);
    $oldRestore = $repo->restoreRecycle((int) $del2['id']);
    $v4 = empty($oldRestore['ok']) && str_contains((string) ($oldRestore['error'] ?? ''), '30 天');
    ck('V4', '回收站：超过 30 天拒绝还原', $v4, 'res=' . json_encode($oldRestore));
} catch (Throwable $e) {
    ck('EX', '脚本异常', false, get_class($e) . ': ' . $e->getMessage());
} finally {
    try { $pdo->exec("DROP TABLE IF EXISTS $probe"); } catch (Throwable $ignore) {}
    try { $pdo->exec("DROP TABLE IF EXISTS $tbl"); } catch (Throwable $ignore) {}
    foreach ($codes as $c) { try { $repo->deleteTask($c); } catch (Throwable $ignore) {} }
    foreach ($cleanIds as $id) { try { $repo->deleteCleanRule($id); } catch (Throwable $ignore) {} }
    if ($recycleIds) { try { $pdo->exec('DELETE FROM recycle_bin WHERE id IN (' . implode(',', array_filter($recycleIds)) . ')'); } catch (Throwable $ignore) {} }
    try { $repo->captureCatalog(); } catch (Throwable $ignore) {}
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
