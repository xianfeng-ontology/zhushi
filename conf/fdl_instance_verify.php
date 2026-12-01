<?php
/**
 * FDL「料品中文_01」实例对照改造 · 专项判据 G1-G5
 * 用法：php conf/fdl_instance_verify.php [G1|G2|G3|G4|G5|all]
 * 临时数据用唯一前缀隔离，finally 清理，不污染生产。
 */
$base = dirname(__DIR__);
require_once $base . '/core/Database.php';
require_once $base . '/app/Etl/EtlRepository.php';
require_once $base . '/app/Etl/ParamResolver.php';
require_once $base . '/app/Etl/ConnectorFactory.php';
require_once $base . '/app/Etl/SqlScriptExecutor.php';
require_once $base . '/app/Etl/PipelineRunner.php';

use App\Etl\EtlRepository;
use App\Etl\ParamResolver;
use App\Etl\PipelineRunner;
use App\Etl\SqlScriptExecutor;

$res = [];
function ck(string $id, string $name, bool $pass, string $raw): void
{
    global $res; $res[] = compact('id', 'name', 'pass', 'raw');
}
$only = $argv[1] ?? 'all';
$pfx = 'ZS_FDLI_' . bin2hex(random_bytes(3));
$tmpDb = '';
$extraCodes = [];
$src = function (string $rel) use ($base): string {
    $p = $base . '/' . ltrim($rel, '/');
    return is_file($p) ? (string) file_get_contents($p) : '';
};

