# Config API

铸实接口注册表的配置化管理（list/get/save/publish/disable）

## Config/list

- 路径：`/api/v1/Config/list`（兼容 `?s=App.Config.list`）
- 鉴权：HMAC-SHA256（X-App-Key / X-Timestamp / X-Nonce / X-Signature）
- 返回：`{ret, data, msg}`

（无参数）


## Config/get

- 路径：`/api/v1/Config/get`（兼容 `?s=App.Config.get`）
- 鉴权：HMAC-SHA256（X-App-Key / X-Timestamp / X-Nonce / X-Signature）
- 返回：`{ret, data, msg}`

| 参数 | 类型 | 必填 | 默认 | 说明 |
|---|---|---|---|---|
| code | string | 是 | - | 接口标识 |

## Config/save

- 路径：`/api/v1/Config/save`（兼容 `?s=App.Config.save`）
- 鉴权：HMAC-SHA256（X-App-Key / X-Timestamp / X-Nonce / X-Signature）
- 返回：`{ret, data, msg}`

| 参数 | 类型 | 必填 | 默认 | 说明 |
|---|---|---|---|---|
| code | string | 是 | - | 接口标识 |
| path | string | 是 | - | 路由路径 |
| method | string | 否 | GET | HTTP 方法 |
| service_class | string | 是 | - | Api 类 |
| action | string | 是 | - | 方法名 |
| auth_required | int | 否 | 1 | 是否鉴权 |
| status | string | 否 | draft | draft/active/disabled |
| version | string | 否 | 1.0.0 | 语义版本 |

## Config/publish

- 路径：`/api/v1/Config/publish`（兼容 `?s=App.Config.publish`）
- 鉴权：HMAC-SHA256（X-App-Key / X-Timestamp / X-Nonce / X-Signature）
- 返回：`{ret, data, msg}`

| 参数 | 类型 | 必填 | 默认 | 说明 |
|---|---|---|---|---|
| code | string | 是 | - | 接口标识 |

## Config/disable

- 路径：`/api/v1/Config/disable`（兼容 `?s=App.Config.disable`）
- 鉴权：HMAC-SHA256（X-App-Key / X-Timestamp / X-Nonce / X-Signature）
- 返回：`{ret, data, msg}`

| 参数 | 类型 | 必填 | 默认 | 说明 |
|---|---|---|---|---|
| code | string | 是 | - | 接口标识 |

