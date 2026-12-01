<?php
/**
 * 铸实 · rawdata 原始层读取连接器（2026-11-20）
 * 依据：docs/rawdata原始层与跨库应用层聚合开发文档-20261120.md §3.2
 *
 * 从 rawdata.public.raw_api_record 按 checkpoint(last_change) + processed_at IS NULL
 * 读未处理原始记录，payload JSONB 展开为 rows，每行注入 _raw_id / raw_run_id 供血缘透传。
 * 只读 raw（rdadmin 连接），不写 zhushi；处理完成标记由 PipelineRunner load 后执行。
 * 安全：source_code / limit 走白名单与范围钳制，SQL 全参数化。
 */

namespace App\Connectors;

use Database;

class FromRawConnector implements ConnectorInterface
{
    use ConnectorTrait;

    protected array $describeRules = [
        'source_code' => ['type' => 'string', 'default' => '', 'desc' => '数据源编码（必填，白名单校验）'],
        'endpoint' => ['type' => 'string', 'default' => '', 'desc' => '接口标识过滤（可选）'],
        'checkpoint_field' => ['type' => 'string', 'default' => 'last_change', 'desc' => '断点字段（默认 last_change）'],
        'limit' => ['type' => 'int', 'default' => 1000, 'min' => 1, 'max' => 10000, 'desc' => '单批最大行数'],
        'raw_table' => ['type' => 'string', 'default' => 'public.raw_api_record', 'desc' => 'raw 表（白名单）'],
    ];

    public function name(): string { return 'from_raw'; }

    /** 表名白名单：仅允许 public.<合法标识> */
    private function safeTable(string $t): string
    {
        if (!preg_match('/^public\.[A-Za-z_][A-Za-z0-9_]*$/', $t)) {
            throw new \RuntimeException('raw 表名非法（仅允许 public.<标识符>）: ' . $t);
        }
        return $t;
    }

    public function fetch(array $config, array $state): array
    {
        $source = (string) ($config['source_code'] ?? '');
        if ($source === '' || !preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $source)) {
            throw new \RuntimeException('source_code 非法或为空');
        }
        $table = $this->safeTable((string) ($config['raw_table'] ?? 'public.raw_api_record'));
        $endpoint = (string) ($config['endpoint'] ?? '');
        $field = (string) ($config['checkpoint_field'] ?? 'last_change');
        if (!in_array($field, ['last_change', 'fetch_time'], true)) {
            throw new \RuntimeException('断点字段仅支持 last_change/fetch_time');
        }
        $limit = max(1, min(10000, (int) ($config['limit'] ?? 1000)));
        $since = $state[$field] ?? '';

        $where = "source_code = ? AND processed_at IS NULL";
        $params = [$source];
        if ($endpoint !== '') { $where .= " AND endpoint = ?"; $params[] = $endpoint; }
        if ($since !== '') { $where .= " AND $field > ?"; $params[] = $since; }
        $sql = "SELECT raw_id, payload, last_change, fetch_time, endpoint, run_id
                FROM $table WHERE $where ORDER BY $field ASC, raw_id ASC LIMIT $limit";

        $pdo = Database::rawPdo();
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $records = $st->fetchAll(\PDO::FETCH_ASSOC);

        $rows = [];
        $ids = [];
        $maxCp = $since;
        foreach ($records as $rec) {
            $payload = json_decode((string) $rec['payload'], true);
            if (!is_array($payload)) { $payload = []; }
            // 只展开 payload 原始字段；raw 层控制字段一律加下划线前缀，
            // 避免被 doLoad 当业务列 INSERT 到目标表（doLoad 跳过下划线列）。
            $payload['_raw_id'] = (int) $rec['raw_id'];          // 血缘透传用
            $payload['_raw_run_id'] = $rec['run_id'] ?? '';
            $payload['_raw_endpoint'] = $rec['endpoint'] ?? '';
            $payload['_raw_last_change'] = $rec['last_change'] ?? '';
            $rows[] = $payload;
            $ids[] = (int) $rec['raw_id'];
            $cpVal = (string) ($rec[$field] ?? '');
            if ($cpVal !== '' && $cpVal > $maxCp) { $maxCp = $cpVal; }
        }

        return [
            'rows' => $rows,
            'next_state' => [$field => $maxCp],
            'meta' => [
                'connector' => $this->name(),
                'source_code' => $source,
                'count' => count($rows),
                'raw_ids' => $ids,
                'since' => $since,
            ],
        ];
    }

    /** 连通性测试：读 1 行样本，不标记 processed */
    public function test(array $config): array
    {
        $t0 = microtime(true);
        try {
            $cfg = $config;
            $cfg['limit'] = 1;
            $r = $this->fetch($cfg, []);
            return ['ok' => true, 'latency_ms' => (int) ((microtime(true) - $t0) * 1000),
                    'sample' => array_slice($r['rows'], 0, 1), 'row_count' => $r['meta']['count'], 'error' => ''];
        } catch (\Throwable $e) {
            return ['ok' => false, 'latency_ms' => (int) ((microtime(true) - $t0) * 1000),
                    'sample' => [], 'row_count' => 0, 'error' => $e->getMessage()];
        }
    }
}
