<?php

namespace LBWP\Module\Frontend;

use LBWP\Module\Backend\MemcachedAdmin;
use LBWP\Util\Strings;
use LBWP\Core as LbwpCore;

/**
 * HTML Cache module. Caches contents of a html page with a few exceptions.
 * The HTML Cache saves the content into a very fast cache server.
 * @author Michael Sebel <michael@comotive.ch>
 */
class HTMLCache extends \LBWP\Module\Base
{
  /**
   * @var int time to cache pages that are not single
   */
  protected $cacheTime = 0;
  /**
   * @var int time to cache single pages
   */
  protected $cacheTimeSingle = 0;
  /**
   * @var int time to cache pages that are bots
   */
  protected static $cacheTimeBots = 0;
  /**
   * Different CacheGroup between desktop/mobile
   * @var string
   */
  protected $currentCacheGroup = '';
  /**
   * @var mixed|string
   */
  protected static $uri = '';
  /**
   * @var bool can be set to false to prohibit caching of the current call
   */
  protected static $avoidCache = false;
  /**
   * cache will be set off for follow sites by filename
   * @var array
   */
  protected $noCachePaths = array(
    '/wp-login.php',
    '/favicon.ico',
    '/robots.txt',
    '/wp-content/plugins/lbwp/views/cron/daily.php',
    '/wp-content/plugins/lbwp/views/cron/hourly.php',
    '/wp-content/plugins/lbwp/views/cron/job.php',
  );
  /**
   * @var int const used for ommiting cache for a few seconds
   */
  const FEW_SECONDS = 15;
  /**
   * @var string nonce action for the manual cache invalidation link
   */
  const FLUSH_NONCE = 'lbwp_html_cache_flush';
  /**
   * @var int constant used for ommiting cache for a minute
   */
  const MINUTE = 60;
  /**
   * @var int seven days in seconds, used for long-lived static resources like sitemaps
   */
  const SITEMAP_CACHE_TIME = 864000;
  /**
   * @var int the minimum time to cache
   */
  const MIN_CACHE_TIME = 300;
  /**
   * @var string cached objects need this size in bytes at least
   */
  const MIN_CACHEABLE_SIZE = 24;

  /**
	 * call parent constructor and initialize the module
	 */
	public function __construct()
  {
		parent::__construct();
		// Eventually use original request uri
    self::$uri = (isset($_SERVER['REQUEST_URI_ORIGINAL']))
      ? $_SERVER['REQUEST_URI_ORIGINAL']
      : $_SERVER['REQUEST_URI'];
	}

  /**
   * Register the actions and the actual caching, if possible
   */
  public function initialize()
  {
    if (!is_admin()) {
      // break if current page in noCacheSites
      $currentPaths = parse_url(self::$uri);
      $currentPaths = $currentPaths['path'];
      if (in_array($currentPaths, $this->noCachePaths)) {
        return; // site is prevent from cache
      }
      $this->setCacheTimes(
        $this->config['HTMLCache:CacheTime'],
        $this->config['HTMLCache:CacheTimeSingle']
      );
      // set correct cache group (desktop always))
      $this->currentCacheGroup = getHtmlCacheGroup();
      // This avoids commenting users to cache an unapproved comment
      add_action('init', array($this, 'avoidCommenterCache'));
      add_action('wp_insert_comment', array($this, 'avoidCacheForAFewSeconds'), 20);
      add_action('wp_insert_comment', array($this, 'invalidateCommentedPage'), 20, 2);
      add_action('wp_before_admin_bar_render',array($this, 'flushCacheFromAdminBar'));
      add_filter('output_buffer',array($this, 'setSiteToCache'), 10000);
      add_filter('the_password_form', array($this, 'avoidCacheFiltered'));
      if (defined('LBWP_HTML_CACHE_SKIP__WOOCOMMERCE')) {
        add_action('wp', array($this, 'avoidWooCommerceUserCache'));
      }
      // Explicitly remove timed cookies
      $this->expireTimedCacheAvoids();

      // manually delete cache for one site, only for logged-in users with a valid nonce,
      // otherwise anyone could flush the cache repeatably and stampede the origin
      if (isset($_GET['htmlCache']) && $_GET['htmlCache'] == 'invalidate'
        && current_user_can('read') && isset($_GET['_wpnonce'])
        && wp_verify_nonce($_GET['_wpnonce'], self::FLUSH_NONCE) !== false) {
        // clean invalidation param state from get -> remove
        $siteId = $this->removeGetVar('htmlCache');
        // delete cache
        $this->clearHtmlCache($siteId);
      }
    }
  }

