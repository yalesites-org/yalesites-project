<?php

namespace Drupal\Tests\ys_core\Kernel;

use Drupal\linkit\Utility\LinkitHelper;

/**
 * Tests that Linkit keeps a literal "+" in file paths and decodes "%20".
 *
 * Guards the patches/contrib/linkit/3436733-linkit-7.0.19-plus.patch fix.
 * Linkit 7.0.19 calls urldecode(), which turns "a+b.pdf" into "a b.pdf".
 *
 * @group yalesites
 * @group ys_core
 */
class LinkitPlusSignTest extends YsKernelTestBase {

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
   * A "+" in a file name stays a "+".
   *
   * @covers \Drupal\linkit\Utility\LinkitHelper::uriFromUserInput
   */
  public function testPlusInFileNameIsKept() {
    $this->installEntitySchema('path_alias');
    $dir = $this->publicFilesDir();
    $this->assertSame(
      "base:/$dir/a+b.pdf",
      LinkitHelper::uriFromUserInput("/$dir/a+b.pdf")
    );
  }

  /**
   * An encoded space in a file name is still decoded to a space.
   *
   * @covers \Drupal\linkit\Utility\LinkitHelper::uriFromUserInput
   */
  public function testEncodedSpaceInFileNameIsDecoded() {
    $this->installEntitySchema('path_alias');
    $dir = $this->publicFilesDir();
    $this->assertSame(
      "base:/$dir/a b.pdf",
      LinkitHelper::uriFromUserInput("/$dir/a%20b.pdf")
    );
  }

  /**
   * Returns the public files directory path Linkit compares paths against.
   */
  protected function publicFilesDir(): string {
    return $this->container->get('stream_wrapper_manager')
      ->getViaScheme('public')
      ->getDirectoryPath();
  }

}
