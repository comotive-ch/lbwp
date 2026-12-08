<?php

namespace LBWP\Module\Events\Component;

use LBWP\Module\Forms\Core as FormCore;
use LBWP\Module\Forms\Component\FormHandler;
use LBWP\Module\Frontend\HTMLCache;
use LBWP\Util\Date;
use LBWP\Util\Strings;

/**
 * This provides various helper functions for the frontend, as
 * templating, queries and string helpers
 * @package LBWP\Module\Events\Component
 * @author Michael Sebel <michael@comotive.ch>
 */
class Frontend extends Base
{
  /**
   * @var array true/false, if value is given
   */
  protected $cachedHasFutureEvents = array();

  /**
   * Called at init(50)
   */
  public function initialize()
  {
    // Register JSON LD output for posts
    add_action('wp_head_single_' . EventType::EVENT_TYPE, array('\LBWP\Helper\Tracking\MicroData', 'printEventData'));
    // Download ICS file, if needed
    if (isset($_GET['download']) && $_GET['download'] == 'ics') {
      add_action('wp', array($this, 'downloadCalendarFile'));
    }
  }

  /**
   * Use a configuration from Shortcode or your own.
   * The query needs at least from/to timestamps and optionally
   * an array of taxonomies and according term slugs
   * @param array $config from Shortcode class
   * @return \WP_Post[] list of events
   */
  public function queryEvents($config)
  {
    $order = isset($config['order']) && $config['order'] !== 0 ? $config['order'] : 'ASC';

    if((!isset($config['order']) || $config['order'] === 0) && isset($config['display_past_events']) && $config['display_past_events'] == 1) {
      $order = 'DESC';
    }

    $query = array(
      'post_type' => EventType::EVENT_TYPE,
      'post_status' => isset($config['post_status']) ? $config['post_status'] : array('publish'),
      'posts_per_page' => $config['max_events'],
      'orderby' => 'meta_value_num',
      'order' => $order,
      'meta_key' => 'event-start'
    );

    if(current_user_can('read_private_posts')){
      $query['post_status'][] = 'private';
    }

    // Add a meta query for from/to queriny
    $config = apply_filters('lbwpEvents_before_query_events', $config);
    $query['meta_query'] = array(array(
      'key' => 'event-start',
      'value' => array($config['from'], $config['to']),
      'compare' => 'BETWEEN'
    ));

    // Add taxonomy/term queries, if needed
    if (
      is_array($config['taxonomies']) && count($config['taxonomies']) > 0 &&
      is_array($config['terms']) && count($config['terms']) > 0
    ) {
      // Initialize, that there is a tax query
      $query['tax_query'] = array();

      // Now add all the taxonomy queries with the configured slugs
      foreach ($config['taxonomies'] as $taxonomy) {
        if (is_array($config['terms'][$taxonomy]) && count($config['terms'][$taxonomy]) > 0) {
          $query['tax_query'][] = array(
            'taxonomy' => $taxonomy,
            'field' => 'slug',
            'terms' => $config['terms'][$taxonomy]
          );
        }
      }

      // If there is more than one query, add the relation
      if (count($query['tax_query']) > 1) {
        $query['tax_query']['relation'] = $config['taxonomy_relation'];
      }
    }

    // Fire up the sql
    $query = apply_filters('lbwpEvents_before_query_events_query_object', $query);
    return get_posts($query);
  }

  /**
   * @return array list of untimed events
   */
  public function getUntimedEvents()
  {
    $query = array(
      'post_type' => EventType::EVENT_TYPE,
      'post_status' => 'publish',
      'posts_per_page' => -1,
      'order' => 'ASC',
      'meta_query' => array(array(
        'key' => 'event-start',
        'compare' => 'NOT EXISTS'
      ))
    );

    // Add a meta query for from/to queriny
    return get_posts($query);
  }

  /**
   * @param array $config the query config
   * @param int $year the year to look at (only that is supported right now
   * @return bool true, if there are future events (only year+1 supported)
   */
  public function hasFutureEvents($config, $year)
  {
    if (!isset($this->cachedHasFutureEvents[$year])) {
      // Calculate new from/to with the year given
      $config['from'] = mktime(0, 0, 0, 1, 1, $year);
      $config['to'] = mktime(23, 59, 59, 12, 31, $year);
      $this->cachedHasFutureEvents[$year] = count($this->queryEvents($config)) > 0;
    }

    return $this->cachedHasFutureEvents[$year];
  }

