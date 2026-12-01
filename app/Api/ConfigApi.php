<?php
/**
 * 铸实 · 接口配置管理 API（PhalApi 式"配置接口"本身）
 * 依据：docs/PhalApi式接口服务设计方案-20261119.md §4.1
 * 路由：/api/v1/Config/{list|get|save|publish|disable}
 * 说明：这是管理接口，需鉴权；配置化发布的业务接口由 api_registry 驱动分发。
 */

namespace App\Api;

use App\Core\Api\ApiResponse;

class ConfigApi extends BaseApi
{
    public function getIntro(): string { return '铸实接口注册表的配置化管理（list/get/save/publish/disable）'; }

    public function getRules(): array
    {
        return [
            'list' => [],
            'get' => [
                'code' => ['name' => 'code', 'type' => 'string', 'required' => true, 'desc' => '接口标识'],
            ],
            'save' => [
                'code' => ['name' => 'code', 'type' => 'string', 'required' => true, 'desc' => '接口标识'],
                'path' => ['name' => 'path', 'type' => 'string', 'required' => true, 'desc' => '路由路径'],
                'method' => ['name' => 'method', 'type' => 'string', 'default' => 'GET', 'desc' => 'HTTP 方法'],
                'service_class' => ['name' => 'service_class', 'type' => 'string', 'required' => true, 'desc' => 'Api 类'],
                'action' => ['name' => 'action', 'type' => 'string', 'required' => true, 'desc' => '方法名'],
                'auth_required' => ['name' => 'auth_required', 'type' => 'int', 'default' => 1, 'desc' => '是否鉴权'],
                'status' => ['name' => 'status', 'type' => 'string', 'default' => 'draft', 'desc' => 'draft/active/disabled'],
                'version' => ['name' => 'version', 'type' => 'string', 'default' => '1.0.0', 'desc' => '语义版本'],
            ],
            'publish' => [
                'code' => ['name' => 'code', 'type' => 'string', 'required' => true, 'desc' => '接口标识'],
            ],
            'disable' => [
                'code' => ['name' => 'code', 'type' => 'string', 'required' => true, 'desc' => '接口标识'],
            ],
        ];
    }

    private function registry(): ApiRegistry { return new ApiRegistry(); }

    public function list(array $in): void
    {
        $this->rules('list', $in);
        ApiResponse::success($this->registry()->list());
    }

    public function get(array $in): void
    {
        $p = $this->rules('get', $in);
        $row = $this->registry()->get($p['code']);
        if (!$row) { ApiResponse::fail(ApiResponse::NOT_FOUND, '接口不存在: ' . $p['code']); }
        ApiResponse::success($row);
    }

    public function save(array $in): void
    {
        $p = $this->rules('save', $in);
        [$ok, $res] = $this->registry()->save($p);
        if (!$ok) { ApiResponse::fail(ApiResponse::BAD_REQUEST, '保存失败：' . $res); }
        ApiResponse::success($res);
    }

    public function publish(array $in): void
    {
        $p = $this->rules('publish', $in);
        if (!$this->registry()->setStatus($p['code'], 'active')) {
            ApiResponse::fail(ApiResponse::NOT_FOUND, '接口不存在: ' . $p['code']);
        }
        ApiResponse::success(['code' => $p['code'], 'status' => 'active'], '已发布');
    }

    public function disable(array $in): void
    {
        $p = $this->rules('disable', $in);
        if (!$this->registry()->setStatus($p['code'], 'disabled')) {
            ApiResponse::fail(ApiResponse::NOT_FOUND, '接口不存在: ' . $p['code']);
        }
        ApiResponse::success(['code' => $p['code'], 'status' => 'disabled'], '已禁用');
    }
}
