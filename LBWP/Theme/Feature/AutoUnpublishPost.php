<?php

namespace LBWP\Theme\Feature;

use LBWP\Helper\Cronjob;
use LBWP\Module\Backend\MemcachedAdmin;
use LBWP\Util\Date;
use LBWP\Util\Strings;

/**
 * Provides settings to schedule a post object for unpublishing
 * @package LBWP\Theme\Feature
 * @author Michael Sebel <michael@comotive.ch>
 */
class AutoUnpublishPost
{
  /**
   * Default Settings for the pagenavi
   * @var array
   */
  protected $settings = array(
    'postTypes' => array('post', 'page'),
    'allowRedirects' => false,
    'useStatus410' => false,
    'unpublishAssociatedMenus' => true,
  );
  /**
   * @var \wpdb the wordpress db object
   */
  protected $wpdb = NULL;
  /**
   * @var TransientStickyPost the sticky post config object
   */
  protected static $instance = NULL;


  /**
   * Can only be instantiated by calling init method
   * @param array|null $settings overriding defaults
   */
  protected function __construct($settings = NULL)
  {
    if (is_array($settings)) {
      $this->settings = array_merge($this->settings, $settings);
    }

    global $wpdb;
    $this->wpdb = $wpdb;
  }

  /**
   * Initialise while overriding settings defaults
   * @param array|null $settings overrides defaults as new default
   */
  public static function init($settings = NULL)
  {
    self::$instance = new AutoUnpublishPost($settings);
    self::$instance->load();
  }

  /**
   * Loads/runs the needed actions and functions
   */
  protected function load()
  {
    add_action('admin_init', array($this, 'addMetabox'));
    add_action('save_post', array($this, 'savePostUnpublishHook'));
    // Show a notice in the block editor if the post has an unpublish date
    add_action('enqueue_block_editor_assets', array($this, 'addBlockEditorNotice'));
    // Look daily, if there are unpublished posts, and add a cron task
    add_action('cron_daily', array($this, 'checkForUnpublishingPosts'));
    // Cron job task to actually check and unbplish posts and their menus
    add_action('cron_job_auto_unpublish_posts', array($this, 'autoUnpublishPosts'));
    // Eventually do redirects on unpublished posts
    if ($this->settings['allowRedirects']) {
      add_action('wp', array($this, 'eventuallyRedirect'));
    }
    // Replace 404 with 410 for auto-unpublished posts when enabled
    if ($this->settings['useStatus410']) {
      add_action('template_redirect', array($this, 'eventuallyServe410'));
    }
  }

  /**
   * Replace the 404 status with 410 Gone when the URL matches a draft post that was auto-unpublished
   * @return void
   */
  public function eventuallyServe410(): void
  {
    if (!is_404()) {
      return;
    }

    global $wp;
    $parts = explode('/', trim($wp->request, '/'));
    $slug = end($parts);

    if (empty($slug)) {
      return;
    }

    $postTypes = $this->settings['postTypes'];
    $placeholders = implode(', ', array_fill(0, count($postTypes), '%s'));
    $sql = $this->wpdb->prepare(
      "SELECT p.ID FROM {$this->wpdb->posts} p
       INNER JOIN {$this->wpdb->postmeta} pm ON p.ID = pm.post_id
       WHERE p.post_status = 'draft'
       AND p.post_name = %s
       AND p.post_type IN ($placeholders)
       AND pm.meta_key = 'auto_unpublished_at'
       AND pm.meta_value != ''
       LIMIT 1",
      array_merge([$slug], $postTypes)
    );

    if ($this->wpdb->get_var($sql)) {
      status_header(410);
    }
  }

  /**
   * @return void
   */
  public function eventuallyRedirect()
  {
    if (is_singular() && !isset($_GET['preview'])) {
      $postId = get_the_ID();
      $url = get_post_meta($postId, 'auto_unpublish_redirect_url', true);
      // Get the unpublish date
      $timestamp = intval(get_post_meta($postId, 'auto_unpublish_on', true));
      if (strlen($url) > 0 && $timestamp < current_time('timestamp') && $this->isAllowedRedirectUrl($url)) {
        $_SESSION['lbwp_auto_unpublish_message'] = get_post_meta($postId, 'auto_unpublish_message', true);;
        wp_redirect($url);
        exit;
      }
    }
  }

  /**
   * Checks whether a stored redirect url may be used, to prevent open redirects
   * @param string $url the stored redirect url
   * @return bool true if the url points to this host or is a local relative path
   */
  protected function isAllowedRedirectUrl($url)
  {
    // Local relative paths are fine, protocol-relative ones are not
    if (Strings::startsWith($url, '/') && !Strings::startsWith($url, '//')) {
      return true;
    }

    $parts = wp_parse_url($url);
    if (!isset($parts['scheme'], $parts['host'])) {
      return false;
    }

    return in_array(strtolower($parts['scheme']), ['http', 'https'], true);
  }

