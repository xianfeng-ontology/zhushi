<?php
/**
 * 2026-11-24：画布嵌套子流程 → 运行期执行判据。
 * 用画布 exportSteps 产生的结构（loop.config.body 递归）直接保存任务并 dry_run，
 * 验证 PipelineRunner 能按嵌套层级逐轮执行、深度上限 fail loud。
 * 临时任务用唯一前缀，finally 清理，不污染生产。
 */
$base = dirname(__DIR__);
require_once $base . '/core/Database.php';
require_once $base . '/app/Etl/EtlRepository.php';
require_once $base . '/app/Etl/ParamResolver.php';
require_once $base . '/app/Etl/ConnectorFactory.php';
require_once $base . '/app/Etl/PipelineRunner.php';

use App\Etl\EtlRepository;
use App\Etl\PipelineRunner;

$pass = 0; $fail = 0;
function ck(string $name, bool $ok, string $raw = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "OK   $name\n"; }
    else { $fail++; echo "FAIL $name" . ($raw ? " :: $raw" : '') . "\n"; }
}

$repo = new EtlRepository();
$pdo = Database::pdo();
$code = 'ZS_NEST_' . bin2hex(random_bytes(3));
$virtual = ['type' => 'virtual', 'name' => '体步骤', 'enabled' => 1, 'config' => []];
$innerLoop = [
    'type' => 'loop', 'name' => '内层循环', 'enabled' => 1,
    'config' => [
        'loopType' => 'FOREACH', 'maxLoop' => 10, 'source' => ['params' => [['name' => 'pv']]],
        '_ui' => ['parent' => 2, 'x' => 20, 'y' => 48],
        'body' => [$virtual],
    ],
];
$steps = [
    ['seq' => 1, 'type' => 'param_assignment', 'name' => '循环对象', 'enabled' => 1, 'depends_on' => [],
     'config' => ['source' => ['kind' => 'db'], 'outputs' => [
         ['param' => 'pv', 'field' => 'pv', 'type' => 'string', 'default' => 'A,B'],
     ]]],
    ['seq' => 2, 'type' => 'loop', 'name' => '外层循环', 'enabled' => 1, 'depends_on' => [1],
     'config' => [
         'loopType' => 'FOREACH', 'maxLoop' => 100, 'separator' => ',',
         'source' => ['params' => [['name' => 'pv']]],
         'body' => [$innerLoop, $virtual],
     ]],
];

try {
    $repo->saveTask(['code' => $code, 'name' => '嵌套子流程验证', 'source_id' => 0,
                     'trigger_type' => 'manual', 'status' => 'draft'], $steps);
    $runner = new PipelineRunner($repo, \App\Etl\ConnectorFactory::map());
    $run = $runner->run($code, ['dry_run' => true]);
    $outer = $run['steps'][1]['result'] ?? [];
    $body = is_array($outer['body_results'] ?? null) ? $outer['body_results'] : [];
    $nested = array_values(array_filter($body, function ($r) {
        return (($r['result'] ?? [])['loop_type'] ?? '') === 'FOREACH';
    }));
    ck('两层嵌套循环可运行且外层执行 2 轮',
        !empty($run['ok']) && (int) ($outer['loop_items'] ?? 0) === 2 && count($body) === 4,
        'ok=' . (int) !empty($run['ok']) . ' items=' . ($outer['loop_items'] ?? '?') . ' body=' . count($body));
    ck('内层循环在外层每轮各执行一次',
        count($nested) === 2 && (int) (($nested[0]['result'] ?? [])['loop_iterations'] ?? 0) === 1
        && (int) (($nested[1]['result'] ?? [])['loop_iterations'] ?? 0) === 1,
        'nested=' . count($nested));

    // 六层嵌套：第 5 层以内可执行，超过上限必须报错（运行期 depth >= 5 拒绝）
    $deepBody = $virtual;
    for ($i = 6; $i >= 1; $i--) {
        $deepBody = ['type' => 'loop', 'name' => 'L' . $i, 'enabled' => 1,
            'config' => ['loopType' => 'FOREACH', 'maxLoop' => 2,
                         'source' => ['params' => [['name' => 'pv']]], 'body' => [$deepBody]]];
    }
    $deepSteps = [$steps[0], ['seq' => 2, 'type' => 'loop', 'name' => '深层', 'enabled' => 1,
        'depends_on' => [1], 'config' => $deepBody['config']]];
    $codeDeep = $code . 'D';
    $repo->saveTask(['code' => $codeDeep, 'name' => '深层嵌套验证', 'source_id' => 0,
                     'trigger_type' => 'manual', 'status' => 'draft'], $deepSteps);
    $deepRun = $runner->run($codeDeep, ['dry_run' => true]);
    ck('超过 5 层嵌套被拒绝且不静默执行', empty($deepRun['ok']) &&
        str_contains((string) ($deepRun['error'] ?? ''), '循环嵌套超过 5 层'),
        'ok=' . (int) !empty($deepRun['ok']) . ' err=' . ($deepRun['error'] ?? ''));
} finally {
    foreach ([$code, $code . 'D'] as $c) {
        foreach ([
            "DELETE FROM etl_publish_log WHERE task_code='" . $c . "'",
            "DELETE FROM etl_task_draft WHERE task_code='" . $c . "'",
            "DELETE FROM etl_step WHERE task_id IN (SELECT id FROM etl_task WHERE code='" . $c . "')",
            "DELETE FROM etl_task WHERE code='" . $c . "'",
        ] as $sql) { try { $pdo->exec($sql); } catch (\Throwable $ignore) {} }
    }
}

echo 'RESULT ' . $pass . '/' . ($pass + $fail) . "\n";
exit($fail ? 1 : 0);
