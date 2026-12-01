<?php
/**
 * 铸实 · 企业工作台（Portal）数据层
 * 轻量 Database 兼容层：供 EngineAuth（sig_nonces 校验）与组织中心共用
 * 组织权限体系（2026-08-07 老路定案）：组织树 + 岗位角色 + 用户多任职
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class Database`（平台级治本）。 */
if (class_exists('Database', false)) { return; }


class Database
{
    private static ?PDO $pdo = null;
    private static ?PDO $rawPdo = null;
    private static bool $migrated = false;

    /**
     * rawdata 原始层独立连接（2026-11-20 老路拍板：raw 原文落地 / 应用层聚合）
     * - 独立库 rawdata，独立账号 rdadmin（owner 读写），凭据从 secrets.ini [rawdata] 读，零明文。
     * - 与主库 pdo() 物理隔离：主库 zsadmin 只写 zhushi 主数据；raw 层只在此连接读写。
     * - 不做跨库 JOIN；两库事务各自独立，靠 upsert 幂等 + 失败可见兜底。
     */
    public static function rawPdo(): PDO
    {
        if (self::$rawPdo === null) {
            if (!class_exists('PdoCompat', false)) {
                require_once __DIR__ . '/PdoCompat.php';
            }
            $secretFile = dirname(__DIR__, 2) . '/../conf/secrets.ini';
            $cfg = is_file($secretFile) ? (parse_ini_file($secretFile, true, INI_SCANNER_RAW) ?: []) : [];
            $raw = $cfg['rawdata'] ?? [];
            $host = $raw['ZS_RAW_HOST'] ?? '127.0.0.1';
            $port = $raw['ZS_RAW_PORT'] ?? '5432';
            $db   = $raw['ZS_RAW_DB'] ?? 'rawdata';
            $user = $raw['ZS_RAW_USER'] ?? '';
            $pass = $raw['ZS_RAW_PASS'] ?? '';
            if ($user === '') {
                throw new \RuntimeException('rawdata 账号未配置（secrets.ini [rawdata] ZS_RAW_USER）');
            }
            $dsn = 'pgsql:host=' . $host . ';port=' . $port . ';dbname=' . $db;
            self::$rawPdo = new PdoCompat($dsn, $user, $pass);
            self::$rawPdo->exec("SET client_encoding = 'UTF8'");
            self::$rawPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            self::$rawPdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        }
        return self::$rawPdo;
    }

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            /* 🔧 2026-11-19 数仓升级：主库从 SQLite 迁至 PostgreSQL（psycopg/pdo_pgsql）
               驱动由 D:/wnmp/conf/secrets.ini [database] ZS_DB_DRIVER 决定：
                 - pgsql（默认）：连 127.0.0.1:5432 / zhushi，凭据从 secrets.ini 读（不落代码）
                 - sqlite：回滚开关，连回原 data/<引擎名>.db
               方言兼容由 core/PdoCompat.php 承担（migrate 里 SQLite DDL 自动转 PG）。 */
            /* 2026-12-01 环境隔离：全局 secrets.ini 为基线，站点本地 config/runtime.ini 可覆盖。
               生产目录无 runtime.ini → 继续走 pgsql；开发目录有 runtime.ini → 切 sqlite。 */
            $secretFile = dirname(__DIR__, 2) . '/../conf/secrets.ini';   /* D:/wnmp/conf/secrets.ini */
            $cfg = is_file($secretFile) ? (parse_ini_file($secretFile, true, INI_SCANNER_RAW) ?: []) : [];
            $localFile = dirname(__DIR__) . '/config/runtime.ini';
            if (is_file($localFile)) {
                $local = parse_ini_file($localFile, true, INI_SCANNER_RAW) ?: [];
                foreach ($local as $section => $kv) {
                    $cfg[$section] = array_merge($cfg[$section] ?? [], $kv);
                }
            }
            $driver = ($cfg['database']['ZS_DB_DRIVER'] ?? 'pgsql') === 'sqlite' ? 'sqlite' : 'pgsql';

            if (!class_exists('PdoCompat', false)) {
                require_once __DIR__ . '/PdoCompat.php';
            }