  /**
   * @param array $events the events array
   * @param array $config the event query config
   * @param int $currentTime the current time (to simulate something else, in case)
   */
  public function populateEventData(&$events, $config, $currentTime)
  {
    $removePastEvents = ($config['display_past_events'] == 0);
    // Go through all events and populate their basic data
    foreach ($events as $id => $event) {
      if (empty($event)) {
        continue;
      }
      $eventStart = intval(get_post_meta($event->ID, 'event-start', true));
      // For past check, assume end of day if no start date was given, so events stay on the page on the day they are starting
      $eventStartPastCheck = date('Hi', $eventStart) == '0000' ? $eventStart + 86400 : $eventStart;
      $eventEnd = intval(get_post_meta($event->ID, 'event-end', true));
      // If no endtime was set, assume it ends at the end of the day
      $eventEnd = (date('Hi', $eventEnd) == '0000' && $eventEnd > 0) ? $eventEnd + 86400 : $eventEnd;

      // Remove a past event, if past events should be removed
      if ($removePastEvents && $eventEnd > 0 && $eventEnd <= $currentTime) {
        unset($events[$id]);
        continue;
      } else if ($removePastEvents && $eventEnd == 0 && $eventStartPastCheck <= $currentTime) {
        unset($events[$id]);
        continue;
      }

      // From here on, only visible events are populated
      $event->startTime = $eventStart;
      $event->endTime = $eventEnd;
      $event->location = get_post_meta($event->ID, 'event-location', true);
      $event->address = get_post_meta($event->ID, 'event-address', true);
      $event->mapUrl = get_post_meta($event->ID, 'event-map-url', true);
      $event->mapLabel = get_post_meta($event->ID, 'event-map-label', true);
      $event->mapLinkText = get_post_meta($event->ID, 'event-map-link-text', true);
      $event->additionalLinks = array();
      $event->hideMapUrl = get_post_meta($event->ID, 'hide-map-url', true) == 'on';
      $event->hideDate = get_post_meta($event->ID, 'hide-date', true) == 'on';
      $event->hideIcsDownload = get_post_meta($event->ID, 'hide-ics-download', true) == 'on';
      $event->subscribeActive = get_post_meta($event->ID, 'subscribe-active', true) == 'on';
      $event->subscribeAltText = get_post_meta($event->ID, 'subscribe-end-alternate-text', true);
      // Fallbacks if no map label/text is set
      if (strlen($event->mapLabel) == 0) {
        $event->mapLabel = __('Karte', 'lbwp');
      }
      if (strlen($event->mapLinkText) == 0) {
        $event->mapLinkText = __('Ort auf der Karte anzeigen', 'lbwp');
      }
      // Add additional links, if given
      foreach (array(1,2,3) as $index) {
        $url = get_post_meta($event->ID, 'event-link-' . $index, true);
        if (strlen($url) > 0) {
          $event->additionalLinks[] = array(
            'url' => $url,
            'label' => get_post_meta($event->ID, 'event-link-label-' . $index, true),
            'text' => get_post_meta($event->ID, 'event-link-text-' . $index, true)
          );
        }
      }

      // Add subscribe data, if active
      if ($event->subscribeActive) {
        $event->subscribeStart = intval(get_post_meta($event->ID, 'subscribe-start', true));
        $event->subscribeEnd = intval(get_post_meta($event->ID, 'subscribe-end', true));
        $event->subscribeEmail = get_post_meta($event->ID, 'subscribe-email', true);
        $event->subscribeFormId = intval(get_post_meta($event->ID, 'subscribe-form-id', true));
        // If there is no subscribe end, use start date as end
        if ($event->subscribeEnd == 0) {
          $event->subscribeEnd = $event->startTime;
        }
      }

      // Let developers add their own data or override data
      $event = apply_filters('lbwpEvents_populate_event_data', $event, $config, $currentTime);

      // See if the developer decided to remove the event, and remove it, if so
      if ($event == NULL || $event == false) {
        unset($events[$id]);
      } else {
        $events[$id] = $event;
      }
    }
  }

  /**
   * @return \stdClass the current event with populated data
   */
  public function getQueriedEvent()
  {
    global $post;
    // Populate them datas, yo
    $events = array($post);
    $this->populateEventData($events, array('display_past_events' => 1), current_time('timestamp'));
    return $events[0];
  }

