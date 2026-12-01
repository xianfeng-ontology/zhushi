<?php
/**
 * 铸实 · 比对更新 / 数据比对算子（FDL doc-456/121）
 * 按主键双向 diff，生成 insert/update/delete 三类变更；幂等可复现。
 */
namespace App\Etl;

use Database;

final class DiffSyncService
{
    private \PDO $pdo;
    public function __construct(?\PDO $pdo = null) { $this->pdo = $pdo ?? Database::pdo(); }

    /** 主键必须存在且非空；返回 [insert, update, delete]，每个元素含 pk 与 row */
    public function compute(array $src, array $tgt, array $pk): array
    {
        if (!$pk) { throw new \InvalidArgumentException('比对更新必须指定主键'); }
        $key = function (array $row) use ($pk): string {
            $parts = [];
            foreach ($pk as $k) {
                if (!array_key_exists($k, $row) || $row[$k] === '' || $row[$k] === null) {
                    throw new \InvalidArgumentException("主键字段 $k 缺失或为空");
                }
                $parts[] = (string) $row[$k];
            }
            return implode('|', $parts);
        };
        $sm = $tm = [];
        foreach ($src as $r) { if (is_array($r)) { $sm[$key($r)] = $r; } }
        foreach ($tgt as $r) { if (is_array($r)) { $tm[$key($r)] = $r; } }
        $insert = $update = $delete = [];
        foreach ($sm as $k => $row) {
            if (!isset($tm[$k])) { $insert[] = ['pk' => $k, 'row' => $row]; continue; }
            if (self::norm($row) !== self::norm($tm[$k])) { $update[] = ['pk' => $k, 'row' => $row]; }
        }
        foreach ($tm as $k => $row) {
            if (!isset($sm[$k])) { $delete[] = ['pk' => $k, 'row' => $row]; }
        }
        return ['insert' => $insert, 'update' => $update, 'delete' => $delete];
    }

    /** 规范化：忽略键序与类型差异（字符串可比） */
    private static function norm(array $row): string
    {
        $out = [];
        foreach ($row as $k => $v) { $out[(string) $k] = is_scalar($v) || $v === null ? (string) $v : json_encode($v); }
        ksort($out);
        return json_encode($out, JSON_UNESCAPED_UNICODE);
    }

    /** 应用变更到目标表（白名单 + 参数化）；dry 不写 */
    public function apply(string $table, array $diff, array $pk, bool $dry = false): array
    {
        if (!preg_match('/^public\.[A-Za-z_][A-Za-z0-9_]{0,79}$/', $table)) {
            throw new \InvalidArgumentException('目标表非法（须 public.<identifier>）');
        }
        if (!$pk) { throw new \InvalidArgumentException('主键不能为空'); }
        foreach ($pk as $k) { if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,79}$/', (string) $k)) { throw new \InvalidArgumentException('主键字段非法'); } }
        $stat = ['insert' => count($diff['insert'] ?? []), 'update' => count($diff['update'] ?? []), 'delete' => count($diff['delete'] ?? [])];
        if ($dry) { return $stat; }
        $this->pdo->beginTransaction();
        try {
            foreach ($diff['insert'] ?? [] as $item) { $this->insertRow($table, $item['row']); }
            foreach ($diff['update'] ?? [] as $item) { $this->updateRow($table, $item['row'], $pk); }
            foreach ($diff['delete'] ?? [] as $item) { $this->deleteRow($table, $item['row'], $pk); }
            $this->pdo->commit();
            return $stat;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    private function insertRow(string $table, array $row): void
    {
        $cols = array_keys($row);
        $this->assertCols($cols);
        $sql = 'INSERT INTO ' . $table . '(' . implode(',', $cols) . ') VALUES(' . implode(',', array_fill(0, count($cols), '?')) . ')';
        $this->pdo->prepare($sql)->execute(array_values($row));
    }

    private function updateRow(string $table, array $row, array $pk): void
    {
        $sets = array_values(array_diff(array_keys($row), $pk));
        if (!$sets) { return; }
        $this->assertCols([...$sets, ...$pk]);
        $vals = [];
        foreach ($sets as $c) { $vals[] = $row[$c]; }
        foreach ($pk as $c) { $vals[] = $row[$c]; }
        $sql = 'UPDATE ' . $table . ' SET ' . implode(',', array_map(fn($c) => "$c=?", $sets))
             . ' WHERE ' . implode(' AND ', array_map(fn($c) => "$c=?", $pk));
        $this->pdo->prepare($sql)->execute($vals);
    }

    private function deleteRow(string $table, array $row, array $pk): void
    {
        $vals = [];
        foreach ($pk as $c) { $vals[] = $row[$c]; }
        $sql = 'DELETE FROM ' . $table . ' WHERE ' . implode(' AND ', array_map(fn($c) => "$c=?", $pk));
        $this->pdo->prepare($sql)->execute($vals);
    }

    private function assertCols(array $cols): void
    {
        foreach ($cols as $c) {
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,79}$/', (string) $c)) { throw new \InvalidArgumentException('字段名非法'); }
        }
    }

    /** compute + apply + 留痕 */
    public function run(string $taskCode, string $sourceTable, string $targetTable, array $src, array $tgt, array $pk, bool $dry = false): array
    {
        $diff = $this->compute($src, $tgt, $pk);
        $stat = $this->apply($targetTable, $diff, $pk, $dry);
        if (!$dry) {
            $this->pdo->prepare('INSERT INTO diff_run(task_code,source_table,target_table,pk,inserted,updated,deleted) VALUES(?,?,?,?,?,?,?)')
                ->execute([$taskCode, $sourceTable, $targetTable, implode(',', $pk), $stat['insert'], $stat['update'], $stat['delete']]);
        }
        return ['ok' => true, 'dry' => $dry, 'stat' => $stat];
    }
}
