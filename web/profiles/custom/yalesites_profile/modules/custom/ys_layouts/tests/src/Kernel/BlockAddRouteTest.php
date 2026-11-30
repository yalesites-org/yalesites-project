<?php

namespace Drupal\Tests\ys_layouts\Kernel;

use Drupal\Tests\ys_core\Kernel\YsKernelTestBase;

/**
 * Guards the /block/add route against a custom override that breaks routing.
 *
 * @group ys_layouts
 * @group yalesites
 */
class BlockAddRouteTest extends YsKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'node',
    'block_content',
    'layout_discovery',
    'layout_builder',
    'quick_node_clone',
    'ys_layouts',
  ];

  /**
   * Core owns /block/add; a stale override would break the route rebuild.
   */
  public function testBlockAddRouteIsOwnedByCore(): void {
    $route = $this->container->get('router.route_provider')->getRouteByName('block_content.add_page');

    $this->assertSame('/block/add', $route->getPath());
    $controller = (string) $route->getDefault('_controller');
    if ($controller !== '') {
      [$class, $method] = explode('::', ltrim($controller, '\\'));
      $this->assertTrue(method_exists($class, $method), "Controller $controller must exist.");
    }
  }

  /**
   * The page keeps the "Add reusable block" title editors know.
   */
  public function testBlockAddRouteTitleIsReusableBlock(): void {
    $route = $this->container->get('router.route_provider')->getRouteByName('block_content.add_page');

    $this->assertSame('Add reusable block', $route->getDefault('_title'));
  }

}
