<?php
define('DOING_LBWP_CRON',true);
require '../../../../../wp-load.php';

use LBWP\Module\Frontend\HTMLCache;
use LBWP\Helper\Cronjob;

// Don't cache this site
if (class_exists('\LBWP\Module\Frontend\HTMLCache')) {
  HTMLCache::avoidCache();
}

if (!Cronjob::isAuthorizedJobRequest()) {
  header('HTTP/1.0 403 Forbidden');
  // Administrators following a link without nonce (e.g. an admin button) confirm the run with one click
  if (current_user_can('administrator') && is_string($_REQUEST['identifier'] ?? null)) {
    $url = Cronjob::getManualJobUrl($_REQUEST['identifier'], $_GET);
    echo '<a href="' . esc_url($url) . '">' . esc_html(sprintf(__('Job «%s» jetzt ausführen', 'lbwp'), $_REQUEST['identifier'])) . '</a>';
  }
  return;
}

// Run for a maximum of 55 seconds (because in 60 seconds the next cron might be coming and do the same
set_time_limit(55);

// Allow devs do hook in here to one time jobs those jobs need to be added with the job framework
do_action('cron_job');
do_action('cron_job_' . $_REQUEST['identifier']);

Cronjob::confirm($_GET['jobId']);
