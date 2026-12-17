<?php

namespace Drupal\Tests\ys_themes\Kernel;

use Drupal\block_content\Entity\BlockContent;
use Drupal\block_content\Entity\BlockContentType;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\Tests\ys_core\Kernel\YsKernelTestBase;

/**
 * Existing Gallery blocks are backfilled to the Grid layout (#2258).
 *
 * The Layout field is required, so a Gallery saved before it existed could
 * not be re-saved until an editor picked a layout. ys_themes_deploy_10309
 * sets those to 'grid', which is how every existing Gallery already renders.
 *
 * @group ys_themes
 * @group yalesites
 */
class GalleryLayoutBackfillTest extends YsKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'options',
    'block',
    'block_content',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('block_content');

    // Plain allowed values stand in for ys_themes_allowed_values_function so
    // the test does not need the module's full dependency tree.
    FieldStorageConfig::create([
      'field_name' => 'field_style_variation',
      'entity_type' => 'block_content',
      'type' => 'list_string',
      'settings' => [
        'allowed_values' => ['grid' => 'Grid', 'slideshow' => 'Slideshow'],
      ],
    ])->save();

    foreach (['gallery', 'callout'] as $bundle) {
      BlockContentType::create(['id' => $bundle, 'label' => $bundle])->save();
      FieldConfig::create([
        'field_name' => 'field_style_variation',
        'entity_type' => 'block_content',
        'bundle' => $bundle,
        'label' => 'Layout',
      ])->save();
    }

    require_once dirname(__DIR__, 3) . '/ys_themes.deploy.php';
    require_once dirname(__DIR__, 3) . '/ys_themes.module';
  }

  /**
   * Empty layouts become Grid; chosen layouts and other bundles are untouched.
   */
  public function testBackfillsOnlyEmptyGalleries(): void {
    $empty = $this->createBlock('gallery');
    $slideshow = $this->createBlock('gallery', 'slideshow');
    $other = $this->createBlock('callout');

    $sandbox = [];
    do {
      ys_themes_deploy_10309($sandbox);
    } while ($sandbox['#finished'] < 1);

    $this->assertSame('grid', $this->reload($empty)->get('field_style_variation')->value);
    $this->assertSame('slideshow', $this->reload($slideshow)->get('field_style_variation')->value);
    $this->assertTrue($this->reload($other)->get('field_style_variation')->isEmpty());
    $this->assertSame(1, $sandbox['updated']);
  }

  /**
   * The hook finishes in one pass when there are no Gallery blocks.
   */
  public function testNoBlocks(): void {
    $sandbox = [];
    ys_themes_deploy_10309($sandbox);
    $this->assertEquals(1, $sandbox['#finished']);
  }

  /**
   * A Gallery with no stored layout renders as Grid; a chosen one is kept.
   */
  public function testTemplateLayoutDefaultsToGrid(): void {
    $this->assertSame('grid', _ys_themes_gallery_layout($this->reload($this->createBlock('gallery'))));
    $this->assertSame('slideshow', _ys_themes_gallery_layout($this->reload($this->createBlock('gallery', 'slideshow'))));
  }

  /**
   * Creates a block of the given bundle, optionally with a layout.
   */
  protected function createBlock(string $bundle, ?string $layout = NULL): int {
    $block = BlockContent::create([
      'type' => $bundle,
      'info' => $bundle,
      'field_style_variation' => $layout,
    ]);
    $block->save();
    return (int) $block->id();
  }

  /**
   * Loads a block fresh from storage.
   */
  protected function reload(int $id): BlockContent {
    $storage = \Drupal::entityTypeManager()->getStorage('block_content');
    $storage->resetCache([$id]);
    return $storage->load($id);
  }

}
