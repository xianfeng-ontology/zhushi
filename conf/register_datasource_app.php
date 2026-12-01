<?php
/**
 * GF05 数据源管理台 APP 注册（幂等，可重复执行）
 * 用法：php conf/register_datasource_app.php
 * 只新增缺失行，不修改既有 GF01-GF04。
 */
require_once __DIR__ . '/../core/Database.php';
$pdo = Database::pdo();
$now = date('Y-m-d H:i:s');
$code = 'GF05';

$a = $pdo->prepare('SELECT COUNT(*) FROM portal_apps WHERE code=?');
$a->execute([$code]);
$inPortal = (int) $a->fetchColumn();
if ($inPortal === 0) {
    $pdo->prepare('INSERT INTO portal_apps (code,name,icon,url,engine,category,hotkey,roles,sort,domain)
                   SELECT ?,?,?,?,?,?,?,?,?,? WHERE NOT EXISTS (SELECT 1 FROM portal_apps WHERE code=?)')
        ->execute([$code, '数据源管理台', '🔗', '/datasource-console', '', '数据', '', '*', 103, '数据', $code]);
}

$b = $pdo->prepare('SELECT COUNT(*) FROM app_defs WHERE code=?');
$b->execute([$code]);
$inDefs = (int) $b->fetchColumn();
if ($inDefs === 0) {
    $pdo->prepare('INSERT INTO app_defs (code,name,icon,intro,domain,type,entity,enabled,status,created_at,updated_at,life_sign,url)
                   SELECT ?,?,?,?,?,?,?,?,?,?,?,?,? WHERE NOT EXISTS (SELECT 1 FROM app_defs WHERE code=?)')
        ->execute([
            $code, '数据源管理台', '🔗',
            '独立配置 DB / RESTful / OData / 服务器数据集；配置后按 code 供其他 APP 与定时任务引用（含只读解析与引用关系）',
            '数据', 'business', '', 1, 'published', $now, $now, 'new', '/datasource-console', $code,
        ]);
}

$pa = $pdo->prepare('SELECT name,url,roles,domain FROM portal_apps WHERE code=?');
$pa->execute([$code]);
$ad = $pdo->prepare('SELECT name,url,enabled,status FROM app_defs WHERE code=?');
$ad->execute([$code]);
echo json_encode([
    'ok' => true,
    'portal_apps' => $pa->fetch(PDO::FETCH_ASSOC),
    'app_defs' => $ad->fetch(PDO::FETCH_ASSOC),
    'idempotent' => ($inPortal === 0 && $inDefs === 0) ? 'inserted' : 'already-present',
], JSON_UNESCAPED_UNICODE) . "\n";
