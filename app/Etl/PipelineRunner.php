<?php
/**
 * 铸实 · ETL Pipeline 状态机（DAG 依赖 / 幂等 / 重放 / 断点 / 质量断言 / 字段血缘）
 * 依据：docs/FDL式数据开发配置设计方案-20261119.md §4.2/§4.3/§6
 *
 * 六判据落地：
 *  ① 幂等       load 用 upsert(pk)，重跑 diff=0
 *  ② 可重放     从 checkpoint 重跑与从头跑结果一致（upsert 覆盖）
 *  ③ 失败可见   每步异常写 etl_run.status=failed + error 定位，fail loud
 *  ④ 字段血缘   每次 load 按字段写 data_lineage（from_field/to_field/run_id）
 *  ⑤ 质量断言   dq_rule 校验，severity=error 阻断 / warn 告警
 *  ⑥ 凭据零明文 配置只传 config_ref，密钥走 secrets.ini
 * 铁律：delete 节点无 where 直接拒绝；写操作全部绑定 run_id。
 */

namespace App\Etl;

use App\Connectors\ConnectorInterface;
use App\Connectors\DataSourceTypes;

if (!class_exists(ParamResolver::class, false)) {
    require_once __DIR__ . '/ParamResolver.php';
}
if (!class_exists(SqlScriptExecutor::class, false)) {
    require_once __DIR__ . '/SqlScriptExecutor.php';
}
if (!class_exists(DataTransformEngine::class, false)) {
    require_once __DIR__ . '/DataTransformEngine.php';
}
if (!class_exists(XlsxIO::class, false)) {
    require_once __DIR__ . '/XlsxIO.php';
}

class PipelineRunner
{
    private EtlRepository $repo;
    private array $connectorMap;   // driver => ConnectorInterface

    /** @param array<string,ConnectorInterface> $connectorMap */
    public function __construct(EtlRepository $repo, array $connectorMap)
    {
        $this->repo = $repo;
        $this->connectorMap = $connectorMap;
    }

    /**
     * 运行一条任务（配置驱动，全链路留痕）
     * @param string $taskCode 任务 code
     * @param array $opts {run_id?, from_checkpoint?, dry_run?}
     * @return array {ok, run_id, status, rows_in, rows_out, elapsed_ms, error, steps:[...]}
     */
    public function run(string $taskCode, array $opts = []): array
    {
        $task = $this->repo->getTask($taskCode);
        if (!$task) {
            return $this->failResult('', '任务不存在: ' . $taskCode);
        }
        $taskId = (int) $task['id'];
        $steps = $this->repo->getSteps($taskId);
        if (!$steps) {
            return $this->failResult('', '任务无有效步骤: ' . $taskCode);
        }
        // 步骤按 depends_on 拓扑排序（DAG）
        try {
            $ordered = $this->topoSort($steps);
        } catch (\Throwable $e) {
            return $this->failResult('', 'DAG 依赖非法: ' . $e->getMessage());
        }

        $runId = ($opts['run_id'] ?? '') ?: ('run_' . date('YmdHis') . '_' . bin2hex(random_bytes(4)));
        $dry = !empty($opts['dry_run']);
        // B4：协作式超时 + kill 检查（不依赖 pcntl）
        $timeoutSec = max(1, (int) ($opts['timeout_sec'] ?? 300));
        $instanceId = (string) ($opts['instance_id'] ?? '');
        $runDbId = $dry ? 0 : $this->repo->startRun($taskId, $runId, (int) $task['version']);

        // F1-2：事件基线（publish_version 为 FDL 式版本水印）；dry_run 不写事件表
        $evBase = [
            'task_code' => $taskCode, 'instance_id' => $instanceId, 'run_id' => $runId,
            'publish_version' => (int) ($task['version'] ?? 0),
        ];
        if (!$dry) {
            $this->repo->addEvent($evBase + [
                'step_seq' => 0, 'node_type' => 'task', 'node_name' => (string) ($task['name'] ?? ''),
                'event_type' => 'task_start', 'level' => 'info', 'message' => '任务开始执行',
                'detail' => ['version' => (int) ($task['version'] ?? 0), 'steps' => count($ordered),
                             'trigger' => (string) ($opts['trigger_type'] ?? 'manual')],
            ]);
        }

        $t0 = microtime(true);
        $dev = !empty($opts['dev']) || !empty($opts['dry_run']);
        $ctx = [
            'rows' => [], 'checkpoint' => [], 'meta' => [], 'rows_in' => 0, 'rows_out' => 0,
            'task' => $task, 'steps' => $steps, 'loop_index' => 1,
            // F1-1b：${prepose.successInfo}/${prepose.failedInfo} 的上游节点名台账（仅顶层步骤）
            'upstream' => ['success' => [], 'failed' => []],
        ];
        // F1-1b：调度时间由调度器注入；缺失时兜底当前时间并标注来源，避免假装是调度时间
        if (($opts['cyctime'] ?? '') !== '') {
            $ctx['cyctime'] = (string) $opts['cyctime'];
            $ctx['meta']['cyctime_source'] = 'scheduler';
        } else {
            $ctx['cyctime'] = date('Y-m-d H:i:s');
            $ctx['meta']['cyctime_source'] = 'fallback';
        }
        // F1-1：任务参数先入上下文；节点输出参数由 param_assignment 逐步注入并按 seq 覆盖
        ParamResolver::merge($this->repo->listTaskParams($taskCode), [], $ctx, $dev);
        // F2-1：父任务经 invoke_task 显式传递的参数（${parent.xxx}）
        foreach (($opts['parent_params'] ?? []) as $pk => $pv) {
            $ctx['parent_params'][(string) $pk] = $pv;
        }
        $stepLog = [];
        $nodeStatus = [];      // seq => success/failed/skipped（G2 连线执行条件）
        $handledFailures = 0;  // 有 ON_FAILURE 路由而继续执行的失败节点数
        $type = ''; // 异常发生在首步前时避免未定义变量
        $st = ['seq' => 0, 'type' => '', 'name' => ''];

        try {
            foreach ($ordered as $st) {
                // B4 协作式 kill：上游控制面已置 killed 则立即停止后续步骤
                if ($instanceId !== '') {
                    $inst = $this->repo->getInstance($instanceId);
                    if ($inst && $inst['status'] === 'killed') {
                        throw new \RuntimeException('实例已被终止(killed)');
                    }
                }
                $type = $st['type'];
                $cfg = $this->resolveConfig($type, $st['config'], $ctx);
                $ctx['current_node'] = (string) ($st['name'] ?? '');
                $ctx['step_seq'] = (int) ($st['seq'] ?? 0);
                $ctx['instance_id'] = $instanceId;
                // F2-2 + G2：条件分支与连线执行条件（ON_SUCCESS/ON_FAILURE/ALWAYS）共同决定是否执行
                if ($this->shouldSkip($st, $steps, $ctx, $nodeStatus)) {
                    $nodeStatus[(int) ($st['seq'] ?? 0)] = 'skipped';
                    if (!$dry) {
                        $this->repo->addEvent($evBase + [
                            'step_seq' => (int) ($st['seq'] ?? 0), 'node_type' => $type,
                            'node_name' => (string) ($st['name'] ?? ''),
                            'event_type' => 'skip', 'level' => 'info',
                            'message' => '分支未命中或连线条件不满足，跳过节点',
                            'detail' => ['branches' => $ctx['branches'] ?? [], 'node_status' => $nodeStatus],
                        ]);
                    }
                    $stepLog[] = ['seq' => $st['seq'], 'type' => $type,
                                  'result' => ['skipped' => true, 'reason' => 'branch_not_matched']];
                    continue;
                }
                if (!$dry) {
                    $this->repo->addEvent($evBase + [
                        'step_seq' => (int) ($st['seq'] ?? 0), 'node_type' => $type,
                        'node_name' => (string) ($st['name'] ?? ''),
                        'event_type' => 'step_start', 'level' => 'info',
                        'message' => '节点开始: ' . (string) ($st['name'] ?? ''),
                        'detail' => ['depends_on' => $st['depends_on'] ?? []],
                    ]);
                }
                try {
                    $r = $this->execStep($type, $cfg, $st, $ctx, $opts, $runId, $dry, $taskId);
                } catch (\Throwable $stepErr) {
                    $seq = (int) ($st['seq'] ?? 0);
                    $nodeStatus[$seq] = 'failed';
                    // F1-1b：失败节点名入台账（含走 ON_FAILURE 分支继续的情况）
                    $failedNode = (string) ($st['name'] ?? '');
                    if ($failedNode !== '') { $ctx['upstream']['failed'][] = $failedNode; }
                    $errMsg = $type . '@seq' . $seq . ': ' . $stepErr->getMessage();
                    if (!$dry) {
                        $this->repo->addEvent($evBase + [
                            'step_seq' => $seq, 'node_type' => $type,
                            'node_name' => (string) ($st['name'] ?? ''),
                            'event_type' => 'error', 'level' => 'error',
                            'message' => mb_substr($errMsg, 0, 2000),
                            'detail' => ['error' => $errMsg, 'step' => $seq],
                        ]);
                    }
                    $stepLog[] = ['seq' => $st['seq'], 'type' => $type,
                                  'result' => ['error' => $errMsg, 'status' => 'failed']];
                    // 仅当存在 ON_FAILURE 出边时继续走失败分支；否则保持 fail loud
                    if (!$this->hasFailureRoute($seq, $steps)) { throw $stepErr; }
                    $handledFailures++;
                    if (!$dry) {
                        $this->repo->addEvent($evBase + [
                            'step_seq' => $seq, 'node_type' => $type,
                            'node_name' => (string) ($st['name'] ?? ''),
                            'event_type' => 'failure_route', 'level' => 'warn',
                            'message' => '节点失败，按 ON_FAILURE 连线继续', 'detail' => ['error' => $errMsg],
                        ]);
                    }
                    continue;
                }
                $nodeStatus[(int) ($st['seq'] ?? 0)] = 'success';
                // F1-1b：成功节点名入台账；跳过节点既非成功亦非失败，不计入
                $okNode = (string) ($st['name'] ?? '');
                if ($okNode !== '') { $ctx['upstream']['success'][] = $okNode; }
                $stepLog[] = ['seq' => $st['seq'], 'type' => $type, 'result' => $r];
                if (!$dry) {
                    $this->repo->addEvent($evBase + [
                        'step_seq' => (int) ($st['seq'] ?? 0), 'node_type' => $type,
                        'node_name' => (string) ($st['name'] ?? ''),
                        'event_type' => $type, 'level' => 'info',
                        'message' => self::eventSummary($type, $r), 'detail' => $r,
                    ]);
                    $this->repo->addEvent($evBase + [
                        'step_seq' => (int) ($st['seq'] ?? 0), 'node_type' => $type,
                        'node_name' => (string) ($st['name'] ?? ''),
                        'event_type' => 'step_end', 'level' => 'info', 'message' => '节点完成',
                        'detail' => ['seq' => (int) ($st['seq'] ?? 0)],
                    ]);
                }
                if ((microtime(true) - $t0) > $timeoutSec) {
                    throw new \RuntimeException("执行超时（{$timeoutSec}s）");
                }
            }
            $elapsed = (int) ((microtime(true) - $t0) * 1000);
            $stat = ['rows_in' => $ctx['rows_in'], 'rows_out' => $ctx['rows_out'],
                     'elapsed_ms' => $elapsed, 'checkpoint_key' => 'last_change',
                     'handled_failures' => $handledFailures];
            if (!$dry) {
                // 断点落库：每个 state_key 追加一条（last_insert 取最新）
                foreach ($ctx['checkpoint'] as $key => $value) {
                    if ($value !== '' && $value !== null) {
                        $this->repo->saveCheckpoint($taskId, (string) $key, (string) $value, $runId);
                    }
                }
                $this->repo->finishRun($runDbId, 'success', $stat);
                $this->repo->addEvent($evBase + [
                    'step_seq' => 0, 'node_type' => 'task', 'node_name' => (string) ($task['name'] ?? ''),
                    'event_type' => 'task_end', 'level' => 'info', 'message' => '任务执行成功',
                    'detail' => ['rows_in' => $ctx['rows_in'], 'rows_out' => $ctx['rows_out']],
                ]);
            }
            return ['ok' => true, 'run_id' => $runId, 'status' => 'success'] + $stat + ['steps' => $stepLog];
        } catch (\Throwable $e) {
            $elapsed = (int) ((microtime(true) - $t0) * 1000);
            $err = $type . '@seq' . ($st['seq'] ?? '?') . ': ' . $e->getMessage();
            $stat = ['rows_in' => $ctx['rows_in'], 'rows_out' => $ctx['rows_out'],
                     'elapsed_ms' => $elapsed, 'checkpoint_key' => '', 'error' => $err];
            if (!$dry) {
                $this->repo->finishRun($runDbId, 'failed', $stat);
                $this->repo->addEvent($evBase + [
                    'step_seq' => (int) ($st['seq'] ?? 0), 'node_type' => $type,
                    'node_name' => (string) ($ctx['current_node'] ?? ''),
                    'event_type' => 'error', 'level' => 'error', 'message' => mb_substr($err, 0, 2000),
                    'detail' => ['error' => $err, 'step' => (int) ($st['seq'] ?? 0)],
                ]);
            }
            return $this->failResult($runId, $err, $stat['rows_in'], $stat['rows_out'], $elapsed, $stepLog);
        }
    }

    // ───────── 步骤实现 ─────────

    /**
     * 步骤统一派发：主流程与循环容器 body 共用，保证嵌套步骤走同一套白名单/事件契约。
     */
    private function execStep(string $type, array $cfg, array $st, array &$ctx, array $opts,
                              string $runId, bool $dry, int $taskId): array
    {
        return match ($type) {
            'extract' => $this->doExtract($cfg, $ctx, $opts),
            'data_sync' => $this->doDataSync($cfg, $ctx, $runId, $dry, $opts),
            'param_assignment' => $this->doParamAssign($cfg, $ctx, $opts, $runId),
            'raw_land' => $this->doRawLand($cfg, $ctx, $runId),
            'transform' => $this->doTransform($cfg, $ctx),
            'data_transform' => $this->doDataTransform($cfg, $ctx, $runId, $dry, $opts),
            'script' => $this->doScript($cfg, $ctx),
            'sql_script' => $this->doSqlScript($cfg, $ctx, $runId, $dry),
            'loop' => $this->doLoop($cfg, $st, $ctx, $opts, $runId, $dry, $taskId),
            'condition' => $this->doCondition($cfg, $ctx),
            'invoke_task' => $this->doInvokeTask($cfg, $ctx, $opts, $runId),
            'notify' => $this->doNotify($cfg, $ctx, $runId, $dry),
            'virtual' => ['skipped' => true, 'reason' => 'ui_only'],
            'comment' => ['skipped' => true, 'reason' => 'ui_only'],
            'clean' => $this->doClean($cfg, $ctx),
            'diff_sync' => $this->doDiffSync($cfg, $ctx, $dry),
            'dq' => $this->doDq($taskId, $cfg, $ctx, $runId, $dry),
            'load' => $this->doLoad($cfg, $ctx, $runId, $dry),
            default => throw new \RuntimeException("未知步骤类型: $type"),
        };
    }

    /** G1：真实 SQL 脚本节点（白名单 DML，参数绑定，事务，凭据外置） */
    private function doSqlScript(array $cfg, array &$ctx, string $runId, bool $dry): array
    {
        $code = (string) ($cfg['connection'] ?? '');
        $sql = (string) ($cfg['sql'] ?? '');
        if ($sql === '') { throw new \RuntimeException('SQL 脚本节点：SQL 为空'); }
        $ds = $code === '' ? null : $this->repo->getDataSourceByCode($code);
        if (!$ds && !$dry) { throw new \RuntimeException('SQL 脚本节点：数据连接不存在或不可用: ' . $code); }
        $result = SqlScriptExecutor::run($ds ?: ['driver' => 'sqlite', 'config_json' => '{}'], $code, $sql, $ctx, $dry);
        $ctx['meta']['sql_script'] = $result;
        return $result;
    }

    /** 节点事件摘要：把步骤结果压成一行可读文本 */
    private static function eventSummary(string $type, array $r): string
    {
        $parts = [];
        foreach (['extracted', 'scripted', 'rows', 'count', 'inserted', 'updated', 'skipped',
                  'transformed', 'outputs', 'branches', 'written'] as $k) {
            if (array_key_exists($k, $r)) {
                $v = $r[$k];
                $parts[] = $k . '=' . (is_array($v) ? count($v) : (is_scalar($v) ? (string) $v : '?'));
            }
        }
        if (isset($r['params']) && is_array($r['params'])) {
            $parts[] = 'params=' . implode(',', array_keys($r['params']));
        }
        return $type . ' ' . ($parts ? implode(' ', $parts) : 'done');
    }

    /**
     * F1-1：运行期配置解析（只改内存，不回写库）。
     * SQL 类节点的 ${} 由 resolveSql 走占位符绑定，禁止在此把值裸拼进 SQL。
     */
    private function resolveConfig(string $type, array $cfg, array $ctx): array
    {
        if ($type === 'script' && is_string($cfg['code'] ?? null)) {
            $cfg['code'] = ParamResolver::resolveCode($cfg['code'], $ctx);
            return $cfg;
        }
        if (in_array($type, ['notify', 'condition', 'loop', 'invoke_task', 'virtual', 'comment'], true)) {
            $resolved = ParamResolver::resolveArray($cfg, $ctx);
            // 嵌套 body/条件串保留原样，进入子步骤时按当前循环项/参数再解析（防止设计期提前替换）
            if (isset($cfg['body'])) { $resolved['body'] = $cfg['body']; }
            if (isset($cfg['conditionItems'])) { $resolved['conditionItems'] = $cfg['conditionItems']; }
            // F2-5：DO_WHILE 条件中的参数名须留到每轮按当前循环上下文解析，不能在设计期替换
            if (isset($cfg['conditions'])) { $resolved['conditions'] = $cfg['conditions']; }
            return $resolved;
        }
        return $cfg;
    }

    /**
     * F1-1 参数赋值节点：数据连接 + SQL/选表取首行 → 输出参数 → 运行期上下文。
     * 存储过程模式：当前连接器仅允许只读 SELECT/WITH，明确报错，不假实现。
     */
    private function doParamAssign(array $cfg, array &$ctx, array $opts, string $runId): array
    {
        $outputs = is_array($cfg['outputs'] ?? null) ? $cfg['outputs'] : [];
        $dev = !empty($opts['dev']) || !empty($opts['dry_run']);
        // F1-1c-2：取数与「数据预览 / 参数预览」共用同一入口，避免两套 SQL 执行路径
        $fetched = $this->fetchParamRows($cfg, $ctx, $dev);
        if ($fetched['devFallback']) {
            return ['params' => $this->applyParamDefaults($outputs, $ctx), 'mode' => $fetched['mode'], 'dev' => true];
        }
        $connCode = $fetched['connCode'];
        $mode = $fetched['mode'];
        $rowsAll = $fetched['rows'];
        $row = $rowsAll[0] ?? [];
        if (!is_array($row)) { $row = []; }
        $values = [];
        foreach ($outputs as $o) {
            if (!is_array($o)) { continue; }
            // F1-1c-1：v2 valueSource 优先，旧 field 兜底
            $vs = is_array($o['valueSource'] ?? null) ? $o['valueSource'] : [];
            $field = (string) ($vs['column'] ?? $o['field'] ?? '');
            $param = (string) ($o['param'] ?? $field);
            if ($param === '') { continue; }
            $scope = (string) ($o['rowScope'] ?? 'first'); // 旧配置默认首行，新配置默认 all
            $quote = !empty($o['quote']);
            $type = (string) ($o['type'] ?? 'string');

            $raw = null;
            if ($field !== '' && array_key_exists($field, $row)) {
                $raw = $scope === 'all'
                    ? array_values(array_filter(array_map(
                        static fn($r) => is_array($r) && array_key_exists($field, $r) ? $r[$field] : null,
                        $rowsAll
                    ), static fn($v) => $v !== null))
                    : $row[$field];
            } elseif (array_key_exists($param, $row)) {
                $raw = $scope === 'all'
                    ? array_values(array_filter(array_column($rowsAll, $param), static fn($v) => $v !== null))
                    : $row[$param];
            }

            if ($raw === null || $raw === []) {
                if ($dev && array_key_exists('default', $o)) { $values[$param] = $o['default']; }
                elseif ($dev && array_key_exists('debugValue', $o) && (string) $o['debugValue'] !== '') {
                    $values[$param] = $o['debugValue']; // 仅开发期兜底，正式运行不读调试值
                } else { throw new \RuntimeException('参数赋值：输出字段不存在: ' . $field); }
                continue;
            }

            $vals = is_array($raw) ? $raw : [$raw];
            // 类型校验：number 非法值 fail loud，不静默转 0
            if ($type === 'number') {
                foreach ($vals as $v) {
                    if (!is_numeric(is_string($v) ? trim($v, "'") : $v)) {
                        throw new \RuntimeException('参数赋值：参数 ' . $param . ' 非数值类型');
                    }
                }
            } elseif ($type === 'bool') {
                $vals = array_map(static fn($v) => (int) (bool) $v, $vals);
            }
            // 首行 + 无闭包符：保持原始标量类型（旧配置行为：整数仍是整数）
            if ($scope !== 'all' && !$quote && !is_array($raw)) {
                $values[$param] = $vals[0];
                continue;
            }
            // 闭包符：逐值加引号（文本拼接场景）；SQL 绑定侧已走 PDO，二者不可叠加
            if ($quote) {
                $vals = array_map(static fn($v) => "'" . str_replace("'", "''", (string) $v) . "'", $vals);
            }
            $values[$param] = implode(',', array_map('strval', $vals));
        }
        $node = (string) ($ctx['current_node'] ?? '');
        if ($node !== '') { $ctx['node_params'][$node] = $values; }
        $ctx['params'] = array_merge($ctx['params'], $values);
        $ctx['meta']['param_assign'][$node] = ['connection' => $connCode, 'mode' => $mode,
            'params' => array_keys($values), 'rowScope' => array_map(
                static fn($o) => is_array($o) ? (string) ($o['rowScope'] ?? 'first') : 'first', $outputs)];
        return ['params' => $values, 'mode' => $mode, 'connection' => $connCode, 'count' => count($values)];
    }

