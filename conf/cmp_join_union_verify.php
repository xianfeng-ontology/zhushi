<?php
/**
 * FDL 数据比对/上下合并/数据关联 专项校验（2026-11-24）
 * 用法：D:/wnmp/php/php.exe conf/cmp_join_union_verify.php
 * 通过 PipelineRunner::previewDataTransform 只读预览，不写库、不改生产。
 */
$base = dirname(__DIR__);
require_once $base . '/core/Database.php';
require_once $base . '/app/Etl/EtlRepository.php';
require_once $base . '/app/Etl/ParamResolver.php';
require_once $base . '/app/Etl/ConnectorFactory.php';
require_once $base . '/app/Etl/PipelineRunner.php';
require_once $base . '/app/Etl/DataTransformEngine.php';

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
function pv(PipelineRunner $runner, array $cfg, array $params = []): array
{
    $ctx = ['task' => ['code' => 'CJU', 'name' => '比对合并关联校验'], 'steps' => [], 'meta' => [],
            'params' => $params, 'node_params' => [], 'loop_index' => 1];
    return $runner->previewDataTransform($cfg, $ctx, 20);
}

$runner = new PipelineRunner(new EtlRepository(), \App\Etl\ConnectorFactory::map());
$english = [['姓名' => '张三', '英语' => 80], ['姓名' => '李四', '英语' => 70], ['姓名' => '王五', '英语' => 90]];
$math = [['姓名' => '张三', '数学' => 90], ['姓名' => '李四', '数学' => 60], ['姓名' => '赵六', '数学' => 88]];

// J1 左关联 + 输出字段白名单 + 多字段且关系
$p = pv($runner, [
    'source' => ds($english),
    'inputs' => [['name' => 'm', 'kind' => 'dataset', 'datasetType' => '内置数据集', 'datasetRows' => $math]],
    'operators' => [['type' => 'join', 'enabled' => true, 'config' => [
        'input' => 'm', 'type' => 'left', 'keys' => [['left' => '姓名', 'right' => '姓名']],
        'outputFields' => ['姓名', '英语', '数学'], 'renameSuffix' => true,
    ]]],
]);
$zs = null; $ww = null;
foreach ($p['rows'] as $r) { if ($r['姓名'] === '张三') { $zs = $r; } if ($r['姓名'] === '王五') { $ww = $r; } }
ck('J1', '左连接 + 多字段键 + 输出字段白名单', $p['ok'] && count($p['rows']) === 3
    && (int) ($zs['数学'] ?? -1) === 90 && array_key_exists('数学', $ww ?? []) && $ww['数学'] === null
    && array_keys($p['rows'][0]) === ['姓名', '英语', '数学'], json_encode($p, JSON_UNESCAPED_UNICODE));

// J2 右连接：右表为基础，左表无匹配填 null
$p = pv($runner, [
    'source' => ds($english),
    'inputs' => [['name' => 'm', 'kind' => 'dataset', 'datasetType' => '内置数据集', 'datasetRows' => $math]],
    'operators' => [['type' => 'join', 'enabled' => true, 'config' => [
        'input' => 'm', 'type' => 'right', 'keys' => [['left' => '姓名', 'right' => '姓名']],
    ]]],
]);
$zl = null;
foreach ($p['rows'] as $r) { if ($r['姓名'] === '赵六') { $zl = $r; } }
ck('J2', '右连接保留右表全部 + 左列填 null', $p['ok'] && count($p['rows']) === 3
    && $zl !== null && array_key_exists('英语', $zl) && $zl['英语'] === null && (int) ($zl['数学'] ?? -1) === 88,
    json_encode($p, JSON_UNESCAPED_UNICODE));

// J3 内连接 + 全外连接
$pIn = pv($runner, [
    'source' => ds($english),
    'inputs' => [['name' => 'm', 'kind' => 'dataset', 'datasetType' => '内置数据集', 'datasetRows' => $math]],
    'operators' => [['type' => 'join', 'enabled' => true, 'config' => [
        'input' => 'm', 'type' => 'inner', 'leftKey' => '姓名', 'rightKey' => '姓名']]],
]);
$pFull = pv($runner, [
    'source' => ds($english),
    'inputs' => [['name' => 'm', 'kind' => 'dataset', 'datasetType' => '内置数据集', 'datasetRows' => $math]],
    'operators' => [['type' => 'join', 'enabled' => true, 'config' => [
        'input' => 'm', 'type' => 'full', 'leftKey' => '姓名', 'rightKey' => '姓名']]],
]);
ck('J3', '内连接取交集 + 全外连接取并集', $pIn['ok'] && count($pIn['rows']) === 2
    && $pFull['ok'] && count($pFull['rows']) === 4,
    'in=' . count($pIn['rows']) . ' full=' . count($pFull['rows']));

