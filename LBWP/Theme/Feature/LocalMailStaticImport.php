<?php

namespace LBWP\Theme\Feature;

use LBWP\Core as LbwpCore;
use LBWP\Helper\Import\Spreadsheet;
use LBWP\Util\ArrayManipulation;
use LBWP\Util\Date;
use LBWP\Util\File;
use LBWP\Util\Strings;
use LBWP\Util\WordPress;
use Throwable;

/**
 * Upload, column mapping and import of static mailing lists (CSV/XLSX) in the list edit screen
 * @package LBWP\Theme\Feature
 * @author Michael Sebel <michael@comotive.ch>
 */
class LocalMailStaticImport
{
  const string NONCE = 'lbwp_lms_static_import';
  const string CACHE_GROUP = 'LMS';
  const int CACHE_TTL = 3600;
  const int PREVIEW_ROWS = 5;
  const int EMAIL_SAMPLE_ROWS = 50;
  const string DEFAULT_IMPORT_TYPE = 'flush';
  const array FIELD_KEYS = ['email', 'firstname', 'lastname', 'salutation'];
  const array HEADER_ALIASES = [
    'email' => ['email', 'e-mail', 'mail', 'email-adresse', 'e-mail-adresse', 'emailadresse', 'email-address', 'e-mail-address', 'courriel', 'adresse-e-mail'],
    'firstname' => ['firstname', 'first-name', 'vorname', 'prenom', 'given-name', 'nome'],
    'lastname' => ['lastname', 'last-name', 'nachname', 'name', 'familienname', 'surname', 'nom', 'cognome'],
    'salutation' => ['salutation', 'anrede', 'civilite', 'titre', 'briefanrede'],
  ];
  const array HEADER_FRAGMENTS = [
    'email' => ['mail'],
    'firstname' => ['vorname', 'first', 'prenom'],
    'lastname' => ['nachname', 'last', 'familienname', 'surname'],
    'salutation' => ['anrede', 'salutation', 'civilite'],
  ];

  /**
   * @param LocalMailService $service the mail service providing the field variables
   */
  public function __construct(protected LocalMailService $service)
  {
  }

  /**
   * @return void
   */
  public function registerHooks(): void
  {
    add_action('wp_ajax_lbwpLmsStaticParse', [$this, 'parseUpload']);
    add_action('wp_ajax_lbwpLmsStaticImport', [$this, 'importUpload']);
    add_action('admin_enqueue_scripts', [$this, 'enqueueAssets']);
  }

  /**
   * @param string $hook the admin page hook
   * @return void
   */
  public function enqueueAssets(string $hook): void
  {
    if (!in_array($hook, ['post.php', 'post-new.php']) || get_current_screen()?->post_type !== LocalMailService::LIST_TYPE_NAME) {
      return;
    }

    $base = File::getResourceUri();
    wp_enqueue_style('lbwp-lms-static-import', $base . '/css/lbwp-lms-static-import.css', [], LbwpCore::REVISION);
    wp_enqueue_script('lbwp-lms-static-import', $base . '/js/components/lbwp-lms-static-import.js', [], LbwpCore::REVISION, true);
    wp_localize_script('lbwp-lms-static-import', 'lbwpLmsStaticImport', [
      'nonce' => wp_create_nonce(self::NONCE),
      'labels' => $this->getFieldLabels(),
      'importTypes' => $this->getImportTypes(),
      'text' => [
        'noMapping' => __('Keine Zuordnung', 'lbwp'),
        'required' => __('Pflichtfeld', 'lbwp'),
        'importType' => __('Importverhalten', 'lbwp'),
        'mapping' => __('Felder zuordnen', 'lbwp'),
        'mappingHelp' => __('Ordne die Spalten deiner Datei den Standardfeldern zu. Alle weiteren Spalten werden unter ihrem Spaltennamen importiert und sind im Newsletter als {spaltenname} verfügbar.', 'lbwp'),
        'preview' => __('Vorschau', 'lbwp'),
        'start' => __('Import starten', 'lbwp'),
        'cancel' => __('Abbrechen', 'lbwp'),
        'reading' => __('Datei wird eingelesen …', 'lbwp'),
        'importing' => __('Daten werden importiert …', 'lbwp'),
        'chooseFile' => __('Bitte zuerst eine Datei auswählen.', 'lbwp'),
        'emailRequired' => __('Bitte die Spalte mit der E-Mail-Adresse zuordnen.', 'lbwp'),
        'duplicateColumn' => __('Jede Spalte kann nur einem Feld zugeordnet werden.', 'lbwp'),
        'genericError' => __('Beim Import ist ein Fehler aufgetreten.', 'lbwp'),
        'example' => __('z.B.', 'lbwp'),
        'summary' => __('%rows% Datensätze mit %columns% Spalten in %file% gefunden.', 'lbwp'),
        'noHeader' => __('Die Datei hat keine Kopfzeile, die Spalten wurden durchnummeriert.', 'lbwp'),
      ],
    ]);
  }

