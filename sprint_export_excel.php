<?php
/**
 * Exportador Excel (.xlsx) nos moldes dos relatórios do SIAC:
 *  - ?id=<sprint_id>&type=individual  -> 3 abas (Desempenho Individual - Resumo, Desempenho Individual, Desemp. Ind. por Registro)
 *  - ?id=<sprint_id>&type=competencia -> 3 abas (D. por Competência - Cruzamento, D. por Competência - Itens, D. por Competência - Detalhes)
 *
 * Contém apenas resultados dos estudantes que responderam à avaliação.
 * Usa ZipArchive quando disponível ou construtor PKZIP puro em memória via gzdeflate (zero dependências externas).
 */

/**
 * Escritor leve de arquivos OOXML (.xlsx) com múltiplas abas, estilos, larguras e células mescladas.
 */
class PureXlsxWriter
{
    public const S_DEFAULT         = 0;
    public const S_TITLE           = 1;
    public const S_SUBTITLE        = 2;
    public const S_SUBTITLE_SUB    = 3;
    public const S_KPI_VAL_IND     = 4;
    public const S_KPI_VAL_COMP    = 5;
    public const S_KPI_AVG_DEC     = 6; // float 0.00 (individual)
    public const S_KPI_AVG_DEC_CMP = 7; // float 0.00 (competência)
    public const S_KPI_PCT_IND     = 8; // 0.00%
    public const S_KPI_PCT_COMP    = 9; // 0.00%
    public const S_KPI_LBL         = 10;
    public const S_TBL_HDR         = 11;
    public const S_DATA_LEFT       = 12;
    public const S_DATA_CENTER     = 13;
    public const S_PERF_OK_IND     = 14; // 0.00% azul em #D9E1F2
    public const S_PERF_LOW_IND    = 15; // 0.00% vermelho em #D9E1F2
    public const S_MARK_OK         = 16; // texto azul
    public const S_MARK_ERR        = 17; // texto vermelho
    public const S_SUB_TBL_HDR     = 18;
    public const S_CRUZ_TEXT       = 19;
    public const S_CRUZ_PCT_OK     = 20;
    public const S_CRUZ_PCT_LOW    = 21;
    public const S_ITENS_CELL      = 22;
    public const S_ITENS_PCT       = 23;
    public const S_ITENS_PCT_OK    = 24;
    public const S_ITENS_PCT_LOW   = 25;
    public const S_ITENS_KPI_PCT   = 26;
    public const S_DET_COMP_HDR    = 27;
    public const S_DET_COMP_VAL    = 28;
    public const S_DET_COMP_PCT    = 29;
    public const S_DET_ITEM_HDR    = 30;
    public const S_DET_ITEM_PCT    = 31;
    public const S_DET_ITEM_OK     = 32;
    public const S_DET_ITEM_LOW    = 33;
    public const S_DET_STU_HDR     = 34;
    public const S_DET_STU_LEFT    = 35;
    public const S_DET_STU_MARK_OK = 36;
    public const S_DET_STU_MARK_ER = 37;

    /** @var array<int, array<string, mixed>> */
    private array $sheets = [];

    /** @var array<string, int> */
    private array $sharedStringIndex = [];

    /** @var string[] */
    private array $sharedStrings = [];

    /**
     * Adiciona uma nova planilha ao workbook.
     *
     * @param float[] $colWidths Larguras das colunas (base 1).
     */
    public function addSheet(string $name, array $colWidths = []): int
    {
        $cleanName = preg_replace('/[\\\\\\/\\?\\*\\[\\]:]/u', '-', trim($name));
        $cleanName = $cleanName !== '' ? $cleanName : 'Planilha';
        if (function_exists('mb_substr')) {
            $cleanName = mb_substr($cleanName, 0, 31, 'UTF-8');
        } else {
            preg_match_all('/./u', $cleanName, $chars);
            $cleanName = implode('', array_slice($chars[0] ?? [], 0, 31));
        }

        $idx = count($this->sheets);
        $this->sheets[$idx] = [
            'name'      => $cleanName,
            'colWidths' => $colWidths,
            'rows'      => [], // [rowNum => ['height' => ?float, 'cells' => [colIdx => ['v'=>mixed,'s'=>int,'t'=>string]]]]
            'merges'    => [],
        ];
        return $idx;
    }

    /**
     * Define altura explícita para uma linha (em pontos).
     */
    public function setRowHeight(int $sheetIdx, int $rowNum, float $height): void
    {
        $this->sheets[$sheetIdx]['rows'][$rowNum]['height'] = $height;
    }

    /**
     * Registra intervalo mesclado (ex: 'A1:F1' ou via coordenadas).
     */
    public function addMerge(int $sheetIdx, int $col1, int $row1, int $col2, int $row2): void
    {
        $this->sheets[$sheetIdx]['merges'][] = self::colLetter($col1) . $row1 . ':' . self::colLetter($col2) . $row2;
    }

    /**
     * Escreve uma célula na planilha.
     *
     * @param string $type 's' (string), 'n' (number), 'b' (blank/styled empty)
     */
    public function setCell(int $sheetIdx, int $colNum, int $rowNum, $value, int $styleIdx = self::S_DEFAULT, string $type = 's'): void
    {
        $cellData = ['s' => $styleIdx, 't' => $type, 'v' => $value];
        if ($type === 's') {
            $strVal = (string)$value;
            if ($strVal === '') {
                $cellData['t'] = 'b';
                $cellData['v'] = null;
            } else {
                $cellData['v'] = $this->internString($strVal);
            }
        }
        $this->sheets[$sheetIdx]['rows'][$rowNum]['cells'][$colNum] = $cellData;
    }

    /**
     * Escreve uma faixa horizontal de células começando em $startCol.
     */
    public function writeRow(int $sheetIdx, int $rowNum, array $values, int $defaultStyle = self::S_DEFAULT, ?float $height = null, int $startCol = 1): void
    {
        if ($height !== null) {
            $this->setRowHeight($sheetIdx, $rowNum, $height);
        }
        foreach ($values as $offset => $item) {
            $col = $startCol + $offset;
            if (is_array($item) && array_key_exists('v', $item)) {
                $this->setCell(
                    $sheetIdx,
                    $col,
                    $rowNum,
                    $item['v'],
                    (int)($item['s'] ?? $defaultStyle),
                    (string)($item['t'] ?? (is_int($item['v']) || is_float($item['v']) ? 'n' : 's'))
                );
            } else {
                $type = (is_int($item) || is_float($item)) ? 'n' : 's';
                $this->setCell($sheetIdx, $col, $rowNum, $item, $defaultStyle, $type);
            }
        }
    }

    public static function colLetter(int $colNum): string
    {
        $letter = '';
        while ($colNum > 0) {
            $mod = ($colNum - 1) % 26;
            $letter = chr(65 + $mod) . $letter;
            $colNum = intdiv($colNum - 1, 26);
        }
        return $letter;
    }

    private function internString(string $str): int
    {
        if (!isset($this->sharedStringIndex[$str])) {
            $this->sharedStringIndex[$str] = count($this->sharedStrings);
            $this->sharedStrings[] = $str;
        }
        return $this->sharedStringIndex[$str];
    }

    private static function xmlEscape(string $str): string
    {
        // Remove caracteres de controle inválidos em XML 1.0 (mantém \t, \n, \r)
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $str);
        return htmlspecialchars((string)$clean, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /**
     * Gera o binário completo do arquivo .xlsx.
     */
    public function toBinary(bool $forcePureZip = false): string
    {
        $files = [];
        $files['[Content_Types].xml'] = $this->buildContentTypesXml();
        $files['_rels/.rels'] = $this->buildRootRelsXml();
        $files['xl/workbook.xml'] = $this->buildWorkbookXml();
        $files['xl/_rels/workbook.xml.rels'] = $this->buildWorkbookRelsXml();
        $files['xl/styles.xml'] = $this->buildStylesXml();
        $files['xl/sharedStrings.xml'] = $this->buildSharedStringsXml();

        foreach ($this->sheets as $i => $sheet) {
            $sheetNo = $i + 1;
            $files["xl/worksheets/sheet{$sheetNo}.xml"] = $this->buildSheetXml($sheet);
        }

        if (function_exists('gzdeflate')) {
            return self::buildZipBinary($files);
        }

        if (!$forcePureZip && class_exists('ZipArchive')) {
            $tmpFile = tempnam(sys_get_temp_dir(), 'xlsx_');
            if ($tmpFile !== false) {
                $tmpZip = $tmpFile . '.xlsx';
                @unlink($tmpFile);
                $zip = new ZipArchive();
                if ($zip->open($tmpZip, ZipArchive::CREATE) === true) {
                    foreach ($files as $path => $content) {
                        $zip->addFromString($path, $content);
                    }
                    $zip->close();
                    $bin = file_get_contents($tmpZip);
                    @unlink($tmpZip);
                    if ($bin !== false) {
                        return $bin;
                    }
                }
                @unlink($tmpZip);
            }
        }

        return self::buildZipBinary($files);
    }

    /**
     * Construtor PKZIP puro em memória (fallback quando ext-zip não está habilitada).
     *
     * @param array<string, string> $files
     */
    public static function buildZipBinary(array $files): string
    {
        $localData = '';
        $centralDir = '';
        $offset = 0;
        $count = 0;

        // Data/hora DOS fixa razoável (atual)
        $now = getdate();
        $dosTime = (($now['hours'] & 0x1F) << 11) | (($now['minutes'] & 0x3F) << 5) | (intdiv($now['seconds'], 2) & 0x1F);
        $dosDate = ((max(1980, $now['year']) - 1980) << 9) | (($now['mon'] & 0x0F) << 5) | ($now['mday'] & 0x1F);

        foreach ($files as $name => $content) {
            $nameLen = strlen($name);
            $uncompLen = strlen($content);
            $crc = crc32($content);
            $comp = function_exists('gzdeflate') ? gzdeflate($content, 6) : false;

            if ($comp !== false && strlen($comp) < $uncompLen) {
                $method = 8; // Deflate
                $payload = $comp;
            } else {
                $method = 0; // Store
                $payload = $content;
            }
            $compLen = strlen($payload);

            // Local file header (30 bytes + filename)
            $localHdr = pack(
                'VvvvvvVVVvv',
                0x04034B50,
                20,        // version needed
                0x0800,    // UTF-8 filename flag
                $method,
                $dosTime,
                $dosDate,
                $crc,
                $compLen,
                $uncompLen,
                $nameLen,
                0          // extra field len
            );
            $localData .= $localHdr . $name . $payload;

            // Central directory header (46 bytes + filename)
            $centralHdr = pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014B50,
                0x031E,    // version made by (Unix 3.0)
                20,        // version needed
                0x0800,    // UTF-8 flag
                $method,
                $dosTime,
                $dosDate,
                $crc,
                $compLen,
                $uncompLen,
                $nameLen,
                0,         // extra len
                0,         // comment len
                0,         // disk start
                0,         // internal attrs
                0,         // external attrs
                $offset
            );
            $centralDir .= $centralHdr . $name;

            $offset += strlen($localHdr) + $nameLen + $compLen;
            $count++;
        }

        $cdSize = strlen($centralDir);
        $eocd = pack(
            'VvvvvVVv',
            0x06054B50,
            0,
            0,
            $count,
            $count,
            $cdSize,
            $offset,
            0
        );

        return $localData . $centralDir . $eocd;
    }

