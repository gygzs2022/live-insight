<?php

declare(strict_types=1);

/**
 * Excel（.xlsx）导入链路自测：
 *   1) XlsxReader：能否从最小 OOXML 里读出工作表名/行/内联字符串/数字；
 *   2) DouyinReportParser：能否把「抖音整场数据报表」的多工作表汇总成场次级载荷；
 *   3) 边界：缺直播间 ID 时报错、非 xlsx 文件不被误判、空表不抛未捕获异常。
 *
 * 运行：php tests/xlsx_test.php
 * 说明：测试数据全部在临时目录生成，跑完删除，不碰业务库（不写任何表）。
 */

require __DIR__ . '/../app/bootstrap.php';

use App\Services\Collector\XlsxReader;
use App\Services\Import\DouyinReportParser;

$pass = 0;
$fail = 0;
$failures = [];

function check(string $label, bool $ok, string $extra = ''): void
{
    global $pass, $fail, $failures;
    if ($ok) {
        $pass++;
        echo "  [PASS] $label\n";

        return;
    }
    $fail++;
    $failures[] = $label . ($extra !== '' ? " —— $extra" : '');
    echo "  [FAIL] $label" . ($extra !== '' ? " —— $extra" : '') . "\n";
}

function col(int $index): string
{
    $out = '';
    $n = $index + 1;
    while ($n > 0) {
        $mod = ($n - 1) % 26;
        $out = chr(65 + $mod) . $out;
        $n = (int) (($n - $mod - 1) / 26);
    }

    return $out;
}

/** 生成一张工作表 XML：$rows = [[单元格文本, ...], ...] */
function sheetXml(array $rows): string
{
    $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
    foreach ($rows as $r => $cells) {
        $xml .= '<row r="' . ($r + 1) . '">';
        foreach ($cells as $c => $value) {
            $ref = col($c) . ($r + 1);
            if ($value === null || $value === '') {
                continue;
            }
            $isNum = preg_match('/^-?\d+(\.\d+)?$/', (string) $value) === 1;
            if ($isNum) {
                $xml .= '<c r="' . $ref . '"><v>' . $value . '</v></c>';
                continue;
            }
            $xml .= '<c r="' . $ref . '" t="inlineStr"><is><t>'
                . htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</t></is></c>';
        }
        $xml .= '</row>';
    }

    return $xml . '</sheetData></worksheet>';
}

/** @param array<string,array<int,array<int,string>>> $sheets 工作表名 => 行 */
function makeXlsx(string $path, array $sheets): void
{
    if (is_file($path)) {
        @unlink($path);
    }
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('无法创建测试 xlsx：' . $path);
    }
    $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>';
    foreach (array_keys($sheets) as $i => $name) {
        $ct .= '<Override PartName="/xl/worksheets/sheet' . ($i + 1)
            . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
    }
    $ct .= '</Types>';

    $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>';

    $wb = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
        . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
    $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
    $i = 0;
    foreach (array_keys($sheets) as $name) {
        $i++;
        $wb .= '<sheet name="' . htmlspecialchars($name, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '" sheetId="' . $i
            . '" r:id="rId' . $i . '"/>';
        $rels .= '<Relationship Id="rId' . $i . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" '
            . 'Target="worksheets/sheet' . $i . '.xml"/>';
    }
    $wb .= '</sheets></workbook>';
    $rels .= '</Relationships>';

    $zip->addFromString('[Content_Types].xml', $ct);
    $zip->addFromString('_rels/.rels', $rootRels);
    $zip->addFromString('xl/workbook.xml', $wb);
    $zip->addFromString('xl/_rels/workbook.xml.rels', $rels);
    $i = 0;
    foreach ($sheets as $rows) {
        $i++;
        $zip->addFromString('xl/worksheets/sheet' . $i . '.xml', sheetXml($rows));
    }
    $zip->close();
}

$dir = sys_get_temp_dir() . '/live_xlsx_test_' . bin2hex(random_bytes(4));
if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
    fwrite(STDERR, "无法创建临时目录\n");
    exit(1);
}

echo "== 1. XlsxReader 基础读取 ==\n";
$basicPath = $dir . '/basic.xlsx';
makeXlsx($basicPath, [
    '第一张' => [['名称', '数量'], ['苹果', 3], ['香蕉', 12.5]],
    '明细表' => [['分钟', '在线人数'], [0, 100], [1, 120], [2, 90]],
]);

check('识别为 xlsx', XlsxReader::looksLikeXlsx($basicPath));
$reader = new XlsxReader($basicPath);
check('读到 2 张工作表', count($reader->names()) === 2, (string) count($reader->names()));
check('工作表顺序正确', $reader->names() === ['第一张', '明细表'], implode('/', $reader->names()));
$rows = $reader->rows('第一张');
check('行数 = 3', count($rows) === 3, (string) count($rows));
check('表头文本正确', ($rows[0][0] ?? '') === '名称' && ($rows[0][1] ?? '') === '数量');
check('整数单元格不带小数点', ($rows[1][1] ?? '') === '3', (string) ($rows[1][1] ?? ''));
check('浮点单元格保留小数', ($rows[2][1] ?? '') === '12.5', (string) ($rows[2][1] ?? ''));
check('findName 命中「明细」', $reader->findName('明细') === '明细表');
check('widestSheet 取行数最多的表', $reader->widestSheet() === '明细表', (string) $reader->widestSheet());
$tsv = $reader->toTsv('明细表');
check('toTsv 用制表符分隔', str_contains($tsv, "分钟\t在线人数"), $tsv);
check('toTsv 保留 3 行数据', count(explode("\n", $tsv)) === 4, (string) count(explode("\n", $tsv)));
$reader->close();

