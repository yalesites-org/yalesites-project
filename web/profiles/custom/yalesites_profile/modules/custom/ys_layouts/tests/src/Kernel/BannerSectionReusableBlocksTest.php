<?php

namespace Drupal\Tests\ys_layouts\Kernel;

use Drupal\Core\Config\FileStorage;
use Drupal\Core\Plugin\Context\Context;
use Drupal\Core\Plugin\Context\ContextDefinition;
use Drupal\Core\Plugin\Context\EntityContext;
use Drupal\Tests\ys_core\Kernel\YsKernelTestBase;
use Drupal\block_content\Entity\BlockContent;
use Drupal\block_content\Entity\BlockContentType;
use Drupal\layout_builder\Context\LayoutBuilderContextTrait;
use Drupal\layout_builder\Plugin\SectionStorage\OverridesSectionStorage;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;
use Drupal\layout_builder\SectionStorageInterface;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;

/**
 * Tests which reusable blocks a Page's Banner Section accepts.
 *
 * Covers issue #2446: reusable copies of the six banner types can be placed in
 * the Banner Section, and no other reusable block can. The rule is config, not
 * code: the page display's layout_builder_restrictions settings allowlist those
 * six types under 'Custom block types' for ys_layout_banner, and the
 * restrictions module checks each reusable block's type against that list. So
 * this test reads the settings from config/sync and runs them through the two
 * calls Layout Builder makes: getFilteredDefinitions() for the block picker
 * (what layout_builder_browser lists) and blockAllowedinContext() for dragging
 * a block between sections.
 *
 * @group ys_layouts
 * @group yalesites
 */
class BannerSectionReusableBlocksTest extends YsKernelTestBase {