try {
    $repo = new EtlRepository();
    $pdo = Database::pdo();
    $runner = new PipelineRunner($repo, \App\Etl\ConnectorFactory::map());

    /* G1 SQL 脚本：白名单拒绝 DDL / 未授权写；真实 SQLite 执行 + 参数绑定 */
    $parts = SqlScriptExecutor::statements("-- c\nupdate t set a='x;y' where id=1; select 1;");
    $rejected = false;
    try { SqlScriptExecutor::statements('DROP TABLE t;'); } catch (\Throwable $e) { $rejected = true; }
    $tmpDb = sys_get_temp_dir() . '/zs_fdli_' . bin2hex(random_bytes(3)) . '.db';
    $sp = new \PDO('sqlite:' . $tmpDb);
    $sp->exec('CREATE TABLE gs (id INTEGER PRIMARY KEY, v TEXT)');
    $sp->exec("INSERT INTO gs VALUES (1,'old'),(2,'keep')");
    $sp = null;
    $pdo->prepare('INSERT INTO data_source(code,name,type,driver,config_ref,config_json,status) VALUES(?,?,?,?,?,?,?)')
        ->execute([$pfx, '实例测试源', 'db', 'sqlite', '', json_encode(['path' => $tmpDb, 'allow_write' => true]), 'active']);
    $g1code = $pfx . '_G1';
    $extraCodes[] = $g1code;
    $repo->saveTask(['code' => $g1code, 'name' => 'SQL脚本任务', 'source_id' => 0,
                     'trigger_type' => 'manual', 'status' => 'draft'], [
        ['seq' => 1, 'type' => 'sql_script', 'name' => 'SQL脚本', 'enabled' => 1, 'depends_on' => [],
         'config' => ['connection' => $pfx, 'sql_type' => 'singleSql',
                      'sql' => 'update gs set v=\'${newv}\' where id=1']],
    ]);
    $repo->saveTaskParam($g1code, 'newv', 'FDL', 'string', '');
    $g1out = $runner->run($g1code, ['run_id' => $pfx . '_g1']);
    $check = new \PDO('sqlite:' . $tmpDb);
    $v1 = $check->query("SELECT v FROM gs WHERE id=1")->fetchColumn();
    $v2 = $check->query("SELECT v FROM gs WHERE id=2")->fetchColumn();
    $check = null;
    ck('G1', '真实 SQL 脚本执行、参数绑定与白名单',
       count($parts) === 2 && $rejected && !empty($g1out['ok']) && $v1 === 'FDL' && $v2 === 'keep',
       'statements=' . count($parts) . ' ddlRejected=' . (int)$rejected . ' v1=' . $v1 . ' v2=' . $v2 . ' err=' . ($g1out['error'] ?? ''));

    /* G2 连线执行条件：ON_FAILURE 失败路由 + ON_SUCCESS 跳过 */
    $g2a = $pfx . '_G2A'; $g2skip = $pfx . '_G2S';
    $extraCodes = array_merge($extraCodes, [$g2a, $g2skip]);
    $repo->saveTask(['code' => $g2a, 'name' => '失败路由', 'source_id' => 0,
                     'trigger_type' => 'manual', 'status' => 'draft'], [
        ['seq' => 1, 'type' => 'sql_script', 'name' => '失败节点', 'enabled' => 1, 'depends_on' => [],
         'config' => ['connection' => $pfx, 'sql' => 'select * from no_such_table_g2 where id=1']],
        ['seq' => 2, 'type' => 'script', 'name' => '失败分支', 'enabled' => 1, 'depends_on' => [1],
         'config' => ['code' => 'return 1;', '_ui' => ['edges' => [
             ['from' => 1, 'to' => 2, 'label' => '', 'enabled' => true, 'condition' => 'ON_FAILURE']]]]],
    ]);
    $g2out = $runner->run($g2a, ['run_id' => $pfx . '_g2a']);
    $failRoute = $repo->listEvents($g2a, '', 'failure_route');
    $repo->saveTask(['code' => $g2skip, 'name' => '成功线跳过', 'source_id' => 0,
                     'trigger_type' => 'manual', 'status' => 'draft'], [
        ['seq' => 1, 'type' => 'sql_script', 'name' => '失败节点', 'enabled' => 1, 'depends_on' => []],
        ['seq' => 2, 'type' => 'script', 'name' => '失败分支', 'enabled' => 1, 'depends_on' => [1],
         'config' => ['code' => 'return 1;', '_ui' => ['edges' => [
             ['from' => 1, 'to' => 2, 'label' => '', 'enabled' => true, 'condition' => 'ON_FAILURE']]]]],
        ['seq' => 3, 'type' => 'script', 'name' => '成功分支', 'enabled' => 1, 'depends_on' => [1],
         'config' => ['code' => 'return 1;', '_ui' => ['edges' => [
             ['from' => 1, 'to' => 3, 'label' => '', 'enabled' => true, 'condition' => 'ON_SUCCESS']]]]],
    ]);
    $g2sout = $runner->run($g2skip, ['run_id' => $pfx . '_g2s']);
    $skipEv = $repo->listEvents($g2skip, '', 'skip');
    ck('G2', '连线 ON_FAILURE 路由与 ON_SUCCESS 跳过',
       !empty($g2out['ok']) && ($g2out['handled_failures'] ?? 0) === 1 && count($failRoute) === 1
       && !empty($g2sout['ok']) && count($skipEv) === 1,
       'routeOk=' . (int)!empty($g2out['ok']) . ' handled=' . ($g2out['handled_failures'] ?? '-')
       . ' routeEv=' . count($failRoute) . ' skipEv=' . count($skipEv)
       . ' skipErr=' . ($g2sout['error'] ?? ''));

    /* G3 FOREACH 参数循环：逐项注入 ${loop_item}，body 复用 SQL 脚本 */
    $g3code = $pfx . '_G3';
    $extraCodes[] = $g3code;
    $sp = new \PDO('sqlite:' . $tmpDb);
    $sp->exec('CREATE TABLE loop_log (item TEXT)');
    $sp = null;
    $repo->saveTask(['code' => $g3code, 'name' => '参数循环', 'source_id' => 0,
                     'trigger_type' => 'manual', 'status' => 'draft'], [
        ['seq' => 1, 'type' => 'loop', 'name' => 'FOREACH', 'enabled' => 1, 'depends_on' => [],
         'config' => ['loopType' => 'FOREACH', 'param' => 'product', 'separator' => ',',
                      'maxLoop' => 10, 'continueWithError' => false,
                      'body' => [['type' => 'sql_script', 'name' => '记录当前项', 'config' => [
                          'connection' => $pfx, 'sql' => 'insert into loop_log(item) values(\'${loop_item}\')']]]]],
    ]);
    $repo->saveTaskParam($g3code, 'product', 'P1,P2,P3', 'string', '');
    $g3out = $runner->run($g3code, ['run_id' => $pfx . '_g3']);
    $sp = new \PDO('sqlite:' . $tmpDb);
    $items = $sp->query('SELECT item FROM loop_log ORDER BY rowid')->fetchAll(PDO::FETCH_COLUMN);
    $sp = null;
    ck('G3', 'FOREACH 参数循环与嵌套步骤复用',
       !empty($g3out['ok']) && ($g3out['steps'][0]['result']['loop_items'] ?? 0) === 3
       && $items === ['P1', 'P2', 'P3'],
       'ok=' . (int)!empty($g3out['ok']) . ' items=' . json_encode($items, JSON_UNESCAPED_UNICODE)
       . ' err=' . ($g3out['error'] ?? ''));

    /* G4 参数级条件路由 */
    $g4code = $pfx . '_G4';
    $extraCodes[] = $g4code;
    $repo->saveTask(['code' => $g4code, 'name' => '参数条件', 'source_id' => 0,
                     'trigger_type' => 'manual', 'status' => 'draft'], [
        ['seq' => 1, 'type' => 'condition', 'name' => '条件分支', 'enabled' => 1, 'depends_on' => [],
         'config' => ['conditionItems' => [
             ['conditionString' => '${ccc}>0', 'branch' => 'yes'],
             ['conditionString' => '${ccc}<=0', 'branch' => 'no']]]],
        ['seq' => 2, 'type' => 'script', 'name' => '命中分支', 'enabled' => 1, 'depends_on' => [1],
         'config' => ['code' => 'return 1;', '_ui' => ['edges' => [
             ['from' => 1, 'to' => 2, 'label' => 'yes', 'enabled' => true, 'condition' => 'ON_SUCCESS']]]]],
    ]);
    $repo->saveTaskParam($g4code, 'ccc', '1', 'number', '');
    $g4out = $runner->run($g4code, ['run_id' => $pfx . '_g4a']);
    $matched = $g4out['steps'][0]['result']['matched'] ?? [];
    $repo->saveTaskParam($g4code, 'ccc', '-1', 'number', '');
    $g4out2 = $runner->run($g4code, ['run_id' => $pfx . '_g4b']);
    $skip4 = $repo->listEvents($g4code, $pfx . '_g4b', 'skip');
    ck('G4', '参数级条件串求值与分支路由',
       $matched === ['yes'] && count($skip4) === 1 && !empty($g4out2['ok']),
       'matched=' . json_encode($matched) . ' skipWhenFalse=' . count($skip4));

    /* G5 writer 配置别名：复合主键/字段映射/前后置 SQL/DDL 通知（dry run 验证解析，真实执行并入 G1） */
    $g5code = $pfx . '_G5';
    $extraCodes[] = $g5code;
    $repo->saveTask(['code' => $g5code, 'name' => '兼容写入', 'source_id' => 0,
                     'trigger_type' => 'manual', 'status' => 'draft'], [
        ['seq' => 1, 'type' => 'load', 'name' => '装载', 'enabled' => 1, 'depends_on' => [],
         'config' => ['to_schema' => 'public', 'to_table' => 'product_master',
                      'writeConfig' => ['logicalPrimaryKey' => [['Product', 'product']]],
                      'fieldTransferItems' => [['readColumn' => ['name' => 'Product'],
                                                 'writeColumn' => ['name' => 'product'], 'deleted' => false]],
                      'preSqls' => ['update public.t set a=1 where id=1'],
                      'postSqls' => ['update public.t set b=2 where id=1'],
                      'ddlNotification' => true]],
    ]);
    $g5out = $runner->run($g5code, ['dry_run' => true]);
    $r5 = $g5out['steps'][0]['result'] ?? [];
    ck('G5', 'FDL writer 配置别名解析',
       ($r5['target'] ?? '') === 'public.product_master' && ($r5['pre_sqls'] ?? 0) === 1
       && ($r5['post_sqls'] ?? 0) === 1 && !empty($r5['ddl_notification']),
       'result=' . json_encode($r5, JSON_UNESCAPED_UNICODE));

    /* 画布契约：SQL节点/连线条件/循环参数/装载兼容字段 */
    $js = $src('assets/dag-designer.js');
    // 2026-11-24：连线状态改为三按钮 data-act="edge-cond"，旧下拉判据仍兼容读取
    $edgeCondOk = strpos($js, "data-act=\"edge-cond\"") !== false
        || strpos($js, "data-act=\"edge-condition\"") !== false;
    $uiOk = strpos($js, "type: 'sql_script'") !== false
        && $edgeCondOk
        && (strpos($js, "['loopType', '循环类型'") !== false || strpos($js, "['loopType', '循环方式'") !== false)
        && strpos($js, "['to_schema', '目标 schema'") !== false;
    ck('G6', '画布配置契约同步', $uiOk,
       'sql=' . (int)(strpos($js, "type: 'sql_script'") !== false)
       . ' edge=' . (int)$edgeCondOk
       . ' loop=' . (int)(strpos($js, "['loopType', '循环方式'") !== false));

} catch (Throwable $e) {
    ck('EX', '脚本异常', false, get_class($e) . ': ' . $e->getMessage());
} finally {
    if ($pfx !== '') {
        foreach ($extraCodes as $c) {
            $pdo->prepare('DELETE FROM etl_task_param WHERE task_code=?')->execute([$c]);
            $pdo->prepare('DELETE FROM etl_task_event WHERE task_code=?')->execute([$c]);
            $pdo->prepare('DELETE FROM etl_run WHERE run_id LIKE ?')->execute([$pfx . '%']);
            $pdo->prepare('DELETE FROM etl_step WHERE task_id IN (SELECT id FROM etl_task WHERE code=?)')->execute([$c]);
            $pdo->prepare('DELETE FROM etl_task WHERE code=?')->execute([$c]);
        }
        $pdo->prepare('DELETE FROM data_source WHERE code=?')->execute([$pfx]);
    }
    if ($tmpDb !== '' && is_file($tmpDb)) { @unlink($tmpDb); }
}

$fail = array_values(array_filter($res, fn($r) => !$r['pass']));
foreach ($res as $r) {
    echo ($r['pass'] ? 'PASS ' : 'FAIL ') . $r['id'] . ' ' . $r['name'] . "\n    raw: " . $r['raw'] . "\n";
}
echo 'RESULT ' . (count($res) - count($fail)) . '/' . count($res) . ' ' . ($fail ? 'FAILED' : 'ALL PASS') . "\n";
exit($fail ? 1 : 0);
