<?php

namespace Drupal\Tests\ys_layouts\Kernel;

use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\Tests\ys_core\Kernel\YsKernelTestBase;
use Symfony\Component\HttpFoundation\Request;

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
   * The page renders the "Add reusable block" title editors know.
   *
   * Core sets a _title_callback, which wins over _title, so resolve the title
   * the way a request does instead of reading the route default.
   */
  public function testBlockAddRouteTitleIsReusableBlock(): void {
    $route = $this->container->get('router.route_provider')->getRouteByName('block_content.add_page');
    $request = Request::create('/block/add');
    $request->attributes->add($route->getDefaults());
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, $route);

    $title = $this->container->get('title_resolver')->getTitle($request, $route);

    $this->assertSame('Add reusable block', (string) $title);
  }

}
