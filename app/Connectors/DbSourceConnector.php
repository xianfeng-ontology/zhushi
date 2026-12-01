<?php
/**
 * 铸实 · 通用数据库源连接器（pgsql / sqlite / mysql / mssql 共用一个实现）
 * 依据：docs/数据源类型注册与连接测试-开发文档-20261122.md §2/§5
 *
 * 安全：只读 SELECT/WITH；参数化 WHERE；凭据只从 secrets.ini 引用；
 *       SQLite mode=ro；绝密表黑名单；扩展缺失时明确失败，绝不假成功。
 */
namespace App\Connectors;

class DbSourceConnector implements ConnectorInterface
{
    use ConnectorTrait;

    private const FORBIDDEN = ['ims_001', 'plm', 'xianfeng', 'zhiwei', 'ceyuan'];

    private string $dialect;
    private array $describeRules = [];

    public function __construct(string $dialect)
    {
        $this->dialect = $dialect;
        $this->describeRules = DataSourceTypes::rules($dialect);
    }

    public function name(): string { return $this->dialect; }

    public function describe(): array
    {
        return ['name' => $this->name(), 'params' => $this->describeRules,
                'capability' => DataSourceTypes::capability($this->dialect)];
    }

    private static function ini(): array
    {
        static $ini = null;
        if ($ini === null) {
            $f = dirname(__DIR__, 4) . '/conf/secrets.ini';
            $ini = is_file($f) ? (parse_ini_file($f, true, INI_SCANNER_RAW) ?: []) : [];
        }
        return $ini;
    }

    /** 配置直传优先；否则按 config_ref 段名找键；不回显口令值 */
    private function resolve(array $config, string $field, array $keyCandidates): string
    {
        $v = $config[$field] ?? '';
        if (is_scalar($v) && (string) $v !== '') { return (string) $v; }
        $section = (string) ($config['config_ref'] ?? $this->dialect);
        $ini = self::ini();
        foreach ($keyCandidates as $k) {
            foreach ([$section, $this->dialect] as $sec) {
                $x = $ini[$sec][$k] ?? '';
                if (is_string($x) && $x !== '') { return $x; }
            }
        }
        return '';
    }

    private function up(): string { return strtoupper($this->dialect); }

    private function host(array $c): string
    {
        return $this->resolve($c, 'host', ['ZS_' . $this->up() . '_HOST', 'ZS_PG_HOST']);
    }

    private function port(array $c, int $default): int
    {
        $v = $this->resolve($c, 'port', ['ZS_' . $this->up() . '_PORT', 'ZS_PG_PORT']);
        return $v === '' ? $default : (int) $v;
    }

    private function database(array $c): string
    {
        return $this->resolve($c, 'database', ['ZS_' . $this->up() . '_DB',
            'ZS_' . $this->up() . '_DATABASE', 'ZS_PG_DB']);
    }

    private function user(array $c): string
    {
        $key = (string) ($c['user_key'] ?? '');
        if ($key === '') { $key = 'ZS_' . $this->up() . '_USER'; }
        return $this->resolve($c, '__none__', [$key, 'ZS_PG_USER']);
    }

    private function pass(array $c): string
    {
        $key = (string) ($c['pass_key'] ?? '');
        if ($key === '') { $key = 'ZS_' . $this->up() . '_PASS'; }
        return $this->resolve($c, '__none__', [$key, 'ZS_PG_PASS']);
    }

