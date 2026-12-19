<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\MigrateSkipRowException;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * SPIKE (POC round 2): keeps only the D7 types that map to this bundle.
 *
 * The site settings step stores the D7 type -> YaleSites bundle map in state
 * (news, blogs and "reflections" -> post). Rows of other types are skipped
 * quietly: another migration handles them, or the run report lists them.
 *
 * @code
 * _type: { plugin: spike_type_map, source: type, bundle: post }
 * @endcode
 */
#[MigrateProcess(id: 'spike_type_map')]
class TypeMap extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    $map = \Drupal::state()->get('ys_migrate_spike.type_map', ['news' => 'post']);
    if (($map[(string) $value] ?? NULL) !== $this->configuration['bundle']) {
      throw new MigrateSkipRowException('', FALSE);
    }
    return $value;
  }

  /**
   * The D7 types a site's board ruling leaves out, with the handoff note.
   *
   * Open-calls board (Michael, 2026-10-29, babysitting-directory): a type
   * the board left out for one site (poc/overrides.json "leave_out_types",
   * type => what it holds) doesn't migrate, and the owner is asked first.
   *
   * @param array $types
   *   Published D7 node counts by type.
   * @param array $override
   *   The site's overrides (poc/overrides.json).
   *
   * @return string[]
   *   The site note, by type left out; only types the site has.
   */
  public static function leftOut(array $types, array $override): array {
    $notes = [];
    foreach ((array) ($override['leave_out_types'] ?? []) as $type => $what) {
      if (isset($types[$type])) {
        $notes[$type] = sprintf('Left out on purpose: D7 content type "%s" (%d published%s). Talk to the owner first.', $type, $types[$type], is_string($what) && $what !== '' ? ', ' . $what : '');
      }
    }
    return $notes;
  }

  /**
   * The D7 types the site settings step mapped to pages, besides "page".
   *
   * Courses ruling (Michael, night-calls board 2026-10-25): D7 courses come
   * over as pages. The pages migration takes these types too.
   *
   * @param array $map
   *   The stored D7 type => YaleSites bundle map.
   *
   * @return string[]
   *   The D7 types that become pages.
   */
  public static function pageTypes(array $map): array {
    return array_values(array_map('strval', array_keys(array_filter($map, static fn($b) => $b === 'page'))));
  }

  /**
   * D7 types that become pages: courses, and page-like custom types.
   *
   * Courses ruling (Michael, night-calls board 2026-10-25): one page per D7
   * course, keeping its URL, in a "Courses" content collection (the site
   * settings step builds the collection after the pages exist).
   *
   * Ask-once-then-rule (Michael, 2026-10-27): a custom type that is a page
   * by another name (eeb's academics_page, licensing's name_use_page,
   * andover newton's landing_page, book) becomes a page too. Conservative:
   * the name says page (or book), the type has one long text field to be
   * the body, at most three other fields, and nothing private or homepage.
   *
   * @param array $types
   *   Published D7 node counts by type.
   * @param array $fields
   *   Type => [field name => field type], the type's node field instances.
   *
   * @return array
   *   Type => 'page', for the types this site has.
   */
  public static function pageMap(array $types, array $fields = []): array {
    $map = isset($types['course']) ? ['course' => 'page'] : [];
    foreach (array_keys($types) as $type) {
      if (self::pageLikeBody((string) $type, (array) ($fields[$type] ?? [])) !== NULL) {
        $map[$type] = 'page';
      }
    }
    return $map;
  }

  /**
   * The field a page-like D7 type keeps its main text in, or NULL.
   *
   * "body" when the type has it; otherwise its one long text field
   * (andover newton's landing_page keeps it in field_landing_page_blurb).
   */
  public static function pageLikeBody(string $type, array $fields): ?string {
    if ($type === 'page' || !preg_match('/^book$|_page$/', $type)
      || preg_match('/private|restricted|intranet|front|home|block|schedule|webform/', $type)) {
      return NULL;
    }
    $long = array_keys(array_filter($fields, static fn($t) => in_array($t, ['text_with_summary', 'text_long'], TRUE)));
    $body = isset($fields['body']) ? 'body' : (count($long) === 1 ? $long[0] : NULL);
    if ($body === NULL || count($fields) - 1 > 3) {
      return NULL;
    }
    return $body;
  }

  /**
   * People-like type names today's people rule misses.
   *
   * Unmigrated-content audit (Michael, 2026-12-18, people records): fellow,
   * st_signers, speaker, ogc_people1, poet and about 20 smaller types on 20
   * moving sites fell through the people rule's name list.
   */
  private const PEOPLE_WORDS = '/(^|_)(fellows?|speakers?|speakerbios|signers?|poets?|translators?|ambassadors?|employees?|teachers?|personnel|champions?|co_chairs?|committee|spotlights?|partners?|people\\d*|persons?|author_list)(_|$)/';

  /**
   * Words that make a people-like name something else.
   *
   * A fellowship, a speaker series, a fellows' publication, a faculty video.
   */
  private const NOT_PEOPLE = '/fellowship|series|event|news|article|blog|publication|project|program|course|page|group|interest|resource|landing|info|video|image|photo|gallery|podcast|media|audio|faq|book_author|honorary/';

  /**
   * Copies of outside feeds (yalenews_all_feed, instagram_feed).
   */
  private const FEED_WORDS = '/(^|_)feeds?(_|$)|instagram/';

  /**
   * News-like type names (elti_news, past_presidential_speeches).
   */
  private const NEWS_WORDS = '/news|(^|_)(blogs?|articles?|posts?|stor(y|ies)|updates?|newsletters?|speeches|announcements?|highlights|insights|explainers|interviews|field_notes|testimonies|commentary|digest)(_|$)/';

  /**
   * Page-like type names the page rule missed (static_page, narrative).
   */
  private const PAGE_WORDS = '/_page$|^(static_page|narrative|legacy|guide|policies)$|overv/';

  /**
   * Page-like names that are homepage pieces, blocks or structured data.
   */
  private const NOT_PAGE = '/front|home|block|schedule|webform|rotating|slide|carousel/';

  /**
   * Names that belong to another kind of content than a catalog record.
   *
   * Unmigrated-content audit (2026-12-18): publications and documents
   * (yalesites-org/d7-migration#42), media and event-like items
   * (yalesites-org/d7-migration#44), homepage fragments (outcome line),
   * data collections and timelines, forums and system types (archive, owner
   * told), book authors and honorary degrees. None of them become catalog
   * pages.
   */
  private const NOT_CATALOG = '/pub|paper|book|biblio|resource|file|document|pdf|report|material|polic|attachment|collection|download|lesson|teaching|journal|abstract|upload|guide'
    . '|video|image|photo|gallery|podcast|media|audio|flyer|poster|colorbox|recording|slideshow'
    . '|event|lecture|seminar|talk|conferenc|colloq|series|session'
    . '|carousel|slide|rotating|home|front|callout|hero|banner|feature|promo|quote|related_links|card|panel|links|parallax|cover|grid|pillar|numbers|signage|block|accordion|social'
    . '|timeline|record|_schedule$|affiliation|sentence|annotation|reagent|near_miss|attendee|skill_story|^api$|^lca_$|^reporting_issues$|^research_item$'
    . '|forum|poll|webform|web_form|redirect|importer|enabler|^something$|book_author|honorary/';

  /**
   * The recovery rule for each D7 type no earlier rule took.
   *
   * Unmigrated-content audit (Michael's rulings, 2026-12-18): types the
   * converter had no rule for, by kind. A type lands in exactly one rule, in
   * this order: people (profiles), FAQ (one Accordion page), feed copies and
   * news-like types (posts), page-like types (pages), then catalog records
   * (pages plus a list, the courses rule made general) for the rest.
   *
   * @param array $types
   *   Published D7 node counts by type.
   * @param array $fields
   *   Type => [field name => field type], the type's node field instances.
   * @param string[] $taken
   *   Types an earlier rule already handles (mapped, left out, listed).
   *
   * @return array<string, string>
   *   Type => rule ("people", "faq", "feed", "news", "page" or "catalog"),
   *   for the types a rule takes.
   */
  public static function recoveryRules(array $types, array $fields, array $taken = []): array {
    $rules = [];
    foreach (array_keys($types) as $type) {
      $type = (string) $type;
      if (in_array($type, $taken, TRUE)) {
        continue;
      }
      $rule = self::recoveryRule($type, (array) ($fields[$type] ?? []));
      if ($rule !== NULL) {
        $rules[$type] = $rule;
      }
    }
    return $rules;
  }

  /**
   * The recovery rule one D7 type falls under, or NULL.
   */
  public static function recoveryRule(string $type, array $fields = []): ?string {
    if (preg_match(self::PEOPLE_WORDS, $type) && !preg_match(self::NOT_PEOPLE, $type)) {
      return 'people';
    }
    // FAQ, news-like, feed copy and page-like rulings (Michael, 2026-12-18).
    // The audit counts glossaries and myths-and-facts lists as FAQ items too.
    if (preg_match('/faq|glossary|myths/', $type)) {
      return 'faq';
    }
    if (preg_match(self::FEED_WORDS, $type)) {
      return 'feed';
    }
    if (preg_match(self::NEWS_WORDS, $type) && !preg_match('/event|_page$|pub/', $type)) {
      return 'news';
    }
    // The page rule's three-extra-fields cap (pageLikeBody) doesn't apply:
    // extra fields are lines under the body. Private, restricted and intranet
    // pages come too; the Yale-only and role-limited rules keep them closed.
    if (preg_match(self::PAGE_WORDS, $type) && !preg_match(self::NOT_PAGE, $type)) {
      return 'page';
    }
    // Catalog records ruling (Michael, 2026-12-18): the general fallback.
    if (!preg_match(self::NOT_CATALOG, $type)) {
      return 'catalog';
    }
    return NULL;
  }

  /**
   * The link field a news-like or feed type keeps its original's URL in.
   *
   * Its one link field; with several, the first named for a link out
   * (url, link, source, story, original, external). NULL: none.
   */
  public static function linkField(array $fields): ?string {
    $links = array_values(array_map('strval', array_keys(array_filter($fields, static fn($t) => $t === 'link_field'))));
    if (count($links) === 1) {
      return $links[0];
    }
    $named = array_values(array_filter($links, static fn($f) => (bool) preg_match('/url|link|source|story|original|external/', $f)));
    return $named[0] ?? NULL;
  }

  /**
   * The field that holds a D7 FAQ type's category, or NULL.
   *
   * A term or list field named for a category (category, topic, section,
   * group, type); else the type's one term field.
   */
  public static function faqCategoryField(array $fields): ?string {
    $grouping = array_filter($fields, static fn($t) => in_array($t, ['taxonomy_term_reference', 'list_text'], TRUE));
    foreach (array_keys($grouping) as $f) {
      if (preg_match('/categor|topic|section|group|type/', (string) $f)) {
        return (string) $f;
      }
    }
    $terms = array_keys(array_filter($fields, static fn($t) => $t === 'taxonomy_term_reference'));
    return count($terms) === 1 ? (string) $terms[0] : NULL;
  }

  /**
   * The field a recovered page-like type keeps its main text in, or NULL.
   *
   * "body" when the type has it; else a long text field named body
   * (light.yale.edu's static_page field_body, narrative field_nar_body);
   * else its one long text field. NULL: the page is its fields as lines.
   */
  public static function recoveryBody(array $fields): ?string {
    if (isset($fields['body'])) {
      return 'body';
    }
    $long_types = ['text_with_summary', 'text_long'];
    $long = array_values(array_map('strval', array_keys(array_filter($fields, static fn($t) => in_array($t, $long_types, TRUE)))));
    $named = array_values(array_filter($long, static fn($f) => str_contains($f, 'body')));
    return $named[0] ?? (count($long) === 1 ? $long[0] : NULL);
  }

  /**
   * The Affiliation term a people-like type's profiles get: its D7 name.
   *
   * People records ruling (Michael, 2026-12-18): one Affiliation per type
   * ("Koerner Fellow"). D7 type names in brackets ("[Event]") lose them; a
   * type with no name uses its machine name in words.
   */
  public static function affiliationName(string $type, string $label = ''): string {
    $label = trim(trim(html_entity_decode(strip_tags($label))), '[]');
    if (trim($label) === '') {
      $label = ucfirst(trim(preg_replace('/[_\\s]+/', ' ', $type)));
    }
    return mb_substr(trim($label), 0, 255);
  }

}
