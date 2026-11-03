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
   * The D7 system path (node/N, user/N) a redirected path ends at, if any.
   *
   * Parity scan (2026-11-03, greenchemistry): the main menu linked
   * /people/julie-zimmerman, a D7 redirect to user/41 (her account, aliased
   * people/julie-b-zimmerman). Not seen as a redirect, the path was read as
   * the people/% Views page and got a people grid under her name.
   */
  public static function internalTargetFor(string $path): ?string {
    $path = trim($path, '/');
    if ($path === '') {
      return NULL;
    }
    try {
      $db = D7Context::db();
      if (!$db->schema()->tableExists('redirect')) {
        return NULL;
      }
      $redirects = [];
      $aliases = [];
      for ($hop = 0, $at = $path; $hop < 5 && !static::isExternal($at); $hop++) {
        $next = (string) $db->query('SELECT redirect FROM {redirect} WHERE status = 1 AND source = :s ORDER BY rid DESC', [':s' => $at])->fetchField();
        if ($next === '' || isset($redirects[$at])) {
          $source = (string) $db->query('SELECT source FROM {url_alias} WHERE alias = :a ORDER BY pid DESC', [':a' => $at])->fetchField();
          if ($source !== '') {
            $aliases[$at] = $source;
          }
          break;
        }
        $redirects[$at] = $next;
        $at = trim(preg_replace('/[?#].*$/', '', $next), '/');
      }
    }
    catch (\Exception) {
      return NULL;
    }
    return static::follow($path, $redirects, $aliases);
  }

  /**
   * Follows D7 internal redirects (and a final alias) to a system path.
   *
   * @param string $path
   *   The path asked for.
   * @param array<string, string> $redirects
   *   D7 redirect source => redirect.
   * @param array<string, string> $aliases
   *   D7 alias => system path.
   *
   * @return string|null
   *   node/N or user/N when $path redirected (directly or in a chain) to
   *   one, else NULL (no redirect, an external one, or a loop).
   */
  public static function follow(string $path, array $redirects, array $aliases): ?string {
    $at = trim($path, '/');
    $seen = [];
    while (isset($redirects[$at])) {
      if (isset($seen[$at]) || static::isExternal($redirects[$at])) {
        return NULL;
      }
      $seen[$at] = TRUE;
      $at = trim(preg_replace('/[?#].*$/', '', $redirects[$at]), '/');
    }
    if (!$seen) {
      return NULL;
    }
    $at = $aliases[$at] ?? $at;
    return preg_match('#^(node|user)/\d+$#', $at) ? $at : NULL;
  }

  /**
   * An absolute http(s) URL (D7 redirects to its own paths stay internal).
   */
  public static function isExternal(string $url): bool {
    return (bool) preg_match('#^https?://#i', trim($url));
  }

}
