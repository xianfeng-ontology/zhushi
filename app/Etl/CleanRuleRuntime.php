<?php
/**
 * 铸实 · 全局清洗规则运行时（FDL doc-view-846 / 574）
 *
 * 规则来源：clean_rule 表（op + pattern/replacement），或值替换算子内联规则。
 * 规则类型：替换（完全匹配/部分匹配）、加解密（AES/MD5/SHA1）、公式（@[column] 占位）。
 * 纪律：fail loud——未知枚举、非法正则、非法密钥长度、非白名单公式函数一律抛错，不伪造结果。
 */
namespace App\Etl;

class CleanRuleRuntime
{
    /** 内置规则：MD5/SHA1 为系统默认，不允许删除/修改（doc-846 §3.1） */
    public static function builtins(): array
    {
        return [
            ['id' => 'builtin_md5', 'name' => 'MD5加密', 'type' => 'encrypt', 'builtin' => true,
             'definition' => ['function' => 'MD5']],
            ['id' => 'builtin_sha1', 'name' => 'SHA1加密', 'type' => 'encrypt', 'builtin' => true,
             'definition' => ['function' => 'SHA1']],
        ];
    }

    /**
     * 把 clean_rule 表行规范化为规则数组。
     * pattern 存 JSON 时用其内容；否则按旧 op（trim/upper/lower/replace/regex/map）向后兼容。
     */
    public static function normalize(array $rows): array
    {
        $out = [];
        foreach (self::builtins() as $b) { $out[(string) $b['id']] = $b; }
        foreach ($rows as $r) {
            if (!is_array($r)) { continue; }
            $id = (string) ($r['id'] ?? $r['rule_id'] ?? '');
            $name = (string) ($r['name'] ?? '');
            if ($id === '' && $name === '') { continue; }
            if ($id === '') { $id = 'name:' . $name; }
            if ($name === '') { $name = $id; }
            $op = strtolower(trim((string) ($r['op'] ?? ($r['type'] ?? ''))));
            $def = [];
            $raw = $r['pattern'] ?? ($r['definition'] ?? '');
            if (is_string($raw) && trim($raw) !== '') {
                $decoded = json_decode(trim($raw), true);
                if (is_array($decoded)) { $def = $decoded; }
            } elseif (is_array($raw)) { $def = $raw; }
            $type = strtolower((string) ($def['type'] ?? ($r['rule_type'] ?? '')));
            if ($type === '') {
                $type = match ($op) {
                    'aes_encrypt', 'aes_decrypt', 'md5', 'sha1' => 'encrypt',
                    'formula' => 'formula',
                    default => 'replace',
                };
            }
            if (!in_array($type, ['replace', 'encrypt', 'formula'], true)) {
                throw new \RuntimeException('清洗规则 ' . $name . ' 类型非法: ' . $type);
            }
            if ($type === 'encrypt' && !isset($def['function'])) {
                $def['function'] = match ($op) {
                    'aes_decrypt' => 'AES_DECRYPT', 'md5' => 'MD5', 'sha1' => 'SHA1',
                    default => 'AES_ENCRYPT',
                };
            }
            if ($type === 'formula' && !isset($def['expression'])) {
                $def['expression'] = (string) ($r['replacement'] ?? '');
            }
            if ($type === 'replace' && !isset($def['entries'])) {
                $def = self::legacyReplaceDef($op, (string) ($r['pattern'] ?? ''), (string) ($r['replacement'] ?? ''));
            }
            if ($def['match_mode'] ?? null) {
                $def['match_mode'] = strtolower((string) $def['match_mode']);
            }
            $out[$id] = ['id' => $id, 'name' => $name, 'type' => $type,
                         'builtin' => !empty($r['builtin']), 'definition' => $def];
        }
        return $out;
    }

    /** 旧 clean_rule.op（trim/upper/lower/replace/regex/map）→ 新替换规则定义 */
    private static function legacyReplaceDef(string $op, string $pattern, string $replacement): array
    {
        $custom = static fn(string $v): array => ['kind' => 'custom', 'value' => $v];
        return match ($op) {
            'trim' => ['match_mode' => 'partial', 'entries' => [
                ['source' => ['kind' => 'regex', 'value' => '^\\s+|\\s+$'], 'target' => ['kind' => 'empty_string']]]],
            'upper' => ['match_mode' => 'partial', 'formula' => 'UPPER(@[column])'],
            'lower' => ['match_mode' => 'partial', 'formula' => 'LOWER(@[column])'],
            'replace' => ['match_mode' => 'exact', 'entries' => [
                ['source' => $custom($pattern), 'target' => $custom($replacement)]]],
            'regex' => ['match_mode' => 'partial', 'entries' => [
                ['source' => ['kind' => 'regex', 'value' => $pattern], 'target' => $custom($replacement)]]],
            'map' => self::mapEntries($pattern),
            default => throw new \RuntimeException('不支持的旧清洗算子: ' . $op),
        };
    }

