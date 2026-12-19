<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\Row;
use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ImageAlt;

/**
 * Calls board (alt-filename): EEB's homepage images had file names as alt.
 *
 * @group ys_migrate_spike
 * @coversDefaultClass \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ImageAlt
 */
class ImageAltTest extends UnitTestCase {

  /**
   * Runs the plugin on one file with fixture D7 alts.
   *
   * @return array{0: string, 1: string[]}
   *   The alt, and the messages logged.
   */
  private function altFor(array $field_alts, array $bodies, string $filename = 'eeb230_whitemtsnh_oct2013_edited-3.jpg', array $file_alts = []): array {
    $uri = "public://homepage/$filename";
    $plugin = new class($field_alts, $file_alts, ImageAlt::inlineAltMap($bodies), ImageAlt::tokenAltMap($bodies)) extends ImageAlt {

      public function __construct(private array $fields, private array $files, private array $inline, private array $tokens) {
        parent::__construct([], 'spike_image_alt', []);
      }

      /**
       * {@inheritdoc}
       */
      protected function fileEntityAlts(int $fid): array {
        return $this->files;
      }

      /**
       * {@inheritdoc}
       */
      protected function tokenAlts(int $fid): array {
        return $this->tokens[$fid] ?? [];
      }

      /**
       * {@inheritdoc}
       */
      protected function fieldAlts(int $fid): array {
        return $this->fields;
      }

      /**
       * {@inheritdoc}
       */
      protected function inlineAlts(string $uri): array {
        return $this->inline[$uri] ?? [];
      }

    };
    $messages = [];
    $exec = $this->createMock(MigrateExecutableInterface::class);
    $exec->method('saveMessage')->willReturnCallback(function ($m) use (&$messages) {
      $messages[] = $m;
    });
    $alt = $plugin->transform([12, $filename, $uri], $exec, new Row([], []), 'field_media_image/alt');
    return [$alt, $messages];
  }

  /**
   * The media migration uses the plugin, not the file name.
   */
  public function testMediaMigrationUsesThePlugin(): void {
    $yml = Yaml::decode(file_get_contents(dirname(__DIR__, 3) . '/config/optional/migrate_plus.migration.spike_media.yml'));
    $this->assertSame('spike_image_alt', $yml['process']['field_media_image/alt']['plugin']);
  }

  /**
   * An image field's real alt comes over.
   *
   * @covers ::transform
   */
  public function testImageFieldAltIsCarried(): void {
    [$alt, $messages] = $this->altFor(['', '  White Mountains,   New Hampshire  '], []);
    $this->assertSame('White Mountains, New Hampshire', $alt);
    $this->assertSame([], $messages);
  }

  /**
   * No alt anywhere in D7: empty, and logged for the owner.
   *
   * @covers ::transform
   */
  public function testNoAltStaysEmptyAndIsLogged(): void {
    [$alt, $messages] = $this->altFor([], ['<p><img src="/sites/default/files/homepage/eeb230_whitemtsnh_oct2013_edited-3.jpg" alt=""></p>']);
    $this->assertSame('', $alt);
    $this->assertCount(1, $messages);
    $this->assertStringContainsString('owner to write it: eeb230_whitemtsnh_oct2013_edited-3.jpg', $messages[0]);
  }

  /**
   * An alt that's only a file name is dropped, and logged.
   *
   * @covers ::transform
   * @covers ::clean
   */
  public function testFileNameAltIsDroppedAndLogged(): void {
    [$alt, $messages] = $this->altFor(['eeb230_whitemtsnh_oct2013_edited-3.jpg', 'eeb230_whitemtsnh_oct2013_edited-3'], ['<img src="/sites/default/files/homepage/eeb230_whitemtsnh_oct2013_edited-3.jpg" alt="IMG_0042.JPG">']);
    $this->assertSame('', $alt);
    $this->assertCount(1, $messages);
    $this->assertSame('', ImageAlt::clean('some other photo.png', 'x.jpg'));
    $this->assertSame('', ImageAlt::clean('Lab-Photo', 'lab-photo.webp'));
    $this->assertSame('Lab photo from 2013', ImageAlt::clean('Lab photo from 2013', 'lab-photo.webp'));
  }

  /**
   * With no field alt, the body's inline <img alt> for that file comes over.
   *
   * @covers ::transform
   * @covers ::inlineAltMap
   */
  public function testInlineImgAltIsCarried(): void {
    $bodies = [
      '<p><img alt="Other image" src="/sites/default/files/other.jpg"></p>',
      '<p><img style="float:left" src="https://eeb.yale.edu/sites/default/files/styles/large/public/homepage/eeb230_whitemtsnh_oct2013_edited-3.jpg?itok=abc" alt="Students hiking &amp; sampling"></p>',
    ];
    [$alt, $messages] = $this->altFor([], $bodies);
    $this->assertSame('Students hiking & sampling', $alt);
    $this->assertSame([], $messages);
    // A field alt wins over the inline one.
    $this->assertSame('Field alt', $this->altFor(['Field alt'], $bodies)[0]);
  }

