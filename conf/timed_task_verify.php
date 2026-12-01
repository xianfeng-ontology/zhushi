<?php
/**
 * GF06 定时数据开发台专项判据（2026-11-23）
 * 用法：php conf/timed_task_verify.php
 * 测试分类/流程用唯一前缀隔离，finally 清理，不污染既有任务。
 */
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../app/Etl/EtlRepository.php';

use App\Etl\EtlRepository;

$root = dirname(__DIR__);
$pdo = Database::pdo();
$repo = new EtlRepository();
$res = [];
$ck = static function (string $id, string $name, bool $ok, string $detail = '') use (&$res): void {
    $res[] = [$id, $name, $ok, $detail];
    echo $id . ' ' . ($ok ? 'PASS' : 'FAIL') . ' ' . $name . ($detail !== '' ? ' | ' . $detail : '') . "\n";
};

/** 子进程模拟登录跑路由；自定义 php://input 包装以支持 POST JSON */
$runRoute = static function (string $routePath, string $httpMethod = 'GET', ?array $payload = null) use ($root): array {
    $tmp = tempnam(sys_get_temp_dir(), 'gf06_');
    $b64 = base64_encode((string) json_encode($payload ?? []));
    $wrap = 'class GF06Input{public $context;private $d;private $p=0;'
        . 'function stream_open($a,$b,$c,&$o){$this->d=base64_decode($GLOBALS["GF06_B"]);return true;}'
        . 'function stream_read($n){$r=substr($this->d,$this->p,$n);$this->p+=strlen($r);return $r;}'
        . 'function stream_eof(){return $this->p>=strlen($this->d);}'
        . 'function stream_stat(){return array("size"=>strlen($this->d));}}' . "\n";
    $code = "<?php\n" . $wrap
        . "\$GLOBALS['GF06_B']=" . var_export($b64, true) . ";\n"
        . "stream_wrapper_unregister('php'); stream_wrapper_register('php','GF06Input');\n"
        . "function currentUser(){return ['id'=>'verify','username'=>'verify','role'=>'admin','display'=>'verify'];}\n"
        . "function json_out(array \$d):void{echo json_encode(\$d,JSON_UNESCAPED_UNICODE);exit;}\n"
        . "function redirect(string \$u):void{echo 'REDIRECT:'.\$u;exit;}\n"
        . "\$method=" . var_export($httpMethod, true) . ";\n\$path=" . var_export((string) parse_url($routePath, PHP_URL_PATH), true) . ";\n"
        . "parse_str((string) parse_url(" . var_export($routePath, true) . ", PHP_URL_QUERY), \$_GET);\n"
        . "require " . var_export($root . '/routes/timed_task_api.php', true) . ";\n"
        . "require " . var_export($root . '/routes/timed_task_page.php', true) . ";\n";
    file_put_contents($tmp, $code);
    $raw = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp) . ' 2>&1');
    @unlink($tmp);
    return ['raw' => $raw, 'json' => json_decode($raw, true)];
};

