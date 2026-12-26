<?php

declare(strict_types=1);

namespace Drupal\Tests\ys_layouts\Kernel;

use Drupal\Core\Config\FileStorage;
use Drupal\Core\Form\FormState;
use Drupal\Core\Plugin\Context\Context;
use Drupal\Core\Plugin\Context\ContextDefinition;
use Drupal\Core\Plugin\Context\EntityContext;
use Drupal\Core\Render\Element;
use Drupal\Tests\ys_core\Kernel\YsKernelTestBase;
use Drupal\block_content\Entity\BlockContent;
use Drupal\block_content\Entity\BlockContentType;
use Drupal\layout_builder\Context\LayoutBuilderContextTrait;
use Drupal\layout_builder\Form\AddBlockForm;
use Drupal\layout_builder\Form\UpdateBlockForm;
use Drupal\layout_builder\Plugin\SectionStorage\OverridesSectionStorage;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;
use Drupal\layout_builder\SectionStorageInterface;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;

/**
 * Tests that the add-block form holds the same region rules as the picker.
 *
 * The 70/30 section's narrow column leaves Accordion, Reference Card, Tabs and
 * other wide blocks out of the "Add block" picker. That filtering lives in
 * layout_builder_restrictions, which only applies it while building the
 * picker's list (and when a block is dragged between regions). Nothing checked
 * again on layout_builder.add_block, so opening that address directly with the
 * narrow region in it placed an Accordion there anyway (YaleSites-Internal
 * #2097).
 *
 * The restrictions are the ones the page content type ships, read verbatim
 * from the profile's config/sync, so the test follows the real rules rather
 * than a hand-written copy of them.
 *
 * @group ys_layouts
 * @group yalesites
 *
 * @coversDefaultClass \Drupal\ys_layouts\BlockRegionRestriction
 */
class BlockRegionRestrictionTest extends YsKernelTestBase {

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
   * Block types placed in the tests, all of which the page display mentions.
   */
  protected const BLOCK_TYPES = [
    'accordion',
    'button_link',
    'custom_cards',
    'link_grid',
    'pull_quote',
    'reference_card',
    'tabs',
    'text',
  ];

  /**
   * The delta of the 70/30 section on the test page.
   */
  protected const DELTA = 0;

  /**
   * Whether each block may be added to each column of a 70/30 section.
   *
   * Written out rather than derived from the shipped config, so a change to the
   * restrictions has to be stated here as well. These are the cases the issue's
   * acceptance criteria name.
   */
  protected const EXPECTED = [
    'sidebar: inline_block:accordion' => FALSE,
    'sidebar: inline_block:reference_card' => FALSE,
    'sidebar: inline_block:tabs' => FALSE,
    'sidebar: inline_block:button_link' => TRUE,
    'sidebar: inline_block:custom_cards' => TRUE,
    'sidebar: inline_block:link_grid' => TRUE,
    'sidebar: inline_block:pull_quote' => TRUE,
    'sidebar: inline_block:text' => TRUE,
    'content: inline_block:custom_cards' => FALSE,
    'content: inline_block:accordion' => TRUE,
    'content: inline_block:reference_card' => TRUE,
    'content: inline_block:tabs' => TRUE,
  ];

  /**
   * The page's section storage, with a 70/30 section at DELTA.
   *
   * @var \Drupal\layout_builder\SectionStorageInterface
   */
  protected SectionStorageInterface $sectionStorage;

  /**
   * UUID of an Accordion already sitting in the narrow column.
   *
   * Content placed before this fix, which must stay editable.
   *
   * @var string
   */
  protected string $existingAccordionUuid;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('block_content');
    $this->installConfig(['field', 'node', 'block_content']);

    foreach (self::BLOCK_TYPES as $type) {
      BlockContentType::create(['id' => $type, 'label' => ucfirst(str_replace('_', ' ', $type))])->save();
    }

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $display = $this->container->get('entity_display.repository')
      ->getViewDisplay('node', 'page', 'default');
    $display->enableLayoutBuilder()->setOverridable();
    foreach (self::shippedPageRestrictions() as $key => $value) {
      $display->setThirdPartySetting('layout_builder_restrictions', $key, $value);
    }
    $display->save();

