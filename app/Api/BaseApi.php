<?php
/**
 * 铸实 · API 基类（借鉴 PhalApi \PhalApi\Api）
 * 每个具体 Api 类：getRules() 按 action 声明规则 + 实现同名 action 方法。
 */

namespace App\Api;

use App\Core\Api\ApiContract;
use App\Core\Api\ApiResponse;

abstract class BaseApi
{
    /** 子类覆盖：返回按 action 分组的规则 ['action'=>[param=>rule]] */
    public function getRules(): array { return []; }

    /** 接口整体描述（供文档） */
    public function getIntro(): string { return ''; }

    /** 取某个 action 的参数规则 */
    public function rulesOf(string $action): array
    {
        $all = $this->getRules();
        return $all[$action] ?? [];
    }

    /** 校验当前 action 参数：失败输出 ret=400 并终止 */
    protected function rules(string $action, array $input): array
    {
        [$ok, $params, $errors] = ApiContract::validate($this->rulesOf($action), $input);
        if (!$ok) {
            ApiResponse::fail(ApiResponse::BAD_REQUEST, '参数校验失败：' . implode('；', $errors), ['errors' => $errors]);
        }
        return $params;
    }

    /** 供文档生成：所有 action 的规则描述 */
    public function describeRules(): array
    {
        $out = [];
        foreach ($this->getRules() as $action => $rules) {
            $out[$action] = ApiContract::describe($rules);
        }
        return $out;
    }
}
