<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin();
requirePermission('guests');
$db  = getDB();
$wid = currentWeddingId();

// 讀取「跟誰有關」／「關係類別」分類樹（whos 表），即時產生 Excel 範本，欄位內建連動下拉選單
$rows = $db->query("SELECT id, types, main_id FROM whos ORDER BY main_id, id")->fetchAll();
$tops = [];
$childrenByParent = [];
foreach ($rows as $r) {
    $parent = (int)($r['main_id'] ?? 0);
    if ($parent === 0) {
        $tops[] = $r;
    } else {
        $childrenByParent[$parent][] = $r;
    }
}

if (!count($tops)) {
    http_response_code(400);
    echo '尚未建立任何「跟誰有關」分類，請先完成分類設定後再下載範本。';
    exit;
}

function xlEsc(string $s): string {
    return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}
// Excel 具名範圍（definedName）不能用 -、空白、()、/ 等符號，統一換成底線；
// 對應的 INDIRECT 公式（寫在 Excel 儲存格裡）要用一模一樣的替換規則才能配對到同一個名字
function xlSanitizeName(string $s): string {
    $s = str_replace(['-', ' ', '(', ')', '/'], '_', $s);
    return 'cat_' . $s;
}
function colLetter(int $n): string {
    $s = '';
    while ($n > 0) {
        $rem = ($n - 1) % 26;
        $s = chr(65 + $rem) . $s;
        $n = intdiv($n - 1, 26);
    }
    return $s;
}
function cellXml(string $ref, $text, ?int $style = null): string {
    $sAttr = $style !== null ? ' s="' . $style . '"' : '';
    if ($text === null || $text === '') {
        return '<c r="' . $ref . '"' . $sAttr . ' t="inlineStr"></c>';
    }
    return '<c r="' . $ref . '"' . $sAttr . ' t="inlineStr"><is><t>' . xlEsc((string)$text) . '</t></is></c>';
}

// ---- 建立隱藏的 Lists 工作表資料 + 每個「跟誰有關」分類各自的具名範圍 ----
$headersRow = [1 => '跟誰有關'];
$dataByCol  = [1 => array_map(fn($t) => $t['types'], $tops)];
$definedNames = [];
$colIdx = 2;
foreach ($tops as $t) {
    $kids = $childrenByParent[(int)$t['id']] ?? [];
    $headersRow[$colIdx] = $t['types'];
    $dataByCol[$colIdx] = array_map(fn($k) => $k['types'], $kids);
    $rngEnd = 1 + max(count($kids), 1); // 沒有子分類也保留一個空白範圍，避免 INDIRECT 找不到名字而報錯
    $letter = colLetter($colIdx);
    $definedNames[] = [xlSanitizeName($t['types']), "Lists!\${$letter}\$2:\${$letter}\${$rngEnd}"];
    $colIdx++;
}
$maxCol = $colIdx - 1;
$maxRow = 1;
foreach ($dataByCol as $arr) $maxRow = max($maxRow, 1 + count($arr));

$rowsXml = [];
for ($r = 1; $r <= $maxRow; $r++) {
    $cells = '';
    for ($c = 1; $c <= $maxCol; $c++) {
        $letter = colLetter($c);
        if ($r === 1) {
            $val = $headersRow[$c] ?? '';
        } else {
            $arr = $dataByCol[$c] ?? [];
            $idx = $r - 2;
            $val = $arr[$idx] ?? '';
        }
        $cells .= cellXml("{$letter}{$r}", $val);
    }
    $rowsXml[] = "<row r=\"{$r}\">{$cells}</row>";
}
$sheet2 = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
  '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetPr><outlinePr summaryBelow="1" summaryRight="1"/></sheetPr><dimension ref="A1:' . colLetter($maxCol) . $maxRow . '"/><sheetViews><sheetView workbookViewId="0"/></sheetViews><sheetFormatPr baseColWidth="8" defaultRowHeight="15"/><sheetData>' . implode('', $rowsXml) . '</sheetData></worksheet>';

// ---- 主要填寫工作表 ----
$firstTop  = $tops[0]['types'];
$firstKids = $childrenByParent[(int)$tops[0]['id']] ?? [];
$firstKid  = $firstKids[0]['types'] ?? '';

$mainHeaders = ['姓名', '電話', '人數', '跟誰有關', '關係類別', '備註', '喜餅盒數']; // G22：喜餅盒數留白＝依關係預設盒數
$exampleRows = [
    ['王大明', '0912345678', 2, $firstTop, $firstKid, '', ''],
];

