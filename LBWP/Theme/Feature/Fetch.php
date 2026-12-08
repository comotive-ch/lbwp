<?php

namespace LBWP\Theme\Feature;

/**
 * Basic fetch functions
 * @package LBWP\Theme\Feature
 * @author Michael Sebel <michael@comotive.ch>
 */
class Fetch
{
  /**
   * @var string prefix to all option pages
   */
  const OPTION_PREFIX = 'fetch_';
  /**
   * @var string the username, if basic auth is needed
   */
  public static $username = '';
  /**
   * @var string the password, if basic auth is needed
   */
  public static $password = '';

  /**
   * @param string $url the url to fetch
   * @param bool $ignore404 uf set to true, 4xx Errors will be ignored
   * @return string HTML Code that was fetched
   */
  public static function getContent($url = '', $ignore404 = false, $useProxy = false)
  {
    // The cookie jar goes into a temp file, never into the working directory
    $cookieJar = tempnam(get_temp_dir(), 'lbwp-cookie-');
    // The URL is set, try to get the contents with curl so we get HTTP Status too
    $options = array(
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_SSL_VERIFYPEER => true, // verify certificates, the fetched content is included on every page load
      CURLOPT_SSL_VERIFYHOST => 2,
      CURLOPT_SSLVERSION => 6,
      CURLOPT_HEADER => false,
      CURLOPT_FOLLOWLOCATION => true,
      CURLOPT_ENCODING => '',
      CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:97.0) Gecko/20100101 Firefox/97.0',
      CURLOPT_AUTOREFERER => true,
      CURLOPT_CONNECTTIMEOUT => 30,
      CURLOPT_TIMEOUT => 30,
      CURLOPT_MAXREDIRS => 10,
      CURLOPT_COOKIEJAR => $cookieJar,
    );

    // If required, go via the comotive proxy, the url is overridable via LBWP_SQUID_PROXY_URL
    if ($useProxy) {
      if (defined('LBWP_SQUID_PROXY_URL')) {
        $options[CURLOPT_PROXY] = LBWP_SQUID_PROXY_URL;
      } else {
        $options[CURLOPT_PROXY] = 'http://194.182.165.126';
        $options[CURLOPT_PROXYPORT] = '3128';
      }
      if (defined('LBWP_SQUID_PROXY_AUTH')) {
        $options[CURLOPT_PROXYUSERPWD] = LBWP_SQUID_PROXY_AUTH;
      }
    }

    // Use basic auth if requested
    if (strlen(self::$username) > 0) {
      $options[CURLOPT_HTTPAUTH] = CURLAUTH_ANY;
      $options[CURLOPT_USERPWD] = self::$username . ':' . self::$password;
    }

    $res = curl_init($url);
    curl_setopt_array($res, $options);
    $content = curl_exec($res);
    $http_status = curl_getinfo($res, CURLINFO_HTTP_CODE);
    curl_close($res);
    @unlink($cookieJar);

    // Check if there is some content, if not, exit immediately
    if (strlen($content) <= 1) {
      exit('there seems to be no content');
    }
    if (stristr($content, 'Service Unavailable') !== false) {
      exit('the site says: service unavailable 503');
    }

    // Check for the status code, over 400 is bad
    if ($ignore404) {
      if ($http_status > 404) {
        exit('status code above 404: ' . $http_status);
      }
    } else {
      if ($http_status >= 400) {
        exit('status code above or equal to 400: ' . $http_status);
      }
    }

    // If we come here, return the content
    return $content;
  }

  /**
   * Remote html is later run through eval to execute the PHP snippets the theme filters add
   * (wp_head, body_class, …), so PHP tags coming from the remote source must never survive
   * @param string $content the fetched remote html
   * @return string the html with every php opening tag turned into text
   */
  public static function neutralizePhpTags(string $content): string
  {
    return str_replace('<?', '&lt;?', $content);
  }

  /**
   * @param string $partKey the key to save to
   * @param string $content the content to save
   * @param string $lang the language to save in
   */
  public static function saveContent($partKey, $content, $lang = 'de')
  {
    update_option(self::getOptionKey($partKey, $lang), $content);
  }

  /**
   * @param string $partKey the key to get
   * @param string $lang language to display
   */
  public static function includeContent($partKey, $lang = 'de')
  {
    eval('?>' . get_option(self::getOptionKey($partKey, $lang)));
  }

  /**
   * @param string $partKey the key of the part to save
   * @param string $lang the language to save to
   * @return string the option key
   */
  protected static function getOptionKey($partKey, $lang = 'de')
  {
    global $table_prefix;
    return self::OPTION_PREFIX . CUSTOMER_KEY . '_' . $table_prefix . $partKey . '_' . $lang;
  }
} 