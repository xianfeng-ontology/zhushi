<?php
/**
 * 铸实 · FDL「料品中文_01」仿制样板 · 端到端走查（W1-W8）
 * 依据：docs/FDL料品中文01仿制样板-开发文档-20261123.md §4
 *
 * 用法：php conf/fdl_sample_walkthrough.php
 * live 样板任务只跑成功路径；失败/分支跳过场景用 ZS_SAMPW_* 临时 clone，finally 清理。
 */
$base = dirname(__DIR__);
require_once $base . '/core/Database.php';
require_once $base . '/app/Etl/EtlRepository.php';
require_once $base . '/app/Etl/ConnectorFactory.php';
require_once $base . '/app/Etl/ParamResolver.php';
require_once $base . '/app/Etl/SqlScriptExecutor.php';
require_once $base . '/app/Etl/PipelineRunner.php';

use App\Etl\EtlRepository;
use App\Etl\PipelineRunner;

$taskCode = 'ZS_SAMPLE_PRODUCT_CN_01';
$srcCode = 'ZS_SAMPLE_ODATA_MOCK';
$dbFile = $base . '/data/fdl_sample_sap_mock.db';
$pdo = Database::pdo();
$repo = new EtlRepository();
$runner = new PipelineRunner($repo, \App\Etl\ConnectorFactory::map());
$res = [];
$clones = [];
$pfx = 'ZS_SAMPW_' . bin2hex(random_bytes(3));

function ck(string $id, string $name, bool $pass, string $raw): void
{
    global $res;
    $res[] = compact('id', 'name', 'pass', 'raw');
}

