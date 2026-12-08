<?php

namespace LBWP\ERP\PIM\Data;

use LBWP\Helper\Cronjob;
use LBWP\Module\General\Cms\SystemLog;
use LBWP\Theme\Base\Component;

/**
 * PIMport → "Bilder-Wartung": two background jobs for the PIM images
 * - Repair: image attachments without _wp_attachment_metadata (ImageImport generated the metadata from a file name
 *   S3Upload had already lowercased, until 2026-12-07) get it generated from the CDN original, the sizes are
 *   uploaded next to it. post_modified is touched, so the hourly AttachmentNativeSync takes the metadata to the shops.
 * - Resync: AttachmentNativeSync::syncSince() for all attachments modified since a date, e.g. to bring a newly
 *   connected (stage) shop up to date.
 * @package LBWP\ERP\PIM\Data
 * @author Michael Sebel <michael@comotive.ch>
 */
class ImageMaintenance extends Component
{
  const string REPAIR_OPTION = 'pimport_image_repair_state';
  const string REPAIR_JOB = 'pimport_image_repair';
  const string RESYNC_OPTION = 'pimport_image_resync_state';
  const string RESYNC_JOB = 'pimport_image_resync';
  const string NONCE_ACTION = 'lbwp_pimport_image_maintenance';
  /**
   * Cached number of images without metadata (the count scans the posts table, ~3 s)
   */
  const string COUNT_TRANSIENT = 'pimport_image_missing_metadata_count';
  const string CAPABILITY = 'manage_options';
  /**
   * Seconds one cron run works before it registers the next run
   */
  const int RUN_BUDGET = 1500;
  const int REPAIR_BATCH = 50;
  const int RESYNC_BATCH = 500;
  const int LOG_LINES = 50;
  /**
   * @var AttachmentNativeSync|null the sync to the shops, null if not configured
   */
  protected ?AttachmentNativeSync $sync = null;

  /**
   * Registers menu and cron jobs
   * @return void
   */
  public function init(): void
  {
    // After the PIMport parent menu (Import component, registered later than this one), else the page hook is orphaned
    add_action('admin_menu', [$this, 'registerMenu'], 20);
    add_action('cron_job_' . self::REPAIR_JOB, [$this, 'runRepairJob']);
    add_action('cron_job_' . self::RESYNC_JOB, [$this, 'runResyncJob']);
  }

  /**
   * Sets the attachment sync used by the resync job
   * @param AttachmentNativeSync|null $sync the sync, null if not configured
   * @return void
   */
  public function setAttachmentSync(?AttachmentNativeSync $sync): void
  {
    $this->sync = $sync;
  }

  /**
   * Adds the submenu below PIMport
   * @return void
   */
  public function registerMenu(): void
  {
    add_submenu_page('pimport', 'Bilder-Wartung', 'Bilder-Wartung', self::CAPABILITY, 'pimport-image-maintenance', [$this, 'renderPage']);
  }

  /**
   * Renders the page and handles its forms
   * @return void
   */
  public function renderPage(): void
  {
    if (!current_user_can(self::CAPABILITY)) {
      return;
    }

    $message = $this->handleSubmission();
    echo '<div class="wrap"><h1>PIMport – Bilder-Wartung</h1>' . $message;
    $this->renderRepairSection();
    if ($this->sync !== null) {
      $this->renderResyncSection();
    }
    echo '</div>';
  }

  /**
   * Starts or resets a job, depending on the submitted button
   * @return string notice html, empty without submission
   */
  protected function handleSubmission(): string
  {
    if (!isset($_POST['pimport_maintenance'])) {
      return '';
    }

    if (!isset($_POST['_wpnonce']) || wp_verify_nonce($_POST['_wpnonce'], self::NONCE_ACTION) === false) {
      return $this->notice('Ungültige Anfrage.', 'error');
    }

    return match (sanitize_key($_POST['pimport_maintenance'])) {
      'repair' => $this->startRepair(),
      'resync' => $this->startResync(),
      'reset_repair' => $this->resetJob(self::REPAIR_OPTION),
      'reset_resync' => $this->resetJob(self::RESYNC_OPTION),
      default => ''
    };
  }