  /**
   * Adding the metabox to the system
   */
  public function addMetabox()
  {
    foreach ($this->settings['postTypes'] as $postType) {
      add_meta_box(
        'auto_unpublish_post',
        __('Ablaufdatum', 'lbwp'),
        array($this, 'displayMetabox'),
        $postType,
        'side'
      );
    }

    // And add the jquery date picker
    wp_enqueue_script('jquery-ui-datepicker');
    wp_enqueue_style('jquery-ui-theme-lbwp');
  }

  /**
   * Show the metabox
   * @param \WP_Post $post the post whose metabox is displayed
   */
  public function displayMetabox($post)
  {
    $html = $date = $time = '';

    // Date field, only shows the date, if it is selected
    $timestamp = intval(get_post_meta($post->ID, 'auto_unpublish_on', true));
    // If there are previous settings, display them
    if ($timestamp > 0) {
      $date = Date::getTime(Date::EU_DATE, $timestamp);
      $time = Date::getTime(Date::EU_CLOCK, $timestamp);
    }
    $html .= '
      <p>' . __('Diesen Beitrag ab folgendem Zeitpunkt nicht mehr öffentlich anzeigen:', 'lbwp') . '</p>
      <p>
        <input type="text" value="' . $date . '" name="auto_unpublish_on_date" placeholder="dd.MM.yyyy" id="auto_unpublish_on_date" style="width:120px;" />
        <input type="text" value="' . $time . '" name="auto_unpublish_on_time" placeholder="hh:mm" style="width:80px;" />
      </p>
    ';

    if ($this->settings['allowRedirects']) {
      $url = get_post_meta($post->ID, 'auto_unpublish_redirect_url', true);
      $message = get_post_meta($post->ID, 'auto_unpublish_message', true);
      $html .= '
        <p>
          <label>
            ' . __('Weiterleitung einrichten (URL)', 'lbwp') . '
            <input type="text" name="auto_unpublish_redirect_url" value="' . esc_attr($url) . '" />
          </label>
        </p>
        <p>
          <label>
            ' . __('Eigene Fehlermeldung', 'lbwp') . '
            <input type="text" name="auto_unpublish_message" value="' . esc_attr($message) . '" />
          </label>
        </p>
      ';
    }

    // Make the date field jQuery-ready
    $html .= '
      <script type="text/javascript">
        jQuery(function($) {
          $("#auto_unpublish_on_date").datepicker(' . Date::getDatePickerJson() . ');
        });
      </script>
    ';

    echo $html;
  }

