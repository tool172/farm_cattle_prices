<?php

namespace Drupal\farm_cattle_prices\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use Drupal\Core\Cache\CacheBackendInterface;

/**
 * Service for fetching cattle price data from the USDA MARS API.
 *
 * Data sources:
 *   - USDA MARS API v1.2: https://marsapi.ams.usda.gov/services/v1.2/
 *   - MyMarketNews: https://mymarketnews.ams.usda.gov/
 *
 * Key API patterns used:
 *   - GET /services/v1.2/marketTypes/Auction Livestock  => all livestock auctions
 *   - GET /services/v1.2/reports/{slug_id}              => report data for a barn
 *   - Filter by commodity: ?q=commodity=Feeder Cattle
 *   - Date range:          ?q=report_begin_date=MM/DD/YYYY:MM/DD/YYYY
 *   - All sections:        &allSections=true
 */
class UsdaMarsApiService {

  /**
   * MARS API base URL.
   */
  const MARS_BASE = 'https://marsapi.ams.usda.gov/services/v1.2';

  /**
   * Zippopotam.us free geocoding API (no key required).
   */
  const ZIP_GEO_API = 'https://api.zippopotam.us/us/';

  /**
   * Category definitions mapping USDA commodity strings to internal keys.
   */
  const CATEGORY_MAP = [
    'feeder_steer'       => ['Feeder Cattle', 'Steers'],
    'feeder_heifer'      => ['Feeder Cattle', 'Heifers'],
    'replacement_heifer' => ['Replacement Cattle', 'Heifers'],
    'cow_calf_pair'      => ['Replacement Cattle', 'Pairs'],
    'slaughter_cow'      => ['Slaughter Cattle', 'Cows'],
  ];

  /**
   * @var \GuzzleHttp\ClientInterface
   */
  protected $httpClient;

  /**
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * @var \Drupal\Core\Logger\LoggerChannelFactoryInterface
   */
  protected $loggerFactory;

  /**
   * @var \Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * @var \Drupal\Core\Cache\CacheBackendInterface
   */
  protected $cache;

  /**
   * Constructs the UsdaMarsApiService.
   */
  public function __construct(
    ClientInterface $http_client,
    ConfigFactoryInterface $config_factory,
    LoggerChannelFactoryInterface $logger_factory,
    Connection $database,
    CacheBackendInterface $cache
  ) {
    $this->httpClient = $http_client;
    $this->configFactory = $config_factory;
    $this->loggerFactory = $logger_factory;
    $this->database = $database;
    $this->cache = $cache;
  }

  /**
   * Returns the configured module settings.
   */
  protected function getSettings() {
    return $this->configFactory->get('farm_cattle_prices.settings');
  }

  /**
   * Returns the logger channel for this module.
   */
  protected function logger() {
    return $this->loggerFactory->get('farm_cattle_prices');
  }

  /**
   * Makes an authenticated GET request to the MARS API.
   *
   * @param string $endpoint
   *   Relative endpoint path (e.g. '/reports/1234').
   * @param array $query
   *   Optional array of query parameters.
   *
   * @return array|null
   *   Decoded JSON response or NULL on failure.
   */
  public function marsGet(string $endpoint, array $query = []): ?array {
    $api_key = $this->getSettings()->get('mars_api_key');
    $url = self::MARS_BASE . $endpoint;

    $options = [
      'headers' => ['Accept' => 'application/json'],
      'timeout' => 30,
    ];

    // MARS API uses HTTP Basic auth: api_key as username, empty password.
    if (!empty($api_key)) {
      $options['auth'] = [$api_key, ''];
    }

    if (!empty($query)) {
      $options['query'] = $query;
    }

    try {
      $response = $this->httpClient->request('GET', $url, $options);
      $body = (string) $response->getBody();
      return json_decode($body, TRUE);
    }
    catch (RequestException $e) {
      $this->logger()->error('MARS API request failed for @url: @msg', [
        '@url' => $url,
        '@msg' => $e->getMessage(),
      ]);
      return NULL;
    }
  }

