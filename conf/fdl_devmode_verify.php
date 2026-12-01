<?php
/**
 * FDL 定时任务开发模式仿制 · 专项判据
 * 用法：php conf/fdl_devmode_verify.php [V1|V2|...|all]
 * 逐项追加，判据定义见 docs/FDL定时任务开发模式仿制-开发文档-20261122.md 第 6.2 节。
 * 临时数据用唯一前缀隔离，finally 清理，不污染生产。
 */
$base = dirname(__DIR__);
require_once $base . '/core/Database.php';
require_once $base . '/app/Etl/EtlRepository.php';
require_once $base . '/app/Etl/ParamResolver.php';
require_once $base . '/app/Etl/ConnectorFactory.php';
require_once $base . '/app/Etl/PipelineRunner.php';

use App\Etl\EtlRepository;
use App\Etl\ParamResolver;
use App\Etl\PipelineRunner;

$res = [];
function ck(string $id, string $name, bool $pass, string $raw): void
{
    global $res; $res[] = compact('id', 'name', 'pass', 'raw');
}
$only = $argv[1] ?? 'all';
$pfx = '';
$tmpDb = '';
$pfx2 = '';
$tmpDb2 = '';
$pfx3 = '';
$extraCodes = [];
$extraDbs = [];
$testTables26 = [];
$src = function (string $rel): string {
    $p = dirname(__DIR__) . '/' . ltrim($rel, '/');
    return is_file($p) ? (string) file_get_contents($p) : '';
};

