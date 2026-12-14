<?php
/**
 * Penulis .xlsx minimal (tanpa library). Tidak memerlukan ekstensi zip: berkas ZIP ditulis sendiri (tanpa kompresi).
 *
 * $sheets = [[ 'nama' => 'Absensi', 'lebar' => [6, 12, ...], 'baris' => [[...], ...], 'bekukan' => 1 ]]
 * Sel: string | int | float | ['v' => nilai, 's' => indeks gaya]. Baris pertama = judul kolom (gaya 1).
 * Gaya: 0 biasa, 1 judul, 2 hadir (hijau), 3 terlambat (kuning), 4 alpa (merah), 5 manual (abu), 6 tengah, 7 judul sheet (tebal besar)
 */
const XLSX_GAYA = ['biasa' => 0, 'judul' => 1, 'hadir' => 2, 'terlambat' => 3, 'alpa' => 4, 'manual' => 5, 'tengah' => 6, 'besar' => 7, 'tebal' => 8];

function xlsx_tersedia(): bool
{
    return true;
}

/** Penulis ZIP minimal (metode "store"), pengganti ZipArchive. */
class XlsxZip
{
    private array $files = [];

    public function addFromString(string $nama, string $isi): void
    {
        $this->files[] = [$nama, $isi];
    }

    public function simpan(string $path): void
    {
        $fh = fopen($path, 'wb');
        if (!$fh) {
            throw new RuntimeException('Tidak dapat membuat berkas xlsx.');
        }
        $cd = '';
        $off = 0;
        $n = 0;
        $dosTime = 0;          // 00:00:00
        $dosDate = (2026 - 1980) << 9 | 1 << 5 | 1;
        foreach ($this->files as [$nama, $isi]) {
            $crc = crc32($isi);
            $len = strlen($isi);
            $lh = pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, $dosTime, $dosDate, $crc, $len, $len, strlen($nama), 0) . $nama;
            fwrite($fh, $lh . $isi);
            $cd .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, 0, $dosTime, $dosDate, $crc, $len, $len, strlen($nama), 0, 0, 0, 0, 0, $off) . $nama;
            $off += strlen($lh) + $len;
            $n++;
        }
        fwrite($fh, $cd . pack('VvvvvVVv', 0x06054b50, 0, 0, $n, $n, strlen($cd), $off, 0));
        fclose($fh);
    }
}

function xlsx_esc(string $s): string
{
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s) ?? '';
    return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function xlsx_kolom(int $i): string
{
    $s = '';
    for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
        $s = chr(65 + ($i - 1) % 26) . $s;
    }
    return $s;
}

function xlsx_sheet_xml(array $sh): string
{
    $baris = $sh['baris'];
    $maxK = 0;
    foreach ($baris as $b) {
        $maxK = max($maxK, count($b));
    }
    $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0">';
    $beku = (int)($sh['bekukan'] ?? 1);
    if ($beku > 0) {
        $x .= '<pane ySplit="' . $beku . '" topLeftCell="A' . ($beku + 1) . '" activePane="bottomLeft" state="frozen"/>';
    }
    $x .= '</sheetView></sheetViews><sheetFormatPr defaultRowHeight="15"/>';
    if (!empty($sh['lebar'])) {
        $x .= '<cols>';
        foreach ($sh['lebar'] as $i => $w) {
            $x .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . (float)$w . '" customWidth="1"/>';
        }
        $x .= '</cols>';
    }
    $x .= '<sheetData>';
    foreach ($baris as $ri => $b) {
        $x .= '<row r="' . ($ri + 1) . '">';
        foreach (array_values($b) as $ci => $c) {
            $gaya = null;
            if (is_array($c)) {
                $gaya = $c['s'] ?? null;
                $c = $c['v'] ?? '';
            }
            if ($gaya === null && $ri === ($sh['barisJudul'] ?? 0)) {
                $gaya = 1;
            }
            $ref = xlsx_kolom($ci) . ($ri + 1);
            $st = $gaya ? ' s="' . (int)$gaya . '"' : '';
            if ($c === '' || $c === null) {
                if ($st) {
                    $x .= '<c r="' . $ref . '"' . $st . '/>';
                }
            } elseif (is_int($c) || is_float($c)) {
                $x .= '<c r="' . $ref . '"' . $st . '><v>' . $c . '</v></c>';
            } else {
                $x .= '<c r="' . $ref . '"' . $st . ' t="inlineStr"><is><t xml:space="preserve">' . xlsx_esc((string)$c) . '</t></is></c>';
            }
        }
        $x .= '</row>';
    }
    $x .= '</sheetData>';
    if (!empty($sh['filter']) && count($baris) > 1 && $maxK > 0) {
        $x .= '<autoFilter ref="A' . (($sh['barisJudul'] ?? 0) + 1) . ':' . xlsx_kolom($maxK - 1) . count($baris) . '"/>';
    }
    return $x . '</worksheet>';
}

/** Bangun berkas xlsx, kembalikan path file sementara (hapus setelah dikirim). */
function xlsx_buat(array $sheets): string
{
    $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
    $z = new XlsxZip();
    $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
    $wb = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
    $rel = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
    foreach (array_values($sheets) as $i => $sh) {
        $n = $i + 1;
        $ct  .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        $nama = mb_substr(preg_replace('/[\\\\\/?*\[\]:]/', ' ', $sh['nama']), 0, 31);
        $wb  .= '<sheet name="' . xlsx_esc($nama) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
        $rel .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
        $z->addFromString('xl/worksheets/sheet' . $n . '.xml', xlsx_sheet_xml($sh));
    }
    $rel .= '<Relationship Id="rIdS" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';
    $wb  .= '</sheets></workbook>';
    $ct  .= '</Types>';

    $fill = fn(string $rgb) => '<fill><patternFill patternType="solid"><fgColor rgb="FF' . $rgb . '"/><bgColor indexed="64"/></patternFill></fill>';
    $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<fonts count="4"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="14"/><name val="Calibri"/></font></fonts>'
        . '<fills count="8"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
        . $fill('0F2336') . $fill('D7F0DF') . $fill('FDEFC2') . $fill('F8D3D3') . $fill('E1E6EC') . '</fills>'
        . '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left style="thin"><color rgb="FFD0D7DE"/></left><right style="thin"><color rgb="FFD0D7DE"/></right><top style="thin"><color rgb="FFD0D7DE"/></top><bottom style="thin"><color rgb="FFD0D7DE"/></bottom><diagonal/></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="9">'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
        . '<xf numFmtId="0" fontId="2" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center"/></xf>'
        . '<xf numFmtId="0" fontId="2" fillId="4" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center"/></xf>'
        . '<xf numFmtId="0" fontId="2" fillId="5" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center"/></xf>'
        . '<xf numFmtId="0" fontId="2" fillId="6" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center"/></xf>'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment horizontal="center"/></xf>'
        . '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        . '</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';

    $z->addFromString('[Content_Types].xml', $ct);
    $z->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $z->addFromString('xl/workbook.xml', $wb);
    $z->addFromString('xl/_rels/workbook.xml.rels', $rel);
    $z->addFromString('xl/styles.xml', $styles);
    $z->simpan($tmp);
    return $tmp;
}
