<?php

namespace LBWP\Helper\Document;

/**
 * Ghostscript Console Wrapper class
 * @package LBWP\Helper\Document
 * @author Michael Sebel <michael@comotive.ch
 */
class Ghostscript
{
  /**
   * Saves an image of the given pdf's page into $output path
   * @param $output
   * @param $input
   * @param int $quality
   * @param int $res
   * @param int $page
   * @return string the output file name for convenience
   */
  public static function generateImageFromPdf($output, $input, $quality = 95, $res = 150, $page = 1)
  {
    exec('gs' .
      ' -sDEVICE=jpeg' .
      ' -sOutputFile=' . escapeshellarg($output) .
      ' -dLastPage=' . intval($page) .
      ' -dBATCH' .
      ' -dNOPAUSE' .
      ' -q' .
      ' -dNumRenderingThreads=4' .
      ' -dJPEGQ=' . intval($quality) .
      ' -r' . intval($res) . 'x' . intval($res) .
      ' ' . escapeshellarg($input)
    );

    return $output;
  }

  /**
   * @param $output
   * @param $files
   * @return string the output file name for convenience
   */
  public static function mergePdfFiles($output, $files)
  {
    exec(
      'gs -dNOPAUSE -sDEVICE=pdfwrite -sOUTPUTFILE=' . escapeshellarg($output) . ' -dBATCH ' . implode(' ', array_map('escapeshellarg', $files))
    );

    return $output;
  }

  /**
   * @param string $file the file
   * @return int the number of pages or zero
   */
  public static function countPdfPages($file)
  {
    // Resolve the real path first, the file name is later embedded into a
    // PostScript program, so it must not contain path tricks or newlines
    $realPath = realpath($file);
    if ($realPath === false || !is_file($realPath)) {
      return 0;
    }

    // escapeshellarg only protects the shell layer, inside the gs interpreter
    // the backslash and parentheses would otherwise break out of the string
    $psFile = str_replace(array("\r", "\n"), '', addcslashes($realPath, '\\()'));

    return intval(shell_exec(
      'gs -q -dNODISPLAY -c ' . escapeshellarg('(' . $psFile . ') (r) file runpdfbegin pdfpagecount = quit')
    ));
  }
}