  /**
   * Users with a cart can write to the cache if LBWP_HTML_CACHE_SKIP__WOOCOMMERCE is set, so pages that
   * contain their cart, checkout or account data or pending shop notices must never be cached.
   * @return void
   */
  public function avoidWooCommerceUserCache(): void
  {
    if (!function_exists('is_woocommerce')) {
      return;
    }

    if (is_cart() || is_checkout() || is_account_page() || is_wc_endpoint_url() || wc_notice_count() > 0) {
      self::avoidCache();
    }
  }

  /**
   * Set the avoid cache session, but only if not admin
   */
  public function avoidCacheNoAdmin()
  {
    if (!is_admin()) {
      $this->avoidCache();
    }
  }

  /**
   * @param mixed $data the data coming in
   * @return mixed the same data
   */
  public function avoidCacheFiltered($data)
  {
    self::$avoidCache = true;
    return $data;
  }

  /**
   * Avoids the cache for the current user for a few seconds
   */
  public function avoidCacheForAFewSeconds()
  {
    $this->avoidCacheTimed(self::FEW_SECONDS);
  }

  /**
   * Avoids the cache for a minute
   */
  public function avoidCacheForAMinute()
  {
    $this->avoidCacheTimed(self::MINUTE);
  }

  /**
   * @param string $group override the cache group when a site with same url needs to be cached differently for some reason
   */
  public function setCurrentCacheGroup($group)
  {
    $this->currentCacheGroup = $group;
  }

  /**
   * Let current timed cache avoids expire
   */
  protected function expireTimedCacheAvoids()
  {
    if (isset($_COOKIE['avoidCacheTimed'])) {
      if (current_time('timestamp') > $_COOKIE['avoidCacheTimed']) {
        setcookie('avoidCacheTimed', 0, current_time('timestamp'), '/', LBWP_HOST, defined('WP_FORCE_SSL'), true);
      }
    }
  }

  /**
   * @param int $time number of seconds to avoid the cache
   */
  protected function avoidCacheTimed($time)
  {
    $time = current_time('timestamp') + $time;
    setcookie('avoidCacheTimed', $time, $time, '/', LBWP_HOST, defined('WP_FORCE_SSL'), true);
  }

  /**
   * Avoid that a known commenter can put things into the cache
   */
  public function avoidCommenterCache()
  {
    if (isset($_COOKIE['comment_author_' . COOKIEHASH])) {
      // And don't cache this request (so it's cached again after the next)
      $this->avoidCache();
    }
  }

  /**
   * Invalidate the cache of the commented page, if comments are immediately public
   * @param int $id the comment id
   * @param \stdClass $comment the comment object
   */
  public function invalidateCommentedPage($id, $comment)
  {
    MemcachedAdmin::flushByKeyword(MemcachedAdmin::HTML_CACHE_PREFIX);
  }

  /**
   * Safely removes a cookie
   * @param string $cookie the name of the cookie to remove
   */
  protected function unsetCookie($cookie)
  {
    if (isset($_COOKIE[$cookie])) {
      unset($_COOKIE[$cookie]);
      setcookie($cookie, '', time() - 60, '/');
    }
  }

  /**
   * @param int $pages pages cache time
   * @param int $single single cache time
   */
  public function setCacheTimes($pages, $single)
  {
    $pages = intval($pages);
    $single = intval($single);

    if ($pages <= self::MIN_CACHE_TIME) {
      $pages = self::MIN_CACHE_TIME;
    }

    if ($single <= self::MIN_CACHE_TIME) {
      $single = $pages;
    }

    $this->cacheTime = $pages;
    $this->cacheTimeSingle = $single;
  }

  /**
   * Löscht beim speichern einer Seite, diese aus dem Cache
   */
  public static function cleanPostHtmlCache($postId)
  {
    $htmlCache = LbwpCore::getModule('HTMLCache');
    if (!($htmlCache instanceof HTMLCache)) {
      $htmlCache = new HTMLCache();
    }

    // Get the correct URL. cut domain start by .xxx/
    $uri = $htmlCache->getUriPath(get_permalink($postId));
    $htmlCache->clearHtmlCache($uri);
  }

  /**
   * @param $uri
   * @return void
   */
  public static function cleanPageCacheByUri($uri)
  {
    $htmlCache = LbwpCore::getModule('HTMLCache');
    if (!($htmlCache instanceof HTMLCache)) {
      $htmlCache = new HTMLCache();
    }

    // Get the correct URL. cut domain start by .xxx/
    $htmlCache->clearHtmlCache($uri);
  }

  /**
   * Delete a cached site (desktop)
   * @param string $uri
   */
  public function clearHtmlCache($uri)
  {
    self::invalidatePage($uri);
  }

  /**
   * Invalidate the current page
   */
  public static function invalidateCurrentPage()
  {
    self::invalidatePage(self::$uri);
  }