  /**
   * @param int $postId the list id
   * @return string html of the upload form, the js renders the mapping step into it
   */
  public function getUploadHtml(int $postId): string
  {
    $info = $postId > 0 ? (string) get_post_meta($postId, 'last-import-info', true) : '';
    $infoHtml = strlen($info) > 0 ? '<p class="lms-import__last">' . esc_html($info) . '</p>' : '';

    return '
      <div class="lms-import" id="lms-import">
        ' . $infoHtml . '
        <div class="lms-import__upload">
          <p>' . esc_html__('Excel- (xlsx, xls) oder CSV-Datei hochladen. Kodierung und Trennzeichen werden automatisch erkannt, danach ordnest du die Spalten zu.', 'lbwp') . '</p>
          <input type="file" class="lms-import__file" accept=".csv,.txt,.tsv,.xlsx,.xls,.ods" />
          <button type="button" class="button lms-import__read">' . esc_html__('Datei einlesen', 'lbwp') . '</button>
        </div>
        <div class="lms-import__message" aria-live="polite"></div>
        <div class="lms-import__mapping"></div>
      </div>
    ';
  }

  /**
   * Ajax: reads the uploaded file, caches its rows and returns columns, preview and suggested mapping
   * @return void
   */
  public function parseUpload(): void
  {
    $postId = $this->verifyRequest();
    $file = $_FILES['file'] ?? null;
    if (!is_array($file) || $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
      $this->sendError(__('Die Datei konnte nicht hochgeladen werden.', 'lbwp'));
    }

    try {
      $rows = Spreadsheet::readRows($file['tmp_name']);
    } catch (Throwable) {
      $this->sendError(__('Die Datei konnte nicht gelesen werden. Bitte eine Excel- oder CSV-Datei verwenden.', 'lbwp'));
    }

    $hasHeader = count($rows) > 0 && !$this->containsEmail($rows[0]);
    $headerRow = $hasHeader ? array_shift($rows) : [];
    if (count($rows) === 0) {
      $this->sendError(__('Die Datei enthält keine Datensätze.', 'lbwp'));
    }

    [$labels, $rows] = $this->removeEmptyColumns($headerRow, $rows);
    $columns = $this->createColumnSlugs($labels);

    $token = wp_generate_password(24, false);
    $fileName = sanitize_file_name(wp_unslash($file['name']));
    wp_large_cache_set($this->getCacheKey($token), [
      'postId' => $postId,
      'userId' => get_current_user_id(),
      'fileName' => $fileName,
      'columns' => $columns,
      'rows' => $rows,
    ], self::CACHE_GROUP, self::CACHE_TTL);

    WordPress::sendJsonResponse([
      'success' => true,
      'token' => $token,
      'fileName' => $fileName,
      'hasHeader' => $hasHeader,
      'rowCount' => count($rows),
      'columns' => $this->getColumnInfo($columns, $labels, $rows),
      'preview' => array_slice($rows, 0, self::PREVIEW_ROWS),
      'mapping' => $this->suggestMapping($columns, $rows),
      'importType' => $this->getCurrentImportType($postId),
    ]);
  }

  /**
   * Ajax: imports the cached rows of a parsed upload with the chosen mapping
   * @return void
   */
  public function importUpload(): void
  {
    $postId = $this->verifyRequest();
    $token = (string) preg_replace('/[^a-zA-Z0-9]/', '', (string) ($_POST['token'] ?? ''));
    $upload = $token !== '' ? wp_large_cache_get($this->getCacheKey($token), self::CACHE_GROUP) : false;
    if (!is_array($upload) || $upload['postId'] !== $postId || $upload['userId'] !== get_current_user_id()) {
      $this->sendError(__('Die hochgeladene Datei ist abgelaufen, bitte erneut hochladen.', 'lbwp'));
    }

    $mapping = $this->getRequestedMapping($upload['columns']);
    $importType = sanitize_key($_POST['importType'] ?? '');
    if (!isset($this->getImportTypes()[$importType])) {
      $importType = self::DEFAULT_IMPORT_TYPE;
    }

    $this->publishAutoDraft($postId, $upload['fileName']);
    $message = $this->import($postId, $upload, $mapping, $importType);
    wp_large_cache_delete($this->getCacheKey($token), self::CACHE_GROUP);

    WordPress::sendJsonResponse([
      'success' => true,
      'message' => $message,
      'redirect' => admin_url('post.php?post=' . $postId . '&action=edit'),
    ]);
  }

