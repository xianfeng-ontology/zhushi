<?php
/**
 * 铸实 · 质量闭环专项判据（C1，配合金标准库 J4/J5）
 * 造七类脏数据 + inline 规则，实测：
 *   V1 七性判定命中正确 dimension 并落库 dq_issue
 *   V2 强规则(strong)失败 → 抛异常阻断下游 load（目标表 0 写入）
 *   V3 弱规则(weak/warn)失败 → 不阻断，问题落库，下游 load 正常
 *   V4 同批重跑两次，维度集合与违规数恒定（可复现，无 now() 漂移）
 * 不污染生产：inline 规则不写 dq_rule；临时任务/临时表全程 finally 清理。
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
$map = ConnectorFactory::map();
$fx = sys_get_temp_dir() . '/zs_dq_' . getmypid() . '.sqlite';
$tbl = 'public.dq_verify_target';
$codes = [];
try {
    // 临时 SQLite 源：2 行，刻意制造七类违规（含 unique 重复字段 dup、accuracy 偏差）
    @unlink($fx);
    $s = new PDO('sqlite:' . $fx);
    $s->exec('CREATE TABLE items(id INTEGER PRIMARY KEY, name TEXT, age TEXT, email TEXT, dept TEXT, dept2 TEXT, ts TEXT, amount TEXT, refv TEXT, cat TEXT, dup TEXT)');
    $s->exec("INSERT INTO items VALUES
        (1,'',-3,'bad','A','B','2025-01-01','10','20','x','same'),
        (2,'ok',5,'a@b.com','A','A','2026-06-01','10','10','y','same')");
    unset($s);

    // 七类规则全 weak（不阻断），验证维度落库
    $rulesWeak = [
        ['field'=>'name','rule_type'=>'not_null','threshold'=>'','severity'=>'warn','strength'=>'weak'],
        ['field'=>'dup','rule_type'=>'unique','threshold'=>'','severity'=>'warn','strength'=>'weak'],
        ['field'=>'age','rule_type'=>'positive','threshold'=>'','severity'=>'warn','strength'=>'weak'],
        ['field'=>'email','rule_type'=>'regex','threshold'=>'/^[^@]+@[^@]+$/','severity'=>'warn','strength'=>'weak'],
        ['field'=>'dept','rule_type'=>'consistency','threshold'=>'dept2','severity'=>'warn','strength'=>'weak'],
        ['field'=>'ts','rule_type'=>'timely','threshold'=>'2026-01-01','severity'=>'warn','strength'=>'weak'],
        ['field'=>'amount','rule_type'=>'accuracy','threshold'=>'refv:0.5','severity'=>'warn','strength'=>'weak'],
        ['field'=>'cat','rule_type'=>'enum','threshold'=>'x,y,z','severity'=>'warn','strength'=>'weak'],
    ];
    $steps = [
        ['seq'=>1,'type'=>'extract','name'=>'E','config'=>['connector'=>'sqlite','config'=>['path'=>$fx,'table'=>'items']],'depends_on'=>[]],
        ['seq'=>2,'type'=>'dq','name'=>'Q','config'=>['inline'=>$rulesWeak],'depends_on'=>[1]],
        ['seq'=>3,'type'=>'load','name'=>'L','config'=>['target'=>'pg:'.$tbl,'write_mode'=>'upsert','pk'=>['id']],'depends_on'=>[2]],
    ];

    // 建目标表（列需覆盖源表全部非下划线字段，否则 load 报缺列）
    $pdo->exec("DROP TABLE IF EXISTS $tbl");
    $pdo->exec("CREATE TABLE $tbl(id INTEGER PRIMARY KEY, name TEXT, age TEXT, email TEXT, dept TEXT, dept2 TEXT, ts TEXT, amount TEXT, refv TEXT, cat TEXT, dup TEXT)");

    // ── V1/V3/V4：弱规则，跑两次 ──
    $code = '__DQV_WEAK_' . date('YmdHis') . '_' . bin2hex(random_bytes(2));
    $codes[] = $code;
    $repo->saveTask(['code'=>$code,'name'=>'DQVerify','trigger_type'=>'manual','status'=>'active'], $steps);
    $runner = new PipelineRunner($repo, $map);
    $dimsRuns = [];
    $writtenRuns = [];
    for ($i=0; $i<2; $i++) {
        $r = $runner->run($code, ['run_id'=>'dqv_weak_'.$i]);
        $writtenRuns[] = (int) $pdo->query("SELECT count(*) FROM $tbl")->fetchColumn();
        $dims = array_column($repo->listIssues((int)$repo->getTask($code)['id'], '', 500), 'dimension');
        $dimsRuns[] = array_values(array_unique($dims));
        if ($i === 0) {
            $okWeak = !empty($r['ok']) && ($r['status'] ?? '') === 'success';
            ck('V3', '弱规则不阻断：下游 load 正常', $okWeak && $writtenRuns[0] === 2,
               'ok=' . var_export($okWeak,true) . ' written=' . $writtenRuns[0] . ' err=' . ($r['error'] ?? ''));
        }
    }
    $expectDims = ['completeness','uniqueness','validity','format','consistency','timeliness','accuracy'];
    $got = $dimsRuns[0]; sort($got); $exp = $expectDims; sort($exp);
    ck('V1', '七性判定命中正确维度并落库', $got === $exp,
       'expect=[' . implode(',',$exp) . '] got=[' . implode(',',$got) . ']');
    ck('V4', '重跑两次维度/违规数恒定（可复现）', $dimsRuns[0] === $dimsRuns[1] && $writtenRuns[0] === $writtenRuns[1],
       'dims1=' . count($dimsRuns[0]) . ' dims2=' . count($dimsRuns[1]) . ' written=[' . implode(',',$writtenRuns) . ']');

    // ── V2：强规则失败 → 阻断下游 load ──
    $pdo->exec("TRUNCATE TABLE $tbl");
    $stepsStrong = $steps;
    $stepsStrong[1]['config']['inline'] = [
        ['field'=>'name','rule_type'=>'not_null','threshold'=>'','severity'=>'error','strength'=>'strong'],
    ];
    $codeS = '__DQV_STRONG_' . date('YmdHis') . '_' . bin2hex(random_bytes(2));
    $codes[] = $codeS;
    $repo->saveTask(['code'=>$codeS,'name'=>'DQVerifyS','trigger_type'=>'manual','status'=>'active'], $stepsStrong);
    $rS = (new PipelineRunner($repo, $map))->run($codeS, ['run_id'=>'dqv_strong_0']);
    $writtenS = (int) $pdo->query("SELECT count(*) FROM $tbl")->fetchColumn();
    $issueS = $repo->listIssues((int)$repo->getTask($codeS)['id'], '', 500);
    $blocked = empty($rS['ok']) && str_contains((string)($rS['error'] ?? ''), '强规则');
    ck('V2', '强规则失败阻断下游 load（0 写入）', $blocked && $writtenS === 0,
       'ok=' . var_export(empty($rS['ok']),true) . ' written=' . $writtenS . ' issues=' . count($issueS) . ' err=' . ($rS['error'] ?? ''));
} catch (Throwable $e) {
    ck('EX', '脚本异常', false, get_class($e) . ': ' . $e->getMessage());
} finally {
    try { $pdo->exec("DROP TABLE IF EXISTS $tbl"); } catch (Throwable $ignore) {}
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
