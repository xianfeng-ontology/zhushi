<?php
/**
 * 铸实 · 连接器注册表（配置驱动：driver 字符串 → 连接器实例）
 * 依据：docs/FDL式数据开发配置设计方案-20261119.md §4.1
 * 新增连接器只需在此登记一次，PipelineRunner 与 Web 管理页共用。
 */

namespace App\Etl;

use App\Connectors\ConnectorInterface;
use App\Connectors\SapODataConnector;
use App\Connectors\RestApiConnector;
use App\Connectors\DbConnector;
use App\Connectors\FileConnector;
use App\Connectors\FromRawConnector;
use App\Connectors\RestfulConnector;
use App\Connectors\OdataConnector;
use App\Connectors\DbSourceConnector;
use App\Connectors\MongoConnector;
use App\Connectors\IngestConnector;
use App\Connectors\DatasetConnector;
use App\Core\HttpClient\Client;

// 自包含：CLI/探针只 require 本文件即可获得全部连接器
foreach (['ConnectorTrait', 'ConnectorInterface', 'DataSourceTypes', 'SapODataConnector',
          'RestApiConnector', 'RestfulConnector', 'OdataConnector', 'DbSourceConnector',
          'MongoConnector', 'DbConnector', 'FileConnector', 'FromRawConnector', 'IngestConnector',
          'DatasetConnector'] as $_zs_conn) {
    $_zs_path = dirname(__DIR__) . '/Connectors/' . $_zs_conn . '.php';
    if (is_file($_zs_path)) { require_once $_zs_path; }
}
if (!class_exists(Client::class, false) && is_file(dirname(__DIR__, 2) . '/core/HttpClient.php')) {
    require_once dirname(__DIR__, 2) . '/core/HttpClient.php';
}

class ConnectorFactory
{
    public static function map(?Client $http = null): array
    {
        $http = $http ?? new Client();
        return [
            // 七类正式数据源（2026-11-22）
            'restful'   => new RestfulConnector($http),
            'odata'     => new OdataConnector($http),
            'pgsql'     => new DbSourceConnector('pgsql'),
            'sqlite'    => new DbSourceConnector('sqlite'),
            'mssql'     => new DbSourceConnector('mssql'),
            'mysql'     => new DbSourceConnector('mysql'),
            'mongo'     => new MongoConnector($http),
            'dataset'   => new DatasetConnector(),
            // 旧键兼容（存量任务不中断）
            'sap_odata' => new SapODataConnector($http),
            'rest_api'  => new RestApiConnector($http),
            'db_table'  => new DbConnector(),
            'file_csv'  => new FileConnector(),
            'from_raw'  => new FromRawConnector(),
            'ingest'    => new IngestConnector(),
        ];
    }

    public static function describeAll(): array
    {
        $out = [];
        foreach (self::map() as $k => $c) {
            /** @var ConnectorInterface $c */
            $out[$k] = $c->describe();
        }
        return $out;
    }
}
