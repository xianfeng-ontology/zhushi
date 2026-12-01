<?php
/**
 * 铸实 · MongoDB 数据源连接器（Atlas Data API HTTPS 路径）
 * 依据：docs/数据源类型注册与连接测试-开发文档-20261122.md §2/§5
 *
 * 本机 PHP 无 mongodb 扩展；采用官方 Data API（action/find），
 * endpoint/API Key 均从 secrets.ini [mongo] 引用，代码与 DB 零明文。
 * 未配置 endpoint 时明确失败，绝不返回假成功。
 */
namespace App\Connectors;

use App\Core\HttpClient\Client;

class MongoConnector implements ConnectorInterface
{
    use ConnectorTrait;

    protected array $describeRules = [];

    private Client $http;

    public function __construct(?Client $http = null)
    {
        $this->http = $http ?? new Client();
        $this->describeRules = DataSourceTypes::rules('mongo');
    }

    public function name(): string { return 'mongo'; }

    private static function ini(): array
    {
        static $ini = null;
        if ($ini === null) {
            $f = dirname(__DIR__, 4) . '/conf/secrets.ini';
            $ini = is_file($f) ? (parse_ini_file($f, true, INI_SCANNER_RAW) ?: []) : [];
        }
        return $ini;
    }

    private function secret(array $config, string $field, string $defaultKey): string
    {
        $k = (string) ($config[$field] ?? $defaultKey);
        if ($k === '') { $k = $defaultKey; }
        $ini = self::ini();
        $v = $ini['mongo'][$k] ?? '';
        return is_string($v) ? $v : '';
    }

    /** @return array{rows:array,next_state:array,meta:array} */
    public function fetch(array $config, array $state): array
    {
        $endpoint = trim((string) ($config['endpoint'] ?? ''));
        if ($endpoint === '') { $endpoint = $this->secret($config, 'endpoint_key', 'ZS_MONGO_ENDPOINT'); }
        if ($endpoint === '') {
            throw new \RuntimeException('MongoDB 未配置 Data API endpoint（本机无 mongodb 扩展；请在 secrets [mongo] 配置 ZS_MONGO_ENDPOINT）');
        }
        $database = trim((string) ($config['database'] ?? ''));
        $collection = trim((string) ($config['collection'] ?? ''));
        if ($database === '' || $collection === '') { throw new \RuntimeException('MongoDB 需 database / collection'); }
        $apiKey = $this->secret($config, 'api_key_ref', 'ZS_MONGO_API_KEY');
        if ($apiKey === '') { throw new \RuntimeException('MongoDB 缺少 secrets [mongo] API Key 引用（不接收明文）'); }

        $filter = is_array($config['filter'] ?? null) ? $config['filter'] : [];
        $sinceField = (string) ($config['since_field'] ?? '');
        $since = (string) ($state['last_change'] ?? '');
        if ($sinceField !== '' && $since !== '') { $filter[$sinceField] = ['$gte' => $since]; }
        $payload = [
            'database' => $database,
            'collection' => $collection,
            'filter' => (object) $filter,
            'limit' => min(100000, max(1, (int) ($config['limit'] ?? 1000))),
        ];
        if (!empty($config['data_source'])) { $payload['dataSource'] = $config['data_source']; }

        if (!empty($config['mock_items'])) {
            $items = $config['mock_items'];
        } else {
            $res = $this->http->post(rtrim($endpoint, '/') . '/action/find', [
                'headers' => ['api-key' => $apiKey, 'Accept' => 'application/json'],
                'json' => $payload,
                'timeout' => 600,
            ]);
            $json = json_decode($res->getBody()->getContents(), true) ?: [];
            $items = $json['documents'] ?? [];
        }

        $rows = array_values(array_filter($items, 'is_array'));
        $maxSince = '';
        if ($sinceField !== '') {
            foreach ($rows as $r) {
                $v = $r[$sinceField] ?? '';
                if (is_scalar($v) && (string) $v > $maxSince) { $maxSince = (string) $v; }
            }
        }
        return [
            'rows' => $rows,
            'next_state' => ['last_change' => $maxSince !== '' ? $maxSince : $since],
            'meta' => ['connector' => $this->name(), 'database' => $database,
                       'collection' => $collection, 'count' => count($rows)],
        ];
    }

    public function test(array $config): array
    {
        $t0 = microtime(true);
        try {
            $cfg = $config;
            $cfg['limit'] = 1;
            $r = $this->fetch($cfg, []);
            return ['ok' => true, 'latency_ms' => (int) ((microtime(true) - $t0) * 1000),
                    'sample' => array_slice($r['rows'], 0, 2), 'row_count' => count($r['rows']), 'error' => ''];
        } catch (\Throwable $e) {
            return ['ok' => false, 'latency_ms' => (int) ((microtime(true) - $t0) * 1000),
                    'sample' => [], 'row_count' => 0, 'error' => $e->getMessage()];
        }
    }
}
