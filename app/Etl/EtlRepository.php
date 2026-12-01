<?php
/**
 * 铸实 · ETL 配置与运行仓储（FDL 式数据开发）
 * 依据：docs/FDL式数据开发配置设计方案-20261119.md §5/§4.2
 *
 * 职责：data_source / etl_task / etl_step / etl_run / etl_checkpoint / dq_rule 的 CRUD
 * 一次性可追溯：所有查询经 Database::pdo()（PG + PdoCompat），参数化防注入。
 */

namespace App\Etl;

use App\Connectors\DataSourceTypes;
use Database;

if (!class_exists(DataSourceTypes::class, false)) {
    require_once dirname(__DIR__) . '/Connectors/DataSourceTypes.php';
}

class EtlRepository
{
    private \PDO $pdo;

    public function __construct(?\PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::pdo();
    }

    /**
     * 明文凭据闸门（D1）：递归扫描 headers/query 与已知凭据键名。
     * 只拒绝明文值；`***` 占位和 `*_key` / `*_ref` 引用放行；错误不回显具体值。
     */
    public static function assertNoPlainSecret(mixed $node, string $where = '配置'): void
    {
        if (!is_array($node)) { return; }
        $sensitive = ['authorization', 'proxy-authorization', 'cookie', 'set-cookie',
                      'x-api-key', 'apikey', 'api_key', 'token', 'access_token',
                      'refresh_token', 'client_secret', 'password', 'passwd'];
        foreach ($node as $k => $v) {
            $kl = strtolower((string) $k);
            if (($kl === 'headers' || $kl === 'query') && is_array($v)) {
                foreach ($v as $hk => $hv) {
                    $hkl = strtolower((string) $hk);
                    $text = is_scalar($hv) ? (string) $hv : '';
                    if ($text === '' || $text === '***') { continue; }
                    if (in_array($hkl, $sensitive, true)) {
                        throw new \InvalidArgumentException($where . ' 禁止明文凭据头: ' . $hk . '（改走 secrets.ini 键名）');
                    }
                    if (preg_match('/\b(?:bearer|basic)\s+[a-z0-9._~+\/=:-]{6,}/i', $text)
                        || preg_match('/\b(?:sk-|ghp_|gho_)[a-z0-9]{12,}/i', $text)) {
                        throw new \InvalidArgumentException($where . ' 禁止在 ' . $kl . ' 中写 Bearer/Basic/令牌明文');
                    }
                }
            }
            if (in_array($kl, $sensitive, true) && is_string($v) && $v !== '' && $v !== '***') {
                throw new \InvalidArgumentException($where . ' 禁止明文凭据字段: ' . $k . '（改走 *_key/*_ref）');
            }
            self::assertNoPlainSecret($v, $where);
        }
    }

