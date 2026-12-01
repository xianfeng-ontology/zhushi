<?php
/**
 * 铸实 · FDL 式参数解析器（F1-1）
 * 依据：docs/FDL定时任务开发模式仿制-开发文档-20261122.md §3.3 / §5
 *
 * 语法：${abc} / ${节点名.字段} / ${任务名.节点名.字段} / 内置变量
 * 安全：只做白名单查找与替换；SQL 场景强制走 PDO 占位符，禁止字符串拼接值。
 * 边界：不执行 eval；未定义参数在 SQL 场景 fail loud，文本场景默认原样保留。
 */

namespace App\Etl;

final class ParamResolver
{
    private const TOKEN = '/\$\{([^{}]{1,128})\}/u';

    /**
     * 内置变量（F1-1b：对齐 FDL 实机 8 项中的 6 项，另 2 项为 opresult 引用走 lookup）
     * 实机清单：${cyctime} / ${workname} / ${prepose.successInfo} / ${prepose.failedInfo}
     *          / ${loopTimes} / 三种 opresult 引用
     * 边界：prepose.*Info 的上游节点名分隔符实机未明示，本地采用英文逗号；
     *      cyctime 由调度器经 opts 注入，缺失时用当前时间兜底并在 Runner meta 标注 fallback。
     */
    public static function builtins(array $ctx): array
    {
        $taskName = (string) ($ctx['task']['name'] ?? '');
        $loop = (int) ($ctx['loop_index'] ?? 1);
        $upstream = $ctx['upstream'] ?? [];
        $success = is_array($upstream['success'] ?? null) ? $upstream['success'] : [];
        $failed  = is_array($upstream['failed'] ?? null) ? $upstream['failed'] : [];
        $out = [
            'task_name' => $taskName,
            '任务名称' => $taskName,
            'workname' => $taskName,
            'loop_index' => $loop,
            '循环次数' => $loop,
            'loopTimes' => $loop,                       // 实机变量名（本地旧别名保留）
            'cyctime' => (string) ($ctx['cyctime'] ?? date('Y-m-d H:i:s')),
            'prepose.successInfo' => implode(',', array_map('strval', $success)),
            'prepose.failedInfo' => implode(',', array_map('strval', $failed)),
        ];
        // 循环项只在进入 FOREACH 后存在，避免设计期预解析把 ${loop_item} 提前替换为空
        if (array_key_exists('loop_item', $ctx)) {
            $out['loop_item'] = $ctx['loop_item'];
            $out['循环项'] = $ctx['loop_item'];
        }
        return $out;
    }

    /** 节点引用：节点名 / seq / 节点类型均可定位；未命中时原样返回（允许上下文未注入） */
    public static function nodeName(array $ctx, string $ref): string
    {
        $steps = $ctx['steps'] ?? [];
        foreach ($steps as $s) {
            if ((string) ($s['name'] ?? '') === $ref || (string) ($s['seq'] ?? '') === $ref) {
                return (string) $s['name'];
            }
        }
        foreach ($steps as $s) {
            if ((string) ($s['type'] ?? '') === $ref) { return (string) $s['name']; }
        }
        return $ref;
    }

    /** 参数查找：内置 > 参数表 > 节点输出；三段式先校验任务名 */
    public static function lookup(string $key, array $ctx): mixed
    {
        $key = trim($key);
        if ($key === '') { return null; }
        $builtins = self::builtins($ctx);
        if (array_key_exists($key, $builtins)) { return $builtins[$key]; }
        $params = $ctx['params'] ?? [];
        if (array_key_exists($key, $params)) { return $params[$key]; }
        // 调用任务传参：${parent.xxx} 来自父任务显式传递的参数
        if (str_starts_with($key, 'parent.')) {
            $pk = substr($key, 7);
            return $ctx['parent_params'][$pk] ?? null;
        }

        $parts = preg_split('/\s*\.\s*/u', $key) ?: [];
        if (count($parts) === 3) {
            $task = $ctx['task'] ?? [];
            $ref = (string) $parts[0];
            if ($ref !== (string) ($task['code'] ?? '') && $ref !== (string) ($task['name'] ?? '')) {
                return null;
            }
            $parts = [$parts[1], $parts[2]];
        }
        if (count($parts) === 2) {
            $node = self::nodeName($ctx, (string) $parts[0]);
            $nodeParams = $ctx['node_params'][$node] ?? [];
            $field = (string) $parts[1];
            return $nodeParams[$field] ?? null;
        }
        return null;
    }

