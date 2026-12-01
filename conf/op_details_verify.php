<?php
/**
 * 算子细节增强专项校验（2026-11-24）
 * 依据：doc-view-11/197（行列转换）、579/580（拆列拆行）、577（分组汇总）、237（数据过滤）、286（计算列）
 * 用法：D:/wnmp/php/php.exe conf/op_details_verify.php
 */
$base = dirname(__DIR__);
require_once $base . '/core/Database.php';
require_once $base . '/app/Etl/EtlRepository.php';
require_once $base . '/app/Etl/ParamResolver.php';
require_once $base . '/app/Etl/ConnectorFactory.php';
require_once $base . '/app/Etl/PipelineRunner.php';
require_once $base . '/app/Etl/DataTransformEngine.php';
require_once $base . '/app/Etl/CleanRuleRuntime.php';

use App\Etl\EtlRepository;
use App\Etl\PipelineRunner;

$res = [];
function ck(string $id, string $name, bool $pass, string $raw = ''): void
{
    global $res; $res[] = compact('id', 'name', 'pass', 'raw');
}
function ds(array $rows): array
{
    return ['kind' => 'dataset', 'datasetType' => '内置数据集', 'dataset' => 't', 'datasetRows' => $rows];
}
function pv(PipelineRunner $runner, array $rows, string $type, array $cfg): array
{
    $ctx = ['task' => ['code' => 'OD', 'name' => '算子细节校验'], 'steps' => [], 'meta' => [],
            'params' => [], 'node_params' => [], 'loop_index' => 1, '_cleanRules' => []];
    return $runner->previewDataTransform([
        'source' => ds($rows),
        'operators' => [['type' => $type, 'enabled' => true, 'config' => $cfg]],
    ], $ctx, 50);
}

$runner = new PipelineRunner(new EtlRepository(), \App\Etl\ConnectorFactory::map());

// D1 doc-579：按字符数拆分（AAAAA 拆2列 → 空,A；拆3列 → 空,A,null）
$p = pv($runner, [['v' => 'AAAAA']], 'split_column', [
    'source' => 'v', 'mode' => 'charCount', 'charCount' => 2, 'columnCount' => 3,
    'targets' => ['c1', 'c2', 'c3'],
]);
ck('D1', '拆列按字符数 + 超量补 null', $p['ok'] && $p['rows'][0]['c1'] === 'AA'
    && $p['rows'][0]['c2'] === 'AA' && $p['rows'][0]['c3'] === 'A', json_encode($p, JSON_UNESCAPED_UNICODE));

// D2 doc-579：分隔符预设 + 重名自动后缀
$p = pv($runner, [['v' => '江苏省-常州市-新北区', 'v_1' => '占位']], 'split_column', [
    'source' => 'v', 'mode' => 'delimiter', 'delimiter' => '-', 'columnCount' => 3,
]);
ck('D2', '拆列默认命名 + 重名递增（v_1 已占用 → v_11）', $p['ok'] && $p['rows'][0]['v_1'] === '占位'
    && ($p['rows'][0]['v_11'] ?? null) === '江苏省', json_encode($p['rows'], JSON_UNESCAPED_UNICODE));

// D3 doc-580：拆行保留原始字段开关
$rows3 = [['id' => 1, 'teacher' => 'Alice', 'student' => 'candy,Anna,Ada', 'classroom' => 101]];
$p1 = pv($runner, $rows3, 'split_row', ['source' => 'student', 'delimiter' => ',', 'target' => 'student_拆分行结果', 'keepOriginal' => true]);
$p2 = pv($runner, $rows3, 'split_row', ['source' => 'student', 'delimiter' => ',', 'target' => 'student_拆分行结果', 'keepOriginal' => false]);
ck('D3', '拆行：保留原字段开启=3行且原列在，关闭=原列移除', $p1['ok'] && $p2['ok']
    && count($p1['rows']) === 3 && array_key_exists('student', $p1['rows'][0])
    && !array_key_exists('student', $p2['rows'][0])
    && $p1['rows'][2]['student_拆分行结果'] === 'Ada', json_encode([$p1['rows'], $p2['rows']], JSON_UNESCAPED_UNICODE));

