# Farm Cattle Prices — farmOS Module

A farmOS 4.x module that connects to the **USDA MARS (MyMarketNews) API** to pull weekly cattle auction prices from all sell barns within a configurable radius of your farm's zip code. Prices are charted over time and displayed in summary cards and data tables.

---

## Features

- 🐄 **Live USDA data** — pulls from the official USDA Agricultural Marketing Service MARS API v1.2
- 📍 **Location-based** — automatically discovers all USDA-reported sell barns within your chosen radius (default 50 miles)
- 📊 **Price categories tracked:**
  - Feeder Steers ($/cwt by weight class, e.g. 400–500 lb, 500–600 lb, etc.)
  - Feeder Heifers ($/cwt)
  - Replacement Heifers ($/head)
  - Cow-Calf Pairs ($/pair)
  - Slaughter Cows ($/cwt)
- 📈 **Interactive Chart.js charts** — line or bar, configurable history (13–104 weeks)
- 🔄 **Auto-refresh via cron** — weekly by default, configurable
- 💾 **Local database cache** — fast page loads, no API hit on every view
- 🔗 **Deep links** to each barn's full USDA report page

---

## Installation

### Requirements
- farmOS 4.x (Drupal 10)
- PHP 8.1+
- Outbound HTTPS access to:
  - `marsapi.ams.usda.gov`
  - `api.zippopotam.us` (zip geocoding, free, no key)
  - `geocoding.geo.census.gov` (city/state geocoding, free, no key)

### Steps

1. **Copy the module** into your farmOS instance:
   ```bash
   # If using Docker:
   docker cp farm_cattle_prices/ <container>:/opt/drupal/web/modules/custom/

   # Or place it at:
   /opt/drupal/web/modules/custom/farm_cattle_prices/
   ```

2. **Enable the module:**
   ```bash
   drush en farm_cattle_prices -y
   drush cr
   ```
   Or via the Drupal UI: Admin → Extend → search "Farm Cattle Prices" → Install.

3. **Visit Settings:** Navigate to **Farm → Cattle Prices → Settings** (or `/farm/cattle-prices/settings`) and configure:
   - Your farm's 5-digit zip code
   - Search radius (miles)
   - Optional: USDA MARS API key (free registration at mymarketnews.ams.usda.gov)
   - Display preferences

4. **Run initial data pull:** Click **"Discover Barns & Refresh Data Now"** in Settings.

5. **View the dashboard:** Navigate to **Farm → Cattle Prices** (or `/farm/cattle-prices`).

---

## USDA API Key

The MARS API works without authentication, but a free API key provides higher rate limits and is recommended for production use.

**Register at:** https://mymarketnews.ams.usda.gov/user/register

Once registered, find your API key in your profile and paste it into the module settings.

---

## How Location Matching Works

The module uses a three-step process to find barns near you:

1. **Fetch all Auction Livestock reports** from `marsapi.ams.usda.gov/services/v1.2/marketTypes/Auction%20Livestock`
2. **Parse city/state** from each report's title (e.g., "Joplin Regional Stockyards – Carthage, MO")
3. **Geocode** each barn's city/state using the free US Census Geocoder
4. **Calculate distance** using the Haversine formula; include barns within your radius

Geocoding results are cached for 30 days to avoid redundant API calls.

---

## Data Structure

### Price Categories

| Category | Description | Units |
|---|---|---|
| `feeder_steer` | Steers sold at auction, grouped by weight class | $/cwt |
| `feeder_heifer` | Heifers sold at auction, grouped by weight class | $/cwt |
| `replacement_heifer` | Open or bred heifers for herd rebuilding | $/head |
| `cow_calf_pair` | Cows with nursing calves | $/pair |
| `slaughter_cow` | Cull cows sold for harvest | $/cwt |

### Database Tables

**`farm_cattle_prices_barns`** — discovered sell barns with location/distance data

**`farm_cattle_prices_records`** — weekly price records per barn per category

---

## Cron / Automatic Refresh

The module hooks into Drupal's standard cron system (`hook_cron`). The default interval is **weekly** (configurable to daily or biweekly in Settings).

To run manually via Drush:
```bash
drush cron
```

Or trigger via the Settings page "Refresh Data Now" button.

---

## Permissions

| Permission | Default Role |
|---|---|
| `access farm cattle prices` | Authenticated users |
| `administer farm cattle prices` | Administrator |

Configure at Admin → People → Permissions.

---

## USDA API Reference

- **API Base:** `https://marsapi.ams.usda.gov/services/v1.2/`
- **All auction livestock:** `/marketTypes/Auction%20Livestock`
- **Report data:** `/reports/{slug_id}?q=report_begin_date=MM/DD/YYYY:MM/DD/YYYY&allSections=true`
- **Authentication:** HTTP Basic, API key as username, empty password
- **Documentation:** https://mymarketnews.ams.usda.gov/mymarketnews-api
- **Rate limits:** 100,000 records per request; no hard rate limit with API key

---

## Troubleshooting

**No barns appearing:**
- Verify your zip code is correct
- Try increasing your radius
- Check that the USDA geocoder can resolve your nearby cities
- Review Drupal logs: Admin → Reports → Recent log messages → filter by `farm_cattle_prices`

**No price data:**
- Confirm barns were discovered first (run "Discover Barns" step)
- Not all barns report all categories; seasonal sales may have gaps
- Check USDA site directly: https://mymarketnews.ams.usda.gov/

**API errors:**
- Verify outbound HTTPS is not blocked by your hosting environment
- Try adding an API key (Settings page)
- Check Drupal watchdog logs for specific error messages

---

## Developer Notes

The service class `UsdaMarsApiService` is registered as `farm_cattle_prices.usda_api` and can be injected into any other module or service:

```php
/** @var \Drupal\farm_cattle_prices\Service\UsdaMarsApiService $api */
$api = \Drupal::service('farm_cattle_prices.usda_api');
$averages = $api->getWeeklyAverages(26, ['feeder_steer', 'replacement_heifer']);
```

---

## License

GPL-2.0-or-later (same as Drupal / farmOS)
