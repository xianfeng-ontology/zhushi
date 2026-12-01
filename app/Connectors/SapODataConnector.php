<?php
/**
 * 铸实 · SAP S/4HANA Cloud OData 连接器（复刻 API_PRODUCT_SRV.php 并修正其缺陷）
 * 依据：docs/RESTful-API数据服务设计方案-20261119.md
 *
 * 原脚本逻辑：API_PRODUCT_SRV/A_Product → $filter LastChangeDate ge datetime → d.results
 *            → UTF-8 转 GBK → 按 Product upsert → to_Description(ZH)
 * 修正缺陷：① 原 $A15(YY1_BRANDNAME_PRD) 未赋值 ② 原脚本未处理 OData 分页 __next（会漏数据）
 *
 * 安全：base_url / auth 从 secrets.ini [sap] 引用，代码零明文；HttpClient 出域白名单。
 */

namespace App\Connectors;

use App\Core\HttpClient\Client;

class SapODataConnector implements ConnectorInterface
{
    use ConnectorTrait;

    /** 界面/文档生成用的配置项规则 */
    protected array $describeRules = [
        'entity' => ['type' => 'string', 'default' => 'A_Product', 'desc' => 'OData 实体集'],
        'service' => ['type' => 'string', 'default' => 'API_PRODUCT_SRV', 'desc' => 'OData 服务名'],
        'fields' => ['type' => 'array', 'default' => [], 'desc' => '$select 字段列表'],
        'days' => ['type' => 'int', 'default' => 10, 'min' => 1, 'max' => 365, 'desc' => '增量回看天数'],
        'encoding' => ['type' => 'enum', 'options' => ['UTF-8', 'GBK'], 'default' => 'UTF-8', 'desc' => '目标编码'],
        'description_lang' => ['type' => 'string', 'default' => 'ZH', 'desc' => '描述语言'],
        'base_url_key' => ['type' => 'string', 'default' => 'ZS_SAP_BASE_URL', 'desc' => 'secrets.ini 引用键（不填明文）'],
        'auth_profile' => ['type' => 'string', 'default' => 'AUTH', 'desc' => '凭据组名，对应 secrets.ini [sap] ZS_SAP_{PROFILE}_USER/PASS；大小写不敏感，留空= AUTH'],
        'headers' => ['type' => 'object', 'default' => [], 'desc' => '附加请求头（Accept/FDLTimeout/X-*；禁止 Authorization 明文）'],
        'page_size' => ['type' => 'int', 'default' => 0, 'min' => 0, 'max' => 1000, 'desc' => '0=按 __next；>0 用 $top/$skip 分页'],
        'max_pages' => ['type' => 'int', 'default' => 20, 'min' => 1, 'max' => 100, 'desc' => '分页最大页数'],
    ];

    private Client $http;

    public function __construct(?Client $http = null)
    {
        $this->http = $http ?? new Client();
    }

    public function name(): string { return 'sap_odata'; }

    /** D3：合并附加请求头，显式拒绝凭据明文头（纵深防御，仓储层还有 D1 闸门） */
    private function mergeHeaders(array $config): array
    {
        $headers = ['Accept' => 'application/json'];
        $forbidden = ['authorization', 'proxy-authorization', 'cookie', 'set-cookie',
                      'x-api-key', 'api_key', 'token', 'password', 'passwd'];
        foreach ((is_array($config['headers'] ?? null) ? $config['headers'] : []) as $k => $v) {
            $name = (string) $k;
            if (in_array(strtolower($name), $forbidden, true)) {
                throw new \RuntimeException('OData 请求头禁止明文凭据: ' . $name . '（改走 secrets.ini）');
            }
            if (is_scalar($v)) { $headers[$name] = (string) $v; }
        }
        return $headers;
    }

    /** 当前凭据组：配置 auth_profile 决定；留空回落 AUTH（旧键兼容） */
    private function profile(array $config): string
    {
        $p = strtoupper(trim((string) ($config['auth_profile'] ?? 'AUTH')));
        return $p === '' ? 'AUTH' : $p;
    }

