<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * SPIKE (calls board, alt-filename): D7's real alt text for an image file.
 *
 * Every image's media alt was its file name, and screen readers read that
 * out. The alt is the first real one D7 has for the file: an image field's
 * alt, else an inline <img alt> in body HTML. With none, or only a file
 * name, it stays empty (decorative until someone writes it) and is logged
 * for the owner. Source: [fid, filename, uri].
 *
 * @code
 * 'field_media_image/alt': { plugin: spike_image_alt, source: [fid, filename, uri] }
 * @endcode
 */
#[MigrateProcess(id: 'spike_image_alt', handle_multiples: TRUE)]
class ImageAlt extends ProcessPluginBase {

  /**
   * The media image alt field holds 512; Round 7 (egyptology) capped at 500.
   */
  public const MAX = 500;

  /**
   * Inline <img alt> by file uri, from the D7 body HTML (built once).
   *
   * @var array<string, string[]>|null
   */
  private static ?array $inline = NULL;

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    [$fid, $filename, $uri] = array_pad((array) $value, 3, '');
    foreach ([...$this->fieldAlts((int) $fid), ...$this->inlineAlts((string) $uri)] as $candidate) {
      if (($alt = self::clean((string) $candidate, (string) $filename)) !== '') {
        return $alt;
      }
    }
    $migrate_executable->saveMessage('Image alt text left empty (D7 had none, or only the file name), owner to write it: ' . $filename, 3);
    return '';
  }

  /**
   * The alt to keep: squeezed, capped, and empty when it's only a file name.
   */
  public static function clean(string $alt, string $filename = ''): string {
    $alt = trim(preg_replace('/\s+/u', ' ', html_entity_decode($alt, ENT_QUOTES | ENT_HTML5)));
    $base = basename($filename);
    $stem = preg_replace('/\.[^.]+$/', '', $base);
    if ($alt === '' || preg_match('/^[\w\-. ]+\.(jpe?g|png|gif|webp|bmp|tiff?)$/i', $alt)
      || ($base !== '' && (strcasecmp($alt, $base) === 0 || strcasecmp($alt, $stem) === 0))) {
      return '';
    }
    return mb_substr($alt, 0, self::MAX);
  }

  /**
   * Inline <img alt> values in some HTML, keyed by the public:// uri.
   *
   * @return array<string, string[]>
   *   Non-empty alts per uri, in the order they appear.
   */
  public static function inlineAltMap(iterable $bodies): array {
    $map = [];
    foreach ($bodies as $html) {
      if (!preg_match_all('/<img\b[^>]*>/i', (string) $html, $tags)) {
        continue;
      }
      foreach ($tags[0] as $tag) {
        if (!preg_match('/\bsrc\s*=\s*(["\'])(.*?)\1/is', $tag, $src) || !preg_match('/\balt\s*=\s*(["\'])(.*?)\1/is', $tag, $alt)) {
          continue;
        }
        $uri = HtmlToLayoutBuilder::srcToUri(html_entity_decode($src[2], ENT_QUOTES | ENT_HTML5), 'x');
        if ($uri !== NULL && trim($alt[2]) !== '') {
          $map[preg_replace('#^public://x/#', 'public://', $uri)][] = $alt[2];
        }
      }
    }
    return $map;
  }

  /**
   * The D7 image field alts given for this file, any field, any entity.
   *
   * @return string[]
   *   Non-empty alts.
   */
  protected function fieldAlts(int $fid): array {
    $db = D7Context::db();
    $alts = [];
    foreach ($db->query("SELECT field_name FROM {field_config} WHERE type = 'image' AND deleted = 0")->fetchCol() as $f) {
      if ($db->schema()->tableExists("field_data_$f")) {
        array_push($alts, ...$db->query("SELECT {$f}_alt FROM {field_data_$f} WHERE {$f}_fid = :f AND deleted = 0 AND {$f}_alt <> '' ORDER BY entity_id, delta", [':f' => $fid])->fetchCol());
      }
    }
    return $alts;
  }

  /**
   * The inline <img alt> values D7 body HTML gives this file.
   *
   * @return string[]
   *   Non-empty alts.
   */
  protected function inlineAlts(string $uri): array {
    if (self::$inline === NULL) {
      $db = D7Context::db();
      self::$inline = $db->schema()->tableExists('field_data_body')
        ? self::inlineAltMap($db->query("SELECT body_value FROM {field_data_body} WHERE deleted = 0 AND body_value LIKE '%<img%' ORDER BY entity_id")->fetchCol())
        : [];
    }
    return self::$inline[$uri] ?? [];
  }

}
