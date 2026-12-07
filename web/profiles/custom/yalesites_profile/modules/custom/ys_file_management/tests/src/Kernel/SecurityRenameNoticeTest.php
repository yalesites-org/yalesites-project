<?php

namespace Drupal\Tests\ys_file_management\Kernel;

use Drupal\Core\File\Event\FileUploadSanitizeNameEvent;
use Drupal\file\Entity\File;
use Drupal\Tests\ys_core\Kernel\YsKernelTestBase;

/**
 * Tests editors are told when an upload is renamed for security reasons.
 *
 * @group ys_file_management
 * @group yalesites
 */
class SecurityRenameNoticeTest extends YsKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'file',
    'ys_file_management',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);
  }

  /**
   * Mimics core's upload handler: sanitize the name, then save the entity.
   *
   * The handler's file move cannot run outside a real HTTP upload, so this
   * dispatches the same sanitize event and saves the same kind of entity.
   */
  protected function upload(string $name): void {
    $event = new FileUploadSanitizeNameEvent($name, 'jpg');
    $this->container->get('event_dispatcher')->dispatch($event);
    File::create([
      'uri' => 'public://' . $event->getFilename(),
      'filename' => $event->getFilename(),
    ])->save();
  }

  /**
   * A double extension is renamed and the editor is told.
   */
  public function testSecurityRenameShowsNotice(): void {
    $this->upload('photo.php.jpg');
    $messages = $this->container->get('messenger')->messagesByType('status');
    $this->assertCount(1, $messages);
    $this->assertStringContainsString('For security reasons, your upload has been renamed to', (string) $messages[0]);
  }

  /**
   * A normal upload shows no message.
   */
  public function testNormalUploadShowsNoNotice(): void {
    $this->upload('photo.jpg');
    $this->assertEmpty($this->container->get('messenger')->messagesByType('status'));
  }

}
