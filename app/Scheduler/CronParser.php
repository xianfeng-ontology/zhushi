<?php
/**
 * 铸实 · 最小 cron 解析器（5 段：分 时 日 月 周）
 * 依据：docs/调度器与实例状态机-开发文档-20261122.md §5
 * 支持 通配符、步长(n)、区间(a-b)、枚举(a,b)；不引入第三方库。
 */
namespace App\Scheduler;

class CronParser
{
    /** 解析失败抛异常；返回 match(DateTimeImmutable): bool */
    public static function parse(string $expr): callable
    {
        $parts = preg_split('/\s+/', trim($expr));
        if (count($parts) !== 5) { throw new \InvalidArgumentException('cron 需 5 段（分 时 日 月 周）: ' . $expr); }
        [$min, $hour, $day, $mon, $dow] = $parts;
        $sets = [
            self::field($min, 0, 59, '分'),
            self::field($hour, 0, 23, '时'),
            self::field($day, 1, 31, '日'),
            self::field($mon, 1, 12, '月'),
            self::field($dow, 0, 7, '周'),
        ];
        return static function (\DateTimeInterface $dt) use ($sets): bool {
            $w = (int) $dt->format('w');           // 0=周日
            $vals = [(int) $dt->format('i'), (int) $dt->format('G'),
                     (int) $dt->format('j'), (int) $dt->format('n'), $w];
            foreach ($vals as $i => $v) {
                if ($i === 4 && $v === 0 && in_array(7, $sets[4], true)) { $v = 7; }
                if (!in_array($v, $sets[$i], true)) { return false; }
            }
            return true;
        };
    }

    /** 展开一段为允许值集合 */
    private static function field(string $part, int $lo, int $hi, string $label): array
    {
        $out = [];
        foreach (explode(',', $part) as $item) {
            if ($item === '*') { $step = 1; $a = $lo; $b = $hi; }
            elseif (preg_match('/^\*\/(\d+)$/', $item, $m)) {
                $step = max(1, (int) $m[1]); $a = $lo; $b = $hi;
            } elseif (preg_match('/^(\d+)-(\d+)$/', $item, $m)) {
                $step = 1; $a = (int) $m[1]; $b = (int) $m[2];
            } elseif (preg_match('/^\d+$/', $item)) {
                $a = $b = (int) $item; $step = 1;
            } else {
                throw new \InvalidArgumentException("cron $label 段非法: $item");
            }
            if ($a < $lo || $b > $hi || $a > $b) { throw new \InvalidArgumentException("cron $label 段越界: $item"); }
            for ($v = $a; $v <= $b; $v += $step) { $out[$v] = $v; }
        }
        return array_values($out);
    }

    /** 校验表达式是否合法（不产生匹配器） */
    public static function isValid(string $expr): bool
    {
        try { self::parse($expr); return true; } catch (\Throwable $e) { return false; }
    }
}