// J4 多表串行关联 + 同名字段后缀（关联后计算列：语文+历史，doc-view-45）
$p = pv($runner, [
    'source' => ds([['姓名' => '张三', '语文' => 80]]),
    'inputs' => [
        ['name' => 'hist', 'kind' => 'dataset', 'datasetType' => '内置数据集', 'datasetRows' => [['姓名' => '张三', '历史' => 70]]],
        ['name' => 'eng', 'kind' => 'dataset', 'datasetType' => '内置数据集', 'datasetRows' => [['姓名' => '张三', '英语' => 60]]],
    ],
    'operators' => [
        ['type' => 'join', 'enabled' => true, 'config' => ['input' => 'hist', 'type' => 'left', 'leftKey' => '姓名', 'rightKey' => '姓名']],
        ['type' => 'join', 'enabled' => true, 'config' => ['input' => 'eng', 'type' => 'left', 'leftKey' => '姓名', 'rightKey' => '姓名']],
        ['type' => 'calc_column', 'enabled' => true, 'config' => ['target' => '总分', 'expression' => '{语文} + {历史} + {英语}']],
    ],
]);
ck('J4', '多表串行关联 + 关联后计算列', $p['ok'] && count($p['rows']) === 1
    && (int) ($p['rows'][0]['总分'] ?? -1) === 210
    && (int) ($p['rows'][0]['历史'] ?? -1) === 70 && (int) ($p['rows'][0]['英语'] ?? -1) === 60,
    json_encode($p, JSON_UNESCAPED_UNICODE));

// J5 同名字段后缀 column1
$p = pv($runner, [
    'source' => ds([['ID' => '1', 'name' => '左']]),
    'inputs' => [['name' => 'r', 'kind' => 'dataset', 'datasetType' => '内置数据集', 'datasetRows' => [['ID' => '1', 'name' => '右']]]],
    'operators' => [['type' => 'join', 'enabled' => true, 'config' => [
        'input' => 'r', 'type' => 'left', 'leftKey' => 'ID', 'rightKey' => 'ID', 'renameSuffix' => true]]],
]);
ck('J5', '同名字段自动加后缀', $p['ok'] && ($p['rows'][0]['name'] ?? '') === '左'
    && ($p['rows'][0]['name1'] ?? '') === '右', json_encode($p, JSON_UNESCAPED_UNICODE));

// C1 数据比对四标记 + 默认 Identical + 比对详情
$src = [['ID' => '1', 'sales' => 10], ['ID' => '2', 'sales' => 20], ['ID' => '4', 'sales' => 40]];
$tgt = [['ID' => '1', 'sales' => 10], ['ID' => '2', 'sales' => 25], ['ID' => '3', 'sales' => 30]];
$cmpCfg = [
    'source' => ds($src),
    'inputs' => [['name' => 't', 'kind' => 'dataset', 'datasetType' => '内置数据集', 'datasetRows' => $tgt]],
    'operators' => [['type' => 'compare', 'enabled' => true, 'config' => [
        'input' => 't', 'pk' => ['ID'], 'fields' => ['sales'], 'detail' => true]]],
];
$p = pv($runner, $cmpCfg);
$marks = [];
foreach ($p['rows'] as $r) { $marks[$r['ID']] = $r['fdl_comparison_type']; }
$detail = $p['operators'][0]['compare_detail'] ?? [];
ck('C1', '比对四标记 + 详情统计', $p['ok'] && $marks === ['1' => 'Identical', '2' => 'Changed', '4' => 'Added', '3' => 'Removed']
    && ($detail['identical'] ?? -1) === 1 && ($detail['changed'] ?? -1) === 1
    && ($detail['added'] ?? -1) === 1 && ($detail['removed'] ?? -1) === 1,
    json_encode($p, JSON_UNESCAPED_UNICODE));

// C2 一键互换比对源
$pSwap = pv($runner, array_merge($cmpCfg, ['operators' => [['type' => 'compare', 'enabled' => true, 'config' => [
    'input' => 't', 'pk' => ['ID'], 'fields' => ['sales'], 'swap' => true]]]]));
$m2 = [];
foreach ($pSwap['rows'] as $r) { $m2[$r['ID']] = $r['fdl_comparison_type']; }
ck('C2', '互换比对源（左右表角色对调）', $pSwap['ok'] && ($m2['3'] ?? '') === 'Added'
    && ($m2['4'] ?? '') === 'Removed', json_encode($pSwap, JSON_UNESCAPED_UNICODE));

// C3 比对表返回字段（_id）+ 重名后缀
$p = pv($runner, [
    'source' => ds([['ID' => '1', 'name' => '来源']]),
    'inputs' => [['name' => 't', 'kind' => 'dataset', 'datasetType' => '内置数据集', 'datasetRows' => [['ID' => '1', 'name' => '目标', '_id' => 'abc123']]]],
    'operators' => [['type' => 'compare', 'enabled' => true, 'config' => [
        'input' => 't', 'pk' => ['ID'], 'fields' => ['name'], 'rightFields' => ['name', '_id']]]],
]);
ck('C3', '比对表返回字段 + 重名列后缀', $p['ok'] && ($p['rows'][0]['_id'] ?? '') === 'abc123'
    && ($p['rows'][0]['name'] ?? '') === '来源' && ($p['rows'][0]['name1'] ?? '') === '目标',
    json_encode($p, JSON_UNESCAPED_UNICODE));

