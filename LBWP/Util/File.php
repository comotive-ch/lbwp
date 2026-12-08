<?php

namespace LBWP\Util;

use LBWP\Module\Backend\S3Upload;
use LBWP\Module\General\Cms\SystemLog;

/**
 * Statische Funktionen für Filezugriffe
 * @author Michael Sebel <michael@comotive.ch>
 */
class File
{
  /**
   * Extensions a web server or php-fpm (.user.ini) might execute or interpret
   */
  const array EXECUTABLE_EXTENSIONS = [
    'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phps', 'phar', 'htaccess', 'ini',
    'cgi', 'pl', 'py', 'sh', 'asp', 'aspx', 'jsp', 'exe', 'bat', 'cmd', 'com',
  ];
  /**
   * Extensions a browser renders as active content (phishing pages, stored xss)
   */
  const array ACTIVE_CONTENT_EXTENSIONS = [
    'html', 'htm', 'shtml', 'shtm', 'xhtml', 'xht', 'mht', 'mhtml', 'svg', 'svgz', 'xml', 'xsl', 'xslt',
    'js', 'mjs', 'swf', 'hta',
  ];

  /**
   * Checks whether a file name has an extension that must never be accepted from public uploads
   * @param string $filename the file name or path
   * @return bool true if the extension is executable or active content
   */
  public static function hasUnsafeUploadExtension(string $filename): bool
  {
    return self::hasExecutableExtension($filename) || in_array(self::getLowerExtension($filename), self::ACTIVE_CONTENT_EXTENSIONS, true);
  }

  /**
   * Checks whether a file name has an extension a server might execute, never valid for any upload
   * @param string $filename the file name or path
   * @return bool true if the extension is executable
   */
  public static function hasExecutableExtension(string $filename): bool
  {
    return in_array(self::getLowerExtension($filename), self::EXECUTABLE_EXTENSIONS, true);
  }

  /**
   * @param string $filename the file name or path
   * @return string the lowercase extension without dot, empty if none
   */
  protected static function getLowerExtension(string $filename): string
  {
    return strtolower(pathinfo($filename, PATHINFO_EXTENSION));
  }

	/**
	 * Extension eines Files zurückgeben inklusive . am Anfang
	 * @param string $sFile zu bearbeitendes File
	 * @return string Dateiendung mit Punkt
	 */
	public static function getExtension($sFile)
  {
		return(substr($sFile,strripos($sFile,'.')));
	}

	/**
	 * Gibt ein Array aller Files in einem Ordner zurück
	 * @param string $sFolder Ordnername
	 * @param bool $filesOnly nur filenamen, nicht ganze pfade
	 * @return array Gefundene Files im Ordner
	 */
	public static function getFiles($sFolder,$filesOnly = false)
  {
		$arrFiles = array();
		// Folder durchgehen
		if ($resDir = opendir($sFolder)) {
			while (($sFile = readdir($resDir)) !== false) {
				if (filetype($sFolder . $sFile) == 'file') {
			if ($filesOnly) {
				array_push($arrFiles,$sFile);
			} else {
				array_push($arrFiles,$sFolder.$sFile);
			}
				}
			}
		}
		// Ordner schliessen und Rückgabe
		closedir($resDir);
		return($arrFiles);
	}

	/**
	 * Gibt von einem Pfad nur den Ordnernamen zurück
	 * @param string $sPath Pfad zur Datei
	 * @return string the file folder
	 */
	public static function getFileFolder($sPath)
  {
		return(substr($sPath, 0, strrpos($sPath, '/') + 1));
	}

	/**
	 * Gibt von einem Pfad nur den Dateinamen zurück
	 * @param string $sPath Pfad zur Datei
	 * @return string the file only
	 */
	public static function getFileOnly($sPath)
  {
		return(substr($sPath, strrpos($sPath, '/') + 1));
	}

	/**
	 * Ordner rekursiv löschen (Egal ob Inhalt oder nicht)
	 * @param string $sPath Pfad zu einem Ordner oder File
	 * @return bool true/false ob Erfolgreich oder nicht
	 */
	public static function deleteFolder($sPath)
  {
		// Prüfen ob der Ordner/das File existiert
		if (!file_exists($sPath)) return(false);
		// File löschen, wenn es ein File ist
		if (is_file($sPath)) return(unlink($sPath));
		// Durch den Ordner loopen
		$dir = dir($sPath);
    if ($dir === false) {
      return false;
    }

    try {
      while (false !== $entry = $dir->read()) {
        if ($entry == '.' || $entry == '..') continue;
        self::deleteFolder("$sPath/$entry");
      }
      // Resourcen schliessen
      $dir->close();
    } catch (\Exception $e) {
      SystemLog::add('File', 'error', 'exception in deleteFolder method: ' . $e->getMessage());
    }

    return(rmdir($sPath));
	}

