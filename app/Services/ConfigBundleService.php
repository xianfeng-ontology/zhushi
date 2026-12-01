<?php
/**
 * 铸实 · 配置批量导入导出（D5 / FDL doc-553/1167/1192）
 * 只导出配置（任务/步骤/规则/API/清洗规则），不导出凭据；导入默认 dry-run。
 */
namespace App\Services;

use Database;

final class ConfigBundleService
{
    private \PDO $pdo;

    public function __construct(?\PDO $pdo = null) { $this->pdo = $pdo ?? Database::pdo(); }

    /** @return array{version:int,hash:string,tasks:array,apis:array,clean_rules:array} */
    public function export(array $kinds = ['tasks', 'apis', 'clean_rules']): array
    {
        $out = ['version' => 1, 'tasks' => [], 'apis' => [], 'clean_rules' => []];
        if (in_array('tasks', $kinds, true)) {
            foreach ($this->pdo->query('SELECT * FROM etl_task ORDER BY code')->fetchAll(\PDO::FETCH_ASSOC) as $t) {
                $id = (int) $t['id'];
                $q = $this->pdo->prepare('SELECT seq,type,name,config_json,depends_on,enabled FROM etl_step WHERE task_id=? ORDER BY seq,id');
                $q->execute([$id]);
                $r = $this->pdo->prepare('SELECT field,rule_type,threshold,severity,enabled,note,dimension,strength,step_id FROM dq_rule WHERE task_id=? ORDER BY id');
                $r->execute([$id]);
                $out['tasks'][] = [
                    'code' => $t['code'], 'name' => $t['name'], 'source_id' => (int) $t['source_id'],
                    'trigger_type' => $t['trigger_type'], 'cron' => $t['cron'], 'status' => $t['status'],
                    'version' => (int) $t['version'], 'owner' => $t['owner'], 'note' => $t['note'],
                    'priority' => (int) ($t['priority'] ?? 0), 'log_level' => (string) ($t['log_level'] ?? 'info'),
                    'retry_delay_sec' => (int) ($t['retry_delay_sec'] ?? 0), 'max_parallel' => (int) ($t['max_parallel'] ?? 0),
                    'dq_gate_task' => (string) ($t['dq_gate_task'] ?? ''), 'dq_gate_window_min' => (int) ($t['dq_gate_window_min'] ?? 60),
                    'steps' => array_map(function ($st) {
                        $st['config_json'] = self::normJson((string) $st['config_json']);
                        $st['depends_on'] = self::normJson((string) $st['depends_on']);
                        return $st;
                    }, $q->fetchAll(\PDO::FETCH_ASSOC)),
                    'rules' => $r->fetchAll(\PDO::FETCH_ASSOC),
                ];
            }
        }
        if (in_array('apis', $kinds, true)) {
            foreach ($this->pdo->query('SELECT code,path,method,module,service_class,action,auth_required,rate_limit,status,version FROM api_registry ORDER BY code')->fetchAll(\PDO::FETCH_ASSOC) as $a) {
                $out['apis'][] = $a;
            }
        }
        if (in_array('clean_rules', $kinds, true)) {
            foreach ($this->pdo->query('SELECT name,scope_table,field,op,pattern,replacement,enabled,priority FROM clean_rule ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC) as $c) {
                $out['clean_rules'][] = $c;
            }
        }
        $out['hash'] = self::contentHash($out);
        return $out;
    }

    /** 递归键排序：消除关联数组键序差异 */
    private static function canon($v)
    {
        if (!is_array($v)) { return $v; }
        $out = [];
        foreach ($v as $k => $x) { $out[$k] = self::canon($x); }
        ksort($out);
        return $out;
    }

    /** JSON 规范化：消除空格/键序差异，保证导出→导入 hash 一致 */
    private static function normJson(string $s): string
    {
        $v = json_decode($s, true);
        return json_encode($v === null ? [] : $v, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    public static function contentHash(array $bundle): string
    {
        $core = ['version' => $bundle['version'] ?? 1, 'tasks' => $bundle['tasks'] ?? [],
                 'apis' => $bundle['apis'] ?? [], 'clean_rules' => $bundle['clean_rules'] ?? []];
        return md5(json_encode($core, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /**
     * 导入：默认只算 diff；prefix 非空时把对象导入为副本（不覆盖生产 code）。
     * @return array{ok:bool,diff:array,hash:string,error?:string}
     */
    public function import(array $bundle, bool $dryRun = true, string $prefix = ''): array
    {
        if ($prefix !== '' && !preg_match('/^[A-Za-z0-9_]{1,20}$/', $prefix)) {
            return ['ok' => false, 'error' => '前缀非法', 'diff' => [], 'hash' => ''];
        }
        $incoming = $this->normalize($bundle, $prefix);
        $existing = $this->normalize($this->export(['tasks', 'apis', 'clean_rules']), '');
        $diff = ['added' => [], 'changed' => [], 'unchanged' => []];
        foreach (['tasks', 'apis', 'clean_rules'] as $kind) {
            foreach ($incoming[$kind] as $obj) {
                $key = $obj['_key'];
                if (!isset($existing[$kind][$key])) { $diff['added'][] = "$kind:$key"; continue; }
                $a = md5(json_encode(self::canon($obj), JSON_UNESCAPED_UNICODE));
                $b = md5(json_encode(self::canon($existing[$kind][$key]), JSON_UNESCAPED_UNICODE));
                if ($a === $b) {
                    $diff['unchanged'][] = "$kind:$key";
                } else {
                    $other = $existing[$kind][$key];
                    $bad = [];
                    foreach (array_unique([...array_keys($obj), ...array_keys($other)]) as $k) {
                        if (json_encode(self::canon($obj[$k] ?? null)) !== json_encode(self::canon($other[$k] ?? null))) { $bad[] = $k; }
                    }
                    $diff['changed'][] = "{$kind}:{$key}[" . implode(',', $bad) . ']';
                }
            }
        }
        if ($dryRun) { return ['ok' => true, 'diff' => $diff, 'hash' => self::contentHash($bundle)]; }

        // 实际写入：仅导入副本（prefix 必填），避免覆盖生产配置
        if ($prefix === '') { return ['ok' => false, 'error' => '实际导入必须提供 code 前缀以避免覆盖', 'diff' => $diff, 'hash' => '']; }
        require_once dirname(__DIR__) . '/Etl/EtlRepository.php';
        require_once dirname(__DIR__) . '/Api/ApiRegistry.php';
        $repo = new \App\Etl\EtlRepository($this->pdo);
        $apiReg = new \App\Api\ApiRegistry($this->pdo);
        foreach ($incoming['tasks'] as $t) {
            if ($repo->getTask($t['code'])) { continue; }
            $steps = [];
            foreach ($t['steps'] ?? [] as $st) {
                $steps[] = ['seq' => (int) $st['seq'], 'type' => $st['type'], 'name' => $st['name'],
                            'config' => json_decode((string) $st['config_json'], true) ?: [],
                            'depends_on' => json_decode((string) $st['depends_on'], true) ?: [],
                            'enabled' => (int) $st['enabled']];
            }
            $tid = $repo->saveTask($t, $steps);
            $ins = $this->pdo->prepare('INSERT INTO dq_rule(task_id,step_id,field,rule_type,threshold,severity,enabled,note,dimension,strength) VALUES(?,?,?,?,?,?,?,?,?,?)');
            foreach ($t['rules'] ?? [] as $r) {
                $ins->execute([$tid, (int) $r['step_id'], $r['field'], $r['rule_type'], $r['threshold'],
                               $r['severity'], (int) $r['enabled'], $r['note'], $r['dimension'], $r['strength']]);
            }
        }
        foreach ($incoming['apis'] as $a) {
            if ($apiReg->get($a['code'])) { continue; }
            $apiReg->save($a);
        }
        $insC = $this->pdo->prepare('INSERT INTO clean_rule(name,scope_table,field,op,pattern,replacement,enabled,priority) VALUES(?,?,?,?,?,?,?,?)');
        foreach ($incoming['clean_rules'] as $c) {
            $insC->execute([$c['name'], $c['scope_table'], $c['field'], $c['op'], $c['pattern'],
                            $c['replacement'], (int) $c['enabled'], (int) $c['priority']]);
        }
        return ['ok' => true, 'diff' => $diff, 'hash' => self::contentHash($bundle)];
    }

    private function normalize(array $bundle, string $prefix): array
    {
        $out = ['tasks' => [], 'apis' => [], 'clean_rules' => []];
        foreach (['tasks', 'apis', 'clean_rules'] as $kind) {
            foreach ($bundle[$kind] ?? [] as $obj) {
                if (!is_array($obj)) { continue; }
                $code = (string) ($obj['code'] ?? '');
                if ($kind === 'clean_rules') {
                    $key = $obj['scope_table'] . '|' . $obj['field'] . '|' . $obj['op'];
                    $obj['_key'] = $key;
                } else {
                    if ($code === '') { continue; }
                    $obj['code'] = $prefix . $code;
                    $obj['_key'] = $obj['code'];
                }
                if ($kind === 'tasks') {
                    foreach (['source_id' => 0, 'trigger_type' => 'manual', 'cron' => '', 'status' => 'draft',
                              'version' => 1, 'owner' => '', 'note' => '', 'priority' => 0, 'log_level' => 'info',
                              'retry_delay_sec' => 0, 'max_parallel' => 0, 'dq_gate_task' => '',
                              'dq_gate_window_min' => 60] as $k => $v) { $obj[$k] ??= $v; }
                    foreach ($obj['steps'] ?? [] as &$st) {
                        $st['config_json'] = self::normJson((string) ($st['config_json'] ?? ''));
                        $st['depends_on'] = self::normJson((string) ($st['depends_on'] ?? ''));
                    }
                    unset($st);
                    $obj['rules'] = $obj['rules'] ?? [];
                }
                $out[$kind][$obj['_key']] = $obj;
            }
        }
        return $out;
    }
}
