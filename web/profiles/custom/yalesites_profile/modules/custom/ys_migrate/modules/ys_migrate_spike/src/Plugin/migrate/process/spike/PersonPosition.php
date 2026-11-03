<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * SPIKE (parity scan, 2026-11-03): a profile's position as plain text.
 *
 * Green Chemistry keeps D7 job titles in a formatted text field
 * (field_title: "<p><strong><em>Deputy Director</em></strong></p>" and a
 * <p> per title). The YaleSites position is plain text of up to 255
 * characters, so the tags showed as text on every profile card, and three
 * people whose HTML ran past 255 characters failed to save and had no
 * profile at all (Julie Zimmerman, Paul Anastas, Daniel Esty). Tags go,
 * entities are decoded, and each line (paragraph, line break or div) is
 * joined with "; ". Person nodes already strip their position the same way
 * (PersonNode).
 *
 * @code
 * field_position:
 *   plugin: spike_position
 *   source: 'field_title/0/value'
 * @endcode
 */
#[MigrateProcess(id: 'spike_position')]
class PersonPosition extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    return is_string($value) ? static::plain($value) : $value;
  }

  /**
   * D7 position HTML as one line of plain text, or NULL when it has none.
   *
   * Over $max characters, whole lines that fit are kept (a guard: the field
   * holds 255, and a failed save loses the whole profile); a first line
   * that is itself too long is cut at a word.
   */
  public static function plain(string $html, int $max = 255): ?string {
    $lines = preg_split('#<br\s*/?>|</(?:p|div|li|h[1-6])>|\R#i', $html) ?: [];
    $lines = array_values(array_filter(array_map(
      static fn($l) => HtmlToLayoutBuilder::trimSpace(preg_replace('/[\s\x{00a0}]+/u', ' ', html_entity_decode(strip_tags($l), ENT_QUOTES | ENT_HTML5))),
      $lines,
    ), static fn($l) => $l !== ''));
    if (!$lines) {
      return NULL;
    }
    $out = '';
    foreach ($lines as $line) {
      $next = $out === '' ? $line : "$out; $line";
      if (mb_strlen($next) > $max) {
        break;
      }
      $out = $next;
    }
    if ($out === '') {
      $cut = mb_substr($lines[0], 0, $max - 1);
      $out = rtrim(mb_substr($cut, 0, mb_strrpos($cut, ' ') ?: $max - 1)) . '…';
    }
    return $out;
  }

}
