<?php

namespace Drupal\Tests\ys_views_basic\Unit;

use Drupal\Tests\UnitTestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Pins the calendar AJAX route so content cannot shadow it.
 *
 * A node URL alias beats a module route on the same path, so the path the
 * calendar script posts to must not be one an editor would choose for a page.
 *
 * @group ys_views_basic
 * @group yalesites
 */
class EventsCalendarRoutingTest extends UnitTestCase {

  /**
   * Loads the module's routes.
   */
  private function routes(): array {
    return Yaml::parseFile(dirname(__DIR__, 3) . '/ys_views_basic.routing.yml');
  }

  /**
   * The AJAX endpoint lives under a reserved prefix, not a page-like path.
   */
  public function testAjaxRouteUsesReservedPath(): void {
    $routes = $this->routes();
    $this->assertArrayHasKey('ys_views_basic.events_calendar_ajax', $routes);
    $this->assertSame('/ys-views-basic/ajax/events-calendar', $routes['ys_views_basic.events_calendar_ajax']['path']);
    $this->assertSame(
      $routes['ys_views_basic.events_calendar']['defaults']['_controller'],
      $routes['ys_views_basic.events_calendar_ajax']['defaults']['_controller'],
    );
  }

  /**
   * The legacy path still answers for pages running an older script.
   */
  public function testLegacyRouteIsKept(): void {
    $this->assertSame('/events-calendar', $this->routes()['ys_views_basic.events_calendar']['path']);
  }

}