  /**
   * Writes the rows into the list and stores field config and mapping so that subscribe, add-row and sending keep working
   * @param int $postId the list id
   * @param array $upload the cached upload (columns, rows, fileName)
   * @param array $mapping field key => column index
   * @param string $importType flush, preserve or override
   * @return string the import info message
   */
  protected function import(int $postId, array $upload, array $mapping, string $importType): string
  {
    $variables = $this->service->getVariables();
    $names = $this->createFieldNames($upload['columns'], $mapping);
    $emailIndex = $mapping['email'];
    $emailName = $variables['email'];

    $listData = $importType === 'flush' ? [] : ArrayManipulation::forceArray(get_post_meta($postId, 'list-data', true));
    $unsubscribed = $this->getUnsubscribedIds($postId);
    $stats = ['imported' => [], 'invalid' => 0, 'unsubscribed' => 0, 'kept' => 0];

    foreach ($upload['rows'] as $row) {
      $email = strtolower($row[$emailIndex]);
      if (!Strings::checkEmail($email)) {
        $stats['invalid']++;
        continue;
      }
      $recordId = md5($email);
      if (isset($unsubscribed[$recordId])) {
        $stats['unsubscribed']++;
        continue;
      }
      if ($importType === 'preserve' && isset($listData[$recordId])) {
        $stats['kept']++;
        continue;
      }

      $record = array_combine($names, $row);
      $record[$emailName] = $email;
      $listData[$recordId] = $record;
      $stats['imported'][$recordId] = true;
    }

    $fieldConfig = $importType === 'flush' ? $names : array_values(array_unique(array_merge($names, $this->getExistingFieldNames($postId))));
    update_post_meta($postId, 'list-data', $listData);
    update_post_meta($postId, 'field-config', implode(',', $fieldConfig));
    update_post_meta($postId, 'import-type', $importType);
    foreach (self::FIELD_KEYS as $key) {
      update_post_meta($postId, $variables[$key], in_array($variables[$key], $fieldConfig) ? $variables[$key] : 'empty');
    }

    $message = $this->getImportMessage($upload['fileName'], $stats);
    update_post_meta($postId, 'last-import-info', $message);
    return $message;
  }

  /**
   * Mapped columns get the variable name, other columns keep their slug (renamed if it collides with a mapped variable)
   * @param array $columns column slugs
   * @param array $mapping field key => column index
   * @return array field name per column index
   */
  protected function createFieldNames(array $columns, array $mapping): array
  {
    $variables = $this->service->getVariables();
    $names = [];
    foreach ($mapping as $key => $index) {
      $names[$index] = $variables[$key];
    }

    foreach ($columns as $index => $slug) {
      if (isset($names[$index])) {
        continue;
      }
      $name = $slug;
      for ($suffix = 2; in_array($name, $names); $suffix++) {
        $name = $slug . '-' . $suffix;
      }
      $names[$index] = $name;
    }

    ksort($names);
    return $names;
  }

  /**
   * @param int $postId the list id
   * @return array field names of the existing config, translated like the stored records are
   */
  protected function getExistingFieldNames(int $postId): array
  {
    $variables = $this->service->getVariables();
    $translations = [];
    foreach (self::FIELD_KEYS as $key) {
      $source = (string) get_post_meta($postId, $variables[$key], true);
      if ($source !== '' && $source !== 'empty') {
        $translations[$source] = $variables[$key];
      }
    }

    $fields = array_filter(array_map('trim', explode(',', (string) get_post_meta($postId, 'field-config', true))));
    return array_map(fn($field) => $translations[$field] ?? $field, $fields);
  }

  /**
   * @param int $postId the list id
   * @return array record id => true for every unsubscribed record
   */
  protected function getUnsubscribedIds(int $postId): array
  {
    $ids = [];
    foreach ($this->service->getUnsubscribeData($postId) as $recordId => $record) {
      $ids[$recordId] = true;
      if (isset($record['email'])) {
        $ids[md5(strtolower($record['email']))] = true;
      }
    }

    return $ids;
  }

