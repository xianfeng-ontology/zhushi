<?php
/**
 * 铸实 · MCP Tool inputSchema 生成器（D4 / FDL doc-1199）
 * 以 PhalApi getRules() 为参数真源，生成 JSON Schema；类文件白名单加载。
 */
namespace App\Api;

final class InputSchemaGenerator
{
    /** @return array JSON Schema object */
    public static function forService(string $serviceClass, string $action): array
    {
        $raw = str_starts_with($serviceClass, 'App\\Api\\')
            ? substr($serviceClass, strlen('App\\Api\\')) : basename($serviceClass, '.php');
        // 兼容三种写法：ConfigApi / App\Api\ConfigApi / app/Api/ConfigApi.php
        $short = preg_replace('/Api$/', '', $raw) ?: $raw;
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $short)) { return self::empty(); }
        $file = dirname(__DIR__) . '/Api/' . $short . 'Api.php';
        if (!is_file($file)) { return self::empty(); }
        require_once $file;
        $cls = '\\App\\Api\\' . $short . 'Api';
        if (!class_exists($cls)) { return self::empty(); }
        $obj = new $cls();
        if (!method_exists($obj, 'getRules')) { return self::empty(); }
        $rules = $obj->getRules();
        $fields = is_array($rules[$action] ?? null) ? $rules[$action] : [];
        if (!$fields) { return self::empty(); }
        $props = []; $required = [];
        foreach ($fields as $name => $rule) {
            if (!is_array($rule)) { continue; }
            $type = self::jsonType((string) ($rule['type'] ?? 'string'));
            $p = ['type' => $type];
            if (isset($rule['desc']) && (string) $rule['desc'] !== '') { $p['description'] = (string) $rule['desc']; }
            if (array_key_exists('default', $rule)) { $p['default'] = $rule['default']; }
            if (isset($rule['min']) && is_numeric($rule['min'])) { $p['minimum'] = $rule['min']; }
            if (isset($rule['max']) && is_numeric($rule['max'])) { $p['maximum'] = $rule['max']; }
            $props[(string) $name] = $p;
            if (!empty($rule['required'])) { $required[] = (string) $name; }
        }
        $schema = ['type' => 'object', 'properties' => $props];
        if ($required) { $schema['required'] = $required; }
        return $schema;
    }

    private static function jsonType(string $t): string
    {
        return match (strtolower($t)) {
            'int', 'integer', 'number', 'float' => strtolower($t) === 'float' ? 'number' : 'integer',
            'bool', 'boolean' => 'boolean',
            'array', 'list' => 'array',
            'object', 'map' => 'object',
            default => 'string',
        };
    }

    private static function empty(): array
    {
        return ['type' => 'object', 'properties' => new \stdClass()];
    }
}