  /**
   * Show a non dismissible notice on top of the block editor, if the post has an unpublish date.
   * The notice is updated from the metabox fields after each save, as the editor doesn't reload.
   * @return void
   */
  public function addBlockEditorNotice()
  {
    $post = get_post();
    if (!$post instanceof \WP_Post || !in_array($post->post_type, $this->settings['postTypes'])) {
      return;
    }

    $date = $time = '';
    $timestamp = intval(get_post_meta($post->ID, 'auto_unpublish_on', true));
    if ($timestamp > 0) {
      $date = Date::getTime(Date::EU_DATE, $timestamp);
      $time = Date::getTime(Date::EU_CLOCK, $timestamp);
    }

    $template = __('Dieser Artikel wird gemäss Einstellung am {date} um {time} Uhr deaktiviert', 'lbwp');

    wp_add_inline_script('wp-edit-post', '
      wp.domReady(() => {
        const noticeId = "lbwp-auto-unpublish-notice";
        const template = ' . wp_json_encode($template) . ';
        const showNotice = (date, time) => {
          const notices = wp.data.dispatch("core/notices");
          notices.removeNotice(noticeId);
          if (!/^\d{1,2}\.\d{1,2}\.\d{4}$/.test(date)) {
            return;
          }
          time = /^\d{1,2}:\d{2}$/.test(time) ? time : "00:00";
          const message = template.replace("{date}", date).replace("{time}", time.replace(":", "."));
          notices.createWarningNotice(message, { id: noticeId, isDismissible: false });
        };

        showNotice(' . wp_json_encode($date) . ', ' . wp_json_encode($time) . ');

        // Refresh the notice from the metabox fields, once the metaboxes have been saved
        let wasSaving = false;
        wp.data.subscribe(() => {
          const isSaving = wp.data.select("core/edit-post").isSavingMetaBoxes();
          const hasFinished = wasSaving && !isSaving;
          // Update state before dispatching, as dispatching synchronously calls this subscriber again
          wasSaving = isSaving;
          if (hasFinished) {
            const dateField = document.getElementById("auto_unpublish_on_date");
            const timeField = document.querySelector("input[name=auto_unpublish_on_time]");
            showNotice(dateField ? dateField.value.trim() : "", timeField ? timeField.value.trim() : "");
          }
        });
      });
    ');
  }

  /**
   * Saves the custom field and eventually creates a cron task
   * @param int $postId the saved post id
   */
  public function savePostUnpublishHook($postId)
  {
    // Check for autosave and don't do anything
    if (
      defined('DOING_AUTOSAVE') && DOING_AUTOSAVE ||
      defined('DOING_CRON') && DOING_CRON ||
      defined('DOING_LBWP_CRON') && DOING_LBWP_CRON ||
      (isset($_REQUEST['action']) && $_REQUEST['action'] == 'inline-save') ||
      isset($_REQUEST['bulk_edit'])
    ) {
      return;
    }

    // Only act on saves by users who may actually edit this post
    if (!current_user_can('edit_post', $postId)) {
      return;
    }

    // Check if we have something to save
    if (!$this->hasValidSaveableDate()) {
      delete_post_meta($postId, 'auto_unpublish_on');
      return;
    }

    // It seems we have valid data, make a timestamp out of date/time
    $threshold = current_time('timestamp') + 86400;
    $timestamp = strtotime(trim($_POST['auto_unpublish_on_date'] . ' ' . $_POST['auto_unpublish_on_time']));
    $previousTimestamp = intval(get_post_meta($postId, 'auto_unpublish_on', true));
    if ($timestamp > 0 && $timestamp != $previousTimestamp) {
      // If that timestamp is within the next 24h, directly create cron task
      if ($timestamp < $threshold) {
        $this->createCronTask($timestamp);
      }
      // Also, make sure to save the meta information
      update_post_meta($postId, 'auto_unpublish_on', $timestamp);
    }

    // Save the redirect url and message
    if ($this->settings['allowRedirects']) {
      $redirectUrl = isset($_POST['auto_unpublish_redirect_url'])
        ? esc_url_raw(wp_unslash($_POST['auto_unpublish_redirect_url']))
        : '';
      $message = isset($_POST['auto_unpublish_message'])
        ? sanitize_text_field(wp_unslash($_POST['auto_unpublish_message']))
        : '';
      update_post_meta($postId, 'auto_unpublish_redirect_url', $redirectUrl);
      update_post_meta($postId, 'auto_unpublish_message', $message);
    }
  }

  /**
   * Create a task for automatic unpublishing of posts
   * @param int $timestamp the actual timestamp when to run the cron
   */
  protected function createCronTask($timestamp)
  {
    Cronjob::register(array(
      ($timestamp + 90) => 'auto_unpublish_posts'
    ));
  }

  /**
   * @return bool true, if we have a valid saveable date
   */
  protected function hasValidSaveableDate()
  {
    return strtotime($_POST['auto_unpublish_on_date']) > 0;
  }

  /**
   * At daily cron, see if there are unpublishing posts in the last/next 24 hours
   * and if so, add a cron task when they need to be unpublished
   */
  public function checkForUnpublishingPosts()
  {
    $start = current_time('timestamp') - 86400;
    $end = ($start + (2*86400));
    $sql = 'SELECT meta_value FROM {sql:postMeta} WHERE meta_key = {metaKey} AND meta_value BETWEEN {start} AND {end}';
    $timestamps = $this->wpdb->get_col(Strings::prepareSql($sql,array(
      'postMeta' => $this->wpdb->postmeta,
      'metaKey' => 'auto_unpublish_on',
      'start' => $start,
      'end' => $end
    )));

    foreach ($timestamps as $timestamp) {
      $this->createCronTask($timestamp);
    }
  }

  /**
   * Check for unpublishing posts and actually unpublish them and remove their meta information.
   * This is made as efficient as possible as it can run multiple time troughout the day.
   */
  public function autoUnpublishPosts()
  {
    $sql = 'SELECT post_id FROM {sql:postMeta} WHERE meta_key = {metaKey} AND meta_value <= {now} AND meta_value != ""';
    // Get all posts that must be unpublished by now
    $postIds = $this->wpdb->get_col(Strings::prepareSql($sql,array(
      'postMeta' => $this->wpdb->postmeta,
      'metaKey' => 'auto_unpublish_on',
      'now' => current_time('timestamp')
    )));


    // Go trough all posts and make them a unpublished
    foreach ($postIds as $postId) {
      // Sort out those having a redirect, we can't draft these
      if ($this->settings['allowRedirects']) {
        $url = get_post_meta($postId, 'auto_unpublish_redirect_url', true);
        if (strlen($url) > 0) {
          continue;
        }
      }

      // Unpublish the actual post, and remove unpublish meta data, this also removes the menu items
      wp_update_post(array(
        'ID' => $postId,
        'post_status' => 'draft'
      ));
      delete_post_meta($postId, 'auto_unpublish_on');
      // Keep a trace, as the post would otherwise look like it was unpublished by nobody
      update_post_meta($postId, 'auto_unpublished_at', current_time('timestamp'));

      // Unpublish associated menu items as well (dont delete them!)
      if ($this->settings['unpublishAssociatedMenus']) {
        $items = wp_get_associated_nav_menu_items($postId);
        if (is_array($items) && count($items) > 0) {
          foreach ($items as $menuId) {
            wp_update_post(array(
              'ID' => $menuId,
              'post_status' => 'draft'
            ));
          }
        }
      }
    }

    // Flush the frontend cache to make sure the content disappears completely
    MemcachedAdmin::flushFrontendCacheHelper();
  }
}