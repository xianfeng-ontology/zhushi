<?php
/**
 * 铸实 · 检测任务质量报告（只读聚合）
 * 对标 FDL doc-1084/1189 数据管理-质量报告：按维度/严重度/状态/任务聚合 dq_issue。
 * 不建报告表（避免双写不一致），查询时实时计算；枚举白名单防注入。
 */
namespace App\Services;

use PDO;

final class DqReportService
{
    private const DIMENSIONS = ['completeness', 'consistency', 'accuracy', 'validity', 'uniqueness', 'timeliness', 'format'];
    private const SEVERITIES = ['error', 'warn'];
    private const STATUSES   = ['open', 'closed', 'resolved', 'ignored'];
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? \Database::pdo();
    }

    /** 构建质量报告；$taskId=null 表示全任务 */
    public function build(?int $taskId, int $topN = 10): array
    {
        $topN = max(1, min(100, $topN));
        $where = $taskId !== null && $taskId > 0 ? 'WHERE task_id=' . (int) $taskId : '';
        $total = (int) $this->pdo->query("SELECT count(*) FROM dq_issue $where")->fetchColumn();

        $bySeverity = array_fill_keys(self::SEVERITIES, 0);
        foreach ($this->pdo->query("SELECT severity, count(*) c FROM dq_issue $where GROUP BY severity") as $r) {
            $k = in_array($r['severity'], self::SEVERITIES, true) ? $r['severity'] : 'other';
            $bySeverity[$k] = (int) $r['c'];
        }
        $byStatus = array_fill_keys(self::STATUSES, 0);
        foreach ($this->pdo->query("SELECT status, count(*) c FROM dq_issue $where GROUP BY status") as $r) {
            $k = in_array($r['status'], self::STATUSES, true) ? $r['status'] : 'other';
            $byStatus[$k] = (int) $r['c'];
        }
        $done = (int) ($byStatus['closed'] + $byStatus['resolved'] + $byStatus['ignored']);
        $closeRate = $total > 0 ? round($done / $total * 100, 1) : 100.0;

        // 六维分布（按枚举白名单归类）
        $dim = [];
        foreach ($this->pdo->query("SELECT dimension, count(*) c FROM dq_issue $where GROUP BY dimension") as $r) {
            $k = in_array($r['dimension'], self::DIMENSIONS, true) ? $r['dimension'] : 'other';
            $dim[$k] = (int) $r['c'];
        }
        $dimensions = [];
        foreach (self::DIMENSIONS as $d) {
            $dimensions[] = ['dimension' => $d, 'count' => $dim[$d] ?? 0];
        }
        if (isset($dim['other'])) { $dimensions[] = ['dimension' => 'other', 'count' => $dim['other']]; }

        // 任务排行：未关闭的 error 问题数倒序
        $byTask = [];
        $taskWhere = $taskId !== null && $taskId > 0 ? 'WHERE d.task_id=' . (int) $taskId : '';
        $taskSql = "SELECT d.task_id, t.code, count(*) FILTER (WHERE d.severity='error' AND d.status='open') open_error, count(*) total
                    FROM dq_issue d LEFT JOIN etl_task t ON t.id=d.task_id $taskWhere
                    GROUP BY d.task_id, t.code ORDER BY open_error DESC, total DESC LIMIT $topN";
        try {
            foreach ($this->pdo->query($taskSql) as $r) {
                $byTask[] = ['task_id' => (int) $r['task_id'], 'code' => (string) ($r['code'] ?? ''),
                             'open_error' => (int) $r['open_error'], 'total' => (int) $r['total']];
            }
        } catch (\Throwable $e) {
            // FILTER 语法在旧 PG 不支持时回退
            foreach ($this->pdo->query("SELECT d.task_id, t.code, d.severity, d.status FROM dq_issue d LEFT JOIN etl_task t ON t.id=d.task_id $taskWhere") as $r) {
                $key = (int) $r['task_id'];
                if (!isset($byTask[$key])) { $byTask[$key] = ['task_id' => $key, 'code' => (string) ($r['code'] ?? ''), 'open_error' => 0, 'total' => 0]; }
                $byTask[$key]['total']++;
                if ($r['severity'] === 'error' && $r['status'] === 'open') { $byTask[$key]['open_error']++; }
            }
            usort($byTask, fn($a, $b) => [$b['open_error'], $b['total']] <=> [$a['open_error'], $a['total']]);
            $byTask = array_slice($byTask, 0, $topN);
        }

        // 对象清单：按 (field, rule_type) 聚合命中
        $objects = [];
        foreach ($this->pdo->query("SELECT field, rule_type, count(*) c FROM dq_issue $where GROUP BY field, rule_type ORDER BY c DESC LIMIT $topN") as $r) {
            $objects[] = ['field' => (string) $r['field'], 'rule_type' => (string) $r['rule_type'], 'hits' => (int) $r['c']];
        }

        return [
            'scope' => ['task_id' => $taskId],
            'overview' => ['total' => $total, 'by_severity' => $bySeverity, 'by_status' => $byStatus, 'close_rate' => $closeRate],
            'dimensions' => $dimensions,
            'by_task' => array_values($byTask),
            'objects' => $objects,
        ];
    }
}
