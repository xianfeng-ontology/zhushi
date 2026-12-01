<?php
/**
 * 铸实 · 调度器（B1 心脏）
 * 依据：docs/调度器与实例状态机-开发文档-20261122.md §2/§4
 * 职责：扫描到期任务 → 幂等派发实例 → 调 PipelineRunner → 状态机收口。
 * 判据：shell/verify_fdl_gap.php J8（cron 消费者）、J2（幂等）
 */
namespace App\Scheduler;

use App\Etl\EtlRepository;
use App\Etl\PipelineRunner;

class Scheduler
{
    private EtlRepository $repo;
    private PipelineRunner $runner;

    public function __construct(EtlRepository $repo, PipelineRunner $runner)
    {
        $this->repo = $repo;
        $this->runner = $runner;
    }

    /**
     * 一次心跳：扫描到期任务并派发。
     * @param \DateTimeInterface $now
     * @param bool $dry 只扫描不执行
     * @return array{scanned:int, dispatched:array, skipped:array, errors:array}
     */
    public function tick(\DateTimeInterface $now, bool $dry = false): array
    {
        $out = ['scanned' => 0, 'dispatched' => [], 'skipped' => [], 'errors' => []];
        $tasks = $this->repo->listTasks();
        $scheduledAt = $now->format('Y-m-d H:i:00');

        foreach ($tasks as $t) {
            if (empty($t['schedule_enabled'])) { continue; }
            $cron = trim((string) ($t['cron'] ?? ''));
            if ($cron === '') { continue; }
            $out['scanned']++;
            try {
                $match = CronParser::parse($cron);
            } catch (\Throwable $e) {
                $out['errors'][] = $t['code'] . ': cron 非法 - ' . $e->getMessage();
                continue;
            }
            if (!$match($now)) { continue; }

            // C2 质量门禁：上游有未关闭强规则问题时，拒绝派发（下游 etl_run 不产生）
            $gate = $this->repo->gateBlocked((string) $t['code']);
            if ($gate['blocked']) {
                $out['skipped'][] = ['code' => $t['code'], 'instance_id' => '',
                                     'reason' => 'dq_gate', 'detail' => $gate['reason']];
                continue;
            }

            // B7 并发闸门：超限本次心跳不派发（排队等待下一心跳）
            $cc = $this->repo->concurrencyStatus((int) $t['id']);
            if (!$cc['allowed']) {
                $out['skipped'][] = ['code' => $t['code'], 'instance_id' => '',
                                     'reason' => 'concurrency_limit', 'detail' => json_encode($cc)];
                continue;
            }

            $instanceId = 'ins_' . $now->format('YmdHis') . '_' . substr(md5($t['code'] . $scheduledAt), 0, 6);
            $trigger = 'cron';
            if ($dry) {
                $out['dispatched'][] = ['code' => $t['code'], 'instance_id' => $instanceId, 'dry' => true];
                continue;
            }
            // 幂等派发：唯一键冲突时返回既有实例
            [$inst, $created] = $this->repo->dispatchInstance((int) $t['id'], $scheduledAt, $trigger, $instanceId);
            if (!$created) {
                $out['skipped'][] = ['code' => $t['code'], 'instance_id' => $inst['instance_id'], 'reason' => 'already_dispatched'];
                continue;
            }
            // 协作式终止检查：若已被 kill，跳过执行
            if (!InstanceState::canTransit('pending', 'running')) {
                $out['errors'][] = '状态机异常'; continue;
            }
            if (!$this->repo->transitInstance($inst['instance_id'], 'running')) {
                $out['skipped'][] = ['code' => $t['code'], 'instance_id' => $inst['instance_id'], 'reason' => 'state_guard'];
                continue;
            }
            $result = $this->runner->run((string) $t['code'], [
                'run_id' => 'sched_' . $inst['instance_id'],
                'timeout_sec' => (int) ($t['timeout_sec'] ?? 300),
                'log_level' => (string) ($t['log_level'] ?? 'info'),
                'instance_id' => $inst['instance_id'],
            ]);
            $ok = !empty($result['ok']);
            $toState = $ok ? InstanceState::SUCCESS : InstanceState::FAILED;
            $this->repo->transitInstance($inst['instance_id'], $toState, [
                'run_id' => (string) ($result['run_id'] ?? ''),
                'error'  => (string) ($result['error'] ?? ''),
                'attempt' => $ok ? 0 : 1, // 初次执行已算 1 次，重跑最多补到 max_attempts
            ]);
            // B4 失败自动重跑（实际重新执行，不留 retrying 空壳）
            if (!$ok) {
                if (!class_exists(\App\Services\OpsMetricsService::class, false)) {
                    require_once dirname(__DIR__) . '/Services/OpsMetricsService.php';
                }
                (new \App\Services\OpsMetricsService())->notifyFailure(
                    (string) $t['code'], $inst['instance_id'], (string) ($result['error'] ?? ''));
                $retry = $this->retryInstance($inst['instance_id']);
                if (!empty($retry['ok'])) { $toState = InstanceState::SUCCESS; }
            }
            $out['dispatched'][] = ['code' => $t['code'], 'instance_id' => $inst['instance_id'],
                                    'run_id' => $result['run_id'] ?? '', 'status' => $toState];
        }
        return $out;
    }