  /**
   * @param \WP_Post $event the event object to be displayed
   * @param string $textdomain the text domain for labels
   * @param array $display display configuration
   * @param array $override for the $config array
   * @return string html to represent the event information
   */
  public function getDataListHtml($event, $textdomain = 'lbwp', $display = array(), $override = array())
  {
    $config = $this->getFilteredConfiguration();
    $config = array_merge($config, $override);
    $currentTime = current_time('timestamp');
    // Merge display configuration with defaults (subscription info default respects the event setting)
    $display = array_merge(array(
      'showDates' => true,
      'showSubscriptionInfo' => get_post_meta($event->ID, 'hide-subscribe-info', true) !== 'on',
      'showLocation' => true,
      'showAddressAfterLocation' => true,
      'showMapLinks' => true,
      'showCalendarDownload' => false,
      'hideEndDate' => false
    ), $display);

    // Initialize data list and let developers add data
    $html = '<div class="event-data-list">';
    $html .= apply_filters('lbwpEvents_detail_data_list_prepend', '', $event);

    // Handle the various date/time from/to combinations
    $event->endTime = intval($event->endTime);
    if ($event->startTime > 0 && $event->endTime > 0 && $display['showDates'] && !$event->hideDate) {
      // Start and end given, first, get all the parts
      $startDate = date_i18n($config['date_format'], $event->startTime);
      $endDate = date_i18n($config['date_format'], $event->endTime);

      // If same day, display like below, but with time from/to
      if ($startDate == $endDate) {
        $html .= '
          <dl>
            <dt>' . __('Datum', 'lbwp') . '</dt>
            <dd>' . $startDate . '</dd>
          </dl>
        ';

        // Show time if given
        $hasStartTime = $this->hasTime($event->startTime);
        $hasEndTime = $this->hasTime($event->endTime) && !$display['hideEndDate'];
        if ($hasStartTime && $hasEndTime) {
          $startTime = date_i18n($config['time_format'], $event->startTime);
          $endTime = date_i18n($config['time_format'], $event->endTime);
          $html .= '
            <dl>
              <dt>' . __('Uhrzeit', 'lbwp') . '</dt>
              <dd>' . sprintf(apply_filters('lbwpEvents_single_datalist_start_end', __('Von %s bis %s', 'lbwp')), $startTime, $endTime) . '</dd>
            </dl>
          ';
        } else if ($hasStartTime && !$hasEndTime) {
          $html .= '
            <dl>
              <dt>' . __('Uhrzeit', 'lbwp') . '</dt>
              <dd>' . sprintf(__('%s', $textdomain), date_i18n($config['time_format'], $event->startTime)) . '</dd>
            </dl>
          ';
        }
        //
      } else {
        // Not equal, display start and end with possible time
        $html .= '
          <dl>
            <dt>' . __('Beginn', 'lbwp') . '</dt>
            <dd>' . $this->getDateTimeString($event->startTime, $config, $textdomain) . '</dd>
          </dl>
        ';

        if (!$display['hideEndDate']) {
          $html .= '<dl>
              <dt>' . __('Ende', 'lbwp') . '</dt>
              <dd>' . $this->getDateTimeString($event->endTime, $config, $textdomain) . '</dd>
            </dl>
          ';
        }
      }

    } else if ($event->startTime > 0 && $event->endTime == 0 && $display['showDates'] && !$event->hideDate) {
      // Only a start date is given, show the date
      $html .= '
        <dl>
          <dt>' . __('Datum', 'lbwp') . '</dt>
          <dd>' . date_i18n($config['date_format'], $event->startTime) . '</dd>
        </dl>
      ';

      // If time given, show the time
      if ($this->hasTime($event->startTime)) {
        $html .= '
          <dl>
            <dt>' . __('Uhrzeit', 'lbwp') . '</dt>
            <dd>' . sprintf(__('%s', $textdomain), date_i18n($config['time_format'], $event->startTime)) . '</dd>
          </dl>
        ';
      }
    }

    // Add event subcribe info, if available
    if ($this->hasEventSubscription($event, $currentTime) && $display['showSubscriptionInfo']) {
      $html .= '
        <dl>
          <dt>' . __('Anmeldung bis', 'lbwp') . '</dt>
          <dd>' . $this->getDateTimeString($event->subscribeEnd, $config, $textdomain) . '</dd>
        </dl>
      ';
    } else if ($event->subscribeActive && $event->subscribeStart > 0 && $event->subscribeStart > $currentTime && $display['showSubscriptionInfo']) {
      $html .= '
        <dl>
          <dt>' . __('Anmeldung ab', 'lbwp') . '</dt>
          <dd>' . $this->getDateTimeString($event->subscribeStart, $config, $textdomain) . '</dd>
        </dl>
      ';
    } else if ($event->subscribeActive && strlen($event->subscribeAltText) > 0 && $display['showSubscriptionInfo']) {
      $html .= '
        <dl>
          <dt>' . __('Anmeldeinformation', 'lbwp') . '</dt>
          <dd>' . wp_kses_post($event->subscribeAltText) . '</dd>
        </dl>
      ';
    }

    // Add location, if available
    if ($display['showLocation']) {
      $address = self::getCombinedLocationAndAddress($event);
      if ($display['showAddressAfterLocation'] && strlen(trim(strip_tags($address))) > 0) {
        $html .= '
          <dl>
            <dt>' . __('Ort', 'lbwp') . '</dt>
            <dd>' . wp_kses(self::getCombinedLocationAndAddress($event), ['span' => []]) . '</dd>
          </dl>
        ';
      } else if (strlen($event->location) > 0) {
        $html .= '
          <dl>
            <dt>' . __('Ort', 'lbwp') . '</dt>
            <dd>' . esc_html($event->location) . '</dd>
          </dl>
        ';
      }
    }

    // Display a calendar file download for outlook etc.
    if ($display['showMapLinks'] && !$event->hideMapUrl && strlen($event->mapUrl) > 0) {
      $html .= '
        <dl>
          <dt>' . esc_html($event->mapLabel) . '</dt>
          <dd><a href="' . esc_url($event->mapUrl) . '" target="_blank">' . esc_html($event->mapLinkText) . '</a></dd>
        </dl>
      ';
      // Also print additional links if given
      foreach ($event->additionalLinks as $link) {
        $html .= '
          <dl>
            <dt>' . esc_html($link['label']) . '</dt>
            <dd><a href="' . esc_url($link['url']) . '" target="_blank">' . esc_html($link['text']) . '</a></dd>
          </dl>
        ';
      }
    }

    // Display a calendar file download for outlook etc.
    if ($display['showCalendarDownload'] && !$event->hideIcsDownload && $event->startTime > 0) {
      $html .= '
        <dl>
          <dt>' . __('Download', 'lbwp') . '</dt>
          <dd>' . $this->getCalendarFileDownloadLink($event->ID, __('Termin im Kalender speichern', 'lbwp')) . '</dd>
        </dl>
      ';
    }

    // Once again, let developer add data, close list and return
    $html .= apply_filters('lbwpEvents_detail_data_list_append', '', $event);
    $html .= '</div>';

    // If basically empty, flush the wrapper so its not displayed empty and reserving space
    if (strlen($html) === 35) {
      $html = '';
    }

    return $html;
  }

