<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model\Output;

final class Writer
{
    private string $buffer = '';

    public static function extension(array $profile): string
    {
        return match ($profile['format']) {
            'twig', 'xslt' => $profile['template_extension'],
            'fixed' => 'txt',
            'excelxml' => 'xml',
            default => $profile['format']
        };
    }

    public function write(string $path, array $profile, iterable $rows): int
    {
        if (!str_starts_with($path, '/') || file_exists($path)) {
            throw new \RuntimeException('Output must be a fresh absolute path.');
        }
        $this->buffer = '';
        $format = $profile['format'] ?? '';
        if (in_array($format, ['twig', 'xslt'], true)) {
            return TemplateOutput::write($path, $profile, $rows);
        }
        if (!in_array($format, ['csv', 'tsv', 'txt', 'xml', 'json', 'jsonl', 'xlsx', 'ods', 'excelxml', 'fixed'], true)) {
            throw new \InvalidArgumentException('Unsupported output format.');
        }
        $delimiter = $format === 'tsv' ? "\t" : ($profile['delimiter'] ?? ',');
        if (!is_string($delimiter) || strlen($delimiter) !== 1 || ord($delimiter) > 127 || in_array($delimiter, ["\r", "\n", '"', "\0"], true)) {
            throw new \InvalidArgumentException('Invalid delimiter.');
        }
        $labels = array_map(static fn (array $column): string => $column['label'], $profile['columns']);
        if (in_array($format, ['json', 'jsonl'], true) && count(array_unique($labels, SORT_STRING)) !== count($labels)) {
            throw new \InvalidArgumentException('JSON column labels must be unique.');
        }
        if (isset($profile['lines'])) {
            $profile['_line_schema'] = $this->lineSchema($profile['lines'], $labels, $format, 2);
        }
        if ($format === 'fixed') {
            foreach ($profile['columns'] as $column) {
                if (!is_int($column['width'] ?? null) || $column['width'] < 1 || $column['width'] > 4096 || !in_array($column['align'] ?? null, ['left', 'right'], true)) {
                    throw new \InvalidArgumentException('Invalid fixed-width column.');
                }
            }
        }
        $handle = @fopen($path, 'x+b');
        if ($handle === false) {
            throw new \RuntimeException('Cannot create output file.');
        }
        $temporary = null;
        $csv = null;
        try {
            if (in_array($format, ['csv', 'tsv', 'txt'], true)) {
                $csv = fopen('php://temp/maxmemory:1048576', 'w+b');
                if ($csv === false) {
                    throw new \RuntimeException('Cannot create CSV buffer.');
                }
                $profile['_csv'] = $csv;
            }
            $archive = in_array($format, ['xlsx', 'ods'], true);
            if ($archive) {
                $temporary = tempnam(dirname($path), '.export-');
                if ($temporary === false) {
                    throw new \RuntimeException('Cannot create temporary file.');
                }
                $stream = fopen($temporary, 'w+b');
                if ($stream === false) {
                    throw new \RuntimeException('Cannot open temporary file.');
                }
            } else {
                $stream = $handle;
            }
            try {
                $this->start($stream, $format, $profile);
                if (($profile['header'] ?? false) && in_array($format, ['csv', 'tsv', 'txt', 'xlsx', 'ods', 'excelxml', 'fixed'], true)) {
                    $this->row($stream, $format, $labels, $labels, $profile, $delimiter, 0);
                }
                if (($profile['workers'] ?? 1) > 1) {
                    if ($csv) {
                        $this->drainCsv($csv, $stream);
                    }
                    $this->flushBuffer($stream);
                    $count = $this->parallel($stream, $profile, $rows);
                } else {
                    $count = $this->body($stream, $profile, $rows, 0);
                }
                if ($csv) {
                    $this->drainCsv($csv, $stream);
                }
                $this->end($stream, $format, $profile);
                $this->flushBuffer($stream);
                if (!fflush($stream)) {
                    throw new \RuntimeException('Cannot flush output.');
                }
            } finally {
                if ($archive) {
                    fclose($stream);
                }
            }
            if ($archive) {
                fclose($handle);
                $handle = null;
                $this->archive($path, $temporary, $format);
            }
            if (is_resource($handle) && !fclose($handle)) {
                throw new \RuntimeException('Cannot close output.');
            }
            return $count;
        } catch (\Throwable $e) {
            if (is_resource($handle)) {
                fclose($handle);
            }
            @unlink($path);
            throw $e;
        } finally {
            $this->buffer = '';
            if (is_resource($csv)) {
                fclose($csv);
            }
            if (is_string($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /** Encode only data rows. The coordinator owns envelopes, headers, archive files and row numbers. */
    public function fragment($stream, array $profile, array $rows, int $offset): void
    {
        $csv = null;
        if (isset($profile['lines'])) {
            $profile['_line_schema'] = $this->lineSchema(
                $profile['lines'],
                array_column($profile['columns'], 'label'),
                $profile['format'],
                2
            );
        }
        if (in_array($profile['format'], ['csv', 'tsv', 'txt'], true)) {
            $csv = fopen('php://memory', 'w+b');
            $profile['_csv'] = $csv;
        }
        try {
            $this->body($stream, $profile, $rows, $offset);
            if ($csv) {
                $this->drainCsv($csv, $stream);
            }
            $this->flushBuffer($stream);
        } finally {
            if ($csv) {
                fclose($csv);
            }
        }
    }

    private function body($stream, array $profile, iterable $rows, int $offset): int
    {
        $format = $profile['format'];
        $labels = array_column($profile['columns'], 'label');
        $schema = $profile['_line_schema'] ?? null;
        $delimiter = $format === 'tsv' ? "\t" : ($profile['delimiter'] ?? ',');
        $count = 0;
        foreach ($rows as $row) {
            if (!is_array($row) || !array_is_list($row) || count($row) !== count($labels) + ($schema !== null ? 1 : 0)) {
                throw new \UnexpectedValueException('Row does not match columns.');
            }
            if ($schema !== null) {
                $lineRows = array_pop($row);
                $this->validateLines($lineRows, $schema);
                $profile['_line_rows'] = $lineRows;
            }
            foreach ($row as $value) {
                if (!is_string($value)) {
                    throw new \UnexpectedValueException('Row values must be strings.');
                }
            }
            $this->row($stream, $format, $row, $labels, $profile, $delimiter, $offset + $count + 1);
            ++$count;
        }
        return $count;
    }

    private function lineSchema(mixed $lines, array $parentLabels, string $format, int $depth): array
    {
        if (
            $depth === 0 || !in_array($format, ['json', 'jsonl', 'xml'], true) || !is_array($lines)
            || !is_string($lines['key'] ?? null) || !is_string($lines['row'] ?? null)
            || !is_array($lines['columns'] ?? null) || !array_is_list($lines['columns'])
        ) {
            throw new \InvalidArgumentException('Invalid line configuration.');
        }
        $labels = array_map(static fn (array $column): string => $column['label'], $lines['columns']);
        $key = $lines['key'];
        $row = $lines['row'];
        if ($format === 'xml') {
            if (!$this->name($key) || !$this->name($row)) {
                throw new \InvalidArgumentException('Invalid XML line element name.');
            }
        } elseif (in_array($key, $parentLabels, true) || count(array_unique($labels, SORT_STRING)) !== count($labels)) {
            throw new \InvalidArgumentException('JSON labels must be unique.');
        }
        $detail = isset($lines['lines']) ? $this->lineSchema($lines['lines'], $labels, $format, $depth - 1) : null;
        return compact('key', 'row', 'labels', 'detail');
    }

    private function validateLines(mixed $rows, array $schema): void
    {
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new \UnexpectedValueException('Invalid line rows.');
        }
        $detail = $schema['detail'];
        $width = count($schema['labels']) + ($detail !== null ? 1 : 0);
        foreach ($rows as $values) {
            if (!is_array($values) || !array_is_list($values) || count($values) !== $width) {
                throw new \UnexpectedValueException('Line row does not match columns.');
            }
            if ($detail !== null) {
                $this->validateLines(array_pop($values), $detail);
            }
            foreach ($values as $value) {
                if (!is_string($value)) {
                    throw new \UnexpectedValueException('Line values must be strings.');
                }
            }
        }
    }

    private function fragmentLines(array $lines): array
    {
        $settings = [
            'key' => $lines['key'],
            'row' => $lines['row'],
            'columns' => array_map(static fn ($column) => ['label' => $column['label']], $lines['columns']),
        ];
        if (isset($lines['lines'])) {
            $settings['lines'] = $this->fragmentLines($lines['lines']);
        }
        return $settings;
    }

    private function parallel($stream, array $profile, iterable $rows): int
    {
        // Only serialization settings and projected values are transferred. Never copy a Magento connection.
        $settings = array_intersect_key($profile, array_flip([
            'format', 'header', 'delimiter', 'safe_csv', 'xml_row'
        ]));
        $settings['columns'] = array_map(static fn ($c) => array_intersect_key(
            $c,
            ['label' => true, 'width' => true, 'align' => true]
        ), $profile['columns']);
        if (isset($profile['lines'])) {
            $settings['lines'] = $this->fragmentLines($profile['lines']);
        }
        $blocks = new EncoderPool('fragment', $profile['workers']);
        $settingsJson = json_encode($settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $send = static function (array $block, int $offset) use ($blocks, $settingsJson, $stream) {
            $packet = '{"profile":' . $settingsJson . ',"offset":' . $offset . ',"rows":[' . implode(',', $block) . ']}';
            $blocks->submit($packet, static fn (EncoderProcess $worker) => $worker->copyTo($stream));
        };
        $offset = $bytes = 0;
        $block = [];
        try {
            foreach ($rows as $row) {
                $encoded = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $size = strlen($encoded) + 32 * count($row);
                if ($block && (count($block) === 4096 || $bytes + $size > 2097152)) {
                    $send($block, $offset);
                    $offset += count($block);
                    $block = [];
                    $bytes = 0;
                }
                $block[] = $encoded;
                $bytes += $size;
            }
            if ($block) {
                if ($offset === 0) {
                    // A small part has no independent work for a second process.
                    $values = (static function () use ($block) {
                        foreach ($block as $json) {
                            yield json_decode($json, true, 16, JSON_THROW_ON_ERROR);
                        }
                    })();
                    return $this->body($stream, $profile, $values, 0);
                }
                $send($block, $offset);
                $offset += count($block);
            }
            $blocks->finish();
            return $offset;
        } finally {
            $blocks->close();
        }
    }

    /** Reuse one stream for the entire part. Flush the optional BOM before the first block. */
    private function drainCsv($buffer, $stream): void
    {
        $this->flushBuffer($stream);
        $bytes = ftell($buffer);
        if (
            $bytes === false || !rewind($buffer) || stream_copy_to_stream($buffer, $stream) !== $bytes
            || !ftruncate($buffer, 0) || !rewind($buffer)
        ) {
            throw new \RuntimeException('Cannot write CSV block.');
        }
    }

    private function put($stream, string $text): void
    {
        $this->buffer .= $text;
        if (strlen($this->buffer) >= 65536) {
            $this->flushBuffer($stream);
        }
    }

    private function flushBuffer($stream): void
    {
        $text = $this->buffer;
        $this->buffer = '';
        $length = strlen($text);
        for ($offset = 0; $offset < $length;) {
            $written = fwrite($stream, substr($text, $offset));
            if ($written === false || $written === 0) {
                throw new \RuntimeException('Cannot write output.');
            }
            $offset += $written;
        }
    }

    private function xml(string $text): string
    {
        if (!preg_match('//u', $text)) {
            throw new \UnexpectedValueException('Invalid UTF-8.');
        }
        $text = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text);
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function xmlField(string $label, string $value): string
    {
        return $this->name($label)
            ? '<' . $label . '>' . $this->xml($value) . '</' . $label . '>'
            : '<field name="' . $this->xml($label) . '">' . $this->xml($value) . '</field>';
    }

    private function xmlLines(array $rows, array $schema): string
    {
        ['key' => $key, 'row' => $row, 'labels' => $labels, 'detail' => $detail] = $schema;
        $result = "<$key>";
        foreach ($rows as $values) {
            $result .= "<$row>";
            foreach ($labels as $i => $label) {
                $result .= $this->xmlField($label, $values[$i]);
            }
            if ($detail !== null) {
                $result .= $this->xmlLines($values[array_key_last($values)], $detail);
            }
            $result .= "</$row>";
        }
        return $result . "</$key>";
    }

    private function jsonLines(array $rows, array $schema): array
    {
        ['labels' => $labels, 'detail' => $detail] = $schema;
        $items = [];
        foreach ($rows as $values) {
            $item = new \stdClass();
            foreach ($labels as $i => $label) {
                $item->{$label} = $values[$i];
            }
            if ($detail !== null) {
                $item->{$detail['key']} = $this->jsonLines($values[array_key_last($values)], $detail);
            }
            $items[] = $item;
        }
        return $items;
    }

    private function odfText(string $text): string
    {
        $parts = preg_split('/( +|\t|\r\n|\r|\n)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            throw new \UnexpectedValueException('Invalid UTF-8.');
        }
        $result = '';
        foreach ($parts as $part) {
            if ($part !== '' && $part[0] === ' ') {
                $result .= '<text:s text:c="' . strlen($part) . '"/>';
            } elseif ($part === "\t") {
                $result .= '<text:tab/>';
            } elseif ($part === "\r" || $part === "\n" || $part === "\r\n") {
                $result .= '<text:line-break/>';
            } else {
                $result .= $this->xml($part);
            }
        }
        return $result;
    }

    private function name(string $name): bool
    {
        return (bool) preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*$/D', $name) && !str_starts_with(strtolower($name), 'xml');
    }

    private function start($s, string $f, array $p): void
    {
        if (($p['bom'] ?? false) && in_array($f, ['csv', 'tsv', 'txt', 'fixed'], true)) {
            $this->put($s, "\xEF\xBB\xBF");
        }
        if ($f === 'json') {
            $this->put($s, '[');
        }
        if ($f === 'xml') {
            $root = $p['xml_root'] ?? 'orders';
            $row = $p['xml_row'] ?? 'order';
            if (!$this->name($root) || !$this->name($row)) {
                throw new \InvalidArgumentException('Invalid XML element name.');
            }
            $this->put($s, "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<$root>");
        }
        if ($f === 'excelxml') {
            $this->put($s, '<?xml version="1.0" encoding="UTF-8"?><Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet"><Worksheet ss:Name="Export"><Table>');
        }
        if ($f === 'xlsx') {
            $this->put($s, '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>');
        }
        if ($f === 'ods') {
            $this->put($s, '<?xml version="1.0" encoding="UTF-8"?><office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" office:version="1.2"><office:body><office:spreadsheet><table:table table:name="Export">');
        }
    }

    private function row($s, string $f, array $values, array $labels, array $p, string $delimiter, int $number): void
    {
        if (in_array($f, ['xlsx', 'excelxml'], true)) {
            $rowNumber = $number + (($p['header'] ?? false) ? 1 : 0);
            $maxRows = $f === 'xlsx' ? 1048576 : 65536;
            $maxColumns = $f === 'xlsx' ? 16384 : 256;
            if ($rowNumber > $maxRows || count($values) > $maxColumns) {
                throw new \UnexpectedValueException('Spreadsheet row or column limit exceeded.');
            }
            foreach ($values as $value) {
                // Valid UTF-8 needs at most one UTF-16 code unit per source byte.
                if (strlen($value) > 32767 && strlen(mb_convert_encoding($value, 'UTF-16LE', 'UTF-8')) > 65534) {
                    throw new \UnexpectedValueException('Spreadsheet cell text exceeds 32767 UTF-16 units.');
                }
            }
        }
        if ($f === 'fixed') {
            $result = '';
            foreach ($values as $i => $value) {
                $width = $p['columns'][$i]['width'];
                if (!preg_match('//u', $value) || strpbrk($value, "\r\n") !== false || strlen($value) > $width) {
                    throw new \UnexpectedValueException('Invalid fixed-width value.');
                }
                $result .= str_pad($value, $width, ' ', $p['columns'][$i]['align'] === 'right' ? STR_PAD_LEFT : STR_PAD_RIGHT);
            }
            $this->put($s, $result . "\r\n");
        } elseif (in_array($f, ['csv', 'tsv', 'txt'], true)) {
            if ($p['safe_csv'] ?? false) {
                $values = array_map(static fn (string $v): string => preg_match('/^(?:[\x00-\x20]*[=+@\-\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]|[\x00-\x20]*[\t\r\n])/u', $v) ? "'" . $v : $v, $values);
            }
            $buffer = $p['_csv'];
            $start = ftell($buffer);
            $written = fputcsv($buffer, $values, $delimiter, '"', '', "\r\n");
            if ($start === false || $written === false || $written < 2) {
                throw new \RuntimeException('Cannot encode CSV row.');
            }
            if ($start + $written >= 65536) {
                $this->drainCsv($buffer, $s);
            }
        } elseif ($f === 'json' || $f === 'jsonl') {
            $object = new \stdClass();
            foreach ($labels as $i => $label) {
                $object->{$label} = $values[$i];
            }
            if (isset($p['_line_schema'])) {
                $schema = $p['_line_schema'];
                $object->{$schema['key']} = $this->jsonLines($p['_line_rows'], $schema);
            }
            $encoded = json_encode($object, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $this->put($s, ($f === 'json' && $number > 1 ? ',' : '') . $encoded . ($f === 'jsonl' ? "\n" : ''));
        } elseif ($f === 'xml') {
            $row = $p['xml_row'] ?? 'order';
            $result = "\n<$row>";
            foreach ($values as $i => $value) {
                $result .= $this->xmlField($labels[$i], $value);
            }
            if (isset($p['_line_schema'])) {
                $result .= $this->xmlLines($p['_line_rows'], $p['_line_schema']);
            }
            $this->put($s, $result . "</$row>");
        } elseif ($f === 'xlsx') {
            $this->put($s, '<row>');
            foreach ($values as $v) {
                $this->put($s, '<c t="inlineStr"><is><t xml:space="preserve">' . $this->xml($v) . '</t></is></c>');
            }
            $this->put($s, '</row>');
        } elseif ($f === 'ods') {
            $this->put($s, '<table:table-row>');
            foreach ($values as $v) {
                $this->put($s, '<table:table-cell office:value-type="string"><text:p>' . $this->odfText($v) . '</text:p></table:table-cell>');
            }
            $this->put($s, '</table:table-row>');
        } else {
            $this->put($s, '<Row>');
            foreach ($values as $v) {
                $this->put($s, '<Cell><Data ss:Type="String">' . $this->xml($v) . '</Data></Cell>');
            }
            $this->put($s, '</Row>');
        }
    }

    private function end($s, string $f, array $p): void
    {
        $tail = match ($f) {
            'json' => ']', 'xml' => '</' . ($p['xml_root'] ?? 'orders') . '>',
            'excelxml' => '</Table></Worksheet></Workbook>', 'xlsx' => '</sheetData></worksheet>',
            'ods' => '</table:table></office:spreadsheet></office:body></office:document-content>', default => ''
        };
        $this->put($s, $tail);
    }

    private function archive(string $path, string $temporary, string $format): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Cannot create archive.');
        }
        try {
            if ($format === 'xlsx') {
                $files = [
                    '[Content_Types].xml' => '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
                    '_rels/.rels' => '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
                    'xl/workbook.xml' => '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Export" sheetId="1" r:id="rId1"/></sheets></workbook>',
                    'xl/_rels/workbook.xml.rels' => '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>'
                ];
                $entry = 'xl/worksheets/sheet1.xml';
            } else {
                $files = ['mimetype' => 'application/vnd.oasis.opendocument.spreadsheet', 'META-INF/manifest.xml' => '<?xml version="1.0" encoding="UTF-8"?><manifest:manifest xmlns:manifest="urn:oasis:names:tc:opendocument:xmlns:manifest:1.0" manifest:version="1.2"><manifest:file-entry manifest:full-path="/" manifest:media-type="application/vnd.oasis.opendocument.spreadsheet"/><manifest:file-entry manifest:full-path="content.xml" manifest:media-type="text/xml"/></manifest:manifest>'];
                $entry = 'content.xml';
            }
            foreach ($files as $name => $content) {
                if (!$zip->addFromString($name, $content)) {
                    throw new \RuntimeException('Cannot add archive entry.');
                }
            }
            if ($format === 'ods' && !$zip->setCompressionName('mimetype', \ZipArchive::CM_STORE)) {
                throw new \RuntimeException('Cannot store MIME type.');
            }
            if (!$zip->addFile($temporary, $entry)) {
                throw new \RuntimeException('Cannot add spreadsheet data.');
            }
        } catch (\Throwable $e) {
            $zip->close();
            throw $e;
        }
        if (!$zip->close()) {
            throw new \RuntimeException('Cannot finish archive.');
        }
    }
}
