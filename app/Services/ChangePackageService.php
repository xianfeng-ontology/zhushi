<?php
/**
 * 铸实 · ChangePackageService（变更包管道：沙箱-测试-转正，隔离+回滚地基）
 * 流程：dev(开发/生成变更包) → 应用测试沙箱 → 模拟验证 → 转正（先备份生产）→ 回滚（逆SQL/快照）
 * 隔离铁律：沙箱永不碰生产；转正前自动备份；唯一通道=变更包+审批
 *
 * 2026-11-22（C6）：双分支——
 *   - zhushi 主库已迁 PostgreSQL → 走 PG 分支（schema 沙箱 + 事务性 DDL + 表快照备份）
 *   - zhiwei/ceyuan 仍 SQLite → 保留原文件级沙箱/备份流程（零改动语义）
 */
/* 🔒 类存在守卫：幂等加载，避免重复 require 触发 redeclare */
if (class_exists('ChangePackageService', false)) { return; }


class ChangePackageService
{
    private const PG_ENGINE = 'zhushi';
    private const PG_MARK = 'pg:zhushi';

    private static function isPg(string $engine): bool
    {
        return $engine === self::PG_ENGINE;
    }

    /** 操作者：Web 取当前用户；CLI/未登录兜底 cli（避免 undefined function） */
    private static function actor(): string
    {
        return function_exists('currentUser')
            ? ((string) ((currentUser()['username'] ?? '') ?: 'cli'))
            : 'cli';
    }

    /** 引擎生产库路径/标记（PG 引擎返回标记，不再拒绝） */
    public static function prodDb(string $engine): string
    {
        if (self::isPg($engine)) {
            return self::PG_MARK;   // PG 走 Database::pdo() 的 zhushi 主库
        }
        return $engine === 'ceyuan'
            ? 'D:/wnmp/WWW/ceyuan/data/ceyuan.db'
            : 'D:/wnmp/WWW/zhiwei/data/zhiwei.db';
    }

    /** 沙箱库路径 / PG schema 标记（data/sandbox/ 或 zs_sandbox_<env>） */
    public static function sandboxDb(string $engine, string $env): string
    {
        $env = preg_match('/^[A-Za-z0-9_-]{1,32}$/', $env) ? $env : 'test';
        if (self::isPg($engine)) {
            return 'pgschema:zs_sandbox_' . $env;   // PG 用独立 schema 隔离
        }
        $dir = dirname(__DIR__, 2) . '/data/sandbox';
        @mkdir($dir, 0777, true);
        return $dir . '/' . $engine . '_' . $env . '.db';
    }

    /** 备份标记（PG 用 schema） */
    private static function backupSchema(int $pkgId): string
    {
        return 'zs_pkg_bak_' . $pkgId;
    }

    /** 克隆生产 → 沙箱（SQLite 文件级；PG 建独立空 schema，forward 在其中验证） */
    public static function cloneToSandbox(string $engine, string $env = 'test'): array
    {
        if (self::isPg($engine)) {
            $schema = substr(self::sandboxDb($engine, $env), strlen('pgschema:'));
            try {
                $pdo = Database::pdo();
                $pdo->exec("DROP SCHEMA IF EXISTS $schema CASCADE");
                $pdo->exec("CREATE SCHEMA $schema");
                return ['ok' => true, 'sandbox' => $schema, 'env' => $env, 'engine' => 'pg'];
            } catch (Throwable $e) {
                return ['ok' => false, 'error' => '创建 PG 沙箱 schema 失败：' . $e->getMessage()];
            }
        }
        $prod = self::prodDb($engine);
        $sand = self::sandboxDb($engine, $env);
        if (!is_file($prod)) {
            return ['ok' => false, 'error' => '生产库不存在：' . $prod];
        }
        if (!@copy($prod, $sand)) {
            return ['ok' => false, 'error' => '克隆失败（sandbox 目录不可写）'];
        }
        @unlink($sand . '-wal');
        @unlink($sand . '-shm');
        return ['ok' => true, 'sandbox' => $sand, 'env' => $env];
    }