  /**
   * Geocodes a US zip code to lat/lng using the free Zippopotam API.
   *
   * @param string $zip
   *   5-digit US zip code.
   *
   * @return array|null
   *   Array with 'lat' and 'lng' floats, or NULL on failure.
   */
  public function geocodeZip(string $zip): ?array {
    $cid = 'farm_cattle_prices:zip:' . $zip;
    if ($cached = $this->cache->get($cid)) {
      return $cached->data;
    }

    try {
      $response = $this->httpClient->request('GET', self::ZIP_GEO_API . $zip, [
        'headers' => ['Accept' => 'application/json'],
        'timeout' => 10,
      ]);
      $data = json_decode((string) $response->getBody(), TRUE);
      if (!empty($data['places'][0])) {
        $place = $data['places'][0];
        $result = [
          'lat' => (float) $place['latitude'],
          'lng' => (float) $place['longitude'],
          'city' => $place['place name'],
          'state' => $place['state abbreviation'],
        ];
        // Cache zip geocode for 30 days.
        $this->cache->set($cid, $result, time() + 2592000);
        return $result;
      }
    }
    catch (RequestException $e) {
      $this->logger()->warning('Zip geocode failed for @zip: @msg', [
        '@zip' => $zip,
        '@msg' => $e->getMessage(),
      ]);
    }
    return NULL;
  }

