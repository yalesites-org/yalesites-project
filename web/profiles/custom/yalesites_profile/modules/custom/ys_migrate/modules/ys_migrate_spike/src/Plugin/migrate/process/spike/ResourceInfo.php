<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\Component\Utility\Html;

/**
 * SPIKE: Publication Info for the D7 types the publications rule took.
 *
 * Publications ruling (Michael, 2026-12-18, yalesites-org/d7-migration#42):
 * each item becomes a Resource with its authors, the year, journal, issue,
 * citation, abstract, and ISBN or DOI as the Document Control Number. A
 * document-like item gets its file, or its link as External Source.
 *
 * values() reads a node's own fields (by TypeMap::resourcePicks()); biblio()
 * reads the Bibliography module's own tables. The spike_resources source sets
 * the result on the row as resource_* properties.
 */
final class ResourceInfo {

  /**
   * Biblio columns the Resource fills; the rest are listed for the owner.
   */
  public const BIBLIO_MAPPED = [
    'biblio_secondary_title', 'biblio_publisher', 'biblio_year', 'biblio_volume', 'biblio_issue', 'biblio_pages',
    'biblio_isbn', 'biblio_doi', 'biblio_abst_e', 'biblio_url',
  ];

  /**
   * Biblio bookkeeping columns: nothing an owner typed.
   */
  public const BIBLIO_SYSTEM = [
    'nid', 'vid', 'biblio_type', 'biblio_sort_title', 'biblio_lang', 'biblio_full_text', 'biblio_citekey', 'biblio_coins',
    'biblio_md5', 'biblio_formats', 'biblio_remote_db_name', 'biblio_remote_db_provider', 'biblio_abst_f', 'biblio_date',
  ];

  /**
   * The Resource values of one node, from the fields its type's picks name.
   *
   * @param array $picks
   *   TypeMap::resourcePicks() for the node's type.
   * @param array $items
   *   Field name => D7 field items, as the d7_node source gives them.
   * @param array $names
   *   Names for reference and term fields: 'node' => [nid => author or
   *   publisher name], 'term' => [tid => name].
   *
   * @return array
   *   authors (lines), year, journal, volume, issue, pages, citation (HTML),
   *   abstract (HTML), dcn (list of [type, identifier]), link, file (fid),
   *   image (fid), body, summary. Missing values are '' or [].
   */
  public static function values(array $picks, array $items, array $names = []): array {
    $first = static function (?string $field, string $key = 'value') use ($items): string {
      if ($field === NULL) {
        return '';
      }
      foreach ((array) ($items[$field] ?? []) as $item) {
        $v = trim((string) (is_array($item) ? ($item[$key] ?? '') : $item));
        if ($v !== '') {
          return $v;
        }
      }
      return '';
    };
    $ref = static function (string $field) use ($items, $names): array {
      $out = [];
      foreach ((array) ($items[$field] ?? []) as $item) {
        if (isset($item['tid'])) {
          $out[] = (string) ($names['term'][$item['tid']] ?? '');
        }
        elseif (isset($item['target_id'])) {
          $out[] = (string) ($names['node'][$item['target_id']] ?? '');
        }
        elseif (isset($item['value'])) {
          $out[] = trim(html_entity_decode(strip_tags((string) $item['value']), ENT_QUOTES | ENT_HTML5));
        }
      }
      return array_values(array_filter(array_map('trim', $out), 'strlen'));
    };
    $authors = [];
    foreach ((array) ($picks['authors'] ?? []) as $f) {
      array_push($authors, ...$ref((string) $f));
    }
    foreach ((array) ($picks['author_names'] ?? []) as [$ff, $lf]) {
      $name = trim($first($ff) . ' ' . $first($lf));
      if ($name !== '') {
        $authors[] = $name;
      }
    }
    $link_field = $picks['link'] ?? NULL;
    $link = $first($link_field, 'url') ?: $first($link_field);
    $doi_field = $picks['doi'] ?? NULL;
    $dcn = [];
    foreach ((array) ($picks['isbn'] ?? []) as $f) {
      $isbn = self::isbn($first((string) $f));
      if ($isbn !== '' && !in_array(['ISBN', $isbn], $dcn, TRUE)) {
        $dcn[] = ['ISBN', $isbn];
      }
    }
    $doi = self::doi($first($doi_field, 'url') ?: $first($doi_field)) ?: self::doi($link);
    if ($doi !== '') {
      $dcn[] = ['DOI', $doi];
    }
    $journal = isset($picks['journal']) ? ($ref((string) $picks['journal'])[0] ?? '') : '';
    // Loop round 11 (walpole Fellows' Bookshelf): a link field named for the
    // publisher keeps the publisher's name as its link text ("Routledge"),
    // which D7 showed; it is the publication name when nothing else is.
    if ($journal === '' && $link_field !== NULL && preg_match('/publisher|press/', (string) $link_field)) {
      $text = trim(html_entity_decode(strip_tags($first($link_field, 'title')), ENT_QUOTES | ENT_HTML5));
      if ($text !== '' && !preg_match('#^(https?://|www\.)#i', $text) && mb_strlen($text) <= 250) {
        $journal = $text;
      }
    }
    return [
      'authors' => array_values(array_unique($authors)),
      'year' => self::yearOf($first($picks['year'] ?? NULL)),
      'journal' => $journal,
      'volume' => $first($picks['volume'] ?? NULL),
      'issue' => $first($picks['issue'] ?? NULL),
      'pages' => $first($picks['pages'] ?? NULL),
      'citation' => self::html($first($picks['citation'] ?? NULL)),
      'abstract' => self::html($first($picks['abstract'] ?? NULL)),
      'dcn' => $dcn,
      'link' => self::url($link),
      'file' => $first($picks['file'] ?? NULL, 'fid'),
      'image' => $first($picks['image'] ?? NULL, 'fid'),
      'body' => $first($picks['body'] ?? NULL),
      'summary' => $first($picks['body'] ?? NULL, 'summary'),
    ];
  }

