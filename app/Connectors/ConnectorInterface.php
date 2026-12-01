<?php
/**
 * 铸实 · 数据源连接器统一接口（FDL 式数据源抽象）
 * 依据：docs/RESTful-API数据服务设计方案-20261119.md
 *       docs/FDL式数据开发配置设计方案-20261119.md §4.1（2026-11-20 扩 describe/test）
 */

namespace App\Connectors;

interface ConnectorInterface
{
    /**
     * 拉取数据
     * @param array $config 数据源配置（URL/字段/增量策略等，不含明文密钥）
     * @param array $state  增量状态（checkpoint）
     * @return array {rows: array, next_state: array, meta: array}
     */
    public function fetch(array $config, array $state): array;

    /** 连接器标识 */
    public function name(): string;

    /** 支持的配置项规则（供界面生成表单 / 文档生成） */
    public function describe(): array;

    /** 连通性测试：返回 {ok:bool, latency_ms:int, sample:array, error:string} */
    public function test(array $config): array;
}
