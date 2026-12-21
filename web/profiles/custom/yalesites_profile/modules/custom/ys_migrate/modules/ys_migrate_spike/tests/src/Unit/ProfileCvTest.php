<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\block_content\BlockContentInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Database;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;
use Drupal\migrate\Row;
use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A faculty CV shown in D7's people card is linked from the profile.
 *
 * Yalesites-org/d7-migration#56 (nelc, yalesite813): 37 people had a CV
 * file in field_cv. The user display hides the field; the "people card",
 * a block of the users view in the sidebar of each person's page, shows it
 * as a CV link. The converter only read the user display, so no profile
 * got its CV button and the CVs were linked from nowhere.
 *
 * @group ys_migrate_spike
 */
class ProfileCvTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!extension_loaded('pdo_sqlite')) {
      $this->markTestSkipped('pdo_sqlite is not available.');
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    Database::removeConnection('d7_spike');
    parent::tearDown();
  }

  /**
   * A tiny in-memory D7 shaped like nelc's people view.
   *
   * Field_cv is hidden on the user display. The "people" view (of users)
   * has a block_1 that lists field_cv, placed in yalenew_standard's sidebar.
   */
  private function d7(array $cv = [], string $base_table = 'users', int $status = 1, string $region = 'sidebar_first', ?array $block_fields = NULL): void {
    Database::addConnectionInfo('d7_spike', 'default', [
      'driver' => 'sqlite',
      'database' => ':memory:',
      'prefix' => '',
      'namespace' => 'Drupal\\sqlite\\Driver\\Database\\sqlite',
      'autoload' => 'core/modules/sqlite/src/Driver/Database/sqlite/',
    ]);
    $db = Database::getConnection('default', 'd7_spike');
    foreach ([
      "CREATE TABLE variable (name TEXT, value TEXT)",
      "CREATE TABLE block (module TEXT, delta TEXT, theme TEXT, status INTEGER, region TEXT)",
      "CREATE TABLE views_view (vid INTEGER, name TEXT, base_table TEXT)",
      "CREATE TABLE views_display (vid INTEGER, id TEXT, display_options TEXT)",
      "CREATE TABLE field_config_instance (entity_type TEXT, bundle TEXT, field_name TEXT, data TEXT, deleted INTEGER)",
    ] as $sql) {
      $db->query($sql);
    }
    $db->query('INSERT INTO variable VALUES (:n, :v)', [':n' => 'theme_default', ':v' => serialize('yalenew_standard')]);
    $hidden = serialize(['label' => 'CV', 'display' => ['default' => ['type' => 'hidden']]]);
    $db->query("INSERT INTO field_config_instance VALUES ('user', 'user', 'field_cv', :d, 0)", [':d' => $hidden]);
    $db->query('INSERT INTO views_view VALUES (8, :n, :b)', [':n' => 'people', ':b' => $base_table]);
    $card = [
      'fields' => ['picture' => ['field' => 'picture'], 'field_cv' => ['field' => 'field_cv'] + $cv],
    ];
    $db->query("INSERT INTO views_display VALUES (8, 'default', :o)", [':o' => serialize(['fields' => ['name' => ['field' => 'name']]])]);
    $db->query("INSERT INTO views_display VALUES (8, 'block_1', :o)", [':o' => serialize($block_fields ?? $card)]);
    $db->query("INSERT INTO block VALUES ('views', 'people-block_1', 'yalenew_standard', :s, :r)",
      [':s' => $status, ':r' => $region]);
    // The same block in a theme the site doesn't use.
    $db->query("INSERT INTO block VALUES ('views', 'people-block_1', 'seven', 0, '-1')");
  }

  /**
   * The people card shows the CV: D7 showed it on the person's page.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::userFieldInViewBlock
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::userFieldOnProfile
   */
  public function testPeopleCardShowsTheCv(): void {
    $this->d7(['exclude' => 0]);
    $this->assertFalse(D7Context::userFieldShown('field_cv'));
    $this->assertTrue(D7Context::userFieldInViewBlock('field_cv'));
    $this->assertTrue(D7Context::userFieldOnProfile('field_cv'));
    // A field the card doesn't list.
    $this->assertFalse(D7Context::userFieldInViewBlock('field_website'));
  }

  /**
   * Excluded, disabled, unplaced or not a view of people: not shown.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::userFieldInViewBlock
   */
  public function testCardThatDoesNotShowTheCv(): void {
    $cases = [
      'excluded from the display' => [['exclude' => 1]],
      'a view of nodes' => [[], 'node'],
      'block disabled' => [[], 'users', 0],
      'block in no region' => [[], 'users', 1, '-1'],
    ];
    foreach ($cases as $why => $args) {
      $this->d7(...$args);
      $this->assertFalse(D7Context::userFieldInViewBlock('field_cv'), $why);
      $this->assertFalse(D7Context::userFieldOnProfile('field_cv'), $why);
      Database::removeConnection('d7_spike');
    }
  }

  /**
   * A block display that doesn't override fields uses the default's.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::userFieldInViewBlock
   */
  public function testBlockUsesTheDefaultDisplaysFields(): void {
    $this->d7([], 'users', 1, 'sidebar_first', ['title' => 'People']);
    $this->assertFalse(D7Context::userFieldInViewBlock('field_cv'));
    $this->assertTrue(D7Context::userFieldInViewBlock('name'));
  }

  /**
   * The profile gets its CV button when only the people card shows the CV.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::profileButtons
   */
  public function testProfileGetsItsCvButton(): void {
    $this->d7();
    $created = [];
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('create')->willReturnCallback(function (array $values) use (&$created) {
      $created[] = $values;
      return $this->createMock(BlockContentInterface::class);
    });
    $etm = $this->createMock(EntityTypeManagerInterface::class);
    $etm->method('getStorage')->willReturnMap([['block_content', $storage]]);
    $plugin = new HtmlToLayoutBuilder([], 'spike_html_to_layout_builder', [], $etm, $this->createMock(UuidInterface::class));
    $buttons = new \ReflectionMethod(HtmlToLayoutBuilder::class, 'profileButtons');

    // Luogroup's shape: the CV is a link field.
    $row = new Row(['uid' => 42, 'field_cv' => [['url' => 'https://drive.google.com/cv']]], ['uid' => ['type' => 'integer']]);
    $this->assertCount(1, $buttons->invoke($plugin, $row));
    $this->assertSame('button_link', $created[0]['type']);
    $this->assertSame([['uri' => 'https://drive.google.com/cv', 'title' => 'CV']], $created[0]['field_button_link']);

    // No CV on this person: no button.
    $this->assertSame([], $buttons->invoke($plugin, new Row(['uid' => 43], ['uid' => ['type' => 'integer']])));
  }

  /**
   * A CV file shown only in the people card becomes a document and a button.
   *
   * Nelc's shape (37 people): field_cv is a file (fid), hidden on the user
   * display and shown in the people card. The file branch of
   * profileButtons() stages the PDF as document media and links it.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::profileButtons
   */
  public function testProfileGetsItsCvFileButton(): void {
    $this->d7();
    Database::getConnection('default', 'd7_spike')->query('CREATE TABLE file_managed (fid INTEGER, uri TEXT)');
    Database::getConnection('default', 'd7_spike')->query("INSERT INTO file_managed VALUES (77, 'public://people/cv/frahm-cv.pdf')");

    // A public:// folder on disk with the runner's staged copy of the CV.
    $root = sys_get_temp_dir() . '/ys_cv_' . bin2hex(random_bytes(4));
    mkdir($root . '/d7_source/people/cv', 0777, TRUE);
    file_put_contents($root . '/d7_source/people/cv/frahm-cv.pdf', '%PDF-1.4 test');
    $real = static fn(string $uri): string => str_replace('public://', $root . '/', $uri);
    $fs = $this->createMock(FileSystemInterface::class);
    $fs->method('realpath')->willReturnCallback($real);
    $fs->method('prepareDirectory')->willReturnCallback(static function (&$dir) use ($real) {
      @mkdir($real($dir), 0777, TRUE);
      return TRUE;
    });
    $fs->method('copy')->willReturnCallback(static function ($from, $to) use ($real) {
      copy($real($from), $real($to));
      return $to;
    });
    $container = new ContainerBuilder();
    $container->set('file_system', $fs);
    \Drupal::setContainer($container);

    $created = ['block_content' => [], 'file' => [], 'media' => []];
    $file = $this->createMock(FileInterface::class);
    $file->method('id')->willReturn(5);
    $storages = [];
    foreach (['block_content' => BlockContentInterface::class, 'file' => NULL, 'media' => MediaInterface::class] as $type => $class) {
      $storage = $this->createMock(EntityStorageInterface::class);
      $storage->method('create')->willReturnCallback(function (array $values) use (&$created, $type, $class, $file) {
        $created[$type][] = $values;
        return $class ? $this->createMock($class) : $file;
      });
      $storages[] = [$type, $storage];
    }
    $etm = $this->createMock(EntityTypeManagerInterface::class);
    $etm->method('getStorage')->willReturnMap($storages);
    $plugin = new HtmlToLayoutBuilder([], 'spike_html_to_layout_builder', [], $etm, $this->createMock(UuidInterface::class));
    $buttons = new \ReflectionMethod(HtmlToLayoutBuilder::class, 'profileButtons');

    try {
      $row = new Row(['uid' => 42, 'field_cv' => [['fid' => 77]]], ['uid' => ['type' => 'integer']]);
      $this->assertCount(1, $buttons->invoke($plugin, $row));
      // The CV is copied to the migrated files folder as document media.
      $this->assertFileExists($root . '/d7/people/cv/frahm-cv.pdf');
      $this->assertSame([['uri' => 'public://d7/people/cv/frahm-cv.pdf', 'status' => 1, 'uid' => 1]], $created['file']);
      $this->assertSame('document', $created['media'][0]['bundle']);
      $this->assertSame(['target_id' => 5], $created['media'][0]['field_media_file']);
      // And the profile's button links to it.
      $this->assertSame('button_link', $created['block_content'][0]['type']);
      $this->assertSame([['uri' => 'internal:/sites/default/files/d7/people/cv/frahm-cv.pdf', 'title' => 'CV']], $created['block_content'][0]['field_button_link']);
    }
    finally {
      (new Filesystem())->remove($root);
    }
  }

}
