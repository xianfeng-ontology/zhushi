<?php
/**
 * 铸实 · FDL「料品中文_01」仿制样板任务种子脚本
 * 依据：docs/FDL料品中文01仿制样板-开发文档-20261123.md
 *
 * 用法：
 *   php conf/seed_fdl_sample_task.php          幂等创建/补齐样板（已发布则跳过）
 *   php conf/seed_fdl_sample_task.php --clean  清理样板及模拟库（可重复执行）
 *
 * 只新增/清理本脚本专属 code，不触碰既有任务或数据源。
 */
$base = dirname(__DIR__);
require_once $base . '/core/Database.php';
require_once $base . '/app/Etl/EtlRepository.php';

use App\Etl\EtlRepository;

$taskCode = 'ZS_SAMPLE_PRODUCT_CN_01';
$srcCode  = 'ZS_SAMPLE_ODATA_MOCK';
$dbFile   = $base . '/data/fdl_sample_sap_mock.db';
$backupDir = $base . '/backup/fdl_sample_20261123';
$clean = in_array('--clean', $argv, true);

$pdo = Database::pdo();
$repo = new EtlRepository();

/** 受影响行逻辑备份：文件已存在则不覆盖，保留首次状态 */
function backupRows(\PDO $pdo, string $dir, string $taskCode, string $srcCode): array
{
    if (!is_dir($dir)) { @mkdir($dir, 0755, true); }
    $sets = [
        'data_source'     => "SELECT * FROM data_source WHERE code IN ('$srcCode')",
        'etl_task'        => "SELECT * FROM etl_task WHERE code = '$taskCode'",
        'etl_task_draft'  => "SELECT * FROM etl_task_draft WHERE task_code = '$taskCode'",
        'etl_task_param'  => "SELECT * FROM etl_task_param WHERE task_code = '$taskCode'",
        'etl_publish_log' => "SELECT * FROM etl_publish_log WHERE task_code = '$taskCode'",
        'etl_task_event'  => "SELECT * FROM etl_task_event WHERE task_code = '$taskCode'",
    ];
    $files = [];
    foreach ($sets as $name => $sql) {
        $file = $dir . '/' . $name . '.json';
        if (!is_file($file)) {
            $rows = $pdo->query($sql)->fetchAll(\PDO::FETCH_ASSOC);
            file_put_contents($file, json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }
        $files[] = basename($file);
    }
    return $files;
}

/** 清理本样板专属数据（按 code / task_id 精确匹配） */
function cleanSample(\PDO $pdo, string $taskCode, string $srcCode, string $dbFile): array
{
    $t = $pdo->prepare('SELECT id FROM etl_task WHERE code=?');
    $t->execute([$taskCode]);
    $tid = (int) $t->fetchColumn();
    if ($tid > 0) {
        $pdo->prepare('DELETE FROM etl_run WHERE task_id=?')->execute([$tid]);
        $pdo->prepare('DELETE FROM etl_step WHERE task_id=?')->execute([$tid]);
    }
    foreach ([
        ['DELETE FROM etl_task_event WHERE task_code=?', $taskCode],
        ['DELETE FROM etl_task_param WHERE task_code=?', $taskCode],
        ['DELETE FROM etl_task_draft WHERE task_code=?', $taskCode],
        ['DELETE FROM etl_publish_log WHERE task_code=?', $taskCode],
        ['DELETE FROM etl_task WHERE code=?', $taskCode],
        ['DELETE FROM data_source WHERE code=?', $srcCode],
    ] as [$sql, $arg]) {
        $pdo->prepare($sql)->execute([$arg]);
    }
    if (is_file($dbFile)) { @unlink($dbFile); }
    return ['task_id' => $tid, 'db_removed' => !is_file($dbFile)];
}

/** 创建并重置本地模拟库（每列均显式定义，不复制任何生产数据） */
function buildMockDb(string $file): array
{
    $isNew = !is_file($file);
    $sp = new \PDO('sqlite:' . str_replace('\\', '/', $file), null, null,
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $sp->exec('CREATE TABLE IF NOT EXISTS s4hc_api_product_srv (
        product TEXT PRIMARY KEY, uptime TEXT, name TEXT, weight_kg REAL, safety_stock INTEGER)');
    $sp->exec('CREATE TABLE IF NOT EXISTS product_fetch_log (item TEXT, fetched_at TEXT)');
    $sp->exec('CREATE TABLE IF NOT EXISTS product_price_log (item TEXT, price REAL)');
    $sp->exec('CREATE TABLE IF NOT EXISTS product_stock_log (item TEXT, stock INTEGER)');
    $sp->exec('CREATE TABLE IF NOT EXISTS run_audit (event TEXT, detail TEXT)');
    foreach (['product_fetch_log', 'product_price_log', 'product_stock_log', 'run_audit'] as $t) {
        $sp->exec('DELETE FROM ' . $t);
    }
    $sp->exec("DELETE FROM s4hc_api_product_srv");
    $ins = $sp->prepare('INSERT INTO s4hc_api_product_srv(product,uptime,name,weight_kg,safety_stock) VALUES(?,?,?,?,?)');
    foreach ([['MAT-101', '中文料品A'], ['MAT-102', '中文料品B'], ['MAT-103', '中文料品C']] as $i => $row) {
        $ins->execute([$row[0], '2026-03-18', $row[1], null, 0]);
    }
    $count = (int) $sp->query('SELECT COUNT(*) FROM s4hc_api_product_srv')->fetchColumn();
    $sp = null;
    return ['created' => $isNew, 'products' => $count];
}

/** 边：把 FDL 式 lineCondition / label 写入目标步骤 _ui.edges */
function edge(int $from, int $to, string $condition = 'ON_SUCCESS', string $label = ''): array
{
    return ['from' => $from, 'to' => $to, 'label' => $label,
            'enabled' => true, 'condition' => $condition];
}

/** 步骤配置模板：与画布 exportSteps() 的 _ui 契约一致 */
function sampleSteps(): array
{
    $ui = static fn(int $x, int $y, array $edges = []): array => [
        'x' => $x, 'y' => $y, 'edges' => $edges,
    ];
    return [
        ['seq' => 1, 'type' => 'param_assignment', 'name' => '参数赋值', 'enabled' => 1, 'depends_on' => [],
         'config' => [
             'connection' => 'ZS_SAMPLE_ODATA_MOCK', 'mode' => 'sql',
             'sql' => "select group_concat(product, ',') as product from s4hc_api_product_srv where uptime='2026-03-18'",
             'outputs' => [['field' => 'product', 'param' => 'product', 'default' => 'MAT-101,MAT-102,MAT-103']],
             '_ui' => $ui(60, 80),
         ]],
        ['seq' => 2, 'type' => 'loop', 'name' => '循环容器', 'enabled' => 1, 'depends_on' => [1],
         'config' => [
             'loopType' => 'FOREACH', 'param' => 'product', 'separator' => ',',
             'maxLoop' => 10000, 'continueWithError' => false,
             'nodeParams' => [['name' => 'product']],
             'body' => [
                 ['type' => 'sql_script', 'name' => '数据同步(模拟)', 'enabled' => 1,
                  'config' => ['connection' => 'ZS_SAMPLE_ODATA_MOCK', 'sql_type' => 'singleSql',
                               'sql' => "insert into product_fetch_log(item,fetched_at) values('\${loop_item}','2026-03-18')"]],
             ],
             '_ui' => $ui(280, 80, [edge(1, 2)]),
         ]],
        ['seq' => 3, 'type' => 'loop', 'name' => '循环容器1', 'enabled' => 1, 'depends_on' => [2],
         'config' => [
             'loopType' => 'FOREACH', 'param' => 'product', 'separator' => ',',
             'maxLoop' => 10000, 'continueWithError' => false,
             'nodeParams' => [['name' => 'product']],
             'body' => [
                 ['type' => 'sql_script', 'name' => '数据同步-价格(模拟)', 'enabled' => 1,
                  'config' => ['connection' => 'ZS_SAMPLE_ODATA_MOCK', 'sql_type' => 'singleSql',
                               'sql' => "insert into product_price_log(item,price) values('\${loop_item}',12.5)"]],
                 ['type' => 'condition', 'name' => '容器内条件', 'enabled' => 1,
                  'config' => ['conditionItems' => [['conditionString' => '${ccc}>0', 'branch' => 'yes']]]],
             ],
             '_ui' => $ui(500, 80, [edge(2, 3)]),
         ]],
        ['seq' => 4, 'type' => 'condition', 'name' => '条件分支', 'enabled' => 1, 'depends_on' => [3],
         'config' => [
             'conditionItems' => [
                 ['conditionString' => '${ccc}>0', 'branch' => 'yes'],
                 ['conditionString' => '${ccc}<=0', 'branch' => 'no'],
             ],
             '_ui' => $ui(720, 80, [edge(3, 4)]),
         ]],
        ['seq' => 5, 'type' => 'sql_script', 'name' => 'SQL脚本', 'enabled' => 1, 'depends_on' => [4],
         'config' => [
             'connection' => 'ZS_SAMPLE_ODATA_MOCK', 'sql_type' => 'singleSql',
             'sql' => "update product_fetch_log set fetched_at='2026-03-19' where fetched_at='2026-03-18'",
             '_ui' => $ui(940, 80, [edge(4, 5, 'ON_SUCCESS', 'yes')]),
         ]],
        ['seq' => 6, 'type' => 'sql_script', 'name' => 'SQL脚本1', 'enabled' => 1, 'depends_on' => [5],
         'config' => [
             'connection' => 'ZS_SAMPLE_ODATA_MOCK', 'sql_type' => 'singleSql',
             'sql' => 'update s4hc_api_product_srv set weight_kg=0.5 where weight_kg is null',
             '_ui' => $ui(1160, 80, [edge(5, 6)]),
         ]],
        ['seq' => 7, 'type' => 'loop', 'name' => '循环容器2', 'enabled' => 1, 'depends_on' => [6],
         'config' => [
             'loopType' => 'FOREACH', 'param' => 'product', 'separator' => ',',
             'maxLoop' => 10000, 'continueWithError' => false,
             'nodeParams' => [['name' => 'product']],
             'body' => [
                 ['type' => 'sql_script', 'name' => '安全库存(模拟)', 'enabled' => 1,
                  'config' => ['connection' => 'ZS_SAMPLE_ODATA_MOCK', 'sql_type' => 'singleSql',
                               'sql' => "insert into product_stock_log(item,stock) values('\${loop_item}',100)"]],
             ],
             '_ui' => $ui(1380, 80, [edge(6, 7)]),
         ]],
        ['seq' => 8, 'type' => 'sql_script', 'name' => 'SQL脚本2', 'enabled' => 1, 'depends_on' => [7],
         'config' => [
             'connection' => 'ZS_SAMPLE_ODATA_MOCK', 'sql_type' => 'singleSql',
             'sql' => 'update s4hc_api_product_srv set safety_stock=200 where safety_stock=0',
             '_ui' => $ui(1600, 80, [edge(7, 8)]),
         ]],
        ['seq' => 9, 'type' => 'sql_script', 'name' => '失败处理(本地增强)', 'enabled' => 1, 'depends_on' => [6],
         'config' => [
             'connection' => 'ZS_SAMPLE_ODATA_MOCK', 'sql_type' => 'singleSql',
             'sql' => "insert into run_audit(event,detail) values('failure_captured','seq6')",
             '_ui' => $ui(1160, 260, [edge(6, 9, 'ON_FAILURE')]),
         ]],
    ];
}

if ($clean) {
    echo json_encode(['action' => 'clean'] + cleanSample($pdo, $taskCode, $srcCode, $dbFile),
        JSON_UNESCAPED_UNICODE) . "\n";
    exit(0);
}

$backups = backupRows($pdo, $backupDir, $taskCode, $srcCode);
$mock = buildMockDb($dbFile);
$config = json_encode(['path' => str_replace('\\', '/', $dbFile), 'allow_write' => true], JSON_UNESCAPED_UNICODE);
$existsSrc = $pdo->prepare('SELECT id FROM data_source WHERE code=?');
$existsSrc->execute([$srcCode]);
if ($existsSrc->fetchColumn()) {
    $pdo->prepare("UPDATE data_source SET name=?,type='db',driver='sqlite',config_ref='',config_json=?,status='active' WHERE code=?")
        ->execute(['FDL料品中文01模拟源(SQLite)', $config, $srcCode]);
} else {
    $pdo->prepare("INSERT INTO data_source(code,name,type,driver,config_ref,config_json,status) VALUES(?,?,'db','sqlite','',?,'active')")
        ->execute([$srcCode, 'FDL料品中文01模拟源(SQLite)', $config]);
}

$task = $repo->getTask($taskCode);
$draft = $repo->getDraft($taskCode);
if ($task && $draft && $draft['status'] === 'published') {
    echo json_encode(['action' => 'skip', 'reason' => '样板已发布', 'version' => (int) $task['version'],
                      'backup' => $backups, 'mock' => $mock], JSON_UNESCAPED_UNICODE) . "\n";
    exit(0);
}

$steps = sampleSteps();
$taskPayload = [
    'code' => $taskCode, 'name' => '料品中文_01 仿制样板', 'source_id' => 0,
    'trigger_type' => 'manual', 'status' => 'published', 'owner' => 'seed',
    'note' => 'FDL 料品中文_01 本地仿制样板（SQLite 模拟 ERPDATA/OData）',
];
$repo->saveDraft($taskCode, $taskPayload, $steps);
$repo->saveTaskParam($taskCode, 'ccc', '1', 'number', '参数级条件路由示例');
$pub = $repo->publishDraft($taskCode, 'seed_fdl_sample', '仿制样板 v1');

echo json_encode(['action' => 'seed', 'publish' => $pub, 'steps' => count($steps),
                  'edges' => 8, 'backup' => $backups, 'mock' => $mock], JSON_UNESCAPED_UNICODE) . "\n";
exit(empty($pub['ok']) ? 1 : 0);
