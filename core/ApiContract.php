<?php
/**
 * 铸实 · API 参数契约（借鉴 PhalApi getRules 规则声明）
 * 依据：docs/RESTful-API数据服务设计方案-20261119.md
 *
 * 用法：
 *   $rules = ['days'=>['name'=>'days','type'=>'int','default'=>10,'required'=>false,'min'=>1,'max'=>365,'desc'=>'增量天数']];
 *   [$ok, $params, $errors] = ApiContract::validate($rules, $_GET);
 */

namespace App\Core\Api;

class ApiContract
{
    /** 校验参数，返回 [bool, array 规范化后的参数, array 错误列表] */
    public static function validate(array $rules, array $input): array
    {
        $params = [];
        $errors = [];

        foreach ($rules as $key => $rule) {
            $name = $rule['name'] ?? $key;
            $required = (bool) ($rule['required'] ?? false);
            $type = strtolower((string) ($rule['type'] ?? 'string'));
            $default = $rule['default'] ?? null;

            $exists = array_key_exists($name, $input);
            $raw = $exists ? $input[$name] : $default;

            if (!$exists && $required) {
                $errors[] = "缺少必填参数：{$name}";
                continue;
            }
            if ($raw === null || $raw === '') {
                $params[$name] = null;
                if ($required) { $errors[] = "参数不能为空：{$name}"; }
                continue;
            }

            switch ($type) {
                case 'int':
                case 'integer':
                    if (!is_numeric($raw)) { $errors[] = "参数 {$name} 必须为整数"; break; }
                    $val = (int) $raw;
                    if (isset($rule['min']) && $val < (int) $rule['min']) { $errors[] = "参数 {$name} 不能小于 {$rule['min']}"; }
                    if (isset($rule['max']) && $val > (int) $rule['max']) { $errors[] = "参数 {$name} 不能大于 {$rule['max']}"; }
                    $params[$name] = $val;
                    break;
                case 'float':
                case 'number':
                    if (!is_numeric($raw)) { $errors[] = "参数 {$name} 必须为数字"; break; }
                    $params[$name] = (float) $raw;
                    break;
                case 'bool':
                case 'boolean':
                    $params[$name] = filter_var($raw, FILTER_VALIDATE_BOOLEAN);
                    break;
                case 'array':
                    $params[$name] = is_array($raw) ? $raw : explode(',', (string) $raw);
                    break;
                case 'string':
                default:
                    $val = trim((string) $raw);
                    if (isset($rule['min']) && mb_strlen($val) < (int) $rule['min']) { $errors[] = "参数 {$name} 长度不足 {$rule['min']}"; }
                    if (isset($rule['max']) && mb_strlen($val) > (int) $rule['max']) { $errors[] = "参数 {$name} 长度超过 {$rule['max']}"; }
                    if (isset($rule['enum']) && is_array($rule['enum']) && !in_array($val, $rule['enum'], true)) {
                        $errors[] = "参数 {$name} 不在允许范围内";
                    }
                    if (isset($rule['pattern']) && !preg_match($rule['pattern'], $val)) { $errors[] = "参数 {$name} 格式不正确"; }
                    $params[$name] = $val;
                    break;
            }
        }

        return [empty($errors), $params, $errors];
    }

    /** 生成文档的契约描述（供 api_docs 自动出文档） */
    public static function describe(array $rules): array
    {
        $out = [];
        foreach ($rules as $key => $rule) {
            $out[] = [
                'name' => $rule['name'] ?? $key,
                'type' => $rule['type'] ?? 'string',
                'required' => (bool) ($rule['required'] ?? false),
                'default' => $rule['default'] ?? null,
                'desc' => $rule['desc'] ?? '',
            ];
        }
        return $out;
    }
}