/** 重置模拟库到可判定初态（不清生产数据） */
function resetMock(string $file): \PDO
{
    $sp = new \PDO('sqlite:' . str_replace('\\', '/', $file), null, null,
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $sp->exec('DELETE FROM product_fetch_log');
    $sp->exec('DELETE FROM product_price_log');
    $sp->exec('DELETE FROM product_stock_log');
    $sp->exec('DELETE FROM run_audit');
    $sp->exec('UPDATE s4hc_api_product_srv SET weight_kg=NULL, safety_stock=0');
    return $sp;
}

/** 临时 clone：复制 live 步骤，只改必要项，跑完删除 */
function cloneTask(EtlRepository $repo, string $src, string $code, array $mutate = []): array
{
    $t = $repo->getTask($src);
    $steps = $repo->getSteps((int) $t['id']);
    foreach ($steps as &$st) {
        if (isset($mutate['fail_seq']) && (int) $st['seq'] === (int) $mutate['fail_seq']) {
            $st['config']['sql'] = 'select * from no_such_table_sample where id=1';
        }
        unset($st['id'], $st['task_id'], $st['config_json'], $st['depends_on_json']);
    }
    unset($st);
    $repo->saveTask(['code' => $code, 'name' => '走查临时clone', 'source_id' => 0,
                     'trigger_type' => 'manual', 'status' => 'draft'], $steps);
    foreach ($mutate['params'] ?? [] as $k => $v) {
        $repo->saveTaskParam($code, (string) $k, (string) $v, 'string', 'walkthrough temp');
    }
    return $steps;
}

function purgeClone(\PDO $pdo, string $code): void
{
    $q = $pdo->prepare('SELECT id FROM etl_task WHERE code=?');
    $q->execute([$code]);
    $tid = (int) $q->fetchColumn();
    if ($tid > 0) {
        $pdo->prepare('DELETE FROM etl_run WHERE task_id=?')->execute([$tid]);
        $pdo->prepare('DELETE FROM etl_step WHERE task_id=?')->execute([$tid]);
    }
    foreach ([
        ['DELETE FROM etl_task_event WHERE task_code=?', $code],
        ['DELETE FROM etl_task_param WHERE task_code=?', $code],
        ['DELETE FROM etl_task WHERE code=?', $code],
    ] as [$sql, $arg]) {
        $pdo->prepare($sql)->execute([$arg]);
    }
}

try {
    /* W1 样板注册 */
    $t = $repo->getTask($taskCode);
    $srcRow = $repo->getSource($srcCode);
    $steps = $t ? $repo->getSteps((int) $t['id']) : [];
    ck('W1', 'GF01 样板任务与模拟数据源已注册且发布',
       !empty($t) && !empty($srcRow) && ($t['status'] ?? '') === 'published'
       && (int) ($t['version'] ?? 0) >= 1 && count($steps) === 9,
       'task=' . (int)!empty($t) . ' source=' . (int)!empty($srcRow)
       . ' status=' . ($t['status'] ?? '-') . ' version=' . ($t['version'] ?? '-')
       . ' steps=' . count($steps));

    $sp = resetMock($dbFile);

    /* W2-W4 live 成功路径 */
    $run = $runner->run($taskCode, ['run_id' => $pfx . '_live']);
    $product = $run['steps'][0]['result']['params']['product'] ?? '';
    $loopItems = $run['steps'][1]['result']['loop_items'] ?? 0;
    $fetchCount = (int) $sp->query('SELECT COUNT(*) FROM product_fetch_log')->fetchColumn();
    $fetched = (int) $sp->query("SELECT COUNT(*) FROM product_fetch_log WHERE fetched_at='2026-03-19'")->fetchColumn();
    $weight = (int) $sp->query('SELECT COUNT(*) FROM s4hc_api_product_srv WHERE weight_kg=0.5')->fetchColumn();
    $stock = (int) $sp->query('SELECT COUNT(*) FROM s4hc_api_product_srv WHERE safety_stock=200')->fetchColumn();
    ck('W2', '参数赋值产出逗号分隔物料串',
       str_contains((string) $product, 'MAT-101') && str_contains((string) $product, 'MAT-102')
       && str_contains((string) $product, 'MAT-103'),
       'product=' . $product);
    ck('W3', 'FOREACH 3 项展开并写入模拟同步日志',
       $loopItems === 3 && $fetchCount === 3, 'loop_items=' . $loopItems . ' log_rows=' . $fetchCount);
    ck('W4', 'SQL 脚本真实 UPDATE（日期/重量/安全库存）',
       !empty($run['ok']) && $fetched === 3 && $weight === 3 && $stock === 3,
       'ok=' . (int)!empty($run['ok']) . ' fetched=' . $fetched . ' weight=' . $weight
       . ' stock=' . $stock . ' err=' . ($run['error'] ?? ''));

    /* W5 参数条件：ccc=-1 时 yes 分支跳过 */
    $condCode = $pfx . '_COND';
    $clones[] = $condCode;
    cloneTask($repo, $taskCode, $condCode, ['params' => ['ccc' => -1]]);
    $condRun = $runner->run($condCode, ['run_id' => $pfx . '_cond']);
    $condMatched = $condRun['steps'][3]['result']['matched'] ?? [];
    $condSkips = $repo->listEvents($condCode, $pfx . '_cond', 'skip');
    $yesSkipped = false;
    foreach ($condSkips as $ev) {
        if ((int) ($ev['step_seq'] ?? 0) === 5) { $yesSkipped = true; }
    }
    ck('W5', '参数级条件路由：ccc=-1 时 yes 分支跳过并留事件',
       $condMatched === ['no'] && $yesSkipped && !empty($condRun['ok']),
       'matched=' . json_encode($condMatched) . ' skipEvents=' . count($condSkips)
       . ' yesSkipped=' . (int) $yesSkipped);

    /* W6 失败路由：seq6 注入真实失败 SQL */
    $failCode = $pfx . '_FAIL';
    $clones[] = $failCode;
    cloneTask($repo, $taskCode, $failCode, ['fail_seq' => 6, 'params' => ['ccc' => '1']]);
    $beforeAudit = (int) $sp->query('SELECT COUNT(*) FROM run_audit')->fetchColumn();
    $failRun = $runner->run($failCode, ['run_id' => $pfx . '_fail']);
    $afterAudit = (int) $sp->query("SELECT COUNT(*) FROM run_audit WHERE event='failure_captured'")->fetchColumn();
    $failRoute = $repo->listEvents($failCode, $pfx . '_fail', 'failure_route');
    $skip7 = false;
    foreach ($repo->listEvents($failCode, $pfx . '_fail', 'skip') as $ev) {
        if ((int) ($ev['step_seq'] ?? 0) === 7) { $skip7 = true; }
    }
    ck('W6', 'ON_FAILURE 分支执行、ON_SUCCESS 后继跳过、任务不崩',
       !empty($failRun['ok']) && ($failRun['handled_failures'] ?? 0) === 1
       && count($failRoute) === 1 && $afterAudit > $beforeAudit && $skip7,
       'ok=' . (int)!empty($failRun['ok']) . ' handled=' . ($failRun['handled_failures'] ?? '-')
       . ' routeEv=' . count($failRoute) . ' audit=' . $beforeAudit . '->' . $afterAudit
       . ' skip7=' . (int) $skip7 . ' err=' . ($failRun['error'] ?? ''));

    /* W7 发布快照与版本 diff */
    $versions = $repo->listVersions($taskCode);
    $v1 = (int) ($versions[0]['to_version'] ?? 0);
    $diff = $repo->diffVersions($taskCode, $v1, $v1);
    ck('W7', '发布快照可读且版本 diff 可比对',
       count($versions) >= 1 && !empty($versions[0]['has_snapshot'])
       && !empty($diff['ok']) && $v1 >= 1,
       'versions=' . count($versions) . ' has_snapshot=' . ($versions[0]['has_snapshot'] ?? '-')
       . ' diff=' . (int)!empty($diff['ok']));

    /* W8 GF01 可见 + 画布契约 */
    $codes = array_column($repo->listTasks(), 'code');
    $edgeConditions = [];
    $hasCondItems = false;
    foreach ($steps as $st) {
        foreach ((($st['config'] ?? [])['_ui']['edges'] ?? []) as $e) {
            $edgeConditions[] = (string) ($e['condition'] ?? '');
        }
        if (!empty(($st['config'] ?? [])['conditionItems'])) { $hasCondItems = true; }
    }
    $ui = (string) file_get_contents($base . '/assets/dag-designer.js');
    $uiOk = strpos($ui, "data-act=\"edge-condition\"") !== false
         && strpos($ui, "['conditionItems',") !== false;
    ck('W8', 'GF01 任务列表可见且连线条件/参数条件契约完整',
       in_array($taskCode, $codes, true) && in_array('ON_FAILURE', $edgeConditions, true)
       && in_array('ON_SUCCESS', $edgeConditions, true) && $hasCondItems && $uiOk,
       'listed=' . (int) in_array($taskCode, $codes, true)
       . ' edges=' . implode('/', array_unique($edgeConditions))
       . ' condItems=' . (int) $hasCondItems . ' ui=' . (int) $uiOk);

} catch (Throwable $e) {
    ck('EX', '走查脚本异常', false, get_class($e) . ': ' . $e->getMessage());
} finally {
    foreach (array_unique($clones) as $c) { purgeClone($pdo, $c); }
    if (isset($sp) && $sp instanceof \PDO) { $sp = null; }
}

$fail = array_values(array_filter($res, fn($r) => !$r['pass']));
foreach ($res as $r) {
    echo ($r['pass'] ? 'PASS ' : 'FAIL ') . $r['id'] . ' ' . $r['name'] . "\n    raw: " . $r['raw'] . "\n";
}
echo 'RESULT ' . (count($res) - count($fail)) . '/' . count($res) . ' ' . ($fail ? 'FAILED' : 'ALL PASS') . "\n";
exit($fail ? 1 : 0);
