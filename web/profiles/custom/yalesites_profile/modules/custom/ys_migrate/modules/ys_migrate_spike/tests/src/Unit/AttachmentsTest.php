<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Core\Database\Database;
use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;

/**
 * Page file attachments whose field isn't the Yale template's.
 *
 * Overnight Dec 16 (wearecalled): "PDF files development" (node/34) lists
 * 14 PDFs from a page field named field_file_attachement (misspelled); the
 * converter only read field_file_attachments, so only the intro came over.
 *
 * @group ys_migrate_spike
 */
class AttachmentsTest extends UnitTestCase {

  /**
   * The Yale template field wins; otherwise the page's first file field.
   */
  public function testPageAttachmentField(): void {
    $this->assertSame('field_file_attachments', D7Context::pageAttachmentField([]));
    $this->assertSame('field_file_attachments', D7Context::pageAttachmentField(['field_pdf', 'field_file_attachments']));
    $this->assertSame('field_file_attachement', D7Context::pageAttachmentField(['field_file_attachement']));
  }

  /**
   * End to end against a tiny in-memory D7 shaped like wearecalled's.
   */
  public function testMisspelledPageFieldListsItsFiles(): void {
    if (!extension_loaded('pdo_sqlite')) {
      $this->markTestSkipped('pdo_sqlite is not available.');
    }
    Database::addConnectionInfo('d7_spike', 'default', [
      'driver' => 'sqlite',
      'database' => ':memory:',
      'prefix' => '',
      'namespace' => 'Drupal\\sqlite\\Driver\\Database\\sqlite',
      'autoload' => 'core/modules/sqlite/src/Driver/Database/sqlite/',
    ]);
    try {
      $db = Database::getConnection('default', 'd7_spike');
      $f = 'field_file_attachement';
      $display = serialize([
        'label' => 'File Attachement',
        'display' => ['default' => ['label' => 'above', 'type' => 'file_default']],
      ]);
      foreach ([
        "CREATE TABLE field_config (id INTEGER, field_name TEXT, type TEXT)",
        "CREATE TABLE field_config_instance (id INTEGER, field_id INTEGER, field_name TEXT, entity_type TEXT, bundle TEXT, data TEXT, deleted INTEGER)",
        "CREATE TABLE file_managed (fid INTEGER, uri TEXT)",
        "CREATE TABLE field_data_$f (entity_type TEXT, bundle TEXT, entity_id INTEGER, delta INTEGER, {$f}_fid INTEGER, {$f}_display INTEGER, {$f}_description TEXT)",
        "INSERT INTO field_config VALUES (27, '$f', 'file')",
        "INSERT INTO file_managed VALUES (61, 'public://uploaded-files/brief_-_student_support.pdf'), (62, 'public://uploaded-files/prison_ministry.pdf')",
        "INSERT INTO field_data_$f VALUES ('node', 'page', 34, 0, 61, 1, ''), ('node', 'page', 34, 1, 62, 1, '')",
      ] as $sql) {
        $db->query($sql);
      }
      $db->query("INSERT INTO field_config_instance VALUES (45, 27, '$f', 'node', 'page', :d, 0)", [':d' => $display]);

      $att = D7Context::attachments(34);
      $this->assertSame('File Attachement', $att['label']);
      $this->assertCount(2, $att['files']);
      $html = D7Context::attachmentsHtml($att);
      $this->assertStringContainsString('<h2>File Attachement</h2>', $html);
      $this->assertStringContainsString('<a href="/sites/default/files/uploaded-files/brief_-_student_support.pdf">brief_-_student_support.pdf</a>', $html);
      $this->assertStringContainsString('<a href="/sites/default/files/uploaded-files/prison_ministry.pdf">prison_ministry.pdf</a>', $html);
    }
    finally {
      Database::removeConnection('d7_spike');
    }
  }

}