            if ($driver === 'pgsql') {
                $pg = $cfg['pgsql'] ?? [];
                $dsn = 'pgsql:host=' . ($pg['ZS_PG_HOST'] ?? '127.0.0.1')
                    . ';port=' . ($pg['ZS_PG_PORT'] ?? '5432')
                    . ';dbname=' . ($pg['ZS_PG_DB'] ?? 'zhushi');
                self::$pdo = new PdoCompat($dsn, $pg['ZS_PG_USER'] ?? 'zsadmin', $pg['ZS_PG_PASS'] ?? '');
                self::$pdo->exec("SET client_encoding = 'UTF8'");
            } else {
                /* 回滚：原 SQLite 动态取名逻辑 */
                $engineName = basename(dirname(__DIR__));
                $file = $cfg['database']['ZS_SQLITE_FILE'] ?? (__DIR__ . '/../data/' . $engineName . '.db');
                if (!is_file($file)) {
                    $bakCandidates = glob($file . '*');
                    error_log('[Database] WARNING 主库缺失，将新建空库: ' . $file
                        . ' · 同目录已有 ' . count($bakCandidates) . ' 个同名文件待人工核对');
                    $pdo = new PDO('sqlite:' . $file);
                    $pdo->exec((string) file_get_contents(__DIR__ . '/../data/schema.sql'));
                    $pdo = null;
                }
                self::$pdo = new PdoCompat('sqlite:' . $file);
                self::$pdo->exec('PRAGMA busy_timeout = 10000');
            }
            self::$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            self::$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            self::migrate();
        }
        return self::$pdo;
    }

    /** 组织权限体系 migrate（幂等） */
    private static function migrate(): void
    {
        if (self::$migrated) {
            return;
        }
        self::$migrated = true;
        $pdo = self::$pdo;

        // 签名 nonce（EngineAuth 引擎→portal 反向调用校验）
        $pdo->exec('CREATE TABLE IF NOT EXISTS sig_nonces (
            nonce   VARCHAR(64) PRIMARY KEY,
            used_at INTEGER
        )');

        // 组织树：集团 group → 公司 company（数据隔离边界）→ 部门 department → 团队 team；工作地点 site 平行维度
        $pdo->exec('CREATE TABLE IF NOT EXISTS orgs (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            code       VARCHAR(20) NOT NULL UNIQUE,
            name       VARCHAR(60) NOT NULL,
            parent_id  INTEGER DEFAULT 0,
            org_type   VARCHAR(16) NOT NULL,
            company_id INTEGER DEFAULT 0,
            domains    VARCHAR(100) DEFAULT \'\',
            sort       INTEGER DEFAULT 0,
            status     VARCHAR(10) DEFAULT \'active\',
            note       VARCHAR(255) DEFAULT \'\',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )');

        // 岗位角色：flow=部门四级流程角色（clerk/supervisor/manager/director）/ func=通用职能角色（考勤/出纳/法律/采购…）
        $pdo->exec('CREATE TABLE IF NOT EXISTS org_roles (
            id        INTEGER PRIMARY KEY AUTOINCREMENT,
            org_id    INTEGER NOT NULL,
            role_code VARCHAR(24) NOT NULL,
            role_name VARCHAR(40) NOT NULL,
            role_type VARCHAR(10) DEFAULT \'flow\',
            domain    VARCHAR(20) DEFAULT \'\',
            sort      INTEGER DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )');

        // 用户多任职 N:N（一个用户可在多个组织下担任职责）
        $pdo->exec('CREATE TABLE IF NOT EXISTS user_orgs (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id    INTEGER NOT NULL,
            org_id     INTEGER NOT NULL,
            role_id    INTEGER DEFAULT 0,
            is_primary INTEGER DEFAULT 0,
            status     VARCHAR(10) DEFAULT \'active\',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )');

        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_orgs_parent ON orgs(parent_id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_orgs_company ON orgs(company_id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_user_orgs_user ON user_orgs(user_id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_user_orgs_org ON user_orgs(org_id)');
        /* 🔒 防重复（2026-09-24 掘其用 · 组织权限中心改善 C）：同一组织下同一角色代码只能有一行。
           背景：实测策元 org=4 的 supervisor/manager/director 各重复一条（08-20 重复插入）⇒ 已清理并建唯一索引。 */
        try { $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS uniq_org_roles ON org_roles(org_id, role_code)'); } catch (Throwable $e) { /* 存量重复时建不上·不阻断启动 */ }

        // 7 域 AI 助理：动作建议确认后生成的提醒/待办（人工确认制）
        $pdo->exec('CREATE TABLE IF NOT EXISTS ai_reminders (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            to_user    VARCHAR(40) NOT NULL,
            subject    VARCHAR(100) NOT NULL,
            body       TEXT DEFAULT \'\',
            source     VARCHAR(40) DEFAULT \'ai\',
            domain     VARCHAR(20) DEFAULT \'\',
            status     VARCHAR(10) DEFAULT \'pending\',
            created_by VARCHAR(40) DEFAULT \'\',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )');

        // 铸实信：消息已读标记（v1 复用 ai_reminders 作消息流）
        $hasRead = (int) $pdo->query("SELECT count(*) FROM pragma_table_info('ai_reminders') WHERE name = 'is_read'")->fetchColumn();
        if ($hasRead === 0) {
            $pdo->exec('ALTER TABLE ai_reminders ADD COLUMN is_read INTEGER DEFAULT 0');
        }
        // 铸实信 v2（动作分派闭环）：动作类型/直达链接/分派者/办结回执
        foreach (['action_type', 'target_url', 'from_user', 'done_by', 'done_at'] as $col) {
            $hasCol = (int) $pdo->query("SELECT count(*) FROM pragma_table_info('ai_reminders') WHERE name = '$col'")->fetchColumn();
            if ($hasCol === 0) {
                $pdo->exec("ALTER TABLE ai_reminders ADD COLUMN $col TEXT");
            }
        }

        // 对接大脑：对接契约（AI 读接口文档 → 结构化契约 → 生成适配器，人工确认制）
        $pdo->exec('CREATE TABLE IF NOT EXISTS integration_contracts (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            source_name  VARCHAR(80) NOT NULL,
            doc_type     VARCHAR(20) DEFAULT \'openapi\',
            doc_summary  TEXT DEFAULT \'\',
            contract     TEXT NOT NULL,
            adaptor_code TEXT DEFAULT \'\',
            status       VARCHAR(12) DEFAULT \'draft\',   -- draft(待确认) / confirmed(已确认可运行) / archived
            raw_db       VARCHAR(120) DEFAULT \'\',        -- 原生数据湖库路径（data/raw/xxx.db）
            created_by   VARCHAR(40) DEFAULT \'\',
            confirmed_by VARCHAR(40) DEFAULT \'\',
            confirmed_at DATETIME,
            created_at   DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        // 兼容：direction（in=我们取外部数据 / out=外部调我们·只读供给）
        $hasDir = (int) $pdo->query("SELECT count(*) FROM pragma_table_info('integration_contracts') WHERE name = 'direction'")->fetchColumn();
        if ($hasDir === 0) {
            $pdo->exec("ALTER TABLE integration_contracts ADD COLUMN direction VARCHAR(4) DEFAULT 'in'");
        }
        // 对接运行日志（每次拉取留痕）
        $pdo->exec('CREATE TABLE IF NOT EXISTS integration_runs (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            contract_id INTEGER NOT NULL,
            status      VARCHAR(10) DEFAULT \'ok\',
            rows        INTEGER DEFAULT 0,
            endpoint    VARCHAR(200) DEFAULT \'\',
            error       TEXT DEFAULT \'\',
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        // 语义映射字典（AI 提案 → 人工确认 → 沉淀，越接越快）
        $pdo->exec('CREATE TABLE IF NOT EXISTS field_mappings (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            source      VARCHAR(120) NOT NULL,
            source_desc VARCHAR(200) DEFAULT \'\',
            target_table VARCHAR(40) NOT NULL,
            target_field VARCHAR(40) NOT NULL,
            confidence  INTEGER DEFAULT 0,
            note        VARCHAR(200) DEFAULT \'\',
            status      VARCHAR(10) DEFAULT \'proposed\',  -- proposed(待确认) / confirmed(已沉淀)
            contract_id INTEGER DEFAULT 0,
            confirmed_by VARCHAR(40) DEFAULT \'\',
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        // 兼容：confirmed_at 列（早期建表可能缺失）
        $hasConfirmedAt = (int) $pdo->query("SELECT count(*) FROM pragma_table_info('field_mappings') WHERE name = 'confirmed_at'")->fetchColumn();
        if ($hasConfirmedAt === 0) {
            $pdo->exec('ALTER TABLE field_mappings ADD COLUMN confirmed_at DATETIME');
        }

        // 变更包管道（沙箱-测试-转正：开发→测试→模拟验证→转正，回滚=逆SQL/快照）
        $pdo->exec('CREATE TABLE IF NOT EXISTS change_packages (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            name        VARCHAR(120) NOT NULL,
            description TEXT DEFAULT \'\',
            target_engine VARCHAR(8) DEFAULT \'plm\',   -- plm(智味) / ontology(策元)
            sql_forward TEXT NOT NULL,
            sql_rollback TEXT DEFAULT \'\',
            status      VARCHAR(12) DEFAULT \'dev\',    -- dev(开发) / tested(测试通过) / verified(模拟验证) / promoted(已转正) / rolled_back(已回滚)
            backup_file VARCHAR(200) DEFAULT \'\',
            created_by  VARCHAR(40) DEFAULT \'\',
            promoted_by VARCHAR(40) DEFAULT \'\',
            promoted_at DATETIME,
            rolled_back_by VARCHAR(40) DEFAULT \'\',
            rolled_back_at DATETIME,
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');

        // 数据血缘（谁→改了什么→影响了什么，跨平台溯源）
        $pdo->exec('CREATE TABLE IF NOT EXISTS data_lineage (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            engine     VARCHAR(10) DEFAULT \'plm\',
            from_type  VARCHAR(30) NOT NULL,      -- recipe/material/pr/po/raw…
            from_id    VARCHAR(40) NOT NULL,
            from_name  VARCHAR(120) DEFAULT \'\',
            to_type    VARCHAR(30) NOT NULL,
            to_id      VARCHAR(40) NOT NULL,
            to_name    VARCHAR(120) DEFAULT \'\',
            relation   VARCHAR(20) NOT NULL,       -- create/update/approve/publish/sync/convert/archive…
            operator   VARCHAR(40) DEFAULT \'system\',
            detail     TEXT DEFAULT \'\',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_lineage_from ON data_lineage(from_type, from_id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_lineage_to ON data_lineage(to_type, to_id)');

        // 报表工坊（Query Studio：SQL 定义驱动报表——无代码，管理员定义/AI 生成，可发布只读 API）
        $pdo->exec('CREATE TABLE IF NOT EXISTS reports (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            name         VARCHAR(120) NOT NULL,
            description  TEXT DEFAULT \'\',
            engine       VARCHAR(10) DEFAULT \'plm\',
            sql_text     TEXT NOT NULL,
            columns      TEXT DEFAULT \'[]\',      -- [{field,header,type,width,group,agg}]
            status       VARCHAR(10) DEFAULT \'draft\',  -- draft / published
            published_api VARCHAR(60) DEFAULT \'\',
            created_by   VARCHAR(40) DEFAULT \'\',
            created_at   DATETIME DEFAULT CURRENT_TIMESTAMP
        )');

        // 外部联动草稿池（发布 API：外部系统写草稿 → 人工确认 → 转业务；铁律：外部数据不直接进业务库）
        $pdo->exec('CREATE TABLE IF NOT EXISTS external_inbox (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            source_system VARCHAR(80) NOT NULL,
            target_module VARCHAR(40) DEFAULT \'materials\',
            payload      TEXT NOT NULL,
            summary      VARCHAR(200) DEFAULT \'\',
            status       VARCHAR(12) DEFAULT \'received\',  -- received(待确认) / confirmed(已确认) / rejected(已驳回)
            note         VARCHAR(200) DEFAULT \'\',
            confirmed_by VARCHAR(40) DEFAULT \'\',
            confirmed_at DATETIME,
            created_at   DATETIME DEFAULT CURRENT_TIMESTAMP
        )');

        // ═══════════ 平台基座 v2：统一元层（认知核·六元）+ 数据河流 + 认知工作台 ═══════════
        self::migrateSchemaVersion($pdo);
        self::migrateMetaCenter($pdo);
        self::migrateEventBus($pdo);
        self::migrateDataGranularity($pdo);
        self::migrateAppFields($pdo);
        self::migrateUserProfile($pdo);
        self::migrateZhushiEtl($pdo);   // 2026-11-20 ETL/数据服务基座（P1 建表）
        self::migrateApiGovernance($pdo); // 2026-11-20 API 应用授权/流控 + MCP 应用（幂等）
    }

    /**
     * API 应用授权/流控 + MCP 应用迁移（2026-11-20，幂等）
     * 依据：docs/MCP应用与API授权流控开发文档-20261120.md §3.1
     * 安全：密钥/token 明文只进 webroot 外 secrets.ini；DB 仅存 secret_ref + SHA256 指纹。
     */
    private static function migrateApiGovernance(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS api_app (
            code        VARCHAR(40) PRIMARY KEY,
            name        VARCHAR(80) NOT NULL,
            secret_ref  VARCHAR(60) DEFAULT \'\',
            secret_hash VARCHAR(64) DEFAULT \'\',
            ip_allow    TEXT DEFAULT \'\',
            ip_deny     TEXT DEFAULT \'\',
            rate_limit  INTEGER DEFAULT 60,
            expires_at  DATETIME,
            status      VARCHAR(12) DEFAULT \'active\',
            note        VARCHAR(255) DEFAULT \'\',
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS api_app_grant (
            app_code   VARCHAR(40) NOT NULL,
            api_code   VARCHAR(40) NOT NULL,
            enabled    INTEGER DEFAULT 1,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (app_code, api_code)
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS api_rate_hit (
            app_code      VARCHAR(40) NOT NULL,
            api_code      VARCHAR(40) NOT NULL,
            minute_bucket INTEGER NOT NULL,
            req_count     INTEGER DEFAULT 0,
            PRIMARY KEY (app_code, api_code, minute_bucket)
        )');
        // ── D1 接收 API / D2 调用详情 / D3 流控报警 ──
        $pdo->exec('CREATE TABLE IF NOT EXISTS ingest_endpoint (
            code         VARCHAR(40) PRIMARY KEY,
            name         VARCHAR(80) DEFAULT \'\',
            target_table VARCHAR(80) DEFAULT \'\',
            token_hash   VARCHAR(64) NOT NULL,
            enabled      INTEGER DEFAULT 1,
            created_at   DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS ingest_message (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            endpoint_code VARCHAR(40) NOT NULL,
            payload_json  TEXT DEFAULT \'{}\',
            status        VARCHAR(12) DEFAULT \'pending\',
            run_id        VARCHAR(40) DEFAULT \'\',
            created_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
            processed_at  DATETIME
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_ingest_status ON ingest_message(status,id)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS api_call_log (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            api_code      VARCHAR(60) DEFAULT \'\',
            app_code      VARCHAR(40) DEFAULT \'\',
            ip            VARCHAR(40) DEFAULT \'\',
            method        VARCHAR(10) DEFAULT \'\',
            path          VARCHAR(180) DEFAULT \'\',
            request_json  TEXT DEFAULT \'\',
            response_json TEXT DEFAULT \'\',
            http_status   INTEGER DEFAULT 0,
            sql_text      TEXT DEFAULT \'\',
            elapsed_ms    INTEGER DEFAULT 0,
            created_at    DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS api_alert_event (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            app_code   VARCHAR(40) DEFAULT \'\',
            api_code   VARCHAR(60) DEFAULT \'\',
            kind       VARCHAR(30) NOT NULL,
            detail     TEXT DEFAULT \'\',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        // ── E1-E5 可观测面 ──
        $pdo->exec('CREATE TABLE IF NOT EXISTS task_alert_log (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            task_code    VARCHAR(40) DEFAULT \'\',
            instance_id  VARCHAR(40) DEFAULT \'\',
            kind         VARCHAR(20) DEFAULT \'task_failed\',
            detail       TEXT DEFAULT \'\',
            created_at   DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS slo_config (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            scope       VARCHAR(20) DEFAULT \'task\',
            code        VARCHAR(40) NOT NULL,
            target_pct  NUMERIC(5,2) DEFAULT 90,
            window_days INTEGER DEFAULT 7,
            enabled     INTEGER DEFAULT 1
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS ddl_snapshot (
            table_name   VARCHAR(80) PRIMARY KEY,
            columns_json TEXT DEFAULT \'[]\',
            detected_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS ddl_change_event (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            table_name VARCHAR(80) NOT NULL,
            kind       VARCHAR(20) NOT NULL,
            detail     TEXT DEFAULT \'\',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS feature_point (
            code    VARCHAR(60) PRIMARY KEY,
            name    VARCHAR(80) DEFAULT \'\',
            module  VARCHAR(40) DEFAULT \'\',
            enabled INTEGER DEFAULT 1
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS data_conn_perm (
            conn_code VARCHAR(40) NOT NULL,
            user_id   VARCHAR(40) NOT NULL,
            level     VARCHAR(10) NOT NULL,
            PRIMARY KEY (conn_code,user_id)
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS sub_admin (
            user_id VARCHAR(40) PRIMARY KEY,
            scope   VARCHAR(80) DEFAULT \'\'
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS mcp_app (
            code       VARCHAR(40) PRIMARY KEY,
            name       VARCHAR(80) NOT NULL,
            token_hash VARCHAR(64) NOT NULL,
            api_codes  TEXT DEFAULT \'[]\',
            expires_at DATETIME,
            status     VARCHAR(12) DEFAULT \'active\',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_grant_api ON api_app_grant(api_code)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_rate_bucket ON api_rate_hit(minute_bucket)');
    }

    /**
     * 铸实 ETL + 数据服务基座迁移（2026-11-20，幂等）
     * 依据：docs/FDL式数据开发配置设计方案-20261119.md §5 + PhalApi 式 §5
     * 说明：DDL 用 SQLite 方言书写，由 PdoCompat 自动转 PG；新表可单独 DROP，不影响既有 127 表。
     * 安全：凭据不落库，data_source.config_ref 只是 secrets.ini 的段名引用。
     */
    private static function migrateZhushiEtl(PDO $pdo): void
    {
        // ── 数据源注册表 ──
        $pdo->exec('CREATE TABLE IF NOT EXISTS data_source (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            code          VARCHAR(40) NOT NULL UNIQUE,
            name          VARCHAR(80) DEFAULT \'\',
            type          VARCHAR(20) NOT NULL,
            driver        VARCHAR(40) NOT NULL,
            config_ref    VARCHAR(60) DEFAULT \'\',
            auth_type     VARCHAR(20) DEFAULT \'none\',
            base_url      VARCHAR(255) DEFAULT \'\',
            status        VARCHAR(12) DEFAULT \'active\',
            last_test_at  DATETIME,
            last_test_result TEXT DEFAULT \'\',
            note          VARCHAR(255) DEFAULT \'\',
            created_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at    DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        // 2026-11-22 七类数据源：非敏感配置 JSON（host/port/table/sql/键引用，禁止明文口令）
        $hasCfg = (int) $pdo->query("SELECT count(*) FROM pragma_table_info('data_source') WHERE name = 'config_json'")->fetchColumn();
        if ($hasCfg === 0) { $pdo->exec("ALTER TABLE data_source ADD COLUMN config_json TEXT DEFAULT '{}'"); }

        // ── 任务定义（trigger_type 避开 PG 保留字 trigger）──
        $pdo->exec('CREATE TABLE IF NOT EXISTS etl_task (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            code        VARCHAR(40) NOT NULL UNIQUE,
            name        VARCHAR(80) DEFAULT \'\',
            source_id   INTEGER DEFAULT 0,
            trigger_type VARCHAR(20) DEFAULT \'manual\',
            cron        VARCHAR(60) DEFAULT \'\',
            status      VARCHAR(12) DEFAULT \'draft\',
            version     INTEGER DEFAULT 1,
            owner       VARCHAR(40) DEFAULT \'\',
            note        VARCHAR(255) DEFAULT \'\',
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');

        // ── 任务参数（F1-1：FDL 式任务参数，secret 型只存 secrets.ini 键名）──
        $pdo->exec('CREATE TABLE IF NOT EXISTS etl_task_param (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            task_code   VARCHAR(40) NOT NULL,
            name        VARCHAR(128) NOT NULL,
            value       TEXT DEFAULT \'\',
            type        VARCHAR(32) DEFAULT \'string\',
            description VARCHAR(255) DEFAULT \'\',
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE(task_code, name)
        )');

        // ── 节点级事件日志（F1-2：FDL 事件跟踪，publish_version 为版本水印）──
        $pdo->exec('CREATE TABLE IF NOT EXISTS etl_task_event (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            task_code       VARCHAR(40) NOT NULL,
            instance_id     VARCHAR(128) DEFAULT \'\',
            run_id          VARCHAR(128) DEFAULT \'\',
            step_seq        INTEGER DEFAULT 0,
            node_type       VARCHAR(40) DEFAULT \'\',
            node_name       VARCHAR(80) DEFAULT \'\',
            event_type      VARCHAR(40) NOT NULL,
            level           VARCHAR(12) DEFAULT \'info\',
            message         TEXT DEFAULT \'\',
            detail_json     TEXT DEFAULT \'{}\',
            publish_version INTEGER DEFAULT 0,
            created_at      DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        foreach (['idx_task_event_run' => '(task_code,run_id)',
                  'idx_task_event_type' => '(task_code,event_type)'] as $idxName => $idxCols) {
            try { $pdo->exec('CREATE INDEX IF NOT EXISTS ' . $idxName . ' ON etl_task_event ' . $idxCols); }
            catch (\Throwable $ignore) { /* 存量索引或方言差异不阻断迁移 */ }
        }

        // ── 流程节点 / DAG ──
        $pdo->exec('CREATE TABLE IF NOT EXISTS etl_step (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            task_id     INTEGER NOT NULL,
            seq         INTEGER NOT NULL DEFAULT 0,
            type        VARCHAR(20) NOT NULL,
            name        VARCHAR(60) DEFAULT \'\',
            config_json TEXT DEFAULT \'{}\',
            depends_on  TEXT DEFAULT \'[]\',
            enabled     INTEGER DEFAULT 1,
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');

        // ── 运行实例（run_id 供 zTasker 日志交叉验证）──
        $pdo->exec('CREATE TABLE IF NOT EXISTS etl_run (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            run_id      VARCHAR(40) NOT NULL UNIQUE,
            task_id     INTEGER NOT NULL,
            task_version INTEGER DEFAULT 1,
            status      VARCHAR(12) DEFAULT \'running\',
            rows_in     INTEGER DEFAULT 0,
            rows_out    INTEGER DEFAULT 0,
            elapsed_ms  INTEGER DEFAULT 0,
            checkpoint_key VARCHAR(80) DEFAULT \'\',
            error       TEXT DEFAULT \'\',
            started_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
            finished_at DATETIME
        )');

        // ── 调度实例（B1：与 etl_run 执行记录分离；唯一索引保障幂等派发）──
        $pdo->exec('CREATE TABLE IF NOT EXISTS etl_instance (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            instance_id   VARCHAR(40) NOT NULL UNIQUE,
            task_id       INTEGER NOT NULL,
            scheduled_at  DATETIME NOT NULL,
            trigger_type  VARCHAR(16) NOT NULL DEFAULT \'cron\',
            status        VARCHAR(16) NOT NULL DEFAULT \'pending\',
            run_id        VARCHAR(40) DEFAULT \'\',
            attempt       INTEGER DEFAULT 0,
            error         TEXT DEFAULT \'\',
            created_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at    DATETIME DEFAULT CURRENT_TIMESTAMP
        )');

        // ── 断点续传 ──
        $pdo->exec('CREATE TABLE IF NOT EXISTS etl_checkpoint (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            task_id     INTEGER NOT NULL,
            state_key   VARCHAR(80) NOT NULL,
            state_value TEXT DEFAULT \'\',
            run_id      VARCHAR(40) DEFAULT \'\',
            updated_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');

        // ── 质量断言 ──
        $pdo->exec('CREATE TABLE IF NOT EXISTS dq_rule (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            task_id     INTEGER NOT NULL,
            step_id     INTEGER DEFAULT 0,
            field       VARCHAR(60) NOT NULL,
            rule_type   VARCHAR(20) NOT NULL,
            threshold   TEXT DEFAULT \'\',
            severity    VARCHAR(12) DEFAULT \'error\',
            enabled     INTEGER DEFAULT 1,
            note        VARCHAR(255) DEFAULT \'\',
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');

        // ── 质量闭环（C1）：问题清单 —— 每条违规落库，可跟踪到关闭（FDL doc-832/1084）──
        $pdo->exec('CREATE TABLE IF NOT EXISTS dq_issue (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            task_id     INTEGER NOT NULL,
            run_id      VARCHAR(40) DEFAULT \'\',
            rule_id     INTEGER DEFAULT 0,
            dimension   VARCHAR(20) DEFAULT \'validity\',
            rule_type   VARCHAR(20) DEFAULT \'\',
            severity    VARCHAR(12) DEFAULT \'error\',
            field       VARCHAR(60) DEFAULT \'\',
            row_index   INTEGER DEFAULT -1,
            raw_value   TEXT DEFAULT \'\',
            detail      TEXT DEFAULT \'\',
            status      VARCHAR(12) DEFAULT \'open\',
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');

        // ── 索引 ──
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_ds_code ON data_source(code)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_etl_step_task ON etl_step(task_id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_etl_run_task ON etl_run(task_id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_etl_run_runid ON etl_run(run_id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_ckpt_task ON etl_checkpoint(task_id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_dq_task ON dq_rule(task_id)');
        try { $pdo->exec('CREATE INDEX IF NOT EXISTS idx_dq_issue_task ON dq_issue(task_id, status)'); } catch (\Throwable $ignore) {}
        try { $pdo->exec('CREATE INDEX IF NOT EXISTS idx_dq_issue_run ON dq_issue(run_id)'); } catch (\Throwable $ignore) {}

        // ── C1 六性：dq_rule 扩展 dimension(六性归属) + strength(强/弱规则) ──
        foreach (['dimension' => 'VARCHAR(20) DEFAULT \'validity\'', 'strength' => 'VARCHAR(12) DEFAULT \'strong\''] as $col => $def) {
            $has = (int) $pdo->query("SELECT count(*) FROM pragma_table_info('dq_rule') WHERE name = '$col'")->fetchColumn();
            if ($has === 0) { $pdo->exec("ALTER TABLE dq_rule ADD COLUMN $col $def"); }
        }

        // ── 扩展 api_registry（现有 0 行：path/method/module/status/created_at）──
        foreach (['code'=>'VARCHAR(40)', 'service_class'=>'VARCHAR(120)', 'action'=>'VARCHAR(60)',
                  'auth_required'=>'INTEGER DEFAULT 1', 'rate_limit'=>'INTEGER DEFAULT 60',
                  'version'=>'VARCHAR(20) DEFAULT \'1.0.0\'', 'deprecated_at'=>'DATETIME'] as $col => $def) {
            $has = (int) $pdo->query("SELECT count(*) FROM pragma_table_info('api_registry') WHERE name = '$col'")->fetchColumn();
            if ($has === 0) { $pdo->exec("ALTER TABLE api_registry ADD COLUMN $col $def"); }
        }

        // ── 扩展 data_lineage 到字段级 ──
        foreach (['from_field'=>'VARCHAR(80)', 'to_field'=>'VARCHAR(80)', 'run_id'=>'VARCHAR(40)'] as $col => $def) {
            $has = (int) $pdo->query("SELECT count(*) FROM pragma_table_info('data_lineage') WHERE name = '$col'")->fetchColumn();
            if ($has === 0) { $pdo->exec("ALTER TABLE data_lineage ADD COLUMN $col $def"); }
        }

        // ── B1 调度：etl_task 扩展列 + 实例唯一索引（幂等派发）──
        foreach (['schedule_enabled'=>'INTEGER DEFAULT 0', 'timezone'=>'VARCHAR(40) DEFAULT \'Asia/Shanghai\'',
                  'max_attempts'=>'INTEGER DEFAULT 1', 'timeout_sec'=>'INTEGER DEFAULT 300',
                  'dq_gate_task'=>'VARCHAR(40) DEFAULT \'\'', 'dq_gate_window_min'=>'INTEGER DEFAULT 60',
                  'priority'=>'INTEGER DEFAULT 0', 'log_level'=>'VARCHAR(10) DEFAULT \'info\'',
                  'retry_delay_sec'=>'INTEGER DEFAULT 0', 'max_parallel'=>'INTEGER DEFAULT 0',
                  'retain_versions'=>'INTEGER DEFAULT 5'] as $col => $def) {
            $has = (int) $pdo->query("SELECT count(*) FROM pragma_table_info('etl_task') WHERE name = '$col'")->fetchColumn();
            if ($has === 0) { $pdo->exec("ALTER TABLE etl_task ADD COLUMN $col $def"); }
        }
        // ── B6 双态发布 / B5 补数（doc-678 / doc-623）──
        $pdo->exec('CREATE TABLE IF NOT EXISTS etl_task_draft (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            task_code   VARCHAR(40) NOT NULL UNIQUE,
            config_json TEXT DEFAULT \'{}\',
            version     INTEGER DEFAULT 1,
            status      VARCHAR(12) DEFAULT \'draft\',
            note        VARCHAR(255) DEFAULT \'\',
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        // ── GF06 定时数据开发：自定义流程分类 + 流程归属（不侵入 etl_task，纯新增两表）──
        $pdo->exec('CREATE TABLE IF NOT EXISTS etl_flow_category (
            code         VARCHAR(40) NOT NULL UNIQUE,
            name         VARCHAR(80) NOT NULL,
            icon         VARCHAR(16) DEFAULT \'📁\',
            color        VARCHAR(16) DEFAULT \'#2563eb\',
            sort         INTEGER DEFAULT 0,
            description  VARCHAR(255) DEFAULT \'\',
            builtin      INTEGER DEFAULT 0,
            created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at   DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS etl_flow_ref (
            task_code     VARCHAR(40) NOT NULL UNIQUE,
            category_code VARCHAR(40) NOT NULL,
            created_at    DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        try { $pdo->exec('CREATE INDEX IF NOT EXISTS idx_flow_ref_cat ON etl_flow_ref(category_code)'); } catch (\Throwable $ignore) {}

        $pdo->exec('CREATE TABLE IF NOT EXISTS etl_publish_log (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            task_code    VARCHAR(40) NOT NULL,
            from_version INTEGER DEFAULT 0,
            to_version   INTEGER DEFAULT 1,
            operator     VARCHAR(40) DEFAULT \'system\',
            note         VARCHAR(255) DEFAULT \'\',
            created_at   DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        // ── F1-4 版本快照：payload_json 存发布时 task/steps/params 快照，status 标记回滚态 ──
        foreach (['payload_json' => 'TEXT DEFAULT \'{}\'', 'status' => 'VARCHAR(16) DEFAULT \'active\''] as $col => $def) {
            $has = (int) $pdo->query("SELECT count(*) FROM pragma_table_info('etl_publish_log') WHERE name = '$col'")->fetchColumn();
            if ($has === 0) { $pdo->exec("ALTER TABLE etl_publish_log ADD COLUMN $col $def"); }
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS etl_backfill (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            task_code    VARCHAR(40) NOT NULL,
            window_start VARCHAR(20) NOT NULL,
            window_end   VARCHAR(20) NOT NULL,
            status       VARCHAR(12) DEFAULT \'pending\',
            rows_in      INTEGER DEFAULT 0,
            rows_out     INTEGER DEFAULT 0,
            error        TEXT DEFAULT \'\',
            created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
            finished_at  DATETIME
        )');
        try { $pdo->exec('CREATE INDEX IF NOT EXISTS idx_backfill_task ON etl_backfill(task_code)'); } catch (\Throwable $ignore) {}
        $pdo->exec('CREATE TABLE IF NOT EXISTS diff_run (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            task_code    VARCHAR(40) DEFAULT \'\',
            source_table VARCHAR(80) DEFAULT \'\',
            target_table VARCHAR(80) DEFAULT \'\',
            pk           VARCHAR(200) DEFAULT \'\',
            inserted     INTEGER DEFAULT 0,
            updated      INTEGER DEFAULT 0,
            deleted      INTEGER DEFAULT 0,
            created_at   DATETIME DEFAULT CURRENT_TIMESTAMP
        )');

        // ── C4 库表字典 / C5 全局清洗 / C7 回收站（doc-663/846/720）──
        $pdo->exec('CREATE TABLE IF NOT EXISTS table_catalog_snapshot (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            schema_name     VARCHAR(40) NOT NULL,
            table_name      VARCHAR(80) NOT NULL,
            column_name     VARCHAR(80) NOT NULL,
            data_type       VARCHAR(40) DEFAULT \'\',
            is_nullable     VARCHAR(8) DEFAULT \'YES\',
            ordinal_position INTEGER DEFAULT 0,
            captured_at     DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS clean_rule (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            name        VARCHAR(80) DEFAULT \'\',
            scope_table VARCHAR(80) DEFAULT \'\',
            field       VARCHAR(60) NOT NULL,
            op          VARCHAR(20) NOT NULL,
            pattern     TEXT DEFAULT \'\',
            replacement TEXT DEFAULT \'\',
            enabled     INTEGER DEFAULT 1,
            priority    INTEGER DEFAULT 0,
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS recycle_bin (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            object_type  VARCHAR(20) NOT NULL,
            object_code  VARCHAR(80) NOT NULL,
            payload_json TEXT DEFAULT \'{}\',
            deleted_by   VARCHAR(40) DEFAULT \'system\',
            deleted_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
            restored_at  DATETIME
        )');

        // ── B4 容错重跑 / B7 并发闸门（doc-620/622/627）──
        $pdo->exec('CREATE TABLE IF NOT EXISTS etl_retry_log (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            instance_id VARCHAR(40) NOT NULL,
            attempt     INTEGER DEFAULT 0,
            delay_sec   INTEGER DEFAULT 0,
            error       TEXT DEFAULT \'\',
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS etl_concurrency (
            scope       VARCHAR(20) PRIMARY KEY,
            max_parallel INTEGER NOT NULL DEFAULT 4
        )');
        $pdo->exec("INSERT INTO etl_concurrency(scope,max_parallel) SELECT 'global',4 WHERE NOT EXISTS(SELECT 1 FROM etl_concurrency WHERE scope='global')");

        try { $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_instance_dedup ON etl_instance(task_id,scheduled_at,trigger_type)'); }
        catch (\Throwable $ignore) { /* 老库若有重复历史行，索引创建失败不影响启动；由派发层去重 */ }
        try { $pdo->exec('CREATE INDEX IF NOT EXISTS idx_instance_status ON etl_instance(status)'); }
        catch (\Throwable $ignore) {}
    }

    /** Schema 版本管理（延展度） */
    private static function migrateSchemaVersion(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS schema_version (
            version INTEGER PRIMARY KEY, name VARCHAR(80) DEFAULT '', description TEXT DEFAULT '',
            applied_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )");
        $current = (int) $pdo->query("SELECT COALESCE(MAX(version),0) FROM schema_version")->fetchColumn();
        // 版本记录幂等
        $versions = [
            [1, 'v1_base', '初始 portal 表：portal_users/portal_apps'],
            [2, 'v2_org', '组织权限体系：orgs/org_roles/user_orgs'],
            [3, 'v3_app_engine', 'APP引擎：app_defs/app_tabs/app_grants'],
            [4, 'v4_meta_center', '统一元层：meta_entity/capability/permission/event'],
            [5, 'v5_event_bus', '数据河流：event_log/event_sub+EventBus'],
            [6, 'v6_cognitive', '认知生命体：宪法/关系引擎/模式引擎/双飞轮/数字双生'],
            [7, 'v7_granularity', '数据颗粒度：trace_id+fields_json+meta_relation+op_log'],
            [8, 'v8_philosophy', '哲学级提升：用户画像/智能排序/L3自动执行/统一场组件'],
        ];
        foreach ($versions as $v) {
            if ($v[0] > $current) {
                $pdo->prepare("INSERT OR IGNORE INTO schema_version (version,name,description) VALUES (?,?,?)")
                    ->execute([$v[0], $v[1], $v[2]]);
            }
        }
    }

    /** 用户画像（数据颗粒度·丰富度+灵活性） */
    private static function migrateUserProfile(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS user_profile (
            user_name VARCHAR(40) PRIMARY KEY,
            pref_domains TEXT DEFAULT '[]',
            pref_apps TEXT DEFAULT '[]',
            pref_hours TEXT DEFAULT '[]',
            learning_curve REAL DEFAULT 0.5,
            action_count INTEGER DEFAULT 0,
            last_active_at DATETIME,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )");
        // 种子：从 query_log 自动生成初始用户画像
        $users = $pdo->query("SELECT DISTINCT user_name FROM query_log WHERE user_name!=''")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($users as $u) {
            $domains = $pdo->prepare("SELECT DISTINCT domain FROM query_log WHERE user_name=? AND domain!='' ORDER BY domain")->execute([$u]);
            $domains = $pdo->prepare("SELECT DISTINCT domain FROM query_log WHERE user_name=? AND domain!=''");
            $domains->execute([$u]);
            $domList = $domains->fetchAll(PDO::FETCH_COLUMN);
            $apps = $pdo->prepare("SELECT DISTINCT app_code FROM query_log WHERE user_name=? AND app_code!=''")->execute([$u]);
            $apps = $pdo->prepare("SELECT DISTINCT app_code FROM query_log WHERE user_name=? AND app_code!=''");
            $apps->execute([$u]);
            $appList = $apps->fetchAll(PDO::FETCH_COLUMN);
            $acts = $pdo->prepare("SELECT COUNT(*) FROM query_log WHERE user_name=?")->execute([$u]);
            $acts = (int) $pdo->query("SELECT COUNT(*) FROM query_log WHERE user_name='$u'")->fetchColumn();
            $pdo->prepare("INSERT OR IGNORE INTO user_profile (user_name,pref_domains,pref_apps,action_count,last_active_at) VALUES (?,?,?,?,?)")
                ->execute([$u, json_encode($domList), json_encode($appList), $acts, date('Y-m-d H:i:s')]);
        }
    }

    /** 元层收编：meta_entity / meta_field / meta_capability / meta_permission / meta_interface */
    private static function migrateMetaCenter(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS meta_entity (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            code        VARCHAR(60) NOT NULL UNIQUE,
            name        VARCHAR(120) NOT NULL,
            domain      VARCHAR(20) DEFAULT \'\',
            app_code    VARCHAR(12) DEFAULT \'\',
            tab_code    VARCHAR(12) DEFAULT \'\',
            source_table VARCHAR(60) DEFAULT \'\',
            source_type VARCHAR(20) DEFAULT \'record\',
            note        TEXT DEFAULT \'\',
            use_count   INTEGER DEFAULT 0,
            last_used   DATETIME,
            weight      REAL DEFAULT 1.0,
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mtd_ent_domain ON meta_entity(domain)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mtd_ent_weight ON meta_entity(weight DESC)');

        $pdo->exec('CREATE TABLE IF NOT EXISTS meta_capability (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            code        VARCHAR(60) NOT NULL UNIQUE,
            name        VARCHAR(120) NOT NULL,
            cap_type    VARCHAR(20) DEFAULT \'data\',
            auto_type   VARCHAR(20) DEFAULT \'\',
            entity_code VARCHAR(60) DEFAULT \'\',
            domain      VARCHAR(20) DEFAULT \'\',
            app_code    VARCHAR(12) DEFAULT \'\',
            tabs_json   TEXT DEFAULT \'[]\',
            fingerprint TEXT DEFAULT \'\',
            use_count   INTEGER DEFAULT 0,
            last_used   DATETIME,
            adopt_rate  REAL DEFAULT 0.0,
            weight      REAL DEFAULT 1.0,
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mtd_cap_app ON meta_capability(app_code)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mtd_cap_type ON meta_capability(cap_type)');

        // 查询日志（关系引擎原料）
        $pdo->exec('CREATE TABLE IF NOT EXISTS query_log (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            user_name   VARCHAR(40) DEFAULT \'\',
            action      VARCHAR(20) DEFAULT \'query\',
            entity      VARCHAR(60) DEFAULT \'\',
            filter_json TEXT DEFAULT \'[]\',
            result_row  INTEGER DEFAULT 0,
            elapsed_ms  INTEGER DEFAULT 0,
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_ql_entity ON query_log(entity)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_ql_user ON query_log(user_name)');

        // 六元补全：meta_permission（权限元）+ meta_event（事件元）+ meta_relation（关系元）
        $pdo->exec('CREATE TABLE IF NOT EXISTS meta_permission (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            code        VARCHAR(60) NOT NULL,
            scope       VARCHAR(20) DEFAULT \'app\',
            target_type VARCHAR(20) DEFAULT \'*\',
            target      VARCHAR(80) DEFAULT \'\',
            mode        VARCHAR(10) DEFAULT \'read\',
            domain      VARCHAR(20) DEFAULT \'\',
            app_code    VARCHAR(12) DEFAULT \'\',
            tab_no      VARCHAR(12) DEFAULT \'\',
            enabled     INTEGER DEFAULT 1,
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        // 关系元：实体间关联（多对多），数据颗粒度的关键补充
        $pdo->exec('CREATE TABLE IF NOT EXISTS meta_relation (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            from_entity   VARCHAR(60) NOT NULL,
            to_entity     VARCHAR(60) NOT NULL,
            relation_type VARCHAR(20) DEFAULT \'related\',
            strength      REAL DEFAULT 1.0,
            source        VARCHAR(20) DEFAULT \'manual\',
            domain        VARCHAR(20) DEFAULT \'\',
            note          TEXT DEFAULT \'\',
            created_at    DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mrel_from ON meta_relation(from_entity)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mrel_to ON meta_relation(to_entity)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS meta_event (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            event_type  VARCHAR(40) NOT NULL UNIQUE,
            name        VARCHAR(80) DEFAULT \'\',
            category    VARCHAR(20) DEFAULT \'data\',
            description TEXT DEFAULT \'\',
            domain      VARCHAR(20) DEFAULT \'\',
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        // 预置核心事件类型
        $coreEvents = [
            ['record.save', '记录保存', 'data', '实体记录增删改'],
            ['record.create', '记录创建', 'data', '新建实体记录'],
            ['record.update', '记录更新', 'data', '更新实体记录'],
            ['flow.change', '流程流转', 'data', '状态变更/审批流转'],
            ['app.create', 'APP创建', 'capability', '新建APP能力'],
            ['app.publish', 'APP发布', 'capability', '发布APP到工作台'],
            ['app.access', 'APP访问', 'usage', '用户访问APP'],
            ['report.publish', '报表发布', 'capability', '报表发布为API'],
            ['recipe.change', '配方变更', 'data', '配方版本变更'],
            ['intent.parsed', '意图解析', 'intent', '用户意图被解析'],
        ];
        foreach ($coreEvents as $ev) {
            $pdo->prepare('INSERT OR IGNORE INTO meta_event (event_type, name, category, description) VALUES (?,?,?,?)')
                ->execute([$ev[0], $ev[1], $ev[2], $ev[3]]);
        }
    }

    /** 数据河流：event_log / event_sub（事件流+意图流） */
    private static function migrateEventBus(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS event_log (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            event_type  VARCHAR(40) NOT NULL,
            event_sub   VARCHAR(40) DEFAULT \'\',
            entity      VARCHAR(60) DEFAULT \'\',
            entity_id   INTEGER DEFAULT 0,
            origin      VARCHAR(20) DEFAULT \'system\',
            intent      VARCHAR(20) DEFAULT \'data\',
            payload     TEXT DEFAULT \'[]\',
            status      VARCHAR(10) DEFAULT \'pub\',
            consumed_at DATETIME,
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_evlog_type ON event_log(event_type)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_evlog_status ON event_log(status)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_evlog_entity ON event_log(entity, entity_id)');

        $pdo->exec('CREATE TABLE IF NOT EXISTS event_sub (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            event_type  VARCHAR(40) NOT NULL,
            handler     VARCHAR(80) NOT NULL,
            config_json TEXT DEFAULT \'[]\',
            priority    INTEGER DEFAULT 0,
            enabled     INTEGER DEFAULT 1,
            last_run    DATETIME,
            run_count   INTEGER DEFAULT 0,
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_evsub_key ON event_sub(event_type, handler)');
    }

    /** 数据颗粒度增强：trace_id 上下文 + 字段级元数据 + 实体关系 */
    private static function migrateDataGranularity(PDO $pdo): void
    {
        foreach (['trace_id', 'context', 'domain'] as $col) {
            $has = (int) $pdo->query("SELECT count(*) FROM pragma_table_info('event_log') WHERE name = '$col'")->fetchColumn();
            if ($has === 0) { $pdo->exec("ALTER TABLE event_log ADD COLUMN $col TEXT DEFAULT ''"); }
        }
        foreach (['app_code', 'tab_code', 'domain'] as $col) {
            $has = (int) $pdo->query("SELECT count(*) FROM pragma_table_info('query_log') WHERE name = '$col'")->fetchColumn();
            if ($has === 0) { $pdo->exec("ALTER TABLE query_log ADD COLUMN $col TEXT DEFAULT ''"); }
        }
        $has = (int) $pdo->query("SELECT count(*) FROM pragma_table_info('meta_entity') WHERE name = 'fields_json'")->fetchColumn();
        if ($has === 0) { $pdo->exec("ALTER TABLE meta_entity ADD COLUMN fields_json TEXT DEFAULT '[]'"); }
        foreach (['fields_json', 'sec_fields'] as $col) {
            $has = (int) $pdo->query("SELECT count(*) FROM pragma_table_info('meta_capability') WHERE name = '$col'")->fetchColumn();
            if ($has === 0) { $pdo->exec("ALTER TABLE meta_capability ADD COLUMN $col TEXT DEFAULT '[]'"); }
        }
        $ents = $pdo->query("SELECT DISTINCT entity FROM field_meta WHERE enabled=1 AND entity!=''")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ents as $ent) {
            $fields = $pdo->prepare("SELECT field, label, ftype, dict_key, mask, sort FROM field_meta WHERE entity=? AND enabled=1 ORDER BY sort");
            $fields->execute([$ent]);
            $fRows = $fields->fetchAll(PDO::FETCH_ASSOC);
            if ($fRows) {
                $pdo->prepare("UPDATE meta_entity SET fields_json=? WHERE code=?")->execute([json_encode($fRows, JSON_UNESCAPED_UNICODE), $ent]);
            }
        }
    }

    /** APP 引擎增强：生命体征 + 智能预置 */
    private static function migrateAppFields(PDO $pdo): void
    {
        // app_defs 生命体征列（认知工作台·生长轨道）
        foreach (['use_count', 'last_used_at', 'last_active_at', 'life_sign', 'recommend_weight'] as $col) {
            $has = (int) $pdo->query("SELECT count(*) FROM pragma_table_info('app_defs') WHERE name = '$col'")->fetchColumn();
            if ($has === 0) {
                $type = $col === 'life_sign' ? 'VARCHAR(12) DEFAULT \'new\'' : ($col === 'recommend_weight' ? 'REAL DEFAULT 0.0' : 'INTEGER DEFAULT 0');
                $dft = in_array($col, ['use_count', 'last_used_at', 'last_active_at', 'recommend_weight']) ? " DEFAULT 0" : ($col === 'life_sign' ? " DEFAULT 'new'" : '');
                $pdo->exec("ALTER TABLE app_defs ADD COLUMN $col $type$dft");
            }
        }
        // app_tabs 增强：页签 DNA 扩展字段
        foreach (['info', 'source_id'] as $col) {
            $has = (int) $pdo->query("SELECT count(*) FROM pragma_table_info('app_tabs') WHERE name = '$col'")->fetchColumn();
            if ($has === 0) {
                $pdo->exec("ALTER TABLE app_tabs ADD COLUMN $col TEXT DEFAULT ''");
            }
        }
        // 初始化 app_defs 的生命体征
        $pdo->exec("UPDATE app_defs SET life_sign='new', use_count=COALESCE(use_count,0) WHERE life_sign IS NULL OR life_sign=''");

        // 双飞轮·认知飞轮：采纳率跟踪
        $pdo->exec('CREATE TABLE IF NOT EXISTS adoption_log (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            cell_type   VARCHAR(20) NOT NULL,
            action      VARCHAR(20) NOT NULL,
            entity      VARCHAR(60) DEFAULT \'\',
            app_code    VARCHAR(12) DEFAULT \'\',
            result      VARCHAR(10) DEFAULT \'viewed\',
            user_name   VARCHAR(40) DEFAULT \'\',
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_adopt_cell ON adoption_log(cell_type)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_adopt_action ON adoption_log(action)');
    }
}