  /**
   * Downloads a remote file to a local path via cURL. Only validated public http(s)
   * urls are accepted, other protocols (file://, gopher://, ...) are rejected.
   * @param string $path the local path to write the response to
   * @param string $url the remote url to download
   * @return void
   */
	public static function downloadLargeFile($path, $url)
  {
    if (!wp_http_validate_url($url)) {
      return;
    }

    $fp = fopen($path, 'w+');
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_TIMEOUT, 60);
    // Write curl response to file
    curl_setopt($ch, CURLOPT_FILE, $fp);
    curl_setopt($ch, CURLOPT_SSLVERSION, 6);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
    curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
    curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_exec($ch);
    curl_close($ch);
    fclose($fp);
  }

	/**
	 * Gibt Timestamp einer Datei zurück (Änderungsdatum
	 * @param $file File, welches geprüft wird
	 * @return int Timestamp des Änderungsdatum
	 */
	public static function getStamp($file)
  {
		if (file_exists($file)) {
			return(filemtime($file));
		} else {
			return(0);
		}
	}

  /**
   * Get an array that represents directory tree
   * @param string $directory Directory path
   * @param bool $recursive nclude sub directories
   * @param bool $listDirs Include directories on listing
   * @param bool $listFiles Include files on listing
   * @param string $exclude Exclude paths that matches this regex
   * @return string[] list of files and/or directories
   */
  public static function scanDirectory($directory, $recursive = true, $listDirs = false, $listFiles = true, $exclude = '')
  {
    $arrayItems = array();
    $skipByExclude = false;
    $handle = opendir($directory);
    if ($handle) {
      while (false !== ($file = readdir($handle))) {
        preg_match("/(^(([\.]){1,2})$|(\.(svn|git)))$/iu", $file, $skip);
        if ($exclude) {
          preg_match($exclude, $file, $skipByExclude);
        }
        if (!$skip && !$skipByExclude) {
          if (is_dir($directory . DIRECTORY_SEPARATOR . $file)) {
            if ($recursive) {
              $arrayItems = array_merge($arrayItems, self::scanDirectory($directory . DIRECTORY_SEPARATOR . $file, $recursive, $listDirs, $listFiles, $exclude));
            }
            if ($listDirs) {
              $file = $directory . DIRECTORY_SEPARATOR . $file;
              $arrayItems[] = $file . '/';
            }
          } else {
            if ($listFiles) {
              $file = $directory . DIRECTORY_SEPARATOR . $file;
              $arrayItems[] = $file;
            }
          }
        }
      }
      closedir($handle);
    }
    return $arrayItems;
  }

  /**
   * @param string $file the file
   * @return bool if the mime is an image type
   */
  public static function isImage($file)
  {
    $extension = substr(self::getExtension($file), 1);

    switch (strtolower($extension)) {
      case 'jpg':
      case 'jpeg':
      case 'webp':
      case 'gif':
      case 'png':
        return true;
    }

    return false;
  }

  /**
   * @param string $mime the mime type
   * @return bool if the mime is an image type
   */
  public static function isImageMime($mime)
  {
    switch (strtolower($mime)) {
      case 'image/jpg':
      case 'image/jpeg':
      case 'image/gif':
      case 'image/png':
        return true;
    }

    return false;
  }

  /**
   * Provides a new empty folder to work with. The files should be deleted afterwards.
   * @return string a new folder to upload or move a file
   */
  public static function getNewUploadFolder($entropy = false)
  {
    $folder = time();
    if ($entropy) $folder .= '-' . uniqid();
    $path = WP_CONTENT_DIR . '/uploads/' . ASSET_KEY . '/' . $folder . '/';
    clearstatcache(true, $path);
    if (!file_exists($path)) {
      mkdir($path, 0755, true);
    }
    return $path;
  }

  /**
   * @return S3Upload
   */
  public static function getUploader()
  {
    return \LBWP\Core::getModule('S3Upload');
  }

  /**
   * @return string the resource path
   */
  public static function getResourceUri()
  {
    return get_bloginfo('url') . '/wp-content/plugins/lbwp/resources';
  }

  /**
   * @return string the resource path
   */
  public static function getViewsUri()
  {
    return get_bloginfo('url') . '/wp-content/plugins/lbwp/views';
  }

  /**
   * @return string the resource path
   */
  public static function getResourcePath()
  {
    return ABSPATH . 'wp-content/plugins/lbwp/resources';
  }

  /**
   * @return string the resource path
   */
  public static function getViewsPath()
  {
    return ABSPATH . 'wp-content/plugins/lbwp/views';
  }
}