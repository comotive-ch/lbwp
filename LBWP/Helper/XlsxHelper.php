<?php

namespace LBWP\Helper;

use LBWP\Util\File;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Helper to use PhpSpreadsheet for common tasks
 * @package LBWP\Helper
 * @author Michael Sebel <michael@comotive.ch>
 */
class XlsxHelper
{
  /**
   * @var Spreadsheet
   */
  protected $file = null;

  /**
   * @param $filename
   * @return void
   * @throws \PhpOffice\PhpSpreadsheet\Reader\Exception
   */
  public function read($filename)
  {
    require_once ABSPATH . '/wp-content/plugins/lbwp/resources/libraries/phpspreadsheet/vendor/autoload.php';
    $reader = IOFactory::createReader('Xlsx');
    $this->file = $reader->load($filename);
  }

  /**
   * @param int|string $index index or name of sheet
   * @param bool $trim
   * @param bool $skipFirst
   * @return array
   */
  public function getSheetData($index, $trim = false, $filter = false, $skipFirst = false)
  {
    $data = $this->file->getSheet($index)->toArray();
    if ($skipFirst) {
      // Remove first row and reindex to be starting at 0
      unset($data[0]);
      $data = array_values($data);
    }

    if ($trim) {
      foreach ($data as $key => $value) {
        $data[$key] = array_map('trim', $value);
      }
    }

    if ($filter) {
      $data = array_filter($data);
      foreach ($data as $key => $value) {
        if (strlen(implode('', $value)) == 0) {
          unset($data[$key]);
        }
      }
      $data = array_values($data);
    }

    return $data;
  }

  /**
   * Generate an XLSX file from a plain PHP array and stream it as a browser download.
   * @param array  $headers Column header labels for the first row
   * @param array  $rows    Two-dimensional array of data rows
   * @param string $filename Suggested download filename including .xlsx extension
   * @param bool   $asText  Write every cell as text, so values like SKUs keep leading zeros and long digits on re-import
   * @return void
   */
  public static function downloadFromArray(array $headers, array $rows, string $filename, bool $asText = false): void
  {
    require_once ABSPATH . '/wp-content/plugins/lbwp/resources/libraries/phpspreadsheet/vendor/autoload.php';

    $spreadsheet = new Spreadsheet();
    $sheet       = $spreadsheet->getActiveSheet();

    if ($asText) {
      self::writeRowsAsText($sheet, array_merge([$headers], $rows));
    } else {
      $sheet->fromArray([$headers], null, 'A1');
      if (!empty($rows)) {
        $sheet->fromArray($rows, null, 'A2');
      }
    }

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: max-age=0');

    $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
    $writer->save('php://output');
    exit;
  }

  /**
   * Write rows starting at A1 with every cell explicitly typed as string.
   * @param Worksheet $sheet target worksheet
   * @param array $rows two-dimensional array of rows, including the header row
   * @return void
   */
  protected static function writeRowsAsText(Worksheet $sheet, array $rows): void
  {
    foreach (array_values($rows) as $rowIndex => $row) {
      foreach (array_values($row) as $colIndex => $value) {
        if ($value === null || $value === '') {
          continue;
        }
        $sheet->setCellValueExplicitByColumnAndRow($colIndex + 1, $rowIndex + 1, (string)$value, DataType::TYPE_STRING);
      }
    }
  }

  /**
   * @param string $pointer name of file in $_FILES
   * @return false|string path to moved file
   */
  public function prepareFile($pointer)
  {
    $result = false;
    $file = $_FILES[$pointer];
    if ($file['error'] == 0 && is_readable($file['tmp_name'])) {
      $fileName = sanitize_file_name(basename($file['name']));
      // Only spreadsheet files may be moved into the upload folder
      $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
      if (!in_array($extension, ['xlsx', 'xls', 'csv', 'ods'], true)) {
        return false;
      }

      $folder = File::getNewUploadFolder();
      $result = $folder . $fileName;
      move_uploaded_file($file['tmp_name'], $result);
    }

    return $result;
  }
} 