  /**
   * Repair section: number of images without metadata, job status, start button
   * @return void
   */
  protected function renderRepairSection(): void
  {
    $state = get_option(self::REPAIR_OPTION, []);
    echo '<h2>Fehlende Bildgrössen erzeugen</h2>';
    echo '<p>Bilder ohne Metadaten (keine Bildgrössen, Breite / Höhe unbekannt): <strong>' . $this->countMissingMetadata() . '</strong>.<br>';
    echo 'Erzeugt sie aus dem Original auf dem CDN. Die Shops erhalten sie mit der stündlichen Bild-Synchronisation.</p>';
    $this->renderJobForm($state, 'repair', 'Bildgrössen erzeugen', '');
  }

  /**
   * Resync section: date and destinations, job status, start button
   * @return void
   */
  protected function renderResyncSection(): void
  {
    $state = get_option(self::RESYNC_OPTION, []);
    $since = date('Y-m-d\TH:i', current_time('timestamp') - 30 * DAY_IN_SECONDS);
    $fields = '<p><label>Geändert seit <input type="datetime-local" name="since" value="' . esc_attr($since) . '" required></label></p><p>';
    foreach ($this->sync->getDestinationKeys() as $key) {
      $fields .= '<label style="margin-right:16px"><input type="checkbox" name="destinations[]" value="' . esc_attr($key) . '" checked> ' . esc_html($key) . '</label>';
    }
    $fields .= '</p>';

    echo '<h2>Bilder an Shops nachsynchronisieren</h2>';
    echo '<p>Synchronisiert alle Bilder der Artikel, deren Bilder seit dem Datum geändert wurden (z.B. nach dem Anschliessen eines neuen Shops).</p>';
    $this->renderJobForm($state, 'resync', 'Synchronisation starten', $fields);
  }

  /**
   * Status table of a job and the start form (only while no job runs) or the reset button
   * @param array $state the job state
   * @param string $action form action key
   * @param string $label start button label
   * @param string $fields additional form fields html
   * @return void
   */
  protected function renderJobForm(array $state, string $action, string $label, string $fields): void
  {
    $isRunning = ($state['status'] ?? '') === 'running';
    if (!empty($state)) {
      echo '<table class="widefat fixed" style="max-width:700px"><tbody>';
      foreach ($state['stats'] ?? [] as $key => $value) {
        echo '<tr><th>' . esc_html($key) . '</th><td>' . esc_html((string) $value) . '</td></tr>';
      }
      echo '<tr><th>Status</th><td>' . esc_html($state['status'] ?? '') . ' (' . esc_html($state['updated'] ?? '') . ')</td></tr>';
      echo '<tr><th>Log</th><td>' . implode('<br>', array_map('esc_html', $state['log'] ?? [])) . '</td></tr>';
      echo '</tbody></table>';
    }

    echo '<form method="post">' . wp_nonce_field(self::NONCE_ACTION, '_wpnonce', true, false);
    if ($isRunning) {
      echo '<p><button class="button" name="pimport_maintenance" value="reset_' . esc_attr($action) . '">Abbrechen / zurücksetzen</button></p>';
    } else {
      echo $fields . '<p><button class="button button-primary" name="pimport_maintenance" value="' . esc_attr($action) . '">' . esc_html($label) . '</button></p>';
    }
    echo '</form>';
  }

  /**
   * Starts the repair job
   * @return string notice html
   */
  protected function startRepair(): string
  {
    update_option(self::REPAIR_OPTION, $this->newState(['cursor' => 0], ['repaired' => 0, 'failed' => 0]), false);
    Cronjob::register([time() => self::REPAIR_JOB]);
    return $this->notice('Bildgrössen werden im Hintergrund erzeugt.');
  }