    private function buildContentTypesXml(): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $xml .= '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">';
        $xml .= '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>';
        $xml .= '<Default Extension="xml" ContentType="application/xml"/>';
        $xml .= '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>';
        $xml .= '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        $xml .= '<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>';
        foreach ($this->sheets as $i => $_) {
            $n = $i + 1;
            $xml .= "<Override PartName=\"/xl/worksheets/sheet{$n}.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
        }
        $xml .= '</Types>';
        return $xml;
    }

    private function buildRootRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    private function buildWorkbookXml(): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $xml .= '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">';
        $xml .= '<sheets>';
        foreach ($this->sheets as $i => $sheet) {
            $n = $i + 1;
            $name = self::xmlEscape($sheet['name']);
            $xml .= "<sheet name=\"{$name}\" sheetId=\"{$n}\" r:id=\"rId{$n}\"/>";
        }
        $xml .= '</sheets></workbook>';
        return $xml;
    }

    private function buildWorkbookRelsXml(): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $xml .= '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        $count = count($this->sheets);
        for ($i = 1; $i <= $count; $i++) {
            $xml .= "<Relationship Id=\"rId{$i}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet{$i}.xml\"/>";
        }
        $sId = $count + 1;
        $ssId = $count + 2;
        $xml .= "<Relationship Id=\"rId{$sId}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles\" Target=\"styles.xml\"/>";
        $xml .= "<Relationship Id=\"rId{$ssId}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings\" Target=\"sharedStrings.xml\"/>";
        $xml .= '</Relationships>';
        return $xml;
    }

    private function buildSharedStringsXml(): string
    {
        $total = count($this->sharedStrings);
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $xml .= "<sst xmlns=\"http://schemas.openxmlformats.org/spreadsheetml/2006/main\" count=\"{$total}\" uniqueCount=\"{$total}\">";
        foreach ($this->sharedStrings as $str) {
            $esc = self::xmlEscape($str);
            $needsPreserve = (preg_match('/^\s|\s$|\n/', $str) === 1);
            $attr = $needsPreserve ? ' xml:space="preserve"' : '';
            $xml .= "<si><t{$attr}>{$esc}</t></si>";
        }
        $xml .= '</sst>';
        return $xml;
    }

    private function buildStylesXml(): string
    {
        // NumFmts customizados:
        //  164: 0.00%
        //  165: 0.00
        //  166: 0
        $numFmts = '<numFmts count="3">'
            . '<numFmt numFmtId="164" formatCode="0.00%"/>'
            . '<numFmt numFmtId="165" formatCode="0.00"/>'
            . '<numFmt numFmtId="166" formatCode="0"/>'
            . '</numFmts>';

        // Fonts (0..10)
        $fonts = '<fonts count="11">'
            . '<font><b/><sz val="11"/><color rgb="FF000000"/><name val="Calibri"/></font>' // 0: bold black 11
            . '<font><b/><sz val="14"/><color rgb="FF3461C0"/><name val="Calibri"/></font>' // 1: title blue 14
            . '<font><b/><sz val="11"/><color rgb="FF474747"/><name val="Calibri"/></font>' // 2: subtitle gray 11
            . '<font><b/><sz val="11"/><color rgb="FF666699"/><name val="Calibri"/></font>' // 3: subtitle_sub purple-gray 11
            . '<font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>' // 4: white bold 10
            . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>' // 5: white bold 11
            . '<font><b/><sz val="11"/><color rgb="FF4472C4"/><name val="Calibri"/></font>' // 6: ok blue 11 (Individual)
            . '<font><b/><sz val="11"/><color rgb="FFC00000"/><name val="Calibri"/></font>' // 7: low red 11
            . '<font><b/><sz val="11"/><color rgb="FF3461C0"/><name val="Calibri"/></font>' // 8: ok blue 11 (Competência)
            . '<font><b/><sz val="10"/><color rgb="FF000000"/><name val="Calibri"/></font>' // 9: black bold 10
            . '<font><sz val="11"/><color rgb="FF000000"/><name val="Calibri"/></font>'     // 10: regular black 11
            . '</fonts>';

        // Fills (0..6) — OOXML exige none (0) e gray125 (1) primeiro
        $fills = '<fills count="7">'
            . '<fill><patternFill patternType="none"/></fill>'                                                // 0
            . '<fill><patternFill patternType="gray125"/></fill>'                                             // 1
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF3461C0"/></patternFill></fill>'         // 2: SIAC azul cabeçalho
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFD9E1F2"/></patternFill></fill>'         // 3: SIAC azul claro Individual
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFC2D2F1"/></patternFill></fill>'         // 4: SIAC azul claro Competência
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFDBDBDB"/></patternFill></fill>'         // 5: SIAC cinza claro Itens/Alunos
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFC7C7C7"/></patternFill></fill>'         // 6: SIAC cinza médio Detalhes Itens
            . '</fills>';

        // Borders (0..2)
        $borders = '<borders count="3">'
            . '<border><left/><right/><top/><bottom/><diagonal/></border>' // 0: none
            . '<border>'
            .   '<left style="thin"><color rgb="FFC2D2F1"/></left>'
            .   '<right style="thin"><color rgb="FFC2D2F1"/></right>'
            .   '<top style="thin"><color rgb="FFC2D2F1"/></top>'
            .   '<bottom style="thin"><color rgb="FFC2D2F1"/></bottom>'
            .   '<diagonal/>'
            . '</border>' // 1: borda azul clara (Cruzamento)
            . '<border>'
            .   '<left style="thin"><color rgb="FFE2E8F0"/></left>'
            .   '<right style="thin"><color rgb="FFE2E8F0"/></right>'
            .   '<top style="thin"><color rgb="FFE2E8F0"/></top>'
            .   '<bottom style="thin"><color rgb="FFE2E8F0"/></bottom>'
            .   '<diagonal/>'
            . '</border>' // 2: borda sutil
            . '</borders>';

        $cellStyleXfs = '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>';

        // CellXfs mapeados exatamente nas constantes S_* (0..37)
        $xfList = [
            0  => ['numFmt' => 0,   'font' => 10, 'fill' => 0, 'border' => 0, 'h' => 'left',   'v' => 'center', 'wrap' => 0], // S_DEFAULT
            1  => ['numFmt' => 0,   'font' => 1,  'fill' => 0, 'border' => 0, 'h' => 'center', 'v' => 'center', 'wrap' => 0], // S_TITLE
            2  => ['numFmt' => 0,   'font' => 2,  'fill' => 0, 'border' => 0, 'h' => 'center', 'v' => 'center', 'wrap' => 0], // S_SUBTITLE
            3  => ['numFmt' => 0,   'font' => 3,  'fill' => 0, 'border' => 0, 'h' => 'center', 'v' => 'center', 'wrap' => 0], // S_SUBTITLE_SUB
            4  => ['numFmt' => 166, 'font' => 0,  'fill' => 3, 'border' => 0, 'h' => 'center', 'v' => 'center', 'wrap' => 0], // S_KPI_VAL_IND
            5  => ['numFmt' => 0,   'font' => 0,  'fill' => 4, 'border' => 0, 'h' => 'center', 'v' => 'center', 'wrap' => 1], // S_KPI_VAL_COMP
            6  => ['numFmt' => 165, 'font' => 0,  'fill' => 3, 'border' => 0, 'h' => 'center', 'v' => 'center', 'wrap' => 0], // S_KPI_AVG_DEC
            7  => ['numFmt' => 165, 'font' => 0,  'fill' => 4, 'border' => 0, 'h' => 'center', 'v' => 'center', 'wrap' => 0], // S_KPI_AVG_DEC_CMP
            8  => ['numFmt' => 164, 'font' => 0,  'fill' => 3, 'border' => 0, 'h' => 'center', 'v' => 'center', 'wrap' => 0], // S_KPI_PCT_IND
            9  => ['numFmt' => 164, 'font' => 0,  'fill' => 4, 'border' => 0, 'h' => 'center', 'v' => 'center', 'wrap' => 0], // S_KPI_PCT_COMP
            10 => ['numFmt' => 0,   'font' => 4,  'fill' => 2, 'border' => 0, 'h' => 'center', 'v' => 'center', 'wrap' => 1], // S_KPI_LBL
            11 => ['numFmt' => 0,   'font' => 5,  'fill' => 2, 'border' => 0, 'h' => 'center', 'v' => 'center', 'wrap' => 1], // S_TBL_HDR
            12 => ['numFmt' => 0,   'font' => 0,  'fill' => 0, 'border' => 2, 'h' => 'left',   'v' => 'center', 'wrap' => 1], // S_DATA_LEFT
            13 => ['numFmt' => 0,   'font' => 0,  'fill' => 0, 'border' => 2, 'h' => 'center', 'v' => 'center', 'wrap' => 0], // S_DATA_CENTER
            14 => ['numFmt' => 164, 'font' => 6,  'fill' => 3, 'border' => 0, 'h' => 'center', 'v' => 'center', 'wrap' => 0], // S_PERF_OK_IND
            15 => ['numFmt' => 164, 'font' => 7,  'fill' => 3, 'border' => 0, 'h' => 'center', 'v' => 'center', 'wrap' => 0], // S_PERF_LOW_IND
            16 => ['numFmt' => 0,   'font' => 6,  'fill' => 0, 'border' => 2, 'h' => 'center', 'v' => 'center', 'wrap' => 0], // S_MARK_OK
            17 => ['numFmt' => 0,   'font' => 7,  'fill' => 0, 'border' => 2, 'h' => 'center', 'v' => 'center', 'wrap' => 0], // S_MARK_ERR
            18 => ['numFmt' => 0,   'font' => 0,  'fill' => 0, 'border' => 2, 'h' => 'center', 'v' => 'center', 'wrap' => 1], // S_SUB_TBL_HDR
            19 => ['numFmt' => 0,   'font' => 0,  'fill' => 0, 'border' => 1, 'h' => 'left',   'v' => 'center', 'wrap' => 1], // S_CRUZ_TEXT
            20 => ['numFmt' => 164, 'font' => 8,  'fill' => 4, 'border' => 1, 'h' => 'center', 'v' => 'center', 'wrap' => 0], // S_CRUZ_PCT_OK
            21 => ['numFmt' => 164, 'font' => 7,  'fill' => 4, 'border' => 1, 'h' => 'center', 'v' => 'center', 'wrap' => 0], // S_CRUZ_PCT_LOW
            22 => ['numFmt' => 0,   'font' => 0,  'fill' => 5, 'border' => 2, 'h' => 'center', 'v' => 'center', 'wrap' => 0], // S_ITENS_CELL
            23 => ['numFmt' => 164, 'font' => 0,  'fill' => 5, 'border' => 2, 'h' => 'center', 'v' => 'center', 'wrap' => 0], // S_ITENS_PCT
            24 => ['numFmt' => 164, 'font' => 8,  'fill' => 4, 'border' => 2, 'h' => 'center', 'v' => 'center', 'wrap' => 0], // S_ITENS_PCT_OK
            25 => ['numFmt' => 164, 'font' => 7,  'fill' => 4, 'border' => 2, 'h' => 'center', 'v' => 'center', 'wrap' => 0], // S_ITENS_PCT_LOW
            26 => ['numFmt' => 164, 'font' => 0,  'fill' => 4, 'border' => 2, 'h' => 'center', 'v' => 'center', 'wrap' => 0], // S_ITENS_KPI_PCT
            27 => ['numFmt' => 0,   'font' => 4,  'fill' => 2, 'border' => 0, 'h' => 'left',   'v' => 'center', 'wrap' => 1], // S_DET_COMP_HDR
            28 => ['numFmt' => 0,   'font' => 9,  'fill' => 4, 'border' => 0, 'h' => 'left',   'v' => 'center', 'wrap' => 1], // S_DET_COMP_VAL
            29 => ['numFmt' => 164, 'font' => 9,  'fill' => 4, 'border' => 0, 'h' => 'center', 'v' => 'center', 'wrap' => 0], // S_DET_COMP_PCT
            30 => ['numFmt' => 0,   'font' => 0,  'fill' => 6, 'border' => 0, 'h' => 'center', 'v' => 'center', 'wrap' => 1], // S_DET_ITEM_HDR
            31 => ['numFmt' => 164, 'font' => 0,  'fill' => 6, 'border' => 0, 'h' => 'center', 'v' => 'center', 'wrap' => 0], // S_DET_ITEM_PCT
            32 => ['numFmt' => 164, 'font' => 8,  'fill' => 6, 'border' => 0, 'h' => 'center', 'v' => 'center', 'wrap' => 0], // S_DET_ITEM_OK
            33 => ['numFmt' => 164, 'font' => 7,  'fill' => 6, 'border' => 0, 'h' => 'center', 'v' => 'center', 'wrap' => 0], // S_DET_ITEM_LOW
            34 => ['numFmt' => 0,   'font' => 0,  'fill' => 5, 'border' => 0, 'h' => 'center', 'v' => 'center', 'wrap' => 0], // S_DET_STU_HDR
            35 => ['numFmt' => 0,   'font' => 0,  'fill' => 5, 'border' => 0, 'h' => 'left',   'v' => 'center', 'wrap' => 1], // S_DET_STU_LEFT
            36 => ['numFmt' => 0,   'font' => 8,  'fill' => 5, 'border' => 0, 'h' => 'center', 'v' => 'center', 'wrap' => 0], // S_DET_STU_MARK_OK
            37 => ['numFmt' => 0,   'font' => 7,  'fill' => 5, 'border' => 0, 'h' => 'center', 'v' => 'center', 'wrap' => 0], // S_DET_STU_MARK_ER
        ];

        $cellXfs = '<cellXfs count="' . count($xfList) . '">';
        foreach ($xfList as $xf) {
            $apNum = $xf['numFmt'] > 0 ? ' applyNumberFormat="1"' : '';
            $apFill = $xf['fill'] > 0 ? ' applyFill="1"' : '';
            $apBrd = $xf['border'] > 0 ? ' applyBorder="1"' : '';
            $wrapAttr = $xf['wrap'] ? ' wrapText="1"' : '';
            $cellXfs .= "<xf numFmtId=\"{$xf['numFmt']}\" fontId=\"{$xf['font']}\" fillId=\"{$xf['fill']}\" borderId=\"{$xf['border']}\" xfId=\"0\" applyFont=\"1\" applyAlignment=\"1\"{$apNum}{$apFill}{$apBrd}>";
            $cellXfs .= "<alignment horizontal=\"{$xf['h']}\" vertical=\"{$xf['v']}\"{$wrapAttr}/>";
            $cellXfs .= '</xf>';
        }
        $cellXfs .= '</cellXfs>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . $numFmts . $fonts . $fills . $borders . $cellStyleXfs . $cellXfs
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }

    private function buildSheetXml(array $sheet): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $xml .= '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">';
        $xml .= '<sheetViews><sheetView workbookViewId="0"/></sheetViews>';

        if (!empty($sheet['colWidths'])) {
            $xml .= '<cols>';
            foreach ($sheet['colWidths'] as $idx => $width) {
                $colNo = $idx + 1;
                $w = number_format((float)$width, 2, '.', '');
                $xml .= "<col min=\"{$colNo}\" max=\"{$colNo}\" width=\"{$w}\" customWidth=\"1\"/>";
            }
            $xml .= '</cols>';
        }

        $xml .= '<sheetData>';
        $rows = $sheet['rows'];
        ksort($rows, SORT_NUMERIC);
        foreach ($rows as $rowNum => $rowData) {
            $htAttr = isset($rowData['height'])
                ? ' ht="' . number_format((float)$rowData['height'], 2, '.', '') . '" customHeight="1"'
                : '';
            $xml .= "<row r=\"{$rowNum}\"{$htAttr}>";
            $cells = $rowData['cells'] ?? [];
            ksort($cells, SORT_NUMERIC);
            foreach ($cells as $colNum => $c) {
                $ref = self::colLetter($colNum) . $rowNum;
                $s = (int)$c['s'];
                if ($c['t'] === 'b') {
                    $xml .= "<c r=\"{$ref}\" s=\"{$s}\"/>";
                } elseif ($c['t'] === 'n') {
                    $valStr = is_float($c['v'])
                        ? rtrim(rtrim(number_format($c['v'], 6, '.', ''), '0'), '.')
                        : (string)(int)$c['v'];
                    if ($valStr === '' || $valStr === '-0') $valStr = '0';
                    $xml .= "<c r=\"{$ref}\" s=\"{$s}\" t=\"n\"><v>{$valStr}</v></c>";
                } else {
                    $idxVal = (int)$c['v'];
                    $xml .= "<c r=\"{$ref}\" s=\"{$s}\" t=\"s\"><v>{$idxVal}</v></c>";
                }
            }
            $xml .= '</row>';
        }
        $xml .= '</sheetData>';

        if (!empty($sheet['merges'])) {
            $xml .= '<mergeCells count="' . count($sheet['merges']) . '">';
            foreach ($sheet['merges'] as $m) {
                $xml .= "<mergeCell ref=\"{$m}\"/>";
            }
            $xml .= '</mergeCells>';
        }

        $xml .= '</worksheet>';
        return $xml;
    }
}

