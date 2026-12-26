<?php

namespace Drupal\Tests\ys_themes\Kernel;

use Drupal\block_content\Entity\BlockContent;
use Drupal\block_content\Entity\BlockContentType;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\Tests\ys_core\Kernel\YsKernelTestBase;

/**
 * Existing Grand Hero blocks are backfilled to the Links style (#2614).
 *
 * The Calls to Action Style field is required, so a Grand Hero saved before it
 * existed could not be re-saved until an editor picked a style.
 * ys_themes_deploy_10310 sets those to 'links', which is how every existing
 * Grand Hero already renders.
 *
 * @group ys_themes
 * @group yalesites
 */
class GrandHeroCtaTypeBackfillTest extends YsKernelTestBase {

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
      'field_name' => 'field_style_cta_type',
      'entity_type' => 'block_content',
      'type' => 'list_string',
      'settings' => [
        'allowed_values' => ['links' => 'Links', 'buttons' => 'Buttons'],
      ],
    ])->save();

    FieldStorageConfig::create([
      'field_name' => 'field_button_style_consistency',
      'entity_type' => 'block_content',
      'type' => 'list_string',
      'settings' => [
        'allowed_values' => [
          'filled_outline' => 'Filled, Outline',
          'both_outline' => 'Both Outline',
        ],
      ],
    ])->save();

    foreach (['grand_hero', 'callout'] as $bundle) {
      BlockContentType::create(['id' => $bundle, 'label' => $bundle])->save();
      FieldConfig::create([
        'field_name' => 'field_style_cta_type',
        'entity_type' => 'block_content',
        'bundle' => $bundle,
        'label' => 'Calls to Action Style',
      ])->save();
      FieldConfig::create([
        'field_name' => 'field_button_style_consistency',
        'entity_type' => 'block_content',
        'bundle' => $bundle,
        'label' => 'Button Style',
      ])->save();
    }

    require_once dirname(__DIR__, 3) . '/ys_themes.deploy.php';
  }

  /**
   * Empty styles become Links; chosen styles and other bundles are untouched.
   */
  public function testBackfillsOnlyEmptyGrandHeroes(): void {
    $empty = $this->createBlock('grand_hero');
    $buttons = $this->createBlock('grand_hero', 'buttons');
    $other = $this->createBlock('callout');

    $sandbox = [];
    do {
      ys_themes_deploy_10310($sandbox);
    } while ($sandbox['#finished'] < 1);

    $this->assertSame('links', $this->reload($empty)->get('field_style_cta_type')->value);
    $this->assertSame('buttons', $this->reload($buttons)->get('field_style_cta_type')->value);
    $this->assertTrue($this->reload($other)->get('field_style_cta_type')->isEmpty());
    $this->assertSame(1, $sandbox['updated']);
  }

  /**
   * Button Style is backfilled to Filled, Outline on empty Grand Heroes only.
   */
  public function testBackfillsButtonStyle(): void {
    $empty = $this->createBlock('grand_hero');
    $chosen = $this->createBlock('grand_hero');
    $chosen_block = $this->reload($chosen);
    $chosen_block->set('field_button_style_consistency', 'both_outline')->save();

    $sandbox = [];
    do {
      ys_themes_deploy_10311($sandbox);
    } while ($sandbox['#finished'] < 1);

    $this->assertSame('filled_outline', $this->reload($empty)->get('field_button_style_consistency')->value);
    $this->assertSame('both_outline', $this->reload($chosen)->get('field_button_style_consistency')->value);
  }

  /**
   * The hook finishes in one pass when there are no Grand Hero blocks.
   */
  public function testNoBlocks(): void {
    $sandbox = [];
    ys_themes_deploy_10310($sandbox);
    $this->assertEquals(1, $sandbox['#finished']);
  }

  /**
   * Creates a block of the given bundle, optionally with a style.
   */
  protected function createBlock(string $bundle, ?string $style = NULL): int {
    $block = BlockContent::create([
      'type' => $bundle,
      'info' => $bundle,
      'field_style_cta_type' => $style,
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