  /**
   * The Resource values of one Bibliography module entry.
   *
   * @param array $biblio
   *   The entry's {biblio} row.
   * @param array $contributors
   *   Its {biblio_contributor} rows joined to {biblio_contributor_data}:
   *   auth_category, rank, name, firstname, lastname.
   * @param string $type_name
   *   The name of the entry's publication type ({biblio_types}: Journal
   *   Article, Book, Conference Paper), '' when unknown.
   *
   * @return array
   *   As values(), only the keys the entry fills; "category" is a list.
   */
  public static function biblio(array $biblio, array $contributors, string $type_name = ''): array {
    // Primary authors (category 1) in their order; an entry with none lists
    // whoever it has (editors of an edited book).
    $primary = array_filter($contributors, static fn($c) => (int) ($c['auth_category'] ?? 1) === 1);
    $people = $primary ?: $contributors;
    usort($people, static fn($a, $b) => (int) ($a['rank'] ?? 0) <=> (int) ($b['rank'] ?? 0));
    $authors = [];
    foreach ($people as $c) {
      $name = trim(trim((string) ($c['firstname'] ?? '')) . ' ' . trim((string) ($c['lastname'] ?? '')));
      $authors[] = $name !== '' ? $name : self::personName((string) ($c['name'] ?? ''));
    }
    $get = static fn(string $col): string => trim(html_entity_decode(strip_tags((string) ($biblio[$col] ?? '')), ENT_QUOTES | ENT_HTML5));
    $dcn = [];
    foreach (preg_split('/[;,]\s*|\s{2,}/', $get('biblio_isbn')) ?: [] as $isbn) {
      if (($isbn = self::isbn($isbn)) !== '') {
        $dcn[] = ['ISBN', $isbn];
      }
    }
    if (($doi = self::doi($get('biblio_doi'))) !== '') {
      $dcn[] = ['DOI', $doi];
    }
    // 9999 is "In Press" and 9998 "Submitted": no year yet.
    $year = (int) ($biblio['biblio_year'] ?? 0);
    return array_filter([
      'authors' => array_values(array_unique(array_filter($authors, 'strlen'))),
      'year' => $year > 0 && $year < 9998 ? (string) $year : '',
      'journal' => $get('biblio_secondary_title') ?: $get('biblio_publisher'),
      'volume' => $get('biblio_volume'),
      'issue' => $get('biblio_issue'),
      'pages' => $get('biblio_pages'),
      'abstract' => self::html(trim((string) ($biblio['biblio_abst_e'] ?? ''))),
      'dcn' => $dcn,
      'link' => self::url($get('biblio_url')),
      // Michael (approvals board, 2026-12-19): the publication type is the
      // Resource's Category, so the list page's Category filter has values.
      'category' => ($t = trim(html_entity_decode(strip_tags($type_name), ENT_QUOTES | ENT_HTML5))) !== '' ? [mb_substr($t, 0, 255)] : [],
    ], static fn($v) => $v !== '' && $v !== []);
  }

