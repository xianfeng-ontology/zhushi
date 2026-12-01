<?php
/**
 * 铸实 · LineageParser（发布时资产血缘解析）
 * 依据：docs/发布时血缘解析-开发文档-20261122.md；FDL doc-733
 * 职责：从任务步骤配置与 SQL 解析「表←表」血缘，发布时落库（relation=publish_sql），支持旁系/禁用/重置。
 * 边界：保守解析——只取明确的 INSERT INTO ... FROM/JOIN 与显式 table/target 配置，识别不全时少记不臆造。
 */
namespace App\Etl;

use Database;

class LineageParser
{
    private EtlRepository $repo;
    private \PDO $pdo;

    public function __construct(?EtlRepository $repo = null)
    {
        $this->repo = $repo ?? new EtlRepository();
        $this->pdo = Database::pdo();
    }

    /**
     * 解析 INSERT INTO t [(cols)] SELECT ... FROM a [JOIN b ...] / [FROM a, b]
     * @return array{target:string, sources:string[]}
     */
    public function parseSql(string $sql): array
    {
        $out = ['target' => '', 'sources' => []];
        $s = preg_replace('/\/\*.*?\*\//s', ' ', $sql) ?? $sql;   // 去块注释
        $s = preg_replace('/--[^\n]*/', ' ', $s) ?? $s;            // 去行注释
        $s = preg_replace('/\s+/', ' ', trim($s)) ?? $s;
        // 目标表：INSERT INTO [schema.]table（去引号）
        if (preg_match('/\bINSERT\s+INTO\s+("?[A-Za-z_][\w.]*"?)/i', $s, $m)) {
            $out['target'] = $this->cleanIdent($m[1]);
        }
        // 源表：FROM 后的表 + 所有 JOIN 的表（保守：跳过子查询括号、忽略子查询内部 FROM）
        $sources = [];
        if (preg_match_all('/\bFROM\s+("?[A-Za-z_][\w.]*"?)/i', $s, $mm)) {
            foreach ($mm[1] as $t) { $sources[] = $this->cleanIdent($t); }
        }
        if (preg_match_all('/\bJOIN\s+("?[A-Za-z_][\w.]*"?)/i', $s, $mm)) {
            foreach ($mm[1] as $t) { $sources[] = $this->cleanIdent($t); }
        }
        // FROM a, b 的逗号旁系
        if (preg_match('/\bFROM\s+("?[A-Za-z_][\w.]*"?)\s*,\s*("?[A-Za-z_][\w.]*"?)/i', $s, $mm)) {
            $sources[] = $this->cleanIdent($mm[2]);
        }
        $out['sources'] = array_values(array_unique(array_filter($sources)));
        return $out;
    }

    /** 从单步骤提取血缘边（enabled=0 由 fromTask 过滤；此处也防御性检查） */
    public function fromStep(array $step): array
    {
        if (isset($step['enabled']) && (int) $step['enabled'] === 0) { return []; }
        $type = (string) ($step['type'] ?? '');
        $cfg = is_array($step['config'] ?? null) ? $step['config'] : [];
        $seq = (int) ($step['seq'] ?? 0);
        $edges = [];

        if ($type === 'extract') {
            // 嵌套 config 优先，平铺回退
            $c = is_array($cfg['config'] ?? null) ? $cfg['config'] : $cfg;
            $table = (string) ($c['table'] ?? '');
            if ($table === '' && !empty($c['sql'])) {
                $p = $this->parseSql((string) $c['sql']);
                foreach ($p['sources'] as $src) {
                    $edges[] = $this->edge($src, $src, $seq, 'extract');
                }
            } elseif ($table !== '') {
                $edges[] = $this->edge($this->cleanIdent($table), $this->cleanIdent($table), $seq, 'extract');
            }
        } elseif ($type === 'transform' || $type === 'script') {
            $sql = (string) ($cfg['sql'] ?? '');
            if ($sql !== '') {
                $p = $this->parseSql($sql);
                if ($p['target'] !== '') {
                    foreach ($p['sources'] as $src) {
                        $edges[] = $this->edge($src, $p['target'], $seq, 'sql');
                    }
                }
            }
        } elseif ($type === 'load') {
            $target = (string) ($cfg['target'] ?? '');
            if (str_starts_with($target, 'pg:')) {
                $t = $this->cleanIdent(substr($target, 3));
                $edges[] = $this->edge($t, $t, $seq, 'load');
            }
        }
        return $edges;
    }

