<?php

namespace Drupal\Tests\ys_core\Kernel;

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

}
