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
   * The D7 types a site's board ruling brings over unpublished, with why.
   *
   * Michael (approvals board, 2026-12-19, light.yale.edu's hidden fellows):
   * a type D7 hid from the public ("unpublish_types" in poc/overrides.json,
   * type => what it holds) still migrates, every item unpublished.
   *
   * @param array $types
   *   Published D7 node counts by type.
   * @param array $override
   *   The site's overrides (poc/overrides.json).
   *
   * @return string[]
   *   What each type holds, by type; only types the site has.
   */
  public static function unpublishedTypes(array $types, array $override): array {
    $out = [];
    foreach ((array) ($override['unpublish_types'] ?? []) as $type => $what) {
      if (isset($types[$type])) {
        $out[(string) $type] = is_string($what) ? $what : '';
      }
    }
    return $out;
  }

  /**
   * The owner log line for a type brought over unpublished.
   */
  public static function unpublishedNote(string $type, int $count, string $what): string {
    return sprintf('Hidden from the public on D7, migrated unpublished: %d "%s" item(s)%s (approvals board, 2026-12-19).', $count, $type, $what !== '' ? ", $what" : '');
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
   * Publication, book, bibliography and document-like type names.
   *
   * Unmigrated-content audit (Michael, 2026-12-18, publications,
   * yalesites-org/d7-migration#42): book, publication, biblio, books,
   * book_reviews, research_item, and document-like types (elti_resource,
   * training_materials, file_upload, policy, private_files).
   */
  private const RESOURCE_WORDS = '/pub|paper|book|biblio|resource|file|document|pdf|material|polic|attachment|collection|download|lesson|teaching|journal|abstract|upload|guide|^research_item$/';

  /**
   * Resource-like names that belong to another kind.
   *
   * JIE's book authors fold into the books (siteSettings), data records and
   * timelines stay in the archive, media and event-like items have their own
   * ticket (yalesites-org/d7-migration#44), and homepage pieces are fragments.
   */
  private const NOT_RESOURCE = '/author|record|timeline|_schedule$|video|image|photo|gallery|podcast|media|audio|poster|flyer|event|lecture|seminar|talk|conferenc|colloq|series|session|carousel|slide|rotating|home|front|callout|hero|banner|promo|block|webform|web_form/';

  /**
   * Media item type names: videos, podcasts and photos.
   *
   * Unmigrated-content audit (2026-12-18, media items): multimedia, video,
   * podcast, image_upload, gallery_image, group_photo, ej_videos,
   * recording_classroom_sessions, digital_display_flyer and smaller ones.
   */
  private const MEDIA_WORDS = '/video|multimedia|podcast|audio|recording|image|photo|gallery|flyer|poster|colorbox|slideshow/';

  /**
   * Media-like names that are homepage pieces (carousels, sliders, header,
   * cover and background images).
   */
  private const NOT_MEDIA = '/carousel|rotating|header|hero|banner|front|home|feature|block|instagram|slider|_slide|cover|signage|grid|parallax/';

  /**
   * Event-like type names (family_event, lectures_colloquium, talks).
   */
  private const EVENT_WORDS = '/event|lecture|seminar|(^|_)talks?(_|$)|colloq|conferenc|series|session/';

  /**
   * Event-like names that are homepage pieces or system types.
   */
  private const NOT_EVENT = '/carousel|rotating|slide|front|home|block|webform|web_form|schedule/';

  /**
   * Whether a D7 type name is event-like (talks, lectures, seminars).
   */
  public static function eventLike(string $type): bool {
    return preg_match(self::EVENT_WORDS, $type) && !preg_match(self::NOT_EVENT, $type);
  }

  /**
   * Which media kind a media item type is: "video", "podcast" or "photo".
   *
   * Media ruling (Michael, 2026-12-18): a podcast is named for it or holds
   * only audio (a SoundCloud link); a photo type holds images and no video;
   * the rest are videos (a video field, or a video in the body).
   */
  public static function mediaKind(string $type, array $fields = []): string {
    $has = static fn(array $kinds): bool => (bool) array_intersect($kinds, array_values($fields));
    if (preg_match('/podcast|audio/', $type) || ($has(['soundcloud']) && !$has(['video_embed_field']) && !preg_match('/video/', $type))) {
      return 'podcast';
    }
    if (!preg_match('/video|multimedia|recording/', $type) && !$has(['video_embed_field', 'soundcloud'])) {
      return 'photo';
    }
    return 'video';
  }

  /**
   * The date field an event-like type keeps its start in, or NULL.
   *
   * Event-like ruling (Michael, 2026-12-18): a real date field (datetime,
   * date or datestamp); one named for a start, date or time first, an end or
   * second date last. A date kept as text (field_human_readable_date) isn't
   * one.
   */
  public static function eventDateField(array $fields): ?string {
    $dated = array_values(array_map('strval', array_keys(array_filter($fields, static fn($t) => in_array($t, ['datetime', 'date', 'datestamp'], TRUE)))));
    usort($dated, static function (string $a, string $b): int {
      $rank = static fn(string $f): int => preg_match('/end|_2$|deadline|updated|posted/', $f) ? 2 : (preg_match('/start|date|time/', $f) ? 0 : 1);
      return $rank($a) <=> $rank($b);
    });
    return $dated[0] ?? NULL;
  }

  /**
   * The recovery rule for each D7 type no earlier rule took.
   *
   * Unmigrated-content audit (Michael's rulings, 2026-12-18): types the
   * converter had no rule for, by kind. A type lands in exactly one rule, in
   * this order: people (profiles), FAQ (one Accordion page), feed copies and
   * news-like types (posts), page-like types (pages), publications and
   * media items (video, podcast or photo), event-like items (event), then
   * publications and documents (resources), then catalog records (pages
   * plus a list, the courses rule made general) for the rest.
   *
   * @param array $types
   *   Published D7 node counts by type.
   * @param array $fields
   *   Type => [field name => field type], the type's node field instances.
   * @param string[] $taken
   *   Types an earlier rule already handles (mapped, left out, listed).
   *
   * @return array<string, string>
   *   Type => rule ("people", "faq", "feed", "news", "page", "video",
   *   "podcast", "photo", "event", "resource" or "catalog"),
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
    // Media and event-like rulings (Michael, 2026-12-18,
    // yalesites-org/d7-migration#44): video and podcast items are a page
    // each, photo items a Gallery on the list that showed them, and dated
    // event-like items Events. An event-like type with no date field (the
    // date as free text) stays pages, as catalog records.
    if (preg_match(self::MEDIA_WORDS, $type) && !preg_match(self::NOT_MEDIA, $type)) {
      return self::mediaKind($type, $fields);
    }
    if (self::eventLike($type)) {
      return self::eventDateField($fields) !== NULL ? 'event' : 'catalog';
    }
    // Publications ruling (Michael, 2026-12-18): publications, books,
    // bibliography entries and document-like types are Resources.
    if (preg_match(self::RESOURCE_WORDS, $type) && !preg_match(self::NOT_RESOURCE, $type)) {
      return 'resource';
    }
    // Catalog records ruling (Michael, 2026-12-18): the general fallback.
    if (!preg_match(self::NOT_CATALOG, $type)) {
      return 'catalog';
    }
    return NULL;
  }

  /**
   * Which D7 field fills each Resource field, for a type the rule took.
   *
   * Publications ruling (Michael, 2026-12-18, yalesites-org/d7-migration#42):
   * Publication Info from the type's own fields, by name and field type:
   * authors (Non-Affiliated Authors unless a profile matches), the year,
   * journal (or publisher), volume, issue, pages, citation, abstract, ISBN
   * or DOI (Document Control Number), one file (Resource Media), one image
   * (teaser), a link (External Source when there is no file) and the body.
   * Term fields are kept as terms (terms ruling); everything else is listed
   * for the owner (unhomed()).
   *
   * @param array $fields
   *   Field name => D7 field type, for the type.
   *
   * @return array
   *   Role => field name; "authors" and "isbn" are lists, "author_names"
   *   a list of [first name field, last name field].
   */
  public static function resourcePicks(array $fields): array {
    $text = ['text', 'text_long', 'text_with_summary'];
    $named = static function (string $re, array $types, string $not = '') use ($fields): array {
      $out = [];
      foreach ($fields as $f => $t) {
        $f = (string) $f;
        if (in_array($t, $types, TRUE) && preg_match($re, $f) && ($not === '' || !preg_match($not, $f))) {
          $out[] = $f;
        }
      }
      return $out;
    };
    $picks = [];
    if (isset($fields['body'])) {
      $picks['body'] = 'body';
    }
    elseif ($long = $named('/body|description/', ['text_long', 'text_with_summary'])) {
      $picks['body'] = $long[0];
    }
    $picks['abstract'] = $named('/abstract|summary/', ['text_long', 'text_with_summary'])[0] ?? NULL;
    // Authors: text, term or node reference fields named for them. A type
    // with first and last name fields has those people as its authors (a
    // fellow's publication, a book review's reviewers); a contact isn't one.
    $picks['authors'] = $named('/author|contributor|edited_by|editor/', [...$text, 'taxonomy_term_reference', 'entityreference'], '/affilia|first|last|status|notes/');
    $last = $named('/last_?name/', ['text'], '/contact/');
    foreach ($picks['authors'] ? [] : $named('/first_?name/', ['text'], '/contact/') as $first) {
      $pair = str_replace('first', 'last', $first);
      $pair = isset($fields[$pair]) ? $pair : (count($last) === 1 ? $last[0] : NULL);
      if ($pair !== NULL && in_array($pair, $last, TRUE)) {
        $picks['author_names'][] = [$first, $pair];
      }
    }
    // The year: a field named for the publication year or date first, then
    // any year, then any date. Dates of office work (received, notified)
    // and academic or fellowship years aren't publication dates.
    $dated = ['number_integer', 'text', 'datetime', 'date', 'datestamp', 'list_text', 'list_integer'];
    $not_pub = '/received|notified|fellowship|academic|semester|sort|order|bookid/';
    $picks['year'] = $named('/publi.*(year|date)|year_of_pub|press_year/', $dated, $not_pub)[0]
      ?? $named('/year/', $dated, $not_pub)[0]
      ?? $named('/date/', ['datetime', 'date', 'datestamp'], $not_pub)[0] ?? NULL;
    $picks['journal'] = $named('/journal|publisher|press|routledge/', [...$text, 'entityreference'], '/year|link|url|contact|notes|_issue|website/')[0] ?? NULL;
    $picks['volume'] = $named('/volume/', ['text', 'number_integer'], '/year/')[0] ?? NULL;
    $picks['issue'] = $named('/issue/', ['text', 'number_integer'], '/year/')[0] ?? NULL;
    $picks['pages'] = isset($fields['field_pages']) ? 'field_pages' : NULL;
    $picks['citation'] = $named('/citation/', $text)[0] ?? NULL;
    $isbn = $named('/isbn/', ['text']);
    usort($isbn, static fn($a, $b) => (str_contains($b, '13') <=> str_contains($a, '13')) ?: strcmp($a, $b));
    $picks['isbn'] = $isbn;
    $picks['doi'] = $named('/doi/', ['text', 'link_field', 'url'])[0] ?? NULL;
    // The link: a DOI link, else one named for the item itself, else the
    // type's only link. Social, video, review and conference links aren't
    // the item.
    $links = $named('/./', ['link_field', 'url'], '/facebook|twitter|social|video|conference|review|contact|process_map|instructor/');
    $item_links = array_values(array_filter($links, static fn($f) => (bool) preg_match('/doi|publi|pub_|book|paper|story|external|source|resource|url|link|website|more_info|arxiv/', $f)));
    $picks['link'] = $named('/doi/', ['link_field', 'url'])[0] ?? $item_links[0] ?? (count($links) === 1 ? $links[0] : NULL);
    $files = $named('/./', ['file']);
    $public = array_values(array_filter($files, static fn($f) => !preg_match('/private|protected/', $f)));
    $picks['file'] = $public[0] ?? $files[0] ?? NULL;
    $picks['image'] = $named('/./', ['image'], '/slideshow|gallery/')[0] ?? NULL;
    return array_filter($picks, static fn($v) => $v !== NULL && $v !== []);
  }

  /**
   * The fields of a Resource type that have no Resource home.
   *
   * Everything resourcePicks() didn't take, except term fields (kept as
   * Tags or Category) and the title module's title_field.
   *
   * @return string[]
   *   Field names, in the type's order.
   */
  public static function unhomed(array $fields, array $picks): array {
    $taken = [];
    array_walk_recursive($picks, static function ($f) use (&$taken) {
      $taken[] = (string) $f;
    });
    $out = [];
    foreach ($fields as $f => $t) {
      if (!in_array((string) $f, $taken, TRUE) && $t !== 'taxonomy_term_reference' && $f !== 'title_field') {
        $out[] = (string) $f;
      }
    }
    return $out;
  }

  /**
   * The long text fields of a Resource type that become sections.
   *
   * Michael (approvals board, 2026-12-19): long text fields with no Resource
   * home (teaching modules' learning outcomes and assignments) are labeled
   * sections under the body, the field's label as the heading. Only long
   * text (text_long, text_with_summary) that unhomed() lists; short fields
   * stay listed for the owner.
   *
   * @param array $fields
   *   Field name => D7 field type, for the type.
   * @param array $picks
   *   resourcePicks() for the type.
   *
   * @return string[]
   *   Field names, in the type's order.
   */
  public static function sectionFields(array $fields, array $picks): array {
    return array_values(array_filter(self::unhomed($fields, $picks),
      static fn($f) => in_array($fields[$f] ?? '', ['text_long', 'text_with_summary'], TRUE)));
  }

  /**
   * The D7 types a Resource type's author references point at, to fold in.
   *
   * Publications ruling (Michael, 2026-12-18): JIE's book_author items are
   * the books' authors, not items of their own. A referenced type folds when
   * its name says author and no rule mapped it.
   *
   * @param array $referenced
   *   Referenced D7 type => count of its published items.
   * @param string[] $mapped
   *   Types a rule already handles.
   *
   * @return string[]
   *   The types that fold into their books.
   */
  public static function foldedAuthorTypes(array $referenced, array $mapped): array {
    return array_values(array_filter(array_map('strval', array_keys($referenced)),
      static fn($t) => (bool) preg_match('/author/', $t) && !in_array($t, $mapped, TRUE)));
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