// D4 doc-11：列转行「新建行值」改名 + 空值归一 NULL
$p = pv($runner, [['姓名' => '小明', '语文' => '', '数学' => 66]], 'row_column', [
    'mode' => 'columns_to_rows', 'columns' => [
        ['source' => '语文', 'rowValue' => 'AA'], ['source' => '数学', 'rowValue' => 'BB'],
    ], 'nameField' => '科目', 'valueField' => '分数',
]);
ck('D4', '列转行改名映射 + 空串→Null', $p['ok'] && count($p['rows']) === 2
    && $p['rows'][0]['科目'] === 'AA' && $p['rows'][0]['分数'] === null
    && (float) $p['rows'][1]['分数'] === 66.0, json_encode($p['rows'], JSON_UNESCAPED_UNICODE));

// D5 doc-197：行转列目标字段重命名 + 不匹配补 Null
$p = pv($runner, [
    ['NAME' => '小明', 'SUBJECT' => '语文', 'SCORE' => 85],
    ['NAME' => '小明', 'SUBJECT' => '数学', 'SCORE' => 68],
], 'row_column', [
    'mode' => 'rows_to_columns', 'groupBy' => ['NAME'], 'nameField' => 'SUBJECT', 'valueField' => 'SCORE',
    'targetFields' => [
        ['value' => '语文', 'name' => 'Chinese', 'selected' => true],
        ['value' => '数学', 'name' => 'Math', 'selected' => true],
        ['value' => '英语', 'name' => 'English', 'selected' => true],
    ],
]);
ck('D5', '行转列重命名 + 值不存在补 Null', $p['ok'] && count($p['rows']) === 1
    && (float) $p['rows'][0]['Chinese'] === 85.0 && (float) $p['rows'][0]['Math'] === 68.0
    && array_key_exists('English', $p['rows'][0]) && $p['rows'][0]['English'] === null,
    json_encode($p['rows'], JSON_UNESCAPED_UNICODE));

// D6 doc-197：重复分组键 fail loud，提示先分组汇总
$p = pv($runner, [
    ['NAME' => '张三', 'SUBJECT' => '语文', 'SCORE' => 90],
    ['NAME' => '张三', 'SUBJECT' => '语文', 'SCORE' => 80],
], 'row_column', [
    'mode' => 'rows_to_columns', 'groupBy' => ['NAME'], 'nameField' => 'SUBJECT', 'valueField' => 'SCORE',
]);
ck('D6', 'fail loud：行转列重复键提示先分组汇总', !$p['ok'] && str_contains((string) ($p['error'] ?? ''), '分组汇总'), json_encode($p, JSON_UNESCAPED_UNICODE));

// D7 doc-577：扩展聚合函数
$p = pv($runner, [
    ['g' => 'A', 'v' => 1], ['g' => 'A', 'v' => 2], ['g' => 'A', 'v' => null],
    ['g' => 'B', 'v' => 5], ['g' => 'B', 'v' => 5],
], 'group_aggregate', [
    'groupBy' => ['g'], 'aggregates' => [
        ['field' => 'v', 'func' => 'record_count', 'target' => 'cnt'],
        ['field' => 'v', 'func' => 'distinct_count', 'target' => 'dc'],
        ['field' => 'v', 'func' => 'median', 'target' => 'med'],
        ['field' => 'v', 'func' => 'variance', 'target' => 'var'],
    ],
]);
$a = $p['rows'][0] ?? [];
ck('D7', '分组汇总：记录个数含空值/去重计数/中位数/方差', $p['ok']
    && (int) ($a['cnt'] ?? -1) === 3 && (int) ($a['dc'] ?? -1) === 3
    && (float) ($a['med'] ?? -1) === 1.5 && (float) ($a['var'] ?? -1) === 0.5,
    json_encode($p['rows'], JSON_UNESCAPED_UNICODE));

