<?php
/**
 * FDL 数据转换节点专项校验（2026-11-24）
 * 用法：D:/wnmp/php/php.exe conf/data_transform_verify.php
 * 只写临时任务与临时文件，finally 清理；不更新生产配置。
 */
$base = dirname(__DIR__);
require_once $base . '/core/Database.php';
require_once $base . '/app/Etl/EtlRepository.php';
require_once $base . '/app/Etl/ParamResolver.php';
require_once $base . '/app/Etl/ConnectorFactory.php';
require_once $base . '/app/Etl/PipelineRunner.php';
require_once $base . '/app/Etl/DataTransformEngine.php';
require_once $base . '/app/Etl/XlsxIO.php';

use App\Etl\EtlRepository;
use App\Etl\PipelineRunner;

$res = [];
function ck(string $id, string $name, bool $pass, string $raw): void
{
    global $res; $res[] = compact('id', 'name', 'pass', 'raw');
}
function preview(PipelineRunner $runner, array $cfg): array
{
    $ctx = ['task' => ['code' => 'T_DT', 'name' => '数据转换校验'], 'steps' => [], 'meta' => [],
            'params' => [], 'node_params' => [], 'loop_index' => 1];
    return $runner->previewDataTransform($cfg, $ctx, 20);
}
function datasetSource(array $rows): array
{
    return ['kind' => 'dataset', 'datasetType' => '内置数据集', 'dataset' => 'test', 'datasetRows' => $rows];
}

