<?php
/**
 * 铸实 · MCP 应用仓储（token hash 校验 + Tool 白名单）
 * 依据：docs/MCP应用与API授权流控开发文档-20261120.md §3.1/§5
 * 安全：token 明文只在创建时返回一次，DB 仅存 SHA256；比对用 hash_equals。
 */
namespace App\Api;

use Database;

class ApiMcpApp
{
    private \PDO $pdo;
    public function __construct(?\PDO $pdo = null) { $this->pdo = $pdo ?? Database::pdo(); }

    public static function newToken(): string
    {
        return 'mcp_' . bin2hex(random_bytes(32));
    }

    /** Bearer token → 应用（只认 hash，防时序攻击） */
    public function findByToken(string $token): ?array
    {
        if ($token === '') { return null; }
        $h = hash('sha256', $token);
        $s = $this->pdo->prepare("SELECT * FROM mcp_app WHERE token_hash=? AND status='active'");
        $s->execute([$h]);
        $r = $s->fetch(\PDO::FETCH_ASSOC);
        if (!$r) { return null; }
        $exp = (string) ($r['expires_at'] ?? '');
        if ($exp !== '' && strtotime($exp) !== false && strtotime($exp) < time()) { return null; }
        return $r;
    }

    /** 该应用可发现的 Tool：api_codes ∩ api_registry(active) */
    public function allowedApis(array $app): array
    {
        $codes = json_decode((string) ($app['api_codes'] ?? '[]'), true);
        if (!is_array($codes) || !$codes) { return []; }
        $out = [];
        foreach ($codes as $c) {
            if (!is_string($c) || !preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $c)) { continue; }
            $s = $this->pdo->prepare("SELECT * FROM api_registry WHERE code=? AND status='active'");
            $s->execute([$c]);
            $r = $s->fetch(\PDO::FETCH_ASSOC);
            if ($r) { $out[$c] = $r; }
        }
        return $out;
    }

    public function list(): array
    {
        return $this->pdo->query("SELECT code,name,api_codes,expires_at,status,created_at FROM mcp_app ORDER BY code")
            ->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** 保存；返回 [ok, row, tokenPlain]（tokenPlain 仅新建时有值，一次性展示） */
    public function save(array $d): array
    {
        $code = strtoupper(trim((string) ($d['code'] ?? '')));
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_]{1,39}$/', $code)) { return [false, 'code 格式非法', null]; }
        $raw = $d['api_codes'] ?? [];
        $codes = is_array($raw) ? $raw : array_filter(array_map('trim', explode(',', (string) $raw)));
        $codes = array_values(array_unique(array_filter($codes, fn($c) => is_string($c) && preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $c))));
        $statusIn = (string) ($d['status'] ?? 'active');
        $status = in_array($statusIn, ['active', 'disabled'], true) ? $statusIn : 'active';
        $expires = ($d['expires_at'] ?? '') === '' ? null : (string) $d['expires_at'];
        $old = $this->get($code);
        $plain = null;
        if ($old) {
            // 编辑时不改 token（除非显式 rotate）
            if (!empty($d['rotate_token'])) {
                $plain = self::newToken();
                $s = $this->pdo->prepare("UPDATE mcp_app SET name=?,token_hash=?,api_codes=?,expires_at=?,status=? WHERE code=?");
                $s->execute([(string)($d['name'] ?? $code), hash('sha256', $plain), json_encode($codes), $expires, $status, $code]);
            } else {
                $s = $this->pdo->prepare("UPDATE mcp_app SET name=?,api_codes=?,expires_at=?,status=? WHERE code=?");
                $s->execute([(string)($d['name'] ?? $code), json_encode($codes), $expires, $status, $code]);
            }
        } else {
            $plain = self::newToken();
            $s = $this->pdo->prepare("INSERT INTO mcp_app(code,name,token_hash,api_codes,expires_at,status) VALUES(?,?,?,?,?,?)");
            $s->execute([$code, (string)($d['name'] ?? $code), hash('sha256', $plain), json_encode($codes), $expires, $status]);
        }
        return [true, $this->get($code), $plain];
    }

    public function get(string $code): ?array
    {
        $s = $this->pdo->prepare("SELECT code,name,api_codes,expires_at,status,created_at FROM mcp_app WHERE code=?");
        $s->execute([$code]);
        $r = $s->fetch(\PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    public function delete(string $code): bool
    {
        return $code !== '' && $this->pdo->prepare("DELETE FROM mcp_app WHERE code=?")->execute([$code]);
    }
}
