<?php

namespace Drupal\farm_cattle_prices\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Drupal\farm_cattle_prices\Service\UsdaMarsApiService;

/**
 * Controller for the Farm Cattle Prices dashboard.
 */
class CattlePricesController extends ControllerBase {

  /**
   * @var \Drupal\farm_cattle_prices\Service\UsdaMarsApiService
   */
  protected $usdaApi;

  /**
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * {@inheritdoc}
   */
  public function __construct(ConfigFactoryInterface $config_factory, UsdaMarsApiService $usda_api) {
    $this->configFactory = $config_factory;
    $this->usdaApi = $usda_api;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('config.factory'),
      $container->get('farm_cattle_prices.usda_api')
    );
  }

  /**
   * Human-friendly labels for each price category.
   */
  const CATEGORY_LABELS = [
    'feeder_steer'       => 'Feeder Steers',
    'feeder_heifer'      => 'Feeder Heifers',
    'replacement_heifer' => 'Replacement Heifers',
    'cow_calf_pair'      => 'Cow-Calf Pairs',
    'slaughter_cow'      => 'Slaughter Cows',
  ];

  /**
   * Units label per category.
   */
  const CATEGORY_UNITS = [
    'feeder_steer'       => '$/cwt',
    'feeder_heifer'      => '$/cwt',
    'replacement_heifer' => '$/head',
    'cow_calf_pair'      => '$/pair',
    'slaughter_cow'      => '$/cwt',
  ];

  /**
   * Chart colors per category.
   */
  const CATEGORY_COLORS = [
    'feeder_steer'       => '#2563eb',
    'feeder_heifer'      => '#16a34a',
    'replacement_heifer' => '#d97706',
    'cow_calf_pair'      => '#9333ea',
    'slaughter_cow'      => '#dc2626',
  ];

  /**
   * Renders the main cattle prices dashboard.
   */
  public function dashboard(): array {
    $config = $this->configFactory->get('farm_cattle_prices.settings');
    $zip = $config->get('zip_code');
    $radius = $config->get('radius_miles') ?? 50;
    $weeks = $config->get('weeks_history') ?? 52;
    $chart_type = $config->get('chart_type') ?? 'line';

    // If not configured, show setup prompt.
    if (empty($zip)) {
      return [
        '#theme' => 'farm_cattle_prices_setup',
        '#settings_url' => Url::fromRoute('farm_cattle_prices.settings')->toString(),
        '#attached' => ['library' => ['farm_cattle_prices/dashboard']],
      ];
    }

    $enabled_raw = $config->get('show_categories') ?? [];
    $enabled_categories = is_array($enabled_raw)
      ? array_keys(array_filter($enabled_raw))
      : array_keys(self::CATEGORY_LABELS);

    // Fetch weekly averages and period averages from local DB.
    $weekly_data     = $this->usdaApi->getWeeklyAverages($weeks, $enabled_categories);
    $period_averages = $this->usdaApi->getPeriodAverages($enabled_categories);
    $barns           = $this->usdaApi->getNearbyBarns();

    // Build unified sorted week list across all categories.
    $all_weeks = [];
    foreach ($weekly_data as $cat_weeks) {
      $all_weeks = array_merge($all_weeks, array_keys($cat_weeks));
    }
    $all_weeks = array_unique($all_weeks);
    sort($all_weeks);

    // Build chart.js dataset structure.
    $datasets = [];
    $summary_rows = [];

    foreach ($enabled_categories as $cat) {
      if (!isset(self::CATEGORY_LABELS[$cat])) {
        continue;
      }
      $cat_data = $weekly_data[$cat] ?? [];
      $points = [];
      foreach ($all_weeks as $week) {
        $points[] = isset($cat_data[$week]) ? round($cat_data[$week], 2) : NULL;
      }

      $datasets[] = [
        'label'           => self::CATEGORY_LABELS[$cat] . ' (' . self::CATEGORY_UNITS[$cat] . ')',
        'data'            => $points,
        'borderColor'     => self::CATEGORY_COLORS[$cat],
        'backgroundColor' => self::CATEGORY_COLORS[$cat] . '33',
        'tension'         => 0.3,
        'spanGaps'        => TRUE,
        'fill'            => FALSE,
      ];

      // Most recent week summary.
      if (!empty($cat_data)) {
        $latest_week = max(array_keys($cat_data));
        $latest_val = $cat_data[$latest_week];
        // Previous week for change calculation.
        $sorted_weeks = array_keys($cat_data);
        sort($sorted_weeks);
        $prev_val = count($sorted_weeks) >= 2
          ? $cat_data[$sorted_weeks[count($sorted_weeks) - 2]]
          : NULL;

        $change = $prev_val ? round($latest_val - $prev_val, 2) : NULL;

        $summary_rows[$cat] = [
          'label'       => self::CATEGORY_LABELS[$cat],
          'units'       => self::CATEGORY_UNITS[$cat],
          'latest'      => number_format($latest_val, 2),
          'week'        => $latest_week,
          'change'      => $change,
          'change_pct'  => $prev_val ? round(($change / $prev_val) * 100, 1) : NULL,
          'color'       => self::CATEGORY_COLORS[$cat],
        ];
      }
    }

    // Format week labels as human-readable (Mon DD, YYYY).
    $week_labels = array_map(function ($w) {
      [$year, $week_num] = explode('-', $w);
      $dt = new \DateTime();
      $dt->setISODate((int) $year, (int) $week_num);
      return $dt->format('M d, Y');
    }, $all_weeks);

    $chart_data = [
      'labels'   => $week_labels,
      'datasets' => $datasets,
    ];

    // Last refresh info.
    $last_refresh = $config->get('last_refresh');
    $refresh_display = $last_refresh
      ? date('M j, Y g:i a', $last_refresh)
      : 'Never — visit Settings to fetch data';

    return [
      '#theme'           => 'farm_cattle_prices_dashboard',
      '#zip'             => $zip,
      '#radius'          => $radius,
      '#weeks'           => $weeks,
      '#chart_type'      => $chart_type,
      '#chart_data'      => json_encode($chart_data),
      '#summary'         => $summary_rows,
      '#period_averages' => $period_averages,
      '#barns'           => $barns,
      '#last_refresh'    => $refresh_display,
      '#settings_url'    => Url::fromRoute('farm_cattle_prices.settings')->toString(),
      '#attached'   => [
        'library' => ['farm_cattle_prices/dashboard'],
        'drupalSettings' => [
          'farmCattlePrices' => [
            'chartData' => $chart_data,
            'chartType' => $chart_type,
          ],
        ],
      ],
    ];
  }

  /**
   * Handles the manual data refresh POST request (AJAX).
   */
  public function refreshData(Request $request): JsonResponse {
    // Close the HTTP connection immediately so the browser doesn't have to
    // wait — the user can navigate away and processing continues on the server.
    ignore_user_abort(TRUE);
    set_time_limit(0);

    // Flush response to client now, before the slow work starts.
    $response = new JsonResponse(['status' => 'started']);
    $response->headers->set('Connection', 'close');
    $response->prepare($request);
    $response->sendHeaders();
    $response->sendContent();
    if (function_exists('fastcgi_finish_request')) {
      fastcgi_finish_request();
    }
    elseif (ob_get_level() > 0) {
      ob_end_flush();
      flush();
    }

    // Work runs after the connection is closed.
    $config = $this->configFactory->get('farm_cattle_prices.settings');
    $weeks = $config->get('weeks_history') ?? 52;

    $this->usdaApi->discoverNearbyBarns();
    $this->usdaApi->fetchPriceData((int) $weeks);

    // Return a dummy response (already sent above; Symfony won't re-send).
    return $response;
  }

}
