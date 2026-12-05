<?php

namespace LBWP\Theme\Component;

use LBWP\Module\Frontend\HTMLCache;
use LBWP\Theme\Base\Component;
use LBWP\Util\File;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Public REST endpoint to autocomplete swiss zip codes and cities. A query with digits searches zips by prefix,
 * text searches cities by word prefix, "2502 bi" combines both. Every result contains zip, city and canton.
 * The prepared index and every query result live in the object cache, so a typical request never touches the file.
 * Successful responses are kept by HTMLCache for some minutes, so the rate limit only counts uncached queries.
 * Themes register it as component and may extend it to override data source, limits or matching.
 * Usage: GET /wp-json/lbwp/zip-city/search?q=biel&limit=10
 * @package LBWP\Theme\Component
 * @author Michael Sebel <michael@comotive.ch>
 */
class ZipCityAutocomplete extends Component
{
  /**
   * REST namespace and route
   */
  const string REST_NAMESPACE = 'lbwp/zip-city';
  const string REST_ROUTE = 'search';
  /**
   * Object cache group for index, results and rate limit counters
   */
  const string CACHE_GROUP = 'ZipCityAutocomplete';
  /**
   * Version of the index format, increase on changes of buildIndex() to invalidate cached indexes
   */
  const int INDEX_VERSION = 4;
  /**
   * Lifetime of the index and query results in the object cache
   */
  const int CACHE_TTL = 604800;
  /**
   * Minimum and maximum query length, default and maximum number of results
   */
  const int MIN_QUERY_LENGTH = 2;
  const int MAX_QUERY_LENGTH = 50;
  const int DEFAULT_LIMIT = 10;
  const int MAX_LIMIT = 50;
  /**
   * Requests per ip within the rate limit window (generous, since schools and companies share one ip)
   */
  const int RATE_LIMIT = 120;
  const int RATE_WINDOW = 60;
  /**
   * Browser cache lifetime of a successful response
   */
  const int BROWSER_CACHE_TTL = 86400;
  /**
   * Positions of the values in an index entry
   */
  const int ENTRY_ZIP = 0;
  const int ENTRY_CITY = 1;
  const int ENTRY_CANTON = 2;
  const int ENTRY_NORMALIZED = 3;
  const int ENTRY_TRANSCRIBED = 4;
  /**
   * @var array|null index of the current request
   */
  protected ?array $index = null;

  /**
   * Registers the REST route
   * @return void
   */
  public function init(): void
  {
    add_action('rest_api_init', [$this, 'registerRoutes']);
  }

  /**
   * Registers the public search route
   * @return void
   */
  public function registerRoutes(): void
  {
    register_rest_route(static::REST_NAMESPACE, '/' . static::REST_ROUTE, [
      'methods' => 'GET',
      'callback' => [$this, 'handleSearch'],
      'permission_callback' => '__return_true',
      'args' => [
        'q' => ['type' => 'string', 'required' => true],
        'limit' => ['type' => 'integer', 'required' => false, 'default' => static::DEFAULT_LIMIT]
      ]
    ]);
  }

  /**
   * Answers a search request with a list of zip/city/canton entries
   * @param WP_REST_Request $request the request
   * @return WP_REST_Response list of results or an error
   */
  public function handleSearch(WP_REST_Request $request): WP_REST_Response
  {
    if (!$this->withinRateLimit()) {
      HTMLCache::avoidCache();
      $response = new WP_REST_Response(['code' => 'rate_limited', 'message' => __('Zu viele Anfragen.', 'lbwp')], 429);
      $response->header('Retry-After', (string) static::RATE_WINDOW);
      $response->header('Cache-Control', 'no-store');
      return $response;
    }

    $query = $this->normalize(mb_substr(sanitize_text_field((string) $request->get_param('q')), 0, static::MAX_QUERY_LENGTH));
    $limit = max(1, min(static::MAX_LIMIT, intval($request->get_param('limit'))));
    $results = mb_strlen($query) < static::MIN_QUERY_LENGTH ? [] : $this->getCachedResults($query, $limit);

    $response = new WP_REST_Response($results, 200);
    $response->header('Cache-Control', 'public, max-age=' . static::BROWSER_CACHE_TTL);
    return $response;
  }

