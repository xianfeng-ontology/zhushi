<?php
/**
 * 铸实 · FDL 数据转换算子引擎（内存数据流：输入 → 算子 → 分发/输出）
 * 依据：docs/FDL数据转换节点仿制设计-20261124.md（24 篇官方文档逐项对照）
 *
 * 设计原则：
 * 1. 与数据同步解耦：数据同步=步骤流直接装载；数据转换=逐行内存加工后再输出。
 * 2. 预览与运行共用本引擎，不写库、不发请求（输出阶段在 PipelineRunner 中执行）。
 * 3. fail loud：不支持的类型/非法字段/解析失败一律抛错，不返回伪造数据。
 */
namespace App\Etl;

class DataTransformEngine
{
    /** 算子目录：供编辑器和帮助弹窗使用 */
    public static function catalog(): array
    {
        return [
            ['type' => 'field_settings', 'name' => '字段设置', 'group' => '转换',
             'desc' => '选择/重命名字段、转换字段类型、删除字段（doc-view-10/40）'],
            ['type' => 'filter', 'name' => '数据过滤', 'group' => '转换',
             'desc' => '按条件过滤记录，支持所有/任一条件（doc-view-237）'],
            ['type' => 'calc_column', 'name' => '新增计算列', 'group' => '转换',
             'desc' => '用 {字段} 引用当前行计算新列，支持白名单函数（doc-view-286）'],
            ['type' => 'split_column', 'name' => '字段拆列', 'group' => '转换',
             'desc' => '按分隔符把一个字段拆成多列（doc-view-579）'],
            ['type' => 'split_row', 'name' => '字段拆行', 'group' => '转换',
             'desc' => '按分隔符把一个字段拆成多行（doc-view-580）'],
            ['type' => 'group_aggregate', 'name' => '分组汇总', 'group' => '转换',
             'desc' => '分组后 count/sum/avg/min/max（doc-view-577）'],
            ['type' => 'join', 'name' => '数据关联', 'group' => '连接',
             'desc' => 'left/right/inner/full 关联；多字段且关系、多表串行、输出字段与同名字段后缀（doc-view-35/45）'],
            ['type' => 'compare', 'name' => '数据比对', 'group' => '连接',
             'desc' => '主键映射+比对字段，标记增删改同；支持互换比对源、比对表返回字段、比对详情（doc-view-12/456/476）'],
            ['type' => 'union', 'name' => '上下合并', 'group' => '连接',
             'desc' => '多表上下合并，去重/不去重、同名/顺序/手动字段映射、结果字段重命名与缺字段填空（doc-view-562）'],
            ['type' => 'json_parse', 'name' => 'JSON解析', 'group' => '转换',
             'desc' => '解析字段中的 JSON，支持路径与数组展开（doc-view-13）'],
            ['type' => 'xml_parse', 'name' => 'XML解析', 'group' => '转换',
             'desc' => '解析字段中的 XML 为二维表（doc-view-123/479）'],
            ['type' => 'json_generate', 'name' => 'JSON生成', 'group' => '转换',
             'desc' => '把行数据组装为嵌套 JSON，供 API 输出使用（doc-view-230/238）'],
            ['type' => 'row_column', 'name' => '行列转换', 'group' => '转换',
             'desc' => '列转行 / 行转列（doc-view-11/197）'],
            ['type' => 'value_replace', 'name' => '值替换', 'group' => '转换',
             'desc' => '多字段按规则替换原值；支持替换原列/新增对应列、新建规则/全局清洗规则（替换/加解密/公式）、不满足值四种处理（doc-view-574/846）'],
        ];
    }

    /**
     * 执行算子链。
     * @param callable $fetchInput function(string $name): array 取具名辅助输入行
     * @return array {rows, meta, branches, params}
     */
    public static function execute(array $operators, array $rows, array &$ctx, callable $fetchInput): array
    {
        $meta = [];
        $compareDetails = [];
        foreach ($operators as $i => $op) {
            if (!is_array($op) || empty($op['enabled']) === true && array_key_exists('enabled', $op)) {
                $meta[] = ['step' => $i + 1, 'type' => is_array($op) ? ($op['type'] ?? '?') : '?', 'skipped' => true];
                continue;
            }
            $type = (string) ($op['type'] ?? '');
            $cfg = is_array($op['config'] ?? null) ? $op['config'] : [];
            $before = count($rows);
            $rows = self::apply($type, $cfg, $rows, $ctx, $fetchInput);
            $m = ['step' => $i + 1, 'name' => (string) ($op['name'] ?? $type), 'type' => $type,
                  'rows_before' => $before, 'rows_after' => count($rows)];
            if ($type === 'compare' && !empty($ctx['_last_compare_detail'])) {
                $m['compare_detail'] = $ctx['_last_compare_detail'];
                $compareDetails[] = $ctx['_last_compare_detail'];
                unset($ctx['_last_compare_detail']);
            }
            $meta[] = $m;
        }

        $dist = is_array($ctx['_distribution'] ?? null) ? $ctx['_distribution'] : [];
        $branches = self::splitBranches($rows, $dist);
        return ['rows' => array_values($rows), 'meta' => $meta, 'branches' => $branches,
                'compareDetails' => $compareDetails];
    }

    /** 数据分发：从行集中按条件切出命名分支（线性链与 DAG 子图共用） */
    public static function splitBranches(array $rows, array $dist): array
    {
        $branches = [];
        if (empty($dist['enabled'])) { return $branches; }
        foreach (($dist['branches'] ?? []) as $br) {
            if (!is_array($br)) { continue; }
            $name = (string) ($br['name'] ?? '');
            if ($name === '') { continue; }
            $conds = is_array($br['conditions'] ?? null) ? $br['conditions'] : [];
            $picked = $conds ? array_values(array_filter($rows, static function ($row) use ($conds) {
                return self::matchGroup(is_array($row) ? $row : [], $conds);
            })) : $rows;
            $cols = array_values(array_filter(($br['columns'] ?? []), 'is_string'));
            if ($cols) {
                $picked = array_map(static function ($row) use ($cols) {
                    $out = [];
                    foreach ($cols as $c) { if (array_key_exists($c, $row)) { $out[$c] = $row[$c]; } }
                    return $out;
                }, $picked);
            }
            $branches[$name] = array_values($picked);
        }
        return $branches;
    }