/**
 * Normaliza dificuldade para exibição no padrão SIAC ('Facil', 'Medio', 'Dificil').
 */
function formatSiacDifficulty(?string $diff): string
{
    $raw = trim((string)$diff);
    $d = function_exists('mb_strtolower')
        ? mb_strtolower($raw, 'UTF-8')
        : strtr(strtolower($raw), ['Á' => 'á', 'É' => 'é', 'Í' => 'í', 'Ó' => 'ó', 'Ú' => 'ú']);
    return match ($d) {
        'easy', 'facil', 'fácil', 'baixa', 'baixo'      => 'Fácil',
        'medium', 'medio', 'médio', 'media', 'média'    => 'Médio',
        'hard', 'dificil', 'difícil', 'alta', 'alto'    => 'Difícil',
        ''                                               => '-',
        default                                          => ucfirst((string)$diff),
    };
}

/**
 * Extrai matrícula numérica do e-mail institucional de alunos importados via SAEP,
 * ou retorna o e-mail como identificador alternativo.
 */
function extractStudentRegistration(?string $email): string
{
    $email = trim((string)$email);
    if ($email === '') {
        return '-';
    }
    if (preg_match('/^([^@]+)@estudante\.sesisenai\.org\.br$/i', $email, $m)) {
        return $m[1];
    }
    return $email;
}