  /**
   * A person's name as "First Last" ("Last, First" turned round).
   */
  public static function personName(string $name): string {
    $name = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($name), ENT_QUOTES | ENT_HTML5)));
    if (substr_count($name, ',') === 1) {
      [$last, $first] = array_map('trim', explode(',', $name));
      return trim("$first $last");
    }
    return $name;
  }

  /**
   * The resource_* row properties the migration reads, from values().
   *
   * A year shows as a year (Date Format "year_only"); a document-like item
   * links out (External Source) only when it has no file; no D7 citation is
   * NULL, so the migration builds one from the parts.
   *
   * @return array
   *   Source property name => value.
   */
  public static function rowProperties(array $values): array {
    $out = [];
    foreach ($values as $key => $value) {
      $out["resource_$key"] = $key === 'citation' && $value === '' ? NULL : $value;
    }
    $out['resource_date_format'] = ($values['year'] ?? '') !== '' ? 'year_only' : '';
    $out['resource_external'] = ($values['file'] ?? '') === '' ? (string) ($values['link'] ?? '') : '';
    return $out;
  }

  /**
   * The name a referenced node stands for.
   *
   * A person (an author reference) is "First Last" from the node's own name
   * fields, else its title turned round ("Last, First"); anything else (a
   * publisher) is its title as it is ("Springer, New York").
   *
   * @param string $title
   *   The node's title.
   * @param array $parts
   *   'first' and 'last' from the node's name fields, when it has them.
   * @param bool $person
   *   Whether an author field refers to it.
   */
  public static function refName(string $title, array $parts, bool $person): string {
    if (!$person) {
      return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($title), ENT_QUOTES | ENT_HTML5)));
    }
    $full = trim(($parts['first'] ?? '') . ' ' . ($parts['last'] ?? ''));
    return $full !== '' && isset($parts['last']) ? $full : self::personName($title);
  }

  /**
   * The year in a D7 year field value, a Unix timestamp included.
   *
   * Review (Dave, yalesites-org/d7-migration#52): a datestamp field stores
   * seconds (1552435200), which year() alone reads as no year.
   */
  public static function yearOf(string $value): string {
    $value = trim($value);
    return preg_match('/^-?\d{9,11}$/', $value) ? self::year(gmdate('Y', (int) $value)) : self::year($value);
  }

  /**
   * The four-digit year in a D7 year, date or text value, or ''.
   */
  public static function year(string $value): string {
    return preg_match('/\b(1[5-9]\d\d|20\d\d)\b/', $value, $m) ? $m[1] : '';
  }

  /**
   * The DOI in a value ("10.1007/s00371-019-01681-y"), or ''.
   *
   * Takes a bare DOI, "doi:" text or a doi.org link.
   */
  public static function doi(string $value): string {
    $value = rawurldecode(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5));
    return preg_match('#\b(10\.\d{4,9}/[^\s"<>]+)#', $value, $m) ? rtrim($m[1], '.,;)') : '';
  }

  /**
   * An ISBN without its label ("ISBN-13: 978-..."), or ''.
   *
   * Empty when it has too few digits to identify a book.
   */
  public static function isbn(string $value): string {
    $value = trim(preg_replace('/^\s*isbn(-1[03])?\s*:?\s*/i', '', strip_tags($value)));
    return strlen(preg_replace('/[^0-9Xx]/', '', $value)) >= 10 ? mb_substr($value, 0, 255) : '';
  }

  /**
   * A web address a Resource can link to, or ''.
   *
   * "www." gets https; anything that isn't a web address is dropped.
   */
  public static function url(string $value): string {
    $value = trim($value);
    if (preg_match('#^www\.#i', $value)) {
      $value = 'https://' . $value;
    }
    return preg_match('#^https?://\S+$#i', $value) ? $value : '';
  }

  /**
   * D7 text as HTML: plain text becomes one escaped paragraph.
   */
  public static function html(string $value): string {
    $value = trim($value);
    if ($value === '' || preg_match('/<(p|div|br|ul|ol|em|i|b|strong|a)\b/i', $value)) {
      return $value;
    }
    return '<p>' . Html::escape($value) . '</p>';
  }

}
