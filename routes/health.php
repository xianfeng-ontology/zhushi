<?php
/* ---------------- 健康巡检（web 红绿灯） ---------------- */
if ($path === '/api/health' && $method === 'GET') {
    $me = currentUser();
    if (!$me) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH', 'message' => '未登录']]);
    }
    $checks = [];
    $probe = function (string $url) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0, CURLOPT_NOBODY => true]);
        curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $code > 0 && $code < 500;
    };
    /* 2026-12-01 端口归一：五引擎统一 8080/8443，靠 host（10.2.16.0/24）区分。
     * 本机只查 8080/8443；其它引擎按 platforms.ini 的 host 探测，未部署则标 skip。 */
    require_once __DIR__ . '/../core/EnginePeers.php';
    $ports = [
        ['name' => 'PHP-FPM (:9000)', 'host' => '127.0.0.1', 'port' => 9000],
        ['name' => '铸实 HTTP (:8080)', 'host' => '127.0.0.1', 'port' => 8080],
        ['name' => '铸实 HTTPS (:8443)', 'host' => '127.0.0.1', 'port' => 8443],
    ];
    foreach (['xianfeng', 'ceyuan', 'zhiwei', 'lingcui'] as $ek) {
        $eh = EnginePeers::host($ek);
        if ($eh === '') { continue; }  /* 未部署：不假装健康、不硬填 */
        $ports[] = ['name' => $ek . ' HTTP (:8080)', 'host' => $eh, 'port' => 8080];
    }
    foreach ($ports as $p) {
        $sock = @fsockopen((string) ($p['host'] ?? '127.0.0.1'), (int) $p['port'], $errno, $errstr, 1.5);
        $checks[] = ['name' => $p['name'], 'ok' => (bool) $sock, 'type' => 'port'];
        if ($sock) {
            fclose($sock);
        }
    }
    $ceBase = EnginePeers::base('ceyuan', false);
    if ($ceBase !== '') {
        $checks[] = ['name' => '策元 API /status', 'ok' => $probe($ceBase . '/api/v1/status'), 'type' => 'api'];
    }
    $checks[] = ['name' => '铸实 HTTPS 登录页', 'ok' => $probe('https://127.0.0.1:8443/login'), 'type' => 'api'];
    $fail = count(array_filter($checks, fn ($c) => !$c['ok']));
    json_out(['ok' => $fail === 0, 'fail' => $fail, 'checks' => $checks]);
}
