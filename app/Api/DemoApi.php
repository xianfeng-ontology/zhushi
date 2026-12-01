<?php
/**
 * 铸实 · 示例 API（ADM 分层样板，验证用）
 * 路由：/api/v1/Demo/ping、/api/v1/Demo/echo
 */

namespace App\Api;

use App\Core\Api\ApiResponse;

class DemoApi extends BaseApi
{
    public function getIntro(): string { return '示例接口：验证 API 框架与 ADM 分层是否跑通'; }

    public function getRules(): array
    {
        return [
            'ping' => [],
            'echo' => [
                'text' => ['name' => 'text', 'type' => 'string', 'required' => true, 'min' => 1, 'max' => 200, 'desc' => '回显文本'],
                'times' => ['name' => 'times', 'type' => 'int', 'default' => 1, 'min' => 1, 'max' => 10, 'desc' => '重复次数'],
            ],
        ];
    }

    public function ping(array $input): void
    {
        $this->rules('ping', $input);
        ApiResponse::success(['pong' => true, 'ts' => time(), 'service' => 'zhushi']);
    }

    public function echoText(array $input): void
    {
        $p = $this->rules('echo', $input);
        $domain = new \App\Domain\DemoDomain();
        ApiResponse::success($domain->repeat($p['text'], (int) $p['times']));
    }
}
