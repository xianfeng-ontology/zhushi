<?php
/**
 * 铸实 · 连接器默认能力（describe/test 通用实现，降低各连接器样板代码）
 * 连接器可覆写本 trait 方法以提供专属参数规则/测试逻辑。
 */

namespace App\Connectors;

trait ConnectorTrait
{
    /** 默认描述：由子类覆写 $describeRules 静态属性或本方法 */
    public function describe(): array
    {
        $rules = property_exists($this, 'describeRules') ? $this->describeRules : [];
        return [
            'name' => method_exists($this, 'name') ? $this->name() : static::class,
            'params' => $rules,
        ];
    }

    /**
     * 默认连通性测试：调用一次 fetch（带 limit 提示）测耗时与样本行数。
     * 不真正写库；连接器可覆写做 ping。
     */
    public function test(array $config): array
    {
        $t0 = microtime(true);
        try {
            $cfg = $config;
            $cfg['_test_limit'] = 1;   // 提示连接器仅取少量样本（连接器可选择忽略）
            $r = $this->fetch($cfg, []);
            $rows = $r['rows'] ?? [];
            return [
                'ok' => true,
                'latency_ms' => (int) ((microtime(true) - $t0) * 1000),
                'sample' => array_slice($rows, 0, 2),
                'row_count' => count($rows),
                'error' => '',
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'latency_ms' => (int) ((microtime(true) - $t0) * 1000),
                'sample' => [],
                'row_count' => 0,
                'error' => $e->getMessage(),
            ];
        }
    }
}
