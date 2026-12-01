<?php
/**
 * GF04 能力地图 APP 专项判据（2026-11-22）
 * 用法：php conf/capability_console_verify.php
 */
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../config/feature_entries.php';

$root = dirname(__DIR__);
$res = [];
$ck = static function (string $id, string $name, bool $ok, string $detail = '') use (&$res): void {
    $res[] = [$id, $name, $ok, $detail];
    echo $id . ' ' . ($ok ? 'PASS' : 'FAIL') . ' ' . $name . ($detail !== '' ? ' | ' . $detail : '') . "\n";
};
$pdo = Database::pdo();

/* C1 APP 注册 */
try {
    $pa = $pdo->prepare('SELECT name,url,roles,domain FROM portal_apps WHERE code=?'); $pa->execute(['GF04']); $a = $pa->fetch(PDO::FETCH_ASSOC);
    $ad = $pdo->prepare('SELECT name,url,enabled,status FROM app_defs WHERE code=?'); $ad->execute(['GF04']); $d = $ad->fetch(PDO::FETCH_ASSOC);
    $ck('C1', 'GF04 双表注册且启用',
        !empty($a) && !empty($d) && ($a['url'] ?? '') === '/capability-console' && ($d['url'] ?? '') === '/capability-console'
        && (int) ($d['enabled'] ?? 0) === 1 && ($d['status'] ?? '') === 'published',
        'portal=' . json_encode($a, JSON_UNESCAPED_UNICODE) . ' defs=' . json_encode($d, JSON_UNESCAPED_UNICODE));
} catch (Throwable $e) { $ck('C1', 'GF04 双表注册且启用', false, $e->getMessage()); }

/* C2 能力地图解析（SSOT，不复制清单） */
$map = feature_map_items();
$groupsWant = ['接得上', '算得快', '可相信', '广消费', '可运维'];
$n = count($map['items']);
$nos = array_column($map['items'], 'no');
$ck('C2', '能力地图解析 51 项 / 5 分组',
    $n === 51 && $map['groups'] === $groupsWant && in_array('1.1', $nos, true) && in_array('5.9', $nos, true),
    'items=' . $n . ' groups=' . implode(',', $map['groups']) . ' err=' . $map['error']);

/* C3 入口映射覆盖 + L0 无入口 + URL 白名单 */
$keys = array_flip(feature_entry_keys());
$uncovered = []; $badUrl = []; $l0WithEntry = []; $nonL0NoEntry = [];
foreach ($map['items'] as $it) {
    if (!isset($keys[$it['no']])) { $uncovered[] = $it['no']; continue; }
    $e = feature_entry($it['no']);
    if ($it['level'] === 'L0' && $e !== null) { $l0WithEntry[] = $it['no']; }
    if ($it['level'] !== 'L0' && $e === null) { $nonL0NoEntry[] = $it['no']; }
    if ($e && !preg_match('#^/(fdl-console\?tab=(sources|tasks|designer|dq|runs)|api-console|mcp-console)$#', $e['url'])) { $badUrl[] = $it['no']; }
}
$ck('C3', '入口映射全覆盖且 L0 无入口',
    !$uncovered && !$l0WithEntry && !$nonL0NoEntry && !$badUrl,
    'uncovered=' . implode(',', $uncovered) . ' l0With=' . implode(',', $l0WithEntry)
    . ' noEntry=' . implode(',', $nonL0NoEntry) . ' badUrl=' . implode(',', $badUrl));

/* C4 统计 API（子进程真实调用路由），键齐全且缺表返回 null（不硬填 0） */
$apiTmp = tempnam(sys_get_temp_dir(), 'capapi_');
$apiPhp = "<?php\n"
    . "function currentUser(){return ['username'=>'verify','role'=>'admin','display'=>'verify'];}\n"
    . "function json_out(array \$d):void{echo json_encode(\$d,JSON_UNESCAPED_UNICODE);exit;}\n"
    . "function redirect(string \$u):void{echo 'REDIRECT:'.\$u;exit;}\n"
    . "require_once " . var_export($root . '/core/Database.php', true) . ";\n"
    . "\$method='GET'; \$path='/api/capability/overview';\n"
    . "require " . var_export($root . '/routes/capability_console_page.php', true) . ";\n";
file_put_contents($apiTmp, $apiPhp);
$apiRaw = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($apiTmp) . ' 2>&1');
@unlink($apiTmp);
$apiJson = json_decode($apiRaw, true);
$stats = is_array($apiJson['stats'] ?? null) ? $apiJson['stats'] : [];
$wantKeys = ['tasks', 'sources', 'events', 'dq_issues', 'lineage', 'catalog', 'publishes', 'apis', 'mcp_apps', 'recycles'];
$badType = [];
foreach ($wantKeys as $k) { if (!array_key_exists($k, $stats) || ($stats[$k] !== null && !is_int($stats[$k]))) { $badType[] = $k; } }
$src = file_get_contents($root . '/routes/capability_console_page.php');
$hasNullGuard = str_contains($src, '$out[$key] = null;') && str_contains($src, "catch (Throwable \$e) { \$out[\$key] = null; }");
$ck('C4', '统计 API 键齐全且缺表不冒充 0',
    !empty($apiJson['ok']) && count($stats) === 10 && !$badType && $hasNullGuard,
    'keys=' . implode(',', array_keys($stats)) . ' nulls=' . implode(',', array_keys(array_filter($stats, fn($v) => $v === null))));

