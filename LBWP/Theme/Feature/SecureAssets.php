<?php

namespace LBWP\Theme\Feature;

use LBWP\Core as LbwpCore;
use LBWP\Module\Backend\S3Upload;
use LBWP\Util\ArrayManipulation;
use LBWP\Util\Strings;
use LBWP\Util\WordPress;
use PasswordHash;
use WP_HTML_Tag_Processor;

/**
 * This provides a setting for assets to be secured on the block storage
 * The files get a private ACL and can only be downloaded trough wp-file-proxy.php
 * @author Michael Sebel <michael@comotive.ch>
 * @package LBWP\Theme\Feature
 */
class SecureAssets
{
  /**
   * @var SecureAssets the instance
   */
  protected static $instance = NULL;
  /**
   * @var array|null md5(guid) => attachment id of all secured attachments, null until loaded
   */
  protected ?array $attUrlCache = null;
  /**
   * @var array|null attachment id => true of all secured attachments, null until loaded
   */
  protected ?array $securedIds = null;
  /**
   * @var array configuration defaults
   */
  protected $config = array(

  );

  /**
   * Can only be called within init
   */
  protected function __construct($options)
  {
    $this->config = array_merge($this->config, $options);
  }

  /**
   * @return SecureAssets the mail service instance
   */
  public static function getInstance()
  {
    return self::$instance;
  }

  /**
   * @param array $options load the given options
   */
  public static function init($options = array())
  {
    self::$instance = new SecureAssets($options);
    self::$instance->initialize();
  }

  /**
   * Called inline on loading, registers needed hooks / js
   */
  public function initialize()
  {
    // In admin, load the specific scripts and filters
    if (is_admin()) {
      add_filter('attachment_fields_to_edit', array($this, 'addSecureAssetCheckbox'), 20, 2);
      add_filter('edit_attachment', array($this, 'changeAssetSecurityState'));
    } else {
      // If not in admin, return rewrite assets to proxy urls
      if (!defined('LOCAL_DEVELOPMENT') && !defined('LBWP_SKIP_REWRITE_PROXY_ATTACHMENT_URLS')) {
        add_filter('the_content', array($this, 'rewriteProxyAttachmentUrl'));
      }
    }

    // If the attachment url is requested, rewrite to proxy path, but only if not in save mode
    if (!isset($_REQUEST['action']) || $_REQUEST['action'] != 'save-attachment') {
      add_filter('wp_get_attachment_url', array($this, 'rewriteAttachmentUrl'), 20, 2);
    }

    add_action('added_post_meta', [$this, 'invalidateOnSecuredMetadata'], 10, 4);
    add_action('updated_post_meta', [$this, 'invalidateOnSecuredMetadata'], 10, 4);
  }

  /**
   * Flushes the secured attachment cache when code other than the media modal secures an attachment
   * @param int $_metaId the meta id
   * @param int $_objectId the attachment id
   * @param string $metaKey the meta key
   * @param mixed $metaValue the new meta value
   * @return void
   */
  public function invalidateOnSecuredMetadata($_metaId, $_objectId, $metaKey, $metaValue): void
  {
    if ($metaKey !== '_wp_attachment_metadata' || !is_array($metaValue) || ($metaValue['secured_asset'] ?? 0) != 1) {
      return;
    }

    wp_cache_delete('securedAttUrlCache', 'SecureAssets');
    $this->attUrlCache = null;
    $this->securedIds = null;
  }