  use LayoutBuilderContextTrait;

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
    'layout_builder_restrictions',
    'layout_builder_restrictions_by_region',
    'quick_node_clone',
    'ys_themes',
    'ys_layouts',
  ];

  /**
   * The block types the Banner Section accepts, reusable or not.
   */
  protected const BANNER_TYPES = [
    'cta_banner',
    'grand_hero',
    'image_banner',
    'video_banner',
    'content_spotlight',
    'content_spotlight_portrait',
  ];

  /**
   * Block types that belong in content sections only.
   */
  protected const OTHER_TYPES = [
    'accordion',
    'text',
  ];

  /**
   * Delta of the Banner Section on the test page.
   */
  protected const BANNER = 0;

  /**
   * Delta of the content section on the test page.
   */
  protected const CONTENT = 1;

  /**
   * The test page's section storage.
   *
   * @var \Drupal\layout_builder\SectionStorageInterface
   */
  protected SectionStorageInterface $sectionStorage;

  /**
   * Block types of the reusable blocks created so far, keyed by block UUID.
   *
   * @var string[]
   */
  protected array $reusableTypes = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('block_content');
    $this->installConfig(['field', 'node', 'block_content']);

    foreach ([...self::BANNER_TYPES, ...self::OTHER_TYPES] as $type) {
      BlockContentType::create(['id' => $type, 'label' => $type])->save();
      $this->createReusableBlock($type);
    }

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $display = $this->container->get('entity_display.repository')
      ->getViewDisplay('node', 'page', 'default');
    $display->enableLayoutBuilder()->setOverridable();
    foreach (self::shippedPageRestrictions() as $key => $value) {
      $display->setThirdPartySetting('layout_builder_restrictions', $key, $value);
    }
    $display->save();

    $node = Node::create([
      'type' => 'page',
      'title' => 'Banner Section test page',
      OverridesSectionStorage::FIELD_NAME => [
        new Section('ys_layout_banner', ['label' => 'Banner Section']),
        new Section('layout_onecol', ['label' => 'Content Section']),
      ],
    ]);
    $node->save();

    $this->sectionStorage = $this->container->get('plugin.manager.layout_builder.section_storage')
      ->load('overrides', [
        'entity' => EntityContext::fromEntity($node),
        'view_mode' => new Context(new ContextDefinition('string'), 'default'),
      ]);
  }

  /**
   * Reads the page display's layout_builder_restrictions settings off disk.
   *
   * @return array
   *   The third-party settings, keyed by setting name.
   */
  protected static function shippedPageRestrictions(): array {
    // From <profile>/modules/custom/ys_layouts/tests/src/Kernel up to the
    // profile root, which is where config/sync lives.
    $storage = new FileStorage(dirname(__DIR__, 6) . '/config/sync');
    $display = $storage->read('core.entity_view_display.node.page.default');
    return $display['third_party_settings']['layout_builder_restrictions'];
  }

  /**
   * Creates a reusable block of the given type.
   *
   * @param string $type
   *   The block type.
   *
   * @return string
   *   The block's UUID.
   */
  protected function createReusableBlock(string $type): string {
    $block = BlockContent::create([
      'type' => $type,
      'info' => "Reusable $type",
      'reusable' => TRUE,
    ]);
    $block->save();
    $this->reusableTypes[$block->uuid()] = $type;
    return $block->uuid();
  }

  /**
   * The block plugin IDs the block picker offers for a section.
   *
   * Uses the same call and arguments as layout_builder_browser's picker.
   *
   * @param int $delta
   *   The section delta.
   *
   * @return string[]
   *   The offered block plugin IDs.
   *
   * @see \Drupal\layout_builder_browser\Controller\BrowserController::browse()
   */
  protected function offeredBlocks(int $delta): array {
    $definitions = $this->container->get('plugin.manager.block')->getFilteredDefinitions(
      'layout_builder',
      $this->getPopulatedContexts($this->sectionStorage),
      [
        'section_storage' => $this->sectionStorage,
        'delta' => $delta,
        'region' => 'content',
        'list' => 'inline_blocks',
        'browse' => TRUE,
      ]
    );
    return array_keys($definitions);
  }

  /**
   * The reusable blocks the block picker offers for a section.
   *
   * @param int $delta
   *   The section delta.
   *
   * @return string[]
   *   The offered reusable blocks' types, keyed by block UUID.
   */
  protected function offeredReusableBlocks(int $delta): array {
    $offered = [];
    foreach ($this->offeredBlocks($delta) as $plugin_id) {
      [$provider, $uuid] = explode(':', $plugin_id, 2) + [1 => NULL];
      if ($provider === 'block_content') {
        $offered[$uuid] = $this->reusableTypes[$uuid];
      }
    }
    return $offered;
  }

  /**
   * The Banner Section offers reusable banners and no other reusable block.
   */
  public function testBannerSectionOffersReusableBannersOnly(): void {
    $this->assertEqualsCanonicalizing(self::BANNER_TYPES, $this->offeredReusableBlocks(self::BANNER));
  }

  /**
   * The Banner Section still offers the six non-reusable banner types.
   */
  public function testBannerSectionStillOffersInlineBanners(): void {
    $inline = array_values(array_filter(
      $this->offeredBlocks(self::BANNER),
      fn (string $plugin_id) => str_starts_with($plugin_id, 'inline_block:'),
    ));

    $this->assertEqualsCanonicalizing(
      array_map(fn (string $type) => "inline_block:$type", self::BANNER_TYPES),
      $inline,
    );
  }

  /**
   * Content sections offer every reusable block, banners included.
   */
  public function testContentSectionOffersEveryReusableBlock(): void {
    $this->assertEqualsCanonicalizing(
      [...self::BANNER_TYPES, ...self::OTHER_TYPES],
      $this->offeredReusableBlocks(self::CONTENT),
    );
  }

  /**
   * A reusable banner created later is offered without any config change.
   */
  public function testReusableBannerCreatedLaterIsOffered(): void {
    $new_banner = $this->createReusableBlock('grand_hero');
    $new_text = $this->createReusableBlock('text');

    $offered = $this->offeredReusableBlocks(self::BANNER);

    $this->assertArrayHasKey($new_banner, $offered);
    $this->assertArrayNotHasKey($new_text, $offered);
  }

  /**
   * Dragging a reusable block into the Banner Section follows the same rule.
   */
  public function testDraggingReusableBlockIntoBannerSection(): void {
    $restriction = $this->container->get('plugin.manager.layout_builder_restriction')
      ->createInstance('entity_view_mode_restriction_by_region');
    $content_section = $this->sectionStorage->getSection(self::CONTENT);

    foreach ($this->reusableTypes as $block_uuid => $type) {
      $component_uuid = $this->container->get('uuid')->generate();
      $content_section->appendComponent(new SectionComponent($component_uuid, 'content', [
        'id' => "block_content:$block_uuid",
        'label_display' => FALSE,
      ]));

      $allowed = $restriction->blockAllowedinContext($this->sectionStorage, self::CONTENT, self::BANNER, 'content', $component_uuid);

      if (in_array($type, self::BANNER_TYPES, TRUE)) {
        $this->assertTrue($allowed, "A reusable $type can be dragged into the Banner Section.");
      }
      else {
        $this->assertNotTrue($allowed, "A reusable $type cannot be dragged into the Banner Section.");
      }
    }
  }

}