/**
 * Formata duração entre início e conclusão em HH:MM:SS.
 */
function formatAttemptDuration(?string $startedAt, ?string $completedAt): string
{
    if (empty($startedAt)) {
        return '-';
    }
    $startTs = strtotime($startedAt);
    if ($startTs === false) {
        return '-';
    }
    if (empty($completedAt)) {
        return 'Em andamento';
    }
    $endTs = strtotime($completedAt);
    if ($endTs === false) {
        return '-';
    }
    $sec = max(0, $endTs - $startTs);
    $h = intdiv($sec, 3600);
    $m = intdiv($sec % 3600, 60);
    $s = $sec % 60;
    return sprintf('%02d:%02d:%02d', $h, $m, $s);
}

/**
 * Consolida os dados da Sprint (somente alunos respondentes) em estrutura pronta para os dois relatórios SIAC.
 *
 * @param array<string, mixed> $sprint
 * @param array<int, array<string, mixed>> $questions
 * @param array<int, array<int, array<string, mixed>>> $optionsByQ  Indexado por question_id, ordenado por option id ASC
 * @param array<int, array<string, mixed>> $attempts  Somente respondentes
 * @param array<int, array<string, mixed>> $rawAnswers
 * @return array<string, mixed>
 */
function buildSiacReportDataset(array $sprint, array $questions, array $optionsByQ, array $attempts, array $rawAnswers): array
{
    $letters = ['A', 'B', 'C', 'D', 'E', 'F', 'G'];

    // Mapeia alternativas (id -> letra A..E) e gabarito de cada questão
    $enrichedQuestions = [];
    $courseName = trim((string)($sprint['course_name'] ?? ''));

    foreach ($questions as $q) {
        $qid = (int)$q['id'];
        if ($courseName === '' && !empty($q['module_course_name'])) {
            $courseName = trim((string)$q['module_course_name']);
        }

        $opts = $optionsByQ[$qid] ?? [];
        $optIdToLetter = [];
        $correctLetter = '';
        foreach (array_values($opts) as $idx => $opt) {
            $letter = $letters[$idx] ?? ('O' . ($idx + 1));
            $optIdToLetter[(int)$opt['id']] = $letter;
            if ((int)($opt['is_correct'] ?? 0) === 1 && $correctLetter === '') {
                $correctLetter = $letter;
            }
        }

        $identificador = trim((string)($q['external_code'] ?? ''));
        if ($identificador === '') {
            $identificador = 'Q#' . $qid;
        }

        $capCode = trim((string)($q['capacity'] ?? ''));
        $capDesc = trim((string)($q['capacity_desc'] ?? ''));
        $capLabel = $capCode !== ''
            ? ($capDesc !== '' ? ($capCode . ' - ' . $capDesc) : $capCode)
            : ($capDesc !== '' ? $capDesc : 'Capacidade Geral');
        $capShort = $capCode !== '' ? preg_replace('/^[Cc]/', '', $capCode) : '-';

        $enrichedQuestions[$qid] = [
            'id'              => $qid,
            'identificador'   => $identificador,
            'capacity_code'   => $capCode !== '' ? $capCode : 'Geral',
            'capacity_short'  => $capShort,
            'capacity_desc'   => $capDesc,
            'capacity_label'  => $capLabel,
            'module_name'     => trim((string)($q['module_name'] ?? 'Geral')),
            'difficulty'      => formatSiacDifficulty($q['difficulty'] ?? ''),
            'opt_to_letter'   => $optIdToLetter,
            'correct_letter'  => $correctLetter,
            'choice_counts'   => ['A' => 0, 'B' => 0, 'C' => 0, 'D' => 0, 'E' => 0, 'BLANK' => 0],
            'hits'            => 0,
            'errors'          => 0,
        ];
    }

    // Indexa respostas por [student_id][question_id]
    $answersByStudent = [];
    foreach ($rawAnswers as $ans) {
        $sid = (int)$ans['student_id'];
        $qid = (int)$ans['question_id'];
        $answersByStudent[$sid][$qid] = $ans;
    }

    $totalItems = count($enrichedQuestions);
    $studentRows = [];

    foreach ($attempts as $att) {
        $sid = (int)$att['student_id'];
        $sAnswers = $answersByStudent[$sid] ?? [];
        $hits = 0;
        $itemMarks = []; // [qid => ['letter' => string, 'is_correct' => bool]]

        foreach ($enrichedQuestions as $qid => &$qInfo) {
            $ans = $sAnswers[$qid] ?? null;
            $chosenLetter = '';
            $isCorrect = false;

            if ($ans !== null) {
                $optId = isset($ans['selected_option_id']) ? (int)$ans['selected_option_id'] : 0;
                if ($optId > 0 && isset($qInfo['opt_to_letter'][$optId])) {
                    $chosenLetter = $qInfo['opt_to_letter'][$optId];
                }
                $isCorrect = ((int)($ans['is_correct'] ?? 0) === 1)
                    || ($chosenLetter !== '' && $chosenLetter === $qInfo['correct_letter']);
            }

            if ($chosenLetter !== '' && isset($qInfo['choice_counts'][$chosenLetter])) {
                $qInfo['choice_counts'][$chosenLetter]++;
            } else {
                $qInfo['choice_counts']['BLANK']++;
            }

            if ($isCorrect) {
                $hits++;
                $qInfo['hits']++;
            } else {
                $qInfo['errors']++;
            }

            $itemMarks[$qid] = [
                'letter'     => $chosenLetter,
                'is_correct' => $isCorrect,
            ];
        }
        unset($qInfo);

        $errors = max(0, $totalItems - $hits);
        $ratio = $totalItems > 0 ? round($hits / $totalItems, 4) : 0.0;

        $studentRows[] = [
            'student_id'   => $sid,
            'name'         => trim((string)($att['student_name'] ?? 'Estudante')),
            'matricula'    => extractStudentRegistration($att['student_email'] ?? ''),
            'hits'         => $hits,
            'errors'       => $errors,
            'ratio'        => $ratio,
            'duration'     => formatAttemptDuration($att['started_at'] ?? null, $att['completed_at'] ?? null),
            'item_marks'   => $itemMarks,
        ];
    }

    // Ordenação por desempenho decrescente (igual ao Resumo SIAC)
    usort($studentRows, static function (array $a, array $b): int {
        if ($b['hits'] !== $a['hits']) {
            return $b['hits'] <=> $a['hits'];
        }
        return strcasecmp($a['name'], $b['name']);
    });

    $respondentsCount = count($studentRows);
    $sumHits = 0;
    $sumErrors = 0;
    foreach ($studentRows as $sr) {
        $sumHits += $sr['hits'];
        $sumErrors += $sr['errors'];
    }
    $avgHits = $respondentsCount > 0 ? round($sumHits / $respondentsCount, 2) : 0.0;
    $avgErrors = $respondentsCount > 0 ? round($sumErrors / $respondentsCount, 2) : 0.0;
    $avgRatio = ($respondentsCount > 0 && $totalItems > 0)
        ? round($sumHits / ($respondentsCount * $totalItems), 4)
        : 0.0;

    // Agrupamento por (Subfunção/Módulo + Capacidade) para Cruzamento e Detalhes
    $competencyGroups = [];
    foreach ($enrichedQuestions as $qid => $qInfo) {
        $gKey = $qInfo['module_name'] . '||' . $qInfo['capacity_code'];
        if (!isset($competencyGroups[$gKey])) {
            $competencyGroups[$gKey] = [
                'module_name'    => $qInfo['module_name'],
                'capacity_code'  => $qInfo['capacity_code'],
                'capacity_label' => $qInfo['capacity_label'],
                'hits'           => 0,
                'total_answers'  => 0,
                'questions'      => [],
            ];
        }
        $competencyGroups[$gKey]['hits'] += $qInfo['hits'];
        $competencyGroups[$gKey]['total_answers'] += ($qInfo['hits'] + $qInfo['errors']);
        $competencyGroups[$gKey]['questions'][] = $qInfo;
    }

    foreach ($competencyGroups as &$grp) {
        $grp['ratio'] = $grp['total_answers'] > 0
            ? round($grp['hits'] / $grp['total_answers'], 4)
            : 0.0;
    }
    unset($grp);

    // Cruzamento ordenado do maior para o menor aproveitamento (como no SIAC)
    $sortedGroups = array_values($competencyGroups);
    usort($sortedGroups, static function (array $a, array $b): int {
        $cmp = $b['ratio'] <=> $a['ratio'];
        return $cmp !== 0 ? $cmp : strnatcasecmp($a['capacity_code'], $b['capacity_code']);
    });

    // Período de agendamento
    $schedulePeriod = '-';
    $st = !empty($sprint['start_time']) ? strtotime($sprint['start_time']) : false;
    $en = !empty($sprint['end_time']) ? strtotime($sprint['end_time']) : false;
    if ($st !== false && $en !== false) {
        $schedulePeriod = date('d/m/Y', $st) . ' à ' . date('d/m/Y', $en);
    } elseif ($st !== false) {
        $schedulePeriod = date('d/m/Y', $st);
    }

    return [
        'meta' => [
            'sprint_name'     => trim((string)($sprint['name'] ?? 'Avaliação')),
            'class_name'      => trim((string)($sprint['class_name'] ?? '-')),
            'course_name'     => $courseName !== '' ? $courseName : '-',
            'unit_name'       => trim((string)($sprint['unit_name'] ?? '-')),
            'regional_name'   => trim((string)($sprint['regional_name'] ?? '-')),
            'schedule_period' => $schedulePeriod,
            'matrix_period'   => '-',
            'avg_ratio'       => $avgRatio,
            'avg_hits'        => $avgHits,
            'avg_errors'      => $avgErrors,
            'total_items'     => $totalItems,
            'respondents'     => $respondentsCount,
        ],
        'students'          => $studentRows,
        'questions'         => array_values($enrichedQuestions),
        'competency_groups' => $sortedGroups,
    ];
}

