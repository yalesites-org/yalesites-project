<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\block_content\BlockContentInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Database;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\State\StateInterface;
use Drupal\layout_builder\Section;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\Row;
use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * The sidebar boxes helpers are used where the converter builds a node.
 *
 * Yalesites-org/d7-migration#55: SidebarBoxesTest covers fieldblockChunk(),
 * splitProfileSidebar() and postBelowBody() on their own. These tests run
 * the code that calls them (the sidebar loop and transform()) on a tiny
 * in-memory D7, so a call site that stops using a helper, or uses it with
 * the wrong value or in the wrong place, fails here.
 *
 * @group ys_migrate_spike
 */
class SidebarCallSitesTest extends UnitTestCase {

  /**
   * What the plugin asked block_content storage to create, in order.
   *
   * @var array[]
   */
  private array $created = [];

  /**
   * The blocks it got back, in the same order.
   *
   * @var \Drupal\block_content\BlockContentInterface[]
   */
  private array $blocks = [];

  /**
   * What the plugin asked paragraph storage to create, in order.
   *
   * @var array[]
   */
  private array $paragraphs = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!extension_loaded('pdo_sqlite')) {
      $this->markTestSkipped('pdo_sqlite is not available.');
    }
    $values = [];
    $state = $this->createMock(StateInterface::class);
    $state->method('get')->willReturnCallback(static function ($key, $default = NULL) use (&$values) {
      return $values[$key] ?? $default;
    });
    $state->method('set')->willReturnCallback(static function ($key, $value) use (&$values) {
      $values[$key] = $value;
    });
    $container = new ContainerBuilder();
    $container->set('state', $state);
    \Drupal::setContainer($container);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    Database::removeConnection('d7_spike');
    parent::tearDown();
  }

  /**
   * A tiny in-memory D7 with one sidebar block on every page.
   *
   * Field block: yalesite39's "Related Links" link field, on node 10 (a
   * page, two links), placed with the title $field_title. Custom block 7:
   * a text box, on nodes 13 (a post) and 20 (a person node, a profile).
   */
  private function d7(string $field_title): string {
    Database::addConnectionInfo('d7_spike', 'default', [
      'driver' => 'sqlite',
      'database' => ':memory:',
      'prefix' => '',
      'namespace' => 'Drupal\\sqlite\\Driver\\Database\\sqlite',
      'autoload' => 'core/modules/sqlite/src/Driver/Database/sqlite/',
    ]);
    $db = Database::getConnection('default', 'd7_spike');
    $f = 'field_related_link';
    $delta = md5("fieldblock-node-page-full-$f");
    foreach ([
      "CREATE TABLE variable (name TEXT, value TEXT)",
      "CREATE TABLE url_alias (pid INTEGER, source TEXT, alias TEXT)",
      "CREATE TABLE block (module TEXT, delta TEXT, theme TEXT, status INTEGER, weight INTEGER, region TEXT, visibility INTEGER, pages TEXT, title TEXT)",
      "CREATE TABLE block_role (module TEXT, delta TEXT, rid INTEGER)",
      "CREATE TABLE block_custom (bid INTEGER, info TEXT, body TEXT, format TEXT)",
      "CREATE TABLE node (nid INTEGER, type TEXT, status INTEGER)",
      "CREATE TABLE field_config (field_name TEXT, type TEXT, deleted INTEGER)",
      "CREATE TABLE field_config_instance (entity_type TEXT, bundle TEXT, field_name TEXT, data TEXT, deleted INTEGER)",
      "CREATE TABLE field_data_$f (entity_type TEXT, bundle TEXT, entity_id INTEGER, deleted INTEGER, delta INTEGER, {$f}_url TEXT, {$f}_title TEXT)",
      "INSERT INTO node VALUES (10, 'page', 1), (13, 'news', 1), (20, 'person', 1)",
      "INSERT INTO field_config VALUES ('$f', 'link_field', 0)",
      "INSERT INTO field_data_$f VALUES ('node', 'page', 10, 0, 0, 'node/412', 'Admissions'), ('node', 'page', 10, 0, 1, 'https://library.yale.edu', 'Library')",
      "INSERT INTO block_custom VALUES (7, 'Contact box', '<p>Call us at the front desk.</p>', 'filtered_html')",
    ] as $sql) {
      $db->query($sql);
    }
    $db->query('INSERT INTO variable VALUES (:n, :v)', [':n' => 'theme_default', ':v' => serialize('yalenew_standard')]);
    $fields = serialize([$f => 'Related Links']);
    $db->query('INSERT INTO variable VALUES (:n, :v)', [':n' => 'fieldblock-node-page-full', ':v' => $fields]);
    $instance = serialize(['label' => 'Related Links']);
    $db->query("INSERT INTO field_config_instance VALUES ('node', 'page', '$f', :d, 0)", [':d' => $instance]);
    $db->query("INSERT INTO block VALUES ('fieldblock', :d, 'yalenew_standard', 1, 0, 'sidebar_first', 1, 'node/10', :t)",
      [':d' => $delta, ':t' => $field_title]);
    $db->query("INSERT INTO block VALUES ('block', '7', 'yalenew_standard', 1, 1, 'sidebar_first', 1, :p, 'Contact')", [':p' => "node/13\nnode/20"]);
    return $delta;
  }

  /**
   * The plugin, with block storage that records what it creates.
   */
  private function plugin(array $configuration = []): HtmlToLayoutBuilder {
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('create')->willReturnCallback(function (array $values) {
      $n = count($this->blocks) + 1;
      $block = $this->createMock(BlockContentInterface::class);
      $block->method('bundle')->willReturn($values['type']);
      $block->method('label')->willReturn($values['info']);
      $block->method('id')->willReturn($n);
      $block->method('getRevisionId')->willReturn(100 + $n);
      $block->method('uuid')->willReturn("uuid-$n");
      $this->created[] = $values;
      return $this->blocks[] = $block;
    });
    $paragraphs = $this->createMock(EntityStorageInterface::class);
    $paragraphs->method('create')->willReturnCallback(function (array $values) {
      $this->paragraphs[] = $values;
      $paragraph = $this->createMock(BlockContentInterface::class);
      $paragraph->method('id')->willReturn(count($this->paragraphs));
      return $paragraph;
    });
    $display = new class() {

      /**
       * Develop's profile display: its 70/30 Content Section.
       */
      public function getThirdPartySetting($module, $key, $default = NULL) {
        return [[
          'layout_id' => 'ys_layout_two_column',
          'layout_settings' => ['label' => 'Content Section'],
          'components' => [],
          'third_party_settings' => [],
        ],
        ];
      }

    };
    $displays = $this->createMock(EntityStorageInterface::class);
    $displays->method('load')->willReturn($display);
    $etm = $this->createMock(EntityTypeManagerInterface::class);
    $etm->method('getStorage')->willReturnMap([
      ['block_content', $storage],
      ['paragraph', $paragraphs],
      ['entity_view_display', $displays],
    ]);
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturn('component-uuid');
    return new HtmlToLayoutBuilder($configuration, 'spike_html_to_layout_builder', [], $etm, $uuid);
  }

  /**
   * Runs the plugin's sidebar loop on node $nid.
   */
  private function sidebarFor(HtmlToLayoutBuilder $plugin, int $nid, string $type, string $bundle): array {
    return (new \ReflectionMethod(HtmlToLayoutBuilder::class, 'sidebarFor'))->invoke($plugin, $nid, $type, $bundle, FALSE);
  }

  /**
   * A <none> link field block in a page's sidebar comes over with no heading.
   *
   * The sidebar loop passes the block's raw D7 title to fieldblockChunk().
   * Passed $label instead (blank for <none>), the field's own label
   * ("Related Links") would come back as a heading, and the links as a
   * headed Link Grid.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::fieldblockChunk
   */
  public function testNoneTitledLinkFieldHasNoHeading(): void {
    $this->d7('<none>');
    $out = $this->sidebarFor($this->plugin(), 10, 'page', 'page');
    $this->assertCount(1, $out);
    $this->assertSame(['text'], array_column($this->created, 'type'));
    $html = $this->created[0]['field_text']['value'];
    $this->assertStringContainsString('<a href="node/412">Admissions</a>', $html);
    $this->assertStringNotContainsString('Related Links', $html);
    $this->assertDoesNotMatchRegularExpression('/<h\d/', $html);
  }

  /**
   * The same field block with a blank title shows the field's label.
   *
   * The control for the test above: it is the title, not the fixture, that
   * keeps the heading off.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::fieldblockChunk
   */
  public function testBlankTitledLinkFieldUsesTheFieldLabel(): void {
    $this->d7('');
    $out = $this->sidebarFor($this->plugin(), 10, 'page', 'page');
    $this->assertCount(1, $out);
    $this->assertSame(['link_grid'], array_column($this->created, 'type'));
    $this->assertSame(['link_list'], array_column($this->paragraphs, 'type'));
    $this->assertSame('Related Links', $this->paragraphs[0]['field_list_heading']);
  }

  /**
   * A post's sidebar box leaves its sidebar and opens the part below its body.
   *
   * The sidebar loop ends by handing a post's boxes to postBelowBody(): it
   * returns no sidebar and leaves the boxes, in D7 order, as the overflow
   * that becomes the section under the body.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::postBelowBody
   */
  public function testPostBoxGoesBelowTheBody(): void {
    $this->d7('Related Links');
    $plugin = $this->plugin();
    $this->assertSame([], $this->sidebarFor($plugin, 13, 'news', 'post'));
    $overflow = (new \ReflectionProperty(HtmlToLayoutBuilder::class, 'sidebarOverflow'))->getValue($plugin);
    $this->assertSame(['text'], array_column($this->created, 'type'));
    $this->assertSame($this->blocks, $overflow);
    $this->assertStringContainsString('Call us at the front desk.', $this->created[0]['field_text']['value']);
  }

  /**
   * A profile's sidebar box joins the display's own sidebar, not a new one.
   *
   * Transform() splits a profile's sidebar off with splitProfileSidebar()
   * before the body's sections are built. Without it, the box would make a
   * second 70/30 section of its own under the display's Content Section.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::splitProfileSidebar
   */
  public function testProfileBoxJoinsItsSidebar(): void {
    $this->d7('Related Links');
    $plugin = $this->plugin(['bundle' => 'profile', 'front_page_nid' => '1']);
    $row = new Row(['nid' => 20, 'type' => 'person', 'title' => 'Jane Doe'], ['nid' => ['type' => 'integer']]);
    $sections = $plugin->transform('', $this->createMock(MigrateExecutableInterface::class), $row, 'layout_builder__layout');
    $this->assertSame(['text'], array_column($this->created, 'type'));
    $this->assertCount(1, $sections);
    $this->assertInstanceOf(Section::class, $sections[0]);
    // The display's own section (its label, read without the layout plugin).
    $this->assertSame('ys_layout_two_column', $sections[0]->getLayoutId());
    $this->assertSame('Content Section', (new \ReflectionProperty(Section::class, 'layoutSettings'))->getValue($sections[0])['label']);
    $placed = array_map(static fn($c) => [$c->getRegion(), $c->get('configuration')['block_revision_id']], array_values($sections[0]->getComponents()));
    $this->assertSame([['sidebar', $this->blocks[0]->getRevisionId()]], $placed);
  }

}
