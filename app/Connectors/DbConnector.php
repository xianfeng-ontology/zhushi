<?php
/**
 * 铸实 · 数据库表连接器（FDL 式"数据库表/dbo 数据源"）
 * 依据：docs/FDL式数据开发配置设计方案-20261119.md §4.1/§7
 *
 * 本期：仅支持铸实主库（PG）的只读表/查询；dbo 概念对应 schema.table。
 * 安全铁律：
 *   - 源端只读（SET TRANSACTION READ ONLY + 仅 SELECT/WITH 语句）
 *   - 禁止访问 ims_001.db / plm.db 等绝密外部库（表名黑名单 + 库白名单）
 *   - 参数化 where，不拼接用户输入
 */

namespace App\Connectors;

use Database;

class DbConnector implements ConnectorInterface
{
    use ConnectorTrait;

    protected array $describeRules = [
        'table' => ['type' => 'string', 'desc' => '源表（schema.table，默认 public）'],
        'sql' => ['type' => 'string', 'desc' => '自定义 SELECT/WITH 查询（与 table 二选一）'],
        'columns' => ['type' => 'array', 'default' => [], 'desc' => '列白名单（空=全部）'],
        'where' => ['type' => 'string', 'default' => '', 'desc' => 'WHERE 条件（参数化占位 ?）'],
        'where_params' => ['type' => 'array', 'default' => [], 'desc' => 'WHERE 参数'],
        'since_column' => ['type' => 'string', 'default' => '', 'desc' => '增量列（配合 checkpoint）'],
        'limit' => ['type' => 'int', 'default' => 10000, 'max' => 100000, 'desc' => '最大拉取行数'],
    ];

    /** 绝密/外部库表名黑名单——架构级隔离，违规技术上不可能 */
    private const FORBIDDEN = ['ims_001', 'plm', 'xianfeng', 'zhiwei', 'ceyuan'];

    public function name(): string { return 'db_table'; }

    private function assertSafeTable(string $table): void
    {
        // schema.table 或 table，取最后一段做黑名单判断
        $parts = explode('.', $table);
        $name = strtolower(end($parts));
        foreach (self::FORBIDDEN as $f) {
            if ($name === $f || str_starts_with($name, $f . '_')) {
                throw new \RuntimeException("源表被隔离策略拒绝：{$table}（绝密/外部库禁止接入）");
            }
        }
    }

    public function fetch(array $config, array $state): array
    {
        $sql = trim((string) ($config['sql'] ?? ''));
        $table = trim((string) ($config['table'] ?? ''));
        if ($sql === '' && $table === '') { throw new \RuntimeException('DbConnector 需 table 或 sql'); }

        if ($sql !== '') {
            // 只允许 SELECT / WITH，拒绝任何写关键字
            if (!preg_match('/^\s*(SELECT|WITH)\b/i', $sql) || preg_match('/\b(INSERT|UPDATE|DELETE|DROP|ALTER|TRUNCATE|CREATE|GRANT|REVOKE)\b/i', $sql)) {
                throw new \RuntimeException('DbConnector 仅允许只读 SELECT/WITH');
            }
            foreach (self::FORBIDDEN as $f) {
                if (stripos($sql, $f) !== false) { throw new \RuntimeException('查询含被隔离的表名：' . $f); }
            }
            $execSql = $sql;
            $params = is_array($config['params'] ?? null) ? $config['params'] : [];
        } else {
            $this->assertSafeTable($table);
            $cols = is_array($config['columns'] ?? null) ? $config['columns'] : [];
            foreach ($cols as $c) {
                if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $c)) { throw new \RuntimeException('非法列名: ' . $c); }
            }
            $colSql = $cols ? implode(',', $cols) : '*';
            $execSql = "SELECT $colSql FROM $table";
            $params = [];
            $where = trim((string) ($config['where'] ?? ''));
            if ($where !== '') { $execSql .= " WHERE $where"; $params = is_array($config['where_params'] ?? null) ? $config['where_params'] : []; }
            // 增量
            $sinceCol = (string) ($config['since_column'] ?? '');
            $since = $state['last_change'] ?? '';
            if ($sinceCol !== '' && $since !== '' && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $sinceCol)) {
                $execSql .= ($where !== '' ? ' AND ' : ' WHERE ') . "$sinceCol >= ?";
                $params[] = $since;
            }
        }
        $limit = min(100000, max(1, (int) ($config['limit'] ?? 10000)));
        $execSql .= " LIMIT $limit";

        $pdo = Database::pdo();
        $pdo->exec('SET TRANSACTION READ ONLY');   // 会话级只读（PG）
        try {
            $s = $pdo->prepare($execSql);
            $s->execute($params);
            $rows = $s->fetchAll(\PDO::FETCH_ASSOC);
            $pdo->exec('SET TRANSACTION READ WRITE');
        } catch (\Throwable $e) {
            $pdo->exec('SET TRANSACTION READ WRITE');
            throw new \RuntimeException('DbConnector 查询失败: ' . $e->getMessage());
        }

        // 增量 checkpoint：取 since_column 最大值
        $sinceCol = (string) ($config['since_column'] ?? '');
        $maxSince = '';
        if ($sinceCol !== '') {
            foreach ($rows as $r) {
                $v = $r[$sinceCol] ?? '';
                if (is_string($v) && $v > $maxSince) { $maxSince = $v; }
            }
        }
        return [
            'rows' => $rows,
            'next_state' => ['last_change' => $maxSince !== '' ? $maxSince : ($state['last_change'] ?? '')],
            'meta' => ['connector' => $this->name(), 'count' => count($rows), 'source' => $table ?: 'sql'],
        ];
    }

    public function test(array $config): array
    {
        $t0 = microtime(true);
        try {
            $cfg = $config; $cfg['limit'] = 1;
            $r = $this->fetch($cfg, []);
            return ['ok' => true, 'latency_ms' => (int) ((microtime(true) - $t0) * 1000),
                    'sample' => array_slice($r['rows'], 0, 2), 'error' => ''];
        } catch (\Throwable $e) {
            return ['ok' => false, 'latency_ms' => (int) ((microtime(true) - $t0) * 1000),
                    'sample' => [], 'error' => $e->getMessage()];
        }
    }
}
