<?php
/**
 * 铸实 · API 接口注册表仓储（PhalApi 式配置化发布）
 * 依据：docs/PhalApi式接口服务设计方案-20261119.md §4.1/§5
 * 表：api_registry（原 0 行空壳，2026-11-20 激活并扩 7 列）
 */

namespace App\Api;

use Database;

class ApiRegistry
{
    private \PDO $pdo;

    public function __construct(?\PDO $pdo = null) { $this->pdo = $pdo ?? Database::pdo(); }

    public function list(?string $status = null): array
    {
        if ($status) {
            $s = $this->pdo->prepare("SELECT * FROM api_registry WHERE status=? ORDER BY code");
            $s->execute([$status]);
            return $s->fetchAll(\PDO::FETCH_ASSOC);
        }
        return $this->pdo->query("SELECT * FROM api_registry ORDER BY code")->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function get(string $code): ?array
    {
        $s = $this->pdo->prepare("SELECT * FROM api_registry WHERE code=?");
        $s->execute([$code]);
        $r = $s->fetch(\PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    /** 按路由路径+方法查（分发器调用） */
    public function findByRoute(string $path, string $method): ?array
    {
        $s = $this->pdo->prepare("SELECT * FROM api_registry WHERE path=? AND upper(method)=upper(?) AND status='active' AND (deprecated_at IS NULL) LIMIT 1");
        $s->execute([$path, $method]);
        $r = $s->fetch(\PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    /** 发布/更新一条接口配置；发布时校验 service_class 存在（fail loud） */
    public function save(array $d): array
    {
        $code = (string) ($d['code'] ?? '');
        if ($code === '') { return [false, 'code 不能为空']; }
        $path = (string) ($d['path'] ?? '');
        if (!preg_match('#^/api/v1/[A-Za-z][A-Za-z0-9_]*/[A-Za-z][A-Za-z0-9_]*$#', $path)) {
            return [false, 'path 格式须为 /api/v1/{Service}/{Action}'];
        }
        $status = (string) ($d['status'] ?? 'draft');
        if (!in_array($status, ['draft', 'active', 'disabled'], true)) { return [false, 'status 非法']; }

        // 发布时校验 service_class 对应文件/类存在
        if ($status === 'active') {
            [$clsOk, $err] = $this->validateService((string) ($d['service_class'] ?? ''), (string) ($d['action'] ?? ''));
            if (!$clsOk) { return [false, $err]; }
        }

        $serviceClass = (string) ($d['service_class'] ?? '');
        $module = (string) ($d['module'] ?? '');
        $method = strtoupper((string) ($d['method'] ?? 'GET'));
        $action = (string) ($d['action'] ?? '');
        $auth = (int) ($d['auth_required'] ?? 1);
        $rate = max(0, (int) ($d['rate_limit'] ?? 60));
        $version = (string) ($d['version'] ?? '1.0.0');
        $old = $this->get($code);
        if ($old) {
            $s = $this->pdo->prepare("UPDATE api_registry SET path=?,method=?,module=?,service_class=?,action=?,auth_required=?,rate_limit=?,status=?,version=?,deprecated_at=? WHERE code=?");
            $s->execute([$path, $method, $module, $serviceClass, $action, $auth, $rate, $status, $version, $d['deprecated_at'] ?? null, $code]);
        } else {
            $s = $this->pdo->prepare("INSERT INTO api_registry(code,path,method,module,service_class,action,auth_required,rate_limit,status,version,deprecated_at,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,CURRENT_TIMESTAMP)");
            $s->execute([$code, $path, $method, $module, $serviceClass, $action, $auth, $rate, $status, $version, $d['deprecated_at'] ?? null]);
        }
        return [true, $this->get($code)];
    }

    public function setStatus(string $code, string $status): bool
    {
        if (!in_array($status, ['draft', 'active', 'disabled'], true)) { return false; }
        $s = $this->pdo->prepare("UPDATE api_registry SET status=? WHERE code=?");
        return $s->execute([$status, $code]);
    }

    /** 删除接口配置（管理台 CRUD，2026-11-20 补齐） */
    public function delete(string $code): bool
    {
        if ($code === '') { return false; }
        return $this->pdo->prepare("DELETE FROM api_registry WHERE code=?")->execute([$code]);
    }

    /** 校验 service_class 文件存在、类存在、action 方法存在 */
    private function validateService(string $serviceClass, string $action): array
    {
        if ($serviceClass === '') { return [false, 'service_class 不能为空']; }
        // 允许 app/Api/XxxApi.php 相对路径 或 App\Api\XxxApi 类名
        $file = null;
        if (str_starts_with($serviceClass, 'app/')) {
            $file = dirname(__DIR__, 2) . '/' . $serviceClass;
        } elseif (str_starts_with($serviceClass, 'App\\Api\\')) {
            // 类名格式 App\Api\XxxApi → app/Api/XxxApi.php（用字符串解析避开正则反斜杠转义）
            $short = substr($serviceClass, strlen('App\\Api\\'));
            if ($short !== '' && preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $short)) {
                $file = __DIR__ . '/' . $short . '.php';   // ApiRegistry 与 XxxApi 同在 app/Api/
            }
        }
        if (!$file || !is_file($file)) { return [false, 'service_class 文件不存在: ' . $serviceClass]; }
        // 依赖守卫：Api 类继承 BaseApi → 依赖 ApiContract/ApiResponse；独立加载场景（CLI/校验）需先引入
        if (!class_exists('\\App\\Core\\Api\\ApiContract', false)) { require_once dirname(__DIR__, 2) . '/core/ApiContract.php'; }
        if (!class_exists('\\App\\Core\\Api\\ApiResponse', false)) { require_once dirname(__DIR__, 2) . '/core/ApiResponse.php'; }
        if (!class_exists('\\App\\Api\\BaseApi', false)) {
            require_once dirname(__DIR__) . '/Api/BaseApi.php';
        }
        require_once $file;
        $cls = str_starts_with($serviceClass, 'App\\') ? $serviceClass : '\\App\\Api\\' . basename($serviceClass, '.php');
        if (!class_exists($cls)) { return [false, '类不存在: ' . $cls]; }
        if ($action !== '' && !method_exists($cls, $action)) { return [false, '方法不存在: ' . $cls . '::' . $action]; }
        return [true, null];
    }
}
