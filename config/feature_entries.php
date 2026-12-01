<?php
/**
 * 铸实 · 能力地图 APP（GF04）能力解析与配置入口映射
 * 2026-11-22　文档先行：docs/能力地图APP-开发文档-20261122.md
 *
 * 纯函数，不依赖工作台全局；能力清单唯一真源 = docs/能力地图-类FDL.md。
 * 本文件只做「解析 + 映射」，不复制能力描述，避免第二真源。
 */

if (!function_exists('feature_map_items')) {
    /**
     * 解析能力地图 Markdown → 结构化清单。
     * @return array{items:array, groups:array, error:string}
     */
    function feature_map_items(string $mdPath = ''): array
    {
        $path = $mdPath !== '' ? $mdPath : dirname(__DIR__) . '/docs/能力地图-类FDL.md';
        if (!is_file($path)) {
            return ['items' => [], 'groups' => [], 'error' => '能力地图文件不存在：' . $path];
        }
        $lines = @file($path, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            return ['items' => [], 'groups' => [], 'error' => '能力地图读取失败：' . $path];
        }
        $clean = static function (string $s): string {
            return trim(str_replace(['**', '`'], '', $s));
        };
        $group = '';
        $groups = [];
        $items = [];
        $seen = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if (preg_match('/^###\s+2\.\d+\s+([^（(\s]+)/u', $line, $g)) {
                $group = $clean($g[1]);
                if ($group !== '' && !in_array($group, $groups, true)) { $groups[] = $group; }
                continue;
            }
            if ($group === '' || !str_starts_with($line, '|')) { continue; }
            if (!preg_match('/^\|\s*(\d+\.\d+)\s*\|([^|]*)\|([^|]*)\|\s*\*{0,2}(L[0-5])\*{0,2}\s*\|(.*)\|\s*$/u', $line, $m)) { continue; }
            $no = $clean($m[1]);
            if (isset($seen[$no])) { continue; }
            $seen[$no] = 1;
            $items[] = [
                'no' => $no,
                'name' => $clean($m[2]),
                'basis' => $clean($m[3]),
                'level' => $clean($m[4]),
                'evidence' => $clean($m[5]),
                'group' => $group,
            ];
        }
        if (!$items) {
            return ['items' => [], 'groups' => $groups, 'error' => '能力地图表格解析结果为 0 项（格式可能已变更）'];
        }
        return ['items' => $items, 'groups' => $groups, 'error' => ''];
    }
}

if (!function_exists('feature_entry')) {
    /**
     * 能力编号 → 工作台配置入口。
     * @return array|null ['app'=>'GF01','url'=>'/fdl-console?tab=dq','label'=>'质量规则']；null=无入口（L0/规划中）
     */
    function feature_entry(string $no): ?array
    {
        static $tabLabel = [
            'sources' => '数据源配置',
            'tasks' => '任务与发布',
            'designer' => '画布与参数',
            'dq' => '质量规则',
            'runs' => '运行与实例',
        ];
        static $explicit = [
            '1.1' => ['GF01', 'sources'], '1.2' => ['GF01', 'sources'], '1.3' => ['GF01', 'sources'],
            '1.4' => ['GF01', 'designer'], '1.5' => ['GF01', 'designer'],
            '1.6' => null, '1.7' => null,
            '2.1' => ['GF01', 'designer'], '2.2' => ['GF01', 'designer'], '2.3' => ['GF01', 'designer'],
            '2.4' => ['GF01', 'tasks'], '2.5' => ['GF01', 'tasks'], '2.6' => ['GF01', 'tasks'],
            '2.7' => ['GF01', 'runs'], '2.8' => ['GF01', 'tasks'], '2.9' => ['GF01', 'tasks'],
            '2.10' => ['GF01', 'designer'], '2.11' => ['GF01', 'runs'], '2.12' => ['GF01', 'tasks'],
            '2.13' => ['GF01', 'designer'], '2.14' => ['GF01', 'runs'], '2.15' => ['GF01', 'tasks'],
            '2.16' => ['GF01', 'designer'], '2.17' => ['GF01', 'sources'],
            '3.1' => ['GF01', 'dq'], '3.2' => ['GF01', 'dq'], '3.3' => ['GF01', 'dq'],
            '3.4' => ['GF01', 'dq'], '3.5' => ['GF01', 'dq'], '3.6' => ['GF01', 'dq'],
            '3.7' => ['GF01', 'designer'], '3.8' => ['GF01', 'designer'],
            '3.9' => ['GF01', 'sources'], '3.10' => ['GF01', 'sources'],
            '4.1' => ['GF02', ''], '4.2' => ['GF02', ''], '4.3' => ['GF02', ''],
            '4.4' => ['GF03', ''], '4.5' => ['GF03', ''], '4.6' => ['GF02', ''],
            '4.7' => ['GF02', ''], '4.8' => ['GF02', ''],
            '5.1' => ['GF01', 'runs'], '5.2' => ['GF01', 'runs'], '5.3' => ['GF01', 'runs'],
            '5.4' => ['GF01', 'runs'], '5.5' => ['GF01', 'runs'], '5.6' => ['GF01', 'runs'],
            '5.7' => ['GF01', 'runs'], '5.8' => ['GF01', 'runs'], '5.9' => ['GF01', 'runs'],
        ];
        if (!array_key_exists($no, $explicit)) { return null; }
        $hit = $explicit[$no];
        if ($hit === null) { return null; }
        [$app, $tab] = $hit;
        if ($app === 'GF02') {
            return ['app' => 'GF02', 'url' => '/api-console', 'label' => '接口服务台'];
        }
        if ($app === 'GF03') {
            return ['app' => 'GF03', 'url' => '/mcp-console', 'label' => 'MCP 应用台'];
        }
        $url = '/fdl-console?tab=' . $tab;
        return ['app' => 'GF01', 'url' => $url, 'label' => ($tabLabel[$tab] ?? '数据开发台')];
    }
}

if (!function_exists('feature_entry_keys')) {
    /** 已登记入口规则的能力编号（含显式无入口项），用于覆盖度判据 */
    function feature_entry_keys(): array
    {
        return [
            '1.1', '1.2', '1.3', '1.4', '1.5', '1.6', '1.7',
            '2.1', '2.2', '2.3', '2.4', '2.5', '2.6', '2.7', '2.8', '2.9',
            '2.10', '2.11', '2.12', '2.13', '2.14', '2.15', '2.16', '2.17',
            '3.1', '3.2', '3.3', '3.4', '3.5', '3.6', '3.7', '3.8', '3.9', '3.10',
            '4.1', '4.2', '4.3', '4.4', '4.5', '4.6', '4.7', '4.8',
            '5.1', '5.2', '5.3', '5.4', '5.5', '5.6', '5.7', '5.8', '5.9',
        ];
    }
}

if (!function_exists('feature_level_rank')) {
    /** 等级排序权重：L0 排最前，便于优先看见缺口 */
    function feature_level_rank(string $level): int
    {
        return (int) str_replace('L', '', $level);
    }
}
