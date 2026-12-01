<?php
/**
 * 2026-11-24：数据转换独立画布（真 DAG 拓扑执行）专项判据
 * 覆盖：乱序拓扑、多输入汇聚、分叉/汇合、分支输出、旧线性配置兼容、fail loud。
 */
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../app/Etl/EtlRepository.php';
require_once __DIR__ . '/../app/Etl/ParamResolver.php';
require_once __DIR__ . '/../app/Etl/ConnectorFactory.php';
require_once __DIR__ . '/../app/Etl/CleanRuleRuntime.php';
require_once __DIR__ . '/../app/Etl/DataTransformEngine.php';
require_once __DIR__ . '/../app/Etl/PipelineRunner.php';

$pass = 0; $fail = 0;
function ck(string $name, bool $ok, string $extra = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "OK   $name\n"; }
    else { $fail++; echo "FAIL $name" . ($extra ? " :: $extra" : '') . "\n"; }
}
$runner = new App\Etl\PipelineRunner(new App\Etl\EtlRepository(), App\Etl\ConnectorFactory::map());
function ctx(): array
{
    return ['task' => ['code' => 'VERIFY_SUB'], 'steps' => [], 'meta' => [],
            'params' => [], 'node_params' => [], 'loop_index' => 1];
}
function pv($runner, array $cfg, int $limit = 5): array
{
    return $runner->previewDataTransform($cfg, ctx(), $limit);
}
function ds(array $rows): array
{
    return ['kind' => 'dataset', 'datasetType' => '内置数据集', 'dataset' => 't', 'datasetRows' => $rows];
}
function inputNode(int $seq, string $name, array $rows, string $port): array
{
    return ['seq' => $seq, 'type' => 'input_dataset', 'name' => $name, 'portName' => $port,
            'config' => ['source' => ds($rows)]];
}

// G01 乱序节点 + 双输入汇聚：拓扑顺序必须是输入先于关联，而非数组顺序
$g = ['nodes' => [
    inputNode(3, '客户', [['id' => 1, 'name' => '甲'], ['id' => 2, 'name' => '乙']], '客户'),
    inputNode(1, '订单', [['id' => 1, 'amt' => 10], ['id' => 3, 'amt' => 30]], 'main'),
    ['seq' => 2, 'type' => 'join', 'name' => '关联', 'config' => ['input' => '客户', 'type' => 'left',
        'keys' => [['left' => 'id', 'right' => 'id']]]],
    ['seq' => 4, 'type' => 'out_param', 'name' => '输出', 'config' => ['name' => 'out', 'type' => 'param', 'branch' => '', 'config' => ['param' => 'out']]],
], 'edges' => [['from' => 1, 'to' => 2], ['from' => 3, 'to' => 2], ['from' => 2, 'to' => 4]]];
$p = pv($runner, ['graph' => $g]);
$topo = [];
foreach ($p['operators'] as $m) { if (isset($m['seq'])) { $topo[] = $m['seq']; } }
ck('G01 乱序子图拓扑执行+双输入汇聚', $p['ok'] && count($p['rows']) === 2
    && $p['rows'][0]['name'] === '甲' && !isset($p['rows'][1]['name'])
    && $topo[0] === 1 && $topo[1] === 3 && $topo[2] === 2, json_encode($p, JSON_UNESCAPED_UNICODE));

// G02 链式算子：filter → calc_column
$g2 = ['nodes' => [
    inputNode(1, '源', [['v' => 'A', 'n' => 1], ['v' => 'B', 'n' => 2], ['v' => 'A', 'n' => 3]], 'main'),
    ['seq' => 2, 'type' => 'filter', 'name' => '过滤', 'config' => ['logic' => 'AND',
        'items' => [['field' => 'v', 'op' => 'eq', 'value' => 'A']]]],
    ['seq' => 3, 'type' => 'calc_column', 'name' => '计算列', 'config' => ['target' => 'dbl',
        'expression' => '{n} * 2']],
], 'edges' => [['from' => 1, 'to' => 2], ['from' => 2, 'to' => 3]]];
$p2 = pv($runner, ['graph' => $g2]);
ck('G02 算子链按拓扑顺序执行', $p2['ok'] && count($p2['rows']) === 2
    && (string) ($p2['rows'][0]['dbl'] ?? '') === '2' && (string) ($p2['rows'][1]['dbl'] ?? '') === '6',
    json_encode($p2, JSON_UNESCAPED_UNICODE));