    /** 手动/API 拉起：走 manual 触发类型，立即时刻 */
    public function startNow(string $taskCode, string $triggerType = 'manual'): array
    {
        $t = $this->repo->getTask($taskCode);
        if (!$t) { return ['ok' => false, 'error' => '任务不存在']; }
        if (!in_array($triggerType, ['manual', 'api', 'event'], true)) {
            return ['ok' => false, 'error' => '非法触发类型'];
        }
        // C2 质量门禁：与定时派发同规则，手动/API 拉起同样受控
        $gate = $this->repo->gateBlocked($taskCode);
        if ($gate['blocked']) {
            return ['ok' => false, 'error' => $gate['reason'], 'gate_task' => $gate['gate_task']];
        }
        $now = new \DateTimeImmutable();
        $scheduledAt = $now->format('Y-m-d H:i:s');
        $instanceId = 'ins_' . $now->format('YmdHis') . '_' . substr(md5($taskCode . $scheduledAt . $triggerType), 0, 6);
        [$inst] = $this->repo->dispatchInstance((int) $t['id'], $scheduledAt, $triggerType, $instanceId);
        if (!$this->repo->transitInstance($inst['instance_id'], 'running')) {
            return ['ok' => false, 'error' => '状态迁移失败', 'instance_id' => $inst['instance_id']];
        }
        $result = $this->runner->run($taskCode, [
            'run_id' => 'api_' . $inst['instance_id'],
            'timeout_sec' => (int) ($t['timeout_sec'] ?? 300),
            'log_level' => (string) ($t['log_level'] ?? 'info'),
            'instance_id' => $inst['instance_id'],
        ]);
        $ok = !empty($result['ok']);
        if (!$ok) {
            if (!class_exists(\App\Services\OpsMetricsService::class, false)) {
                require_once dirname(__DIR__) . '/Services/OpsMetricsService.php';
            }
            (new \App\Services\OpsMetricsService())->notifyFailure(
                $taskCode, $inst['instance_id'], (string) ($result['error'] ?? ''));
        }
        $this->repo->transitInstance($inst['instance_id'], $ok ? 'success' : 'failed', [
            'run_id' => (string) ($result['run_id'] ?? ''),
            'error'  => (string) ($result['error'] ?? ''),
        ]);
        return ['ok' => $ok, 'instance_id' => $inst['instance_id'],
                'run_id' => $result['run_id'] ?? '', 'status' => $ok ? 'success' : 'failed'];
    }

