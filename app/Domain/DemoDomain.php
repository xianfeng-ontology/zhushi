<?php
/**
 * 铸实 · 示例领域层（ADM 的 D 层，纯业务逻辑，不碰 HTTP/DB 细节）
 */

namespace App\Domain;

class DemoDomain
{
    public function repeat(string $text, int $times): array
    {
        return ['text' => $text, 'times' => $times, 'result' => array_fill(0, $times, $text)];
    }
}
