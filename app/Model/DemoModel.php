<?php
/**
 * 铸实 · 示例数据层（ADM 的 M 层，数据持久化占位）
 * 样板阶段不接真实表；后续数据服务 API 在此读写 PG。
 */

namespace App\Model;

class DemoModel
{
    /** 示例：读一条配置（复用现有 Config，不建新表） */
    public function getConfig(string $key, mixed $default = null): mixed
    {
        return \Config::get($key, $default);
    }
}
