<?php
/**
 * 铸实 · 文件连接器（FDL 式"Excel/CSV/文本数据源"）
 * 依据：docs/FDL式数据开发配置设计方案-20261119.md §4.1 + 拍板结论#1（只做 CSV 纯解析）
 *
 * 本期：仅 CSV（PHP 内置 fgetcsv，零依赖）；Excel 需 PhpSpreadsheet/composer，不做。
 * 安全：文件路径须在允许根目录内（防目录穿越）；encoding 用 iconv 转 UTF-8。
 *       支持 inline_content（测试用，直接传 CSV 文本）。
 */

namespace App\Connectors;

class FileConnector implements ConnectorInterface
{
    use ConnectorTrait;

    protected array $describeRules = [
        'path' => ['type' => 'string', 'desc' => 'CSV 文件路径（须在 allow_root 内）'],
        'allow_root' => ['type' => 'string', 'default' => 'D:/wnmp/data/etl', 'desc' => '允许读取的根目录'],
        'encoding' => ['type' => 'enum', 'options' => ['UTF-8', 'GBK'], 'default' => 'UTF-8', 'desc' => '源文件编码'],
        'delimiter' => ['type' => 'string', 'default' => ',', 'desc' => '分隔符'],
        'has_header' => ['type' => 'bool', 'default' => true, 'desc' => '首行是否为表头'],
        'inline_content' => ['type' => 'string', 'desc' => '直接传 CSV 文本（测试用，跳过文件读取）'],
    ];

    public function name(): string { return 'file_csv'; }

    private function resolvePath(string $path, string $root): string
    {
        $real = realpath($path);
        $rootReal = realpath($root);
        if ($real === false || !is_file($real)) { throw new \RuntimeException('CSV 文件不存在: ' . $path); }
        if ($rootReal === false || !str_starts_with($real, $rootReal)) {
            throw new \RuntimeException('文件路径越界（须在 allow_root 内）: ' . $path);
        }
        return $real;
    }

    public function fetch(array $config, array $state): array
    {
        $encoding = strtoupper((string) ($config['encoding'] ?? 'UTF-8'));
        $delim = (string) ($config['delimiter'] ?? ',');
        if ($delim === '') { $delim = ','; }
        $hasHeader = (bool) ($config['has_header'] ?? true);

        if (isset($config['inline_content']) && $config['inline_content'] !== '') {
            $lines = preg_split('/\r?\n/', (string) $config['inline_content']);
            $fh = fopen('php://temp', 'r+');
            foreach ($lines as $ln) { fwrite($fh, $ln . "\n"); }
            rewind($fh);
        } else {
            $path = (string) ($config['path'] ?? '');
            if ($path === '') { throw new \RuntimeException('FileConnector 缺少 path'); }
            $root = (string) ($config['allow_root'] ?? 'D:/wnmp/data/etl');
            $fh = fopen($this->resolvePath($path, $root), 'r');
            if ($fh === false) { throw new \RuntimeException('CSV 打开失败: ' . $path); }
        }

        $rows = [];
        $headers = [];
        $lineNo = 0;
        while (($line = fgetcsv($fh, 0, $delim, '"', '\\')) !== false) {
            $lineNo++;
            if ($encoding === 'GBK') {
                $line = array_map(fn($v) => is_string($v) ? (iconv('GBK', 'UTF-8//IGNORE', $v) ?: $v) : $v, $line);
            }
            if ($lineNo === 1 && $hasHeader) { $headers = array_map('trim', $line); continue; }
            if (count($line) === 1 && trim((string) $line[0]) === '') { continue; }
            if ($headers) {
                $row = [];
                foreach ($headers as $i => $h) { $row[$h] = $line[$i] ?? ''; }
            } else {
                $row = $line;
            }
            $rows[] = $row;
        }
        fclose($fh);

        return [
            'rows' => $rows,
            'next_state' => ['line' => $lineNo],
            'meta' => ['connector' => $this->name(), 'count' => count($rows), 'headers' => $headers],
        ];
    }
}