// D8 doc-577：指标过滤条件（先过滤再算，不改分组粒度）
$p = pv($runner, [
    ['g' => 'A', 'v' => 1, 'ok' => 'Y'], ['g' => 'A', 'v' => 100, 'ok' => 'N'],
], 'group_aggregate', [
    'groupBy' => ['g'], 'aggregates' => [[
        'field' => 'v', 'func' => 'sum', 'target' => 'sum_ok',
        'filter' => ['logic' => 'AND', 'items' => [['field' => 'ok', 'op' => 'eq', 'value' => 'Y']]],
    ]],
]);
ck('D8', '指标汇总过滤条件：先过滤再计算', $p['ok'] && (float) ($p['rows'][0]['sum_ok'] ?? -1) === 1.0,
    json_encode($p['rows'], JSON_UNESCAPED_UNICODE));

// D9 doc-237：数据过滤新增运算符 不属于/介于/之前/之后/开头不是
$p = pv($runner, [
    ['v' => 'ABC', 'n' => 50, 'd' => '2023-06-01'],
    ['v' => 'XYZ', 'n' => 150, 'd' => '2024-06-01'],
    ['v' => '', 'n' => 200, 'd' => '2025-06-01'],
], 'filter', [
    'logic' => 'AND', 'items' => [
        ['field' => 'v', 'op' => 'not_in', 'value' => 'XYZ'],
        ['field' => 'n', 'op' => 'between', 'value' => '1,100'],
        ['field' => 'd', 'op' => 'before', 'value' => '2024-01-01'],
        ['field' => 'v', 'op' => 'not_starts', 'value' => 'Z'],
    ],
]);
ck('D9', '过滤：不属于/介于/之前/开头不是', $p['ok'] && count($p['rows']) === 1
    && $p['rows'][0]['v'] === 'ABC', json_encode($p['rows'], JSON_UNESCAPED_UNICODE));

// D10 doc-286/288：计算列白名单函数 + 类型转换
$p = pv($runner, [['name' => 'Lian', 'amount' => '10.6']], 'calc_column', [
    'target' => 'lower_name', 'expression' => 'LOWER({name})',
]);
$p2 = pv($runner, [['name' => 'ABC', 'amount' => 10.6]], 'calc_column', [
    'target' => ' doubled ', 'expression' => '{amount} * 2', 'outputType' => 'float',
]);
ck('D10', '计算列：LOWER 白名单函数', $p['ok'] && ($p['rows'][0]['lower_name'] ?? null) === 'lian',
    json_encode($p['rows'], JSON_UNESCAPED_UNICODE));
ck('D11', '计算列：outputType 类型转换', $p2['ok'] && (float) ($p2['rows'][0][' doubled '] ?? 0) === 21.2,
    json_encode($p2['rows'], JSON_UNESCAPED_UNICODE));

// D12 fail loud：计算列未知函数
$p = pv($runner, [['x' => 1]], 'calc_column', ['target' => 'y', 'expression' => 'SUM({x})']);
ck('D12', 'fail loud：计算列聚合函数白名单拒绝', !$p['ok'] && str_contains((string) ($p['error'] ?? ''), '白名单'), json_encode($p, JSON_UNESCAPED_UNICODE));

$fail = array_values(array_filter($res, static fn($r) => !$r['pass']));
foreach ($res as $r) {
    echo ($r['pass'] ? '[PASS] ' : '[FAIL] ') . $r['id'] . ' ' . $r['name'] . "\n";
    if (!$r['pass']) { echo '       ' . $r['raw'] . "\n"; }
}
echo "\n算子细节专项：" . (count($res) - count($fail)) . '/' . count($res) . " 通过\n";
exit($fail ? 1 : 0);
