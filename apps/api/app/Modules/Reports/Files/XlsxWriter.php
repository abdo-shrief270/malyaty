<?php

namespace App\Modules\Reports\Files;

use App\Modules\Kernel\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * One sheet of a workbook (Office Open XML): a title, what the report is about, and the table with real numbers and days, so they can be added up and
 * sorted. From right to left in Arabic.
 */
final class XlsxWriter
{
    /** The places of the styles in styles(). */
    private const int TEXT = 0;

    private const int TITLE = 1;

    private const int HEAD = 2;

    private const int BOLD = 3;

    private const int MONEY = 4;

    private const int MONEY_BOLD = 5;

    private const int SHARE = 6;

    private const int SHARE_BOLD = 7;

    private const int MONTH = 8;

    private const int DAY = 9;

    private const int SOFT = 10;

    /** Text that looks like a formula. It is none here, and with this mark it stays text when somebody edits the cell. */
    private const int QUOTED = 11;

    private const string COLUMNS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    private const string XML = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n";

    private const string MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const string RELATIONS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const string PACKAGE = 'http://schemas.openxmlformats.org/package/2006';

    public function __construct(private readonly Words $words) {}

    public function write(ReportTable $table, string $currency): string
    {
        // Nobody else on the machine reads it.
        $folder = sys_get_temp_dir().'/report-'.Str::random(24);
        File::makeDirectory($folder, 0700);
        $path = "{$folder}/report.xlsx";
        try {
            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::CREATE) !== true) {
                throw new RuntimeException('Could not make the workbook of a report.');
            }
            foreach ($this->parts($table, $currency) as $name => $content) {
                $zip->addFromString($name, self::XML.$content);
            }
            if (! $zip->close()) {
                throw new RuntimeException('Could not make the workbook of a report.');
            }

