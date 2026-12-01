<?php
/**
 * 铸实 · FDL 式 SQL 脚本执行器
 * 依据：docs/FDL料品中文01实例-配置梳理与框架优化-20261122.md §4 G1/G5
 *
 * 边界：
 *  - 只接受 SELECT / INSERT / UPDATE / DELETE / WITH（WITH 必须带 DML/SELECT 主体）
 *  - 明确拒绝 DDL / 权限 / 扩展过程 / COPY / PRAGMA / ATTACH 等
 *  - 所有 ${参数} 走 ParamResolver::resolveSql 的 PDO 占位符，不做字符串拼接
 *  - 写语句要求数据连接显式 allow_write=true（配置在 data_source.config_json 非敏感项）
 *  - 凭据只从 conf/secrets.ini 读取，不回显、不落库
 */

namespace App\Etl;

final class SqlScriptExecutor
{
    private const MAX_STATEMENTS = 20;
    private const FORBIDDEN = '/\b(create|alter|drop|truncate|grant|revoke|attach|detach|pragma|copy|vacuum|reindex|pg_sleep|dblink|pg_read_file|pg_ls_dir)\b/i';

    /** 去掉 SQL 注释（保留字符串内容） */
    private static function stripComments(string $sql): string
    {
        $out = '';
        $n = strlen($sql);
        $quote = '';
        for ($i = 0; $i < $n; $i++) {
            $c = $sql[$i];
            $next = $i + 1 < $n ? $sql[$i + 1] : '';
            if ($quote === "'" && $c === "'" && $next === "'") { $out .= "''"; $i++; continue; }
            if ($quote === '"' && $c === '"' && $next === '"') { $out .= '""'; $i++; continue; }
            if ($quote !== '') {
                if ($c === $quote) { $quote = ''; }
                $out .= $c;
                continue;
            }
            if ($c === "'" || $c === '"') { $quote = $c; $out .= $c; continue; }
            if ($c === '-' && $next === '-') {
                while ($i < $n && $sql[$i] !== "\n" && $sql[$i] !== "\r") { $i++; }
                $out .= ' ';
                continue;
            }
            if ($c === '/' && $next === '*') {
                $i += 2;
                while ($i + 1 < $n && !($sql[$i] === '*' && $sql[$i + 1] === '/')) { $i++; }
                $i++;
                $out .= ' ';
                continue;
            }
            $out .= $c;
        }
        return $out;
    }

    /** 按分号切分（忽略引号内分号），返回去注释后的语句数组 */
    public static function statements(string $sql): array
    {
        $sql = self::stripComments($sql);
        $parts = [];
        $buf = '';
        $n = strlen($sql);
        $quote = '';
        for ($i = 0; $i < $n; $i++) {
            $c = $sql[$i];
            $next = $i + 1 < $n ? $sql[$i + 1] : '';
            if ($quote === "'" && $c === "'" && $next === "'") { $buf .= "''"; $i++; continue; }
            if ($quote === '"' && $c === '"' && $next === '"') { $buf .= '""'; $i++; continue; }
            if ($quote !== '') {
                if ($c === $quote) { $quote = ''; }
                $buf .= $c;
                continue;
            }
            if ($c === "'" || $c === '"') { $quote = $c; $buf .= $c; continue; }
            if ($c === ';') {
                if (trim($buf) !== '') { $parts[] = trim($buf); }
                $buf = '';
                continue;
            }
            $buf .= $c;
        }
        if (trim($buf) !== '') { $parts[] = trim($buf); }
        if (!$parts) { throw new \RuntimeException('SQL 脚本为空'); }
        if (count($parts) > self::MAX_STATEMENTS) {
            throw new \RuntimeException('SQL 语句数超出上限 ' . self::MAX_STATEMENTS);
        }
        foreach ($parts as $i => $st) {
            // 去掉字符串字面量后再做关键字黑名单，避免误伤字符串内容
            $bare = preg_replace("/'(?:''|[^'])*'|\"(?:\"\"|[^\"])*\"/", "''", $st) ?? $st;
            if (preg_match(self::FORBIDDEN, $bare)) {
                throw new \RuntimeException('SQL 脚本含禁用语句（第 ' . ($i + 1) . ' 条）');
            }
            if (!preg_match('/^\s*(select|insert|update|delete|with)\b/i', $bare)) {
                throw new \RuntimeException('SQL 脚本仅允许 SELECT/INSERT/UPDATE/DELETE/WITH（第 ' . ($i + 1) . ' 条）');
            }
            if (stripos(ltrim($bare), 'with') === 0
                && !preg_match('/\b(select|insert|update|delete)\b/i', substr($bare, 4))) {
                throw new \RuntimeException('WITH 语句缺少主体（第 ' . ($i + 1) . ' 条）');
            }
            if (preg_match('/^\s*(update|delete)\b/i', $bare) && !preg_match('/\bwhere\b/i', $bare)) {
                throw new \RuntimeException('UPDATE/DELETE 必须带 WHERE（第 ' . ($i + 1) . ' 条，拒绝全表写）');
            }
        }
        return $parts;
    }

