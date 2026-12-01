<?php
/**
 * 铸实 · 服务器数据集连接器（GF05 正式数据源类型）
 * 对齐 FDL「数据集输入 > 服务器数据集」：只读，不支持写入。
 *
 * 本地真实支持：CSV / TXT（复用 FileConnector）、XML（SimpleXML，LIBXML_NONET）、
 * 内置数据集（任务内嵌 rows）。Excel 需 PhpSpreadsheet（未安装）；树/存储过程/
 * 程序/关联数据集属 FineReport 设计器定义，本地无对应实体 → 明确 fail loud。
 *
 * 安全：文件路径须在 allow_root 内；XML 禁外部实体且限 2MB。
 */
namespace App\Connectors;

class DatasetConnector implements ConnectorInterface
{
    use ConnectorTrait;

    public function name(): string { return 'dataset'; }

    public function describe(): array
    {
        return ['name' => $this->name(), 'params' => DataSourceTypes::rules('dataset')];
    }

    public function fetch(array $config, array $state): array
    {
        $type = (string) ($config['datasetType'] ?? '');
        $limit = (int) ($config['_test_limit'] ?? ($config['limit'] ?? 10000));
        if ($limit <= 0) { $limit = 10000; }
        $rows = [];

        if ($type === 'CSV' || $type === 'TXT') {
            $delim = (string) ($config['delimiter'] ?? ($type === 'TXT' ? "\t" : ','));
            if ($delim === '\\t') { $delim = "\t"; }
            if ($delim === '') { $delim = ($type === 'TXT' ? "\t" : ','); }
            $fc = [
                'path' => (string) ($config['path'] ?? ''),
                'allow_root' => (string) ($config['allowRoot'] ?? 'D:/wnmp/data/etl'),
                'encoding' => strtoupper((string) ($config['encoding'] ?? 'UTF-8')),
                'delimiter' => $delim,
                'has_header' => !empty($config['hasHeader']),
            ];
            if ((string) ($config['inlineContent'] ?? '') !== '') {
                $fc['inline_content'] = (string) $config['inlineContent'];
            }
            $res = (new FileConnector())->fetch($fc, []);
            $rows = is_array($res['rows'] ?? null) ? $res['rows'] : [];
        } elseif ($type === 'XML') {
            $xml = (string) ($config['xmlContent'] ?? '');
            if ($xml === '') {
                $path = (string) ($config['path'] ?? '');
                if ($path === '') { throw new \RuntimeException('数据集连接器：XML 文件与内嵌内容均为空'); }
                $root = (string) ($config['allowRoot'] ?? 'D:/wnmp/data/etl');
                $real = realpath($path); $rootReal = realpath($root);
                if ($real === false || !is_file($real) || $rootReal === false || !str_starts_with($real, $rootReal)) {
                    throw new \RuntimeException('数据集连接器：XML 文件不存在或越界（须在 allowRoot 内）: ' . $path);
                }
                $xml = @file_get_contents($real);
                if ($xml === false) { throw new \RuntimeException('数据集连接器：XML 文件读取失败: ' . $path); }
            }
            if (strlen($xml) > 2097152) { throw new \RuntimeException('数据集连接器：XML 超过 2MB 上限'); }
            $doc = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);
            if ($doc === false) { throw new \RuntimeException('数据集连接器：XML 解析失败'); }
            $segs = array_values(array_filter(
                explode('.', trim((string) ($config['rowXPath'] ?? '*'), '/.')), 'strlen'));
            $nodes = [$doc];
            foreach ($segs as $seg) {
                $next = [];
                foreach ($nodes as $node) {
                    foreach ($node->children() as $child) {
                        if ($seg === '*' || $child->getName() === $seg) { $next[] = $child; }
                    }
                }
                $nodes = $next;
            }
            foreach ($nodes as $node) {
                $r = [];
                foreach ($node->children() as $child) { $r[$child->getName()] = trim((string) $child); }
                if (!$r) {
                    foreach ($node->attributes() as $k => $v) { $r[(string) $k] = (string) $v; }
                    if ($r) { $r['_value'] = trim((string) $node); }
                }
                if ($r) { $rows[] = $r; }
            }
        } elseif ($type === '内置数据集') {
            $src = $config['datasetRows'] ?? [];
            if (is_string($src)) { $src = json_decode($src, true) ?: []; }
            if (!is_array($src)) { throw new \RuntimeException('数据集连接器：datasetRows 须为数组'); }
            foreach ($src as $row) {
                if (!is_array($row)) { continue; }
                $r = [];
                foreach ($row as $k => $v) { $r[(string) $k] = $v; }
                $rows[] = $r;
            }
        } else {
            throw new \RuntimeException('数据集连接器：类型「' . $type . '」本地未实现（Excel 需 PhpSpreadsheet；'
                . '树/存储过程/程序/关联数据集属 FineReport 设计器定义，本地无对应实体，不返回伪造数据）');
        }
        $rows = array_slice($rows, 0, $limit);
        return [
            'rows' => $rows,
            'next_state' => [],
            'meta' => ['connector' => $this->name(), 'datasetType' => $type, 'count' => count($rows)],
        ];
    }
}