  /**
   * Calculates the distance in miles between two lat/lng points.
   * Uses the Haversine formula.
   */
  public function distanceMiles(float $lat1, float $lng1, float $lat2, float $lng2): float {
    $earth_radius = 3958.8; // miles
    $dlat = deg2rad($lat2 - $lat1);
    $dlng = deg2rad($lng2 - $lng1);
    $a = sin($dlat / 2) ** 2
       + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dlng / 2) ** 2;
    return $earth_radius * 2 * asin(sqrt($a));
  }

  /**
   * Discovers sell barns within the configured radius and stores them.
   *
   * Strategy:
   *  1. Fetch all Auction Livestock market types from MARS.
   *  2. Geocode each barn's city/state (parsed from the report title).
   *  3. Calculate distance from home zip; keep those within radius.
   *  4. Upsert into farm_cattle_prices_barns table.
   *
   * @return int
   *   Number of barns discovered within radius.
   */
  public function discoverNearbyBarns(): int {
    $settings = $this->getSettings();
    $zip = $settings->get('zip_code');
    $radius = (float) ($settings->get('radius_miles') ?? 50);

    if (empty($zip)) {
      $this->logger()->warning('Cannot discover barns: no zip code configured.');
      return 0;
    }

    $home = $this->geocodeZip($zip);
    if (!$home) {
      $this->logger()->error('Could not geocode home zip code: @zip', ['@zip' => $zip]);
      return 0;
    }

    // Fetch all Auction Livestock reports from MARS API.
    $data = $this->marsGet('/marketTypes/Auction%20Livestock');
    if (empty($data)) {
      $this->logger()->error('No data returned from MARS marketTypes/Auction Livestock endpoint.');
      return 0;
    }

    $found = 0;

    foreach ($data as $report) {
      if (empty($report['slug_id']) || empty($report['report_title'])) {
        continue;
      }

      // Only process cattle-related reports.
      $title = strtolower($report['report_title']);
      if (!preg_match('/(cattle|feeder|heifer|replacement|stocker|cow)/i', $title)) {
        continue;
      }

      // Parse city and state from report title.
      // Typical format: "Joplin Regional Stockyards – Feeder Cattle – Carthage, MO"
      $city = NULL;
      $state = NULL;
      if (preg_match('/[–\-]\s*([A-Za-z\s]+),\s*([A-Z]{2})\s*(?:\(|$)/u', $report['report_title'], $m)) {
        $city = trim($m[1]);
        $state = strtoupper(trim($m[2]));
      }

      if (empty($city) || empty($state)) {
        continue;
      }

      // Geocode the barn location using a city+state lookup.
      $barn_coords = $this->geocodeCityState($city, $state);
      if (!$barn_coords) {
        continue;
      }

      $dist = $this->distanceMiles($home['lat'], $home['lng'], $barn_coords['lat'], $barn_coords['lng']);

      // Store barn regardless of distance (we'll filter in queries).
      // Update distance each run since home zip may change.
      $this->database->merge('farm_cattle_prices_barns')
        ->key(['slug_id' => (int) $report['slug_id']])
        ->fields([
          'slug_id' => (int) $report['slug_id'],
          'name' => substr($report['report_title'], 0, 255),
          'city' => $city,
          'state' => $state,
          'latitude' => $barn_coords['lat'],
          'longitude' => $barn_coords['lng'],
          'market_type' => 'Auction Livestock',
          'distance_miles' => $dist,
          'last_updated' => time(),
        ])
        ->execute();

      if ($dist <= $radius) {
        $found++;
      }
    }

    $this->logger()->info('Barn discovery complete. Found @count barns within @radius miles of @zip.', [
      '@count' => $found,
      '@radius' => $radius,
      '@zip' => $zip,
    ]);

    return $found;
  }

  /**
   * Geocodes a city+state combination.
   * Uses a zip-centroid lookup via the Census Geocoder as a fallback.
   *
   * @return array|null Array with 'lat' and 'lng', or NULL.
   */
  protected function geocodeCityState(string $city, string $state): ?array {
    $cid = 'farm_cattle_prices:city:' . strtolower($city . ',' . $state);
    if ($cached = $this->cache->get($cid)) {
      return $cached->data;
    }

    // Use the US Census Geocoder – free, no key required.
    $url = 'https://geocoding.geo.census.gov/geocoder/locations/address';
    try {
      $response = $this->httpClient->request('GET', $url, [
        'query' => [
          'city'       => $city,
          'state'      => $state,
          'benchmark'  => 'Public_AR_Current',
          'format'     => 'json',
        ],
        'timeout' => 10,
      ]);
      $data = json_decode((string) $response->getBody(), TRUE);
      $matches = $data['result']['addressMatches'] ?? [];
      if (!empty($matches[0]['coordinates'])) {
        $coords = $matches[0]['coordinates'];
        $result = ['lat' => (float) $coords['y'], 'lng' => (float) $coords['x']];
        $this->cache->set($cid, $result, time() + 2592000);
        return $result;
      }
    }
    catch (RequestException $e) {
      // Silently skip unresolvable locations.
    }
    return NULL;
  }

  /**
   * Fetches recent price records for all nearby barns and stores them locally.
   *
   * @param int $weeks
   *   Number of weeks of history to fetch (default 52).
   *
   * @return int
   *   Total number of price records stored.
   */
  public function fetchPriceData(int $weeks = 52): int {
    $settings = $this->getSettings();
    $radius = (float) ($settings->get('radius_miles') ?? 50);

    // Get nearby barn slug IDs.
    $barns = $this->database->select('farm_cattle_prices_barns', 'b')
      ->fields('b', ['slug_id', 'name', 'city', 'state'])
      ->condition('distance_miles', $radius, '<=')
      ->execute()
      ->fetchAll();

    if (empty($barns)) {
      $this->logger()->warning('No nearby barns found. Run discoverNearbyBarns() first.');
      return 0;
    }

    $start_date = date('m/d/Y', strtotime("-{$weeks} weeks"));
    $end_date = date('m/d/Y');
    $total_stored = 0;

    foreach ($barns as $barn) {
      // Fetch all sections so we get feeder, replacement, and slaughter data.
      $data = $this->marsGet('/reports/' . $barn->slug_id, [
        'q'           => "report_begin_date={$start_date}:{$end_date}",
        'allSections' => 'true',
      ]);

      if (empty($data)) {
        continue;
      }

      $records = $this->parseReportData($data, $barn->slug_id);
      $total_stored += $this->storePriceRecords($records);
    }

    // Update last refresh timestamp.
    $this->configFactory->getEditable('farm_cattle_prices.settings')
      ->set('last_refresh', time())
      ->save();

    return $total_stored;
  }

  /**
   * Parses raw MARS API report data into normalized price records.
   *
   * @param array $data
   *   Raw decoded JSON from MARS API.
   * @param int $slug_id
   *   The barn's slug ID.
   *
   * @return array
   *   Array of normalized price record arrays ready for DB insert.
   */
  protected function parseReportData(array $data, int $slug_id): array {
    $records = [];
    $now = time();

    // MARS API returns an array of report "sections".
    // Each section has a report_date and an array of price rows.
    foreach ($data as $section) {
      if (empty($section['report_date'])) {
        continue;
      }

      $report_ts = strtotime($section['report_date']);
      if (!$report_ts) {
        continue;
      }

      // Determine category from commodity and class fields.
      $commodity = strtolower($section['commodity'] ?? '');
      $class = strtolower($section['class'] ?? $section['cattle_class'] ?? '');
      $category = $this->detectCategory($commodity, $class, $section);

      if (!$category) {
        continue;
      }

      // Price rows may be at top level or nested under a 'details' key.
      $rows = $section['details'] ?? [$section];

      foreach ($rows as $row) {
        $price_avg = $this->extractFloat($row, ['avg_price', 'wtd_avg', 'price', 'price_avg', 'weighted_avg']);
        if ($price_avg === NULL) {
          continue;
        }

        $records[] = [
          'slug_id'     => $slug_id,
          'report_date' => $report_ts,
          'category'    => $category,
          'weight_low'  => $this->extractFloat($row, ['weight_low', 'low_weight', 'wt_low']),
          'weight_high' => $this->extractFloat($row, ['weight_high', 'high_weight', 'wt_high']),
          'head_count'  => (int) ($row['head'] ?? $row['head_count'] ?? 0),
          'price_low'   => $this->extractFloat($row, ['price_low', 'low_price']),
          'price_high'  => $this->extractFloat($row, ['price_high', 'high_price']),
          'price_avg'   => $price_avg,
          'frame'       => substr((string) ($row['frame'] ?? ''), 0, 32),
          'muscle'      => substr((string) ($row['muscle'] ?? ''), 0, 32),
          'fetched_at'  => $now,
        ];
      }
    }

    return $records;
  }

  /**
   * Detects the price category from MARS API commodity/class fields.
   */
  protected function detectCategory(string $commodity, string $class, array $row): ?string {
    if (strpos($commodity, 'replacement') !== FALSE) {
      if (strpos($class, 'pair') !== FALSE) {
        return 'cow_calf_pair';
      }
      return 'replacement_heifer';
    }
    if (strpos($commodity, 'slaughter') !== FALSE) {
      return 'slaughter_cow';
    }
    if (strpos($commodity, 'feeder') !== FALSE) {
      if (strpos($class, 'heifer') !== FALSE) {
        return 'feeder_heifer';
      }
      return 'feeder_steer';
    }
    return NULL;
  }

  /**
   * Extracts a float from a row using multiple possible key names.
   */
  protected function extractFloat(array $row, array $keys): ?float {
    foreach ($keys as $key) {
      if (isset($row[$key]) && $row[$key] !== '' && $row[$key] !== NULL) {
        $val = filter_var($row[$key], FILTER_VALIDATE_FLOAT);
        if ($val !== FALSE) {
          return $val;
        }
      }
    }
    return NULL;
  }

  /**
   * Stores normalized price records into the database (upsert logic).
   *
   * @return int Number of records inserted/updated.
   */
  protected function storePriceRecords(array $records): int {
    $count = 0;
    foreach ($records as $record) {
      // Use insert/update pattern to avoid duplicate report-date entries.
      $existing = $this->database->select('farm_cattle_prices_records', 'r')
        ->fields('r', ['id'])
        ->condition('slug_id', $record['slug_id'])
        ->condition('report_date', $record['report_date'])
        ->condition('category', $record['category'])
        ->condition('weight_low', $record['weight_low'] ?? 0)
        ->condition('weight_high', $record['weight_high'] ?? 0)
        ->execute()
        ->fetchField();

      if ($existing) {
        $this->database->update('farm_cattle_prices_records')
          ->fields($record)
          ->condition('id', $existing)
          ->execute();
      }
      else {
        $this->database->insert('farm_cattle_prices_records')
          ->fields($record)
          ->execute();
        $count++;
      }
    }
    return $count;
  }

  /**
   * Retrieves aggregated weekly average prices for charting.
   *
   * Returns data grouped by week and category, averaging across all nearby barns.
   *
   * @param int $weeks
   *   Number of weeks of history to return.
   * @param array $categories
   *   Optional filter list of category keys (e.g. ['feeder_steer', 'replacement_heifer']).
   *
   * @return array
   *   Nested array: ['category' => ['YYYY-WW' => avg_price]].
   */
  public function getWeeklyAverages(int $weeks = 52, array $categories = []): array {
    $settings = $this->getSettings();
    $radius = (float) ($settings->get('radius_miles') ?? 50);
    $start_ts = strtotime("-{$weeks} weeks");

    // Get nearby barn IDs.
    $barn_ids = $this->database->select('farm_cattle_prices_barns', 'b')
      ->fields('b', ['slug_id'])
      ->condition('distance_miles', $radius, '<=')
      ->execute()
      ->fetchCol();

    if (empty($barn_ids)) {
      return [];
    }

    $query = $this->database->select('farm_cattle_prices_records', 'r')
      ->fields('r', ['category', 'report_date', 'price_avg', 'head_count'])
      ->condition('slug_id', $barn_ids, 'IN')
      ->condition('report_date', $start_ts, '>=')
      ->orderBy('report_date', 'ASC');

    if (!empty($categories)) {
      $query->condition('category', $categories, 'IN');
    }

    $results = $query->execute()->fetchAll();

    // Group and compute weighted averages per week per category.
    $weekly = [];
    foreach ($results as $row) {
      $week_key = date('Y-W', (int) $row->report_date);
      $cat = $row->category;
      if (!isset($weekly[$cat][$week_key])) {
        $weekly[$cat][$week_key] = ['total_price' => 0, 'total_head' => 0, 'count' => 0];
      }
      $head = max(1, (int) $row->head_count);
      $weekly[$cat][$week_key]['total_price'] += (float) $row->price_avg * $head;
      $weekly[$cat][$week_key]['total_head'] += $head;
      $weekly[$cat][$week_key]['count']++;
    }

    // Compute weighted averages.
    $averages = [];
    foreach ($weekly as $cat => $weeks_data) {
      foreach ($weeks_data as $week => $agg) {
        $averages[$cat][$week] = $agg['total_head'] > 0
          ? round($agg['total_price'] / $agg['total_head'], 2)
          : 0;
      }
    }

    return $averages;
  }

  /**
   * Returns the list of nearby barns with their last report dates.
   *
   * @return array
   */
  public function getNearbyBarns(): array {
    $settings = $this->getSettings();
    $radius = (float) ($settings->get('radius_miles') ?? 50);

    return $this->database->select('farm_cattle_prices_barns', 'b')
      ->fields('b')
      ->condition('distance_miles', $radius, '<=')
      ->orderBy('distance_miles', 'ASC')
      ->execute()
      ->fetchAll();
  }

}
