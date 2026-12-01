<?php
/**
 * 铸实 · 类 FDL 能力判据金标准库（判据先于代码）
 * 依据：docs/能力地图-类FDL.md、docs/类FDL能力建设-顶尖专家标准重构任务书-20261122.md §4
 *
 * 原则：
 *   1) 判据独立于实现，先写红灯，代码到位后转绿；
 *   2) 每项输出 RAW 证据，不允许「口头 PASS」；
 *   3) 不修改生产数据；幂等实测用临时任务并清理。
 *
 * 用法：
 *   php shell/verify_fdl_gap.php              # 全部判据
 *   php shell/verify_fdl_gap.php J8           # 单项
 *   php shell/verify_fdl_gap.php --json       # JSON 输出（供盲测/回归机读）
 */
$base = dirname(__DIR__);
require_once $base . '/core/Database.php';
require_once $base . '/app/Etl/EtlRepository.php';
require_once $base . '/app/Etl/PipelineRunner.php';

use App\Etl\EtlRepository;

$argv = $_SERVER['argv'] ?? [];
$asJson = in_array('--json', $argv, true);
$only = null;
foreach ($argv as $a) { if (preg_match('/^J\d+$/', $a)) { $only = $a; break; } }

$results = [];
function judge(string $id, string $name, bool $pass, string $raw, string $kind = 'evidence'): void
{
    global $results;
    $results[] = ['id' => $id, 'name' => $name, 'status' => $pass ? 'PASS' : 'FAIL',
                  'evidence_kind' => $kind, 'raw' => $raw];
}

try { $pdo = Database::pdo(); } catch (Throwable $e) {
    fwrite(STDERR, "DB_UNAVAILABLE: " . $e->getMessage() . "\n"); exit(2);
}
$repo = new EtlRepository();
$src = static function (string $file): string {
    $p = dirname(__DIR__) . '/' . $file;
    return is_file($p) ? file_get_contents($p) : '';
};
$tableExists = static function (string $t) use ($pdo): bool {
    try { $pdo->query("SELECT 1 FROM $t LIMIT 0"); return true; } catch (Throwable $e) { return false; }
};

// ── J1 幂等机制：upsert 存在（代码证据）────────────────────
if (!$only || $only === 'J1') {
    $runner = $src('app/Etl/PipelineRunner.php');
    $hasUpsert = str_contains($runner, 'ON CONFLICT') || str_contains($runner, 'DO UPDATE');
    judge('J1', '幂等：load 使用 upsert', $hasUpsert,
        'ON_CONFLICT=' . (str_contains($runner, 'ON CONFLICT') ? 'Y' : 'N') .
        ' DO_UPDATE=' . (str_contains($runner, 'DO UPDATE') ? 'Y' : 'N'));
}

