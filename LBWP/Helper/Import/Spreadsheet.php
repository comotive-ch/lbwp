<?php

namespace LBWP\Helper\Import;

use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Reads tabular files (CSV, XLSX, XLS, ODS) into trimmed UTF-8 string rows, regardless of encoding and delimiter
 * @package LBWP\Helper\Import
 * @author Michael Sebel <michael@comotive.ch>
 */
class Spreadsheet
{
  const string ZIP_MAGIC = "PK\x03\x04";
  const string OLE_MAGIC = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";
  const string UTF8_BOM = "\xEF\xBB\xBF";
  const string UTF16LE_BOM = "\xFF\xFE";
  const string UTF16BE_BOM = "\xFE\xFF";
  const array WORKBOOK_READERS = ['Xlsx', 'Xls', 'Ods'];

  /**
   * Reads a file into rows, detecting workbooks by content so the file name or extension doesn't matter
   * @param string $path the local file path
   * @return array list of rows, each a list of strings, empty rows removed
   */
  public static function readRows(string $path): array
  {
    $head = (string) file_get_contents($path, false, null, 0, 8);
    if (str_starts_with($head, self::ZIP_MAGIC) || $head === self::OLE_MAGIC) {
      $rows = self::readWorkbook($path);
    } else {
      $rows = self::readCsv((string) file_get_contents($path));
    }

    return self::normalizeRows($rows);
  }

  /**
   * @param string $path the workbook file
   * @return array raw rows of the active sheet, formatted as the user sees them
   */
  protected static function readWorkbook(string $path): array
  {
    require_once ABSPATH . '/wp-content/plugins/lbwp/resources/libraries/phpspreadsheet/vendor/autoload.php';
    $spreadsheet = IOFactory::load($path, 0, self::WORKBOOK_READERS);
    return $spreadsheet->getActiveSheet()->toArray('', true, true, false);
  }

  /**
   * @param string $raw the raw csv content in any encoding
   * @return array raw rows
   */
  protected static function readCsv(string $raw): array
  {
    $raw = str_replace(["\r\n", "\r"], "\n", self::toUtf8($raw));
    $delimiter = Csv::guessDelimiter($raw, true);

    $stream = fopen('php://temp', 'r+');
    fwrite($stream, $raw);
    rewind($stream);
    $rows = [];
    while (($row = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
      $rows[] = $row;
    }
    fclose($stream);

    return $rows;
  }

  /**
   * Converts text to UTF-8 using BOMs, then a validity check, then a byte heuristic for legacy single-byte encodings
   * @param string $raw the raw text
   * @return string UTF-8 text without BOM
   */
  public static function toUtf8(string $raw): string
  {
    if (str_starts_with($raw, self::UTF8_BOM)) {
      return substr($raw, 3);
    }
    if (str_starts_with($raw, self::UTF16LE_BOM)) {
      return mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE');
    }
    if (str_starts_with($raw, self::UTF16BE_BOM)) {
      return mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE');
    }
    $utf16 = self::guessBomlessUtf16($raw);
    if ($utf16 !== '') {
      return mb_convert_encoding($raw, 'UTF-8', $utf16);
    }
    if (mb_check_encoding($raw, 'UTF-8')) {
      return $raw;
    }

    // Umlauts are 0xC0-0xFF in Windows-1252 but 0x80-0x9F in Mac Roman (old Excel "CSV (Macintosh)" exports)
    $high = preg_match_all('/[\xC0-\xFF]/', $raw);
    $control = preg_match_all('/[\x80-\x9F]/', $raw);
    if ($control > $high) {
      $converted = iconv('MACINTOSH', 'UTF-8//IGNORE', $raw);
      if ($converted !== false) {
        return $converted;
      }
    }

    return mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
  }

  /**
   * @param string $raw the raw text
   * @return string UTF-16LE or UTF-16BE if the text looks like BOM-less UTF-16, empty string otherwise
   */
  protected static function guessBomlessUtf16(string $raw): string
  {
    $sample = substr($raw, 0, 1000);
    $length = strlen($sample);
    if ($length < 4 || substr_count($sample, "\0") < $length / 3) {
      return '';
    }

    return $sample[0] === "\0" ? 'UTF-16BE' : 'UTF-16LE';
  }

  /**
   * @param array $rows raw rows
   * @return array rows of trimmed strings, rows without any value removed
   */
  protected static function normalizeRows(array $rows): array
  {
    $normalized = [];
    foreach ($rows as $row) {
      $cells = array_map(fn($cell) => (string) preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', (string) $cell), array_values((array) $row));
      if (implode('', $cells) !== '') {
        $normalized[] = $cells;
      }
    }

    return $normalized;
  }
}