  /**
   * @param int $eventId the event id to download
   * @param string $text the text for the link
   * @return string
   */
  protected function getCalendarFileDownloadLink($eventId, $text)
  {
    return '
      <a href="' . get_permalink($eventId) . '?download=ics" target="_blank">' . $text . '</a>
    ';
  }

  /**
   * Returns a combined strong of location and the address array
   * @param \WP_Post $event the event object and its data
   * @return string a human readable string of the location
   */
  public static function getCombinedLocationAndAddress($event)
  {
    // Only return location, if address isn't given at all
    if (!isset($event->address) || !is_array($event->address)) {
      return $event->location;
    }

    $parts = array($event->location);
    if (strlen($event->address['street']) > 0) {
      $parts[] = $event->address['street'] . '';
    }
    if (strlen($event->address['zip']) > 0 || strlen($event->address['city']) > 0) {
      $parts[] = trim($event->address['zip'] . '&nbsp;' . $event->address['city']);
    }
    if (strlen($event->address['addition']) > 0) {
      $parts[] = $event->address['addition'];
    }

    return '<span>' . implode(',</span> <span>', array_filter($parts)) . '</span>';
  }

  /**
   * Downloads an ICS calendar file suiteable for all apps or outlook
   */
  public function downloadCalendarFile()
  {
    $event = $this->getQueriedEvent();
    // Continue, if there is valid data
    if ($event->ID > 0 && isset($event->startTime) && $event->startTime > 0) {
      header('Content-Type: text/calendar');
      echo self::getCalendarFileString($event);
      exit;
    }
  }