  /**
   * Starts the resync job with the submitted date and destinations
   * @return string notice html
   */
  protected function startResync(): string
  {
    $since = strtotime(sanitize_text_field($_POST['since'] ?? ''));
    $keys = array_intersect(array_map('sanitize_text_field', (array) ($_POST['destinations'] ?? [])), $this->sync->getDestinationKeys());
    if ($since === false || count($keys) === 0) {
      return $this->notice('Bitte Datum und mindestens einen Shop wählen.', 'error');
    }

    $job = ['since' => date('Y-m-d H:i:s', $since), 'destinations' => array_values($keys), 'cursor' => ''];
    update_option(self::RESYNC_OPTION, $this->newState($job, ['attachments' => 0, 'skus' => 0, 'products' => 0, 'synced' => 0]), false);
    Cronjob::register([time() => self::RESYNC_JOB]);
    return $this->notice('Synchronisation läuft im Hintergrund (' . esc_html(implode(', ', $keys)) . ').');
  }

  /**
   * Deletes a job state, a running job stops at its next batch
   * @param string $option the state option
   * @return string notice html
   */
  protected function resetJob(string $option): string
  {
    delete_option($option);
    return $this->notice('Zurückgesetzt.');
  }

  /**
   * Initial state of a job
   * @param array $job job parameters (cursor etc.)
   * @param array $stats initial counters
   * @return array the state
   */
  protected function newState(array $job, array $stats): array
  {
    return ['status' => 'running', 'job' => $job, 'stats' => $stats, 'log' => [], 'updated' => current_time('mysql')];
  }

  /**
   * Cron: repairs batches of attachments until done or the run budget is used
   * @return void
   */
  public function runRepairJob(): void
  {
    $this->runJob(self::REPAIR_OPTION, self::REPAIR_JOB, [$this, 'repairBatch']);
  }

  /**
   * Cron: resyncs batches until done or the run budget is used
   * @return void
   */
  public function runResyncJob(): void
  {
    if ($this->sync === null) {
      return;
    }

    $this->runJob(self::RESYNC_OPTION, self::RESYNC_JOB, [$this, 'resyncBatch']);
  }

  /**
   * Runs batches of a job, persists the state after each one and registers the next run if not done
   * @param string $option the state option
   * @param string $jobId cron job identifier
   * @param callable $batch receives and returns the state, sets status 'done' when finished
   * @return void
   */
  protected function runJob(string $option, string $jobId, callable $batch): void
  {
    ini_set('memory_limit', '1G');
    set_time_limit(self::RUN_BUDGET + 600);
    $start = time();

    while (time() - $start < self::RUN_BUDGET) {
      $state = get_option($option, []);
      if (($state['status'] ?? '') !== 'running') {
        return;
      }

      $state = $batch($state);
      $state['updated'] = current_time('mysql');
      $state['log'] = array_slice($state['log'], -self::LOG_LINES);
      update_option($option, $state, false);
      if ($state['status'] !== 'running') {
        delete_transient(self::COUNT_TRANSIENT);
        SystemLog::add('ImageMaintenance', 'info', $jobId . ' done', $state['stats']);
        return;
      }
    }

    Cronjob::register([time() => $jobId]);
  }

  /**
   * One repair batch: attachments without metadata after the cursor
   * @param array $state job state
   * @return array the new state
   */
  public function repairBatch(array $state): array
  {
    $ids = $this->getMissingMetadataIds((int) $state['job']['cursor'], self::REPAIR_BATCH);
    if (count($ids) === 0) {
      $state['status'] = 'done';
      return $state;
    }

    foreach ($ids as $id) {
      $error = $this->repairAttachment($id);
      $state['stats'][$error === '' ? 'repaired' : 'failed']++;
      if ($error !== '') {
        $state['log'][] = $id . ': ' . $error;
      }
      $state['job']['cursor'] = $id;
    }

    return $state;
  }

  /**
   * One resync batch after the cursor
   * @param array $state job state
   * @return array the new state
   */
  public function resyncBatch(array $state): array
  {
    $job = $state['job'];
    $stats = $this->sync->syncSince($job['since'], $job['destinations'], $job['cursor'], self::RESYNC_BATCH);
    foreach (['attachments', 'skus', 'products', 'synced'] as $key) {
      $state['stats'][$key] += $stats[$key];
    }

    $state['job']['cursor'] = $stats['cursor'];
    $state['log'][] = date('H:i:s') . ' bis ' . $stats['cursor'] . ': ' . $stats['synced'] . ' Bilder';
    if ($stats['done']) {
      $state['status'] = 'done';
    }

    return $state;
  }