// C4 比对后更新时间列：计算列 now() 使用任务参数 cyctime
$p = pv($runner, [
    'source' => ds([['ID' => '1', 'sales' => 10]]),
    'inputs' => [['name' => 't', 'kind' => 'dataset', 'datasetType' => '内置数据集', 'datasetRows' => [['ID' => '1', 'sales' => 9]]]],
    'operators' => [
        ['type' => 'compare', 'enabled' => true, 'config' => ['input' => 't', 'pk' => ['ID'], 'fields' => ['sales']]],
        ['type' => 'calc_column', 'enabled' => true, 'config' => ['target' => 'update', 'expression' => 'now()']],
    ],
], ['cyctime' => '2026-11-24 09:30:00']);
ck('C4', 'now() 取任务运行时间（比对后更新时间列）', $p['ok']
    && ($p['rows'][0]['update'] ?? '') === '2026-11-24 09:30:00',
    json_encode($p, JSON_UNESCAPED_UNICODE));

// U1 上下合并：多表 + 同名映射 + 合并去重
$p = pv($runner, [
    'source' => ds([['合同编号' => 'A', '金额' => 100], ['合同编号' => 'B', '金额' => 200]]),
    'inputs' => [
        ['name' => 'sh', 'kind' => 'dataset', 'datasetType' => '内置数据集', 'datasetRows' => [['合同编号' => 'C', '金额' => 300]]],
        ['name' => 'bj', 'kind' => 'dataset', 'datasetType' => '内置数据集', 'datasetRows' => [['合同编号' => 'B', '金额' => 200]]],
    ],
    'operators' => [['type' => 'union', 'enabled' => true, 'config' => [
        'input' => ['sh', 'bj'], 'mode' => 'distinct', 'mappingMode' => 'name']]],
]);
$ids = array_column($p['rows'], '合同编号'); sort($ids);
ck('U1', '多表上下合并 + 同名映射 + 去重', $p['ok'] && $ids === ['A', 'B', 'C'],
    json_encode($p, JSON_UNESCAPED_UNICODE));

// U2 合并不去重 + 顺序映射（字段含义不同）
$p = pv($runner, [
    'source' => ds([['ID' => '1', 'V' => '左']]),
    'inputs' => [['name' => 'r', 'kind' => 'dataset', 'datasetType' => '内置数据集', 'datasetRows' => [['ID' => '1', 'V' => '左']]]],
    'operators' => [['type' => 'union', 'enabled' => true, 'config' => [
        'input' => 'r', 'mode' => 'all', 'mappingMode' => 'order']]],
]);
ck('U2', '合并不去重保留重复记录', $p['ok'] && count($p['rows']) === 2,
    json_encode($p, JSON_UNESCAPED_UNICODE));

// U3 手动映射 + 结果字段重命名 + 缺字段填空
$p = pv($runner, [
    'source' => ds([['总价人民币' => 100, '销售地区' => '上海']]),
    'inputs' => [['name' => 'bj', 'kind' => 'dataset', 'datasetType' => '内置数据集', 'datasetRows' => [['合同总价' => 200, '地区' => '北京']]]],
    'operators' => [['type' => 'union', 'enabled' => true, 'config' => [
        'input' => 'bj', 'mode' => 'all', 'mappingMode' => 'custom',
        'columns' => [
            ['name' => '合同总价', 'sources' => ['main' => '总价人民币', 'bj' => '合同总价']],
            ['name' => '签约地区', 'sources' => ['main' => '销售地区', 'bj' => '地区']],
            ['name' => '备注', 'sources' => []],
        ],
        'resultFields' => ['合同总价', '签约地区', '备注']]]],
]);
ck('U3', '手动映射 + 字段重命名 + 缺字段填 null', $p['ok'] && count($p['rows']) === 2
    && (int) ($p['rows'][0]['合同总价'] ?? -1) === 100
    && ($p['rows'][0]['签约地区'] ?? '') === '上海'
    && (int) ($p['rows'][1]['合同总价'] ?? -1) === 200 && ($p['rows'][1]['签约地区'] ?? '') === '北京'
    && array_key_exists('备注', $p['rows'][0]) && $p['rows'][0]['备注'] === null,
    json_encode($p, JSON_UNESCAPED_UNICODE));

// U4 fail loud：custom 无 columns 必须报错
$p = pv($runner, [
    'source' => ds([['ID' => '1']]),
    'operators' => [['type' => 'union', 'enabled' => true, 'config' => [
        'input' => [], 'mode' => 'all', 'mappingMode' => 'custom']]],
]);
ck('U4', '手动映射缺 columns 明确报错', !$p['ok'] && strpos($p['error'], 'columns') !== false, $p['error'] ?? '');

$pass = 0; $fail = 0;
foreach ($res as $r) {
    if ($r['pass']) { $pass++; echo "OK   {$r['id']} {$r['name']}\n"; }
    else { $fail++; echo "FAIL {$r['id']} {$r['name']}" . ($r['raw'] ? ' :: ' . $r['raw'] : '') . "\n"; }
}
echo "RESULT {$pass}/" . ($pass + $fail) . "\n";
exit($fail ? 1 : 0);