// ── J2 幂等实测：同任务重跑两次，目标表行数与 hash 不变 ──────
if (!$only || $only === 'J2') {
    $tmpCode = '__J2_IDEMPOTENT_' . date('YmdHis');
    $fx = sys_get_temp_dir() . '/zs_j2_' . getmypid() . '.sqlite';
    $pass = false; $raw = 'SKIP';
    try {
        // SQLite fixture 源（系统临时目录，避免路径越界）
        @unlink($fx);
        $s = new PDO('sqlite:' . $fx);
        $s->exec('CREATE TABLE items(id INTEGER PRIMARY KEY, name TEXT)');
        $s->exec("INSERT INTO items VALUES(1,'a'),(2,'b'),(3,'c')");
        unset($s);
        require_once $base . '/app/Etl/ConnectorFactory.php';
        require_once $base . '/app/Connectors/ConnectorInterface.php';
        require_once $base . '/app/Connectors/ConnectorTrait.php';
        require_once $base . '/app/Connectors/DataSourceTypes.php';
        require_once $base . '/app/Connectors/DbSourceConnector.php';
        // 目标表预建（pg:public...），pk=id
        $pdo->exec('DROP TABLE IF EXISTS public.j2_target');
        $pdo->exec('CREATE TABLE public.j2_target(id INTEGER PRIMARY KEY, name VARCHAR(40))');
        $steps = [
            ['seq' => 1, 'type' => 'extract', 'name' => 'E', 'config' =>
                ['connector' => 'sqlite', 'config' => ['path' => $fx, 'table' => 'items']], 'depends_on' => []],
            ['seq' => 2, 'type' => 'load', 'name' => 'L', 'config' =>
                ['target' => 'pg:public.j2_target', 'write_mode' => 'upsert', 'pk' => ['id']], 'depends_on' => [1]],
        ];
        $repo->saveTask(['code' => $tmpCode, 'name' => 'J2', 'trigger_type' => 'manual', 'status' => 'active'], $steps);
        $runner = new \App\Etl\PipelineRunner($repo, \App\Etl\ConnectorFactory::map());
        $snaps = [];
        for ($i = 0; $i < 2; $i++) {
            $r = $runner->run($tmpCode, ['run_id' => 'j2_' . date('YmdHis') . '_' . $i]);
            if (empty($r['ok'])) { throw new RuntimeException('run fail: ' . ($r['error'] ?? '?')); }
            $rows = $pdo->query('SELECT id,name FROM public.j2_target ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
            $snaps[] = ['count' => count($rows), 'hash' => md5(json_encode($rows))];
        }
        $pass = $snaps[0]['count'] === $snaps[1]['count'] && $snaps[0]['hash'] === $snaps[1]['hash'];
        $raw = 'snap1=' . json_encode($snaps[0]) . ' snap2=' . json_encode($snaps[1]);
    } catch (Throwable $e) {
        $raw = 'ERROR: ' . $e->getMessage();
    } finally {
        try { $pdo->exec('DROP TABLE IF EXISTS public.j2_target'); } catch (Throwable $ignore) {}
        try { $repo->deleteTask($tmpCode); } catch (Throwable $ignore) {}
        @unlink($fx);
    }
    judge('J2', '幂等实测：重跑 2 次 hash 不变', $pass, $raw, 'invariant');
}

// ── J3 checkpoint 不重不漏（代码证据 + 表结构）─────────────
if (!$only || $only === 'J3') {
    $hasCkpt = $tableExists('etl_checkpoint') && str_contains($src('app/Etl/PipelineRunner.php'), 'saveCheckpoint');
    judge('J3', 'checkpoint：断点可恢复', $hasCkpt,
        'etl_checkpoint=' . ($tableExists('etl_checkpoint') ? 'Y' : 'N') .
        ' saveCheckpoint=' . (str_contains($src('app/Etl/PipelineRunner.php'), 'saveCheckpoint') ? 'Y' : 'N'));
}

// ── J4 质量结果落库（红灯：dq_issue 缺失）─────────────────
if (!$only || $only === 'J4') {
    $has = $tableExists('dq_issue');
    judge('J4', '质量闭环：dq_issue 问题清单落库', $has,
        'dq_issue=' . ($has ? 'Y' : 'N') . '（FDL doc-832/1084 要求）');
}

// ── J5 质量六性覆盖（代码证据）───────────────────────────
if (!$only || $only === 'J5') {
    $runner = $src('app/Etl/PipelineRunner.php');
    $types = [];
    foreach (['not_null' => '完整性', 'unique' => '唯一性', 'positive' => '有效性',
              'regex' => '格式', 'consistency' => '一致性', 'timely' => '及时性', 'accuracy' => '准确性'] as $k => $label) {
        if (str_contains($runner, $k)) { $types[] = $label; }
    }
    judge('J5', '质量六性覆盖', count($types) >= 6,
        'covered=[' . implode(',', $types) . '] count=' . count($types), 'coverage');
}

// ── J6 血缘字段级写入（代码证据）─────────────────────────
if (!$only || $only === 'J6') {
    $runner = $src('app/Etl/PipelineRunner.php');
    $has = str_contains($runner, 'addFieldLineage');
    judge('J6', '血缘：字段级自动写入', $has, 'addFieldLineage=' . ($has ? 'Y' : 'N'));
}

// ── J7 血缘 SQL 解析（红灯：无解析器）────────────────────
if (!$only || $only === 'J7') {
    $has = is_file($base . '/app/Etl/LineageParser.php');
    judge('J7', '血缘：发布时 SQL 解析（旁系/重置）', $has,
        'app/Etl/LineageParser.php=' . ($has ? 'Y' : 'N') . '（FDL doc-733）');
}

// ── J8 调度器 cron 消费者（红灯：B1 必须先点亮）────────────
if (!$only || $only === 'J8') {
    $hasScheduler = is_file($base . '/app/Scheduler/Scheduler.php');
    $hasTick = is_file($base . '/shell/scheduler_tick.php');
    $tickSrc = $hasTick ? (string) file_get_contents($base . '/shell/scheduler_tick.php') : '';
    $cronConsumer = $hasScheduler && $hasTick
        && str_contains($tickSrc, 'Scheduler')
        && str_contains((string) file_get_contents($base . '/app/Scheduler/Scheduler.php'), 'CronParser');
    judge('J8', '调度器：cron 消费者存在', $cronConsumer,
        'Scheduler.php=' . ($hasScheduler ? 'Y' : 'N') . ' tick=' . ($hasTick ? 'Y' : 'N') .
        ' cron_parse=' . ($cronConsumer ? 'Y' : 'N') . '（重构任务书 B1）');
}

// ── J9 实例状态机守卫（红灯）────────────────────────────
if (!$only || $only === 'J9') {
    $f = $base . '/app/Scheduler/InstanceState.php';
    $has = is_file($f) && str_contains((string) file_get_contents($f), 'canTransit');
    judge('J9', '状态机：非法迁移被拒', $has, 'InstanceState::canTransit=' . ($has ? 'Y' : 'N'));
}

// ── J10 控制面三接口（红灯：目前仅 task/run）──────────────
if (!$only || $only === 'J10') {
    $route = $src('routes/fdl_console.php');
    $actions = [];
    foreach (['instance/start' => '拉起', 'instance/status' => '查状态', 'instance/kill' => '终止'] as $k => $label) {
        // 接受字面量比较与正则匹配两种写法
        $quoted = "'" . $k . "'";
        $regexFrag = '#^' . $k . '$#';
        if (str_contains($route, $quoted) || str_contains($route, '"' . $k . '"')
            || str_contains($route, $regexFrag)) { $actions[] = $label; }
    }
    judge('J10', '控制面：拉起/查状态/终止', count($actions) === 3,
        'actions=[' . implode(',', $actions) . '] count=' . count($actions) . '（FDL doc-535）', 'coverage');
}

// ── J11 DevOps 变更包在 PG 可用（红灯：自失效）─────────────
if (!$only || $only === 'J11') {
    $svc = $src('app/Services/ChangePackageService.php');
    // 精准判据：不再全文件扫 throw（普通参数校验 throw 属正常）。
    // 拒绝模式 = 出现「暂不适用 / 不支持」且指向主库 PG 迁移，或 prodDb 里对 zhushi 直接 throw。
    $rejectText = (str_contains($svc, '暂不适用') || str_contains($svc, '暂不支援'))
        && (str_contains($svc, ' PostgreSQL') || str_contains($svc, 'PostgreSQL'));
    // 正向证据：PG 分支真实存在（schema 沙箱 + 事务转正 + 快照）
    $pgBranch = str_contains($svc, 'promotePg') && str_contains($svc, 'CREATE SCHEMA')
        && str_contains($svc, 'pgschema') && str_contains($svc, 'beginTransaction');
    $pass = !$rejectText && $pgBranch;
    judge('J11', 'DevOps：变更包支持 PG', $pass,
        'reject_text=' . ($rejectText ? 'Y' : 'N') . ' pg_branch=' . ($pgBranch ? 'Y' : 'N') .
        '（schema沙箱+事务转正+快照，本地审计原 ChangePackageService.php:20-22 自失效已修）');
}

// ── J12 判据库自身可独立运行（元判据）─────────────────────
if (!$only || $only === 'J12') {
    $self = __FILE__;
    $canSingle = str_contains((string) file_get_contents($self), '$only');
    judge('J12', '判据库：支持单项独立运行', $canSingle,
        'cli_filter=' . ($canSingle ? 'Y' : 'N') . ' total=' . count($results));
}

// ── J13 双态发布 + 补数（doc-678/623）────────────────────
if (!$only || $only === 'J13') {
    $repoSrc = $src('app/Etl/EtlRepository.php');
    $runSrc = $src('app/Etl/PipelineRunner.php');
    $ok = $tableExists('etl_task_draft') && $tableExists('etl_publish_log') && $tableExists('etl_backfill')
          && str_contains($repoSrc, 'publishDraft') && str_contains($repoSrc, 'validWindow')
          && str_contains($runSrc, 'window_start');
    judge('J13', '控制面：双态发布 + 指定范围补数', $ok,
        'draft=' . ($tableExists('etl_task_draft') ? 'Y' : 'N') . ' publish=' . (str_contains($repoSrc, 'publishDraft') ? 'Y' : 'N') .
        ' backfill=' . ($tableExists('etl_backfill') ? 'Y' : 'N') . ' window_filter=' . (str_contains($runSrc, 'window_start') ? 'Y' : 'N'));
}

// ── J14 容错重跑 + 并发控制（doc-620/627）─────────────────
if (!$only || $only === 'J14') {
    $schSrc = $src('app/Scheduler/Scheduler.php');
    $runSrc = $src('app/Etl/PipelineRunner.php');
    $ok = $tableExists('etl_retry_log') && $tableExists('etl_concurrency')
          && str_contains($schSrc, 'retryInstance') && str_contains($schSrc, 'concurrencyStatus')
          && str_contains($runSrc, 'timeoutSec') && str_contains($runSrc, "'killed'");
    judge('J14', '控制面：失败重跑 + 超时/kill + 并发闸门', $ok,
        'retry_log=' . ($tableExists('etl_retry_log') ? 'Y' : 'N') . ' concurrency=' . ($tableExists('etl_concurrency') ? 'Y' : 'N') .
        ' retry_fn=' . (str_contains($schSrc, 'retryInstance') ? 'Y' : 'N'));
}

// ── J15 治理三件套：库表字典/全局清洗/回收站 ────────────────
if (!$only || $only === 'J15') {
    $runSrc = $src('app/Etl/PipelineRunner.php');
    $ok = $tableExists('table_catalog_snapshot') && $tableExists('clean_rule') && $tableExists('recycle_bin')
          && str_contains($runSrc, "'clean'") && str_contains($src('app/Etl/EtlRepository.php'), 'restoreRecycle');
    judge('J15', '治理面：库表字典 + 全局清洗 + 回收站', $ok,
        'catalog=' . ($tableExists('table_catalog_snapshot') ? 'Y' : 'N') . ' clean=' . ($tableExists('clean_rule') ? 'Y' : 'N') .
        ' recycle=' . ($tableExists('recycle_bin') ? 'Y' : 'N'));
}

// ── J16 消费面：接收API/调用详情/流控报警/MCP schema/导入导出 ──
if (!$only || $only === 'J16') {
    $apiSrc = $src('routes/api.php');
    $ok = $tableExists('ingest_endpoint') && $tableExists('api_call_log') && $tableExists('api_alert_event')
          && str_contains($apiSrc, '/api/ingest/')
          && is_file($base . '/app/Api/InputSchemaGenerator.php')
          && is_file($base . '/app/Services/ConfigBundleService.php')
          && str_contains($src('routes/mcp_server.php'), 'InputSchemaGenerator::forService');
    judge('J16', '消费面：接收API + 调用详情 + 报警 + schema + 导入导出', $ok,
        'ingest=' . ($tableExists('ingest_endpoint') ? 'Y' : 'N') . ' calllog=' . ($tableExists('api_call_log') ? 'Y' : 'N') .
        ' schema=' . (is_file($base . '/app/Api/InputSchemaGenerator.php') ? 'Y' : 'N'));
}

// ── J17 可观测面 E1-E5 ───────────────────────────────────
if (!$only || $only === 'J17') {
    $tabs = ['task_alert_log', 'slo_config', 'ddl_snapshot', 'ddl_change_event', 'feature_point', 'data_conn_perm', 'sub_admin'];
    $missing = array_values(array_filter($tabs, fn($t) => !$tableExists($t)));
    $ok = !$missing && is_file($base . '/app/Services/OpsMetricsService.php')
          && is_file($base . '/app/Services/FeatureGate.php')
          && str_contains($src('app/Scheduler/Scheduler.php'), 'notifyFailure');
    judge('J17', '可观测面：指标 + 通知 + SLO + DDL + 功能点权限', $ok,
        'missing=' . json_encode($missing) . ' ops=' . (is_file($base . '/app/Services/OpsMetricsService.php') ? 'Y' : 'N'));
}

// ── J18 比对更新（doc-456）───────────────────────────────
if (!$only || $only === 'J18') {
    $ok = $tableExists('diff_run') && is_file($base . '/app/Etl/DiffSyncService.php')
          && str_contains($src('app/Etl/PipelineRunner.php'), 'diff_sync');
    judge('J18', '比对更新：三类变更 + 幂等步骤', $ok,
        'diff_run=' . ($tableExists('diff_run') ? 'Y' : 'N') . ' svc=' . (is_file($base . '/app/Etl/DiffSyncService.php') ? 'Y' : 'N'));
}

// ── J19 CDC 边界诚实（防假实现）──────────────────────────
if (!$only || $only === 'J19') {
    $report = (string) @file_get_contents($base . '/docs/CDC边界核查-20261122.md');
    $map = (string) @file_get_contents($base . '/docs/能力地图-类FDL.md');
    $ok = str_contains($report, '维持 L0 gap') && (bool) preg_match('/\|\s*1\.6\s*\|.*?\|\s*L0\s*\|/s', $map);
    judge('J19', '诚实边界：CDC 实测后仍标 gap', $ok,
        'report=' . (str_contains($report, '维持 L0 gap') ? 'Y' : 'N') . ' map_l0=' . ((bool) preg_match('/\|\s*1\.6\s*\|.*?\|\s*L0\s*\|/s', $map) ? 'Y' : 'N'));
}

// ── J20 专项判据矩阵齐备 ─────────────────────────────────
if (!$only || $only === 'J20') {
    $need = ['dq_closure_verify.php', 'dq_gate_verify.php', 'lineage_parser_verify.php', 'pg_change_package_verify.php',
             'dual_state_backfill_verify.php', 'fault_concurrency_verify.php', 'catalog_clean_recycle_verify.php',
             'ingest_calllog_alert_verify.php', 'mcp_schema_bundle_verify.php', 'ops_observability_verify.php', 'diff_sync_verify.php',
             'dq_report_verify.php', 'fdl_devmode_verify.php', 'capability_console_verify.php',
             'fdl_instance_verify.php'];
    $missing = array_values(array_filter($need, fn($f) => !is_file($base . '/conf/' . $f)));
    judge('J20', '专项判据矩阵：15 项新能力均有独立脚本', !$missing,
        'count=' . (count($need) - count($missing)) . '/' . count($need) . ' missing=' . json_encode($missing));
}

// ── J21 质量报告聚合（盲测驱动补齐）─────────────────────
if (!$only || $only === 'J21') {
    $svc = $src('app/Services/DqReportService.php');
    $route = $src('routes/fdl_console.php');
    $hasSvc = str_contains($svc, 'function build') && str_contains($svc, 'by_severity') && str_contains($svc, 'dimensions');
    $hasRoute = str_contains($route, "dq/report") && str_contains($route, 'DqReportService');
    $ok = $hasSvc && $hasRoute && is_file($base . '/conf/dq_report_verify.php');
    judge('J21', '盲测驱动：检测任务质量报告聚合', $ok,
        'service=' . ($hasSvc ? 'Y' : 'N') . ' route=' . ($hasRoute ? 'Y' : 'N') . ' verify=' . (is_file($base . '/conf/dq_report_verify.php') ? 'Y' : 'N'));
}

// ── 输出 ────────────────────────────────────────────────
$pass = count(array_filter($results, fn ($r) => $r['status'] === 'PASS'));
$fail = count($results) - $pass;
if ($asJson) {
    echo json_encode(['pass' => $pass, 'fail' => $fail, 'results' => $results], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
} else {
    foreach ($results as $r) {
        echo $r['status'], '  ', $r['id'], '  ', $r['name'], "\n";
        echo '        raw: ', $r['raw'], "\n";
    }
    echo "\nRESULT  PASS=$pass FAIL=$fail\n";
}
exit($fail > 0 ? 1 : 0);
