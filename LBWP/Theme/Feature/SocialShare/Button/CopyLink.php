<?php

namespace LBWP\Theme\Feature\SocialShare\Button;

use LBWP\Theme\Feature\SocialShare\BaseButton;
use LBWP\Util\Templating;

/**
 * Implements a button that copies the post link to the clipboard
 * @package LBWP\Theme\Feature\SocialShare\Button
 */
class CopyLink extends BaseButton
{
  /**
   * @var bool make sure the copy script is only printed once per page
   */
  protected static $printedScript = false;
  /**
   * @var string the html template to use
   */
  protected $template = '<a class="button" href="{shareLink}" data-copy-link="{postLink}" data-copied-text="{copiedTitle}">{buttonTitle}</a>';

  /**
   * @param array $config the config for the button
   * @param string $link the link to share
   * @param \WP_Post $post the current post
   * @return string html code for the button
   */
  public function getHtml($config, $link, $post)
  {
    // Maybe use custom template
    $this->template = isset($config['template']) ? $config['template'] : $this->template;
    // Texts can be overridden by config (title, copiedTitle)
    $title = isset($config['title']) ? $config['title'] : __('Link kopieren', 'lbwp');
    $copiedTitle = isset($config['copiedTitle']) ? $config['copiedTitle'] : __('Link ist kopiert', 'lbwp');
    // Return the html, add the script once
    return Templating::getBlock($this->template, array(
      '{shareLink}' => esc_url($link),
      '{buttonTitle}' => esc_html($title),
      '{copiedTitle}' => esc_attr($copiedTitle),
      '{postTitle}' => $post->post_title,
      '{postLink}' => esc_url($link)
    )) . $this->getScript();
  }

  /**
   * @return string the copy to clipboard script, only once per page
   */
  protected function getScript()
  {
    if (self::$printedScript) {
      return '';
    }
    self::$printedScript = true;

    return '
      <script type="text/javascript">
        document.addEventListener("click", function(event) {
          var button = event.target.closest(".social-button-copyLink a, [data-copy-link]");
          if (button === null) {
            return;
          }
          event.preventDefault();
          var link = button.getAttribute("data-copy-link") || button.href;
          var copied = function() {
            // The label can be on the button itself or on an inner element (e.g. a span next to an icon)
            var label = button.hasAttribute("data-copied-text") ? button : button.querySelector("[data-copied-text]");
            button.classList.add("copied");
            if (label !== null && label.children.length === 0 && !label.hasAttribute("data-original-text")) {
              label.setAttribute("data-original-text", label.textContent);
              label.textContent = label.getAttribute("data-copied-text");
            }
            clearTimeout(button.copyLinkTimeout);
            button.copyLinkTimeout = setTimeout(function() {
              button.classList.remove("copied");
              if (label !== null && label.hasAttribute("data-original-text")) {
                label.textContent = label.getAttribute("data-original-text");
                label.removeAttribute("data-original-text");
              }
            }, 2000);
          };
          var fallback = function() {
            var field = document.createElement("textarea");
            field.value = link;
            field.setAttribute("readonly", "");
            field.style.position = "fixed";
            field.style.opacity = "0";
            document.body.appendChild(field);
            field.select();
            try { document.execCommand("copy"); copied(); } catch (e) {}
            document.body.removeChild(field);
          };
          if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(link).then(copied, fallback);
          } else {
            fallback();
          }
        });
      </script>
    ';
  }
}
