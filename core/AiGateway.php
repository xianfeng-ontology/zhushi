<?php
/* ============================================================
 * AiGateway · 铸实 AI 能力统一出域闸
 * ------------------------------------------------------------
 * 语音助手 / 对话窗 / 指令预判共用——避免每个调用点各写一套 curl。
 * 通道优先级：
 *   ① config/ai.php 直连 LLM（实测可用，apihub；env 可覆盖 key/base/model）
 *   ② 旧本地模型池网关 127.0.0.1:8080/api/ai-gateway/v1（鲜锋时代，回落兜底）
 * 铁律：
 *   - API key 只从 config/ai.php 读（env 优先），不硬编码在调用点
 *   - 出域超时受控，失败如实返回 error，不假装成功
 *   - 返回结构与旧网关调用点兼容：chat()=>['ok','content'|'error'], status()=>['ok','models','error']
 * ============================================================ */
if (class_exists('AiGateway', false)) { return; }

final class AiGateway
{
    private const LEGACY_BASE = 'http://127.0.0.1:8080/api/ai-gateway/v1';
    private const TIMEOUT = 30;

    /** 读直连 LLM 配置（config/ai.php，env 可覆盖） */
    private static function directConfig(): ?array
    {
        $f = __DIR__ . '/../config/ai.php';
        if (!is_file($f)) { return null; }
        try {
            $c = require $f;
            if (empty($c['base_url']) || empty($c['api_key'])) { return null; }
            return $c;
        } catch (Throwable $e) { return null; }
    }

    /**
     * 统一对话：messages=[{role,content}...] → ['ok'=>bool,'content'=>string|'error'=>string]
     * 优先直连，直连失败回落旧网关；两者皆失败返回带 error 的 ok=false。
     */
    public static function chat(array $messages, int $maxTokens = 2000, string $engineKey = ''): array
    {
        $lastErr = '';

        /* ① 直连 LLM（OpenAI 兼容 /chat/completions） */
        $c = self::directConfig();
        if ($c) {
            $url = rtrim((string) $c['base_url'], '/');
            /* base_url 可能已是完整 /chat/completions（config/ai.php 现状），也可能只到 /v1 */
            if (!str_ends_with($url, '/chat/completions')) { $url .= '/chat/completions'; }
            $body = [
                'model' => $c['model'] ?? 'agnes-2.5-flash',
                'messages' => $messages,
                'max_tokens' => $maxTokens,
            ];
            $r = self::post($url, json_encode($body, JSON_UNESCAPED_UNICODE), [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $c['api_key'],
            ], (int) ($c['timeout'] ?? self::TIMEOUT));
            if ($r['code'] === 200 && ($j = json_decode($r['body'], true))) {
                $content = trim((string) ($j['choices'][0]['message']['content'] ?? ''));
                if ($content !== '') { return ['ok' => true, 'content' => $content]; }
                $lastErr = '模型无输出';
            } else {
                $lastErr = '直连 LLM 无响应（HTTP ' . $r['code'] . ($r['err'] !== '' ? '：' . $r['err'] : '') . '）';
            }
        }

        /* ② 回落旧本地模型池网关（X-AI-Key 走引擎共享密钥） */
        if ($engineKey !== '') {
            $r = self::post(self::LEGACY_BASE . '/chat/completions',
                json_encode(['messages' => $messages, 'max_tokens' => $maxTokens], JSON_UNESCAPED_UNICODE),
                ['Content-Type: application/json', 'X-AI-Key: ' . $engineKey], self::TIMEOUT);
            if ($r['code'] === 200 && ($j = json_decode($r['body'], true))) {
                $content = trim((string) ($j['choices'][0]['message']['content'] ?? ''));
                if ($content !== '') { return ['ok' => true, 'content' => $content]; }
            }
            if ($r['err'] !== '') { $lastErr .= '；旧网关：' . $r['err']; }
        }

        return ['ok' => false, 'error' => $lastErr !== '' ? $lastErr : 'AI 服务暂不可用'];
    }

    /** AI 就绪检测：直连成功即就绪；否则探旧网关 /models */
    public static function status(string $engineKey = ''): array
    {
        $c = self::directConfig();
        if ($c) {
            $url = rtrim((string) $c['base_url'], '/');
            $probe = str_ends_with($url, '/chat/completions')
                ? substr($url, 0, -strlen('/chat/completions')) . '/models'
                : $url . '/models';
            $r = self::post($probe, '', ['Authorization: Bearer ' . $c['api_key']], 8);
            $j = json_decode($r['body'], true);
            $models = is_array($j['data'] ?? null) ? $j['data'] : (is_array($j['models'] ?? null) ? $j['models'] : []);
            if ($r['code'] === 200 && count($models) > 0) {
                return ['ok' => true, 'gateway' => 200, 'models' => count($models), 'error' => '', 'channel' => 'direct'];
            }
            /* apihub 的 /models 可能非标准结构——直连 chat 实测通过即视为就绪 */
            $t = self::chat([['role' => 'user', 'content' => '回复 OK']], 20, '');
            if ($t['ok']) { return ['ok' => true, 'gateway' => 200, 'models' => 1, 'error' => '', 'channel' => 'direct(chat-probe)']; }
        }
        if ($engineKey !== '') {
            $r = self::post(self::LEGACY_BASE . '/models', '', ['X-AI-Key: ' . $engineKey], 5);
            $j = json_decode($r['body'], true);
            $models = is_array($j['data'] ?? null) ? $j['data'] : (is_array($j['models'] ?? null) ? $j['models'] : []);
            $ok = $r['code'] === 200 && count($models) > 0;
            return ['ok' => $ok, 'gateway' => $r['code'], 'models' => count($models),
                'error' => $ok ? '' : ($r['err'] !== '' ? $r['err'] : 'HTTP ' . $r['code']), 'channel' => 'legacy'];
        }
        return ['ok' => false, 'gateway' => 0, 'models' => 0, 'error' => 'AI 服务暂未就绪', 'channel' => 'none'];
    }

    /** curl POST 封装：统一返回 ['code'=>int,'body'=>string,'err'=>string] */
    private static function post(string $url, string $body, array $headers, int $timeout): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => $body !== '' ? true : false,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($body !== '') { curl_setopt($ch, CURLOPT_POSTFIELDS, $body); }
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        return ['code' => $code, 'body' => (string) $resp, 'err' => $err];
    }
}