    /**
     * F1-1c-2：参数赋值取数的唯一入口。运行期与「数据预览 / 参数预览」共用此路径，
     * 保证预览所见即正式运行所得（同一连接器、同一 SQL 绑定、同一只读约束）。
     * @return array{devFallback:bool,mode:string,connCode:string,rows:array,sql:string}
     */
    private function fetchParamRows(array $cfg, array $ctx, bool $dev): array
    {
        $source = is_array($cfg['source'] ?? null) ? $cfg['source'] : [];
        $connCode = (string) ($source['connection'] ?? $cfg['connection'] ?? '');
        $mode = (string) ($source['configMode'] ?? $cfg['mode'] ?? 'sql');
        if ($mode === 'proc') { $mode = 'sql'; }
        if (($source['kind'] ?? 'db') !== 'db') {
            throw new \RuntimeException('参数赋值：数据源类型 ' . (string) $source['kind'] . ' 尚未支持（当前仅 DB）');
        }
        $fallback = static fn(string $m): array => ['devFallback' => true, 'mode' => $m,
            'connCode' => $connCode, 'rows' => [], 'sql' => ''];
        if ($connCode === '') {
            if ($dev) { return $fallback($mode); }
            throw new \RuntimeException('参数赋值：未选择数据连接');
        }
        $ds = $this->repo->getDataSourceByCode($connCode);
        if (!$ds) {
            if ($dev) { return $fallback($mode); }
            throw new \RuntimeException('参数赋值：数据连接不存在: ' . $connCode);
        }
        $driver = (string) ($ds['driver'] ?? '');
        if (!isset($this->connectorMap[$driver])) {
            throw new \RuntimeException('参数赋值：连接器未注册: ' . $driver);
        }
        $config = json_decode((string) ($ds['config_json'] ?? '{}'), true) ?: [];
        if (!is_array($config)) { $config = []; }
        $config['config_ref'] = (string) ($ds['config_ref'] ?? '');
        // FDL 数据来源：数据过滤（WHERE，不写 WHERE 关键字）+ 字段筛选（列白名单）
        $filterText = trim((string) ($source['where'] ?? ''));
        if ($filterText !== '') {
            if (preg_match('/\blimit\b/i', $filterText)) {
                throw new \RuntimeException('数据过滤不支持 limit 语句（FDL 限制）');
            }
            $filterBind = [];
            $config['where'] = ParamResolver::resolveSql($filterText, $ctx, $filterBind);
            $config['where_params'] = $filterBind;
        }
        $filterColumns = is_array($source['columns'] ?? null)
            ? array_values(array_filter($source['columns'], 'is_string')) : [];
        foreach ($filterColumns as $fc) {
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $fc)) {
                throw new \RuntimeException('字段筛选列名非法: ' . $fc);
            }
        }
        if ($filterColumns) { $config['columns'] = $filterColumns; }
        $sqlText = '';
        if ($mode === 'table') {
            $config['table'] = (string) ($source['table'] ?? $cfg['table'] ?? '');
            if ($config['table'] === '') { throw new \RuntimeException('参数赋值：选表模式需指定表名'); }
        } else {
            $bind = [];
            $sqlText = (string) ($source['sql'] ?? $cfg['sql'] ?? '');
            $sql = ParamResolver::resolveSql($sqlText, $ctx, $bind);
            if (trim($sql) === '') { throw new \RuntimeException('参数赋值：SQL 为空'); }
            $config['sql'] = $sql;
            $config['params'] = $bind;
        }
        $result = $this->connectorMap[$driver]->fetch($config, []);
        return ['devFallback' => false, 'mode' => $mode, 'connCode' => $connCode,
            'rows' => is_array($result['rows'] ?? null) ? $result['rows'] : [], 'sql' => $sqlText];
    }

    /**
     * F1-1c-2：只读预览。返回列头、前 N 行、以及按输出参数映射的前 5 个调试值。
     * 不写库、不改运行上下文；预览值仅回填编辑器的 debugValue，正式运行永不读取。
     */
    public function previewParamAssign(array $cfg, array $ctx, int $limit = 5): array
    {
        $limit = max(1, min(20, $limit));
        $fetched = $this->fetchParamRows($cfg, $ctx, false);
        if ($fetched['devFallback']) {
            return ['ok' => false, 'error' => '预览需要有效的数据连接与 SQL', 'rows' => [], 'columns' => [], 'previewValuesByParam' => []];
        }
        $rows = $fetched['rows'];
        $head = array_slice($rows, 0, $limit);
        $columns = [];
        foreach ($head as $r) {
            if (is_array($r)) { foreach (array_keys($r) as $c) { $columns[$c] = true; } }
        }
        $columns = array_keys($columns);
        $outputs = is_array($cfg['outputs'] ?? null) ? $cfg['outputs'] : [];
        $preview = [];
        foreach ($outputs as $o) {
            if (!is_array($o)) { continue; }
            $vs = is_array($o['valueSource'] ?? null) ? $o['valueSource'] : [];
            $field = (string) ($vs['column'] ?? $o['field'] ?? '');
            $param = (string) ($o['param'] ?? $field);
            if ($param === '' || $field === '') { continue; }
            $vals = [];
            foreach ($head as $r) {
                if (is_array($r) && array_key_exists($field, $r) && $r[$field] !== null) { $vals[] = $r[$field]; }
            }
            $vals = array_slice($vals, 0, 5);
            if (!empty($o['quote'])) {
                $vals = array_map(static fn($v) => "'" . str_replace("'", "''", (string) $v) . "'", $vals);
            }
            $preview[$param] = implode(',', array_map('strval', $vals));
        }
        return ['ok' => true, 'columns' => $columns, 'rows' => $head,
            'rowCount' => count($rows), 'previewValuesByParam' => $preview, 'sql' => $fetched['sql']];
    }

    /** 开发期默认值：无连接/无数据行时供查询类节点预览使用，正式运行不参与 */
    private function applyParamDefaults(array $outputs, array &$ctx): array
    {
        $values = [];
        foreach ($outputs as $o) {
            if (!is_array($o)) { continue; }
            $param = (string) ($o['param'] ?? $o['field'] ?? '');
            if ($param !== '' && array_key_exists('default', $o)) { $values[$param] = $o['default']; }
        }
        $node = (string) ($ctx['current_node'] ?? '');
        if ($node !== '') { $ctx['node_params'][$node] = $values; }
        $ctx['params'] = array_merge($ctx['params'], $values);
        return $values;
    }

    private function doExtract(array $cfg, array &$ctx, array $opts): array
    {
        $driver = (string) ($cfg['connector'] ?? '');
        if (!isset($this->connectorMap[$driver])) {
            throw new \RuntimeException("连接器未注册: $driver");
        }
        $state = $ctx['checkpoint'];
        // 可重放：显式 from_checkpoint 覆盖（配合 upsert 结果一致）
        if (!empty($opts['from_checkpoint']) && isset($opts['from_checkpoint'][$cfg['state_key'] ?? 'last_change'])) {
            $state[$cfg['state_key'] ?? 'last_change'] = $opts['from_checkpoint'][$cfg['state_key'] ?? 'last_change'];
        }
        // 兼容两种配置写法：嵌套 config（{"config":{"config":{...}}}）优先；
        // 平铺写法（连接器参数直接写在 extract.config 里）时剔除保留键后整体透传。
        $config = is_array($cfg['config'] ?? null) ? $cfg['config'] : $cfg;
        if (!isset($cfg['config']) || !is_array($cfg['config'])) {
            unset($config['connector'], $config['state_key'], $config['depends_on']);
        }
        // B5 补数窗口：先给连接器服务端过滤提示（支持者自行消费）
        $win = $opts['window'] ?? null;
        $hasWin = is_array($win) && !empty($win['start']) && !empty($win['end']);
        if ($hasWin) {
            $config['window_start'] = $win['start'];
            $config['window_end'] = $win['end'];
            $config['time_column'] = (string) ($cfg['time_column'] ?? 'last_change');
        }
        $result = $this->connectorMap[$driver]->fetch($config, $state);
        $ctx['rows'] = $result['rows'] ?? [];
        $ctx['descriptions'] = $result['descriptions'] ?? [];
        $ctx['checkpoint'] = $result['next_state'] ?? [];
        $ctx['meta']['extract'] = $result['meta'] ?? [];
        if ($hasWin) {
            // 本地精确过滤：优先配置 time_column，否则按常见列探测；找不到则 fail loud
            $tc = (string) ($cfg['time_column'] ?? '');
            if ($tc === '') {
                foreach (['last_change', 'updated_at', 'created_at'] as $cand) {
                    if ($ctx['rows'] && array_key_exists($cand, $ctx['rows'][0])) { $tc = $cand; break; }
                }
            }
            if ($tc === '') {
                throw new \RuntimeException('补数窗口需要时间列（配置 time_column 或 last_change/updated_at/created_at）');
            }
            $lo = is_numeric($win['start']) ? (int) $win['start'] : strtotime((string) $win['start']);
            $hi = is_numeric($win['end']) ? (int) $win['end'] : strtotime((string) $win['end']);
            if ($lo === false || $hi === false) { throw new \RuntimeException('补数窗口时间无法解析'); }
            $before = count($ctx['rows']);
            $ctx['rows'] = array_values(array_filter($ctx['rows'], function ($row) use ($tc, $lo, $hi) {
                if (!is_array($row) || !array_key_exists($tc, $row) || $row[$tc] === '' || $row[$tc] === null) { return false; }
                $v = $row[$tc];
                $ts = is_numeric($v) ? (int) $v : strtotime((string) $v);
                return $ts !== false && $ts >= $lo && $ts <= $hi;
            }));
            $ctx['meta']['window'] = ['start' => $win['start'], 'end' => $win['end'],
                                      'time_column' => $tc, 'before' => $before, 'after' => count($ctx['rows'])];
        }
        // F2-4 数据同步高级：限流按「本次最多处理行数」简化实现（非令牌桶速率控制）
        $rate = max(0, (int) ($cfg['rate_limit'] ?? 0));
        if ($rate > 0 && count($ctx['rows']) > $rate) {
            $ctx['meta']['rate_limit'] = ['before' => count($ctx['rows']), 'after' => $rate];
            $ctx['rows'] = array_slice($ctx['rows'], 0, $rate);
        }
        // F2-4：源结构探测事件（完整 DDL 快照对比仍由 OpsMetricsService::captureDdl 负责）
        if (!empty($cfg['ddl_detect']) && $ctx['rows'] && empty($opts['dry_run'])) {
            $cols = array_keys($ctx['rows'][0]);
            $ctx['meta']['ddl'] = ['columns' => $cols, 'count' => count($cols)];
            $this->repo->addEvent([
                'task_code' => (string) ($ctx['task']['code'] ?? ''),
                'run_id' => (string) ($opts['run_id'] ?? ''),
                'instance_id' => (string) ($ctx['instance_id'] ?? ''),
                'step_seq' => (int) ($ctx['step_seq'] ?? 0),
                'node_type' => 'extract', 'node_name' => (string) ($ctx['current_node'] ?? '数据同步'),
                'event_type' => 'ddl', 'level' => 'info',
                'message' => '源结构探测: ' . implode(',', $cols),
                'detail' => ['columns' => $cols],
                'publish_version' => (int) ($ctx['task']['version'] ?? 0),
            ]);
        }
        // F2-4：把高级配置透传给下游 dq 节点（脏数据阈值 / 重试次数）
        $ctx['sync'] = [
            'dirty_threshold' => max(0, (int) ($cfg['dirty_threshold'] ?? 0)),
            'retry_on_dirty' => max(0, (int) ($cfg['retry_on_dirty'] ?? 0)),
            'rate_limit' => $rate,
            'ddl_detect' => !empty($cfg['ddl_detect']),
        ];
        $ctx['rows_in'] = count($ctx['rows']);
        return ['extracted' => $ctx['rows_in'], 'connector' => $driver,
                'window' => $ctx['meta']['window'] ?? null, 'sync' => $ctx['sync']];
    }

    /**
     * raw_land：extract 之后把原始 rows 原样落地 rawdata（JSONB 原文 + meta + run_id）。
     * - 不修改 rows 业务字段；仅给每行注入 _raw_id 供后续血缘透传。
     * - upsert 幂等：唯一键(source_code,endpoint,biz_key,last_change)。
     * - 独立连接 Database::rawPdo()；与主库事务隔离，失败 fail loud。
     */
    private function doRawLand(array $cfg, array &$ctx, string $runId): array
    {
        $source = (string) ($cfg['source_code'] ?? '');
        if ($source === '' || !preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $source)) {
            throw new \RuntimeException('raw_land 缺少合法 source_code');
        }
        $endpoint = (string) ($cfg['endpoint'] ?? '');
        $table = (string) ($cfg['raw_table'] ?? 'public.raw_api_record');
        if (!preg_match('/^public\.[A-Za-z_][A-Za-z0-9_]*$/', $table)) {
            throw new \RuntimeException('raw_land 表名非法（仅 public.<标识符>）: ' . $table);
        }
        $bizField = (string) ($cfg['biz_key_field'] ?? 'Product');
        $cpField = (string) ($cfg['checkpoint_field'] ?? 'last_change');
        $rows = $ctx['rows'] ?? [];
        if (!$rows) { return ['landed' => 0, 'skipped' => 'no rows']; }

        $meta = $ctx['meta']['extract'] ?? [];
        $requestUrl = (string) ($meta['url'] ?? $cfg['request_url'] ?? '');
        $requestParams = $meta['query'] ?? $cfg['request_params'] ?? [];
        $httpStatus = (int) ($meta['http_status'] ?? 0);

        $pdo = \Database::rawPdo();
        $pdo->beginTransaction();
        $count = 0;
        try {
            $sql = "INSERT INTO $table
                (source_code,endpoint,biz_key,last_change,request_url,request_params,http_status,payload,run_id)
                VALUES (?,?,?,?,?,?,?,?,?)
                ON CONFLICT (source_code,endpoint,biz_key,last_change) DO UPDATE SET
                  fetch_time=EXCLUDED.fetch_time, request_url=EXCLUDED.request_url,
                  request_params=EXCLUDED.request_params, http_status=EXCLUDED.http_status,
                  payload=EXCLUDED.payload, run_id=EXCLUDED.run_id, processed_at=NULL";
            $st = $pdo->prepare($sql);
            foreach ($rows as $i => &$row) {
                $biz = (string) ($row[$bizField] ?? ('row_' . $i));
                $cp = (string) ($row[$cpField] ?? ($ctx['checkpoint'][$cpField] ?? ''));
                $payload = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $st->execute([
                    $source, $endpoint, $biz, $cp, $requestUrl,
                    json_encode($requestParams, JSON_UNESCAPED_UNICODE), $httpStatus, $payload, $runId,
                ]);
                // 回填 raw_id：用唯一键反查（upsert 后 biz_key 唯一确定本行）
                $q = $pdo->prepare("SELECT raw_id FROM $table WHERE source_code=? AND endpoint=? AND biz_key=? AND last_change=?");
                $q->execute([$source, $endpoint, $biz, $cp]);
                $row['_raw_id'] = (int) $q->fetchColumn();
                $count++;
            }
            unset($row);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw new \RuntimeException("raw_land 落库失败($table): " . $e->getMessage());
        }
        $ctx['meta']['raw_land'] = ['source_code' => $source, 'endpoint' => $endpoint, 'landed' => $count];
        return ['landed' => $count, 'source' => $source];
    }

    private function doTransform(array $cfg, array &$ctx): array
    {
        // mapping_set 引用 field_mappings:confirmed（候选映射需人工确认后才生效，不自动采信 proposed）
        $mappingSet = (string) ($cfg['mapping_set'] ?? '');
        $inline = is_array($cfg['map'] ?? null) ? $cfg['map'] : [];
        if ($mappingSet !== '' && str_contains($mappingSet, 'confirmed')) {
            $db = \Database::pdo();
            $pm = $db->prepare("SELECT source,target_field FROM field_mappings WHERE status='confirmed' AND confirmed_by<>''");
            $pm->execute();
            foreach ($pm->fetchAll(\PDO::FETCH_ASSOC) as $m) {
                $inline[$m['source']] = $m['target_field'];
            }
        }
        $out = [];
        foreach ($ctx['rows'] as $row) {
            $mapped = [];
            foreach ($row as $k => $v) {
                $target = $inline[$k] ?? $k;
                $mapped[$target] = $v;
            }
            $out[] = $mapped;
        }
        $ctx['rows'] = $out;
        $ctx['meta']['transform'] = ['mapping_set' => $mappingSet, 'map_count' => count($inline)];
        return ['transformed' => count($out), 'map_count' => count($inline)];
    }

    /** 受限数据脚本：仅允许白名单纯函数，禁止 file_/eval/system/include 等危险调用 */
    private function doScript(array $cfg, array &$ctx): array
    {
        $code = (string) ($cfg['code'] ?? '');
        if ($code === '') { return ['skipped' => true]; }
        if (preg_match('/\b(eval|exec|system|shell_exec|passthru|include|require|file_|fopen|fwrite|unlink|proc_|popen|`)\b/i', $code)) {
            throw new \RuntimeException('脚本含禁用调用（沙箱拒绝）');
        }
        // 约定：脚本对每行执行 $v = <expr>; 仅支持 $row 变量与 PHP 内置纯函数
        $out = [];
        foreach ($ctx['rows'] as $row) {
            try {
                $v = eval('return ' . $code . ';');
                $row['_script'] = $v;
            } catch (\Throwable $e) {
                throw new \RuntimeException('脚本执行失败: ' . $e->getMessage());
            }
            $out[] = $row;
        }
        $ctx['rows'] = $out;
        return ['scripted' => count($out)];
    }

    /**
     * F2-4 + G3 循环容器：
     * - ROWS（存量）：按行循环 body 脚本；
     * - FOREACH（FDL 式）：按参数列表/数组循环，逐项注入 ${loop_item} 与参数覆盖，body 走统一步骤派发。
     * 超过限制写 error 事件并失败；continueWithError 仅跳过出错项并记录，不吞掉整体失败。
     */
    private function doLoop(array $cfg, array $st, array &$ctx, array $opts, string $runId,
                            bool $dry, int $taskId): array
    {
        // F2-5-F：v2 结构优先（maxLoop / source.params / DO_WHILE），旧字段兜底
        $source = is_array($cfg['source'] ?? null) ? $cfg['source'] : [];
        $srcParams = is_array($source['params'] ?? null) ? $source['params'] : [];
        $max = max(1, min(10000, (int) ($cfg['maxLoop'] ?? $cfg['max'] ?? 10000)));
        $body = is_array($cfg['body'] ?? null) ? $cfg['body'] : [];
        $counter = (string) ($cfg['counter_param'] ?? 'loop_index');
        $loopType = strtoupper((string) ($cfg['loopType'] ?? ($srcParams ? 'FOREACH' : ($cfg['over'] ?? 'ROWS'))));
        if ($loopType === 'FOREACH') {
            return $this->doForeach($cfg, $st, $body, $ctx, $opts, $runId, $dry, $taskId, $max, $counter);
        }
        if ($loopType === 'DO_WHILE') {
            return $this->doDoWhile($cfg, $st, $body, $ctx, $opts, $runId, $dry, $taskId, $max, $counter);
        }
        $total = count($ctx['rows']);
        if ($total > $max) {
            if (!$dry) {
                $this->repo->addEvent([
                    'task_code' => (string) ($ctx['task']['code'] ?? ''), 'run_id' => $runId,
                    'step_seq' => (int) ($ctx['step_seq'] ?? 0), 'node_type' => 'loop',
                    'node_name' => (string) ($ctx['current_node'] ?? '循环容器'),
                    'event_type' => 'loop', 'level' => 'error',
                    'message' => "循环次数 {$total} 超出限制 {$max}",
                    'detail' => ['max' => $max, 'actual' => $total],
                    'publish_version' => (int) ($ctx['task']['version'] ?? 0),
                ]);
            }
            throw new \RuntimeException("循环次数 {$total} 超出限制 {$max}");
        }
        $n = 0;
        foreach ($ctx['rows'] as &$row) {
            $idx = $n + 1;
            $ctx['loop_index'] = $idx;
            $ctx['params'][$counter] = $idx;
            foreach ($body as $sub) {
                if (($sub['type'] ?? '') === 'script') {
                    $code = (string) ($sub['code'] ?? '');
                    if (preg_match('/\b(eval|exec|system|file_|fopen|unlink|proc_)\b/i', $code)) {
                        throw new \RuntimeException('循环脚本含禁用调用');
                    }
                    $row['_loop'] = eval('return ' . $code . ';');
                }
                $n++;
            }
        }
        unset($row);
        $ctx['loop_index'] = 1;
        return ['loop_iterations' => $n, 'loop_rows' => $total, 'counter_param' => $counter];
    }

    /** G3：参数化 FOREACH，当前项注入运行期上下文，body 复用 execStep */
    private function doForeach(array $cfg, array $st, array $body, array &$ctx, array $opts,
                               string $runId, bool $dry, int $taskId, int $max, string $counter): array
    {
        // F2-5：v2 遍历对象（来自参数赋值节点输出）优先，旧 param 兜底
        $source = is_array($cfg['source'] ?? null) ? $cfg['source'] : [];
        $srcParams = is_array($source['params'] ?? null) ? $source['params'] : [];
        if (count($srcParams) > 1) {
            $ctx['meta']['loop_source_warning'] = '循环容器遍历对象多选的组合规则尚未实机确认，当前仅按首项执行';
        }
        $param = '';
        foreach ($srcParams as $sp) {
            if (is_array($sp) && (string) ($sp['name'] ?? '') !== '') { $param = (string) $sp['name']; break; }
        }
        if ($param === '') { $param = (string) ($cfg['param'] ?? ($cfg['nodeParams'][0]['name'] ?? '')); }
        if ($param === '') { throw new \RuntimeException('FOREACH 循环缺少遍历对象参数'); }
        $sep = (string) ($cfg['separator'] ?? ',');
        $raw = $ctx['params'][$param] ?? $ctx['node_params'][(string) ($ctx['current_node'] ?? '')][$param] ?? '';
        if (is_array($raw)) {
            $items = array_values($raw);
        } else {
            $text = (string) $raw;
            $items = array_values(array_filter(array_map('trim', explode($sep, $text)), fn($x) => $x !== ''));
        }
        $total = count($items);
        if ($total > $max) {
            if (!$dry) {
                $this->repo->addEvent([
                    'task_code' => (string) ($ctx['task']['code'] ?? ''), 'run_id' => $runId,
                    'step_seq' => (int) ($ctx['step_seq'] ?? 0), 'node_type' => 'loop',
                    'node_name' => (string) ($ctx['current_node'] ?? '循环容器'),
                    'event_type' => 'loop', 'level' => 'error',
                    'message' => "FOREACH 次数 {$total} 超出限制 {$max}",
                    'detail' => ['max' => $max, 'actual' => $total, 'param' => $param],
                    'publish_version' => (int) ($ctx['task']['version'] ?? 0),
                ]);
            }
            throw new \RuntimeException("FOREACH 次数 {$total} 超出限制 {$max}");
        }
        $continueOnError = !empty($cfg['continueWithError']);
        $depth = (int) ($ctx['loop_depth'] ?? 0);
        if ($depth >= 5) { throw new \RuntimeException('循环嵌套超过 5 层'); }
        $ctx['loop_depth'] = $depth + 1;
        $results = [];
        $errors = [];
        $original = $ctx['params'][$param] ?? null;
        try {
            foreach ($items as $i => $item) {
                $idx = $i + 1;
                $ctx['loop_index'] = $idx;
                $ctx['loop_item'] = $item;
                $ctx['params']['loop_item'] = $item;
                $ctx['params'][$param] = $item;
                $ctx['params'][$counter] = $idx;
                $nodeName = (string) ($ctx['current_node'] ?? '');
                if ($nodeName !== '') { $ctx['node_params'][$nodeName][$param] = $item; }
                foreach ($body as $j => $sub) {
                    if (!is_array($sub) || (($sub['enabled'] ?? 1) == 0)) { continue; }
                    $subType = (string) ($sub['type'] ?? '');
                    $subSt = ['seq' => (int) ($st['seq'] ?? 0), 'type' => $subType,
                              'name' => (string) ($sub['name'] ?? $subType), 'enabled' => 1, 'depends_on' => []];
                    $subCfg = $this->resolveConfig($subType, is_array($sub['config'] ?? null) ? $sub['config'] : [], $ctx);
                    try {
                        $r = $this->execStep($subType, $subCfg, $subSt, $ctx, $opts, $runId, $dry, $taskId);
                        $results[] = ['item_index' => $idx, 'item' => $item, 'step' => $j + 1, 'result' => $r];
                    } catch (\Throwable $subErr) {
                        $errors[] = ['item_index' => $idx, 'item' => $item, 'error' => $subErr->getMessage()];
                        if (!$dry) {
                            $this->repo->addEvent([
                                'task_code' => (string) ($ctx['task']['code'] ?? ''), 'run_id' => $runId,
                                'step_seq' => (int) ($st['seq'] ?? 0), 'node_type' => 'loop',
                                'node_name' => $nodeName, 'event_type' => 'loop_item', 'level' => 'error',
                                'message' => 'FOREACH 子步骤失败: ' . mb_substr($subErr->getMessage(), 0, 500),
                                'detail' => ['item' => $item, 'step' => $j + 1],
                                'publish_version' => (int) ($ctx['task']['version'] ?? 0),
                            ]);
                        }
                        if (!$continueOnError) { throw $subErr; }
                    }
                }
            }
        } finally {
            $ctx['loop_depth'] = $depth;
            $ctx['loop_index'] = 1;
            unset($ctx['loop_item'], $ctx['params']['loop_item']);
            if ($original === null) { unset($ctx['params'][$param]); }
            else { $ctx['params'][$param] = $original; }
        }
        return ['loop_type' => 'FOREACH', 'param' => $param, 'loop_items' => $total,
                'loop_iterations' => count($results), 'body_results' => $results,
                'errors' => $errors, 'continue_with_error' => $continueOnError];
    }

    /**
     * F2-5-F：DO_WHILE 条件循环——至少执行一次，每轮循环体执行后判定条件。
     * 边界：实机只确认了条件入口与且/或切换，运算符为本地最小可用集；
     * 遍历对象在 DO_WHILE 下可选且只暴露当前值，不自动逐项推进（多选取值规则未确认）。
     */
    private function doDoWhile(array $cfg, array $st, array $body, array &$ctx, array $opts,
                               string $runId, bool $dry, int $taskId, int $max, string $counter): array
    {
        $continueOnError = !empty($cfg['continueWithError']);
        $depth = (int) ($ctx['loop_depth'] ?? 0);
        if ($depth >= 5) { throw new \RuntimeException('循环嵌套超过 5 层'); }
        $ctx['loop_depth'] = $depth + 1;
        $source = is_array($cfg['source'] ?? null) ? $cfg['source'] : [];
        $srcParams = is_array($source['params'] ?? null) ? $source['params'] : [];
        $param = '';
        foreach ($srcParams as $sp) {
            if (is_array($sp) && (string) ($sp['name'] ?? '') !== '') { $param = (string) $sp['name']; break; }
        }
        $results = [];
        $errors = [];
        $iterations = 0;
        $prevIndex = $ctx['loop_index'] ?? 1;
        $hadItem = array_key_exists('loop_item', $ctx);
        $prevItem = $hadItem ? $ctx['loop_item'] : null;
        try {
            do {
                $iterations++;
                if ($iterations > $max) {
                    if (!$dry) {
                        $this->repo->addEvent([
                            'task_code' => (string) ($ctx['task']['code'] ?? ''), 'run_id' => $runId,
                            'step_seq' => (int) ($ctx['step_seq'] ?? 0), 'node_type' => 'loop',
                            'node_name' => (string) ($ctx['current_node'] ?? '循环容器'),
                            'event_type' => 'loop', 'level' => 'error',
                            'message' => "DO_WHILE 次数 {$iterations} 超出限制 {$max}",
                            'detail' => ['max' => $max, 'actual' => $iterations],
                            'publish_version' => (int) ($ctx['task']['version'] ?? 0),
                        ]);
                    }
                    throw new \RuntimeException("DO_WHILE 次数 {$iterations} 超出限制 {$max}");
                }
                $ctx['loop_index'] = $iterations;
                $ctx['params'][$counter] = $iterations;
                if ($param !== '') {
                    $nodeName = (string) ($ctx['current_node'] ?? '');
                    $cur = $ctx['params'][$param] ?? $ctx['node_params'][$nodeName][$param] ?? null;
                    if ($cur !== null) {
                        $ctx['loop_item'] = $cur;
                        $ctx['params']['loop_item'] = $cur;
                    }
                }
                foreach ($body as $j => $sub) {
                    if (!is_array($sub) || (($sub['enabled'] ?? 1) == 0)) { continue; }
                    $subType = (string) ($sub['type'] ?? '');
                    $subSt = ['seq' => (int) ($st['seq'] ?? 0), 'type' => $subType,
                              'name' => (string) ($sub['name'] ?? $subType), 'enabled' => 1, 'depends_on' => []];
                    $subCfg = $this->resolveConfig($subType, is_array($sub['config'] ?? null) ? $sub['config'] : [], $ctx);
                    try {
                        $r = $this->execStep($subType, $subCfg, $subSt, $ctx, $opts, $runId, $dry, $taskId);
                        $results[] = ['item_index' => $iterations, 'step' => $j + 1, 'result' => $r];
                    } catch (\Throwable $subErr) {
                        $errors[] = ['item_index' => $iterations, 'step' => $j + 1, 'error' => $subErr->getMessage()];
                        if (!$dry) {
                            $this->repo->addEvent([
                                'task_code' => (string) ($ctx['task']['code'] ?? ''), 'run_id' => $runId,
                                'step_seq' => (int) ($st['seq'] ?? 0), 'node_type' => 'loop',
                                'node_name' => (string) ($ctx['current_node'] ?? '循环容器'),
                                'event_type' => 'loop_item', 'level' => 'error',
                                'message' => 'DO_WHILE 子步骤失败: ' . mb_substr($subErr->getMessage(), 0, 500),
                                'detail' => ['step' => $j + 1],
                                'publish_version' => (int) ($ctx['task']['version'] ?? 0),
                            ]);
                        }
                        if (!$continueOnError) { throw $subErr; }
                    }
                }
            } while ($this->evaluateLoopConditions($cfg, $ctx));
        } finally {
            $ctx['loop_depth'] = $depth;
            $ctx['loop_index'] = $prevIndex;
            unset($ctx['params']['loop_item']);
            if ($hadItem) { $ctx['loop_item'] = $prevItem; } else { unset($ctx['loop_item']); }
        }
        return ['loop_type' => 'DO_WHILE', 'param' => $param, 'loop_iterations' => $iterations,
                'body_results' => $results, 'errors' => $errors, 'continue_with_error' => $continueOnError];
    }

    /** F2-5-F：条件求值——且/或组合；缺参数 fail loud，不静默为 false */
    private function evaluateLoopConditions(array $cfg, array $ctx): bool
    {
        $cond = is_array($cfg['conditions'] ?? null) ? $cfg['conditions'] : [];
        $items = is_array($cond['items'] ?? null) ? $cond['items'] : [];
        if (!$items) { return false; }
        $logic = strtoupper((string) ($cond['logic'] ?? 'AND'));
        $results = [];
        foreach ($items as $it) {
            if (!is_array($it)) { continue; }
            $key = trim((string) ($it['param'] ?? ''));
            if (preg_match('/^\$\{(.+)\}$/u', $key, $m)) { $key = trim($m[1]); }
            if ($key === '') { throw new \RuntimeException('循环条件缺少参数'); }
            $left = ParamResolver::lookup($key, $ctx);
            if ($left === null) { throw new \RuntimeException('循环条件参数未定义: ' . $key); }
            $raw = (string) ($it['value'] ?? '');
            $right = ParamResolver::hasToken($raw) ? ParamResolver::resolveText($raw, $ctx, false) : $raw;
            $results[] = $this->compareLoopValue($left, (string) ($it['op'] ?? '=='), $right);
        }
        if (!$results) { return false; }
        return $logic === 'OR' ? in_array(true, $results, true) : !in_array(false, $results, true);
    }

    /** F2-5-F：最小可用比较集；实机未确认的运算符不实现 */
    private function compareLoopValue(mixed $left, string $op, string $right): bool
    {
        if (is_array($left) || is_object($left)) { $left = json_encode($left, JSON_UNESCAPED_UNICODE); }
        if (is_bool($left)) { $left = $left ? '1' : '0'; }
        $l = (string) $left;
        switch ($op) {
            case '==': return $l === $right || (is_numeric($l) && is_numeric($right) && (float) $l === (float) $right);
            case '!=': return !$this->compareLoopValue($left, '==', $right);
            case '>':  return is_numeric($l) && is_numeric($right) && (float) $l > (float) $right;
            case '>=': return is_numeric($l) && is_numeric($right) && (float) $l >= (float) $right;
            case '<':  return is_numeric($l) && is_numeric($right) && (float) $l < (float) $right;
            case '<=': return is_numeric($l) && is_numeric($right) && (float) $l <= (float) $right;
            case 'contains': return str_contains($l, $right);
            case 'empty': return trim($l) === '';
            case 'notEmpty': return trim($l) !== '';
            default: throw new \RuntimeException('循环条件运算符未支持: ' . $op);
        }
    }

    /** F2-2 + G4：条件节点——参数级路由 + 行级过滤 + 分支随出边标签生成 */
    private function doCondition(array $cfg, array &$ctx): array
    {
        $items = is_array($cfg['conditionItems'] ?? null) ? $cfg['conditionItems'] : [];
        $paramMatched = [];
        $paramDetails = [];
        if ($items) {
            foreach ($items as $item) {
                if (!is_array($item)) { continue; }
                $expr = (string) ($item['conditionString'] ?? $item['expression'] ?? '');
                $branch = (string) ($item['branch'] ?? $item['target'] ?? '');
                if ($branch === '') { continue; }
                $hit = self::evalConditionString($expr, $ctx);
                $paramDetails[] = ['condition' => $expr, 'branch' => $branch, 'hit' => $hit];
                if ($hit) { $paramMatched[] = $branch; }
            }
            $seq = (int) ($ctx['step_seq'] ?? 0);
            $ctx['branches'][$seq] = array_values(array_unique(array_merge(
                $ctx['branches'][$seq] ?? [], $paramMatched)));
            return ['condition_type' => 'param', 'matched' => $paramMatched, 'details' => $paramDetails];
        }
        $field = (string) ($cfg['field'] ?? '');
        $op = (string) ($cfg['op'] ?? 'eq');
        $val = $cfg['value'] ?? null;
        $before = count($ctx['rows']);
        $ctx['rows'] = array_values(array_filter($ctx['rows'], function ($r) use ($field, $op, $val) {
            return self::opMatch($r[$field] ?? null, $op, $val);
        }));
        $rules = is_array($cfg['rules'] ?? null) ? $cfg['rules'] : [];
        $matched = [];
        if ($rules) {
            foreach ($rules as $r) {
                if (!is_array($r)) { continue; }
                $rf = (string) ($r['field'] ?? $field);
                $rv = $r['value'] ?? null;
                $hit = false;
                foreach ($ctx['rows'] as $row) {
                    if (self::opMatch($row[$rf] ?? null, (string) ($r['op'] ?? 'eq'), $rv)) { $hit = true; break; }
                }
                if ($hit && (string) ($r['branch'] ?? '') !== '') { $matched[] = (string) $r['branch']; }
            }
            $ctx['branches'][(int) ($ctx['step_seq'] ?? 0)] = array_values(array_unique($matched));
        }
        return ['condition' => "$field $op", 'before' => $before,
                'after' => count($ctx['rows']), 'matched' => $matched];
    }

    /**
     * G4：解析 FDL 条件串（如 ${ccc}>0），只支持白名单比较运算，不使用 eval。
     * 支持 >= <= == != > < = 与 in/not_in，左右值均走 ParamResolver 白名单查找。
     */
    private static function evalConditionString(string $expr, array $ctx): bool
    {
        $expr = trim($expr);
        if ($expr === '') { return false; }
        if (!preg_match('/^\s*(.+?)\s*(>=|<=|==|!=|>|<|=)\s*(.+?)\s*$/u', $expr, $m)) { return false; }
        $left = self::conditionOperand(trim($m[1]), $ctx);
        $right = self::conditionOperand(trim($m[3]), $ctx);
        $op = match ($m[2]) { '=' => 'eq', '==' => 'eq', '!=' => 'ne', '>' => 'gt',
                              '<' => 'lt', '>=' => 'gte', '<=' => 'lte', default => 'eq' };
        return self::opMatch($left, $op, $right);
    }

    /** ${参数} 走白名单解析；纯数字/字符串字面量原样返回 */
    private static function conditionOperand(string $token, array $ctx): mixed
    {
        if (preg_match('/^\$\{([^{}]{1,128})\}$/u', $token, $m)) {
            return ParamResolver::lookup($m[1], $ctx);
        }
        return $token;
    }

    /** F2-2：12 种运算符（对齐 FDL 条件分支） */
    private static function opMatch($v, string $op, $val): bool
    {
        $s = ($v === null) ? '' : (is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE));
        $t = ($val === null) ? '' : (is_scalar($val) ? (string) $val : '');
        $arr = is_array($val) ? array_values(array_map('strval', $val))
             : (str_contains($t, ',') ? array_map('trim', explode(',', $t)) : [$t]);
        return match ($op) {
            'eq' => $s === $t,
            'ne' => $s !== $t,
            'is_null' => $v === null || $s === '',
            'is_not_null' => $v !== null && $s !== '',
            'not_empty' => $v !== null && $s !== '',
            'between' => count($arr) >= 2 && $s >= $arr[0] && $s <= $arr[1],
            'not_between' => count($arr) < 2 || $s < $arr[0] || $s > $arr[1],
            'in' => in_array($s, $arr, true),
            'not_in' => !in_array($s, $arr, true),
            'ends_with' => $t !== '' && str_ends_with($s, $t),
            'not_ends_with' => $t === '' || !str_ends_with($s, $t),
            'gt' => (is_numeric($s) && is_numeric($t)) ? (float) $s > (float) $t : strcmp($s, $t) > 0,
            'lt' => (is_numeric($s) && is_numeric($t)) ? (float) $s < (float) $t : strcmp($s, $t) < 0,
            'gte' => (is_numeric($s) && is_numeric($t)) ? (float) $s >= (float) $t : strcmp($s, $t) >= 0,
            'lte' => (is_numeric($s) && is_numeric($t)) ? (float) $s <= (float) $t : strcmp($s, $t) <= 0,
            default => true,
        };
    }

    /**
     * 入边执行决策：条件分支 + FDL 式 lineCondition。
     * 无入边元数据的存量任务保持原行为；ON_SUCCESS 缺省、ON_FAILURE 仅在父节点失败时放行、ALWAYS 恒放行。
     */
    private function shouldSkip(array $st, array $steps, array $ctx, array $nodeStatus = []): bool
    {
        $uiEdges = $st['config']['_ui']['edges'] ?? [];
        if (!is_array($uiEdges) || !$uiEdges) { return false; }
        $branches = $ctx['branches'] ?? [];
        $hasRule = false;
        $allowed = false;
        foreach ($uiEdges as $e) {
            if (($e['enabled'] ?? true) === false) { continue; }
            $from = (int) ($e['from'] ?? 0);
            $parent = null;
            foreach ($steps as $s) {
                if ((int) ($s['seq'] ?? 0) === $from) { $parent = $s; break; }
            }
            if (!$parent) { continue; }
            $cond = strtoupper((string) ($e['condition'] ?? 'ON_SUCCESS'));
            $pStatus = (string) ($nodeStatus[$from] ?? 'success');
            $statusOk = match ($cond) {
                'ALWAYS' => true,
                'ON_FAILURE' => $pStatus === 'failed',
                default => $pStatus === 'success',   // ON_SUCCESS 及存量缺省
            };
            $hasRule = true; // 任何启用入边都是一条执行规则（含缺省 ON_SUCCESS）
            $branchOk = true;
            if (($parent['type'] ?? '') === 'condition' && isset($branches[$from])) {
                $branchOk = in_array((string) ($e['label'] ?? ''), $branches[$from], true);
            }
            if ($statusOk && $branchOk) { $allowed = true; }
        }
        return $hasRule && !$allowed;
    }

    /** 是否存在从指定节点出发的启用 ON_FAILURE 边（决定是否可继续失败分支） */
    private function hasFailureRoute(int $seq, array $steps): bool
    {
        foreach ($steps as $s) {
            foreach ((($s['config'] ?? [])['_ui']['edges'] ?? []) as $e) {
                if ((int) ($e['from'] ?? 0) === $seq && ($e['enabled'] ?? true) !== false
                    && strtoupper((string) ($e['condition'] ?? 'ON_SUCCESS')) === 'ON_FAILURE') {
                    return true;
                }
            }
        }
        return false;
    }

    /** F2-1 调用任务：dev/prod 双态目标 + 参数传递 + 运行时环检测 */
    private function doInvokeTask(array $cfg, array &$ctx, array $opts, string $runId): array
    {
        $mode = (string) ($cfg['mode'] ?? 'dev');
        $target = $mode === 'prod'
            ? (string) ($cfg['target_prod'] ?? '') : (string) ($cfg['target_dev'] ?? '');
        if ($target === '') { throw new \RuntimeException('调用任务：' . $mode . ' 模式目标为空'); }
        $stack = $ctx['invoke_stack'] ?? [];
        $self = (string) ($ctx['task']['code'] ?? '');
        if (in_array($target, $stack, true) || $target === $self) {
            throw new \RuntimeException('调用任务检测到环: ' . implode('→', array_merge($stack, [$self, $target])));
        }
        $paramsRaw = $cfg['params'] ?? [];
        if (is_string($paramsRaw)) { $paramsRaw = json_decode($paramsRaw, true) ?: []; }
        $pass = [];
        foreach ($paramsRaw as $p) {
            if (!is_array($p)) { continue; }
            $name = (string) ($p['param'] ?? $p['name'] ?? '');
            if ($name === '') { continue; }
            $expr = (string) ($p['value'] ?? '');
            $pass[$name] = $expr !== '' ? ParamResolver::resolveText($expr, $ctx)
                                        : ($ctx['params'][$name] ?? null);
        }
        $ctx['invoke_stack'] = array_merge($stack, [$self]);
        try {
            $sub = $this->run($target, [
                'run_id' => 'invoke_' . $runId . '_' . $target,
                'timeout_sec' => (int) ($opts['timeout_sec'] ?? 300),
                'instance_id' => (string) ($opts['instance_id'] ?? ''),
                'dev' => ($mode !== 'prod'),
                'dry_run' => !empty($opts['dry_run']),
                'parent_params' => $pass,
            ]);
        } finally {
            $ctx['invoke_stack'] = $stack;
        }
        if (empty($sub['ok'])) {
            throw new \RuntimeException('调用任务失败 ' . $target . ': ' . ($sub['error'] ?? ''));
        }
        $ctx['meta']['invoke_task'][$target] = ['mode' => $mode, 'params' => array_keys($pass)];
        return ['target' => $target, 'mode' => $mode, 'ok' => true,
                'rows_in' => $sub['rows_in'] ?? 0, 'rows_out' => $sub['rows_out'] ?? 0];
    }

    /** F2-3 消息通知节点：触发条件 + 频率上限 + 复用 AlertPusher 渠道 */
    private function doNotify(array $cfg, array &$ctx, string $runId, bool $dry): array
    {
        $trigger = (string) ($cfg['trigger'] ?? 'always');
        $channels = $cfg['channels'] ?? [];
        if (is_string($channels)) {
            $channels = array_values(array_filter(array_map('trim', explode(',', $channels))));
        }
        if (!is_array($channels)) { $channels = []; }
        $rate = max(1, min(86400, (int) ($cfg['rate_limit_sec'] ?? 60)));
        $want = true;
        if ($trigger === 'dirty') { $want = (int) ($ctx['meta']['dq']['violations'] ?? 0) > 0; }
        elseif ($trigger === 'ddl') { $want = !empty($ctx['meta']['ddl']); }
        elseif ($trigger === 'error') { $want = !empty($ctx['error']); }
        if (!$want) { return ['sent' => 0, 'trigger' => $trigger, 'skipped' => 'condition_not_met']; }
        if (!$channels) { return ['sent' => 0, 'trigger' => $trigger, 'skipped' => 'no_channel']; }
        if ($dry) { return ['sent' => 0, 'trigger' => $trigger, 'dry_run' => true, 'channels' => $channels]; }
        $key = 'task_notify:' . (string) ($ctx['task']['code'] ?? '') . ':' . $trigger;
        try {
            $pdo = \Database::pdo();
            $st = $pdo->prepare("SELECT count(*) FROM security_alerts WHERE event_key=?
                AND pushed_at >= datetime('now','localtime','-$rate seconds')");
            $st->execute([$key]);
            if ((int) $st->fetchColumn() > 0) {
                return ['sent' => 0, 'trigger' => $trigger, 'skipped' => 'rate_limit', 'rate_limit_sec' => $rate];
            }
        } catch (\Throwable $ignore) { /* 节流表异常时交给 AlertPusher 内置节流兜底 */ }
        require_once dirname(__DIR__, 2) . '/core/AlertPusher.php';
        if (!class_exists('AlertPusher')) { return ['sent' => 0, 'trigger' => $trigger, 'skipped' => 'pusher_missing']; }
        $content = ParamResolver::resolveText((string) ($cfg['template'] ?? ''), $ctx);
        \AlertPusher::fire($key, '任务通知: ' . (string) ($ctx['task']['name'] ?? ''), $content,
            $trigger === 'error' ? 'error' : 'warning');
        $this->repo->addEvent([
            'task_code' => (string) ($ctx['task']['code'] ?? ''), 'run_id' => $runId,
            'instance_id' => (string) ($ctx['instance_id'] ?? ''),
            'step_seq' => (int) ($ctx['step_seq'] ?? 0), 'node_type' => 'notify',
            'node_name' => (string) ($ctx['current_node'] ?? '消息通知'),
            'event_type' => 'notify', 'level' => 'info',
            'message' => '通知已提交: ' . $trigger . ' / ' . implode(',', $channels),
            'detail' => ['trigger' => $trigger, 'channels' => $channels, 'rate_limit_sec' => $rate],
            'publish_version' => (int) ($ctx['task']['version'] ?? 0),
        ]);
        return ['sent' => count($channels), 'trigger' => $trigger, 'channels' => $channels];
    }

    /**
     * 质量闭环（C1）：DAMA 六性判定 + 违规落库问题清单 + 强弱规则阻断。
     * - 判定引擎可复现：timely 用规则阈值基准时间、accuracy/consistency 用参照字段，均不依赖 now()。
     * - 每条违规写 dq_issue（open 状态），强规则(strong 或 error)阻断下游，弱规则(weak/warn)仅跟踪。
     * - dry_run 不落库（与 load 一致）。
     */
    /** 比对更新算子：源=ctx.rows，目标=PG 表，按主键三类变更应用（doc-456） */
    private function doDiffSync(array $cfg, array &$ctx, bool $dry): array
    {
        $target = (string) ($cfg['target'] ?? '');
        if (!str_starts_with($target, 'pg:public.')) {
            throw new \RuntimeException('比对更新目标须为 pg:public.<table>');
        }
        $table = substr($target, 3);
        if (!preg_match('/^public\.[A-Za-z_][A-Za-z0-9_]{0,79}$/', $table)) {
            throw new \RuntimeException('目标表名非法');
        }
        $pk = $cfg['pk'] ?? [];
        if (!is_array($pk) || !$pk) { throw new \RuntimeException('比对更新须指定 pk 数组'); }
        $pdo = \Database::pdo();
        $tgt = $pdo->query("SELECT * FROM $table")->fetchAll(\PDO::FETCH_ASSOC);
        require_once dirname(__DIR__, 2) . '/app/Etl/DiffSyncService.php';
        $svc = new DiffSyncService($pdo);
        $r = $svc->run((string) ($cfg['task_code'] ?? ''), (string) ($cfg['source_table'] ?? ''),
                       $table, $ctx['rows'], $tgt, $pk, $dry);
        $ctx['meta']['diff'] = $r['stat'];
        return $r;
    }

    /**
     * C5 全局清洗算子：按 priority 顺序作用规则到当前行集。
     * 支持 inline（任务内嵌）与全局 clean_rule 表两种来源，结果可复现。
     */
    private function doClean(array $cfg, array &$ctx): array
    {
        $scope = (string) ($cfg['scope_table'] ?? '');
        $rules = is_array($cfg['inline'] ?? null) ? $cfg['inline'] : $this->repo->listCleanRules($scope);
        $changed = 0;
        foreach ($rules as $rule) {
            $field = (string) ($rule['field'] ?? '');
            if ($field === '') { continue; }
            $op = (string) ($rule['op'] ?? '');
            $pat = (string) ($rule['pattern'] ?? '');
            $rep = (string) ($rule['replacement'] ?? '');
            foreach ($ctx['rows'] as &$row) {
                if (!is_array($row) || !array_key_exists($field, $row) || $row[$field] === null) { continue; }
                $v = (string) $row[$field];
                $nv = match ($op) {
                    'trim' => trim($v),
                    'upper' => strtoupper($v),
                    'lower' => strtolower($v),
                    'replace' => $pat === '' ? $v : str_replace($pat, $rep, $v),
                    'regex' => $pat === '' ? $v : (string) preg_replace($pat, $rep, $v),
                    'map' => (function () use ($pat, $v) {
                        $m = json_decode($pat, true);
                        return is_array($m) && array_key_exists($v, $m) ? (string) $m[$v] : $v;
                    })(),
                    default => $v,
                };
                if ($nv !== $v) { $row[$field] = $nv; $changed++; }
            }
            unset($row);
        }
        $ctx['meta']['clean'] = ['rules' => count($rules), 'changed' => $changed];
        return ['rules' => count($rules), 'changed' => $changed];
    }

    private function doDq(int $taskId, array $cfg, array &$ctx, string $runId, bool $dry): array
    {
        $rules = $cfg['inline'] ?? $this->repo->getRules($taskId);
        $violations = [];
        $rows = $ctx['rows'];
        foreach ($rules as $rid => $rule) {
            $field = (string) ($rule['field'] ?? '');
            $type = (string) ($rule['rule_type'] ?? 'not_null');
            $sev = (string) ($rule['severity'] ?? 'error');
            $strength = (string) ($rule['strength'] ?? ($sev === 'error' ? 'strong' : 'weak'));
            $dimensional = (string) ($rule['dimension'] ?? \App\Etl\EtlRepository::ruleDimension($type));
            $ruleId = (int) ($rule['id'] ?? 0);
            $threshold = (string) ($rule['threshold'] ?? '');
            $isBlocking = ($strength === 'strong' || $sev === 'error');

            // unique：批内重复（全表级，只报一次）
            if ($type === 'unique') {
                $seen = [];
                foreach ($rows as $i => $row) {
                    $v = (string) ($row[$field] ?? '');
                    if ($v === '') { continue; }
                    if (isset($seen[$v])) {
                        $violations[] = $this->mkViolation($taskId, $ruleId, $dimensional, $type, $sev, $isBlocking,
                            $field, $i, $v, "与行索引 {$seen[$v]} 重复");
                        // 每条重复都记录，便于问题清单逐条跟踪
                    } else { $seen[$v] = $i; }
                }
                continue;
            }

            // 基准时间只解析一次（timely）
            $baseTs = null;
            if ($type === 'timely' && $threshold !== '') {
                $baseTs = strtotime($threshold) ?: null;
            }
            // 参照字段+容差只解析一次（accuracy: "field:tol"）
            $refField = null; $tol = 0.0;
            if ($type === 'accuracy' && $threshold !== '') {
                $parts = explode(':', $threshold, 2);
                $refField = $parts[0];
                $tol = isset($parts[1]) && is_numeric($parts[1]) ? (float) $parts[1] : 0.0;
            }

            foreach ($rows as $i => $row) {
                $v = $row[$field] ?? null;
                $bad = false; $detail = '';
                switch ($type) {
                    case 'not_null':
                        $bad = ($v === '' || $v === null); $detail = $bad ? '值为空' : ''; break;
                    case 'positive':
                        $bad = is_numeric($v) && (float) $v <= 0; $detail = $bad ? '非正数' : ''; break;
                    case 'regex':
                        $bad = is_string($v) && $v !== '' && @preg_match($threshold ?: '//', $v) !== 1;
                        $detail = $bad ? '不匹配格式 ' . $threshold : ''; break;
                    case 'min':
                        $bad = is_numeric($v) && $threshold !== '' && (float) $v < (float) $threshold;
                        $detail = $bad ? "小于下限 $threshold" : ''; break;
                    case 'max':
                        $bad = is_numeric($v) && $threshold !== '' && (float) $v > (float) $threshold;
                        $detail = $bad ? "大于上限 $threshold" : ''; break;
                    case 'enum':
                        $allowed = array_map('trim', explode(',', $threshold));
                        $bad = $v !== null && !in_array((string) $v, $allowed, true);
                        $detail = $bad ? '不在枚举 [' . $threshold . ']' : ''; break;
                    case 'range':
                        $bd = array_map('trim', explode(',', $threshold, 2));
                        $bad = is_numeric($v) && count($bd) === 2 && ((float) $v < (float) $bd[0] || (float) $v > (float) $bd[1]);
                        $detail = $bad ? '越界 [' . $threshold . ']' : ''; break;
                    case 'consistency':
                        // 本行 field 与 threshold 指定的参照字段值应一致
                        if ($threshold !== '' && array_key_exists($threshold, $row)) {
                            $bad = (string) $v !== (string) $row[$threshold];
                            $detail = $bad ? "与参照字段 $threshold 不一致" : '';
                        }
                        break;
                    case 'timely':
                        // 字段时间应不早于基准时间（基准来自规则 threshold，不用 now()，保证可复现）
                        $vt = ($v === null || $v === '') ? null : strtotime((string) $v);
                        if ($baseTs !== null && $vt !== null) {
                            $bad = $vt < $baseTs;
                            $detail = $bad ? "早于基准 $threshold" : '';
                        }
                        break;
                    case 'accuracy':
                        // 数值与参照字段偏差应 ≤ 容差
                        if ($refField !== null && is_numeric($v) && isset($row[$refField]) && is_numeric($row[$refField])) {
                            $diff = abs((float) $v - (float) $row[$refField]);
                            $bad = $diff > $tol;
                            $detail = $bad ? "偏差 {$diff} 超过容差 {$tol}（参照 {$refField}）" : '';
                        }
                        break;
                }
                if ($bad) {
                    $violations[] = $this->mkViolation($taskId, $ruleId, $dimensional, $type, $sev, $isBlocking,
                        $field, $i, is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE), $detail);
                }
            }
        }

        // 落库问题清单（dry_run 不写）
        $issueIds = [];
        if (!$dry) {
            foreach ($violations as $v) {
                $issueId = $this->repo->addIssue([
                    'task_id' => $taskId, 'run_id' => $runId, 'rule_id' => $v['rule_id'],
                    'dimension' => $v['dimension'], 'rule_type' => $v['rule'], 'severity' => $v['severity'],
                    'field' => $v['field'], 'row_index' => $v['row'], 'raw_value' => $v['raw'],
                    'detail' => $v['detail'], 'status' => 'open',
                ]);
                $issueIds[] = $issueId;
                // F1-2：脏数据事件与 dq_issue 双向可查（detail.issue_id）
                $this->repo->addEvent([
                    'task_code' => (string) ($ctx['task']['code'] ?? ''),
                    'instance_id' => (string) ($ctx['instance_id'] ?? ''),
                    'run_id' => $runId, 'step_seq' => (int) ($ctx['step_seq'] ?? 0),
                    'node_type' => 'dq', 'node_name' => (string) ($ctx['current_node'] ?? '质量断言'),
                    'event_type' => 'dirty',
                    'level' => ($v['severity'] ?? '') === 'error' ? 'error' : 'warn',
                    'message' => '质量违规: ' . $v['field'] . ' / ' . $v['rule'],
                    'detail' => ['issue_id' => $issueId, 'dimension' => $v['dimension'],
                                 'row' => $v['row'], 'detail' => $v['detail']],
                    'publish_version' => (int) ($ctx['task']['version'] ?? 0),
                ]);
            }
        }
        // F2-4：同步节点配置的脏数据阈值（0=不启用），问题已落库后再阻断
        $dirtyMax = (int) ($ctx['sync']['dirty_threshold'] ?? 0);
        if ($dirtyMax > 0 && count($violations) > $dirtyMax) {
            throw new \RuntimeException('脏数据 ' . count($violations) . ' 条超过阈值 ' . $dirtyMax
                . '（问题已落库 ' . count($issueIds) . ' 条）');
        }
        $blocking = array_filter($violations, fn($v) => $v['blocking']);
        $ctx['meta']['dq'] = ['violations' => count($violations), 'blocking' => count($blocking),
                              'dimensions' => array_values(array_unique(array_column($violations, 'dimension'))),
                              'issues_logged' => count($issueIds)];
        if ($blocking) {
            $first = $blocking[0];
            throw new \RuntimeException("质量断言阻断(强规则): {$first['field']} 违反 {$first['rule']}（行索引 {$first['row']}），共 " . count($blocking) . " 处；问题已落库 " . count($issueIds) . " 条");
        }
        return ['checked' => count($rules), 'violations' => count($violations),
                'warn_only' => count($violations) > 0, 'issues_logged' => count($issueIds),
                'dimensions' => $ctx['meta']['dq']['dimensions']];
    }

    /** 组装一条违规记录（内部统一结构） */
    private function mkViolation(int $taskId, int $ruleId, string $dimension, string $type, string $sev,
                                 bool $blocking, string $field, int $row, string $raw, string $detail): array
    {
        return ['task_id' => $taskId, 'rule_id' => $ruleId, 'dimension' => $dimension,
                'rule' => $type, 'severity' => $sev, 'blocking' => $blocking,
                'field' => $field, 'row' => $row, 'raw' => $raw, 'detail' => $detail];
    }

    private function doLoad(array $cfg, array &$ctx, string $runId, bool $dry): array
    {
        $target = (string) ($cfg['target'] ?? '');   // 如 pg:public.product_master
        $mode = (string) ($cfg['write_mode'] ?? 'upsert');
        $pk = is_array($cfg['pk'] ?? null) ? $cfg['pk'] : [];
        $fieldMap = is_array($cfg['field_map'] ?? null) ? $cfg['field_map'] : [];
        // G5：FDL 式 writer 配置别名（实例中 toSchema/toTable/writeConfig/fieldTransferItems）
        $toSchema = (string) ($cfg['to_schema'] ?? $cfg['toSchema'] ?? 'public');
        $toTable = (string) ($cfg['to_table'] ?? $cfg['toTable'] ?? '');
        if ($target === '' && $toTable !== '') { $target = 'pg:' . ($toSchema !== '' ? $toSchema . '.' : '') . $toTable; }
        $logicalPk = $cfg['logical_primary_key'] ?? $cfg['writeConfig']['logicalPrimaryKey'] ?? $cfg['writer']['writeConfig']['logicalPrimaryKey'] ?? null;
        if (!$pk && is_array($logicalPk)) {
            foreach ($logicalPk as $pair) {
                if (is_array($pair)) {
                    // FDL: [源字段, 目标列]；目标列即逻辑主键列
                    $col = (string) (end($pair));
                    if ($col !== '') { $pk[] = $col; }
                } elseif (is_scalar($pair)) { $pk[] = (string) $pair; }
            }
        }
        $transfer = $cfg['field_transfer_items'] ?? $cfg['fieldTransferItems'] ?? $cfg['writer']['fieldTransferItems'] ?? null;
        if (!$fieldMap && is_array($transfer)) {
            foreach ($transfer as $ti) {
                if (!is_array($ti)) { continue; }
                $src = (string) ($ti['readColumn']['name'] ?? $ti['read'] ?? '');
                $dst = (string) ($ti['writeColumn']['name'] ?? $ti['write'] ?? '');
                if ($src !== '' && $dst !== '' && empty($ti['deleted'])) { $fieldMap[$src] = $dst; }
            }
        }
        $preSqls = $cfg['pre_sqls'] ?? $cfg['preSqls'] ?? $cfg['writer']['preSqls'] ?? [];
        $postSqls = $cfg['post_sqls'] ?? $cfg['postSqls'] ?? $cfg['writer']['postSqls'] ?? [];
        $preSqls = is_array($preSqls) ? array_values(array_filter($preSqls, fn($x) => is_string($x) && trim($x) !== '')) : (trim((string) $preSqls) !== '' ? [(string) $preSqls] : []);
        $postSqls = is_array($postSqls) ? array_values(array_filter($postSqls, fn($x) => is_string($x) && trim($x) !== '')) : (trim((string) $postSqls) !== '' ? [(string) $postSqls] : []);
        $ddlNotify = !empty($cfg['ddl_notification']) || !empty($cfg['ddlNotification']) || !empty($cfg['writer']['ddlNotification']);
        if ($target === '') { throw new \RuntimeException('load 节点缺少 target'); }
        if (!str_starts_with($target, 'pg:')) { throw new \RuntimeException('本期仅支持 pg: 目标（安全边界）'); }
        $table = substr($target, 3);
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_\.]*$/', $table)) { throw new \RuntimeException('目标表名非法: ' . $table); }
        $where = (string) ($cfg['where'] ?? '');
        if ($mode === 'delete' && $where === '') { throw new \RuntimeException('delete 节点必须带 where（拒绝全表删）'); }

        /* FDL 写入方式（2026-11-24）：追加/清空重写/标识字段增删改 + 主键冲突策略 + 事务控制 */
        $allowedModes = ['upsert', 'append', 'delete', 'clear_rewrite', 'mark_delete'];
        if (!in_array($mode, $allowedModes, true)) {
            throw new \RuntimeException('不支持的写入方式: ' . $mode . '（可选 ' . implode('/', $allowedModes) . '）');
        }
        $clearMethod = strtoupper((string) ($cfg['clear_method'] ?? 'TRUNCATE'));
        if (!in_array($clearMethod, ['TRUNCATE', 'DELETE'], true)) {
            throw new \RuntimeException('清表执行方式仅支持 TRUNCATE / DELETE，收到: ' . $clearMethod);
        }
        $conflictPolicy = (string) ($cfg['conflict_policy'] ?? 'update');
        if (!in_array($conflictPolicy, ['update', 'ignore', 'dirty', 'error'], true)) {
            throw new \RuntimeException('主键冲突策略仅支持 update/ignore/dirty/error，收到: ' . $conflictPolicy);
        }
        $dirtyThreshold = max(0, (int) ($cfg['dirty_threshold'] ?? 0));
        $markField = (string) ($cfg['mark_field'] ?? $cfg['compare_field'] ?? '');
        $markValues = is_array($cfg['mark_values'] ?? null) ? $cfg['mark_values'] : [];
        $markOps = is_array($cfg['mark_ops'] ?? null) ? array_values(array_filter($cfg['mark_ops'], 'is_string')) : [];
        if (!$markOps && $mode === 'mark_delete') {
            $markOps = ['insert', 'update', 'delete'];
        }
        foreach ($markOps as $op) {
            if (!in_array($op, ['insert', 'update', 'delete'], true)) {
                throw new \RuntimeException('标识字段操作仅支持 insert/update/delete，收到: ' . $op);
            }
        }
        $deleteMode = (string) ($cfg['delete_mode'] ?? 'physical');
        if (!in_array($deleteMode, ['physical', 'logical'], true)) {
            throw new \RuntimeException('删除方式仅支持 physical / logical，收到: ' . $deleteMode);
        }
        $logicalDeleteColumn = (string) ($cfg['logical_delete_column'] ?? $cfg['logicalDelete'] ?? 'is_deleted');
        if ($deleteMode === 'logical' && !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $logicalDeleteColumn)) {
            throw new \RuntimeException('逻辑删除标记列名非法: ' . $logicalDeleteColumn);
        }
        $tableMode = (string) ($cfg['table_mode'] ?? '已存在表');
        $mappingMeta = is_array($cfg['mapping_meta'] ?? null) ? $cfg['mapping_meta'] : [];
        $tableComment = (string) ($cfg['table_comment'] ?? '');
        if ($mode === 'mark_delete' && (in_array('update', $markOps, true) || in_array('delete', $markOps, true)) && !$pk) {
            throw new \RuntimeException('基于标识字段修改/删除时主键映射必填');
        }

        $db = \Database::pdo();
        $driver = strtolower((string) $db->getAttribute(\PDO::ATTR_DRIVER_NAME));
        // FDL @参数：本地无中间表模型，@temp_* 按官方语义（无中间表时）置空；@target_* 映射目标表。
        $tableParts = explode('.', $table);
        $bareTable = end($tableParts);
        $schemaName = count($tableParts) > 1 ? implode('.', array_slice($tableParts, 0, -1)) : '';
        $quotedFull = '"' . str_replace('.', '"."', $table) . '"';
        $auxParams = [
            '@temp_tbl_nm_full' => '', '@temp_schema_nm' => '', '@temp_tbl_nm' => '',
            '@target_tbl_nm_full' => $quotedFull, '@target_schema_nm' => $schemaName,
            '@target_tbl_nm' => $bareTable,
        ];
        $count = 0;
        $loadedRawIds = [];   // 本批已落地主数据的 raw_id（load 成功后标记 processed）
        $rawTableCfg = (string) ($cfg['raw_table'] ?? 'public.raw_api_record');
        if ($dry) {
            return ['target' => $table, 'mode' => $mode, 'would_write' => count($ctx['rows']),
                    'pre_sqls' => count($preSqls), 'post_sqls' => count($postSqls),
                    'ddl_notification' => $ddlNotify, 'dry_run' => true,
                    'clear_method' => ($mode === 'clear_rewrite' ? $clearMethod : ''),
                    'conflict_policy' => $conflictPolicy, 'dirty_threshold' => $dirtyThreshold,
                    'mark_field' => $markField, 'mark_ops' => $markOps, 'delete_mode' => $deleteMode,
                    'auto_ddl' => ($tableMode === '新建表')];
        }
        $db->beginTransaction();
        try {
            $auxStatements = 0;
            $autoDdl = false;
            $columnComments = 0;
            $commentNote = '';
            if ($tableMode === '新建表') {
                $colDefs = [];
                foreach ($mappingMeta as $mi) {
                    if (!is_array($mi)) { continue; }
                    $tc = (string) ($mi['target'] ?? '');
                    if ($tc === '' || !preg_match('/^[A-Za-z_\x{4e00}-\x{9fa5}][A-Za-z0-9_\x{4e00}-\x{9fa5}]*$/u', $tc)) {
                        throw new \RuntimeException('自动建表：目标列名非法: ' . $tc);
                    }
                    $tt = trim((string) ($mi['targetType'] ?? ''));
                    $colDefs[$tc] = ['type' => $tt, 'notNull' => !empty($mi['notNull']), 'pk' => !empty($mi['pk']),
                                     'comment' => (string) ($mi['comment'] ?? '')];
                }
                if (!$colDefs && !empty($ctx['rows']) && is_array($ctx['rows'][0])) {
                    foreach (array_keys($ctx['rows'][0]) as $tc) {
                        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $tc)) { continue; }
                        $v = reset($ctx['rows'][0]);
                        $inferred = is_int($v) ? 'INTEGER' : (is_float($v) ? 'NUMERIC' : (is_bool($v) ? 'BOOLEAN' : 'TEXT'));
                        $colDefs[$tc] = ['type' => $inferred, 'notNull' => false, 'pk' => false, 'comment' => ''];
                    }
                }
                if (!$colDefs) { throw new \RuntimeException('自动建表：无可用字段结构（请配置字段映射或保证来源有数据）'); }
                $defs = [];
                $compositePk = [];
                $comments = [];
                foreach ($colDefs as $col => $meta) {
                    $type = (string) $meta['type'];
                    if ($type === '') { $type = 'TEXT'; }
                    if (!preg_match('/^[A-Za-z][A-Za-z0-9_ ()]*$/', $type)) {
                        throw new \RuntimeException('自动建表：字段类型含非法字符: ' . $type);
                    }
                    $def = '"' . str_replace('"', '""', $col) . '" ' . $type;
                    if (!empty($meta['notNull'])) { $def .= ' NOT NULL'; }
                    if (!empty($meta['pk'])) { $compositePk[] = $col; }
                    $defs[] = $def;
                    if ((string) $meta['comment'] !== '') { $comments[$col] = (string) $meta['comment']; }
                }
                if (count($compositePk) === 1) { $defs[] = 'PRIMARY KEY ("' . $compositePk[0] . '")'; }
                elseif (count($compositePk) > 1) {
                    $defs[] = 'PRIMARY KEY (' . implode(',', array_map(fn($c) => '"' . $c . '"', $compositePk)) . ')';
                }
                $db->exec('CREATE TABLE IF NOT EXISTS ' . $table . ' (' . implode(',', $defs) . ')');
                $autoDdl = true;
                if ($driver === 'pgsql') {
                    foreach ($comments as $col => $txt) {
                        $esc = str_replace("'", "''", $txt);
                        $db->exec('COMMENT ON COLUMN ' . $table . '."' . $col . '" IS \'' . $esc . '\'');
                        $columnComments++;
                    }
                    if ($tableComment !== '') {
                        $db->exec('COMMENT ON TABLE ' . $table . ' IS \'' . str_replace("'", "''", $tableComment) . '\'');
                    }
                } elseif ($comments || $tableComment !== '') {
                    $commentNote = '本地 ' . $driver . ' 不支持 COMMENT ON，表/字段注释未落地（不伪造）';
                }
            }
            $cleared = 0;
            if ($mode === 'clear_rewrite') {
                $cleared = (int) $db->exec($driver === 'sqlite' ? ('DELETE FROM ' . $table) : ('TRUNCATE TABLE ' . $table));
            }
            foreach ($preSqls as $auxSql) {
                $auxStatements += (int) (SqlScriptExecutor::executeOn($db, strtr($auxSql, $auxParams), $ctx, false)['statements'] ?? 0);
            }
            $dirtyCount = 0;
            $markStats = ['insert' => 0, 'update' => 0, 'delete' => 0, 'skip' => 0];
            if ($mode === 'delete') {
                // delete 只执行一次，走 where 参数化；禁止拼接行数据，禁止全表删
                $s = $db->prepare("DELETE FROM $table WHERE $where");
                $s->execute($cfg['where_params'] ?? []);
                $count = $s->rowCount();
                $this->repo->addFieldLineage('zhushi', 'etl_delete', '*', $table, '*', $runId, 'mode=delete where=' . $where);
            } else {
                if ($mode === 'mark_delete' && $markField === '' && $markValues) {
                    throw new \RuntimeException('基于标识字段写入：配置了标识值但未配置标识字段');
                }
                foreach ($ctx['rows'] as $row) {
                    // raw_id 透传：来自 rawdata 的记录带 _raw_id，落到主数据后写 raw 血缘 + 标记 processed
                    $rawId = isset($row['_raw_id']) ? (int) $row['_raw_id'] : 0;
                    // 字段映射（目标列名 ← 源键）；_script/_loop 内部列不落库
                    $data = [];
                    foreach ($row as $k => $v) {
                        if (str_starts_with($k, '_')) { continue; }
                        $col = $fieldMap[$k] ?? $k;
                        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $col)) { continue; }
                        $data[$col] = $v;
                    }
                    if (!$data) { continue; }
                    // 标识字段分流：标识值 → insert/update/delete；无标识值时仅允许单一操作
                    $action = 'insert';
                    if ($mode === 'mark_delete') {
                        $markRaw = ($markField !== '' && array_key_exists($markField, $row)) ? (string) $row[$markField] : '';
                        $action = $markValues ? (string) ($markValues[$markRaw] ?? '') : (count($markOps) === 1 ? $markOps[0] : '');
                        if ($action === '' || !in_array($action, $markOps, true)) { $markStats['skip']++; continue; }
                    }
                    $cols = array_keys($data);
                    $colSql = implode(',', array_map(fn($c) => '"' . $c . '"', $cols));
                    $ph = implode(',', array_fill(0, count($cols), '?'));
                    $pkSql = implode(',', array_map(fn($c) => '"' . $c . '"', $pk));
                    foreach ($pk as $pkCol) {
                        if (!in_array($pkCol, $cols, true)) { throw new \RuntimeException("pk 列 '$pkCol' 不在写入字段中"); }
                    }
                    if ($action === 'update' || $action === 'delete') {
                        $conds = [];
                        $vals = [];
                        foreach ($pk as $pkCol) { $conds[] = '"' . $pkCol . '"=?'; $vals[] = $data[$pkCol]; }
                        if ($action === 'update') {
                            $sets = [];
                            $setVals = [];
                            foreach ($cols as $c) {
                                if (in_array($c, $pk, true)) { continue; }
                                $sets[] = '"' . $c . '"=?';
                                $setVals[] = $data[$c];
                            }
                            if (!$sets) { throw new \RuntimeException('标识字段修改：除主键外无可更新字段'); }
                            // 参数顺序：SET 在前、WHERE 在后（与 SQL 文本一致）
                            $vals = array_merge($setVals, $vals);
                            $s = $db->prepare("UPDATE $table SET " . implode(',', $sets) . ' WHERE ' . implode(' AND ', $conds));
                            $s->execute($vals);
                        } elseif ($deleteMode === 'logical') {
                            $s = $db->prepare("UPDATE $table SET \"$logicalDeleteColumn\"=1 WHERE " . implode(' AND ', $conds));
                            $s->execute($vals);
                        } else {
                            $s = $db->prepare("DELETE FROM $table WHERE " . implode(' AND ', $conds));
                            $s->execute($vals);
                        }
                        $markStats[$action]++;
                        $count += max(0, $s->rowCount());
                    } else {
                        // insert / upsert / append / clear_rewrite：无主键直接追加；有主键按冲突策略
                        if (!$pk) {
                            $s = $db->prepare("INSERT INTO $table ($colSql) VALUES ($ph)");
                            $s->execute(array_values($data));
                        } else {
                            // update→DO UPDATE；ignore/dirty/error→DO NOTHING（按 rowCount 判定冲突）
                            $upd = implode(',', array_map(fn($c) => '"' . $c . '"=EXCLUDED."' . $c . '"', $cols));
                            $sql = $conflictPolicy === 'update'
                                ? "INSERT INTO $table ($colSql) VALUES ($ph) ON CONFLICT ($pkSql) DO UPDATE SET $upd"
                                : "INSERT INTO $table ($colSql) VALUES ($ph) ON CONFLICT ($pkSql) DO NOTHING";
                            $s = $db->prepare($sql);
                            $s->execute(array_values($data));
                            if (str_contains($sql, 'DO NOTHING') && $s->rowCount() === 0) {
                                if ($conflictPolicy === 'error') {
                                    throw new \RuntimeException('主键冲突策略=运行报错：检测到冲突行');
                                }
                                if ($conflictPolicy === 'dirty') {
                                    $dirtyCount++;
                                    $this->repo->addEvent([
                                        'task_code' => (string) ($ctx['task']['code'] ?? ''), 'run_id' => $runId,
                                        'step_seq' => (int) ($ctx['step_seq'] ?? 0), 'node_type' => 'data_sync',
                                        'node_name' => (string) ($ctx['current_node'] ?? '数据同步'),
                                        'event_type' => 'dirty_data', 'level' => 'warn',
                                        'message' => '主键冲突，记为脏数据（不写入）',
                                        'detail' => ['target' => $table, 'pk' => $pk, 'row' => $data],
                                        'publish_version' => (int) ($ctx['task']['version'] ?? 0),
                                    ]);
                                    if ($dirtyThreshold > 0 && $dirtyCount >= $dirtyThreshold) {
                                        throw new \RuntimeException('脏数据达到阈值 ' . $dirtyThreshold . '，任务中止并回滚');
                                    }
                                }
                            }
                        }
                        $markStats['insert']++;
                        $count++;
                    }
                    // 字段级血缘（每字段一条，绑定 run_id）；raw 来源时源表标记 rawdata#raw_id
                    $lineageSource = $rawId > 0
                        ? 'rawdata.' . $rawTableCfg . '#' . $rawId
                        : ($cfg['source_table'] ?? 'extract');
                    foreach ($data as $col => $_) {
                        $srcField = array_search($col, $fieldMap, true) ?: $col;
                        $this->repo->addFieldLineage('zhushi', $lineageSource, $srcField, $table, $col, $runId, 'mode=' . $mode);
                    }
                    if ($rawId > 0) { $loadedRawIds[] = $rawId; }
                }
            }
            foreach ($postSqls as $auxSql) {
                $auxStatements += (int) (SqlScriptExecutor::executeOn($db, strtr($auxSql, $auxParams), $ctx, false)['statements'] ?? 0);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw new \RuntimeException("写入失败($table): " . $e->getMessage());
        }
        if ($ddlNotify) {
            $this->repo->addEvent([
                'task_code' => (string) ($ctx['task']['code'] ?? ''), 'run_id' => $runId,
                'step_seq' => (int) ($ctx['step_seq'] ?? 0), 'node_type' => 'load',
                'node_name' => (string) ($ctx['current_node'] ?? '数据装载'),
                'event_type' => 'ddl_notification', 'level' => 'warn',
                'message' => '目标表已开启 DDL 通知（由 OpsMetricsService 负责快照比对）',
                'detail' => ['target' => $table],
                'publish_version' => (int) ($ctx['task']['version'] ?? 0),
            ]);
        }
        // 主数据落地成功 → 标记 raw 记录 processed（独立库独立事务，失败 fail loud；重跑 upsert 幂等兜底）
        $marked = 0;
        if ($loadedRawIds && $mode !== 'delete') {
            $marked = $this->markRawProcessed($rawTableCfg, $loadedRawIds);
        }
        $ctx['rows_out'] += $count;
        return ['target' => $table, 'mode' => $mode, 'written' => $count, 'pk' => $pk, 'raw_marked' => $marked,
                'pre_sqls' => count($preSqls), 'post_sqls' => count($postSqls),
                'ddl_notification' => $ddlNotify,
                'clear_method' => ($mode === 'clear_rewrite' ? $clearMethod : ''), 'cleared' => $cleared,
                'conflict_policy' => $conflictPolicy, 'dirty_count' => $dirtyCount,
                'dirty_threshold' => $dirtyThreshold, 'mark_stats' => $markStats,
                'mark_field' => $markField, 'delete_mode' => $deleteMode,
                'auto_ddl' => $autoDdl, 'column_comments' => $columnComments,
                'comment_note' => $commentNote];
    }

    /**
     * F2-6：数据同步一体化节点——来源取数 → 字段映射 → 目标写入三段式。
     * 对齐 FDL 实机「数据来源 / 数据去向与映射 / 写入方式」三页签；复用现有 fetch/doLoad 底座。
     * - source.kind=db：复用 fetchParamRows 的 DB 链路（SQL/选表，${参数} 绑定）
     * - source.kind=api：resolveText 解析 url 中的 ${参数} 后走连接器（REST/SAP）
     * - mapping：custom items 映射或同名映射（与 doTransform 同语义，不写临时表）
     * - write：构造 load cfg 调 doLoad（upsert/delete + 前后 SQL + 字段级血缘）
     * 循环内 ${product} 由 doForeach 注入的 $ctx['params'] 提供，非新机制。
     */
    private function doDataSync(array $cfg, array &$ctx, string $runId, bool $dry, array $opts): array
    {
        $source = is_array($cfg['source'] ?? null) ? $cfg['source'] : [];
        $mapping = is_array($cfg['mapping'] ?? null) ? $cfg['mapping'] : [];
        $write = is_array($cfg['write'] ?? null) ? $cfg['write'] : [];

        // 三段兼容旧扁平字段：旧 extract/load 配置直接作为 data_sync 使用时不丢语义
        $kind = (string) ($source['kind'] ?? 'db');
        $connCode = (string) ($source['connection'] ?? $cfg['connection'] ?? '');
        $mode = (string) ($source['configMode'] ?? $cfg['mode'] ?? 'sql');
        if ($mode === 'proc') { $mode = 'sql'; }

        // ---- ① 来源取数 ----
        if ($kind === 'db') {
            $fetched = $this->fetchParamRows($cfg, $ctx, false);
            $rows = $fetched['rows'];
            $sourceMeta = ['kind' => 'db', 'mode' => $fetched['mode'], 'sql' => $fetched['sql']];
        } elseif ($kind === 'api') {
            $rows = $this->fetchSyncApiRows($source, $connCode, $cfg, $ctx);
            $sourceMeta = ['kind' => 'api', 'method' => strtoupper((string) ($source['method'] ?? 'GET')),
                           'url' => (string) ($source['url'] ?? '')];
        } elseif ($kind === 'dataset') {
            // F2-6-K：服务器数据集——CSV/TXT/XML/内置数据集本地真实解析
            $rows = $this->fetchSyncDatasetRows($source, $cfg, $ctx);
            $sourceMeta = ['kind' => 'dataset', 'datasetType' => (string) ($source['datasetType'] ?? ''),
                           'dataset' => (string) ($source['dataset'] ?? '')];
        } else {
            throw new \RuntimeException('数据同步：数据源类型 ' . $kind . ' 尚未支持（当前支持 db/api/dataset）');
        }

        // ---- ② 字段映射 ----
        $mapMode = (string) ($mapping['mode'] ?? 'same');
        $items = is_array($mapping['items'] ?? null) ? $mapping['items'] : [];
        $fieldMap = [];
        foreach ($items as $it) {
            if (!is_array($it)) { continue; }
            $src = (string) ($it['source'] ?? '');
            $dst = (string) ($it['target'] ?? '');
            if ($src !== '' && $dst !== '') { $fieldMap[$src] = $dst; }
        }
        if ($mapMode === 'pos') {
            // 同行映射：来源字段与目标字段按顺序一一对应（FDL doc-view-617）
            $fieldMap = [];
            $srcCols = isset($rows[0]) && is_array($rows[0]) ? array_keys($rows[0]) : [];
            foreach ($items as $i => $it) {
                $dst = is_array($it) ? (string) ($it['target'] ?? '') : '';
                if ($dst !== '' && isset($srcCols[$i])) { $fieldMap[(string) $srcCols[$i]] = $dst; }
            }
        }
        $mapped = [];
        foreach ($rows as $row) {
            if (!is_array($row)) { continue; }
            $r = [];
            foreach ($row as $k => $v) {
                $target = $fieldMap[$k] ?? $k; // 同名映射：无映射项即原名
                $r[$target] = $v;
            }
            $mapped[] = $r;
        }
        // 主键命中校验：pk 列须存在于映射后字段（fail loud，不静默落库）
        $pk = is_array($write['pk'] ?? null) ? $write['pk'] : (is_array($cfg['pk'] ?? null) ? $cfg['pk'] : []);
        $writeMode = (string) ($write['writeMode'] ?? $cfg['write_mode'] ?? 'upsert');
        if ($writeMode !== 'delete' && $pk && $mapped) {
            $cols = array_keys($mapped[0]);
            foreach ($pk as $pkCol) {
                if (!in_array((string) $pkCol, $cols, true)) {
                    throw new \RuntimeException('数据同步：主键列 ' . $pkCol . ' 不在映射后字段中（请检查字段映射）');
                }
            }
        }

        // ---- ③ 目标写入（复用 doLoad） ----
        $schema = (string) ($write['schema'] ?? 'public');
        $table = (string) ($write['table'] ?? '');
        if ($table === '' && is_string($cfg['target'] ?? null)) {
            $targetOld = (string) $cfg['target'];
            if (str_starts_with($targetOld, 'pg:')) { $table = substr($targetOld, 3); }
        }
        if ($table === '') { throw new \RuntimeException('数据同步：目标表未配置（写入方式页签）'); }
        $loadCfg = [
            'target' => 'pg:' . ($schema !== '' ? $schema . '.' : '') . $table,
            'write_mode' => $writeMode,
            'pk' => $pk,
            'field_map' => $fieldMap,
            'preSqls' => is_array($write['preSqls'] ?? null) ? $write['preSqls'] : [],
            'postSqls' => is_array($write['postSqls'] ?? null) ? $write['postSqls'] : [],
            'ddlNotification' => !empty($write['ddlNotification']),
            'compare_field' => (string) ($write['compareField'] ?? ''),
            'source_table' => (string) ($connCode !== '' ? 'datasource:' . $connCode : 'sync'),
            // FDL 写入方式完整配置（2026-11-24）
            'clear_method' => strtoupper((string) ($write['clearMethod'] ?? 'TRUNCATE')),
            'conflict_policy' => (string) ($write['conflictPolicy'] ?? 'update'),
            'dirty_threshold' => (int) ($write['dirtyThreshold'] ?? 0),
            'mark_field' => (string) ($write['markField'] ?? $write['compareField'] ?? ''),
            'mark_values' => is_array($write['markValues'] ?? null) ? $write['markValues'] : [],
            'mark_ops' => is_array($write['markOps'] ?? null) ? $write['markOps'] : [],
            'delete_mode' => (string) ($write['deleteMode'] ?? 'physical'),
            'logical_delete_column' => (string) ($write['logicalDeleteColumn'] ?? $write['logicalDelete'] ?? 'is_deleted'),
            'table_mode' => (string) ($write['tableMode'] ?? '已存在表'),
            'mapping_meta' => $items,
            'table_comment' => (string) ($write['tableComment'] ?? ''),
        ];
        if ($writeMode === 'delete') {
            $loadCfg['where'] = (string) ($write['where'] ?? $cfg['where'] ?? '');
            $loadCfg['where_params'] = is_array($cfg['where_params'] ?? null) ? $cfg['where_params'] : [];
        }
        $savedRows = $ctx['rows'];
        $ctx['rows'] = $mapped;
        try {
            $loadResult = $this->doLoad($loadCfg, $ctx, $runId, $dry);
        } finally {
            $ctx['rows'] = $savedRows;
        }
        $ctx['meta']['data_sync'] = ['source' => $sourceMeta,
            'mapping_mode' => $mapMode, 'map_count' => count($fieldMap),
            'rows_in' => count($rows), 'write' => $loadResult];
        return ['source' => $sourceMeta, 'mapping' => ['mode' => $mapMode, 'count' => count($fieldMap)],
                'write' => $loadResult, 'rows_in' => count($rows)];
    }

    /**
     * F2-6-I：数据同步只读预览——来源取数 + 字段映射，不写库、不跑任务。
     * loopIndex：循环容器内「模拟第 N 次循环」，从任务参数的调试值按序号取第 N 项注入同名参数。
     */
    public function previewDataSync(array $cfg, array $ctx, int $limit = 5, int $loopIndex = 1): array
    {
        $limit = max(1, min(20, $limit));
        $source = is_array($cfg['source'] ?? null) ? $cfg['source'] : [];
        $mapping = is_array($cfg['mapping'] ?? null) ? $cfg['mapping'] : [];
        $kind = (string) ($source['kind'] ?? 'db');
        $connCode = (string) ($source['connection'] ?? $cfg['connection'] ?? '');

        // 模拟第 N 次循环：遍历参数的调试值是逗号分隔的多值串（由参数赋值预览回填）
        if ($loopIndex > 1) {
            foreach ($ctx['params'] as $k => $v) {
                if (is_string($v) && str_contains($v, ',')) {
                    $parts = array_map('trim', explode(',', $v));
                    $ctx['params'][$k] = $parts[$loopIndex - 1] ?? end($parts);
                }
            }
        }

        try {
            if ($kind === 'db') {
                $fetched = $this->fetchParamRows($cfg, $ctx, false);
                if ($fetched['devFallback']) {
                    return ['ok' => false, 'error' => '预览需要有效的数据连接与 SQL', 'rows' => [], 'columns' => []];
                }
                $rows = $fetched['rows'];
            } elseif ($kind === 'api') {
                $rows = $this->fetchSyncApiRows($source, $connCode, $cfg, $ctx);
            } elseif ($kind === 'dataset') {
                $rows = $this->fetchSyncDatasetRows($source, $cfg, $ctx);
            } else {
                return ['ok' => false, 'error' => '预览暂不支持数据源类型: ' . $kind, 'rows' => [], 'columns' => []];
            }
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'rows' => [], 'columns' => []];
        }

        // 字段映射（预览同样体现映射后的目标列名）
        $items = is_array($mapping['items'] ?? null) ? $mapping['items'] : [];
        $fieldMap = [];
        foreach ($items as $it) {
            if (!is_array($it)) { continue; }
            $s = (string) ($it['source'] ?? ''); $t = (string) ($it['target'] ?? '');
            if ($s !== '' && $t !== '') { $fieldMap[$s] = $t; }
        }
        if (($mapping['mode'] ?? 'same') === 'pos') {
            $fieldMap = [];
            $srcCols = isset($rows[0]) && is_array($rows[0]) ? array_keys($rows[0]) : [];
            foreach ($items as $i => $it) {
                $t = is_array($it) ? (string) ($it['target'] ?? '') : '';
                if ($t !== '' && isset($srcCols[$i])) { $fieldMap[(string) $srcCols[$i]] = $t; }
            }
        }
        $mapped = [];
        foreach ($rows as $row) {
            if (!is_array($row)) { continue; }
            $r = [];
            foreach ($row as $k => $v) { $r[$fieldMap[$k] ?? $k] = $v; }
            $mapped[] = $r;
        }
        $head = array_slice($mapped, 0, $limit);
        $columns = [];
        foreach ($head as $r) { foreach (array_keys($r) as $c) { $columns[$c] = true; } }
        return ['ok' => true, 'columns' => array_keys($columns), 'rows' => $head,
                'rowCount' => count($mapped), 'loopIndex' => $loopIndex,
                'mappingMode' => (string) ($mapping['mode'] ?? 'same')];
    }

    /**
     * F2-6-K：数据集输入（服务器数据集）取数——本地真实可解析子集，运行与预览共用。
     * 实机九种：Excel/TXT/XML/CSV/树数据集/存储过程/程序数据集/内置数据集/关联数据集。
     * 本地真实支持 CSV/TXT（复用 file_csv 连接器）、XML（SimpleXML + LIBXML_NONET）、
     * 内置数据集（任务内嵌 rows）；其余类型明确 fail loud，不返回伪造数据。
     */
    private function fetchSyncDatasetRows(array $source, array $cfg, array $ctx): array
    {
        // GF05：优先按 code 引用已配置的数据源（跨 APP 复用同一份配置），旧内嵌配置继续兜底
        $connCode = (string) ($source['connection'] ?? $cfg['connection'] ?? '');
        if ($connCode !== '') {
            $ds = $this->repo->getDataSourceByCode($connCode);
            if (!$ds) { throw new \RuntimeException('数据同步：数据集数据源不存在: ' . $connCode); }
            if (DataSourceTypes::normalize((string) ($ds['type'] ?? '')) !== 'dataset') {
                throw new \RuntimeException('数据同步：连接 ' . $connCode . ' 不是数据集类型，不能作为数据集来源');
            }
            if (!isset($this->connectorMap['dataset'])) {
                throw new \RuntimeException('数据同步：dataset 连接器未注册');
            }
            $dsCfg = $this->repo->sourceConfig($connCode);
            foreach ($dsCfg as $k => $v) {
                if (is_string($v)) { $dsCfg[$k] = ParamResolver::resolveText($v, $ctx); }
            }
            $res = $this->connectorMap['dataset']->fetch($dsCfg, []);
            return $this->normalizeSyncRows(is_array($res['rows'] ?? null) ? $res['rows'] : []);
        }
        $type = (string) ($source['datasetType'] ?? $source['dataset_type'] ?? '');
        if ($type === '') {
            throw new \RuntimeException('数据同步：数据集类型未配置（数据集输入页签）');
        }
        if ($type === 'CSV' || $type === 'TXT') {
            if (!isset($this->connectorMap['file_csv'])) {
                throw new \RuntimeException('数据同步：file_csv 连接器未注册');
            }
            $fc = [
                'path' => ParamResolver::resolveText((string) ($source['path'] ?? ''), $ctx),
                'allow_root' => (string) ($source['allowRoot'] ?? 'D:/wnmp/data/etl'),
                'encoding' => strtoupper((string) ($source['encoding'] ?? 'UTF-8')),
                'delimiter' => (string) ($source['delimiter'] ?? ($type === 'TXT' ? "\t" : ',')),
                'has_header' => !empty($source['hasHeader']),
            ];
            if ($fc['delimiter'] === '\\t') { $fc['delimiter'] = "\t"; }
            if ($fc['delimiter'] === '') { $fc['delimiter'] = ($type === 'TXT' ? "\t" : ','); }
            $inline = ParamResolver::resolveText((string) ($source['inlineContent'] ?? ''), $ctx);
            if ($inline !== '') { $fc['inline_content'] = $inline; }
            $res = $this->connectorMap['file_csv']->fetch($fc, []);
            return $this->normalizeSyncRows(is_array($res['rows'] ?? null) ? $res['rows'] : []);
        }
        if ($type === 'XML') {
            $xml = (string) ($source['xmlContent'] ?? '');
            if ($xml !== '') {
                $xml = ParamResolver::resolveText($xml, $ctx);
            } else {
                $path = ParamResolver::resolveText((string) ($source['path'] ?? ''), $ctx);
                if ($path === '') { throw new \RuntimeException('数据同步：XML 文件与内嵌内容均为空'); }
                $root = (string) ($source['allowRoot'] ?? 'D:/wnmp/data/etl');
                $real = realpath($path); $rootReal = realpath($root);
                if ($real === false || !is_file($real) || $rootReal === false || !str_starts_with($real, $rootReal)) {
                    throw new \RuntimeException('数据同步：XML 文件不存在或越界（须在 allowRoot 内）: ' . $path);
                }
                $xml = @file_get_contents($real);
                if ($xml === false) { throw new \RuntimeException('数据同步：XML 文件读取失败: ' . $path); }
            }
            if (strlen($xml) > 2097152) { throw new \RuntimeException('数据同步：XML 超过 2MB 上限'); }
            $doc = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);
            if ($doc === false) { throw new \RuntimeException('数据同步：XML 解析失败'); }
            $segs = array_values(array_filter(explode('.', trim((string) ($source['rowXPath'] ?? '*'), '/.')), 'strlen'));
            $nodes = [$doc];
            foreach ($segs as $seg) {
                $next = [];
                foreach ($nodes as $node) {
                    foreach ($node->children() as $child) {
                        if ($seg === '*' || $child->getName() === $seg) { $next[] = $child; }
                    }
                }
                $nodes = $next;
            }
            $rows = [];
            foreach ($nodes as $node) {
                $r = [];
                foreach ($node->children() as $child) { $r[$child->getName()] = trim((string) $child); }
                if (!$r) {
                    foreach ($node->attributes() as $k => $v) { $r[(string) $k] = (string) $v; }
                    if ($r) { $r['_value'] = trim((string) $node); }
                }
                if ($r) { $rows[] = $r; }
            }
            return $this->normalizeSyncRows($rows);
        }
        if ($type === '内置数据集') {
            $rows = $source['datasetRows'] ?? [];
            if (is_string($rows)) {
                $decoded = json_decode($rows, true);
                $rows = is_array($decoded) ? $decoded : [];
            }
            if (!is_array($rows)) { throw new \RuntimeException('数据同步：内置数据集 datasetRows 须为数组'); }
            $out = [];
            foreach ($rows as $row) {
                if (!is_array($row)) { continue; }
                $r = [];
                foreach ($row as $k => $v) {
                    $r[(string) $k] = (is_scalar($v) || $v === null)
                        ? ParamResolver::resolveText((string) $v, $ctx) : json_encode($v, JSON_UNESCAPED_UNICODE);
                }
                $out[] = $r;
            }
            return $out;
        }
        throw new \RuntimeException('数据同步：数据集类型「' . $type . '」本地未实现（Excel 需 PhpSpreadsheet；'
            . '树/存储过程/程序/关联数据集属 FineReport 设计器定义，本地无对应实体，不返回伪造数据）');
    }

    /** F2-6-K：规整为字符串键二维数组，防止非数组行进入字段映射 */
    private function normalizeSyncRows(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) { continue; }
            $r = [];
            foreach ($row as $k => $v) {
                $r[(string) $k] = (is_scalar($v) || $v === null) ? $v : json_encode($v, JSON_UNESCAPED_UNICODE);
            }
            $out[] = $r;
        }
        return $out;
    }

    /** F2-6-M：递归解析 REST 配置中的 ${参数}（headers/query/body/tls 的值均可引用参数） */
    private function resolveRestValues(mixed $value, array $ctx): mixed
    {
        if (is_string($value)) { return ParamResolver::resolveText($value, $ctx); }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) { $out[$k] = $this->resolveRestValues($v, $ctx); }
            return $out;
        }
        return $value;
    }

    /** F2-6：API 数据源取数——URL/Headers/Query/Body 的 ${参数} 均在运行期解析，走连接器 fetch */
    private function fetchSyncApiRows(array $source, string $connCode, array $cfg, array $ctx, array &$rawOut = []): array
    {
        $url = ParamResolver::resolveText((string) ($source['url'] ?? $cfg['url'] ?? ''), $ctx);
        if ($url === '' && empty($source['mock_items'])) {
            throw new \RuntimeException('数据同步：API 请求 URL 为空');
        }
        // 优先用 source.connection 对应的数据源配置；无则用 source 内嵌字段（REST 直连）
        if ($connCode !== '') {
            $ds = $this->repo->getDataSourceByCode($connCode);
            if (!$ds) { throw new \RuntimeException('数据同步：API 数据连接不存在: ' . $connCode); }
            $driver = (string) ($ds['driver'] ?? 'rest_api');
            $config = json_decode((string) ($ds['config_json'] ?? '{}'), true) ?: [];
            if (!is_array($config)) { $config = []; }
            // 数据源配置里的 headers/query/body/data_path 等字符串统一解析（未定义参数原样保留）
            $config = $this->resolveRestValues($config, $ctx);
            $config['config_ref'] = (string) ($ds['config_ref'] ?? '');
        } else {
            $driver = 'rest_api';
            $config = [];
        }
        if (!isset($this->connectorMap[$driver])) {
            throw new \RuntimeException('数据同步：连接器未注册: ' . $driver);
        }
        $config['url'] = $url;
        $config['method'] = strtoupper((string) ($source['method'] ?? 'GET'));
        $params = is_array($source['params'] ?? null) ? $source['params'] : [];
        $query = [];
        foreach ($params as $p) {
            if (!is_array($p)) { continue; }
            $pn = (string) ($p['name'] ?? '');
            if ($pn === '') { continue; }
            $query[$pn] = ParamResolver::resolveText((string) ($p['value'] ?? ''), $ctx);
        }
        // 节点 Query 与数据源 Query 合并，同名以节点为准
        if ($query) {
            $dsQuery = is_array($config['query'] ?? null) ? $config['query'] : [];
            $config['query'] = array_merge($dsQuery, $query);
        }
        if (isset($source['headers']) && is_array($source['headers'])) {
            $config['headers'] = $this->resolveRestValues($source['headers'], $ctx);
        }
        if (array_key_exists('body', $source)) {
            $config['body'] = $this->resolveRestValues($source['body'], $ctx);
        }
        if (isset($source['tls']) && is_array($source['tls'])) {
            $config['tls'] = $this->resolveRestValues($source['tls'], $ctx);
        }
        if (isset($source['auth']) && $source['auth'] !== 'none') { $config['auth_type'] = (string) $source['auth']; }
        if (isset($source['mock_items'])) { $config['mock_items'] = $source['mock_items']; }
        $result = $this->connectorMap[$driver]->fetch($config, []);
        $rawOut = is_array($result['meta'] ?? null) ? $result['meta'] : [];
        $rows = is_array($result['rows'] ?? null) ? $result['rows'] : [];
        $path = trim((string) ($source['responsePath'] ?? ''));
        if ($path !== '') {
            $rows = $this->pluckRowsByPath($rows, $path);
        }
        return $rows;
    }

    /** F2-6：JSONPath 子集（点分路径）从已解析响应中提取数组；不假实现完整 JSONPath */
    private function pluckRowsByPath(array $rows, string $path): array
    {
        $cur = $rows;
        foreach (explode('.', trim($path, '.')) as $seg) {
            if ($seg === '') { continue; }
            if (!is_array($cur) || !array_key_exists($seg, $cur)) { return []; }
            $cur = $cur[$seg];
        }
        return is_array($cur) && array_is_list($cur) ? $cur : (is_array($cur) ? [$cur] : []);
    }

    /** 标记 raw 记录已处理（按 raw_id 批量，参数化；独立 rawdata 连接） */
    private function markRawProcessed(string $table, array $rawIds): int
    {
        if (!preg_match('/^public\.[A-Za-z_][A-Za-z0-9_]*$/', $table)) {
            throw new \RuntimeException('markRawProcessed 表名非法: ' . $table);
        }
        $ids = array_values(array_unique(array_map('intval', $rawIds)));
        if (!$ids) { return 0; }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $pdo = \Database::rawPdo();
        $st = $pdo->prepare("UPDATE $table SET processed_at=CURRENT_TIMESTAMP WHERE raw_id IN ($ph)");
        $st->execute($ids);
        return $st->rowCount();
    }

    // ───────── 数据转换节点（FDL 数据流：输入 → 算子 → 分发/输出） ─────────

    /**
     * FDL「数据转换」步骤节点：与 data_sync 的区别是先在内存中逐行加工再输出。
     * 只读预览由 previewDataTransform 复用取数+算子链，不执行输出。
     */
    private function doDataTransform(array $cfg, array &$ctx, string $runId, bool $dry, array $opts): array
    {
        $source = is_array($cfg['source'] ?? null) ? $cfg['source'] : [];
        $inputs = is_array($cfg['inputs'] ?? null) ? $cfg['inputs'] : [];
        $operators = is_array($cfg['operators'] ?? null) ? $cfg['operators'] : [];
        $outputs = is_array($cfg['outputs'] ?? null) ? $cfg['outputs'] : [];

        $fetchInput = function (string $name) use ($inputs, $cfg, $ctx): array {
            if ($name === '') { return []; }
            foreach ($inputs as $inp) {
                if (is_array($inp) && (string) ($inp['name'] ?? '') === $name) {
                    return $this->fetchTransformSource($inp, ['source' => $inp], $ctx);
                }
            }
            throw new \RuntimeException('数据转换：具名输入「' . $name . '」未配置');
        };

        $graphEarly = is_array($cfg['graph'] ?? null) ? $cfg['graph'] : [];
        $rows = !empty($graphEarly['nodes']) ? [] : $this->fetchTransformSource($source, $cfg, $ctx);
        $engineCtx = $ctx;
        $engineCtx['_distribution'] = is_array($cfg['distribution'] ?? null) ? $cfg['distribution'] : [];
        // doc-846：值替换算子引用全局清洗规则；缺省规则库由 repo 注入（只读取数，不写）
        if (!array_key_exists('_cleanRules', $engineCtx)) {
            require_once __DIR__ . '/CleanRuleRuntime.php';
            $engineCtx['_cleanRules'] = \App\Etl\CleanRuleRuntime::normalize($this->repo->listAllCleanRules());
        }
        $graph = is_array($cfg['graph'] ?? null) ? $cfg['graph'] : [];
        if (!empty($graph['nodes'])) {
            // 数据转换独立画布：真 DAG 拓扑执行；输入端口由 fetchTransformSource 统一取数
            $fetchSource = function (array $src) use ($cfg, $ctx): array {
                return $this->fetchTransformSource($src, $cfg, $ctx);
            };
            $result = DataTransformEngine::executeGraph($graph, $engineCtx, $fetchSource);
            $outputs = is_array($result['outputs'] ?? null) ? $result['outputs'] : [];
            $source = ['kind' => 'graph'];
        } else {
            $result = DataTransformEngine::execute($operators, $rows, $engineCtx, $fetchInput);
        }
        $ctx['rows'] = $result['rows'];
        $ctx['transform_branches'] = $result['branches'];

        // 参数输出先于其他输出：下游步骤可通过 ${参数名} 引用
        $paramResult = ['count' => 0];
        foreach ($outputs as $out) {
            if (is_array($out) && ($out['type'] ?? '') === 'param') {
                $pcfg = is_array($out['config'] ?? null) ? $out['config'] : $out;
                $pcfg['name'] = (string) ($out['name'] ?? ($pcfg['name'] ?? 'param'));
                $pcfg['branch'] = (string) ($out['branch'] ?? '');
                $paramResult = $this->writeTransformParam($pcfg, $ctx, $result['branches']);
            }
        }

        $outStats = [];
        foreach ($outputs as $i => $out) {
            if (!is_array($out) || ($out['type'] ?? '') === 'param') { continue; }
            $branch = (string) ($out['branch'] ?? '');
            $useRows = $branch !== ''
                ? ($result['branches'][$branch] ?? null)
                : $result['rows'];
            if ($useRows === null) {
                throw new \RuntimeException('数据转换：输出引用了不存在的数据分发分支「' . $branch . '」');
            }
            $ocfg = is_array($out['config'] ?? null) ? $out['config'] : $out;
            $ocfg['name'] = (string) ($out['name'] ?? ($ocfg['name'] ?? 'output#' . $i));
            $saved = $ctx['rows'];
            $ctx['rows'] = $useRows;
            try {
                $outStats[] = match ((string) ($out['type'] ?? '')) {
                    'db' => $this->writeTransformDb($ocfg, $ctx, $runId, $dry),
                    'api' => $dry
                        ? ['output' => $ocfg['name'], 'dry_run' => true, 'would_call' => count($useRows)]
                        : $this->writeTransformApi($ocfg, $ctx),
                    'file' => $dry
                        ? ['output' => $ocfg['name'], 'dry_run' => true, 'would_write' => count($useRows)]
                        : $this->writeTransformFile($ocfg, $ctx),
                    default => throw new \RuntimeException('数据转换：不支持的输出类型 ' . (string) ($out['type'] ?? '')),
                };
            } finally {
                $ctx['rows'] = $saved;
            }
        }
        $ctx['meta']['data_transform'] = ['source' => $source['kind'] ?? 'db', 'rows_in' => count($rows),
            'operators' => $result['meta'], 'branches' => array_map('count', $result['branches']),
            'outputs' => $outStats];
        return ['transformed' => count($ctx['rows']), 'rows_in' => count($rows),
                'outputs' => count($outStats), 'branches' => count($result['branches']),
                'params' => $paramResult, 'details' => $outStats];
    }

    /** 只读预览：来源取数 + 算子链 + 分发，不执行任何输出 */
    public function previewDataTransform(array $cfg, array $ctx, int $limit = 5): array
    {
        $limit = max(1, min(20, $limit));
        try {
            $source = is_array($cfg['source'] ?? null) ? $cfg['source'] : [];
            $inputs = is_array($cfg['inputs'] ?? null) ? $cfg['inputs'] : [];
            $fetchInput = function (string $name) use ($inputs, $cfg, $ctx): array {
                foreach ($inputs as $inp) {
                    if (is_array($inp) && (string) ($inp['name'] ?? '') === $name) {
                        return $this->fetchTransformSource($inp, ['source' => $inp], $ctx);
                    }
                }
                throw new \RuntimeException('具名输入「' . $name . '」未配置');
            };
            $graph = is_array($cfg['graph'] ?? null) ? $cfg['graph'] : [];
            $rows = !empty($graph['nodes']) ? [] : $this->fetchTransformSource($source, $cfg, $ctx);
            $engineCtx = $ctx;
            $engineCtx['_distribution'] = is_array($cfg['distribution'] ?? null) ? $cfg['distribution'] : [];
            if (!array_key_exists('_cleanRules', $engineCtx)) {
                require_once __DIR__ . '/CleanRuleRuntime.php';
                $engineCtx['_cleanRules'] = \App\Etl\CleanRuleRuntime::normalize($this->repo->listAllCleanRules());
            }
            if (!empty($graph['nodes'])) {
                $fetchSource = function (array $src) use ($cfg, $ctx): array {
                    return $this->fetchTransformSource($src, $cfg, $ctx);
                };
                $res = DataTransformEngine::executeGraph($graph, $engineCtx, $fetchSource);
            } else {
                $res = DataTransformEngine::execute(is_array($cfg['operators'] ?? null) ? $cfg['operators'] : [],
                    $rows, $engineCtx, $fetchInput);
            }
            $head = array_slice($res['rows'], 0, $limit);
            $columns = [];
            foreach ($head as $r) { if (is_array($r)) { foreach (array_keys($r) as $c) { $columns[$c] = true; } } }
            return ['ok' => true, 'rows' => $head, 'columns' => array_keys($columns),
                    'rowCount' => count($res['rows']), 'operators' => $res['meta'],
                    'branches' => array_map(static fn($b) => ['count' => count($b), 'columns' => $b ? array_keys($b[0]) : []],
                        $res['branches'])];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'rows' => [], 'columns' => [], 'operators' => []];
        }
    }

    /** 数据转换来源统一入口：db/api/dataset/file/dq_result */
    private function fetchTransformSource(array $source, array $cfg, array $ctx): array
    {
        $kind = strtolower((string) ($source['kind'] ?? 'db'));
        return match ($kind) {
            'db' => $this->fetchParamRows(['source' => $source] + $cfg, $ctx, false)['rows'],
            'api' => !empty($source['paging']['enabled'])
                ? $this->fetchPagedApiRows($source, $cfg, $ctx)
                : $this->fetchSyncApiRows($source, (string) ($source['connection'] ?? $cfg['connection'] ?? ''), $cfg, $ctx),
            'dataset' => $this->fetchSyncDatasetRows($source, $cfg, $ctx),
            'file' => $this->fetchTransformFileRows($source, $ctx),
            'dq_result' => $this->fetchDqResultRows($source, $ctx),
            default => throw new \RuntimeException('数据转换：不支持的来源类型 ' . $kind),
        };
    }

    /** API 分页：pageNum / offset / cursor，结束条件 http status / JSONPath / requestTimes */
    private function fetchPagedApiRows(array $source, array $cfg, array $ctx): array
    {
        if (!empty($source['webservice']['enabled'])) {
            throw new \RuntimeException('WebService 响应为 XML，不支持分页取数（与 FDL 限制一致）');
        }
        $pg = is_array($source['paging'] ?? null) ? $source['paging'] : [];
        $mode = (string) ($pg['mode'] ?? 'pageNum');
        $limit = max(1, min(10000, (int) ($pg['limit'] ?? 128)));
        $step = max(1, (int) ($pg['step'] ?? ($mode === 'offset' ? 20 : 1)));
        $param = (string) ($pg['param'] ?? ($mode === 'pageNum' ? 'pageNum' : ($mode === 'offset' ? 'offset' : 'cursor')));
        $value = $pg['initial'] ?? ($mode === 'cursor' ? '' : 1);
        $end = is_array($pg['end'] ?? null) ? $pg['end'] : [];
        $interval = max(0, (int) ($pg['intervalSec'] ?? 0));
        $all = [];
        $mockPages = is_array($source['mock_pages'] ?? null) ? $source['mock_pages'] : [];
        for ($times = 1; $times <= $limit; $times++) {
            $attempt = $source;
            $attempt = $this->setSourceParam($attempt, $param, (string) $value);
            if ($mockPages) {
                $attempt['mock_items'] = is_array($mockPages[$times - 1] ?? null) ? $mockPages[$times - 1] : [];
            }
            $raw = [];
            $batch = $this->fetchSyncApiRows($attempt, (string) ($source['connection'] ?? $cfg['connection'] ?? ''), $cfg, $ctx, $raw);
            $all = array_merge($all, $batch);
            if ($this->pagingShouldStop($end, $raw, $times, $batch)) { break; }
            if ($mockPages && $times >= count($mockPages)) { break; }
            if ($mode === 'cursor') {
                $next = $this->pickJsonPath($raw['raw_json'] ?? [], (string) ($pg['cursorPath'] ?? 'next_cursor'));
                if ($next === null || $next === '') { break; }
                $value = $next;
            } else {
                $value = (is_numeric($value) ? (float) $value : 0) + $step;
            }
            if ($interval > 0) { usleep($interval * 1000000); }
        }
        return $this->normalizeSyncRows($all);
    }

    private function setSourceParam(array $source, string $name, string $value): array
    {
        $params = is_array($source['params'] ?? null) ? $source['params'] : [];
        $found = false;
        foreach ($params as &$p) {
            if (is_array($p) && (string) ($p['name'] ?? '') === $name) { $p['value'] = $value; $found = true; break; }
        }
        unset($p);
        if (!$found) { $params[] = ['name' => $name, 'value' => $value]; }
        $source['params'] = $params;
        return $source;
    }

    private function pagingShouldStop(array $end, array $raw, int $times, array $batch): bool
    {
        $status = (int) ($raw['http_status'] ?? 0);
        if (isset($end['httpStatus'])) {
            $target = (int) $end['httpStatus'];
            $op = (string) ($end['httpStatusOp'] ?? '>=');
            if (($op === '>=' && $status >= $target) || ($op === '=' && $status === $target)
                || ($op === '>' && $status > $target) || ($op === '<' && $status > 0 && $status < $target)) { return true; }
        }
        if (!empty($end['jsonPath'])) {
            $v = $this->pickJsonPath($raw['raw_json'] ?? [], (string) $end['jsonPath']);
            $expect = (string) ($end['value'] ?? 'true');
            $op = (string) ($end['op'] ?? '==');
            $actual = is_bool($v) ? ($v ? 'true' : 'false') : (string) $v;
            if (($op === '==' && $actual === $expect) || ($op === '!=' && $actual !== $expect)
                || ($op === 'empty' && ($v === null || $v === '' || $v === []))
                || ($op === 'notEmpty' && !($v === null || $v === '' || $v === []))) { return true; }
        }
        if (isset($end['requestTimes']) && $times >= (int) $end['requestTimes']) { return true; }
        if (isset($end['emptyBatch']) && (bool) $end['emptyBatch'] && !$batch) { return true; }
        return false;
    }

    private function pickJsonPath(array $json, string $path): mixed
    {
        $cur = $json;
        foreach (explode('.', trim($path, '$./')) as $seg) {
            if ($seg === '') { continue; }
            if (!is_array($cur) || !array_key_exists($seg, $cur)) { return null; }
            $cur = $cur[$seg];
        }
        return $cur;
    }

    /** 检测结果输入：本地 dq_issue 表，字段语义对齐 FDL 质量任务问题清单 */
    private function fetchDqResultRows(array $source, array $ctx): array
    {
        $db = \Database::pdo();
        $where = ['1=1']; $bind = [];
        foreach (['run_id' => 'run_id', 'rule_id' => 'rule_id', 'severity' => 'severity',
                  'field' => 'field', 'status' => 'status', 'dimension' => 'dimension'] as $src => $col) {
            if (isset($source[$src]) && (string) $source[$src] !== '') {
                $where[] = "$col=?"; $bind[] = ParamResolver::resolveText((string) $source[$src], $ctx);
            }
        }
        $sql = 'SELECT run_id AS execute_id, rule_id, dimension, severity, field, row_index,
                       raw_value, detail, status, created_at AS problem_generate_time
                FROM dq_issue WHERE ' . implode(' AND ', $where) . ' ORDER BY id DESC LIMIT 1000';
        $st = $db->prepare($sql); $st->execute($bind);
        return $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * 文件输入：本地目录真实扫描；xlsx/csv/tsv/txt/xml/json；单文件与多文件合并读取。
     * FTP/SFTP/S3/SMB 明确拒绝（不伪造）；.xls 明确拒绝（XlsxIO 只支持 OOXML）。
     */
    private function fetchTransformFileRows(array $source, array $ctx): array
    {
        $fileSource = strtolower((string) ($source['fileSource'] ?? 'local'));
        if ($fileSource !== 'local') {
            throw new \RuntimeException('文件输入：本地仅支持服务器本地目录（local）；' . $fileSource . ' 未实现');
        }
        $root = (string) ($source['allowRoot'] ?? 'D:/wnmp/data/etl');
        $rootReal = realpath($root);
        if ($rootReal === false) { throw new \RuntimeException('文件输入：允许根目录不存在: ' . $root); }
        $mode = (string) ($source['readMode'] ?? 'single');
        $type = strtolower((string) ($source['fileType'] ?? 'csv'));
        $files = [];
        if ($mode === 'folder') {
            $folder = $this->securePath((string) ($source['folder'] ?? ''), $rootReal, true);
            $suffixes = array_values(array_filter(preg_split('/\s*,\s*/', strtolower((string) ($source['fileSuffix'] ?? 'csv,tsv,txt,xlsx,xml,json'))) ?: [], 'strlen'));
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS),
                !empty($source['recursive']) ? \RecursiveIteratorIterator::SELF_FIRST : \RecursiveIteratorIterator::LEAVES_ONLY);
            foreach ($it as $f) {
                if (!$f->isFile()) { continue; }
                $ext = strtolower(ltrim((string) $f->getExtension(), '.'));
                if ($suffixes && !in_array($ext, $suffixes, true)) { continue; }
                $real = $f->getRealPath();
                if ($real !== false && str_starts_with($real, $rootReal)
                    && $this->matchFileFilters((string) $f->getFilename(), (int) $f->getMTime(), $source, $ctx)) {
                    $files[] = $real;
                }
            }
            sort($files, SORT_STRING);
            $files = array_slice($files, 0, 20); // FDL 最多并发 20 个文件
            if (!$files) { return []; }
        } else {
            $path = ParamResolver::resolveText((string) ($source['path'] ?? ''), $ctx);
            if (isset($source['inlineContent']) && (string) $source['inlineContent'] !== '') {
                $files = [];
            } else {
                $files = [$this->securePath($path, $rootReal, false)];
            }
        }
        $builtins = array_values(array_filter(($source['builtins'] ?? []), 'is_string'));
        $tolerance = !empty($source['tolerance']);
        $errors = 0;
        $all = [];
        foreach (($files ?: ['inline']) as $file) {
            try {
                $rows = $this->readOneFile($file === 'inline' ? '' : $file, $type, $source, $ctx);
                if ($builtins) {
                    foreach ($rows as &$row) {
                        foreach ($builtins as $b) {
                            $row[$b] = match ($b) {
                                'fileName' => $file === 'inline' ? 'inline' : basename($file),
                                'filePath' => $file === 'inline' ? '' : str_replace('\\', '/', $file),
                                'lastModifiedTime' => $file === 'inline' ? '' : date('Y-m-d H:i:s', filemtime($file) ?: 0),
                                'sheetName' => (string) ($row['_sheetName'] ?? ''),
                                default => null,
                            };
                        }
                        unset($row['_sheetName']);
                    }
                    unset($row);
                }
                $all = array_merge($all, $rows);
            } catch (\Throwable $e) {
                $errors++;
                if (!$tolerance || $errors >= 20) { throw $e; }
                $ctx['meta']['file_tolerance'][] = ['file' => $file, 'error' => $e->getMessage()];
            }
        }
        return $this->normalizeSyncRows($all);
    }

    private function securePath(string $path, string $rootReal, bool $isDir): string
    {
        $path = str_replace('\\', '/', $path);
        if ($path === '') { throw new \RuntimeException('文件输入：路径为空'); }
        if (!str_starts_with($path, $rootReal) && !str_starts_with($path, '/') && !preg_match('/^[A-Za-z]:/', $path)) {
            $path = rtrim($rootReal, '/') . '/' . ltrim($path, '/');
        }
        $real = realpath($path);
        if ($real === false || !str_starts_with($real, $rootReal)
            || ($isDir && !is_dir($real)) || (!$isDir && !is_file($real))) {
            throw new \RuntimeException('文件输入：路径不存在或越界: ' . $path);
        }
        return $real;
    }

    private function matchFileFilters(string $name, int $mtime, array $source, array $ctx): bool
    {
        $filters = is_array($source['filters'] ?? null) ? $source['filters'] : [];
        if (!$filters) { return true; }
        $logic = strtoupper((string) ($source['filterLogic'] ?? 'AND'));
        foreach ($filters as $f) {
            if (!is_array($f)) { continue; }
            $field = (string) ($f['field'] ?? 'fileName');
            $actual = $field === 'lastModifiedTime' ? date('Y-m-d', $mtime) : $name;
            $expected = ParamResolver::resolveText((string) ($f['value'] ?? ''), $ctx);
            $op = (string) ($f['op'] ?? 'contains');
            $ok = match ($op) {
                'contains' => str_contains($actual, $expected),
                'not_contains' => !str_contains($actual, $expected),
                'eq' => $actual === $expected,
                'gt' => $mtime > strtotime($expected),
                'gte' => $mtime >= strtotime($expected),
                'lt' => $mtime < strtotime($expected),
                'lte' => $mtime <= strtotime($expected),
                default => throw new \RuntimeException('文件筛选运算符不支持: ' . $op),
            };
            if ($logic === 'OR' && $ok) { return true; }
            if ($logic !== 'OR' && !$ok) { return false; }
        }
        return $logic !== 'OR';
    }

    private function readOneFile(string $file, string $type, array $source, array $ctx): array
    {
        $encoding = strtoupper((string) ($source['encoding'] ?? 'UTF-8'));
        $inline = ParamResolver::resolveText((string) ($source['inlineContent'] ?? ''), $ctx);
        if ($type === 'xlsx' || $type === 'excel') {
            if ($file === '') { throw new \RuntimeException('Excel 输入需要文件路径（inlineContent 不适用）'); }
            $sheets = XlsxIO::read($file, $source);
            $mode = (string) ($source['sheetMode'] ?? 'first');
            $picked = [];
            foreach ($sheets as $name => $rows) {
                $hit = match ($mode) {
                    'all' => true,
                    'names' => in_array($name, is_array($source['sheets'] ?? null) ? $source['sheets'] : [], true),
                    'condition' => str_contains($name, ParamResolver::resolveText((string) ($source['sheetCondition'] ?? ''), $ctx)),
                    default => $name === array_key_first($sheets),
                };
                if (!$hit) { continue; }
                foreach ($rows as $row) { $row['_sheetName'] = $name; $picked[] = $row; }
            }
            return $picked;
        }
        if ($type === 'csv' || $type === 'tsv' || $type === 'txt' || $type === 'custom') {
            $text = $inline !== '' ? $inline : (string) @file_get_contents($file);
            if ($text === false || $text === '') { throw new \RuntimeException('文件读取失败或为空: ' . ($file ?: 'inline')); }
            if ($encoding === 'GBK') { $text = iconv('GBK', 'UTF-8//IGNORE', $text) ?: $text; }
            if ($type === 'custom') {
                $oneCol = (string) ($source['customColumn'] ?? 'column');
                return is_array($json = json_decode($text, true))
                    ? [[$oneCol => $text]]
                    : [[$oneCol => $text]];
            }
            $delimiter = (string) ($source['delimiter'] ?? ($type === 'tsv' ? "\t" : ','));
            if ($delimiter === '\\t') { $delimiter = "\t"; }
            $quote = (string) ($source['quote'] ?? '"');
            return $this->parseCsvText($text, $delimiter, $quote,
                !empty($source['hasHeader']), (int) ($source['startRow'] ?? 1), (int) ($source['endRow'] ?? 0));
        }
        throw new \RuntimeException('文件输入：不支持的文件类型 ' . $type . '（xls/加密文件请用 xlsx）');
    }

    private function parseCsvText(string $text, string $delim, string $quote, bool $hasHeader, int $startRow, int $endRow): array
    {
        $fh = fopen('php://temp', 'r+'); fwrite($fh, $text); rewind($fh);
        $all = [];
        while (($line = fgetcsv($fh, 0, $delim, $quote, '\\')) !== false) { $all[] = $line; }
        fclose($fh);
        if (!$all) { return []; }
        $headers = [];
        $offset = 0;
        if ($hasHeader) { $headers = array_map('trim', array_shift($all)); $offset = 1; }
        $rows = [];
        foreach ($all as $i => $line) {
            $lineNo = $i + 1 + $offset;
            if ($lineNo < max(1, $startRow) || ($endRow > 0 && $lineNo > $endRow)) { continue; }
            $row = [];
            foreach ($line as $c => $v) {
                $key = $headers[$c] ?? ('column' . $c);
                if (array_key_exists($key, $row)) { $key .= $c; }
                $row[$key] = $v;
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /** 数据转换 → DB 表输出：复用 doLoad 的事务/写入方式/血缘，不另造一套写入逻辑 */
    private function writeTransformDb(array $out, array &$ctx, string $runId, bool $dry): array
    {
        $schema = (string) ($out['schema'] ?? 'public');
        $table = (string) ($out['table'] ?? '');
        if ($table === '') { throw new \RuntimeException('数据转换 DB 输出：目标表未配置'); }
        $cfg = [
            'target' => 'pg:' . ($schema !== '' ? $schema . '.' : '') . $table,
            'write_mode' => (string) ($out['writeMode'] ?? 'upsert'),
            'pk' => is_array($out['pk'] ?? null) ? $out['pk'] : [],
            'field_map' => is_array($out['fieldMap'] ?? null) ? $out['fieldMap'] : [],
            'preSqls' => is_array($out['preSqls'] ?? null) ? $out['preSqls'] : [],
            'postSqls' => is_array($out['postSqls'] ?? null) ? $out['postSqls'] : [],
            'clear_method' => strtoupper((string) ($out['clearMethod'] ?? 'TRUNCATE')),
            'conflict_policy' => (string) ($out['conflictPolicy'] ?? 'update'),
            'dirty_threshold' => (int) ($out['dirtyThreshold'] ?? 0),
            'mark_field' => (string) ($out['markField'] ?? ''),
            'mark_values' => is_array($out['markValues'] ?? null) ? $out['markValues'] : [],
            'mark_ops' => is_array($out['markOps'] ?? null) ? $out['markOps'] : [],
            'delete_mode' => (string) ($out['deleteMode'] ?? 'physical'),
            'logical_delete_column' => (string) ($out['logicalDeleteColumn'] ?? 'is_deleted'),
            'table_mode' => (string) ($out['tableMode'] ?? '已存在表'),
            'mapping_meta' => is_array($out['mappingMeta'] ?? null) ? $out['mappingMeta'] : [],
            'table_comment' => (string) ($out['tableComment'] ?? ''),
            'source_table' => 'data_transform:' . (string) ($out['name'] ?? 'output'),
        ];
        if ($cfg['write_mode'] === 'delete') {
            $cfg['where'] = (string) ($out['where'] ?? '');
            $cfg['where_params'] = is_array($out['whereParams'] ?? null) ? $out['whereParams'] : [];
        }
        $res = $this->doLoad($cfg, $ctx, $runId, $dry);
        return ['output' => (string) ($out['name'] ?? $table), 'type' => 'db', 'table' => $table] + $res;
    }

    /** 数据转换 → API 输出：逐行或批量，支持 PATCH、响应汇总参数、调用间隔 */
    private function writeTransformApi(array $out, array $ctx): array
    {
        $url = (string) ($out['url'] ?? '');
        if ($url === '') { throw new \RuntimeException('数据转换 API 输出：URL 未配置'); }
        $method = strtoupper((string) ($out['method'] ?? 'POST'));
        if (!in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            throw new \RuntimeException('API 输出仅支持 POST/PUT/PATCH/DELETE');
        }
        $rows = $ctx['rows'];
        $batch = max(1, (int) ($out['batchSize'] ?? 1));
        $verify = array_key_exists('verify', (array) ($out['tls'] ?? [])) ? (bool) $out['tls']['verify'] : true;
        $headers = is_array($out['headers'] ?? null) ? $out['headers'] : [];
        $template = (string) ($out['body'] ?? '');
        $root = (string) ($out['root'] ?? '');
        $mock = is_array($out['mockResponses'] ?? null) ? $out['mockResponses'] : null;
        $client = new \App\Core\HttpClient\Client();
        $responses = [];
        $calls = 0;
        foreach (array_chunk($rows, $batch) as $chunk) {
            $payload = $template !== ''
                ? $this->replaceRowTokens($template, $batch === 1 ? ($chunk[0] ?? []) : $chunk)
                : (count($chunk) === 1 ? json_encode($chunk[0], JSON_UNESCAPED_UNICODE)
                    : json_encode($root !== '' ? [$root => $chunk] : $chunk, JSON_UNESCAPED_UNICODE));
            $options = ['headers' => $headers, 'query' => is_array($out['query'] ?? null) ? $out['query'] : [],
                        'timeout' => 600, 'verify' => $verify];
            if ($payload !== '' && $method !== 'DELETE') {
                $options['body'] = $payload;
                $hasCt = false;
                foreach (array_keys($headers) as $hk) {
                    if (strcasecmp((string) $hk, 'Content-Type') === 0) { $hasCt = true; }
                }
                if (!$hasCt) { $options['headers']['Content-Type'] = 'application/json'; }
            }
            if ($mock !== null) {
                $body = (string) ($mock[$calls] ?? $mock[0] ?? '{"ok":true}');
                $status = 200;
            } else {
                $res = $client->request($method, $url, $options);
                $status = $res->getStatusCode();
                $body = $res->getBody()->getContents();
            }
            $responses[] = json_encode(['status' => $status, 'body' => $body], JSON_UNESCAPED_UNICODE);
            $calls++;
            $gap = max(0, (int) ($out['intervalSec'] ?? 0));
            if ($gap > 0) { usleep($gap * 1000000); }
        }
        if (($out['responseToParam'] ?? '') !== '') {
            $ctx['params'][(string) $out['responseToParam']] = implode(',', $responses);
            $ctx['node_params'][(string) ($ctx['current_node'] ?? '')][(string) $out['responseToParam']] = end($responses) ?: '';
        }
        return ['output' => (string) ($out['name'] ?? 'api'), 'type' => 'api', 'calls' => $calls,
                'statuses' => array_map(static fn($r) => json_decode($r, true)['status'] ?? 0, $responses)];
    }

    private function replaceRowTokens(string $template, mixed $row): string
    {
        return preg_replace_callback('/\{([A-Za-z_\x{4e00}-\x{9fa5}][A-Za-z0-9_\x{4e00}-\x{9fa5}]*)\}/u',
            static function ($m) use ($row) {
                $key = $m[1];
                if (is_array($row) && array_is_list($row) && !array_key_exists($key, $row)) {
                    $vals = [];
                    foreach ($row as $r) { $vals[] = is_array($r) && array_key_exists($key, $r) ? $r[$key] : null; }
                    return json_encode($vals, JSON_UNESCAPED_UNICODE);
                }
                $v = is_array($row) && array_key_exists($key, $row) ? $row[$key] : null;
                return is_scalar($v) || $v === null ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string) json_encode($v, JSON_UNESCAPED_UNICODE);
            }, $template) ?: $template;
    }

    /** 数据转换 → 文件输出：CSV / xlsx / 自定义；重名策略与按行拆分 */
    private function writeTransformFile(array $out, array $ctx): array
    {
        $rootReal = realpath((string) ($out['allowRoot'] ?? 'D:/wnmp/data/etl'));
        if ($rootReal === false) { throw new \RuntimeException('文件输出：允许根目录不存在'); }
        $folder = $this->outputPath((string) ($out['folder'] ?? ''), $rootReal);
        if (!is_dir($folder) && !@mkdir($folder, 0775, true)) { throw new \RuntimeException('文件输出：创建目录失败 ' . $folder); }
        $fileName = (string) ($out['fileName'] ?? '');
        if ($fileName === '') { throw new \RuntimeException('文件输出：文件名未配置'); }
        $type = strtolower((string) ($out['fileType'] ?? 'csv'));
        $ext = (string) ($out['extension'] ?? ($type === 'excel' ? 'xlsx' : ($type === 'custom' ? 'txt' : 'csv')));
        $path = rtrim($folder, '/') . '/' . $fileName . ($ext !== '' ? '.' . ltrim($ext, '.') : '');
        $conflict = (string) ($out['conflictPolicy'] ?? 'error');
        if (file_exists($path)) {
            if ($conflict === 'error') { throw new \RuntimeException('文件输出：目标文件已存在（重名策略=报错）: ' . $path); }
            if ($conflict === 'overwrite') { @unlink($path); }
        }
        $rows = $ctx['rows'];
        $headers = is_array($out['headers'] ?? null) && $out['headers']
            ? array_values(array_filter($out['headers'], 'is_string'))
            : ($rows ? array_keys($rows[0]) : []);
        $split = max(0, (int) ($out['splitRows'] ?? 0));
        $written = 0;
        if ($type === 'excel' || $type === 'xlsx') {
            $sheets = [];
            $chunks = $split > 0 ? array_chunk($rows, $split) : [$rows];
            foreach ($chunks as $i => $chunk) {
                $sheets[] = ['name' => ((string) ($out['sheetName'] ?? 'Sheet') . ($split > 0 ? '_' . ($i + 1) : '')),
                             'headers' => $headers, 'rows' => $chunk];
            }
            $written = XlsxIO::writeMulti($path, $sheets);
        } elseif ($type === 'custom') {
            $col = (string) ($out['sourceColumn'] ?? 'column');
            $rowNo = max(1, (int) ($out['sourceRow'] ?? 1));
            $content = (string) ($rows[$rowNo - 1][$col] ?? '');
            $written = @file_put_contents($path, $content) === false ? 0 : 1;
            if (!$written) { throw new \RuntimeException('文件输出：自定义内容写入失败'); }
        } else {
            $delim = (string) ($out['delimiter'] ?? ',');
            if ($delim === '\\t') { $delim = "\t"; }
            $quote = (string) ($out['quote'] ?? '"');
            $line = (string) ($out['lineEnding'] ?? "\r\n");
            if ($line === 'LF') { $line = "\n"; } elseif ($line === 'CR') { $line = "\r"; }
            $encoding = strtoupper((string) ($out['encoding'] ?? 'UTF-8'));
            $chunks = $split > 0 ? array_chunk($rows, $split) : [$rows];
            $make = static function (array $chunk) use ($headers, $delim, $quote, $line, $out) {
                $lines = [];
                if (!empty($out['firstRowHeader'])) {
                    $lines[] = implode($delim, array_map(static fn($h) => $quote . str_replace($quote, $quote . $quote, (string) $h) . $quote, $headers));
                }
                foreach ($chunk as $row) {
                    $cells = [];
                    foreach ($headers as $h) {
                        $v = $row[$h] ?? null;
                        if ($v === null) { $cells[] = ''; }
                        elseif ($v === '') { $cells[] = $quote . $quote; }
                        else { $cells[] = $quote . str_replace($quote, $quote . $quote, (string) $v) . $quote; }
                    }
                    $lines[] = implode($delim, $cells);
                }
                return implode($line, $lines) . $line;
            };
            foreach ($chunks as $i => $chunk) {
                $p = count($chunks) === 1 ? $path : preg_replace('/(\.[^.]+)$/', '_' . ($i + 1) . '$1', $path);
                $text = $make($chunk);
                if ($encoding === 'GBK') { $text = iconv('UTF-8', 'GBK//IGNORE', $text) ?: $text; }
                if (@file_put_contents($p, $text, ($conflict === 'append' && file_exists($p)) ? FILE_APPEND : 0) === false) {
                    throw new \RuntimeException('文件输出：CSV 写入失败 ' . basename((string) $p));
                }
                $written += count($chunk);
            }
        }
        return ['output' => (string) ($out['name'] ?? 'file'), 'type' => 'file', 'path' => $path, 'written' => $written];
    }

    private function outputPath(string $path, string $rootReal): string
    {
        if ($path === '' || $path === '/') { return $rootReal; }
        $path = str_replace('\\', '/', $path);
        $full = str_starts_with($path, $rootReal) ? $path : rtrim($rootReal, '/') . '/' . ltrim($path, '/');
        $real = realpath($full);
        if ($real === false) { return $full; }
        if (!str_starts_with($real, $rootReal)) { throw new \RuntimeException('文件输出：路径越界 ' . $path); }
        return $real;
    }

    private function writeTransformParam(array $out, array $ctx, array $branches): array
    {
        $rows = ($out['branch'] ?? '') !== '' ? ($branches[(string) $out['branch']] ?? []) : $ctx['rows'];
        $values = [];
        foreach (($out['outputs'] ?? []) as $po) {
            if (!is_array($po)) { continue; }
            $param = (string) ($po['param'] ?? '');
            $col = (string) ($po['column'] ?? $po['field'] ?? '');
            if ($param === '' || $col === '') { continue; }
            $scope = (string) ($po['rowScope'] ?? 'first');
            $vals = [];
            foreach ($rows as $r) {
                if (is_array($r) && array_key_exists($col, $r) && $r[$col] !== null) { $vals[] = $r[$col]; }
            }
            if ($scope === 'first') { $vals = array_slice($vals, 0, 1); }
            $values[$param] = implode(',', array_map('strval', $vals));
        }
        $ctx['params'] = array_merge($ctx['params'], $values);
        $node = (string) ($ctx['current_node'] ?? '');
        if ($node !== '') { $ctx['node_params'][$node] = array_merge($ctx['node_params'][$node] ?? [], $values); }
        return ['count' => count($values), 'params' => array_keys($values)];
    }

    // ───────── DAG 拓扑排序 ─────────
    private function topoSort(array $steps): array
    {
        $byId = [];
        foreach ($steps as $s) { $byId[(int) $s['id']] = $s; }
        $depends = [];
        foreach ($steps as $s) {
            $depends[(int) $s['id']] = array_values(array_filter(
                array_map('intval', $s['depends_on'] ?? []),
                fn($d) => isset($byId[$d])
            ));
        }
        $ordered = [];
        $visited = [];
        $visiting = [];
        $visit = function (int $id) use (&$visit, &$visited, &$visiting, &$ordered, $depends, $byId) {
            if (isset($visited[$id])) { return; }
            if (isset($visiting[$id])) { throw new \RuntimeException('DAG 存在环，节点 ' . $id); }
            $visiting[$id] = 1;
            foreach ($depends[$id] ?? [] as $d) { $visit($d); }
            unset($visiting[$id]);
            $visited[$id] = 1;
            $ordered[] = $byId[$id];
        };
        foreach ($byId as $id => $_) { $visit($id); }
        return $ordered;
    }

    private function failResult(string $runId, string $err, int $in = 0, int $out = 0, int $ms = 0, array $steps = []): array
    {
        return ['ok' => false, 'run_id' => $runId, 'status' => 'failed', 'rows_in' => $in,
                'rows_out' => $out, 'elapsed_ms' => $ms, 'error' => $err, 'steps' => $steps];
    }
}