    /** secrets.ini 在 WNMP 根目录（app/Etl 的上一级×4）；旧版 dirname(__DIR__,3) 指到 www，属路径缺陷 */
    private static function secrets(): array
    {
        static $ini = null;
        if ($ini === null) {
            $f = dirname(__DIR__, 4) . '/conf/secrets.ini';
            $ini = is_file($f) ? (parse_ini_file($f, true, INI_SCANNER_RAW) ?: []) : [];
        }
        return $ini;
    }

    /** 配置直传优先；否则按 config_ref/方言段名从 secrets 取引用键，口令绝不从明文配置读取 */
    private static function pick(array $config, string $field, array $keys, string $section, string $dialect): string
    {
        $v = $config[$field] ?? '';
        if (is_scalar($v) && (string) $v !== '') { return (string) $v; }
        $ini = self::secrets();
        foreach ($keys as $k) {
            foreach ([$section, $dialect] as $sec) {
                $x = $ini[$sec][$k] ?? '';
                if (is_string($x) && $x !== '') { return $x; }
            }
        }
        return '';
    }

    /** 依据 data_source 行建立 PDO；支持 sqlite / pgsql / mysql / mssql，其余不假实现 */
    public static function pdoFor(array $ds): \PDO
    {
        $driver = strtolower((string) ($ds['driver'] ?? ''));
        $config = json_decode((string) ($ds['config_json'] ?? '{}'), true) ?: [];
        if (!is_array($config)) { $config = []; }
        if ($driver === 'sqlite') {
            $path = (string) ($config['path'] ?? '');
            if ($path === '' || !is_file($path)) { throw new \RuntimeException('SQL 脚本：SQLite 文件不存在'); }
            return new \PDO('sqlite:' . str_replace('\\', '/', $path), null, null,
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        }
        if (!in_array($driver, ['pgsql', 'mysql', 'mssql'], true)) {
            throw new \RuntimeException('SQL 脚本仅支持 sqlite/pgsql/mysql/mssql 数据连接，当前类型: ' . ($driver ?: '未知'));
        }
        $section = (string) ($ds['config_ref'] ?? '') ?: $driver;
        $up = strtoupper($driver);
        $host = self::pick($config, 'host', ['ZS_' . $up . '_HOST'], $section, $driver);
        $db = self::pick($config, 'database', ['ZS_' . $up . '_DB', 'ZS_' . $up . '_DATABASE'], $section, $driver);
        if ($db === '' && !empty($config['dbName'])) { $db = (string) $config['dbName']; }
        if ($host === '' || $db === '') {
            throw new \RuntimeException('SQL 脚本：数据源缺少 host/database（或 secrets 对应段未配置）');
        }
        $defaultPort = $driver === 'pgsql' ? 5432 : ($driver === 'mysql' ? 3306 : 1433);
        $port = (int) self::pick($config, 'port', ['ZS_' . $up . '_PORT'], $section, $driver);
        if ($port <= 0) { $port = $defaultPort; }
        $userKey = (string) ($config['user_key'] ?? ('ZS_' . $up . '_USER'));
        $passKey = (string) ($config['pass_key'] ?? ('ZS_' . $up . '_PASS'));
        $userKeys = $driver === 'pgsql' ? [$userKey, 'ZS_PG_USER'] : [$userKey];
        $passKeys = $driver === 'pgsql' ? [$passKey, 'ZS_PG_PASS'] : [$passKey];
        $user = self::pick($config, '__none__', $userKeys, $section, $driver);
        $pass = self::pick($config, '__none__', $passKeys, $section, $driver);
        $opts = [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 10];
        if ($driver === 'pgsql') {
            $pdo = new \PDO("pgsql:host=$host;port=$port;dbname=$db", $user, $pass, $opts);
            $pdo->exec("SET client_encoding = 'UTF8'");
            return $pdo;
        }
        if ($driver === 'mysql') {
            return new \PDO("mysql:host=$host;port=$port;dbname=$db;charset=utf8mb4", $user, $pass, $opts);
        }
        $have = \PDO::getAvailableDrivers();
        $dsns = [];
        if (in_array('sqlsrv', $have, true)) {
            $dsns[] = "sqlsrv:Server=$host,$port;Database=$db;Encrypt=false;TrustServerCertificate=true";
        }
        if (in_array('odbc', $have, true)) {
            $dsns[] = "odbc:Driver={SQL Server};Server=$host,$port;Database=$db;";
        }
        $last = null;
        foreach ($dsns as $dsn) {
            try { return new \PDO($dsn, $user, $pass, $opts); }
            catch (\Throwable $e) { $last = $e; }
        }
        throw new \RuntimeException('SQL Server 连接失败: ' . ($last ? $last->getMessage() : '缺少 pdo_sqlsrv/pdo_odbc 扩展'));
    }

    /** 只读试运行：仅 SELECT/WITH，参数走占位符绑定，最多取 limit 行，不写库 */
    public static function preview(array $ds, string $code, string $sql, array $ctx, int $limit = 50): array
    {
        $statements = self::statements($sql);
        foreach ($statements as $i => $st) {
            if (!preg_match('/^\s*(select|with)\b/i', $st)) {
                throw new \RuntimeException('预览只允许 SELECT/WITH（第 ' . ($i + 1) . ' 条）；写语句请用任务运行');
            }
        }
        $db = self::pdoFor($ds);
        $rows = [];
        $columns = [];
        foreach ($statements as $st) {
            $bind = [];
            $resolved = ParamResolver::resolveSql($st, $ctx, $bind);
            $s = $db->prepare($resolved);
            $s->execute($bind);
            while (($r = $s->fetch(\PDO::FETCH_ASSOC)) !== false) {
                if (count($rows) >= $limit) { break 2; }
                if (!$columns) { $columns = array_keys($r); }
                $rows[] = $r;
            }
        }
        return ['connection' => $code, 'columns' => $columns, 'rows' => $rows,
                'rowCount' => count($rows), 'truncated' => count($rows) >= $limit,
                'limit' => $limit, 'dry_run' => true];
    }

    /** 写语句需要显式授权：config_json.allow_write=true 或 secrets [sql_script] allowed_connections */
    public static function allowWrite(array $ds, string $code): bool
    {
        $config = json_decode((string) ($ds['config_json'] ?? '{}'), true) ?: [];
        if (is_array($config) && !empty($config['allow_write'])) { return true; }
        $secretFile = dirname(__DIR__, 4) . '/conf/secrets.ini';
        $ini = is_file($secretFile) ? (parse_ini_file($secretFile, true, INI_SCANNER_RAW) ?: []) : [];
        $allowed = array_filter(array_map('trim', explode(',', (string) ($ini['sql_script']['allowed_connections'] ?? ''))));
        return in_array($code, $allowed, true);
    }

    /** 在已有 PDO 上执行白名单 SQL（供 load 前置/后置 SQL 复用） */
    public static function executeOn(\PDO $db, string $sql, array $ctx, bool $dry = false, bool $checkWrite = false, array $ds = [], string $code = ''): array
    {
        $statements = self::statements($sql);
        if ($checkWrite) {
            foreach ($statements as $st) {
                if (preg_match('/^\s*(insert|update|delete)\b/i', $st) && !self::allowWrite($ds, $code)) {
                    throw new \RuntimeException('SQL 脚本写操作未授权：请在数据连接配置中启用 allow_write');
                }
            }
        }
        if ($dry) {
            return ['statements' => count($statements), 'would_execute' => count($statements), 'dry_run' => true];
        }
        $affected = 0;
        foreach ($statements as $i => $st) {
            $bind = [];
            $resolved = ParamResolver::resolveSql($st, $ctx, $bind);
            $s = $db->prepare($resolved);
            $s->execute($bind);
            $affected += max(0, $s->rowCount());
        }
        return ['statements' => count($statements), 'affected' => $affected];
    }

    /** 在指定数据连接上执行脚本（事务包裹） */
    public static function run(array $ds, string $code, string $sql, array $ctx, bool $dry = false): array
    {
        $statements = self::statements($sql);
        $needWrite = false;
        foreach ($statements as $st) {
            if (preg_match('/^\s*(insert|update|delete)\b/i', $st)) { $needWrite = true; break; }
        }
        if ($needWrite && !self::allowWrite($ds, $code)) {
            throw new \RuntimeException('SQL 脚本写操作未授权：请在数据连接配置中启用 allow_write');
        }
        if ($dry) {
            return ['connection' => $code, 'statements' => count($statements),
                    'would_execute' => count($statements), 'dry_run' => true];
        }
        $db = self::pdoFor($ds);
        $db->beginTransaction();
        try {
            $r = self::executeOn($db, $sql, $ctx, false, false);
            $db->commit();
            return ['connection' => $code, 'statements' => $r['statements'], 'affected' => $r['affected']];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) { $db->rollBack(); }
            throw new \RuntimeException('SQL 脚本执行失败: ' . $e->getMessage());
        }
    }
}
