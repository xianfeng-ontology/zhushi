<?php
/**
 * 铸实 · Portal SSO 单点登录配置（多服务器+多数据库）
 *
 * 五引擎架构（数据库名=代号）：本引擎 = 铸实(zhushi)，SQLite data/zhushi.db
 *   ⚠️ 2026-11-19 由鲜锋基座就地改造：xianfeng peer 保留为历史 SSO 契约键，
 *      本引擎库已按目录名动态指向 data/zhushi.db（见 core/Database.php）。
 *   鲜锋(xianfeng) = SQLite    data/xianfeng.db（历史对等体，保留）
 *   智味(zhiwei)   = SQLite    data/zhiwei.db
 *   策元(ceyuan)   = SQLite    data/ceyuan.db
 *   铸实(zhushi)   = SQLite    data/zhushi.db（本引擎）
 *   灵萃(lingcui)  = PostgreSQL lingcui_db（规划）
 *
 * 每个引擎独立的 SSO 密钥和数据库配置。
 */

$env = function (string $k, string $d = ''): string {
    $v = getenv($k);
    return $v === false || $v === '' ? $d : $v;
};

/**
 * 🧭 2026-12-01 五引擎开发端口归一：统一 http:8080 / https:8443，靠 host 区分。
 * base_url 唯一事实源 = D:/wnmp/config/platforms.ini（见 core/EnginePeers.php）。
 * ⚠️ 空 base_url = 该引擎未部署（当前仅灵萃），调用方须降级，禁止硬填地址。
 */
require_once dirname(__DIR__) . '/core/EnginePeers.php';
$_peerBases = EnginePeers::peers();

return [
    'enabled' => true,
    'secret'  => $env('XF_SSO_SECRET', 'xianfeng-sso-2026-0813'),
    'ttl'     => 60, // ticket 有效期（秒）

    // 引擎注册表（base_url 走 SSOT；本地库路径不变）
    'engines' => [
        'xianfeng' => [
            'name'    => '鲜锋',
            'base_url' => $env('XF_SSO_XIANFENG_URL', $_peerBases['xianfeng']),
            'db_type' => 'sqlite',
            'db_path' => __DIR__ . '/../data/xianfeng.db',
            'secret'  => 'xianfeng-sso-2026-0813',
        ],
        'zhiwei' => [
            'name'    => '智味引擎',
            'base_url' => $env('XF_SSO_ZHIWEI_URL', $_peerBases['zhiwei']),
            'db_type' => 'sqlite',
            'db_path' => 'D:/wnmp/WWW/zhiwei/data/zhiwei.db',
            'secret'  => 'xianfeng-sso-2026-0813',
        ],
        'ceyuan' => [
            'name'    => '策元引擎',
            'base_url' => $env('XF_SSO_CEYUAN_URL', $_peerBases['ceyuan']),
            'db_type' => 'sqlite',
            'db_path' => 'D:/wnmp/WWW/ceyuan/data/ceyuan.db',
            'secret'  => 'xianfeng-sso-2026-0813',
        ],
        'zhushi' => [
            'name'    => '铸实引擎',
            'base_url' => $env('XF_SSO_ZHUSHI_URL', $_peerBases['zhushi']),
            'db_type' => 'sqlite',
            'db_path' => __DIR__ . '/../data/zhushi.db',
            'secret'  => 'xianfeng-sso-2026-0813',
            'reserved' => true,
        ],
        'lingcui' => [
            'name'    => '灵萃',
            'base_url' => $env('XF_SSO_LINGCUI_URL', $_peerBases['lingcui']),
            'db_type' => 'pgsql',
            'db_host' => '127.0.0.1',
            'db_port' => 5432,
            'db_name' => 'lingcui_db',
            'db_user' => 'lingcui_user',
            'db_pass' => '',
            'secret'  => 'xianfeng-sso-2026-0813',
            'reserved' => true,
        ],
    ],
];
