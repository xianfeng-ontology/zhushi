<?php
/**
 * 铸实 · 调度实例状态机（B1）
 * 依据：docs/调度器与实例状态机-开发文档-20261122.md §3.3
 * 判据：shell/verify_fdl_gap.php J9（非法迁移必须被拒）
 */
namespace App\Scheduler;

class InstanceState
{
    public const PENDING  = 'pending';
    public const RUNNING  = 'running';
    public const SUCCESS  = 'success';
    public const FAILED   = 'failed';
    public const RETRYING = 'retrying';
    public const KILLED   = 'killed';

    /** @var array<string,string[]> */
    private const TRANSITIONS = [
        self::PENDING  => [self::RUNNING, self::KILLED],
        self::RUNNING  => [self::SUCCESS, self::FAILED, self::RETRYING, self::KILLED],
        self::RETRYING => [self::RUNNING, self::KILLED],
        self::FAILED   => [self::RETRYING, self::KILLED],
        self::SUCCESS  => [],   // 终态
        self::KILLED   => [],   // 终态
    ];

    public static function states(): array
    {
        return array_keys(self::TRANSITIONS);
    }

    public static function isTerminal(string $state): bool
    {
        return in_array($state, [self::SUCCESS, self::KILLED], true);
    }

    /** 非法迁移返回 false；未知状态也拒绝 */
    public static function canTransit(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    /** 强制校验，非法即抛（供仓储层调用） */
    public static function assertTransit(string $from, string $to): void
    {
        if (!self::canTransit($from, $to)) {
            throw new \InvalidArgumentException("非法状态迁移: $from → $to");
        }
    }
}