    /**
     * 从任务解析全部血缘边（只遍历 enabled=1）。
     * 串联规则：extract 源 → SQL 目标 → load 目标，形成完整链路的边。
     */
    public function fromTask(string $code): array
    {
        $t = $this->repo->getTask($code);
        if (!$t) { return []; }
        $s = $this->pdo->prepare('SELECT * FROM etl_step WHERE task_id=? ORDER BY seq,id');
        $s->execute([(int) $t['id']]);
        $all = $s->fetchAll(\PDO::FETCH_ASSOC);
        $edges = [];
        $sources = [];   // 已发现的源表（extract）
        $sqlEdges = [];  // SQL 解析出的 (from→to)
        $targets = [];   // load 目标表
        foreach ($all as $row) {
            if ((int) ($row['enabled'] ?? 1) === 0) { continue; }  // 禁用节点不解析
            $row['config'] = json_decode($row['config_json'] ?? '{}', true) ?: [];
            $type = (string) $row['type'];
            $cfg = $row['config'];
            if ($type === 'extract') {
                $c = is_array($cfg['config'] ?? null) ? $cfg['config'] : $cfg;
                if (!empty($c['table'])) { $sources[] = $this->cleanIdent((string) $c['table']); }
            } elseif ($type === 'transform' || $type === 'script') {
                if (!empty($cfg['sql'])) {
                    $p = $this->parseSql((string) $cfg['sql']);
                    foreach ($p['sources'] as $src) { $sqlEdges[] = [$src, $p['target']]; }
                }
            } elseif ($type === 'load' && !empty($cfg['target'])) {
                $tg = (string) $cfg['target'];
                if (str_starts_with($tg, 'pg:')) { $targets[] = $this->cleanIdent(substr($tg, 3)); }
            }
        }
        $sources = array_values(array_unique(array_filter($sources)));
        $targets = array_values(array_unique(array_filter($targets)));

        // 1) extract 源 → load 目标（旁系：每个源对每个目标一条边）
        foreach ($sources as $src) {
            foreach ($targets as $tg) {
                if ($src !== $tg) { $edges[] = $this->edge($src, $tg, 0, 'extract_load'); }
            }
        }
        // 2) SQL 解析边（旁系：每个 from→target）
        foreach ($sqlEdges as [$src, $tg]) {
            if ($src !== '' && $tg !== '') { $edges[] = $this->edge($src, $tg, 0, 'sql'); }
        }
        // 3) 无 load 目标时，extract 源以自身为节点记录（保证至少可查）
        if (!$edges && $sources) {
            foreach ($sources as $src) { $edges[] = $this->edge($src, $src, 0, 'extract_only'); }
        }
        // 去重
        $seen = []; $uniq = [];
        foreach ($edges as $e) {
            $k = $e['from'] . '>' . $e['to'] . '|' . $e['via'];
            if (!isset($seen[$k])) { $seen[$k] = 1; $uniq[] = $e; }
        }
        return $uniq;
    }

    /** 重置某任务的发布血缘（只删 publish_sql，不碰运行时 field_map） */
    public function reset(string $code): int
    {
        $st = $this->pdo->prepare("DELETE FROM data_lineage WHERE relation='publish_sql' AND detail LIKE ?");
        $st->execute(['task=' . $code . ';%']);
        return $st->rowCount();
    }

    /** 发布：重置 + 逐边落库 */
    public function publish(string $code, string $runId = ''): array
    {
        $edges = $this->fromTask($code);
        $reset = $this->reset($code);
        $n = 0;
        foreach ($edges as $e) {
            $this->repo->addFieldLineage(
                'zhushi', $e['from'], '*', $e['to'], '*', $runId ?: 'publish',
                'task=' . $code . ';step=' . $e['step'] . ';via=' . $e['via'],
                'publish_sql'
            );
            $n++;
        }
        return ['ok' => true, 'task' => $code, 'edges' => $edges, 'reset' => $reset, 'written' => $n];
    }

    private function edge(string $from, string $to, int $step, string $via): array
    {
        return ['from' => $from, 'to' => $to, 'step' => $step, 'via' => $via];
    }

    private function cleanIdent(string $s): string
    {
        $s = trim(str_replace('"', '', $s));
        return preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', $s) ? $s : '';
    }
}
