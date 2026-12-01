<?php
/**
 * 铸实 · 调度心跳（B1 cron 消费者入口）
 * 用法：php shell/scheduler_tick.php [--once] [--dry] [--at=Y-m-d H:i:s]
 * 生产建议：zTasker / 系统 cron 每分钟调用一次。
 */
$base = dirname(__DIR__);
require_once $base . '/core/Database.php';
require_once $base . '/app/Etl/EtlRepository.php';
require_once $base . '/app/Etl/ConnectorFactory.php';
require_once $base . '/app/Etl/PipelineRunner.php';
require_once $base . '/app/Scheduler/InstanceState.php';
require_once $base . '/app/Scheduler/CronParser.php';
require_once $base . '/app/Scheduler/Scheduler.php';
foreach (['ConnectorTrait', 'ConnectorInterface', 'DataSourceTypes', 'SapODataConnector',
          'RestApiConnector', 'RestfulConnector', 'OdataConnector', 'DbSourceConnector',
          'MongoConnector', 'DbConnector', 'FileConnector', 'FromRawConnector'] as $f) {
    $p = $base . '/app/Connectors/' . $f . '.php';
    if (is_file($p)) { require_once $p; }
}

$args = $_SERVER['argv'] ?? [];
$dry = in_array('--dry', $args, true);
$at = null;
foreach ($args as $a) { if (str_starts_with($a, '--at=')) { $at = substr($a, 5); } }
try {
    $now = $at ? new DateTimeImmutable($at) : new DateTimeImmutable();
} catch (Throwable $e) {
    fwrite(STDERR, "BAD_AT: " . $e->getMessage() . "\n"); exit(2);
}

$repo = new \App\Etl\EtlRepository();
$runner = new \App\Etl\PipelineRunner($repo, \App\Etl\ConnectorFactory::map());
$scheduler = new \App\Scheduler\Scheduler($repo, $runner);
$out = $scheduler->tick($now, $dry);
echo json_encode(['at' => $now->format('Y-m-d H:i:s'), 'dry' => $dry] + $out,
                 JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
exit(empty($out['errors']) ? 0 : 1);