// G03 分支 + 输出绑定：分支 A 保留 A 行，主流输出全部
$g3 = ['nodes' => [
    inputNode(1, '源', [['v' => 'A'], ['v' => 'B']], 'main'),
    ['seq' => 2, 'type' => 'branch', 'name' => '分发', 'config' => ['enabled' => true, 'branches' => [
        ['name' => 'A组', 'columns' => ['v'], 'conditions' => ['logic' => 'AND',
            'items' => [['field' => 'v', 'op' => 'eq', 'value' => 'A']]]]]]],
    ['seq' => 3, 'type' => 'out_db', 'name' => 'A组输出', 'config' => ['name' => 'a_out', 'type' => 'db',
        'branch' => 'A组', 'config' => ['table' => 't_a', 'writeMode' => 'append']]],
    ['seq' => 4, 'type' => 'out_api', 'name' => '主流输出', 'config' => ['name' => 'all_out', 'type' => 'api',
        'branch' => '', 'config' => ['url' => 'http://127.0.0.1/x']]],
], 'edges' => [['from' => 1, 'to' => 2], ['from' => 2, 'to' => 3], ['from' => 2, 'to' => 4]]];
$p3 = pv($runner, ['graph' => $g3]);
$direct = App\Etl\DataTransformEngine::executeGraph($g3, ctx(), static function (array $s): array {
    return $s['datasetRows'] ?? [];
});
$outs = [];
foreach ($direct['outputs'] as $o) { $outs[$o['name']] = $o; }
ck('G03 分支数据 + 输出节点分支绑定', $p3['ok'] && ($p3['branches']['A组']['count'] ?? -1) === 1
    && count($outs) === 2 && $outs['a_out']['config']['table'] === 't_a'
    && $outs['a_out']['branch'] === 'A组' && $outs['all_out']['branch'] === '',
    json_encode([$p3['branches'], $outs], JSON_UNESCAPED_UNICODE));

// G04 预览输出包含 branches 统计
ck('G04 预览返回分支统计', isset($p3['branches']['A组']['count']) && $p3['branches']['A组']['count'] === 1,
    json_encode($p3['branches'], JSON_UNESCAPED_UNICODE));

// G05 旧线性配置原样可用（无 graph）
$legacy = ['source' => ds([['v' => 'A'], ['v' => 'B']]), 'operators' => [
    ['type' => 'filter', 'name' => '过滤', 'enabled' => true, 'config' => ['logic' => 'AND',
        'items' => [['field' => 'v', 'op' => 'eq', 'value' => 'A']]]]]];
$p5 = pv($runner, $legacy);
ck('G05 旧四页签线性配置兼容', $p5['ok'] && count($p5['rows']) === 1 && $p5['rows'][0]['v'] === 'A',
    json_encode($p5, JSON_UNESCAPED_UNICODE));

// G06 成环 fail loud
$bad = $g2; $bad['edges'][] = ['from' => 3, 'to' => 1];
$p6 = pv($runner, ['graph' => $bad]);
ck('G06 子图有环明确报错', !$p6['ok'] && strpos((string) $p6['error'], '环') !== false,
    json_encode($p6, JSON_UNESCAPED_UNICODE));

// G07 seq 重复 fail loud
$bad7 = $g2; $bad7['nodes'][1]['seq'] = 1;
$p7 = pv($runner, ['graph' => $bad7]);
ck('G07 seq 重复明确报错', !$p7['ok'] && strpos((string) $p7['error'], 'seq') !== false,
    json_encode($p7, JSON_UNESCAPED_UNICODE));

// G08 具名输入未连接 fail loud
$bad8 = $g; $bad8['edges'] = [['from' => 1, 'to' => 2], ['from' => 2, 'to' => 4]];
$p8 = pv($runner, ['graph' => $bad8]);
ck('G08 具名输入缺失明确报错', !$p8['ok'] && strpos((string) $p8['error'], '具名输入') !== false,
    json_encode($p8, JSON_UNESCAPED_UNICODE));

// G09 输出引用不存在的分支 fail loud
$bad9 = $g3; $bad9['nodes'][2]['config']['branch'] = '不存在';
$p9 = pv($runner, ['graph' => $bad9]);
ck('G09 输出分支不存在明确报错', !$p9['ok'] && strpos((string) $p9['error'], '分支') !== false,
    json_encode($p9, JSON_UNESCAPED_UNICODE));

// G10 连线端点不存在 fail loud
$bad10 = $g2; $bad10['edges'][0]['to'] = 99;
$p10 = pv($runner, ['graph' => $bad10]);
ck('G10 连线端点不存在明确报错', !$p10['ok'] && strpos((string) $p10['error'], '端点') !== false,
    json_encode($p10, JSON_UNESCAPED_UNICODE));

// G11 端口名重复 fail loud
$bad11 = $g; $bad11['nodes'][0]['portName'] = 'main';
$p11 = pv($runner, ['graph' => $bad11]);
ck('G11 输入端口名重复明确报错', !$p11['ok'] && strpos((string) $p11['error'], '端口名重复') !== false,
    json_encode($p11, JSON_UNESCAPED_UNICODE));

// G12 未知算子类型 fail loud
$bad12 = $g2; $bad12['nodes'][1]['type'] = 'not_an_op';
$p12 = pv($runner, ['graph' => $bad12]);
ck('G12 未知算子类型明确报错', !$p12['ok'] && strpos((string) $p12['error'], '未知算子类型') !== false,
    json_encode($p12, JSON_UNESCAPED_UNICODE));

echo "\n结果: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