    /**
     * B5 补数（doc-623）：按时间窗口重跑，落 etl_backfill 记录。
     * 幂等由 PipelineRunner 的 upsert 落地保证，同窗口重跑结果 hash 不变。
     */
    public function backfill(string $taskCode, string $start, string $end): array
    {
        $r = $this->repo->createBackfill($taskCode, $start, $end);
        if (!$r['ok']) { return $r; }
        $res = $this->runner->run($taskCode, [
            'run_id' => 'backfill_' . $r['id'],
            'window' => ['start' => $start, 'end' => $end],
        ]);
        $this->repo->finishBackfill((int) $r['id'], $res);
        return ['ok' => !empty($res['ok']), 'id' => $r['id'], 'run_id' => $res['run_id'] ?? '',
                'rows_in' => $res['rows_in'] ?? 0, 'rows_out' => $res['rows_out'] ?? 0,
                'error' => $res['error'] ?? ''];
    }

    /**
     * B4 失败重跑：failed/retrying → retrying → running，最多 max_attempts 次。
     * 每次实际调用 PipelineRunner 并写 etl_retry_log。
     */
    public function retryInstance(string $instanceId): array
    {
        $inst = $this->repo->getInstance($instanceId);
        if (!$inst) { return ['ok' => false, 'error' => '实例不存在']; }
        $t = $this->repo->getTaskById((int) $inst['task_id']);
        if (!$t) { return ['ok' => false, 'error' => '任务不存在']; }
        $max = max(1, (int) ($t['max_attempts'] ?? 1));
        $attempt = (int) ($inst['attempt'] ?? 0);
        $delay = max(0, min(3600, (int) ($t['retry_delay_sec'] ?? 0)));
        $last = null;
        while ($attempt < $max) {
            if (InstanceState::canTransit((string) $inst['status'], InstanceState::RETRYING)) {
                $this->repo->transitInstance($instanceId, InstanceState::RETRYING, ['attempt' => $attempt]);
            }
            if (!$this->repo->transitInstance($instanceId, InstanceState::RUNNING)) {
                return ['ok' => false, 'error' => '状态迁移失败', 'attempt' => $attempt];
            }
            $attempt++;
            $res = $this->runner->run((string) $t['code'], [
                'run_id' => 'retry_' . $instanceId . '_' . $attempt,
                'timeout_sec' => (int) ($t['timeout_sec'] ?? 300),
                'log_level' => (string) ($t['log_level'] ?? 'info'),
                'instance_id' => $instanceId,
            ]);
            $this->repo->logRetry($instanceId, $attempt, $delay, (string) ($res['error'] ?? ''));
            if (!empty($res['ok'])) {
                $this->repo->transitInstance($instanceId, InstanceState::SUCCESS, [
                    'run_id' => (string) ($res['run_id'] ?? ''), 'attempt' => $attempt]);
                return ['ok' => true, 'status' => 'success', 'attempt' => $attempt, 'run_id' => $res['run_id'] ?? ''];
            }
            $this->repo->transitInstance($instanceId, InstanceState::FAILED, [
                'error' => (string) ($res['error'] ?? ''), 'attempt' => $attempt]);
            $inst['status'] = InstanceState::FAILED;
            $last = $res;
        }
        return ['ok' => false, 'status' => 'failed', 'attempt' => $attempt, 'error' => (string) ($last['error'] ?? '')];
    }

    /** 协作式终止：实例被置 killed，PipelineRunner 每步前检查并提前退出 */
    public function kill(string $instanceId): array
    {
        $inst = $this->repo->getInstance($instanceId);
        if (!$inst) { return ['ok' => false, 'error' => '实例不存在']; }
        if ($inst['status'] === 'killed') { return ['ok' => true, 'instance_id' => $instanceId, 'status' => 'killed']; }
        $ok = $this->repo->transitInstance($instanceId, 'killed', ['error' => 'killed by control plane']);
        return ['ok' => $ok, 'instance_id' => $instanceId, 'status' => $ok ? 'killed' : $inst['status']];
    }
}