$pfx = 'GF06V_' . strtoupper(bin2hex(random_bytes(3)));
$catCode = $pfx . 'C';
$taskCode = $pfx . 'F';
try {
    /* T1 注册 + 两表 + 默认分类 + 挂载 */
    $pa = $pdo->prepare('SELECT name,url FROM portal_apps WHERE code=?'); $pa->execute(['GF06']); $a = $pa->fetch(PDO::FETCH_ASSOC);
    $ad = $pdo->prepare('SELECT name,url,enabled,status FROM app_defs WHERE code=?'); $ad->execute(['GF06']); $d = $ad->fetch(PDO::FETCH_ASSOC);
    $tables = [];
    foreach (['etl_flow_category', 'etl_flow_ref'] as $t) {
        $tables[$t] = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_name='$t'")->fetchColumn();
    }
    $nCat = (int) $pdo->query('SELECT COUNT(*) FROM etl_flow_category')->fetchColumn();
    $idx = (string) file_get_contents($root . '/index.php');
    $mounted = str_contains($idx, 'routes/timed_task_api.php') && str_contains($idx, 'routes/timed_task_page.php');
    $ck('T1', 'GF06 双表注册 + 分类表 + 挂载',
        !empty($a) && !empty($d) && ($a['url'] ?? '') === '/timed-task-console'
        && array_sum($tables) >= 2 && $nCat >= 5 && $mounted,
        'portal=' . json_encode($a, JSON_UNESCAPED_UNICODE) . ' cats=' . $nCat . ' mounted=' . (int) $mounted);

    /* T2 不侵入 etl_task（无分类列）+ 页面 DOM 与画布兼容 */
    $cols = [];
    foreach ($pdo->query('SELECT column_name FROM information_schema.columns WHERE table_name=\'etl_task\'') as $r) { $cols[] = $r['column_name']; }
    $noInvade = !in_array('category_code', $cols, true) && !in_array('flow_type', $cols, true);
    $page = $runRoute('/timed-task-console')['raw'];
    $need = ['dagPalette', 'dagCanvas', 'dagNodes', 'dagEdges', 'dagProps', 'dagInspectorHint', 'dagStatus',
             'dagLoad', 'dagSave', 'dagLayout', 'dagSample', 'dagClear', 'dagCancelLink', 'dagPublish', 'dagParams', 'dagVersions',
             't-code', 't-name', 't-sid', 't-trigger', 't-cron', 't-status', 't-steps'];
    $missing = array_values(array_filter($need, function ($id) use ($page) { return !str_contains($page, 'id="' . $id . '"'); }));
    $hasUi = str_contains($page, '定时数据开发') && str_contains($page, '新建流程分类') && str_contains($page, 'FDL 节点类型');
    $ck('T2', 'etl_task 零侵入 + 画布 DOM 契约齐全', $noInvade && !$missing && $hasUi,
        'noInvade=' . (int) $noInvade . ' missing=' . implode(',', $missing) . ' ui=' . (int) $hasUi);

    /* T3 画布端点可配置，且默认仍是 GF01（向后兼容） */
    $js = (string) file_get_contents($root . '/assets/dag-designer.js');
    $defaultOk = str_contains($js, "draftSaveUrl: '/api/fdl/task/draft/save'")
        && str_contains($js, "publishUrl: '/api/fdl/task/publish'");
    $configOk = str_contains($js, 'configure: function (opts)') && str_contains($js, 'CFG.draftSaveUrl')
        && str_contains($js, 'CFG.publishUrl') && str_contains($js, 'withExtra(payload)');
    $pageCfg = str_contains($page, 'window.DAGDesigner.configure') && str_contains($page, '/api/timed-task/flow/draft/save');
    $ck('T3', '画布 configure 扩展点 + GF01 默认端点不变', $defaultOk && $configOk && $pageCfg,
        'default=' . (int) $defaultOk . ' configure=' . (int) $configOk . ' pageCfg=' . (int) $pageCfg);

    /* T4 GET API：meta / categories / node-types / flows */
    $meta = $runRoute('/api/timed-task/meta');
    $cats = $runRoute('/api/timed-task/categories');
    $nodes = $runRoute('/api/timed-task/node-types');
    $flows = $runRoute('/api/timed-task/flows');
    $getOk = !empty($meta['json']['ok']) && count($meta['json']['data']['categories'] ?? []) >= 5
        && !empty($cats['json']['ok'])
        && !empty($nodes['json']['ok']) && count($nodes['json']['data'] ?? []) >= 4
        && !empty($flows['json']['ok']) && is_array($flows['json']['data'] ?? null);
    $ck('T4', 'GET meta/categories/node-types/flows 可用', $getOk,
        'meta=' . (int) !empty($meta['json']['ok']) . ' nodes=' . count($nodes['json']['data'] ?? [])
        . ' err=' . ($meta['json']['error'] ?? ($flows['json']['error'] ?? '')));

    /* T5 POST 端到端：分类 → 流程 → 草稿（带归属）→ 发布 → 查询 */
    $cRes = $runRoute('/api/timed-task/category/save', 'POST', [
        'code' => $catCode, 'name' => '验证分类', 'icon' => '🧪', 'color' => '#123456', 'sort' => 77,
    ]);
    $steps = [['seq' => 1, 'type' => 'comment', 'name' => '验证节点', 'config' => ['text' => 'gf06 verify'],
               'depends_on' => [], 'enabled' => 1]];
    $fRes = $runRoute('/api/timed-task/flow/save', 'POST', [
        'code' => $taskCode, 'name' => '验证流程', 'category_code' => $catCode, 'steps' => [],
        'trigger_type' => 'manual', 'status' => 'draft',
    ]);
    $dRes = $runRoute('/api/timed-task/flow/draft/save', 'POST', [
        'code' => $taskCode, 'category_code' => $catCode,
        'task' => ['code' => $taskCode, 'name' => '验证流程', 'trigger_type' => 'manual', 'status' => 'draft'],
        'steps' => $steps,
    ]);
    $pRes = $runRoute('/api/timed-task/flow/publish', 'POST', ['code' => $taskCode, 'category_code' => $catCode]);
    $one = $runRoute('/api/timed-task/flow/' . $taskCode);
    $list = $runRoute('/api/timed-task/flows?category=' . urlencode($catCode));
    $q = $pdo->prepare('SELECT category_code FROM etl_flow_ref WHERE task_code=?'); $q->execute([$taskCode]);
    $boundCat = $q->fetchColumn();
    $e2e = !empty($cRes['json']['ok']) && !empty($fRes['json']['ok']) && !empty($dRes['json']['ok'])
        && !empty($pRes['json']['ok'])
        && ($one['json']['data']['category_code'] ?? '') === $catCode
        && count($one['json']['data']['steps'] ?? []) === 1
        && $boundCat === $catCode
        && count($list['json']['data'] ?? []) >= 1;
    $ck('T5', '端到端：自定义分类 + 流程 + 草稿 + 发布 + 归属查询', $e2e,
        'cat=' . (int) !empty($cRes['json']['ok']) . ' flow=' . (int) !empty($fRes['json']['ok'])
        . ' draft=' . (int) !empty($dRes['json']['ok']) . ' publish=' . (int) !empty($pRes['json']['ok'])
        . ' bound=' . $boundCat . ' oneCat=' . ($one['json']['data']['category_code'] ?? '-')
        . ' steps=' . count($one['json']['data']['steps'] ?? [])
        . ' listed=' . count($list['json']['data'] ?? [])
        . ' oneErr=' . ($one['json']['error'] ?? '') . ' listErr=' . ($list['json']['error'] ?? ''));

    /* T6 分类删除保护：有流程时拒绝，不误删 */
    $del = $runRoute('/api/timed-task/category/delete', 'POST', ['code' => $catCode]);
    $protected = empty($del['json']['ok']) && (int) ($del['json']['data']['flows'] ?? 0) >= 1;
    $still = $pdo->prepare('SELECT COUNT(*) FROM etl_flow_category WHERE code=?'); $still->execute([$catCode]);
    $ck('T6', '分类删除保护：有流程时拒绝并给出数量', $protected && (int) $still->fetchColumn() === 1,
        'ok=' . var_export($del['json']['ok'] ?? null, true) . ' flows=' . ($del['json']['data']['flows'] ?? '-'));

    /* T7 经 index.php 完整路由链渲染（验证 require 挂载位置，非仅单文件 include） */
    $idxTmp = tempnam(sys_get_temp_dir(), 'gf06idx_');
    $idxPhp = "<?php\n" . "session_start();\n"
        . '$_SESSION["portal_user"]=["username"=>"verify","role"=>"admin","display"=>"verify","roles"=>["admin"]];' . "\n"
        . '$_SERVER["REQUEST_METHOD"]="GET"; $_SERVER["REQUEST_URI"]="/timed-task-console";' . "\n"
        . '$_SERVER["HTTP_HOST"]="127.0.0.1"; $_SERVER["SERVER_PORT"]=80;' . "\n"
        . "require " . var_export($root . '/index.php', true) . ";\n";
    file_put_contents($idxTmp, $idxPhp);
    $idxHtml = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($idxTmp) . ' 2>&1');
    @unlink($idxTmp);
    $ck('T7', '经 index.php 路由链可打开 GF06 页面',
        str_contains($idxHtml, '定时数据开发') && str_contains($idxHtml, 'dagCanvas'),
        'len=' . strlen($idxHtml));

    /* T8 真实画布载荷：只有 task.code 也能存草稿；画布发出时顶层也带 code */
    $legacyDraft = $runRoute('/api/timed-task/flow/draft/save', 'POST', [
        'task' => ['code' => $taskCode, 'name' => '旧形状验证', 'trigger_type' => 'manual', 'status' => 'draft'],
        'steps' => $steps,
    ]);
    $legacyOk = !empty($legacyDraft['json']['ok']);
    $jsCanvas = (string) file_get_contents($root . '/assets/dag-designer.js');
    $topCodeOk = str_contains($jsCanvas, "code: g('t-code')") && str_contains($jsCanvas, 'code: code,');
    $ck('T8', '草稿保存兼容 task.code 旧载荷 + 画布顶层带 code', $legacyOk && $topCodeOk,
        'legacy=' . (int) $legacyOk . ' topCode=' . (int) $topCodeOk
        . ' err=' . ($legacyDraft['json']['error'] ?? ''));
} catch (\Throwable $e) {
    $ck('EX', '脚本异常', false, get_class($e) . ': ' . $e->getMessage());
} finally {
    foreach ([$taskCode, $catCode] as $c) {
        if ($c === '') { continue; }
        try { $repo->deleteTask($c); } catch (\Throwable $ignore) {}
        try { $pdo->prepare('DELETE FROM etl_flow_ref WHERE task_code=?')->execute([$c]); } catch (\Throwable $ignore) {}
        try { $pdo->prepare('DELETE FROM etl_task_draft WHERE task_code=?')->execute([$c]); } catch (\Throwable $ignore) {}
        try { $pdo->prepare('DELETE FROM etl_publish_log WHERE task_code=?')->execute([$c]); } catch (\Throwable $ignore) {}
        try { $pdo->prepare('DELETE FROM etl_flow_category WHERE code=?')->execute([$c]); } catch (\Throwable $ignore) {}
    }
}

$pass = 0;
foreach ($res as $r) { if ($r[2]) { $pass++; } }
echo 'TOTAL ' . $pass . '/' . count($res) . ($pass === count($res) ? ' ALL PASS' : ' HAS FAIL') . "\n";
exit($pass === count($res) ? 0 : 1);
