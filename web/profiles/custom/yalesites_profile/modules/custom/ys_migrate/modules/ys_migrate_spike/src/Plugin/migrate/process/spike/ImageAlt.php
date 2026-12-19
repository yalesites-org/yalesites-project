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
 * out. The alt is the first real one D7 has for the file, in order: an image
 * field's alt, the file entity's own alt field (file_entity), an inline
 * <img alt> in body HTML, then a media-module [[{"fid":..}]] token's alt in
 * body HTML. With none, or only a file name, it stays empty (decorative
 * until someone writes it) and is logged for the owner. Source: [fid, filename, uri].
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
   * The runner's staged alt text and Yale-only list (see staged()).
   *
   * Public so tests can set it.
   *
   * @var array{alt: array<string, string>, yale_only: string[]}|null
   */
  public static ?array $staged = NULL;

  /**
   * Inline <img alt> by file uri, from the D7 body HTML (built once).
   *
   * @var array<string, string[]>|null
   */
  private static ?array $inline = NULL;

  /**
   * Media-module token alts by fid, from the D7 body HTML (built once).
   *
   * @var array<int, string[]>|null
   */
  private static ?array $tokens = NULL;

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    [$fid, $filename, $uri] = array_pad((array) $value, 3, '');
    $candidates = [
      ...$this->fieldAlts((int) $fid),
      ...$this->fileEntityAlts((int) $fid),
      ...$this->inlineAlts((string) $uri),
      ...$this->tokenAlts((int) $fid),
    ];
    foreach ($candidates as $candidate) {
      if (($alt = self::clean((string) $candidate, (string) $filename)) !== '') {
        return $alt;
      }
    }
    return self::missingAlt(preg_replace('#^public://#', '', (string) $uri), (string) $filename, static fn(string $m) => $migrate_executable->saveMessage($m, 3));
  }

  /**
   * The alt for an image D7 gave none: Claude's, from the runner, or empty.
   *
   * Issue 11 (Michael, 2026-12-18): poc/alt_text.py writes alt in the prep
   * step and stages it at public://d7_source/alt_text.json, keyed by the path
   * under D7's public files folder. It's used only when D7 had no real alt
   * (callers check D7's first). Each use, or each image left empty, is
   * logged for the owner's handoff. Images only on Yale-only pages were never
   * sent and say so.
   *
   * @param string $rel
   *   The file's path under D7's public files folder.
   * @param string $filename
   *   The file name, for the log.
   * @param callable $log
   *   Takes one message.
   */
  public static function missingAlt(string $rel, string $filename, callable $log): string {
    $staged = self::staged();
    $alt = self::clean((string) ($staged['alt'][$rel] ?? ''), $filename);
    if ($alt !== '') {
      $log('Image alt text written by Claude (D7 had none), owner to spot-check it: ' . $filename);
      return $alt;
    }
    $why = in_array($rel, $staged['yale_only'], TRUE) ? 'only on Yale-only pages, not sent for a description' : 'D7 had none, or only the file name';
    $log("Image alt text left empty ($why), owner to write it: " . $filename);
    return '';
  }

  /**
   * The key the runner staged alt text under, for a staged file URI.
   *
   * The path under public://d7_source/, or '' when the URI isn't there (no
   * staged alt can match, so the alt stays empty and is logged as such).
   */
  public static function stagedRel(string $staged): string {
    $prefix = 'public://d7_source/';
    return str_starts_with($staged, $prefix) ? substr($staged, strlen($prefix)) : '';
  }

  /**
   * The runner's staged alt text and Yale-only image list, read once.
   *
   * @return array{alt: array<string, string>, yale_only: string[]}
   *   Both empty when the runner staged nothing.
   */
  public static function staged(): array {
    if (self::$staged === NULL) {
      $staged = ['alt' => [], 'yale_only' => []];
      try {
        $fs = \Drupal::service('file_system');
        foreach (['alt' => 'alt_text.json', 'yale_only' => 'alt_yale_only.json'] as $k => $name) {
          $path = $fs->realpath('public://d7_source/' . $name);
          $staged[$k] = $path && is_file($path) ? (array) (json_decode((string) file_get_contents($path), TRUE) ?: []) : [];
        }
      }
      catch (\Throwable) {
      }
      self::$staged = $staged;
    }
    return self::$staged;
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
   * Media-module WYSIWYG token alts in some HTML, keyed by fid.
   *
   * D7 Media stored embeds as [[{"fid":"12",...}]], with the alt in
   * "attributes" or in the file_entity alt field override.
   *
   * @return array<int, string[]>
   *   Non-empty alts per fid, in the order they appear.
   */
  public static function tokenAltMap(iterable $bodies): array {
    $map = [];
    foreach ($bodies as $html) {
      if (!preg_match_all('/\[\[(\{.*?\})\]\]/s', (string) $html, $tokens)) {
        continue;
      }
      foreach ($tokens[1] as $json) {
        $tag = json_decode($json, TRUE);
        if (!is_array($tag) || empty($tag['fid'])) {
          continue;
        }
        $alts = [$tag['attributes']['alt'] ?? ''];
        foreach ((array) ($tag['fields'] ?? []) as $key => $v) {
          if (is_string($v) && preg_match('/^field_file_image_alt_text\b/', (string) $key)) {
            $alts[] = $v;
          }
        }
        foreach ($alts as $alt) {
          if (is_string($alt) && trim($alt) !== '') {
            $map[(int) $tag['fid']][] = $alt;
          }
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
   * The file entity's own alt (file_entity's field_file_image_alt_text...).
   *
   * @return string[]
   *   Non-empty alts.
   */
  protected function fileEntityAlts(int $fid): array {
    $db = D7Context::db();
    $alts = [];
    foreach ($db->query("SELECT DISTINCT field_name FROM {field_config_instance} WHERE entity_type = 'file' AND deleted = 0 AND field_name LIKE :alt", [':alt' => '%alt%'])->fetchCol() as $f) {
      if ($db->schema()->tableExists("field_data_$f")) {
        array_push($alts, ...$db->query("SELECT {$f}_value FROM {field_data_$f} WHERE entity_type = 'file' AND entity_id = :f AND deleted = 0 AND {$f}_value <> '' ORDER BY delta", [':f' => $fid])->fetchCol());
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
    self::loadBodies();
    return self::$inline[$uri] ?? [];
  }

  /**
   * The media-module token alts D7 body HTML gives this file.
   *
   * @return string[]
   *   Non-empty alts.
   */
  protected function tokenAlts(int $fid): array {
    self::loadBodies();
    return self::$tokens[$fid] ?? [];
  }

  /**
   * Reads the D7 bodies with images or media tokens once, into both maps.
   */
  private static function loadBodies(): void {
    if (self::$inline !== NULL) {
      return;
    }
    $db = D7Context::db();
    $sql = "SELECT body_value FROM {field_data_body} WHERE deleted = 0 AND (body_value LIKE :img OR body_value LIKE :tok) ORDER BY entity_id";
    $args = [':img' => '%<img%', ':tok' => '%[[{%'];
    $bodies = $db->schema()->tableExists('field_data_body') ? $db->query($sql, $args)->fetchCol() : [];
    self::$inline = self::inlineAltMap($bodies);
    self::$tokens = self::tokenAltMap($bodies);
  }

}