    /**
     * 数据转换独立画布：按子图边做真 DAG 拓扑执行。
     * 输入节点取数 → 算子节点（可多输入汇聚/分叉）→ 分发 → 输出节点（由 PipelineRunner 落盘）。
     * 旧线性 execute() 保持不动，二者共用 apply() 与全部算子实现。
     *
     * @param callable $fetchSource function(array $sourceCfg): array
     * @return array {rows, meta, branches, outputs, compareDetails, topo}
     */
    public static function executeGraph(array $graph, array $ctx, callable $fetchSource): array
    {
        $rawNodes = is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [];
        $rawEdges = is_array($graph['edges'] ?? null) ? $graph['edges'] : [];
        $bySeq = []; $adj = []; $indeg = [];
        foreach ($rawNodes as $node) {
            if (!is_array($node)) { continue; }
            $seq = (int) ($node['seq'] ?? 0);
            if ($seq <= 0 || isset($bySeq[$seq])) {
                throw new \RuntimeException('数据转换子图：节点 seq 缺失或重复');
            }
            $bySeq[$seq] = $node; $adj[$seq] = []; $indeg[$seq] = 0;
        }
        foreach ($rawEdges as $e) {
            if (!is_array($e)) { continue; }
            $from = (int) ($e['from'] ?? 0); $to = (int) ($e['to'] ?? 0);
            if (!isset($bySeq[$from], $bySeq[$to])) {
                throw new \RuntimeException('数据转换子图：连线端点不存在 ' . $from . '→' . $to);
            }
            $adj[$from][] = $to; $indeg[$to]++;
        }
        // Kahn 拓扑排序；同层按 seq 稳定排序，保证导出快照可复现
        $queue = array_keys(array_filter($indeg, static fn($d) => $d === 0));
        sort($queue);
        $order = [];
        while ($queue) {
            $seq = array_shift($queue);
            $order[] = $seq;
            foreach ($adj[$seq] as $nxt) {
                if (--$indeg[$nxt] === 0) { $queue[] = $nxt; sort($queue); }
            }
        }
        if (count($order) !== count($bySeq)) {
            throw new \RuntimeException('数据转换子图：存在环，无法确定执行顺序');
        }
        $incoming = [];
        foreach ($rawEdges as $e) {
            if (is_array($e)) { $incoming[(int) ($e['to'] ?? 0)][] = (int) ($e['from'] ?? 0); }
        }
        $catalog = [];
        foreach (self::catalog() as $op) { $catalog[$op['type']] = true; }

        $out = []; $ports = []; $meta = []; $branches = []; $outputs = []; $mainRows = []; $compareDetails = [];
        foreach ($order as $seq) {
            $node = $bySeq[$seq];
            $type = (string) ($node['type'] ?? '');
            $name = (string) ($node['name'] ?? $type);
            $cfg = is_array($node['config'] ?? null) ? $node['config'] : [];
            $ins = $incoming[$seq] ?? [];
            $first = null;
            foreach ($ins as $from) { if (isset($out[$from])) { $first = $out[$from]; break; } }
            $base = $first === null ? $mainRows : $first;

            if (strpos($type, 'input_') === 0) {
                $src = is_array($cfg['source'] ?? null) ? $cfg['source'] : $cfg;
                $rows = array_values($fetchSource($src));
                $port = (string) ($node['portName'] ?? ($name !== '' ? $name : ('input' . $seq)));
                if (isset($ports[$port])) {
                    throw new \RuntimeException('数据转换子图：输入端口名重复「' . $port . '」');
                }
                $ports[$port] = $rows; $out[$seq] = $rows;
                if (!$mainRows) { $mainRows = $rows; }
                $meta[] = ['step' => count($meta) + 1, 'seq' => $seq, 'type' => $type, 'name' => $name,
                           'rows_before' => 0, 'rows_after' => count($rows)];
                continue;
            }
            if (isset($catalog[$type])) {
                $extra = [];
                foreach ($ins as $from) { if ($from !== ($ins[0] ?? null) && isset($out[$from])) { $extra[] = $out[$from]; } }
                $ix = 0;
                $fetchNamed = function (string $wanted) use (&$ix, $extra, $ports): array {
                    if ($wanted !== '') {
                        if (isset($ports[$wanted])) { return $ports[$wanted]; }
                        foreach ($ports as $k => $v) {
                            if (strcasecmp((string) $k, $wanted) === 0) { return $v; }
                        }
                        throw new \RuntimeException('数据转换子图：具名输入「' . $wanted . '」未连接或端口名不匹配');
                    }
                    if ($ix < count($extra)) { return $extra[$ix++]; }
                    return [];
                };
                $opCtx = $ctx;
                unset($opCtx['_distribution']); // 分发只由 branch 节点负责
                $res = self::execute([['type' => $type, 'name' => $name, 'enabled' => true, 'config' => $cfg]],
                    $base, $opCtx, $fetchNamed);
                $out[$seq] = $res['rows']; $mainRows = $res['rows'];
                foreach ($res['meta'] as $m) { $m['seq'] = $seq; $meta[] = $m; }
                if (!empty($opCtx['_last_compare_detail'])) {
                    $compareDetails[] = $opCtx['_last_compare_detail'];
                    unset($opCtx['_last_compare_detail']);
                }
                continue;
            }
            if ($type === 'branch') {
                $dist = is_array($cfg) ? $cfg : [];
                $branches = self::splitBranches($base, $dist);
                $out[$seq] = $base;
                $meta[] = ['step' => count($meta) + 1, 'seq' => $seq, 'type' => 'branch', 'name' => $name,
                           'rows_before' => count($base), 'rows_after' => count($base),
                           'branches' => array_map('count', $branches)];
                continue;
            }
            if (strpos($type, 'out_') === 0) {
                $branch = (string) ($cfg['branch'] ?? '');
                if ($branch !== '' && !array_key_exists($branch, $branches)) {
                    throw new \RuntimeException('数据转换子图：输出「' . $name . '」引用了不存在的数据分发分支「' . $branch . '」');
                }
                $useRows = $branch !== '' ? $branches[$branch] : $base;
                $oType = substr($type, 4);
                if (!in_array($oType, ['db', 'api', 'file', 'param'], true)) {
                    throw new \RuntimeException('数据转换子图：不支持的输出类型 ' . $oType);
                }
                $outputs[] = ['name' => (string) ($cfg['name'] ?? $name), 'type' => $oType,
                              'branch' => $branch,
                              'config' => is_array($cfg['config'] ?? null) ? $cfg['config'] : []];
                $out[$seq] = $useRows;
                $meta[] = ['step' => count($meta) + 1, 'seq' => $seq, 'type' => $type, 'name' => $name,
                           'rows_before' => count($base), 'rows_after' => count($useRows)];
                continue;
            }
            if ($type === 'comment') { continue; }
            throw new \RuntimeException('数据转换子图：未知算子类型 ' . $type);
        }
        return ['rows' => array_values($mainRows), 'meta' => $meta, 'branches' => $branches,
                'outputs' => $outputs, 'compareDetails' => $compareDetails, 'topo' => $order];
    }

    private static function apply(string $type, array $cfg, array $rows, array &$ctx, callable $fetchInput): array
    {
        return match ($type) {
            'field_settings' => self::fieldSettings($cfg, $rows),
            'filter' => self::filterRows($cfg, $rows),
            'calc_column' => self::calcColumn($cfg, $rows, $ctx),
            'split_column' => self::splitColumn($cfg, $rows),
            'split_row' => self::splitRow($cfg, $rows),
            'group_aggregate' => self::groupAggregate($cfg, $rows),
            'join' => self::joinRows($cfg, $rows, $fetchInput),
            'compare' => self::compareRows($cfg, $rows, $fetchInput((string) ($cfg['input'] ?? '')), $ctx),
            'union' => self::unionRows($cfg, $rows, $fetchInput),
            'json_parse' => self::jsonParse($cfg, $rows),
            'xml_parse' => self::xmlParse($cfg, $rows),
            'json_generate' => self::jsonGenerate($cfg, $rows),
            'row_column' => self::rowColumn($cfg, $rows),
            'value_replace' => self::valueReplace($cfg, $rows, $ctx),
            '' => throw new \RuntimeException('数据转换算子类型为空'),
            default => throw new \RuntimeException('未实现的算子类型: ' . $type),
        };
    }

    /** 条件组：logic=AND/OR，items=[{field,op,value}] */
    public static function matchGroup(array $row, array $group): bool
    {
        $items = is_array($group['items'] ?? null) ? $group['items'] : [];
        if (!$items) { return true; }
        $or = strtoupper((string) ($group['logic'] ?? 'AND')) === 'OR';
        foreach ($items as $it) {
            if (!is_array($it)) { continue; }
            $ok = self::matchOne($row, (string) ($it['field'] ?? ''),
                (string) ($it['op'] ?? 'eq'), $it['value'] ?? '');
            if ($or && $ok) { return true; }
            if (!$or && !$ok) { return false; }
        }
        return !$or;
    }

    private static function matchOne(array $row, string $field, string $op, mixed $expected): bool
    {
        $actual = $row[$field] ?? null;
        $as = static fn($v) => strtolower(trim((string) ($v ?? '')));
        $num = static fn($v) => is_numeric($v) ? (float) $v : null;
        [$a, $b] = [$num($actual), $num($expected)];
        return match ($op) {
            'eq' => (string) $actual === (string) $expected,
            'ne' => (string) $actual !== (string) $expected,
            'gt' => $a !== null && $b !== null && $a > $b,
            'gte' => $a !== null && $b !== null && $a >= $b,
            'lt' => $a !== null && $b !== null && $a < $b,
            'lte' => $a !== null && $b !== null && $a <= $b,
            'contains' => str_contains((string) $actual, (string) $expected),
            'not_contains' => !str_contains((string) $actual, (string) $expected),
            'starts' => str_starts_with((string) $actual, (string) $expected),
            'ends' => str_ends_with((string) $actual, (string) $expected),
            'empty' => $actual === null || $actual === '' || $actual === [],
            'not_empty' => !($actual === null || $actual === '' || $actual === []),
            'in' => in_array((string) $actual, array_map('strval', is_array($expected)
                ? $expected
                : (preg_split('/\s*,\s*/', (string) $expected) ?: [])), true),
            'not_in' => self::matchNotIn($actual, $expected),
            'between' => self::matchBetween($actual, $expected, true),
            'not_between' => self::matchBetween($actual, $expected, false),
            'before' => ($ta = self::asTime($actual)) !== null && ($tb = self::asTime($expected)) !== null && $ta < $tb,
            'after' => ($ta = self::asTime($actual)) !== null && ($tb = self::asTime($expected)) !== null && $ta > $tb,
            'not_starts' => (string) $actual !== '' && (string) $actual !== null
                && !str_starts_with((string) $actual, (string) $expected),
            'not_ends' => (string) $actual !== '' && (string) $actual !== null
                && !str_ends_with((string) $actual, (string) $expected),
            'is_true' => filter_var($actual, FILTER_VALIDATE_BOOLEAN) === true,
            'is_false' => filter_var($actual, FILTER_VALIDATE_BOOLEAN) === false,
            'regex' => @preg_match('/' . str_replace('/', '\\/', (string) $expected) . '/u', (string) $actual) === 1,
            default => throw new \RuntimeException('不支持的过滤运算符: ' . $op),
        };
    }

    /** doc-view-237：不属于 —— 含空值/null，排除属于列表中的值 */
    private static function matchNotIn(mixed $actual, mixed $expected): bool
    {
        $list = array_map('strval', is_array($expected) ? $expected
            : (preg_split('/\s*,\s*/', (string) $expected) ?: []));
        if ($actual === null || $actual === '') { return true; }
        return !in_array((string) $actual, $list, true);
    }