    // ───────── 数据源 ─────────
    public function listSources(): array
    {
        return $this->pdo->query("SELECT * FROM data_source ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function getSource(string $code): ?array
    {
        $s = $this->pdo->prepare("SELECT * FROM data_source WHERE code=?");
        $s->execute([$code]);
        $r = $s->fetch(\PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    public function saveSource(array $d): int
    {
        $code = (string) ($d['code'] ?? '');
        if ($code === '') { throw new \InvalidArgumentException('data_source.code 不能为空'); }
        $typeRaw = strtolower(trim((string) ($d['type'] ?? '')));
        $canon = DataSourceTypes::normalize($typeRaw);      // 未知类型（如旧 mock）保持原样
        $type = $canon ?? $typeRaw;
        $driver = (string) ($d['driver'] ?? '');
        if ($driver === '' && $canon !== null) { $driver = (string) DataSourceTypes::driver($typeRaw); }
        $cfg = $d['config_json'] ?? [];
        if (is_string($cfg)) { $cfg = json_decode($cfg, true) ?: []; }
        if (!is_array($cfg)) { $cfg = []; }
        self::assertNoPlainSecret($cfg, '数据源 ' . $code);
        if ($canon !== null) {
            [$ok, $err] = DataSourceTypes::validateConfig($type, $cfg);
            if (!$ok) { throw new \InvalidArgumentException($err); }
        } else {
            [$ok, $err] = DataSourceTypes::validateConfig('restful', $cfg); // 仅做明文口令体检
            if (!$ok && str_contains($err, '明文')) { throw new \InvalidArgumentException($err); }
        }
        $cfgJson = json_encode($cfg, JSON_UNESCAPED_UNICODE) ?: '{}';
        $exists = $this->getSource($code);
        if ($exists) {
            $s = $this->pdo->prepare("UPDATE data_source SET name=?,type=?,driver=?,config_ref=?,auth_type=?,base_url=?,status=?,note=?,config_json=?,updated_at=CURRENT_TIMESTAMP WHERE code=?");
            $s->execute([$d['name'] ?? '', $type, $driver, $d['config_ref'] ?? '',
                         $d['auth_type'] ?? 'none', $d['base_url'] ?? '', $d['status'] ?? 'active',
                         $d['note'] ?? '', $cfgJson, $code]);
            return (int) $exists['id'];
        }
        $s = $this->pdo->prepare("INSERT INTO data_source(code,name,type,driver,config_ref,auth_type,base_url,status,note,config_json) VALUES(?,?,?,?,?,?,?,?,?,?)");
        $s->execute([$code, $d['name'] ?? '', $type, $driver, $d['config_ref'] ?? '',
                     $d['auth_type'] ?? 'none', $d['base_url'] ?? '', $d['status'] ?? 'active',
                     $d['note'] ?? '', $cfgJson]);
        return (int) $this->pdo->lastInsertId();
    }

    /** 组装连接器配置：config_json 为准，兼容旧 config_ref / base_url 两字段 */
    public function sourceConfig(string $code): array
    {
        $src = $this->getSource($code);
        if (!$src) { return []; }
        $cfg = json_decode((string) ($src['config_json'] ?? '{}'), true) ?: [];
        if (!is_array($cfg)) { $cfg = []; }
        if (($src['config_ref'] ?? '') !== '' && empty($cfg['config_ref'])) { $cfg['config_ref'] = $src['config_ref']; }
        if (($src['base_url'] ?? '') !== '' && empty($cfg['base_url'])) { $cfg['base_url'] = $src['base_url']; }
        return $cfg;
    }

    public function markSourceTest(string $code, bool $ok, string $result): void
    {
        $s = $this->pdo->prepare("UPDATE data_source SET last_test_at=CURRENT_TIMESTAMP,last_test_result=?,status=? WHERE code=?");
        $s->execute([substr($result, 0, 500), $ok ? 'active' : 'error', $code]);
    }

    // ───────── 任务定义 ─────────
    public function listTasks(): array
    {
        // B4 优先级：高优先级先派发
        return $this->pdo->query("SELECT * FROM etl_task ORDER BY COALESCE(priority,0) DESC, id")->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function getTask(string $code): ?array
    {
        $s = $this->pdo->prepare("SELECT * FROM etl_task WHERE code=?");
        $s->execute([$code]);
        $r = $s->fetch(\PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    public function getTaskById(int $id): ?array
    {
        $s = $this->pdo->prepare("SELECT * FROM etl_task WHERE id=?");
        $s->execute([$id]);
        $r = $s->fetch(\PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    /**
     * 质量门禁（C2 / FDL doc-978）：检查下游任务的前置质量任务是否有未关闭的强规则问题。
     * @return array{blocked:bool, reason:string, issues:int, gate_task:string}
     */
    public function gateBlocked(string $taskCode): array
    {
        $none = ['blocked' => false, 'reason' => '', 'issues' => 0, 'gate_task' => ''];
        $t = $this->getTask($taskCode);
        if (!$t) { return $none; }
        $gate = trim((string) ($t['dq_gate_task'] ?? ''));
        if ($gate === '') { return $none; }
        $up = $this->getTask($gate);
        if (!$up) {
            return ['blocked' => true, 'reason' => '质量门禁任务不存在: ' . $gate,
                    'issues' => 0, 'gate_task' => $gate];
        }
        $window = max(0, min(10080, (int) ($t['dq_gate_window_min'] ?? 60)));
        $sql = "SELECT count(*) FROM dq_issue WHERE task_id=? AND severity='error' AND status='open'";
        $params = [(int) $up['id']];
        if ($window > 0) {
            // PdoCompat 会把 SQLite datetime('now','-N minutes') 转成 PG INTERVAL
            $sql .= " AND created_at >= datetime('now', '-$window minutes')";
        }
        $q = $this->pdo->prepare($sql);
        $q->execute($params);
        $n = (int) $q->fetchColumn();
        return ['blocked' => $n > 0,
                'reason' => $n > 0 ? "质量门禁阻断: 上游[$gate]有 $n 条未关闭强规则问题" : '',
                'issues' => $n, 'gate_task' => $gate];
    }

    /** 保存任务 + 步骤（事务）；version 递增支持回滚 */
    public function saveTask(array $task, array $steps): int
    {
        $code = (string) ($task['code'] ?? '');
        if ($code === '') { throw new \InvalidArgumentException('etl_task.code 不能为空'); }
        self::assertNoPlainSecret(['task' => $task, 'steps' => $steps], '任务 ' . $code);
        $this->pdo->beginTransaction();
        try {
            $old = $this->getTask($code);
            $gateTask = (string) ($task['dq_gate_task'] ?? '');
            if ($gateTask !== '' && !preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $gateTask)) {
                throw new \InvalidArgumentException('dq_gate_task 任务 code 非法');
            }
            $gateWindow = max(0, min(10080, (int) ($task['dq_gate_window_min'] ?? 60)));
            if ($old) {
                $version = (int) $old['version'] + 1;
                $s = $this->pdo->prepare("UPDATE etl_task SET name=?,source_id=?,trigger_type=?,cron=?,status=?,version=?,owner=?,note=?,dq_gate_task=?,dq_gate_window_min=?,priority=?,log_level=?,retry_delay_sec=?,max_parallel=?,updated_at=CURRENT_TIMESTAMP WHERE code=?");
                $s->execute([$task['name'] ?? '', (int) ($task['source_id'] ?? 0), $task['trigger_type'] ?? 'manual',
                             $task['cron'] ?? '', $task['status'] ?? 'draft', $version, $task['owner'] ?? '', $task['note'] ?? '',
                             $gateTask, $gateWindow, (int) ($task['priority'] ?? 0), $task['log_level'] ?? 'info',
                             max(0, min(3600, (int) ($task['retry_delay_sec'] ?? 0))), max(0, min(100, (int) ($task['max_parallel'] ?? 0))), $code]);
                $taskId = (int) $old['id'];
                $this->pdo->exec("DELETE FROM etl_step WHERE task_id=$taskId"); // 步骤整组替换
            } else {
                $s = $this->pdo->prepare("INSERT INTO etl_task(code,name,source_id,trigger_type,cron,status,version,owner,note,dq_gate_task,dq_gate_window_min,priority,log_level,retry_delay_sec,max_parallel) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
                $s->execute([$code, $task['name'] ?? '', (int) ($task['source_id'] ?? 0), $task['trigger_type'] ?? 'manual',
                             $task['cron'] ?? '', $task['status'] ?? 'draft', 1, $task['owner'] ?? '', $task['note'] ?? '',
                             $gateTask, $gateWindow, (int) ($task['priority'] ?? 0), $task['log_level'] ?? 'info',
                             max(0, min(3600, (int) ($task['retry_delay_sec'] ?? 0))), max(0, min(100, (int) ($task['max_parallel'] ?? 0)))]);
                $taskId = (int) $this->pdo->lastInsertId();
            }
            $ins = $this->pdo->prepare("INSERT INTO etl_step(task_id,seq,type,name,config_json,depends_on,enabled) VALUES(?,?,?,?,?,?,?)");
            foreach ($steps as $st) {
                $ins->execute([$taskId, (int) ($st['seq'] ?? 0), (string) ($st['type'] ?? ''), (string) ($st['name'] ?? ''),
                               json_encode($st['config'] ?? [], JSON_UNESCAPED_UNICODE),
                               json_encode($st['depends_on'] ?? [], JSON_UNESCAPED_UNICODE), (int) ($st['enabled'] ?? 1)]);
            }
            $this->pdo->commit();
            return $taskId;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function getSteps(int $taskId): array
    {
        $s = $this->pdo->prepare("SELECT * FROM etl_step WHERE task_id=? AND enabled=1 ORDER BY seq,id");
        $s->execute([$taskId]);
        $rows = $s->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['config'] = json_decode($r['config_json'] ?? '{}', true) ?: [];
            $r['depends_on'] = json_decode($r['depends_on'] ?? '[]', true) ?: [];
        }
        return $rows;
    }

    // ───────── B6 双态发布（doc-678）─────────

    /** 保存草稿：只写 etl_task_draft，生产表零变化 */
    public function saveDraft(string $code, array $task, array $steps): int
    {
        if (!preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $code)) {
            throw new \InvalidArgumentException('任务 code 非法');
        }
        self::assertNoPlainSecret(['task' => $task, 'steps' => $steps], '草稿 ' . $code);
        $payload = json_encode(['task' => $task, 'steps' => $steps], JSON_UNESCAPED_UNICODE);
        $q = $this->pdo->prepare('SELECT id,version FROM etl_task_draft WHERE task_code=?');
        $q->execute([$code]);
        $old = $q->fetch(\PDO::FETCH_ASSOC);
        if ($old) {
            $v = (int) $old['version'] + 1;
            $this->pdo->prepare("UPDATE etl_task_draft SET config_json=?,version=?,status='draft',note=?,updated_at=CURRENT_TIMESTAMP WHERE task_code=?")
                ->execute([$payload, $v, (string) ($task['note'] ?? ''), $code]);
            return (int) $old['id'];
        }
        $this->pdo->prepare("INSERT INTO etl_task_draft(task_code,config_json,version,status,note) VALUES(?,?,1,'draft',?)")
            ->execute([$code, $payload, (string) ($task['note'] ?? '')]);
        return (int) $this->pdo->lastInsertId();
    }

    /** 读取草稿（解析 config_json） */
    public function getDraft(string $code): ?array
    {
        $q = $this->pdo->prepare('SELECT * FROM etl_task_draft WHERE task_code=?');
        $q->execute([$code]);
        $r = $q->fetch(\PDO::FETCH_ASSOC);
        if (!$r) { return null; }
        $cfg = json_decode((string) $r['config_json'], true) ?: [];
        $r['task'] = $cfg['task'] ?? [];
        $r['steps'] = $cfg['steps'] ?? [];
        return $r;
    }

    public function listDrafts(): array
    {
        return $this->pdo->query('SELECT id,task_code,version,status,note,updated_at FROM etl_task_draft ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * 发布：草稿 → 生产（version+1）+ 发布日志，单事务。
     * status='published' 的草稿不可重复发布（V3）。
     * @return array{ok:bool,error?:string,version?:int}
     */
    public function publishDraft(string $code, string $operator = 'system', string $note = ''): array
    {
        if (!preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $code)) { return ['ok' => false, 'error' => '任务 code 非法']; }
        $this->pdo->beginTransaction();
        try {
            $q = $this->pdo->prepare('SELECT * FROM etl_task_draft WHERE task_code=?');
            $q->execute([$code]);
            $d = $q->fetch(\PDO::FETCH_ASSOC);
            if (!$d) { $this->pdo->rollBack(); return ['ok' => false, 'error' => '草稿不存在']; }
            if ($d['status'] === 'published') { $this->pdo->rollBack(); return ['ok' => false, 'error' => '草稿已发布，不可重复发布']; }
            $cfg = json_decode((string) $d['config_json'], true) ?: [];
            self::assertNoPlainSecret($cfg, '发布草稿 ' . $code);
            $task = $cfg['task'] ?? [];
            $steps = $cfg['steps'] ?? [];
            if (!$steps) { $this->pdo->rollBack(); return ['ok' => false, 'error' => '草稿无步骤']; }
            $old = $this->getTask($code);
            $from = (int) ($old['version'] ?? 0);
            $to = $from + 1;
            // F1-4：发布快照（敏感字段脱敏后落库），供版本比对与回滚使用
            $snapshot = json_encode($this->sanitizeSnapshot([
                'task' => $task, 'steps' => $steps, 'params' => $this->listTaskParams($code),
            ]), JSON_UNESCAPED_UNICODE);
            $task['code'] = $code;
            $task['status'] = $task['status'] ?? 'draft';
            $fields = [$task['name'] ?? '', (int) ($task['source_id'] ?? 0), $task['trigger_type'] ?? 'manual',
                       $task['cron'] ?? '', $task['status'], $to, $task['owner'] ?? '', $task['note'] ?? '',
                       (string) ($task['dq_gate_task'] ?? ''), max(0, min(10080, (int) ($task['dq_gate_window_min'] ?? 60)))];
            if ($old) {
                $this->pdo->prepare("UPDATE etl_task SET name=?,source_id=?,trigger_type=?,cron=?,status=?,version=?,owner=?,note=?,dq_gate_task=?,dq_gate_window_min=?,updated_at=CURRENT_TIMESTAMP WHERE code=?")
                    ->execute([...$fields, $code]);
                $taskId = (int) $old['id'];
            } else {
                $this->pdo->prepare("INSERT INTO etl_task(code,name,source_id,trigger_type,cron,status,version,owner,note,dq_gate_task,dq_gate_window_min) VALUES(?,?,?,?,?,?,?,?,?,?,?)")
                    ->execute([$code, ...$fields]);
                $taskId = (int) $this->pdo->lastInsertId();
            }
            $this->pdo->exec("DELETE FROM etl_step WHERE task_id=$taskId");
            $ins = $this->pdo->prepare('INSERT INTO etl_step(task_id,seq,type,name,config_json,depends_on,enabled) VALUES(?,?,?,?,?,?,?)');
            foreach ($steps as $st) {
                $ins->execute([$taskId, (int) ($st['seq'] ?? 0), (string) ($st['type'] ?? ''), (string) ($st['name'] ?? ''),
                               json_encode($st['config'] ?? [], JSON_UNESCAPED_UNICODE),
                               json_encode($st['depends_on'] ?? [], JSON_UNESCAPED_UNICODE), (int) ($st['enabled'] ?? 1)]);
            }
            $this->pdo->prepare("UPDATE etl_task_draft SET status='published',version=?,updated_at=CURRENT_TIMESTAMP WHERE task_code=?")
                ->execute([$to, $code]);
            $this->pdo->prepare('INSERT INTO etl_publish_log(task_code,from_version,to_version,operator,note,payload_json,status) VALUES(?,?,?,?,?,?,?)')
                ->execute([$code, $from, $to, $operator, $note, $snapshot, 'active']);
            $this->cleanupSnapshots($code);
            $this->pdo->commit();
            return ['ok' => true, 'version' => $to];
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    // ───────── F1-4 版本管理 / 比对 / 回滚 ─────────

    /** 快照脱敏：键名含口令/令牌关键字的值一律 *** */
    private function sanitizeSnapshot($v)
    {
        if (!is_array($v)) { return $v; }
        $out = [];
        foreach ($v as $k => $x) {
            if (is_string($k) && preg_match('/(password|passwd|token|secret|authorization|api[_-]?key)/i', $k)) {
                $out[$k] = '***';
            } else {
                $out[$k] = $this->sanitizeSnapshot($x);
            }
        }
        return $out;
    }

    public function listVersions(string $code): array
    {
        $s = $this->pdo->prepare("SELECT id,from_version,to_version,operator,note,status,created_at,
            CASE WHEN payload_json IS NULL OR payload_json='{}' THEN 0 ELSE 1 END AS has_snapshot
            FROM etl_publish_log WHERE task_code=? ORDER BY to_version DESC");
        $s->execute([$code]);
        return $s->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function getVersionPayload(string $code, int $version): ?array
    {
        $s = $this->pdo->prepare('SELECT payload_json FROM etl_publish_log WHERE task_code=? AND to_version=? ORDER BY id DESC LIMIT 1');
        $s->execute([$code, $version]);
        $raw = $s->fetchColumn();
        if (!$raw || $raw === '{}') { return null; }
        $p = json_decode((string) $raw, true);
        return is_array($p) ? $p : null;
    }

    /** 结构化版本比对：节点增/删/改 + 连线增/删 + 参数变更 */
    public function diffVersions(string $code, int $a, int $b): array
    {
        $pa = $this->getVersionPayload($code, $a);
        $pb = $this->getVersionPayload($code, $b);
        if (!$pa || !$pb) { return ['ok' => false, 'error' => '版本快照不存在']; }
        $sa = $this->indexSteps($pa['steps'] ?? []);
        $sb = $this->indexSteps($pb['steps'] ?? []);
        $nodes = [];
        foreach ($sb as $seq => $st) {
            if (!isset($sa[$seq])) { $nodes[] = ['op' => 'added', 'seq' => $seq, 'name' => (string) ($st['name'] ?? '')]; continue; }
            $changed = [];
            foreach (['name', 'type', 'config', 'depends_on', 'enabled'] as $k) {
                if (json_encode($sa[$seq][$k] ?? null) !== json_encode($st[$k] ?? null)) { $changed[] = $k; }
            }
            if ($changed) { $nodes[] = ['op' => 'changed', 'seq' => $seq, 'name' => (string) ($st['name'] ?? ''), 'fields' => $changed]; }
        }
        foreach ($sa as $seq => $st) {
            if (!isset($sb[$seq])) { $nodes[] = ['op' => 'removed', 'seq' => $seq, 'name' => (string) ($st['name'] ?? '')]; }
        }
        $ea = $this->indexEdges($pa['steps'] ?? []);
        $eb = $this->indexEdges($pb['steps'] ?? []);
        $edges = [];
        foreach ($eb as $key => $edge) { if (!isset($ea[$key])) { $edges[] = ['op' => 'added'] + $edge; } }
        foreach ($ea as $key => $edge) { if (!isset($eb[$key])) { $edges[] = ['op' => 'removed'] + $edge; } }
        $ma = $this->indexParams($pa['params'] ?? []);
        $mb = $this->indexParams($pb['params'] ?? []);
        $params = [];
        foreach ($mb as $name => $p) {
            if (!isset($ma[$name])) { $params[] = ['op' => 'added', 'name' => $name]; continue; }
            if (($ma[$name]['value'] ?? '') !== ($p['value'] ?? '') || ($ma[$name]['type'] ?? '') !== ($p['type'] ?? '')) {
                $params[] = ['op' => 'changed', 'name' => $name];
            }
        }
        foreach ($ma as $name => $p) { if (!isset($mb[$name])) { $params[] = ['op' => 'removed', 'name' => $name]; } }
        return ['ok' => true, 'from' => $a, 'to' => $b, 'nodes' => $nodes, 'edges' => $edges, 'params' => $params];
    }

    private function indexSteps(array $steps): array
    {
        $out = [];
        foreach ($steps as $s) { $out[(int) ($s['seq'] ?? 0)] = $s; }
        ksort($out);
        return $out;
    }

    private function indexEdges(array $steps): array
    {
        $out = [];
        foreach ($steps as $s) {
            $uiEdges = $s['config']['_ui']['edges'] ?? [];
            if (!is_array($uiEdges)) { continue; }
            foreach ($uiEdges as $e) {
                $key = (int) ($e['from'] ?? 0) . '-' . (int) ($s['seq'] ?? 0) . '-' . (string) ($e['label'] ?? '');
                $out[$key] = ['from' => (int) ($e['from'] ?? 0), 'to' => (int) ($s['seq'] ?? 0), 'label' => (string) ($e['label'] ?? '')];
            }
        }
        return $out;
    }

    private function indexParams(array $params): array
    {
        $out = [];
        foreach ($params as $p) { $out[(string) ($p['name'] ?? '')] = $p; }
        return $out;
    }

    /** 回滚到指定版本：从快照重建草稿并作为新版本发布（历史审计不删） */
    public function rollbackTo(string $code, int $version, string $operator = 'system'): array
    {
        $p = $this->getVersionPayload($code, $version);
        if (!$p) { return ['ok' => false, 'error' => '目标版本快照不存在']; }
        try {
            $this->saveDraft($code, $p['task'] ?? [], $p['steps'] ?? []);
            $r = $this->publishDraft($code, $operator, '回滚至 v' . $version);
            if (!empty($r['ok'])) {
                $this->pdo->prepare("UPDATE etl_publish_log SET status='rolledback' WHERE task_code=? AND to_version=?")
                    ->execute([$code, $version]);
            }
            return $r;
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /** 超出 retain_versions 的快照清空 payload，审计行保留 */
    public function cleanupSnapshots(string $code, ?int $retain = null): int
    {
        $task = $this->getTask($code);
        $n = $retain ?? (int) ($task['retain_versions'] ?? 5);
        $n = max(1, min(50, $n));
        $q = $this->pdo->prepare("SELECT id FROM etl_publish_log WHERE task_code=?
            AND payload_json IS NOT NULL AND payload_json<>'{}' ORDER BY to_version DESC");
        $q->execute([$code]);
        $ids = array_column($q->fetchAll(\PDO::FETCH_ASSOC), 'id');
        $drop = array_slice($ids, $n);
        foreach ($drop as $id) {
            $this->pdo->prepare("UPDATE etl_publish_log SET payload_json='{}' WHERE id=?")->execute([(int) $id]);
        }
        return count($drop);
    }

    /** F2-1：发布前调用任务联发校验（目标存在 / 已发布） */
    public function publishDeps(string $code): array
    {
        $task = $this->getTask($code);
        $steps = $task ? $this->getSteps((int) $task['id']) : [];
        $children = [];
        $pubQ = $this->pdo->prepare('SELECT count(*) FROM etl_publish_log WHERE task_code=?');
        foreach ($steps as $s) {
            if (($s['type'] ?? '') !== 'invoke_task') { continue; }
            $cfg = $s['config'] ?? [];
            $target = (string) ($cfg['target_prod'] ?? $cfg['target_dev'] ?? '');
            if ($target === '') { continue; }
            $child = $this->getTask($target);
            $pubQ->execute([$target]);
            $children[] = [
                'code' => $target, 'exists' => (bool) $child,
                'published' => (int) $pubQ->fetchColumn() > 0,
                'dev' => (string) ($cfg['target_dev'] ?? ''), 'prod' => (string) ($cfg['target_prod'] ?? ''),
            ];
        }
        // 静态调用图 + 环检测（发布前阻断，运行期 PipelineRunner 另有一次栈检测）
        $graph = [];
        $queue = [$code];
        $seen = [];
        while ($queue) {
            $cur = array_shift($queue);
            if (isset($seen[$cur])) { continue; }
            $seen[$cur] = 1;
            $t = $this->getTask($cur);
            if (!$t) { continue; }
            $graph[$cur] = [];
            foreach ($this->getSteps((int) $t['id']) as $s) {
                if (($s['type'] ?? '') !== 'invoke_task') { continue; }
                $cfg = $s['config'] ?? [];
                $tg = (string) ($cfg['target_prod'] ?? $cfg['target_dev'] ?? '');
                if ($tg === '') { continue; }
                $graph[$cur][] = $tg;
                $queue[] = $tg;
            }
        }
        return ['ok' => true, 'children' => $children, 'cycles' => $this->detectCycles($graph)];
    }

    /** 调用图 DFS 环检测，返回环路径数组 */
    private function detectCycles(array $graph): array
    {
        $cycles = [];
        $state = [];
        $stack = [];
        $dfs = function ($node) use (&$dfs, &$graph, &$state, &$stack, &$cycles): void {
            $state[$node] = 1;
            $stack[] = $node;
            foreach ($graph[$node] ?? [] as $next) {
                if (($state[$next] ?? 0) === 1) {
                    $pos = array_search($next, $stack, true);
                    $cycles[] = array_merge(array_slice($stack, $pos === false ? 0 : $pos), [$next]);
                } elseif (($state[$next] ?? 0) === 0) {
                    $dfs($next);
                }
            }
            array_pop($stack);
            $state[$node] = 2;
        };
        foreach (array_keys($graph) as $n) {
            if (($state[$n] ?? 0) === 0) { $dfs($n); }
        }
        return $cycles;
    }

    // ───────── B5 补数（doc-623）─────────

    /** 严格校验补数窗口：格式、先后、最大 366 天 */
    public static function validWindow(string $start, string $end): ?string
    {
        $a = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $start);
        $b = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $end);
        if (!$a || !$b || $a->format('Y-m-d H:i:s') !== $start || $b->format('Y-m-d H:i:s') !== $end) {
            return '窗口格式须为 Y-m-d H:i:s';
        }
        if ($a > $b) { return '窗口 start 不能晚于 end'; }
        if ($b->diff($a)->days > 366) { return '窗口跨度不能超过 366 天'; }
        return null;
    }

    public function createBackfill(string $code, string $start, string $end): array
    {
        if (!$this->getTask($code)) { return ['ok' => false, 'error' => '任务不存在']; }
        if ($err = self::validWindow($start, $end)) { return ['ok' => false, 'error' => $err]; }
        $this->pdo->prepare('INSERT INTO etl_backfill(task_code,window_start,window_end) VALUES(?,?,?)')
            ->execute([$code, $start, $end]);
        return ['ok' => true, 'id' => (int) $this->pdo->lastInsertId()];
    }

    public function finishBackfill(int $id, array $stat): void
    {
        $ok = !empty($stat['ok']);
        $this->pdo->prepare("UPDATE etl_backfill SET status=?,rows_in=?,rows_out=?,error=?,finished_at=CURRENT_TIMESTAMP WHERE id=?")
            ->execute([$ok ? 'success' : 'failed', (int) ($stat['rows_in'] ?? 0), (int) ($stat['rows_out'] ?? 0),
                       (string) ($stat['error'] ?? ''), $id]);
    }

    public function getBackfill(int $id): ?array
    {
        $q = $this->pdo->prepare('SELECT * FROM etl_backfill WHERE id=?');
        $q->execute([$id]);
        $r = $q->fetch(\PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    public function listBackfills(int $limit = 50): array
    {
        $q = $this->pdo->prepare('SELECT * FROM etl_backfill ORDER BY id DESC LIMIT ' . max(1, min(500, $limit)));
        $q->execute();
        return $q->fetchAll(\PDO::FETCH_ASSOC);
    }

    // ───────── 运行实例 ─────────
    public function startRun(int $taskId, string $runId, int $version): int
    {
        $s = $this->pdo->prepare("INSERT INTO etl_run(run_id,task_id,task_version,status,started_at) VALUES(?,?,?,'running',CURRENT_TIMESTAMP)");
        $s->execute([$runId, $taskId, $version]);
        return (int) $this->pdo->lastInsertId();
    }

    public function finishRun(int $runId, string $status, array $stat): void
    {
        $s = $this->pdo->prepare("UPDATE etl_run SET status=?,rows_in=?,rows_out=?,elapsed_ms=?,checkpoint_key=?,error=?,finished_at=CURRENT_TIMESTAMP WHERE id=?");
        $s->execute([$status, (int) ($stat['rows_in'] ?? 0), (int) ($stat['rows_out'] ?? 0),
                     (int) ($stat['elapsed_ms'] ?? 0), (string) ($stat['checkpoint_key'] ?? ''),
                     substr((string) ($stat['error'] ?? ''), 0, 2000), $runId]);
    }

    public function listRuns(?int $taskId = null, int $limit = 50): array
    {
        if ($taskId) {
            $s = $this->pdo->prepare("SELECT * FROM etl_run WHERE task_id=? ORDER BY id DESC LIMIT $limit");
            $s->execute([$taskId]);
            return $s->fetchAll(\PDO::FETCH_ASSOC);
        }
        return $this->pdo->query("SELECT * FROM etl_run ORDER BY id DESC LIMIT $limit")->fetchAll(\PDO::FETCH_ASSOC);
    }

    // ───────── 调度实例（B1）─────────

    /** 幂等派发：同 (task_id, scheduled_at, trigger_type) 只建一个实例；返回 [行, 是否新建] */
    public function dispatchInstance(int $taskId, string $scheduledAt, string $triggerType,
                                     string $instanceId, string $status = 'pending'): array
    {
        if (!in_array($status, \App\Scheduler\InstanceState::states(), true)) {
            throw new \InvalidArgumentException('非法初始状态: ' . $status);
        }
        $this->pdo->beginTransaction();
        try {
            $s = $this->pdo->prepare("SELECT * FROM etl_instance WHERE task_id=? AND scheduled_at=? AND trigger_type=?");
            $s->execute([$taskId, $scheduledAt, $triggerType]);
            $row = $s->fetch(\PDO::FETCH_ASSOC);
            if ($row) { $this->pdo->commit(); return [$row, false]; }
            $ins = $this->pdo->prepare("INSERT INTO etl_instance(instance_id,task_id,scheduled_at,trigger_type,status,created_at,updated_at)
                                        VALUES(?,?,?,?,?,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)");
            $ins->execute([$instanceId, $taskId, $scheduledAt, $triggerType, $status]);
            $id = (int) $this->pdo->lastInsertId();
            $this->pdo->commit();
            return [$this->getInstanceById($id), true];
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function getInstanceById(int $id): ?array
    {
        $s = $this->pdo->prepare("SELECT * FROM etl_instance WHERE id=?");
        $s->execute([$id]);
        return $s->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    public function getInstance(string $instanceId): ?array
    {
        $s = $this->pdo->prepare("SELECT * FROM etl_instance WHERE instance_id=?");
        $s->execute([$instanceId]);
        return $s->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /** 状态迁移（经状态机守卫），非法迁移返回 false */
    public function transitInstance(string $instanceId, string $to, array $extra = []): bool
    {
        $row = $this->getInstance($instanceId);
        if (!$row) { return false; }
        if (!\App\Scheduler\InstanceState::canTransit((string) $row['status'], $to)) { return false; }
        $sets = ['status=?', 'updated_at=CURRENT_TIMESTAMP'];
        $args = [$to];
        foreach (['run_id', 'error'] as $f) {
            if (array_key_exists($f, $extra)) { $sets[] = "$f=?"; $args[] = (string) $extra[$f]; }
        }
        if (isset($extra['attempt'])) { $sets[] = 'attempt=?'; $args[] = (int) $extra['attempt']; }
        $args[] = $instanceId;
        $this->pdo->prepare("UPDATE etl_instance SET " . implode(',', $sets) . " WHERE instance_id=?")->execute($args);
        return true;
    }

    public function listInstances(?int $taskId, ?string $status, int $limit = 50): array
    {
        $where = []; $args = [];
        if ($taskId) { $where[] = 'task_id=?'; $args[] = $taskId; }
        if ($status && !in_array($status, \App\Scheduler\InstanceState::states(), true)) { return []; }
        if ($status) { $where[] = 'status=?'; $args[] = $status; }
        $sql = "SELECT * FROM etl_instance" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY id DESC LIMIT $limit";
        $s = $this->pdo->prepare($sql);
        $s->execute($args);
        return $s->fetchAll(\PDO::FETCH_ASSOC);
    }

    // ───────── B4 重试留痕 / B7 并发闸门 ─────────

    public function logRetry(string $instanceId, int $attempt, int $delaySec, string $error): void
    {
        $this->pdo->prepare('INSERT INTO etl_retry_log(instance_id,attempt,delay_sec,error) VALUES(?,?,?,?)')
            ->execute([$instanceId, $attempt, $delaySec, $error]);
    }

    public function listRetries(?string $instanceId = null, int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        if ($instanceId === null) {
            return $this->pdo->query("SELECT * FROM etl_retry_log ORDER BY id DESC LIMIT $limit")->fetchAll(\PDO::FETCH_ASSOC);
        }
        $q = $this->pdo->prepare("SELECT * FROM etl_retry_log WHERE instance_id=? ORDER BY id DESC LIMIT $limit");
        $q->execute([$instanceId]);
        return $q->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @return array{allowed:bool,reason:string,running_global:int,running_task:int,limit_global:int,limit_task:int} */
    public function concurrencyStatus(int $taskId): array
    {
        $g = (int) $this->pdo->query("SELECT max_parallel FROM etl_concurrency WHERE scope='global'")->fetchColumn();
        $t = $this->getTaskById($taskId);
        $tl = max(0, (int) ($t['max_parallel'] ?? 0));
        $rg = (int) $this->pdo->query("SELECT count(*) FROM etl_instance WHERE status='running'")->fetchColumn();
        $q = $this->pdo->prepare("SELECT count(*) FROM etl_instance WHERE status='running' AND task_id=?");
        $q->execute([$taskId]);
        $rt = (int) $q->fetchColumn();
        $limitG = $g > 0 ? $g : 4;
        $reason = '';
        if ($rg >= $limitG) { $reason = 'global_limit'; }
        elseif ($tl > 0 && $rt >= $tl) { $reason = 'task_limit'; }
        return ['allowed' => $reason === '', 'reason' => $reason, 'running_global' => $rg,
                'running_task' => $rt, 'limit_global' => $limitG, 'limit_task' => $tl];
    }

    // ───────── 断点 ─────────
    public function getCheckpoint(int $taskId, string $key): string
    {
        $s = $this->pdo->prepare("SELECT state_value FROM etl_checkpoint WHERE task_id=? AND state_key=? ORDER BY id DESC LIMIT 1");
        $s->execute([$taskId, $key]);
        return (string) ($s->fetchColumn() ?: '');
    }

    public function saveCheckpoint(int $taskId, string $key, string $value, string $runId): void
    {
        $s = $this->pdo->prepare("INSERT INTO etl_checkpoint(task_id,state_key,state_value,run_id,updated_at) VALUES(?,?,?,?,CURRENT_TIMESTAMP)");
        $s->execute([$taskId, $key, $value, $runId]);
    }

    // ───────── 管理台 CRUD（2026-11-20 FDL 管理台，老路拍板「带配置 CRUD」）─────────

    /** 删数据源：有任务引用则拒绝，避免悬挂 source_id */
    public function deleteSource(string $code): array
    {
        $s = $this->pdo->prepare("SELECT id FROM data_source WHERE code=?");
        $s->execute([$code]);
        $id = (int) $s->fetchColumn();
        if (!$id) { return [false, '数据源不存在']; }
        $r = $this->pdo->prepare("SELECT COUNT(*) FROM etl_task WHERE source_id=?");
        $r->execute([$id]);
        if ((int) $r->fetchColumn() > 0) { return [false, '有任务引用该数据源，请先删任务']; }
        $this->pdo->prepare("DELETE FROM data_source WHERE id=?")->execute([$id]);
        return [true, null];
    }

    /** 上下线任务：只允许 draft/active/disabled 三态 */
    public function setTaskStatus(string $code, string $status): bool
    {
        if (!in_array($status, ['draft', 'active', 'disabled'], true)) { return false; }
        $s = $this->pdo->prepare("SELECT id FROM etl_task WHERE code=?");
        $s->execute([$code]);
        if (!$s->fetchColumn()) { return false; }
        return $this->pdo->prepare("UPDATE etl_task SET status=?,updated_at=CURRENT_TIMESTAMP WHERE code=?")
            ->execute([$status, $code]);
    }

    /** B1 调度配置：启用/禁用 + cron + 容错参数 */
    public function setTaskSchedule(string $code, int $enabled, string $cron, int $maxAttempts, int $timeoutSec): bool
    {
        $s = $this->pdo->prepare("SELECT id FROM etl_task WHERE code=?");
        $s->execute([$code]);
        if (!$s->fetchColumn()) { return false; }
        return $this->pdo->prepare("UPDATE etl_task SET schedule_enabled=?,cron=?,max_attempts=?,timeout_sec=?,updated_at=CURRENT_TIMESTAMP WHERE code=?")
            ->execute([$enabled ? 1 : 0, $cron, max(1, $maxAttempts), max(1, $timeoutSec), $code]);
    }

    /** 删任务：级联 steps/runs/checkpoints/dq_rule（同一事务） */
    public function deleteTask(string $code): array
    {
        $s = $this->pdo->prepare("SELECT id FROM etl_task WHERE code=?");
        $s->execute([$code]);
        $id = (int) $s->fetchColumn();
        if (!$id) { return [false, '任务不存在']; }
        $this->pdo->beginTransaction();
        try {
            foreach (['etl_step', 'etl_run', 'etl_checkpoint', 'dq_rule', 'etl_instance'] as $t) {
                $this->pdo->prepare("DELETE FROM $t WHERE task_id=?")->execute([$id]);
            }
            $this->pdo->prepare("DELETE FROM etl_task WHERE id=?")->execute([$id]);
            $this->pdo->commit();
            return [true, null];
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            return [false, $e->getMessage()];
        }
    }

    // ───────── 质量断言 ─────────
    public function getRules(int $taskId): array
    {
        $s = $this->pdo->prepare("SELECT * FROM dq_rule WHERE task_id=? AND enabled=1 ORDER BY id");
        $s->execute([$taskId]);
        return $s->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** 质量规则 CRUD：本轮补齐（原先只有 get） */
    public function saveRule(array $d): int
    {
        $taskId = (int) ($d['task_id'] ?? 0);
        $field = trim((string) ($d['field'] ?? ''));
        $type = trim((string) ($d['rule_type'] ?? ''));
        if ($taskId <= 0 || $field === '' || $type === '') {
            throw new \InvalidArgumentException('dq_rule.task_id/field/rule_type 必填');
        }
        // 六性规则全集（C1）：完整性/唯一性/有效性/格式/一致性/及时性/准确性
        $allowed = ['not_null', 'unique', 'min', 'max', 'regex', 'enum', 'range',
                    'positive', 'consistency', 'timely', 'accuracy'];
        if (!in_array($type, $allowed, true)) { throw new \InvalidArgumentException('rule_type 非法'); }
        $dimension = (string) ($d['dimension'] ?? self::ruleDimension($type));
        $strength = (string) ($d['strength'] ?? 'strong');
        if (!in_array($strength, ['strong', 'weak'], true)) { $strength = 'strong'; }
        $id = (int) ($d['id'] ?? 0);
        $params = [$taskId, (int) ($d['step_id'] ?? 0), $field, $type,
                   (string) ($d['threshold'] ?? ''), (string) ($d['severity'] ?? 'warn'),
                   (int) ($d['enabled'] ?? 1), (string) ($d['note'] ?? ''),
                   $dimension, $strength];
        if ($id > 0) {
            $this->pdo->prepare("UPDATE dq_rule SET task_id=?,step_id=?,field=?,rule_type=?,threshold=?,severity=?,enabled=?,note=?,dimension=?,strength=? WHERE id=?")
                ->execute([...$params, $id]);
            return $id;
        }
        $this->pdo->prepare("INSERT INTO dq_rule(task_id,step_id,field,rule_type,threshold,severity,enabled,note,dimension,strength,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,CURRENT_TIMESTAMP)")
            ->execute($params);
        return (int) $this->pdo->lastInsertId();
    }

    /** rule_type → 六性维度（DAMA）*/
    public static function ruleDimension(string $type): string
    {
        return match ($type) {
            'not_null' => 'completeness',
            'unique' => 'uniqueness',
            'regex' => 'format',
            'consistency' => 'consistency',
            'timely' => 'timeliness',
            'accuracy' => 'accuracy',
            default => 'validity', // min/max/range/enum/positive
        };
    }

    public function deleteRule(int $id): bool
    {
        if ($id <= 0) { return false; }
        return $this->pdo->prepare("DELETE FROM dq_rule WHERE id=?")->execute([$id]);
    }

    // ───────── 质量闭环：问题清单（dq_issue）─────────

    /** 违规落库（每条违规一行；同批次重复违规由上层聚合后调用） */
    public function addIssue(array $d): int
    {
        $taskId = (int) ($d['task_id'] ?? 0);
        if ($taskId <= 0) { throw new \InvalidArgumentException('dq_issue.task_id 必填'); }
        $raw = (string) ($d['raw_value'] ?? '');
        if (mb_strlen($raw, 'UTF-8') > 200) { $raw = mb_substr($raw, 0, 200, 'UTF-8') . '…'; }
        $this->pdo->prepare("INSERT INTO dq_issue(task_id,run_id,rule_id,dimension,rule_type,severity,field,row_index,raw_value,detail,status,created_at,updated_at)
                             VALUES(?,?,?,?,?,?,?,?,?,?,?,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)")
            ->execute([$taskId, (string) ($d['run_id'] ?? ''), (int) ($d['rule_id'] ?? 0),
                       (string) ($d['dimension'] ?? 'validity'), (string) ($d['rule_type'] ?? ''),
                       (string) ($d['severity'] ?? 'error'), (string) ($d['field'] ?? ''),
                       (int) ($d['row_index'] ?? -1), $raw, (string) ($d['detail'] ?? ''),
                       (string) ($d['status'] ?? 'open')]);
        return (int) $this->pdo->lastInsertId();
    }

    /** 问题清单查询：可按状态过滤 */
    public function listIssues(int $taskId, string $status = '', int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        if ($status !== '') {
            $s = $this->pdo->prepare("SELECT * FROM dq_issue WHERE task_id=? AND status=? ORDER BY id DESC LIMIT $limit");
            $s->execute([$taskId, $status]);
        } else {
            $s = $this->pdo->prepare("SELECT * FROM dq_issue WHERE task_id=? ORDER BY id DESC LIMIT $limit");
            $s->execute([$taskId]);
        }
        return $s->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** 关闭/忽略/解决问题（状态机，不物理删） */
    public function closeIssue(int $id, string $status): bool
    {
        if (!in_array($status, ['closed', 'resolved', 'ignored', 'open'], true)) { return false; }
        return $this->pdo->prepare("UPDATE dq_issue SET status=?, updated_at=CURRENT_TIMESTAMP WHERE id=?")
            ->execute([$status, $id]);
    }

    /** 重置某任务问题为 ignored（保留历史） */
    public function resetIssues(int $taskId): int
    {
        $s = $this->pdo->prepare("UPDATE dq_issue SET status='ignored', updated_at=CURRENT_TIMESTAMP WHERE task_id=? AND status='open'");
        $s->execute([$taskId]);
        return $s->rowCount();
    }

    // ───────── 字段级血缘 ─────────
    public function addFieldLineage(string $engine, string $fromTable, string $fromField,
                                    string $toTable, string $toField, string $runId, string $detail = '',
                                    string $relation = 'field_map'): int
    {
        // relation 白名单：运行时字段映射 or 发布时 SQL 解析血缘
        if (!in_array($relation, ['field_map', 'publish_sql'], true)) { $relation = 'field_map'; }
        $s = $this->pdo->prepare("INSERT INTO data_lineage(engine,from_type,from_id,from_name,to_type,to_id,to_name,relation,operator,detail,from_field,to_field,run_id,created_at)
                                  VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,CURRENT_TIMESTAMP)");
        $s->execute([$engine, 'table', $fromTable, $fromTable, 'table', $toTable, $toTable,
                     $relation, 'etl', $detail, $fromField, $toField, $runId]);
        return (int) $this->pdo->lastInsertId();
    }

    // ───────── C4 库表字典（表结构级，doc-663）─────────

    /** 从 PG 系统目录采集 public schema 的表结构快照（整表替换，幂等） */
    public function captureCatalog(): int
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec('DELETE FROM table_catalog_snapshot');
            $driver = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
            if ($driver === 'pgsql') {
                $this->pdo->exec("INSERT INTO table_catalog_snapshot(schema_name,table_name,column_name,data_type,is_nullable,ordinal_position)
                    SELECT table_schema,table_name,column_name,data_type,is_nullable,ordinal_position
                    FROM information_schema.columns
                    WHERE table_schema='public' AND table_name NOT LIKE 'pg_%'");
            } else {
                // SQLite 兼容（本地工具库场景）
                $tables = $this->pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(\PDO::FETCH_COLUMN);
                $ins = $this->pdo->prepare('INSERT INTO table_catalog_snapshot(schema_name,table_name,column_name,data_type,is_nullable,ordinal_position) VALUES(?,?,?,?,?,?)');
                foreach ($tables as $tn) {
                    $cols = $this->pdo->query("PRAGMA table_info($tn)")->fetchAll(\PDO::FETCH_ASSOC);
                    foreach ($cols as $i => $c) {
                        $ins->execute(['main', $tn, $c['name'], $c['type'], $c['notnull'] ? 'NO' : 'YES', $i + 1]);
                    }
                }
            }
            $this->pdo->commit();
            return (int) $this->pdo->query('SELECT count(*) FROM table_catalog_snapshot')->fetchColumn();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function listCatalog(string $table = ''): array
    {
        if ($table !== '' && !preg_match('/^[A-Za-z_][A-Za-z0-9_.]{0,79}$/', $table)) { return []; }
        $sql = 'SELECT schema_name,table_name,column_name,data_type,is_nullable,ordinal_position FROM table_catalog_snapshot';
        $args = [];
        if ($table !== '') { $sql .= ' WHERE table_name=?'; $args[] = $table; }
        $sql .= ' ORDER BY table_name,ordinal_position';
        $q = $this->pdo->prepare($sql);
        $q->execute($args);
        return $q->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** 行数估算：PG 用 reltuples，SQLite 用 count(*) */
    public function estimateRows(string $table): ?int
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,79}$/', $table)) { return null; }
        $driver = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        if ($driver === 'pgsql') {
            $q = $this->pdo->prepare('SELECT reltuples FROM pg_class WHERE oid = to_regclass(?)');
            $q->execute(['public.' . $table]);
            $n = $q->fetchColumn();
            return $n === false ? null : max(0, (int) $n);
        }
        return (int) $this->pdo->query("SELECT count(*) FROM $table")->fetchColumn();
    }

    // ───────── C5 全局清洗规则（doc-846）─────────

    public function listCleanRules(string $scope = ''): array
    {
        $q = $this->pdo->prepare('SELECT * FROM clean_rule WHERE enabled=1 AND (scope_table=? OR scope_table=\'\') ORDER BY priority DESC,id');
        $q->execute([$scope]);
        return $q->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** 值替换算子引用：取全部启用的清洗规则（不按 scope_table 过滤） */
    public function listAllCleanRules(): array
    {
        return $this->pdo->query('SELECT * FROM clean_rule WHERE enabled=1 ORDER BY priority DESC,id')->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function saveCleanRule(array $d): int
    {
        $ops = ['trim', 'upper', 'lower', 'replace', 'regex', 'map'];
        $op = (string) ($d['op'] ?? '');
        if (!in_array($op, $ops, true)) { throw new \InvalidArgumentException('清洗算子非法'); }
        $field = trim((string) ($d['field'] ?? ''));
        if ($field === '') { throw new \InvalidArgumentException('field 不能为空'); }
        $params = [(string) ($d['name'] ?? ''), (string) ($d['scope_table'] ?? ''), $field, $op,
                   (string) ($d['pattern'] ?? ''), (string) ($d['replacement'] ?? ''),
                   (int) ($d['enabled'] ?? 1), (int) ($d['priority'] ?? 0)];
        $id = (int) ($d['id'] ?? 0);
        if ($id > 0) {
            $this->pdo->prepare('UPDATE clean_rule SET name=?,scope_table=?,field=?,op=?,pattern=?,replacement=?,enabled=?,priority=? WHERE id=?')
                ->execute([...$params, $id]);
            return $id;
        }
        $this->pdo->prepare('INSERT INTO clean_rule(name,scope_table,field,op,pattern,replacement,enabled,priority) VALUES(?,?,?,?,?,?,?,?)')
            ->execute($params);
        return (int) $this->pdo->lastInsertId();
    }

    public function deleteCleanRule(int $id): bool
    {
        return $this->pdo->prepare('DELETE FROM clean_rule WHERE id=?')->execute([$id]);
    }

    // ───────── C7 回收站（doc-720）─────────

    /** 软删任务：先入站快照，再级联删除（单事务） */
    public function softDeleteTask(string $code, string $actor = 'system'): array
    {
        $t = $this->getTask($code);
        if (!$t) { return ['ok' => false, 'error' => '任务不存在']; }
        $this->pdo->beginTransaction();
        try {
            $q = $this->pdo->prepare('SELECT * FROM dq_rule WHERE task_id=?');
            $q->execute([(int) $t['id']]);
            $payload = json_encode(['task' => $t, 'steps' => $this->getSteps((int) $t['id']),
                                    'rules' => $q->fetchAll(\PDO::FETCH_ASSOC)], JSON_UNESCAPED_UNICODE);
            $this->pdo->prepare('INSERT INTO recycle_bin(object_type,object_code,payload_json,deleted_by) VALUES(?,?,?,?)')
                ->execute(['etl_task', $code, $payload, $actor]);
            foreach (['etl_step', 'etl_run', 'etl_checkpoint', 'dq_rule', 'dq_issue', 'etl_instance'] as $tb) {
                $this->pdo->prepare("DELETE FROM $tb WHERE task_id=?")->execute([(int) $t['id']]);
            }
            $this->pdo->prepare('DELETE FROM etl_task WHERE id=?')->execute([(int) $t['id']]);
            $this->pdo->commit();
            return ['ok' => true, 'id' => (int) $this->pdo->lastInsertId()];
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    public function listRecycle(int $limit = 50): array
    {
        return $this->pdo->query('SELECT id,object_type,object_code,deleted_by,deleted_at,restored_at FROM recycle_bin ORDER BY id DESC LIMIT ' . max(1, min(500, $limit)))
            ->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** 30 天内还原；code 冲突则拒绝 */
    public function restoreRecycle(int $id): array
    {
        $q = $this->pdo->prepare('SELECT * FROM recycle_bin WHERE id=? AND restored_at IS NULL');
        $q->execute([$id]);
        $r = $q->fetch(\PDO::FETCH_ASSOC);
        if (!$r) { return ['ok' => false, 'error' => '回收站条目不存在或已还原']; }
        $age = time() - strtotime((string) $r['deleted_at']);
        if ($age > 30 * 86400) { return ['ok' => false, 'error' => '超过 30 天保留期']; }
        $payload = json_decode((string) $r['payload_json'], true) ?: [];
        $code = (string) $r['object_code'];
        if ($this->getTask($code)) { return ['ok' => false, 'error' => '任务 code 已存在，拒绝覆盖']; }
        if ($r['object_type'] !== 'etl_task') { return ['ok' => false, 'error' => '该对象类型暂不支持还原']; }
        // saveTask 自带事务，不能嵌套；任务+步骤由 saveTask 保证原子，
        // 规则与回收站标记随后写入（失败可据任务存在性重试，边界如实标注）。
        try {
            $taskId = $this->saveTask($payload['task'] ?? [], $payload['steps'] ?? []);
            $ins = $this->pdo->prepare('INSERT INTO dq_rule(task_id,step_id,field,rule_type,threshold,severity,enabled,note,dimension,strength,created_at)
                                        VALUES(?,?,?,?,?,?,?,?,?,?,CURRENT_TIMESTAMP)');
            foreach ($payload['rules'] ?? [] as $rule) {
                $ins->execute([$taskId, (int) ($rule['step_id'] ?? 0), (string) ($rule['field'] ?? ''),
                               (string) ($rule['rule_type'] ?? ''), (string) ($rule['threshold'] ?? ''),
                               (string) ($rule['severity'] ?? 'warn'), (int) ($rule['enabled'] ?? 1),
                               (string) ($rule['note'] ?? ''), (string) ($rule['dimension'] ?? ''),
                               (string) ($rule['strength'] ?? 'strong')]);
            }
            $this->pdo->prepare('UPDATE recycle_bin SET restored_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$id]);
            return ['ok' => true, 'task_id' => $taskId];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    // ───────── 节点级事件日志（F1-2）─────────
    public const EVENT_TYPES = [
        'task_start', 'task_end', 'step_start', 'step_end', 'extract', 'raw_land',
        'transform', 'script', 'clean', 'dq', 'load', 'diff_sync', 'param_assign',
        'invoke_task', 'notify', 'loop', 'condition', 'skip', 'dirty', 'ddl', 'error',
    ];

    /** 写一条节点事件；message 截断 2000，detail 结构化 JSON */
    public function addEvent(array $d): int
    {
        $s = $this->pdo->prepare('INSERT INTO etl_task_event
            (task_code,instance_id,run_id,step_seq,node_type,node_name,event_type,level,message,detail_json,publish_version,created_at)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,CURRENT_TIMESTAMP)');
        $s->execute([
            (string) ($d['task_code'] ?? ''),
            (string) ($d['instance_id'] ?? ''),
            (string) ($d['run_id'] ?? ''),
            (int) ($d['step_seq'] ?? 0),
            (string) ($d['node_type'] ?? ''),
            (string) ($d['node_name'] ?? ''),
            (string) ($d['event_type'] ?? 'info'),
            (string) ($d['level'] ?? 'info'),
            mb_substr((string) ($d['message'] ?? ''), 0, 2000),
            json_encode($d['detail'] ?? [], JSON_UNESCAPED_UNICODE),
            (int) ($d['publish_version'] ?? 0),
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    /** 运行记录/节点事件查询：支持 run_id、event_type、level 过滤 */
    public function listEvents(string $taskCode, string $runId = '', string $type = '', string $level = '', int $limit = 200): array
    {
        $sql = 'SELECT id,task_code,instance_id,run_id,step_seq,node_type,node_name,event_type,level,message,detail_json,publish_version,created_at
                FROM etl_task_event WHERE task_code=?';
        $args = [$taskCode];
        if ($runId !== '') { $sql .= ' AND run_id=?'; $args[] = $runId; }
        if ($type !== '') { $sql .= ' AND event_type=?'; $args[] = $type; }
        if ($level !== '') { $sql .= ' AND level=?'; $args[] = $level; }
        $sql .= ' ORDER BY id DESC LIMIT ' . max(1, min(1000, $limit));
        $s = $this->pdo->prepare($sql);
        $s->execute($args);
        $rows = $s->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['detail'] = json_decode((string) ($r['detail_json'] ?? ''), true) ?: [];
        }
        unset($r);
        return $rows;
    }

    // ───────── 任务参数（F1-1）─────────
    /** @return array<int,array> */
    public function listTaskParams(string $taskCode): array
    {
        $s = $this->pdo->prepare('SELECT id,task_code,name,value,type,description FROM etl_task_param WHERE task_code=? ORDER BY id');
        $s->execute([$taskCode]);
        return $s->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** 同 code+name 覆盖更新；参数名白名单校验，secret 型只接受键名引用 */
    public function saveTaskParam(string $taskCode, string $name, string $value, string $type, string $description): int
    {
        if (!preg_match('/^[A-Za-z_\x{4e00}-\x{9fa5}][A-Za-z0-9_.\x{4e00}-\x{9fa5}-]{0,127}$/u', $name)) {
            throw new \InvalidArgumentException('参数名不合法: ' . $name);
        }
        $type = in_array($type, ['string', 'number', 'date', 'secret'], true) ? $type : 'string';
        $s = $this->pdo->prepare('SELECT id FROM etl_task_param WHERE task_code=? AND name=?');
        $s->execute([$taskCode, $name]);
        $id = (int) $s->fetchColumn();
        if ($id) {
            $u = $this->pdo->prepare('UPDATE etl_task_param SET value=?,type=?,description=?,updated_at=CURRENT_TIMESTAMP WHERE id=?');
            $u->execute([$value, $type, $description, $id]);
            return $id;
        }
        $i = $this->pdo->prepare('INSERT INTO etl_task_param(task_code,name,value,type,description,created_at,updated_at)
                                  VALUES(?,?,?,?,?,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)');
        $i->execute([$taskCode, $name, $value, $type, $description]);
        return (int) $this->pdo->lastInsertId();
    }

    public function deleteTaskParam(int $id): bool
    {
        $s = $this->pdo->prepare('DELETE FROM etl_task_param WHERE id=?');
        $s->execute([$id]);
        return $s->rowCount() > 0;
    }

    /** 按 code 精确匹配优先、name 兜底（参数赋值节点的数据连接选择） */
    public function getDataSourceByCode(string $code): ?array
    {
        $s = $this->pdo->prepare('SELECT * FROM data_source WHERE code=? OR name=? ORDER BY (code=?) DESC LIMIT 1');
        $s->execute([$code, $code, $code]);
        $r = $s->fetch(\PDO::FETCH_ASSOC);
        return $r ?: null;
    }
}
