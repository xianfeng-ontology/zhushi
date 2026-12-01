<?php
/**
 * 铸实 · RESTful 数据源类型键（复用通用 REST 实现，仅规范类型名）
 * 依据：docs/数据源类型注册与连接测试-开发文档-20261122.md §3
 */
namespace App\Connectors;

class RestfulConnector extends RestApiConnector
{
    public function name(): string { return 'restful'; }
}
