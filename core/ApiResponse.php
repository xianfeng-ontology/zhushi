<?php
/**
 * 铸实 · RESTful API 统一信封（借鉴 PhalApi ret/data/msg）
 * 依据：docs/RESTful-API数据服务设计方案-20261119.md
 */

namespace App\Core\Api;

class ApiResponse
{
    public const OK = 200;
    public const BAD_REQUEST = 400;
    public const UNAUTHORIZED = 401;
    public const FORBIDDEN = 403;
    public const NOT_FOUND = 404;
    public const SERVER_ERROR = 500;

    /** 捕获模式：MCP JSON-RPC 内部调用 Service 时开启，out() 不终止只留 envelope */
    private static bool $capture = false;
    private static array $last = [];

    public static function capture(bool $on): void
    {
        self::$capture = $on;
        if ($on) { self::$last = []; }
    }

    public static function lastEnvelope(): array { return self::$last; }

    /** 统一输出并终止（复用 index.php 的 json_out 语义，但独立实现以便 CLI 测试） */
    public static function out(int $ret, $data = [], string $msg = ''): void
    {
        $envelope = ['ret' => $ret, 'data' => $data, 'msg' => $msg];
        if (self::$capture) { self::$last = $envelope; return; }
        while (ob_get_level() > 0) { @ob_end_clean(); }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($envelope, JSON_UNESCAPED_UNICODE);
        exit;
    }

    public static function success($data = [], string $msg = ''): void
    {
        self::out(self::OK, $data, $msg);
    }

    public static function fail(int $ret, string $msg, $data = []): void
    {
        self::out($ret, $data, $msg);
    }

    /** 不终止，仅返回数组（供内部调用/测试） */
    public static function envelope(int $ret, $data = [], string $msg = ''): array
    {
        return ['ret' => $ret, 'data' => $data, 'msg' => $msg];
    }

    public static function codeMessage(int $ret): string
    {
        return [
            self::OK => '成功',
            self::BAD_REQUEST => '参数错误',
            self::UNAUTHORIZED => '鉴权失败',
            self::FORBIDDEN => '无权限',
            self::NOT_FOUND => '接口不存在',
            self::SERVER_ERROR => '服务端错误',
        ][$ret] ?? '未知错误';
    }
}