echo "\n== 2. 抖音「整场数据报表」解析 ==\n";
$reportPath = $dir . '/douyin-report.xlsx';
makeXlsx($reportPath, [
    '基本信息' => [
        ['达人昵称', '直播时间', '直播时长', '直播间用户支付金额', '抖音号or火山号'],
        ['测试贡米', '2026-11-15 20:00:00-2026-11-15 21:30:00', '1小时29分30秒', '-', '5263327'],
    ],
    '整体看板' => [
        ['直播间观看人数', '平均在线人数', '最高在线人数', '商品点击人数', '人均观看时长', '新增粉丝数'],
        ['1200', '430', '980', '60', '2分30秒', '12'],
    ],
    '流量分析-流量转化' => [
        ['直播间曝光人数', '4100'],
        ['直播间进入人数', '1000'],
        ['商品点击人数', '60'],
        ['成交人数', '37'],
    ],
    '流量分析-渠道分析' => [
        ['渠道名称', '人均观看时长', '观看次数', '观看人数', '用户支付金额', '成交订单数'],
        ['整体', '2分钟30秒', '1500', '1200', '¥12,345.60', '37'],
        ['推荐feed', '0秒', '800', '0', '¥0', '0'],
    ],
]);

check('识别为抖音报表', DouyinReportParser::supports($reportPath));
$parsed = DouyinReportParser::parse($reportPath, ['room_id' => '7100000000000000001']);
$session = $parsed['payload']['session'];
check('解析到开播时间', $session['started_at'] === '2026-11-15 20:00:00', (string) $session['started_at']);
check('解析到结束时间', $session['ended_at'] === '2026-11-15 21:30:00', (string) $session['ended_at']);
check('时长换算成秒（1 小时 29 分 30 秒 = 5370）', (int) $session['duration_sec'] === 5370, (string) $session['duration_sec']);
check('观看人数 → viewers_total', (int) $session['viewers_total'] === 1200, (string) $session['viewers_total']);
check('进入人数 → uv', (int) $session['uv'] === 1000, (string) $session['uv']);
check('平均在线', (int) $session['avg_online'] === 430, (string) $session['avg_online']);
check('峰值在线', (int) $session['peak_online'] === 980, (string) $session['peak_online']);
check('商品点击人数', (int) $session['click_count'] === 60, (string) $session['click_count']);
check('人均停留 2 分 30 秒 = 150 秒', (int) $session['avg_stay_sec'] === 150, (string) $session['avg_stay_sec']);
check('新增粉丝', (int) $session['new_followers'] === 12, (string) $session['new_followers']);
check('成交额去掉 ¥ 与千分位', abs((float) $session['gmv'] - 12345.6) < 0.001, (string) $session['gmv']);
check('成交订单数', (int) $session['order_count'] === 37, (string) $session['order_count']);
check('平台默认抖音', ($parsed['payload']['room']['platform'] ?? '') === 'douyin');
check('锚点昵称进 anchor_name', ($parsed['payload']['room']['anchor_name'] ?? '') === '测试贡米');
check('没有分钟行（该报表无明细）', $parsed['payload']['metrics'] === []);
check('给出「无分钟明细」提示', str_contains(implode('', $parsed['warnings']), '没有分钟级明细'));
check('房间名缺省时用达人昵称', str_contains((string) $parsed['payload']['room']['room_name'], '测试贡米'));

echo "\n== 3. 边界情况 ==\n";
$threw = false;
try {
    DouyinReportParser::parse($reportPath, []);
} catch (RuntimeException $e) {
    $threw = str_contains($e->getMessage(), '直播间 ID');
}
check('缺直播间 ID 时给出可读错误', $threw);

$csvPath = $dir . '/not-xlsx.csv';
file_put_contents($csvPath, "分钟,在线人数\n0,10\n");
check('CSV 文件不会被误判为 xlsx', !XlsxReader::looksLikeXlsx($csvPath));
check('CSV 文件不会被误判为抖音报表', !DouyinReportParser::supports($csvPath));

$emptyThrew = false;
try {
    $empty = $dir . '/empty.xlsx';
    makeXlsx($empty, ['空表' => []]);
    $r2 = new XlsxReader($empty);
    $r2->rows('空表');
    $r2->close();
    $emptyThrew = true;
} catch (Throwable) {
    $emptyThrew = false;
}
check('空工作表不抛异常（返回空）', $emptyThrew);

// 清理
foreach (glob($dir . '/*') ?: [] as $file) {
    @unlink($file);
}
@rmdir($dir);

echo "\n" . str_repeat('=', 60) . "\n";
echo '通过 ' . $pass . ' 项，失败 ' . $fail . " 项\n";
if ($fail > 0) {
    foreach ($failures as $f) {
        echo '  × ' . $f . "\n";
    }
    exit(1);
}
echo "全部通过 ✔\n";
exit(0);
