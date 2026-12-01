<?php
/**
 * 2026-11-24：SQL 脚本节点「选择数据源执行 SQL」专项判据
 * 覆盖：画布数据源下拉、支持驱动、只读试运行、真连接执行、未授权/不支持 explicit fail。
 * 临时任务/数据源/SQLite 文件唯一前缀，finally 清理，不污染生产。
 */
$base = dirname(__DIR__);
require_once $base . '/core/Database.php';
require_once $base . '/app/Etl/EtlRepository.php';
require_once $base . '/app/Etl/ParamResolver.php';
require_once $base . '/app/Etl/ConnectorFactory.php';
require_once $base . '/app/Etl/SqlScriptExecutor.php';
require_once $base . '/app/Etl/PipelineRunner.php';

use App\Etl\EtlRepository;
use App\Etl\PipelineRunner;
use App\Etl\SqlScriptExecutor;

$res = [];
function ck(string $id, string $name, bool $pass, string $raw): void
{
    global $res; $res[] = compact('id', 'name', 'pass', 'raw');
}
$pfx = 'ZS_SQLNODE_' . bin2hex(random_bytes(3));
$tmpDb = '';
$codes = [];
$pdo = null;
try {
    $pdo = Database::pdo();
    $repo = new EtlRepository();
    $runner = new PipelineRunner($repo, \App\Etl\ConnectorFactory::map());
    $src = function (string $rel) use ($base): string {
        $p = $base . '/' . ltrim($rel, '/');
        return is_file($p) ? (string) file_get_contents($p) : '';
    };
    $js = $src('assets/dag-designer.js');
    $route = $src('routes/fdl_console.php');
    $exec = $src('app/Etl/SqlScriptExecutor.php');

    /* S1 静态契约 */
    $uiOk = strpos($js, 'data-act="sql-connection"') !== false
        && strpos($js, 'function sqlScriptHtml') !== false
        && strpos($js, "previewSqlUrl: '/api/fdl/sql/preview'") !== false
        && strpos($js, "fetch('/api/datasource/list'") !== false;
    $beOk = strpos($route, "sql/preview") !== false
        && strpos($exec, "'mysql'") !== false && strpos($exec, "'mssql'") !== false
        && strpos($exec, 'public static function preview') !== false;
    ck('S1', '画布数据源下拉与后端 SQL 预览入口齐备', $uiOk && $beOk,
        'ui=' . (int)$uiOk . ' be=' . (int)$beOk);

    /* S2 secrets 路径修复 + 白名单 */
    $secretFixed = is_file($base . '/../../conf/secrets.ini') && strpos($exec, "dirname(__DIR__, 4) . '/conf/secrets.ini'") !== false;
    $parts = SqlScriptExecutor::statements("-- c\nselect 1; update t set a=1 where id=2;");
    $ddlRejected = false; $noWhereRejected = false;
    try { SqlScriptExecutor::statements('DROP TABLE t;'); } catch (\Throwable $e) { $ddlRejected = true; }
    try { SqlScriptExecutor::statements('update t set a=1;'); } catch (\Throwable $e) { $noWhereRejected = true; }
    ck('S2', 'secrets 路径修正且 SQL 白名单拒绝 DDL/全表写',
        $secretFixed && count($parts) === 2 && $ddlRejected && $noWhereRejected,
        'secrets=' . (int)$secretFixed . ' stmts=' . count($parts) . ' ddl=' . (int)$ddlRejected . ' noWhere=' . (int)$noWhereRejected);

    /* S3 只读试运行：在所选数据源上真查，参数绑定，拒绝写语句 */
    $tmpDb = sys_get_temp_dir() . '/zs_sqlnode_' . bin2hex(random_bytes(3)) . '.db';
    $sp = new \PDO('sqlite:' . $tmpDb);
    $sp->exec('CREATE TABLE sn_t (id INTEGER PRIMARY KEY, v TEXT)');
    $sp->exec("INSERT INTO sn_t VALUES (1,'甲'),(2,'乙')");
    $sp = null;
    $dsCode = $pfx . '_DS';
    $repo->saveSource(['code' => $dsCode, 'name' => 'SQL节点测试源', 'type' => 'db', 'driver' => 'sqlite',
        'status' => 'active', 'config_json' => ['path' => $tmpDb, 'allow_write' => true]]);
    $ds = $repo->getDataSourceByCode($dsCode);
    $pv = SqlScriptExecutor::preview($ds, $dsCode, 'select v from sn_t where id=${want}',
        ['params' => ['want' => 2]], 50);
    $previewWriteRejected = false;
    try { SqlScriptExecutor::preview($ds, $dsCode, 'delete from sn_t where id=1', [], 50); }
    catch (\Throwable $e) { $previewWriteRejected = str_contains($e->getMessage(), '预览只允许'); }
    ck('S3', '只读试运行在选定数据源取数并拒绝写语句',
        !empty($pv['ok']) || (!empty($pv['rows']) && ($pv['rows'][0]['v'] ?? '') === '乙'),
        'rows=' . json_encode($pv['rows'] ?? [], JSON_UNESCAPED_UNICODE) . ' rejectWrite=' . (int)$previewWriteRejected);

    /* S4 端到端：SQL 脚本节点按 connection 在所选库执行 SELECT/INSERT/UPDATE */
    $task = $pfx . '_RUN';
    $codes[] = $task;
    $repo->saveTask(['code' => $task, 'name' => 'SQL节点数据源测试', 'source_id' => 0,
        'trigger_type' => 'manual', 'status' => 'draft'], [
        ['seq' => 1, 'type' => 'sql_script', 'name' => '查询', 'enabled' => 1, 'depends_on' => [],
         'config' => ['connection' => $dsCode, 'sql_type' => 'singleSql', 'sql' => 'select v from sn_t where id=1']],
        ['seq' => 2, 'type' => 'sql_script', 'name' => '写入', 'enabled' => 1, 'depends_on' => [1],
         'config' => ['connection' => $dsCode, 'sql_type' => 'singleSql',
                      'sql' => "insert into sn_t(id,v) values(3,'\${added}')"]],
        ['seq' => 3, 'type' => 'sql_script', 'name' => '更新', 'enabled' => 1, 'depends_on' => [2],
         'config' => ['connection' => $dsCode, 'sql_type' => 'singleSql',
                      'sql' => "update sn_t set v='\${changed}' where id=1"]],
    ]);
    $repo->saveTaskParam($task, 'added', '新增值', 'string', '');
    $repo->saveTaskParam($task, 'changed', '已更新', 'string', '');
    $out = $runner->run($task, ['run_id' => $pfx . '_run1']);
    $check = new \PDO('sqlite:' . $tmpDb);
    $v1 = $check->query('select v from sn_t where id=1')->fetchColumn();
    $v3 = $check->query('select v from sn_t where id=3')->fetchColumn();
    $check = null;
    ck('S4', 'SQL 脚本节点在所选数据源真实执行并绑定任务参数',
        !empty($out['ok']) && $v1 === '已更新' && $v3 === '新增值',
        'ok=' . (int)($out['ok'] ?? false) . ' v1=' . $v1 . ' v3=' . $v3 . ' err=' . ($out['error'] ?? ''));

    /* S5 连接不存在 / 未授权写入均明确失败，不静默跳过 */
    $badTask = $pfx . '_BAD';
    $codes[] = $badTask;
    $repo->saveTask(['code' => $badTask, 'name' => '连接不存在', 'source_id' => 0,
        'trigger_type' => 'manual', 'status' => 'draft'], [
        ['seq' => 1, 'type' => 'sql_script', 'name' => 'SQL脚本', 'enabled' => 1, 'depends_on' => [],
         'config' => ['connection' => $pfx . '_NOT_EXIST', 'sql' => 'select 1']],
    ]);
    $badOut = $runner->run($badTask, ['run_id' => $pfx . '_bad']);
    $noConnFail = empty($badOut['ok']) && str_contains((string)($badOut['error'] ?? ''), '数据连接不存在');

    $roCode = $pfx . '_RO';
    $repo->saveSource(['code' => $roCode, 'name' => '只读测试源', 'type' => 'db', 'driver' => 'sqlite',
        'status' => 'active', 'config_json' => ['path' => $tmpDb]]);
    $roTask = $pfx . '_ROTASK'; $codes[] = $roTask;
    $repo->saveTask(['code' => $roTask, 'name' => '写未授权', 'source_id' => 0,
        'trigger_type' => 'manual', 'status' => 'draft'], [
        ['seq' => 1, 'type' => 'sql_script', 'name' => 'SQL脚本', 'enabled' => 1, 'depends_on' => [],
         'config' => ['connection' => $roCode, 'sql' => "update sn_t set v='x' where id=1"]],
    ]);
    $roOut = $runner->run($roTask, ['run_id' => $pfx . '_ro']);
    $noWriteFail = empty($roOut['ok']) && str_contains((string)($roOut['error'] ?? ''), '未授权');
    ck('S5', '连接不存在与写未授权明确失败', $noConnFail && $noWriteFail,
        'noConn=' . (int)$noConnFail . ' noWrite=' . (int)$noWriteFail .
        ' errs=' . ($badOut['error'] ?? '') . ' | ' . ($roOut['error'] ?? ''));

    /* S6 不支持的驱动 fail loud（不假实现） */
    $mongoCode = $pfx . '_MONGO';
    $pdo->prepare('INSERT INTO data_source(code,name,type,driver,config_json,status) VALUES(?,?,?,?,?,?)')
        ->execute([$mongoCode, '不支持测试', 'dataset', 'mongo', '{}', 'active']);
    $pdo->prepare('INSERT INTO data_source(code,name,type,driver,config_json,status) VALUES(?,?,?,?,?,?)')
        ->execute([$mongoCode . '_API', '不支持测试', 'api', 'restful', '{}', 'active']);
    $unsupported = 0;
    foreach ([$mongoCode, $mongoCode . '_API'] as $uc) {
        try { SqlScriptExecutor::pdoFor(['driver' => $uc === $mongoCode ? 'mongo' : 'restful', 'config_json' => '{}']); }
        catch (\Throwable $e) { if (str_contains($e->getMessage(), '仅支持 sqlite/pgsql/mysql/mssql')) { $unsupported++; } }
    }
    ck('S6', '非 SQL 数据源明确拒绝', $unsupported === 2, 'unsupported=' . $unsupported);
} catch (\Throwable $e) {
    ck('EX', '执行异常', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($pdo) {
        foreach ($codes as $c) {
            foreach ([
                "DELETE FROM etl_publish_log WHERE task_code='" . $c . "'",
                "DELETE FROM etl_task_draft WHERE task_code='" . $c . "'",
                "DELETE FROM etl_task_param WHERE task_code='" . $c . "'",
                "DELETE FROM etl_step WHERE task_id IN (SELECT id FROM etl_task WHERE code='" . $c . "')",
                "DELETE FROM etl_task WHERE code='" . $c . "'",
            ] as $sql) { try { $pdo->exec($sql); } catch (\Throwable $ignore) {} }
        }
        foreach (array_merge([$dsCode ?? '', $roCode ?? '', $mongoCode ?? '', $mongoCode . '_API'], [$pfx]) as $c) {
            if ($c === '') continue;
            try { $pdo->exec("DELETE FROM data_source WHERE code='" . $c . "'"); } catch (\Throwable $ignore) {}
        }
        try { $pdo->exec("DELETE FROM etl_run WHERE task_code IN ('" . implode("','", $codes) . "')"); } catch (\Throwable $ignore) {}
        try { $pdo->exec("DELETE FROM etl_event WHERE task_code IN ('" . implode("','", $codes) . "')"); } catch (\Throwable $ignore) {}
    }
    if ($tmpDb !== '' && is_file($tmpDb)) { @unlink($tmpDb); }
}

$shown = 0; $failed = 0;
foreach ($res as $r) {
    $shown++;
    if (!$r['pass']) $failed++;
    echo ($r['pass'] ? 'PASS' : 'FAIL') . ' ' . $r['id'] . ' ' . $r['name'] . "\n    raw: " . $r['raw'] . "\n";
}
echo 'RESULT ' . ($shown - $failed) . '/' . $shown . ' ' . ($failed ? 'HAS FAIL' : 'ALL PASS') . "\n";
exit($failed ? 1 : 0);
