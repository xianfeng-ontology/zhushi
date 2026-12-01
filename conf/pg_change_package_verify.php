<?php
/**
 * 铸实 · PG 变更包管道专项判据（C6）
 * 用临时 schema + 临时变更包实测 verify→promote→rollback 全链路：
 *   V1 create('zhushi') 不再被拒，落 dev 包
 *   V2 applyToTest 沙箱 schema 执行 forward → tested
 *   V3 promote 事务内快照 + forward，public 目标表结构变更生效 → promoted
 *   V4 rollback 逆 SQL，结构还原 → rolled_back
 *   V5 失败注入：非法 forward → promote 失败且不改生产（整体回滚）
 * 全程 finally 清理临时 schema / change_packages 记录 / 目标表。
 */
$base = dirname(__DIR__);
require_once $base . '/core/Database.php';
require_once $base . '/app/Services/ChangePackageService.php';

$res = [];
function ck(string $id, string $name, bool $pass, string $raw): void {
    global $res; $res[] = compact('id', 'name', 'pass', 'raw');
}
$pdo = Database::pdo();
$pkgIds = []; $tables = []; $schemas = ['zs_sandbox_test'];
$target = 'public.zscp_verify';
$tables[] = $target;
try {
    // 预建目标表（模拟生产表）
    $pdo->exec("DROP TABLE IF EXISTS $target");
    $pdo->exec("CREATE TABLE $target(id INTEGER PRIMARY KEY, v TEXT)");
    $pdo->exec("INSERT INTO $target VALUES(1,'x')");

    // V1 create
    $r1 = ChangePackageService::create('PG变更包自测', 'C6验证', 'zhushi',
        "ALTER TABLE zscp_verify ADD COLUMN extra TEXT;",          // forward
        "ALTER TABLE zscp_verify DROP COLUMN extra;");             // rollback
    $ok1 = !empty($r1['ok']) && (int) $r1['id'] > 0;
    if ($ok1) $pkgIds[] = (int) $r1['id'];
    ck('V1', "create('zhushi') 不被拒，落 dev 包", $ok1, json_encode($r1, JSON_UNESCAPED_UNICODE));
    if (!$ok1) { throw new RuntimeException('create 失败，终止'); }
    $id = (int) $r1['id'];
    $schemas[] = 'zs_pkg_bak_' . $id;

    // V2 applyToTest（沙箱 schema）
    $r2 = ChangePackageService::applyToTest($id);
    $st2 = ChangePackageService::find($id);
    ck('V2', '沙箱 schema 执行 forward → tested', !empty($r2['ok']) && ($st2['status'] ?? '') === 'tested',
       'ok=' . var_export(!empty($r2['ok']), true) . ' status=' . ($st2['status'] ?? '?') . ' sandbox=' . ($r2['sandbox'] ?? ''));

    // verify → verified
    $rv = ChangePackageService::verify($id);
    ck('PRE', 'verify → verified', !empty($rv['ok']), json_encode($rv, JSON_UNESCAPED_UNICODE));

    // V3 promote：forward=ALTER ADD COLUMN，目标表应多出 extra 列
    $r3 = ChangePackageService::promote($id);
    $cols = $pdo->prepare("SELECT column_name FROM information_schema.columns WHERE table_schema='public' AND table_name='zscp_verify'");
    $cols->execute(); $colList = $cols->fetchAll(PDO::FETCH_COLUMN);
    $st3 = ChangePackageService::find($id);
    ck('V3', 'promote 事务内快照+forward，列变更生效',
       !empty($r3['ok']) && in_array('extra', $colList, true) && ($st3['status'] ?? '') === 'promoted',
       'ok=' . var_export(!empty($r3['ok']), true) . ' cols=[' . implode(',', $colList) . '] status=' . ($st3['status'] ?? '?') .
       ' snap=' . json_encode($r3['tables_snapped'] ?? [], JSON_UNESCAPED_UNICODE));

    // V4 rollback：逆 SQL DROP COLUMN，结构还原
    $r4 = ChangePackageService::rollback($id);
    $cols2 = $pdo->prepare("SELECT column_name FROM information_schema.columns WHERE table_schema='public' AND table_name='zscp_verify'");
    $cols2->execute(); $colList2 = $cols2->fetchAll(PDO::FETCH_COLUMN);
    $st4 = ChangePackageService::find($id);
    ck('V4', 'rollback 逆 SQL，列结构还原 → rolled_back',
       !empty($r4['ok']) && !in_array('extra', $colList2, true) && ($st4['status'] ?? '') === 'rolled_back',
       'ok=' . var_export(!empty($r4['ok']), true) . ' cols=[' . implode(',', $colList2) . '] status=' . ($st4['status'] ?? '?'));

    // V5 失败注入：非法 forward → promote 失败且不改生产
    $r5c = ChangePackageService::create('PG变更包失败注入', 'C6验证', 'zhushi',
        "ALTER TABLE zscp_verify ADD COLUMN should_not_exist TEXT; THIS_IS_INVALID_SQL;",
        "ALTER TABLE zscp_verify DROP COLUMN should_not_exist;");
    if (!empty($r5c['ok'])) {
        $id5 = (int) $r5c['id'];
        $pkgIds[] = $id5;
        $schemas[] = 'zs_pkg_bak_' . $id5;
        ChangePackageService::applyToTest($id5);   // 沙箱也会失败，忽略
        // 手动推到 verified（沙箱失败时 applyToTest 不会置 tested，这里直接改状态测 promote 的回滚）
        $pdo->exec("UPDATE change_packages SET status='verified' WHERE id=$id5");
        $r5 = ChangePackageService::promote($id5);
        $cols3 = $pdo->prepare("SELECT column_name FROM information_schema.columns WHERE table_schema='public' AND table_name='zscp_verify'");
        $cols3->execute(); $colList3 = $cols3->fetchAll(PDO::FETCH_COLUMN);
        $st5 = ChangePackageService::find($id5);
        ck('V5', '非法 forward → promote 失败且生产零变更（整体回滚）',
           empty($r5['ok']) && !in_array('should_not_exist', $colList3, true) && ($st5['status'] ?? '') === 'verified',
           'ok=' . var_export(empty($r5['ok']), true) . ' leaked=' . (in_array('should_not_exist', $colList3, true) ? 'Y' : 'N') .
           ' status=' . ($st5['status'] ?? '?') . ' err=' . substr((string)($r5['error'] ?? ''), 0, 80));
    } else {
        ck('V5', '非法 forward → promote 失败且生产零变更', false, 'create 失败');
    }
} catch (Throwable $e) {
    ck('EX', '脚本异常', false, get_class($e) . ': ' . $e->getMessage());
} finally {
    foreach ($schemas as $sc) {
        try { $pdo->exec("DROP SCHEMA IF EXISTS $sc CASCADE"); } catch (Throwable $ignore) {}
    }
    foreach ($tables as $t) { try { $pdo->exec("DROP TABLE IF EXISTS $t"); } catch (Throwable $ignore) {} }
    foreach ($pkgIds as $pid) { try { $pdo->exec("DELETE FROM change_packages WHERE id=$pid"); } catch (Throwable $ignore) {} }
}

$pass = 0;
foreach ($res as $r) {
    echo ($r['pass'] ? 'PASS' : 'FAIL'), '  ', $r['id'], '  ', $r['name'], "\n", '        raw: ', $r['raw'], "\n";
    if ($r['pass']) $pass++;
}
echo "\nRESULT PASS=$pass FAIL=" . (count($res) - $pass) . "\n";
exit($pass === count($res) ? 0 : 1);
