<?php
/**
 * 铸实 · Guzzle 兼容轻量 HTTP 客户端（零依赖·PHP 8.5 可用）
 * 依据：docs/RESTful-API数据服务设计方案-20261119.md
 *
 * 用 cURL 实现 Guzzle 同款用法：
 *   $client = new \App\Core\HttpClient\Client();
 *   $res = $client->get($url, ['headers'=>[], 'query'=>[], 'auth'=>[user,pass], 'timeout'=>1800]);
 *   $body = $res->getBody()->getContents();
 *   $code = $res->getStatusCode();
 *
 * 安全：出域白名单（secrets.ini 中 sap/odata/restful/mongo 的 base_url + [http] 显式清单），防 SSRF。
 */

namespace App\Core\HttpClient;

class Stream
{
    private string $content;
    public function __construct(string $content) { $this->content = $content; }
    public function getContents(): string { return $this->content; }
    public function __toString(): string { return $this->content; }
}

class Response
{
    private int $status;
    private Stream $body;
    private array $headers;
    public function __construct(int $status, string $body, array $headers = [])
    {
        $this->status = $status;
        $this->body = new Stream($body);
        $this->headers = $headers;
    }
    public function getStatusCode(): int { return $this->status; }
    public function getBody(): Stream { return $this->body; }
    public function getHeader(string $k): string
    {
        foreach ($this->headers as $name => $value) {
            if (strcasecmp($name, $k) === 0) { return (string) $value; }
        }
        return '';
    }
    public function getHeaders(): array { return $this->headers; }
}

class Client
{
    private array $defaultOptions;

    public function __construct(array $defaultOptions = [])
    {
        $this->defaultOptions = $defaultOptions;
    }

    /** 允许出域的 host 白名单（从 secrets.ini 读取，webroot 外） */
    private static function allowedHosts(): array
    {
        static $cache = null;
        if ($cache !== null) { return $cache; }
        $hosts = [];
        $f = dirname(__DIR__, 3) . '/conf/secrets.ini';
        if (is_file($f)) {
            $ini = parse_ini_file($f, true, INI_SCANNER_RAW) ?: [];
            // 各类型 base_url/endpoint 的 host 自动入白名单；另支持显式清单。
            foreach ([
                ['sap', 'ZS_SAP_BASE_URL'], ['odata', 'ZS_ODATA_BASE_URL'],
                ['restful', 'ZS_REST_BASE_URL'], ['mongo', 'ZS_MONGO_ENDPOINT'],
            ] as [$sec, $key]) {
                $base = $ini[$sec][$key] ?? '';
                if (is_string($base) && $base !== '') {
                    $h = parse_url($base, PHP_URL_HOST);
                    if (is_string($h) && $h !== '') { $hosts[] = strtolower($h); }
                }
            }
            $extra = $ini['http']['ZS_HTTP_ALLOW_HOSTS'] ?? '';
            if (is_string($extra) && $extra !== '') {
                foreach (preg_split('/[,;\s]+/', $extra) ?: [] as $h) {
                    $h = strtolower(trim($h));
                    if ($h !== '') { $hosts[] = $h; }
                }
            }
        }
        return $cache = $hosts;
    }

    private function assertAllowed(string $url): void
    {
        $hosts = self::allowedHosts();
        if (empty($hosts)) { return; } // 未配置白名单时不拦截（本地 mock 场景）
        $h = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($h === '' || !in_array($h, $hosts, true)) {
            throw new \RuntimeException('出域被拒：host 不在白名单（' . $h . '）');
        }
    }

    private function buildUrl(string $url, array $query): string
    {
        if (empty($query)) { return $url; }
        $sep = (strpos($url, '?') === false) ? '?' : '&';
        return $url . $sep . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /** 核心请求（Guzzle 同款 options: headers / query / auth / timeout / body / json） */
    public function request(string $method, string $url, array $options = []): Response
    {
        $opt = array_merge($this->defaultOptions, $options);
        $this->assertAllowed($url);
        $fullUrl = $this->buildUrl($url, $opt['query'] ?? []);

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $fullUrl,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => false,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 30,
            CURLOPT_TIMEOUT => (int) ($opt['timeout'] ?? 1800),
            // TLS 选项：默认严格校验（verify=true）；仅显式 verify=false 时放宽，用于自签证书内网环境
            CURLOPT_SSL_VERIFYPEER => (bool) ($opt['verify'] ?? true),
            CURLOPT_SSL_VERIFYHOST => (($opt['verify'] ?? true) ? 2 : 0),
            CURLOPT_USERAGENT => 'ZhuShi-Connector/1.0 (+PHP ' . PHP_VERSION . ')',
            CURLOPT_HTTPHEADER => $this->flattenHeaders($opt['headers'] ?? []),
        ]);

        if (!empty($opt['auth']) && is_array($opt['auth']) && count($opt['auth']) >= 2) {
            curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
            curl_setopt($ch, CURLOPT_USERPWD, $opt['auth'][0] . ':' . $opt['auth'][1]);
        }

        $body = $opt['body'] ?? null;
        if (isset($opt['json'])) {
            $body = json_encode($opt['json'], JSON_UNESCAPED_UNICODE);
            curl_setopt($ch, CURLOPT_HTTPHEADER, array_merge(
                $this->flattenHeaders($opt['headers'] ?? []),
                ['Content-Type: application/json']
            ));
        }
        if ($body !== null && $body !== '') { curl_setopt($ch, CURLOPT_POSTFIELDS, $body); }

        $respBody = curl_exec($ch);
        if ($respBody === false) {
            $err = curl_error($ch);
            $errno = curl_errno($ch);
            // PHP 8.5 起 curl_close() 已无效果并抛 deprecation，句柄随作用域自动释放
            throw new \RuntimeException('HTTP 请求失败：' . $err . '（errno=' . $errno . '）');
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        if ($status < 200 || $status >= 300) {
            throw new \RuntimeException('HTTP ' . $status . '：' . substr((string) $respBody, 0, 300));
        }
        return new Response($status, (string) $respBody);
    }

    public function get(string $url, array $options = []): Response { return $this->request('GET', $url, $options); }
    public function post(string $url, array $options = []): Response { return $this->request('POST', $url, $options); }
    public function put(string $url, array $options = []): Response { return $this->request('PUT', $url, $options); }
    public function delete(string $url, array $options = []): Response { return $this->request('DELETE', $url, $options); }

    private function flattenHeaders(array $headers): array
    {
        $out = [];
        foreach ($headers as $k => $v) {
            $out[] = is_int($k) ? (string) $v : $k . ': ' . $v;
        }
        return $out;
    }
}