$repo = new EtlRepository();
$runner = new PipelineRunner($repo, \App\Etl\ConnectorFactory::map());
$code = 'DT_VERIFY_' . date('YmdHis') . '_' . bin2hex(random_bytes(3));
$files = [];
$tmpDir = 'D:/wnmp/data/etl/dt_verify_' . date('YmdHis') . '_' . bin2hex(random_bytes(3));
try {
    // T1 字段设置 + 过滤 + 计算列 + 分组汇总
    $cfg = [
        'source' => datasetSource([
            ['id' => '1', 'name' => 'A', 'amount' => '10', 'status' => 'ok'],
            ['id' => '2', 'name' => 'B', 'amount' => '20', 'status' => 'ok'],
            ['id' => '3', 'name' => 'C', 'amount' => '5', 'status' => 'no'],
        ]),
        'operators' => [
            ['type' => 'field_settings', 'enabled' => true, 'config' => ['items' => [
                ['source' => 'id', 'target' => 'ID', 'type' => 'int'],
                ['source' => 'name', 'target' => 'name'],
                ['source' => 'amount', 'target' => 'amount', 'type' => 'double'],
                ['source' => 'status', 'target' => 'status'],
            ]]],
            ['type' => 'filter', 'enabled' => true, 'config' => ['logic' => 'AND', 'items' => [
                ['field' => 'status', 'op' => 'eq', 'value' => 'ok'],
            ]]],
            ['type' => 'calc_column', 'enabled' => true, 'config' => ['target' => 'TOTAL', 'expression' => '{amount} * 2']],
            ['type' => 'group_aggregate', 'enabled' => true, 'config' => [
                'groupBy' => ['status'], 'aggregates' => [
                    ['field' => 'amount', 'func' => 'sum', 'target' => 'SUM_AMOUNT'],
                    ['field' => 'ID', 'func' => 'count', 'target' => 'CNT'],
                ]]],
        ],
    ];
    $p = preview($runner, $cfg);
    $ok = $p['ok'] && count($p['rows']) === 1 && (float) $p['rows'][0]['SUM_AMOUNT'] === 30.0
        && (int) $p['rows'][0]['CNT'] === 2 && count($p['operators']) === 4;
    ck('T1', '字段设置→过滤→计算列→分组汇总', $ok, json_encode($p, JSON_UNESCAPED_UNICODE));

    // T2 JSON / XML 解析 + JSON 生成
    $cfg2 = [
        'source' => datasetSource([
            ['id' => '1', 'payload' => '{"data":[{"name":"A","qty":2},{"name":"B","qty":3}]}'],
        ]),
        'operators' => [
            ['type' => 'json_parse', 'enabled' => true, 'config' => ['source' => 'payload', 'path' => 'data', 'fields' => [
                ['path' => 'name', 'target' => 'name'], ['path' => 'qty', 'target' => 'qty', 'type' => 'int'],
            ]]],
            ['type' => 'json_generate', 'enabled' => true, 'config' => [
                'target' => 'JSON_DATA', 'structure' => ['id' => '{id}', 'n' => '{name}'], 'wrapArray' => true]],
        ],
    ];
    $p2 = preview($runner, $cfg2);
    $gen = json_decode($p2['rows'][0]['JSON_DATA'] ?? '', true);
    ck('T2', 'JSON解析展开 + JSON生成数组', $p2['ok'] && count($p2['rows']) === 1
        && ($p2['operators'][0]['rows_after'] ?? 0) === 2 && is_array($gen) && count($gen) === 2
        && ($gen[0]['n'] ?? '') === 'A' && ($gen[1]['n'] ?? '') === 'B',
        json_encode($p2, JSON_UNESCAPED_UNICODE));

    $xmlCfg = [
        'source' => datasetSource([['payload' => '<root><item><name>A</name><qty>4</qty></item><item><name>B</name><qty>5</qty></item></root>']]),
        'operators' => [['type' => 'xml_parse', 'enabled' => true, 'config' => [
            'source' => 'payload', 'rowXPath' => 'root.item',
            'fields' => [['path' => 'name', 'target' => 'name'], ['path' => 'qty', 'target' => 'qty', 'type' => 'int']],
        ]]],
    ];
    $px = preview($runner, $xmlCfg);
    ck('T3', 'XML解析为二维表', $px['ok'] && count($px['rows']) === 2
        && ($px['rows'][1]['name'] ?? '') === 'B', json_encode($px, JSON_UNESCAPED_UNICODE));

    // T4 拆列/拆行 + 关联 + 比对 + 上下合并（具名辅助输入）
    $cfg4 = [
        'source' => datasetSource([['id' => '1', 'tags' => 'a,b'], ['id' => '2', 'tags' => 'c,d']]),
        'inputs' => [
            ['name' => 'right', 'kind' => 'dataset', 'datasetType' => '内置数据集', 'datasetRows' => [
                ['id' => '1', 'rname' => 'R1'], ['id' => '3', 'rname' => 'R3'],
            ]],
        ],
        'operators' => [
            ['type' => 'split_column', 'enabled' => true, 'config' => ['source' => 'tags', 'delimiter' => ',', 'targets' => ['t1', 't2']]],
            ['type' => 'split_row', 'enabled' => true, 'config' => ['source' => 'tags', 'delimiter' => ',', 'target' => 'tag']],
            ['type' => 'join', 'enabled' => true, 'config' => ['input' => 'right', 'type' => 'left', 'leftKey' => 'id', 'rightKey' => 'id', 'prefix' => 'R_']],
        ],
    ];
    $p4 = preview($runner, $cfg4);
    $ok4 = $p4['ok'] && count($p4['rows']) === 4
        && ($p4['rows'][0]['t1'] ?? '') === 'a' && ($p4['rows'][0]['tag'] ?? '') === 'a'
        && ($p4['rows'][0]['R_rname'] ?? '') === 'R1';
    ck('T4', '拆列/拆行 + 左关联具名输入', $ok4, json_encode($p4, JSON_UNESCAPED_UNICODE));

    $cmpCfg = [
        'source' => datasetSource([['id' => '1', 'v' => 'A'], ['id' => '2', 'v' => 'B'], ['id' => '4', 'v' => 'D']]),
        'inputs' => [['name' => 'target', 'kind' => 'dataset', 'datasetType' => '内置数据集', 'datasetRows' => [
            ['id' => '1', 'v' => 'A2'], ['id' => '3', 'v' => 'C'], ['id' => '4', 'v' => 'D'],
        ]]],
        'operators' => [['type' => 'compare', 'enabled' => true, 'config' => [
            'input' => 'target', 'pk' => ['id'], 'fields' => ['v']]]],
    ];
    $pc = preview($runner, $cmpCfg);
    $marks = array_column($pc['rows'], 'fdl_comparison_type');
    sort($marks);
    ck('T5', '数据比对标记增/删/变更/相同', $pc['ok'] && $marks === ['Added', 'Changed', 'Identical', 'Removed'],
        json_encode($pc, JSON_UNESCAPED_UNICODE));

    // T6 数据分发：字段子集 + 条件分流
    $cfg6 = [
        'source' => datasetSource([
            ['id' => '1', 'type' => 'customer', 'name' => 'A', 'amount' => '10'],
            ['id' => '2', 'type' => 'product', 'name' => 'B', 'amount' => '20'],
        ]),
        'distribution' => ['enabled' => true, 'branches' => [
            ['name' => '客户', 'columns' => ['id', 'name'], 'conditions' => ['logic' => 'AND', 'items' => [
                ['field' => 'type', 'op' => 'eq', 'value' => 'customer']]]],
            ['name' => '商品', 'columns' => ['id', 'amount'], 'conditions' => ['logic' => 'AND', 'items' => [
                ['field' => 'type', 'op' => 'eq', 'value' => 'product']]]],
        ]],
    ];
    $p6 = preview($runner, $cfg6);
    $ok6 = $p6['ok'] && isset($p6['branches']['客户']) && $p6['branches']['客户']['count'] === 1
        && $p6['branches']['客户']['columns'] === ['id', 'name']
        && $p6['branches']['商品']['count'] === 1;
    ck('T6', '数据分发：按字段与条件分流', $ok6, json_encode($p6, JSON_UNESCAPED_UNICODE));

    // T7 文件输入 CSV（内嵌）+ xlsx 写读闭环
    @mkdir($tmpDir, 0775, true);
    $fileCfg = [
        'source' => ['kind' => 'file', 'fileSource' => 'local', 'fileType' => 'csv', 'readMode' => 'single',
            'allowRoot' => dirname($tmpDir), 'encoding' => 'UTF-8', 'delimiter' => ',', 'hasHeader' => true,
            'inlineContent' => "id,name,amount\n1,A,10\n2,B,20"],
        'operators' => [['type' => 'field_settings', 'enabled' => true, 'config' => ['items' => [
            ['source' => 'id', 'target' => 'ID', 'type' => 'int'],
            ['source' => 'name', 'target' => 'name'],
            ['source' => 'amount', 'target' => 'amount', 'type' => 'double'],
        ]]]],
    ];
    $pf = preview($runner, $fileCfg);
    ck('T7', '文件输入 CSV 内嵌文本真解析', $pf['ok'] && count($pf['rows']) === 2
        && (int) $pf['rows'][0]['ID'] === 1, json_encode($pf, JSON_UNESCAPED_UNICODE));

    $xlsx = $tmpDir . '/roundtrip.xlsx';
    $written = \App\Etl\XlsxIO::writeMulti($xlsx, [
        ['name' => 'SheetA', 'headers' => ['ID', 'name'], 'rows' => [['ID' => 1, 'name' => '甲'], ['ID' => 2, 'name' => '乙']]],
    ]);
    $read = \App\Etl\XlsxIO::read($xlsx);
    $files[] = $xlsx;
    ck('T8', 'xlsx 写出/读回闭环', $written === 2 && count($read['SheetA'] ?? []) === 2
        && ($read['SheetA'][1]['name'] ?? '') === '乙', json_encode($read, JSON_UNESCAPED_UNICODE));

    // T9 API 分页（mock_pages）+ JSONPath 结束条件
    $apiCfg = [
        'source' => ['kind' => 'api', 'url' => 'http://localhost/mock', 'method' => 'GET',
            'paging' => ['enabled' => true, 'mode' => 'pageNum', 'param' => 'pageNum', 'initial' => 1,
                         'step' => 1, 'limit' => 10,
                         'end' => ['jsonPath' => 'has_more', 'op' => '==', 'value' => 'false']],
            'mock_pages' => [
                [['id' => '1'], ['id' => '2']],
                [['id' => '3']],
            ]],
    ];
    $p9 = preview($runner, $apiCfg);
    ck('T9', 'API 分页 pageNum + JSONPath 终止', $p9['ok'] && count($p9['rows']) === 3
        && ($p9['rows'][2]['id'] ?? '') === '3', json_encode($p9, JSON_UNESCAPED_UNICODE));

    // T10 端到端任务运行：参数输出 + API 输出(mock) + 文件输出(CSV)
    $outFile = $tmpDir . '/export';
    $steps = [[
        'seq' => 1, 'type' => 'data_transform', 'name' => '数据转换校验',
        'config' => [
            'source' => datasetSource([
                ['id' => '1', 'name' => 'A', 'amount' => '10'],
                ['id' => '2', 'name' => 'B', 'amount' => '20'],
            ]),
            'operators' => [['type' => 'field_settings', 'enabled' => true, 'config' => ['items' => [
                ['source' => 'id', 'target' => 'ID', 'type' => 'int'],
                ['source' => 'name', 'target' => 'name'],
                ['source' => 'amount', 'target' => 'amount', 'type' => 'double'],
            ]]]],
            'outputs' => [
                ['id' => 'p1', 'name' => '参数输出', 'type' => 'param', 'branch' => '',
                 'config' => ['outputs' => [['param' => 'dt_first_id', 'column' => 'ID', 'rowScope' => 'first']]]],
                ['id' => 'a1', 'name' => 'API推送', 'type' => 'api', 'branch' => '',
                 'config' => ['method' => 'POST', 'url' => 'http://localhost/mock', 'batchSize' => 2,
                              'responseToParam' => 'dt_api_result',
                              'body' => '{"id":{ID},"name":{name}}',
                              'mockResponses' => ['{"ok":true}']]],
                ['id' => 'f1', 'name' => '文件导出', 'type' => 'file', 'branch' => '',
                 'config' => ['fileType' => 'csv', 'folder' => basename($tmpDir), 'allowRoot' => dirname($tmpDir),
                              'fileName' => 'export', 'extension' => 'csv', 'delimiter' => ',', 'quote' => '"',
                              'encoding' => 'UTF-8', 'firstRowHeader' => true, 'conflictPolicy' => 'overwrite']],
            ],
        ],
    ]];
    $repo->saveTask(['code' => $code, 'name' => '数据转换端到端校验', 'trigger_type' => 'manual'], $steps);
    $run = $runner->run($code, ['run_id' => 'dt_verify_' . bin2hex(random_bytes(3))]);
    $csv = $outFile . '.csv';
    if (is_file($csv)) { $files[] = $csv; }
    $detail = $run['steps'][0]['result']['details'] ?? [];
    $calls = 0;
    foreach ($detail as $d) { if (($d['type'] ?? '') === 'api') { $calls = (int) ($d['calls'] ?? 0); } }
    ck('T10', '端到端：参数输出 + API批量(mock) + CSV文件输出', $run['ok']
        && count($detail) === 2 && ($run['steps'][0]['result']['params']['count'] ?? 0) === 1
        && $calls === 1 && is_file($csv)
        && str_contains((string) file_get_contents($csv), '"ID","name","amount"'),
        json_encode(['run' => $run, 'csv' => is_file($csv) ? file_get_contents($csv) : ''], JSON_UNESCAPED_UNICODE));

    // T11 UI 契约：画布已注册数据转换节点与四页签
    $js = (string) file_get_contents($base . '/assets/dag-designer.js');
    $ok11 = str_contains($js, "type: 'data_transform'")
        && str_contains($js, "special: 'transformSource'")
        && str_contains($js, "special: 'transformOperators'")
        && str_contains($js, "special: 'transformDistribution'")
        && str_contains($js, "special: 'transformOutputs'")
        && str_contains($js, 'previewTransformUrl');
    ck('T11', '画布节点与四页签 UI 契约', $ok11, 'js bytes=' . strlen($js));

    // T12 边界：不支持的能力必须明确报错，不返回伪造数据
    $bad = preview($runner, ['source' => ['kind' => 'file', 'fileSource' => 'ftp', 'fileType' => 'csv']]);
    $bad2 = preview($runner, ['source' => ['kind' => 'api', 'url' => 'http://localhost/x',
        'webservice' => ['enabled' => true], 'paging' => ['enabled' => true, 'mode' => 'pageNum']]]);
    ck('T12', '不支持能力 fail loud', !$bad['ok'] && str_contains($bad['error'], '未实现')
        && !$bad2['ok'] && str_contains($bad2['error'], 'XML'),
        json_encode([$bad, $bad2], JSON_UNESCAPED_UNICODE));
} catch (\Throwable $e) {
    ck('EX', '执行异常', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($files as $f) { if (is_file($f)) { @unlink($f); } }
    if (is_dir($tmpDir)) { @rmdir($tmpDir); }
    try { $repo->deleteTask($code); } catch (\Throwable $ignore) {}
}

$pass = 0;
foreach ($res as $r) {
    echo ($r['pass'] ? 'PASS ' : 'FAIL ') . $r['id'] . ' ' . $r['name'] . PHP_EOL;
    if (!$r['pass']) { echo '  RAW: ' . mb_substr($r['raw'], 0, 900) . PHP_EOL; }
    if ($r['pass']) { $pass++; }
}
echo 'RESULT ' . $pass . '/' . count($res) . PHP_EOL;
exit($pass === count($res) ? 0 : 1);
