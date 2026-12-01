# Demo API

示例接口：验证 API 框架与 ADM 分层是否跑通

## Demo/ping

- 路径：`/api/v1/Demo/ping`（兼容 `?s=App.Demo.ping`）
- 鉴权：HMAC-SHA256（X-App-Key / X-Timestamp / X-Nonce / X-Signature）
- 返回：`{ret, data, msg}`

（无参数）


## Demo/echo

- 路径：`/api/v1/Demo/echo`（兼容 `?s=App.Demo.echo`）
- 鉴权：HMAC-SHA256（X-App-Key / X-Timestamp / X-Nonce / X-Signature）
- 返回：`{ret, data, msg}`

| 参数 | 类型 | 必填 | 默认 | 说明 |
|---|---|---|---|---|
| text | string | 是 | - | 回显文本 |
| times | int | 否 | 1 | 重复次数 |