/**
 * Monta o cabeçalho KPI padrão das abas de Competência (linhas 1..7).
 */
function appendCompetencySheetBanner(PureXlsxWriter $xlsx, int $sheetIdx, array $meta): void
{
    $xlsx->setCell($sheetIdx, 1, 1, 'ESTATÍSTICA DA APLICAÇÃO', PureXlsxWriter::S_TITLE);
    $xlsx->addMerge($sheetIdx, 1, 1, 6, 1);
    $xlsx->setRowHeight($sheetIdx, 1, 24);

    $xlsx->setCell($sheetIdx, 1, 2, 'Desempenho por Competência', PureXlsxWriter::S_SUBTITLE);
    $xlsx->addMerge($sheetIdx, 1, 2, 6, 2);
    $xlsx->setRowHeight($sheetIdx, 2, 16);

    $subInfo = $meta['sprint_name'] . ' — Turma: ' . $meta['class_name'] . ' (' . $meta['respondents'] . ' respondentes)';
    $xlsx->setCell($sheetIdx, 1, 3, $subInfo, PureXlsxWriter::S_SUBTITLE_SUB);
    $xlsx->addMerge($sheetIdx, 1, 3, 6, 3);
    $xlsx->setRowHeight($sheetIdx, 3, 16);

    $xlsx->writeRow($sheetIdx, 6, [
        ['v' => $meta['course_name'],   's' => PureXlsxWriter::S_KPI_VAL_COMP,    't' => 's'],
        ['v' => $meta['sprint_name'],   's' => PureXlsxWriter::S_KPI_VAL_COMP,    't' => 's'],
        ['v' => $meta['matrix_period'], 's' => PureXlsxWriter::S_KPI_VAL_COMP,    't' => 's'],
        ['v' => $meta['avg_ratio'],     's' => PureXlsxWriter::S_KPI_PCT_COMP,    't' => 'n'],
        ['v' => $meta['avg_hits'],      's' => PureXlsxWriter::S_KPI_AVG_DEC_CMP, 't' => 'n'],
        ['v' => $meta['avg_errors'],    's' => PureXlsxWriter::S_KPI_AVG_DEC_CMP, 't' => 'n'],
    ], PureXlsxWriter::S_KPI_VAL_COMP, 22);

    $xlsx->writeRow($sheetIdx, 7, [
        'CURSO',
        'AVALIAÇÃO',
        'PERÍODO DE VIGÊNCIA DA MATRIZ',
        'DESEMPENHO MÉDIO',
        'ACERTOS MÉDIO',
        'ERROS MÉDIO',
    ], PureXlsxWriter::S_KPI_LBL, 16);
}

/**
 * Gera workbook Excel "Desempenho Individual" (3 abas nos moldes exatos do SIAC).
 */