  /**
   * Number of image attachments without metadata
   * @return int
   */
  protected function countMissingMetadata(): int
  {
    global $wpdb;
    $count = get_transient(self::COUNT_TRANSIENT);
    if ($count === false) {
      $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} p " . $this->getMissingMetadataJoin());
      set_transient(self::COUNT_TRANSIENT, $count, 10 * MINUTE_IN_SECONDS);
    }

    return (int) $count;
  }

  /**
   * IDs of image attachments without metadata
   * @param int $afterId only ids above this one
   * @param int $limit max ids
   * @return int[]
   */
  public function getMissingMetadataIds(int $afterId, int $limit): array
  {
    global $wpdb;
    $sql = "SELECT p.ID FROM {$wpdb->posts} p " . $this->getMissingMetadataJoin() . ' AND p.ID > %d ORDER BY p.ID LIMIT %d';
    return array_map('intval', $wpdb->get_col($wpdb->prepare($sql, $afterId, $limit)));
  }

  /**
   * Join and conditions selecting image attachments without metadata (posts aliased p)
   * @return string sql
   */
  protected function getMissingMetadataJoin(): string
  {
    global $wpdb;
    return "LEFT JOIN {$wpdb->postmeta} md ON md.post_id = p.ID AND md.meta_key = '_wp_attachment_metadata'
      WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE 'image/%' AND md.meta_id IS NULL";
  }

  /**
   * Downloads the original of an attachment to its local upload path and generates the metadata, which uploads
   * the sizes to the CDN (S3Upload filters) and deletes the local folder again
   * @param int $id attachment id
   * @return string error message, empty on success
   */
  public function repairAttachment(int $id): string
  {
    $localFile = get_attached_file($id, true);
    $url = wp_get_attachment_url($id);
    if (!is_string($localFile) || $localFile === '' || !is_string($url) || $url === '') {
      return 'kein Dateipfad';
    }

    $response = wp_remote_get($url, ['timeout' => 30]);
    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
      return 'Download fehlgeschlagen: ' . $url;
    }

    wp_mkdir_p(dirname($localFile));
    file_put_contents($localFile, wp_remote_retrieve_body($response));
    $this->loadAdminIncludes();
    $metadata = wp_generate_attachment_metadata($id, $localFile);
    if (empty($metadata['width'])) {
      $this->removeLocalFolder($localFile);
      return 'keine Metadaten erzeugt';
    }

    wp_update_attachment_metadata($id, $metadata);
    $this->touchAttachment($id);
    return '';
  }

  /**
   * Updates post_modified, so the hourly AttachmentNativeSync picks the attachment up
   * @param int $id attachment id
   * @return void
   */
  protected function touchAttachment(int $id): void
  {
    global $wpdb;
    $wpdb->update($wpdb->posts, ['post_modified' => current_time('mysql'), 'post_modified_gmt' => current_time('mysql', true)], ['ID' => $id]);
    clean_post_cache($id);
  }

  /**
   * Removes the local copy and its folder if the metadata generation failed (S3Upload only cleans up on success)
   * @param string $localFile the downloaded file
   * @return void
   */
  protected function removeLocalFolder(string $localFile): void
  {
    if (is_file($localFile)) {
      unlink($localFile);
    }
    @rmdir(dirname($localFile));
  }

  /**
   * Loads the admin functions needed to generate attachment metadata (cron runs outside the admin)
   * @return void
   */
  protected function loadAdminIncludes(): void
  {
    if (!function_exists('wp_generate_attachment_metadata')) {
      require_once ABSPATH . 'wp-admin/includes/image.php';
      require_once ABSPATH . 'wp-admin/includes/file.php';
      require_once ABSPATH . 'wp-admin/includes/media.php';
    }
  }

  /**
   * Admin notice html
   * @param string $text the message (already escaped)
   * @param string $type success or error
   * @return string
   */
  protected function notice(string $text, string $type = 'success'): string
  {
    return '<div class="notice notice-' . esc_attr($type) . '"><p>' . $text . '</p></div>';
  }
}