  /**
   * Load the guid hash to id map of secured attachments, from object cache or database
   * @return void
   */
  protected function loadAttachmentUrlCache(): void
  {
    if (is_array($this->attUrlCache)) {
      return;
    }

    $cached = wp_cache_get('securedAttUrlCache', 'SecureAssets');
    if (is_array($cached)) {
      $this->attUrlCache = $cached;
      return;
    }

    $this->attUrlCache = [];
    $db = WordPress::getDb();
    $results = $db->get_results('
      SELECT p.ID, p.guid FROM ' . $db->posts . ' p
      INNER JOIN ' . $db->postmeta . ' pm ON pm.post_id = p.ID AND pm.meta_key = "_wp_attachment_metadata"
      WHERE p.post_type = "attachment" AND pm.meta_value LIKE "%\"secured_asset\";i:1;%"
    ');
    foreach ($results as $result) {
      $this->attUrlCache[md5($result->guid)] = intval($result->ID);
    }
    wp_cache_set('securedAttUrlCache', $this->attUrlCache, 'SecureAssets', 86400);
  }

  /**
   * @param string $url the current url
   * @param int $id attachment id
   * @return string $url
   */
  public function rewriteAttachmentUrl($url, $id)
  {
    if (!$this->isKnownSecuredAttachment(intval($id))) {
      return $url;
    }

    if ($this->isSecureAsset($id) && ($_POST['action'] ?? '') != 'save-attachment-compat') {
      return self::getProxyPath($id);
    }

    return $url;
  }

  /**
   * @param array $fields the fields
   * @param \WP_Post $attachment the attachment object
   * @return array $fields
   */
  public function addSecureAssetCheckbox($fields, $attachment)
  {
    if (!Strings::contains($attachment->post_mime_type, 'image')) {
      $meta = ArrayManipulation::forceArray(wp_get_attachment_metadata($attachment->ID));
      $checked1 = checked(1, $meta['secured_asset'], false);
      $checked2 = checked(1, $meta['secured_only_admin'], false);
      $html = '
        <input type="checkbox" name="secured_asset" id="secured_asset" value="1"' . $checked1 . ' />
        <label for="secured_asset" style="height:13px;display:inline-block;">Nur für Eingeloggte</label><br>
        <input type="checkbox" name="secured_only_admin" id="secured_only_admin" value="1"' . $checked2 . ' />
        <label for="secured_only_admin" style="height:13px;display:inline-block;">Mit Administratoren-Rolle</label>
      ';
      // Add the item to our fields array to be displayed
      $fields['secureAsset'] = array(
        'input' => 'html',
        'label' => 'Sichtbarkeit',
        'html' => $html
      );

      // Put the new element to start
      $fields = array_reverse($fields, true);
    }

    return $fields;
  }

  /**
   * @param int $attachmentId the attachment id
   */
  public function changeAssetSecurityState($attachmentId)
  {
    if ($attachmentId > 0 && $_POST['action'] == 'save-attachment-compat') {
      // Get current meta data to be update
      $meta = ArrayManipulation::forceArray(wp_get_attachment_metadata($attachmentId));
      $url = wp_get_attachment_url($attachmentId);
      /** @var S3Upload $s3 */
      $s3 = LbwpCore::getModule('S3Upload');
      // See if admin flag is set (this implicitly sets secure flag)
      $meta['secured_only_admin'] = intval($_REQUEST['secured_only_admin']);
      if ($meta['secured_only_admin'] === 1) {
        wp_cache_delete('securedAdminOnly', 'SecureAssets');
        $_REQUEST['secured_asset'] = 1;
      }

      // Check if we need to make the asset private or public
      if (isset($_REQUEST['secured_asset']) && $_REQUEST['secured_asset'] == 1) {
        $meta['secured_asset'] = 1;
        // Make the file private with ACL
        $s3->setAccessControl($url, S3Upload::ACL_PRIVATE);
      } else {
        $meta['secured_asset'] = 0;
        // Make the file public again with ACL
        $s3->setAccessControl($url, S3Upload::ACL_PUBLIC);
      }

      // Save the attachment meta data with the security state
      wp_update_attachment_metadata($attachmentId, $meta);
      wp_cache_delete('securedAttUrlCache', 'SecureAssets');
      $this->attUrlCache = null;
      $this->securedIds = null;
    }
  }

  /**
   * Rewrites links to secured attachments in the content to their proxy path
   * @param string $html the original content
   * @return string the changed content
   */
  public function rewriteProxyAttachmentUrl($html): string
  {
    if (!is_string($html) || stripos($html, '<a') === false) {
      return (string) $html;
    }

    $this->loadAttachmentUrlCache();
    if (!$this->containsCachedAttachmentLink($html)) {
      return $html;
    }

    $processor = new WP_HTML_Tag_Processor($html);
    while ($processor->next_tag(['tag_name' => 'a'])) {
      $href = $processor->get_attribute('href');
      if (!is_string($href) || $href === '') {
        continue;
      }

      $guidHash = md5(str_replace('test.', 'www.', $href));
      $attachmentId = $this->attUrlCache[$guidHash] ?? 0;
      if ($this->isSecureAsset($attachmentId)) {
        $processor->set_attribute('href', self::getProxyPath($attachmentId));
      }
    }

    return $processor->get_updated_html();
  }

  /**
   * Cheap regex pre-check so the slower HTML parser only runs when a link may point to a known attachment
   * @param string $html the content to check
   * @return bool true, if at least one href matches an attachment in the url cache
   */
  protected function containsCachedAttachmentLink(string $html): bool
  {
    if (empty($this->attUrlCache) || !preg_match_all('/\shref\s*=\s*(?|"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $html, $matches)) {
      return false;
    }

    foreach ($matches[1] as $href) {
      $href = str_replace('test.', 'www.', html_entity_decode($href, ENT_QUOTES | ENT_HTML5));
      if (isset($this->attUrlCache[md5($href)])) {
        return true;
      }
    }

    return false;
  }

  /**
   * Cheap pre-check against the cached list of secured attachments, avoids loading metadata for every attachment url
   * @param int $id the attachment id
   * @return bool true, if the attachment is in the secured attachment cache
   */
  protected function isKnownSecuredAttachment(int $id): bool
  {
    if ($this->securedIds === null) {
      $this->loadAttachmentUrlCache();
      $this->securedIds = array_fill_keys($this->attUrlCache, true);
    }

    return isset($this->securedIds[$id]);
  }

  /**
   * @param int $id the attachment id
   * @return bool true, if the asset is secured
   */
  public function isSecureAsset($id)
  {
    $meta = ArrayManipulation::forceArray(wp_get_attachment_metadata($id));
    return isset($meta['secured_asset']) && $meta['secured_asset'] == 1;
  }

  /**
   * Proxy keys are relative to ASSET_KEY/files/ and must never leave it, as other customers share the bucket
   * @param mixed $key the key as given to the file proxy
   * @return bool true if the key is a plain relative object path
   */
  public static function isValidProxyKey(mixed $key): bool
  {
    if (!is_string($key) || $key === '' || strlen($key) > 1024) {
      return false;
    }

    if ($key[0] === '/' || str_contains($key, '\\') || preg_match('/[\x00-\x1F\x7F]/', $key)) {
      return false;
    }

    foreach (explode('/', $key) as $segment) {
      if ($segment === '' || $segment === '.' || $segment === '..') {
        return false;
      }
    }

    return true;
  }

  /**
   * Checks the postpass cookie against the passwords of published password protected posts, like post_password_required
   * @return bool true if the cookie proves knowledge of one of those passwords
   */
  public static function hasValidPostPassCookie(): bool
  {
    $hash = wp_unslash($_COOKIE['wp-postpass_' . COOKIEHASH] ?? '');
    if (!is_string($hash) || !str_starts_with($hash, '$P$B')) {
      return false;
    }

    $db = WordPress::getDb();
    $passwords = $db->get_col('
      SELECT DISTINCT post_password FROM ' . $db->posts . '
      WHERE post_password != "" AND post_status = "publish"
    ');

    require_once ABSPATH . WPINC . '/class-phpass.php';
    $hasher = new PasswordHash(8, true);
    foreach ($passwords as $password) {
      if ($hasher->CheckPassword($password, $hash)) {
        return true;
      }
    }

    return false;
  }

  /**
   * @param $key
   * @return bool
   */
  public static function isAdminSecureAsset($key)
  {
    $list = wp_cache_get('securedAdminOnly', 'SecureAssets');
    if (!is_array($list)) {
      $db = WordPress::getDb();
      $attachmentIds = $db->get_col('
        SELECT post_id FROM ' . $db->postmeta . '
        WHERE meta_key = "_wp_attachment_metadata" AND meta_value LIKE "%\"secured_only_admin\";i:1;%"
      ');
      $list = $db->get_col('
        SELECT meta_value FROM ' . $db->postmeta . '
        WHERE meta_key = "_wp_attached_file"
        AND post_id IN(' . implode(',', $attachmentIds) . ')
      ');
      wp_cache_set('securedAdminOnly', $list, 'SecureAssets', 2*86400);
    }

    return in_array($key, $list);
  }

  /**
   * @param int $attachmentId the attachment id
   * @return string the url to be used for downloading
   */
  public static function getProxyPath($attachmentId)
  {
    $key = get_post_meta($attachmentId, '_wp_attached_file', true);
    return get_bloginfo('url') . '/wp-file-proxy.php?key=' . urlencode($key);
  }

  /**
   * @param $key
   * @return string
   */
  public static function getProxyPathWithKey($key)
  {
    $key = str_replace(ASSET_KEY . '/files/', '', $key);
    return get_bloginfo('url') . '/wp-file-proxy.php?key=' . urlencode($key);
  }

  /**
   * @param $key
   * @return string
   */
  public static function forceSecureKey($key)
  {
    return str_replace(ASSET_KEY . '/files/', '', $key);
  }

  /**
   * @param $url
   * @return string
   */
  public static function extractKeyFromUrl($url)
  {
    $key = substr($url, stripos($url, '?key=') + 5);
    return ASSET_KEY . '/files/' . urldecode($key);
  }
}