  /**
   * Searches the index, loading the result from the object cache if possible
   * @param string $query normalized query
   * @param int $limit maximum number of results
   * @return array list of ['zip' => …, 'city' => …, 'canton' => …]
   */
  public function getCachedResults(string $query, int $limit): array
  {
    $key = 'result_' . $this->getIndexVersion() . '_' . md5($query . '|' . $limit);
    $results = wp_cache_get($key, static::CACHE_GROUP);
    if (is_array($results)) {
      return $results;
    }

    $results = $this->search($query, $limit);
    wp_cache_set($key, $results, static::CACHE_GROUP, static::CACHE_TTL);
    return $results;
  }

  /**
   * Searches the index by zip prefix, city word prefix or both ("2502 biel")
   * @param string $query normalized query
   * @param int $limit maximum number of results
   * @return array list of ['zip' => …, 'city' => …, 'canton' => …]
   */
  public function search(string $query, int $limit): array
  {
    [$zip, $city] = $this->parseQuery($query);
    $matches = [];
    foreach ($this->getIndex() as $entry) {
      if ($zip !== '' && !str_starts_with($entry[static::ENTRY_ZIP], $zip)) {
        continue;
      }
      $rank = $city === '' ? 0 : $this->rankEntry($entry, $city);
      if ($rank >= 0) {
        $matches[] = [$rank, $entry];
      }
    }

    $order = $city === '' ? [static::ENTRY_ZIP, static::ENTRY_NORMALIZED] : [static::ENTRY_NORMALIZED, static::ENTRY_ZIP];
    usort($matches, fn($a, $b) => [$a[0], $a[1][$order[0]], $a[1][$order[1]]] <=> [$b[0], $b[1][$order[0]], $b[1][$order[1]]]);
    return array_map(fn($match) => $this->formatEntry($match[1]), array_slice($matches, 0, $limit));
  }

  /**
   * Splits a query into a zip prefix and a city part
   * @param string $query normalized query
   * @return array [zip prefix, city part], each may be empty
   */
  protected function parseQuery(string $query): array
  {
    if (preg_match('/^(\d{1,4})(?:\s+(.*))?$/', $query, $parts)) {
      return [$parts[1], trim($parts[2] ?? '')];
    }
    return ['', $query];
  }

  /**
   * Ranks an entry by its plain and its transcribed city name ("zurich" and "zuerich" both find Zürich)
   * @param array $entry index entry
   * @param string $query normalized city query
   * @return int best rank of both names, -1 = no match
   */
  protected function rankEntry(array $entry, string $query): int
  {
    $rank = $this->rankCity($entry[static::ENTRY_NORMALIZED], $query);
    if ($rank !== 0 && $entry[static::ENTRY_TRANSCRIBED] !== '') {
      $transcribed = $this->rankCity($entry[static::ENTRY_TRANSCRIBED], $query);
      $rank = $transcribed >= 0 && ($rank < 0 || $transcribed < $rank) ? $transcribed : $rank;
    }
    return $rank;
  }

  /**
   * Ranks how well a city matches the query
   * @param string $city normalized city name
   * @param string $query normalized city query
   * @return int 0 = city starts with query, 1 = a later word starts with query, -1 = no match
   */
  protected function rankCity(string $city, string $query): int
  {
    if (str_starts_with($city, $query)) {
      return 0;
    }
    return str_contains(' ' . $city, ' ' . $query) ? 1 : -1;
  }

  /**
   * Converts an index entry to the public result format
   * @param array $entry index entry
   * @return array ['zip' => …, 'city' => …, 'canton' => …]
   */
  protected function formatEntry(array $entry): array
  {
    return [
      'zip' => $entry[static::ENTRY_ZIP],
      'city' => $entry[static::ENTRY_CITY],
      'canton' => $entry[static::ENTRY_CANTON]
    ];
  }

