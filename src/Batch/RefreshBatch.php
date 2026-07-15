<?php

declare(strict_types=1);

namespace Drupal\farm_cattle_prices\Batch;

/**
 * Batch operations for "Discover Barns & Refresh Data".
 *
 * Discovery geocodes each new market at ~1.2s (Nominatim's rate limit) and each
 * barn's prices are a separate API call, so the whole run is long. Chunking it
 * into a batch gives the operator a live progress bar + status messages and
 * keeps any single request well under the PHP time limit.
 */
class RefreshBatch {

  /**
   * How many report metadata rows to process per batch step.
   */
  protected const DISCOVER_CHUNK = 8;

  /**
   * How many barns to pull prices for per batch step.
   */
  protected const PRICE_CHUNK = 3;

  /**
   * Step 1: discover/refresh barns, chunked over the auction reports.
   */
  public static function discover(array &$context): void {
    $api = \Drupal::service('farm_cattle_prices.usda_api');
    $config = \Drupal::config('farm_cattle_prices.settings');

    // First invocation: set up the work.
    if (!isset($context['sandbox']['reports'])) {
      $home = $api->geocodeHome();
      if (!$home) {
        $context['results']['geo_error'] = TRUE;
        $context['finished'] = 1;
        return;
      }
      $context['sandbox']['home'] = $home;
      // Refresh known barns' distances against the new home up front.
      $api->recomputeBarnDistances($home['lat'], $home['lng']);

      $reports = $api->auctionReports();
      if (empty($reports)) {
        $context['results']['http_status'] = $api->getLastHttpStatus();
        $context['results']['found'] = 0;
        $context['finished'] = 1;
        return;
      }
      $context['sandbox']['reports'] = array_values($reports);
      $context['sandbox']['total'] = count($reports);
      $context['sandbox']['offset'] = 0;
      $context['results']['found'] = 0;
    }

    $home = $context['sandbox']['home'];
    $total = $context['sandbox']['total'];
    $end = min($context['sandbox']['offset'] + self::DISCOVER_CHUNK, $total);
    for ($i = $context['sandbox']['offset']; $i < $end; $i++) {
      if ($api->processReport($context['sandbox']['reports'][$i], $home)) {
        $context['results']['found']++;
      }
    }
    $context['sandbox']['offset'] = $end;

    $context['message'] = t('Discovering sale barns near @zip — checked @done of @total markets, @found within range so far.', [
      '@zip' => $config->get('zip_code'),
      '@done' => $end,
      '@total' => $total,
      '@found' => $context['results']['found'],
    ]);
    $context['finished'] = $total > 0 ? ($end / $total) : 1;
  }

  /**
   * Step 2: fetch price data for nearby barns, chunked.
   */
  public static function fetchPrices(array &$context): void {
    $api = \Drupal::service('farm_cattle_prices.usda_api');
    $config = \Drupal::config('farm_cattle_prices.settings');

    if (!isset($context['sandbox']['barns'])) {
      $context['sandbox']['barns'] = array_values($api->nearbyBarns());
      $context['sandbox']['total'] = count($context['sandbox']['barns']);
      $context['sandbox']['offset'] = 0;
      $context['results']['records'] = 0;
    }
    $total = $context['sandbox']['total'];
    if ($total === 0) {
      $context['finished'] = 1;
      return;
    }

    $weeks = (int) ($config->get('weeks_history') ?: 52);
    $end = min($context['sandbox']['offset'] + self::PRICE_CHUNK, $total);
    $last_name = '';
    for ($i = $context['sandbox']['offset']; $i < $end; $i++) {
      $barn = $context['sandbox']['barns'][$i];
      $context['results']['records'] += $api->fetchBarnPrices((int) $barn->slug_id, $weeks);
      $last_name = $barn->name;
    }
    $context['sandbox']['offset'] = $end;

    $context['message'] = t('Fetching prices — @done of @total barns (latest: @name).', [
      '@done' => $end,
      '@total' => $total,
      '@name' => $last_name,
    ]);
    $context['finished'] = $end / $total;
    if ($context['finished'] >= 1) {
      $api->markRefreshed();
    }
  }

  /**
   * Batch finished callback — reports the outcome.
   */
  public static function finished(bool $success, array $results, array $operations): void {
    $messenger = \Drupal::messenger();
    if (!$success) {
      $messenger->addError(t('The refresh did not complete. Check the logs (Reports → Recent log messages).'));
      return;
    }
    if (!empty($results['geo_error'])) {
      $messenger->addError(t('Could not geocode your zip code — check it and try again.'));
      return;
    }
    if (($results['http_status'] ?? NULL) === 401) {
      $messenger->addError(t('Your USDA MARS API key was rejected (401 “User is not found”). Regenerate it at <a href=":url" target="_blank">MyMarketNews</a> and re-enter it above.', [
        ':url' => 'https://mymarketnews.ams.usda.gov/',
      ]));
      return;
    }
    $found = $results['found'] ?? 0;
    if ($found === 0) {
      $messenger->addWarning(t('No sale barns were found within range. Try a larger radius, and confirm USDA reports auctions near your zip.'));
      return;
    }
    $messenger->addStatus(t('Found @b sale barns within range. Imported @r price records.', [
      '@b' => $found,
      '@r' => $results['records'] ?? 0,
    ]));
  }

}
