<?php
/**
 * 铸实 · 引擎互访安全配置（双引擎共享机密，签名鉴权）
 * env 可覆盖 XF_ENGINE_SECRET（nginx/php.ini 环境变量注入）
 * ⚠️ 与 config/sso.php 同源：引擎间互信凭证，勿提交版本库
 */

$env = function (string $k, string $d = ''): string {
    $v = getenv($k);
    return $v === false || $v === '' ? $d : $v;
};

return [
    'enabled' => true,
    'secret'  => $env('XF_ENGINE_SECRET', 'xianfeng-sso-2026-0813'),
    // 签名有效期（秒）：防重放窗口
    'ttl'     => 300,

    /**
     * 🏛 引擎地址表（2026-09-17 掘其用补 · B.10.2 一切皆可配置）
     * 缘由：原先跨引擎调用把对方地址【硬编码】在各服务里（如 CategoryRefService 的
     *       BASE = 'http://127.0.0.1:8083'）—— 换端口/换部署就要改代码。
     * 现集中到此表：地址即配置，跨引擎服务统一从此读（env 可覆盖，便于部署期调整）。
     * ⚠️ 未列入此表的引擎，调用方应自行兜底（返回空 + 不阻塞业务）。
     */
    /**
     * 🧭 2026-12-01 五引擎开发端口归一：统一 http:8080 / https:8443，靠 host 区分。
     * 地址唯一事实源 = D:/wnmp/config/platforms.ini（见 core/EnginePeers.php）。
     * env 仍可整条覆盖（部署期临时改地址）：XF_PEER_<ENGINE>。
     */
    'peers'   => (function () use ($env) {
        require_once dirname(__DIR__) . '/core/EnginePeers.php';
        $defaults = EnginePeers::peers();
        return [
            'xianfeng' => $env('XF_PEER_XIANFENG', $defaults['xianfeng']),
            'zhiwei'   => $env('XF_PEER_ZHIWEI',   $defaults['zhiwei']),
            'ceyuan'   => $env('XF_PEER_CEYUAN',   $defaults['ceyuan']),
            'zhushi'   => $env('XF_PEER_ZHUSHI',   $defaults['zhushi']),
            'lingcui'  => $env('XF_PEER_LINGCUI',  $defaults['lingcui']),
        ];
    })(),
];