  /**
   * @param string $uri the URI to invalidate
   */
  public static function invalidatePage($uri)
  {
    if (FRONTEND_CACHE_REDIS_ENABLED) {
      try {
        $cache = new \Redis();
        $cache->pconnect(REDIS_HTML_CACHE_SERVER_HOST, REDIS_CONNECTION_PORT, 1);
        $cache->auth(REDIS_AUTH_KEY);
        $cache->setOption(\Redis::OPT_TCP_KEEPALIVE, 60);
        $cache->del(lbwpGetHtmlCacheKey($uri));
      } catch (\Exception $e) {}
    }
  }

  /**
   * @param array list of wildcards to search the cache and delete
   */
  public static function invalidateByWildcard($wildcards)
  {
    global $table_prefix;
    $key = CUSTOMER_KEY . '_' . $table_prefix;
    $cache = new \Redis();
    $cache->pconnect(REDIS_HTML_CACHE_SERVER_HOST, REDIS_CONNECTION_PORT, 1);
    $cache->auth(REDIS_AUTH_KEY);
    $cache->setOption(\Redis::OPT_TCP_KEEPALIVE, 60);

    // In case large amounts are deleted, we use the scan/pipeline approach to delete
    foreach ($wildcards as $wildcard) {
      $pattern = $key . $wildcard;
      $cursor = null;
      do {
        $keys = $cache->scan($cursor, $pattern, 100);
        if ($keys !== false && count($keys) > 0) {
          $pipe = $cache->pipeline();
          foreach ($keys as $k) {
            $pipe->del($k);
          }
          $pipe->exec();
        }
      } while ($cursor > 0);
    }
  }

  /**
   * Can remove one Variable from GET. Write direct in $_SERVER['REQUEST_URI']
   * @param string $var variable to remove
   * @return string querystring without removed variable
   */
  public function removeGetVar($var)
  {
    // remove variable
    $newGetStr = '';
    foreach ($_GET as $key => $value) {
      if ($key !== $var) {
        $newGetStr .= $key . '=' . $value . '&';
      }
    }
    // cut last &
    $newGetStr = substr($newGetStr, 0, -1);

    $arrRequestUri = explode('?', $this->getCacheSiteId());
    if (!$newGetStr) {
      return $arrRequestUri[0];
    } else {
      return $arrRequestUri[0] . '?' . $newGetStr;
    }
  }

  /**
   * @param string $output save to cache
   * @return string the maybe slightly changed output
   */
  public function setSiteToCache($output)
  {
    $output = trim($output);

    // is output here -> don't cache an empty site (example because an error)
    if ($this->isCachable()) {
      $expireTime = $this->getCacheTime();
      // make a normal cache value header/content
      $cacheVal = array(
        'header' => array(),
        'host' => $_SERVER['HTTP_HOST'],
        'uri' => self::$uri,
        'is404' => is_404(),
        'expires' => $expireTime + time()
      );

      // Add content type headers if set
      $hasLocationHeader = false;
      foreach (headers_list() as $header) {
        if (
          Strings::startsWith(strtolower($header), 'content-type') ||
          Strings::startsWith(strtolower($header), 'cache-control') ||
          Strings::startsWith(strtolower($header), 'redirect') ||
          Strings::startsWith(strtolower($header), 'content-security-policy') ||
          Strings::startsWith(strtolower($header), 'reverseproxy')
        ) {
          $cacheVal['header'][] = $header;
        }
        if (Strings::startsWith(strtolower($header), 'location')) {
          $hasLocationHeader = true;
          $cacheVal['header'][] = $header;
        }
      }

      // Save cacheVal to cache only if there is content or headers
      if (strlen($output) > self::MIN_CACHEABLE_SIZE || $hasLocationHeader) {
        if (FRONTEND_CACHE_REDIS_ENABLED) {
          try {
            $cache = new \Redis();
            $cache->pconnect(REDIS_HTML_CACHE_SERVER_HOST, REDIS_CONNECTION_PORT, 1);
            $cache->auth(REDIS_AUTH_KEY);
            $cache->setOption(\Redis::OPT_TCP_KEEPALIVE, 60);
            $cache->setOption(\Redis::OPT_SERIALIZER, \Redis::SERIALIZER_PHP);
            $cacheVal['content'] = gzencode($output, 6);
            $key = lbwpGetHtmlCacheKey($this->getCacheSiteId());
            $cache->setex($key, $expireTime, $cacheVal);
            // Additional bot version if time given
            if (self::$cacheTimeBots > 0 && $expireTime < self::$cacheTimeBots && file_exists(LBWP_BOT_CACHE_PATH_NODE)) {
              // Save on NFS bot cache disk
              $botCacheFile = LBWP_BOT_CACHE_PATH_NODE . lbwpGetHtmlBotCacheKey($this->getCacheSiteId());
              if (!file_exists(dirname($botCacheFile))) {
                mkdir(dirname($botCacheFile), 0777, true);
              }
              file_put_contents($botCacheFile, $cacheVal['content']);
            }
          } catch (\Exception $e) {
            // Just don't cache at this point, but also don't crash :-)
          }
        }
      }
    }

    return $output;
  }

