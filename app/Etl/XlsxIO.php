<?php
/**
 * 铸实 · 轻量 XLSX 读写（零依赖，基于 ZipArchive + SimpleXML）
 * 用途：FDL 数据转换「文件输入/文件输出」的 xlsx 真解析与真生成。
 * 边界：仅 OOXML (.xlsx)；老式 .xls / 加密工作簿明确拒绝，不返回伪造数据。
 * 安全：LIBXML_NONET，禁止外部实体；写入路径由调用方限制在 allowRoot 内。
 */

namespace App\Etl;

class XlsxIO
{
    private const NS_REL_DOC = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const NS_REL_PKG = 'http://schemas.openxmlformats.org/package/2006/relationships';

    /** 读取 xlsx：返回 [sheetName => [assoc rows]] */
    public static function read(string $path, array $opts = []): array
    {
        if (!str_ends_with(strtolower($path), '.xlsx')) {
            throw new \RuntimeException('XLSX 读取仅支持 .xlsx；.xls / 加密文件本地不支持');
        }
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new \RuntimeException('XLSX 打开失败（文件损坏或加密）: ' . basename($path));
        }
        try {
            $shared = self::readSharedStrings($zip);
            $sheets = self::readSheetMap($zip);
            $out = [];
            foreach ($sheets as $sheetName => $target) {
                $xml = $zip->getFromName($target);
                if ($xml === false) { continue; }
                $out[$sheetName] = self::parseSheet($xml, $shared, $opts);
            }
            return $out;
        } finally {
            $zip->close();
        }
    }

    private static function readSharedStrings(\ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/sharedStrings.xml');
        if ($xml === false) { return []; }
        $doc = @simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);
        if ($doc === false) { return []; }
        $out = [];
        foreach ($doc->si as $si) {
            $text = '';
            foreach ($si->children() as $child) {
                if ($child->getName() === 't') { $text .= (string) $child; }
                elseif ($child->getName() === 'r') {
                    foreach ($child->children() as $rchild) {
                        if ($rchild->getName() === 't') { $text .= (string) $rchild; }
                    }
                }
            }
            $out[] = $text;
        }
        return $out;
    }

    private static function readSheetMap(\ZipArchive $zip): array
    {
        $wb = $zip->getFromName('xl/workbook.xml');
        $relsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($wb === false || $relsXml === false) { throw new \RuntimeException('XLSX 结构缺少 workbook.xml / rels'); }
        $wbDoc = @simplexml_load_string($wb, 'SimpleXMLElement', LIBXML_NONET);
        $relDoc = @simplexml_load_string($relsXml, 'SimpleXMLElement', LIBXML_NONET);
        if ($wbDoc === false || $relDoc === false) { throw new \RuntimeException('XLSX workbook 解析失败'); }
        $rels = [];
        foreach ($relDoc->children(self::NS_REL_PKG) as $rel) {
            $attrs = $rel->attributes() ?: [];
            $id = (string) ($attrs['Id'] ?? ''); $target = (string) ($attrs['Target'] ?? '');
            if ($id === '' || $target === '') { continue; }
            if (str_starts_with($target, '/')) { $target = ltrim($target, '/'); }
            elseif (!str_starts_with($target, 'xl/')) { $target = 'xl/' . $target; }
            $rels[$id] = $target;
        }
        $out = [];
        if (!isset($wbDoc->sheets)) { return $out; }
        foreach ($wbDoc->sheets->children() as $sh) {
            $name = (string) $sh['name'];
            $rid = (string) $sh->attributes(self::NS_REL_DOC)['id'];
            if ($name !== '' && isset($rels[$rid])) { $out[$name] = $rels[$rid]; }
        }
        return $out;
    }

    private static function parseSheet(string $xml, array $shared, array $opts): array
    {
        $doc = @simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);
        if ($doc === false) { throw new \RuntimeException('XLSX worksheet 解析失败'); }
        $startRow = max(1, (int) ($opts['startRow'] ?? 1));
        $endRow = max(0, (int) ($opts['endRow'] ?? 0));
        $startCol = max(1, (int) ($opts['startCol'] ?? 1));
        $endCol = max(0, (int) ($opts['endCol'] ?? 0));
        $hasHeader = array_key_exists('hasHeader', $opts) ? (bool) $opts['hasHeader'] : true;

        $rawRows = [];
        if (isset($doc->sheetData)) {
            foreach ($doc->sheetData->row as $row) {
                $r = (int) $row['r'];
                if ($r < $startRow || ($endRow > 0 && $r > $endRow)) { continue; }
                $cells = [];
                foreach ($row->c as $c) {
                    $col = self::colIndex((string) $c['r']);
                    if ($col < $startCol || ($endCol > 0 && $col > $endCol)) { continue; }
                    $type = (string) $c['t'];
                    $value = '';
                    if ($type === 's') {
                        $idx = (int) ($c->v ?? 0);
                        $value = $shared[$idx] ?? '';
                    } elseif ($type === 'inlineStr') {
                        $value = (string) ($c->is->t ?? '');
                    } elseif ($type === 'b') {
                        $value = ((string) ($c->v ?? '') === '1') ? 'true' : 'false';
                    } else {
                        $value = (string) ($c->v ?? '');
                    }
                    $cells[$col] = $value;
                }
                $rawRows[$r] = $cells;
            }
        }
        ksort($rawRows);
        if (!$rawRows) { return []; }
        $maxCol = 0;
        foreach ($rawRows as $cells) { if ($cells) { $maxCol = max($maxCol, max(array_keys($cells))); } }
        if ($maxCol === 0) { return []; }

        $headers = [];
        $rows = [];
        $first = true;
        foreach ($rawRows as $cells) {
            if ($first && $hasHeader) {
                for ($c = $startCol; $c <= $maxCol; $c++) {
                    $name = trim((string) ($cells[$c] ?? ''));
                    if ($name === '') { $name = 'column' . ($c - 1); }
                    $headers[$c] = self::uniqueName($name, $headers);
                }
                $first = false;
                continue;
            }
            $first = false;
            $row = [];
            for ($c = $startCol; $c <= $maxCol; $c++) {
                $key = $hasHeader ? ($headers[$c] ?? ('column' . ($c - 1))) : ('column' . ($c - 1));
                $row[$key] = $cells[$c] ?? '';
            }
            $rows[] = $row;
        }
        return $rows;
    }

    private static function colIndex(string $ref): int
    {
        $letters = strtoupper(preg_replace('/[^A-Z]/i', '', $ref) ?: '');
        if ($letters === '') { return 0; }
        $n = 0;
        for ($i = 0; $i < strlen($letters); $i++) { $n = $n * 26 + (ord($letters[$i]) - 64); }
        return $n;
    }

    private static function uniqueName(string $name, array $used): string
    {
        if (!in_array($name, $used, true)) { return $name; }
        $i = 1;
        while (in_array($name . $i, $used, true)) { $i++; }
        return $name . $i;
    }

    private static function esc(string $v): string
    {
        return htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function cellXml(int $col, int $row, mixed $value): string
    {
        $ref = self::colLetter($col) . $row;
        if (is_int($value) || is_float($value)) {
            return '<c r="' . $ref . '"><v>' . $value . '</v></c>';
        }
        $s = (string) ($value ?? '');
        return '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . self::esc($s) . '</t></is></c>';
    }

    private static function colLetter(int $n): string
    {
        $s = '';
        while ($n > 0) {
            $n--; $s = chr(65 + ($n % 26)) . $s; $n = intdiv($n, 26);
        }
        return $s === '' ? 'A' : $s;
    }

    /** 写入多 Sheet xlsx。$sheets: [['name'=>..,'headers'=>[..],'rows'=>[assoc..]], ...] */
    public static function writeMulti(string $path, array $sheets): int
    {
        if (!$sheets) { throw new \RuntimeException('XLSX 写入：无 Sheet 数据'); }
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('XLSX 写入：无法创建目录 ' . $dir);
        }
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('XLSX 写入：无法创建文件 ' . basename($path));
        }
        $count = 0;
        try {
            $ct = ['<?xml version="1.0" encoding="UTF-8" standalone="yes"?>',
                '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">',
                '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>',
                '<Default Extension="xml" ContentType="application/xml"/>',
                '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'];
            $wb = ['<?xml version="1.0" encoding="UTF-8" standalone="yes"?>',
                '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="' . self::NS_REL_DOC . '"><sheets>'];
            $rels = ['<?xml version="1.0" encoding="UTF-8" standalone="yes"?>',
                '<Relationships xmlns="' . self::NS_REL_PKG . '">'];
            foreach ($sheets as $i => $sheet) {
                $n = $i + 1;
                $name = self::esc(substr((string) ($sheet['name'] ?? ('Sheet' . $n)), 0, 31));
                $ct[] = '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
                $wb[] = '<sheet name="' . $name . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
                $rels[] = '<Relationship Id="rId' . $n . '" Type="' . self::NS_REL_DOC . '/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
                $headers = array_values($sheet['headers'] ?? []);
                $rowsXml = ['<?xml version="1.0" encoding="UTF-8" standalone="yes"?>',
                    '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'];
                $r = 1;
                if ($headers) {
                    $cells = [];
                    foreach ($headers as $c => $h) { $cells[] = self::cellXml($c + 1, $r, $h); }
                    $rowsXml[] = '<row r="' . $r . '">' . implode('', $cells) . '</row>';
                    $r++;
                }
                foreach (($sheet['rows'] ?? []) as $row) {
                    $cells = [];
                    $c = 1;
                    foreach ($row as $value) {
                        if (is_array($value) || is_object($value)) { $value = json_encode($value, JSON_UNESCAPED_UNICODE); }
                        $cells[] = self::cellXml($c, $r, $value);
                        $c++;
                    }
                    $rowsXml[] = '<row r="' . $r . '">' . implode('', $cells) . '</row>';
                    $r++; $count++;
                }
                $rowsXml[] = '</sheetData></worksheet>';
                $zip->addFromString('xl/worksheets/sheet' . $n . '.xml', implode('', $rowsXml));
            }
            $ct[] = '</Types>'; $wb[] = '</sheets></workbook>'; $rels[] = '</Relationships>';
            $zip->addFromString('[Content_Types].xml', implode('', $ct));
            $zip->addFromString('xl/workbook.xml', implode('', $wb));
            $zip->addFromString('xl/_rels/workbook.xml.rels', implode('', $rels));
            $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="' . self::NS_REL_PKG . '"><Relationship Id="rId1" Type="'
                . self::NS_REL_DOC . '/officeDocument" Target="xl/workbook.xml"/></Relationships>');
            $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                . '<fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts>'
                . '<fills count="1"><fill><patternFill patternType="none"/></fill></fills>'
                . '<borders count="1"><border/></borders>'
                . '<cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="1"><xf/></cellXfs></styleSheet>');
            return $count;
        } finally {
            $zip->close();
        }
    }
}
