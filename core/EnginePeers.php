<?php
/**
 * 铸实 · 五引擎互访地址解析器（SSOT = D:/wnmp/config/platforms.ini）
 * =============================================================================
 * 2026-12-01 建立：五引擎开发统一 http :8080 / https :8443。
 * 引擎之间靠 host（10.2.16.0/24）区分，不再靠端口区分。
 *
 * 设计要点：
 *   1. 唯一事实源在 webroot 外：D:/wnmp/config/platforms.ini（env ZS_PLATFORMS_INI 可覆盖）。
 *   2. 协议跟随入口：入口 https(443/8443) → 8443；入口 http → 8080。
 *      CLI 无入口，默认 http:8080。
 *   3. host 留空 = 该引擎未部署，base() 返回空串；调用方必须降级，禁止硬填地址。
 *   4. 纯静态、零依赖，config/*.php 与 core 服务均可直接 require。
 */
final class EnginePeers
{
    /** 五引擎固定顺序（与 platforms.ini 段名一致） */
    public const KEYS = ['xianfeng', 'zhiwei', 'ceyuan', 'zhushi', 'lingcui'];

    private static ?array $cfg = null;
    /** ini 文件修改时间：变化即重载，避免 PHP-CGI worker 常驻导致改配置不生效（无需重启服务） */
    private static int $cfgMtime = -1;

    /** 配置文件绝对路径（webroot 外） */
    public static function iniPath(): string
    {
        $env = getenv('ZS_PLATFORMS_INI');
        if ($env !== false && $env !== '') { return $env; }
        return dirname(__DIR__, 3) . '/config/platforms.ini';
    }

    /** 读取并缓存配置（进程内一次） */
    public static function cfg(): array
    {
        $path = self::iniPath();
        clearstatcache(true, $path); /* PHP stat 缓存会掩盖 ini 变更 */
        $mtime = is_file($path) ? (int) @filemtime($path) : 0;
        if (self::$cfg !== null && self::$cfgMtime === $mtime) { return self::$cfg; }
        $raw = is_file($path) ? (parse_ini_file($path, true, INI_SCANNER_RAW) ?: []) : [];
        $cfg = [];
        foreach (self::KEYS as $k) {
            $sec = $raw[$k] ?? [];
            $cfg[$k] = [
                'host'       => trim((string) ($sec['host'] ?? '')),
                'http_port'  => (int) ($sec['http_port'] ?? 8080),
                'https_port' => (int) ($sec['https_port'] ?? 8443),
            ];
        }
        self::$cfgMtime = $mtime;
        return self::$cfg = $cfg;
    }

    /** 入口是否为 https（CLI 默认 false → http:8080） */
    public static function isHttps(): bool
    {
        if (PHP_SAPI === 'cli') { return false; }
        $sv = (string) ($_SERVER['HTTPS'] ?? '');
        return ($sv !== '' && strtolower($sv) !== 'off')
            || in_array((int) ($_SERVER['SERVER_PORT'] ?? 0), [443, 8443], true);
    }

    /** 当前协议应使用的端口 */
    public static function port(?bool $https = null): int
    {
        $https = $https ?? self::isHttps();
        return $https ? 8443 : 8080;
    }

    /** 引擎 host（未部署返回空串） */
    public static function host(string $key): string
    {
        return (string) (self::cfg()[$key]['host'] ?? '');
    }

    /**
     * 引擎互访 base URL。
     * host 未配置 → 返回 ''，调用方须降级，禁止填 127.0.0.1:旧端口。
     */
    public static function base(string $key, ?bool $https = null): string
    {
        $host = self::host($key);
        if ($host === '') { return ''; }
        $https = $https ?? self::isHttps();
        $scheme = $https ? 'https' : 'http';
        return $scheme . '://' . $host . ':' . self::port($https);
    }

    /** 浏览器侧引擎 URL（跟随入口协议 + host 取配置，不再复用入口 host） */
    public static function browserBase(string $key): string
    {
        return self::base($key, self::isHttps());
    }

    /** 全部引擎 base（供 config/engines.php peers 与 config/sso.php engines 复用） */
    public static function peers(?bool $https = null): array
    {
        $out = [];
        foreach (self::KEYS as $k) { $out[$k] = self::base($k, $https); }
        return $out;
    }
}
