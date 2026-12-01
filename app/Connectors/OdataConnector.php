<?php
/**
 * 铸实 · 通用 OData 连接器（v2 / v4，配置化）
 * 依据：docs/数据源类型注册与连接测试-开发文档-20261122.md §2/§5
 *
 * 与 SapODataConnector 分工：后者是 SAP 产品主数据专用实现（含 to_Description）；
 * 本类处理任意 OData 服务：分页、字段选择、增量过滤、凭据组引用。
 */
namespace App\Connectors;

use App\Core\HttpClient\Client;

class OdataConnector implements ConnectorInterface
{
    use ConnectorTrait;

    protected array $describeRules = [];

    private Client $http;

    public function __construct(?Client $http = null)
    {
        $this->http = $http ?? new Client();
        $this->describeRules = DataSourceTypes::rules('odata');
    }

    public function name(): string { return 'odata'; }

    private static function ini(): array
    {
        static $ini = null;
        if ($ini === null) {
            $f = dirname(__DIR__, 4) . '/conf/secrets.ini';
            $ini = is_file($f) ? (parse_ini_file($f, true, INI_SCANNER_RAW) ?: []) : [];
        }
        return $ini;
    }

    /** 凭据按 profile 取 [odata] 优先，回落 [sap]；只取键名引用，不落库 */
    private function credential(array $config, string $suffix): string
    {
        $profile = strtoupper(trim((string) ($config['auth_profile'] ?? 'AUTH')));
        if ($profile === '') { $profile = 'AUTH'; }
        $keys = ['ZS_ODATA_' . $profile . '_' . $suffix, 'ZS_SAP_' . $profile . '_' . $suffix,
                 'ZS_ODATA_AUTH_' . $suffix, 'ZS_SAP_AUTH_' . $suffix];
        $ini = self::ini();
        foreach ($keys as $k) {
            foreach (['odata', 'sap'] as $sec) {
                $v = $ini[$sec][$k] ?? '';
                if (is_string($v) && $v !== '') { return $v; }
            }
        }
        return '';
    }

    private function base(array $config): string
    {
        $b = trim((string) ($config['base_url'] ?? ''));
        if ($b !== '') { return $b; }
        $ini = self::ini();
        foreach (['odata', 'sap'] as $sec) {
            foreach (['ZS_ODATA_BASE_URL', 'ZS_SAP_BASE_URL'] as $k) {
                $v = $ini[$sec][$k] ?? '';
                if (is_string($v) && $v !== '') { return $v; }
            }
        }
        return '';
    }

    /** @return array{rows:array,next_state:array,meta:array} */
    public function fetch(array $config, array $state): array
    {
        $base = $this->base($config);
        $service = trim((string) ($config['service'] ?? ''));
        $entity = trim((string) ($config['entity'] ?? ''));
        if ($base === '' || $service === '' || $entity === '') {
            throw new \RuntimeException('OData 需 base_url / service / entity');
        }
        $version = strtolower((string) ($config['version'] ?? 'v2')) === 'v4' ? 'v4' : 'v2';
        $url = rtrim($base, '/') . '/' . trim($service, '/') . '/' . trim($entity, '/');

        $fields = is_array($config['fields'] ?? null) ? array_values($config['fields']) : [];
        $sinceField = (string) ($config['since_field'] ?? 'LastChangeDate');
        $since = (string) ($state['last_change'] ?? '');
        $query = [];
        if ($fields) { $query['$select'] = implode(',', $fields); }
        if ($sinceField !== '' && $since !== '') {
            $query['$filter'] = $version === 'v4'
                ? "$sinceField ge $since"
                : "$sinceField ge datetime'$since'";
        }
        $limit = min(1000, max(1, (int) ($config['limit'] ?? 500)));
        $query['$top'] = $limit;

        $user = $this->credential($config, 'USER');
        $pass = $this->credential($config, 'PASS');
        $options = ['headers' => ['Accept' => 'application/json'], 'query' => $query, 'timeout' => 600];
        if ($user !== '' && $pass !== '') { $options['auth'] = [$user, $pass]; }

        if (!empty($config['mock_items'])) {
            $items = $config['mock_items'];
        } else {
            $res = $this->http->get($url, $options);
            $json = json_decode($res->getBody()->getContents(), true) ?: [];
            $items = $version === 'v4' ? ($json['value'] ?? []) : ($json['d']['results'] ?? []);
            $next = $version === 'v4' ? ($json['@odata.nextLink'] ?? '') : ($json['d']['__next'] ?? '');
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            $pages = 0;
            while ($next !== '' && $pages < 100) {
                $pages++;
                $nh = strtolower((string) parse_url($next, PHP_URL_HOST));
                if ($nh !== '' && $nh !== $host) { throw new \RuntimeException('OData 分页跳主机被拒: ' . $nh); }
                $r2 = $this->http->get($next, ['headers' => ['Accept' => 'application/json'], 'timeout' => 600]
                    + (empty($options['auth']) ? [] : ['auth' => $options['auth']]));
                $j2 = json_decode($r2->getBody()->getContents(), true) ?: [];
                $items = array_merge($items, $version === 'v4' ? ($j2['value'] ?? []) : ($j2['d']['results'] ?? []));
                $next = $version === 'v4' ? ($j2['@odata.nextLink'] ?? '') : ($j2['d']['__next'] ?? '');
            }
        }

        $rows = array_values(array_filter($items, 'is_array'));
        $maxSince = '';
        if ($sinceField !== '') {
            foreach ($rows as $r) {
                $v = $r[$sinceField] ?? '';
                if (is_string($v) && $v > $maxSince) { $maxSince = $v; }
            }
        }
        return [
            'rows' => $rows,
            'next_state' => ['last_change' => $maxSince !== '' ? $maxSince : $since],
            'meta' => ['connector' => $this->name(), 'version' => $version, 'service' => $service,
                       'entity' => $entity, 'count' => count($rows)],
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
