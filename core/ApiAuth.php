<?php
/**
 * 铸实 · API 签名鉴权（HMAC-SHA256 + 时间窗 + 一次性 nonce + IP 白名单）
 * 依据：docs/RESTful-API数据服务设计方案-20261119.md
 *
 * 签名串：app_key + timestamp + nonce + body
 * 签名值：HMAC-SHA256(app_secret, 签名串)，十六进制
 * 请求头：X-App-Key / X-Timestamp / X-Nonce / X-Signature
 *
 * 凭据来源：环境变量 > D:/wnmp/conf/secrets.ini [api] > 空（webroot 外，代码零明文）
 */

namespace App\Core\Api;

class ApiAuth
{
    private const WINDOW_SECONDS = 300;

    private static function secrets(): array
    {
        static $cache = null;
        if ($cache !== null) { return $cache; }
        $vals = [];
        $f = dirname(__DIR__, 3) . '/conf/secrets.ini';
        if (is_file($f)) {
            $ini = parse_ini_file($f, true, INI_SCANNER_RAW);
            if (is_array($ini)) {
                foreach (($ini['api'] ?? []) as $k => $v) {
                    if (is_string($v)) { $vals[$k] = $v; }
                }
            }
        }
        return $cache = $vals;
    }

    private static function env(string $k, string $default = ''): string
    {
        $v = getenv($k);
        if ($v !== false && $v !== '') { return $v; }
        return self::secrets()[$k] ?? $default;
    }

    /** 服务端生成签名（供测试/文档示例/客户端 SDK 参考） */
    public static function sign(string $appSecret, string $appKey, int $timestamp, string $nonce, string $body): string
    {
        return hash_hmac('sha256', $appKey . $timestamp . $nonce . $body, $appSecret);
    }

    /** 是否启用新 API（默认关闭，避免未验证即暴露） */
    public static function enabled(): bool
    {
        return strtolower(self::env('ZS_API_ENABLE', '0')) === '1';
    }

    /**
     * 验签，返回 [bool, 错误信息]
     * @param array $headers 请求头（小写键名或 $_SERVER 风格）
     */
    public static function verify(array $headers, string $body, string $clientIp = ''): array
    {
        $get = function (string $k) use ($headers): string {
            foreach ($headers as $name => $value) {
                if (strcasecmp($name, $k) === 0 || strcasecmp($name, 'HTTP_' . strtoupper(str_replace('-', '_', $k))) === 0) {
                    return (string) $value;
                }
            }
            return '';
        };

        $appKey = $get('X-App-Key');
        $ts = $get('X-Timestamp');
        $nonce = $get('X-Nonce');
        $sig = $get('X-Signature');

        if ($appKey === '' || $ts === '' || $nonce === '' || $sig === '') {
            return [false, '缺少签名头（X-App-Key / X-Timestamp / X-Nonce / X-Signature）'];
        }

        // IP 白名单
        $allow = array_filter(array_map('trim', explode(',', self::env('ZS_API_ALLOWED_IPS', ''))));
        if (!empty($allow) && $clientIp !== '' && !in_array($clientIp, $allow, true)) {
            return [false, 'IP 不在白名单'];
        }

        // 时间窗
        $tsInt = (int) $ts;
        if (abs(time() - $tsInt) > self::WINDOW_SECONDS) {
            return [false, 'timestamp 超出允许时间窗'];
        }

        // nonce 一次性（用 sys_config 键值防重放，TTL=时间窗）
        $nonceKey = 'api_nonce.' . $appKey . '.' . $nonce;
        if (self::nonceSeen($nonceKey)) { return [false, 'nonce 重复使用']; }
        self::markNonce($nonceKey, time() + self::WINDOW_SECONDS);

        // 密钥匹配：优先多应用（api_app 表 + secrets.ini [api_apps]），无记录则回退旧单组
        $appRow = null;
        try {
            if (class_exists('\\App\\Api\\ApiAppGuard', false)) {
                $guard = new \App\Api\ApiAppGuard();
                $appRow = $guard->findByCode($appKey);
            }
        } catch (\Throwable $e) { $appRow = null; }

        if ($appRow !== null) {
            $secret = class_exists('\\App\\Api\\ApiAppGuard', false) ? (new \App\Api\ApiAppGuard())->secretOf($appRow) : '';
            if ($secret === '') { return [false, '应用密钥未配置']; }
            // 指纹一致性：secrets.ini 中的密钥与保存时 hash 不符 → 要求运维重新录入
            if (!empty($appRow['secret_hash']) && !hash_equals((string) $appRow['secret_hash'], hash('sha256', $secret))) {
                return [false, '应用密钥与登记指纹不一致'];
            }
        } else {
            $expectKey = self::env('ZS_API_APP_KEY', '');
            $secret = self::env('ZS_API_APP_SECRET', '');
            if ($expectKey === '' || $secret === '' || !hash_equals($expectKey, $appKey)) {
                return [false, 'app_key 无效'];
            }
        }
        $expectSig = self::sign($secret, $appKey, $tsInt, $nonce, $body);
        if (!hash_equals($expectSig, strtolower($sig))) {
            return [false, '签名不匹配'];
        }
        return [true, '', $appRow];
    }

    private static function nonceSeen(string $key): bool
    {
        try {
            $pdo = \Database::pdo();
            $st = $pdo->prepare('SELECT value FROM sys_config WHERE key = ?');
            $st->execute([$key]);
            $v = $st->fetchColumn();
            if ($v === false) { return false; }
            return (int) $v > time();
        } catch (\Throwable $e) { return false; }
    }

    private static function markNonce(string $key, int $expire): void
    {
        try {
            $pdo = \Database::pdo();
            $st = $pdo->prepare('INSERT INTO sys_config (key, value) VALUES (?, ?) ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value');
            $st->execute([$key, (string) $expire]);
        } catch (\Throwable $e) { /* 鉴权不因留痕失败而中断 */ }
    }
}