  /**
   * @param $event
   * @return string
   */
  public static function getCalendarFileString($event)
  {
    $str = '';
    // Print the calendar minimal output
    $str .= 'BEGIN:VCALENDAR' . PHP_EOL;
    $str .=  'VERSION:2.0' . PHP_EOL;
    $str .=  'PRODID:' . get_bloginfo('url') . PHP_EOL;
    $str .=  'METHOD:PUBLISH' . PHP_EOL;
    $str .=  'BEGIN:VEVENT' . PHP_EOL;
    // TODO This actually sends a invitation which we don't want until it's configurable
    //$str .=  'UID:' . $email . PHP_EOL;
    //$str .=  'ORGANIZER;CN="' . get_bloginfo('name') . '":MAILTO:' . $email . PHP_EOL;
    $str .=  'LOCATION:' . self::flattenForIcs(self::getCombinedLocationAndAddress($event)) . PHP_EOL;
    $str .=  'SUMMARY:' . self::flattenForIcs($event->post_title) . PHP_EOL;
    // USe excerpt if given or post content if not
    if (strlen($event->post_excerpt) > 0) {
      $str .=  'DESCRIPTION:' . strip_tags(self::flattenForIcs($event->post_excerpt)) . PHP_EOL;
    } else {
      $str .=  'DESCRIPTION:' . strip_tags(self::flattenForIcs($event->post_content)) . PHP_EOL;
    }
    $str .=  'CLASS:PUBLIC' . PHP_EOL;
    $str .=  'DTSTART:' . date(Date::ICS_DATE, $event->startTime) . PHP_EOL;
    if (isset($event->endTime) && $event->endTime > 0 && $event->endTime != $event->startTime) {
      $str .=  'DTEND:' . date(Date::ICS_DATE, $event->endTime) . PHP_EOL;
    }
    $str .=  'END:VEVENT' . PHP_EOL;
    $str .=  'END:VCALENDAR';
    return $str;
  }

  /**
   * Collapses CR/LF runs into a single space, an ICS property has to stay on one line
   * or the value could inject additional properties into the calendar file
   * @param string $value the raw value
   * @return string the single line value
   */
  protected static function flattenForIcs($value)
  {
    return trim(preg_replace('/\s\s+/', ' ', preg_replace('/[\r\n]+/', ' ', (string) $value)));
  }

  /**
   * @param \stdClass $event the event object
   * @return string html to represent the form
   */
  public function getEventSubscriptionHtml($event)
  {
    $html = apply_filters('lbwpEvents_detail_event_form_initial', '');
    /** @var FormHandler $formHandler */
    $formHandler = FormCore::getInstance()->getFormHandler();
    $shortcode = get_post($event->subscribeFormId)->post_content;

    // Bolster up the shortcode, on loading so everything is correctly handled
    add_filter('lbwpForms_load_form_shortcode', function ($shortcode, $form) use ($event) {
      // Check if there is a skipping var, to omit the automatic email
      if (isset($event->skipAutomaticSubscribeEmail) && $event->skipAutomaticSubscribeEmail) {
        return $shortcode;
      }
      // See if theres more than one email
      $emails = explode(';', $event->subscribeEmail);
      // Check if there is at least one valid subscribe email and the form is actually from the event
      if (!Strings::checkEmail($emails[0]) || $form->ID != $event->subscribeFormId) {
        return $shortcode;
      }

      /** @var FormHandler $formHandler */
      $formHandler = FormCore::getInstance()->getFormHandler();

      // Generate hidden field shortcodes and add them to the shortcode
      $elements = array();
      foreach ($this->getAdditionalFieldConfig($event) as $field) {
        $elements[] = $formHandler->generateFieldItem($field);
      }

      // Add the mail action to inform the admins
      $elements[] = $formHandler->generateActionItem(array(
        'key' => 'sendmail',
        // This can be multiple with semicolon
        'email' => $event->subscribeEmail,
        'betreff' => sprintf(
          __('Anmeldung: %s / %s', 'lbwp'),
          $event->post_title,
          Date::getTime(Date::EU_DATE, $event->startTime)
        )
      ));

      // Add the generated fields and execute form generation
      return $formHandler->addElementsToShortcode($shortcode, $elements);
    }, 10, 2);

    // Check if the form is valid and return $html at this point, if not
    if (!$formHandler->isValidForm($shortcode)) {
      return $html;
    }

    // Append the form to html
    $html .= $formHandler->loadForm(array('id' => $event->subscribeFormId));

    return $html;
  }

