<?php
/**
 * 铸实 · 真连 OData 只读链路种子（幂等 / --clean 回退）
 * 依据：docs/真连OData只读链路与缺陷补齐-开发文档-20261123.md §4
 * 账号口令只从 secrets.ini [sap] 读取，配置库只存非敏感项（base_url 是服务地址，不是凭据）。
 */
$base = dirname(__DIR__);
require_once $base . '/core/Database.php';
require_once $base . '/core/HttpClient.php';
foreach (['DataSourceTypes', 'ConnectorInterface', 'ConnectorTrait', 'SapODataConnector'] as $f) {
    require_once $base . '/app/Connectors/' . $f . '.php';
}
require_once $base . '/app/Etl/EtlRepository.php';

use App\Connectors\DataSourceTypes;
use App\Etl\EtlRepository;

$srcCode = 'ZS_ERPDATA_ODATA';
$taskCode = 'ZS_SAMPLE_ODATA_LIVE_READONLY';
$pdo = Database::pdo();
$repo = new EtlRepository();

if (in_array('--clean', $argv, true)) {
    $q = $pdo->prepare('SELECT id FROM etl_task WHERE code=?');
    $q->execute([$taskCode]);
    $tid = (int) $q->fetchColumn();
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
    ] as [$sql, $arg]) { $pdo->prepare($sql)->execute([$arg]); }
    echo json_encode(['action' => 'clean', 'task_id' => $tid], JSON_UNESCAPED_UNICODE) . "\n";
    exit(0);
}

$ini = parse_ini_file(dirname($base, 2) . '/conf/secrets.ini', true, INI_SCANNER_RAW) ?: [];
$baseUrl = rtrim((string) ($ini['sap']['ZS_SAP_BASE_URL'] ?? ''), '/');
if ($baseUrl === '') { echo json_encode(['ok' => false, 'error' => 'secrets.ini [sap] 未配置 ZS_SAP_BASE_URL']) . "\n"; exit(1); }

$config = [
    'base_url' => $baseUrl,
    'service' => 'API_PRODUCT_SRV',
    'entity' => 'A_Product',
    'version' => 'v2',
    'fields' => ['Product', 'BaseUnit', 'NetWeight', 'WeightUnit'],
    'days' => 365,
    'page_size' => 1,
    'max_pages' => 2,
    'headers' => ['FDLTimeout' => '600'],
    'auth_profile' => 'AUTH',
];
// 注册表 driver=odata 对应 OdataConnector；本链路验 SAP 专用连接器，显式用兼容键 sap_odata
$driver = 'sap_odata';
$repo->saveSource(['code' => $srcCode, 'name' => 'ERPDATA OData（真连只读）',
                   'type' => 'odata', 'driver' => $driver, 'config_ref' => '',
                   'status' => 'active', 'config_json' => $config]);

$steps = [[
    'seq' => 1, 'type' => 'extract', 'name' => 'OData 只读抽取', 'enabled' => 1, 'depends_on' => [],
    'config' => [
        'connector' => 'sap_odata',
        'service' => 'API_PRODUCT_SRV', 'entity' => 'A_Product', 'version' => 'v2',
        'fields' => ['Product', 'BaseUnit', 'NetWeight', 'WeightUnit'],
        'days' => 365, 'page_size' => 1, 'max_pages' => 2,
        'headers' => ['FDLTimeout' => '600'], 'auth_profile' => 'AUTH',
        '_ui' => ['x' => 120, 'y' => 100, 'edges' => []],
    ],
]];
$repo->saveTask(['code' => $taskCode, 'name' => 'OData 真连只读校验', 'source_id' => 0,
                 'trigger_type' => 'manual', 'status' => 'draft', 'owner' => 'seed',
                 'note' => '只读校验：service/entity + headers + 分页；不发布、不落业务表'], $steps);

echo json_encode(['ok' => true, 'source' => $srcCode, 'task' => $taskCode,
                  'driver' => $driver, 'steps' => count($steps),
                  'note' => 'base_url 为服务地址（非凭据）；账号口令仍在 secrets.ini'], JSON_UNESCAPED_UNICODE) . "\n";
