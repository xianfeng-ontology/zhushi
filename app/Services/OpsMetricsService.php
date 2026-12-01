<?php
/**
 * 铸实 · 运维可观测服务（E1 指标 / E2 通知 / E3 SLO / E4 DDL 检测）
 * 依据：FDL doc-793/893/621/644。指标一律从原始表重算，不缓存伪造。
 */
namespace App\Services;

use Database;

final class OpsMetricsService
{
    private \PDO $pdo;
    public function __construct(?\PDO $pdo = null) { $this->pdo = $pdo ?? Database::pdo(); }

    /** E1：失败率 / P95 / 排行 / 甘特桶 / 脏数据排行（从 etl_run + dq_issue 重算） */
    public function overview(int $limit = 1000): array
    {
        $limit = max(1, min(10000, $limit));
        $q = $this->pdo->query("SELECT t.code AS code,r.status AS status,r.elapsed_ms AS ms,r.started_at AS started
                                FROM etl_run r LEFT JOIN etl_task t ON t.id=r.task_id
                                ORDER BY r.id DESC LIMIT $limit");
        $rows = $q->fetchAll(\PDO::FETCH_ASSOC);
        $total = count($rows);
        $failed = count(array_filter($rows, fn($r) => $r['status'] === 'failed'));
        $times = array_values(array_filter(array_column($rows, 'ms'), fn($v) => $v !== null));
        sort($times);
        $p95 = $times ? (int) $times[max(0, (int) ceil(count($times) * 0.95) - 1)] : 0;
        $byTask = $gantt = [];
        foreach ($rows as $r) {
            $c = (string) ($r['code'] ?? '(unknown)');
            $byTask[$c] ??= ['code' => $c, 'total' => 0, 'failed' => 0, 'total_ms' => 0];
            $byTask[$c]['total']++;
            $byTask[$c]['failed'] += $r['status'] === 'failed' ? 1 : 0;
            $byTask[$c]['total_ms'] += (int) ($r['ms'] ?? 0);
            $minute = substr((string) ($r['started'] ?? ''), 0, 16);
            $gantt[$minute] ??= ['minute' => $minute, 'runs' => 0, 'failed' => 0, 'avg_ms' => 0, '_ms' => 0];
            $gantt[$minute]['runs']++;
            $gantt[$minute]['failed'] += $r['status'] === 'failed' ? 1 : 0;
            $gantt[$minute]['_ms'] += (int) ($r['ms'] ?? 0);
        }
        foreach ($byTask as &$t) {
            $t['fail_pct'] = $t['total'] ? round($t['failed'] * 100 / $t['total'], 2) : 0;
            $t['avg_ms'] = $t['total'] ? (int) ($t['total_ms'] / $t['total']) : 0;
            unset($t['total_ms']);
        }
        unset($t);
        foreach ($gantt as &$g) { $g['avg_ms'] = $g['runs'] ? (int) ($g['_ms'] / $g['runs']) : 0; unset($g['_ms']); }
        unset($g);
        $dirty = $this->pdo->query("SELECT t.code AS code,count(*) AS open_issues FROM dq_issue d
                                    JOIN etl_task t ON t.id=d.task_id WHERE d.status='open'
                                    GROUP BY t.code ORDER BY open_issues DESC")->fetchAll(\PDO::FETCH_ASSOC);
        return ['total' => $total, 'failed' => $failed,
                'fail_pct' => $total ? round($failed * 100 / $total, 2) : 0,
                'p95_ms' => $p95, 'by_fail_rate' => array_values($byTask),
                'by_duration' => array_values($byTask), 'gantt' => array_values($gantt),
                'dirty_rank' => $dirty];
    }

    /** E2：任务失败通知（同一 task+instance 只报一次） */
    public function notifyFailure(string $taskCode, string $instanceId, string $error): bool
    {
        try {
            $q = $this->pdo->prepare("SELECT count(*) FROM task_alert_log WHERE task_code=? AND instance_id=? AND kind='task_failed'");
            $q->execute([$taskCode, $instanceId]);
            if ((int) $q->fetchColumn() > 0) { return false; }
            $this->pdo->prepare("INSERT INTO task_alert_log(task_code,instance_id,kind,detail) VALUES(?,?,'task_failed',?)")
                ->execute([$taskCode, $instanceId, mb_substr($error, 0, 1000)]);
            $p = dirname(__DIR__, 2) . '/core/AlertPusher.php';
            if (is_file($p)) {
                require_once $p;
                \AlertPusher::fire('task_failed:' . $instanceId, '⚠️ ETL 任务失败',
                    "任务 [$taskCode] 实例 $instanceId 失败：$error", 'critical');
            }
            return true;
        } catch (\Throwable $e) { return false; }
    }

    /** E3：SLO 达标 / 错误预算 / 数据新鲜度 */
    public function sloStatus(string $scope, string $code): array
    {
        $q = $this->pdo->prepare('SELECT * FROM slo_config WHERE scope=? AND code=? AND enabled=1 ORDER BY id DESC LIMIT 1');
        $q->execute([$scope, $code]);
        $cfg = $q->fetch(\PDO::FETCH_ASSOC);
        $fresh = $this->freshness();
        if (!$cfg) { return ['configured' => false, 'freshness_sec' => $fresh]; }
        $target = (float) $cfg['target_pct'];
        $days = max(1, min(365, (int) $cfg['window_days']));
        $since = date('Y-m-d H:i:s', time() - $days * 86400);
        $s = $this->pdo->prepare("SELECT count(*) n,sum(CASE WHEN status='success' THEN 1 ELSE 0 END) ok
                                  FROM etl_run r WHERE started_at>=? AND task_id=(SELECT id FROM etl_task WHERE code=?)");
        $s->execute([$since, $code]);
        $row = $s->fetch(\PDO::FETCH_ASSOC) ?: [];
        $n = (int) ($row['n'] ?? 0);
        $ok = (int) ($row['ok'] ?? 0);
        $rate = $n ? round($ok * 100 / $n, 2) : 100.0;
        return ['configured' => true, 'scope' => $scope, 'code' => $code, 'target_pct' => $target,
                'window_days' => $days, 'runs' => $n, 'success' => $ok, 'success_pct' => $rate,
                'met' => $rate >= $target, 'error_budget' => round((100 - $target) / 100 * $n - ($n - $ok), 2),
                'freshness_sec' => $fresh];
    }

    public function freshness(): ?int
    {
        $v = $this->pdo->query("SELECT max(finished_at) FROM etl_run WHERE status='success'")->fetchColumn();
        return $v ? max(0, time() - strtotime((string) $v)) : null;
    }

    /** E4：DDL 快照采集 / 变更检测（首次采集不告警） */
    public function captureDdl(bool $detect = false): array
    {
        $live = [];
        $driver = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        if ($driver === 'pgsql') {
            $q = $this->pdo->query("SELECT table_name,column_name,data_type FROM information_schema.columns
                                    WHERE table_schema='public' AND table_name NOT LIKE 'pg_%'
                                    ORDER BY table_name,ordinal_position");
        } else {
            $q = $this->pdo->query("SELECT name AS table_name,name AS column_name,type AS data_type FROM sqlite_master WHERE 1=0");
        }
        foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $live[$r['table_name']][$r['column_name']] = $r['data_type'];
        }
        $changes = [];
        if ($detect) {
            $oldRows = $this->pdo->query('SELECT table_name,columns_json FROM ddl_snapshot')->fetchAll(\PDO::FETCH_ASSOC);
            foreach ($oldRows as $r) {
                $old = json_decode((string) $r['columns_json'], true) ?: [];
                $new = $live[$r['table_name']] ?? [];
                foreach (array_diff_key($new, $old) as $col => $type) {
                    $changes[] = ['table' => $r['table_name'], 'kind' => 'add_column', 'column' => $col];
                }
                foreach (array_diff_key($old, $new) as $col => $type) {
                    $changes[] = ['table' => $r['table_name'], 'kind' => 'drop_column', 'column' => $col];
                }
            }
            $ins = $this->pdo->prepare('INSERT INTO ddl_change_event(table_name,kind,detail) VALUES(?,?,?)');
            foreach ($changes as $c) {
                $ins->execute([$c['table'], $c['kind'], $c['column']]);
            }
            if ($changes) {
                try {
                    $p = dirname(__DIR__, 2) . '/core/AlertPusher.php';
                    if (is_file($p)) {
                        require_once $p;
                        \AlertPusher::fire('ddl_change:' . date('YmdHis'), '⚠️ 源表结构变化',
                            json_encode($changes, JSON_UNESCAPED_UNICODE), 'warning');
                    }
                } catch (\Throwable $e) {}
            }
        }
        $this->pdo->exec('DELETE FROM ddl_snapshot');
        $ins = $this->pdo->prepare("INSERT INTO ddl_snapshot(table_name,columns_json) VALUES(?,?)");
        foreach ($live as $tn => $cols) {
            $ins->execute([$tn, json_encode($cols, JSON_UNESCAPED_UNICODE)]);
        }
        return ['tables' => count($live), 'changes' => $changes];
    }
}