    private static function mapEntries(string $json): array
    {
        $map = json_decode($json, true);
        if (!is_array($map)) { throw new \RuntimeException('map 清洗规则的 pattern 必须是 JSON 映射'); }
        $entries = [];
        foreach ($map as $k => $v) {
            $entries[] = ['source' => ['kind' => 'custom', 'value' => (string) $k],
                          'target' => ['kind' => 'custom', 'value' => (string) $v]];
        }
        return ['match_mode' => 'exact', 'entries' => $entries];
    }

    /**
     * 应用一条规则到单个值。
     * @return array{matched:bool,value:mixed}
     */
    public static function apply(array $rule, mixed $value, string $field, array &$ctx): array
    {
        $def = is_array($rule['definition'] ?? null) ? $rule['definition'] : [];
        $type = strtolower((string) ($rule['type'] ?? 'replace'));
        return match ($type) {
            'replace' => self::applyReplace($def, $value),
            'encrypt' => self::applyEncrypt($def, $value, $rule),
            'formula' => self::applyFormula($def, $value, $field, $ctx),
            default => throw new \RuntimeException('清洗规则类型不支持: ' . $type),
        };
    }

    private static function applyReplace(array $def, mixed $value): array
    {
        $mode = strtolower((string) ($def['match_mode'] ?? 'exact'));
        if (!in_array($mode, ['exact', 'partial'], true)) {
            throw new \RuntimeException('替换规则匹配方式仅支持 exact/partial');
        }
        $entries = is_array($def['entries'] ?? null) ? $def['entries'] : [];
        if (!$entries) { throw new \RuntimeException('替换规则需配置至少一条 entries'); }
        // doc-574/846：原值匹配到的值重复时，按第一条规则执行（保持数组顺序，不重排）
        foreach ($entries as $entry) {
            if (!is_array($entry)) { continue; }
            $src = is_array($entry['source'] ?? null) ? $entry['source'] : [];
            $tgt = is_array($entry['target'] ?? null) ? $entry['target'] : [];
            $hit = self::matchSource($src, $value, $mode);
            if (!$hit) { continue; }
            // 部分匹配：替换「匹配到的子串」，保留其余原文（doc-874 正则 \s+ → 空字符串）
            if ($mode === 'partial') {
                $kind = strtolower((string) ($src['kind'] ?? 'custom'));
                $needle = (string) ($src['value'] ?? '');
                $replacement = self::targetValue($tgt, (string) $value, $mode);
                if ($kind === 'regex') {
                    $out = @preg_replace('/' . str_replace('/', '\\/', $needle) . '/u', (string) $replacement, (string) $value);
                    if ($out === null) { throw new \RuntimeException('替换规则正则执行失败: ' . $needle); }
                    return ['matched' => true, 'value' => $out];
                }
                return ['matched' => true, 'value' => str_replace($needle, (string) $replacement, (string) $value)];
            }
            return ['matched' => true, 'value' => self::targetValue($tgt, (string) $value, $mode)];
        }
        if (isset($def['formula']) && is_string($def['formula']) && $def['formula'] !== '') {
            // 旧 upper/lower 规则的兼容通道：作为部分匹配通式处理
            return ['matched' => true, 'value' => $value];
        }
        return ['matched' => false, 'value' => $value];
    }

