<?php

namespace Drupal\Tests\ys_layouts\Kernel;

use Drupal\block_content\Controller\BlockContentController;
use Drupal\Tests\ys_core\Kernel\YsKernelTestBase;

/**
 * Pins the /block/add route to core's block type chooser.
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
   * The route uses core's block type chooser, so the URL needs no type.
   */
  public function testBlockAddRouteUsesBlockTypeChooser(): void {
    $route = $this->container->get('router.route_provider')->getRouteByName('block_content.add_page');

    $this->assertSame('/block/add', $route->getPath());
    $this->assertSame('\\' . BlockContentController::class . '::add', $route->getDefault('_controller'));
    $this->assertSame('Add reusable block', $route->getDefault('_title'));
  }

}
