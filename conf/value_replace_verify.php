<?php
/**
 * FDL 值替换算子 + 全局清洗规则 专项校验（2026-11-24）
 * 依据：doc-view-574（值替换）、846（全局清洗规则）、40（字段名规则）、874/875/876（最佳实践）
 * 用法：D:/wnmp/php/php.exe conf/value_replace_verify.php
 * 全部走 previewDataTransform 只读预览；不写库、不改生产。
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
use App\Etl\CleanRuleRuntime;

$res = [];
function ck(string $id, string $name, bool $pass, string $raw = ''): void
{
    global $res; $res[] = compact('id', 'name', 'pass', 'raw');
}
function ds(array $rows): array
{
    return ['kind' => 'dataset', 'datasetType' => '内置数据集', 'dataset' => 't', 'datasetRows' => $rows];
}
function pv(PipelineRunner $runner, array $cfg, array $cleanRules = []): array
{
    $ctx = ['task' => ['code' => 'VR', 'name' => '值替换校验'], 'steps' => [], 'meta' => [],
            'params' => [], 'node_params' => [], 'loop_index' => 1,
            '_cleanRules' => CleanRuleRuntime::normalize($cleanRules)];
    return $runner->previewDataTransform($cfg, $ctx, 20);
}
function op(array $cfg): array
{
    return [['type' => 'value_replace', 'enabled' => true, 'name' => '值替换', 'config' => $cfg]];
}

$runner = new PipelineRunner(new EtlRepository(), \App\Etl\ConnectorFactory::map());
$scores = [
    ['id' => 1, 'name' => '王兰', '课程' => '美术', 'level' => '优秀', '考试时间' => '2023-11-18'],
    ['id' => 2, 'name' => '赵涵', '课程' => '美术', 'level' => '及格', '考试时间' => '2023-11-18'],
    ['id' => 3, 'name' => '张瑶', '课程' => '美术', 'level' => '良好', '考试时间' => '2023-11-18'],
    ['id' => 4, 'name' => '李玲', '课程' => '美术', 'level' => '良好', '考试时间' => '2023-11-18'],
];

// V1 doc-574 实例：level 优秀→5 / 良好→3 / 及格→1，替换原列，其余列保留
$p = pv($runner, ['source' => ds($scores), 'operators' => op([
    'fieldRules' => [[
        'fields' => ['level'], 'resultMode' => 'replace_original', 'ruleType' => 'replace', 'ruleSource' => 'inline',
        'inline' => ['matchMode' => 'exact', 'entries' => [
            ['source' => ['kind' => 'custom', 'value' => '优秀'], 'target' => ['kind' => 'custom', 'value' => '5']],
            ['source' => ['kind' => 'custom', 'value' => '良好'], 'target' => ['kind' => 'custom', 'value' => '3']],
            ['source' => ['kind' => 'custom', 'value' => '及格'], 'target' => ['kind' => 'custom', 'value' => '1']],
        ]],
        'noMatch' => ['policy' => 'keep_original'],
    ]],
])]);
$lv = array_column($p['rows'], 'level');
ck('V1', 'doc-574 实例：优秀/及格/良好 → 5/1/3，替换原列', $p['ok'] && $lv === ['5', '1', '3', '3']
    && array_keys($p['rows'][0]) === ['id', 'name', '课程', 'level', '考试时间'], json_encode($p, JSON_UNESCAPED_UNICODE));

// V2 新增对应列：默认名 原字段_替换，可编辑列名，原列保留
$p = pv($runner, ['source' => ds($scores), 'operators' => op([
    'fieldRules' => [[
        'fields' => ['level'], 'resultMode' => 'add_column', 'newColumnNames' => ['level' => '等级分'],
        'ruleType' => 'replace', 'ruleSource' => 'inline',
        'inline' => ['matchMode' => 'exact', 'entries' => [
            ['source' => ['kind' => 'custom', 'value' => '优秀'], 'target' => ['kind' => 'custom', 'value' => '5']],
        ]],
        'noMatch' => ['policy' => 'keep_original'],
    ]],
])]);
$r0 = $p['rows'][0] ?? [];
ck('V2', '新增对应列可编辑列名，原列保留', $p['ok'] && ($r0['level'] ?? null) === '优秀'
    && ($r0['等级分'] ?? null) === '5', json_encode($r0, JSON_UNESCAPED_UNICODE));

// V3 未命中四种处理：保持原值 / 自定义字符 / 空字符串 / Null值
$one = [['level' => '未知']];
$policies = [
    'keep_original' => ['keep', '未知'],
    'custom' => ['custom', 'X'],
    'empty_string' => ['empty', ''],
    'null_value' => ['null', null],
];
$allOk = true; $raw3 = [];
foreach ($policies as $policy => $expect) {
    $p = pv($runner, ['source' => ds($one), 'operators' => op([
        'fieldRules' => [[
            'fields' => ['level'], 'ruleType' => 'replace', 'ruleSource' => 'inline',
            'inline' => ['matchMode' => 'exact', 'entries' => [
                ['source' => ['kind' => 'custom', 'value' => '优秀'], 'target' => ['kind' => 'custom', 'value' => '5']],
            ]],
            'noMatch' => ['policy' => $policy, 'customValue' => $expect[1]],
        ]],
    ])]);
    $row0 = $p['rows'][0] ?? [];
    $got = array_key_exists('level', $row0) ? $row0['level'] : 'MISSING';
    $ok = $p['ok'] && ($expect[0] === 'null' ? $got === null : $got === $expect[1]);
    $allOk = $allOk && $ok; $raw3[$policy] = $got;
}
ck('V3', '不满足替换的值：保持原值/自定义/空字符串/Null', $allOk, json_encode($raw3, JSON_UNESCAPED_UNICODE));

// V4 doc-846 + 874：部分匹配正则去空格（引用全局替换规则）
$cleanRules = [[
    'id' => 1, 'name' => '删除空格', 'op' => 'replace_exact',
    'pattern' => json_encode(['type' => 'replace', 'match_mode' => 'partial', 'entries' => [
        ['source' => ['kind' => 'regex', 'value' => '\s+'], 'target' => ['kind' => 'empty_string']],
    ]], JSON_UNESCAPED_UNICODE),
]];
$p = pv($runner, ['source' => ds([['productname' => '果汁 水果'], ['productname' => '苹果 果汁']]), 'operators' => op([
    'fieldRules' => [[
        'fields' => ['productname'], 'resultMode' => 'add_column', 'ruleType' => 'replace', 'ruleSource' => 'global',
        'globalRuleId' => '1', 'newColumnNames' => ['productname' => 'productname_替换'],
    ]],
])], $cleanRules);
ck('V4', 'doc-874：全局替换规则 部分匹配正则 \\s+ 去空格 + 新增列', $p['ok']
    && ($p['rows'][0]['productname_替换'] ?? null) === '果汁水果'
    && ($p['rows'][1]['productname_替换'] ?? null) === '苹果果汁', json_encode($p, JSON_UNESCAPED_UNICODE));

// V5 doc-875：公式规则 LOWER(@[column])
$cleanRules2 = [[
    'id' => 2, 'name' => '转小写', 'op' => 'formula',
    'pattern' => json_encode(['type' => 'formula', 'expression' => 'LOWER(@[column])'], JSON_UNESCAPED_UNICODE),
]];
$p = pv($runner, ['source' => ds([['product name' => 'Meishan Steel 1650 Continuous Casting']]), 'operators' => op([
    'fieldRules' => [[
        'fields' => ['product name'], 'resultMode' => 'add_column', 'ruleType' => 'formula', 'ruleSource' => 'global',
        'globalRuleId' => '2', 'newColumnNames' => ['product name' => 'product name_替换'],
    ]],
])], $cleanRules2);
ck('V5', 'doc-875：全局公式规则 LOWER(@[column])', $p['ok']
    && ($p['rows'][0]['product name_替换'] ?? null) === 'meishan steel 1650 continuous casting', json_encode($p, JSON_UNESCAPED_UNICODE));

// V6 doc-876：AES加密 密钥24字节 → AES-192-ECB + base64，与官方截图一致
$cleanRules3 = [[
    'id' => 3, 'name' => 'AES加密', 'op' => 'aes_encrypt',
    'pattern' => json_encode(['type' => 'encrypt', 'function' => 'AES_ENCRYPT', 'key_source' => 'inline',
        'key' => '123456789123456789123456', 'cipher_encoding' => 'base64',
        'cipher_mode' => 'ECB', 'padding' => 'PKCS'], JSON_UNESCAPED_UNICODE),
]];
$p = pv($runner, ['source' => ds([['电话' => '15951928234']]), 'operators' => op([
    'fieldRules' => [[
        'fields' => ['电话'], 'resultMode' => 'add_column', 'ruleType' => 'encrypt', 'ruleSource' => 'global',
        'globalRuleId' => '3', 'newColumnNames' => ['电话' => '电话_替换'],
    ]],
])], $cleanRules3);
ck('V6', 'doc-876：AES-192-ECB 密钥24字节 → 官方密文', $p['ok']
    && ($p['rows'][0]['电话_替换'] ?? null) === 'R7O6/Xncps2J0O0n3W3bzw==', json_encode($p, JSON_UNESCAPED_UNICODE));

// V7 内置 MD5/SHA1 规则不可改不可删（全局规则库自动提供）
$p = pv($runner, ['source' => ds([['x' => 'abc']]), 'operators' => op([
    'fieldRules' => [[
        'fields' => ['x'], 'resultMode' => 'add_column', 'ruleType' => 'encrypt', 'ruleSource' => 'global',
        'globalRuleId' => 'builtin_md5', 'newColumnNames' => ['x' => 'x_md5'],
    ]],
])]);
ck('V7', '内置 MD5 规则可用', $p['ok'] && ($p['rows'][0]['x_md5'] ?? null) === md5('abc'), json_encode($p, JSON_UNESCAPED_UNICODE));

// V8 完全匹配 vs 部分匹配：ABC 完全匹配 A 不命中，部分匹配 A 命中
$rulesExact = op([
    'fieldRules' => [[
        'fields' => ['v'], 'ruleType' => 'replace', 'ruleSource' => 'inline',
        'inline' => ['matchMode' => 'exact', 'entries' => [
            ['source' => ['kind' => 'custom', 'value' => 'A'], 'target' => ['kind' => 'custom', 'value' => 'HIT']],
        ]], 'noMatch' => ['policy' => 'keep_original'],
    ]],
]);
$rulesPartial = $rulesExact;
$rulesPartial[0]['config']['fieldRules'][0]['inline']['matchMode'] = 'partial';
$pe = pv($runner, ['source' => ds([['v' => 'ABC']]), 'operators' => $rulesExact]);
$pp = pv($runner, ['source' => ds([['v' => 'ABC']]), 'operators' => $rulesPartial]);
ck('V8', '完全匹配 A 不命中 ABC；部分匹配 A 命中并替换子串', $pe['ok'] && $pp['ok']
    && $pe['rows'][0]['v'] === 'ABC' && $pp['rows'][0]['v'] === 'HITBC', json_encode([$pe['rows'], $pp['rows']], JSON_UNESCAPED_UNICODE));

// V9 重复原值取第一条规则（doc-574 界面提示）
$p = pv($runner, ['source' => ds([['v' => '优秀']]), 'operators' => op([
    'fieldRules' => [[
        'fields' => ['v'], 'ruleType' => 'replace', 'ruleSource' => 'inline',
        'inline' => ['matchMode' => 'exact', 'entries' => [
            ['source' => ['kind' => 'custom', 'value' => '优秀'], 'target' => ['kind' => 'custom', 'value' => 'FIRST']],
            ['source' => ['kind' => 'custom', 'value' => '优秀'], 'target' => ['kind' => 'custom', 'value' => 'SECOND']],
        ]],
    ]],
])]);
ck('V9', '原值重复按第一条规则执行', $p['ok'] && ($p['rows'][0]['v'] ?? null) === 'FIRST', json_encode($p, JSON_UNESCAPED_UNICODE));

// V10 NULL值/空字符串作为原值类型（doc-846 完全匹配）
// 内置数据集连接器会按既有行为把 null 归一为 ''，故 NULL 语义在引擎层直测；预览侧保留空字符串链路
$nullDef = ['type' => 'replace', 'definition' => ['match_mode' => 'exact', 'entries' => [
    ['source' => ['kind' => 'null_value'], 'target' => ['kind' => 'custom', 'value' => 'N']],
    ['source' => ['kind' => 'empty_string'], 'target' => ['kind' => 'custom', 'value' => 'E']],
]]];
$nullCtx = [];
$n1 = CleanRuleRuntime::apply($nullDef, null, 'v', $nullCtx);
$n2 = CleanRuleRuntime::apply($nullDef, '', 'v', $nullCtx);
$p = pv($runner, ['source' => ds([['v' => '']]), 'operators' => op([
    'fieldRules' => [[
        'fields' => ['v'], 'ruleType' => 'replace', 'ruleSource' => 'inline',
        'inline' => $nullDef['definition'],
    ]],
])]);
ck('V10', 'NULL值/空字符串作为原值类型', $n1['value'] === 'N' && $n2['value'] === 'E'
    && $p['ok'] && ($p['rows'][0]['v'] ?? null) === 'E',
    json_encode([$n1, $n2, $p['rows']], JSON_UNESCAPED_UNICODE));

// V11 fail loud：加解密规则 inline 应报错（只能引用全局）
$p = pv($runner, ['source' => ds($scores), 'operators' => op([
    'fieldRules' => [[
        'fields' => ['level'], 'ruleType' => 'encrypt', 'ruleSource' => 'inline',
        'inline' => ['matchMode' => 'exact', 'entries' => []],
    ]],
])]);
ck('V11', 'fail loud：加解密规则不能 inline', !$p['ok'] && str_contains((string) ($p['error'] ?? ''), '全局'), json_encode($p, JSON_UNESCAPED_UNICODE));

// V12 fail loud：新增列列名含空格非法（doc-40）
$p = pv($runner, ['source' => ds($scores), 'operators' => op([
    'fieldRules' => [[
        'fields' => ['level'], 'resultMode' => 'add_column', 'newColumnNames' => ['level' => 'bad name'],
        'ruleType' => 'replace', 'ruleSource' => 'inline',
        'inline' => ['matchMode' => 'exact', 'entries' => [
            ['source' => ['kind' => 'custom', 'value' => '优秀'], 'target' => ['kind' => 'custom', 'value' => '5']],
        ]],
    ]],
])]);
ck('V12', 'fail loud：新增列列名含空格', !$p['ok'] && str_contains((string) ($p['error'] ?? ''), '列名非法'), json_encode($p, JSON_UNESCAPED_UNICODE));

// V13 多字段共用一组规则（doc-574 截图：level+name 同组）
$p = pv($runner, ['source' => ds([['a' => '优秀', 'b' => '优秀']]), 'operators' => op([
    'fieldRules' => [[
        'fields' => ['a', 'b'], 'ruleType' => 'replace', 'ruleSource' => 'inline',
        'inline' => ['matchMode' => 'exact', 'entries' => [
            ['source' => ['kind' => 'custom', 'value' => '优秀'], 'target' => ['kind' => 'custom', 'value' => '5']],
        ]],
    ]],
])]);
ck('V13', '一组规则同时替换多个字段', $p['ok'] && $p['rows'][0]['a'] === '5' && $p['rows'][0]['b'] === '5', json_encode($p, JSON_UNESCAPED_UNICODE));

// 汇总
$fail = array_values(array_filter($res, static fn($r) => !$r['pass']));
foreach ($res as $r) {
    echo ($r['pass'] ? '[PASS] ' : '[FAIL] ') . $r['id'] . ' ' . $r['name'] . "\n";
    if (!$r['pass']) { echo '       ' . $r['raw'] . "\n"; }
}
echo "\n值替换专项：" . (count($res) - count($fail)) . '/' . count($res) . " 通过\n";
exit($fail ? 1 : 0);
