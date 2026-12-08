<?php

namespace LBWP\Helper\MetaItem;

use LBWP\Util\Multilang;
use LBWP\Util\Strings;
use LBWP\Util\WordPress;
use LBWP\Util\Date;

/**
 * Helper method to simplify ppst type dropdowns
 * @package LBWP\Helper\MetaItem
 * @author Michael Sebel <michael@comotive.ch>
 */
class PostTypeDropdown
{
  /**
   * @param array $types string or array of types
   * @param array $args the basic arguments
   * @return array the extended arguments
   */
  public static function createDropdownArguments($types, $args, $key, $postId)
  {
    // Make sure to have a fillable array but don't override
    if (!is_array($args['items'])) {
      $args['items'] = array();
    }
    if (!isset($args['containerClasses'])) {
      $args['containerClasses'] = 'chosen-dropdown-item post-type-dropdown';
    }

    if (is_string($types)) {
      $types = array($types);
    }

    // Set the basic query
    $query = array(
      'post_type' => $types,
      'post_status' => array('publish', 'private', 'future', 'draft', 'pending'),
      'posts_per_page' => -1,
      'orderby' => 'title',
	    'order' => 'ASC'
    );

    if (isset($args['parent']) && intval($args['parent']) > 0) {
      $query['post_parent'] = $args['parent'];
    }

    // Set a specific or all languages, if needed
    if (isset($args['language'])) {
      $query['lang'] = $args['language'];
    }

    // Get all items of a posttype and order alphabetically
    $postItems = get_posts($query);

    // Get currently selected items and add them (for when viewing a DE post in FR, that
    // has DE elements attached, but postItems only load FR items, so they go missing on save
    if (Multilang::isActive()) {
      $availableIds = array();
      foreach ($postItems as $postItem) $availableIds[] = $postItem->ID;
      $value = get_post_meta($postId, $key);
      if (is_array($value)) {
        $selectedIds = array_filter($value);
        // Add the selected ids to the post items array if not available
        foreach ($selectedIds as $selectedId) {
          if (!in_array($selectedId, $availableIds)) {
            $postItems[] = get_post($selectedId);
          }
        }
      }
    }

    // Extend title with language, if needed
    if (isset($args['show_language_tag']) && $args['show_language_tag']) {
      foreach ($postItems as $key => $item) {
        $postItems[$key]->post_title_alt = $postItems[$key]->post_title . ' (' . strtoupper(Multilang::getPostLang($item->ID)) . ')';
      }
    }

    // Make a mapping of the actual post type names, if more than one
    $postTypeMap = array();
    if (count($types) > 1) {
      foreach ($types as $type) {
        $typeObject = get_post_type_object($type);
        $postTypeMap[$type] = $typeObject->labels->singular_name;
      }
    } else {
      $typeObject = get_post_type_object($types[0]);
    }

    // Set a callback for html generation (default none, simple title for each element)
    $callback = array('\LBWP\Helper\MetaItem\PostTypeDropdown', 'defaultItemHtml');
    if (isset($args['no_delete_callback']) && $args['no_delete_callback']) {
      $callback = array('\LBWP\Helper\MetaItem\PostTypeDropdown', 'defaultItemHtmlNoDelete');
    }
    if (isset($args['itemHtmlCallback']) && is_callable($args['itemHtmlCallback'])) {
      $callback = $args['itemHtmlCallback'];
    }

    // Generate the item arguments for choosen
    foreach ($postItems as $postItem) {
      $args['items'][$postItem->ID] = array(
        'title' => self::getPostElementName($postItem, $postTypeMap),
        'data' => array(
          'url' => admin_url('post.php?post=' . $postItem->ID . '&action=edit&ui=show-as-modal&parent=' . intval($_GET['post'] ?? 0)),
          'html' => esc_attr(call_user_func($callback, $postItem, $postTypeMap)),
          'is-modal' => 1
        )
      );
    }

    // Allow to completely change the items list
    if (isset($args['itemOverallCallback']) && is_callable($args['itemOverallCallback'])) {
      $args['items'] = call_user_func($args['itemOverallCallback'], $args['items'], $postItems);
    }

    // Allow new item link and UI if only one post type
    if (count($types) == 1 && !isset($args['hide_new_item_box'])) {
      $args['newItem'] = array(
        'title' => $typeObject->labels->add_new_item,
        'containerClass' => 'new-post-type-element',
        'ajaxAction' => 'newPostTypeItem',
        'postType' => $typeObject->name
      );
    }

    return $args;
  }

  /**
   * Trash and remove and element from a post
   * @return void
   */
  public static function trashAndRemoveItem(): void
  {
    // Destructive action, require a valid nonce from the metabox helper js
    check_ajax_referer('lbwp_post_type_dropdown', 'nonce');

    // Validate parameters
    $success = false;
    $metaKey = Strings::forceSlugString($_POST['metaKey']);
    $elementId = intval($_POST['elementId']);
    $postId = intval($_POST['postId']);

    if (!current_user_can('edit_post', $postId) || !current_user_can('delete_post', $elementId)) {
      WordPress::sendJsonResponse(array('result' => $success));
    }

    // Since these are multi elements, we can just delete the one meta record we need
    delete_post_meta($postId, $metaKey, $elementId);
    // Now trash the element that was removed
    $result = wp_trash_post($elementId);
    // Send back a success response
    WordPress::sendJsonResponse(array('result' => $result));
  }