  /**
   * @param string $fileName the imported file
   * @param array $stats import counters
   * @return string human readable result
   */
  protected function getImportMessage(string $fileName, array $stats): string
  {
    $parts = [sprintf(__('%d Datensätze importiert', 'lbwp'), count($stats['imported']))];
    if ($stats['invalid'] > 0) {
      $parts[] = sprintf(__('%d ohne gültige E-Mail-Adresse übersprungen', 'lbwp'), $stats['invalid']);
    }
    if ($stats['unsubscribed'] > 0) {
      $parts[] = sprintf(__('%d bereits abgemeldet und übersprungen', 'lbwp'), $stats['unsubscribed']);
    }
    if ($stats['kept'] > 0) {
      $parts[] = sprintf(__('%d bestehende Datensätze beibehalten', 'lbwp'), $stats['kept']);
    }

    return sprintf(
      __('Datei %s importiert am %s Uhr: %s.', 'lbwp'),
      $fileName,
      Date::getTime(Date::EU_DATETIME),
      implode(', ', $parts)
    );
  }

  /**
   * Pads all rows to the same width and drops columns without header and values (e.g. formatted empty excel columns)
   * @param array $headerRow original header labels
   * @param array $rows data rows
   * @return array [labels, rows] with consecutive column indexes
   */
  protected function removeEmptyColumns(array $headerRow, array $rows): array
  {
    $width = max(count($headerRow), ...array_map('count', $rows));
    $headerRow = array_pad($headerRow, $width, '');
    $rows = array_map(fn($row) => array_pad($row, $width, ''), $rows);

    $keep = [];
    for ($index = 0; $index < $width; $index++) {
      if ($headerRow[$index] !== '' || implode('', array_column($rows, $index)) !== '') {
        $keep[] = $index;
      }
    }

    $pick = fn($row) => array_map(fn($index) => $row[$index], $keep);
    return [$pick($headerRow), array_map($pick, $rows)];
  }

  /**
   * @param array $labels original header labels
   * @return array unique slugs, one per column
   */
  protected function createColumnSlugs(array $labels): array
  {
    $slugs = [];
    foreach ($labels as $index => $label) {
      $base = Strings::forceSlugString(str_replace(['ß', 'ẞ', '_', ' '], ['ss', 'SS', '-', '-'], $label));
      $base = trim((string) preg_replace('/-+/', '-', $base), '-');
      $base = $base !== '' ? $base : 'spalte-' . ($index + 1);
      $slug = $base;
      for ($suffix = 2; in_array($slug, $slugs); $suffix++) {
        $slug = $base . '-' . $suffix;
      }
      $slugs[] = $slug;
    }

    return $slugs;
  }

  /**
   * @param array $columns column slugs
   * @param array $labels original header labels
   * @param array $rows data rows
   * @return array per column: slug, label and first non-empty example value
   */
  protected function getColumnInfo(array $columns, array $labels, array $rows): array
  {
    $info = [];
    foreach ($columns as $index => $slug) {
      $example = '';
      foreach (array_slice($rows, 0, self::EMAIL_SAMPLE_ROWS) as $row) {
        if ($row[$index] !== '') {
          $example = $row[$index];
          break;
        }
      }
      $info[] = ['slug' => $slug, 'label' => $labels[$index], 'example' => $example];
    }

    return $info;
  }

  /**
   * Suggests columns for the standard fields by header name, falling back to content for the email
   * @param array $columns column slugs
   * @param array $rows data rows
   * @return array field key => column index or null
   */
  protected function suggestMapping(array $columns, array $rows): array
  {
    $mapping = [];
    $used = [];
    foreach (self::FIELD_KEYS as $key) {
      $index = $this->findColumn($columns, $used, fn($slug) => in_array($slug, self::HEADER_ALIASES[$key]));
      $index ??= $this->findColumn($columns, $used, fn($slug) => $this->containsAny($slug, self::HEADER_FRAGMENTS[$key]));
      if ($key === 'email') {
        $index ??= $this->findEmailColumnByContent($rows, $used);
      }
      if ($index !== null) {
        $used[] = $index;
      }
      $mapping[$key] = $index;
    }

    return $mapping;
  }

  /**
   * @param array $columns column slugs
   * @param array $used already mapped column indexes
   * @param callable $matches slug matcher
   * @return int|null first unused matching column index
   */
  protected function findColumn(array $columns, array $used, callable $matches): ?int
  {
    foreach ($columns as $index => $slug) {
      if (!in_array($index, $used) && $matches($slug)) {
        return $index;
      }
    }

    return null;
  }

