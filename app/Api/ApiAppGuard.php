<?php
/**
 * 铸实 · API 应用授权闸门（绑定/有效期/IP/流控）
 * 依据：docs/MCP应用与API授权流控开发文档-20261120.md §4
 * 设计：配置即生效；api_app 无记录时返回 null（向后兼容旧单组凭据，闸门不介入）
 */
namespace App\Api;

use Database;

class ApiAppGuard
{
    private \PDO $pdo;
    public function __construct(?\PDO $pdo = null) { $this->pdo = $pdo ?? Database::pdo(); }

    /** 按 app_key 找应用（status=active） */
    public function findByCode(string $code): ?array
    {
        $s = $this->pdo->prepare("SELECT * FROM api_app WHERE code=? AND status='active'");
        $s->execute([$code]);
        $r = $s->fetch(\PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    public function list(): array
    {
        return $this->pdo->query("SELECT code,name,secret_ref,ip_allow,ip_deny,rate_limit,expires_at,status FROM api_app ORDER BY code")
            ->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** 取应用密钥（只从 webroot 外 secrets.ini [api_apps] 读，DB 仅存引用） */
    public function secretOf(array $app): string
    {
        $ref = (string) ($app['secret_ref'] ?? '');
        if ($ref === '' || !preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $ref)) { return ''; }
        static $cache = [];
        if (!isset($cache[$ref])) {
            $f = dirname(__DIR__, 4) . '/conf/secrets.ini';
            $ini = is_file($f) ? (parse_ini_file($f, true, INI_SCANNER_RAW) ?: []) : [];
            $v = $ini['api_apps'][$ref] ?? '';
            $cache[$ref] = is_string($v) ? $v : '';
        }
        return $cache[$ref];
    }

    /** 保存应用（secret 明文写入 secrets.ini [api_apps]；DB 存 ref + hash） */
    public function save(array $d): array
    {
        $code = strtoupper(trim((string) ($d['code'] ?? '')));
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_]{1,39}$/', $code)) { return [false, 'code 格式非法（字母开头，字母数字下划线）']; }
        $ref = (string) ($d['secret_ref'] ?? ('ZS_APP_' . $code));
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $ref)) { return [false, 'secret_ref 格式非法']; }
        $secret = (string) ($d['secret'] ?? '');
        $old = $this->findAny($code);
        if ($secret === '' && !$old) { return [false, '新建应用必须提供 secret（写入 secrets.ini）']; }
        if ($secret !== '') {
            $ok = $this->writeSecret($ref, $secret);
            if (!$ok) { return [false, '写入 secrets.ini 失败（检查 webroot 外配置权限）']; }
        } else {
            $ref = $old['secret_ref'];
        }
        $hash = $secret !== '' ? hash('sha256', $secret) : ($old['secret_hash'] ?? '');
        $rate = max(0, (int) ($d['rate_limit'] ?? 60));
        $statusIn = (string) ($d['status'] ?? 'active');
        $status = in_array($statusIn, ['active', 'disabled'], true) ? $statusIn : 'active';
        $fields = [
            'name' => (string) ($d['name'] ?? $code),
            'secret_ref' => $ref,
            'secret_hash' => $hash,
            'ip_allow' => (string) ($d['ip_allow'] ?? ''),
            'ip_deny' => (string) ($d['ip_deny'] ?? ''),
            'rate_limit' => $rate,
            'expires_at' => ($d['expires_at'] ?? '') === '' ? null : (string) $d['expires_at'],
            'status' => $status,
            'note' => (string) ($d['note'] ?? ''),
        ];
        if ($old) {
            $s = $this->pdo->prepare("UPDATE api_app SET name=?,secret_ref=?,secret_hash=?,ip_allow=?,ip_deny=?,rate_limit=?,expires_at=?,status=?,note=? WHERE code=?");
            $s->execute(array_merge(array_values($fields), [$code]));
        } else {
            $s = $this->pdo->prepare("INSERT INTO api_app(code,name,secret_ref,secret_hash,ip_allow,ip_deny,rate_limit,expires_at,status,note) VALUES(?,?,?,?,?,?,?,?,?,?)");
            $s->execute(array_merge([$code], array_values($fields)));
        }
        return [true, $this->findAny($code)];
    }

    private function findAny(string $code): ?array
    {
        $s = $this->pdo->prepare("SELECT * FROM api_app WHERE code=?");
        $s->execute([$code]);
        $r = $s->fetch(\PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    /** 明文密钥写 [api_apps] 段（保留其他键，原子替换） */
    private function writeSecret(string $ref, string $secret): bool
    {
        $f = dirname(__DIR__, 4) . '/conf/secrets.ini';
        if (!is_file($f) || !is_writable($f)) { return false; }
        $s = file_get_contents($f);
        $line = $ref . ' = ' . $secret;
        if (preg_match('/^\[api_apps\].*?(?=^\[|\z)/ms', $s, $m)) {
            $block = $m[0];
            if (preg_match('/^' . preg_quote($ref, '/') . '\s*=.*$/m', $block)) {
                $newBlock = preg_replace('/^' . preg_quote($ref, '/') . '\s*=.*$/m', $line, $block);
            } else {
                $newBlock = rtrim($block) . "\n" . $line . "\n";
            }
            $s = str_replace($block, $newBlock, $s);
        } else {
            $s = rtrim($s) . "\n\n[api_apps]\n" . $line . "\n";
        }
        return file_put_contents($f, $s, LOCK_EX) !== false;
    }

    public function delete(string $code): bool
    {
        if ($code === '') { return false; }
        $this->pdo->prepare("DELETE FROM api_app_grant WHERE app_code=?")->execute([$code]);
        return $this->pdo->prepare("DELETE FROM api_app WHERE code=?")->execute([$code]);
    }

    /** 应用-API 绑定 */
    public function grants(string $appCode): array
    {
        $s = $this->pdo->prepare("SELECT g.api_code,a.path,a.method,a.status FROM api_app_grant g LEFT JOIN api_registry a ON a.code=g.api_code WHERE g.app_code=? ORDER BY g.api_code");
        $s->execute([$appCode]);
        return $s->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function setGrant(string $appCode, string $apiCode, bool $enabled): bool
    {
        if ($appCode === '' || $apiCode === '') { return false; }
        $s = $this->pdo->prepare("INSERT INTO api_app_grant(app_code,api_code,enabled) VALUES(?,?,?) ON CONFLICT (app_code,api_code) DO UPDATE SET enabled=EXCLUDED.enabled");
        return $s->execute([$appCode, $apiCode, $enabled ? 1 : 0]);
    }

    public function unsetGrant(string $appCode, string $apiCode): bool
    {
        return $this->pdo->prepare("DELETE FROM api_app_grant WHERE app_code=? AND api_code=?")->execute([$appCode, $apiCode]);
    }

    /** 闸门：返回 null=通过，否则错误描述 */
    /** D3 流控报警：同一 app+api 每分钟只报一次，推送失败不影响主流程 */
    private function alertRateLimit(string $appCode, string $apiCode, int $limit): void
    {
        try {
            $q = $this->pdo->prepare("SELECT count(*) FROM api_alert_event
                                      WHERE app_code=? AND api_code=? AND kind='rate_limit'
                                      AND created_at >= datetime('now','-1 minutes')");
            $q->execute([$appCode, $apiCode]);
            if ((int) $q->fetchColumn() > 0) { return; }
            $this->pdo->prepare("INSERT INTO api_alert_event(app_code,api_code,kind,detail) VALUES(?,?,?,?)")
                ->execute([$appCode, $apiCode, 'rate_limit', "limit=$limit bucket=" . (int) floor(time() / 60)]);
            $p = dirname(__DIR__, 2) . '/core/AlertPusher.php';
            if (is_file($p)) {
                require_once $p;
                \AlertPusher::fire('rate_limit:' . $appCode . ':' . $apiCode, '⚠️ API 调用频率超限',
                    "应用 [$appCode] 调用 [$apiCode] 超过每分钟 $limit 次", 'warning');
            }
        } catch (\Throwable $e) {}
    }

    public function authorize(array $app, string $apiCode, string $ip, int $apiRateLimit = 0): ?string
    {
        if (($app['status'] ?? '') !== 'active') { return '应用已停用'; }
        $exp = (string) ($app['expires_at'] ?? '');
        if ($exp !== '' && strtotime($exp) !== false && strtotime($exp) < time()) { return '应用授权已过期'; }
        $deny = array_filter(array_map('trim', explode(',', (string) ($app['ip_deny'] ?? ''))));
        if ($ip !== '' && in_array($ip, $deny, true)) { return 'IP 在黑名单中'; }
        $allow = array_filter(array_map('trim', explode(',', (string) ($app['ip_allow'] ?? ''))));
        if (!empty($allow) && $ip !== '' && !in_array($ip, $allow, true)) { return 'IP 不在应用白名单'; }

        // 绑定：仅当该 API 配置了任一 grant 记录时才强制（配置即生效，零配置不拦）
        $s = $this->pdo->prepare("SELECT enabled FROM api_app_grant WHERE app_code=? AND api_code=?");
        $s->execute([$app['code'], $apiCode]);
        $bound = $s->fetchColumn();
        $st = $this->pdo->prepare("SELECT count(*) FROM api_app_grant WHERE api_code=?");
        $st->execute([$apiCode]);
        $hasAny = (int) $st->fetchColumn();
        if ($hasAny > 0 && ($bound === false || (int) $bound !== 1)) { return '应用未绑定此接口'; }

        // 流控：应用限额与接口限额取较小者；0=不限
        $limit = (int) ($app['rate_limit'] ?? 0);
        if ($apiRateLimit > 0) { $limit = $limit > 0 ? min($limit, $apiRateLimit) : $apiRateLimit; }
        if ($limit > 0) {
            $bucket = (int) floor(time() / 60);
            $up = $this->pdo->prepare("INSERT INTO api_rate_hit(app_code,api_code,minute_bucket,req_count) VALUES(?,?,?,1)
                ON CONFLICT (app_code,api_code,minute_bucket) DO UPDATE SET req_count=api_rate_hit.req_count+1");
            $up->execute([$app['code'], $apiCode, $bucket]);
            $cnt = $this->pdo->prepare("SELECT req_count FROM api_rate_hit WHERE app_code=? AND api_code=? AND minute_bucket=?");
            $cnt->execute([$app['code'], $apiCode, $bucket]);
            if ((int) $cnt->fetchColumn() > $limit) {
                $this->alertRateLimit((string) $app['code'], $apiCode, $limit);
                return '调用频率超限';
            }
        }
        return null;
    }
}
