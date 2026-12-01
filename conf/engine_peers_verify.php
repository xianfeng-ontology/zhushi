<?php
/**
 * 引擎互访地址验证（2026-12-01）
 * 校验：SSOT 解析、10.2.16.0/24 host、http 8080 / https 8443、入口协议跟随、空 host 降级。
 * 只读，不写库、不改生产。
 */
require_once __DIR__ . '/../core/EnginePeers.php';

$fail = 0;
function ck(string $name, bool $ok, string $detail = ''): void
{
    global $fail;
    if (!$ok) { $fail++; }
    echo ($ok ? '[OK] ' : '[FAIL] ') . $name . ($detail !== '' ? ' :: ' . $detail : '') . PHP_EOL;
}

$cfg = EnginePeers::cfg();
ck('SSOT 五引擎键齐全', count($cfg) === 5, implode(',', array_keys($cfg)));

$expectHost = [
    'xianfeng' => '10.2.16.59',
    'ceyuan'   => '10.2.16.55',
    'zhushi'   => '10.2.16.50',
    'zhiwei'   => '10.2.16.53',
    'lingcui'  => '',
];
foreach ($expectHost as $k => $h) {
    ck("host $k = " . ($h ?: '(空)'), ($cfg[$k]['host'] ?? null) === $h, '实际=' . var_export($cfg[$k]['host'] ?? null, true));
}
foreach ($cfg as $k => $c) {
    ck("$k 端口两档 8080/8443", $c['http_port'] === 8080 && $c['https_port'] === 8443,
        $c['http_port'] . '/' . $c['https_port']);
}

$http = EnginePeers::peers(false);
$https = EnginePeers::peers(true);
ck('http xianfeng = http://10.2.16.59:8080', $http['xianfeng'] === 'http://10.2.16.59:8080', $http['xianfeng']);
ck('https ceyuan = https://10.2.16.55:8443', $https['ceyuan'] === 'https://10.2.16.55:8443', $https['ceyuan']);
ck('zhiwei http = http://10.2.16.53:8080', $http['zhiwei'] === 'http://10.2.16.53:8080', $http['zhiwei']);
ck('zhiwei https = https://10.2.16.53:8443', $https['zhiwei'] === 'https://10.2.16.53:8443', $https['zhiwei']);
ck('未部署 lingcui https 为空', $https['lingcui'] === '', var_export($https['lingcui'], true));
ck('端口随协议切换', EnginePeers::port(false) === 8080 && EnginePeers::port(true) === 8443);

// engines.php / sso.php 必须读取到同一地址（CLI 上下文 = http）
$eng = require __DIR__ . '/../config/engines.php';
$sso = require __DIR__ . '/../config/sso.php';
ck('engines.peers.ceyuan 与 SSOT 一致', ($eng['peers']['ceyuan'] ?? '') === 'http://10.2.16.55:8443' || ($eng['peers']['ceyuan'] ?? '') === 'http://10.2.16.55:8080',
    '实际=' . ($eng['peers']['ceyuan'] ?? ''));
ck('sso.engines.xianfeng 与 SSOT 一致', ($sso['engines']['xianfeng']['base_url'] ?? '') === ($eng['peers']['xianfeng'] ?? ''),
    'sso=' . ($sso['engines']['xianfeng']['base_url'] ?? ''));
ck('sso zhiwei 与 SSOT 一致', ($sso['engines']['zhiwei']['base_url'] ?? '') === ($eng['peers']['zhiwei'] ?? ''),
    'sso=' . ($sso['engines']['zhiwei']['base_url'] ?? ''));
ck('sso 未部署 lingcui 为空', ($sso['engines']['lingcui']['base_url'] ?? 'x') === '', var_export($sso['engines']['lingcui']['base_url'] ?? null, true));
ck('无旧端口残留于 peers', !preg_match('/808[2345]/', implode('|', $eng['peers'])), implode(' | ', $eng['peers']));

echo PHP_EOL . ($fail === 0 ? 'ALL PASS' : "FAIL=$fail") . PHP_EOL;
exit($fail === 0 ? 0 : 1);