function buildIndividualWorkbook(array $dataset): PureXlsxWriter
{
    $xlsx = new PureXlsxWriter();
    $meta = $dataset['meta'];
    $students = $dataset['students'];
    $questions = $dataset['questions'];
    $subTitleContext = $meta['sprint_name'] . ' — Turma: ' . $meta['class_name'];

    // =========================================================================
    // ABA 1: Desempenho Individual - Resumo
    // =========================================================================
    $s1 = $xlsx->addSheet('Desempenho Individual - Resumo', [40, 24, 18, 16, 16, 22]);
    $xlsx->setCell($s1, 1, 1, 'ESTATÍSTICA DA APLICAÇÃO', PureXlsxWriter::S_TITLE);
    $xlsx->addMerge($s1, 1, 1, 6, 1);
    $xlsx->setRowHeight($s1, 1, 24);

    $xlsx->setCell($s1, 1, 2, 'Desempenho Individual', PureXlsxWriter::S_SUBTITLE);
    $xlsx->addMerge($s1, 1, 2, 6, 2);
    $xlsx->setRowHeight($s1, 2, 16);

    $xlsx->setCell($s1, 1, 3, $subTitleContext, PureXlsxWriter::S_SUBTITLE_SUB);
    $xlsx->addMerge($s1, 1, 3, 6, 3);
    $xlsx->setRowHeight($s1, 3, 16);

    // Linha 5: Valores KPI
    $xlsx->writeRow($s1, 5, [
        ['v' => $meta['avg_ratio'],   's' => PureXlsxWriter::S_KPI_PCT_IND, 't' => 'n'],
        ['v' => $meta['avg_hits'],    's' => PureXlsxWriter::S_KPI_AVG_DEC, 't' => 'n'],
        ['v' => $meta['avg_errors'],  's' => PureXlsxWriter::S_KPI_AVG_DEC, 't' => 'n'],
        ['v' => $meta['total_items'], 's' => PureXlsxWriter::S_KPI_VAL_IND, 't' => 'n'],
        ['v' => $meta['respondents'], 's' => PureXlsxWriter::S_KPI_VAL_IND, 't' => 'n'],
        ['v' => null,                 's' => PureXlsxWriter::S_KPI_VAL_IND, 't' => 'b'],
    ], PureXlsxWriter::S_KPI_VAL_IND, 26);
    $xlsx->addMerge($s1, 5, 5, 6, 5);

    // Linha 6: Rótulos KPI
    $xlsx->writeRow($s1, 6, [
        'Desempenho na avaliação',
        'Acertos Médio',
        'Erros Médio',
        'Itens',
        'Respondentes',
        ['v' => null, 's' => PureXlsxWriter::S_KPI_LBL, 't' => 'b'],
    ], PureXlsxWriter::S_KPI_LBL, 16);
    $xlsx->addMerge($s1, 5, 6, 6, 6);

    // Linha 9: Cabeçalho tabela
    $xlsx->writeRow($s1, 9, [
        'Aluno',
        'Matrícula',
        'Desempenho',
        'Acertos',
        'Erros',
        'Tempo de realização',
    ], PureXlsxWriter::S_TBL_HDR, 22);

    $r = 10;
    foreach ($students as $st) {
        $perfStyle = $st['ratio'] >= 0.60 ? PureXlsxWriter::S_PERF_OK_IND : PureXlsxWriter::S_PERF_LOW_IND;
        $xlsx->writeRow($s1, $r++, [
            ['v' => $st['name'],      's' => PureXlsxWriter::S_DATA_LEFT,   't' => 's'],
            ['v' => $st['matricula'], 's' => PureXlsxWriter::S_DATA_CENTER, 't' => 's'],
            ['v' => $st['ratio'],     's' => $perfStyle,                    't' => 'n'],
            ['v' => $st['hits'],      's' => PureXlsxWriter::S_KPI_VAL_IND, 't' => 'n'],
            ['v' => $st['errors'],    's' => PureXlsxWriter::S_KPI_VAL_IND, 't' => 'n'],
            ['v' => $st['duration'],  's' => PureXlsxWriter::S_DATA_CENTER, 't' => 's'],
        ], PureXlsxWriter::S_DATA_CENTER, 17);
    }

    // =========================================================================
    // ABA 2: Desempenho Individual (blocos detalhados por aluno)
    // =========================================================================
    $s2 = $xlsx->addSheet('Desempenho Individual', [28, 46, 36, 26, 22, 18, 24, 16]);
    $xlsx->setCell($s2, 1, 1, 'ESTATÍSTICA DA APLICAÇÃO', PureXlsxWriter::S_TITLE);
    $xlsx->addMerge($s2, 1, 1, 8, 1);
    $xlsx->setRowHeight($s2, 1, 24);

    $xlsx->setCell($s2, 1, 2, 'Desempenho Individual', PureXlsxWriter::S_SUBTITLE);
    $xlsx->addMerge($s2, 1, 2, 8, 2);
    $xlsx->setRowHeight($s2, 2, 16);

    $xlsx->setCell($s2, 1, 3, $subTitleContext, PureXlsxWriter::S_SUBTITLE_SUB);
    $xlsx->addMerge($s2, 1, 3, 8, 3);
    $xlsx->setRowHeight($s2, 3, 16);

    $r2 = 5;
    foreach ($students as $st) {
        $perfStyle = $st['ratio'] >= 0.60 ? PureXlsxWriter::S_PERF_OK_IND : PureXlsxWriter::S_PERF_LOW_IND;
        $xlsx->writeRow($s2, $r2++, [
            'Aluno',
            'Matrícula',
            'Desempenho',
            'Acertos',
            'Erros',
            'Tempo de realização',
            ['v' => null, 's' => PureXlsxWriter::S_TBL_HDR, 't' => 'b'],
            ['v' => null, 's' => PureXlsxWriter::S_TBL_HDR, 't' => 'b'],
        ], PureXlsxWriter::S_TBL_HDR, 19);

        $xlsx->writeRow($s2, $r2++, [
            ['v' => $st['name'],      's' => PureXlsxWriter::S_KPI_VAL_IND, 't' => 's'],
            ['v' => $st['matricula'], 's' => PureXlsxWriter::S_KPI_VAL_IND, 't' => 's'],
            ['v' => $st['ratio'],     's' => $perfStyle,                    't' => 'n'],
            ['v' => $st['hits'],      's' => PureXlsxWriter::S_KPI_VAL_IND, 't' => 'n'],
            ['v' => $st['errors'],    's' => PureXlsxWriter::S_KPI_VAL_IND, 't' => 'n'],
            ['v' => $st['duration'],  's' => PureXlsxWriter::S_KPI_VAL_IND, 't' => 's'],
            ['v' => null,             's' => PureXlsxWriter::S_KPI_VAL_IND, 't' => 'b'],
            ['v' => null,             's' => PureXlsxWriter::S_KPI_VAL_IND, 't' => 'b'],
        ], PureXlsxWriter::S_KPI_VAL_IND, 18);

        $xlsx->writeRow($s2, $r2++, [
            'Identificador',
            'Capacidade',
            'Subfunção',
            'Padrão de desempenho',
            'Conhecimento',
            'Dificuldade',
            'Marcação respondente',
            'Gabarito',
        ], PureXlsxWriter::S_SUB_TBL_HDR, 20);

        foreach ($questions as $q) {
            $qid = $q['id'];
            $mark = $st['item_marks'][$qid] ?? ['letter' => '', 'is_correct' => false];
            $markText = $mark['letter'] !== '' ? $mark['letter'] : 'Em branco';
            $markStyle = $mark['is_correct'] ? PureXlsxWriter::S_MARK_OK : PureXlsxWriter::S_MARK_ERR;

            $xlsx->writeRow($s2, $r2++, [
                ['v' => $q['identificador'],  's' => PureXlsxWriter::S_DATA_CENTER, 't' => 's'],
                ['v' => $q['capacity_label'], 's' => PureXlsxWriter::S_DATA_LEFT,   't' => 's'],
                ['v' => $q['module_name'],    's' => PureXlsxWriter::S_DATA_LEFT,   't' => 's'],
                ['v' => null,                 's' => PureXlsxWriter::S_DATA_LEFT,   't' => 'b'],
                ['v' => null,                 's' => PureXlsxWriter::S_DATA_LEFT,   't' => 'b'],
                ['v' => $q['difficulty'],     's' => PureXlsxWriter::S_DATA_CENTER, 't' => 's'],
                ['v' => $markText,            's' => $markStyle,                    't' => 's'],
                ['v' => $q['correct_letter'], 's' => PureXlsxWriter::S_DATA_CENTER, 't' => 's'],
            ], PureXlsxWriter::S_DATA_CENTER, 18);
        }
    }

    // =========================================================================
    // ABA 3: Desemp. Ind. por Registro (tabela plana 22 colunas A..V)
    // =========================================================================
    $s3 = $xlsx->addSheet('Desemp. Ind. por Registro', [
        18, 32, 12, 26, 28, 30, 24, 24, 34, 20, 15, 11, 11, 19, 18, 15, 34, 20, 18, 14, 22, 13
    ]);
    $xlsx->setCell($s3, 1, 1, 'ESTATÍSTICA DA APLICAÇÃO', PureXlsxWriter::S_TITLE);
    $xlsx->addMerge($s3, 1, 1, 22, 1);
    $xlsx->setRowHeight($s3, 1, 22);

    $xlsx->setCell($s3, 1, 2, 'Desempenho Individual', PureXlsxWriter::S_SUBTITLE);
    $xlsx->addMerge($s3, 1, 2, 22, 2);
    $xlsx->setRowHeight($s3, 2, 16);

    $xlsx->setCell($s3, 1, 3, $subTitleContext, PureXlsxWriter::S_SUBTITLE_SUB);
    $xlsx->addMerge($s3, 1, 3, 22, 3);
    $xlsx->setRowHeight($s3, 3, 15);

    $xlsx->writeRow($s3, 5, [
        'DR',
        'Escola',
        'Turno',
        'Turma',
        'Curso',
        'Avaliação',
        'Período de agendamento',
        'Período de vigência da matriz',
        'Aluno',
        'Matrícula',
        'Desempenho',
        'Acertos',
        'Erros',
        'Tempo de realização',
        'Identificador',
        'Capacidade',
        'Subfunção',
        'Padrão de desempenho',
        'Conhecimento',
        'Dificuldade',
        'Marcação respondente',
        'Gabarito',
    ], PureXlsxWriter::S_TBL_HDR, 24);

    $r3 = 6;
    foreach ($students as $st) {
        $perfStyle = $st['ratio'] >= 0.60 ? PureXlsxWriter::S_PERF_OK_IND : PureXlsxWriter::S_PERF_LOW_IND;
        foreach ($questions as $q) {
            $qid = $q['id'];
            $mark = $st['item_marks'][$qid] ?? ['letter' => '', 'is_correct' => false];
            $markText = $mark['letter'] !== '' ? $mark['letter'] : 'Em branco';
            $markStyle = $mark['is_correct'] ? PureXlsxWriter::S_MARK_OK : PureXlsxWriter::S_MARK_ERR;

            $xlsx->writeRow($s3, $r3++, [
                ['v' => $meta['regional_name'],   's' => PureXlsxWriter::S_DATA_CENTER, 't' => 's'],
                ['v' => $meta['unit_name'],       's' => PureXlsxWriter::S_DATA_CENTER, 't' => 's'],
                ['v' => null,                     's' => PureXlsxWriter::S_DATA_CENTER, 't' => 'b'],
                ['v' => $meta['class_name'],      's' => PureXlsxWriter::S_DATA_CENTER, 't' => 's'],
                ['v' => $meta['course_name'],     's' => PureXlsxWriter::S_DATA_CENTER, 't' => 's'],
                ['v' => $meta['sprint_name'],     's' => PureXlsxWriter::S_DATA_CENTER, 't' => 's'],
                ['v' => $meta['schedule_period'], 's' => PureXlsxWriter::S_DATA_CENTER, 't' => 's'],
                ['v' => $meta['matrix_period'],   's' => PureXlsxWriter::S_DATA_CENTER, 't' => 's'],
                ['v' => $st['name'],              's' => PureXlsxWriter::S_DATA_CENTER, 't' => 's'],
                ['v' => $st['matricula'],         's' => PureXlsxWriter::S_DATA_CENTER, 't' => 's'],
                ['v' => $st['ratio'],             's' => $perfStyle,                    't' => 'n'],
                ['v' => $st['hits'],              's' => PureXlsxWriter::S_DATA_CENTER, 't' => 'n'],
                ['v' => $st['errors'],            's' => PureXlsxWriter::S_DATA_CENTER, 't' => 'n'],
                ['v' => $st['duration'],          's' => PureXlsxWriter::S_DATA_CENTER, 't' => 's'],
                ['v' => $q['identificador'],      's' => PureXlsxWriter::S_DATA_CENTER, 't' => 's'],
                ['v' => $q['capacity_short'],     's' => PureXlsxWriter::S_DATA_CENTER, 't' => 's'],
                ['v' => $q['module_name'],        's' => PureXlsxWriter::S_DATA_CENTER, 't' => 's'],
                ['v' => null,                     's' => PureXlsxWriter::S_DATA_CENTER, 't' => 'b'],
                ['v' => null,                     's' => PureXlsxWriter::S_DATA_CENTER, 't' => 'b'],
                ['v' => $q['difficulty'],         's' => PureXlsxWriter::S_DATA_CENTER, 't' => 's'],
                ['v' => $markText,                's' => $markStyle,                    't' => 's'],
                ['v' => $q['correct_letter'],     's' => PureXlsxWriter::S_DATA_CENTER, 't' => 's'],
            ], PureXlsxWriter::S_DATA_CENTER, 17);
        }
    }

    return $xlsx;
}

/**
 * Gera workbook Excel "Desempenho por Competência" (3 abas nos moldes exatos do SIAC).
 */