  /**
   * @param \stdClass $event the event object
   * @return array the field config to use in form handler
   */
  protected function getAdditionalFieldConfig($event)
  {
    $fieldKey = 'hiddenfield';
    $fields = array();

    // First, add the events name
    $fields[] = array(
      'key' => $fieldKey,
      'feldname' => __('Veranstaltung', 'lbwp'),
      'vorgabewert' => $event->post_title,
      'show_in_mail_action' => 1
    );

    // Add the start time
    $fields[] = array(
      'key' => $fieldKey,
      'feldname' => __('Datum', 'lbwp'),
      'vorgabewert' => Date::getTime(Date::EU_DATE, $event->startTime),
      'show_in_mail_action' => 1
    );

    // Add the start time
    $time = Date::getTime(Date::EU_CLOCK, $event->startTime);
    if ($time !== '00:00') {
      $fields[] = array(
        'key' => $fieldKey,
        'feldname' => __('Uhrzeit', 'lbwp'),
        'vorgabewert' => $time,
        'show_in_mail_action' => 1
      );
    }

    // Add the location if given
    if (strlen($event->location) > 0) {
      $fields[] = array(
        'key' => $fieldKey,
        'feldname' => __('Ort', 'lbwp'),
        'vorgabewert' => $event->location,
        'show_in_mail_action' => 1
      );
    }

    return apply_filters('lbwpEvents_detail_event_form_additional_fields', $fields);
  }

  /**
   * @param \WP_Post $event the event object
   * @param int $currentTime the current time
   * @return bool true, if the event can be subscribed to
   */
  public function hasEventSubscription($event, $currentTime = 0)
  {
    if ($currentTime == 0) {
      $currentTime = current_time('timestamp');
    }

    // See if subscribe is active and neither expired nor "not started" yet
    $subscriptionOpen = $event->subscribeActive
      && $event->subscribeEnd > 0
      && $event->subscribeEnd > $currentTime
      && ($event->subscribeStart == 0 || $event->subscribeStart <= $currentTime);

    // Lower caching time if subscription has a start time that hasn't been reached yet
    if ($event->subscribeActive && $event->subscribeStart > 0 && $event->subscribeStart > $currentTime) {
      HTMLCache::cacheThisPage(1800);
    }

    // Lower cache time to an hour if subscribe end is within the next 2 days
    if ($event->subscribeActive && $event->subscribeEnd > $currentTime && $event->subscribeEnd <= $currentTime + 172800) {
      HTMLCache::cacheThisPage(3600);
    }

    return apply_filters(
      'lbwpEvents_has_event_subscription',
      $subscriptionOpen,
      $event
    );
  }

  /**
   * @param int $timestamp the timestamp
   * @param array $config the config with format options
   * @param string $textdomain the textdomain to be used if date time string
   * @return string human readable date or datetime, if time is given (not 00:00)
   */
  public function getDateTimeString($timestamp, $config, $textdomain)
  {
    if (!$this->hasTime($timestamp)) {
      // No time, just the date
      return date_i18n($config['date_format'], $timestamp);
    } else {
      // Time and date
      return sprintf(
        __('%s, %s', 'lbwp'),
        date_i18n($config['date_format'], $timestamp),
        date_i18n($config['time_format'], $timestamp)
      );
    }
  }

  /**
   * @param int $timestamp the analyzed timestamp
   * @return bool true, if there is a time in this timestamp (instead of 00:00)
   */
  public function hasTime($timestamp)
  {
    return !($timestamp % 86400 == 0);
  }

  /**
   * @return array the filtered configuration
   */
  public function getFilteredConfiguration()
  {
    // Merge defaults with given parameters and let them be filterable
    return shortcode_atts(
      array(
        'date_format' => get_option('date_format'),
        'time_format' => get_option('time_format'),
      ),
      array(),
      Shortcode::SHORTCODE_SLUG
    );
  }
} 