  /**
   * @param array $rows data rows
   * @param array $used already mapped column indexes
   * @return int|null the column with most valid email addresses in the first rows
   */
  protected function findEmailColumnByContent(array $rows, array $used): ?int
  {
    $counts = [];
    foreach (array_slice($rows, 0, self::EMAIL_SAMPLE_ROWS) as $row) {
      foreach ($row as $index => $value) {
        if (!in_array($index, $used) && Strings::checkEmail($value)) {
          $counts[$index] = ($counts[$index] ?? 0) + 1;
        }
      }
    }
    arsort($counts);

    return count($counts) > 0 ? array_key_first($counts) : null;
  }

  /**
   * @param string $haystack the slug
   * @param array $needles fragments
   * @return bool true if any fragment is contained
   */
  protected function containsAny(string $haystack, array $needles): bool
  {
    foreach ($needles as $needle) {
      if (str_contains($haystack, $needle)) {
        return true;
      }
    }

    return false;
  }

  /**
   * @param array $row a row
   * @return bool true if any cell is an email address, meaning the row is data and not a header
   */
  protected function containsEmail(array $row): bool
  {
    foreach ($row as $cell) {
      if (Strings::checkEmail($cell)) {
        return true;
      }
    }

    return false;
  }

  /**
   * @param array $columns column slugs of the upload
   * @return array field key => column index, only mapped fields, email guaranteed
   */
  protected function getRequestedMapping(array $columns): array
  {
    $requested = is_array($_POST['mapping'] ?? null) ? wp_unslash($_POST['mapping']) : [];
    $mapping = [];
    foreach (self::FIELD_KEYS as $key) {
      $value = $requested[$key] ?? '';
      if (is_numeric($value) && isset($columns[(int) $value])) {
        $mapping[$key] = (int) $value;
      }
    }

    if (!isset($mapping['email'])) {
      $this->sendError(__('Bitte die Spalte mit der E-Mail-Adresse zuordnen.', 'lbwp'));
    }
    if (count(array_unique($mapping)) !== count($mapping)) {
      $this->sendError(__('Jede Spalte kann nur einem Feld zugeordnet werden.', 'lbwp'));
    }

    return $mapping;
  }

  /**
   * Imports on a never saved list (post-new.php) would otherwise be garbage collected with the auto draft
   * @param int $postId the list id
   * @param string $fileName fallback title
   * @return void
   */
  protected function publishAutoDraft(int $postId, string $fileName): void
  {
    $post = get_post($postId);
    if ($post->post_status !== 'auto-draft') {
      return;
    }

    $title = sanitize_text_field(wp_unslash($_POST['title'] ?? ''));
    wp_update_post([
      'ID' => $postId,
      'post_status' => 'draft',
      'post_title' => $title !== '' ? $title : pathinfo($fileName, PATHINFO_FILENAME),
    ]);
  }

  /**
   * @return int the verified list id, sends an error response otherwise
   */
  protected function verifyRequest(): int
  {
    $postId = intval($_POST['postId'] ?? 0);
    $nonce = sanitize_text_field(wp_unslash($_POST['nonce'] ?? ''));
    if (wp_verify_nonce($nonce, self::NONCE) === false || !current_user_can('edit_post', $postId)
      || get_post_type($postId) !== LocalMailService::LIST_TYPE_NAME) {
      $this->sendError(__('Keine Berechtigung.', 'lbwp'));
    }

    return $postId;
  }

  /**
   * @param int $postId the list id
   * @return string the import type used last time
   */
  protected function getCurrentImportType(int $postId): string
  {
    $type = (string) get_post_meta($postId, 'import-type', true);
    return isset($this->getImportTypes()[$type]) ? $type : self::DEFAULT_IMPORT_TYPE;
  }

  /**
   * @return array field key => label
   */
  protected function getFieldLabels(): array
  {
    return [
      'email' => __('E-Mail', 'lbwp'),
      'firstname' => __('Vorname', 'lbwp'),
      'lastname' => __('Nachname', 'lbwp'),
      'salutation' => __('Anrede', 'lbwp'),
    ];
  }

  /**
   * @return array import type => label
   */
  protected function getImportTypes(): array
  {
    return [
      'flush' => __('Bestehende Daten vor dem Import löschen', 'lbwp'),
      'preserve' => __('Bestehende Daten nicht löschen, existierende Datensätze nicht überschreiben', 'lbwp'),
      'override' => __('Bestehende Daten nicht löschen, existierende Datensätze überschreiben', 'lbwp'),
    ];
  }

  /**
   * @param string $token the upload token
   * @return string cache key bound to the token
   */
  protected function getCacheKey(string $token): string
  {
    return 'lms_static_import_' . $token;
  }

  /**
   * @param string $message the error message
   * @return never
   */
  protected function sendError(string $message): never
  {
    WordPress::sendJsonResponse(['success' => false, 'message' => $message]);
  }
}