    /**
     * 读取 secrets.ini [sap]（webroot 外）
     * - 直传值（mock/覆盖）优先；
     * - base_url 全局唯一，不随凭据组切换；
     * - 账号/口令按 ZS_SAP_{PROFILE}_USER/PASS 取，未命中回退 ZS_SAP_AUTH_*。
     */
    private function credential(array $config, string $key, string $default = ''): string
    {
        $ref = $config[$key] ?? '';
        if (is_string($ref) && $ref !== '') { return $ref; } // 允许 mock 直接传值

        static $ini = null;
        if ($ini === null) {
            $f = dirname(__DIR__, 4) . '/conf/secrets.ini';
            $ini = is_file($f) ? (parse_ini_file($f, true, INI_SCANNER_RAW) ?: []) : [];
        }
        $sap = $ini['sap'] ?? [];

        if ($key === 'ZS_SAP_BASE_URL') {
            $v = $sap[$key] ?? '';
            return is_string($v) && $v !== '' ? $v : $default;
        }

        $suffix = null;
        if (str_ends_with($key, '_USER')) { $suffix = 'USER'; }
        elseif (str_ends_with($key, '_PASS')) { $suffix = 'PASS'; }
        if ($suffix !== null) {
            $candidates = ['ZS_SAP_' . $this->profile($config) . '_' . $suffix, 'ZS_SAP_AUTH_' . $suffix];
            foreach ($candidates as $ck) {
                $v = $sap[$ck] ?? '';
                if (is_string($v) && $v !== '') { return $v; }
            }
            return $default;
        }

        $v = $sap[$key] ?? '';
        return is_string($v) ? ($v !== '' ? $v : $default) : $default;
    }

