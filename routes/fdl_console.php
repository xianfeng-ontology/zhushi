<?php
/* ═══════════════════════════════════════════════════════════
   GF01 数据开发台 · 配置 CRUD（类 FDL）
   GET  /api/fdl/sources | /api/fdl/tasks | /api/fdl/task/{code} |
        /api/fdl/runs?task_code= | /api/fdl/dq/{taskCode}
   POST /api/fdl/source/save|delete|test  /api/fdl/task/save|delete|toggle|run
        /api/fdl/dq/save|delete
   依据：docs/FDL与PhalApi管理台APP开发文档-20261120.md §3.1
   ═══════════════════════════════════════════════════════════ */
if (!str_starts_with((string) $path, '/api/fdl/')) { /* 非本路由放行 */ } else {
    require_once __DIR__ . '/../core/Database.php';
    require_once __DIR__ . '/../app/Etl/EtlRepository.php';
    require_once __DIR__ . '/../app/Etl/ConnectorFactory.php';
    require_once __DIR__ . '/../app/Etl/PipelineRunner.php';
    require_once __DIR__ . '/../app/Etl/SqlScriptExecutor.php';
    require_once __DIR__ . '/../app/Scheduler/InstanceState.php';
    require_once __DIR__ . '/../app/Scheduler/CronParser.php';
    require_once __DIR__ . '/../app/Scheduler/Scheduler.php';
    require_once __DIR__ . '/../app/Etl/LineageParser.php';
    require_once __DIR__ . '/../app/Services/ConfigBundleService.php';
    require_once __DIR__ . '/../app/Services/OpsMetricsService.php';
    require_once __DIR__ . '/../app/Services/DqReportService.php';
    require_once __DIR__ . '/../app/Services/FeatureGate.php';
    foreach (['ConnectorTrait', 'ConnectorInterface', 'DataSourceTypes', 'SapODataConnector',
              'RestApiConnector', 'RestfulConnector', 'OdataConnector', 'DbSourceConnector',
              'MongoConnector', 'DbConnector', 'FileConnector', 'FromRawConnector'] as $_f) {
        $_p = __DIR__ . '/../app/Connectors/' . $_f . '.php';
        if (is_file($_p)) { require_once $_p; }
    }

    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $admin = in_array($me['role'] ?? '', ['admin'], true);
    $repo = new \App\Etl\EtlRepository();

    $body = json_decode((string) file_get_contents('php://input'), true) ?: [];
    $method = (string) ($method ?? 'GET');
    $sub = substr((string) $path, strlen('/api/fdl/'));

    // ── GET 读 ──
    if ($method === 'GET') {
        if ($sub === 'sources') {
            json_out(['ok' => true, 'data' => $repo->listSources()]);
        } elseif ($sub === 'source/types') {
            json_out(['ok' => true, 'data' => \App\Connectors\DataSourceTypes::all(),
                      'aliases' => \App\Connectors\DataSourceTypes::ALIASES]);
        } elseif ($sub === 'tasks') {
            json_out(['ok' => true, 'data' => $repo->listTasks()]);
        } elseif (preg_match('#^task/params/([A-Za-z0-9_.-]{1,64})$#', $sub, $m)) {
            // F1-1 任务参数列表；secret 型只回显脱敏占位，绝不回传键名对应的明文
            $rows = $repo->listTaskParams($m[1]);
            foreach ($rows as &$p) {
                if (($p['type'] ?? '') === 'secret') { $p['value'] = '***'; }
            }
            unset($p);
            json_out(['ok' => true, 'rows' => $rows]);
        } elseif ($sub === 'task/events') {
            // F1-2 运行记录 → 节点事件（type/level 过滤）
            $code = trim((string) ($_GET['task_code'] ?? ''));
            if ($code === '') { json_out(['ok' => false, 'error' => 'task_code 必填']); }
            json_out([
                'ok' => true,
                'rows' => $repo->listEvents($code,
                    trim((string) ($_GET['run_id'] ?? '')),
                    trim((string) ($_GET['type'] ?? '')),
                    trim((string) ($_GET['level'] ?? '')),
                    (int) ($_GET['limit'] ?? 200)),
                'types' => \App\Etl\EtlRepository::EVENT_TYPES,
            ]);
        } elseif (preg_match('#^task/versions/([A-Za-z0-9_.-]{1,64})$#', $sub, $m)) {
            json_out(['ok' => true, 'rows' => $repo->listVersions($m[1])]);
        } elseif ($sub === 'task/version/diff') {
            $code = trim((string) ($_GET['code'] ?? ''));
            if ($code === '') { json_out(['ok' => false, 'error' => 'code 必填']); }
            json_out($repo->diffVersions($code, (int) ($_GET['a'] ?? 0), (int) ($_GET['b'] ?? 0)));
        } elseif (preg_match('#^task/deps/([A-Za-z0-9_.-]{1,64})$#', $sub, $m)) {
            json_out($repo->publishDeps($m[1]));
        } elseif (preg_match('#^task/([A-Za-z0-9_.-]{1,64})$#', $sub, $m)) {
            $t = $repo->getTask($m[1]);
            if (!$t) { json_out(['ok' => false, 'error' => '任务不存在']); }
            json_out(['ok' => true, 'data' => [
                'task' => $t,
                'steps' => $repo->getSteps((int) $t['id']),
                'rules' => $repo->getRules((int) $t['id']),
            ]]);
        } elseif ($sub === 'instances') {
            $code = trim((string) ($_GET['task_code'] ?? ''));
            $t = $code !== '' ? $repo->getTask($code) : null;
            $tid = ($code !== '' && !$t) ? 0 : ($t ? (int) $t['id'] : null);
            $status = trim((string) ($_GET['status'] ?? ''));
            json_out(['ok' => true, 'data' => $tid === 0 ? [] : $repo->listInstances($tid, $status !== '' ? $status : null)]);
        } elseif (preg_match('#^instance/status$#', $sub)) {
            $iid = trim((string) ($_GET['instance_id'] ?? ''));
            $inst = $iid !== '' ? $repo->getInstance($iid) : null;
            json_out(['ok' => (bool) $inst, 'data' => $inst, 'error' => $inst ? null : '实例不存在']);
        } elseif ($sub === 'runs') {
            $code = trim((string) ($_GET['task_code'] ?? ''));
            $tid = null;
            if ($code !== '') {
                $t = $repo->getTask($code);
                $tid = $t ? (int) $t['id'] : 0;
                if ($tid === 0) { json_out(['ok' => true, 'data' => []]); }
            }
            json_out(['ok' => true, 'data' => $repo->listRuns($tid, 50)]);
        } elseif (preg_match('#^dq/([A-Za-z0-9_.-]{1,64})$#', $sub, $m)) {
            $t = $repo->getTask($m[1]);
            json_out(['ok' => true, 'data' => $t ? $repo->getRules((int) $t['id']) : []]);
        } elseif ($sub === 'dq/report') {
            // 检测任务质量报告（只读聚合，六维/严重度/状态/任务排行/对象清单）
            $tc = trim((string) ($_GET['task_code'] ?? ''));
            $tid = 0;
            if ($tc !== '') { $t = $repo->getTask($tc); $tid = $t ? (int) $t['id'] : -1; }
            if ($tid === -1) { json_out(['ok' => false, 'error' => '任务不存在']); }
            $top = max(1, min(100, (int) ($_GET['top'] ?? 10)));
            json_out(['ok' => true, 'data' => (new \App\Services\DqReportService())->build($tid > 0 ? $tid : null, $top)]);
        } elseif (preg_match('#^dq/issues/([A-Za-z0-9_.-]{1,64})$#', $sub, $m)) {
            // 质量闭环 C1：问题清单（可按 ?status= 过滤，?limit= 限制）
            $t = $repo->getTask($m[1]);
            if (!$t) { json_out(['ok' => false, 'error' => '任务不存在']); }
            $status = trim((string) ($_GET['status'] ?? ''));
            $limit = (int) ($_GET['limit'] ?? 100);
            json_out(['ok' => true, 'data' => $repo->listIssues((int) $t['id'], $status, $limit)]);
        } elseif (preg_match('#^lineage/parse/([A-Za-z0-9_.-]{1,64})$#', $sub, $m)) {
            // C3 发布血缘预览（不落库）
            $lp = new \App\Etl\LineageParser($repo);
            json_out(['ok' => true, 'data' => $lp->fromTask($m[1])]);
        } elseif ($sub === 'drafts') {
            json_out(['ok' => true, 'data' => $repo->listDrafts()]);
        } elseif (preg_match('#^draft/([A-Za-z0-9_.-]{1,64})$#', $sub, $m)) {
            json_out(['ok' => true, 'data' => $repo->getDraft($m[1])]);
        } elseif ($sub === 'backfills') {
            json_out(['ok' => true, 'data' => $repo->listBackfills((int) ($_GET['limit'] ?? 50))]);
        } elseif (preg_match('#^backfill/([0-9]{1,10})$#', $sub, $m)) {
            json_out(['ok' => true, 'data' => $repo->getBackfill((int) $m[1])]);
        } elseif ($sub === 'retries') {
            $iid = trim((string) ($_GET['instance_id'] ?? ''));
            json_out(['ok' => true, 'data' => $repo->listRetries($iid !== '' ? $iid : null)]);
        } elseif ($sub === 'concurrency') {
            json_out(['ok' => true, 'data' => $repo->concurrencyStatus(0)]);
        } elseif ($sub === 'catalog') {
            json_out(['ok' => true, 'data' => $repo->listCatalog(trim((string) ($_GET['table'] ?? '')))]);
        } elseif (preg_match('#^catalog/([A-Za-z0-9_.]{1,80})$#', $sub, $m)) {
            $cols = $repo->listCatalog($m[1]);
            json_out(['ok' => (bool) $cols, 'data' => ['table' => $m[1], 'columns' => $cols,
                      'estimated_rows' => $repo->estimateRows($m[1])]]);
        } elseif ($sub === 'clean/rules') {
            json_out(['ok' => true, 'data' => $repo->listCleanRules(trim((string) ($_GET['scope'] ?? '')))]);
        } elseif ($sub === 'recycle') {
            json_out(['ok' => true, 'data' => $repo->listRecycle((int) ($_GET['limit'] ?? 50))]);
        } elseif ($sub === 'ops/overview') {
            json_out(['ok' => true, 'data' => (new \App\Services\OpsMetricsService())->overview()]);
        } elseif ($sub === 'ops/slo') {
            json_out(['ok' => true, 'data' => (new \App\Services\OpsMetricsService())->sloStatus(
                (string) ($_GET['scope'] ?? 'task'), (string) ($_GET['code'] ?? ''))]);
        } elseif ($sub === 'ops/ddl') {
            json_out(['ok' => true, 'data' => [
                'snapshot' => (new \App\Services\OpsMetricsService())->captureDdl(false),
                'events' => \Database::pdo()->query('SELECT * FROM ddl_change_event ORDER BY id DESC LIMIT 50')->fetchAll(\PDO::FETCH_ASSOC),
            ]]);
        } elseif ($sub === 'features') {
            json_out(['ok' => true, 'data' => \Database::pdo()->query('SELECT * FROM feature_point ORDER BY code')->fetchAll(\PDO::FETCH_ASSOC)]);
        } elseif ($sub === 'bundle/export') {
            $kinds = array_values(array_filter(explode(',', (string) ($_GET['kinds'] ?? 'tasks,apis,clean_rules'))));
            json_out(['ok' => true, 'data' => (new \App\Services\ConfigBundleService())->export($kinds)]);
        } else {
            json_out(['ok' => false, 'error' => '未知读取路径']);
        }
        exit;
    }

    // ── POST 写：admin-only ──
    if (!$admin) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }

    try {
        if ($sub === 'source/save') {
            $id = $repo->saveSource($body);
            json_out(['ok' => true, 'data' => ['id' => $id]]);
        } elseif ($sub === 'source/delete') {
            [$ok, $err] = $repo->deleteSource((string) ($body['code'] ?? ''));
            json_out(['ok' => $ok, 'error' => $err]);
        } elseif ($sub === 'param/preview') {
            // F1-1c-2：只读预览。接收编辑器当前节点配置（未保存），不写库、不跑任务、不改任务状态。
            $cfg = is_array($body['config'] ?? null) ? $body['config'] : [];
            $taskCode = (string) ($body['task_code'] ?? '');
            $ctx = ['task' => $repo->getTask($taskCode) ?: ['code' => $taskCode, 'name' => $taskCode],
                    'steps' => [], 'meta' => [], 'params' => [], 'node_params' => [], 'loop_index' => 1];
            // 任务参数入上下文，保证预览 SQL 里的 ${参数} 与运行时同值
            foreach ($repo->listTaskParams($taskCode) as $p) {
                $ctx['params'][(string) $p['name']] = ($p['type'] ?? '') === 'secret' ? '***' : $p['value'];
            }
            $runner = new \App\Etl\PipelineRunner($repo, \App\Etl\ConnectorFactory::map());
            json_out($runner->previewParamAssign($cfg, $ctx, (int) ($body['limit'] ?? 5)));
        } elseif ($sub === 'sync/preview') {
            // F2-6-I：数据同步只读预览（来源取数+映射，不写库）。loop_index 模拟循环内第 N 次。
            $cfg = is_array($body['config'] ?? null) ? $body['config'] : [];
            $taskCode = (string) ($body['task_code'] ?? '');
            $ctx = ['task' => $repo->getTask($taskCode) ?: ['code' => $taskCode, 'name' => $taskCode],
                    'steps' => [], 'meta' => [], 'params' => [], 'node_params' => [], 'loop_index' => 1];
            foreach ($repo->listTaskParams($taskCode) as $p) {
                $ctx['params'][(string) $p['name']] = ($p['type'] ?? '') === 'secret' ? '***' : $p['value'];
            }
            $runner = new \App\Etl\PipelineRunner($repo, \App\Etl\ConnectorFactory::map());
            json_out($runner->previewDataSync($cfg, $ctx,
                (int) ($body['limit'] ?? 5), max(1, (int) ($body['loop_index'] ?? 1))));
        } elseif ($sub === 'sql/preview') {
            // 2026-11-24：SQL 脚本节点只读试运行。按 connection 定位数据源，仅 SELECT/WITH，参数绑定，不写库。
            $code = trim((string) ($body['connection'] ?? ''));
            $sql = (string) ($body['sql'] ?? '');
            if ($code === '' || trim($sql) === '') { json_out(['ok' => false, 'error' => '数据连接与 SQL 均不能为空']); }
            $ds = $repo->getDataSourceByCode($code);
            if (!$ds) { json_out(['ok' => false, 'error' => '数据连接不存在: ' . $code]); }
            $taskCode = (string) ($body['task_code'] ?? '');
            $ctx = ['task' => $repo->getTask($taskCode) ?: ['code' => $taskCode, 'name' => $taskCode],
                    'steps' => [], 'meta' => [], 'params' => [], 'node_params' => [], 'loop_index' => 1];
            foreach ($repo->listTaskParams($taskCode) as $p) {
                $ctx['params'][(string) $p['name']] = ($p['type'] ?? '') === 'secret' ? '***' : $p['value'];
            }
            foreach (is_array($body['params'] ?? null) ? $body['params'] : [] as $k => $v) {
                $ctx['params'][(string) $k] = $v;
            }
            try {
                $r = \App\Etl\SqlScriptExecutor::preview($ds, $code, $sql, $ctx, max(1, min(200, (int) ($body['limit'] ?? 50))));
                json_out(['ok' => true] + $r);
            } catch (\Throwable $e) {
                json_out(['ok' => false, 'error' => $e->getMessage()]);
            }
        } elseif ($sub === 'transform/preview') {
            // 2026-11-24：数据转换只读预览（来源取数 + 算子链 + 分发），不执行输出
            $cfg = is_array($body['config'] ?? null) ? $body['config'] : [];
            $taskCode = (string) ($body['task_code'] ?? '');
            $ctx = ['task' => $repo->getTask($taskCode) ?: ['code' => $taskCode, 'name' => $taskCode],
                    'steps' => [], 'meta' => [], 'params' => [], 'node_params' => [], 'loop_index' => 1];
            foreach ($repo->listTaskParams($taskCode) as $p) {
                $ctx['params'][(string) $p['name']] = ($p['type'] ?? '') === 'secret' ? '***' : $p['value'];
            }
            $runner = new \App\Etl\PipelineRunner($repo, \App\Etl\ConnectorFactory::map());
            json_out($runner->previewDataTransform($cfg, $ctx, (int) ($body['limit'] ?? 5)));
        } elseif ($sub === 'transform/catalog') {
            json_out(['ok' => true, 'operators' => \App\Etl\DataTransformEngine::catalog()]);
        } elseif ($sub === 'transform/wsdl/import') {
            // WebService 配置导入：URL 或粘贴 WSDL 文本，解析操作并生成 SOAP1.1 骨架（参数用 ? 占位）
            $wsdl = (string) ($body['wsdlContent'] ?? '');
            $url = (string) ($body['wsdlUrl'] ?? '');
            if ($wsdl === '' && $url !== '') {
                $client = new \App\Core\HttpClient\Client();
                $wsdl = $client->get($url, ['timeout' => 30])->getBody()->getContents();
            }
            if ($wsdl === '') { json_out(['ok' => false, 'error' => '请提供 WSDL URL 或 WSDL 文本']); }
            if (strlen($wsdl) > 2097152) { json_out(['ok' => false, 'error' => 'WSDL 超过 2MB 上限']); }
            $doc = @simplexml_load_string($wsdl, 'SimpleXMLElement', LIBXML_NONET);
            if ($doc === false) { json_out(['ok' => false, 'error' => 'WSDL 解析失败']); }
            $ops = [];
            foreach ($doc->xpath('//*[local-name()="operation"]') ?: [] as $node) {
                $name = (string) $node['name'];
                if ($name === '') { continue; }
                $soapAction = '';
                foreach ($node->xpath('./*[local-name()="operation"]') ?: [] as $b) {
                    $soapAction = (string) $b['soapAction'];
                }
                $ops[] = ['name' => $name, 'soapAction' => $soapAction];
            }
            $endpoint = '';
            foreach ($doc->xpath('//*[local-name()="address"]') ?: [] as $addr) { $endpoint = (string) $addr['location']; break; }
            $first = $ops[0]['name'] ?? 'Operation';
            $envelope = '<?xml version="1.0" encoding="utf-8"?>'
                . '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
                . '<soap:Body><' . $first . ' xmlns="urn:service"><param>?</param></' . $first . '></soap:Body></soap:Envelope>';
            json_out(['ok' => true, 'operations' => $ops, 'endpoint' => $endpoint,
                      'contentType' => 'text/xml; charset=utf-8', 'bodyTemplate' => $envelope,
                      'note' => '仅支持文本/数字/日期参数；把 ? 替换为实际值或 ${参数}。']);
        } elseif ($sub === 'source/test') {
            $code = (string) ($body['code'] ?? '');
            $src = $repo->getSource($code);
            if (!$src) { json_out(['ok' => false, 'error' => '数据源不存在']); }
            $map = \App\Etl\ConnectorFactory::map();
            $driver = (string) ($src['driver'] ?? '');
            if (!isset($map[$driver])) { json_out(['ok' => false, 'error' => '未知驱动: ' . $driver]); }
            $cfg = $repo->sourceConfig($code);   // config_json + 旧字段兼容，凭据引用不回显
            $res = $map[$driver]->test($cfg);
            $ok = !empty($res['ok']);
            $repo->markSourceTest($code, $ok, $ok ? '管理台测试通过' : (string) ($res['error'] ?? '测试失败'));
            json_out(['ok' => $ok, 'data' => $res,
                      'error' => $ok ? null : (string) ($res['error'] ?? '测试失败')]);
        } elseif ($sub === 'task/param/save') {
            $code = (string) ($body['code'] ?? '');
            $name = (string) ($body['name'] ?? '');
            $type = (string) ($body['type'] ?? 'string');
            $value = (string) ($body['value'] ?? '');
            if ($type === 'secret' && !preg_match('/^[A-Za-z0-9_.:-]{1,128}$/', $value)) {
                json_out(['ok' => false, 'error' => 'secret 型参数只能填 secrets.ini 键名，禁止明文']);
            }
            try {
                $id = $repo->saveTaskParam($code, $name, $value, $type, (string) ($body['description'] ?? ''));
                json_out(['ok' => true, 'data' => ['id' => $id]]);
            } catch (\Throwable $e) {
                json_out(['ok' => false, 'error' => $e->getMessage()]);
            }
        } elseif ($sub === 'task/param/delete') {
            $ok = $repo->deleteTaskParam((int) ($body['id'] ?? 0));
            json_out(['ok' => $ok]);
        } elseif ($sub === 'task/save') {
            $task = is_array($body['task'] ?? null) ? $body['task'] : $body;
            $steps = is_array($body['steps'] ?? null) ? $body['steps'] : [];
            // 结构校验：seq/type/config 必要；引用数据源存在
            foreach ($steps as $i => $st) {
                if (!isset($st['seq'], $st['type']) || !is_array($st['config'] ?? null)) {
                    json_out(['ok' => false, 'error' => '步骤 #' . $i . ' 结构非法（需 seq/type/config）']);
                }
            }
            $sid = (int) ($task['source_id'] ?? 0);
            if ($sid > 0) {
                $srcRow = null;
                foreach ($repo->listSources() as $s0) {
                    if ((int) $s0['id'] === $sid) { $srcRow = $s0; break; }
                }
                if (!$srcRow) { json_out(['ok' => false, 'error' => 'source_id 指向的数据源不存在']); }
            }
            $id = $repo->saveTask($task, $steps);
            json_out(['ok' => true, 'data' => ['id' => $id]]);
        } elseif ($sub === 'task/delete') {
            [$ok, $err] = $repo->deleteTask((string) ($body['code'] ?? ''));
            json_out(['ok' => $ok, 'error' => $err]);
        } elseif ($sub === 'task/toggle') {
            $ok = $repo->setTaskStatus((string) ($body['code'] ?? ''), (string) ($body['status'] ?? ''));
            json_out(['ok' => $ok, 'error' => $ok ? null : '状态非法或任务不存在']);
        } elseif ($sub === 'task/run') {
            $code = (string) ($body['code'] ?? '');
            $runId = 'console_' . date('YmdHis') . '_' . substr(md5($code . microtime(true)), 0, 6);
            $runner = new \App\Etl\PipelineRunner($repo, \App\Etl\ConnectorFactory::map());
            $res = $runner->run($code, ['run_id' => $runId]);
            json_out(['ok' => (bool) ($res['ok'] ?? false), 'data' => $res]);
        } elseif ($sub === 'instance/start') {
            $code = (string) ($body['code'] ?? '');
            $trigger = (string) ($body['trigger_type'] ?? 'manual');
            $sched = new \App\Scheduler\Scheduler($repo,
                new \App\Etl\PipelineRunner($repo, \App\Etl\ConnectorFactory::map()));
            $res = $sched->startNow($code, $trigger);
            json_out(['ok' => (bool) ($res['ok'] ?? false), 'data' => $res,
                      'error' => $res['error'] ?? null]);
        } elseif ($sub === 'instance/kill') {
            $iid = (string) ($body['instance_id'] ?? '');
            $sched = new \App\Scheduler\Scheduler($repo,
                new \App\Etl\PipelineRunner($repo, \App\Etl\ConnectorFactory::map()));
            $res = $sched->kill($iid);
            json_out(['ok' => (bool) ($res['ok'] ?? false), 'data' => $res,
                      'error' => $res['error'] ?? null]);
        } elseif ($sub === 'task/schedule') {
            $code = (string) ($body['code'] ?? '');
            $enabled = !empty($body['enabled']) ? 1 : 0;
            $cron = trim((string) ($body['cron'] ?? ''));
            if ($enabled && $cron !== '' && !\App\Scheduler\CronParser::isValid($cron)) {
                json_out(['ok' => false, 'error' => 'cron 表达式非法']);
            }
            $repo->setTaskSchedule($code, $enabled, $cron,
                (int) ($body['max_attempts'] ?? 1), (int) ($body['timeout_sec'] ?? 300));
            json_out(['ok' => true, 'error' => null]);
        } elseif ($sub === 'dq/save') {
            $id = $repo->saveRule($body);
            json_out(['ok' => true, 'data' => ['id' => $id]]);
        } elseif ($sub === 'dq/delete') {
            $ok = $repo->deleteRule((int) ($body['id'] ?? 0));
            json_out(['ok' => $ok, 'error' => $ok ? null : '规则不存在']);
        } elseif ($sub === 'dq/issue/close') {
            // 质量闭环 C1：问题状态流转（open/closed/resolved/ignored）
            $ok = $repo->closeIssue((int) ($body['id'] ?? 0), (string) ($body['status'] ?? 'closed'));
            json_out(['ok' => $ok, 'error' => $ok ? null : '问题不存在或状态非法']);
        } elseif ($sub === 'dq/issues/reset') {
            $code = (string) ($body['task_code'] ?? '');
            $t = $repo->getTask($code);
            if (!$t) { json_out(['ok' => false, 'error' => '任务不存在']); }
            $n = $repo->resetIssues((int) $t['id']);
            json_out(['ok' => true, 'data' => ['reset' => $n]]);
        } elseif ($sub === 'lineage/publish') {
            // C3 发布血缘落库（重置 + 重写，幂等）
            $code = (string) ($body['code'] ?? '');
            if ($code === '') { json_out(['ok' => false, 'error' => 'code 必填']); }
            $lp = new \App\Etl\LineageParser($repo);
            json_out($lp->publish($code, (string) ($body['run_id'] ?? '')));
        } elseif ($sub === 'task/draft/save') {
            // B6：草稿隔离，生产表零变化
            $code = (string) ($body['code'] ?? '');
            if ($code === '') { json_out(['ok' => false, 'error' => 'code 必填']); }
            $steps = is_array($body['steps'] ?? null) ? $body['steps'] : [];
            // 兼容两种载荷：{task:{...},steps:[...]}（画布）与平铺 {...}（旧调用）
            $task = is_array($body['task'] ?? null) ? $body['task'] : $body;
            $id = $repo->saveDraft($code, $task, $steps);
            json_out(['ok' => true, 'data' => ['id' => $id]]);
        } elseif ($sub === 'task/rollback') {
            $code = (string) ($body['code'] ?? '');
            if ($code === '') { json_out(['ok' => false, 'error' => 'code 必填']); }
            json_out($repo->rollbackTo($code, (int) ($body['version'] ?? 0), $me['username'] ?? 'system'));
        } elseif ($sub === 'task/publish') {
            $code = (string) ($body['code'] ?? '');
            if ($code === '') { json_out(['ok' => false, 'error' => 'code 必填']); }
            // F2-1：调用任务联发校验，未发布子任务默认阻断（force=1 显式放行）
            $deps = $repo->publishDeps($code);
            $unpublished = array_values(array_filter($deps['children'] ?? [], fn($c) => empty($c['published'])));
            $cycles = $deps['cycles'] ?? [];
            if ($cycles && empty($body['force'])) {
                json_out(['ok' => false, 'error' => '调用任务存在环: ' . implode('→', $cycles[0]),
                          'data' => ['dep_check' => $deps]]);
            }
            if ($unpublished && empty($body['force'])) {
                json_out(['ok' => false,
                          'error' => '存在未发布的调用任务: ' . implode(',', array_column($unpublished, 'code')),
                          'data' => ['dep_check' => $deps]]);
            }
            $also = is_array($body['also_publish'] ?? null) ? $body['also_publish'] : [];
            foreach ($also as $childCode) {
                $child = (string) $childCode;
                if ($child === '') { continue; }
                $r = $repo->publishDraft($child, $me['username'] ?? 'system', '父任务联发');
                if (empty($r['ok'])) {
                    json_out(['ok' => false, 'error' => '联发失败 ' . $child . ': ' . ($r['error'] ?? ''),
                              'data' => ['dep_check' => $deps]]);
                }
            }
            $result = $repo->publishDraft($code, $me['username'] ?? 'system', (string) ($body['note'] ?? ''));
            if (!empty($result['ok'])) { $result['dep_check'] = $deps; }
            json_out($result);
        } elseif ($sub === 'task/backfill') {
            $code = (string) ($body['code'] ?? '');
            require_once __DIR__ . '/../app/Etl/ConnectorFactory.php';
            $connectors = \App\Etl\ConnectorFactory::map();
            $scheduler = new \App\Scheduler\Scheduler($repo, new \App\Etl\PipelineRunner($repo, $connectors));
            json_out($scheduler->backfill($code, (string) ($body['start'] ?? ''), (string) ($body['end'] ?? '')));
        } elseif ($sub === 'instance/retry') {
            json_out($scheduler->retryInstance((string) ($body['instance_id'] ?? '')));
        } elseif ($sub === 'concurrency/set') {
            $n = max(1, min(100, (int) ($body['max_parallel'] ?? 4)));
            $ok = \Database::pdo()->prepare("UPDATE etl_concurrency SET max_parallel=? WHERE scope='global'")->execute([$n]);
            json_out(['ok' => (bool) $ok, 'data' => ['max_parallel' => $n]]);
        } elseif ($sub === 'catalog/refresh') {
            json_out(['ok' => true, 'data' => ['columns' => $repo->captureCatalog()]]);
        } elseif ($sub === 'clean/save') {
            json_out(['ok' => true, 'data' => ['id' => $repo->saveCleanRule($body)]]);
        } elseif ($sub === 'clean/delete') {
            $ok = $repo->deleteCleanRule((int) ($body['id'] ?? 0));
            json_out(['ok' => $ok]);
        } elseif ($sub === 'task/soft-delete') {
            json_out($repo->softDeleteTask((string) ($body['code'] ?? ''), $me['username'] ?? 'system'));
        } elseif ($sub === 'recycle/restore') {
            json_out($repo->restoreRecycle((int) ($body['id'] ?? 0)));
        } elseif ($sub === 'ops/ddl/detect') {
            json_out(['ok' => true, 'data' => (new \App\Services\OpsMetricsService())->captureDdl(true)]);
        } elseif ($sub === 'features/save') {
            $code = (string) ($body['code'] ?? '');
            if (!preg_match('/^[A-Za-z0-9_.:-]{1,60}$/', $code)) { json_out(['ok' => false, 'error' => '功能点 code 非法']); }
            $ok = \Database::pdo()->prepare("INSERT INTO feature_point(code,name,module,enabled) VALUES(?,?,?,?)
                    ON CONFLICT (code) DO UPDATE SET name=EXCLUDED.name,module=EXCLUDED.module,enabled=EXCLUDED.enabled")
                ->execute([$code, (string) ($body['name'] ?? ''), (string) ($body['module'] ?? ''), (int) ($body['enabled'] ?? 1)]);
            json_out(['ok' => (bool) $ok]);
        } elseif ($sub === 'conn/perm/save') {
            $ok = \Database::pdo()->prepare("INSERT INTO data_conn_perm(conn_code,user_id,level) VALUES(?,?,?)
                    ON CONFLICT (conn_code,user_id) DO UPDATE SET level=EXCLUDED.level")
                ->execute([(string) ($body['conn_code'] ?? ''), (string) ($body['user_id'] ?? ''), (string) ($body['level'] ?? 'use')]);
            json_out(['ok' => (bool) $ok]);
        } elseif ($sub === 'subadmin/save') {
            $ok = \Database::pdo()->prepare("INSERT INTO sub_admin(user_id,scope) VALUES(?,?)
                    ON CONFLICT (user_id) DO UPDATE SET scope=EXCLUDED.scope")
                ->execute([(string) ($body['user_id'] ?? ''), (string) ($body['scope'] ?? '')]);
            json_out(['ok' => (bool) $ok]);
        } elseif ($sub === 'slo/save') {
            $ok = \Database::pdo()->prepare('INSERT INTO slo_config(scope,code,target_pct,window_days,enabled) VALUES(?,?,?,?,?)')
                ->execute([(string) ($body['scope'] ?? 'task'), (string) ($body['code'] ?? ''),
                           (float) ($body['target_pct'] ?? 90), (int) ($body['window_days'] ?? 7), (int) ($body['enabled'] ?? 1)]);
            json_out(['ok' => (bool) $ok]);
        } elseif ($sub === 'bundle/import') {
            $dry = ($body['dry_run'] ?? true) !== false;
            json_out((new \App\Services\ConfigBundleService())->import($body['bundle'] ?? [], $dry, (string) ($body['prefix'] ?? '')));
        } else {
            json_out(['ok' => false, 'error' => '未知动作']);
        }
    } catch (\Throwable $e) {
        json_out(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}
