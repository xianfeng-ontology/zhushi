<?php
/**
 * 铸实 · 在线 API 文档 + 测试台（PhalApi 模式，2026-11-20 增强）
 * 依据：docs/PhalApi式接口服务设计方案-20261119.md §4.3/§6
 * ⚠ 在 auth.php 之前 require（文档只读展示契约；代理签名端点在服务端代签）
 *
 * GET  /api/docs                          → 服务/接口列表（含 api_registry active）
 * GET  /api/docs/{Service}                → 该服务接口列表
 * GET  /api/docs/{Service}/{Action}       → 单接口详情 + 在线测试表单（字段从契约生成）
 * POST /api/docs-proxy                    → 后端代理签名+转发（secret 不出服务端）+ 留痕
 *
 * 安全：拍板#5 后端代理签名——前端表单不含 app_secret；代理端点只接受白名单 path。
 */

use App\Core\Api\ApiAuth;
use App\Core\Api\ApiResponse;

/* ── 后端代理签名端点（在线测试台专用）── */
if (($path ?? '') === '/api/docs-proxy' && strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require_once __DIR__ . '/../core/ApiAuth.php';
    require_once __DIR__ . '/../core/ApiResponse.php';
    require_once __DIR__ . '/../core/HttpClient.php';
    require_once __DIR__ . '/../core/Database.php';

    if (!ApiAuth::enabled()) {
        ApiResponse::fail(ApiResponse::FORBIDDEN, 'RESTful API 未启用，无法在线测试');
    }
    $target = (string) ($_POST['__path'] ?? '');
    if (!preg_match('#^/api/v1/[A-Za-z][A-Za-z0-9_]*/[A-Za-z][A-Za-z0-9_]*$#', $target)) {
        ApiResponse::fail(ApiResponse::BAD_REQUEST, '非法目标路径');
    }
    $params = $_POST;
    unset($params['__path']);
    $method = strtoupper((string) ($_POST['__method'] ?? 'GET'));
    unset($params['__method']);

    // 后端代签：secret 从 secrets.ini 读，前端从不接触
    $cfg = parse_ini_file(dirname(__DIR__, 3) . '/conf/secrets.ini', true, INI_SCANNER_RAW) ?: [];
    $key = (string) ($cfg['api']['ZS_API_APP_KEY'] ?? '');
    $sec = (string) ($cfg['api']['ZS_API_APP_SECRET'] ?? '');
    if ($key === '' || $sec === '') {
        ApiResponse::fail(ApiResponse::SERVER_ERROR, '签名凭据未配置（secrets.ini [api]）');
    }
    $ts = time(); $nonce = bin2hex(random_bytes(8));
    $qs = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    $sign = ApiAuth::sign($sec, $key, $ts, $nonce, $method === 'GET' ? $qs : '');
    $headers = ['X-App-Key' => $key, 'X-Timestamp' => (string) $ts, 'X-Nonce' => $nonce, 'X-Signature' => $sign];

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? '127.0.0.1';
    $url = $scheme . '://' . $host . $target;
    $client = new \App\Core\HttpClient\Client();
    $t0 = microtime(true);
    try {
        $opt = ['headers' => $headers, 'timeout' => 30];
        if ($method === 'GET') { $opt['query'] = $params; $res = $client->get($url, $opt); }
        else { $opt['json'] = $params; $res = $client->post($url, $opt); }
        $body = $res->getBody()->getContents();
        $elapsed = (int) ((microtime(true) - $t0) * 1000);
        // 留痕：query_log app_code=apidocs
        try {
            $pdo = Database::pdo();
            $s = $pdo->prepare("INSERT INTO query_log(user_name,action,entity,filter_json,result_row,elapsed_ms,created_at,app_code,domain) VALUES(?,?,?,?,?,?,CURRENT_TIMESTAMP,'apidocs','api')");
            $s->execute([(string) ($_SESSION['user_name'] ?? 'apidocs'), 'test_call', $target,
                         substr(json_encode($params, JSON_UNESCAPED_UNICODE), 0, 500), 1, $elapsed]);
        } catch (\Throwable $ignore) { /* 留痕失败不影响测试 */ }
        header('Content-Type: application/json; charset=utf-8');
        echo $body;   // 直接回显目标接口信封 {ret,data,msg}
    } catch (\Throwable $e) {
        ApiResponse::fail(ApiResponse::SERVER_ERROR, '代理请求失败：' . $e->getMessage());
    }
    exit;
}

