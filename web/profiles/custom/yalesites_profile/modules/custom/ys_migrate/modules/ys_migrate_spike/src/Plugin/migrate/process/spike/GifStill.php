<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * A migrated GIF file as a still PNG of its first frame.
 *
 * Rule gaps (Michael, 2026-12-03, gif-still): YaleSites image media only
 * takes png, jpg, jpeg and webp. In spike_media, after the file lookup: a GIF
 * file id becomes the id of a new PNG file next to it; any other id passes
 * through. Alt text is set on the media as before. The hand-off report sums
 * the "(gif-still)" messages into one site-level line.
 */
#[MigrateProcess(id: 'spike_gif_still')]
class GifStill extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property): mixed {
    if (!$value) {
      return $value;
    }
    $storage = \Drupal::entityTypeManager()->getStorage('file');
    $file = $storage->load($value);
    if (!$file || !preg_match('/\.gif$/i', $file->getFileUri())) {
      return $value;
    }
    $fs = \Drupal::service('file_system');
    $png_uri = preg_replace('/\.gif$/i', '', $file->getFileUri()) . '.png';
    if (!static::toPng((string) $fs->realpath($file->getFileUri()), (string) $fs->realpath(dirname($png_uri)) . '/' . basename($png_uri))) {
      return $value;
    }
    $existing = $storage->loadByProperties(['uri' => $png_uri]);
    $png = reset($existing) ?: $storage->create(['uri' => $png_uri, 'status' => 1, 'uid' => 1, 'filename' => basename($png_uri)]);
    $png->save();
    $migrate_executable->saveMessage('Animated image (GIF) came over as a still image (gif-still): ' . basename($png_uri), 3);
    return $png->id();
  }

  /**
   * Writes the first frame of a GIF as a PNG; FALSE if it can't be read.
   */
  public static function toPng(string $gif_path, string $png_path): bool {
    if (!is_file($gif_path) || !function_exists('imagecreatefromgif')) {
      return FALSE;
    }
    $im = @imagecreatefromgif($gif_path);
    if (!$im) {
      return FALSE;
    }
    // Keep the GIF's transparency.
    imagesavealpha($im, TRUE);
    $ok = imagepng($im, $png_path);
    imagedestroy($im);
    return $ok && is_file($png_path);
  }

}
