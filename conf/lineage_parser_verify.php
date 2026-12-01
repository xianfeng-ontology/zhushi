<?php
/**
 * 铸实 · 发布血缘解析专项判据（C3 / FDL doc-733）
 *   V1 INSERT INTO x SELECT ... FROM a JOIN b → 旁系 sources=[a,b]
 *   V2 任务 extract(源)+load(目标) → 源→目标 边
 *   V3 enabled=0 的步骤不解析
 *   V4 publish 两次（内含 reset），publish_sql 血缘条数恒定（幂等）
 *   V5 无 FROM / 复杂 SQL 不臆造
 * 全程临时任务 + 临时血缘记录，finally 清理。
 */
$base = dirname(__DIR__);
require_once $base . '/core/Database.php';
require_once $base . '/app/Etl/EtlRepository.php';
require_once $base . '/app/Etl/LineageParser.php';

use App\Etl\EtlRepository;
use App\Etl\LineageParser;

$res = [];
function ck(string $id, string $name, bool $pass, string $raw): void {
    global $res; $res[] = compact('id', 'name', 'pass', 'raw');
}
$pdo = Database::pdo();
$repo = new EtlRepository();
$lp = new LineageParser($repo);
$codes = [];
try {
    // V1 旁系 SQL 解析
    $p1 = $lp->parseSql('INSERT INTO public.fact (id, amt) SELECT a.id, b.amt FROM public.ods_a a JOIN public.ods_b b ON a.id=b.id WHERE a.id>0');
    ck('V1', '旁系 SQL 解析 target=x sources=[a,b]',
       $p1['target'] === 'public.fact' && count($p1['sources']) === 2
       && in_array('public.ods_a', $p1['sources'], true) && in_array('public.ods_b', $p1['sources'], true),
       'target=' . $p1['target'] . ' sources=[' . implode(',', $p1['sources']) . ']');

    // V5 无 FROM / 纯 DDL 不臆造
    $p5 = $lp->parseSql('SELECT 1');
    $p5b = $lp->parseSql('CREATE TABLE x(id int)');
    ck('V5', '无 FROM / DDL 不臆造血缘',
       $p5['sources'] === [] && $p5b['sources'] === [] && $p5['target'] === '',
       'noFrom=[' . implode(',', $p5['sources']) . '] ddl=[' . implode(',', $p5b['sources']) . ']');

    // 临时任务：extract(源 ods_src) + load(目标 dwd_tgt)，另含一个 enabled=0 的 extract(禁用的源)
    $code = '__LP_' . date('YmdHis') . '_' . bin2hex(random_bytes(2));
    $codes[] = $code;
    $repo->saveTask(['code'=>$code,'name'=>'LineageVerify','trigger_type'=>'manual','status'=>'active'], [
        ['seq'=>1,'type'=>'extract','name'=>'src','config'=>['connector'=>'pgsql','config'=>['table'=>'public.ods_src']],'depends_on'=>[],'enabled'=>1],
        ['seq'=>2,'type'=>'extract','name'=>'禁用源','config'=>['connector'=>'pgsql','config'=>['table'=>'public.ods_disabled']],'depends_on'=>[],'enabled'=>0],
        ['seq'=>3,'type'=>'load','name'=>'tgt','config'=>['target'=>'pg:public.dwd_tgt','write_mode'=>'upsert','pk'=>['id']],'depends_on'=>[1],'enabled'=>1],
    ]);

    // V2 任务链路边
    $edges = $lp->fromTask($code);
    $hasEdge = false;
    foreach ($edges as $e) {
        if ($e['from'] === 'public.ods_src' && $e['to'] === 'public.dwd_tgt') { $hasEdge = true; }
    }
    ck('V2', 'extract 源 → load 目标血缘边', $hasEdge,
       'edges=' . json_encode($edges, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    // V3 禁用节点不解析：不应出现 ods_disabled
    $hasDisabled = false;
    foreach ($edges as $e) {
        if (str_contains($e['from'], 'ods_disabled') || str_contains($e['to'], 'ods_disabled')) { $hasDisabled = true; }
    }
    ck('V3', 'enabled=0 步骤不解析', !$hasDisabled,
       'disabled_found=' . var_export($hasDisabled, true));

    // V4 publish 幂等：两次 publish 后 publish_sql 血缘条数恒定
    $lp->publish($code, 'lp_1');
    $q = $pdo->prepare("SELECT count(*) FROM data_lineage WHERE relation='publish_sql' AND detail LIKE ?");
    $q->execute(['task=' . $code . ';%']);
    $n1 = (int) $q->fetchColumn();
    $lp->publish($code, 'lp_2');
    $q->execute(['task=' . $code . ';%']);
    $n2 = (int) $q->fetchColumn();
    ck('V4', 'publish 两次血缘条数恒定（重置幂等）', $n1 > 0 && $n1 === $n2,
       'edges=' . count($edges) . ' n1=' . $n1 . ' n2=' . $n2);
} catch (Throwable $e) {
    ck('EX', '脚本异常', false, get_class($e) . ': ' . $e->getMessage());
} finally {
    foreach ($codes as $c) {
        try { $lp->reset($c); } catch (Throwable $ignore) {}
        try { $repo->deleteTask($c); } catch (Throwable $ignore) {}
    }
}

$pass = 0;
foreach ($res as $r) {
    echo ($r['pass'] ? 'PASS' : 'FAIL'), '  ', $r['id'], '  ', $r['name'], "\n", '        raw: ', $r['raw'], "\n";
    if ($r['pass']) $pass++;
}
echo "\nRESULT PASS=$pass FAIL=" . (count($res) - $pass) . "\n";
exit($pass === count($res) ? 0 : 1);
