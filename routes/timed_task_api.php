<?php
/* ═══════════════════════════════════════════════════════════
   GF06 定时数据开发台 · API（仿 FDL doc-view-5）
   GET  /api/timed-task/meta | /categories | /flows?category=&q=
        /flow/{code} | /runs?code= | /node-types
   POST /category/save|delete  /flow/save|draft/save|publish|delete|toggle|run|schedule
   执行底座完全复用 GF01：EtlRepository / PipelineRunner / Scheduler / CronParser
   流程分类独立存 etl_flow_category + etl_flow_ref，不侵入 etl_task
   ═══════════════════════════════════════════════════════════ */
if (!function_exists('steps_ok')) {
    function steps_ok(array $steps): bool
    {
        foreach ($steps as $st) {
            if (!isset($st['seq'], $st['type']) || !is_array($st['config'] ?? null)) { return false; }
        }
        return true;
    }
}

if (!str_starts_with((string) $path, '/api/timed-task/')) { /* 非本路由放行 */ } else {
    require_once __DIR__ . '/../core/Database.php';
    require_once __DIR__ . '/../app/Etl/EtlRepository.php';
    require_once __DIR__ . '/../app/Etl/ConnectorFactory.php';
    require_once __DIR__ . '/../app/Etl/PipelineRunner.php';
    require_once __DIR__ . '/../app/Scheduler/CronParser.php';
    require_once __DIR__ . '/../app/Scheduler/Scheduler.php';

    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $admin = in_array($me['role'] ?? '', ['admin'], true)
        || in_array('admin', (array) ($me['roles'] ?? []), true);
    $pdo = Database::pdo();
    $repo = new \App\Etl\EtlRepository();
    $body = json_decode((string) file_get_contents('php://input'), true) ?: [];
    $sub = substr((string) $path, strlen('/api/timed-task/'));

    // FDL doc-view-5 §2.2 节点分类（与 assets/dag-designer.js TYPES 对齐，供页面说明用）
    $NODE_TYPES = [
        '通用' => [
            ['type' => 'data_sync', 'name' => '数据同步', 'desc' => '从源端取数并写入目标端（DB / API / 数据集三类来源）'],
            ['type' => 'transform', 'name' => '字段转换(旧)', 'desc' => '兼容旧任务的字段映射'],
            ['type' => 'data_transform', 'name' => '数据转换', 'desc' => '多算子数据流：输入→转换→分发/输出（文件/API/DB/参数）'],
            ['type' => 'extract',   'name' => '数据抽取', 'desc' => '从已注册数据源抽取（兼容旧任务）'],
        ],
        '脚本' => [
            ['type' => 'sql_script', 'name' => 'SQL 脚本', 'desc' => '在目标库执行 SQL 语句'],
            ['type' => 'script',     'name' => '内存脚本', 'desc' => '对内存行集做轻量处理'],
        ],
        '流程控制' => [
            ['type' => 'param_assignment', 'name' => '参数赋值', 'desc' => '用上游结果承载参数，供下游 ${参数} 引用'],
            ['type' => 'condition',        'name' => '条件分支', 'desc' => '按条件决定下游走向'],
            ['type' => 'loop',             'name' => '循环容器', 'desc' => '遍历上游输出或参数集合'],
            ['type' => 'virtual',          'name' => '虚拟节点', 'desc' => '多支路汇聚'],
            ['type' => 'invoke_task',      'name' => '调用定时任务', 'desc' => '跨任务编排依赖'],
            ['type' => 'notify',           'name' => '消息通知', 'desc' => '按调度结果通知指定对象'],
        ],
        '其他' => [
            ['type' => 'dq',      'name' => '质量断言', 'desc' => '字段级质量规则与门禁'],
            ['type' => 'load',    'name' => '数据装载', 'desc' => '落库写入（upsert / delete）'],
            ['type' => 'comment', 'name' => '备注说明', 'desc' => '为任务或节点添加说明'],
        ],
    ];

    /** 流程归属 upsert（不触碰 etl_task 表结构） */
    $bindFlow = function (string $taskCode, string $categoryCode) use ($pdo): bool {
        if ($taskCode === '' || $categoryCode === '') { return false; }
        $exists = $pdo->prepare('SELECT 1 FROM etl_flow_category WHERE code=?');
        $exists->execute([$categoryCode]);
        if (!$exists->fetchColumn()) { return false; }
        return (bool) $pdo->prepare('INSERT INTO etl_flow_ref(task_code,category_code) VALUES(?,?)
                    ON CONFLICT (task_code) DO UPDATE SET category_code=EXCLUDED.category_code')
            ->execute([$taskCode, $categoryCode]);
    };

    // ── GET 读 ──
    if ($method === 'GET') {
        if ($sub === 'meta') {
            $cats = $pdo->query('SELECT c.*, (SELECT COUNT(*) FROM etl_flow_ref r WHERE r.category_code=c.code) AS flow_count
                                 FROM etl_flow_category c ORDER BY c.sort, c.code')->fetchAll(PDO::FETCH_ASSOC);
            $totalFlows = (int) $pdo->query('SELECT COUNT(*) FROM etl_flow_ref')->fetchColumn();
            $active = (int) $pdo->query("SELECT COUNT(*) FROM etl_task WHERE status='active'")->fetchColumn();
            $drafts = (int) $pdo->query("SELECT COUNT(*) FROM etl_task_draft WHERE status='draft'")->fetchColumn();
            json_out(['ok' => true, 'data' => [
                'app' => 'GF06', 'categories' => $cats,
                'stats' => ['flows' => $totalFlows, 'active' => $active, 'drafts' => $drafts],
                'node_groups' => array_keys($NODE_TYPES),
            ]]);
        } elseif ($sub === 'categories') {
            $rows = $pdo->query('SELECT c.*, (SELECT COUNT(*) FROM etl_flow_ref r WHERE r.category_code=c.code) AS flow_count
                                 FROM etl_flow_category c ORDER BY c.sort, c.code')->fetchAll(PDO::FETCH_ASSOC);
            json_out(['ok' => true, 'data' => $rows]);
        } elseif ($sub === 'node-types') {
            json_out(['ok' => true, 'data' => $NODE_TYPES]);
        } elseif ($sub === 'flows') {
            $cat = trim((string) ($_GET['category'] ?? ''));
            $q = trim((string) ($_GET['q'] ?? ''));
            $where = []; $args = [];
            if ($cat !== '' && $cat !== '__all__') { $where[] = 'r.category_code=?'; $args[] = $cat; }
            if ($q !== '') { $where[] = '(t.code ILIKE ? OR t.name ILIKE ?)'; $args[] = "%$q%"; $args[] = "%$q%"; }
            // SQLite/PG 兼容：ILIKE 由 PdoCompat 转译；无分类归属的任务归入 __ungrouped__
            $sql = 'SELECT t.code,t.name,t.status,t.trigger_type,t.cron,t.version,t.updated_at,
                           r.category_code,c.name AS category_name,c.icon AS category_icon,c.color AS category_color,
                           (SELECT COUNT(*) FROM etl_step s WHERE s.task_id=t.id) AS step_count,
                           (SELECT COUNT(*) FROM etl_run n WHERE n.task_id=t.id) AS run_count,
                           (SELECT status FROM etl_task_draft d WHERE d.task_code=t.code) AS draft_status
                    FROM etl_task t
                    LEFT JOIN etl_flow_ref r ON r.task_code=t.code
                    LEFT JOIN etl_flow_category c ON c.code=r.category_code'
                    . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
                    . ' ORDER BY COALESCE(c.sort,999), t.code';
            try {
                $st = $pdo->prepare($sql); $st->execute($args); $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            } catch (\Throwable $e) {
                // 回退：老库无 ILIKE 时退化成 LIKE
                $sql2 = str_replace('ILIKE', 'LIKE', $sql);
                $st = $pdo->prepare($sql2); $st->execute($args); $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            }
            json_out(['ok' => true, 'data' => $rows]);
        } elseif (preg_match('#^flow/([A-Za-z0-9_.-]{1,64})$#', $sub, $m)) {
            $t = $repo->getTask($m[1]);
            if (!$t) { json_out(['ok' => false, 'error' => '流程不存在']); }
            $q = $pdo->prepare('SELECT r.category_code,c.name AS category_name,c.icon AS category_icon
                                FROM etl_flow_ref r LEFT JOIN etl_flow_category c ON c.code=r.category_code
                                WHERE r.task_code=?');
            $q->execute([$m[1]]);
            $ref = $q->fetch(PDO::FETCH_ASSOC) ?: [];
            json_out(['ok' => true, 'data' => [
                'task' => $t,
                'steps' => $repo->getSteps((int) $t['id']),
                'draft' => $repo->getDraft($m[1]),
                'category_code' => $ref['category_code'] ?? '',
                'category_name' => $ref['category_name'] ?? '',
                'category_icon' => $ref['category_icon'] ?? '',
            ]]);
        } elseif ($sub === 'runs') {
            $code = trim((string) ($_GET['code'] ?? ''));
            $t = $code !== '' ? $repo->getTask($code) : null;
            $tid = ($code !== '' && !$t) ? 0 : ($t ? (int) $t['id'] : null);
            json_out(['ok' => true, 'data' => $tid === 0 ? [] : $repo->listRuns($tid, 30)]);
        } else {
            json_out(['ok' => false, 'error' => '未知读取路径']);
        }
        exit;
    }

    // ── POST 写：admin-only ──
    if (!$admin) { json_out(['ok' => false, 'error' => ['code' => 'DENY']]); }

    try {
        if ($sub === 'category/save') {
            $code = strtoupper(trim((string) ($body['code'] ?? '')));
            $name = trim((string) ($body['name'] ?? ''));
            if (!preg_match('/^[A-Z][A-Z0-9_.-]{1,39}$/', $code)) {
                json_out(['ok' => false, 'error' => '分类 code 须以大写字母开头，2-40 位字母数字下划线点横线']);
            }
            if ($name === '') { json_out(['ok' => false, 'error' => '分类名称必填']); }
            $old = $pdo->prepare('SELECT code FROM etl_flow_category WHERE code=?');
            $old->execute([$code]);
            $isNew = !$old->fetchColumn();
            $args = [$name, (string) ($body['icon'] ?? '📁'), (string) ($body['color'] ?? '#2563eb'),
                     (int) ($body['sort'] ?? 50), (string) ($body['description'] ?? ''), $code];
            if ($isNew) {
                $ok = $pdo->prepare('INSERT INTO etl_flow_category(name,icon,color,sort,description,builtin,code)
                                     VALUES(?,?,?,?,?,0,?)')->execute($args);
            } else {
                $ok = $pdo->prepare('UPDATE etl_flow_category SET name=?,icon=?,color=?,sort=?,description=?,updated_at=CURRENT_TIMESTAMP WHERE code=?')
                    ->execute($args);
            }
            json_out(['ok' => (bool) $ok, 'data' => ['code' => $code, 'created' => $isNew]]);

        } elseif ($sub === 'category/delete') {
            $code = (string) ($body['code'] ?? '');
            $q = $pdo->prepare('SELECT COUNT(*) FROM etl_flow_ref WHERE category_code=?');
            $q->execute([$code]);
            $n = (int) $q->fetchColumn();
            if ($n > 0 && empty($body['force'])) {
                json_out(['ok' => false, 'error' => "该分类下有 $n 个流程，请先迁移或确认强制迁移到「自定义流程」",
                          'data' => ['flows' => $n]]);
            }
            if ($n > 0) {
                $fallback = $pdo->prepare("SELECT code FROM etl_flow_category WHERE code='CUSTOM'");
                $fallback->execute();
                $to = $fallback->fetchColumn();
                if (!$to) {
                    $to = 'CUSTOM';
                    $pdo->exec("INSERT INTO etl_flow_category(code,name,icon,color,sort,description,builtin)
                                VALUES('CUSTOM','自定义流程','🧩','#64748b',90,'',1)");
                }
                $pdo->prepare('UPDATE etl_flow_ref SET category_code=? WHERE category_code=?')->execute([$to, $code]);
            }
            $ok = $pdo->prepare('DELETE FROM etl_flow_category WHERE code=?')->execute([$code]);
            json_out(['ok' => (bool) $ok, 'data' => ['moved' => $n]]);

        } elseif ($sub === 'flow/draft/save') {
            // 画布保存：草稿 + 分类归属一次写入（生产表零变化）
            // 兼容两种载荷：{code,task:{...},steps} 与 {task:{code,...},steps}（旧画布）
            $task = is_array($body['task'] ?? null) ? $body['task'] : $body;
            $code = trim((string) ($body['code'] ?? ($task['code'] ?? '')));
            $steps = is_array($body['steps'] ?? null) ? $body['steps'] : [];
            $cat = (string) ($body['category_code'] ?? ($task['category_code'] ?? ''));
            if ($code === '') { json_out(['ok' => false, 'error' => 'code 必填']); }
            if (!steps_ok($steps)) { json_out(['ok' => false, 'error' => '步骤结构非法（需 seq/type/config）']); }
            $id = $repo->saveDraft($code, $task, $steps);
            $bound = $cat !== '' ? $bindFlow($code, $cat) : true;
            json_out(['ok' => true, 'data' => ['id' => $id, 'category_bound' => (bool) $bound]]);

        } elseif ($sub === 'flow/save') {
            // 新建/更新流程元数据（可选带 steps）；与草稿态分离，供列表侧快速创建
            $task = is_array($body['task'] ?? null) ? $body['task'] : $body;
            $code = trim((string) ($task['code'] ?? ''));
            $cat = (string) ($body['category_code'] ?? ($task['category_code'] ?? ''));
            if (!preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $code)) { json_out(['ok' => false, 'error' => '流程 code 非法']); }
            if ($cat === '') { json_out(['ok' => false, 'error' => '请选择流程分类']); }
            $steps = is_array($body['steps'] ?? null) ? $body['steps'] : [];
            if (!steps_ok($steps)) { json_out(['ok' => false, 'error' => '步骤结构非法（需 seq/type/config）']); }
            $cron = trim((string) ($task['cron'] ?? ''));
            if (($task['trigger_type'] ?? 'manual') === 'cron' && $cron !== ''
                && !\App\Scheduler\CronParser::isValid($cron)) {
                json_out(['ok' => false, 'error' => 'cron 表达式非法']);
            }
            $id = $repo->saveTask($task, $steps);
            $bindFlow($code, $cat);
            json_out(['ok' => true, 'data' => ['id' => $id, 'code' => $code]]);

        } elseif ($sub === 'flow/publish') {
            $code = trim((string) ($body['code'] ?? ''));
            if ($code === '') { json_out(['ok' => false, 'error' => 'code 必填']); }
            $cat = (string) ($body['category_code'] ?? '');
            if ($cat !== '') { $bindFlow($code, $cat); }
            json_out($repo->publishDraft($code, $me['username'] ?? 'system', (string) ($body['note'] ?? 'GF06 发布')));

        } elseif ($sub === 'flow/delete') {
            $code = trim((string) ($body['code'] ?? ''));
            [$ok, $err] = $repo->deleteTask($code);
            if ($ok) { $pdo->prepare('DELETE FROM etl_flow_ref WHERE task_code=?')->execute([$code]); }
            json_out(['ok' => (bool) $ok, 'error' => $err]);

        } elseif ($sub === 'flow/toggle') {
            $ok = $repo->setTaskStatus((string) ($body['code'] ?? ''), (string) ($body['status'] ?? ''));
            json_out(['ok' => (bool) $ok, 'error' => $ok ? null : '状态非法或流程不存在']);

        } elseif ($sub === 'flow/run') {
            $code = (string) ($body['code'] ?? '');
            $runId = 'gf06_' . date('YmdHis') . '_' . substr(md5($code . microtime(true)), 0, 6);
            $runner = new \App\Etl\PipelineRunner($repo, \App\Etl\ConnectorFactory::map());
            $res = $runner->run($code, ['run_id' => $runId]);
            json_out(['ok' => (bool) ($res['ok'] ?? false), 'data' => $res]);

        } elseif ($sub === 'flow/schedule') {
            $code = (string) ($body['code'] ?? '');
            $enabled = !empty($body['enabled']) ? 1 : 0;
            $cron = trim((string) ($body['cron'] ?? ''));
            if ($enabled && $cron !== '' && !\App\Scheduler\CronParser::isValid($cron)) {
                json_out(['ok' => false, 'error' => 'cron 表达式非法']);
            }
            $repo->setTaskSchedule($code, $enabled, $cron,
                (int) ($body['max_attempts'] ?? 1), (int) ($body['timeout_sec'] ?? 300));
            json_out(['ok' => true]);

        } else {
            json_out(['ok' => false, 'error' => '未知动作']);
        }
    } catch (\Throwable $e) {
        json_out(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}
