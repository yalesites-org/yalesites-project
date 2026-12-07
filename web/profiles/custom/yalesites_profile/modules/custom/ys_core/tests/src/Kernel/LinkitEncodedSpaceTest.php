<?php

namespace Drupal\Tests\ys_core\Kernel;

use Drupal\linkit\Utility\LinkitHelper;

/**
 * Tests that Linkit decodes "%20" in file paths to a space.
 *
 * We run stock Linkit 7.0.19. A "+" in a file name is not supported and
 * editors are told not to use one (YaleSites-Internal#2439).
 *
 * @group yalesites
 * @group ys_core
 */
class LinkitEncodedSpaceTest extends YsKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'filter',
    'path_alias',
    'path',
    'linkit',
  ];

  /**
   * An encoded space in a file name is decoded to a space.
   *
   * @covers \Drupal\linkit\Utility\LinkitHelper::uriFromUserInput
   */
  public function testEncodedSpaceInFileNameIsDecoded() {
    $this->installEntitySchema('path_alias');
    $dir = $this->container->get('stream_wrapper_manager')
      ->getViaScheme('public')
      ->getDirectoryPath();
    $this->assertSame(
      "base:/$dir/a b.pdf",
      LinkitHelper::uriFromUserInput("/$dir/a%20b.pdf")
    );
  }

}
