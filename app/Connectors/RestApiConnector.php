<?php
/**
 * 铸实 · 通用 REST API 连接器（FDL 式"API 数据源"）
 * 依据：docs/FDL式数据开发配置设计方案-20261119.md §4.1
 *
 * 能力：GET 拉取 → JSON 数组提取 → 增量参数（时间戳）→ 可选 HMAC 签名。
 * 安全：走 HttpClient 出域白名单；secret 从 secrets.ini [api] 引用，代码零明文。
 *       支持 mock_items 用于无网络测试。
 */

namespace App\Connectors;

use App\Core\HttpClient\Client;

class RestApiConnector implements ConnectorInterface
{
    use ConnectorTrait;

    protected array $describeRules = [
        'url' => ['type' => 'string', 'required' => true, 'desc' => 'REST 端点（host 须在出域白名单）'],
        'method' => ['type' => 'enum', 'options' => ['GET', 'POST', 'PUT', 'DELETE'], 'default' => 'GET', 'desc' => 'HTTP 方法'],
        'headers' => ['type' => 'object', 'default' => [], 'desc' => '请求头（JSON 对象，值支持 ${参数}）'],
        'query' => ['type' => 'object', 'default' => [], 'desc' => 'Query 参数（JSON 对象，值支持 ${参数}）'],
        'body' => ['type' => 'string', 'default' => '', 'desc' => '请求体文本（支持 ${参数}；JSON 自动补 Content-Type）'],
        'tls' => ['type' => 'object', 'default' => [], 'desc' => 'TLS 选项（JSON：verify=false 仅用于自签内网，默认严格校验）'],
        'auth_type' => ['type' => 'enum', 'options' => ['none', 'basic', 'hmac'], 'default' => 'none', 'desc' => '鉴权方式'],
        'auth_user_key' => ['type' => 'string', 'default' => '', 'desc' => 'secrets.ini 中用户名键'],
        'auth_pass_key' => ['type' => 'string', 'default' => '', 'desc' => 'secrets.ini 中密码键'],
        'data_path' => ['type' => 'string', 'default' => 'data', 'desc' => '结果集在 JSON 中的路径（点分隔）'],
        'page_param' => ['type' => 'string', 'default' => '', 'desc' => '分页页码参数名（空=不分页）'],
        'since_param' => ['type' => 'string', 'default' => '', 'desc' => '增量时间参数名'],
        'since_format' => ['type' => 'string', 'default' => 'Y-m-d\TH:i:s', 'desc' => '增量时间格式'],
    ];

    private Client $http;

    public function __construct(?Client $http = null) { $this->http = $http ?? new Client(); }

    public function name(): string { return 'rest_api'; }

    private function secret(string $key): string
    {
        if ($key === '') { return ''; }
        static $ini = null;
        if ($ini === null) {
            $f = dirname(__DIR__, 4) . '/conf/secrets.ini';
            $ini = is_file($f) ? (parse_ini_file($f, true, INI_SCANNER_RAW) ?: []) : [];
        }
        // [api] 优先，其次任意段的同名键
        return (string) ($ini['api'][$key] ?? '');
    }

    private function pickPath(array $json, string $path): array
    {
        if ($path === '') { return is_array($json) ? $json : []; }
        $cur = $json;
        foreach (explode('.', $path) as $seg) {
            if (!is_array($cur) || !array_key_exists($seg, $cur)) { return []; }
            $cur = $cur[$seg];
        }
        return is_array($cur) ? $cur : [];
    }

