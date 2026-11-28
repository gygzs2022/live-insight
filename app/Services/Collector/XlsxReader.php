<?php

declare(strict_types=1);

namespace App\Services\Collector;

use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

/**
 * 极简 XLSX（OOXML）读取器：只依赖 zip + SimpleXML，不引入第三方库。
 *
 * 支持：多工作表、共享字符串（sharedStrings）、内联字符串（inlineStr）、
 * 布尔/错误单元格、按单元格样式识别「百分比」与「日期」并还原成可读文本。
 *
 * 不支持：公式求值（读缓存值）、合并单元格展开、图表/图片、.xls（BIFF 二进制）。
 * 安全：只读本地文件，不上网、不执行宏；调用方负责把文件限制在 storage 目录内。
 */
final class XlsxReader
{
    private ZipArchive $zip;

    /** @var string[] */
    private array $shared = [];

    /** @var array<string,string> 工作表名 => zip 内路径 */
    private array $sheets = [];

    /** @var array<int,string> 样式序号 => pct|date|text */
    private array $styleKind = [];

    public function __construct(string $path)
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('服务器缺少 zip 扩展，无法读取 Excel 文件');
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new RuntimeException('无法打开该文件：不是有效的 .xlsx（或文件已损坏）');
        }
        $this->zip = $zip;

        try {
            $this->loadSharedStrings();
            $this->loadStyleKinds();
            $this->loadSheets();
        } catch (\Throwable $e) {
            $this->close();
            throw $e;
        }

        if ($this->sheets === []) {
            $this->close();
            throw new RuntimeException('该 .xlsx 里没有找到任何工作表');
        }
    }

    public function close(): void
    {
        if (isset($this->zip)) {
            $this->zip->close();
        }
    }

    /** 是否是 xlsx（zip 魔数 + xl/workbook.xml） */
    public static function looksLikeXlsx(string $path): bool
    {
        if (!is_file($path)) {
            return false;
        }
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return false;
        }
        $magic = (string) fread($fh, 2);
        fclose($fh);
        if ($magic !== 'PK') {
            return false;
        }
        if (!class_exists(ZipArchive::class)) {
            return false;
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            return false;
        }
        $ok = $zip->locateName('xl/workbook.xml') !== false;
        $zip->close();

        return $ok;
    }

    /** @return string[] 工作表名（保持工作簿顺序） */
    public function names(): array
    {
        return array_keys($this->sheets);
    }

    public function has(string $name): bool
    {
        return isset($this->sheets[$name]);
    }

    /** 取第一个名字包含关键字的工作表名（大小写/空格不敏感） */
    public function findName(string ...$keywords): ?string
    {
        foreach ($keywords as $kw) {
            $needle = self::norm($kw);
            foreach (array_keys($this->sheets) as $name) {
                if (self::norm($name) === $needle) {
                    return $name;
                }
            }
        }
        foreach ($keywords as $kw) {
            $needle = self::norm($kw);
            foreach (array_keys($this->sheets) as $name) {
                if (str_contains(self::norm($name), $needle)) {
                    return $name;
                }
            }
        }

        return null;
    }

    /**
     * 读取整张工作表。
     *
     * @return array<int,array<int,string>> 行（0 基）=> 该行各列文本（按单元格引用补齐空列）
     */
    public function rows(string $name, int $maxRows = 5000): array
    {
        $entry = $this->sheets[$name] ?? null;
        if ($entry === null) {
            throw new RuntimeException('工作簿里没有名为「' . $name . '」的工作表');
        }
        $xml = $this->zip->getFromName($entry);
        if ($xml === false) {
            throw new RuntimeException('读取工作表「' . $name . '」失败');
        }
        $sx = self::xml($xml);
        if ($sx === null || !isset($sx->sheetData)) {
            return [];
        }

        $out = [];
        foreach ($sx->sheetData->row as $row) {
            if (count($out) >= $maxRows) {
                break;
            }
            $cells = [];
            $width = 0;
            foreach ($row->c as $c) {
                $ref = (string) $c['r'];
                $idx = self::colIndex($ref);
                $value = $this->cellValue($c);
                $cells[$idx] = $value;
                $width = max($width, $idx + 1);
            }
            $line = [];
            for ($i = 0; $i < $width; $i++) {
                $line[] = $cells[$i] ?? '';
            }
            // 去掉整行空白（Excel 常有空行）
            if ($line === [] || implode('', $line) === '') {
                continue;
            }
            $out[] = $line;
        }

        return $out;
    }

    /** 把一张工作表转成 TSV 文本（交给 CsvCollector 复用列名映射） */
    public function toTsv(string $name, int $maxRows = 5000): string
    {
        $rows = $this->rows($name, $maxRows);
        $lines = [];
        foreach ($rows as $cells) {
            $cells = array_map(
                static fn (string $v): string => str_replace(["\t", "\r", "\n"], ' ', trim($v)),
                $cells
            );
            // 去掉行尾空列，避免生成一堆分隔符
            while ($cells !== [] && end($cells) === '') {
                array_pop($cells);
            }
            if ($cells === []) {
                continue;
            }
            $lines[] = implode("\t", $cells);
        }

        return implode("\n", $lines);
    }

    /** 行数最多的那张工作表（一般就是明细表） */
    public function widestSheet(): ?string
    {
        $best = null;
        $bestRows = -1;
        foreach (array_keys($this->sheets) as $name) {
            try {
                $rows = $this->rows($name, 200);
            } catch (\Throwable) {
                continue;
            }
            if (count($rows) > $bestRows) {
                $bestRows = count($rows);
                $best = $name;
            }
        }

        return $best;
    }

    // ------------------------------------------------------------------ 内部

    private function cellValue(SimpleXMLElement $c): string
    {
        $type = (string) ($c['t'] ?? '');
        $styleIdx = (string) ($c['s'] ?? '');

        if ($type === 'inlineStr') {
            return trim(self::richText($c->is));
        }
        if ($type === 's') {
            $idx = (int) ($c->v ?? -1);

            return trim($this->shared[$idx] ?? '');
        }
        if ($type === 'b') {
            return ((string) ($c->v ?? '')) === '1' ? 'TRUE' : 'FALSE';
        }
        if ($type === 'e') {
            return '';
        }
        if ($type === 'str') {
            return trim((string) ($c->v ?? ''));
        }

        $raw = (string) ($c->v ?? '');
        if ($raw === '') {
            return '';
        }
        $num = (float) $raw;
        $kind = $styleIdx === '' ? '' : ($this->styleKind[(int) $styleIdx] ?? '');

        if ($kind === 'pct') {
            $pct = round($num * 100, 4);

            return rtrim(rtrim(number_format($pct, 2, '.', ''), '0'), '.') . '%';
        }
        if ($kind === 'date') {
            return self::excelDate($num);
        }

        // 普通数值：整数去掉小数尾巴，浮点保留原样（避免 4380.0 这种）
        if (preg_match('/^-?\d+$/', $raw) === 1) {
            return $raw;
        }
        if (preg_match('/^-?\d+\.0+$/', $raw) === 1) {
            return (string) (int) $num;
        }

        return $raw;
    }

    private function loadSharedStrings(): void
    {
        $xml = $this->zip->getFromName('xl/sharedStrings.xml');
        if ($xml === false) {
            return;
        }
        $sx = self::xml($xml);
        if ($sx === null) {
            return;
        }
        foreach ($sx->si as $si) {
            $this->shared[] = self::richText($si);
        }
    }

    private function loadStyleKinds(): void
    {
        $xml = $this->zip->getFromName('xl/styles.xml');
        if ($xml === false) {
            return;
        }
        $sx = self::xml($xml);
        if ($sx === null) {
            return;
        }

        // 自定义格式：numFmtId => formatCode
        $custom = [];
        if (isset($sx->numFmts->numFmt)) {
            foreach ($sx->numFmts->numFmt as $fmt) {
                $custom[(int) $fmt['numFmtId']] = (string) $fmt['formatCode'];
            }
        }

        $idx = 0;
        if (isset($sx->cellXfs->xf)) {
            foreach ($sx->cellXfs->xf as $xf) {
                $fmtId = (int) ($xf['numFmtId'] ?? 0);
                $code = $custom[$fmtId] ?? '';
                $this->styleKind[$idx] = self::classifyFormat($fmtId, $code);
                $idx++;
            }
        }
    }

    private function loadSheets(): void
    {
        $wbXml = $this->zip->getFromName('xl/workbook.xml');
        $relXml = $this->zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($wbXml === false || $relXml === false) {
            throw new RuntimeException('该文件不是标准的 .xlsx（缺少 workbook 结构）');
        }
        $wb = self::xml($wbXml);
        $rels = self::xml($relXml);
        if ($wb === null || $rels === null) {
            throw new RuntimeException('该文件的 workboot 结构无法解析');
        }

        $map = [];
        foreach ($rels->Relationship as $rel) {
            $map[(string) $rel['Id']] = (string) $rel['Target'];
        }
        $ns = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        foreach ($wb->sheets->sheet ?? [] as $sheet) {
            $name = (string) $sheet['name'];
            $rid = (string) $sheet->attributes($ns)->id;
            $target = $map[$rid] ?? '';
            if ($target === '') {
                continue;
            }
            $target = ltrim($target, '/');
            if (!str_starts_with($target, 'xl/')) {
                $target = 'xl/' . $target;
            }
            if ($this->zip->locateName($target) === false) {
                continue;
            }
            $this->sheets[$name] = $target;
        }
    }

    private static function classifyFormat(int $fmtId, string $code): string
    {
        // 内置：9=0%、10=0.00% 与日期族
        if ($fmtId === 9 || $fmtId === 10) {
            return 'pct';
        }
        if (($fmtId >= 14 && $fmtId <= 22) || ($fmtId >= 45 && $fmtId <= 47)) {
            return 'date';
        }
        if ($code === '') {
            return '';
        }
        $clean = (string) preg_replace('/\[[^\]]*\]|"[^"]*"/', '', $code);
        if (str_contains($clean, '%')) {
            return 'pct';
        }
        if (preg_match('/[ymdhs]/i', $clean) === 1 && preg_match('/\d/', $clean) === 0) {
            return 'date';
        }
        if (preg_match('/(yyyy|mm?\/dd|dd\/mm|m\/d|h:mm)/i', $clean) === 1) {
            return 'date';
        }

        return '';
    }

    private static function excelDate(float $num): string
    {
        // Excel 序列号：1899-12-30 起算（已补偿 1900 闰年 bug）
        $days = (int) floor($num);
        $seconds = (int) round(($num - $days) * 86400);
        $ts = gmmktime(0, 0, 0, 1, 1, 1970) + ($days - 25569) * 86400 + $seconds;

        return $seconds > 0 ? gmdate('Y-m-d H:i:s', $ts) : gmdate('Y-m-d', $ts);
    }

    private static function richText(?SimpleXMLElement $node): string
    {
        if ($node === null) {
            return '';
        }
        if (isset($node->t)) {
            return (string) $node->t;
        }
        $out = '';
        if (isset($node->r)) {
            foreach ($node->r as $run) {
                $out .= (string) $run->t;
            }
        }

        return $out;
    }

    /** A1/C12 → 0 基列号 */
    private static function colIndex(string $ref): int
    {
        $letters = (string) preg_replace('/[^A-Za-z]/', '', $ref);
        $n = 0;
        foreach (str_split(strtoupper($letters)) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }

        return max(0, $n - 1);
    }

    private static function norm(string $value): string
    {
        return (string) preg_replace('/\s+/u', '', mb_strtolower($value));
    }

    private static function xml(string $xml): ?SimpleXMLElement
    {
        $prev = libxml_use_internal_errors(true);
        $sx = simplexml_load_string($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        return $sx === false ? null : $sx;
    }
}