function buildCompetencyWorkbook(array $dataset): PureXlsxWriter
{
    $xlsx = new PureXlsxWriter();
    $meta = $dataset['meta'];
    $students = $dataset['students'];
    $questions = $dataset['questions'];
    $groups = $dataset['competency_groups'];
    $respondentsCount = max(0, (int)$meta['respondents']);

    // =========================================================================
    // ABA 1: D. por Competência - Cruzamento
    // =========================================================================
    $c1 = $xlsx->addSheet('D. por Competência - Cruzamento', [38, 28, 52, 24, 20, 18]);
    appendCompetencySheetBanner($xlsx, $c1, $meta);

    $xlsx->writeRow($c1, 10, [
        'Subfunção',
        'Padrão de desempenho',
        'Capacidade',
        'Conhecimento',
        'Aproveitamento',
    ], PureXlsxWriter::S_TBL_HDR, 23);

    $r1 = 11;
    foreach ($groups as $grp) {
        $pctStyle = $grp['ratio'] >= 0.60 ? PureXlsxWriter::S_CRUZ_PCT_OK : PureXlsxWriter::S_CRUZ_PCT_LOW;
        $xlsx->writeRow($c1, $r1++, [
            ['v' => $grp['module_name'],    's' => PureXlsxWriter::S_CRUZ_TEXT, 't' => 's'],
            ['v' => null,                   's' => PureXlsxWriter::S_CRUZ_TEXT, 't' => 'b'],
            ['v' => $grp['capacity_label'], 's' => PureXlsxWriter::S_CRUZ_TEXT, 't' => 's'],
            ['v' => null,                   's' => PureXlsxWriter::S_CRUZ_TEXT, 't' => 'b'],
            ['v' => $grp['ratio'],          's' => $pctStyle,                   't' => 'n'],
        ], PureXlsxWriter::S_CRUZ_TEXT, 22);
    }

    // =========================================================================
    // ABA 2: D. por Competência - Itens
    // =========================================================================
    $c2 = $xlsx->addSheet('D. por Competência - Itens', [28, 26, 24, 18, 16, 14, 14, 14, 14, 14, 16]);
    appendCompetencySheetBanner($xlsx, $c2, $meta);

    $xlsx->writeRow($c2, 10, [
        'Identificador',
        'Dificuldade',
        'Acertos',
        'Erros',
        'Gabarito',
        'A',
        'B',
        'C',
        'D',
        'E',
        'Em branco',
    ], PureXlsxWriter::S_TBL_HDR, 23);

    $r2 = 11;
    foreach ($questions as $q) {
        $den = $respondentsCount > 0 ? $respondentsCount : 1;
        $acRatio = $respondentsCount > 0 ? round($q['hits'] / $den, 4) : 0.0;
        $erRatio = $respondentsCount > 0 ? round($q['errors'] / $den, 4) : 0.0;
        $acStyle = $acRatio >= 0.60 ? PureXlsxWriter::S_ITENS_PCT_OK : PureXlsxWriter::S_ITENS_PCT_LOW;
        $cc = $q['choice_counts'];

        $xlsx->writeRow($c2, $r2++, [
            ['v' => $q['identificador'],                                         's' => PureXlsxWriter::S_ITENS_CELL,    't' => 's'],
            ['v' => $q['difficulty'],                                            's' => PureXlsxWriter::S_ITENS_CELL,    't' => 's'],
            ['v' => $acRatio,                                                    's' => $acStyle,                        't' => 'n'],
            ['v' => $erRatio,                                                    's' => PureXlsxWriter::S_ITENS_KPI_PCT, 't' => 'n'],
            ['v' => $q['correct_letter'],                                        's' => PureXlsxWriter::S_KPI_VAL_COMP,  't' => 's'],
            ['v' => $respondentsCount > 0 ? round($cc['A'] / $den, 4) : 0.0,     's' => PureXlsxWriter::S_ITENS_PCT,     't' => 'n'],
            ['v' => $respondentsCount > 0 ? round($cc['B'] / $den, 4) : 0.0,     's' => PureXlsxWriter::S_ITENS_PCT,     't' => 'n'],
            ['v' => $respondentsCount > 0 ? round($cc['C'] / $den, 4) : 0.0,     's' => PureXlsxWriter::S_ITENS_PCT,     't' => 'n'],
            ['v' => $respondentsCount > 0 ? round($cc['D'] / $den, 4) : 0.0,     's' => PureXlsxWriter::S_ITENS_PCT,     't' => 'n'],
            ['v' => $respondentsCount > 0 ? round($cc['E'] / $den, 4) : 0.0,     's' => PureXlsxWriter::S_ITENS_PCT,     't' => 'n'],
            ['v' => $respondentsCount > 0 ? round($cc['BLANK'] / $den, 4) : 0.0, 's' => PureXlsxWriter::S_ITENS_PCT,     't' => 'n'],
        ], PureXlsxWriter::S_ITENS_CELL, 18);
    }

    // =========================================================================
    // ABA 3: D. por Competência - Detalhes
    // =========================================================================
    $c3 = $xlsx->addSheet('D. por Competência - Detalhes', [38, 34, 20, 26, 32, 20, 16, 16, 16, 16, 18]);
    appendCompetencySheetBanner($xlsx, $c3, $meta);

    $r3 = 10;
    foreach ($groups as $grp) {
        $xlsx->writeRow($c3, $r3++, [
            '(Avaliar a capacidade de) Capacidade',
            '(Para) Subfunção, Padrão de desempenho',
            '(Ao) Função',
            '(Por meio de) Conhecimento',
            'Aproveitamento',
        ], PureXlsxWriter::S_DET_COMP_HDR, 18);

        $xlsx->writeRow($c3, $r3++, [
            ['v' => $grp['capacity_label'], 's' => PureXlsxWriter::S_DET_COMP_VAL, 't' => 's'],
            ['v' => $grp['module_name'],    's' => PureXlsxWriter::S_DET_COMP_VAL, 't' => 's'],
            ['v' => null,                   's' => PureXlsxWriter::S_DET_COMP_VAL, 't' => 'b'],
            ['v' => null,                   's' => PureXlsxWriter::S_DET_COMP_VAL, 't' => 'b'],
            ['v' => $grp['ratio'],          's' => PureXlsxWriter::S_DET_COMP_PCT, 't' => 'n'],
        ], PureXlsxWriter::S_DET_COMP_VAL, 26);

        // Linha separadora em branco
        $r3++;

        foreach ($grp['questions'] as $q) {
            $den = $respondentsCount > 0 ? $respondentsCount : 1;
            $acRatio = $respondentsCount > 0 ? round($q['hits'] / $den, 4) : 0.0;
            $erRatio = $respondentsCount > 0 ? round($q['errors'] / $den, 4) : 0.0;
            $acStyle = $acRatio >= 0.60 ? PureXlsxWriter::S_DET_ITEM_OK : PureXlsxWriter::S_DET_ITEM_LOW;
            $cc = $q['choice_counts'];

            $xlsx->writeRow($c3, $r3++, [
                'IDENTIFICADOR',
                'DIFICULDADE',
                'ACERTOS',
                'ERROS',
                'GABARITO',
                'A',
                'B',
                'C',
                'D',
                'E',
                'EM BRANCO',
            ], PureXlsxWriter::S_DET_ITEM_HDR, 18);

            $xlsx->writeRow($c3, $r3++, [
                ['v' => $q['identificador'],                                         's' => PureXlsxWriter::S_DET_ITEM_HDR, 't' => 's'],
                ['v' => $q['difficulty'],                                            's' => PureXlsxWriter::S_DET_ITEM_HDR, 't' => 's'],
                ['v' => $acRatio,                                                    's' => $acStyle,                       't' => 'n'],
                ['v' => $erRatio,                                                    's' => PureXlsxWriter::S_DET_ITEM_PCT, 't' => 'n'],
                ['v' => $q['correct_letter'],                                        's' => PureXlsxWriter::S_DET_ITEM_HDR, 't' => 's'],
                ['v' => $respondentsCount > 0 ? round($cc['A'] / $den, 4) : 0.0,     's' => PureXlsxWriter::S_DET_ITEM_PCT, 't' => 'n'],
                ['v' => $respondentsCount > 0 ? round($cc['B'] / $den, 4) : 0.0,     's' => PureXlsxWriter::S_DET_ITEM_PCT, 't' => 'n'],
                ['v' => $respondentsCount > 0 ? round($cc['C'] / $den, 4) : 0.0,     's' => PureXlsxWriter::S_DET_ITEM_PCT, 't' => 'n'],
                ['v' => $respondentsCount > 0 ? round($cc['D'] / $den, 4) : 0.0,     's' => PureXlsxWriter::S_DET_ITEM_PCT, 't' => 'n'],
                ['v' => $respondentsCount > 0 ? round($cc['E'] / $den, 4) : 0.0,     's' => PureXlsxWriter::S_DET_ITEM_PCT, 't' => 'n'],
                ['v' => $respondentsCount > 0 ? round($cc['BLANK'] / $den, 4) : 0.0, 's' => PureXlsxWriter::S_DET_ITEM_PCT, 't' => 'n'],
            ], PureXlsxWriter::S_DET_ITEM_HDR, 18);

            // Linha separadora em branco
            $r3++;

            // Tabela de respostas dos estudantes nesta questão
            $xlsx->writeRow($c3, $r3, [
                'DR',
                'ESCOLA',
                'TURNO',
                'TURMA',
                'ALUNO',
                'MATRÍCULA',
                'MARCAÇÃO RESPONDENTE',
                ['v' => null, 's' => PureXlsxWriter::S_DET_STU_HDR, 't' => 'b'],
            ], PureXlsxWriter::S_DET_STU_HDR, 18);
            $xlsx->addMerge($c3, 7, $r3, 8, $r3);
            $r3++;

            $qid = $q['id'];
            foreach ($students as $st) {
                $mark = $st['item_marks'][$qid] ?? ['letter' => '', 'is_correct' => false];
                $markText = $mark['letter'] !== '' ? $mark['letter'] : 'Em branco';
                $markStyle = $mark['is_correct'] ? PureXlsxWriter::S_DET_STU_MARK_OK : PureXlsxWriter::S_DET_STU_MARK_ER;

                $xlsx->writeRow($c3, $r3, [
                    ['v' => $meta['regional_name'], 's' => PureXlsxWriter::S_DET_STU_HDR,  't' => 's'],
                    ['v' => $meta['unit_name'],     's' => PureXlsxWriter::S_DET_STU_LEFT, 't' => 's'],
                    ['v' => null,                   's' => PureXlsxWriter::S_DET_STU_HDR,  't' => 'b'],
                    ['v' => $meta['class_name'],    's' => PureXlsxWriter::S_DET_STU_HDR,  't' => 's'],
                    ['v' => $st['name'],            's' => PureXlsxWriter::S_DET_STU_LEFT, 't' => 's'],
                    ['v' => $st['matricula'],       's' => PureXlsxWriter::S_DET_STU_HDR,  't' => 's'],
                    ['v' => $markText,              's' => $markStyle,                     't' => 's'],
                    ['v' => null,                   's' => $markStyle,                     't' => 'b'],
                ], PureXlsxWriter::S_DET_STU_HDR, 17);
                $xlsx->addMerge($c3, 7, $r3, 8, $r3);
                $r3++;
            }

            // Linha separadora entre questões
            $r3++;
        }
    }

    return $xlsx;
}

