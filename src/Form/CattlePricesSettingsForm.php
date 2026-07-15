<?php

namespace Drupal\farm_cattle_prices\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\farm_cattle_prices\Service\UsdaMarsApiService;

/**
 * Settings form for Farm Cattle Prices module.
 */
class CattlePricesSettingsForm extends ConfigFormBase {

  /**
   * @var \Drupal\farm_cattle_prices\Service\UsdaMarsApiService
   */
  protected $usdaApi;

  /**
   * Constructs the settings form.
   *
   * ConfigFormBase added a required $typed_config_manager parameter in
   * Drupal 11. We accept it here and pass it up so the form works on
   * both Drupal 10 and Drupal 11.
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    UsdaMarsApiService $usda_api,
    ?TypedConfigManagerInterface $typed_config_manager = NULL
  ) {
    // Drupal 11 requires the second argument; Drupal 10 does not.
    if ($typed_config_manager !== NULL) {
      parent::__construct($config_factory, $typed_config_manager);
    }
    else {
      parent::__construct($config_factory);
    }
    $this->usdaApi = $usda_api;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('config.factory'),
      $container->get('farm_cattle_prices.usda_api'),
      $container->get('config.typed')
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames() {
    return ['farm_cattle_prices.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'farm_cattle_prices_settings_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $config = $this->config('farm_cattle_prices.settings');

    $form['location'] = [
      '#type'  => 'fieldset',
      '#title' => $this->t('Your Farm Location'),
    ];

    $form['location']['zip_code'] = [
      '#type'          => 'textfield',
      '#title'         => $this->t('Home Zip Code'),
      '#description'   => $this->t('5-digit US zip code of your farm. The module will find all USDA-reported sell barns within the radius below.'),
      '#default_value' => $config->get('zip_code'),
      '#required'      => TRUE,
      '#size'          => 10,
      '#maxlength'     => 5,
    ];

    $form['location']['radius_miles'] = [
      '#type'          => 'number',
      '#title'         => $this->t('Search Radius (miles)'),
      '#description'   => $this->t('Sell barns within this many miles of your zip code will be included in price averages.'),
      '#default_value' => $config->get('radius_miles') ?? 50,
      '#min'           => 10,
      '#max'           => 500,
      '#step'          => 5,
      '#required'      => TRUE,
    ];

    $form['api'] = [
      '#type'  => 'fieldset',
      '#title' => $this->t('USDA MARS API'),
    ];

    $form['api']['mars_api_key'] = [
      '#type'          => 'textfield',
      '#title'         => $this->t('USDA MARS API Key'),
      '#description'   => $this->t(
        'Register for a free API key at <a href=":url" target="_blank">MyMarketNews.ams.usda.gov</a>. '
        . 'The API works without a key but registration is recommended for higher rate limits.',
        [':url' => 'https://mymarketnews.ams.usda.gov/user/register']
      ),
      '#default_value' => $config->get('mars_api_key'),
    ];

    $form['display'] = [
      '#type'  => 'fieldset',
      '#title' => $this->t('Display Options'),
    ];

    $form['display']['weeks_history'] = [
      '#type'          => 'select',
      '#title'         => $this->t('History to Display'),
      '#options'       => [
        13  => $this->t('13 weeks (3 months)'),
        26  => $this->t('26 weeks (6 months)'),
        52  => $this->t('52 weeks (1 year)'),
        104 => $this->t('104 weeks (2 years)'),
      ],
      '#default_value' => $config->get('weeks_history') ?? 52,
    ];

    $form['display']['show_categories'] = [
      '#type'  => 'checkboxes',
      '#title' => $this->t('Price Categories to Display'),
      '#options' => [
        'feeder_steer'       => $this->t('Feeder Steers ($/cwt)'),
        'feeder_heifer'      => $this->t('Feeder Heifers ($/cwt)'),
        'replacement_heifer' => $this->t('Replacement Heifers ($/head)'),
        'cow_calf_pair'      => $this->t('Cow-Calf Pairs ($/pair)'),
        'slaughter_cow'      => $this->t('Slaughter Cows ($/cwt)'),
      ],
      '#default_value' => array_keys(array_filter($config->get('show_categories') ?? [])),
    ];

    $form['display']['chart_type'] = [
      '#type'          => 'select',
      '#title'         => $this->t('Chart Type'),
      '#options'       => [
        'line' => $this->t('Line Chart'),
        'bar'  => $this->t('Bar Chart'),
      ],
      '#default_value' => $config->get('chart_type') ?? 'line',
    ];

    $form['refresh'] = [
      '#type'  => 'fieldset',
      '#title' => $this->t('Data Refresh'),
    ];

    $last = $config->get('last_refresh');
    $form['refresh']['last_refresh_display'] = [
      '#type'   => 'item',
      '#title'  => $this->t('Last Data Refresh'),
      '#markup' => $last ? $this->t('@date', ['@date' => date('F j, Y g:i a', $last)]) : $this->t('Never'),
    ];

    $form['refresh']['refresh_interval'] = [
      '#type'          => 'select',
      '#title'         => $this->t('Auto-Refresh Interval'),
      '#description'   => $this->t('How often to automatically pull fresh data from USDA (via cron).'),
      '#options'       => [
        86400   => $this->t('Daily'),
        604800  => $this->t('Weekly'),
        1209600 => $this->t('Every 2 weeks'),
      ],
      '#default_value' => $config->get('refresh_interval') ?? 604800,
    ];

    $form['refresh']['run_now'] = [
      '#type'        => 'submit',
      '#value'       => $this->t('Discover Barns & Refresh Data Now'),
      '#submit'      => ['::refreshNow'],
      '#button_type' => 'secondary',
    ];

    $form['refresh']['prune'] = [
      '#type'        => 'submit',
      '#value'       => $this->t('Remove cached data outside my radius'),
      '#submit'      => ['::pruneCache'],
      '#button_type' => 'secondary',
      '#description'  => $this->t('Deletes barns (and their price history) farther than the radius above — handy after changing zip codes. They are re-fetched next time you discover.'),
      '#attributes'  => [
        'onclick' => 'return confirm(' . json_encode((string) $this->t('Remove all cached barns and price history outside your current radius?')) . ');',
      ],
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    $zip = $form_state->getValue('zip_code');
    if (!preg_match('/^\d{5}$/', $zip)) {
      $form_state->setErrorByName('zip_code', $this->t('Please enter a valid 5-digit US zip code.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $this->config('farm_cattle_prices.settings')
      ->set('zip_code', $form_state->getValue('zip_code'))
      ->set('radius_miles', (int) $form_state->getValue('radius_miles'))
      ->set('mars_api_key', trim($form_state->getValue('mars_api_key')))
      ->set('weeks_history', (int) $form_state->getValue('weeks_history'))
      ->set('show_categories', $form_state->getValue('show_categories'))
      ->set('chart_type', $form_state->getValue('chart_type'))
      ->set('refresh_interval', (int) $form_state->getValue('refresh_interval'))
      ->save();

    parent::submitForm($form, $form_state);
  }

  /**
   * Submit handler for the "Refresh Now" button.
   */
  public function refreshNow(array &$form, FormStateInterface $form_state) {
    // Save settings first so the batch uses the updated zip/radius/key.
    $this->submitForm($form, $form_state);

    if (empty($this->config('farm_cattle_prices.settings')->get('mars_api_key'))) {
      $this->messenger()->addError($this->t('Enter your USDA MARS API key first, then refresh.'));
      return;
    }

    // Discovery geocodes each new market (~1.2s) and each barn is a separate
    // API call, so run it as a batch with a live progress bar + status updates.
    batch_set([
      'title' => $this->t('Discovering barns & refreshing cattle prices'),
      'init_message' => $this->t('Starting…'),
      'progress_message' => $this->t('@current of @total steps'),
      'operations' => [
        ['\Drupal\farm_cattle_prices\Batch\RefreshBatch::discover', []],
        ['\Drupal\farm_cattle_prices\Batch\RefreshBatch::fetchPrices', []],
      ],
      'finished' => '\Drupal\farm_cattle_prices\Batch\RefreshBatch::finished',
    ]);
  }

  /**
   * Submit handler for "Remove cached data outside my radius".
   */
  public function pruneCache(array &$form, FormStateInterface $form_state) {
    // Save settings first so pruning uses the current zip/radius.
    $this->submitForm($form, $form_state);

    $result = $this->usdaApi->pruneOutsideRadius();
    if ($result['barns'] === 0) {
      $this->messenger()->addStatus($this->t('Nothing to remove — all cached barns are within your radius.'));
    }
    else {
      $this->messenger()->addStatus($this->t(
        'Removed @b barns and @r price records outside your @radius-mile radius.',
        ['@b' => $result['barns'], '@r' => $result['records'], '@radius' => $this->config('farm_cattle_prices.settings')->get('radius_miles')]
      ));
    }
  }

}