    /**
     * fetch：拉取产品主数据 + 中文描述
     * config:
     *   base_url_key    => secrets [sap] ZS_SAP_BASE_URL（或直传 base_url）
     *   entity          => A_Product（默认）
     *   fields          => 字段数组（默认覆盖原 17 字段）
     *   days            => 增量天数（默认 10）
     *   description_lang=> 'ZH'
     *   mock_items      => 仅测试用：直接返回模拟 d.results
     */
    public function fetch(array $config, array $state): array
    {
        $base = $this->credential($config, 'ZS_SAP_BASE_URL', $config['base_url'] ?? '');
        $user = $this->credential($config, 'ZS_SAP_AUTH_USER', $config['auth_user'] ?? '');
        $pass = $this->credential($config, 'ZS_SAP_AUTH_PASS', $config['auth_pass'] ?? '');
        $entity = $config['entity'] ?? 'A_Product';
        $service = $config['service'] ?? 'API_PRODUCT_SRV';
        $fields = $config['fields'] ?? [
            'Product','ProductType','ProductGroup','ItemCategoryGroup','BaseUnit',
            'NetWeight','WeightUnit','GrossWeight','ProductOldID','IsMarkedForDeletion',
            'SizeOrDimensionText','YY1_RDP_PRD','YY1_FOODNAME_PRD','YY1_RDPROJECT_PRD',
            'YY1_ForTheProduct_PRD','YY1_BRANDNAME_PRD',
        ];
        $days = max(1, (int) ($config['days'] ?? 10));
        $lang = $config['description_lang'] ?? 'ZH';

        $url = rtrim($base, '/') . "/sap/opu/odata/sap/{$service}/{$entity}";

        // 增量起点：state.checkpoint 优先，否则按 days 回推
        $since = $state['last_change'] ?? date('Y-m-d', strtotime("-{$days} day")) . 'T00:00:00';
        $query = [
            '$filter' => "LastChangeDate ge (datetime'" . $since . "')",
            '$select' => implode(',', $fields),
        ];

        $auth = ($user !== '' && $pass !== '') ? [$user, $pass] : [];
        $headers = $this->mergeHeaders($config);
        $options = ['headers' => $headers, 'query' => $query, 'timeout' => 1800];
        if (!empty($auth)) { $options['auth'] = $auth; }
        $pageSize = min(1000, max(0, (int) ($config['page_size'] ?? 0)));
        $maxPages = min(100, max(1, (int) ($config['max_pages'] ?? 20)));

        // mock 模式（测试/无网络）：跳过 HTTP
        if (!empty($config['mock_items'])) {
            $rawItems = $config['mock_items'];
            $nextUrl = '';
        } elseif ($pageSize > 0) {
            // D4：$top/$skip 分页；真连不返回 __next 时仍可逐页拉取
            $rawItems = [];
            $nextUrl = '';
            for ($page = 0; $page < $maxPages; $page++) {
                $paged = $options;
                $paged['query'] = $query + ['$top' => $pageSize, '$skip' => $page * $pageSize];
                $res = $this->http->get($url, $paged);
                $json = json_decode($res->getBody()->getContents(), true);
                $batch = $json['d']['results'] ?? [];
                $rawItems = array_merge($rawItems, $batch);
                if (count($batch) < $pageSize) { break; }
            }
        } else {
            $res = $this->http->get($url, $options);
            $json = json_decode($res->getBody()->getContents(), true);
            $rawItems = $json['d']['results'] ?? [];
            $nextUrl = $json['d']['__next'] ?? '';
            // 原 __next 分页路径保留
            $page = 0;
            while ($nextUrl !== '' && $page < $maxPages) {
                $page++;
                $res2 = $this->http->get($nextUrl, ['headers' => $headers, 'timeout' => 1800] + (empty($auth) ? [] : ['auth' => $auth]));
                $j2 = json_decode($res2->getBody()->getContents(), true);
                $rawItems = array_merge($rawItems, $j2['d']['results'] ?? []);
                $nextUrl = $j2['d']['__next'] ?? '';
            }
        }

        // 字段映射 + GBK 转码（原脚本逻辑）；UTF-8 输入 → 目标编码由 config.encoding 决定
        $encoding = strtoupper((string) ($config['encoding'] ?? 'UTF-8'));
        $rows = [];
        foreach ($rawItems as $it) {
            if (empty($it['Product'])) { continue; }
            $row = [];
            foreach ($fields as $f) {
                $v = $it[$f] ?? '';
                if ($encoding === 'GBK' && is_string($v)) {
                    $v = function_exists('iconv') ? (iconv('UTF-8', 'GBK//IGNORE', $v) ?: $v) : $v;
                }
                // 转义单引号（写 SQL 时的防御；正式写入走参数化，此处仅规整）
                $row[$f] = is_string($v) ? str_replace("'", "''", $v) : $v;
            }
            $rows[] = $row;
        }

        // 中文描述（to_Description）——mock 模式用 mock_descriptions
        $descriptions = [];
        $descriptionsErrors = [];
        if (!empty($config['mock_descriptions'])) {
            $descriptions = $config['mock_descriptions'];
        } elseif (!empty($rows)) {
            foreach ($rows as $r) {
                $p = $r['Product'] ?? '';
                if ($p === '') { continue; }
                $durl = rtrim($base, '/') . "/sap/opu/odata/sap/{$service}/{$entity}('" . rawurlencode($p) . "')/to_Description";
                try {
                    $dres = $this->http->get($durl, [
                        'headers' => ['Accept' => 'application/json'],
                        'query' => ['$filter' => "Language eq '{$lang}'"],
                        'timeout' => 1800,
                    ] + (empty($auth) ? [] : ['auth' => $auth]));
                    $dj = json_decode($dres->getBody()->getContents(), true);
                    $d0 = $dj['d']['results'][0] ?? [];
                    if (!empty($d0['Product'])) {
                        $dv = $d0['ProductDescription'] ?? '';
                        if ($encoding === 'GBK' && is_string($dv)) {
                            $dv = function_exists('iconv') ? (iconv('UTF-8', 'GBK//IGNORE', $dv) ?: $dv) : $dv;
                        }
                        $descriptions[] = [
                            'Product' => $d0['Product'],
                            'Language' => $d0['Language'] ?? $lang,
                            'ProductDescription' => str_replace("'", "''", (string) $dv),
                        ];
                    }
                } catch (\Throwable $e) {
                    // 描述拉取失败不影响主数据；记录到 meta
                    $descriptionsErrors[] = $p . ':' . $e->getMessage();
                }
            }
        }

        // 新 checkpoint = 本批最大 LastChangeDate（若字段存在）或当前时间
        $maxChange = '';
        foreach ($rawItems as $it) {
            $lc = $it['LastChangeDate'] ?? '';
            if (is_string($lc) && $lc > $maxChange) { $maxChange = $lc; }
        }

        return [
            'rows' => $rows,
            'descriptions' => $descriptions,
            'next_state' => ['last_change' => $maxChange !== '' ? $maxChange : $state['last_change'] ?? ''],
            'meta' => [
                'connector' => $this->name(),
                'profile' => $this->profile($config),
                'service' => $service,
                'entity' => $entity,
                'count' => count($rows),
                'desc_count' => count($descriptions),
                'since' => $since,
                'error' => $descriptionsErrors ?? [],
            ],
        ];
    }
}