  /**
   * Round 7 (egyptology): alt over the field's limit is capped at 500.
   *
   * @covers ::transform
   * @covers ::clean
   */
  public function testAltIsCappedAt500(): void {
    [$alt] = $this->altFor([str_repeat('Hieroglyph ', 80)], []);
    $this->assertSame(500, mb_strlen($alt));
  }

  /**
   * The file entity's own alt field (D7 file_entity) comes over.
   *
   * @covers ::transform
   */
  public function testFileEntityAltIsCarried(): void {
    $name = 'eeb230_whitemtsnh_oct2013_edited-3.jpg';
    [$alt, $messages] = $this->altFor([], [], $name, ['', 'Mount Washington in October']);
    $this->assertSame('Mount Washington in October', $alt);
    $this->assertSame([], $messages);
    // An image field alt comes first; a file-name file_entity alt is dropped.
    $name = 'eeb230_whitemtsnh_oct2013_edited-3.jpg';
    $this->assertSame('Field alt', $this->altFor(['Field alt'], [], $name, ['File alt'])[0]);
    $this->assertSame('', $this->altFor([], [], $name, [$name])[0]);
  }

  /**
   * A media-module WYSIWYG token's alt comes over, from either place.
   *
   * @covers ::transform
   * @covers ::tokenAltMap
   */
  public function testMediaTokenAltIsCarried(): void {
    $attr = '<p>[[{"fid":"12","view_mode":"default","type":"media","attributes":{"alt":"Field station at dawn","class":"media-element"}}]]</p>';
    $fields = '<p>[[{"fid":"12","view_mode":"default","fields":{"format":"default","field_file_image_alt_text[und][0][value]":"Field crew sampling"},"type":"media"}]]</p>';
    $this->assertSame('Field station at dawn', $this->altFor([], [$attr])[0]);
    $this->assertSame('Field crew sampling', $this->altFor([], [$fields])[0]);
    $junk = '[[not json]] [[{"fid":"13","attributes":{"alt":""}}]]';
    $expected = [12 => ['Field station at dawn', 'Field crew sampling']];
    $this->assertSame($expected, ImageAlt::tokenAltMap([$attr, $fields, $junk]));
    // A token for another file, or a file-name token alt, doesn't count.
    [$alt, $messages] = $this->altFor([], ['[[{"fid":"99","attributes":{"alt":"Other"}}]] [[{"fid":"12","attributes":{"alt":"DSC_0042.jpg"}}]]']);
    $this->assertSame('', $alt);
    $this->assertCount(1, $messages);
    // The inline <img alt> comes before the token alt.
    $inline = '<img src="/sites/default/files/homepage/eeb230_whitemtsnh_oct2013_edited-3.jpg" alt="Inline alt">';
    $this->assertSame('Inline alt', $this->altFor([], [$attr, $inline])[0]);
  }

  /**
   * Issue 11: Claude's alt from the runner fills only what D7 left empty.
   *
   * @covers ::transform
   * @covers ::missingAlt
   */
  public function testClaudeAltFillsOnlyWhatD7LeftEmpty(): void {
    ImageAlt::$staged = [
      'alt' => ['homepage/eeb230_whitemtsnh_oct2013_edited-3.jpg' => 'Students hiking a ridge in the White Mountains'],
      'yale_only' => ['homepage/members.jpg'],
    ];
    try {
      [$alt, $messages] = $this->altFor([], []);
      $this->assertSame('Students hiking a ridge in the White Mountains', $alt);
      $this->assertSame(['Image alt text written by Claude (D7 had none), owner to spot-check it: eeb230_whitemtsnh_oct2013_edited-3.jpg'], $messages);
      // D7's real alt always wins.
      $this->assertSame('Field alt', $this->altFor(['Field alt'], [])[0]);
      // An image only on Yale-only pages was never sent, and the log says so.
      [$alt, $messages] = $this->altFor([], [], 'members.jpg');
      $this->assertSame('', $alt);
      $this->assertSame(['Image alt text left empty (only on Yale-only pages, not sent for a description), owner to write it: members.jpg'], $messages);
      // A staged file name is never used as alt.
      ImageAlt::$staged['alt']['homepage/other.jpg'] = 'other.jpg';
      $this->assertSame('', $this->altFor([], [], 'other.jpg')[0]);
    }
    finally {
      ImageAlt::$staged = NULL;
    }
  }

  /**
   * Issue 11: the staged alt key comes only from a staged file's URI.
   *
   * @covers ::stagedRel
   */
  public function testStagedRelOnlyForStagedFiles(): void {
    $this->assertSame('homepage/a b.jpg', ImageAlt::stagedRel('public://d7_source/homepage/a b.jpg'));
    // Not under d7_source: no key, so no staged alt can match by accident.
    $this->assertSame('', ImageAlt::stagedRel('public://d7/homepage/a.jpg'));
    $this->assertSame('', ImageAlt::stagedRel('public://inline/abc.png'));
    $this->assertSame('', ImageAlt::stagedRel('public://d7_sourcefoo/a.jpg'));
  }

}
