<?php
/**
 * 铸实 · GF05 数据源 AI 配置建议（2026-11-23）
 * 复用 LlmClient：自然语言 → 配置建议 JSON；服务端白名单清洗 + 必填校验。
 * 铁律：只返回建议，不写库、不测试连接；凭据只接受 secrets 引用名，缺失字段宁可留空。
 */
namespace App\Services;

use App\Connectors\DataSourceTypes;

require_once dirname(__DIR__) . '/Connectors/DataSourceTypes.php';

if (class_exists(__NAMESPACE__ . '\\DatasourceAiService', false)) { return; }

final class DatasourceAiService
{
    /** 组装 prompt（纯函数，可单独验证） */
    public static function buildMessages(string $type, string $desc): array
    {
        $rules = DataSourceTypes::rules($type);
        $examples = DataSourceTypes::examples($type);
        $label = DataSourceTypes::all()[$type]['label'] ?? $type;
        $lines = [];
        foreach ($rules as $k => $r) {
            $ex = $examples[$k] ?? ($r['default'] ?? '');
            $exText = is_scalar($ex) ? (string) $ex : json_encode($ex, JSON_UNESCAPED_UNICODE);
            $lines[] = '- ' . $k . ' [' . ($r['type'] ?? 'string') . (!empty($r['required']) ? ',必填' : '')
                . '] ' . ($r['desc'] ?? '') . '；样例：' . $exText;
        }
        $system = '你是严谨的数据源配置助手。只输出一个 JSON 对象，不要解释文字或 Markdown 围栏。'
            . 'config 里的字段只能来自给定字段清单，不得发明新字段。'
            . '严禁编造主机、端口、库名、URL、口令：用户没描述的字段填空字符串或空数组，并把字段名写入 missing。'
            . '用户名/口令字段只填 secrets.ini 的引用名（如 ERP_PG_USER），禁止任何明文密码或 token。'
            . '你只做配置建议，不执行连接、不写数据库。';
        $user = '数据源类型：' . $type . '（' . $label . "）\n"
            . "配置字段清单：\n" . implode("\n", $lines)
            . "\n\n用户需求：" . mb_substr($desc, 0, 2000)
            . "\n\n输出 JSON：{\"code\":\"大写下划线的引用码\",\"name\":\"显示名\",\"note\":\"一句话备注\","
            . "\"config\":{字段名:值},\"explanation\":\"简述依据与不确定项\",\"missing\":[\"未提供的字段名\"]}";
        return [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $user],
        ];
    }

    /** 调 AI → 清洗 → 校验，返回统一结构 */
    public static function suggest(string $type, string $desc): array
    {
        $t = DataSourceTypes::normalize($type);
        if ($t === null) { return ['ok' => false, 'error' => '未知数据源类型: ' . $type]; }
        $desc = trim($desc);
        if ($desc === '') { return ['ok' => false, 'error' => '请描述数据源（主机/库名/要读的表/凭据引用名）']; }
        if (mb_strlen($desc) > 2000) { return ['ok' => false, 'error' => '描述过长（最多 2000 字）']; }

        require_once dirname(__DIR__, 2) . '/core/EngineAuth.php';
        require_once __DIR__ . '/LlmClient.php';
        try {
            $j = \LlmClient::parseToJson(self::buildMessages($t, $desc));
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'AI 调用失败: ' . $e->getMessage()];
        }
        if (!is_array($j) || !is_array($j['config'] ?? null)) {
            return ['ok' => false, 'error' => 'AI 未返回有效配置，请手动填写或改写描述再试'];
        }

        $rules = DataSourceTypes::rules($t);
        $cfg = DataSourceTypes::sanitizeConfig($t, $j['config']);
        // 整数空值/0 回落到注册表默认值，避免 AI 把 limit 硬填成 0
        foreach ($rules as $k => $r) {
            if (($r['type'] ?? '') === 'int' && (int) ($cfg[$k] ?? 0) === 0 && (int) ($r['default'] ?? 0) > 0) {
                $cfg[$k] = (int) $r['default'];
            }
        }
        [$valid, $err] = DataSourceTypes::validateConfig($t, $cfg);

        // missing 只提示必填项；可选字段由 explanation 表达，避免误导用户
        $missing = [];
        foreach ($rules as $k => $r) {
            if (!empty($r['required']) && (string) ($cfg[$k] ?? '') === '') { $missing[] = $k; }
        }
        foreach (($j['missing'] ?? []) as $m) {
            if (is_string($m) && isset($rules[$m]) && !empty($rules[$m]['required'])
                && (string) ($cfg[$m] ?? '') === '' && !in_array($m, $missing, true)) { $missing[] = $m; }
        }
        $code = strtoupper((string) preg_replace('/[^A-Za-z0-9_]/', '_', (string) ($j['code'] ?? '')));
        $code = trim($code, '_');
        if (!preg_match('/^[A-Z][A-Z0-9_]{1,39}$/', $code)) { $code = ''; }

        return ['ok' => true, 'data' => [
            'type' => $t,
            'code' => $code,
            'name' => mb_substr((string) ($j['name'] ?? ''), 0, 60),
            'note' => mb_substr((string) ($j['note'] ?? ''), 0, 200),
            'config' => $cfg,
            'explanation' => mb_substr((string) ($j['explanation'] ?? ''), 0, 500),
            'missing' => $missing,
            'valid' => $valid,
            'validation_error' => $valid ? '' : $err,
            'warning' => 'AI 仅生成建议，未写入数据库；请核对后用「测试连接」验证。',
        ]];
    }

    /** 敏感键：值一律脱敏后才允许进入 prompt */
    private const SENSITIVE_KEYS = ['password', 'passwd', 'pass', 'pwd', 'secret', 'token',
        'api_key', 'apikey', 'access_token', 'private_key', 'user', 'username', 'account'];

    /** 引用名字段：值只取注册表样例，禁止 AI 自创 */
    private const REF_FIELDS = ['user_key', 'pass_key', 'api_key_ref', 'auth_profile'];

    /**
     * 解析 FDL 风格配置（JSON / PHP 数组片段 / key:value），禁止 eval。
     * @return array{0:bool,1:string,2:array,3:array} [ok, error, kv, sensitiveKeys]
     */
    public static function parseFdlConfig(string $text): array
    {
        $text = trim($text);
        if ($text === '') { return [false, '配置内容为空', [], []]; }
        $json = json_decode($text, true);
        if (is_array($json)) { return self::finishParse($json); }
        $text = preg_replace('/^\s*(?:array\s*)?\(\s*|\s*\)\s*;?\s*$/', '', $text) ?? $text;
        $pat = "~['\"]?(?<k>[A-Za-z_][A-Za-z0-9_]*)['\"]?\\s*(?:=>|:)\\s*"
             . "(?:'(?<s>[^']*)'|\"(?<d>[^\"]*)\"|(?<b>[^,;\\s]+))~";
        preg_match_all($pat, $text, $m, PREG_SET_ORDER);
        if (!$m) { return [false, '无法解析配置（支持 JSON、key => value、key: value）', [], []]; }
        $kv = [];
        foreach ($m as $x) {
            if (isset($x['s']) && $x['s'] !== '') { $v = $x['s']; }
            elseif (isset($x['d']) && $x['d'] !== '') { $v = $x['d']; }
            else { $v = $x['b'] ?? ''; }
            $kv[$x['k']] = trim($v, " \t\r\n,;");
        }
        return self::finishParse($kv);
    }

    private static function finishParse(array $kv): array
    {
        $sensitive = [];
        foreach (array_keys($kv) as $k) {
            if (in_array(strtolower((string) $k), self::SENSITIVE_KEYS, true)) { $sensitive[] = (string) $k; }
        }
        return [true, '', $kv, $sensitive];
    }

    /** 脱敏副本：敏感值替换为固定占位，绝不让原文进入 prompt */
    private static function redact(array $kv): array
    {
        $out = [];
        foreach ($kv as $k => $v) {
            $out[$k] = in_array(strtolower((string) $k), self::SENSITIVE_KEYS, true)
                ? '<<REDACTED>>'
                : (is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE));
        }
        return $out;
    }

    /** FDL 配置 → 本地 schema 映射建议（只建议不落库） */
    public static function mapConfig(string $type, string $text): array
    {
        $t = DataSourceTypes::normalize($type);
        if ($t === null) { return ['ok' => false, 'error' => '未知数据源类型: ' . $type]; }
        [$ok, $err, $kv, $sensitive] = self::parseFdlConfig($text);
        if (!$ok) { return ['ok' => false, 'error' => $err]; }

        $safe = self::redact($kv);
        $rules = DataSourceTypes::rules($t);
        $ex = DataSourceTypes::examples($t);
        $lines = [];
        foreach ($rules as $k => $r) {
            $e = $ex[$k] ?? ($r['default'] ?? '');
            $lines[] = '- ' . $k . ' [' . ($r['type'] ?? 'string') . (!empty($r['required']) ? ',必填' : '')
                . '] ' . ($r['desc'] ?? '') . '；样例：'
                . (is_scalar($e) ? (string) $e : json_encode($e, JSON_UNESCAPED_UNICODE));
        }
        $system = '你是数据源配置迁移助手。把源配置映射为目标 schema，只输出 JSON：'
            . '{"config":{...},"unmapped":["源字段名"],"explanation":"简述映射依据"}。'
            . 'config 字段只能来自目标字段清单，不得发明字段。'
            . '源值 <<REDACTED>> 表示敏感信息已脱敏：映射到 *_key/*_ref 字段时必须直接采用目标样例中的引用名，'
            . '禁止猜测或输出任何明文。源配置没有的字段填空字符串或空数组（整数填 0），不得编造；'
            . '无法映射的源字段名写入 unmapped。';
        $user = '源配置（已脱敏，JSON）：' . json_encode($safe, JSON_UNESCAPED_UNICODE)
            . "\n目标类型：" . $t . "\n目标字段清单：\n" . implode("\n", $lines);

        require_once dirname(__DIR__, 2) . '/core/EngineAuth.php';
        require_once __DIR__ . '/LlmClient.php';
        try {
            $j = \LlmClient::parseToJson([
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ]);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'AI 映射失败: ' . $e->getMessage()];
        }
        if (!is_array($j) || !is_array($j['config'] ?? null)) {
            return ['ok' => false, 'error' => 'AI 未返回有效映射，请手工配置'];
        }

        $cfg = DataSourceTypes::sanitizeConfig($t, $j['config']);
        foreach ($rules as $k => $r) {
            if (($r['type'] ?? '') === 'int' && (int) ($cfg[$k] ?? 0) === 0 && (int) ($r['default'] ?? 0) > 0) {
                $cfg[$k] = (int) $r['default'];
            }
        }
        foreach (self::REF_FIELDS as $k) {
            if (isset($ex[$k])) { $cfg[$k] = $ex[$k]; }   // 引用名以注册表为准
        }
        [$valid, $validationError] = DataSourceTypes::validateConfig($t, $cfg);

        // 明文泄露防御：返回值不得包含源配置中的任何敏感原文
        $cfgJson = json_encode($cfg, JSON_UNESCAPED_UNICODE);
        $leak = [];
        foreach ($sensitive as $k) {
            $v = (string) ($kv[$k] ?? '');
            if (strlen($v) >= 4 && str_contains($cfgJson, $v)) { $leak[] = $k; }
        }
        if ($leak) {
            return ['ok' => false, 'error' => '安全闸门：映射结果疑似包含源配置明文（' . implode(',', $leak) . '），已阻断'];
        }

        $unmapped = [];
        foreach (($j['unmapped'] ?? []) as $u) {
            if (is_string($u) && trim($u) !== '' && !in_array($u, $unmapped, true)) {
                $unmapped[] = mb_substr(trim($u), 0, 60);
            }
        }
        return ['ok' => true, 'data' => [
            'type' => $t,
            'config' => $cfg,
            'unmapped' => $unmapped,
            'explanation' => mb_substr((string) ($j['explanation'] ?? ''), 0, 500),
            'redacted' => $sensitive,
            'valid' => $valid,
            'validation_error' => $valid ? '' : $validationError,
            'warning' => '仅生成映射建议，未写入数据库；凭据引用名已按本地 secrets 约定填入，请核对后再保存并测试连接。',
        ]];
    }
}