/* C5 真实渲染页面（子进程，避免页面末尾 exit 中断判据） */
$tmp = tempnam(sys_get_temp_dir(), 'capapp_');
$renderPhp = "<?php\n"
    . "function currentUser(){return ['username'=>'verify','role'=>'admin','display'=>'verify'];}\n"
    . "function json_out(array \$d):void{echo json_encode(\$d,JSON_UNESCAPED_UNICODE);exit;}\n"
    . "function redirect(string \$u):void{echo 'REDIRECT:'.\$u;exit;}\n"
    . "require_once " . var_export($root . '/core/Database.php', true) . ";\n"
    . "\$method='GET'; \$path='/capability-console';\n"
    . "require " . var_export($root . '/routes/capability_console_page.php', true) . ";\n";
file_put_contents($tmp, $renderPhp);
$html = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp) . ' 2>&1');
@unlink($tmp);
$cardCnt = substr_count($html, 'data-no=');
$hasUi = str_contains($html, '能力地图') && str_contains($html, 'openTabByCode')
    && str_contains($html, '无配置入口') && str_contains($html, 'lvFilter') && str_contains($html, 'data-group=');
$leak = preg_match('/admin1234|password\s*=|admin:\s*admin/i', $html);
$ck('C5', '页面实渲染 51 卡片 + 筛选 + 直达脚本',
    $cardCnt === 51 && $hasUi && !$leak,
    'cards=' . $cardCnt . ' ui=' . (int) $hasUi . ' leak=' . (int) $leak . ' len=' . strlen($html));

/* C6 GF01 页签锚点直达 */
$fdl = file_get_contents($root . '/routes/fdl_console_page.php');
$anchor = str_contains($fdl, "new URLSearchParams(location.search).get('tab')")
    && str_contains($fdl, '/^(sources|tasks|designer|dq|runs)$/');
$panes = ['sources', 'tasks', 'designer', 'dq', 'runs'];
$allPanes = true;
foreach ($panes as $p) { if (!str_contains($fdl, 'data-p="' . $p . '"')) { $allPanes = false; } }
$ck('C6', 'GF01 支持 ?tab= 锚点并限制合法页签', $anchor && $allPanes,
    'anchor=' . (int) $anchor . ' panes=' . (int) $allPanes);

/* C7 注册脚本幂等：复跑两次后仍只有一行 */
$beforeP = (int) $pdo->query("SELECT COUNT(*) FROM portal_apps WHERE code='GF04'")->fetchColumn();
$beforeD = (int) $pdo->query("SELECT COUNT(*) FROM app_defs WHERE code='GF04'")->fetchColumn();
$out1 = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/conf/register_capability_app.php') . ' 2>&1');
$out2 = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/conf/register_capability_app.php') . ' 2>&1');
$afterP = (int) $pdo->query("SELECT COUNT(*) FROM portal_apps WHERE code='GF04'")->fetchColumn();
$afterD = (int) $pdo->query("SELECT COUNT(*) FROM app_defs WHERE code='GF04'")->fetchColumn();
$ck('C7', 'APP 注册幂等无重复行',
    $beforeP === 1 && $beforeD === 1 && $afterP === 1 && $afterD === 1
    && str_contains($out2, 'already-present'),
    "portal=$afterP defs=$afterD rerun=" . (str_contains($out2, 'already-present') ? 'noop' : 'unexpected'));

/* C8 经 index.php 完整路由链渲染（验证 require 挂载位置，非仅单文件 include） */
$idxTmp = tempnam(sys_get_temp_dir(), 'capidx_');
$idxPhp = "<?php\n"
    . "session_start();\n"
    . '$_SESSION["portal_user"]=["username"=>"verify","role"=>"admin","display"=>"verify","roles"=>["admin"]];' . "\n"
    . '$_SERVER["REQUEST_METHOD"]="GET"; $_SERVER["REQUEST_URI"]="/capability-console";' . "\n"
    . '$_SERVER["HTTP_HOST"]="127.0.0.1"; $_SERVER["SERVER_PORT"]=80;' . "\n"
    . "require " . var_export($root . '/index.php', true) . ";\n";
file_put_contents($idxTmp, $idxPhp);
$idxHtml = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($idxTmp) . ' 2>&1');
@unlink($idxTmp);
$ck('C8', '经 index.php 路由链可打开 GF04 页面',
    substr_count($idxHtml, 'data-no=') === 51 && str_contains($idxHtml, '能力地图'),
    'cards=' . substr_count($idxHtml, 'data-no=') . ' len=' . strlen($idxHtml));

$fail = array_values(array_filter($res, fn($r) => !$r[2]));
echo 'RESULT ' . (count($res) - count($fail)) . '/' . count($res) . ' PASS' . "\n";
exit($fail ? 1 : 0);
