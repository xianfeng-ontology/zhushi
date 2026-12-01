<?php
/**
 * GF05 数据源管理台专项判据（2026-11-23）
 * 用法：php conf/datasource_verify.php
 * 临时数据源/任务用唯一前缀隔离，finally 清理，不污染生产。
 */
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../app/Etl/EtlRepository.php';
require_once __DIR__ . '/../app/Etl/ConnectorFactory.php';
require_once __DIR__ . '/../app/Connectors/DataSourceTypes.php';
require_once __DIR__ . '/../app/Etl/PipelineRunner.php';

use App\Connectors\DataSourceTypes;
use App\Etl\EtlRepository;
use App\Etl\PipelineRunner;

$root = dirname(__DIR__);
$pdo = Database::pdo();
$repo = new EtlRepository();
$res = [];
$ck = static function (string $id, string $name, bool $ok, string $detail = '') use (&$res): void {
    $res[] = [$id, $name, $ok, $detail];
    echo $id . ' ' . ($ok ? 'PASS' : 'FAIL') . ' ' . $name . ($detail !== '' ? ' | ' . $detail : '') . "\n";
};

/** 子进程模拟登录跑路由（避开页面 exit 中断判据） */
$runRoute = static function (string $path, string $method = 'GET') use ($root): array {
    $tmp = tempnam(sys_get_temp_dir(), 'dsapp_');
    $code = "<?php\n"
        . "function currentUser(){return ['id'=>'verify','username'=>'verify','role'=>'admin','display'=>'verify'];}\n"
        . "function json_out(array \$d):void{echo json_encode(\$d,JSON_UNESCAPED_UNICODE);exit;}\n"
        . "function redirect(string \$u):void{echo 'REDIRECT:'.\$u;exit;}\n"
        . "\$method=" . var_export($method, true) . ";\n\$path=" . var_export($path, true) . ";\n"
        . "parse_str((string) parse_url(\$path, PHP_URL_QUERY), \$_GET);\n"
        . "require " . var_export($root . '/routes/datasource_api.php', true) . ";\n"
        . "require " . var_export($root . '/routes/datasource_page.php', true) . ";\n";
    file_put_contents($tmp, $code);
    $raw = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp) . ' 2>&1');
    @unlink($tmp);
    return ['raw' => $raw, 'json' => json_decode($raw, true)];
};

