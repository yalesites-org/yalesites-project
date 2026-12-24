<?php

namespace Drupal\Tests\ys_core\Kernel;

use Drupal\Core\Url;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\ys_core\DashboardAnnouncements;
use Drupal\ys_core\Hook\PageHooks;
use Drupal\ys_core\Hook\PreprocessHooks;

/**
 * Tests the hooks whose work lived in ys_core.module helper functions.
 *
 * @group ys_core
 * @group yalesites
 */
class MovedHelperHooksTest extends YsKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'link',
    'node',
    'menu_link_content',
    'ys_core',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('menu_link_content');
    $this->installSchema('node', ['node_access']);
    NodeType::create(['type' => 'post', 'name' => 'Post'])->save();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    unset($GLOBALS['config']['config_split.config_split.production_config']);
    parent::tearDown();
  }

  /**
   * Saving or deleting a post clears the announcements on a source site.
   */
  public function testPostChangesClearAnnouncements(): void {
    $this->config('ys_core.dashboard_settings')
      ->set('announcements_source_enabled', TRUE)
      ->save();
    $store = $this->container->get('keyvalue.expirable')
      ->get(DashboardAnnouncements::STORE_COLLECTION);
    $seed = fn () => $store->setWithExpire(DashboardAnnouncements::STORE_KEY, ['item'], 3600);
    $cached = fn () => $store->get(DashboardAnnouncements::STORE_KEY);

    $seed();
    $node = Node::create(['type' => 'post', 'title' => 'News']);
    $node->save();
    $this->assertNull($cached(), 'Cleared on insert.');

    $seed();
    $node->setTitle('Newer')->save();
    $this->assertNull($cached(), 'Cleared on update.');

    $seed();
    $node->delete();
    $this->assertNull($cached(), 'Cleared on delete.');
  }

  /**
   * A main menu link to an externally sourced node points at the source.
   */
  public function testMainMenuFollowsExternalSource(): void {
    FieldStorageConfig::create([
      'field_name' => 'field_external_source',
      'entity_type' => 'node',
      'type' => 'link',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_external_source',
      'entity_type' => 'node',
      'bundle' => 'post',
    ])->save();
    $node = Node::create([
      'type' => 'post',
      'title' => 'Elsewhere',
      'field_external_source' => ['uri' => 'https://example.com/story'],
    ]);
    $node->save();

    $variables = [
      'menu_name' => 'main',
      'items' => [
        [
          'url' => Url::fromRoute('entity.node.canonical', ['node' => $node->id()]),
          'below' => [],
        ],
      ],
    ];
    $this->container->get(PreprocessHooks::class)->preprocessMenu($variables);

    $this->assertSame('https://example.com/story', $variables['items'][0]['url']->toString());
  }

  /**
   * A focus header image that no longer resolves is cleared with a message.
   */
  public function testUnusableFocusHeaderImageIsCleared(): void {
    $this->config('ys_core.header_settings')
      ->set('focus_header_image', 'not-a-media-id')
      ->save();

    $variables = ['elements' => ['#region' => 'header']];
    $this->container->get(PreprocessHooks::class)->preprocessRegion($variables);

    $this->assertNull($this->config('ys_core.header_settings')->get('focus_header_image'));
    $this->assertCount(1, $this->container->get('messenger')->messagesByType('error'));
  }

  /**
   * SiteImprove loads on production front pages and not on admin paths.
   */
  public function testSiteimproveOnlyOnFrontFacingPages(): void {
    // An override, since config_split is not installed to own the config.
    $GLOBALS['config']['config_split.config_split.production_config']['status'] = TRUE;
    $libraries = function (string $path): array {
      $this->container->get('path.current')->setPath($path);
      $page = [];
      $this->container->get(PageHooks::class)->pageAttachments($page);
      return $page['#attached']['library'] ?? [];
    };

    $this->assertContains('ys_core/siteimprove', $libraries('/about'));
    $this->assertNotContains('ys_core/siteimprove', $libraries('/admin/content'));
  }

  /**
   * Coffee still finds the YaleSites commands.
   */
  public function testCoffeeCommandsAreRegistered(): void {
    $this->assertTrue($this->container->get('module_handler')->hasImplementations('coffee_commands', 'ys_core'));
  }

}
