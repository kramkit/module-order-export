# CSV, TSV and TXT encodings

Choose **Character encoding** in the file settings. Keep UTF-8 unless the receiving system requires another encoding. Use the actual sample to test the transfer. Spreadsheet software can guess a different encoding when opening a file directly. Specify the same character set during import.

| Encoding | Typical use | Byte order mark |
| --- | --- | --- |
| UTF-8 | General exchange and multilingual data | Optional |
| UTF-16 little endian | Importers expecting UTF-16LE text | Optional |
| Windows-1252 | Western European Windows software | No |
| Windows-1250 | Central European Windows software | No |
| Windows-1251 | Legacy Cyrillic data feeds | No |
| ISO-8859-1 | Latin-1 feeds | No |
| ISO-8859-15 | Latin-9 feeds with euro signs | No |
| Shift JIS | Japanese text importers | No |

The preview decodes the sample as text. A split archive records its encoding and byte order mark setting in `manifest.json`. Every part has its own optional mark and SHA-256 checksum. Fixed-width profiles keep UTF-8 byte widths. JSON, JSONL, XML and document templates keep UTF-8.

The writer formats the data first. PHP iconv then converts each delimited part in bounded chunks and checks that converting it back preserves the original bytes. There is no transliteration. A character that cannot be represented stops generation before delivery. A short sample can succeed even when a later row fails. Switch to UTF-8 or correct the source data. Allow private disk space for both the UTF-8 part and its converted replacement during this step.