/* ── 文档页 ── */
if ($path === '/api/docs' || preg_match('#^/api/docs/[A-Za-z][A-Za-z0-9_]*$#', $path) || preg_match('#^/api/docs/[A-Za-z][A-Za-z0-9_]*/[A-Za-z][A-Za-z0-9_]*$#', $path)) {
    require_once __DIR__ . '/../core/ApiContract.php';
    require_once __DIR__ . '/../core/ApiResponse.php';
    require_once __DIR__ . '/../core/Database.php';
    require_once __DIR__ . '/../app/Api/BaseApi.php';
    require_once __DIR__ . '/../app/Api/ApiRegistry.php';
    require_once __DIR__ . '/../app/Api/DemoApi.php';
    require_once __DIR__ . '/../app/Api/ConfigApi.php';

    /* 服务注册表：代码白名单 + api_registry active（配置化发布接口纳入文档） */
    $services = [
        'Demo' => ['class' => \App\Api\DemoApi::class, 'file' => 'DemoApi.php'],
        'Config' => ['class' => \App\Api\ConfigApi::class, 'file' => 'ConfigApi.php'],
    ];
    try {
        $reg = new \App\Api\ApiRegistry();
        foreach ($reg->list('active') as $row) {
            $sc = (string) $row['service_class'];
            if (str_starts_with($sc, 'App\\Api\\')) {
                $svcName = substr($sc, strlen('App\\Api\\'));
                if (!preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $svcName)) { continue; }
                if (!isset($services[$svcName]) && is_file(__DIR__ . '/../app/Api/' . $svcName . 'Api.php')) {
                    require_once __DIR__ . '/../app/Api/' . $svcName . 'Api.php';
                    $cls = '\\App\\Api\\' . $svcName . 'Api';
                    if (class_exists($cls)) { $services[$svcName] = ['class' => $cls, 'file' => $svcName . 'Api.php']; }
                }
            }
        }
    } catch (\Throwable $ignore) { /* 注册表读取失败不影响基础文档 */ }

    $parts = explode('/', trim($path, '/'));
    $svc = $parts[2] ?? '';
    $act = $parts[3] ?? '';
    $h = function (string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); };

    if ($svc === '') {
        $rows = '';
        foreach ($services as $name => $def) {
            $rows .= "<tr><td>{$h($name)}</td><td><a href='/api/docs/{$h($name)}'>查看</a></td></tr>";
        }
        echo "<!doctype html><meta charset='utf-8'><title>铸实 API 文档</title>
        <h1>铸实 · RESTful API 文档</h1>
        <p>服务列表（契约由代码 getRules() 自动生成；已发布接口来自注册表）</p>
        <table border='1' cellpadding='6'><tr><th>服务</th><th>操作</th></tr>{$rows}</table>";
        exit;
    }
    if (!isset($services[$svc])) { http_response_code(404); echo '服务不存在：' . $h($svc); exit; }

    require_once __DIR__ . '/../app/Api/' . $services[$svc]['file'];
    $api = new $services[$svc]['class']();
    $rules = $api->describeRules();
    if ($act === '') {
        $rows = '';
        foreach ($rules as $a => $params) {
            $rows .= "<tr><td>{$h($a)}</td><td>{$h((string) count($params))} 个参数</td><td><a href='/api/docs/{$h($svc)}/{$h($a)}'>详情/测试</a></td></tr>";
        }
        echo "<!doctype html><meta charset='utf-8'><title>{$h($svc)} API</title>
        <h1>{$h($svc)} · 接口列表</h1><p>{$h($api->getIntro())}</p>
        <table border='1' cellpadding='6'><tr><th>接口</th><th>参数</th><th>操作</th></tr>{$rows}</table>
        <p><a href='/api/docs'>← 返回服务列表</a></p>";
        exit;
    }
    if (!isset($rules[$act])) { http_response_code(404); echo '接口不存在：' . $h($svc) . '/' . $h($act); exit; }

    /* 详情页 + 在线测试表单（后端代理签名，前端不填 secret） */
    $fields = '';
    foreach ($rules[$act] as $p) {
        $req = !empty($p['required']) ? '必填' : '选填';
        $def = isset($p['default']) && $p['default'] !== null ? '默认 ' . $h((string) $p['default']) : '';
        $fields .= "<label>{$h($p['name'])} <small>({$h($p['type'])}, {$req} {$def})</small><br>
            <input name='{$h($p['name'])}' placeholder='{$h($p['desc'])}'></label><br><br>";
    }
    $ep = "/api/v1/{$svc}/{$act}";
    $methodRows = '';
    foreach ($rules[$act] as $p) {
        $methodRows .= "<tr><td>{$h($p['name'])}</td><td>{$h($p['type'])}</td><td>" . (!empty($p['required']) ? '是' : '否') . "</td><td>{$h((string) ($p['default'] ?? ''))}</td><td>{$h($p['desc'])}</td></tr>";
    }
    echo "<!doctype html><meta charset='utf-8'><title>{$h($svc)}/{$h($act)}</title>
    <style>body{font-family:system-ui;margin:24px}table{border-collapse:collapse}td,th{border:1px solid #ccc;padding:6px}pre{background:#f4f4f4;padding:12px;white-space:pre-wrap}.ret200{color:#0a0}.ret400{color:#c60}.ret500{color:#c00}code{background:#eee;padding:2px 4px}</style>
    <h1>{$h($svc)} / {$h($act)}</h1>
    <p>端点：<code>{$h($ep)}</code>　鉴权：服务端代签（前端无需 app_secret）</p>
    <h3>参数契约</h3><table><tr><th>名称</th><th>类型</th><th>必填</th><th>默认</th><th>说明</th></tr>{$methodRows}</table>
    <h3>在线测试</h3>
    <form id='t'>{$fields}<button type='submit'>发送（后端代签）</button></form>
    <pre id='out'></pre>
    <script>
    const out=document.getElementById('out');
    document.getElementById('t').onsubmit=async function(e){
      e.preventDefault();
      const fd=new FormData(e.target); fd.append('__path','{$h($ep)}'); fd.append('__method','POST');
      out.textContent='请求中…';
      try{
        const r=await fetch('/api/docs-proxy',{method:'POST',body:fd});
        const txt=await r.text();
        let obj; try{obj=JSON.parse(txt);}catch(_){obj={ret:r.status,msg:txt};}
        const cls=(obj.ret===200?'ret200':(obj.ret>=500?'ret500':'ret400'));
        out.innerHTML='HTTP '+r.status+' <span class='+cls+'>ret='+obj.ret+'</span>\\n'+JSON.stringify(obj,null,2);
      }catch(err){out.textContent='请求失败：'+err.message;}
    };
    </script>
    <p><a href='/api/docs/{$h($svc)}'>← 返回 {$h($svc)}</a></p>";
    exit;
}