  /**
   * Returns true if a comment cookie is set
   * @return boolean
   */
  protected function haveCommentCookie()
  {
    foreach ($_COOKIE as $key => $value) {
      if (strpos($key, 'comment_author_') === 0) {
        return true;
      }
    }
    return false;
  }

  /**
   * Checks if the current output is cacheable
   * @return bool true if cachable, false if not
   */
  protected function isCachable()
  {
    // if the avoid cache session is set
    if (self::$avoidCache) {
      return false;
    }
    // if the avoid cache for this call is set, also avoid caching in maintenance mode
    if (isset($_COOKIE['avoidCache']) || isset($_COOKIE['avoidCacheTimed']) || isset($_COOKIE['MMValidLogin'])) {
      return false;
    }
    // Is there customer cookies that omit cache?
    if (defined('LBWP_OMIT_FRONTEND_CACHE_COOKIES') && is_array(LBWP_OMIT_FRONTEND_CACHE_COOKIES)) {
      foreach (LBWP_OMIT_FRONTEND_CACHE_COOKIES as $cookie) {
        if (isset($_COOKIE[$cookie])) {
          return false;
        }
      }
    }
    // Only non admin page requests are cached
    if (is_admin() || is_user_logged_in()) {
      return false;
    }
    // If the user has an author cookie the site won't be cacheable
    if ($this->haveCommentCookie()) {
      return false;
    }
    // Don't cache woocommerce password forgot process and add to cart
    if (isset($_GET['show-reset-form']) || (isset($_GET['key']) && isset($_GET['id']) && $_GET['add-to-cart'])) {
      return false;
    }
    // Every post request can't be cached (made for woocommerce)
    if ($_SERVER['REQUEST_METHOD'] === 'POST' || isset($_GET['ApiSignature'])) {
      return false;
    }
    // Is there a woocommerce cookie and are there items in the cart? (allowed, if the site renders carts via JS)
    if (isset($_COOKIE['woocommerce_items_in_cart']) && !defined('LBWP_HTML_CACHE_SKIP__WOOCOMMERCE')) {
      return false;
    }
    // If the user is logged in for post passing, don't cache his results
    if (isset($_COOKIE['wp-postpass_' . COOKIEHASH])) {
      return false;
    }
    // It's cacheable if we reach this line
    return true;
  }

  /**
   * Omits caching for the current call
   */
  public static function avoidCache()
  {
    self::$avoidCache = true;
  }

  /**
   * Allows caching for the current call
   */
  public static function allowCache()
  {
    self::$avoidCache = false;
  }

  /**
   * Cache time in seconds for bots if set and above 0 there will be a separate longer lasting version of the page in cache
   */
  public static function addLongerBotCache($time)
  {
    self::$cacheTimeBots = $time;
  }

  /**
   * This method assumes the module is not loaded, but still wants to be used for certain pages to be cached
   * @param int $duration the duration to cache this page
   * @return void
   */
  public static function cacheThisPage($duration)
  {
    $component = new HTMLCache();
    $component->initialize();
    $component->setCacheTimes($duration, $duration);
  }

  /**
   * Cut the domain from the uri.
   * @param string $locationUri
   * @return string Get the Website Path Uri
   */
  public function getUriPath($locationUri)
  {
    $urlParts = parse_url($locationUri);
    return $urlParts['path'];
  }

  /**
   * Get the timestamp for expires date for the cache key
   * @return int timestamp until cache must be refreshed
   */
  protected function getCacheTime()
  {
    $uri = $_SERVER['REQUEST_URI'] ?? '';
    if (defined('LBWP_FRONTEND_CACHE_SITEMAPS') && str_contains($uri, 'sitemap') && str_contains($uri, '.xml')) {
      return self::SITEMAP_CACHE_TIME;
    }
    if (is_singular()) {
      return $this->cacheTimeSingle;
    }

    return $this->cacheTime;
  }

  /**
   * Generate the ID for the cache object (per site)
   * @return string ID
   */
  public function getCacheSiteId()
  {
    return self::$uri;
  }

  /**
   * Flush Cache button in admin bar to flush current page
   */
  public function flushCacheFromAdminBar()
  {
    global $wp_admin_bar;
    // create cache flush link
    $link = $this->getCacheSiteId();
    if (stristr($link,'?') === false) {
      $link .= '?';
    } else {
      $link .= '&';
    }
    // create admin bar element
    $wp_admin_bar->add_node(array(
      'id' => 'flushCacheFromAdminBar',
      'title' => 'Cache leeren',
      'href' => esc_url($link . 'htmlCache=invalidate&_wpnonce=' . wp_create_nonce(self::FLUSH_NONCE))
    ));
  }
}