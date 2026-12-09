<?php
/**
 * 一次性引导：PG 结构 → SQLite 书写源 schema.sql
 * ────────────────────────────────────────────────────────────────────────
 * 用途：铸实（zhushi）本地 SQLite 只有 66 表，而 PG 有 164 表。按老路定的策略
 *       「SQLite 是书写源」，需先把缺失结构**一次性**落成 SQLite DDL，
 *       此后 schema.sql 即唯一源，不再回头依赖 PG。
 *
 * 只做引导，不做日常同步：日常方向永远是 SQLite → PG（schema_sync.php）。
 *
 * 用法：php shell/schema_from_pg.php --pg-user=zsadmin --pg-pass=*** --pg-db=zhushi --out=data/schema.sql
 */
declare(strict_types=1);

$root = str_replace('\\', '/', dirname(__DIR__));
$opts = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) { $opts[$m[1]] = $m[2] ?? true; }
}
$pgHost = $opts['pg-host'] ?? '10.2.64.50';
$pgPort = $opts['pg-port'] ?? '5432';
$pgDb   = $opts['pg-db'] ?? basename($root);
$pgUser = $opts['pg-user'] ?? getenv('PGUSER');
$pgPass = $opts['pg-pass'] ?? getenv('PGPASSWORD');
$outFile = $opts['out'] ?? ($root . '/data/schema.sql');

if (!$pgUser || !$pgPass) { fwrite(STDERR, "缺少 PG 凭据\n"); exit(2); }

$pg = new PDO("pgsql:host={$pgHost};port={$pgPort};dbname={$pgDb}", $pgUser, $pgPass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10]);

/** PG 类型 → SQLite 类型 */
function col_type(string $t, ?int $len): string
{
    $t = strtolower($t);
    if (str_contains($t, 'bigint') || str_contains($t, 'integer') || str_contains($t, 'smallint')) { return 'INTEGER'; }
    if (str_contains($t, 'double') || str_contains($t, 'numeric') || str_contains($t, 'real')) { return 'REAL'; }
    if (str_contains($t, 'boolean')) { return 'INTEGER'; }
    if (str_contains($t, 'bytea')) { return 'BLOB'; }
    if (str_contains($t, 'char') && $len) { return 'VARCHAR(' . $len . ')'; }
    return 'TEXT';
}

/** PG 默认值 → SQLite 默认值（无法表达则返回 null，宁可不写默认值） */
function col_default(string $d): ?string
{
    $d = trim($d);
    if ($d === '') { return null; }
    if (stripos($d, 'nextval(') !== false) { return 'AUTOINCREMENT'; }
    if (stripos($d, 'to_char') !== false || stripos($d, 'CURRENT_TIMESTAMP') !== false || stripos($d, 'now()') !== false) {
        return 'CURRENT_TIMESTAMP';
    }
    if (preg_match("/^'(.*)'::[a-z ]+$/is", $d, $m)) { return "'" . str_replace("'", "''", $m[1]) . "'"; }
    if (preg_match('/^\(?(-?\d+(?:\.\d+)?)\)?$/', $d, $m)) { return $m[1]; }
    if (preg_match('/^(true|false)$/i', $d, $m)) { return strtolower($m[1]) === 'true' ? '1' : '0'; }
    return null;
}

$tables = $pg->query("
    select table_name from information_schema.tables
    where table_schema='public' and table_type='BASE TABLE' order by 1
")->fetchAll(PDO::FETCH_COLUMN);

$sql = [];
$sql[] = "-- 铸实 · SQLite 书写源（唯一事实源，由 shell/schema_from_pg.php 一次性引导，date=" . date('Y-m-d') . "）";
$sql[] = "-- 规则：日常改动只改本文件，再由 shell/schema_sync.php 正向同步到 PG。禁止反向手改 PG。";
$sql[] = "";
$count = 0;

$stPk = $pg->prepare("
    select kcu.column_name
    from information_schema.table_constraints tc
    join information_schema.key_column_usage kcu on kcu.constraint_name = tc.constraint_name
    where tc.table_schema='public' and tc.table_name=? and tc.constraint_type='PRIMARY KEY'
    order by kcu.ordinal_position");
$stCol = $pg->prepare("
    select column_name, data_type, character_maximum_length, is_nullable, column_default
    from information_schema.columns where table_schema='public' and table_name=? order by ordinal_position");
$stIdx = $pg->prepare("select indexname, indexdef from pg_indexes where schemaname='public' and tablename=? order by 1");
$stCon = $pg->prepare("select constraint_name, constraint_type from information_schema.table_constraints where table_schema='public' and table_name=? and constraint_type in ('UNIQUE','PRIMARY KEY')");

foreach ($tables as $t) {
    $stPk->execute([$t]);  $pk  = $stPk->fetchAll(PDO::FETCH_COLUMN);
    $stCol->execute([$t]); $cols = $stCol->fetchAll(PDO::FETCH_ASSOC);
    if (!$cols) { continue; }

    $lines = [];
    foreach ($cols as $c) {
        $name = $c['column_name'];
        $type = col_type((string) $c['data_type'], $c['character_maximum_length'] !== null ? (int) $c['character_maximum_length'] : null);
        $def  = col_default((string) $c['column_default']);
        $notnull = ($c['is_nullable'] === 'NO');

        $isSinglePk = (count($pk) === 1 && $pk[0] === $name);
        $isAuto = ($def === 'AUTOINCREMENT');

        $part = '"' . str_replace('"', '""', $name) . '" ' . $type;
        if ($isSinglePk) {
            $part .= ' PRIMARY KEY' . ($isAuto ? ' AUTOINCREMENT' : '');
        } else {
            if ($def !== null && $def !== 'AUTOINCREMENT') { $part .= ' DEFAULT ' . $def; }
            if ($notnull) { $part .= ' NOT NULL'; }
        }
        $lines[] = '    ' . $part;
    }
    if (count($pk) > 1) {
        $lines[] = '    PRIMARY KEY (' . implode(', ', array_map(fn($x) => '"' . $x . '"', $pk)) . ')';
    }

    $sql[] = 'CREATE TABLE IF NOT EXISTS "' . $t . '" (';
    $sql[] = implode(",\n", $lines);
    $sql[] = ');';
    $sql[] = '';
    $count++;

    /* 索引：跳过 PK / UNIQUE 约束自带索引，避免重复；只导出普通索引 */
    $stCon->execute([$t]);
    $cons = [];
    foreach ($stCon->fetchAll(PDO::FETCH_ASSOC) as $c) { $cons[strtolower($c['constraint_name'])] = $c['constraint_type']; }

    $stIdx->execute([$t]);
    foreach ($stIdx->fetchAll(PDO::FETCH_ASSOC) as $ix) {
        $nm = $ix['indexname'];
        $def = $ix['indexdef'];
        if (isset($cons[strtolower($nm)])) { continue; }          // pkey / unique 约束
        if (stripos($def, 'CREATE UNIQUE INDEX') !== false) { continue; } // 唯一索引多由约束覆盖
        if (!preg_match('/\((.+)\)\s*$/', $def, $m)) { continue; }        // 表达式索引跳过
        $colsExpr = trim($m[1]);
        if (preg_match('/[()]/', $colsExpr)) { continue; }
        $sql[] = 'CREATE INDEX IF NOT EXISTS "' . $nm . '" ON "' . $t . '" (' . $colsExpr . ');';
    }
    $sql[] = '';
}

@mkdir(dirname($outFile), 0777, true);
file_put_contents($outFile, implode("\n", $sql) . "\n");
printf("已生成 %s：%d 张表，%d 行\n", $outFile, $count, count($sql));
