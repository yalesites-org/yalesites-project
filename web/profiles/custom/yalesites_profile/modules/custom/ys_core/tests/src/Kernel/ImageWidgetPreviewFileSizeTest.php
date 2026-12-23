<?php

namespace Drupal\Tests\ys_core\Kernel;

use Drupal\file\Entity\File;
use Drupal\ys_core\Hook\PreprocessHooks;

/**
 * Tests that the image widget preview shows the saved file's size.
 *
 * Site Settings previews the saved favicon with ys_core's image widget
 * preprocess. It used format_size(), which Drupal 11 removed, so the page
 * crashed for any site with a favicon already saved.
 *
 * @group ys_core
 * @group yalesites
 */
class ImageWidgetPreviewFileSizeTest extends YsKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'file',
    'field',
    'image',
    'ys_core',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installSchema('file', 'file_usage');
    $this->installConfig(['system']);
  }

  /**
   * A saved file's size renders next to its filename without a fatal error.
   */
  public function testSavedFileSizeIsShown(): void {
    $uri = 'public://favicon-test.png';
    file_put_contents($uri, str_repeat('a', 2048));
    $file = File::create(['uri' => $uri, 'filename' => 'favicon-test.png']);
    $file->setPermanent();
    $file->save();

    $variables = [
      'element' => [
        '#use_preview' => TRUE,
        '#preview_image_style' => 'thumbnail',
        '#files' => [$file->id() => $file],
        'fids' => ['#value' => [$file->id()]],
        'file_' . $file->id() => ['filename' => []],
      ],
    ];
    \Drupal::service(PreprocessHooks::class)->preprocessImageWidget($variables);

    $suffix = (string) $variables['data']['file_' . $file->id()]['filename']['#suffix'];
    $this->assertStringContainsString('<span class="file-size">(2 KB)</span>', $suffix);
  }

}
