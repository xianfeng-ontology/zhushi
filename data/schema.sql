-- 铸实 · SQLite 书写源（唯一事实源，由 shell/schema_from_pg.php 一次性引导，date=2026-12-08）
-- 规则：日常改动只改本文件，再由 shell/schema_sync.php 正向同步到 PG。禁止反向手改 PG。

CREATE TABLE IF NOT EXISTS "active_sessions" (
    "session_id" TEXT PRIMARY KEY,
    "user_name" TEXT,
    "ip" TEXT,
    "user_agent" TEXT,
    "last_activity" TEXT,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "adaptive_thresholds" (
    "metric" TEXT PRIMARY KEY,
    "baseline" REAL,
    "std_dev" REAL,
    "upper_bound" REAL,
    "lower_bound" REAL,
    "sample_count" INTEGER DEFAULT 0,
    "learned_at" TEXT
);


CREATE TABLE IF NOT EXISTS "adoption_log" (
    "id" INTEGER PRIMARY KEY,
    "cell_type" TEXT NOT NULL,
    "action" TEXT NOT NULL,
    "entity" TEXT DEFAULT '',
    "app_code" TEXT DEFAULT '',
    "result" TEXT DEFAULT 'viewed',
    "user_name" TEXT DEFAULT '',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS "idx_adopt_action" ON "adoption_log" (action);
CREATE INDEX IF NOT EXISTS "idx_adopt_cell" ON "adoption_log" (cell_type);

CREATE TABLE IF NOT EXISTS "agent_defs" (
    "id" INTEGER PRIMARY KEY,
    "code" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "icon" TEXT DEFAULT '🤖',
    "domain" TEXT DEFAULT '研发',
    "module" TEXT DEFAULT '',
    "role" TEXT DEFAULT '',
    "enabled" INTEGER DEFAULT 1,
    "model" TEXT DEFAULT 'auto',
    "tier" TEXT DEFAULT 'auto',
    "temperature" TEXT DEFAULT '0.7',
    "max_tokens" INTEGER DEFAULT 4096,
    "context_window" INTEGER DEFAULT 32768,
    "prompt" TEXT DEFAULT '',
    "output_format" TEXT DEFAULT 'markdown',
    "knowledge_domain" TEXT DEFAULT '',
    "learn_enabled" INTEGER DEFAULT 1,
    "learn_reference" INTEGER DEFAULT 1,
    "shortcut" TEXT DEFAULT '',
    "params" TEXT DEFAULT '{}',
    "created_at" TEXT,
    "updated_at" TEXT
);


CREATE TABLE IF NOT EXISTS "agent_experiences" (
    "id" INTEGER PRIMARY KEY,
    "agent_key" TEXT DEFAULT 'general' NOT NULL,
    "scene" TEXT NOT NULL,
    "input_summary" TEXT DEFAULT '',
    "output" TEXT DEFAULT '',
    "feedback" TEXT DEFAULT 'accepted',
    "weight" REAL DEFAULT 1.0,
    "tags" TEXT DEFAULT '',
    "embedding" TEXT DEFAULT '',
    "created_at" TEXT,
    "updated_at" TEXT
);


CREATE TABLE IF NOT EXISTS "ai_reminders" (
    "id" INTEGER PRIMARY KEY,
    "to_user" TEXT NOT NULL,
    "subject" TEXT NOT NULL,
    "body" TEXT DEFAULT '',
    "source" TEXT DEFAULT 'ai',
    "domain" TEXT DEFAULT '',
    "status" TEXT DEFAULT 'pending',
    "created_by" TEXT DEFAULT '',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "is_read" INTEGER DEFAULT 0,
    "action_type" TEXT,
    "target_url" TEXT,
    "from_user" TEXT,
    "done_by" TEXT,
    "done_at" TEXT
);


CREATE TABLE IF NOT EXISTS "api_alert_event" (
    "id" INTEGER PRIMARY KEY,
    "app_code" TEXT DEFAULT '',
    "api_code" TEXT DEFAULT '',
    "kind" TEXT NOT NULL,
    "detail" TEXT DEFAULT '',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "api_app" (
    "code" TEXT PRIMARY KEY,
    "name" TEXT NOT NULL,
    "secret_ref" TEXT DEFAULT '',
    "secret_hash" TEXT DEFAULT '',
    "ip_allow" TEXT DEFAULT '',
    "ip_deny" TEXT DEFAULT '',
    "rate_limit" INTEGER DEFAULT 60,
    "expires_at" TEXT,
    "status" TEXT DEFAULT 'active',
    "note" TEXT DEFAULT '',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "api_app_grant" (
    "app_code" TEXT NOT NULL,
    "api_code" TEXT NOT NULL,
    "enabled" INTEGER DEFAULT 1,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY ("app_code", "api_code")
);

CREATE INDEX IF NOT EXISTS "idx_grant_api" ON "api_app_grant" (api_code);

CREATE TABLE IF NOT EXISTS "api_call_log" (
    "id" INTEGER PRIMARY KEY,
    "api_code" TEXT DEFAULT '',
    "app_code" TEXT DEFAULT '',
    "ip" TEXT DEFAULT '',
    "method" TEXT DEFAULT '',
    "path" TEXT DEFAULT '',
    "request_json" TEXT DEFAULT '',
    "response_json" TEXT DEFAULT '',
    "http_status" INTEGER DEFAULT 0,
    "sql_text" TEXT DEFAULT '',
    "elapsed_ms" INTEGER DEFAULT 0,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "api_rate_hit" (
    "app_code" TEXT NOT NULL,
    "api_code" TEXT NOT NULL,
    "minute_bucket" INTEGER NOT NULL,
    "req_count" INTEGER DEFAULT 0,
    PRIMARY KEY ("app_code", "api_code", "minute_bucket")
);

CREATE INDEX IF NOT EXISTS "idx_rate_bucket" ON "api_rate_hit" (minute_bucket);

CREATE TABLE IF NOT EXISTS "api_registry" (
    "path" TEXT PRIMARY KEY,
    "method" TEXT DEFAULT 'GET',
    "module" TEXT DEFAULT '',
    "status" TEXT DEFAULT 'active',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "code" TEXT,
    "service_class" TEXT,
    "action" TEXT,
    "auth_required" INTEGER DEFAULT 1,
    "rate_limit" INTEGER DEFAULT 60,
    "version" TEXT DEFAULT '1.0.0',
    "deprecated_at" TEXT
);


CREATE TABLE IF NOT EXISTS "app_comments" (
    "id" INTEGER PRIMARY KEY,
    "app_code" TEXT,
    "entity" TEXT,
    "record_id" INTEGER,
    "user" TEXT,
    "rating" INTEGER DEFAULT 0,
    "comment" TEXT,
    "created_at" TEXT
);


CREATE TABLE IF NOT EXISTS "app_defs" (
    "id" INTEGER PRIMARY KEY,
    "code" TEXT,
    "name" TEXT,
    "icon" TEXT DEFAULT '📦',
    "intro" TEXT DEFAULT '',
    "domain" TEXT DEFAULT '',
    "entity" TEXT DEFAULT '',
    "list_cols" TEXT DEFAULT '[]',
    "enabled" INTEGER DEFAULT 1,
    "created_at" TEXT,
    "updated_at" TEXT,
    "type" TEXT DEFAULT 'business',
    "use_count" INTEGER DEFAULT 0,
    "last_used_at" TEXT DEFAULT 0,
    "last_active_at" TEXT DEFAULT 0,
    "life_sign" TEXT DEFAULT 'new',
    "recommend_weight" REAL DEFAULT 0,
    "engine" TEXT DEFAULT '',
    "status" TEXT DEFAULT 'published',
    "shortcut" TEXT,
    "url" TEXT
);


CREATE TABLE IF NOT EXISTS "app_grants" (
    "id" INTEGER PRIMARY KEY,
    "app_code" TEXT,
    "scope" TEXT DEFAULT 'app',
    "target_type" TEXT DEFAULT '*',
    "target" TEXT DEFAULT '',
    "mode" TEXT DEFAULT 'read',
    "enabled" INTEGER DEFAULT 1,
    "created_by" TEXT,
    "created_at" TEXT,
    "tab_no" TEXT DEFAULT ''
);


CREATE TABLE IF NOT EXISTS "app_status_logs" (
    "id" INTEGER PRIMARY KEY,
    "app_code" TEXT,
    "entity" TEXT,
    "record_id" INTEGER,
    "from_status" TEXT DEFAULT '',
    "to_status" TEXT,
    "operator" TEXT,
    "remark" TEXT DEFAULT '',
    "created_at" TEXT
);


CREATE TABLE IF NOT EXISTS "app_tabs" (
    "id" INTEGER PRIMARY KEY,
    "app_id" INTEGER,
    "tab_no" TEXT,
    "name" TEXT,
    "icon" TEXT DEFAULT '📑',
    "ftype" TEXT DEFAULT 'list',
    "entity" TEXT DEFAULT '',
    "report_id" INTEGER DEFAULT 0,
    "sort" INTEGER DEFAULT 0,
    "enabled" INTEGER DEFAULT 1,
    "created_at" TEXT,
    "updated_at" TEXT,
    "agent_code" TEXT DEFAULT '',
    "info" TEXT DEFAULT '',
    "source_id" TEXT DEFAULT '',
    "engine" TEXT DEFAULT '',
    "shortcut" TEXT,
    "url" TEXT
);


CREATE TABLE IF NOT EXISTS "auto_rules" (
    "id" INTEGER PRIMARY KEY,
    "name" TEXT,
    "trigger_event" TEXT,
    "condition_expr" TEXT,
    "action_expr" TEXT,
    "enabled" INTEGER DEFAULT 1,
    "run_count" INTEGER DEFAULT 0,
    "last_run" TEXT
);


CREATE TABLE IF NOT EXISTS "bill_track" (
    "id" INTEGER PRIMARY KEY,
    "bill_type" TEXT NOT NULL,
    "fingerprint" TEXT,
    "bill_no" TEXT,
    "amount" TEXT,
    "tax" TEXT,
    "seller" TEXT,
    "buyer" TEXT,
    "bill_date" TEXT,
    "verify_level" TEXT DEFAULT 'none',
    "verify_result" TEXT DEFAULT 'unknown',
    "duplicate_of" TEXT,
    "raw_text" TEXT,
    "fields_json" TEXT,
    "source_form" TEXT,
    "source_id" INTEGER DEFAULT 0,
    "created_by" TEXT,
    "created_at" TEXT,
    "seller_code" TEXT,
    "buyer_code" TEXT,
    "tax_excl" TEXT,
    "rate" TEXT,
    "verify_report" TEXT
);


CREATE TABLE IF NOT EXISTS "bookmarks" (
    "id" INTEGER PRIMARY KEY,
    "user_name" TEXT,
    "name" TEXT,
    "url" TEXT,
    "icon" TEXT,
    "app_code" TEXT,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "cache_keys" (
    "cache_key" TEXT PRIMARY KEY,
    "ttl_seconds" INTEGER DEFAULT 300,
    "hit_count" INTEGER DEFAULT 0,
    "miss_count" INTEGER DEFAULT 0,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "change_impact" (
    "file" TEXT PRIMARY KEY,
    "affects_modules" TEXT,
    "risk" TEXT DEFAULT 'low',
    "note" TEXT
);


CREATE TABLE IF NOT EXISTS "change_packages" (
    "id" INTEGER PRIMARY KEY,
    "name" TEXT NOT NULL,
    "description" TEXT DEFAULT '',
    "target_engine" TEXT DEFAULT 'zhiwei',
    "sql_forward" TEXT NOT NULL,
    "sql_rollback" TEXT DEFAULT '',
    "status" TEXT DEFAULT 'dev',
    "backup_file" TEXT DEFAULT '',
    "created_by" TEXT DEFAULT '',
    "promoted_by" TEXT DEFAULT '',
    "promoted_at" TEXT,
    "rolled_back_by" TEXT DEFAULT '',
    "rolled_back_at" TEXT,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "chat2api_sessions" (
    "id" INTEGER PRIMARY KEY,
    "name" TEXT NOT NULL,
    "port" INTEGER DEFAULT 0 NOT NULL,
    "token" TEXT DEFAULT '',
    "cookies" TEXT DEFAULT '',
    "status" TEXT DEFAULT 'untested',
    "enabled" INTEGER DEFAULT 0,
    "note" TEXT DEFAULT '',
    "created_at" TEXT,
    "updated_at" TEXT
);


CREATE TABLE IF NOT EXISTS "clean_rule" (
    "id" INTEGER PRIMARY KEY,
    "name" TEXT DEFAULT '',
    "scope_table" TEXT DEFAULT '',
    "field" TEXT NOT NULL,
    "op" TEXT NOT NULL,
    "pattern" TEXT DEFAULT '',
    "replacement" TEXT DEFAULT '',
    "enabled" INTEGER DEFAULT 1,
    "priority" INTEGER DEFAULT 0,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "code_changelog" (
    "id" INTEGER PRIMARY KEY,
    "file" TEXT,
    "change_type" TEXT,
    "description" TEXT,
    "version" TEXT,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "contract_tpl" (
    "id" INTEGER PRIMARY KEY,
    "tpl_code" TEXT,
    "tpl_name" TEXT,
    "tpl_type" TEXT,
    "fields_json" TEXT,
    "content" TEXT,
    "enabled" INTEGER DEFAULT 1,
    "created_at" TEXT
);


CREATE TABLE IF NOT EXISTS "data_conn_perm" (
    "conn_code" TEXT NOT NULL,
    "user_id" TEXT NOT NULL,
    "level" TEXT NOT NULL,
    PRIMARY KEY ("conn_code", "user_id")
);


CREATE TABLE IF NOT EXISTS "data_lineage" (
    "id" INTEGER PRIMARY KEY,
    "engine" TEXT DEFAULT 'zhiwei',
    "from_type" TEXT NOT NULL,
    "from_id" TEXT NOT NULL,
    "from_name" TEXT DEFAULT '',
    "to_type" TEXT NOT NULL,
    "to_id" TEXT NOT NULL,
    "to_name" TEXT DEFAULT '',
    "relation" TEXT NOT NULL,
    "operator" TEXT DEFAULT 'system',
    "detail" TEXT DEFAULT '',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "from_field" TEXT,
    "to_field" TEXT,
    "run_id" TEXT
);

CREATE INDEX IF NOT EXISTS "idx_lineage_from" ON "data_lineage" (from_type, from_id);
CREATE INDEX IF NOT EXISTS "idx_lineage_to" ON "data_lineage" (to_type, to_id);

CREATE TABLE IF NOT EXISTS "data_quality_score" (
    "entity" TEXT PRIMARY KEY,
    "total_rows" INTEGER,
    "null_pct" REAL,
    "dup_pct" REAL,
    "freshness_hours" REAL,
    "score" REAL,
    "checked_at" TEXT
);


CREATE TABLE IF NOT EXISTS "data_source" (
    "id" INTEGER PRIMARY KEY,
    "code" TEXT NOT NULL,
    "name" TEXT DEFAULT '',
    "type" TEXT NOT NULL,
    "driver" TEXT NOT NULL,
    "config_ref" TEXT DEFAULT '',
    "auth_type" TEXT DEFAULT 'none',
    "base_url" TEXT DEFAULT '',
    "status" TEXT DEFAULT 'active',
    "last_test_at" TEXT,
    "last_test_result" TEXT DEFAULT '',
    "note" TEXT DEFAULT '',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "updated_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "config_json" TEXT DEFAULT '{}'
);

CREATE INDEX IF NOT EXISTS "idx_ds_code" ON "data_source" (code);

CREATE TABLE IF NOT EXISTS "ddl_change_event" (
    "id" INTEGER PRIMARY KEY,
    "table_name" TEXT NOT NULL,
    "kind" TEXT NOT NULL,
    "detail" TEXT DEFAULT '',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "ddl_snapshot" (
    "table_name" TEXT PRIMARY KEY,
    "columns_json" TEXT DEFAULT '[]',
    "detected_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "dict_meta" (
    "id" INTEGER PRIMARY KEY,
    "dict_key" TEXT NOT NULL,
    "dict_name" TEXT DEFAULT '' NOT NULL,
    "code" TEXT NOT NULL,
    "label" TEXT NOT NULL,
    "sort" INTEGER DEFAULT 0,
    "weight" REAL DEFAULT 1.0,
    "use_count" INTEGER DEFAULT 0,
    "source" TEXT DEFAULT 'seed',
    "enabled" INTEGER DEFAULT 1,
    "remark" TEXT DEFAULT '',
    "created_at" TEXT,
    "updated_at" TEXT,
    "domain" TEXT DEFAULT '',
    "app_code" TEXT DEFAULT '',
    "tab_code" TEXT DEFAULT '',
    "scope" TEXT DEFAULT 'global',
    "owner_entity" TEXT DEFAULT ''
);


CREATE TABLE IF NOT EXISTS "diff_run" (
    "id" INTEGER PRIMARY KEY,
    "task_code" TEXT DEFAULT '',
    "source_table" TEXT DEFAULT '',
    "target_table" TEXT DEFAULT '',
    "pk" TEXT DEFAULT '',
    "inserted" INTEGER DEFAULT 0,
    "updated" INTEGER DEFAULT 0,
    "deleted" INTEGER DEFAULT 0,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "doc_attachment" (
    "id" INTEGER PRIMARY KEY,
    "biz" TEXT,
    "ref_id" INTEGER DEFAULT 0,
    "file_name" TEXT,
    "file_path" TEXT,
    "file_size" INTEGER DEFAULT 0,
    "source" TEXT DEFAULT 'upload',
    "gps" TEXT,
    "scan_code" TEXT,
    "created_by" INTEGER DEFAULT 0,
    "created_name" TEXT,
    "created_at" TEXT,
    "deleted_at" TEXT
);


CREATE TABLE IF NOT EXISTS "doc_borrow" (
    "id" INTEGER PRIMARY KEY,
    "doc_id" INTEGER DEFAULT 0,
    "borrower" TEXT,
    "borrower_id" INTEGER DEFAULT 0,
    "borrow_date" TEXT,
    "due_date" TEXT,
    "return_date" TEXT,
    "status" TEXT DEFAULT 'borrowed',
    "purpose" TEXT,
    "created_by" INTEGER DEFAULT 0,
    "created_name" TEXT,
    "created_at" TEXT,
    "deleted_at" TEXT
);


CREATE TABLE IF NOT EXISTS "doc_category" (
    "id" INTEGER PRIMARY KEY,
    "parent_id" INTEGER DEFAULT 0,
    "name" TEXT,
    "code" TEXT,
    "kind" TEXT,
    "sort" INTEGER DEFAULT 0,
    "created_at" TEXT
);


CREATE TABLE IF NOT EXISTS "doc_comment" (
    "id" INTEGER PRIMARY KEY,
    "biz" TEXT,
    "ref_id" INTEGER DEFAULT 0,
    "rating" INTEGER DEFAULT 5,
    "content" TEXT,
    "created_by" INTEGER DEFAULT 0,
    "created_name" TEXT,
    "created_at" TEXT,
    "deleted_at" TEXT
);


CREATE TABLE IF NOT EXISTS "doc_relation" (
    "id" INTEGER PRIMARY KEY,
    "entry_id" INTEGER DEFAULT 0,
    "rel_type" TEXT,
    "target_type" TEXT,
    "target_id" INTEGER DEFAULT 0,
    "target_code" TEXT,
    "target_label" TEXT,
    "note" TEXT,
    "created_at" TEXT,
    "deleted_at" TEXT
);


CREATE TABLE IF NOT EXISTS "doc_template" (
    "id" INTEGER PRIMARY KEY,
    "code" TEXT,
    "name" TEXT,
    "category_id" INTEGER DEFAULT 0,
    "category_name" TEXT,
    "summary" TEXT,
    "structure" TEXT,
    "content" TEXT,
    "version" TEXT DEFAULT 'v1.0',
    "audit_status" TEXT DEFAULT 'draft',
    "status" TEXT DEFAULT 'draft',
    "usage_count" INTEGER DEFAULT 0,
    "reviewed_by" TEXT,
    "reviewed_at" TEXT,
    "review_opinion" TEXT,
    "final_by" TEXT,
    "final_at" TEXT,
    "final_opinion" TEXT,
    "created_by" INTEGER DEFAULT 0,
    "created_name" TEXT,
    "created_at" TEXT,
    "updated_at" TEXT,
    "deleted_at" TEXT,
    "biz" TEXT DEFAULT ''
);


CREATE TABLE IF NOT EXISTS "doc_trace" (
    "id" INTEGER PRIMARY KEY,
    "biz" TEXT,
    "ref_id" INTEGER DEFAULT 0,
    "step" TEXT,
    "result" TEXT,
    "opinion" TEXT,
    "created_by" INTEGER DEFAULT 0,
    "created_name" TEXT,
    "created_at" TEXT
);


CREATE TABLE IF NOT EXISTS "doc_version" (
    "id" INTEGER PRIMARY KEY,
    "ref_type" TEXT,
    "ref_id" INTEGER DEFAULT 0,
    "version" TEXT,
    "note" TEXT,
    "created_by" INTEGER DEFAULT 0,
    "created_name" TEXT,
    "created_at" TEXT
);


CREATE TABLE IF NOT EXISTS "domain_role_tpl" (
    "id" INTEGER PRIMARY KEY,
    "domain" TEXT NOT NULL,
    "level_code" TEXT NOT NULL,
    "level_name" TEXT NOT NULL,
    "action" TEXT NOT NULL
);


CREATE TABLE IF NOT EXISTS "dq_issue" (
    "id" INTEGER PRIMARY KEY,
    "task_id" INTEGER NOT NULL,
    "run_id" TEXT DEFAULT '',
    "rule_id" INTEGER DEFAULT 0,
    "dimension" TEXT DEFAULT 'validity',
    "rule_type" TEXT DEFAULT '',
    "severity" TEXT DEFAULT 'error',
    "field" TEXT DEFAULT '',
    "row_index" INTEGER DEFAULT '-1',
    "raw_value" TEXT DEFAULT '',
    "detail" TEXT DEFAULT '',
    "status" TEXT DEFAULT 'open',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "updated_at" TEXT DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS "idx_dq_issue_run" ON "dq_issue" (run_id);
CREATE INDEX IF NOT EXISTS "idx_dq_issue_task" ON "dq_issue" (task_id, status);

CREATE TABLE IF NOT EXISTS "dq_rule" (
    "id" INTEGER PRIMARY KEY,
    "task_id" INTEGER NOT NULL,
    "step_id" INTEGER DEFAULT 0,
    "field" TEXT NOT NULL,
    "rule_type" TEXT NOT NULL,
    "threshold" TEXT DEFAULT '',
    "severity" TEXT DEFAULT 'error',
    "enabled" INTEGER DEFAULT 1,
    "note" TEXT DEFAULT '',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "dimension" TEXT DEFAULT 'validity',
    "strength" TEXT DEFAULT 'strong'
);

CREATE INDEX IF NOT EXISTS "idx_dq_task" ON "dq_rule" (task_id);

CREATE TABLE IF NOT EXISTS "employees" (
    "id" INTEGER PRIMARY KEY,
    "emp_no" TEXT,
    "name" TEXT NOT NULL,
    "user_id" INTEGER DEFAULT 0,
    "gender" TEXT DEFAULT '',
    "phone" TEXT DEFAULT '',
    "email" TEXT DEFAULT '',
    "hire_date" TEXT DEFAULT '',
    "status" TEXT DEFAULT 'active',
    "remark" TEXT DEFAULT '',
    "created_by" TEXT DEFAULT '',
    "created_at" TEXT,
    "updated_at" TEXT,
    "id_card" TEXT DEFAULT '',
    "wechat" TEXT DEFAULT '',
    "avatar" TEXT DEFAULT ''
);


CREATE TABLE IF NOT EXISTS "entity_meta" (
    "id" INTEGER PRIMARY KEY,
    "entity" TEXT,
    "name" TEXT,
    "desc_text" TEXT,
    "sub_tables" TEXT DEFAULT '[]',
    "enabled" INTEGER DEFAULT 1,
    "created_by" TEXT,
    "created_at" TEXT,
    "updated_at" TEXT,
    "icon" TEXT DEFAULT '🗃️'
);


CREATE TABLE IF NOT EXISTS "error_aggregation" (
    "error_key" TEXT PRIMARY KEY,
    "error_type" TEXT,
    "module" TEXT,
    "first_seen" TEXT,
    "last_seen" TEXT,
    "count" INTEGER DEFAULT 1,
    "sample" TEXT
);


CREATE TABLE IF NOT EXISTS "etl_backfill" (
    "id" INTEGER PRIMARY KEY,
    "task_code" TEXT NOT NULL,
    "window_start" TEXT NOT NULL,
    "window_end" TEXT NOT NULL,
    "status" TEXT DEFAULT 'pending',
    "rows_in" INTEGER DEFAULT 0,
    "rows_out" INTEGER DEFAULT 0,
    "error" TEXT DEFAULT '',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "finished_at" TEXT
);

CREATE INDEX IF NOT EXISTS "idx_backfill_task" ON "etl_backfill" (task_code);

CREATE TABLE IF NOT EXISTS "etl_checkpoint" (
    "id" INTEGER PRIMARY KEY,
    "task_id" INTEGER NOT NULL,
    "state_key" TEXT NOT NULL,
    "state_value" TEXT DEFAULT '',
    "run_id" TEXT DEFAULT '',
    "updated_at" TEXT DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS "idx_ckpt_task" ON "etl_checkpoint" (task_id);

CREATE TABLE IF NOT EXISTS "etl_concurrency" (
    "scope" TEXT PRIMARY KEY,
    "max_parallel" INTEGER DEFAULT 4 NOT NULL
);


CREATE TABLE IF NOT EXISTS "etl_flow_category" (
    "code" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "icon" TEXT DEFAULT '📁',
    "color" TEXT DEFAULT '#2563eb',
    "sort" INTEGER DEFAULT 0,
    "description" TEXT DEFAULT '',
    "builtin" INTEGER DEFAULT 0,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "updated_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "etl_flow_ref" (
    "task_code" TEXT NOT NULL,
    "category_code" TEXT NOT NULL,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS "idx_flow_ref_cat" ON "etl_flow_ref" (category_code);

CREATE TABLE IF NOT EXISTS "etl_instance" (
    "id" INTEGER PRIMARY KEY,
    "instance_id" TEXT NOT NULL,
    "task_id" INTEGER NOT NULL,
    "scheduled_at" TEXT NOT NULL,
    "trigger_type" TEXT DEFAULT 'cron' NOT NULL,
    "status" TEXT DEFAULT 'pending' NOT NULL,
    "run_id" TEXT DEFAULT '',
    "attempt" INTEGER DEFAULT 0,
    "error" TEXT DEFAULT '',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "updated_at" TEXT DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS "idx_instance_status" ON "etl_instance" (status);

CREATE TABLE IF NOT EXISTS "etl_publish_log" (
    "id" INTEGER PRIMARY KEY,
    "task_code" TEXT NOT NULL,
    "from_version" INTEGER DEFAULT 0,
    "to_version" INTEGER DEFAULT 1,
    "operator" TEXT DEFAULT 'system',
    "note" TEXT DEFAULT '',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "payload_json" TEXT DEFAULT '{}',
    "status" TEXT DEFAULT 'active'
);


CREATE TABLE IF NOT EXISTS "etl_raw_closure_product" (
    "product" TEXT PRIMARY KEY,
    "brand" TEXT,
    "foodname" TEXT,
    "last_change" TEXT
);


CREATE TABLE IF NOT EXISTS "etl_retry_log" (
    "id" INTEGER PRIMARY KEY,
    "instance_id" TEXT NOT NULL,
    "attempt" INTEGER DEFAULT 0,
    "delay_sec" INTEGER DEFAULT 0,
    "error" TEXT DEFAULT '',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "etl_run" (
    "id" INTEGER PRIMARY KEY,
    "run_id" TEXT NOT NULL,
    "task_id" INTEGER NOT NULL,
    "task_version" INTEGER DEFAULT 1,
    "status" TEXT DEFAULT 'running',
    "rows_in" INTEGER DEFAULT 0,
    "rows_out" INTEGER DEFAULT 0,
    "elapsed_ms" INTEGER DEFAULT 0,
    "checkpoint_key" TEXT DEFAULT '',
    "error" TEXT DEFAULT '',
    "started_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "finished_at" TEXT
);

CREATE INDEX IF NOT EXISTS "idx_etl_run_runid" ON "etl_run" (run_id);
CREATE INDEX IF NOT EXISTS "idx_etl_run_task" ON "etl_run" (task_id);

CREATE TABLE IF NOT EXISTS "etl_step" (
    "id" INTEGER PRIMARY KEY,
    "task_id" INTEGER NOT NULL,
    "seq" INTEGER DEFAULT 0 NOT NULL,
    "type" TEXT NOT NULL,
    "name" TEXT DEFAULT '',
    "config_json" TEXT DEFAULT '{}',
    "depends_on" TEXT DEFAULT '[]',
    "enabled" INTEGER DEFAULT 1,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS "idx_etl_step_task" ON "etl_step" (task_id);

CREATE TABLE IF NOT EXISTS "etl_task" (
    "id" INTEGER PRIMARY KEY,
    "code" TEXT NOT NULL,
    "name" TEXT DEFAULT '',
    "source_id" INTEGER DEFAULT 0,
    "trigger_type" TEXT DEFAULT 'manual',
    "cron" TEXT DEFAULT '',
    "status" TEXT DEFAULT 'draft',
    "version" INTEGER DEFAULT 1,
    "owner" TEXT DEFAULT '',
    "note" TEXT DEFAULT '',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "updated_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "schedule_enabled" INTEGER DEFAULT 0,
    "timezone" TEXT DEFAULT 'Asia/Shanghai',
    "max_attempts" INTEGER DEFAULT 1,
    "timeout_sec" INTEGER DEFAULT 300,
    "dq_gate_task" TEXT DEFAULT '',
    "dq_gate_window_min" INTEGER DEFAULT 60,
    "priority" INTEGER DEFAULT 0,
    "log_level" TEXT DEFAULT 'info',
    "retry_delay_sec" INTEGER DEFAULT 0,
    "max_parallel" INTEGER DEFAULT 0,
    "retain_versions" INTEGER DEFAULT 5
);


CREATE TABLE IF NOT EXISTS "etl_task_draft" (
    "id" INTEGER PRIMARY KEY,
    "task_code" TEXT NOT NULL,
    "config_json" TEXT DEFAULT '{}',
    "version" INTEGER DEFAULT 1,
    "status" TEXT DEFAULT 'draft',
    "note" TEXT DEFAULT '',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "updated_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "etl_task_event" (
    "id" INTEGER PRIMARY KEY,
    "task_code" TEXT NOT NULL,
    "instance_id" TEXT DEFAULT '',
    "run_id" TEXT DEFAULT '',
    "step_seq" INTEGER DEFAULT 0,
    "node_type" TEXT DEFAULT '',
    "node_name" TEXT DEFAULT '',
    "event_type" TEXT NOT NULL,
    "level" TEXT DEFAULT 'info',
    "message" TEXT DEFAULT '',
    "detail_json" TEXT DEFAULT '{}',
    "publish_version" INTEGER DEFAULT 0,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS "idx_task_event_run" ON "etl_task_event" (task_code, run_id);
CREATE INDEX IF NOT EXISTS "idx_task_event_type" ON "etl_task_event" (task_code, event_type);

CREATE TABLE IF NOT EXISTS "etl_task_param" (
    "id" INTEGER PRIMARY KEY,
    "task_code" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "value" TEXT DEFAULT '',
    "type" TEXT DEFAULT 'string',
    "description" TEXT DEFAULT '',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "updated_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "event_log" (
    "id" INTEGER PRIMARY KEY,
    "event_type" TEXT NOT NULL,
    "event_sub" TEXT DEFAULT '',
    "entity" TEXT DEFAULT '',
    "entity_id" INTEGER DEFAULT 0,
    "origin" TEXT DEFAULT 'system',
    "intent" TEXT DEFAULT 'data',
    "payload" TEXT DEFAULT '[]',
    "status" TEXT DEFAULT 'pub',
    "consumed_at" TEXT,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "trace_id" TEXT DEFAULT '',
    "context" TEXT DEFAULT '',
    "domain" TEXT DEFAULT '',
    "hot" INTEGER DEFAULT 1
);

CREATE INDEX IF NOT EXISTS "idx_evlog_entity" ON "event_log" (entity, entity_id);
CREATE INDEX IF NOT EXISTS "idx_evlog_status" ON "event_log" (status);
CREATE INDEX IF NOT EXISTS "idx_evlog_type" ON "event_log" (event_type);

CREATE TABLE IF NOT EXISTS "event_sub" (
    "id" INTEGER PRIMARY KEY,
    "event_type" TEXT NOT NULL,
    "handler" TEXT NOT NULL,
    "config_json" TEXT DEFAULT '[]',
    "priority" INTEGER DEFAULT 0,
    "enabled" INTEGER DEFAULT 1,
    "last_run" TEXT,
    "run_count" INTEGER DEFAULT 0,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "expiry_notify" (
    "id" INTEGER PRIMARY KEY,
    "expiry_id" INTEGER NOT NULL,
    "channel" TEXT DEFAULT 'im',
    "notify_at" TEXT
);


CREATE TABLE IF NOT EXISTS "expiry_track" (
    "id" INTEGER PRIMARY KEY,
    "etype" TEXT NOT NULL,
    "subject" TEXT NOT NULL,
    "entity_ref" TEXT,
    "expiry_date" TEXT NOT NULL,
    "remind_days" INTEGER DEFAULT 30,
    "status" TEXT DEFAULT 'active',
    "created_by" TEXT,
    "created_at" TEXT
);


CREATE TABLE IF NOT EXISTS "export_jobs" (
    "id" INTEGER PRIMARY KEY,
    "format" TEXT,
    "entity" TEXT,
    "filters" TEXT,
    "status" TEXT DEFAULT 'queued',
    "file_path" TEXT,
    "row_count" INTEGER,
    "user_name" TEXT,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "external_inbox" (
    "id" INTEGER PRIMARY KEY,
    "source_system" TEXT NOT NULL,
    "target_module" TEXT DEFAULT 'materials',
    "payload" TEXT NOT NULL,
    "summary" TEXT DEFAULT '',
    "status" TEXT DEFAULT 'received',
    "note" TEXT DEFAULT '',
    "confirmed_by" TEXT DEFAULT '',
    "confirmed_at" TEXT,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "feature_flags" (
    "id" INTEGER PRIMARY KEY,
    "flag_key" TEXT,
    "description" TEXT,
    "enabled" INTEGER DEFAULT 0,
    "rollout_pct" INTEGER DEFAULT 0,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "feature_meta" (
    "id" INTEGER PRIMARY KEY,
    "code" TEXT,
    "name" TEXT NOT NULL,
    "desc_text" TEXT DEFAULT '',
    "sub_items" TEXT DEFAULT '[]',
    "domain" TEXT DEFAULT '系统',
    "status" TEXT DEFAULT '规划',
    "improvements" TEXT DEFAULT '',
    "changelog" TEXT DEFAULT '',
    "updated_by" TEXT DEFAULT '',
    "created_by" TEXT DEFAULT '',
    "created_at" TEXT,
    "updated_at" TEXT
);


CREATE TABLE IF NOT EXISTS "feature_point" (
    "code" TEXT PRIMARY KEY,
    "name" TEXT DEFAULT '',
    "module" TEXT DEFAULT '',
    "enabled" INTEGER DEFAULT 1
);


CREATE TABLE IF NOT EXISTS "field_mappings" (
    "id" INTEGER PRIMARY KEY,
    "source" TEXT NOT NULL,
    "source_desc" TEXT DEFAULT '',
    "target_table" TEXT NOT NULL,
    "target_field" TEXT NOT NULL,
    "confidence" INTEGER DEFAULT 0,
    "note" TEXT DEFAULT '',
    "status" TEXT DEFAULT 'proposed',
    "contract_id" INTEGER DEFAULT 0,
    "confirmed_by" TEXT DEFAULT '',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "confirmed_at" TEXT
);


CREATE TABLE IF NOT EXISTS "field_meta" (
    "id" INTEGER PRIMARY KEY,
    "entity" TEXT NOT NULL,
    "field" TEXT NOT NULL,
    "label" TEXT NOT NULL,
    "ftype" TEXT DEFAULT 'text',
    "dict_key" TEXT DEFAULT '',
    "required" INTEGER DEFAULT 0,
    "mask" INTEGER DEFAULT 0,
    "sort" INTEGER DEFAULT 0,
    "enabled" INTEGER DEFAULT 1,
    "created_at" TEXT,
    "updated_at" TEXT,
    "domain" TEXT DEFAULT '',
    "app_code" TEXT DEFAULT '',
    "tab_code" TEXT DEFAULT '',
    "fd_desc" TEXT,
    "f_len" INTEGER,
    "is_unique" INTEGER DEFAULT 0,
    "is_code" INTEGER DEFAULT 0
);


CREATE TABLE IF NOT EXISTS "flow_defs" (
    "id" INTEGER PRIMARY KEY,
    "name" TEXT NOT NULL,
    "biz_type" TEXT DEFAULT '' NOT NULL,
    "description" TEXT DEFAULT '',
    "enabled" INTEGER DEFAULT 1,
    "created_by" TEXT DEFAULT '',
    "created_at" TEXT,
    "updated_at" TEXT
);


CREATE TABLE IF NOT EXISTS "flow_edges" (
    "id" INTEGER PRIMARY KEY,
    "flow_id" INTEGER NOT NULL,
    "from_node" INTEGER NOT NULL,
    "to_node" INTEGER NOT NULL,
    "condition_json" TEXT,
    "priority" INTEGER DEFAULT 0,
    "created_at" TEXT
);


CREATE TABLE IF NOT EXISTS "flow_form_data" (
    "id" INTEGER PRIMARY KEY,
    "instance_id" INTEGER NOT NULL,
    "node_id" INTEGER NOT NULL,
    "step" INTEGER,
    "form_code" TEXT NOT NULL,
    "data_json" TEXT,
    "submitted_by" TEXT,
    "submitted_at" TEXT,
    "updated_at" TEXT
);


CREATE TABLE IF NOT EXISTS "flow_instances" (
    "id" INTEGER PRIMARY KEY,
    "flow_id" INTEGER NOT NULL,
    "biz_type" TEXT DEFAULT '' NOT NULL,
    "biz_id" INTEGER DEFAULT 0 NOT NULL,
    "biz_code" TEXT DEFAULT '',
    "current_step" INTEGER DEFAULT 1 NOT NULL,
    "status" TEXT DEFAULT 'pending' NOT NULL,
    "created_by" TEXT DEFAULT '',
    "created_at" TEXT,
    "updated_at" TEXT,
    "active_nodes" TEXT,
    "orig_biz" TEXT,
    "timeout_at" TEXT,
    "transferred_from" TEXT,
    "assignee_overrides" TEXT
);


CREATE TABLE IF NOT EXISTS "flow_logs" (
    "id" INTEGER PRIMARY KEY,
    "instance_id" INTEGER NOT NULL,
    "step" INTEGER NOT NULL,
    "role_key" TEXT DEFAULT '',
    "actor" TEXT DEFAULT '',
    "action" TEXT DEFAULT 'approve' NOT NULL,
    "comment" TEXT DEFAULT '',
    "created_at" TEXT,
    "seal" TEXT
);


CREATE TABLE IF NOT EXISTS "flow_nodes" (
    "id" INTEGER PRIMARY KEY,
    "flow_id" INTEGER NOT NULL,
    "step" INTEGER DEFAULT 1 NOT NULL,
    "role_key" TEXT DEFAULT 'reviewer' NOT NULL,
    "node_name" TEXT NOT NULL,
    "note" TEXT DEFAULT '',
    "created_at" TEXT,
    "edit_fields" TEXT,
    "readonly_fields" TEXT,
    "hidden_fields" TEXT,
    "node_type" TEXT DEFAULT 'approve',
    "mode" TEXT DEFAULT 'single',
    "assignees" TEXT,
    "timeout_hours" INTEGER DEFAULT 0,
    "x" INTEGER DEFAULT 0,
    "y" INTEGER DEFAULT 0,
    "api_config" TEXT,
    "skip_rules" TEXT,
    "agent_mode" TEXT DEFAULT 'suggest',
    "node_script" TEXT,
    "ai_kit" TEXT,
    "form_code" TEXT
);


CREATE TABLE IF NOT EXISTS "flow_tokens" (
    "id" INTEGER PRIMARY KEY,
    "token" TEXT NOT NULL,
    "instance_id" INTEGER NOT NULL,
    "action" TEXT NOT NULL,
    "step" INTEGER NOT NULL,
    "expires_at" TEXT NOT NULL,
    "used_at" TEXT,
    "created_by" TEXT,
    "created_at" TEXT
);


CREATE TABLE IF NOT EXISTS "form_comments" (
    "id" INTEGER PRIMARY KEY,
    "form_code" TEXT DEFAULT '' NOT NULL,
    "record_id" INTEGER DEFAULT 0 NOT NULL,
    "parent_id" INTEGER DEFAULT 0 NOT NULL,
    "rating" INTEGER DEFAULT 0 NOT NULL,
    "content" TEXT DEFAULT '' NOT NULL,
    "created_by" TEXT DEFAULT '' NOT NULL,
    "created_at" TEXT
);


CREATE TABLE IF NOT EXISTS "form_defs" (
    "id" INTEGER PRIMARY KEY,
    "code" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "entity" TEXT NOT NULL,
    "layout" TEXT DEFAULT '[]' NOT NULL,
    "submit_label" TEXT DEFAULT '保存' NOT NULL,
    "list_fields" TEXT DEFAULT '[]' NOT NULL,
    "enabled" INTEGER DEFAULT 1,
    "created_by" TEXT DEFAULT '',
    "created_at" TEXT,
    "updated_at" TEXT,
    "sub_tables" TEXT DEFAULT '[]',
    "code_format" TEXT DEFAULT '{}',
    "domain" TEXT DEFAULT '',
    "app_code" TEXT DEFAULT '',
    "tab_code" TEXT DEFAULT '',
    "flow_id" INTEGER DEFAULT 0,
    "print_config" TEXT DEFAULT '{}' NOT NULL,
    "design_mode" TEXT DEFAULT 'entry',
    "published" INTEGER DEFAULT 0
);


CREATE TABLE IF NOT EXISTS "generic_records" (
    "id" INTEGER PRIMARY KEY,
    "entity" TEXT NOT NULL,
    "data_json" TEXT DEFAULT '{}' NOT NULL,
    "created_by" TEXT DEFAULT '',
    "created_at" TEXT,
    "updated_at" TEXT
);


CREATE TABLE IF NOT EXISTS "glossary" (
    "term" TEXT PRIMARY KEY,
    "definition" TEXT,
    "domain" TEXT,
    "related_terms" TEXT
);


CREATE TABLE IF NOT EXISTS "health_checks" (
    "id" INTEGER PRIMARY KEY,
    "level" TEXT,
    "name" TEXT,
    "status" TEXT,
    "ms" INTEGER,
    "detail" TEXT,
    "checked_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "hotkeys" (
    "key" TEXT PRIMARY KEY,
    "label" TEXT,
    "action" TEXT,
    "scope" TEXT DEFAULT 'global'
);


CREATE TABLE IF NOT EXISTS "import_templates" (
    "id" INTEGER PRIMARY KEY,
    "name" TEXT,
    "entity" TEXT,
    "mapping" TEXT,
    "sample_url" TEXT,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "ingest_endpoint" (
    "code" TEXT PRIMARY KEY,
    "name" TEXT DEFAULT '',
    "target_table" TEXT DEFAULT '',
    "token_hash" TEXT NOT NULL,
    "enabled" INTEGER DEFAULT 1,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "ingest_message" (
    "id" INTEGER PRIMARY KEY,
    "endpoint_code" TEXT NOT NULL,
    "payload_json" TEXT DEFAULT '{}',
    "status" TEXT DEFAULT 'pending',
    "run_id" TEXT DEFAULT '',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "processed_at" TEXT
);

CREATE INDEX IF NOT EXISTS "idx_ingest_status" ON "ingest_message" (status, id);

CREATE TABLE IF NOT EXISTS "integration_contracts" (
    "id" INTEGER PRIMARY KEY,
    "source_name" TEXT NOT NULL,
    "doc_type" TEXT DEFAULT 'openapi',
    "doc_summary" TEXT DEFAULT '',
    "contract" TEXT NOT NULL,
    "adaptor_code" TEXT DEFAULT '',
    "status" TEXT DEFAULT 'draft',
    "raw_db" TEXT DEFAULT '',
    "created_by" TEXT DEFAULT '',
    "confirmed_by" TEXT DEFAULT '',
    "confirmed_at" TEXT,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "direction" TEXT DEFAULT 'in'
);


CREATE TABLE IF NOT EXISTS "integration_runs" (
    "id" INTEGER PRIMARY KEY,
    "contract_id" INTEGER NOT NULL,
    "status" TEXT DEFAULT 'ok',
    "rows" INTEGER DEFAULT 0,
    "endpoint" TEXT DEFAULT '',
    "error" TEXT DEFAULT '',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "intent_map" (
    "id" INTEGER PRIMARY KEY,
    "doc_type" TEXT,
    "label" TEXT,
    "actions_json" TEXT,
    "enabled" INTEGER DEFAULT 1,
    "created_at" TEXT
);


CREATE TABLE IF NOT EXISTS "ip_reputation" (
    "ip" TEXT PRIMARY KEY,
    "score" INTEGER DEFAULT 0,
    "fail_count" INTEGER DEFAULT 0,
    "blocked" INTEGER DEFAULT 0,
    "note" TEXT,
    "updated_at" TEXT
);


CREATE TABLE IF NOT EXISTS "kb_attachment" (
    "id" INTEGER PRIMARY KEY,
    "biz" TEXT,
    "ref_id" INTEGER DEFAULT 0,
    "file_name" TEXT,
    "file_path" TEXT,
    "file_size" INTEGER DEFAULT 0,
    "source" TEXT DEFAULT 'upload',
    "gps" TEXT,
    "scan_code" TEXT,
    "created_by" INTEGER DEFAULT 0,
    "created_name" TEXT,
    "created_at" TEXT,
    "deleted_at" TEXT
);


CREATE TABLE IF NOT EXISTS "kb_category" (
    "id" INTEGER PRIMARY KEY,
    "parent_id" INTEGER DEFAULT 0,
    "name" TEXT,
    "code" TEXT,
    "kind" TEXT,
    "sort" INTEGER DEFAULT 0,
    "created_at" TEXT
);


CREATE TABLE IF NOT EXISTS "kb_comment" (
    "id" INTEGER PRIMARY KEY,
    "biz" TEXT,
    "ref_id" INTEGER DEFAULT 0,
    "rating" INTEGER DEFAULT 5,
    "content" TEXT,
    "created_by" INTEGER DEFAULT 0,
    "created_name" TEXT,
    "created_at" TEXT,
    "deleted_at" TEXT
);


CREATE TABLE IF NOT EXISTS "kb_docs" (
    "id" INTEGER PRIMARY KEY,
    "dtype" TEXT NOT NULL,
    "source" TEXT NOT NULL,
    "biz_id" INTEGER DEFAULT 0,
    "title" TEXT,
    "content" TEXT,
    "fts" TEXT,
    "weight" REAL DEFAULT 1.0,
    "used_count" INTEGER DEFAULT 0,
    "created_at" TEXT,
    "updated_at" TEXT
);


CREATE TABLE IF NOT EXISTS "kb_draft" (
    "id" INTEGER PRIMARY KEY,
    "title" TEXT,
    "content" TEXT,
    "category_id" INTEGER DEFAULT 0,
    "category_code" TEXT,
    "category_name" TEXT,
    "tags" TEXT,
    "source_biz" TEXT,
    "source_id" INTEGER DEFAULT 0,
    "source_title" TEXT,
    "source_ref" TEXT,
    "status" TEXT DEFAULT 'draft',
    "submitter_id" INTEGER DEFAULT 0,
    "submitter_name" TEXT,
    "submitted_at" TEXT,
    "reviewed_by" TEXT,
    "reviewed_at" TEXT,
    "review_opinion" TEXT,
    "kb_entry_id" INTEGER DEFAULT 0,
    "created_by" INTEGER DEFAULT 0,
    "created_name" TEXT,
    "created_at" TEXT,
    "updated_at" TEXT,
    "deleted_at" TEXT
);


CREATE TABLE IF NOT EXISTS "kb_entry" (
    "id" INTEGER PRIMARY KEY,
    "code" TEXT,
    "title" TEXT,
    "category_id" INTEGER DEFAULT 0,
    "category_code" TEXT,
    "category_name" TEXT,
    "type" TEXT,
    "content" TEXT,
    "tags" TEXT,
    "author" TEXT,
    "source" TEXT,
    "audit_status" TEXT DEFAULT 'draft',
    "status" TEXT DEFAULT 'draft',
    "created_by" INTEGER DEFAULT 0,
    "created_name" TEXT,
    "created_at" TEXT,
    "updated_at" TEXT,
    "reviewed_at" TEXT,
    "reviewed_by" TEXT,
    "review_opinion" TEXT,
    "finaled_at" TEXT,
    "final_by" TEXT,
    "final_opinion" TEXT,
    "archived_at" TEXT,
    "deleted_at" TEXT
);


CREATE TABLE IF NOT EXISTS "kb_entry_version" (
    "id" INTEGER PRIMARY KEY,
    "entry_id" INTEGER DEFAULT 0,
    "version" TEXT,
    "title" TEXT,
    "content" TEXT,
    "change_note" TEXT,
    "created_by" INTEGER DEFAULT 0,
    "created_name" TEXT,
    "created_at" TEXT
);


CREATE TABLE IF NOT EXISTS "kb_lineage" (
    "id" INTEGER PRIMARY KEY,
    "from_biz" TEXT,
    "from_id" INTEGER DEFAULT 0,
    "to_biz" TEXT,
    "to_id" INTEGER DEFAULT 0,
    "relation" TEXT DEFAULT 'related',
    "weight" REAL DEFAULT 1,
    "note" TEXT,
    "created_at" TEXT
);


CREATE TABLE IF NOT EXISTS "kb_relation" (
    "id" INTEGER PRIMARY KEY,
    "entry_id" INTEGER DEFAULT 0,
    "rel_type" TEXT,
    "target_type" TEXT,
    "target_id" INTEGER DEFAULT 0,
    "target_code" TEXT,
    "target_label" TEXT,
    "note" TEXT,
    "created_at" TEXT,
    "deleted_at" TEXT
);


CREATE TABLE IF NOT EXISTS "kb_trace" (
    "id" INTEGER PRIMARY KEY,
    "biz" TEXT,
    "ref_id" INTEGER DEFAULT 0,
    "step" TEXT,
    "result" TEXT,
    "opinion" TEXT,
    "created_by" INTEGER DEFAULT 0,
    "created_name" TEXT,
    "created_at" TEXT
);


CREATE TABLE IF NOT EXISTS "login_attempts" (
    "user_name" TEXT,
    "ip" TEXT,
    "success" INTEGER DEFAULT 0,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "reason" TEXT DEFAULT ''
);


CREATE TABLE IF NOT EXISTS "login_devices" (
    "id" INTEGER PRIMARY KEY,
    "user_id" INTEGER,
    "device_hash" TEXT,
    "ua" TEXT,
    "last_ip" TEXT,
    "first_seen" TEXT,
    "last_seen" TEXT,
    "trusted" INTEGER DEFAULT 0
);


CREATE TABLE IF NOT EXISTS "master_data" (
    "id" INTEGER PRIMARY KEY,
    "category" TEXT NOT NULL,
    "code" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "status" TEXT DEFAULT 'draft',
    "version" INTEGER DEFAULT 1,
    "owner" TEXT DEFAULT '',
    "attrs" TEXT DEFAULT '{}',
    "history" TEXT DEFAULT '[]',
    "created_by" TEXT DEFAULT '',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "updated_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "active_at" TEXT,
    "retired_at" TEXT,
    "category_code" TEXT
);


CREATE TABLE IF NOT EXISTS "mcp_app" (
    "code" TEXT PRIMARY KEY,
    "name" TEXT NOT NULL,
    "token_hash" TEXT NOT NULL,
    "api_codes" TEXT DEFAULT '[]',
    "expires_at" TEXT,
    "status" TEXT DEFAULT 'active',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "meta_capability" (
    "id" INTEGER PRIMARY KEY,
    "code" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "cap_type" TEXT DEFAULT 'data',
    "auto_type" TEXT DEFAULT '',
    "entity_code" TEXT DEFAULT '',
    "domain" TEXT DEFAULT '',
    "app_code" TEXT DEFAULT '',
    "tabs_json" TEXT DEFAULT '[]',
    "fingerprint" TEXT DEFAULT '',
    "use_count" INTEGER DEFAULT 0,
    "last_used" TEXT,
    "adopt_rate" REAL DEFAULT 0.0,
    "weight" REAL DEFAULT 1.0,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "updated_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "fields_json" TEXT DEFAULT '[]',
    "sec_fields" TEXT DEFAULT '[]',
    "last_emerged" TEXT
);

CREATE INDEX IF NOT EXISTS "idx_mtd_cap_app" ON "meta_capability" (app_code);
CREATE INDEX IF NOT EXISTS "idx_mtd_cap_type" ON "meta_capability" (cap_type);

CREATE TABLE IF NOT EXISTS "meta_entity" (
    "id" INTEGER PRIMARY KEY,
    "code" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "domain" TEXT DEFAULT '',
    "app_code" TEXT DEFAULT '',
    "tab_code" TEXT DEFAULT '',
    "source_table" TEXT DEFAULT '',
    "source_type" TEXT DEFAULT 'record',
    "note" TEXT DEFAULT '',
    "use_count" INTEGER DEFAULT 0,
    "last_used" TEXT,
    "weight" REAL DEFAULT 1.0,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "updated_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "fields_json" TEXT DEFAULT '[]'
);

CREATE INDEX IF NOT EXISTS "idx_mtd_ent_domain" ON "meta_entity" (domain);
CREATE INDEX IF NOT EXISTS "idx_mtd_ent_weight" ON "meta_entity" (weight DESC);

CREATE TABLE IF NOT EXISTS "meta_event" (
    "id" INTEGER PRIMARY KEY,
    "event_type" TEXT NOT NULL,
    "name" TEXT DEFAULT '',
    "category" TEXT DEFAULT 'data',
    "description" TEXT DEFAULT '',
    "domain" TEXT DEFAULT '',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "meta_permission" (
    "id" INTEGER PRIMARY KEY,
    "code" TEXT NOT NULL,
    "scope" TEXT DEFAULT 'app',
    "target_type" TEXT DEFAULT '*',
    "target" TEXT DEFAULT '',
    "mode" TEXT DEFAULT 'read',
    "domain" TEXT DEFAULT '',
    "app_code" TEXT DEFAULT '',
    "tab_no" TEXT DEFAULT '',
    "enabled" INTEGER DEFAULT 1,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "meta_relation" (
    "id" INTEGER PRIMARY KEY,
    "from_entity" TEXT NOT NULL,
    "to_entity" TEXT NOT NULL,
    "relation_type" TEXT DEFAULT 'related',
    "strength" REAL DEFAULT 1.0,
    "source" TEXT DEFAULT 'manual',
    "domain" TEXT DEFAULT '',
    "note" TEXT DEFAULT '',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS "idx_mrel_from" ON "meta_relation" (from_entity);
CREATE INDEX IF NOT EXISTS "idx_mrel_to" ON "meta_relation" (to_entity);

CREATE TABLE IF NOT EXISTS "model_pool" (
    "id" INTEGER PRIMARY KEY,
    "mtype" TEXT DEFAULT 'llm' NOT NULL,
    "name" TEXT NOT NULL,
    "provider" TEXT DEFAULT 'openai_compat',
    "base_url" TEXT,
    "api_key" TEXT,
    "model" TEXT,
    "temperature" TEXT DEFAULT '0.7',
    "max_tokens" INTEGER DEFAULT 4096,
    "max_input" INTEGER DEFAULT 32768,
    "timeout" INTEGER DEFAULT 35,
    "tier" TEXT DEFAULT 'standard',
    "status" TEXT DEFAULT 'untested',
    "latency_ms" INTEGER DEFAULT 0,
    "enabled" INTEGER DEFAULT 0,
    "priority" INTEGER DEFAULT 0,
    "created_at" TEXT,
    "updated_at" TEXT,
    "role" TEXT DEFAULT '智能对话',
    "required" INTEGER DEFAULT 0,
    "usage" TEXT DEFAULT '',
    "supplier" TEXT DEFAULT '',
    "vision_support" INTEGER DEFAULT 0,
    "r1_mode" INTEGER DEFAULT 0,
    "context_window" INTEGER DEFAULT 32768,
    "last_ok" TEXT DEFAULT '',
    "weight" INTEGER DEFAULT 0
);


CREATE TABLE IF NOT EXISTS "module_deps" (
    "module" TEXT NOT NULL,
    "depends_on" TEXT NOT NULL,
    "dep_type" TEXT DEFAULT 'requires',
    PRIMARY KEY ("module", "depends_on")
);


CREATE TABLE IF NOT EXISTS "notify_channels" (
    "channel" TEXT PRIMARY KEY,
    "label" TEXT,
    "config" TEXT,
    "enabled" INTEGER DEFAULT 0
);


CREATE TABLE IF NOT EXISTS "notify_prefs" (
    "user_name" TEXT NOT NULL,
    "event_type" TEXT NOT NULL,
    "channel" TEXT NOT NULL,
    "enabled" INTEGER DEFAULT 1,
    PRIMARY KEY ("user_name", "event_type", "channel")
);


CREATE TABLE IF NOT EXISTS "ontology_attr_tpl" (
    "id" INTEGER PRIMARY KEY,
    "ontology_id" INTEGER NOT NULL,
    "domain" TEXT DEFAULT '',
    "attr_key" TEXT NOT NULL,
    "attr_label" TEXT NOT NULL,
    "attr_type" TEXT DEFAULT 'text',
    "required" INTEGER DEFAULT 0,
    "sort" INTEGER DEFAULT 0
);


CREATE TABLE IF NOT EXISTS "ontology_defs" (
    "id" INTEGER PRIMARY KEY,
    "code" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "description" TEXT DEFAULT '',
    "icon" TEXT DEFAULT '🧬',
    "domain" TEXT DEFAULT '',
    "enabled" INTEGER DEFAULT 1,
    "created_by" TEXT DEFAULT '',
    "created_at" TEXT,
    "updated_at" TEXT,
    "viewable" TEXT DEFAULT '[]'
);


CREATE TABLE IF NOT EXISTS "ontology_nodes" (
    "id" INTEGER PRIMARY KEY,
    "ontology_id" INTEGER NOT NULL,
    "parent_id" INTEGER DEFAULT 0,
    "code" TEXT DEFAULT '',
    "name" TEXT NOT NULL,
    "description" TEXT DEFAULT '',
    "icon" TEXT DEFAULT '',
    "color" TEXT DEFAULT '',
    "attrs_json" TEXT DEFAULT '{}',
    "sort" INTEGER DEFAULT 0,
    "status" TEXT DEFAULT 'N',
    "created_by" TEXT DEFAULT '',
    "created_at" TEXT,
    "updated_at" TEXT
);


CREATE TABLE IF NOT EXISTS "op_log_config" (
    "module" TEXT PRIMARY KEY,
    "enabled" INTEGER DEFAULT 1,
    "note" TEXT DEFAULT ''
);


CREATE TABLE IF NOT EXISTS "operation_log" (
    "id" INTEGER PRIMARY KEY,
    "user_name" TEXT DEFAULT '',
    "action" TEXT DEFAULT 'view',
    "module" TEXT DEFAULT '',
    "entity" TEXT DEFAULT '',
    "entity_id" INTEGER DEFAULT 0,
    "detail" TEXT DEFAULT '',
    "ip" TEXT DEFAULT '',
    "app_code" TEXT DEFAULT '',
    "domain" TEXT DEFAULT '',
    "elapsed_ms" INTEGER DEFAULT 0,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "sensitivity" TEXT DEFAULT 'normal',
    "operation_id" TEXT DEFAULT '',
    "old_value" TEXT DEFAULT '',
    "new_value" TEXT DEFAULT '',
    "retention_days" INTEGER DEFAULT 365
);


CREATE TABLE IF NOT EXISTS "org_roles" (
    "id" INTEGER PRIMARY KEY,
    "org_id" INTEGER NOT NULL,
    "role_code" TEXT NOT NULL,
    "role_name" TEXT NOT NULL,
    "role_type" TEXT DEFAULT 'flow',
    "domain" TEXT DEFAULT '',
    "sort" INTEGER DEFAULT 0,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "action" TEXT DEFAULT ''
);


CREATE TABLE IF NOT EXISTS "orgs" (
    "id" INTEGER PRIMARY KEY,
    "code" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "parent_id" INTEGER DEFAULT 0,
    "org_type" TEXT NOT NULL,
    "company_id" INTEGER DEFAULT 0,
    "domains" TEXT DEFAULT '',
    "sort" INTEGER DEFAULT 0,
    "status" TEXT DEFAULT 'active',
    "note" TEXT DEFAULT '',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS "idx_orgs_company" ON "orgs" (company_id);
CREATE INDEX IF NOT EXISTS "idx_orgs_parent" ON "orgs" (parent_id);

CREATE TABLE IF NOT EXISTS "out_contracts" (
    "id" INTEGER PRIMARY KEY,
    "code" TEXT,
    "name" TEXT,
    "source" TEXT,
    "field_mapping" TEXT,
    "auth_type" TEXT DEFAULT 'key',
    "api_keys" TEXT,
    "enabled" INTEGER DEFAULT 1,
    "note" TEXT,
    "created_at" TEXT,
    "updated_at" TEXT
);


CREATE TABLE IF NOT EXISTS "perf_baseline" (
    "metric" TEXT PRIMARY KEY,
    "p50" REAL,
    "p95" REAL,
    "p99" REAL,
    "sample_count" INTEGER,
    "updated_at" TEXT
);


CREATE TABLE IF NOT EXISTS "perf_regression" (
    "id" INTEGER PRIMARY KEY,
    "test_name" TEXT,
    "baseline_ms" REAL,
    "current_ms" REAL,
    "change_pct" REAL,
    "status" TEXT,
    "checked_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "perm_matrix_view" (
    "role_code" TEXT NOT NULL,
    "app_code" TEXT NOT NULL,
    "tab_no" TEXT NOT NULL,
    "mode" TEXT,
    PRIMARY KEY ("role_code", "app_code", "tab_no")
);


CREATE TABLE IF NOT EXISTS "perm_rules" (
    "id" INTEGER PRIMARY KEY,
    "obj_type" TEXT NOT NULL,
    "obj_key" TEXT NOT NULL,
    "entity" TEXT DEFAULT '' NOT NULL,
    "roles" TEXT DEFAULT '' NOT NULL,
    "mode" TEXT DEFAULT 'write' NOT NULL,
    "enabled" INTEGER DEFAULT 1,
    "created_by" TEXT DEFAULT '',
    "created_at" TEXT,
    "updated_at" TEXT
);


CREATE TABLE IF NOT EXISTS "plugin_registry" (
    "name" TEXT PRIMARY KEY,
    "version" TEXT,
    "enabled" INTEGER DEFAULT 1,
    "config" TEXT DEFAULT '{}',
    "hooks" TEXT DEFAULT '[]',
    "installed_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "portal_apps" (
    "id" INTEGER PRIMARY KEY,
    "code" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "icon" TEXT DEFAULT '📦',
    "url" TEXT NOT NULL,
    "engine" TEXT DEFAULT 'zhiwei',
    "category" TEXT DEFAULT '研发',
    "roles" TEXT DEFAULT 'admin',
    "sort" INTEGER DEFAULT 0,
    "hotkey" TEXT DEFAULT '',
    "domain" TEXT DEFAULT '基础域'
);


CREATE TABLE IF NOT EXISTS "portal_users" (
    "id" INTEGER PRIMARY KEY,
    "username" TEXT NOT NULL,
    "password" TEXT NOT NULL,
    "role" TEXT DEFAULT 'user',
    "display" TEXT DEFAULT '',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "totp_secret" TEXT,
    "totp_enabled" INTEGER DEFAULT 0,
    "status" TEXT DEFAULT 'active',
    "leave_until" TEXT
);


CREATE TABLE IF NOT EXISTS "prediction_models" (
    "id" INTEGER PRIMARY KEY,
    "name" TEXT,
    "entity" TEXT,
    "model_type" TEXT,
    "params" TEXT,
    "accuracy" REAL,
    "trained_at" TEXT
);


CREATE TABLE IF NOT EXISTS "prompt_defs" (
    "id" INTEGER PRIMARY KEY,
    "pkey" TEXT NOT NULL,
    "name" TEXT DEFAULT '' NOT NULL,
    "scene" TEXT DEFAULT '' NOT NULL,
    "version" INTEGER DEFAULT 1 NOT NULL,
    "content" TEXT DEFAULT '' NOT NULL,
    "enabled" INTEGER DEFAULT 1 NOT NULL,
    "locked" INTEGER DEFAULT 0 NOT NULL,
    "created_by" TEXT DEFAULT '' NOT NULL,
    "created_at" TEXT DEFAULT '' NOT NULL
);

CREATE INDEX IF NOT EXISTS "idx_prompt_pkey" ON "prompt_defs" (pkey, enabled, version DESC);

CREATE TABLE IF NOT EXISTS "query_log" (
    "id" INTEGER PRIMARY KEY,
    "user_name" TEXT DEFAULT '',
    "action" TEXT DEFAULT 'query',
    "entity" TEXT DEFAULT '',
    "filter_json" TEXT DEFAULT '[]',
    "result_row" INTEGER DEFAULT 0,
    "elapsed_ms" INTEGER DEFAULT 0,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "app_code" TEXT DEFAULT '',
    "tab_code" TEXT DEFAULT '',
    "domain" TEXT DEFAULT ''
);

CREATE INDEX IF NOT EXISTS "idx_ql_entity" ON "query_log" (entity);
CREATE INDEX IF NOT EXISTS "idx_ql_user" ON "query_log" (user_name);

CREATE TABLE IF NOT EXISTS "query_stats" (
    "entity" TEXT PRIMARY KEY,
    "total_queries" INTEGER DEFAULT 0,
    "avg_ms" REAL DEFAULT 0,
    "max_ms" INTEGER DEFAULT 0,
    "last_query_at" TEXT
);


CREATE TABLE IF NOT EXISTS "rate_limit" (
    "ip" TEXT NOT NULL,
    "path" TEXT NOT NULL,
    "minute_bucket" INTEGER NOT NULL,
    "req_count" INTEGER DEFAULT 0,
    PRIMARY KEY ("ip", "path", "minute_bucket")
);


CREATE TABLE IF NOT EXISTS "recent_views" (
    "user_name" TEXT,
    "entity" TEXT,
    "entity_id" INTEGER,
    "title" TEXT,
    "icon" TEXT,
    "app_code" TEXT,
    "viewed_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "recycle_bin" (
    "id" INTEGER PRIMARY KEY,
    "object_type" TEXT NOT NULL,
    "object_code" TEXT NOT NULL,
    "payload_json" TEXT DEFAULT '{}',
    "deleted_by" TEXT DEFAULT 'system',
    "deleted_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "restored_at" TEXT
);


CREATE TABLE IF NOT EXISTS "ref_fallback_hit" (
    "id" INTEGER PRIMARY KEY,
    "tbl" TEXT NOT NULL,
    "reason" TEXT NOT NULL,
    "at" TEXT NOT NULL
);


CREATE TABLE IF NOT EXISTS "release_notes" (
    "version" TEXT PRIMARY KEY,
    "title" TEXT,
    "body" TEXT,
    "released_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "report_meta" (
    "id" INTEGER PRIMARY KEY,
    "name" TEXT NOT NULL,
    "entity" TEXT NOT NULL,
    "cols" TEXT DEFAULT '[]' NOT NULL,
    "group_by" TEXT DEFAULT '' NOT NULL,
    "agg" TEXT DEFAULT 'count' NOT NULL,
    "agg_field" TEXT DEFAULT '' NOT NULL,
    "chart" TEXT DEFAULT 'table' NOT NULL,
    "filters" TEXT DEFAULT '[]' NOT NULL,
    "enabled" INTEGER DEFAULT 1,
    "created_by" TEXT DEFAULT '',
    "created_at" TEXT,
    "updated_at" TEXT,
    "source_type" TEXT DEFAULT '',
    "view_name" TEXT DEFAULT '',
    "sql_text" TEXT DEFAULT '',
    "params" TEXT DEFAULT '',
    "engine" TEXT DEFAULT '',
    "domain" TEXT DEFAULT '',
    "app_code" TEXT DEFAULT '',
    "tab_code" TEXT DEFAULT '',
    "ag_opts" TEXT DEFAULT '{}',
    "data_perm" TEXT DEFAULT '{}'
);


CREATE TABLE IF NOT EXISTS "reports" (
    "id" INTEGER PRIMARY KEY,
    "name" TEXT NOT NULL,
    "description" TEXT DEFAULT '',
    "engine" TEXT DEFAULT 'zhiwei',
    "sql_text" TEXT NOT NULL,
    "columns" TEXT DEFAULT '[]',
    "status" TEXT DEFAULT 'draft',
    "published_api" TEXT DEFAULT '',
    "created_by" TEXT DEFAULT '',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "ag_opts" TEXT DEFAULT '{}'
);


CREATE TABLE IF NOT EXISTS "schema_version" (
    "version" INTEGER PRIMARY KEY,
    "name" TEXT DEFAULT '',
    "description" TEXT DEFAULT '',
    "applied_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "security_alert_config" (
    "id" INTEGER PRIMARY KEY,
    "channel" TEXT,
    "webhook" TEXT,
    "secret" TEXT,
    "enabled" INTEGER DEFAULT 1,
    "note" TEXT,
    "updated_at" TEXT
);


CREATE TABLE IF NOT EXISTS "security_alerts" (
    "id" INTEGER PRIMARY KEY,
    "event_key" TEXT,
    "level" TEXT,
    "title" TEXT,
    "content" TEXT,
    "pushed_at" TEXT
);


CREATE TABLE IF NOT EXISTS "sensitive_ops" (
    "id" INTEGER PRIMARY KEY,
    "user_name" TEXT,
    "action" TEXT,
    "entity" TEXT,
    "entity_id" INTEGER,
    "old_val" TEXT,
    "new_val" TEXT,
    "ip" TEXT,
    "confirmed" INTEGER DEFAULT 0,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "sig_nonces" (
    "nonce" TEXT PRIMARY KEY,
    "used_at" INTEGER
);


CREATE TABLE IF NOT EXISTS "slo_config" (
    "id" INTEGER PRIMARY KEY,
    "scope" TEXT DEFAULT 'task',
    "code" TEXT NOT NULL,
    "target_pct" REAL DEFAULT 90,
    "window_days" INTEGER DEFAULT 7,
    "enabled" INTEGER DEFAULT 1
);


CREATE TABLE IF NOT EXISTS "slow_query_log" (
    "id" INTEGER PRIMARY KEY,
    "sql_text" TEXT,
    "elapsed_ms" INTEGER,
    "rows_affected" INTEGER,
    "called_from" TEXT,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "sso_tickets" (
    "ticket" TEXT PRIMARY KEY,
    "username" TEXT NOT NULL,
    "display" TEXT DEFAULT '',
    "role" TEXT DEFAULT '',
    "engine" TEXT DEFAULT '',
    "target_url" TEXT DEFAULT '',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "consumed" INTEGER DEFAULT 0,
    "expires_at" TEXT
);


CREATE TABLE IF NOT EXISTS "sub_admin" (
    "user_id" TEXT PRIMARY KEY,
    "scope" TEXT DEFAULT ''
);


CREATE TABLE IF NOT EXISTS "sys_config" (
    "id" INTEGER PRIMARY KEY,
    "config_key" TEXT NOT NULL,
    "config_value" TEXT,
    "config_type" TEXT DEFAULT 'string',
    "label" TEXT,
    "category" TEXT DEFAULT 'general',
    "options" TEXT,
    "sort" INTEGER DEFAULT 0,
    "updated_at" TEXT,
    "updated_by" TEXT,
    "scope" TEXT DEFAULT 'platform'
);


CREATE TABLE IF NOT EXISTS "sys_roles" (
    "id" INTEGER PRIMARY KEY,
    "code" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "description" TEXT DEFAULT '',
    "builtin" INTEGER DEFAULT 0,
    "sort" INTEGER DEFAULT 0,
    "created_at" TEXT
);


CREATE TABLE IF NOT EXISTS "table_catalog_snapshot" (
    "id" INTEGER PRIMARY KEY,
    "schema_name" TEXT NOT NULL,
    "table_name" TEXT NOT NULL,
    "column_name" TEXT NOT NULL,
    "data_type" TEXT DEFAULT '',
    "is_nullable" TEXT DEFAULT 'YES',
    "ordinal_position" INTEGER DEFAULT 0,
    "captured_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "task_alert_log" (
    "id" INTEGER PRIMARY KEY,
    "task_code" TEXT DEFAULT '',
    "instance_id" TEXT DEFAULT '',
    "kind" TEXT DEFAULT 'task_failed',
    "detail" TEXT DEFAULT '',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "test_cases" (
    "id" INTEGER PRIMARY KEY,
    "name" TEXT,
    "module" TEXT,
    "status" TEXT DEFAULT 'pending',
    "last_run" TEXT,
    "last_result" TEXT,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "user_orgs" (
    "id" INTEGER PRIMARY KEY,
    "user_id" INTEGER NOT NULL,
    "org_id" INTEGER NOT NULL,
    "role_id" INTEGER DEFAULT 0,
    "is_primary" INTEGER DEFAULT 0,
    "status" TEXT DEFAULT 'active',
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS "idx_user_orgs_org" ON "user_orgs" (org_id);
CREATE INDEX IF NOT EXISTS "idx_user_orgs_user" ON "user_orgs" (user_id);

CREATE TABLE IF NOT EXISTS "user_prefs" (
    "user_name" TEXT NOT NULL,
    "pref_key" TEXT NOT NULL,
    "pref_value" TEXT,
    PRIMARY KEY ("user_name", "pref_key")
);


CREATE TABLE IF NOT EXISTS "user_profile" (
    "user_name" TEXT PRIMARY KEY,
    "pref_domains" TEXT DEFAULT '[]',
    "pref_apps" TEXT DEFAULT '[]',
    "pref_hours" TEXT DEFAULT '[]',
    "learning_curve" REAL DEFAULT 0.5,
    "action_count" INTEGER DEFAULT 0,
    "last_active_at" TEXT,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP,
    "updated_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS "user_roles" (
    "id" INTEGER PRIMARY KEY,
    "user_id" INTEGER NOT NULL,
    "role_id" INTEGER NOT NULL
);


CREATE TABLE IF NOT EXISTS "voice_memory" (
    "id" INTEGER PRIMARY KEY,
    "phrase" TEXT NOT NULL,
    "target_url" TEXT NOT NULL,
    "target_name" TEXT DEFAULT '' NOT NULL,
    "hit_count" INTEGER DEFAULT 1,
    "last_hit" TEXT,
    "status" INTEGER DEFAULT 1,
    "created_at" TEXT,
    "updated_at" TEXT
);


CREATE TABLE IF NOT EXISTS "webhook_subs" (
    "id" INTEGER PRIMARY KEY,
    "url" TEXT,
    "event_type" TEXT,
    "secret" TEXT,
    "enabled" INTEGER DEFAULT 1,
    "last_sent" TEXT,
    "fail_count" INTEGER DEFAULT 0,
    "created_at" TEXT DEFAULT CURRENT_TIMESTAMP
);


