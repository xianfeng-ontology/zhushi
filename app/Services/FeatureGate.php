<?php
/**
 * 铸实 · 功能点注册制 + 数据连接三级权限 + 次级管理员（E5 / FDL doc-212/176~179）
 * 口径：未注册功能点一律不可用；admin 全通；次级管理员仅其 scope 内；
 * 数据连接权限 use < manage < grant，grant 可授权他人。
 */
namespace App\Services;

use Database;

final class FeatureGate
{
    public const LEVELS = ['use' => 1, 'manage' => 2, 'grant' => 3];

    /** 功能点是否可用 */
    public static function allowed(string $code, string $userId, string $role): bool
    {
        $pdo = Database::pdo();
        $q = $pdo->prepare('SELECT * FROM feature_point WHERE code=? AND enabled=1');
        $q->execute([$code]);
        $f = $q->fetch(\PDO::FETCH_ASSOC);
        if (!$f) { return false; }
        if ($role === 'admin') { return true; }
        $s = $pdo->prepare('SELECT scope FROM sub_admin WHERE user_id=?');
        $s->execute([$userId]);
        $scope = $s->fetchColumn();
        if ($scope !== false && $scope !== '') {
            return str_contains((string) $scope, (string) $f['module'])
                || str_contains((string) $scope, $code)
                || str_contains($code, (string) $scope);
        }
        // 普通用户：注册且启用的功能点可用（细粒度授权由既有 RBAC 承担）
        return true;
    }

    /** 数据连接权限：role=admin 视为 grant 级 */
    public static function connLevel(string $connCode, string $userId, string $role): string
    {
        if ($role === 'admin') { return 'grant'; }
        $q = Database::pdo()->prepare('SELECT level FROM data_conn_perm WHERE conn_code=? AND user_id=?');
        $q->execute([$connCode, $userId]);
        $v = $q->fetchColumn();
        return $v === false ? '' : (string) $v;
    }

    public static function can(string $connCode, string $userId, string $role, string $need): bool
    {
        $have = self::LEVELS[self::connLevel($connCode, $userId, $role)] ?? 0;
        $want = self::LEVELS[$need] ?? 99;
        return $have >= $want;
    }
}
