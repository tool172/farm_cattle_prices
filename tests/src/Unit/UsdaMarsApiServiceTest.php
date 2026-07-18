<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_cattle_prices\Unit;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\farm_cattle_prices\Service\UsdaMarsApiService;
use GuzzleHttp\ClientInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the Haversine distance math behind the sale-barn radius search.
 *
 * This is the "within N miles" calculation that gates which auction barns are
 * kept for a home zip — the logic behind the radius bug — so it is unit-tested
 * with known geographic reference points. distanceMiles() uses none of the
 * injected services, so those are mocked purely to construct the service.
 */
#[Group('farm')]
class UsdaMarsApiServiceTest extends UnitTestCase {

  protected UsdaMarsApiService $service;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->service = new UsdaMarsApiService(
      $this->createMock(ClientInterface::class),
      $this->createMock(ConfigFactoryInterface::class),
      $this->createMock(LoggerChannelFactoryInterface::class),
      $this->createMock(Connection::class),
      $this->createMock(CacheBackendInterface::class),
    );
  }

  /**
   * The same point is zero miles from itself.
   */
  public function testZeroDistanceForSamePoint(): void {
    $this->assertSame(0.0, $this->service->distanceMiles(30.8366, -83.9788, 30.8366, -83.9788));
  }

  /**
   * One degree of latitude is ~69 miles anywhere.
   */
  public function testOneDegreeLatitude(): void {
    $this->assertEqualsWithDelta(69.1, $this->service->distanceMiles(0.0, 0.0, 1.0, 0.0), 0.5);
  }

  /**
   * A well-known long-haul pair (NYC → LA) is ~2445 miles.
   */
  public function testKnownLongDistance(): void {
    $miles = $this->service->distanceMiles(40.7128, -74.0060, 34.0522, -118.2437);
    $this->assertEqualsWithDelta(2445, $miles, 20);
  }

  /**
   * The radius boundary behaves: ~48 mi is inside 60, ~69 mi is outside.
   *
   * This is the comparison that decides whether a barn is kept for a home zip.
   */
  public function testRadiusBoundary(): void {
    // 0.7 deg latitude ≈ 48.4 miles — inside a 60-mile radius.
    $inside = $this->service->distanceMiles(31.0, -84.0, 31.7, -84.0);
    $this->assertLessThan(60, $inside);
    // 1.0 deg latitude ≈ 69.1 miles — outside a 60-mile radius.
    $outside = $this->service->distanceMiles(31.0, -84.0, 32.0, -84.0);
    $this->assertGreaterThan(60, $outside);
  }

}