$hdrCells = '';
foreach ($mainHeaders as $i => $h) {
    $hdrCells .= cellXml(colLetter($i + 1) . '1', $h, 1);
}
$sheet1Rows = ['<row r="1">' . $hdrCells . '</row>'];
$ri = 2;
foreach ($exampleRows as $erow) {
    $cells = '';
    foreach (array_values($erow) as $ci0 => $val) {
        $ci     = $ci0 + 1;
        $letter = colLetter($ci);
        $style  = $ci === 2 ? 2 : null; // 電話欄位用文字格式，避免 Excel 自動轉成科學記號
        $cells .= cellXml("{$letter}{$ri}", $val, $style);
    }
    $sheet1Rows[] = "<row r=\"{$ri}\">{$cells}</row>";
    $ri++;
}

$topRangeEnd = 1 + count($tops);
$dvFormulaD  = "=Lists!\$A\$2:\$A\${$topRangeEnd}";
// 跟 D 欄選的值做一樣的符號替換，INDIRECT 才能對到 Lists 工作表裡對應分類的具名範圍
$dvFormulaE  = '=INDIRECT(&quot;cat_&quot;&amp;SUBSTITUTE(SUBSTITUTE(SUBSTITUTE(SUBSTITUTE($D2,&quot;-&quot;,&quot;_&quot;),&quot; &quot;,&quot;_&quot;),&quot;(&quot;,&quot;_&quot;),&quot;)&quot;,&quot;_&quot;))';

$sheet1 = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
  '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetPr><outlinePr summaryBelow="1" summaryRight="1"/></sheetPr><dimension ref="A1:G301"/><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><sheetFormatPr baseColWidth="8" defaultRowHeight="15"/><cols><col min="1" max="1" width="14" customWidth="1"/><col min="2" max="2" width="16" customWidth="1"/><col min="3" max="3" width="8" customWidth="1"/><col min="4" max="4" width="18" customWidth="1"/><col min="5" max="5" width="14" customWidth="1"/><col min="6" max="6" width="24" customWidth="1"/><col min="7" max="7" width="10" customWidth="1"/></cols><sheetData>' . implode('', $sheet1Rows) . '</sheetData><dataValidations count="3"><dataValidation type="list" allowBlank="1" showInputMessage="0" showErrorMessage="0" showDropDown="0" sqref="D2:D301"><formula1>' . $dvFormulaD . '</formula1></dataValidation><dataValidation type="list" allowBlank="1" showInputMessage="0" showErrorMessage="0" showDropDown="0" sqref="E2:E301"><formula1>' . $dvFormulaE . '</formula1></dataValidation><dataValidation type="whole" operator="greaterThanOrEqual" allowBlank="1" showInputMessage="1" showErrorMessage="1" errorTitle="喜餅盒數" error="請填 0 以上的整數，或留白依關係預設盒數" promptTitle="喜餅盒數" prompt="留白＝依關係預設盒數；0＝不發放" sqref="G2:G301"><formula1>0</formula1></dataValidation></dataValidations></worksheet>';

$definedNamesXml = '';
foreach ($definedNames as [$name, $rng]) {
    $definedNamesXml .= '<definedName name="' . xlEsc($name) . '">' . xlEsc($rng) . '</definedName>';
}

$workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
  '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="賓客名單" sheetId="1" r:id="rId1"/><sheet name="Lists" sheetId="2" state="hidden" r:id="rId2"/></sheets><definedNames>' . $definedNamesXml . '</definedNames><calcPr calcId="0" fullCalcOnLoad="1"/></workbook>';

$contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
  '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>';

$rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
  '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>';

$workbookRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
  '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/><Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';

$styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
  '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><numFmts count="1"><numFmt numFmtId="164" formatCode="@"/></numFmts><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/><color rgb="FFFFFFFF"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF9C7F52"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/><xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';

$tmpFile = tempnam(sys_get_temp_dir(), 'xlsx');
$zip = new ZipArchive();
$zip->open($tmpFile, ZipArchive::OVERWRITE);
$zip->addFromString('[Content_Types].xml', $contentTypes);
$zip->addFromString('_rels/.rels', $rels);
$zip->addFromString('xl/workbook.xml', $workbook);
$zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRels);
$zip->addFromString('xl/styles.xml', $styles);
$zip->addFromString('xl/worksheets/sheet1.xml', $sheet1);
$zip->addFromString('xl/worksheets/sheet2.xml', $sheet2);
$zip->close();

header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="guests_template.xlsx"');
header('Content-Length: ' . filesize($tmpFile));
readfile($tmpFile);
unlink($tmpFile);
exit;
