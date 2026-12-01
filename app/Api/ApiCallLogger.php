<?php
/**
 * 铸实 · API 调用详情日志（D2 / FDL doc-1090）
 * 只记录元数据与脱敏后的请求/响应摘要，不记录签名头与密钥。
 */
namespace App\Api;

use Database;

final class ApiCallLogger
{
    /** 写请求行，返回日志 id（失败返回 0，日志不阻断主流程） */
    public static function start(string $apiCode, string $appCode, string $ip, string $method,
                                 string $path, array $input, string $sql = ''): int
    {
        try {
            $req = json_encode($input, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $s = Database::pdo()->prepare('INSERT INTO api_call_log(api_code,app_code,ip,method,path,request_json,sql_text)
                                           VALUES(?,?,?,?,?,?,?)');
            $s->execute([$apiCode, $appCode, $ip, $method, mb_substr($path, 0, 180), mb_substr((string) $req, 0, 60000), $sql]);
            return (int) Database::pdo()->lastInsertId();
        } catch (\Throwable $e) { return 0; }
    }

    public static function finish(int $id, int $httpStatus, $response): void
    {
        if ($id <= 0) { return; }
        try {
            $resp = json_encode($response, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            Database::pdo()->prepare('UPDATE api_call_log SET response_json=?,http_status=?,elapsed_ms=? WHERE id=?')
                ->execute([mb_substr((string) $resp, 0, 60000), $httpStatus,
                           (int) ((microtime(true) - ($GLOBALS['__zs_api_t0'] ?? microtime(true))) * 1000), $id]);
        } catch (\Throwable $e) {}
    }

    /** 鉴权/流控拒绝：一次写入完整上下文 */
    public static function deny(string $apiCode, string $appCode, string $ip, string $method,
                                string $path, int $httpStatus, string $reason): void
    {
        try {
            Database::pdo()->prepare('INSERT INTO api_call_log(api_code,app_code,ip,method,path,response_json,http_status)
                                      VALUES(?,?,?,?,?,?,?)')
                ->execute([$apiCode, $appCode, $ip, $method, mb_substr($path, 0, 180),
                           json_encode(['ret' => $httpStatus, 'msg' => $reason], JSON_UNESCAPED_UNICODE), $httpStatus]);
        } catch (\Throwable $e) {}
    }
}