  /**
   * The basic new post type item call
   * @return void
   */
  public static function addNewPostTypeItem(): void
  {
    // Creates a post and appends to a postmeta key, require a valid nonce from the metabox helper js
    check_ajax_referer('lbwp_post_type_dropdown', 'nonce');

    // Create a new empty post with the title
    $assignedPostId = intval($_POST['postId']);
    $postType = Strings::forceSlugString($_POST['postType']);
    $typeObject = get_post_type_object($postType);
    if ($typeObject === null || !current_user_can($typeObject->cap->edit_posts) || !current_user_can('edit_post', $assignedPostId)) {
      WordPress::sendJsonResponse(array('newPostId' => 0, 'newOptionHtml' => ''));
    }

    $newPostId = intval(wp_insert_post(array(
      'post_title' => $_POST['title'],
      'post_type' => $postType,
      'post_status' => 'draft',
      'post_parent' => ($postType == 'onepager-item' || $postType == 'lbwp-selection-item') ? $assignedPostId : 0,
    )));

    // Let developers add meta data to the element
    do_action('mbh_addNewPostTypeItem', $newPostId, $postType);

    // Add the new ID to the option, in case the user doesn't save afterwards
    $assignedPosts = get_post_meta($assignedPostId, $_POST['optionKey']);
    if (is_array($assignedPosts)) {
      $assignedPosts[] = $newPostId;
      ChosenDropdown::saveToMeta($assignedPostId, $_POST['optionKey'], $assignedPosts);
    }

    // Use the default callback to provide minimum info and edit links
    $callback = array('\LBWP\Helper\MetaItem\PostTypeDropdown', 'defaultItemHtml');
    $callback = apply_filters('mbh_addNewPostTypeItemHtmlCallback', $callback);

    // Create the option HTML to be added to chosen
    $optionHtml = '
      <option value="' . $newPostId . '" selected="selected"
        data-html="' . esc_attr(call_user_func($callback, get_post($newPostId), array())) . '"
        data-is-modal="1">' . esc_html(wp_unslash($_POST['title'])) . ' (Entwurf)
      </option>
    ';

    // Report back the new ID and the to be added option
    WordPress::sendJsonResponse(array(
      'newPostId' => $newPostId,
      'newOptionHtml' => $optionHtml
    ));
  }

  /**
   * @param \WP_Post $item the post item
   * @param array $typeMap a post type mapping
   * @return string html code to represent the item
   */
  public static function defaultItemHtml($item, $typeMap, $delete = true)
  {
    $image = $deleteLink = '';
    if (has_post_thumbnail($item->ID)) {
      $image = '<img src="' . WordPress::getImageUrl(get_post_thumbnail_id($item->ID), 'thumbnail') . '">';
    }

    if ($delete) {
      $deleteLink = '<li><a href="#" data-id="' . $item->ID . '" class="trash-element trash">' . __('Löschen', 'lbwp') . '</a></li>';
    }

    $parentId = intval($_GET['post']);
    if ($parentId == 0 && isset($_POST['postId'])) {
      $parentId = intval($_POST['postId']);
    }

    // Edit link for modals
    $editLink = admin_url('post.php?post=' . $item->ID . '&action=edit&ui=show-as-modal&parent=' . $parentId);

    return '
      <div class="mbh-chosen-inline-element">
        ' . $image . '
        <h2><a href="' . $editLink . '" class="open-modal">' . self::getPostElementName($item, $typeMap) . '</a></h2>
        <ul class="mbh-item-actions">
          <li><a href="' . $editLink . '" class="open-modal">' . __('Bearbeiten', 'lbwp') . '</a></li>
          ' . $deleteLink . '
        </ul>
        <p class="mbh-post-info">Autor: ' . get_the_author_meta('display_name', $item->post_author) . '</p>
        <p class="mbh-post-info">Letzte Änderung: ' . Date::convertDate(Date::SQL_DATETIME, Date::EU_DATE, $item->post_modified) . '</p>
      </div>
    ';
  }

  /**
   * @param \WP_Post $item the post item
   * @param array $typeMap a post type mapping
   * @return string html code to represent the item
   */
  public static function defaultItemHtmlNoDelete($item, $typeMap)
  {
    return self::defaultItemHtml($item, $typeMap, false);
  }

  /**
   * @param $post
   * @param array $map
   * @param array $stati
   * @return string
   */
  public static function getPostElementName($post, $map = array(), $stati = array('draft' => 'Entwurf', 'pending' => 'Review', 'future' => 'Geplant'))
  {
    $itemInfos = array();
    $itemTitle = strlen($post->post_title) > 0 ? $post->post_title : __('(no title)');
    if (isset($post->post_title_alt) && strlen($post->post_title_alt) > 0) {
      $itemTitle = $post->post_title_alt;
    }
    if (isset($map[$post->post_type])) {
      $itemInfos[] = $map[$post->post_type];
    }

    // If it has a specified mentionable post status
    foreach ($stati as $postStatus => $statusName) {
      if ($postStatus == $post->post_status) {
        $itemInfos[] = $statusName;
      }
    }

    // Let developers add their own shit
    $itemInfos = apply_filters('mbh_filter_item_infos_' . $post->post_type, $itemInfos, $post);

    if (count($itemInfos) > 0) {
      $itemTitle .= ' (' . implode(', ', $itemInfos) . ')';
    }

    return $itemTitle;
  }
} 