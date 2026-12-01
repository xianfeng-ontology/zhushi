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

return [
    'enabled' => true,
    'secret'  => $env('XF_SSO_SECRET', 'xianfeng-sso-2026-0813'),
    'ttl'     => 60, // ticket 有效期（秒）

    // 引擎注册表
    'engines' => [
        'xianfeng' => [
            'name'    => '鲜锋（历史对等体）',
            'base_url' => 'http://127.0.0.1:8080',
            'db_type' => 'sqlite',
            'db_path' => __DIR__ . '/../data/xianfeng.db',
            'secret'  => 'xianfeng-sso-2026-0813',
        ],
        'zhiwei' => [
            'name'    => '智味引擎',
            'base_url' => 'http://127.0.0.1:8082',
            'db_type' => 'sqlite',
            'db_path' => 'D:/wnmp/WWW/zhiwei/data/zhiwei.db',
            'secret'  => 'xianfeng-sso-2026-0813',
        ],
        'ceyuan' => [
            'name'    => '策元引擎',
            'base_url' => 'http://127.0.0.1:8083',
            'db_type' => 'sqlite',
            'db_path' => 'D:/wnmp/WWW/ceyuan/data/ceyuan.db',
            'secret'  => 'xianfeng-sso-2026-0813',
        ],
        'zhushi' => [
            'name'    => '铸实引擎',
            'base_url' => 'http://127.0.0.1:8084',
            'db_type' => 'sqlite',
            'db_path' => 'D:/wnmp/WWW/zhushi/data/zhushi.db',
            'secret'  => 'xianfeng-sso-2026-0813',
            'reserved' => true,
        ],
        'lingcui' => [
            'name'    => '灵萃',
            'base_url' => 'http://127.0.0.1:8085',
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