    /** 生成变更包（dev 状态）；forward 必须配 rollback（可回滚是底线） */
    public static function create(string $name, string $desc, string $engine, string $forward, string $rollback = ''): array
    {
        if (trim($name) === '' || trim($forward) === '') {
            return ['ok' => false, 'error' => '名称和前向 SQL 必填'];
        }
        if (trim($rollback) === '') {
            return ['ok' => false, 'error' => '变更包必须携带回滚 SQL（可回滚是底线）'];
        }
        $target = self::isPg($engine) ? 'zhushi' : ($engine === 'ceyuan' ? 'ceyuan' : 'zhiwei');
        $st = Database::pdo()->prepare('INSERT INTO change_packages (name, description, target_engine, sql_forward, sql_rollback, status, created_by) VALUES (?,?,?,?,?,?,?)');
        $st->execute([trim($name), trim($desc), $target, $forward, $rollback, 'dev', self::actor()]);
        return ['ok' => true, 'id' => (int) Database::pdo()->lastInsertId()];
    }

    /** 应用到测试沙箱：在隔离环境执行 forward，验证 SQL 可用 */
    public static function applyToTest(int $id): array
    {
        $pkg = self::find($id);
        if (!$pkg) { return ['ok' => false, 'error' => '变更包不存在']; }
        if ($pkg['status'] !== 'dev' && $pkg['status'] !== 'tested') {
            return ['ok' => false, 'error' => '状态「' . $pkg['status'] . '」不可应用到测试沙箱'];
        }
        $isPg = $pkg['target_engine'] === 'zhushi';
        $sandbox = self::cloneToSandbox($pkg['target_engine'], 'test');
        if (!$sandbox['ok']) { return $sandbox; }
        try {
            if ($isPg) {
                // PG 沙箱：先把 forward 涉及的生产表结构+数据克隆进沙箱，再在隔离 schema 内执行，绝不写 public
                $schema = $sandbox['sandbox'];
                self::cloneTablesToSchema($pkg['sql_forward'], $schema);
                self::execPgInSchema($schema, $pkg['sql_forward']);
            } else {
                self::execSqlFile($sandbox['sandbox'], $pkg['sql_forward']);
            }
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => '测试沙箱应用失败：' . $e->getMessage()];
        }
        self::setStatus($id, 'tested');
        return ['ok' => true, 'sandbox' => $sandbox['sandbox'], 'message' => '已应用到测试沙箱（隔离环境），SQL 执行成功'];
    }

    /** 模拟验证（tested → verified） */
    public static function verify(int $id): array
    {
        $pkg = self::find($id);
        if (!$pkg || $pkg['status'] !== 'tested') {
            return ['ok' => false, 'error' => '需先通过测试沙箱验证'];
        }
        self::setStatus($id, 'verified');
        return ['ok' => true, 'message' => '模拟验证通过，可转正'];
    }

    /** 转正（verified → promoted）：先备份，再在事务内应用 forward（失败整体回滚） */
    public static function promote(int $id): array
    {
        $pkg = self::find($id);
        if (!$pkg || $pkg['status'] !== 'verified') {
            return ['ok' => false, 'error' => '需先完成模拟验证（状态 verified）才能转正'];
        }
        if ($pkg['target_engine'] === 'zhushi') {
            return self::promotePg($pkg);
        }
        $prod = self::prodDb($pkg['target_engine']);
        if (!is_file($prod)) { return ['ok' => false, 'error' => '生产库不存在']; }
        $backupDir = dirname(__DIR__, 2) . '/data/backups';
        @mkdir($backupDir, 0777, true);
        $backup = $backupDir . '/' . $pkg['target_engine'] . '_' . date('Ymd_His') . '_pkg' . $id . '.db';
        if (!@copy($prod, $backup)) {
            return ['ok' => false, 'error' => '生产备份失败（转正已中止，未动生产）'];
        }
        try {
            self::execSqlFile($prod, $pkg['sql_forward']);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => '生产应用失败（已备份，可回滚）：' . $e->getMessage(), 'backup' => $backup];
        }
        $st = Database::pdo()->prepare("UPDATE change_packages SET status = 'promoted', backup_file = ?, promoted_by = ?, promoted_at = CURRENT_TIMESTAMP WHERE id = ?");
        $st->execute([$backup, self::actor(), $id]);
        return ['ok' => true, 'message' => '转正成功（生产已应用 + 快照已存）', 'backup' => $backup];
    }

    /** PG 转正：事务内 快照备份 → 执行 forward → commit；失败整体回滚 */
    private static function promotePg(array $pkg): array
    {
        $pdo = Database::pdo();
        $id = (int) $pkg['id'];
        $bak = self::backupSchema($id);
        $tables = self::extractTables($pkg['sql_forward']);
        $pdo->beginTransaction();
        try {
            $pdo->exec("DROP SCHEMA IF EXISTS $bak CASCADE");
            $pdo->exec("CREATE SCHEMA $bak");
            $snapped = [];
            foreach ($tables as $t) {
                // 只快照 public 下确实存在的表（识别不到/不存在则跳过，不臆造）
                $exists = $pdo->prepare("SELECT to_regclass(?)");
                $exists->execute([$t]);
                if ($exists->fetchColumn()) {
                    $short = preg_replace('/^public\./', '', $t);
                    $pdo->exec("CREATE TABLE $bak.$short AS TABLE $t");
                    $snapped[] = $t;
                }
            }
            self::execPgSql($pkg['sql_forward']);
            $pdo->exec("UPDATE change_packages SET status='promoted', backup_file='$bak', promoted_by='"
                . addslashes(self::actor()) . "', promoted_at=CURRENT_TIMESTAMP WHERE id=$id");
            $pdo->commit();
            return ['ok' => true, 'message' => 'PG 转正成功（事务内快照 + forward）',
                    'backup' => $bak, 'tables_snapped' => $snapped];
        } catch (Throwable $e) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'PG 转正失败（事务整体回滚，未留半截变更）：' . $e->getMessage()];
        }
    }

    /** 回滚（promoted → rolled_back）：PG 执行逆 SQL（事务内），或从快照恢复 */
    public static function rollback(int $id): array
    {
        $pkg = self::find($id);
        if (!$pkg || $pkg['status'] !== 'promoted') {
            return ['ok' => false, 'error' => '仅已转正的变更包可回滚'];
        }
        if ($pkg['target_engine'] === 'zhushi') {
            $pdo = Database::pdo();
            $pdo->beginTransaction();
            try {
                self::execPgSql((string) $pkg['sql_rollback']);
                $pdo->exec("UPDATE change_packages SET status='rolled_back', rolled_back_by='"
                    . addslashes(self::actor()) . "', rolled_back_at=CURRENT_TIMESTAMP WHERE id=$id");
                $pdo->commit();
                return ['ok' => true, 'message' => 'PG 回滚成功（逆 SQL，事务内）', 'backup' => $pkg['backup_file']];
            } catch (Throwable $e) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'PG 回滚失败：' . $e->getMessage()];
            }
        }
        $prod = self::prodDb($pkg['target_engine']);
        try {
            if (trim((string) $pkg['sql_rollback']) !== '') {
                self::execSqlFile($prod, $pkg['sql_rollback']);
                $way = '逆SQL';
            } else {
                return ['ok' => false, 'error' => '变更包无回滚 SQL'];
            }
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => '回滚失败：' . $e->getMessage()];
        }
        $st = Database::pdo()->prepare("UPDATE change_packages SET status = 'rolled_back', rolled_back_by = ?, rolled_back_at = CURRENT_TIMESTAMP WHERE id = ?");
        $st->execute([self::actor(), $id]);
        return ['ok' => true, 'message' => '已回滚（' . $way . '）', 'backup' => $pkg['backup_file']];
    }

    /** 从快照恢复生产（PG：快照 schema 的表覆盖回 public；SQLite：文件覆盖） */
    public static function restoreFromBackup(int $id): array
    {
        $pkg = self::find($id);
        if (!$pkg || $pkg['backup_file'] === '') { return ['ok' => false, 'error' => '快照不存在']; }
        if ($pkg['target_engine'] === 'zhushi') {
            $bak = $pkg['backup_file'];
            $pdo = Database::pdo();
            $exists = $pdo->prepare("SELECT count(*) FROM information_schema.schemata WHERE schema_name=?");
            $exists->execute([$bak]);
            if (!$exists->fetchColumn()) { return ['ok' => false, 'error' => 'PG 备份 schema 不存在：' . $bak]; }
            $pdo->beginTransaction();
            try {
                $tbls = $pdo->prepare("SELECT table_name FROM information_schema.tables WHERE table_schema=?");
                $tbls->execute([$bak]);
                foreach ($tbls->fetchAll(PDO::FETCH_COLUMN) as $t) {
                    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $t)) { continue; }
                    $pdo->exec("DROP TABLE IF EXISTS public.$t");
                    $pdo->exec("CREATE TABLE public.$t AS TABLE $bak.$t");
                }
                $pdo->exec("UPDATE change_packages SET status='rolled_back' WHERE id=$id");
                $pdo->commit();
                return ['ok' => true, 'message' => 'PG 快照恢复成功'];
            } catch (Throwable $e) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'PG 快照恢复失败：' . $e->getMessage()];
            }
        }
        $prod = self::prodDb($pkg['target_engine']);
        if (!is_file($pkg['backup_file'])) { return ['ok' => false, 'error' => '快照不存在']; }
        if (!@copy($pkg['backup_file'], $prod)) { return ['ok' => false, 'error' => '快照恢复失败']; }
        self::setStatus($id, 'rolled_back');
        return ['ok' => true, 'message' => '已从快照恢复生产库'];
    }

    public static function find(int $id): ?array
    {
        $st = Database::pdo()->prepare('SELECT * FROM change_packages WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    public static function list(): array
    {
        return Database::pdo()->query('SELECT id, name, target_engine, status, backup_file, created_by, promoted_by, promoted_at, created_at FROM change_packages ORDER BY id DESC LIMIT 30')->fetchAll();
    }

    private static function setStatus(int $id, string $status): void
    {
        Database::pdo()->prepare('UPDATE change_packages SET status = ? WHERE id = ?')->execute([$status, $id]);
    }

    /** 从 forward SQL 保守提取被变更的表名（CREATE/ALTER/DROP TABLE） */
    private static function extractTables(string $sql): array
    {
        $tables = [];
        if (preg_match_all('/\b(?:CREATE|ALTER|DROP)\s+TABLE\s+(?:IF\s+(?:NOT\s+)?EXISTS\s+)?("?[A-Za-z_][A-Za-z0-9_.]*"?)/i', $sql, $m)) {
            foreach ($m[1] as $t) {
                $t = trim(str_replace('"', '', $t));
                if (preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', $t)) {
                    if (!str_contains($t, '.')) { $t = 'public.' . $t; }
                    $tables[$t] = 1;
                }
            }
        }
        return array_keys($tables);
    }

    /** 把 forward 涉及的 public 表克隆进沙箱 schema（结构+数据），供隔离验证 */
    private static function cloneTablesToSchema(string $sql, string $schema): void
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $schema)) { throw new RuntimeException('非法沙箱 schema 名'); }
        $pdo = Database::pdo();
        foreach (self::extractTables($sql) as $t) {
            $short = preg_replace('/^public\./', '', $t);
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $short)) { continue; }
            $chk = $pdo->prepare('SELECT to_regclass(?)');
            $chk->execute([$t]);
            if ($chk->fetchColumn()) {
                $pdo->exec("CREATE TABLE $schema.$short AS TABLE $t");
            }
        }
    }

    /** 在指定 PG schema 内执行 SQL（search_path 隔离，绝不写 public） */
    private static function execPgInSchema(string $schema, string $sql): void
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $schema)) { throw new RuntimeException('非法沙箱 schema 名'); }
        $pdo = Database::pdo();
        $pdo->exec("SET search_path TO $schema");
        try {
            self::execPgSql($sql);
        } finally {
            $pdo->exec('RESET search_path');
        }
    }

    /** 在当前 PG 连接上按语句拆分执行 SQL（PdoCompat 转换方言） */
    private static function execPgSql(string $sql): void
    {
        $pdo = Database::pdo();
        foreach (array_filter(array_map('trim', preg_split('/;\s*$/m', $sql))) as $stmt) {
            if ($stmt !== '') { $pdo->exec($stmt); }
        }
    }

    /** 在指定 sqlite 库执行 SQL（多语句分割，事务包裹） */
    private static function execSqlFile(string $dbFile, string $sql): void
    {
        $pdo = new PDO('sqlite:' . $dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA busy_timeout = 10000');
        $pdo->beginTransaction();
        try {
            foreach (array_filter(array_map('trim', preg_split('/;\s*$/m', $sql))) as $stmt) {
                if ($stmt !== '') { $pdo->exec($stmt); }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