    public function fetch(array $config, array $state): array
    {
        $url = (string) ($config['url'] ?? '');
        if ($url === '' && empty($config['mock_items'])) {
            throw new \RuntimeException('REST 连接器缺少 url');
        }
        $method = strtoupper((string) ($config['method'] ?? 'GET'));
        $headers = is_array($config['headers'] ?? null) ? $config['headers'] : ['Accept' => 'application/json'];
        $query = is_array($config['query'] ?? null) ? $config['query'] : [];

        // 增量参数
        $sinceParam = (string) ($config['since_param'] ?? '');
        $since = $state['last_change'] ?? '';
        if ($sinceParam !== '' && $since !== '') { $query[$sinceParam] = $since; }

        // 鉴权
        $authType = (string) ($config['auth_type'] ?? 'none');
        $options = ['headers' => $headers, 'query' => $query, 'timeout' => 600];
        if ($authType === 'basic') {
            $u = $this->secret((string) ($config['auth_user_key'] ?? ''));
            $p = $this->secret((string) ($config['auth_pass_key'] ?? ''));
            if ($u !== '' && $p !== '') { $options['auth'] = [$u, $p]; }
        } elseif ($authType === 'hmac') {
            // 后端代签：用 secrets [api] 的 app_key/app_secret 生成签名头
            $key = $this->secret('ZS_API_APP_KEY');
            $sec = $this->secret('ZS_API_APP_SECRET');
            if ($key !== '' && $sec !== '') {
                $ts = time(); $nonce = bin2hex(random_bytes(8));
                $sign = hash_hmac('sha256', $key . $ts . $nonce, $sec);
                $headers['X-App-Key'] = $key;
                $headers['X-Timestamp'] = (string) $ts;
                $headers['X-Nonce'] = $nonce;
                $headers['X-Signature'] = $sign;
                $options['headers'] = $headers;
            }
        }

        // Body：文本原样发送；JSON 形态自动补 Content-Type（用户已显式指定则不覆盖）
        $bodyText = (string) ($config['body'] ?? '');
        if ($bodyText !== '') {
            $options['body'] = $bodyText;
            $trim = ltrim($bodyText);
            if (($trim[0] ?? '') === '{' || ($trim[0] ?? '') === '[') {
                $hasCT = false;
                foreach (array_keys($headers) as $hk) {
                    if (strcasecmp((string) $hk, 'Content-Type') === 0) { $hasCT = true; break; }
                }
                if (!$hasCT) { $options['headers']['Content-Type'] = 'application/json'; }
            }
        }
        // TLS：只接受 verify 开关，默认严格校验；其余 TLS 项不支持，不假实现
        $tls = is_array($config['tls'] ?? null) ? $config['tls'] : [];
        if (array_key_exists('verify', $tls)) { $options['verify'] = (bool) $tls['verify']; }

        $rawItems = [];
        $lastJson = [];
        $httpStatus = 0;
        if (!empty($config['mock_items'])) {
            $rawItems = $config['mock_items'];
            $lastJson = ['data' => $rawItems];
        } else {
            $pageParam = (string) ($config['page_param'] ?? '');
            $maxPages = min(100, (int) ($config['max_pages'] ?? 20));
            for ($page = 1; $page <= $maxPages; $page++) {
                if ($pageParam !== '') { $query[$pageParam] = $page; $options['query'] = $query; }
                $res = match ($method) {
                    'POST' => $this->http->post($url, $options),
                    'PUT' => $this->http->put($url, $options),
                    'DELETE' => $this->http->delete($url, $options),
                    'PATCH' => $this->http->request('PATCH', $url, $options),
                    default => $this->http->get($url, $options),
                };
                $httpStatus = $res->getStatusCode();
                $rawText = $res->getBody()->getContents();
                $lastJson = json_decode($rawText, true) ?: [];
                $batch = $this->pickPath($lastJson, (string) ($config['data_path'] ?? 'data'));
                $rawItems = array_merge($rawItems, $batch);
                if (!$config['page_size'] || count($batch) < (int) ($config['page_size'] ?? 0)) { break; }
            }
        }

        // 新 checkpoint：取增量字段最大值或保持
        $sinceField = (string) ($config['since_field'] ?? 'LastChangeDate');
        $maxSince = '';
        foreach ($rawItems as $it) {
            $v = $it[$sinceField] ?? '';
            if (is_string($v) && $v > $maxSince) { $maxSince = $v; }
        }
        return [
            'rows' => array_values(array_filter($rawItems, 'is_array')),
            'next_state' => ['last_change' => $maxSince !== '' ? $maxSince : $since],
            'meta' => ['connector' => $this->name(), 'count' => count($rawItems), 'url' => $url,
                       'http_status' => $httpStatus, 'raw_json' => $lastJson],
        ];
    }
}