    $this->existingAccordionUuid = $this->container->get('uuid')->generate();
    $section = new Section('ys_layout_two_column', ['label' => '70/30'], [
      new SectionComponent($this->existingAccordionUuid, 'sidebar', [
        'id' => 'inline_block:accordion',
        'label' => 'Accordion placed before the fix',
        'label_display' => FALSE,
        'provider' => 'layout_builder',
      ]),
    ]);

    $node = Node::create([
      'type' => 'page',
      'title' => '70/30 narrow column',
      OverridesSectionStorage::FIELD_NAME => [$section],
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
   * The service under test.
   *
   * @return \Drupal\ys_layouts\BlockRegionRestriction
   *   The block region restriction service.
   */
  protected function restriction() {
    return $this->container->get('ys_layouts.block_region_restriction');
  }

  /**
   * Narrow-column blocks are refused and the rest allowed, per the criteria.
   *
   * @covers ::allows
   */
  public function testAllowsMatchesAcceptanceCriteria(): void {
    $actual = [];
    foreach (array_keys(self::EXPECTED) as $key) {
      [$region, $plugin_id] = explode(': ', $key);
      $actual[$key] = $this->restriction()->allows($this->sectionStorage, self::DELTA, $region, $plugin_id);
    }
    $this->assertSame(self::EXPECTED, $actual);
  }

  /**
   * The server check agrees with the picker for every block in both columns.
   *
   * The picker (layout_builder_browser) lists what getFilteredDefinitions()
   * returns with 'browse' set. A block it lists must still add, and one it
   * leaves out must not. Reusable blocks are included because they reach the
   * add form by the same address with a block_content plugin ID.
   *
   * @covers ::allows
   */
  public function testAllowsAgreesWithPicker(): void {
    $reusable = BlockContent::create([
      'type' => 'accordion',
      'info' => 'Reusable accordion',
      'reusable' => TRUE,
    ]);
    $reusable->save();

    $plugin_ids = array_map(fn($type) => "inline_block:$type", self::BLOCK_TYPES);
    $plugin_ids[] = 'block_content:' . $reusable->uuid();

    $block_manager = $this->container->get('plugin.manager.block');
    $expected = $actual = [];
    foreach (['sidebar', 'content'] as $region) {
      $listed = $block_manager->getFilteredDefinitions('layout_builder', $this->getPopulatedContexts($this->sectionStorage), [
        'section_storage' => $this->sectionStorage,
        'delta' => self::DELTA,
        'region' => $region,
        'list' => 'inline_blocks',
        'browse' => TRUE,
      ]);
      foreach ($plugin_ids as $plugin_id) {
        $expected["$region: $plugin_id"] = isset($listed[$plugin_id]);
        $actual["$region: $plugin_id"] = $this->restriction()->allows($this->sectionStorage, self::DELTA, $region, $plugin_id);
      }
    }

    $this->assertSame($expected, $actual);
    // Guard against a vacuous pass: the reusable Accordion is one of the
    // blocks the narrow column must refuse.
    $this->assertFalse($actual['sidebar: block_content:' . $reusable->uuid()]);
  }

  /**
   * Opening the add-block address for a refused block shows an error instead.
   *
   * @covers ::restrictAddBlockForm
   */
  public function testAddFormForRefusedBlockIsLocked(): void {
    $form = $this->container->get('form_builder')
      ->getForm(AddBlockForm::class, $this->sectionStorage, self::DELTA, 'sidebar', 'inline_block:accordion');

    $this->assertFalse($form['actions']['#access'] ?? TRUE, 'The Add block button must not be offered.');
    $this->assertFalse($form['settings']['#access'] ?? TRUE, 'The block settings must not be offered.');
    $this->assertArrayHasKey('ys_layouts_region_restriction', $form);
    $message = (string) $form['ys_layouts_region_restriction']['message']['#message_list']['error'][0];
    $this->assertStringContainsString('Accordion', $message);
    $this->assertStringContainsString('not available in this column', $message);

    // Every element a person could see or press is hidden, apart from the
    // message and its way back to the layout.
    $visible = array_filter(
      Element::children($form),
      fn($key) => ($form[$key]['#access'] ?? TRUE) !== FALSE
        && !in_array($form[$key]['#type'] ?? '', ['hidden', 'token', 'value'], TRUE),
    );
    $this->assertSame(['ys_layouts_region_restriction'], array_values($visible));
  }

  /**
   * Submitting the add form for a refused block does not add it.
   *
   * Programmatic submission bypasses #access, so this exercises the validator
   * that backs up the hidden button.
   *
   * @covers ::restrictAddBlockForm
   * @covers ::validateRefusedBlock
   */
  public function testSubmittingRefusedBlockDoesNotAddIt(): void {
    $form_state = $this->submitAddBlockForm('sidebar', 'inline_block:accordion');

    $errors = array_map('strval', $form_state->getErrors());
    $this->assertNotEmpty(
      array_filter($errors, fn($error) => str_contains($error, 'not available in this column')),
      'The submission must fail with the region error. Errors: ' . implode(' | ', $errors),
    );
    $this->assertFalse(
      $this->container->get('layout_builder.tempstore_repository')->has($this->sectionStorage),
      'A refused block must not reach the layout tempstore.',
    );
  }

  /**
   * A block the narrow column allows still adds through the same form.
   *
   * The control for the test above: proves a submission of this shape does
   * reach the tempstore, so "not added" there is not a harness failure.
   *
   * @covers ::restrictAddBlockForm
   */
  public function testSubmittingAllowedBlockAddsIt(): void {
    $form_state = $this->submitAddBlockForm('sidebar', 'inline_block:link_grid');

    $this->assertSame([], array_map('strval', $form_state->getErrors()));
    $tempstore = $this->container->get('layout_builder.tempstore_repository');
    $this->assertTrue($tempstore->has($this->sectionStorage));
    $plugin_ids = array_map(
      fn(SectionComponent $component) => $component->getPluginId(),
      $tempstore->get($this->sectionStorage)->getSection(self::DELTA)->getComponentsByRegion('sidebar'),
    );
    $this->assertContains('inline_block:link_grid', $plugin_ids);
  }

  /**
   * A refused block already in the narrow column can still be configured.
   *
   * Content placed before the fix is left alone: the check applies only when
   * a block is added.
   */
  public function testExistingBlockInNarrowColumnStaysEditable(): void {
    $form = $this->container->get('form_builder')
      ->getForm(UpdateBlockForm::class, $this->sectionStorage, self::DELTA, 'sidebar', $this->existingAccordionUuid);

    $this->assertArrayNotHasKey('ys_layouts_region_restriction', $form);
    $this->assertNotFalse($form['actions']['#access'] ?? TRUE);
    $this->assertArrayHasKey('submit', $form['actions']);
  }

  /**
   * Programmatically submits the add-block form for the 70/30 section.
   *
   * @param string $region
   *   The region to add the block to.
   * @param string $plugin_id
   *   The block plugin ID.
   *
   * @return \Drupal\Core\Form\FormState
   *   The form state after submission.
   */
  protected function submitAddBlockForm(string $region, string $plugin_id): FormState {
    $form_state = (new FormState())->setValues([
      'settings' => [
        'label' => 'Added by direct address',
        'label_display' => FALSE,
        'block_form' => ['info' => [['value' => 'Added by direct address']]],
      ],
      'op' => 'Add block',
    ]);
    $this->container->get('form_builder')
      ->submitForm(AddBlockForm::class, $form_state, $this->sectionStorage, self::DELTA, $region, $plugin_id);
    return $form_state;
  }

}
