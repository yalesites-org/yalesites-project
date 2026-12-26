<?php

namespace Drupal\Tests\ys_core\Kernel;

use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\WidgetInterface;
use Drupal\Core\Form\FormInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\Tests\ys_core\Traits\ReadsProfileConfigTrait;

/**
 * Tests that editors get the Robots tag and no other Advanced metatag.
 *
 * The firehose widget shows or hides whole metatag groups per bundle, and
 * Robots ships in the Advanced group beside canonical URL, rights, geo and
 * cache-control tags editors should not set. ys_core_metatag_tags_alter()
 * moves Robots into ys_core's own ys_search_engines group, and the shipped
 * metatag.settings lists that group for the bundles that offer it
 * (yalesites-org/YaleSites-Internal#2482).
 *
 * Within that group, the per-page widget shows only noindex and nofollow
 * (ys_core_field_widget_single_element_metatag_firehose_form_alter()).
 *
 * @group ys_core
 * @group yalesites
 */
class RobotsMetatagGroupTest extends YsKernelTestBase {

  use ReadsProfileConfigTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'link',
    'text',
    'filter',
    'node',
    'token',
    'metatag',
    'entity_reference_revisions',
    'paragraphs',
    'block_content',
    'linkit',
    'ys_core',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');

    // The widget reads which groups a bundle shows from this setting, so use
    // the platform's own export rather than a copy.
    $this->config('metatag.settings')
      ->set('entity_type_groups', $this->readConfig('metatag.settings')['entity_type_groups'])
      ->save();

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $storage = FieldStorageConfig::create([
      'field_name' => 'field_metatags',
      'entity_type' => 'node',
      'type' => 'metatag',
    ]);
    $storage->save();
    FieldConfig::create([
      'field_storage' => $storage,
      'bundle' => 'page',
      'label' => 'Metadata',
    ])->save();
  }

  /**
   * Robots is the only tag in the Search engines group.
   *
   * Anything else landing here would reach every bundle that offers the group,
   * which is the exposure moving Robots out of Advanced exists to avoid.
   */
  public function testRobotsIsTheOnlyTagInTheSearchEnginesGroup(): void {
    $groups = $this->container->get('metatag.manager')->sortedGroupsWithTags();

    $this->assertArrayHasKey('ys_search_engines', $groups);
    $this->assertSame(['robots'], array_keys($groups['ys_search_engines']['tags']));
  }

  /**
   * Each bundle offering the group shows Robots and no other Advanced tag.
   *
   * Builds the widget's form from the groups the shipped config lists for each
   * bundle, as MetatagFirehose::formElement() does.
   */
  public function testShippedBundlesOfferRobotsWithoutOtherAdvancedTags(): void {
    $manager = $this->container->get('metatag.manager');

    $advanced_tags = array_keys(array_filter(
      $this->container->get('plugin.manager.metatag.tag')->getDefinitions(),
      fn (array $definition) => $definition['group'] === 'advanced',
    ));
    // Guard: an empty list would pass the assertions below whatever the form
    // contains.
    $this->assertContains('canonical_url', $advanced_tags);

    $bundles_with_robots = [];
    foreach ($this->readConfig('metatag.settings')['entity_type_groups'] as $entity_type => $bundles) {
      foreach ($bundles as $bundle => $groups) {
        $form = $manager->form([], [], [$entity_type], array_keys($groups));

        $this->assertArrayNotHasKey('advanced', $form, "$entity_type.$bundle shows the whole Advanced group");
        foreach (array_keys($groups) as $group) {
          $shown = array_intersect($advanced_tags, array_keys($form[$group] ?? []));
          $this->assertEmpty($shown, "$entity_type.$bundle shows Advanced tags: " . implode(', ', $shown));
        }

        if (isset($form['ys_search_engines']['robots'])) {
          $bundles_with_robots[] = "$entity_type.$bundle";
        }
      }
    }

    // Pinned: which content types offer the control is a product decision, so
    // changing it should be a deliberate edit here as well as in config.
    $this->assertEqualsCanonicalizing([
      'node.event',
      'node.page',
      'node.post',
      'node.profile',
      'node.resource',
    ], $bundles_with_robots);
  }

  /**
   * Pages without a per-page Robots value print no robots tag.
   *
   * A page's tags are its own values over the defaults that apply to it. No
   * shipped default sets Robots, so only a page an editor marks gets the tag.
   * The 403 page's noindex is deliberate and is the one exception.
   */
  public function testShippedDefaultsSetNoRobots(): void {
    $files = glob(\Drupal::root() . '/profiles/custom/yalesites_profile/config/sync/metatag.metatag_defaults.*.yml');
    $this->assertNotEmpty($files);

    foreach ($files as $file) {
      $name = basename($file, '.yml');
      if ($name === 'metatag.metatag_defaults.403') {
        continue;
      }
      $tags = $this->readConfig($name)['tags'] ?? [];
      $this->assertArrayNotHasKey('robots', $tags, "$name sets robots on every page it covers");
    }
  }

  /**
   * Editors see only the noindex and nofollow Robots options.
   */
  public function testEditorsSeeOnlyNoindexAndNofollow(): void {
    $form_state = new FormState();
    $form = $this->container->get('form_builder')
      ->buildForm($this->widgetForm($this->page()), $form_state);
    $robots = $form['field_metatags']['widget'][0]['ys_search_engines']['robots'];

    $shown = [];
    foreach (array_keys($robots['robots']['#options']) as $option) {
      if (($robots['robots'][$option]['#access'] ?? TRUE) !== FALSE) {
        $shown[] = $option;
      }
    }
    $this->assertSame(['noindex', 'nofollow'], $shown);
    $this->assertFalse($robots['robots-keyed']['#access'], 'Max Snippet, Max Video Preview, Max Image Preview and Unavailable after date are shown');
  }

  /**
   * Checking noindex and nofollow saves them, and unchecking clears the tag.
   */
  public function testCheckingSavesAndUncheckingClears(): void {
    $this->assertSame('noindex, nofollow', $this->submitRobots($this->page(), ['noindex', 'nofollow']));
    $this->assertNull($this->submitRobots($this->page('noindex, nofollow'), []));
  }

  /**
   * A page saved with directives editors can no longer see keeps them.
   *
   * Resources showed every metatag group, Robots included, until July 2026.
   */
  public function testHiddenValuesAlreadySavedSurvive(): void {
    $saved = $this->submitRobots($this->page('noarchive, max-snippet:10'), ['noindex']);

    $this->assertEqualsCanonicalizing(['noindex', 'noarchive', 'max-snippet:10'], explode(', ', (string) $saved));
  }

  /**
   * Returns an unsaved Page, optionally with a saved Robots value.
   */
  private function page(?string $robots = NULL): NodeInterface {
    return Node::create([
      'type' => 'page',
      'title' => 'Robots',
      'field_metatags' => $robots === NULL ? NULL : metatag_data_encode(['robots' => $robots]),
    ]);
  }

  /**
   * Submits the Robots checkboxes and returns the Robots value the page keeps.
   *
   * Hidden elements do not take input, as in a browser: a programmed submit
   * would otherwise let them.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The page whose Metadata field is submitted.
   * @param string[] $checked
   *   The Robots options to submit as checked.
   *
   * @return string|null
   *   The saved Robots value, or NULL when the page has none.
   */
  private function submitRobots(NodeInterface $node, array $checked): ?string {
    $form_state = (new FormState())
      ->setProgrammedBypassAccessCheck(FALSE)
      ->setValues([
        'field_metatags' => [
          0 => [
            'ys_search_engines' => [
              'robots' => ['robots' => array_combine($checked, $checked)],
            ],
          ],
        ],
      ]);
    $this->container->get('form_builder')->submitForm($this->widgetForm($node), $form_state);
    $this->assertSame([], $form_state->getErrors());

    return metatag_data_decode($node->get('field_metatags')->value ?? '')['robots'] ?? NULL;
  }

  /**
   * Wraps the Page's Metadata widget, as configured on the site, in a form.
   */
  private function widgetForm(NodeInterface $node): FormInterface {
    $widget = $this->container->get('plugin.manager.field.widget')->getInstance([
      'field_definition' => $node->getFieldDefinition('field_metatags'),
      'form_mode' => 'default',
      'configuration' => [
        'type' => 'metatag_firehose',
        // The sites put the widget in the node form's sidebar; this form has
        // no sidebar to put it in, and the setting does not change the tags.
        'settings' => ['sidebar' => FALSE, 'use_details' => TRUE],
        'third_party_settings' => [],
      ],
    ]);

    return new class($widget, $node->get('field_metatags')) implements FormInterface {

      public function __construct(
        private WidgetInterface $widget,
        private FieldItemListInterface $items,
      ) {}

      /**
       * {@inheritdoc}
       */
      public function getFormId() {
        return 'ys_core_robots_widget_test';
      }

      /**
       * {@inheritdoc}
       */
      public function buildForm(array $form, FormStateInterface $form_state) {
        $form['#parents'] = [];
        $form['field_metatags'] = $this->widget->form($this->items, $form, $form_state);
        return $form;
      }

      /**
       * {@inheritdoc}
       */
      public function validateForm(array &$form, FormStateInterface $form_state) {}

      /**
       * {@inheritdoc}
       */
      public function submitForm(array &$form, FormStateInterface $form_state) {
        $this->widget->extractFormValues($this->items, $form, $form_state);
      }

    };
  }

}
