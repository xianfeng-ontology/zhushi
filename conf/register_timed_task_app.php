<?php
/**
 * GF06 定时数据开发台 APP 注册（幂等，可重复执行）
 * 用法：php conf/register_timed_task_app.php
 * 只新增缺失行，不修改既有 GF01-GF05；同时幂等播种 5 个默认流程分类。
 */
require_once __DIR__ . '/../core/Database.php';
$pdo = Database::pdo();
$now = date('Y-m-d H:i:s');
$code = 'GF06';

$a = $pdo->prepare('SELECT COUNT(*) FROM portal_apps WHERE code=?');
$a->execute([$code]);
$inPortal = (int) $a->fetchColumn();
if ($inPortal === 0) {
    $pdo->prepare('INSERT INTO portal_apps (code,name,icon,url,engine,category,hotkey,roles,sort,domain)
                   SELECT ?,?,?,?,?,?,?,?,?,? WHERE NOT EXISTS (SELECT 1 FROM portal_apps WHERE code=?)')
        ->execute([$code, '定时数据开发', '⏰', '/timed-task-console', '', '数据', '', '*', 104, '数据', $code]);
}

$b = $pdo->prepare('SELECT COUNT(*) FROM app_defs WHERE code=?');
$b->execute([$code]);
$inDefs = (int) $b->fetchColumn();
if ($inDefs === 0) {
    $pdo->prepare('INSERT INTO app_defs (code,name,icon,intro,domain,type,entity,enabled,status,created_at,updated_at,life_sign,url)
                   SELECT ?,?,?,?,?,?,?,?,?,?,?,?,? WHERE NOT EXISTS (SELECT 1 FROM app_defs WHERE code=?)')
        ->execute([
            $code, '定时数据开发', '⏰',
            '仿 FDL 定时任务：自定义流程分类 → 画布拖拽节点开发 → 草稿/发布双态 → Cron 调度与运行监控；复用 GF01 执行底座',
            '数据', 'business', '', 1, 'published', $now, $now, 'new', '/timed-task-console', $code,
        ]);
}

// 默认流程分类（仅补缺失，不覆盖用户改名/改色/排序）
$defaults = [
    ['DWH_SYNC',   '数仓同步',   '📊', '#2563eb', 10, '源表全量/增量同步到目标表'],
    ['API_COLLECT','API 采集',   '🌐', '#0891b2', 20, 'RESTful / OData 接口取数落地'],
    ['DATA_CLEAN', '清洗加工',   '🧹', '#7c3aed', 30, '数据转换、字段映射与质量清洗'],
    ['QUALITY_CHECK','质量检测', '✅', '#16a34a', 40, '质量断言与门禁校验流程'],
    ['CUSTOM',     '自定义流程', '🧩', '#64748b', 90, '用户自建的其他数据处理流程'],
];
$seeded = 0;
foreach ($defaults as $d) {
    $q = $pdo->prepare('SELECT COUNT(*) FROM etl_flow_category WHERE code=?');
    $q->execute([$d[0]]);
    if ((int) $q->fetchColumn() === 0) {
        $pdo->prepare('INSERT INTO etl_flow_category(code,name,icon,color,sort,description,builtin) VALUES(?,?,?,?,?,?,1)')
            ->execute($d);
        $seeded++;
    }
}

$pa = $pdo->prepare('SELECT name,url,roles,domain FROM portal_apps WHERE code=?');
$pa->execute([$code]);
$ad = $pdo->prepare('SELECT name,url,enabled,status FROM app_defs WHERE code=?');
$ad->execute([$code]);
echo json_encode([
    'ok' => true,
    'portal_apps' => $pa->fetch(PDO::FETCH_ASSOC),
    'app_defs' => $ad->fetch(PDO::FETCH_ASSOC),
    'categories_seeded' => $seeded,
    'idempotent' => ($inPortal === 0 && $inDefs === 0) ? 'inserted' : 'already-present',
], JSON_UNESCAPED_UNICODE) . "\n";