  /**
   * Lowercases, removes accents and reduces separators to single spaces, so "Biel/Bienne" matches "bienne".
   * The locale is fixed, as remove_accents() would turn "ü" into "ue" on german sites only.
   * @param string $text any text
   * @param string $locale en_US maps "ü" to "u", de_CH maps it to "ue"
   * @return string normalized text
   */
  public function normalize(string $text, string $locale = 'en_US'): string
  {
    $text = remove_accents(mb_strtolower(trim($text)), $locale);
    return trim(preg_replace('/[^a-z0-9]+/', ' ', $text));
  }

  /**
   * Gets the index from the current request, the object cache or builds it from the data files
   * @return array list of [zip, city, canton, normalized city, transcribed city]
   */
  public function getIndex(): array
  {
    if ($this->index !== null) {
      return $this->index;
    }

    $key = 'index_' . $this->getIndexVersion();
    $index = wp_cache_get($key, static::CACHE_GROUP);
    if (!is_array($index) || count($index) === 0) {
      $index = $this->buildIndex();
      wp_cache_set($key, $index, static::CACHE_GROUP, static::CACHE_TTL);
    }

    $this->index = $index;
    return $this->index;
  }

  /**
   * Builds the index from the zip file, a zip with multiple cities ("A, B") gets one entry per city
   * @return array list of [zip, city, canton, normalized city, transcribed city or empty if equal], sorted by zip
   */
  protected function buildIndex(): array
  {
    $data = json_decode((string) file_get_contents($this->getDataFile()), true);
    if (!is_array($data)) {
      return [];
    }

    $cantons = $this->loadCantons();
    $index = [];
    foreach ($data as $zip => $item) {
      $zip = (string) $zip;
      foreach (array_unique(array_map('trim', explode(',', $item['city']))) as $city) {
        $normalized = $this->normalize($city);
        $transcribed = $this->normalize($city, 'de_CH');
        $index[] = [$zip, $city, $cantons[$zip] ?? '', $normalized, $transcribed === $normalized ? '' : $transcribed];
      }
    }
    return $index;
  }

  /**
   * Loads the zip to canton map from the geonames source of the json file (complete, unlike zip-canton-map.csv)
   * @return array zip => canton abbreviation
   */
  protected function loadCantons(): array
  {
    $cantons = [];
    $handle = fopen($this->getCantonFile(), 'r');
    if ($handle === false) {
      return $cantons;
    }
    while (($row = fgetcsv($handle, 0, "\t", '"', '')) !== false) {
      if (count($row) >= 5 && !isset($cantons[$row[1]])) {
        $cantons[$row[1]] = $row[4];
      }
    }
    fclose($handle);
    return $cantons;
  }

  /**
   * Version of the cached index, changes with the data files and the index format
   * @return string version string
   */
  protected function getIndexVersion(): string
  {
    return static::INDEX_VERSION . '_' . filemtime($this->getDataFile()) . '_' . filemtime($this->getCantonFile());
  }

  /**
   * @return string absolute path of the zip/city json file
   */
  protected function getDataFile(): string
  {
    return File::getResourcePath() . '/libraries/ch-latlng/ch-latlng.json';
  }

  /**
   * @return string absolute path of the tab separated geonames file with the canton in the fifth column
   */
  protected function getCantonFile(): string
  {
    return File::getResourcePath() . '/libraries/ch-latlng/ch-latlng.txt';
  }

  /**
   * Counts the request of the current ip in a fixed window and tells if it is still allowed
   * @return bool true if the request is within the limit
   */
  protected function withinRateLimit(): bool
  {
    $limit = (int) apply_filters('lbwp_zip_city_rate_limit', static::RATE_LIMIT);
    if ($limit <= 0) {
      return true;
    }

    $key = 'rate_' . md5($_SERVER['REMOTE_ADDR'] ?? '') . '_' . floor(time() / static::RATE_WINDOW);
    $count = intval(wp_cache_get($key, static::CACHE_GROUP));
    if ($count >= $limit) {
      return false;
    }
    wp_cache_set($key, $count + 1, static::CACHE_GROUP, static::RATE_WINDOW * 2);
    return true;
  }
}