    public static function hasToken(string $text): bool
    {
        return (bool) preg_match(self::TOKEN, $text);
    }

    /** 文本替换（脚本代码 / 通知模板 / 循环配置）；未定义默认保留 ${...} */
    public static function resolveText(string $text, array $ctx, bool $keepMissing = true): string
    {
        return preg_replace_callback(self::TOKEN, function (array $m) use ($ctx, $keepMissing): string {
            $v = self::lookup($m[1], $ctx);
            if ($v === null) { return $keepMissing ? $m[0] : ''; }
            if (is_array($v) || is_object($v)) { $v = json_encode($v, JSON_UNESCAPED_UNICODE); }
            if (is_bool($v)) { $v = $v ? '1' : '0'; }
            return (string) $v;
        }, $text) ?? $text;
    }

    /** 脚本代码替换：用 var_export 生成 PHP 字面量，避免把值裸拼进代码 */
    public static function resolveCode(string $code, array $ctx): string
    {
        return preg_replace_callback(self::TOKEN, function (array $m) use ($ctx): string {
            $v = self::lookup($m[1], $ctx);
            if ($v === null) { return $m[0]; }
            if (is_array($v) || is_object($v)) { $v = json_encode($v, JSON_UNESCAPED_UNICODE); }
            return var_export($v, true);
        }, $code) ?? $code;
    }

    /** 配置树递归替换（_ui / 数字 / 布尔保持不变） */
    public static function resolveArray(array $value, array $ctx): array
    {
        foreach ($value as $k => $v) {
            if (is_string($v)) { $value[$k] = self::resolveText($v, $ctx); }
            elseif (is_array($v)) { $value[$k] = self::resolveArray($v, $ctx); }
        }
        return $value;
    }

    /**
     * SQL 参数替换：${key} → :pN 并写入 $bind（PDO 绑定，杜绝注入）
     * 未定义参数直接报错，避免静默产出错数据。
     */
    public static function resolveSql(string $sql, array $ctx, array &$bind): string
    {
        $i = 0;
        // 对齐 FDL：'${param}' / "${param}" 整段替换为占位符，避免生成错误的 ':p0' 字符串字面量
        $pattern = '/\'(\$\{[^{}]{1,128}\})\'|"(\$\{[^{}]{1,128}\})"|(\$\{[^{}]{1,128}\})/u';
        return preg_replace_callback($pattern, function (array $m) use ($ctx, &$bind, &$i): string {
            $token = '';
            for ($g = 1; $g <= 3; $g++) {
                if (isset($m[$g]) && $m[$g] !== '') { $token = $m[$g]; break; }
            }
            $keyName = substr($token, 2, -1);
            $v = self::lookup($keyName, $ctx);
            if ($v === null) { throw new \RuntimeException('参数未定义: ' . $keyName); }
            $key = 'p' . ($i++);
            $bind[$key] = (is_array($v) || is_object($v))
                ? json_encode($v, JSON_UNESCAPED_UNICODE) : $v;
            return ':' . $key;
        }, $sql) ?? $sql;
    }

    /**
     * 运行期参数合并：任务参数先入，节点参数按 seq 后者覆盖前者（FDL 重名裁决）。
     * @param array $nodeOutputs [{name:string(节点名), seq:int, values:array}]
     */
    public static function merge(array $taskParams, array $nodeOutputs, array &$ctx, bool $dev): void
    {
        $ctx['params'] = [];
        $ctx['node_params'] = [];
        foreach ($taskParams as $p) {
            $ctx['params'][(string) $p['name']] = $p['value'];
        }
        usort($nodeOutputs, fn($a, $b) => (int) ($a['seq'] ?? 0) <=> (int) ($b['seq'] ?? 0));
        foreach ($nodeOutputs as $out) {
            $name = (string) ($out['name'] ?? '');
            if ($name === '') { continue; }
            $vals = is_array($out['values'] ?? null) ? $out['values'] : [];
            $ctx['node_params'][$name] = $vals;
            foreach ($vals as $k => $v) {
                $ctx['params'][(string) $k] = $v;   // 节点参数覆盖任务参数
            }
        }
        $ctx['dev'] = $dev;
    }
}