    /** 原值匹配：exact 支持 custom/empty_string/null_value；partial 支持 custom/regex */
    private static function matchSource(array $src, mixed $value, string $mode): bool
    {
        $kind = strtolower((string) ($src['kind'] ?? 'custom'));
        $allowed = $mode === 'exact' ? ['custom', 'empty_string', 'null_value'] : ['custom', 'regex'];
        if (!in_array($kind, $allowed, true)) {
            throw new \RuntimeException('替换规则原值类型 ' . $kind . ' 不适用于 ' . $mode . ' 匹配');
        }
        if ($kind === 'null_value') { return $value === null; }
        if ($kind === 'empty_string') { return $value === '' || $value === null; }
        $needle = (string) ($src['value'] ?? '');
        if ($needle === '') { throw new \RuntimeException('替换规则原值不能为空'); }
        if ($kind === 'regex') {
            if (@preg_match('/' . str_replace('/', '\\/', $needle) . '/u', (string) $value) === false) {
                throw new \RuntimeException('替换规则正则表达式非法: ' . $needle);
            }
            return @preg_match('/' . str_replace('/', '\\/', $needle) . '/u', (string) $value) === 1;
        }
        if ($mode === 'exact') { return (string) $value === $needle; }
        return str_contains((string) $value, $needle);
    }

    /** 替换值：exact 支持 custom/empty_string/null_value；partial 支持 custom/empty_string */
    private static function targetValue(array $tgt, string $original, string $mode): mixed
    {
        $kind = strtolower((string) ($tgt['kind'] ?? 'custom'));
        $allowed = $mode === 'exact' ? ['custom', 'empty_string', 'null_value'] : ['custom', 'empty_string'];
        if (!in_array($kind, $allowed, true)) {
            throw new \RuntimeException('替换规则替换值类型 ' . $kind . ' 不适用于 ' . $mode . ' 匹配');
        }
        return match ($kind) {
            'empty_string' => '',
            'null_value' => null,
            'custom' => (string) ($tgt['value'] ?? ''), // doc-574：替换结果恒为文本；"null" 只是字符串
            default => throw new \RuntimeException('未知替换值类型: ' . $kind),
        };
    }

    /** AES/MD5/SHA1：密钥按原始字符串字节使用，长度决定 AES-128/192/256 */
    private static function applyEncrypt(array $def, mixed $value, array $rule): array
    {
        $fn = strtoupper((string) ($def['function'] ?? 'AES_ENCRYPT'));
        $text = $value === null ? '' : (string) $value;
        if ($fn === 'MD5') { return ['matched' => true, 'value' => md5($text)]; }
        if ($fn === 'SHA1') { return ['matched' => true, 'value' => sha1($text)]; }
        if (!in_array($fn, ['AES_ENCRYPT', 'AES_DECRYPT'], true)) {
            throw new \RuntimeException('加解密规则函数仅支持 AES_ENCRYPT/AES_DECRYPT/MD5/SHA1');
        }
        $enc = strtolower((string) ($def['cipher_encoding'] ?? 'base64'));
        $mode = strtoupper((string) ($def['cipher_mode'] ?? 'ECB'));
        $pad = strtoupper((string) ($def['padding'] ?? 'PKCS'));
        if ($enc !== 'base64') { throw new \RuntimeException('密文编码当前仅支持 base64（未知值 fail loud）'); }
        if ($mode !== 'ECB') { throw new \RuntimeException('加密模式当前仅支持 ECB（未知值 fail loud）'); }
        if ($pad !== 'PKCS' && $pad !== 'PKCS7') { throw new \RuntimeException('填充模式当前仅支持 PKCS/PKCS7'); }
        $key = self::resolveKey($def);
        $len = strlen($key);
        if (!in_array($len, [16, 24, 32], true)) {
            throw new \RuntimeException('AES 密钥字节长度必须为 16/24/32，当前 ' . $len);
        }
        $cipher = 'aes-' . ($len * 8) . '-ecb';
        $out = $fn === 'AES_ENCRYPT'
            ? openssl_encrypt($text, $cipher, $key, OPENSSL_RAW_DATA)
            : openssl_decrypt($text, $cipher, $key, OPENSSL_RAW_DATA);
        if ($out === false) {
            throw new \RuntimeException('加解密规则执行失败: ' . ($rule['name'] ?? $fn));
        }
        return ['matched' => true, 'value' => $fn === 'AES_ENCRYPT' ? base64_encode($out) : $out];
    }

    private static function resolveKey(array $def): string
    {
        $source = strtolower((string) ($def['key_source'] ?? 'inline'));
        if ($source === 'env') {
            $name = (string) ($def['key_env'] ?? '');
            if ($name === '') { throw new \RuntimeException('AES 密钥 env 模式需配置 key_env'); }
            $env = getenv($name);
            if ($env === false || $env === '') { throw new \RuntimeException('AES 密钥环境变量未设置: ' . $name); }
            return $env;
        }
        if ($source !== 'inline') { throw new \RuntimeException('AES 密钥来源仅支持 inline/env'); }
        $key = (string) ($def['key'] ?? '');
        if ($key === '') { throw new \RuntimeException('AES 密钥不能为空'); }
        return $key;
    }

