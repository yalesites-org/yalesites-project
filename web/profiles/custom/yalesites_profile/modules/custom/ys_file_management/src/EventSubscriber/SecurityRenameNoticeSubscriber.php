<?php

namespace Drupal\ys_file_management\EventSubscriber;

use Drupal\Core\File\Event\FileUploadSanitizeNameEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Remembers uploads that core renamed for security reasons.
 *
 * Drupal 10 told the editor about the rename; Drupal 11 only logs it. The
 * final file name is not known until the file entity is saved, so this
 * subscriber records the sanitized name and ys_file_management_file_presave()
 * shows the notice.
 */
class SecurityRenameNoticeSubscriber implements EventSubscriberInterface {

  /**
   * Sanitized names of uploads renamed for security, awaiting a notice.
   *
   * @var string[]
   */
  protected array $pending = [];

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // Core's own security subscriber runs at PHP_INT_MIN, so this runs after
    // it and sees the final isSecurityRename() value.
    return [
      FileUploadSanitizeNameEvent::class => ['onSanitizeName', PHP_INT_MIN],
    ];
  }

  /**
   * Records a security rename.
   */
  public function onSanitizeName(FileUploadSanitizeNameEvent $event): void {
    if ($event->isSecurityRename()) {
      $this->pending[] = $event->getFilename();
    }
  }

  /**
   * Consumes the pending rename that produced the given saved file name.
   *
   * @return bool
   *   TRUE if a notice is owed for this file name.
   */
  public function consume(string $saved_filename): bool {
    foreach ($this->pending as $key => $sanitized) {
      // The saved name equals the sanitized one, or has a numeric suffix added
      // before the extension when the destination already existed.
      $stem = pathinfo($sanitized, PATHINFO_FILENAME);
      $ext = pathinfo($sanitized, PATHINFO_EXTENSION);
      $pattern = '/^' . preg_quote($stem, '/') . '(_\d+)?' . ($ext !== '' ? '\.' . preg_quote($ext, '/') : '') . '$/';
      if ($saved_filename === $sanitized || preg_match($pattern, $saved_filename)) {
        unset($this->pending[$key]);
        return TRUE;
      }
    }
    return FALSE;
  }

}