if (!defined('SPRINT_EXPORT_EXCEL_LIB_ONLY')) {
    session_start();
    if (!isset($_SESSION['user_id']) || !in_array($_SESSION['user_role'] ?? '', ['admin', 'teacher'], true)) {
        header('Location: index.php');
        exit;
    }

    require_once 'config.php';
    $pdo = getPDOConnection(true);

    $sprint_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    $type = strtolower(trim((string)($_GET['type'] ?? 'individual')));
    if (!in_array($type, ['individual', 'competencia'], true)) {
        $type = 'individual';
    }

    if ($sprint_id <= 0) {
        die('ID da avaliação não fornecido.');
    }

    // Verifica permissão (Admin vê todas; Professor apenas as suas)
    $sqlSprint = "
        SELECT s.*,
               c.name AS class_name,
               co.name AS course_name,
               un.name AS unit_name,
               reg.name AS regional_name
        FROM sprints s
        JOIN classes c ON s.class_id = c.id
        LEFT JOIN courses co ON c.course_id = co.id
        LEFT JOIN units un ON c.unit_id = un.id
        LEFT JOIN regionals reg ON un.regional_id = reg.id
        WHERE s.id = ?
    ";
    $params = [$sprint_id];
    if (($_SESSION['user_role'] ?? '') !== 'admin') {
        $sqlSprint .= ' AND s.teacher_id = ?';
        $params[] = $_SESSION['user_id'];
    }
    $stmt = $pdo->prepare($sqlSprint);
    $stmt->execute($params);
    $sprint = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$sprint) {
        die('Avaliação não encontrada ou sem permissão.');
    }

    // Garante existência da tabela de capacidades do curso para leitura segura
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS course_capacities (
                id INT AUTO_INCREMENT PRIMARY KEY,
                course_id INT NOT NULL,
                capacity_code VARCHAR(50) NOT NULL,
                description TEXT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_course_cap (course_id, capacity_code)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (Exception $e) {
    }

    // Questões da Sprint com Unidade Curricular e descrição oficial da capacidade
    $stmtQ = $pdo->prepare("
        SELECT q.*,
               sq.order_num,
               m.name AS module_name,
               co_m.name AS module_course_name,
               COALESCE(cc.description, mc.description) AS capacity_desc
        FROM sprint_questions sq
        JOIN questions q ON sq.question_id = q.id
        LEFT JOIN modules m ON q.module_id = m.id
        LEFT JOIN courses co_m ON m.course_id = co_m.id
        LEFT JOIN course_capacities cc ON cc.course_id = m.course_id AND cc.capacity_code = q.capacity
        LEFT JOIN module_capacities mc ON mc.module_id = q.module_id AND mc.capacity_code = q.capacity
        WHERE sq.sprint_id = ?
        ORDER BY sq.order_num ASC, q.id ASC
    ");
    $stmtQ->execute([$sprint_id]);
    $questions = $stmtQ->fetchAll(PDO::FETCH_ASSOC);

    // Alternativas em ordem fixa de exibição (ORDER BY id ASC -> A, B, C, D, E)
    $optionsByQ = [];
    if (!empty($questions)) {
        $qIds = array_column($questions, 'id');
        $placeholders = implode(',', array_fill(0, count($qIds), '?'));
        $stmtOpt = $pdo->prepare("
            SELECT id, question_id, is_correct
            FROM question_options
            WHERE question_id IN ($placeholders)
            ORDER BY id ASC
        ");
        $stmtOpt->execute($qIds);
        foreach ($stmtOpt->fetchAll(PDO::FETCH_ASSOC) as $opt) {
            $optionsByQ[(int)$opt['question_id']][] = $opt;
        }
    }

    // Somente alunos que responderam (possuem tentativa concluída ou ao menos 1 resposta registrada)
    $stmtAtt = $pdo->prepare("
        SELECT a.id,
               a.student_id,
               a.started_at,
               a.completed_at,
               u.name AS student_name,
               u.email AS student_email,
               (SELECT COUNT(*) FROM student_answers sa WHERE sa.sprint_id = a.sprint_id AND sa.student_id = a.student_id) AS answers_count
        FROM sprint_attempts a
        JOIN users u ON a.student_id = u.id
        WHERE a.sprint_id = ?
          AND (
              a.completed_at IS NOT NULL
              OR EXISTS (
                  SELECT 1 FROM student_answers sa
                  WHERE sa.sprint_id = a.sprint_id AND sa.student_id = a.student_id
              )
          )
        ORDER BY (a.completed_at IS NOT NULL) DESC, a.id DESC
    ");
    $stmtAtt->execute([$sprint_id]);
    $attempts = [];
    $seenStudents = [];
    foreach ($stmtAtt->fetchAll(PDO::FETCH_ASSOC) as $att) {
        $sid = (int)$att['student_id'];
        if (isset($seenStudents[$sid])) {
            continue;
        }
        $seenStudents[$sid] = true;
        $attempts[] = $att;
    }

    if (empty($attempts)) {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"><title>Exportação Excel</title>'
            . '<style>body{font-family:sans-serif;background:#f8fafc;color:#1e293b;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;}'
            . '.box{background:#fff;padding:32px;border-radius:16px;box-shadow:0 4px 20px rgba(0,0,0,.08);max-width:440px;text-align:center;}'
            . 'a{display:inline-block;margin-top:16px;padding:10px 20px;background:#004b8d;color:#fff;text-decoration:none;border-radius:10px;font-weight:bold;}</style>'
            . '</head><body><div class="box"><h2>Nenhum aluno respondente</h2>'
            . '<p>Esta avaliação ainda não possui respostas registradas para exportar no padrão SIAC.</p>'
            . '<a href="sprint_report.php?id=' . (int)$sprint_id . '">Voltar ao relatório</a></div></body></html>';
        exit;
    }

    // Todas as respostas registradas desta Sprint
    $stmtAns = $pdo->prepare("
        SELECT student_id, question_id, selected_option_id, is_correct
        FROM student_answers
        WHERE sprint_id = ?
        ORDER BY id ASC
    ");
    $stmtAns->execute([$sprint_id]);
    $rawAnswers = $stmtAns->fetchAll(PDO::FETCH_ASSOC);

    $dataset = buildSiacReportDataset($sprint, $questions, $optionsByQ, $attempts, $rawAnswers);
    $workbook = ($type === 'competencia')
        ? buildCompetencyWorkbook($dataset)
        : buildIndividualWorkbook($dataset);

    $binary = $workbook->toBinary();

    $rawName = (string)$sprint['name'];
    $asciiName = function_exists('iconv') ? @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $rawName) : false;
    if (!is_string($asciiName) || $asciiName === '') {
        $asciiName = strtr($rawName, [
            'á' => 'a', 'à' => 'a', 'ã' => 'a', 'â' => 'a', 'é' => 'e', 'ê' => 'e',
            'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ç' => 'c',
            'Á' => 'A', 'À' => 'A', 'Ã' => 'A', 'Â' => 'A', 'É' => 'E', 'Ê' => 'E',
            'Í' => 'I', 'Ó' => 'O', 'Ô' => 'O', 'Õ' => 'O', 'Ú' => 'U', 'Ç' => 'C',
        ]);
    }
    $slug = preg_replace('/[^A-Za-z0-9_\-]+/', '_', $asciiName ?: 'Avaliacao');
    $slug = trim(preg_replace('/_+/', '_', (string)$slug), '_');
    $prefix = ($type === 'competencia') ? 'Desempenho_por_Competencia' : 'Desempenho_Individual';
    $filename = $prefix . '_' . ($slug !== '' ? $slug : ('Sprint_' . $sprint_id)) . '.xlsx';

    while (ob_get_level() > 0) {
        @ob_end_clean();
    }

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($binary));
    header('Cache-Control: max-age=0, no-cache, must-revalidate');
    header('Pragma: public');

    echo $binary;
    exit;
}
