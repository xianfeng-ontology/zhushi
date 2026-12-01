<?php
/**
 * 铸实 · 数据接收 API 读取连接器（D1 / FDL doc-909）
 * 从 ingest_message 读取 pending 变更并展开为 rows；读取即标记 processed。
 * 语义：at-least-once（失败可重投），不宣称 exactly-once。
 */
namespace App\Connectors;

use Database;

class IngestConnector implements ConnectorInterface
{
    use ConnectorTrait;

    protected array $describeRules = [
        'endpoint' => ['type' => 'string', 'default' => '', 'desc' => '接收端点 code（必填，白名单）'],
        'limit' => ['type' => 'int', 'default' => 500, 'min' => 1, 'max' => 10000, 'desc' => '单批最大行数'],
    ];

    public function name(): string { return 'ingest'; }

    public function fetch(array $config, array $state): array
    {
        $ep = (string) ($config['endpoint'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_.-]{1,40}$/', $ep)) {
            throw new \RuntimeException('接收端点 code 非法或为空');
        }
        $limit = max(1, min(10000, (int) ($config['limit'] ?? 500)));
        $since = (int) ($state['id'] ?? 0);
        $pdo = Database::pdo();
        $q = $pdo->prepare("SELECT id,payload_json FROM ingest_message
                            WHERE endpoint_code=? AND status='pending' AND id>?
                            ORDER BY id ASC LIMIT $limit");
        $q->execute([$ep, $since]);
        $rows = []; $ids = [];
        foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $p = json_decode((string) $r['payload_json'], true);
            if (!is_array($p)) { $ids[] = (int) $r['id']; continue; }
            $row = $p;
            if (!isset($row['id'])) { $row['id'] = (int) $r['id']; }
            $row['_ingest_id'] = (int) $r['id'];
            $rows[] = $row;
            $ids[] = (int) $r['id'];
        }
        if ($ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $pdo->prepare("UPDATE ingest_message SET status='processed',processed_at=CURRENT_TIMESTAMP WHERE id IN ($in)")
                ->execute($ids);
        }
        return ['rows' => $rows, 'descriptions' => [],
                'next_state' => $ids ? ['id' => max($ids)] : ['id' => $since],
                'meta' => ['endpoint' => $ep, 'consumed' => count($ids)]];
    }
}