    /** 公式规则：@[column] 占位符 → 当前值；白名单函数，禁用聚合/窗口/任意调用 */
    private static function applyFormula(array $def, mixed $value, string $field, array &$ctx): array
    {
        $expr = (string) ($def['expression'] ?? (string) ($def['formula'] ?? ''));
        if (trim($expr) === '') { throw new \RuntimeException('公式规则 expression 不能为空'); }
        if (!str_contains($expr, '@[column]')) {
            throw new \RuntimeException('公式规则必须包含 @[column] 占位符');
        }
        if (preg_match('/#\{|\$\{|\b(sum|count|avg|row_number|rank|over)\s*\(/i', $expr)) {
            throw new \RuntimeException('公式规则不支持聚合/窗口函数或 #{}/${} 占位符；请改用 Spark SQL 或新增计算列');
        }
        $php = str_replace('@[column]', var_export($value === null ? '' : (string) $value, true), $expr);
        // 白名单函数 → PHP 函数调用（仅允许下列函数；其余函数调用一律拒绝）
        $map = [
            'LOWER' => 'mb_strtolower', 'UPPER' => 'mb_strtoupper', 'TRIM' => 'trim',
            'LEN' => 'mb_strlen', 'LEFT' => 'mb_substr', 'RIGHT' => null,
            'ABS' => 'abs', 'ROUND' => 'round', 'CEILING' => 'ceil', 'FLOOR' => 'floor',
            'ISNULL' => null, 'CONCATENATE' => null, 'REPLACE' => null, 'IF' => null,
        ];
        $php = preg_replace_callback('/\b([A-Za-z_][A-Za-z0-9_]*)\s*\(/', static function ($m) use ($map) {
            $fn = strtoupper($m[1]);
            if (!array_key_exists($fn, $map)) {
                throw new \RuntimeException('公式规则含非白名单函数: ' . $m[1]);
            }
            $target = $map[$fn];
            return ($target ?? ('__fdl_fn_' . $fn)) . '(';
        }, $php);
        // 清理后仅允许字面量、白名单函数名、运算符与括号，杜绝任意调用
        // 先剥离单双引号字符串字面量，避免把字面文本里的字母误判为标识符
        $residue = preg_replace("/'(?:\\\\.|[^'\\\\])*'|\"(?:\\\\.|[^\"\\\\])*\"/", '', $php);
        $residue = preg_replace('/(?:__fdl_fn_[A-Z_]+|\b(?:mb_strtolower|mb_strtoupper|trim|mb_strlen|mb_substr|abs|round|ceil|floor)\b)/', '', $residue);
        if (preg_match('/[A-Za-z_]/', $residue)) {
            throw new \RuntimeException('公式规则含不允许的标识符');
        }
        if (preg_match('/\b(eval|exec|system|shell_exec|passthru|include|require|fopen|fwrite|unlink|proc_|popen|`)\b/i', $php)) {
            throw new \RuntimeException('公式规则含禁用调用');
        }
        $helpers = self::formulaHelpers();
        extract($helpers, EXTR_SKIP);
        try {
            $result = eval('return ' . $php . ';');
        } catch (\Throwable $e) {
            throw new \RuntimeException('公式规则执行失败（字段 ' . $field . '）: ' . $e->getMessage());
        }
        return ['matched' => true, 'value' => $result];
    }

    /** 供 eval 使用的白名单函数实现（按 FDL 语义） */
    private static function formulaHelpers(): array
    {
        return [
            '__fdl_fn_IF' => static fn($c, $a, $b) => $c ? $a : $b,
            '__fdl_fn_ISNULL' => static fn($v) => $v === null || $v === '',
            '__fdl_fn_CONCATENATE' => static fn(...$args) => implode('', array_map(static fn($v) => (string) $v, $args)),
            // FDL REPLACE(完整文本, 起始位置, 长度, 新文本)：起始位置从 1 开始
            '__fdl_fn_REPLACE' => static function ($text, $start, $len, $new) {
                return mb_substr((string) $text, 0, max(0, (int) $start - 1)) . (string) $new
                    . mb_substr((string) $text, max(0, (int) $start - 1) + (int) $len);
            },
            '__fdl_fn_RIGHT' => static fn($text, $len) => mb_substr((string) $text, -max(1, (int) $len)),
        ];
    }
}
