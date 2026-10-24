<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\Component\Transliteration\PhpTransliteration;
use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * SPIKE (overnight round 9): a profile's name as D7 showed it.
 *
 * D7 people pages show the account name as their title. On trna.research
 * nine people had empty first and last name fields, and "Dieter Söll" had
 * "Soll" in the last name field. Source: [account name, first, last];
 * configuration "part": title, first or last.
 */
#[MigrateProcess(id: 'spike_person_name', handle_multiples: TRUE)]
class PersonName extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    [$name, $first, $last] = array_pad(array_map(static fn($v) => (string) $v, (array) $value), 3, '');
    return static::parts($name, $first, $last)[$this->configuration['part'] ?? 'title'];
  }

  /**
   * The title, first and last name for a D7 account.
   */
  public static function parts(string $name, string $first, string $last): array {
    $name = trim(preg_replace('/\s+/u', ' ', $name));
    $first = trim($first);
    $last = trim($last);
    $full = trim("$first $last");
    // A NetID-style account name ("abc123") isn't a name; the fields are.
    $real = str_contains($name, ' ');
    if ($real && ($full === '' || self::fold($full) === self::fold($name))) {
      // "Mayra Morales Acosta, Ph. D.": the degree isn't part of the name.
      $words = explode(' ', trim(explode(',', $name)[0]));
      $last = array_pop($words);
      $first = implode(' ', $words);
    }
    elseif ($full === '') {
      $last = $name;
    }
    return ['title' => $real ? $name : ($full !== '' ? $full : $name), 'first' => $first, 'last' => $last];
  }

  /**
   * Lowercase ASCII, so "Söll" and "Soll" match.
   */
  private static function fold(string $s): string {
    return strtolower(preg_replace('/[^a-z ]/i', '', (new PhpTransliteration())->transliterate($s, 'en')));
  }

}
