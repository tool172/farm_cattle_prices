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
 *   - GET /services/v1.2/reports                        => all report metadata (filter market_types[] in PHP)
 *   - GET /services/v1.2/reports/{slug_id}              => price rows for a specific barn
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
   * Nominatim OpenStreetMap geocoding (free, no key, handles city/state well).
   */
  const NOMINATIM_BASE = 'https://nominatim.openstreetmap.org/search';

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
   * States to search when the home zip is near a border.
   * Keyed by state abbrev => neighboring states.
   */
  const STATE_NEIGHBORS = [
    'MO' => ['MO', 'AR', 'KS', 'OK', 'TN', 'KY', 'IL', 'IA', 'NE'],
    'AR' => ['AR', 'MO', 'OK', 'TX', 'TN', 'MS', 'LA'],
    'KS' => ['KS', 'MO', 'OK', 'CO', 'NE'],
    'OK' => ['OK', 'KS', 'MO', 'AR', 'TX', 'NM', 'CO'],
    'TX' => ['TX', 'OK', 'AR', 'LA', 'NM'],
    'NE' => ['NE', 'KS', 'MO', 'IA', 'SD', 'CO', 'WY'],
    'IA' => ['IA', 'MO', 'NE', 'SD', 'MN', 'WI', 'IL'],
    'IL' => ['IL', 'MO', 'IA', 'WI', 'IN', 'KY'],
    'KY' => ['KY', 'MO', 'TN', 'VA', 'WV', 'OH', 'IN', 'IL'],
    'TN' => ['TN', 'KY', 'MO', 'AR', 'MS', 'AL', 'GA', 'NC', 'VA'],
    // Southeast.
    'GA' => ['GA', 'FL', 'AL', 'SC', 'NC', 'TN'],
    'FL' => ['FL', 'GA', 'AL'],
    'AL' => ['AL', 'GA', 'FL', 'MS', 'TN'],
    'MS' => ['MS', 'AL', 'TN', 'AR', 'LA'],
    'SC' => ['SC', 'GA', 'NC', 'TN'],
    'NC' => ['NC', 'SC', 'GA', 'TN', 'VA'],
    'VA' => ['VA', 'NC', 'TN', 'KY', 'WV', 'MD'],
    'LA' => ['LA', 'TX', 'AR', 'MS'],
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
   * HTTP status code of the most recent marsGet() failure, or NULL.
   *
   * @var int|null
   */
  protected $lastHttpStatus = NULL;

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
    $this->lastHttpStatus = NULL;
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
      $decoded = json_decode($body, TRUE);
      // MARS API wraps price-data responses in two formats:
      //   {"stats":{...},"results":[...]}          — general /reports?q= endpoint
      //   [{"stats":{...},"results":[...]}]        — per-slug /reports/{id}?q= endpoint
      // Normalise both to a flat array so all callers receive consistent data.
      if (isset($decoded['results']) && is_array($decoded['results'])) {
        return $decoded['results'];
      }
      if (is_array($decoded) && isset($decoded[0]['results']) && is_array($decoded[0]['results'])) {
        return $decoded[0]['results'];
      }
      return $decoded;
    }
    catch (RequestException $e) {
      $this->lastHttpStatus = $e->getResponse() ? $e->getResponse()->getStatusCode() : NULL;
      if ($this->lastHttpStatus === 401) {
        $this->logger()->error('USDA MARS API rejected the key (401 "User is not found") for @url. Regenerate the key at mymarketnews.ams.usda.gov and re-enter it in settings.', ['@url' => $url]);
      }
      else {
        $this->logger()->error('MARS API request failed for @url: @msg', [
          '@url' => $url,
          '@msg' => $e->getMessage(),
        ]);
      }
      return NULL;
    }
  }

  /**
   * HTTP status of the most recent marsGet() failure (e.g. 401), or NULL.
   */
  public function getLastHttpStatus(): ?int {
    return $this->lastHttpStatus;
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
   * Recomputes every stored barn's distance from a home point.
   *
   * Coordinates are permanent; distance is relative to the home zip, so it is
   * refreshed here whenever the home location changes — independent of the API,
   * so a zip change updates distances even when discovery can't reach USDA.
   */
  public function recomputeBarnDistances(float $home_lat, float $home_lng): void {
    $barns = $this->database->select('farm_cattle_prices_barns', 'b')
      ->fields('b', ['slug_id', 'latitude', 'longitude'])
      ->isNotNull('latitude')
      ->execute();
    foreach ($barns as $barn) {
      if ($barn->longitude === NULL) {
        continue;
      }
      $dist = $this->distanceMiles($home_lat, $home_lng, (float) $barn->latitude, (float) $barn->longitude);
      $this->database->update('farm_cattle_prices_barns')
        ->fields(['distance_miles' => $dist])
        ->condition('slug_id', $barn->slug_id)
        ->execute();
    }
  }

  /**
   * Discovers sell barns within the configured radius and stores them.
   *
   * Strategy:
   *  1. Geocode the home zip code.
   *  2. Determine the home state and its neighbors (to avoid missing cross-border barns).
   *  3. Fetch all Auction Livestock reports from MARS API.
   *  4. Parse city/state from each report title using multiple regex patterns.
   *  5. Pre-filter to reports in plausible states only (performance).
   *  6. Geocode each barn city/state via Nominatim (much more reliable than Census).
   *  7. Calculate distance; store all results, count those within radius.
   *
   * @return int
   *   Number of barns discovered within radius.
   */
  public function discoverNearbyBarns(): int {
    $home = $this->geocodeHome();
    if (!$home) {
      return 0;
    }
    // Refresh known barns' distances against the current home first (works even
    // if the API is unreachable).
    $this->recomputeBarnDistances($home['lat'], $home['lng']);

    $reports = $this->auctionReports();
    if (empty($reports)) {
      return 0;
    }
    $found = 0;
    foreach ($reports as $report) {
      if ($this->processReport($report, $home)) {
        $found++;
      }
    }
    $this->logger()->info('Barn discovery complete: @found within radius of @zip.', [
      '@found' => $found,
      '@zip' => $this->getSettings()->get('zip_code'),
    ]);
    return $found;
  }

  /**
   * Geocodes the configured home zip code. Returns [lat,lng,city,state] or NULL.
   */
  public function geocodeHome(): ?array {
    $zip = $this->getSettings()->get('zip_code');
    if (empty($zip)) {
      $this->logger()->warning('Cannot discover barns: no zip code configured.');
      return NULL;
    }
    $home = $this->geocodeZip($zip);
    if (!$home) {
      $this->logger()->error('Could not geocode home zip code: @zip', ['@zip' => $zip]);
    }
    return $home ?: NULL;
  }

  /**
   * Fetches the MARS report metadata, filtered to Auction Livestock reports.
   *
   * @return array
   *   A list of report metadata (slug_id, report_title, market_types). Empty on
   *   API failure — check getLastHttpStatus() for the cause (e.g. 401).
   */
  public function auctionReports(): array {
    $data = $this->marsGet('/reports');
    if (empty($data)) {
      $this->logger()->error('No data returned from MARS /reports metadata endpoint (status @s).', [
        '@s' => $this->lastHttpStatus ?? 'n/a',
      ]);
      return [];
    }
    $out = [];
    foreach ($data as $report) {
      if (empty($report['slug_id']) || empty($report['report_title'])) {
        continue;
      }
      if (!in_array('Auction Livestock', $report['market_types'] ?? [], TRUE)) {
        continue;
      }
      $out[] = $report;
    }
    return $out;
  }

  /**
   * Processes one auction report: stores/updates the barn, returns within-radius.
   *
   * Known barns just get their distance recomputed (no geocode); new barns are
   * parsed, state-filtered, geocoded, and stored. This is the per-report unit
   * the batch chunks over.
   */
  public function processReport(array $report, array $home): bool {
    $radius = (float) ($this->getSettings()->get('radius_miles') ?? 50);
    $slug = (int) $report['slug_id'];
    $title = (string) $report['report_title'];

    // Known barn: recompute distance against the current home, no geocode.
    $known = $this->database->select('farm_cattle_prices_barns', 'b')
      ->fields('b', ['latitude', 'longitude'])
      ->condition('slug_id', $slug)
      ->execute()
      ->fetchObject();
    if ($known && $known->latitude !== NULL) {
      $dist = $this->distanceMiles($home['lat'], $home['lng'], (float) $known->latitude, (float) $known->longitude);
      $this->database->merge('farm_cattle_prices_barns')
        ->key('slug_id', $slug)
        ->fields(['distance_miles' => $dist, 'last_updated' => time()])
        ->execute();
      return $dist <= $radius;
    }

    // New barn: parse, state-filter, geocode, store.
    $parsed = $this->parseCityStateFromTitle($title);
    if (!$parsed) {
      return FALSE;
    }
    [$city, $state] = $parsed;
    $search_states = self::STATE_NEIGHBORS[$home['state']] ?? NULL;
    if ($search_states !== NULL && !in_array($state, $search_states, TRUE)) {
      return FALSE;
    }
    $coords = $this->geocodeCityState($city, $state);
    if (!$coords) {
      return FALSE;
    }
    $dist = $this->distanceMiles($home['lat'], $home['lng'], $coords['lat'], $coords['lng']);
    $this->database->merge('farm_cattle_prices_barns')
      ->key('slug_id', $slug)
      ->fields([
        'slug_id'        => $slug,
        'name'           => substr($title, 0, 255),
        'city'           => $city,
        'state'          => $state,
        'latitude'       => $coords['lat'],
        'longitude'      => $coords['lng'],
        'market_type'    => 'Auction Livestock',
        'distance_miles' => $dist,
        'last_updated'   => time(),
      ])
      ->execute();
    return $dist <= $radius;
  }

  /**
   * Barns currently within the configured radius (slug_id, name).
   */
  public function nearbyBarns(?float $radius = NULL): array {
    $radius ??= (float) ($this->getSettings()->get('radius_miles') ?? 50);
    return $this->database->select('farm_cattle_prices_barns', 'b')
      ->fields('b', ['slug_id', 'name', 'city', 'state'])
      ->condition('distance_miles', $radius, '<=')
      ->orderBy('distance_miles')
      ->execute()
      ->fetchAll();
  }

  /**
   * Fetches and stores price records for one barn. Returns records stored.
   */
  public function fetchBarnPrices(int $slug, int $weeks = 52): int {
    $start_date = date('m/d/Y', strtotime("-{$weeks} weeks"));
    $end_date = date('m/d/Y');
    $data = $this->marsGet('/reports/' . $slug, [
      'q'           => "report_begin_date={$start_date}:{$end_date}",
      'allSections' => 'true',
    ]);
    if (empty($data)) {
      return 0;
    }
    return $this->storePriceRecords($this->parseReportData($data, $slug));
  }

  /**
   * Records the current time as the last successful refresh.
   */
  public function markRefreshed(): void {
    $this->configFactory->getEditable('farm_cattle_prices.settings')
      ->set('last_refresh', time())
      ->save();
  }

  /**
   * Removes cached barns (and their price records) outside the current radius.
   *
   * Distances are recomputed against the current home first, so pruning always
   * reflects the current zip — not a distance measured from a previous location.
   *
   * @return array
   *   ['barns' => int, 'records' => int] rows removed.
   */
  public function pruneOutsideRadius(): array {
    $home = $this->geocodeHome();
    if ($home) {
      $this->recomputeBarnDistances($home['lat'], $home['lng']);
    }
    $radius = (float) ($this->getSettings()->get('radius_miles') ?? 50);

    $slugs = $this->database->select('farm_cattle_prices_barns', 'b')
      ->fields('b', ['slug_id'])
      ->condition('distance_miles', $radius, '>')
      ->execute()
      ->fetchCol();
    if (empty($slugs)) {
      return ['barns' => 0, 'records' => 0];
    }

    $records = $this->database->delete('farm_cattle_prices_records')
      ->condition('slug_id', $slugs, 'IN')
      ->execute();
    $barns = $this->database->delete('farm_cattle_prices_barns')
      ->condition('slug_id', $slugs, 'IN')
      ->execute();

    $this->logger()->info('Pruned @b barns and @r price records outside @radius mi.', [
      '@b' => $barns,
      '@r' => $records,
      '@radius' => $radius,
    ]);
    return ['barns' => (int) $barns, 'records' => (int) $records];
  }

  /**
   * Parses city and state from a USDA MARS report title.
   *
   * USDA uses several title formats. Examples:
   *   "Joplin Regional Stockyards – Feeder Cattle – Carthage, MO"
   *   "Joplin Regional Stockyards Feeder Cattle - Carthage, MO"
   *   "Springfield Livestock Market – Cattle Auction – Springfield, MO (Wed)"
   *   "Green City Livestock Auction Replacement Cattle Special - Green City, MO"
   *   "Wheeler Livestock Auction – Cattle Auction – Osceola, MO (Thu)"
   *
   * @return array|null
   *   [city, state] or NULL if not parseable.
   */
  protected function parseCityStateFromTitle(string $title): ?array {
    // Pattern 1: "– City Name, ST" or "- City Name, ST" at end or before "("
    // Handles em-dash (–), en-dash (–), and hyphen-minus (-)
    // The city/state is the LAST such occurrence in the title.
    if (preg_match_all(
      '/[\x{2013}\x{2014}\-]\s*([A-Za-z][A-Za-z\s\.]+?),\s*([A-Z]{2})\s*(?:\(|$)/u',
      $title,
      $matches,
      PREG_SET_ORDER
    )) {
      // Take the last match — that's the location, not the market type descriptor.
      $last = end($matches);
      $city = trim($last[1]);
      $state = strtoupper(trim($last[2]));
      if (strlen($state) === 2 && strlen($city) >= 2) {
        return [$city, $state];
      }
    }

    // Pattern 2: "City Name, ST" anywhere near the end of the title.
    if (preg_match('/([A-Za-z][A-Za-z\s\.]+),\s*([A-Z]{2})\s*(?:\(|$)/u', $title, $m)) {
      $city = trim($m[1]);
      $state = strtoupper(trim($m[2]));
      // Sanity check — avoid matching things like "Large 1-2" accidentally.
      if (strlen($state) === 2 && strlen($city) >= 3 && !is_numeric($city)) {
        return [$city, $state];
      }
    }

    return NULL;
  }

  /**
   * Geocodes a city+state using Nominatim (OpenStreetMap).
   *
   * Nominatim handles small US towns far more reliably than the Census
   * geocoder, which requires a full street address.
   *
   * @return array|null Array with 'lat' and 'lng', or NULL.
   */
  protected function geocodeCityState(string $city, string $state): ?array {
    $cid = 'farm_cattle_prices:city:' . strtolower($city . ',' . $state);
    if ($cached = $this->cache->get($cid)) {
      return $cached->data;
    }

    // Nominatim requires a descriptive User-Agent per their usage policy.
    $user_agent = 'farmOS/farm_cattle_prices (farmos.org; contact@farmos.org)';

    // Nominatim enforces a strict 1 req/sec rate limit.
    usleep(1200000);

    try {
      $response = $this->httpClient->request('GET', self::NOMINATIM_BASE, [
        'headers' => [
          'Accept'     => 'application/json',
          'User-Agent' => $user_agent,
        ],
        'query' => [
          'city'            => $city,
          'state'           => $state,
          'country'         => 'US',
          'format'          => 'json',
          'limit'           => 1,
          'addressdetails'  => 0,
        ],
        'timeout' => 10,
      ]);

      $data = json_decode((string) $response->getBody(), TRUE);

      if (!empty($data[0]['lat']) && !empty($data[0]['lon'])) {
        $result = [
          'lat' => (float) $data[0]['lat'],
          'lng' => (float) $data[0]['lon'],
        ];
        // Cache for 30 days — city locations don't change.
        $this->cache->set($cid, $result, time() + 2592000);
        return $result;
      }
    }
    catch (RequestException $e) {
      $this->logger()->debug('Nominatim geocode failed for @city, @state: @msg', [
        '@city'  => $city,
        '@state' => $state,
        '@msg'   => $e->getMessage(),
      ]);
    }

    // Fallback: try with just the state, broader query.
    usleep(1200000);
    try {
      $response = $this->httpClient->request('GET', self::NOMINATIM_BASE, [
        'headers' => [
          'Accept'     => 'application/json',
          'User-Agent' => $user_agent,
        ],
        'query' => [
          'q'      => $city . ', ' . $state . ', USA',
          'format' => 'json',
          'limit'  => 1,
        ],
        'timeout' => 10,
      ]);

      $data = json_decode((string) $response->getBody(), TRUE);

      if (!empty($data[0]['lat']) && !empty($data[0]['lon'])) {
        $result = [
          'lat' => (float) $data[0]['lat'],
          'lng' => (float) $data[0]['lon'],
        ];
        $this->cache->set($cid, $result, time() + 2592000);
        return $result;
      }
    }
    catch (RequestException $e) {
      // Silently skip.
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
    $barns = $this->nearbyBarns();
    if (empty($barns)) {
      $this->logger()->warning('No nearby barns found. Run discoverNearbyBarns() first.');
      return 0;
    }
    $total_stored = 0;
    foreach ($barns as $barn) {
      $total_stored += $this->fetchBarnPrices((int) $barn->slug_id, $weeks);
    }
    $this->markRefreshed();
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
   * Returns weighted average prices for 3-month, 6-month, and 1-year windows.
   *
   * @param array $categories
   *   Optional category filter (empty = all).
   *
   * @return array
   *   Keyed by window ('3mo', '6mo', '1yr'), then by category slug.
   */
  public function getPeriodAverages(array $categories = []): array {
    $settings = $this->getSettings();
    $radius = (float) ($settings->get('radius_miles') ?? 50);

    $barn_ids = $this->database->select('farm_cattle_prices_barns', 'b')
      ->fields('b', ['slug_id'])
      ->condition('distance_miles', $radius, '<=')
      ->execute()
      ->fetchCol();

    if (empty($barn_ids)) {
      return [];
    }

    $now = time();
    $windows = [
      '3mo' => strtotime('-13 weeks', $now),
      '6mo' => strtotime('-26 weeks', $now),
      '1yr' => strtotime('-52 weeks', $now),
    ];

    $query = $this->database->select('farm_cattle_prices_records', 'r')
      ->fields('r', ['category', 'report_date', 'price_avg', 'head_count'])
      ->condition('slug_id', $barn_ids, 'IN')
      ->condition('report_date', min($windows), '>=');

    if (!empty($categories)) {
      $query->condition('category', $categories, 'IN');
    }

    $acc = array_fill_keys(array_keys($windows), []);

    foreach ($query->execute()->fetchAll() as $row) {
      $ts    = (int) $row->report_date;
      $cat   = $row->category;
      $head  = max(1, (int) $row->head_count);
      $price = (float) $row->price_avg;

      foreach ($windows as $key => $start) {
        if ($ts >= $start) {
          $acc[$key][$cat]['total_price'] = ($acc[$key][$cat]['total_price'] ?? 0) + $price * $head;
          $acc[$key][$cat]['total_head']  = ($acc[$key][$cat]['total_head']  ?? 0) + $head;
        }
      }
    }

    $averages = [];
    foreach ($windows as $key => $_) {
      foreach ($acc[$key] as $cat => $agg) {
        $averages[$key][$cat] = $agg['total_head'] > 0
          ? round($agg['total_price'] / $agg['total_head'], 2)
          : NULL;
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