            return (string) file_get_contents($path);
        } finally {
            File::deleteDirectory($folder);
        }
    }

    /** @return array<string, string> */
    private function parts(ReportTable $table, string $currency): array
    {
        $content = 'application/vnd.openxmlformats-officedocument.spreadsheetml';
        $part = fn (string $name, string $type): string => "<Override PartName=\"{$name}\" ContentType=\"{$type}\"/>";

        return [
            '[Content_Types].xml' => '<Types xmlns="'.self::PACKAGE.'/content-types">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
                .$part('/xl/workbook.xml', "{$content}.sheet.main+xml").$part('/xl/worksheets/sheet1.xml', "{$content}.worksheet+xml").$part('/xl/styles.xml', "{$content}.styles+xml")
                .$part('/docProps/core.xml', 'application/vnd.openxmlformats-package.core-properties+xml').'</Types>',
            '_rels/.rels' => '<Relationships xmlns="'.self::PACKAGE.'/relationships">'
                .'<Relationship Id="rId1" Type="'.self::RELATIONS.'/officeDocument" Target="xl/workbook.xml"/>'
                .'<Relationship Id="rId2" Type="'.self::PACKAGE.'/relationships/metadata/core-properties" Target="docProps/core.xml"/></Relationships>',
            'docProps/core.xml' => '<cp:coreProperties xmlns:cp="'.self::PACKAGE.'/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/">'
                .'<dc:title>'.self::escape($table->title).'</dc:title><dc:creator>'.self::escape((string) config('app.name')).'</dc:creator></cp:coreProperties>',
            'xl/workbook.xml' => '<workbook xmlns="'.self::MAIN.'" xmlns:r="'.self::RELATIONS.'"><sheets><sheet name="'.self::escape((string) __('reports::custom.sheet')).'" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="'.self::PACKAGE.'/relationships">'
                .'<Relationship Id="rId1" Type="'.self::RELATIONS.'/worksheet" Target="worksheets/sheet1.xml"/>'
                .'<Relationship Id="rId2" Type="'.self::RELATIONS.'/styles" Target="styles.xml"/></Relationships>',
            'xl/styles.xml' => $this->styles($currency),
            'xl/worksheets/sheet1.xml' => $this->sheet($table),
        ];
    }

    private function styles(string $currency): string
    {
        $decimals = $this->words->decimals($currency);
        $money = '#,##0'.($decimals === 0 ? '' : '.'.str_repeat('0', $decimals));
        $formats = [164 => $money, 165 => '0.0%', 166 => 'yyyy\-mm', 167 => 'yyyy\-mm\-dd'];
        $style = fn (int $format = 0, int $font = 0, int $border = 0, string $more = ''): string => "<xf numFmtId=\"{$format}\" fontId=\"{$font}\" fillId=\"0\" borderId=\"{$border}\" xfId=\"0\" applyNumberFormat=\"1\" applyFont=\"1\" applyBorder=\"1\"{$more}/>";
        $styles = [
            self::TEXT => $style(),
            self::TITLE => $style(font: 2),
            self::HEAD => $style(font: 1, border: 1),
            self::BOLD => $style(font: 1),
            self::MONEY => $style(164),
            self::MONEY_BOLD => $style(164, 1),
            self::SHARE => $style(165),
            self::SHARE_BOLD => $style(165, 1),
            self::MONTH => $style(166),
            self::DAY => $style(167),
            self::SOFT => $style(font: 3),
            self::QUOTED => $style(more: ' quotePrefix="1"'),
        ];
        $font = fn (string $how, int $size): string => "<font>{$how}<sz val=\"{$size}\"/><name val=\"Calibri\"/><family val=\"2\"/></font>";

        return '<styleSheet xmlns="'.self::MAIN.'">'
            .'<numFmts count="'.count($formats).'">'.implode('', array_map(fn (int $id, string $code): string => "<numFmt numFmtId=\"{$id}\" formatCode=\"".self::escape($code).'"/>', array_keys($formats), $formats)).'</numFmts>'
            .'<fonts count="4">'.$font('', 11).$font('<b/>', 11).$font('<b/>', 16).'<font><sz val="11"/><color rgb="FF475569"/><name val="Calibri"/><family val="2"/></font></fonts>'
            .'<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            .'<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left/><right/><top/><bottom style="thin"><color rgb="FF0F172A"/></bottom><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="'.count($styles).'">'.implode('', $styles).'</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    }

    private function sheet(ReportTable $table): string
    {
        $rows = [[$this->text($table->title, self::TITLE)]];
        foreach ($table->facts as [$name, $value]) {
            $rows[] = [$this->text($name, self::SOFT), $this->text($value)];
        }
        $rows[] = [];
        $rows[] = array_map(fn (Column $column): array => $this->text($column->name, self::HEAD), $table->columns);
        $head = count($rows);
        foreach ($table->rows as $row) {
            $rows[] = array_map(fn (string|int|Money|null $cell, Column $column): ?array => $this->cell($cell, $column->kind), $row, $table->columns);
        }
        if ($table->total !== null) {
            $rows[] = array_map(fn (string|int|Money|null $cell): ?array => $this->cell($cell, Kind::Text, true), $table->total);
        }
        if ($table->note !== null) {
            $rows[] = [$this->text($table->note, self::SOFT)];
        }
        if ($table->handedOver !== []) {
            $rows = [...$rows, [], [$this->text((string) __('reports::custom.handed_title'), self::BOLD)], [$this->text((string) __('reports::custom.handed_note'), self::SOFT)]];
            foreach ($table->handedOver as [$name, $amount]) {
                $rows[] = [$this->text($name), $this->cell($amount, Kind::Money)];
            }
        }

        $xml = '';
        foreach ($rows as $index => $row) {
            $number = $index + 1;
            $cells = '';
            foreach ($row as $at => $cell) {
                if ($cell !== null) {
                    [$style, $type, $value] = $cell;
                    $cells .= '<c r="'.self::COLUMNS[$at]."{$number}\" s=\"{$style}\"{$type}>{$value}</c>";
                }
            }
            $xml .= "<row r=\"{$number}\">{$cells}</row>";
        }
        $isRtl = app()->getLocale() === 'ar' ? ' rightToLeft="1"' : '';
        $below = $head + 1;

        return '<worksheet xmlns="'.self::MAIN.'">'
            ."<sheetViews><sheetView{$isRtl} workbookViewId=\"0\"><pane ySplit=\"{$head}\" topLeftCell=\"A{$below}\" activePane=\"bottomLeft\" state=\"frozen\"/></sheetView></sheetViews>"
            .'<cols><col min="1" max="1" width="36" customWidth="1"/><col min="2" max="'.max(2, count($table->columns)).'" width="20" customWidth="1"/></cols>'
            ."<sheetData>{$xml}</sheetData></worksheet>";
    }

    /** @return array{int, string, string}|null the style, the type and the value of a cell */
    private function cell(string|int|Money|null $cell, Kind $kind, bool $isBold = false): ?array
    {
        return match (true) {
            $cell === null => null,
            $cell instanceof Money => [$isBold ? self::MONEY_BOLD : self::MONEY, '', '<v>'.$this->words->decimal($cell).'</v>'],
            is_int($cell) => [$isBold ? self::SHARE_BOLD : self::SHARE, '', '<v>'.bcdiv((string) $cell, '10000', 4).'</v>'],
            $kind === Kind::Month => [self::MONTH, '', '<v>'.self::serial(substr($cell, 0, 7).'-01').'</v>'],
            $kind === Kind::Day => [self::DAY, '', '<v>'.self::serial($cell).'</v>'],
            default => $this->text($cell, $isBold ? self::BOLD : self::TEXT),
        };
    }

    /** @return array{int, string, string} */
    private function text(string $text, int $style = self::TEXT): array
    {
        return [Words::looksLikeFormula($text) ? self::QUOTED : $style, ' t="inlineStr"', '<is><t xml:space="preserve">'.self::escape($text).'</t></is>'];
    }

    /** Days since the one that spreadsheets count from. */
    private static function serial(string $day): int
    {
        return (int) CarbonImmutable::parse('1899-12-30', 'UTC')->diffInDays(CarbonImmutable::parse($day, 'UTC'));
    }

    /** Without what XML cannot hold, and `_x0041_` stays what it is instead of becoming an A. */
    private static function escape(string $text): string
    {
        $text = (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text);

        return htmlspecialchars((string) preg_replace('/_(?=x[0-9A-Fa-f]{4}_)/', '_x005F_', $text), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