try {
    // V1 画布骨架：renderProps 未定义调用已清除；节点类型齐备；默认配置对齐 PipelineRunner 契约
    $js = $src('assets/dag-designer.js');
    $noBadCall = strpos($js, 'renderProps()') === false && strpos($js, 'propsHtml()') !== false;
    $hasClean = strpos($js, "type: 'clean'") !== false && strpos($js, "type: 'diff_sync'") !== false;
    $hasNew = strpos($js, "type: 'param_assignment'") !== false
        && strpos($js, "type: 'invoke_task'") !== false
        && strpos($js, "type: 'notify'") !== false;
    $contract = strpos($js, "target: 'pg:public.product_master'") !== false
        && strpos($js, "write_mode: 'upsert'") !== false
        && strpos($js, "pk: ['Product']") !== false;
    ck('V1', '画布骨架修复与节点类型齐备', $noBadCall && $hasClean && $hasNew && $contract,
       'noBadCall=' . (int)$noBadCall . ' clean/diff=' . (int)$hasClean . ' newTypes=' . (int)$hasNew . ' contract=' . (int)$contract);

    // V2 参数语法：任务参数 / 节点参数 / 三段式 / 内置变量 / 未定义保留 + SQL 占位符
    $c2 = [
        'task' => ['code' => 'T_DEMO', 'name' => '料品中文_01'],
        'steps' => [['seq' => 1, 'name' => '参数赋值', 'type' => 'param_assignment']],
        'params' => ['abc' => 'A1'],
        'node_params' => ['参数赋值' => ['opresult' => 'OK_FROM_NODE']],
        'loop_index' => 3,
    ];
    $t2 = ParamResolver::resolveText('${abc}|${参数赋值.opresult}|${料品中文_01.参数赋值.opresult}|${task_name}|${循环次数}|${missing}', $c2);
    $e2 = 'A1|OK_FROM_NODE|OK_FROM_NODE|料品中文_01|3|${missing}';
    $bind2 = [];
    $sql2 = ParamResolver::resolveSql('select * from t where a=${abc} and b=${参数赋值.opresult}', $c2, $bind2);
    ck('V2', '参数语法与 SQL 占位符绑定',
       $t2 === $e2 && $sql2 === 'select * from t where a=:p0 and b=:p1' && $bind2 === ['p0' => 'A1', 'p1' => 'OK_FROM_NODE'],
       'text=' . $t2 . ' sql=' . $sql2 . ' bind=' . json_encode($bind2, JSON_UNESCAPED_UNICODE));

    // V3 重名裁决：节点参数覆盖任务参数；多个节点同名后者（seq 大）覆盖前者
    $c3 = [];
    ParamResolver::merge([['name' => 'x', 'value' => 'task']], [
        ['name' => 'N1', 'seq' => 1, 'values' => ['x' => 'node1']],
        ['name' => 'N2', 'seq' => 2, 'values' => ['x' => 'node2']],
    ], $c3, true);
    ck('V3', '节点参数覆盖任务参数且后者覆盖前者',
       ($c3['params']['x'] ?? '') === 'node2' && ($c3['node_params']['N1']['x'] ?? '') === 'node1' && $c3['dev'] === true,
       'x=' . ($c3['params']['x'] ?? '') . ' N1.x=' . ($c3['node_params']['N1']['x'] ?? ''));

    // V4 任务参数 CRUD / 唯一约束 / 非法名拒绝 / secret 脱敏
    $repo = new EtlRepository();
    $pdo = Database::pdo();
    $pfx = 'ZS_FDLP_' . bin2hex(random_bytes(3));
    $id1 = $repo->saveTaskParam($pfx, 'alpha', 'A1', 'string', 'test');
    $id2 = $repo->saveTaskParam($pfx, 'alpha', 'A2', 'string', 'test2');
    $pr = $repo->listTaskParams($pfx);
    $repo->saveTaskParam($pfx, 'secret_key', 'ZS_PG_PASS', 'secret', '');
    $pr2 = $repo->listTaskParams($pfx);
    $bad = false;
    try { $repo->saveTaskParam($pfx, 'bad name', 'x', 'string', ''); } catch (\Throwable $e) { $bad = true; }
    $mask = strpos($src('routes/fdl_console.php'), "'value'] = '***'") !== false;
    ck('V4', '任务参数 CRUD 与安全约束',
       count($pr) === 1 && ($pr[0]['value'] ?? '') === 'A2' && $id1 === $id2
       && count($pr2) === 2 && $bad && $mask,
       'rows=' . count($pr) . ' upsert=' . (int)($id1 === $id2) . ' badRejected=' . (int)$bad . ' masked=' . (int)$mask);

    // V4E 参数赋值节点端到端：临时 SQLite 源 → 连接器只读查询 → 输出参数映射
    $tmpDb = sys_get_temp_dir() . '/zs_fdlm_' . bin2hex(random_bytes(3)) . '.db';
    $sp = new \PDO('sqlite:' . $tmpDb);
    $sp->exec('CREATE TABLE zsp (v TEXT, n INTEGER)');
    $sp->exec("INSERT INTO zsp VALUES ('HELLO', 7)");
    $sp = null;
    $pdo->prepare('INSERT INTO data_source(code,name,type,driver,config_ref,config_json,status) VALUES(?,?,?,?,?,?,?)')
        ->execute([$pfx, '参数测试源', 'db', 'sqlite', '', json_encode(['path' => $tmpDb]), 'active']);
    $steps = [['seq' => 1, 'type' => 'param_assignment', 'name' => '参数赋值', 'enabled' => 1, 'depends_on' => [], 'config' => [
        'connection' => $pfx, 'mode' => 'sql', 'sql' => 'select v,n from zsp',
        'outputs' => [
            ['field' => 'v', 'param' => 'pv', 'type' => 'string', 'default' => ''],
            ['field' => 'n', 'param' => 'pn', 'type' => 'number', 'default' => 0],
        ],
    ]]];
    $repo->saveTask(['code' => $pfx, 'name' => '参数任务', 'source_id' => 0,
                     'trigger_type' => 'manual', 'status' => 'draft'], $steps);
    $runner = new PipelineRunner($repo, \App\Etl\ConnectorFactory::map());
    $out = $runner->run($pfx, ['dry_run' => true]);
    $got = $out['steps'][0]['result']['params'] ?? [];
    ck('V4E', '参数赋值节点端到端取数',
       !empty($out['ok']) && ($got['pv'] ?? '') === 'HELLO' && (int) ($got['pn'] ?? 0) === 7,
       'ok=' . (int)!empty($out['ok']) . ' params=' . json_encode($got, JSON_UNESCAPED_UNICODE) . ' err=' . ($out['error'] ?? ''));

    // V5/V6 节点事件日志：阶段事件 + 版本水印；类型/级别过滤；dirty 事件与 dq_issue 互查
    $pfx2 = 'ZS_FDLE_' . bin2hex(random_bytes(3));
    $tmpDb2 = sys_get_temp_dir() . '/zs_fdle_' . bin2hex(random_bytes(3)) . '.db';
    $sp2 = new \PDO('sqlite:' . $tmpDb2);
    $sp2->exec('CREATE TABLE zsd (v TEXT)');
    $sp2->exec("INSERT INTO zsd VALUES (NULL),('OK')");
    $sp2 = null;
    $pdo->prepare('INSERT INTO data_source(code,name,type,driver,config_ref,config_json,status) VALUES(?,?,?,?,?,?,?)')
        ->execute([$pfx2, '事件测试源', 'db', 'sqlite', '', json_encode(['path' => $tmpDb2]), 'active']);
    $steps2 = [
        ['seq' => 1, 'type' => 'extract', 'name' => '事件抽取', 'enabled' => 1, 'depends_on' => [],
         'config' => ['connector' => 'sqlite', 'path' => $tmpDb2, 'table' => 'zsd', 'limit' => 100]],
        ['seq' => 2, 'type' => 'dq', 'name' => '非空断言', 'enabled' => 1, 'depends_on' => [1],
         'config' => ['inline' => [['field' => 'v', 'rule_type' => 'not_null', 'severity' => 'warn', 'strength' => 'weak']]]],
    ];
    $repo->saveTask(['code' => $pfx2, 'name' => '事件任务', 'source_id' => 0,
                     'trigger_type' => 'manual', 'status' => 'draft'], $steps2);
    $taskRow = $repo->getTask($pfx2);
    $out2 = $runner->run($pfx2, ['run_id' => 'ev_' . $pfx2]);
    $evs = $repo->listEvents($pfx2);
    $types = array_column($evs, 'event_type');
    $version = (int) ($taskRow['version'] ?? 0);
    $v5 = !empty($out2['ok'])
        && in_array('task_start', $types, true) && in_array('step_start', $types, true)
        && in_array('step_end', $types, true) && in_array('task_end', $types, true)
        && count(array_filter($evs, fn($e) => (int) $e['publish_version'] === $version)) === count($evs);
    ck('V5', '阶段事件齐备且带发布版本水印', $v5,
       'types=' . implode(',', array_unique($types)) . ' events=' . count($evs) . ' version=' . $version . ' err=' . ($out2['error'] ?? ''));

    $dirty = $repo->listEvents($pfx2, '', 'dirty', 'warn');
    $issueId = (int) ($dirty[0]['detail']['issue_id'] ?? 0);
    $iq = $issueId > 0 ? $pdo->query('SELECT id,field,rule_type FROM dq_issue WHERE id=' . $issueId)->fetch(\PDO::FETCH_ASSOC) : false;
    $extractEv = $repo->listEvents($pfx2, '', 'extract');
    $v6 = count($dirty) >= 1 && $issueId > 0 && !empty($iq)
        && count($extractEv) === count(array_filter($evs, fn($e) => $e['event_type'] === 'extract'));
    ck('V6', '事件过滤与脏数据问题双向可查', $v6,
       'dirty=' . count($dirty) . ' issue_id=' . $issueId . ' issue_field=' . ($iq['field'] ?? '-') . ' extract=' . count($extractEv));

    // V7 结构化配置面板：页签驱动 + 特殊页签 + 草稿/发布双态入口
    $js = $src('assets/dag-designer.js');
    $page = $src('routes/fdl_console_page.php');
    $noDirect = strpos($js, "'/api/fdl/task/save'") === false;
    $draft = strpos($js, "'/api/fdl/task/draft/save'") !== false;
    $pub = strpos($js, "'/api/fdl/task/publish'") !== false;
    $tabs = strpos($js, 'data-tab') !== false && strpos($js, 'TAB_DEFS') !== false;
    $special = strpos($js, 'function outputsHtml') !== false
        && strpos($js, 'function conditionHtml') !== false
        && strpos($js, 'function notifyHtml') !== false;
    $fields = strpos($js, 'data-cfg=') !== false && strpos($js, 'data-out=') !== false
        && strpos($js, 'data-rule=') !== false;
    $inspector = strpos($page, 'id="dagInspectorHint"') !== false;
    ck('V7', '结构化多页签面板与双态保存',
       $noDirect && $draft && $pub && $tabs && $special && $fields && $inspector,
       'noDirect=' . (int)$noDirect . ' draft=' . (int)$draft . ' publish=' . (int)$pub
       . ' tabs=' . (int)$tabs . ' special=' . (int)$special . ' fields=' . (int)$fields . ' ui=' . (int)$inspector);

    // V8/V9 版本快照、结构化比对、回滚与保留策略
    $pfx3 = 'ZS_FDLV_' . bin2hex(random_bytes(3));
    $t3 = ['code' => $pfx3, 'name' => '版本任务', 'source_id' => 0,
           'trigger_type' => 'manual', 'cron' => '', 'status' => 'draft'];
    $baseSteps = [
        ['seq' => 1, 'type' => 'extract', 'name' => '抽取', 'enabled' => 1, 'depends_on' => [],
         // 明文凭据闸门 D1 生效后，草稿只能写 *** 占位；快照脱敏结果仍须为 ***
         'config' => ['connector' => 'sqlite', 'password' => '***', '_ui' => ['edges' => []]]],
        ['seq' => 2, 'type' => 'load', 'name' => '装载', 'enabled' => 1, 'depends_on' => [1],
         'config' => ['target' => 'pg:public.t', 'pk' => ['id'],
                      '_ui' => ['edges' => [['from' => 1, 'to' => 2, 'label' => '']]]]],
    ];
    $repo->saveDraft($pfx3, $t3, $baseSteps);
    $p1 = $repo->publishDraft($pfx3, 'tester', 'v1');
    $stepsV2 = $baseSteps;
    $stepsV2[1]['config']['target'] = 'pg:public.t2';
    $stepsV2[] = ['seq' => 3, 'type' => 'dq', 'name' => '断言', 'enabled' => 1, 'depends_on' => [2],
                  'config' => ['field' => 'id', 'rule_type' => 'not_null',
                               '_ui' => ['edges' => [['from' => 2, 'to' => 3, 'label' => 'ok']]]]];
    $repo->saveDraft($pfx3, $t3, $stepsV2);
    $p2 = $repo->publishDraft($pfx3, 'tester', 'v2');
    $vers = $repo->listVersions($pfx3);
    $pay1 = $repo->getVersionPayload($pfx3, 1);
    $snapSafe = ($pay1['steps'][0]['config']['password'] ?? '') === '***'
        && strpos(json_encode($pay1, JSON_UNESCAPED_UNICODE), 'SHOULD_NOT_APPEAR') === false;
    $diff = $repo->diffVersions($pfx3, 1, 2);
    $nodeOps = array_column($diff['nodes'] ?? [], 'op');
    $v8 = !empty($p1['ok']) && !empty($p2['ok']) && count($vers) === 2 && !empty($pay1)
        && $snapSafe && in_array('added', $nodeOps, true) && in_array('changed', $nodeOps, true)
        && !empty($diff['edges']);
    ck('V8', '发布快照、敏感脱敏与结构化版本比对', $v8,
       'versions=' . count($vers) . ' snapshot=' . (int)!empty($pay1) . ' masked=' . (int)$snapSafe
       . ' nodeOps=' . implode(',', $nodeOps) . ' edges=' . count($diff['edges'] ?? []));

    $rb = $repo->rollbackTo($pfx3, 1, 'tester');
    $payRb = $repo->getVersionPayload($pfx3, (int) ($rb['version'] ?? 0));
    $same = $payRb && ($payRb['steps'] ?? []) == ($pay1['steps'] ?? []);
    $pdo->prepare('UPDATE etl_task SET retain_versions=1 WHERE code=?')->execute([$pfx3]);
    $repo->saveDraft($pfx3, $t3, $stepsV2);
    $p4 = $repo->publishDraft($pfx3, 'tester', 'v4');
    $vers4 = $repo->listVersions($pfx3);
    $withSnap = count(array_filter($vers4, fn($v) => !empty($v['has_snapshot'])));
    $v9 = !empty($rb['ok']) && $same && !empty($p4['ok']) && count($vers4) === 4 && $withSnap === 1;
    ck('V9', '回滚到指定版本与快照保留策略', $v9,
       'rollback=' . (int)!empty($rb['ok']) . ' contentSame=' . (int)$same
       . ' versions=' . count($vers4) . ' withSnapshot=' . $withSnap);

    // V10 调用任务：dev/prod 双态 + 未发布校验 + 调用环检测
    $base = 'ZS_FDLX_' . bin2hex(random_bytes(3));
    $ca = $base . '_A'; $cb = $base . '_B'; $cp = $base . '_P'; $cx = $base . '_X';
    $extraCodes = [$ca, $cb, $cp, $cx];
    $subSteps = [['seq' => 1, 'type' => 'script', 'name' => '子脚本', 'enabled' => 1,
                  'depends_on' => [], 'config' => ['code' => "return 'ok';"]]];
    $repo->saveTask(['code' => $ca, 'name' => '子任务A', 'source_id' => 0, 'trigger_type' => 'manual', 'status' => 'draft'], $subSteps);
    $repo->saveTask(['code' => $cb, 'name' => '子任务B', 'source_id' => 0, 'trigger_type' => 'manual', 'status' => 'draft'], $subSteps);
    $invokeCfg = ['target_dev' => $ca, 'target_prod' => $cb, 'mode' => 'dev',
                  'params' => [['param' => 'pv', 'value' => 'hello']]];
    $invokeStep = [['seq' => 1, 'type' => 'invoke_task', 'name' => '调用子任务', 'enabled' => 1,
                    'depends_on' => [], 'config' => $invokeCfg]];
    $repo->saveTask(['code' => $cp, 'name' => '父任务', 'source_id' => 0, 'trigger_type' => 'manual', 'status' => 'draft'], $invokeStep);
    $devOut = $runner->run($cp, ['dry_run' => true]);
    $invokeCfg['mode'] = 'prod';
    $invokeStep[0]['config'] = $invokeCfg;
    $repo->saveTask(['code' => $cp, 'name' => '父任务', 'source_id' => 0, 'trigger_type' => 'manual', 'status' => 'draft'], $invokeStep);
    $prodOut = $runner->run($cp, ['dry_run' => true]);
    $devTarget = $devOut['steps'][0]['result']['target'] ?? '';
    $prodTarget = $prodOut['steps'][0]['result']['target'] ?? '';
    $deps = $repo->publishDeps($cp);
    $child = $deps['children'][0] ?? [];
    $repo->saveTask(['code' => $cx, 'name' => '自环任务', 'source_id' => 0, 'trigger_type' => 'manual', 'status' => 'draft'],
        [['seq' => 1, 'type' => 'invoke_task', 'name' => '自环', 'enabled' => 1, 'depends_on' => [],
          'config' => ['target_dev' => $cx, 'target_prod' => $cx, 'mode' => 'dev']]]);
    $cycles = $repo->publishDeps($cx)['cycles'] ?? [];
    $v10 = $devTarget === $ca && $prodTarget === $cb
        && ($child['code'] ?? '') === $cb && empty($child['published']) && !empty($cycles);
    ck('V10', '调用任务双态切换、未发布校验与环检测', $v10,
       'dev=' . $devTarget . ' prod=' . $prodTarget . ' dep=' . ($child['code'] ?? '-')
       . ' published=' . (int) !empty($child['published']) . ' cycles=' . count($cycles));

    // V11 条件分支：12 运算符 + 跳过节点事件 + 删边后分支回收
    $ref = new \ReflectionMethod(PipelineRunner::class, 'opMatch');
    $cases = [
        ['A', 'eq', 'A', true], ['A', 'ne', 'A', false], [null, 'is_null', '', true],
        ['A', 'is_not_null', '', true], ['', 'not_empty', '', false],
        ['5', 'between', '1,10', true], ['5', 'not_between', '1,10', false],
        ['A', 'in', 'A,B', true], ['C', 'not_in', 'A,B', true],
        ['abc', 'ends_with', 'bc', true], ['abc', 'not_ends_with', 'bc', false],
        ['9', 'gt', '2', true], ['1', 'lt', '2', true],
    ];
    $hit = 0;
    foreach ($cases as $c) { if ($ref->invoke(null, $c[0], $c[1], $c[2]) === $c[3]) { $hit++; } }
    $cc = $base . '_C';
    $extraCodes[] = $cc;
    $condSteps = [
        ['seq' => 1, 'type' => 'condition', 'name' => '条件', 'enabled' => 1, 'depends_on' => [],
         'config' => ['field' => 'v', 'op' => 'eq', 'value' => 'A',
                      'rules' => [['field' => 'v', 'op' => 'eq', 'value' => 'A', 'branch' => 'yes']],
                      '_ui' => ['edges' => []]]],
        ['seq' => 2, 'type' => 'script', 'name' => '下游', 'enabled' => 1, 'depends_on' => [1],
         'config' => ['code' => "return 1;", '_ui' => ['edges' => [['from' => 1, 'to' => 2, 'label' => 'no']]]]],
    ];
    $repo->saveTask(['code' => $cc, 'name' => '分支任务', 'source_id' => 0, 'trigger_type' => 'manual', 'status' => 'draft'], $condSteps);
    $runner->run($cc, ['run_id' => 'cond_' . $cc]);
    $skipEv = $repo->listEvents($cc, '', 'skip');
    $condSteps[1]['config']['_ui']['edges'] = [];
    $repo->saveTask(['code' => $cc, 'name' => '分支任务', 'source_id' => 0, 'trigger_type' => 'manual', 'status' => 'draft'], $condSteps);
    $runner->run($cc, ['run_id' => 'cond2_' . $cc]);
    $skipEv2 = $repo->listEvents($cc, 'cond2_' . $cc, 'skip');
    ck('V11', '条件运算符、分支跳过与删边回收',
       $hit === count($cases) && count($skipEv) === 1 && count($skipEv2) === 0,
       'operators=' . $hit . '/' . count($cases) . ' skipBefore=' . count($skipEv) . ' skipAfterRemoveEdge=' . count($skipEv2));

    // V12 循环超限 / 通知触发 / 虚拟节点零执行
    $lc = $base . '_L'; $nc = $base . '_N'; $vc = $base . '_V';
    $extraCodes = array_merge($extraCodes, [$lc, $nc, $vc]);
    $tmpD3 = sys_get_temp_dir() . '/zs_fdlc_' . bin2hex(random_bytes(3)) . '.db';
    $extraDbs[] = $tmpD3;
    $sp3 = new \PDO('sqlite:' . $tmpD3);
    $sp3->exec('CREATE TABLE zsc (v TEXT)');
    $sp3->exec("INSERT INTO zsc VALUES ('A'),('B'),('C')");
    $sp3 = null;
    $pdo->prepare('INSERT INTO data_source(code,name,type,driver,config_ref,config_json,status) VALUES(?,?,?,?,?,?,?)')
        ->execute([$lc, '循环测试源', 'db', 'sqlite', '', json_encode(['path' => $tmpD3]), 'active']);
    $loopSteps = [
        ['seq' => 1, 'type' => 'extract', 'name' => '抽取', 'enabled' => 1, 'depends_on' => [],
         'config' => ['connector' => 'sqlite', 'path' => $tmpD3, 'table' => 'zsc', 'limit' => 100]],
        ['seq' => 2, 'type' => 'loop', 'name' => '循环', 'enabled' => 1, 'depends_on' => [1],
         'config' => ['over' => 'rows', 'max' => 1, 'counter_param' => 'loop_index', 'body' => []]],
    ];
    $repo->saveTask(['code' => $lc, 'name' => '循环任务', 'source_id' => 0, 'trigger_type' => 'manual', 'status' => 'draft'], $loopSteps);
    $loopOut = $runner->run($lc, ['run_id' => 'loop_' . $lc]);
    $loopErr = $repo->listEvents($lc, '', 'loop', 'error');
    $notifySteps = [['seq' => 1, 'type' => 'notify', 'name' => '通知', 'enabled' => 1, 'depends_on' => [],
                     'config' => ['channels' => ['lark_bot'], 'trigger' => 'dirty', 'rate_limit_sec' => 60, 'template' => 'hi']]];
    $repo->saveTask(['code' => $nc, 'name' => '通知任务', 'source_id' => 0, 'trigger_type' => 'manual', 'status' => 'draft'], $notifySteps);
    $nOut = $runner->run($nc, ['dry_run' => true]);
    $notifySteps[0]['config']['trigger'] = 'always';
    $repo->saveTask(['code' => $nc, 'name' => '通知任务', 'source_id' => 0, 'trigger_type' => 'manual', 'status' => 'draft'], $notifySteps);
    $nOut2 = $runner->run($nc, ['dry_run' => true]);
    $repo->saveTask(['code' => $vc, 'name' => 'UI 任务', 'source_id' => 0, 'trigger_type' => 'manual', 'status' => 'draft'],
        [['seq' => 1, 'type' => 'virtual', 'name' => '虚拟节点', 'enabled' => 1, 'depends_on' => [], 'config' => ['text' => '占位']],
         ['seq' => 2, 'type' => 'comment', 'name' => '备注', 'enabled' => 1, 'depends_on' => [1], 'config' => ['text' => '说明']]]);
    $vOut = $runner->run($vc, ['dry_run' => true]);
    $v12 = empty($loopOut['ok']) && count($loopErr) >= 1
        && ($nOut['steps'][0]['result']['skipped'] ?? '') === 'condition_not_met'
        && !empty($nOut2['steps'][0]['result']['dry_run'])
        && !empty($vOut['ok']);
    ck('V12', '循环超限报错、通知触发与虚拟节点零执行', $v12,
       'loopFailed=' . (int) empty($loopOut['ok']) . ' loopErrors=' . count($loopErr)
       . ' notifySkip=' . ($nOut['steps'][0]['result']['skipped'] ?? '-')
       . ' uiOk=' . (int) !empty($vOut['ok']));

    // V13 数据同步高级配置：限流 / 源结构探测 / 脏数据阈值
    $sc = $base . '_S'; $dcc = $base . '_D';
    $extraCodes = array_merge($extraCodes, [$sc, $dcc]);
    $tmpD4 = sys_get_temp_dir() . '/zs_fdl_s_' . bin2hex(random_bytes(3)) . '.db';
    $extraDbs[] = $tmpD4;
    $sp4 = new \PDO('sqlite:' . $tmpD4);
    $sp4->exec('CREATE TABLE zss (v TEXT)');
    $sp4->exec("INSERT INTO zss VALUES (NULL),(NULL),('A')");
    $sp4 = null;
    $pdo->prepare('INSERT INTO data_source(code,name,type,driver,config_ref,config_json,status) VALUES(?,?,?,?,?,?,?)')
        ->execute([$sc, '同步测试源', 'db', 'sqlite', '', json_encode(['path' => $tmpD4]), 'active']);
    $repo->saveTask(['code' => $sc, 'name' => '限流任务', 'source_id' => 0, 'trigger_type' => 'manual', 'status' => 'draft'],
        [['seq' => 1, 'type' => 'extract', 'name' => '限流抽取', 'enabled' => 1, 'depends_on' => [],
          'config' => ['connector' => 'sqlite', 'path' => $tmpD4, 'table' => 'zss', 'limit' => 100,
                       'rate_limit' => 2, 'ddl_detect' => true, 'dirty_threshold' => 0]]]);
    $sOut = $runner->run($sc, ['run_id' => 'sync_' . $sc]);
    $ddlEv = $repo->listEvents($sc, '', 'ddl');
    $repo->saveTask(['code' => $dcc, 'name' => '脏阈值任务', 'source_id' => 0, 'trigger_type' => 'manual', 'status' => 'draft'], [
        ['seq' => 1, 'type' => 'extract', 'name' => '抽取', 'enabled' => 1, 'depends_on' => [],
         'config' => ['connector' => 'sqlite', 'path' => $tmpD4, 'table' => 'zss', 'limit' => 100, 'dirty_threshold' => 1]],
        ['seq' => 2, 'type' => 'dq', 'name' => '非空断言', 'enabled' => 1, 'depends_on' => [1],
         'config' => ['inline' => [['field' => 'v', 'rule_type' => 'not_null', 'severity' => 'warn', 'strength' => 'weak']]]],
    ]);
    $dOut = $runner->run($dcc, ['run_id' => 'dirty_' . $dcc]);
    $v13 = ($sOut['rows_in'] ?? 0) === 2 && count($ddlEv) === 1
        && empty($dOut['ok']) && str_contains((string) ($dOut['error'] ?? ''), '超过阈值');
    ck('V13', '数据同步限流、源结构探测与脏数据阈值', $v13,
       'rowsIn=' . ($sOut['rows_in'] ?? '-') . ' ddlEvents=' . count($ddlEv)
       . ' dirtyBlocked=' . (int) empty($dOut['ok']) . ' error=' . ($dOut['error'] ?? ''));

    // V14 F1-1b：内置变量补齐（cyctime / workname / prepose.* / loopTimes）+ 上游与调度上下文注入
    $c14 = [
        'task' => ['code' => 'T_BI', 'name' => '内置变量任务'],
        'steps' => [['seq' => 1, 'name' => '步骤甲', 'type' => 'virtual'],
                    ['seq' => 2, 'name' => '步骤乙', 'type' => 'virtual']],
        'loop_index' => 4,
        'upstream' => ['success' => ['步骤甲', '步骤乙'], 'failed' => ['失败节点']],
        'cyctime' => '2026-11-23 10:30:00',
    ];
    $b14 = ParamResolver::builtins($c14);
    $t14 = ParamResolver::resolveText('${cyctime}|${workname}|${prepose.successInfo}|${prepose.failedInfo}|${loopTimes}|${task_name}|${循环次数}', $c14);
    $e14 = '2026-11-23 10:30:00|内置变量任务|步骤甲,步骤乙|失败节点|4|内置变量任务|4';
    $bind14 = [];
    // 单引号避免 PHP 变量插值；SQL 场景须走 PDO 占位符
    $sql14 = ParamResolver::resolveSql('select \'${cyctime}\' as t, \'${prepose.successInfo}\' as s', $c14, $bind14);
    $sqlOk14 = str_contains($sql14, ':p0') && str_contains($sql14, ':p1')
        && ($bind14['p0'] ?? '') === '2026-11-23 10:30:00'
        && ($bind14['p1'] ?? '') === '步骤甲,步骤乙';
    // 端到端：首步 virtual 成功 → 次步 param_assignment 的 SQL 引用上游与调度内置变量
    $pfx14 = $pfx . 'B';
    $src14 = $pfx . 'S';
    $tmpDb14 = sys_get_temp_dir() . '/zs_f1b_' . bin2hex(random_bytes(3)) . '.db';
    $sp14 = new \PDO('sqlite:' . $tmpDb14);
    $sp14->exec('CREATE TABLE zv (v TEXT)');
    $sp14->exec("INSERT INTO zv VALUES ('X')");
    $sp14 = null;
    $extraDbs[] = $tmpDb14;
    $extraCodes[] = $pfx14;
    $extraCodes[] = $src14;
    $pdo->prepare('INSERT INTO data_source(code,name,type,driver,config_ref,config_json,status) VALUES(?,?,?,?,?,?,?)')
        ->execute([$src14, 'F1B测试源', 'db', 'sqlite', '', json_encode(['path' => $tmpDb14]), 'active']);
    $repo->saveTask(['code' => $pfx14, 'name' => 'F1B任务', 'source_id' => 0,
                     'trigger_type' => 'manual', 'status' => 'draft'], [
        ['seq' => 1, 'type' => 'virtual', 'name' => '前序节点', 'enabled' => 1, 'depends_on' => [],
         'config' => ['text' => '']],
        ['seq' => 2, 'type' => 'param_assignment', 'name' => '参数赋值', 'enabled' => 1, 'depends_on' => [1],
         'config' => ['connection' => $src14, 'mode' => 'sql',
                      'sql' => 'select \'${cyctime}\' as c, \'${prepose.successInfo}\' as s from zv',
                      'outputs' => [
                          ['field' => 'c', 'param' => 'pc', 'type' => 'string', 'default' => ''],
                          ['field' => 's', 'param' => 'ps', 'type' => 'string', 'default' => ''],
                      ]]],
    ]);
    $r14 = $runner->run($pfx14, ['dry_run' => true, 'cyctime' => '2026-11-23 10:30:00']);
    $g14 = $r14['steps'][1]['result']['params'] ?? [];
    $e2e14 = !empty($r14['ok']) && ($g14['pc'] ?? '') === '2026-11-23 10:30:00'
             && ($g14['ps'] ?? '') === '前序节点';
    $v14 = $t14 === $e14 && $sqlOk14 && $e2e14 && ($b14['loopTimes'] ?? null) === 4;
    ck('V14', 'F1-1b 内置变量与上游/调度上下文注入', $v14,
       'text=' . $t14 . ' sqlBind=' . (int) $sqlOk14 . ' e2e=' . json_encode($g14, JSON_UNESCAPED_UNICODE)
       . ' err=' . ($r14['error'] ?? ''));

    // V15 F1-1c-1：v2 输出参数结构（valueSource/rowScope/quote/type）+ 旧配置兼容 + 前端 schema
    $js15 = $src('assets/dag-designer.js');
    $uiOk15 = str_contains($js15, 'valueSource') && str_contains($js15, 'rowScope')
        && str_contains($js15, "source['kind']") === false // 前端用点号路径，PHP 用 source
        && str_contains($js15, "'source.kind'") && str_contains($js15, "'source.connection'")
        && str_contains($js15, 'function setCfg');
    $pfx15 = $pfx . 'C';
    $src15 = $pfx . 'CS';
    $tmpDb15 = sys_get_temp_dir() . '/zs_f1c1_' . bin2hex(random_bytes(3)) . '.db';
    $sp15 = new \PDO('sqlite:' . $tmpDb15);
    $sp15->exec('CREATE TABLE zv2 (v TEXT, n INTEGER)');
    $sp15->exec("INSERT INTO zv2 VALUES ('AA', 1),('BB', 2),('CC', 3)");
    $sp15 = null;
    $extraDbs[] = $tmpDb15;
    $extraCodes[] = $pfx15;
    $extraCodes[] = $src15;
    $pdo->prepare('INSERT INTO data_source(code,name,type,driver,config_ref,config_json,status) VALUES(?,?,?,?,?,?,?)')
        ->execute([$src15, 'F1C1测试源', 'db', 'sqlite', '', json_encode(['path' => $tmpDb15]), 'active']);
    $repo->saveTask(['code' => $pfx15, 'name' => 'F1C1任务', 'source_id' => 0,
                     'trigger_type' => 'manual', 'status' => 'draft'], [
        ['seq' => 1, 'type' => 'param_assignment', 'name' => '参数赋值', 'enabled' => 1, 'depends_on' => [],
         'config' => ['source' => ['kind' => 'db', 'database' => 'sqlite', 'connection' => $src15,
                                   'configMode' => 'sql', 'sql' => 'select v,n from zv2'],
                      'outputs' => [
                          ['param' => 'pv_all', 'valueSource' => ['mode' => 'column', 'column' => 'v'],
                           'rowScope' => 'all', 'quote' => false, 'type' => 'string', 'debugValue' => ''],
                          ['param' => 'pv_quote', 'valueSource' => ['mode' => 'column', 'column' => 'v'],
                           'rowScope' => 'all', 'quote' => true, 'type' => 'string', 'debugValue' => ''],
                          ['param' => 'pv_first', 'valueSource' => ['mode' => 'column', 'column' => 'v'],
                           'rowScope' => 'first', 'quote' => false, 'type' => 'string', 'debugValue' => ''],
                          ['param' => 'pn_all', 'valueSource' => ['mode' => 'column', 'column' => 'n'],
                           'rowScope' => 'all', 'quote' => false, 'type' => 'number', 'debugValue' => ''],
                      ]]],
    ]);
    $r15 = $runner->run($pfx15, ['dry_run' => true]);
    $g15 = $r15['steps'][0]['result']['params'] ?? [];
    $sem15 = ($g15['pv_all'] ?? '') === 'AA,BB,CC'
        && ($g15['pv_quote'] ?? '') === "'AA','BB','CC'"
        && ($g15['pv_first'] ?? '') === 'AA'
        && ($g15['pn_all'] ?? '') === '1,2,3';
    // 非 db 数据源须明确报错，不假实现
    $repo->saveTask(['code' => $pfx15 . 'X', 'name' => 'F1C1非DB', 'source_id' => 0,
                     'trigger_type' => 'manual', 'status' => 'draft'], [
        ['seq' => 1, 'type' => 'param_assignment', 'name' => '参数赋值', 'enabled' => 1, 'depends_on' => [],
         'config' => ['source' => ['kind' => 'api', 'connection' => $src15, 'configMode' => 'sql', 'sql' => 'select 1'],
                      'outputs' => [['param' => 'x', 'field' => 'x', 'type' => 'string']]]],
    ]);
    $extraCodes[] = $pfx15 . 'X';
    $rx15 = $runner->run($pfx15 . 'X', ['dry_run' => true]);
    $apiGuard = !empty($rx15['error']) && str_contains((string) $rx15['error'], '尚未支持');
    // number 非法值 fail loud
    $repo->saveTask(['code' => $pfx15 . 'N', 'name' => 'F1C1坏数值', 'source_id' => 0,
                     'trigger_type' => 'manual', 'status' => 'draft'], [
        ['seq' => 1, 'type' => 'param_assignment', 'name' => '参数赋值', 'enabled' => 1, 'depends_on' => [],
         'config' => ['source' => ['kind' => 'db', 'connection' => $src15, 'configMode' => 'sql', 'sql' => 'select v from zv2'],
                      'outputs' => [['param' => 'bad', 'valueSource' => ['mode' => 'column', 'column' => 'v'],
                                     'rowScope' => 'all', 'type' => 'number']]]],
    ]);
    $extraCodes[] = $pfx15 . 'N';
    $rn15 = $runner->run($pfx15 . 'N', ['dry_run' => true]);
    $numGuard = !empty($rn15['error']) && str_contains((string) $rn15['error'], '非数值类型');
    $v15 = $uiOk15 && $sem15 && $apiGuard && $numGuard;
    ck('V15', 'F1-1c-1 输出参数 v2 结构与行范围语义', $v15,
       'ui=' . (int) $uiOk15 . ' params=' . json_encode($g15, JSON_UNESCAPED_UNICODE)
       . ' apiGuard=' . (int) $apiGuard . ' numGuard=' . (int) $numGuard
       . ' err=' . ($r15['error'] ?? ''));

    // V16 F1-1c-2：参数预览与正式运行同一取数链路 —— 预览前5值须与调试值/运行结果一致
    $js16 = $src('assets/dag-designer.js');
    $php16 = $src('routes/fdl_console.php');
    $uiOk16 = str_contains($js16, 'data-act="param-preview"') && str_contains($js16, 'data-act="data-preview"')
        && str_contains($js16, '/api/fdl/param/preview') && str_contains($js16, 'previewValuesByParam');
    $apiOk16 = str_contains($php16, "sub === 'param/preview'") && str_contains($php16, 'previewParamAssign');
    $runner16 = new PipelineRunner($repo, \App\Etl\ConnectorFactory::map());
    $cfg16 = ['source' => ['kind' => 'db', 'connection' => $src15, 'configMode' => 'sql',
                           'sql' => 'select v,n from zv2'],
              'outputs' => [
                  ['param' => 'pv_all', 'valueSource' => ['mode' => 'column', 'column' => 'v'],
                   'rowScope' => 'all', 'quote' => false, 'type' => 'string', 'debugValue' => ''],
                  ['param' => 'pv_quote', 'valueSource' => ['mode' => 'column', 'column' => 'v'],
                   'rowScope' => 'all', 'quote' => true, 'type' => 'string', 'debugValue' => ''],
              ]];
    $ctx16 = ['task' => ['code' => $pfx15, 'name' => 'F1C1任务'], 'steps' => [],
              'params' => [], 'node_params' => [], 'meta' => [], 'loop_index' => 1];
    $pv16 = $runner16->previewParamAssign($cfg16, $ctx16, 5);
    $pvVals16 = $pv16['previewValuesByParam'] ?? [];
    // 实机样本：前5值 = 调试值（本样本仅3行，取全部）
    $previewOk16 = !empty($pv16['ok']) && ($pvVals16['pv_all'] ?? '') === 'AA,BB,CC'
        && ($pvVals16['pv_quote'] ?? '') === "'AA','BB','CC'"
        && ($pv16['columns'] ?? []) === ['v', 'n'] && count($pv16['rows'] ?? []) === 3
        && (int) ($pv16['rowCount'] ?? 0) === 3;
    // 预览值自动回填 debugValue 后，正式运行取调试值兜底应与预览一致
    $cfg16b = $cfg16;
    foreach ($cfg16b['outputs'] as &$o16b) { $o16b['debugValue'] = $pvVals16[$o16b['param']] ?? ''; }
    unset($o16b);
    $cfg16b['source']['sql'] = 'select v from zv2 where 1=0'; // 无数据行 → 走 debugValue 兜底
    $repo->saveTask(['code' => $pfx15 . 'P', 'name' => 'F1C2预览', 'source_id' => 0,
                     'trigger_type' => 'manual', 'status' => 'draft'], [
        ['seq' => 1, 'type' => 'param_assignment', 'name' => '参数赋值', 'enabled' => 1, 'depends_on' => [],
         'config' => $cfg16b]]);
    $extraCodes[] = $pfx15 . 'P';
    $rp16 = $runner16->run($pfx15 . 'P', ['dev' => true]);
    $gp16 = $rp16['steps'][0]['result']['params'] ?? [];
    $debugFallback = ($gp16['pv_all'] ?? '') === ($pvVals16['pv_all'] ?? '')
        && ($gp16['pv_quote'] ?? '') === ($pvVals16['pv_quote'] ?? '');
    // 正式运行（非 dev）不得读 debugValue：无数据行应报错而非静默用调试值
    $rn16b = $runner16->run($pfx15 . 'P', []);
    $prodGuard = !empty($rn16b['error']) && str_contains((string) $rn16b['error'], '输出字段不存在');
    $v16 = $uiOk16 && $apiOk16 && $previewOk16 && $debugFallback && $prodGuard;
    ck('V16', 'F1-1c-2 参数预览与运行同一取数链路', $v16,
       'ui=' . (int) $uiOk16 . ' api=' . (int) $apiOk16 . ' preview=' . json_encode($pvVals16, JSON_UNESCAPED_UNICODE)
       . ' debugFallback=' . (int) $debugFallback . ' prodGuard=' . (int) $prodGuard
       . ' err=' . ($pv16['error'] ?? ''));

    // V17 F1-1c-3：参数列表三分页对话框 + 实机 8 项内置参数原文；不造全局参数假数据
    $js17 = $src('assets/dag-designer.js');
    $tabsOk17 = str_contains($js17, "'任务参数', '全局参数', '内置参数'")
        && str_contains($js17, '静态参数（任务参数表）') && str_contains($js17, '赋值参数（来自节点输出）');
    $builtins17 = ['${cyctime}', '${workname}', '${prepose.successInfo}', '${prepose.failedInfo}',
                   '${loopTimes}', '${任务名称.opresult}', '${节点名称.opresult}', '${任务名称.节点名称.opresult}'];
    $miss17 = [];
    foreach ($builtins17 as $bk) { if (strpos($js17, $bk) === false) { $miss17[] = $bk; } }
    $builtinOk17 = count($miss17) === 0 && str_contains($js17, '全局参数源尚未接入')
        && !str_contains($js17, 'window.prompt'); // 旧 prompt 式参数列表已替换
    $apiNoNewWrite17 = !str_contains($src('routes/fdl_console.php'), 'global/param/save');
    $v17 = $tabsOk17 && $builtinOk17 && $apiNoNewWrite17;
    ck('V17', 'F1-1c-3 参数列表三分页与内置参数原文', $v17,
       'tabs=' . (int) $tabsOk17 . ' builtins=' . (8 - count($miss17)) . '/8'
       . ' noPrompt=' . (int) !str_contains($js17, 'window.prompt')
       . ' noNewWrite=' . (int) $apiNoNewWrite17 . ' miss=' . implode(',', $miss17));

    // V18 F2-5-E：循环容器配置 UI —— v2 结构、实机文案、上游赋值参数发现、DO_WHILE 条件弹窗
    $js18 = $src('assets/dag-designer.js');
    $need18 = [
        "loopType: 'FOREACH', maxLoop: 10000" => 'v2默认',
        "source: { params: [] }" => '遍历对象结构',
        "conditions: { logic: 'AND', items: [] }" => '条件结构',
        "遍历循环 (foreach)" => '实机方式1',
        "条件循环 (do-while)" => '实机方式2',
        "所选参数输出的结果遍历完时结束循环" => '实机执行条件原文',
        "若存在同名参数，则限制只有一个参数可以被选中" => '实机互斥提示',
        "暂无全局赋值参数" => '实机全局空态',
        "data-act=\"loop-condition\"" => '条件按钮',
        "data-loop-param=" => '勾选事件',
        "assignedParams()" => '上游赋值参数发现',
        "data-cond-logic" => '且或切换',
    ];
    $miss18 = [];
    foreach ($need18 as $needle => $label) { if (strpos($js18, $needle) === false) { $miss18[] = $label; } }
    $v18 = empty($miss18);
    ck('V18', 'F2-5-E 循环容器配置 UI 与实机文案', $v18,
       'items=' . (count($need18) - count($miss18)) . '/' . count($need18)
       . ' miss=' . implode(',', $miss18));

    // V19 F2-5-F：运行期 v2 遍历对象 + DO_WHILE 条件/上限/容错/缺参 fail loud
    $pfx19 = $pfx . 'L';
    $extraCodes[] = $pfx19;
    $up19 = ['seq' => 1, 'type' => 'param_assignment', 'name' => '参数赋值', 'enabled' => 1,
             'depends_on' => [], 'config' => ['connection' => '', 'mode' => 'sql', 'sql' => '',
             'outputs' => [['param' => 'pv', 'field' => 'pv', 'type' => 'string', 'default' => 'A,B,C']]]];
    $sub19 = ['type' => 'virtual', 'name' => '循环子步骤', 'enabled' => 1, 'config' => []];
    $repo->saveTask(['code' => $pfx19, 'name' => 'F2-5循环任务', 'source_id' => 0,
                     'trigger_type' => 'manual', 'status' => 'draft'], [
        $up19,
        ['seq' => 2, 'type' => 'loop', 'name' => '遍历循环', 'enabled' => 1, 'depends_on' => [1],
         'config' => ['loopType' => 'FOREACH', 'maxLoop' => 10000, 'separator' => ',',
                      'source' => ['params' => [['name' => 'pv', 'node' => '参数赋值']]],
                      'body' => [$sub19]]],
        ['seq' => 3, 'type' => 'loop', 'name' => '条件循环', 'enabled' => 1, 'depends_on' => [2],
         'config' => ['loopType' => 'DO_WHILE', 'maxLoop' => 10, 'source' => ['params' => []],
                      'conditions' => ['logic' => 'AND', 'items' => [
                          ['param' => '${loopTimes}', 'op' => '<', 'value' => '3']]],
                      'body' => [$sub19]]],
    ]);
    $r19 = $runner->run($pfx19, ['dry_run' => true]);
    $fe19 = $r19['steps'][1]['result'] ?? [];
    $dw19 = $r19['steps'][2]['result'] ?? [];
    $v2src19 = ($fe19['param'] ?? '') === 'pv' && (int) ($fe19['loop_items'] ?? 0) === 3
               && (int) ($fe19['loop_iterations'] ?? 0) === 3;
    $while19 = !empty($r19['ok']) && ($dw19['loop_type'] ?? '') === 'DO_WHILE'
               && (int) ($dw19['loop_iterations'] ?? 0) === 3;

    // 上限：DO_WHILE 第 3 轮必超限（maxLoop=2）
    $pfx19b = $pfx . 'M';
    $extraCodes[] = $pfx19b;
    $repo->saveTask(['code' => $pfx19b, 'name' => 'F2-5上限任务', 'source_id' => 0,
                     'trigger_type' => 'manual', 'status' => 'draft'], [
        ['seq' => 1, 'type' => 'loop', 'name' => '条件循环', 'enabled' => 1, 'depends_on' => [],
         'config' => ['loopType' => 'DO_WHILE', 'maxLoop' => 2,
                      'conditions' => ['logic' => 'AND', 'items' => [
                          ['param' => '${loopTimes}', 'op' => '<', 'value' => '100']]],
                      'body' => [$sub19]]],
    ]);
    $r19b = $runner->run($pfx19b, ['dry_run' => true]);
    $max19 = empty($r19b['ok']) && str_contains((string) ($r19b['error'] ?? ''), '超出限制');

    // 容错 + 缺参 fail loud
    $pfx19c = $pfx . 'T';
    $extraCodes[] = $pfx19c;
    $repo->saveTask(['code' => $pfx19c, 'name' => 'F2-5容错任务', 'source_id' => 0,
                     'trigger_type' => 'manual', 'status' => 'draft'], [
        ['seq' => 1, 'type' => 'loop', 'name' => '条件循环', 'enabled' => 1, 'depends_on' => [],
         'config' => ['loopType' => 'DO_WHILE', 'maxLoop' => 5, 'continueWithError' => true,
                      'conditions' => ['logic' => 'AND', 'items' => [
                          ['param' => '${loopTimes}', 'op' => '<', 'value' => '2']]],
                      'body' => [['type' => '__unknown__', 'name' => '故意失败', 'enabled' => 1, 'config' => []]]]],
    ]);
    $r19c = $runner->run($pfx19c, ['dry_run' => true]);
    $tol19 = !empty($r19c['ok']) && count($r19c['steps'][0]['result']['errors'] ?? []) === 2;

    $pfx19d = $pfx . 'P';
    $extraCodes[] = $pfx19d;
    $repo->saveTask(['code' => $pfx19d, 'name' => 'F2-5缺参任务', 'source_id' => 0,
                     'trigger_type' => 'manual', 'status' => 'draft'], [
        ['seq' => 1, 'type' => 'loop', 'name' => '条件循环', 'enabled' => 1, 'depends_on' => [],
         'config' => ['loopType' => 'DO_WHILE', 'maxLoop' => 5,
                      'conditions' => ['logic' => 'AND', 'items' => [
                          ['param' => '${not_defined_xyz}', 'op' => '==', 'value' => '1']]],
                      'body' => [$sub19]]],
    ]);
    $r19d = $runner->run($pfx19d, ['dry_run' => true]);
    $loud19 = empty($r19d['ok']) && str_contains((string) ($r19d['error'] ?? ''), '参数未定义');

    $v19 = $v2src19 && $while19 && $max19 && $tol19 && $loud19;
    ck('V19', 'F2-5-F v2遍历对象与DO_WHILE运行期', $v19,
       'v2src=' . (int) $v2src19 . ' while=' . (int) $while19 . ' max=' . (int) $max19
       . ' tolerant=' . (int) $tol19 . ' failLoud=' . (int) $loud19
       . ' err=' . ($r19['error'] ?? ''));

    // V20：F2-6-G 数据同步一体化节点 UI（静态源码判据，对齐 FDL 实机三页签）
    $js20 = file_get_contents(__DIR__ . '/../assets/dag-designer.js');
    $need20 = [
        "type: 'data_sync'", "case 'data_sync'",
        "tab: '数据来源'", "tab: '数据去向与映射'", "tab: '写入方式'",
        "special: 'syncMapping'", 'function syncMappingHtml',
        '来源表字段', '目标表字段', 'Not Null', '分区键', '同名映射',
        '模拟第', '数据预览', 'source.responsePath', 'write.writeMode', 'mapping.mode'
    ];
    $miss20 = [];
    foreach ($need20 as $tok) { if (strpos($js20, $tok) === false) { $miss20[] = $tok; } }
    $v20 = empty($miss20);
    ck('V20', 'F2-6-G 数据同步一体化节点 UI 规格', $v20,
       'items=' . (count($need20) - count($miss20)) . '/' . count($need20) . ' miss=' . implode(',', $miss20));

    // V21：F2-6-H 数据同步一体化节点运行期三段（SQLite 源 → 映射 → dry_run 写入）
    $pfx21 = 'ZS_F2S_' . bin2hex(random_bytes(3));
    $tmp21 = sys_get_temp_dir() . '/zs_f2s_' . bin2hex(random_bytes(3)) . '.db';
    $sp21 = new \PDO('sqlite:' . $tmp21);
    $sp21->exec('CREATE TABLE zsrc (a TEXT, b INTEGER)');
    $sp21->exec("INSERT INTO zsrc VALUES ('X1', 11),('X2', 22)");
    $sp21 = null;
    $pdo->prepare('INSERT INTO data_source(code,name,type,driver,config_ref,config_json,status) VALUES(?,?,?,?,?,?,?)')
        ->execute([$pfx21, '同步测试源', 'db', 'sqlite', '', json_encode(['path' => $tmp21]), 'active']);
    $steps21 = [['seq' => 1, 'type' => 'data_sync', 'name' => '同步', 'enabled' => 1, 'depends_on' => [], 'config' => [
        'source' => ['kind' => 'db', 'connection' => $pfx21, 'configMode' => 'sql', 'sql' => 'select a,b from zsrc'],
        'mapping' => ['mode' => 'custom', 'items' => [
            ['source' => 'a', 'target' => 'col_a', 'pk' => false],
            ['source' => 'b', 'target' => 'col_b', 'pk' => false],
        ]],
        'write' => ['schema' => 'public', 'table' => 'zs_sink', 'writeMode' => 'upsert', 'pk' => ['col_a']],
    ]]];
    $repo->saveTask(['code' => $pfx21, 'name' => '同步任务', 'source_id' => 0,
                     'trigger_type' => 'manual', 'status' => 'draft'], $steps21);
    $runner21 = new PipelineRunner($repo, \App\Etl\ConnectorFactory::map());
    $out21 = $runner21->run($pfx21, ['dry_run' => true]);
    $res21 = $out21['steps'][0]['result'] ?? [];
    $srcOk21 = ($res21['source']['kind'] ?? '') === 'db' && (int) ($res21['rows_in'] ?? 0) === 2;
    $mapOk21 = ($res21['mapping']['mode'] ?? '') === 'custom' && (int) ($res21['mapping']['count'] ?? 0) === 2;
    $writeOk21 = ($res21['write']['dry_run'] ?? false) === true
                 && (int) ($res21['write']['would_write'] ?? 0) === 2
                 && ($res21['write']['target'] ?? '') === 'public.zs_sink';
    // 缺主键列 fail loud（映射后字段中不存在该 pk）
    $steps21b = $steps21;
    $steps21b[0]['config']['write']['pk'] = ['NOT_EXIST'];
    $pfx21b = $pfx21 . 'B';
    $repo->saveTask(['code' => $pfx21b, 'name' => '同步任务B', 'source_id' => 0,
                     'trigger_type' => 'manual', 'status' => 'draft'], $steps21b);
    $out21b = (new PipelineRunner($repo, \App\Etl\ConnectorFactory::map()))->run($pfx21b, ['dry_run' => true]);
    $pkGuard21 = empty($out21b['ok']) && str_contains((string) ($out21b['error'] ?? ''), '主键列');
    $v21 = !empty($out21['ok']) && $srcOk21 && $mapOk21 && $writeOk21 && $pkGuard21;
    ck('V21', 'F2-6-H 数据同步三段运行期与主键校验', $v21,
       'ok=' . (int)!empty($out21['ok']) . ' src=' . (int) $srcOk21 . ' map=' . (int) $mapOk21
       . ' write=' . (int) $writeOk21 . ' pkGuard=' . (int) $pkGuard21 . ' err=' . ($out21['error'] ?? ''));

    // V22：F2-6-I 数据同步只读预览（映射列头 + loopIndex 注入 + 端点存在 + 不写库）
    $pvCfg22 = ['source' => ['kind' => 'db', 'connection' => $pfx21, 'configMode' => 'sql',
                             'sql' => 'select a,b from zsrc'],
                'mapping' => ['mode' => 'custom', 'items' => [
                    ['source' => 'a', 'target' => 'col_a'], ['source' => 'b', 'target' => 'col_b']]]];
    $runner22 = new PipelineRunner($repo, \App\Etl\ConnectorFactory::map());
    $pv22 = $runner22->previewDataSync($pvCfg22, ['params' => [], 'meta' => []], 5, 1);
    $pvCols22 = !empty($pv22['ok']) && in_array('col_a', $pv22['columns'] ?? [], true)
                && in_array('col_b', $pv22['columns'] ?? [], true)
                && (int) ($pv22['rowCount'] ?? 0) === 2;
    // loopIndex=2 时逗号分隔调试值取第 2 项（"P1,P2" → "P2"），URL/参数注入同值
    $pfx22t = sys_get_temp_dir() . '/zs_f2s_pv_' . bin2hex(random_bytes(3)) . '.db';
    $sp22 = new \PDO('sqlite:' . $pfx22t);
    $sp22->exec('CREATE TABLE zt (v TEXT)');
    $sp22->exec("INSERT INTO zt VALUES ('P2')");
    $sp22 = null;
    $code22 = $pfx21 . 'PV';
    $pdo->prepare('INSERT INTO data_source(code,name,type,driver,config_ref,config_json,status) VALUES(?,?,?,?,?,?,?)')
        ->execute([$code22, '预览测试源', 'db', 'sqlite', '', json_encode(['path' => $pfx22t]), 'active']);
    $pv22b = $runner22->previewDataSync(
        ['source' => ['kind' => 'db', 'connection' => $code22, 'configMode' => 'sql',
                      'sql' => "select v from zt where v='\${pick}'"]],
        ['params' => ['pick' => 'P1,P2'], 'meta' => []], 5, 2);
    $loopOk22 = !empty($pv22b['ok']) && (int) ($pv22b['rowCount'] ?? 0) === 1
                && (int) ($pv22b['loopIndex'] ?? 0) === 2
                && ($pv22b['rows'][0]['v'] ?? '') === 'P2';
    $endpoint22 = str_contains((string) $src('routes/fdl_console.php'), "'sync/preview'");
    $noWrite22 = !isset($pv22['written']) && !isset($pv22b['written']);
    $v22 = $pvCols22 && $loopOk22 && $endpoint22 && $noWrite22;
    ck('V22', 'F2-6-I 数据同步只读预览与循环调试值注入', $v22,
       'cols=' . (int) $pvCols22 . ' loop=' . (int) $loopOk22 . ' endpoint=' . (int) $endpoint22
       . ' noWrite=' . (int) $noWrite22 . ' err=' . ($pv22['error'] ?? ($pv22b['error'] ?? '')));
    // V23：F2-6-J 三来源 UI 逐项差异（Tabbit 实机对照，静态源码判据）
    $js23 = $src('assets/dag-designer.js');
    $need23 = [
        "special: 'syncSource'", 'function syncSourceHtml',
        "'DB表输入'", "'API输入'", "'数据集输入'", "'PostgreSQL'", "'SQLite'", '服务器数据集',
        'SYNC_DATASET_TYPES', "'关联数据集'", "'内置数据集'", '数据集类型',
        '测试连接', 'sync-source-test', '+ 添加Query参数', 'Authorization', 'Headers', 'TLS/SSL',
        '返回值处理', '为空返回全部', '高级配置', '分页取数', '调用频率控制', '响应字符编码',
        '说明：支持读取文件数据集', '仅在FineReport设计器可定义',
        'source.kind', 'source.datasetType', 'source.datasetRows', 'source.inlineContent', 'source.rowXPath',
        '本地扩展', '本地未实现',
        "cfgKey === 'source.kind'", 'dagSyncSourceLoopIndex'
    ];
    $miss23 = [];
    foreach ($need23 as $tok) { if (strpos($js23, $tok) === false) { $miss23[] = $tok; } }
    $noFlat23 = strpos($js23, '数据连接类型（db/api/dataset）') === false;
    $v23 = empty($miss23) && $noFlat23;
    ck('V23', 'F2-6-J 数据同步三来源下拉与逐项差异 UI', $v23,
       'items=' . (count($need23) - count($miss23)) . '/' . count($need23)
       . ' miss=' . implode(',', $miss23) . ' noFlat=' . (int) $noFlat23);

    // V24：F2-6-K 数据集来源真实取数（CSV/TXT/XML/内置）+ 不支持类型 fail loud + 端到端分派
    $runner24 = new PipelineRunner($repo, \App\Etl\ConnectorFactory::map());
    $baseCtx24 = ['params' => [], 'meta' => []];
    $csv24 = $runner24->previewDataSync([
        'source' => ['kind' => 'dataset', 'datasetType' => 'CSV', 'hasHeader' => true,
                     'delimiter' => ',', 'encoding' => 'UTF-8',
                     'inlineContent' => "name,qty\nA,1\nB,2\n"],
        'mapping' => ['mode' => 'custom', 'items' => [
            ['source' => 'name', 'target' => 'item'], ['source' => 'qty', 'target' => 'n']]]
    ], $baseCtx24, 5, 1);
    $csvOk24 = !empty($csv24['ok']) && (int) ($csv24['rowCount'] ?? 0) === 2
               && in_array('item', $csv24['columns'] ?? [], true)
               && ($csv24['rows'][0]['item'] ?? '') === 'A' && ($csv24['rows'][1]['n'] ?? '') === '2';
    $txt24 = $runner24->previewDataSync([
        'source' => ['kind' => 'dataset', 'datasetType' => 'TXT', 'hasHeader' => true,
                     'delimiter' => '\\t', 'inlineContent' => "item\tprice\nX\t9\n"]
    ], $baseCtx24, 5, 1);
    $txtOk24 = !empty($txt24['ok']) && (int) ($txt24['rowCount'] ?? 0) === 1
               && ($txt24['rows'][0]['item'] ?? '') === 'X';
    $xml24 = $runner24->previewDataSync([
        'source' => ['kind' => 'dataset', 'datasetType' => 'XML', 'rowXPath' => '*',
                     'xmlContent' => '<root><row><code>P1</code><name>甲</name></row>'
                                   . '<row><code>P2</code><name>乙</name></row></root>']
    ], $baseCtx24, 5, 1);
    $xmlOk24 = !empty($xml24['ok']) && (int) ($xml24['rowCount'] ?? 0) === 2
               && ($xml24['rows'][1]['code'] ?? '') === 'P2';
    $inner24 = $runner24->previewDataSync([
        'source' => ['kind' => 'dataset', 'datasetType' => '内置数据集',
                     'datasetRows' => [['k' => '${pick}', 'v' => 7]]]
    ], ['params' => ['pick' => 'P7'], 'meta' => []], 5, 1);
    $innerOk24 = !empty($inner24['ok']) && ($inner24['rows'][0]['k'] ?? '') === 'P7'
                 && ($inner24['rows'][0]['v'] ?? '') === '7';
    $bad24 = $runner24->previewDataSync([
        'source' => ['kind' => 'dataset', 'datasetType' => 'Excel']
    ], $baseCtx24, 5, 1);
    $loud24 = empty($bad24['ok']) && str_contains((string) ($bad24['error'] ?? ''), '本地未实现');
    $code24 = $pfx . 'DS';
    $steps24 = [['seq' => 1, 'type' => 'data_sync', 'name' => '数据集同步', 'enabled' => 1,
                 'depends_on' => [], 'config' => [
        'source' => ['kind' => 'dataset', 'datasetType' => 'CSV', 'hasHeader' => true,
                     'delimiter' => ',', 'inlineContent' => "k,v\nK1,1\nK2,2\n"],
        'mapping' => ['mode' => 'same', 'items' => []],
        'write' => ['schema' => 'public', 'table' => 'zs_ds_sink', 'writeMode' => 'upsert', 'pk' => ['k']]
    ]]];
    $repo->saveTask(['code' => $code24, 'name' => '数据集同步任务', 'source_id' => 0,
                     'trigger_type' => 'manual', 'status' => 'draft'], $steps24);
    $extraCodes[] = $code24;
    $out24 = (new PipelineRunner($repo, \App\Etl\ConnectorFactory::map()))->run($code24, ['dry_run' => true]);
    $res24 = $out24['steps'][0]['result'] ?? [];
    $e2e24 = !empty($out24['ok']) && ($res24['source']['kind'] ?? '') === 'dataset'
             && ($res24['source']['datasetType'] ?? '') === 'CSV'
             && (int) ($res24['rows_in'] ?? 0) === 2
             && (int) ($res24['write']['would_write'] ?? 0) === 2;
    $v24 = $csvOk24 && $txtOk24 && $xmlOk24 && $innerOk24 && $loud24 && $e2e24;
    ck('V24', 'F2-6-K 数据集来源四类真实解析与端到端分派', $v24,
       'csv=' . (int) $csvOk24 . ' txt=' . (int) $txtOk24 . ' xml=' . (int) $xmlOk24
       . ' inner=' . (int) $innerOk24 . ' failLoud=' . (int) $loud24 . ' e2e=' . (int) $e2e24
       . ' err=' . ($csv24['error'] ?? ($txt24['error'] ?? ($xml24['error'] ?? ($bad24['error'] ?? ($out24['error'] ?? ''))))));
    // V25：F2-6-M REST Headers/Body 变量解析 + PUT/DELETE + TLS 选项
    $js25 = $src('assets/dag-designer.js');
    $need25 = ['Body（请求体）', "'source.body'", '请求头（JSON 对象，值支持 ${参数}',
               "'GET', 'POST', 'PUT', 'DELETE'", 'verify=false 仅限自签内网'];
    $miss25 = [];
    foreach ($need25 as $tok25) { if (strpos($js25, $tok25) === false) { $miss25[] = $tok25; } }
    $uiOk25 = empty($miss25);

    $mock25 = new class implements \App\Connectors\ConnectorInterface {
        public array $seen = [];
        public function fetch(array $config, array $state): array
        {
            $this->seen = $config;
            return ['rows' => [['k' => 'ok']], 'next_state' => [], 'meta' => []];
        }
        public function name(): string { return 'rest_api'; }
        public function describe(): array { return []; }
        public function test(array $config): array { return ['ok' => true, 'latency_ms' => 0, 'sample' => [], 'error' => '']; }
    };
    $runner25 = new PipelineRunner($repo, ['rest_api' => $mock25, 'restful' => $mock25]);
    $rm25 = new \ReflectionMethod($runner25, 'fetchSyncApiRows');
    $ctx25 = ['params' => ['product' => 'P7', 'token' => 'T9', 'qty' => 2, 'lang' => 'ZH'], 'meta' => []];
    $rm25->invoke($runner25, [
        'kind' => 'api', 'connection' => '', 'method' => 'POST',
        'url' => 'https://api.example.com/x/${product}',
        'headers' => ['X-Token' => 'Bearer ${token}', 'X-Code' => '${product}'],
        'body' => '{"code":"${product}","n":${qty}}',
        'params' => [['name' => 'lang', 'value' => '${lang}']],
        'tls' => ['verify' => false],
    ], '', [], $ctx25);
    $seen25 = $mock25->seen;
    $varOk25 = ($seen25['url'] ?? '') === 'https://api.example.com/x/P7'
        && ($seen25['headers']['X-Token'] ?? '') === 'Bearer T9'
        && ($seen25['headers']['X-Code'] ?? '') === 'P7'
        && ($seen25['body'] ?? '') === '{"code":"P7","n":2}'
        && ($seen25['query']['lang'] ?? '') === 'ZH'
        && ($seen25['method'] ?? '') === 'POST'
        && ($seen25['tls']['verify'] ?? true) === false;
    $rm25->invoke($runner25, [
        'kind' => 'api', 'url' => 'https://x.test',
        'headers' => ['X-Undefined' => '${not_defined}'], 'body' => '${not_defined}',
    ], '', [], ['params' => [], 'meta' => []]);
    $keepOk25 = ($mock25->seen['headers']['X-Undefined'] ?? '') === '${not_defined}'
        && ($mock25->seen['body'] ?? '') === '${not_defined}';
    $src25 = $src('app/Connectors/RestApiConnector.php') . $src('core/HttpClient.php');
    $backendOk25 = str_contains($src25, "\$options['body']") && str_contains($src25, "\$options['verify']")
        && str_contains($src25, "'PUT' =>") && str_contains($src25, "\$opt['verify'] ?? true");
    $v25 = $uiOk25 && $varOk25 && $keepOk25 && $backendOk25;
    ck('V25', 'F2-6-M REST Headers/Body 变量解析 + Body 传递 + TLS 选项', $v25,
       'ui=' . (int) $uiOk25 . ' vars=' . (int) $varOk25 . ' keepMissing=' . (int) $keepOk25
       . ' backend=' . (int) $backendOk25 . ' miss=' . implode(',', $miss25));

    // V26：2026-11-24 FDL 三种写入方式真实现（追加/清空重写/标识字段增删改）+ 冲突策略 + 自动建表
    $sfx26 = 'w26_' . bin2hex(random_bytes(3));
    $pfx26 = $pfx . 'W26';
    $db26 = sys_get_temp_dir() . '/zs_' . $sfx26 . '.db';
    $sp26 = new \PDO('sqlite:' . $db26);
    $sp26->exec('CREATE TABLE src (k TEXT, v INTEGER, state TEXT)');
    $sp26->exec("INSERT INTO src VALUES ('K1',9,'mod'),('K2',2,'new'),('K3',3,'del')");
    $sp26 = null;
    $extraDbs[] = $db26;
    $pdo->prepare('INSERT INTO data_source(code,name,type,driver,config_ref,config_json,status) VALUES(?,?,?,?,?,?,?)')
        ->execute([$pfx26, '写入方式测试源', 'db', 'sqlite', '', json_encode(['path' => $db26]), 'active']);
    $extraCodes[] = $pfx26;
    $tAppend = 'zs_' . $sfx26 . '_app';
    $tClear = 'zs_' . $sfx26 . '_clr';
    $tMark = 'zs_' . $sfx26 . '_mark';
    $tDirty = 'zs_' . $sfx26 . '_dirty';
    $tDdl = 'zs_' . $sfx26 . '_ddl';
    $tAudit = 'zs_' . $sfx26 . '_audit';
    $testTables26 = [$tAppend, $tClear, $tMark, $tDirty, $tDdl, $tAudit];
    $pdo->exec("CREATE TABLE \"$tAppend\" (k TEXT, v INTEGER, state TEXT)");
    $pdo->exec("CREATE TABLE \"$tClear\" (k TEXT PRIMARY KEY, v INTEGER, state TEXT)");
    $pdo->exec("CREATE TABLE \"$tMark\" (k TEXT PRIMARY KEY, v INTEGER, state TEXT)");
    $pdo->exec("INSERT INTO \"$tMark\" VALUES ('K1',0,'mod'),('K3',3,'del')");
    $pdo->exec("CREATE TABLE \"$tDirty\" (k TEXT PRIMARY KEY, v INTEGER, state TEXT)");
    $pdo->exec("INSERT INTO \"$tDirty\" VALUES ('K1',0,'mod')");
    $pdo->exec("CREATE TABLE \"$tAudit\" (t TEXT)");
    $run26 = function (string $table, array $write, string $suffix = '', ?array $mapping = null) use ($repo, $pfx26, &$extraCodes): array {
        $code = $pfx26 . $suffix;
        $cfg = [
            'source' => ['kind' => 'db', 'connection' => $pfx26, 'configMode' => 'sql',
                         'sql' => 'select k,v,state from src'],
            'mapping' => $mapping ?: ['mode' => 'same', 'items' => []],
            'write' => array_merge(['schema' => '', 'table' => $table], $write),
        ];
        $repo->saveTask(['code' => $code, 'name' => '写入测试', 'source_id' => 0,
                         'trigger_type' => 'manual', 'status' => 'draft'],
            [['seq' => 1, 'type' => 'data_sync', 'name' => '同步', 'enabled' => 1,
              'depends_on' => [], 'config' => $cfg]]);
        $extraCodes[] = $code;
        return (new PipelineRunner($repo, \App\Etl\ConnectorFactory::map()))->run($code);
    };
    $oApp1 = $run26($tAppend, ['writeMode' => 'append'], 'A');
    $oApp2 = $run26($tAppend, ['writeMode' => 'append'], 'A');
    $appendOk = !empty($oApp1['ok']) && !empty($oApp2['ok'])
        && (int) $pdo->query("SELECT COUNT(*) FROM \"$tAppend\"")->fetchColumn() === 6;
    $oClr1 = $run26($tClear, ['writeMode' => 'clear_rewrite', 'clearMethod' => 'TRUNCATE',
                              'pk' => ['k'], 'conflictPolicy' => 'update'], 'C');
    $oClr2 = $run26($tClear, ['writeMode' => 'clear_rewrite', 'clearMethod' => 'DELETE',
                              'pk' => ['k'], 'conflictPolicy' => 'update'], 'C');
    $clearOk = !empty($oClr1['ok']) && !empty($oClr2['ok'])
        && (int) $pdo->query("SELECT COUNT(*) FROM \"$tClear\"")->fetchColumn() === 3;
    $oMark = $run26($tMark, ['writeMode' => 'mark_delete', 'pk' => ['k'], 'markField' => 'state',
        'markValues' => ['mod' => 'update', 'new' => 'insert', 'del' => 'delete'],
        'markOps' => ['insert', 'update', 'delete'], 'deleteMode' => 'physical'], 'M');
    $mr26 = $oMark['steps'][0]['result']['write']['mark_stats'] ?? [];
    $markOk = !empty($oMark['ok'])
        && (int) ($mr26['insert'] ?? 0) === 1 && (int) ($mr26['update'] ?? 0) === 1
        && (int) ($mr26['delete'] ?? 0) === 1
        && (int) $pdo->query("SELECT v FROM \"$tMark\" WHERE k='K1'")->fetchColumn() === 9
        && (int) $pdo->query("SELECT COUNT(*) FROM \"$tMark\" WHERE k='K3'")->fetchColumn() === 0;
    $oDirty = $run26($tDirty, ['writeMode' => 'append', 'pk' => ['k'],
                               'conflictPolicy' => 'dirty', 'dirtyThreshold' => 1], 'D');
    $dirtyOk = empty($oDirty['ok'])
        && str_contains((string) ($oDirty['error'] ?? ''), '脏数据')
        && (int) $pdo->query("SELECT v FROM \"$tDirty\" WHERE k='K1'")->fetchColumn() === 0;
    $ddlMap = ['mode' => 'custom', 'items' => [
        ['source' => 'k', 'target' => 'k', 'targetType' => 'TEXT', 'pk' => true],
        ['source' => 'v', 'target' => 'v', 'targetType' => 'INTEGER', 'notNull' => true],
        ['source' => 'state', 'target' => 'state', 'targetType' => 'TEXT', 'comment' => '状态'],
    ]];
    $oDdl = $run26($tDdl, ['writeMode' => 'append', 'tableMode' => '新建表', 'tableComment' => '写入测试表'], 'L', $ddlMap);
    $wr26 = $oDdl['steps'][0]['result']['write'] ?? [];
    $ddlOk = !empty($oDdl['ok']) && !empty($wr26['auto_ddl'])
        && (int) ($wr26['written'] ?? 0) === 3
        && (int) $pdo->query("SELECT COUNT(*) FROM \"$tDdl\"")->fetchColumn() === 3;
    $v26 = $appendOk && $clearOk && $markOk && $dirtyOk && $ddlOk;
    ck('V26', 'FDL 三种写入方式真实现 + 冲突策略 + 脏数据阈值 + 自动建表', $v26,
       'append=' . (int) $appendOk . ' clear=' . (int) $clearOk . ' mark=' . (int) $markOk
       . ' dirty=' . (int) $dirtyOk . ' ddl=' . (int) $ddlOk
       . ' err=' . ($oMark['error'] ?? ($oDirty['error'] ?? ($oDdl['error'] ?? ''))));

    // V27：来源 WHERE/字段筛选 + 同行映射 + @参数 + UI 完整配置
    $runner27 = new PipelineRunner($repo, \App\Etl\ConnectorFactory::map());
    $rm27 = new \ReflectionMethod($runner27, 'fetchParamRows');
    $f27 = $rm27->invoke($runner27, [
        'source' => ['kind' => 'db', 'connection' => $pfx26, 'configMode' => 'table',
                     'table' => 'src', 'where' => 'v >= ${min}',
                     'columns' => ['k', 'v']],
    ], ['params' => ['min' => 3], 'meta' => []], false);
    $filterOk27 = count($f27['rows'] ?? []) === 2
        && array_keys($f27['rows'][0] ?? []) === ['k', 'v'];
    $pos27 = $runner27->previewDataSync([
        'source' => ['kind' => 'dataset', 'datasetType' => 'CSV', 'hasHeader' => true,
                     'delimiter' => ',', 'inlineContent' => "a,b\n1,2\n"],
        'mapping' => ['mode' => 'pos', 'items' => [['target' => 'c1'], ['target' => 'c2']]],
    ], ['params' => [], 'meta' => []], 5, 1);
    $posOk27 = !empty($pos27['ok']) && ($pos27['columns'] ?? []) === ['c1', 'c2'];
    $oAux = $run26($tAppend, ['writeMode' => 'append',
        'postSqls' => ["INSERT INTO \"$tAudit\"(t) VALUES ('@target_tbl_nm_full')"]], 'AU');
    $auxOk27 = !empty($oAux['ok'])
        && str_contains((string) $pdo->query("SELECT t FROM \"$tAudit\" LIMIT 1")->fetchColumn(), $tAppend);
    $js27 = $src('assets/dag-designer.js');
    $need27 = ['function syncWriteHtml', 'write.clearMethod', 'write.conflictPolicy',
               'data-mark-op', '同行映射', 'source.where', 'source.columns', 'sync-refetch',
               '脏数据阈值', '逻辑删除', 'write.tableComment'];
    $miss27 = [];
    foreach ($need27 as $tok27) { if (strpos($js27, $tok27) === false) { $miss27[] = $tok27; } }
    $v27 = $filterOk27 && $posOk27 && $auxOk27 && empty($miss27);
    ck('V27', '来源过滤/字段筛选 + 同行映射 + @参数 + 写入 UI 完整', $v27,
       'filter=' . (int) $filterOk27
       . ' pos=' . (int) $posOk27 . ' atParam=' . (int) $auxOk27
       . ' ui=' . (count($need27) - count($miss27)) . '/' . count($need27)
       . ' miss=' . implode(',', $miss27));
} catch (Throwable $e) {
    ck('EX', '脚本异常', false, get_class($e) . ': ' . $e->getMessage());
} finally {
    if ($pfx !== '' && isset($pdo)) {
        foreach ([
            "DELETE FROM etl_task_param WHERE task_code='" . $pfx . "'",
            "DELETE FROM etl_step WHERE task_id IN (SELECT id FROM etl_task WHERE code='" . $pfx . "')",
            "DELETE FROM etl_task WHERE code='" . $pfx . "'",
            "DELETE FROM data_source WHERE code='" . $pfx . "'",
        ] as $sql) {
            try { $pdo->exec($sql); } catch (\Throwable $ignore) { /* 清理失败不掩盖判据 */ }
        }
    }
    if ($tmpDb !== '' && is_file($tmpDb)) { @unlink($tmpDb); }
    if ($pfx2 !== '' && isset($pdo)) {
        foreach ([
            "DELETE FROM etl_task_event WHERE task_code='" . $pfx2 . "'",
            "DELETE FROM dq_issue WHERE run_id='ev_" . $pfx2 . "'",
            "DELETE FROM etl_run WHERE run_id='ev_" . $pfx2 . "'",
            "DELETE FROM etl_step WHERE task_id IN (SELECT id FROM etl_task WHERE code='" . $pfx2 . "')",
            "DELETE FROM etl_task WHERE code='" . $pfx2 . "'",
            "DELETE FROM data_source WHERE code='" . $pfx2 . "'",
        ] as $sql) {
            try { $pdo->exec($sql); } catch (\Throwable $ignore) { /* 清理失败不掩盖判据 */ }
        }
    }
    if ($tmpDb2 !== '' && is_file($tmpDb2)) { @unlink($tmpDb2); }
    if ($extraCodes && isset($pdo)) {
        foreach ($extraCodes as $ec) {
            foreach ([
                "DELETE FROM etl_task_event WHERE task_code='" . $ec . "'",
                "DELETE FROM dq_issue WHERE run_id LIKE '%" . $ec . "%'",
                "DELETE FROM etl_run WHERE run_id LIKE '%" . $ec . "%'",
                "DELETE FROM etl_publish_log WHERE task_code='" . $ec . "'",
                "DELETE FROM etl_task_draft WHERE task_code='" . $ec . "'",
                "DELETE FROM etl_step WHERE task_id IN (SELECT id FROM etl_task WHERE code='" . $ec . "')",
                "DELETE FROM etl_task WHERE code='" . $ec . "'",
                "DELETE FROM data_source WHERE code='" . $ec . "'",
            ] as $sql) {
                try { $pdo->exec($sql); } catch (\Throwable $ignore) { /* 清理失败不掩盖判据 */ }
            }
        }
    }
    foreach ($testTables26 as $tt) {
        try { $pdo->exec('DROP TABLE IF EXISTS "' . $tt . '"'); } catch (\Throwable $ignore) {}
    }
    foreach ($extraDbs as $ed) { if (is_file($ed)) { @unlink($ed); } }
    if ($pfx3 !== '' && isset($pdo)) {
        foreach ([
            "DELETE FROM etl_publish_log WHERE task_code='" . $pfx3 . "'",
            "DELETE FROM etl_task_draft WHERE task_code='" . $pfx3 . "'",
            "DELETE FROM etl_step WHERE task_id IN (SELECT id FROM etl_task WHERE code='" . $pfx3 . "')",
            "DELETE FROM etl_task WHERE code='" . $pfx3 . "'",
        ] as $sql) {
            try { $pdo->exec($sql); } catch (\Throwable $ignore) { /* 清理失败不掩盖判据 */ }
        }
    }
}

$shown = 0; $failed = 0;
foreach ($res as $r) {
    if ($only !== 'all' && $r['id'] !== $only) continue;
    $shown++;
    if (!$r['pass']) $failed++;
    echo ($r['pass'] ? 'PASS' : 'FAIL') . ' ' . $r['id'] . ' ' . $r['name'] . "\n    raw: " . $r['raw'] . "\n";
}
echo 'RESULT ' . ($shown - $failed) . '/' . $shown . ' ' . ($failed ? 'HAS FAIL' : 'ALL PASS') . "\n";
exit($failed ? 1 : 0);