    /** doc-view-237：介于（左闭右开）/不介于；expected 可为 "A,B" 或 [A,B] */
    private static function matchBetween(mixed $actual, mixed $expected, bool $inclusive): bool
    {
        $parts = is_array($expected) ? array_values($expected) : (preg_split('/\s*,\s*/', (string) $expected) ?: []);
        if (count($parts) < 2) { throw new \RuntimeException('介于/不介于需提供起点与终点（逗号分隔）'); }
        if (is_numeric($actual) && is_numeric($parts[0]) && is_numeric($parts[1])) {
            $v = (float) $actual;
            $hit = $v >= (float) $parts[0] && $v < (float) $parts[1];
        } else {
            $lo = self::asTime($parts[0]); $hi = self::asTime($parts[1]);
            $v = self::asTime($actual);
            $hit = $lo !== null && $hi !== null && $v !== null && $v >= $lo && $v < $hi;
        }
        return $inclusive ? $hit : !$hit;
    }

    private static function asTime(mixed $v): ?int
    {
        if ($v === null || $v === '' || $v === '无限' || $v === '无限制') { return null; }
        $t = is_numeric($v) ? (int) $v : strtotime((string) $v);
        return $t === false ? null : $t;
    }

    private static function cast(mixed $value, string $type, string $field): mixed
    {
        if ($value === null || $value === '') { return null; }
        return match (strtolower($type)) {
            '', 'varchar', 'string' => is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE),
            'int', 'long', 'integer' => self::toInt($value, $field),
            'float', 'double', 'decimal' => self::toFloat($value, $field),
            'bool', 'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'date' => date('Y-m-d', self::toTime($value, $field)),
            'timestamp' => date('Y-m-d H:i:s', self::toTime($value, $field)),
            default => throw new \RuntimeException('字段 ' . $field . ' 类型不支持: ' . $type),
        };
    }

    private static function toInt(mixed $v, string $field): int
    {
        if (!is_numeric($v)) { throw new \RuntimeException('字段 ' . $field . ' 不能转为整数: ' . (string) $v); }
        return (int) $v;
    }

    private static function toFloat(mixed $v, string $field): float
    {
        if (!is_numeric($v)) { throw new \RuntimeException('字段 ' . $field . ' 不能转为浮点: ' . (string) $v); }
        return (float) $v;
    }

    private static function toTime(mixed $v, string $field): int
    {
        $ts = is_numeric($v) ? (int) $v : strtotime((string) $v);
        if ($ts === false) { throw new \RuntimeException('字段 ' . $field . ' 不能转为日期: ' . (string) $v); }
        return $ts;
    }

    private static function fieldSettings(array $cfg, array $rows): array
    {
        $items = is_array($cfg['items'] ?? null) ? $cfg['items'] : [];
        $keep = array_values(array_filter(($cfg['keep'] ?? []), 'is_string'));
        if (!$items && !$keep) { return $rows; }
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) { continue; }
            $r = [];
            if ($items) {
                foreach ($items as $it) {
                    if (!is_array($it) || !empty($it['drop'])) { continue; }
                    $src = (string) ($it['source'] ?? '');
                    if ($src === '' || !array_key_exists($src, $row)) { continue; }
                    $dst = (string) ($it['target'] ?? $src);
                    $r[$dst] = self::cast($row[$src], (string) ($it['type'] ?? ''), $src);
                }
            } else {
                foreach ($row as $k => $v) { if (in_array($k, $keep, true)) { $r[$k] = $v; } }
            }
            $out[] = $r;
        }
        return $out;
    }

    private static function filterRows(array $cfg, array $rows): array
    {
        return array_values(array_filter($rows, static fn($row) =>
            is_array($row) && self::matchGroup($row, $cfg)));
    }

    private static function calcColumn(array $cfg, array $rows, array $ctx): array
    {
        $target = (string) ($cfg['target'] ?? '');
        $expr = (string) ($cfg['expression'] ?? '');
        if ($target === '' || $expr === '') { throw new \RuntimeException('新增计算列需配置 target 与 expression'); }
        if (preg_match('/\b(eval|exec|system|shell_exec|passthru|include|require|file_|fopen|fwrite|unlink|proc_|popen|`)\b/i', $expr)) {
            throw new \RuntimeException('计算列表达式含禁用调用');
        }
        $php = preg_replace_callback('/(?:#\{|\{)([A-Za-z_\x{4e00}-\x{9fa5}][A-Za-z0-9_\x{4e00}-\x{9fa5}]*)\}/u',
            static fn($m) => '$row[' . var_export($m[1], true) . ']', $expr);
        // doc-view-476：now() = 当次任务运行时间（优先任务参数 cyctime，否则系统时间）
        $runTime = (string) ($ctx['params']['cyctime'] ?? ($ctx['task']['cyctime'] ?? date('Y-m-d H:i:s')));
        $php = preg_replace_callback('/\bnow\s*\(\s*\)/i', static fn() => var_export($runTime, true), $php);
        // doc-view-288/413/414/415：FDL 白名单函数 → PHP 实现（@ 前缀避免与原生函数冲突）
        $fnMap = self::calcFunctions();
        $php = preg_replace_callback('/\b([A-Za-z_][A-Za-z0-9_]*)\s*\(/', static function ($m) use ($fnMap) {
            $key = strtoupper($m[1]);
            if (!isset($fnMap[$key])) {
                throw new \RuntimeException('计算列含非白名单函数: ' . $m[1] . '（聚合/窗口函数请改用 Spark SQL）');
            }
            return $fnMap[$key] . '(';
        }, $php);
        $helpers = self::calcHelperFns();
        extract($helpers, EXTR_SKIP);
        $outType = strtolower((string) ($cfg['outputType'] ?? ''));
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) { continue; }
            try {
                $v = eval('return ' . $php . ';');
                $row[$target] = $outType !== '' ? self::cast($v, $outType, $target) : $v;
            } catch (\Throwable $e) {
                throw new \RuntimeException('计算列 ' . $target . ' 执行失败: ' . $e->getMessage());
            }
            $out[] = $row;
        }
        return $out;
    }

    /** doc-view-579：分隔符预设（与 FDL 下拉一致），自定义整体作为分隔符，支持 \ 转义 */
    /** doc-view-288/413/414/415/886：计算列可用函数白名单（逻辑/文本/日期/数值/其他） */
    private static function calcFunctions(): array
    {
        $native = [
            'ABS' => 'abs', 'ROUND' => 'round', 'CEILING' => 'ceil', 'FLOOR' => 'floor',
            'POWER' => 'pow', 'EXP' => 'exp', 'SQRT' => 'sqrt', 'SIGN' => 'fdl_sign',
            'SIN' => 'sin', 'COS' => 'cos', 'TAN' => 'tan', 'ASIN' => 'asin', 'ACOS' => 'acos',
            'ATAN' => 'atan', 'ATAN2' => 'atan2', 'LN' => 'log', 'LOG' => 'fdl_log', 'MOD' => 'fmod',
            'TRUNC' => 'fdl_trunc', 'PI' => 'fdl_pi', 'RAND' => 'fdl_rand',
            'LOWER' => 'mb_strtolower', 'UPPER' => 'mb_strtoupper', 'TRIM' => 'trim',
            'LEN' => 'mb_strlen', 'LEFT' => 'mb_substr', 'RIGHT' => 'fdl_right', 'MID' => 'fdl_mid',
            'CONCATENATE' => 'fdl_concat', 'REPEAT' => 'fdl_repeat', 'REPLACE' => 'fdl_replace',
            'FIND' => 'fdl_find', 'PROPER' => 'fdl_proper', 'CHAR' => 'fdl_char', 'CODE' => 'fdl_code',
            'STARTWITH' => 'fdl_starts', 'ENDWITH' => 'fdl_ends', 'EXACT' => 'fdl_exact',
            'REGEXP' => 'fdl_regexp', 'REGEXP_SUBSTR' => 'fdl_regexp_substr',
            'INDEXOF' => 'fdl_indexof', 'TODOUBLE' => 'fdl_todouble', 'TOINTEGER' => 'fdl_toint',
            'YEAR' => 'fdl_year', 'MONTH' => 'fdl_month', 'DAY' => 'fdl_day',
            'HOUR' => 'fdl_hour', 'MINUTE' => 'fdl_minute', 'SECOND' => 'fdl_second',
            'WEEK' => 'fdl_week', 'WEEKDAY' => 'fdl_weekday', 'DATEDIF' => 'fdl_datedif',
            'DATETONUMBER' => 'fdl_datenum', 'ADDTODATE' => 'fdl_addtodate',
            'FORMAT' => 'fdl_format', 'DATE' => 'fdl_date', 'TIME' => 'fdl_time',
            'TODAY' => 'fdl_today', 'TODATE' => 'fdl_todate',
            'IF' => 'fdl_if', 'AND' => 'fdl_and', 'OR' => 'fdl_or', 'SWITCH' => 'fdl_switch',
            'ISNULL' => 'fdl_isnull', 'UUID' => 'fdl_uuid',
        ];
        return $native;
    }

    /** 计算列白名单函数的 PHP 实现（全部以 fdl_ 前缀注入 eval 作用域） */
    private static function calcHelperFns(): array
    {
        return [
            'fdl_sign' => static fn($v) => $v <=> 0,
            'fdl_log' => static fn($v, $base = 10) => log((float) $v, (float) $base),
            'fdl_trunc' => static fn($v, $p = 0) => round((float) $v, (int) $p, PHP_ROUND_HALF_DOWN),
            'fdl_pi' => static fn($n = 1) => M_PI * (float) $n,
            'fdl_rand' => static fn() => mt_rand() / mt_getrandmax(),
            'fdl_right' => static fn($v, $n) => mb_substr((string) $v, -max(1, (int) $n)),
            'fdl_mid' => static fn($v, $start, $len) => mb_substr((string) $v, max(0, (int) $start - 1), (int) $len),
            'fdl_concat' => static fn(...$a) => implode('', array_map('strval', $a)),
            'fdl_repeat' => static fn($v, $n) => str_repeat((string) $v, max(0, (int) $n)),
            'fdl_replace' => static function ($text, $start, $len, $new) {
                return mb_substr((string) $text, 0, max(0, (int) $start - 1)) . (string) $new
                    . mb_substr((string) $text, max(0, (int) $start - 1) + (int) $len);
            },
            'fdl_find' => static fn($needle, $haystack, $from = 0) => mb_strpos((string) $haystack, (string) $needle, (int) $from),
            'fdl_proper' => static fn($v) => mb_convert_case((string) $v, MB_CASE_TITLE),
            'fdl_char' => static fn($v) => mb_chr((int) $v),
            'fdl_code' => static fn($v) => mb_ord(mb_substr((string) $v, 0, 1)),
            'fdl_starts' => static fn($v, $p) => str_starts_with((string) $v, (string) $p),
            'fdl_ends' => static fn($v, $p) => str_ends_with((string) $v, (string) $p),
            'fdl_exact' => static fn($a, $b) => (string) $a === (string) $b,
            'fdl_regexp' => static fn($v, $p) => @preg_match('/' . str_replace('/', '\\/', (string) $p) . '/u', (string) $v) === 1,
            'fdl_regexp_substr' => static function ($v, $p) {
                return @preg_match('/' . str_replace('/', '\\/', (string) $p) . '/u', (string) $v, $m) === 1 ? ($m[0] ?? '') : '';
            },
            'fdl_indexof' => static fn($v, $i) => mb_substr((string) $v, (int) $i, 1),
            'fdl_todouble' => static fn($v) => (float) $v,
            'fdl_toint' => static fn($v) => (int) $v,
            'fdl_year' => static fn($v) => (int) date('Y', strtotime((string) $v)),
            'fdl_month' => static fn($v) => (int) date('m', strtotime((string) $v)),
            'fdl_day' => static fn($v) => (int) date('d', strtotime((string) $v)),
            'fdl_hour' => static fn($v) => (int) date('H', strtotime((string) $v)),
            'fdl_minute' => static fn($v) => (int) date('i', strtotime((string) $v)),
            'fdl_second' => static fn($v) => (int) date('s', strtotime((string) $v)),
            'fdl_week' => static fn($v) => (int) date('W', strtotime((string) $v)),
            'fdl_weekday' => static fn($v) => (int) date('N', strtotime((string) $v)),
            'fdl_datedif' => static fn($a, $b, $unit = 'D') => strtolower((string) $unit) === 'd'
                ? (int) ((strtotime((string) $b) - strtotime((string) $a)) / 86400)
                : (int) ((strtotime((string) $b) - strtotime((string) $a)) / 86400),
            'fdl_datenum' => static fn($v) => strtotime((string) $v) * 1000,
            'fdl_addtodate' => static fn($v, $n, $unit = 'D') => date('Y-m-d H:i:s', strtotime((string) $n . ' ' . $unit, strtotime((string) $v))),
            'fdl_format' => static fn($v, $fmt = 'Y-m-d H:i:s') => date((string) $fmt, is_numeric($v) ? (int) $v : strtotime((string) $v)),
            'fdl_date' => static fn($y, $m, $d) => sprintf('%04d-%02d-%02d', (int) $y, (int) $m, (int) $d),
            'fdl_time' => static fn($h = 0, $m = 0, $s = 0) => sprintf('%02d:%02d:%02d', (int) $h, (int) $m, (int) $s),
            'fdl_today' => static fn() => date('Y-m-d'),
            'fdl_todate' => static fn($v) => date('Y-m-d H:i:s', strtotime((string) $v)),
            'fdl_if' => static fn($c, $a, $b) => $c ? $a : $b,
            'fdl_and' => static fn(...$a) => !in_array(false, $a, true),
            'fdl_or' => static fn(...$a) => in_array(true, $a, true),
            'fdl_switch' => static fn($v, $cases) => is_array($cases) ? ($cases[$v] ?? null) : null,
            'fdl_isnull' => static fn($v) => $v === null || $v === '',
            'fdl_uuid' => static function () {
                $b = random_bytes(16); $b[6] = chr((ord($b[6]) & 0x0f) | 0x40); $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
                return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
            },
        ];
    }

    private static function splitDelimiter(array $cfg): string
    {
        $preset = strtolower((string) ($cfg['delimiterPreset'] ?? 'custom'));
        $presetDelim = ['semicolon' => ';', 'comma' => ',', 'space' => ' ', 'colon' => ':'];
        $delim = isset($presetDelim[$preset]) ? $presetDelim[$preset] : (string) ($cfg['delimiter'] ?? ',');
        if (!empty($cfg['escape']) && str_starts_with($delim, '\\')) { $delim = substr($delim, 1); }
        if ($delim === '') { throw new \RuntimeException('拆列/拆行分隔符不能为空'); }
        return $delim;
    }

    private static function splitColumn(array $cfg, array $rows): array
    {
        $src = (string) ($cfg['source'] ?? '');
        if ($src === '') { throw new \RuntimeException('字段拆列需配置 source'); }
        $mode = strtolower((string) ($cfg['mode'] ?? 'delimiter'));
        if (!in_array($mode, ['delimiter', 'charcount'], true)) {
            throw new \RuntimeException('拆列方式仅支持 delimiter/charCount');
        }
        $targets = array_values(array_filter(is_array($cfg['targets'] ?? null) ? $cfg['targets'] : [], 'is_string'));
        $count = (int) ($cfg['columnCount'] ?? count($targets));
        if ($count < 1 || $count > 100) { throw new \RuntimeException('拆列新增列数必须为 1-100'); }
        if (!$targets) {
            for ($i = 1; $i <= $count; $i++) { $targets[$i - 1] = $src . '_' . $i; }
        }
        // 重名自动追加 1/2/3（doc-view-579）：与源字段及其他已生成列查重
        $existing = [];
        foreach ($rows as $r) { if (is_array($r)) { foreach (array_keys($r) as $k) { $existing[(string) $k] = true; } } }
        $uniq = $targets;
        foreach ($uniq as $i => $t) {
            $candidate = $t; $n = 1;
            while (isset($existing[$candidate])) { $candidate = $t . $n++; }
            $uniq[$i] = $candidate; $existing[$candidate] = true;
        }

        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) { continue; }
            $text = (string) ($row[$src] ?? '');
            if ($mode === 'charcount') {
                $size = (int) ($cfg['charCount'] ?? 0);
                if ($size < 1) { throw new \RuntimeException('按字符数拆分需配置正整数 charCount'); }
                $parts = str_split($text, $size);
            } else {
                $parts = explode(self::splitDelimiter($cfg), $text);
            }
            foreach ($uniq as $i => $t) { $row[$t] = $parts[$i] ?? null; }
            $out[] = $row;
        }
        return $out;
    }

    private static function splitRow(array $cfg, array $rows): array
    {
        $src = (string) ($cfg['source'] ?? '');
        $delim = self::splitDelimiter($cfg);
        $target = (string) ($cfg['target'] ?? ($src . '_拆分行结果'));
        if ($src === '') { throw new \RuntimeException('字段拆行需配置 source'); }
        $keepOriginal = array_key_exists('keepOriginal', $cfg) ? !empty($cfg['keepOriginal']) : true;
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) { continue; }
            foreach (explode($delim, (string) ($row[$src] ?? '')) as $part) {
                $r = $row; $r[$target] = $part;
                if (!$keepOriginal) { unset($r[$src]); }
                $out[] = $r;
            }
        }
        return $out;
    }

    private static function groupAggregate(array $cfg, array $rows): array
    {
        $groupBy = array_values(array_filter(($cfg['groupBy'] ?? []), 'is_string'));
        $aggs = is_array($cfg['aggregates'] ?? null) ? $cfg['aggregates'] : [];
        if (!$groupBy && !$aggs) { throw new \RuntimeException('分组汇总需配置 groupBy 或 aggregates'); }
        $buckets = [];
        foreach ($rows as $row) {
            if (!is_array($row)) { continue; }
            $keyParts = [];
            foreach ($groupBy as $g) { $keyParts[] = (string) ($row[$g] ?? ''); }
            $key = md5(json_encode($keyParts, JSON_UNESCAPED_UNICODE));
            if (!isset($buckets[$key])) { $buckets[$key] = ['keys' => $keyParts, 'rows' => []]; }
            $buckets[$key]['rows'][] = $row;
        }
        $out = [];
        foreach ($buckets as $b) {
            $r = [];
            foreach ($groupBy as $i => $g) { $r[$g] = $b['keys'][$i]; }
            foreach ($aggs as $a) {
                if (!is_array($a)) { continue; }
                $field = (string) ($a['field'] ?? '');
                $target = (string) ($a['target'] ?? (strtolower((string) ($a['func'] ?? 'count')) . '_' . $field));
                $filter = is_array($a['filter'] ?? null) ? $a['filter'] : [];
                $pool = $filter ? array_values(array_filter($b['rows'], static fn($br) => self::matchGroup($br, $filter))) : $b['rows'];
                $vals = [];
                foreach ($pool as $br) { if ($field === '' || array_key_exists($field, $br)) { $vals[] = $br[$field] ?? null; } }
                $r[$target] = self::aggregateValue(strtolower((string) ($a['func'] ?? 'count')), $vals);
            }
            $out[] = $r;
        }
        return $out;
    }

    /** doc-view-577：聚合函数全集（含空值语义：记录个数含空值，拼接去空值） */
    private static function aggregateValue(string $func, array $vals): mixed
    {
        $nonNull = array_values(array_filter($vals, static fn($v) => $v !== null));
        $numbers = array_values(array_filter($vals, static fn($v) => is_numeric($v)));
        return match ($func) {
            'count', 'record_count' => count($vals), // FDL「记录个数」含空值
            'distinct_count' => count(array_unique(array_map('strval', $nonNull))),
            'sum' => array_sum($numbers),
            'avg' => $numbers ? array_sum($numbers) / count($numbers) : null,
            'min' => $nonNull ? min($nonNull) : null,
            'max' => $nonNull ? max($nonNull) : null,
            'median' => self::median($numbers),
            'variance' => self::variance($numbers, false),
            'stddev' => self::variance($numbers, true),
            'concat_distinct' => implode('/', array_values(array_unique(array_filter(
                array_map('strval', $nonNull), static fn($v) => $v !== '')))),
            'first' => $nonNull[0] ?? null,
            'last' => $nonNull ? $nonNull[count($nonNull) - 1] : null,
            'earliest' => $nonNull ? min(array_map(static fn($v) => (string) $v, $nonNull)) : null,
            'latest' => $nonNull ? max(array_map(static fn($v) => (string) $v, $nonNull)) : null,
            default => throw new \RuntimeException('不支持的聚合函数: ' . $func),
        };
    }

    private static function median(array $nums): ?float
    {
        if (!$nums) { return null; }
        $s = $nums; sort($s, SORT_NUMERIC);
        $n = count($s); $mid = intdiv($n, 2);
        return $n % 2 ? (float) $s[$mid] : ((float) $s[$mid - 1] + (float) $s[$mid]) / 2;
    }

    private static function variance(array $nums, bool $sqrt): ?float
    {
        $n = count($nums);
        if ($n < 2) { return null; }
        $mean = array_sum($nums) / $n;
        $sum = 0.0;
        foreach ($nums as $v) { $sum += ((float) $v - $mean) ** 2; }
        $res = $sum / ($n - 1);
        return $sqrt ? sqrt($res) : $res;
    }

    /**
     * 数据关联（doc-view-35/45）：
     * - type: left/right/inner/full（outer 为 full 别名）
     * - keys: [{left,right}] 多字段「且」关系；空则回退 leftKey/rightKey
     * - input: 字符串=单右表；数组=多表串行关联（左表自动取上一步结果）
     * - outputFields: 输出字段白名单；renameSuffix: 同名字段后缀 1/2/3
     */
    private static function joinRows(array $cfg, array $rows, callable $fetchInput): array
    {
        $rawInput = $cfg['input'] ?? $cfg['inputs'] ?? '';
        $names = is_array($rawInput)
            ? array_values(array_filter($rawInput, 'is_string'))
            : [trim((string) $rawInput)];
        $names = array_values(array_filter($names, static fn($n) => $n !== ''));
        if (!$names) { throw new \RuntimeException('数据关联需配置具名辅助输入'); }

        $result = $rows;
        foreach ($names as $name) {
            $result = self::joinPair($cfg, $result, $fetchInput((string) $name));
        }
        return $result;
    }

    /** 单对表关联：left × right → out */
    private static function joinPair(array $cfg, array $left, array $right): array
    {
        $type = strtolower((string) ($cfg['type'] ?? 'left'));
        if ($type === 'outer') { $type = 'full'; }
        if (!in_array($type, ['left', 'right', 'inner', 'full'], true)) {
            throw new \RuntimeException('关联类型仅支持 left/right/inner/full(outer)');
        }
        $pairs = [];
        foreach (is_array($cfg['keys'] ?? null) ? $cfg['keys'] : [] as $pair) {
            if (!is_array($pair)) { continue; }
            $l = (string) ($pair['left'] ?? ''); $r = (string) ($pair['right'] ?? '');
            if ($l !== '' && $r !== '') { $pairs[] = [$l, $r]; }
        }
        if (!$pairs) {
            $lk = (string) ($cfg['leftKey'] ?? ''); $rk = (string) ($cfg['rightKey'] ?? '');
            if ($lk === '' || $rk === '') { throw new \RuntimeException('数据关联需配置连接字段（keys 或 leftKey/rightKey）'); }
            $pairs[] = [$lk, $rk];
        }
        $prefix = (string) ($cfg['prefix'] ?? '');
        $suffixOn = (bool) ($cfg['renameSuffix'] ?? ($prefix === ''));
        $fields = array_values(array_filter(is_array($cfg['outputFields'] ?? null) ? $cfg['outputFields'] : [], 'is_string'));
        $keyOf = static function (array $row, bool $isLeft) use ($pairs): string {
            $parts = [];
            foreach ($pairs as $p) { $parts[] = (string) ($row[$p[$isLeft ? 0 : 1]] ?? ''); }
            return md5(json_encode($parts, JSON_UNESCAPED_UNICODE));
        };
        $index = [];
        foreach ($right as $r) { if (is_array($r)) { $index[$keyOf($r, false)][] = $r; } }
        $rightCols = [];
        foreach ($right as $r) { if (is_array($r)) { foreach (array_keys($r) as $k) { $rightCols[$k] = true; } } }
        $leftCols = [];
        foreach ($left as $r) { if (is_array($r)) { foreach (array_keys($r) as $k) { $leftCols[$k] = true; } } }
        $merge = static function (array $a, array $b) use ($prefix, $suffixOn): array {
            foreach ($b as $k => $v) {
                $name = $prefix !== '' ? $prefix . $k : (string) $k;
                if ($suffixOn && array_key_exists($name, $a)) {
                    $i = 1;
                    while (array_key_exists($name . $i, $a)) { $i++; }
                    $name = $name . $i;
                }
                $a[$name] = $v;
            }
            return $a;
        };
        $project = static function (array $row) use ($fields): array {
            if (!$fields) { return $row; }
            $out = [];
            foreach ($fields as $f) { if (array_key_exists($f, $row)) { $out[$f] = $row[$f]; } }
            return $out;
        };
        $nullRight = array_fill_keys(array_keys($rightCols), null);
        $nullLeft = array_fill_keys(array_keys($leftCols), null);
        $matched = [];
        $out = [];
        // 右连接以右表为基础，左循环不产出（全部由下方右循环统一输出），避免重复行
        foreach ($type === 'right' ? [] : $left as $row) {
            if (!is_array($row)) { continue; }
            $k = $keyOf($row, true);
            $hits = $index[$k] ?? [];
            if ($hits) {
                foreach ($hits as $hit) { $out[] = $project($merge($row, $hit)); }
                $matched[$k] = true;
            } elseif ($type === 'left' || $type === 'full') {
                $out[] = $project($merge($row, $nullRight));
            }
        }
        if ($type === 'right' || $type === 'full') {
            $leftIndex = [];
            foreach ($left as $r) { if (is_array($r)) { $leftIndex[$keyOf($r, true)][] = $r; } }
            foreach ($right as $r) {
                if (!is_array($r)) { continue; }
                $k = $keyOf($r, false);
                if ($type === 'right') {
                    $hits = $leftIndex[$k] ?? [];
                    if ($hits) { foreach ($hits as $hit) { $out[] = $project($merge($r, $hit)); } continue; }
                } elseif (isset($matched[$k])) { continue; }
                // 右表为基础：保留右表同名字段原名，左表冲突列加后缀
                $out[] = $project($merge($r, $nullLeft));
            }
        }
        return $out;
    }

    /**
     * 数据比对（doc-view-456/12/476）：
     * - 主键映射 pk 可多字段；比对字段 fields 多选（仅这些字段识别更新）
     * - 自动生成标记列 fdl_comparison_type：Identical/Changed/Added/Removed（可自定义 values）
     * - swap: 一键互换比对源；rightFields: 比对表返回字段（简道云 _id，重名后缀 1/2）
     * - detail: 输出主键/比对字段的逐项比对详情统计（写入 ctx::_last_compare_detail）
     */
    private static function compareRows(array $cfg, array $rows, array $fetchInputRows, array &$ctx): array
    {
        $right = $fetchInputRows;
        $left = $rows;
        if (!empty($cfg['swap'])) { $left = $right; $right = $rows; }

        $pk = array_values(array_filter(($cfg['pk'] ?? []), 'is_string'));
        if (!$pk) { throw new \RuntimeException('数据比对需配置逻辑主键 pk'); }
        $mark = (string) ($cfg['markField'] ?? 'fdl_comparison_type');
        $values = array_merge(['new' => 'Added', 'removed' => 'Removed', 'changed' => 'Changed', 'same' => 'Identical'],
            is_array($cfg['values'] ?? null) ? $cfg['values'] : []);
        $fields = array_values(array_filter(($cfg['fields'] ?? []), 'is_string'));
        $rightFields = array_values(array_filter(($cfg['rightFields'] ?? []), 'is_string'));
        $keyOf = static fn(array $r) => md5(json_encode(array_map(static fn($k) => (string) ($r[$k] ?? ''), $pk), JSON_UNESCAPED_UNICODE));
        $rightIndex = [];
        foreach ($right as $r) { if (is_array($r)) { $rightIndex[$keyOf($r)] = $r; } }
        $leftIndex = [];
        foreach ($left as $r) { if (is_array($r)) { $leftIndex[$keyOf($r)] = $r; } }

        $detail = ['pk' => $pk, 'compareFields' => $fields, 'leftRows' => count($left), 'rightRows' => count($right),
                   'identical' => 0, 'changed' => 0, 'added' => 0, 'removed' => 0, 'fieldDiffs' => []];
        $out = [];
        foreach ($left as $r) {
            if (!is_array($r)) { continue; }
            $k = $keyOf($r);
            if (!isset($rightIndex[$k])) {
                $r[$mark] = $values['new']; $detail['added']++;
                foreach ($rightFields as $rf) { $r[self::uniqueField(array_keys($r), $rf)] = null; }
                $out[] = $r; continue;
            }
            $cmpFields = $fields ?: array_values(array_diff(array_keys($r), array_merge($pk, [$mark])));
            $diffs = [];
            foreach ($cmpFields as $f) {
                if ((string) ($r[$f] ?? '') !== (string) ($rightIndex[$k][$f] ?? '')) {
                    $diffs[$f] = ['left' => $r[$f] ?? null, 'right' => $rightIndex[$k][$f] ?? null];
                }
            }
            $changed = (bool) $diffs;
            $r[$mark] = $changed ? $values['changed'] : $values['same'];
            $detail[$changed ? 'changed' : 'identical']++;
            if ($diffs) { $detail['fieldDiffs'][] = ['key' => $k, 'diffs' => $diffs]; }
            foreach ($rightFields as $rf) {
                $target = self::uniqueField(array_keys($r), $rf);
                $r[$target] = $rightIndex[$k][$rf] ?? null;
            }
            $out[] = $r;
        }
        foreach ($right as $r) {
            if (!is_array($r) || isset($leftIndex[$keyOf($r)])) { continue; }
            $r[$mark] = $values['removed']; $detail['removed']++;
            foreach ($rightFields as $rf) { $r[self::uniqueField(array_keys($r), $rf)] = $r[$rf] ?? null; }
            $out[] = $r;
        }
        if (!empty($cfg['detail'])) { $ctx['_last_compare_detail'] = $detail; }
        return $out;
    }

    /** 同名字段自动加后缀：column, column1, column2 ...（doc-view-35/456 重名字段规则） */
    private static function uniqueField(array $existing, string $name): string
    {
        if (!in_array($name, $existing, true)) { return $name; }
        $i = 1;
        while (in_array($name . $i, $existing, true)) { $i++; }
        return $name . $i;
    }

    /**
     * 上下合并（doc-view-562）：
     * - input: 字符串=单表；数组=多表；主输入 + 具名辅助输入上下拼接
     * - mode: distinct（合并去重）/ all（合并不去重，distinct=true 为旧别名）
     * - mappingMode: name（同名/模糊）/ order（顺序）/ custom（columns 手动映射）
     * - columns: [{name:'结果列', sources:{输入名:'源字段'}}]
     * - resultFields: 结果字段重命名与列顺序；无对应字段填 null
     */
    private static function unionRows(array $cfg, array $rows, callable $fetchInput): array
    {
        $rawInput = $cfg['input'] ?? $cfg['inputs'] ?? '';
        $names = is_array($rawInput)
            ? array_values(array_filter($rawInput, 'is_string'))
            : [trim((string) $rawInput)];
        $names = array_values(array_filter($names, static fn($n) => $n !== ''));
        $tables = [['name' => (string) ($cfg['mainName'] ?? 'main'), 'rows' => $rows]];
        foreach ($names as $name) { $tables[] = ['name' => (string) $name, 'rows' => $fetchInput((string) $name)]; }

        $mode = strtolower((string) ($cfg['mode'] ?? (!empty($cfg['distinct']) ? 'distinct' : 'all')));
        if (!in_array($mode, ['distinct', 'all'], true)) { throw new \RuntimeException('上下合并方式仅支持 distinct/all'); }
        $mappingMode = strtolower((string) ($cfg['mappingMode'] ?? 'name'));
        if (!in_array($mappingMode, ['name', 'order', 'custom'], true)) {
            throw new \RuntimeException('上下合并字段映射仅支持 name/order/custom');
        }

        $columns = is_array($cfg['columns'] ?? null) ? $cfg['columns'] : [];
        $resultFields = array_values(array_filter(is_array($cfg['resultFields'] ?? null) ? $cfg['resultFields'] : [], 'is_string'));
        $norm = static fn(string $s) => strtolower(preg_replace('/\s+/u', '', $s) ?? '');
        $firstCols = [];
        foreach (($tables[0]['rows'] ?? []) as $r) { if (is_array($r)) { foreach (array_keys($r) as $k) { $firstCols[] = (string) $k; } } }
        $firstCols = array_values(array_unique($firstCols));

        // 构造结果列：[结果字段名 => [输入名 => 源字段名]]
        $defs = [];
        if ($mappingMode === 'custom') {
            if (!$columns) { throw new \RuntimeException('手动映射需配置 columns'); }
            foreach ($columns as $col) {
                if (!is_array($col)) { continue; }
                $name = (string) ($col['name'] ?? '');
                if ($name === '') { continue; }
                $sources = [];
                foreach (is_array($col['sources'] ?? null) ? $col['sources'] : [] as $tn => $sf) {
                    if (is_string($sf) && $sf !== '') { $sources[(string) $tn] = $sf; }
                }
                $defs[$name] = $sources;
            }
        } elseif ($mappingMode === 'order') {
            foreach ($firstCols as $idx => $c) {
                foreach ($tables as $t) {
                    $cols = [];
                    foreach (($t['rows'] ?? []) as $r) { if (is_array($r)) { foreach (array_keys($r) as $k) { $cols[] = (string) $k; } } }
                    $cols = array_values(array_unique($cols));
                    if (isset($cols[$idx])) { $defs[$c][$t['name']] = $cols[$idx]; }
                }
            }
        } else {
            $all = [];
            foreach ($tables as $t) {
                foreach (($t['rows'] ?? []) as $r) { if (is_array($r)) { foreach (array_keys($r) as $k) { $all[(string) $k] = true; } } }
            }
            foreach (array_keys($all) as $c) {
                $defs[$c] = [];
                foreach ($tables as $t) {
                    foreach (($t['rows'] ?? []) as $r) {
                        if (!is_array($r)) { continue; }
                        foreach (array_keys($r) as $k) {
                            if ($norm((string) $k) === $norm((string) $c)) { $defs[$c][$t['name']] = (string) $k; break 2; }
                        }
                    }
                }
            }
        }

        // 结果字段重命名：resultFields 顺序对应 defs 顺序
        if ($resultFields) {
            $renamed = [];
            $i = 0;
            foreach ($defs as $name => $sources) { $renamed[$resultFields[$i] ?? $name] = $sources; $i++; }
            $defs = $renamed;
        }

        $out = [];
        foreach ($tables as $t) {
            foreach (($t['rows'] ?? []) as $r) {
                if (!is_array($r)) { continue; }
                $row = [];
                foreach ($defs as $name => $sources) {
                    $src = $sources[$t['name']] ?? null;
                    $row[$name] = ($src !== null && array_key_exists($src, $r)) ? $r[$src] : null;
                }
                $out[] = $row;
            }
        }
        if ($mode === 'distinct') {
            $seen = []; $uniq = [];
            foreach ($out as $r) {
                $k = md5(json_encode($r, JSON_UNESCAPED_UNICODE));
                if (!isset($seen[$k])) { $seen[$k] = 1; $uniq[] = $r; }
            }
            return $uniq;
        }
        return $out;
    }

    private static function jsonParse(array $cfg, array $rows): array
    {
        $src = (string) ($cfg['source'] ?? '');
        if ($src === '') { throw new \RuntimeException('JSON 解析需配置 source 字段'); }
        $path = trim((string) ($cfg['path'] ?? ''), '$./');
        $fields = is_array($cfg['fields'] ?? null) ? $cfg['fields'] : [];
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !array_key_exists($src, $row)) { continue; }
            $data = is_string($row[$src]) ? json_decode($row[$src], true) : $row[$src];
            if (!is_array($data)) { throw new \RuntimeException('JSON 解析失败：字段 ' . $src . ' 不是合法 JSON'); }
            $nodes = self::pathNodes($data, $path);
            foreach ($nodes as $node) {
                $r = $row;
                if (!$fields && is_array($node)) {
                    foreach ($node as $k => $v) {
                        if (is_scalar($v) || $v === null) { $r[(string) $k] = $v; }
                    }
                }
                foreach ($fields as $f) {
                    if (!is_array($f)) { continue; }
                    $fp = trim((string) ($f['path'] ?? ''), '$./');
                    $target = (string) ($f['target'] ?? $fp);
                    $vals = self::pathNodes($node, $fp);
                    $v = $vals[0] ?? null;
                    $r[$target] = is_scalar($v) || $v === null
                        ? self::cast($v, (string) ($f['type'] ?? ''), $fp)
                        : json_encode($v, JSON_UNESCAPED_UNICODE);
                }
                unset($r[$src]);
                $out[] = $r;
            }
        }
        return $out;
    }

    /** 点分路径：返回命中的节点数组；数组节点逐个返回，对象节点返回自身 */
    private static function pathNodes(mixed $data, string $path): array
    {
        if ($path === '') { return is_array($data) && array_is_list($data) ? $data : [$data]; }
        $cur = [$data];
        foreach (explode('.', $path) as $seg) {
            if ($seg === '') { continue; }
            $next = [];
            foreach ($cur as $node) {
                if (!is_array($node)) { continue; }
                if (array_key_exists($seg, $node)) { $next[] = $node[$seg]; }
                elseif (array_is_list($node)) {
                    foreach ($node as $item) { if (is_array($item) && array_key_exists($seg, $item)) { $next[] = $item[$seg]; } }
                }
            }
            $cur = $next;
        }
        $out = [];
        foreach ($cur as $node) {
            if (is_array($node) && array_is_list($node)) { foreach ($node as $n) { $out[] = $n; } }
            else { $out[] = $node; }
        }
        return $out;
    }

    private static function xmlParse(array $cfg, array $rows): array
    {
        $src = (string) ($cfg['source'] ?? '');
        if ($src === '') { throw new \RuntimeException('XML 解析需配置 source 字段'); }
        $rowPath = array_values(array_filter(explode('.', trim((string) ($cfg['rowXPath'] ?? '*'), '/.')), 'strlen'));
        $fields = is_array($cfg['fields'] ?? null) ? $cfg['fields'] : [];
        $ns = is_array($cfg['namespaces'] ?? null) ? $cfg['namespaces'] : [];
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !array_key_exists($src, $row)) { continue; }
            $xml = (string) $row[$src];
            if (strlen($xml) > 2097152) { throw new \RuntimeException('XML 解析超过 2MB 上限'); }
            $doc = @simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);
            if ($doc === false) { throw new \RuntimeException('XML 解析失败：字段 ' . $src); }
            if ($rowPath && $rowPath[0] === $doc->getName()) { array_shift($rowPath); }
            $nodes = [$doc];
            foreach ($rowPath as $seg) {
                $next = [];
                foreach ($nodes as $node) {
                    foreach (self::xmlChildren($node, $seg, $ns) as $child) { $next[] = $child; }
                }
                $nodes = $next;
            }
            foreach ($nodes as $node) {
                $r = $row;
                if (!$fields) {
                    foreach ($node->children() as $child) { $r[$child->getName()] = trim((string) $child); }
                }
                foreach ($fields as $f) {
                    if (!is_array($f)) { continue; }
                    $fp = (string) ($f['path'] ?? $f['name'] ?? '');
                    $target = (string) ($f['target'] ?? $f['name'] ?? $fp);
                    $found = self::xmlFirst($node, $fp, $ns);
                    $r[$target] = $found === null ? null : self::cast(trim((string) $found), (string) ($f['type'] ?? ''), $fp);
                }
                unset($r[$src]);
                $out[] = $r;
            }
        }
        return $out;
    }

    private static function xmlChildren(\SimpleXMLElement $node, string $name, array $ns): array
    {
        $prefix = ''; $local = $name;
        if (str_contains($name, ':')) { [$prefix, $local] = explode(':', $name, 2); }
        $uri = $prefix !== '' ? (string) ($ns[$prefix] ?? '') : '';
        $set = $uri !== '' ? $node->children($uri) : $node->children();
        $out = [];
        foreach ($set as $child) {
            if ($name === '*' || $child->getName() === $local) { $out[] = $child; }
        }
        return $out;
    }

    private static function xmlFirst(\SimpleXMLElement $node, string $path, array $ns): ?\SimpleXMLElement
    {
        $parts = array_values(array_filter(explode('.', trim($path, '/.')), 'strlen'));
        $cur = [$node];
        foreach ($parts as $part) {
            $next = [];
            foreach ($cur as $n) { foreach (self::xmlChildren($n, $part, $ns) as $c) { $next[] = $c; } }
            if (!$next) { return null; }
            $cur = $next;
        }
        return $cur[0] ?? null;
    }

    private static function jsonGenerate(array $cfg, array $rows): array
    {
        $target = (string) ($cfg['target'] ?? 'JSON_DATA');
        $structure = is_array($cfg['structure'] ?? null) ? $cfg['structure'] : [];
        $wrap = !empty($cfg['wrapArray']);
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) { continue; }
            $row[$target] = json_encode(self::buildJson($structure, $row), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $out[] = $row;
        }
        if ($wrap) {
            $joined = implode(',', array_map(static fn($r) => (string) ($r[$target] ?? ''), $out));
            return [[$target => '[' . $joined . ']']];
        }
        return $out;
    }

    private static function buildJson(mixed $spec, array $row): mixed
    {
        if (is_string($spec)) {
            if (preg_match('/^\{([A-Za-z_\x{4e00}-\x{9fa5}][A-Za-z0-9_\x{4e00}-\x{9fa5}]*)\}$/u', $spec, $m)) {
                return $row[$m[1]] ?? null;
            }
            return $spec;
        }
        if (is_array($spec)) {
            $out = [];
            foreach ($spec as $k => $v) {
                if (is_int($k)) { $out[] = self::buildJson($v, $row); }
                elseif (str_ends_with((string) $k, '[]')) { $out[substr((string) $k, 0, -2)] = [self::buildJson($v, $row)]; }
                else { $out[$k] = self::buildJson($v, $row); }
            }
            return $out;
        }
        return $spec;
    }

    private static function rowColumn(array $cfg, array $rows): array
    {
        $mode = (string) ($cfg['mode'] ?? 'columns_to_rows');
        if ($mode === 'columns_to_rows') {
            $cols = [];
            $rowValues = is_array($cfg['rowValues'] ?? null) ? $cfg['rowValues'] : [];
            foreach ((array) ($cfg['columns'] ?? []) as $c) {
                if (is_array($c)) {
                    $source = (string) ($c['source'] ?? '');
                    if ($source !== '') { $cols[] = $source; $rowValues[$source] = (string) ($c['rowValue'] ?? $source); }
                } elseif (is_string($c)) { $cols[] = $c; }
            }
            $cols = array_values(array_unique($cols));
            $nameField = (string) ($cfg['nameField'] ?? 'field');
            $valueField = (string) ($cfg['valueField'] ?? 'value');
            if (!$cols) { throw new \RuntimeException('列转行需配置 columns'); }
            $out = [];
            foreach ($rows as $row) {
                if (!is_array($row)) { continue; }
                foreach ($cols as $c) {
                    $r = array_diff_key($row, array_flip($cols));
                    $r[$nameField] = (string) ($rowValues[$c] ?? $c);
                    $v = $row[$c] ?? null;
                    $r[$valueField] = ($v === '' || $v === null) ? null : $v; // doc-11：空串/Null → Null
                    $out[] = $r;
                }
            }
            return $out;
        }
        if ($mode === 'rows_to_columns') {
            $groupBy = array_values(array_filter(($cfg['groupBy'] ?? []), 'is_string'));
            $nameField = (string) ($cfg['nameField'] ?? 'field');
            $valueField = (string) ($cfg['valueField'] ?? 'value');
            $targets = is_array($cfg['targetFields'] ?? null) ? $cfg['targetFields'] : [];
            $rename = []; $pivotValues = [];
            foreach ($targets as $tf) {
                if (!is_array($tf)) { continue; }
                $v = (string) ($tf['value'] ?? '');
                if ($v === '' || (array_key_exists('selected', $tf) && !$tf['selected'])) { continue; }
                $pivotValues[$v] = (string) ($tf['name'] ?? $v);
            }
            $maxColumns = (int) ($cfg['maxColumns'] ?? 300);
            if (count($pivotValues) > $maxColumns) { throw new \RuntimeException('行转列生成列数超过上限 ' . $maxColumns); }
            $buckets = [];
            foreach ($rows as $row) {
                if (!is_array($row)) { continue; }
                $key = md5(json_encode(array_map(static fn($k) => $row[$k] ?? '', $groupBy), JSON_UNESCAPED_UNICODE));
                if (!isset($buckets[$key])) { $buckets[$key] = ['base' => array_intersect_key($row, array_flip($groupBy)), 'vals' => []]; }
                $pv = (string) ($row[$nameField] ?? '');
                if ($pivotValues && !array_key_exists($pv, $pivotValues)) { continue; }
                if (array_key_exists($pv, $buckets[$key]['vals'])) {
                    throw new \RuntimeException('行转列：分组键与转换值重复（' . $pv . '），请先使用「分组汇总」');
                }
                $buckets[$key]['vals'][$pv] = $row[$valueField] ?? null;
            }
            $out = [];
            foreach ($buckets as $b) {
                $r = $b['base'];
                foreach ($pivotValues as $v => $name) { $r[$name] = $b['vals'][$v] ?? null; }
                $out[] = $r;
            }
            return $out;
        }
        throw new \RuntimeException('行列转换模式不支持: ' . $mode);
    }

    /**
     * 值替换（doc-view-574 / 846）：
     * - fieldRules[]：每组可含多个待替换字段；resultMode=replace_original|add_column
     * - ruleSource=inline|global；ruleType=replace|encrypt|formula
     * - 替换结果恒为文本；"null" 字符串与 NULL 严格区分
     * - noMatch：keep_original|custom|empty_string|null_value
     */
    private static function valueReplace(array $cfg, array $rows, array &$ctx): array
    {
        require_once __DIR__ . '/CleanRuleRuntime.php';
        $groups = is_array($cfg['fieldRules'] ?? null) ? $cfg['fieldRules'] : [];
        if (!$groups && !empty($cfg['fields'])) {
            $groups = [['fields' => $cfg['fields']] + $cfg];
        }
        if (!$groups) { throw new \RuntimeException('值替换需配置 fieldRules（待替换字段）'); }

        // 全局规则：优先取管线注入的规范化规则，其次取配置内联的 clean_rule 行
        $global = is_array($ctx['_cleanRules'] ?? null) ? $ctx['_cleanRules'] : null;
        if ($global === null) {
            $global = CleanRuleRuntime::normalize(
                is_array($cfg['globalRules'] ?? null) ? $cfg['globalRules'] : []
            );
        }

        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) { continue; }
            foreach ($groups as $gi => $g) {
                if (!is_array($g)) { continue; }
                $fields = array_values(array_filter(is_array($g['fields'] ?? null) ? $g['fields'] : [], 'is_string'));
                if (!$fields) { throw new \RuntimeException('值替换第 ' . ($gi + 1) . ' 组未选择待替换字段'); }
                $mode = strtolower((string) ($g['resultMode'] ?? 'replace_original'));
                if (!in_array($mode, ['replace_original', 'add_column'], true)) {
                    throw new \RuntimeException('替换结果处理仅支持 replace_original/add_column');
                }
                $ruleType = strtolower((string) ($g['ruleType'] ?? 'replace'));
                $sourceType = strtolower((string) ($g['ruleSource'] ?? 'inline'));
                if (!in_array($ruleType, ['replace', 'encrypt', 'formula'], true)) {
                    throw new \RuntimeException('规则类型仅支持 replace/encrypt/formula');
                }
                if (!in_array($sourceType, ['inline', 'global'], true)) {
                    throw new \RuntimeException('规则来源仅支持 inline/global');
                }
                if ($sourceType === 'global' && $ruleType !== 'replace' && $ruleType !== 'encrypt' && $ruleType !== 'formula') {
                    throw new \RuntimeException('规则来源非法');
                }
                $names = is_array($g['newColumnNames'] ?? null) ? $g['newColumnNames'] : [];
                $noMatch = is_array($g['noMatch'] ?? null) ? $g['noMatch'] : [];

                foreach ($fields as $field) {
                    if (!array_key_exists($field, $row)) {
                        throw new \RuntimeException('值替换字段不存在: ' . $field);
                    }
                    $target = $field;
                    if ($mode === 'add_column') {
                        $defaultName = $field . '_替换';
                        $target = (string) ($names[$field] ?? $defaultName);
                        // doc-875 源字段自身含空格（product name）时，FDL 默认新列名沿用 原字段名_替换
                        $isDefault = $target === $defaultName;
                        if (!preg_match('/^[\p{L}\p{N}_]{1,63}$/u', $target)
                            && !($isDefault && preg_match('/^[\p{L}\p{N}_ ]{1,63}$/u', $target))) {
                            throw new \RuntimeException('新增列列名非法（仅字母/数字/下划线/中文，≤63 字符，不含空格）: ' . $target);
                        }
                    }
                    $hit = self::applyOneReplaceRule($g, $ruleType, $sourceType, $field, $row[$field], $global, $ctx);
                    if ($hit === null) {
                        $policy = strtolower((string) ($noMatch['policy'] ?? 'keep_original'));
                        $row[$target] = match ($policy) {
                            'keep_original' => $row[$field],
                            'custom' => self::nonEmptyCustom($noMatch['customValue'] ?? null, '不满足替换的值'),
                            'empty_string' => '',
                            'null_value' => null,
                            default => throw new \RuntimeException('不满足替换的值处理方式不支持: ' . $policy),
                        };
                    } else {
                        $row[$target] = $hit;
                    }
                }
            }
            $out[] = $row;
        }
        return $out;
    }

    private static function nonEmptyCustom(mixed $v, string $label): string
    {
        $s = (string) $v;
        if ($s === '') { throw new \RuntimeException($label . '选择自定义字符时不允许为空'); }
        return $s; // 输入 "null" 保持英文字符 null，不表示 NULL
    }

    /** 单字段应用一条替换规则；未命中返回 null */
    private static function applyOneReplaceRule(array $g, string $ruleType, string $sourceType,
        string $field, mixed $value, array $global, array &$ctx): mixed
    {
        if ($sourceType === 'global') {
            $id = (string) ($g['globalRuleId'] ?? $g['globalRuleName'] ?? '');
            if ($id === '') { throw new \RuntimeException('引用全局清洗规则需配置 globalRuleId'); }
            $rule = $global[$id] ?? null;
            if ($rule === null) {
                foreach ($global as $candidate) {
                    if (is_array($candidate) && (string) ($candidate['name'] ?? '') === $id) { $rule = $candidate; break; }
                }
            }
            if ($rule === null) { throw new \RuntimeException('全局清洗规则不存在: ' . $id); }
            if (strtolower((string) ($rule['type'] ?? '')) !== $ruleType) {
                throw new \RuntimeException('规则类型与全局清洗规则不一致: ' . $id);
            }
            $r = CleanRuleRuntime::apply($rule, $value, $field, $ctx);
            return $r['matched'] ? $r['value'] : null;
        }
        // 内联规则仅支持替换规则（加解密/公式只能引用全局规则）
        if ($ruleType !== 'replace') {
            throw new \RuntimeException($ruleType === 'encrypt' ? '加解密规则只能引用全局清洗规则' : '公式规则只能引用全局清洗规则');
        }
        $inline = is_array($g['inline'] ?? null) ? $g['inline'] : [];
        if (!$inline && isset($g['rules'])) { $inline = is_array($g['rules']) ? $g['rules'] : []; }
        $def = [
            'match_mode' => strtolower((string) ($inline['matchMode'] ?? 'exact')),
            'entries' => is_array($inline['entries'] ?? null) ? $inline['entries'] : [],
        ];
        if (!$def['entries'] && isset($inline['map']) && is_array($inline['map'])) {
            foreach ($inline['map'] as $k => $v) {
                $def['entries'][] = ['source' => ['kind' => 'custom', 'value' => (string) $k],
                                     'target' => ['kind' => 'custom', 'value' => (string) $v]];
            }
        }
        if (!$def['entries']) { throw new \RuntimeException('新建替换规则需配置至少一条 entries'); }
        $r = CleanRuleRuntime::apply(['type' => 'replace', 'definition' => $def], $value, $field, $ctx);
        return $r['matched'] ? $r['value'] : null;
    }
}
