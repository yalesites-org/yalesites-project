<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\MigrateSkipProcessException;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * SPIKE (Michael, showcase 2026-10-24): where D7 sent a menu link off-site.
 *
 * Rotc's "Air Force ROTC" and "Naval ROTC" pointed at node/12 and node/13,
 * which D7's Redirect module forwarded (301) to afrotc.yalecollege.yale.edu
 * and nrotc.yalecollege.yale.edu. Visitors never saw those pages, so the
 * YaleSites menu link goes to the external URL, not the stale page.
 *
 * @code
 * _external:
 *   plugin: spike_external_redirect
 *   source: link_path
 * @endcode
 */
#[MigrateProcess(id: 'spike_external_redirect')]
class ExternalRedirect extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    $target = static::targetFor((string) $value);
    if ($target === NULL) {
      throw new MigrateSkipProcessException();
    }
    return $target;
  }

  /**
   * The external URL D7 redirected this path (or its alias) to, if any.
   */
  public static function targetFor(string $path): ?string {
    $path = trim($path, '/');
    if ($path === '' || $path === '<front>') {
      return NULL;
    }
    try {
      $db = D7Context::db();
      if (!$db->schema()->tableExists('redirect')) {
        return NULL;
      }
      $alias = (string) $db->query('SELECT alias FROM {url_alias} WHERE source = :s ORDER BY pid DESC', [':s' => $path])->fetchField();
      $target = (string) $db->query('SELECT redirect FROM {redirect} WHERE status = 1 AND source IN (:s[]) ORDER BY rid DESC', [':s[]' => array_values(array_filter([$path, $alias]))])->fetchField();
    }
    catch (\Exception) {
      return NULL;
    }
    return static::isExternal($target) ? $target : NULL;
  }

  /**
   * An absolute http(s) URL (D7 redirects to its own paths stay internal).
   */
  public static function isExternal(string $url): bool {
    return (bool) preg_match('#^https?://#i', trim($url));
  }

}
