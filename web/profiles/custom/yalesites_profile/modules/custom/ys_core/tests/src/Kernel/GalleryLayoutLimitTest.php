<?php

namespace Drupal\Tests\ys_core\Kernel;

use Drupal\block_content\Entity\BlockContent;
use Drupal\block_content\Entity\BlockContentType;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;

/**
 * Gallery layouts declare their own image limit (#2535).
 *
 * Slideshow allows 24 images and Grid has no upper limit. The limit is read
 * from the entity's real validation, the same path the block form uses.
 *
 * @group ys_core
 * @group yalesites
 */
class GalleryLayoutLimitTest extends YsKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'text',
    'options',
    'entity_reference_revisions',
    'paragraphs',
    'block_content',
    'ys_core',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('block_content');

    ParagraphsType::create(['id' => 'gallery_item', 'label' => 'Gallery item'])->save();
    foreach (['field_heading', 'field_text'] as $name) {
      FieldStorageConfig::create([
        'field_name' => $name,
        'entity_type' => 'paragraph',
        'type' => 'string',
      ])->save();
      FieldConfig::create([
        'field_name' => $name,
        'entity_type' => 'paragraph',
        'bundle' => 'gallery_item',
        'label' => $name,
      ])->save();
    }

    BlockContentType::create(['id' => 'gallery', 'label' => 'Gallery'])->save();
    $items = FieldStorageConfig::create([
      'field_name' => 'field_gallery_items',
      'entity_type' => 'block_content',
      'type' => 'entity_reference_revisions',
      'cardinality' => -1,
      'settings' => ['target_type' => 'paragraph'],
    ]);
    $items->save();
    FieldConfig::create([
      'field_storage' => $items,
      'bundle' => 'gallery',
      'label' => 'Images',
      'settings' => [
        'handler' => 'default:paragraph',
        'handler_settings' => ['target_bundles' => ['gallery_item' => 'gallery_item']],
      ],
    ])->save();

    // Plain allowed values stand in for the ys_themes dial.
    FieldStorageConfig::create([
      'field_name' => 'field_style_variation',
      'entity_type' => 'block_content',
      'type' => 'list_string',
      'settings' => ['allowed_values' => ['grid' => 'Grid', 'slideshow' => 'Slideshow']],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_style_variation',
      'entity_type' => 'block_content',
      'bundle' => 'gallery',
      'label' => 'Layout',
    ])->save();
  }

  /**
   * Builds an unsaved gallery with the given number of images.
   */
  protected function gallery(string $layout, int $count): BlockContent {
    $items = [];
    for ($i = 1; $i <= $count; $i++) {
      $paragraph = Paragraph::create([
        'type' => 'gallery_item',
        'field_heading' => "Heading $i",
        'field_text' => "Caption $i",
      ]);
      $paragraph->save();
      $items[] = [
        'target_id' => $paragraph->id(),
        'target_revision_id' => $paragraph->getRevisionId(),
      ];
    }
    return BlockContent::create([
      'type' => 'gallery',
      'info' => 'Gallery',
      'field_style_variation' => $layout,
      'field_gallery_items' => $items,
    ]);
  }

  /**
   * Slideshow saves 24 images and refuses 25, on the Images field.
   */
  public function testSlideshowLimitBothSides(): void {
    $this->assertCount(0, $this->gallery('slideshow', 24)->validate());

    $violations = $this->gallery('slideshow', 25)->validate();
    $this->assertCount(1, $violations);
    $this->assertSame('field_gallery_items', $violations[0]->getPropertyPath());
    $this->assertSame(
      'Slideshow can show up to 24 images. This gallery has 25. Remove 1 image, or choose another layout.',
      (string) $violations[0]->getMessage()
    );
  }

  /**
   * Grid has no limit, and the minimum of 2 applies to both layouts.
   */
  public function testGridUnlimitedAndMinimumKept(): void {
    $this->assertCount(0, $this->gallery('grid', 30)->validate());
    $this->assertCount(1, $this->gallery('grid', 1)->validate());
    $this->assertCount(1, $this->gallery('slideshow', 1)->validate());
  }

  /**
   * Switching layouts keeps every image, heading and caption.
   */
  public function testSwitchingLayoutsKeepsContent(): void {
    $block = $this->gallery('grid', 5);
    $block->save();
    $id = $block->id();

    foreach (['slideshow', 'grid', 'slideshow'] as $layout) {
      $block = BlockContent::load($id);
      $block->set('field_style_variation', $layout);
      $this->assertCount(0, $block->validate());
      $block->save();

      $reloaded = $this->container->get('entity_type.manager')->getStorage('block_content');
      $reloaded->resetCache([$id]);
      $reloaded = $reloaded->load($id);
      $this->assertSame($layout, $reloaded->get('field_style_variation')->value);
      $paragraphs = $reloaded->get('field_gallery_items')->referencedEntities();
      $this->assertCount(5, $paragraphs, "Images kept after switching to $layout.");
      foreach ($paragraphs as $index => $paragraph) {
        $n = $index + 1;
        $this->assertSame("Heading $n", $paragraph->get('field_heading')->value);
        $this->assertSame("Caption $n", $paragraph->get('field_text')->value);
      }
    }
  }

}