    /** 只读 SQL 构造（禁写关键字 + 参数化 + 黑名单） */
    private function buildSelect(array $config, array $state, int $limit): array
    {
        $sql = trim((string) ($config['sql'] ?? ''));
        $table = trim((string) ($config['table'] ?? ''));
        if ($sql === '' && $table === '') { throw new \RuntimeException($this->dialect . ' 需 table 或 sql'); }
        if ($sql !== '') {
            if (!preg_match('/^\s*(SELECT|WITH)\b/i', $sql)
                || preg_match('/\b(INSERT|UPDATE|DELETE|DROP|ALTER|TRUNCATE|CREATE|GRANT|REVOKE)\b/i', $sql)) {
                throw new \RuntimeException('仅允许只读 SELECT/WITH');
            }
            foreach (self::FORBIDDEN as $f) {
                if (stripos($sql, $f) !== false) { throw new \RuntimeException('查询含被隔离的表名: ' . $f); }
            }
            $exec = $sql;
            $params = is_array($config['params'] ?? null) ? $config['params'] : [];
        } else {
            $parts = explode('.', $table);
            $name = strtolower(end($parts));
            foreach (self::FORBIDDEN as $f) {
                if ($name === $f || str_starts_with($name, $f . '_')) {
                    throw new \RuntimeException('源表被隔离策略拒绝: ' . $table);
                }
            }
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', $table)) { throw new \RuntimeException('非法表名: ' . $table); }
            $cols = is_array($config['columns'] ?? null) ? $config['columns'] : [];
            foreach ($cols as $col) {
                if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $col)) { throw new \RuntimeException('非法列名: ' . $col); }
            }
            $colSql = $cols ? implode(',', $cols) : '*';
            $exec = "SELECT $colSql FROM $table";
            $where = trim((string) ($config['where'] ?? ''));
            $params = [];
            if ($where !== '') { $exec .= " WHERE $where"; $params = is_array($config['where_params'] ?? null) ? $config['where_params'] : []; }
            $sinceCol = (string) ($config['since_column'] ?? '');
            $since = $state['last_change'] ?? '';
            if ($sinceCol !== '' && $since !== '' && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $sinceCol)) {
                $exec .= ($where !== '' ? ' AND ' : ' WHERE ') . "$sinceCol >= ?";
                $params[] = $since;
            }
        }
        $limit = min(100000, max(1, $limit));
        if ($this->dialect === 'mssql') {
            $exec = $sql !== '' ? "SELECT TOP $limit * FROM ($exec) AS _zs" : preg_replace('/^SELECT\b/i', "SELECT TOP $limit", $exec, 1);
        } else {
            $exec .= " LIMIT $limit";
        }
        return [(string) $exec, array_values($params)];
    }

    private function sqlitePath(array $config): string
    {
        $path = trim((string) (($config['path'] ?? '') ?: ($config['base_url'] ?? '')));
        if ($path === '' || !is_file($path)) { throw new \RuntimeException('SQLite 文件不存在: ' . $path); }
        $base = strtolower(basename($path));
        foreach (self::FORBIDDEN as $f) {
            if ($base === $f . '.db' || $base === $f . '.sqlite' || str_starts_with($base, $f . '_')) {
                throw new \RuntimeException('SQLite 文件被隔离策略拒绝: ' . $base);
            }
        }
        return $path;
    }

    /** @return array{rows:array,next_state:array,meta:array} */
    public function fetch(array $config, array $state): array
    {
        $cap = DataSourceTypes::capability($this->dialect);
        if (empty($cap['available'])) { throw new \RuntimeException('连接器不可用: ' . $cap['reason']); }
        $limit = (int) ($config['limit'] ?? 10000);
        [$exec, $params] = $this->buildSelect($config, $state, $limit);

        $pdo = $this->pdo($config);
        try { $pdo->exec('SET TRANSACTION READ ONLY'); } catch (\Throwable $ignore) { /* 方言不支持时忽略 */ }
        try {
            $s = $pdo->prepare($exec);
            // F1-1：命名占位符（参数赋值的 ${} → :pN）必须保留关联键；纯位置参数才转数字数组
            $execParams = ($params && array_keys($params) === range(0, count($params) - 1)) ? array_values($params) : $params;
            $s->execute($execParams);
            $rows = $s->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            throw new \RuntimeException($this->dialect . ' 查询失败: ' . $e->getMessage());
        }

        $sinceCol = (string) ($config['since_column'] ?? '');
        $maxSince = '';
        foreach ($rows as $r) {
            $v = $r[$sinceCol] ?? '';
            if (is_string($v) && $v > $maxSince) { $maxSince = $v; }
        }
        return [
            'rows' => $rows,
            'next_state' => ['last_change' => $maxSince !== '' ? $maxSince : ($state['last_change'] ?? '')],
            'meta' => ['connector' => $this->dialect, 'count' => count($rows),
                       'source' => (string) ($config['table'] ?? 'sql')],
        ];
    }

    private function pdo(array $config): \PDO
    {
        if ($this->dialect === 'sqlite') {
            $path = str_replace('\\', '/', $this->sqlitePath($config));
            $dsn = 'sqlite:file:' . $path . '?mode=ro';
            try {
                return new \PDO($dsn, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            } catch (\Throwable $e) {
                throw new \RuntimeException('SQLite 只读打开失败（需 mode=ro）: ' . $e->getMessage());
            }
        }
        $host = $this->host($config);
        $db = $this->database($config);
        if ($host === '' || $db === '') {
            throw new \RuntimeException($this->dialect . ' 缺少 host/database（或在 secrets 对应段未配置）');
        }
        $defaultPort = match ($this->dialect) { 'pgsql' => 5432, 'mysql' => 3306, default => 1433 };
        $port = $this->port($config, $defaultPort);
        if ($this->dialect === 'pgsql') {
            $dsn = "pgsql:host=$host;port=$port;dbname=$db";
        } elseif ($this->dialect === 'mysql') {
            $dsn = "mysql:host=$host;port=$port;dbname=$db;charset=utf8mb4";
        } elseif ($this->dialect === 'mssql') {
            $have = \PDO::getAvailableDrivers();
            $dsns = [];
            // 优先微软 sqlsrv（需 ODBC Driver 17/18）；失败时回退系统自带旧版 SQL Server ODBC 驱动。
            if (in_array('sqlsrv', $have, true)) {
                $dsns[] = "sqlsrv:Server=$host,$port;Database=$db;Encrypt=false;TrustServerCertificate=true";
            }
            if (in_array('odbc', $have, true)) {
                $dsns[] = "odbc:Driver={SQL Server};Server=$host,$port;Database=$db;";
            }
            if (!$dsns) {
                throw new \RuntimeException('SQL Server 连接器不可用：缺少 pdo_sqlsrv/pdo_odbc 扩展（配置已保存，扩展启用后即可测试）');
            }
            $last = null;
            foreach ($dsns as $dsn) {
                try {
                    return new \PDO($dsn, $this->user($config), $this->pass($config), [
                        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                        \PDO::ATTR_TIMEOUT => 10,
                    ]);
                } catch (\Throwable $e) { $last = $e; }
            }
            throw new \RuntimeException('SQL Server 连接失败: ' . ($last ? $last->getMessage() : '未知错误'));
        } else {
            throw new \RuntimeException('不支持的 PDO 方言: ' . $this->dialect);
        }
        return new \PDO($dsn, $this->user($config), $this->pass($config),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }

    public function test(array $config): array
    {
        $t0 = microtime(true);
        try {
            $cfg = $config;
            $cfg['limit'] = 1;
            $r = $this->fetch($cfg, []);
            return ['ok' => true, 'latency_ms' => (int) ((microtime(true) - $t0) * 1000),
                    'sample' => array_slice($r['rows'], 0, 2), 'row_count' => count($r['rows']), 'error' => ''];
        } catch (\Throwable $e) {
            return ['ok' => false, 'latency_ms' => (int) ((microtime(true) - $t0) * 1000),
                    'sample' => [], 'row_count' => 0, 'error' => $e->getMessage()];
        }
    }
}
