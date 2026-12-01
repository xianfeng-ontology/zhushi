<?php
/**
 * 铸实 · 工作台 LLM 配置（对接大脑 AI 能力：读接口文档/语义映射）
 * 配置来源（优先级从高到低）：系统环境变量 > D:/wnmp/conf/secrets.ini [ai] 段 > 本文件非敏感默认值
 * 支持变量：XF_LLM_API_KEY / XF_LLM_BASE_URL / XF_LLM_MODEL / XF_LLM_TIMEOUT
 * 密钥绝不写入程序文件；secrets.ini 位于 webroot 外，nginx 无法访问
 */

/* 敏感配置读取：系统环境变量优先，其次 webroot 外的 conf/secrets.ini；代码中不留任何 key 字面量 */
$secrets = [];
$secretFile = dirname(__DIR__, 3) . '/conf/secrets.ini';   // D:/wnmp/conf/secrets.ini
if (is_file($secretFile)) {
    $parsed = parse_ini_file($secretFile, true, INI_SCANNER_RAW);
    if (is_array($parsed)) {
        foreach (($parsed['ai'] ?? $parsed) as $k => $v) {
            if (is_string($v)) { $secrets[$k] = $v; }
        }
    }
}

$env = function (string $k, string $d = '') use ($secrets): string {
    $v = getenv($k);
    if ($v !== false && $v !== '') { return $v; }
    $s = $secrets[$k] ?? '';
    return $s !== '' ? $s : $d;
};

return [
    'base_url' => $env('XF_LLM_BASE_URL', 'https://apihub.agnes-ai.com/v1/chat/completions'),
    'api_key'  => $env('XF_LLM_API_KEY', ''),
    'model'    => $env('XF_LLM_MODEL', 'agnes-2.5-flash'),
    'timeout'  => (int) $env('XF_LLM_TIMEOUT', '60'),
];