$pfx = 'DSV_' . strtoupper(bin2hex(random_bytes(3)));
$taskCode = '';
try {
    /* D1 注册与路由挂载 */
    $pa = $pdo->prepare('SELECT name,url FROM portal_apps WHERE code=?'); $pa->execute(['GF05']); $a = $pa->fetch(PDO::FETCH_ASSOC);
    $ad = $pdo->prepare('SELECT name,url,enabled,status FROM app_defs WHERE code=?'); $ad->execute(['GF05']); $d = $ad->fetch(PDO::FETCH_ASSOC);
    $idx = (string) file_get_contents($root . '/index.php');
    $mounted = str_contains($idx, "routes/datasource_api.php") && str_contains($idx, "routes/datasource_page.php");
    $ck('D1', 'GF05 双表注册 + index.php 挂载',
        !empty($a) && !empty($d) && ($a['url'] ?? '') === '/datasource-console'
        && ($d['url'] ?? '') === '/datasource-console' && (int) ($d['enabled'] ?? 0) === 1 && $mounted,
        'portal=' . json_encode($a, JSON_UNESCAPED_UNICODE) . ' mounted=' . (int) $mounted);

    /* D2 类型注册表：用户要求的四类齐全 */
    $types = DataSourceTypes::all();
    $want = ['pgsql', 'mssql', 'mysql', 'sqlite', 'mongo', 'restful', 'odata', 'dataset'];
    $missing = array_diff($want, array_keys($types));
    $opts = $types['dataset']['rules']['datasetType']['options'] ?? [];
    $aliasOk = DataSourceTypes::normalize('mongodb') === 'mongo'
             && DataSourceTypes::normalize('服务器数据集') === 'dataset';
    $meta = $runRoute('/api/datasource/meta');
    $groupsOk = !empty($meta['json']['ok'])
        && array_keys($meta['json']['groups'] ?? []) === ['db', 'api', 'dataset'];
    $ck('D2', '8 类数据源 + 数据集九类型 + 三分组元数据',
        !$missing && count($opts) === 9 && $aliasOk && $groupsOk,
        'missing=' . implode(',', $missing) . ' dsTypes=' . count($opts) . ' alias=' . (int) $aliasOk . ' groups=' . (int) $groupsOk);

    /* D3 页面实渲染（关键 UI 文案存在，无凭据泄露） */
    $page = $runRoute('/datasource-console');
    $html = $page['raw'];
    $hasUi = str_contains($html, '数据源管理台') && str_contains($html, '新建数据源')
        && str_contains($html, '引用关系') && str_contains($html, '跨 APP 引用示例')
        && str_contains($html, 'api/datasource/meta');
    $leak = preg_match('/admin1234|password\s*=|admin:\s*admin/i', $html);
    $ck('D3', '/datasource-console 实渲染且无凭据泄露', $hasUi && !$leak,
        'ui=' . (int) $hasUi . ' leak=' . (int) $leak . ' len=' . strlen($html));

    /* D4 保存 dataset 数据源 + resolve 脱敏 + 引用关系 + 明文闸门 */
    $cfg = ['datasetType' => 'CSV', 'dataset' => '验证数据集', 'hasHeader' => true,
            'delimiter' => ',', 'inlineContent' => "k,v\nK1,1\nK2,2\n"];
    $repo->saveSource(['code' => $pfx, 'name' => '验证数据集源', 'type' => 'dataset',
        'driver' => 'dataset', 'config_json' => $cfg, 'config_ref' => '', 'base_url' => '', 'note' => 'verify']);
    $resolved = $runRoute('/api/datasource/resolve?code=' . urlencode($pfx));
    $rdata = $resolved['json']['data'] ?? [];
    $resolveOk = !empty($resolved['json']['ok'])
        && ($rdata['code'] ?? '') === $pfx && ($rdata['type'] ?? '') === 'dataset'
        && isset($rdata['config']['inlineContent']) && !isset($rdata['config']['password'])
        && str_contains((string) ($rdata['usage']['task_config'] ?? ''), $pfx);
    $plainDenied = false;
    try { $repo->saveSource(['code' => $pfx . 'BAD', 'name' => 'bad', 'type' => 'pgsql',
        'config_json' => ['host' => 'h', 'database' => 'd', 'table' => 't', 'password' => 'plain123']]); }
    catch (\Throwable $e) { $plainDenied = str_contains($e->getMessage(), '明文'); }
    $ck('D4', '数据源保存 / 只读解析脱敏 / 明文闸门', $resolveOk && $plainDenied,
        'resolve=' . (int) $resolveOk . ' plainDenied=' . (int) $plainDenied . ' err=' . ($resolved['json']['error'] ?? ''));

    /* D5 端到端：数据集数据源被任务按 code 引用并落库（dry_run） */
    $taskCode = $pfx . 'T';
    $steps = [['seq' => 1, 'type' => 'data_sync', 'name' => '数据集同步', 'enabled' => 1, 'depends_on' => [], 'config' => [
        'source' => ['kind' => 'dataset', 'connection' => $pfx],
        'mapping' => ['mode' => 'same', 'items' => []],
        'write' => ['schema' => 'public', 'table' => 'zs_dsapp_sink', 'writeMode' => 'upsert', 'pk' => ['k']],
    ]]];
    $repo->saveTask(['code' => $taskCode, 'name' => '数据源引用验证', 'source_id' => 0,
                     'trigger_type' => 'manual', 'status' => 'draft'], $steps);
    $out = (new PipelineRunner($repo, \App\Etl\ConnectorFactory::map()))->run($taskCode, ['dry_run' => true]);
    $r = $out['steps'][0]['result'] ?? [];
    $e2e = !empty($out['ok']) && ($r['source']['kind'] ?? '') === 'dataset'
           && (int) ($r['rows_in'] ?? 0) === 2 && (int) ($r['write']['would_write'] ?? 0) === 2;
    $refs = $runRoute('/api/datasource/refs?code=' . urlencode($pfx));
    $refOk = !empty($refs['json']['ok']) && (int) ($refs['json']['data']['count'] ?? 0) >= 1;
    $ck('D5', '跨 APP 引用闭环：按 code 取数 + 引用关系', $e2e && $refOk,
        'e2e=' . (int) $e2e . ' refs=' . (int) $refOk . ' err=' . ($out['error'] ?? ($refs['json']['error'] ?? '')));

    /* D6 每项配置样例 + 帮助/AI 入口实渲染 */
    $metaH = $runRoute('/api/datasource/meta');
    $typesH = $metaH['json']['types'] ?? [];
    $noExample = []; $badExample = [];
    foreach ($typesH as $k => $v) {
        foreach (($v['rules'] ?? []) as $rk => $rr) {
            if (!array_key_exists('example', $rr)) { $noExample[] = $k . '.' . $rk; }
        }
        [$validEx] = DataSourceTypes::validateConfig($k, (array) ($v['example_config'] ?? []));
        if (!$validEx) { $badExample[] = $k; }
    }
    $pageH = $runRoute('/datasource-console')['raw'];
    $hasHelp = str_contains($pageH, '配置帮助') && str_contains($pageH, 'AI 帮我填')
        && str_contains($pageH, 'data-help=') && str_contains($pageH, 'ai-suggest')
        && str_contains($pageH, '一键填入表单') && str_contains($pageH, 'placeholder=');
    $ck('D6', '八类配置逐项样例 + 帮助/AI 入口', !$noExample && !$badExample && $hasHelp,
        'noExample=' . implode(',', array_slice($noExample, 0, 5)) . ' badExample=' . implode(',', $badExample)
        . ' helpUi=' . (int) $hasHelp);

    /* D7 AI 建议白名单清洗：未知键/明文凭据丢弃 + 类型规范化 */
    $clean = DataSourceTypes::sanitizeConfig('pgsql', [
        'host' => '10.0.0.9', 'port' => '5432', 'database' => 'd', 'table' => 't',
        'password' => 'plain123', 'api_key' => 'sk-demo', 'evil' => 'drop table',
    ]);
    $cleanOk = !isset($clean['password']) && !isset($clean['api_key']) && !isset($clean['evil'])
        && ($clean['port'] ?? 0) === 5432 && ($clean['host'] ?? '') === '10.0.0.9';
    $typed = DataSourceTypes::sanitizeConfig('dataset', [
        'hasHeader' => 'false', 'datasetRows' => '[{"k":1}]', 'limit' => 'abc',
    ]);
    $typeOk = ($typed['hasHeader'] ?? true) === false && is_array($typed['datasetRows'] ?? null)
        && ($typed['limit'] ?? -1) === 10000;
    $ck('D7', 'AI 配置清洗闸门：白名单 + 明文拒绝 + 类型转换', $cleanOk && $typeOk,
        'whiteList=' . (int) $cleanOk . ' types=' . (int) $typeOk);

    /* D8 AI 建议服务：prompt 约束 + 空输入拒绝 + 路由只建议不写库 */
    require_once $root . '/app/Services/DatasourceAiService.php';
    $msgs = \App\Services\DatasourceAiService::buildMessages('pgsql', '连内网库');
    $promptOk = count($msgs) === 2
        && str_contains($msgs[0]['content'], '严禁编造')
        && str_contains($msgs[0]['content'], '明文')
        && str_contains($msgs[1]['content'], 'user_key')
        && str_contains($msgs[1]['content'], 'missing');
    $emptySuggest = \App\Services\DatasourceAiService::suggest('pgsql', '   ');
    $emptyOk = empty($emptySuggest['ok']) && !empty($emptySuggest['error']);
    $routeSrc = (string) file_get_contents($root . '/routes/datasource_api.php');
    $pos = strpos($routeSrc, "'ai-suggest'");
    $block = $pos === false ? '' : substr($routeSrc, $pos, 500);
    $routeOk = str_contains($block, 'DatasourceAiService::suggest') && !str_contains($block, 'saveSource');
    $ck('D8', 'AI 建议仅回填不落库 + prompt 不编造约束', $promptOk && $emptyOk && $routeOk,
        'prompt=' . (int) $promptOk . ' empty=' . (int) $emptyOk . ' route=' . (int) $routeOk);

    /* D9 FDL 配置解析：不用 eval + 敏感键识别 + 脱敏生效 */
    $fakeSecret = 'FAKE_SECRET_FOR_VERIFY_' . strtoupper(bin2hex(random_bytes(2)));
    $fdlText = "'host' => '10.1.1.12',\n'user' => 'sa',\n'password' => '" . $fakeSecret . "',\n"
        . "'charset' => 'utf8',\n'dbName' => 'prd'";
    [$pOk, $pErr, $kv, $sens] = \App\Services\DatasourceAiService::parseFdlConfig($fdlText);
    $parseOk = $pOk && ($kv['host'] ?? '') === '10.1.1.12' && ($kv['dbName'] ?? '') === 'prd'
        && in_array('password', $sens, true) && in_array('user', $sens, true);
    $aiSrc = (string) file_get_contents($root . '/app/Services/DatasourceAiService.php');
    $noEval = !preg_match('/\beval\s*\(/', $aiSrc);
    $rm = new \ReflectionMethod(\App\Services\DatasourceAiService::class, 'redact');
    $red = $rm->invoke(null, $kv);   // PHP 8.1+ 反射方法默认可调用
    $redactOk = ($red['password'] ?? '') === '<<REDACTED>>' && ($red['user'] ?? '') === '<<REDACTED>>'
        && ($red['host'] ?? '') === '10.1.1.12' && !str_contains(json_encode($red), $fakeSecret);
    $ck('D9', 'FDL 配置解析无 eval + 敏感值脱敏后才入 prompt', $parseOk && $noEval && $redactOk,
        'parse=' . (int) $parseOk . ' noEval=' . (int) $noEval . ' redact=' . (int) $redactOk . ' err=' . $pErr);

    /* D10 映射入口 + 引用名与本机 secrets 键名一致（不读密钥值） */
    $mapPos = strpos($routeSrc, "'map-config'");
    $mapBlock = $mapPos === false ? '' : substr($routeSrc, $mapPos, 480);
    $routeMapOk = str_contains($mapBlock, 'mapConfig') && !str_contains($mapBlock, 'saveSource');
    $pageMap = $runRoute('/datasource-console')['raw'];
    $uiMapOk = str_contains($pageMap, '导入 FDL 配置') && str_contains($pageMap, 'map-config')
        && str_contains($pageMap, 'impFill') && str_contains($pageMap, '未映射字段');
    $mssqlEx = DataSourceTypes::examples('mssql');
    $secretFile = 'D:/wnmp/conf/secrets.ini';
    $secKeys = [];
    if (is_file($secretFile)) {
        $parsed = parse_ini_file($secretFile, true, INI_SCANNER_RAW);
        $secKeys = array_keys((array) ($parsed['mssql'] ?? []));
    }
    $keysOk = ($mssqlEx['user_key'] ?? '') === 'ZS_MSSQL_USER'
        && ($mssqlEx['pass_key'] ?? '') === 'ZS_MSSQL_PASS'
        && in_array('ZS_MSSQL_USER', $secKeys, true) && in_array('ZS_MSSQL_PASS', $secKeys, true);
    $ck('D10', '映射入口只建议不落库 + 凭据引用名对齐 secrets 键名', $routeMapOk && $uiMapOk && $keysOk,
        'route=' . (int) $routeMapOk . ' ui=' . (int) $uiMapOk . ' keys=' . (int) $keysOk);

    /* D11 REST 类型注册表同步 headers/query/body/tls + object 类型 UI 渲染 */
    $rest = DataSourceTypes::all()['restful'] ?? [];
    $needRest = ['url', 'method', 'headers', 'query', 'body', 'tls', 'data_path', 'auth_type',
                 'auth_user_key', 'auth_pass_key', 'page_param', 'since_param', 'since_format'];
    $missRest = array_diff($needRest, array_keys((array) ($rest['rules'] ?? [])));
    $exR = (array) ($rest['examples'] ?? []);
    $exOkR = !empty($exR['body']) && is_array($exR['headers'] ?? null)
        && is_array($exR['query'] ?? null) && is_array($exR['tls'] ?? null);
    [$validR] = DataSourceTypes::validateConfig('restful', (array) ($rest['example_config'] ?? []));
    $pageR = $runRoute('/datasource-console')['raw'];
    $uiOkR = str_contains($pageR, "t==='object'")
        && str_contains((string) ($rest['rules']['headers']['desc'] ?? ''), 'JSON 对象')
        && str_contains((string) ($rest['rules']['body']['desc'] ?? ''), '请求体文本');
    $ck('D11', 'REST 注册表同步 headers/query/body/tls + object 配置 UI',
        !$missRest && $exOkR && $validR && $uiOkR,
        'miss=' . implode(',', $missRest) . ' ex=' . (int) $exOkR . ' valid=' . (int) $validR . ' ui=' . (int) $uiOkR);
} catch (\Throwable $e) {
    $ck('EX', '脚本异常', false, get_class($e) . ': ' . $e->getMessage());
} finally {
    if ($taskCode !== '') {
        foreach ([
            "DELETE FROM etl_task_event WHERE task_code='" . $taskCode . "'",
            "DELETE FROM etl_run WHERE run_id LIKE '%" . $taskCode . "%'",
            "DELETE FROM etl_step WHERE task_id IN (SELECT id FROM etl_task WHERE code='" . $taskCode . "')",
            "DELETE FROM etl_task WHERE code='" . $taskCode . "'",
        ] as $sql) { try { $pdo->exec($sql); } catch (\Throwable $ignore) {} }
    }
    foreach ([$pfx, $pfx . 'BAD'] as $c) {
        try { $pdo->prepare('DELETE FROM data_source WHERE code=?')->execute([$c]); } catch (\Throwable $ignore) {}
    }
}

echo "RESULT " . count(array_filter($res, fn($x) => $x[2])) . '/' . count($res) . "\n";
exit(count(array_filter($res, fn($x) => !$x[2])) ? 1 : 0);
