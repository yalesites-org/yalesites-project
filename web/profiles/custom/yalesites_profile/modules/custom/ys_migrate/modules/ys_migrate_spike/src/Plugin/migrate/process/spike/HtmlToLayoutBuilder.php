<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\block_content\BlockContentInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;
use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\MigrateSkipRowException;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * SPIKE: turns D7 body HTML into a YaleSites page layout.
 *
 * Throwaway code for the rotc.yale.edu migration spike and the HTML pattern
 * board. It is not a decision on migration mechanism
 * (yalesites-org/YaleSites-Internal#1561) or on converter architecture.
 *
 * The body is cleaned (h1 shift, bold-only paragraphs to headings, definition
 * lists, accordion shortcodes) and then split, in document order, into parts.
 * Each part becomes one or more blocks; layout tables and div columns become
 * column sections between one-column sections. Every rule below cites the
 * ruling that set it: "spike" (rotc review board) or "pattern" (HTML pattern
 * board, 2026-10-23). Anything it can't place is a migrate message, never a
 * silent drop.
 *
 * Usage:
 * @code
 * layout_builder__layout:
 *   plugin: spike_html_to_layout_builder
 *   source: body/0/value
 *   file_dest_dir: d7
 *   # Optional. Default page. Other bundles keep their default sections and
 *   # get the content in the one labeled "Content Section".
 *   bundle: post
 *   # Optional. Default: the D7 site_frontpage nid the runner stores in state.
 *   front_page_nid: 1
 * @endcode
 */
#[MigrateProcess(id: 'spike_html_to_layout_builder')]
class HtmlToLayoutBuilder extends ProcessPluginBase implements ContainerFactoryPluginInterface {

  /**
   * Characters a link field's title column holds (varchar 255).
   */
  const LINK_TITLE_MAX = 255;

  /**
   * Characters file_managed.uri holds (varchar 255).
   */
  const FILE_URI_MAX = 255;

  /**
   * Tags kept inside text blocks; everything else is unwrapped (content kept).
   *
   * Mirrors what basic_html allows, so what the migration writes is what an
   * editor would see after saving.
   */
  private const KEEP_TAGS = [
    'p', 'br', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'a', 'strong',
    'em', 'b', 'i', 'blockquote', 'table', 'thead', 'tbody', 'tr', 'th', 'td',
    'span', 'sup', 'sub', 'cite', 'code', 'pre', 'caption',
  ];

  /**
   * Elements that can't be carried over. Pattern ruling: drop and report.
   */
  private const UNSUPPORTED_TAGS = ['script', 'object', 'embed', 'video', 'audio', 'form', 'noscript'];

  /**
   * Embed hosts YaleSites' ys_embed sources accept (YouTube/Vimeo go to video).
   *
   * Qualtrics is left out: its ys_embed source has been inactive since
   * YSP-618 (Aug 2024), so a Qualtrics iframe is flagged as unsupported.
   */
  private const EMBED_HOSTS = [
    'google.com', 'calendar.google.com', 'forms.office.com', 'forms.microsoft.com',
    // Overnight Dec 15 (gap-qualtrics, proposed): the editor guide says Yale
    // no longer supports Qualtrics, so a survey is flagged, not embedded.
    'powerbi.com', 'soundcloud.com', 'jwplayer.com', 'jwplatform.com', 'instagram.com', 'twitter.com',
    'x.com', 'bsky.app', 'localist.com', 'events.yale.edu', '25live.collegenet.com', 'github.com',
  ];

  /**
   * Document extensions that ys_core's getUrlType() shows as downloads.
   */
  private const DOC_EXT = 'pdf|docx?|xlsx?|pptx?|zip|csv|rtf|xml';

  /**
   * Blocks the column layouts accept (page allow-lists); others are downgraded.
   */
  private const COLUMN_SAFE = ['text', 'image', 'embed', 'video', 'divider', 'unsupported', 'embed_unsupported', 'link_grid', 'newsletter_form'];

  /**
   * Parts the 70/30 section's content region accepts (page allow-list).
   */
  private const TWO_COLUMN_SAFE = ['text', 'image', 'embed', 'video', 'divider', 'unsupported', 'embed_unsupported', 'gallery', 'accordion', 'quote', 'link_grid', 'list', 'newsletter_form', 'tabs'];

  /**
   * Blocks a 70/30 sidebar accepts (page allow-list); others are reported.
   */
  /**
   * Blocks that read as a band: a good last block, flush to the footer.
   */
  private const BANNER_LIKE = ['callout', 'cta_banner', 'quick_links'];

  private const SIDEBAR_BLOCKS = ['text', 'image', 'video', 'divider', 'pull_quote', 'link_grid'];

  /**
   * Acronyms an all-caps heading keeps when it goes to sentence case.
   */
  private const HEADING_ACRONYMS = ['DUS', 'DGS', 'MA', 'BA', 'BS', 'MS', 'NIH', 'NSF', 'USA', 'MD', 'MPH'];

  /**
   * Owner-facing notes from the last splitHtml() call (see splitNotes()).
   *
   * @var string[]
   */
  private static array $splitNotes = [];

  /**
   * The unpublished page listing the hub scan's broken links (node-shortlinks).
   */
  public const BROKEN_LINKS_TITLE = 'Migration: broken links';

  /**
   * Where that page lives.
   */
  public const BROKEN_LINKS_PATH = '/migration-broken-links';

  /**
   * How every Yale D7 template sample page ("Subpage 1", "Subpage 2") starts.
   */
  private const TEMPLATE_SAMPLE = 'This page shows the various text and formatting styles offered through';

  /**
   * The Yale D7 template's four starter news stories (titles).
   *
   * Tool review board (Michael, 2026-12-15, tool-review-p09): skip the
   * template's sample news. About 30 of 80 cached sites still have them.
   */
  public const STARTER_STORIES = [
    'Tree of life of birds almost complete',
    'Yale researchers share some of their coldest moments',
    'Portraits of Lincoln among ‘jewels’ of newly acquired photography collection',
    '‘Everything is Dada’ in Yale Art Gallery’s new exhibit',
  ];

  /**
   * Whether a post title is one of the template's starter stories.
   */
  public static function isStarterStory(string $title): bool {
    $key = self::titleKey($title);
    foreach (self::STARTER_STORIES as $t) {
      if ($key === self::titleKey($t)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly UuidInterface $uuid,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): self {
    return new self($configuration, $plugin_id, $plugin_definition,
      $container->get('entity_type.manager'), $container->get('uuid'));
  }

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property): array {
    $this->executable = $migrate_executable;
    $this->bands = [];
    $this->tail = [];
    $this->sidebarSide = NULL;
    $this->sidebarOverflow = [];
    $this->listSlot = '';
    $this->headingStack = [];
    $this->headingFixes = 0;
    $this->tableFixes = 0;
    $this->vagueLinks = 0;
    $this->a11yFixed = [];
    $html = (string) $value;
    // Day round 15: a body in the PHP code format showed its code's output.
    if (str_contains($html, '<?php')) {
      $this->report('D7 body ran PHP code; only its plain HTML came over');
      $html = D7Context::withoutPhp($html);
    }
    $bundle = $this->configuration['bundle'] ?? 'page';
    // Day board (Michael, 2026-10-24): D7 post fields with no YaleSites home
    // are labeled lines, author at the top and the rest at the bottom.
    // Event-like ruling (Michael, 2026-12-18): on events, only for the
    // event-like types mapped from other D7 types.
    $extra_types = $this->configuration['extra_fields'] ?? NULL;
    if ($extra_types === 'event_like') {
      $extra_types = isset(((array) \Drupal::state()->get('ys_migrate_spike.event_date_fields', []))[(string) $row->getSourceProperty('type')]);
    }
    if (!empty($extra_types)) {
      $extra = $row->getDestinationProperty('_extra') ?: [];
      $html = ($extra['top'] ?? '') . $html . ($extra['bottom'] ?? '');
    }
    // Board ruling (POC round 2): the Yale D7 template's sample pages are demo
    // content, not the site's. 21 of 46 corpus sites still publish them.
    if ($bundle === 'page' && self::isTemplateSample($html)) {
      throw new MigrateSkipRowException('D7 template sample page (demo content): skipped');
    }
    if ($bundle === 'post' && self::isStarterStory((string) $row->getSourceProperty('title'))) {
      throw new MigrateSkipRowException('D7 template starter news story (demo content): skipped (tool-review-p09)');
    }
    $front = $this->configuration['front_page_nid'] ?? \Drupal::state()->get('ys_migrate_spike.front_nid', '');
    $nid = (string) $row->getSourceProperty('nid');
    $is_front = $nid !== '' && $nid === (string) $front;
    $type = (string) ($row->getSourceProperty('type') ?: $bundle);
    // Ruling 7 (Michael, Dec 6): a page about one person is converted as a
    // page like any other, but listed for the owner and for the later
    // person-page scan (poc/handoff.py writes the list file).
    if ($bundle === 'page' && !$is_front && ($why = self::likelyPersonPage((string) $row->getSourceProperty('title'), $html))) {
      $this->report("Likely person page (ruling 7, not converted to a profile): node/$nid \"" . $row->getSourceProperty('title') . "\" ($why)");
    }
    // Board rulings (POC round 2): sidebars come over on pages; the homepage
    // gets its image banner.
    $sidebar = $nid !== '' ? $this->sidebarFor((int) $nid, $type, $bundle, $is_front) : [];
    // Sidebar boxes ruling (yalesites-org/d7-migration#45): a profile's boxes
    // go under its contact info, in the display's own 70/30 Content Section
    // (bundleSections()), not in a second sidebar section.
    [$sidebar, $profile_side] = self::splitProfileSidebar($bundle, $sidebar);
    // Rule gaps (Michael, 2026-12-03, heading-order): the body's headings
    // start over after the sidebar's.
    $this->headingStack = [];
    if ($is_front && $bundle === 'page') {
      $html = $this->logosToFooter($html);
      // Loop round 6 (psychology): a front node body the live homepage never
      // draws (no main content block there) stays off the new homepage.
      if (trim(strip_tags($html)) !== '' && D7Context::liveFrontShowsBody() === FALSE) {
        $this->report('Homepage: the D7 front page text is not shown on the live homepage, so it was left off: ' . mb_substr(trim(strip_tags($html)), 0, 80));
        $html = '';
      }
    }
    if ($nid !== '') {
      $html = $this->withContentBlocks($html, (int) $nid, $type, $bundle, $is_front);
    }
    // Day round 16 (legacy.yalesites): insert_block / insert_view tokens.
    $html = $this->inlineBlockTokens($html);
    // Demo board round 3 (Michael, Dec 8): per-page decisions made before
    // the run (poc/overrides.json "styled_lines") on which styled lines are
    // headings and which are emphasized text.
    if ($nid !== '' && ($decisions = self::styledLineDecisionsFor((int) $nid))) {
      $html = self::applyStyledLines($html, $decisions);
    }
    // Batch-2 calls board (Michael, 2026-10-29, homepage-items-as-events):
    // dated homepage items that read as events become Events plus an Event
    // View in their place.
    if ($is_front && $bundle === 'page' && ($plan = self::homepageEventPlan($html))) {
      $html = $this->homepageEvents($plan);
    }
    // Round 6 (chat): a D7 page that lists people or citations becomes
    // Profiles or Resources plus list blocks; lines that don't parse stay as
    // text and are reported. The plan comes from poc/detect_lists.py.
    if ($bundle === 'page' && $nid !== '' && ($plan = self::listPlan()[$nid] ?? NULL) && self::peoplePlanDropsBios($plan)) {
      $this->report('People list page left as it was: its bios would come apart from their names (' . count($plan['entries']) . ' people, ' . count($plan['misses'] ?? []) . ' lines not parsed)');
    }
    elseif ($bundle === 'page' && $nid !== '' && ($plan = self::listPlan()[$nid] ?? NULL)) {
      $html = $this->listPage($plan, (string) $row->getSourceProperty('title'), $html);
    }
    // Batch-2 calls board (Michael, 2026-10-29): a page that is mainly a list
    // of titled documents becomes Resources plus a Resource View the same way.
    elseif ($bundle === 'page' && $nid !== '' && ($plan = self::documentListPlan($html))) {
      $html = $this->listPage($plan, (string) $row->getSourceProperty('title'));
    }
    // Open-calls board (Michael, 2026-10-29, samples-student-work): a
    // document page grouped under headings gets a Resource View per heading.
    elseif ($bundle === 'page' && $nid !== '' && ($plan = self::documentGroupsPlan($html))) {
      $html = $this->listPage($plan, (string) $row->getSourceProperty('title'));
    }
    // Batch-2 calls board (Michael, 2026-10-29, single-person-letter-
    // reference-card): a one-person letter whose person has a profile shows
    // a reference card of that profile in place of the name and photo.
    elseif ($bundle === 'page' && $nid !== '' && !$is_front && ($person = self::letterPerson($html))
      && ($profile = $this->existingProfile(['name' => $person['name'], 'email' => $person['email']]))) {
      $html = str_replace('<p>[[spike:person]]</p>', '<p>[[spike:reference:' . $profile->id() . ']]</p>', $person['html']);
      $this->report('One-person letter page (single-person-letter-reference-card ruling): the name and photo of ' . $person['name'] . ' became a reference card of their profile');
    }
    // Board 2026-10-24 (Michael): a D7 event's speaker field becomes a
    // "Speaker:" line at the top of the description, for now.
    if ($nid !== '' && $bundle === 'event') {
      try {
        $html = D7Context::speakerHtml(D7Context::speakers((int) $nid)) . $html;
      }
      catch (\Exception) {
      }
    }
    // Dec 7 second pass (yalesite671 /rental_faq): a basic page that is a
    // run of question headings becomes an Accordion (posts never do).
    if ($bundle === 'page' && !$is_front && ($faq = self::faqHeadingsAccordion($html)) !== $html) {
      $html = $faq;
      $this->report('Question headings with their answers became an Accordion (FAQ page)');
    }
    // Round 3 (neuroscience): a D7 FAQ field (faqfield) under the body
    // becomes an Accordion block there.
    if ($nid !== '' && $bundle === 'page') {
      try {
        $html .= D7Context::faqHtml(D7Context::faqItems((int) $nid));
      }
      catch (\Exception) {
      }
      // Round 11 (kgsa): the Yale template's "File Attachments" field listed
      // its files under the body; they come over as links there.
      try {
        $html .= D7Context::attachmentsHtml(D7Context::attachments((int) $nid, $type));
      }
      catch (\Exception) {
      }
    }
    // Dec 7 second pass (yalesite956 event "Materials", 2 PDFs): an event's
    // or post's own file field lists its files under the body too.
    elseif ($nid !== '' && in_array($bundle, ['event', 'post'], TRUE)) {
      try {
        $html .= D7Context::attachmentsHtml(D7Context::attachments((int) $nid, $type, TRUE));
      }
      catch (\Exception) {
      }
    }
    if (!empty($this->configuration['contact'])) {
      $html .= self::contactLine($row->getSourceProperty('field_contact_name')[0] ?? [], (string) ($row->getSourceProperty('field_email')[0]['email'] ?? ''), (string) ($row->getSourceProperty('field_phone')[0]['value'] ?? ''));
    }
    $banner = $is_front && $bundle === 'page' ? $this->homepageBanner((int) $nid, $type) : NULL;
    if (!$is_front && $bundle === 'page' && $nid !== '') {
      $banner = $this->sectionBanner((int) $nid, $type);
    }
    $header_reusable = [];
    if ($nid !== '' && $bundle === 'page') {
      foreach (D7Context::headerImageBlocks((int) $nid, $type, $is_front) as $hb) {
        // Board 2026-10-24 (millerlab): a header photo that isn't banner
        // shaped is an Image block at the top of the page, shown whole.
        if (($hb['shape'] ?? 'banner') === 'photo') {
          $html = '<p><img src="' . htmlspecialchars($hb['src'], ENT_QUOTES) . '" alt="' . htmlspecialchars($hb['alt'], ENT_QUOTES) . '"></p>' . $html;
          continue;
        }
        // Chat board (round 4, sharecenter): the D7 header image spans the
        // page above the title. Only the Banner Section is full width, and it
        // can't hold reusable blocks, so every page gets its own image banner.
        if (!$banner) {
          $banner = $this->headerHero($hb);
        }
      }
      // Nursing-notes board (Michael, 2026-12-21, page-field-boxes-as-shown):
      // a page's own image field D7 shows as a block above the text (Nursing's
      // Banner Images) is the page banner when banner-shaped, else an image
      // at the top, like a header image block.
      try {
        $field_images = D7Context::pageFieldImages((int) $nid, $type, $is_front);
      }
      catch (\Exception) {
        $field_images = [];
      }
      foreach ($field_images as $hb) {
        if ($hb['shape'] === 'banner' && !$banner && ($banner = $this->headerHero($hb))) {
          $this->report("Page photo field D7 showed above the text became the page banner (page-field-boxes-as-shown): {$hb['field']}");
          continue;
        }
        $html = '<p><img src="' . htmlspecialchars($hb['src'], ENT_QUOTES) . '" alt="' . htmlspecialchars($hb['alt'], ENT_QUOTES) . '"></p>' . $html;
        $this->report("Page photo field D7 showed above the text became an image at the top (page-field-boxes-as-shown): {$hb['field']}");
      }
    }

    // Round 4 (urbanization): D7's node-embed filter drew [[nid:103]] as the
    // embedded node. The token never showed as text; it's reported instead.
    $html = preg_replace_callback('/\[\[nid:(\d+)[^\]]*\]\]/', function ($m) {
      $this->report("Embedded D7 node not carried over: [[nid:{$m[1]}]]");
      return '';
    }, $html);
    // Overnight Dec 15 (gap-faq-accordion): question runs become accordions
    // on pages only; a news post's Q&A is an interview.
    BlockGaps::$faqAllowed = $bundle === 'page';
    $parts = self::splitHtml($html, $this->destDir(), (string) $row->getSourceProperty('title'));
    BlockGaps::$faqAllowed = TRUE;
    array_map([$this, 'report'], self::splitNotes());
    $parts = $this->expandSections($parts, (string) $row->getSourceProperty('title'));
    // AI block picker pilot (yalesites-org/d7-migration#14; Michael, chat
    // 2026-12-15, option A): a page's parts are written out for the picker,
    // and a page the picker has checked picks for takes its parts instead.
    if ($bundle === 'page' && $nid !== '') {
      $parts = $this->aiPickerParts((int) $nid, (string) $row->getSourceProperty('title'), $parts, (bool) $sidebar);
    }
    // Michael (chat, 2026-12-14, yale.edu): the sections a homepage node
    // picks by reference follow the banner (custom-site rule).
    if ($is_front && $nid !== '' && $bundle === 'page') {
      try {
        array_push($parts, ...$this->homepageRefParts((int) $nid));
        array_push($parts, ...$this->homePanelParts((int) $nid));
      }
      catch (\Exception $e) {
        $this->report('Homepage sections not built: ' . mb_substr($e->getMessage(), 0, 120));
      }
    }
    // Board (POC round 2, konezny): the D7 news image showed on the page;
    // YaleSites posts only use the teaser image in listings, so it leads the body.
    $lead_fid = NULL;
    if (($this->configuration['lead_image'] ?? '') === 'auto') {
      // The first image field on the D7 node (news image, reflection image...).
      foreach ($row->getSource() as $key => $v) {
        if (str_starts_with((string) $key, 'field_') && is_array($v) && isset($v[0]['fid']) && array_key_exists('alt', $v[0])) {
          $lead_fid = $v[0]['fid'];
          break;
        }
      }
    }
    elseif (!empty($this->configuration['lead_image'])) {
      $lead_fid = $row->get($this->configuration['lead_image']);
    }
    // Round 4 (urbanization): only when the D7 page shows that image; one site
    // hid the field, and posts led with another person's photo.
    if ($lead_fid && (\Drupal::state()->get('ys_migrate_spike.lead_shown', [])[$type] ?? TRUE) === FALSE) {
      $lead_fid = NULL;
    }
    if ($lead_fid && ($media_id = $this->migratedMediaId((string) $lead_fid))) {
      $media = $this->entityTypeManager->getStorage('media')->load($media_id);
      // Board (round 3, reimaginingchurch): where D7 floats this type's image
      // beside the text (read from a sample live page), it's a Wrapped Image.
      $float = \Drupal::state()->get('ys_migrate_spike.lead_float', [])[$type] ?? NULL;
      if ($float && ($parts[0]['type'] ?? '') === 'text') {
        $first = array_shift($parts);
        array_unshift($parts, ['type' => 'wrapped', 'src' => '', 'alt' => '', 'media' => $media, 'position' => $float, 'html' => $first['html']]);
      }
      else {
        array_unshift($parts, ['type' => 'image', 'src' => '', 'alt' => '', 'media' => $media]);
      }
    }
    // Board (POC round 2, reimaginingchurch): videos in D7 fields (or on a
    // referenced video node) follow the body as video blocks.
    $in_body = implode(' ', array_map(static fn($p) => $p['url'] ?? '', $parts));
    try {
      foreach ($nid !== '' ? D7Context::videoUrls((int) $nid) : [] as $url) {
        $id = preg_replace('#^.*(?:v=|youtu\.be/|vimeo\.com/)([\w-]+).*$#', '$1', $url);
        if ($id !== '' && !str_contains($in_body, $id)) {
          $parts[] = ['type' => 'video', 'url' => $url];
        }
      }
    }
    catch (\Exception) {
    }
    // Media ruling (Michael, 2026-12-18, yalesites-org/d7-migration#44): a
    // video or podcast item's audio follows its text, an audio file as an
    // Audio Player, a SoundCloud link as a SoundCloud Embed.
    if ($nid !== '' && isset(((array) \Drupal::state()->get('ys_migrate_spike.media_types', []))[$type])) {
      try {
        array_push($parts, ...$this->mediaAudioParts(D7Context::mediaFiles((int) $nid), (string) $row->getSourceProperty('title'), implode(' ', array_map(static fn($p) => ($p['url'] ?? '') . ' ' . ($p['code'] ?? '') . ' ' . ($p['src'] ?? ''), $parts))));
      }
      catch (\Exception) {
      }
    }
    // Pages only: a profile or event with no body still has its fields (loop, postlab).
    if (!$parts && !$sidebar && $bundle === 'page' && !D7Context::isRedirected((int) $nid)) {
      // Board (POC round 2, reimaginingchurch): a blank page needs the owner.
      $this->report('Empty page: flag it for the site owner to fill in or remove');
    }
    // Chat board ruling (round 4): the D7 header image sits full width in its
    // own one-column section, then the content (and its 70/30 sidebar).
    $content_sections = $header_reusable ? [['layout' => 'layout_onecol', 'regions' => ['content' => $header_reusable], 'header' => TRUE]] : [];
    $current = [];
    // With a sidebar, the first section is 70/30: its content must fit there.
    // Section rules board (Michael, 2026-12-03): sidebars keep their side
    // (sidebars), a D7 rule beside the sidebar is the section divider
    // (dividers), and a D7 colored band is a colored section (colors).
    $sidebar_layout = $this->sidebarSide === 'left' ? 'ys_layout_two_column_30_70' : 'ys_layout_two_column';
    $sidebar_settings = \Drupal::state()->get('ys_migrate_spike.sidebar_rule') ? ['divider' => TRUE] : [];
    $below_sidebar = [];
    $pre_sidebar = [];
    $wrapped_in_order = 0;
    $pre_text = '';
    $theme = NULL;
    $close = static function () use (&$current, &$content_sections, $sidebar, $sidebar_layout, $sidebar_settings, &$theme): void {
      $has_content = array_filter($content_sections, static fn($cs) => empty($cs['header']));
      $content_sections[] = $sidebar && !$has_content
        ? ['layout' => $sidebar_layout, 'regions' => ['content' => $current, 'sidebar' => $sidebar], 'settings' => $sidebar_settings]
        : ['layout' => 'layout_onecol', 'regions' => ['content' => $current]] + ($theme ? ['settings' => ['theme' => $theme]] : []);
      $current = [];
    };
    $parts = self::headingIntoCards($parts);
    // A band's parts follow in its own section, its color on each.
    $flat = [];
    foreach ($parts as $part) {
      if ($part['type'] === 'band') {
        // Michael (chat, 2026-12-15): a band may name its Section Theme.
        $color = isset($part['theme']) ? (string) $part['theme'] : $this->sectionTheme((string) $part['color'], $is_front);
        foreach ($part['parts'] as $inner) {
          $flat[] = $inner + ['_theme' => $color, '_band' => TRUE];
        }
        $flat[] = ['type' => '_band_end'];
        continue;
      }
      $flat[] = $part;
    }
    $parts = $flat;
    $in_band = FALSE;
    $spot_moves = static fn(array $p): bool => (in_array($p['type'], ['wrapped', 'portrait_spotlight'], TRUE) || ($p['type'] === 'image' && !empty($p['small']) && empty($p['link'])))
      && !(trim((string) ($p['alt'] ?? '')) === '' && !empty($p['small']));
    $spot_lead = '';
    foreach ($parts as $pi => $part) {
      if ($part['type'] === '_band_end') {
        if ($current) {
          $close();
        }
        $theme = NULL;
        $in_band = FALSE;
        continue;
      }
      if (!empty($part['_band']) && !$in_band) {
        $in_band = TRUE;
        // A band before the sidebar's section closes stays in it, uncolored:
        // a colored 70/30 section would paint the sidebar too.
        if ($sidebar && !array_filter($content_sections, static fn($cs) => empty($cs['header']))) {
          $theme = NULL;
        }
        else {
          if ($current) {
            $close();
          }
          $theme = $part['_theme'] ?? NULL;
        }
      }
      $first = $sidebar && !array_filter($content_sections, static fn($cs) => empty($cs['header'])) ? self::TWO_COLUMN_SAFE : FALSE;
      $cells = $part['type'] === 'columns' ? $part['cells'] : NULL;
      if ($cells && in_array(count($cells), [2, 3], TRUE)) {
        // Pattern ruling: layout tables and div columns become column sections.
        if ($current || $first) {
          $close();
        }
        $names = ['content_primary', 'content_secondary', 'content_tertiary'];
        $regions = [];
        foreach ($cells as $i => $cell_parts) {
          $regions[$names[$i]] = [];
          foreach ($cell_parts as $cp) {
            array_push($regions[$names[$i]], ...$this->blocksFor($cp, TRUE));
          }
        }
        $content_sections[] = [
          'layout' => count($cells) === 2 ? 'ys_layout_two_column_50_50' : 'ys_layout_three_column_33_33_33',
          'regions' => $regions,
        ] + ($theme ? ['settings' => ['theme' => $theme]] : []);
        continue;
      }
      if ($cells) {
        // One cell, or more than three: flatten in order.
        foreach ($cells as $cell_parts) {
          foreach ($cell_parts as $cp) {
            array_push($current, ...$this->blocksFor($cp, $first));
          }
        }
        continue;
      }
      // Loop board (Michael, 2026-12-21, call-spotlight-sidebar): a photo D7
      // floated beside text can't be a spotlight in the main column next to a
      // sidebar. The sidebar section keeps the main text; those photos and
      // their text follow in a one-column section of spotlights below it.
      // Small photos with no alt text stay (call-small-image-beside-sidebar);
      // wider ones move (MB&B Undergraduate, the call's own example).
      // A heading right above a photo that moves goes with it (MB&B
      // Undergraduate: "Combined B.S. & M.S." was left behind on its own).
      if ($first && $part['type'] === 'text' && preg_match('#^\s*<h([2-6])\b[^>]*>.*?</h\1>\s*$#s', (string) $part['html']) && isset($parts[$pi + 1]) && $spot_moves($parts[$pi + 1])) {
        $spot_lead = (string) $part['html'];
        continue;
      }
      // Loop board call-small-image-beside-sidebar (Michael, 2026-12-22,
      // drop-decorative): a small image with no alt text in the sidebar's
      // section (walpole's 100px pointing hand) can only be a full-width
      // Image there. It's left out and logged; its text stays.
      // Walpole's hand beside its paragraph reads as a portrait spotlight; its
      // fallback is the plain wrapped image the rule looks at.
      if ($first && $part['type'] === 'portrait_spotlight' && isset($part['fallback']) && self::decorativeBesideSidebar((array) $part['fallback'])) {
        $part = (array) $part['fallback'];
      }
      if ($first && self::decorativeBesideSidebar($part)) {
        $this->report('Small decorative image (no alt text) in a sidebar section left out: ' . basename((string) parse_url((string) ($part['src'] ?? ''), PHP_URL_PATH)) . (!empty($part['link']) ? ' (it linked to ' . $part['link'] . ')' : ''));
        if ($part['type'] === 'wrapped' && trim(strip_tags((string) ($part['html'] ?? ''))) !== '') {
          array_push($current, ...$this->blocksFor(['type' => 'text', 'html' => $part['html']], $first));
        }
        continue;
      }
      if ($first && $spot_moves($part)) {
        if ($spot_lead !== '') {
          // A spotlight names it as its heading; a wrapped photo (and a
          // spotlight's fallback) takes it as the lead above its text.
          if ($part['type'] === 'portrait_spotlight' && trim((string) ($part['heading'] ?? '')) === '') {
            $part['heading'] = self::trimSpace(html_entity_decode(strip_tags($spot_lead), ENT_QUOTES | ENT_HTML5));
          }
          elseif ($part['type'] !== 'portrait_spotlight') {
            $part['html'] = $spot_lead . ($part['html'] ?? '');
            $part['lead'] = $spot_lead;
          }
          if (isset($part['fallback']['type']) && $part['fallback']['type'] === 'wrapped' && empty($part['fallback']['lead'])) {
            $part['fallback']['html'] = $spot_lead . ($part['fallback']['html'] ?? '');
            $part['fallback']['lead'] = $spot_lead;
          }
          $spot_lead = '';
        }
        // Loop follow-ups board (Michael, 2026-12-22, fix-float-order
        // dropped, "should it be a wrapped image?"): the photo stays a
        // Wrapped Image in D7's reading order. The 70/30 main column doesn't
        // allow a Wrapped Image, so it takes a one-column section: before
        // the sidebar section when nothing comes above it (archsci's
        // Welcome), else the sidebar section ends there and the page goes
        // on in one-column sections.
        $wpart = $part['type'] === 'portrait_spotlight' && isset($part['fallback']) ? (array) $part['fallback'] : $part;
        // A short run above it (archsci People: a name and an email) goes
        // with it, so the sidebar doesn't stand beside two lines and a gap.
        if (!$current || mb_strlen(self::trimSpace(html_entity_decode($pre_text, ENT_QUOTES | ENT_HTML5))) < 400) {
          array_push($pre_sidebar, ...$current, ...$this->blocksFor($wpart, FALSE));
          $current = [];
          $pre_text = '';
        }
        else {
          $close();
          array_push($current, ...$this->blocksFor($wpart, FALSE));
        }
        $wrapped_in_order++;
        continue;
      }
      if ($first) {
        $pre_text .= ' ' . strip_tags((string) ($part['html'] ?? ''));
      }
      array_push($current, ...$this->blocksFor($part, $first));
    }
    if ($current || !array_filter($content_sections, static fn($cs) => empty($cs['header']))) {
      $close();
    }
    if ($pre_sidebar) {
      $at = count($content_sections);
      foreach ($content_sections as $i => $cs) {
        if (isset($cs['regions']['sidebar'])) {
          $at = $i;
          break;
        }
      }
      array_splice($content_sections, $at, 0, [['layout' => 'layout_onecol', 'regions' => ['content' => $pre_sidebar]]]);
    }
    if ($wrapped_in_order) {
      $this->report(sprintf('%d photo(s) D7 floated beside text became Wrapped Images in D7\'s order, each in a one-column section because the sidebar section can\'t hold one (call-float-wrapped)', $wrapped_in_order));
    }
    if ($below_sidebar) {
      $spot_blocks = [];
      foreach ($below_sidebar as $bp) {
        array_push($spot_blocks, ...$this->blocksFor($bp, FALSE));
      }
      $at = count($content_sections);
      foreach ($content_sections as $i => $cs) {
        if (isset($cs['regions']['sidebar'])) {
          $at = $i + 1;
          break;
        }
      }
      array_splice($content_sections, $at, 0, [['layout' => 'layout_onecol', 'regions' => ['content' => $spot_blocks]]]);
      $this->report(sprintf('%d photo(s) D7 floated beside text moved, with their text, to a one-column section below the sidebar section (call-spotlight-sidebar)', count($below_sidebar)));
    }
    // Section rules board (Michael, 2026-12-03, sidebars): sidebar blocks a
    // sidebar can't hold join the bottom of the main column.
    if ($this->sidebarOverflow) {
      foreach ($content_sections as $i => $cs) {
        if (isset($cs['regions']['sidebar'])) {
          array_push($content_sections[$i]['regions']['content'], ...$this->sidebarOverflow);
          $this->sidebarOverflow = [];
          break;
        }
      }
      if ($this->sidebarOverflow) {
        $content_sections[] = ['layout' => 'layout_onecol', 'regions' => ['content' => $this->sidebarOverflow]];
        $this->sidebarOverflow = [];
      }
    }
    // Section rules board (Michael, 2026-12-03, allowed): every block in a
    // region that allows it (DAVE TO REVIEW, see allowedBundles()).
    if ($bundle === 'page') {
      $content_sections = self::enforceAllowed($content_sections, [self::class, 'allowedBundles'], [self::class, 'placedBundle'], fn($m) => $this->report($m));
      // Section rules board (Michael, 2026-12-03, colors): two colored
      // sections a page at most, never two in a row in the same color.
      $limited = self::limitSectionColors(array_map(static fn($cs) => $cs['settings']['theme'] ?? NULL, $content_sections));
      foreach ($content_sections as $i => $cs) {
        if (isset($cs['settings']['theme']) && $limited[$i] === NULL) {
          unset($content_sections[$i]['settings']['theme']);
        }
      }
    }
    // Homepage board ruling 5: Quick Links bands sit full width after the
    // first content section (the welcome text).
    if ($this->bands) {
      $at = 0;
      foreach ($content_sections as $i => $cs) {
        if (empty($cs['header'])) {
          $at = $i + 1;
          break;
        }
      }
      $bands = array_map(static fn($b) => ['layout' => 'layout_onecol', 'regions' => ['content' => [$b]]], $this->bands);
      array_splice($content_sections, $at, 0, $bands);
    }
    // Homepage board ruling 7: social and newsletter Callouts close the page
    // (strong portfolio homepages close on an action band).
    if ($this->tail) {
      $content_sections[] = ['layout' => 'layout_onecol', 'regions' => ['content' => $this->tail]];
    }
    // Spike ruling: a page that ends on text gets bottom padding (text blocks
    // default to no padding and crowd the footer).
    $last_section = end($content_sections);
    $last_region = $last_section['regions']['content'] ?? end($last_section['regions']);
    $last = $last_region ? end($last_region) : NULL;
    if ($last && $last->bundle() === 'text') {
      $last->set('field_padding_options', 'no_top');
      $last->save();
    }
    // Michael (showcase, privacy): a banner-like last block sits flush to the
    // footer, in a color other than the footer's.
    if ($last && in_array($last->bundle(), self::BANNER_LIKE, TRUE)) {
      self::closeOnBanner($last, (string) \Drupal::config('ys_themes.theme_settings')->get('footer_theme'));
      $last->save();
    }
    // Rule gaps (Michael, 2026-12-03, heading-order and table-headers): one
    // line a page; the hand-off report sums them site-wide.
    if ($this->headingFixes) {
      $this->report("Headings re-leveled (heading-order): {$this->headingFixes} on this page");
    }
    if ($this->tableFixes) {
      $this->report("Table header row added (table-headers): {$this->tableFixes} on this page");
    }
    if ($this->vagueLinks) {
      $this->report("Vague link text (vague-links): {$this->vagueLinks} on this page");
    }
    if ($this->a11yFixed) {
      $this->report('Accessibility fixes (a11y-converter-fixes): ' . implode(', ', array_map(static fn($k, $n) => "$n $k", array_keys($this->a11yFixed), $this->a11yFixed)));
    }
    return $bundle === 'page' ? $this->pageSections($content_sections, $is_front, $banner) : $this->bundleSections($bundle, $content_sections, $bundle === 'profile' ? self::profileSidebarBlocks($this->profileButtons($row), $profile_side) : []);
  }

  /**
   * AI block picker pilot (yalesites-org/d7-migration#14): export, then apply.
   *
   * Every page's parts go to public://d7_source/ai_sections.jsonl, one line
   * a page, with a hash of the parts and whether the page is Yale-only
   * (cas_only.json). poc/ai_picker/picker.py reads that file, asks the AI
   * about public pages only, checks each pick against the block's fields,
   * and writes public://d7_source/ai_picks.json: for a page with a usable
   * pick, its full new parts list (the same part shapes blocksFor() builds,
   * made only from this page's own parts). The picks apply only while the
   * page's parts still hash the same; otherwise the page keeps its rules
   * and says why. No picks file (the rules-only run): parts pass through.
   */
  private function aiPickerParts(int $nid, string $title, array $parts, bool $sidebar = FALSE): array {
    static $picks = NULL, $cas = NULL, $out = NULL;
    $fs = \Drupal::service('file_system');
    if ($picks === NULL) {
      $path = $fs->realpath('public://d7_source/ai_picks.json');
      $picks = $path && is_file($path) ? (json_decode((string) file_get_contents($path), TRUE) ?: []) : [];
      $path = $fs->realpath('public://d7_source/cas_only.json');
      $cas = array_column(($path && is_file($path) ? json_decode((string) file_get_contents($path), TRUE) : []) ?: [], 'src');
      $out = $fs->realpath('public://d7_source') . '/ai_sections.jsonl';
    }
    $hash = hash('sha256', (string) json_encode($parts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
    $yale_only = in_array("node/$nid", $cas, TRUE);
    // Parts holding objects (a loaded media entity) don't survive the trip
    // through JSON: such a page is exported for counting but never replaced.
    $plain = json_decode((string) json_encode($parts, JSON_PARTIAL_OUTPUT_ON_ERROR), TRUE) === $parts;
    @file_put_contents($out, json_encode([
      'nid' => $nid,
      'title' => $title,
      'hash' => $hash,
      'cas_only' => $yale_only,
      'plain' => $plain,
      // A page with a sidebar puts its content beside it, where only some
      // blocks are allowed (TWO_COLUMN_SAFE): the picker sticks to those.
      'sidebar' => $sidebar,
      'parts' => $parts,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n", FILE_APPEND);
    $pick = $picks[(string) $nid] ?? NULL;
    if (!$pick || $yale_only || !$plain) {
      return $parts;
    }
    if (($pick['hash'] ?? '') !== $hash) {
      $this->report('AI block picks not applied: the page changed since they were made (rerun the picker)');
      return $parts;
    }
    foreach ($pick['notes'] ?? [] as $note) {
      $this->report('AI block pick: ' . $note);
    }
    return $pick['parts'];
  }

  /**
   * The list plan the runner wrote for this site (public://d7_source/list_plan.json).
   */
  public static function listPlan(): array {
    static $plan = NULL;
    if ($plan === NULL) {
      $path = \Drupal::service('file_system')->realpath('public://d7_source/list_plan.json');
      $plan = $path && is_file($path) ? (json_decode((string) file_get_contents($path), TRUE) ?: []) : [];
    }
    return $plan;
  }

  /**
   * Whether a people list plan would leave its people's bios behind.
   *
   * Regrade (2026-10-30, yalesite801 presidential visiting fellows): each
   * fellow is a "Name<br>Department" line followed by bio paragraphs. The
   * detector read the name lines as people but not the paragraphs after
   * them, so the page became cards with all the bios piled up below. The
   * detector reports text between its first and last entry it couldn't
   * place (misses, cut at 160 characters). When more than half the people
   * have no bio and at least two of those lines, and as many as half the
   * people, are paragraph-length, the bios belong to the people: the page
   * stays as it was rather than split them apart. Pages whose people did get
   * their bios (yalesite458's Hutchinson fellows) still build.
   */
  public static function peoplePlanDropsBios(array $plan): bool {
    if (($plan['kind'] ?? '') !== 'people' || empty($plan['entries'])) {
      return FALSE;
    }
    $people = count($plan['entries']);
    $no_bio = count(array_filter($plan['entries'], static fn($e) => trim(strip_tags((string) ($e['bio'] ?? ''))) === ''));
    $long = count(array_filter($plan['misses'] ?? [], static fn($m) => mb_strlen((string) $m) >= 150));
    return $no_bio > 0.5 * $people && $long >= max(2, 0.5 * $people);
  }

  /**
   * Creates the Profiles or Resources of a list page; returns its new body HTML.
   */
  private function listPage(array $plan, string $title = '', string $body = ''): string {
    $nodes = $this->entityTypeManager->getStorage('node');
    $markers = '';
    if ($plan['kind'] === 'people') {
      $terms = [];
      // Day round 14 (english's DEI committee, environment-review's advisory
      // board): with several people pages, a one-group page's directory showed
      // every current person on the site. Its people also get an affiliation
      // named after the page, and its directory shows only that.
      $page_tid = 0;
      $groups = array_unique(array_map(static fn($e) => $e['affiliation'] ?? 'Current', $plan['entries']));
      $people_pages = count(array_filter(self::listPlan(), static fn($p) => ($p['kind'] ?? '') === 'people'));
      $name = trim(html_entity_decode(strip_tags($title)));
      if ($people_pages > 1 && count($groups) === 1 && $name !== '') {
        $page_tid = $this->term('affiliation', mb_substr($name, 0, 255));
      }
      // Hub batch 2 (yibs hutchinson-fellows): a mentor listed under three
      // clusters became three profiles. One person is one profile.
      $plan['entries'] = self::mergePeople($plan['entries']);
      // Batch-2 calls board (Michael, 2026-10-29, accordion-people-view-per-
      // cluster): on an accordion people page each cluster gets its own
      // profile View. Each person carries an affiliation term per cluster
      // they are listed under (the profile View's category filter).
      $clusters = self::accordionClusters($body, $plan['entries']);
      // Michael (chat 2026-11-13, andovernewton Faculty & Staff): people the
      // D7 page listed under group headings ("Andover Newton Seminary Staff",
      // "... Faculty Members and Lecturers") get one profile View per group,
      // under its heading, filtered by an affiliation term named after it.
      if (!$clusters) {
        foreach ($plan['entries'] as $n => $e) {
          if (($g = trim((string) ($e['group'] ?? ''))) !== '') {
            $clusters[$g][] = $n;
          }
        }
        $grouped = count($clusters) >= 2 && count($clusters, COUNT_RECURSIVE) - count($clusters) === count($plan['entries']);
        $clusters = $grouped ? $clusters : [];
      }
      $cluster_tids = [];
      foreach (array_keys($clusters) as $cluster) {
        $cluster_tids[$cluster] = $this->term('affiliation', mb_substr((string) $cluster, 0, 255));
      }
      foreach ($plan['entries'] as $n => $e) {
        $aff = $e['affiliation'] ?? 'Current';
        $terms[$aff] ??= $this->term('affiliation', $aff);
        $affiliation = array_merge([['target_id' => $terms[$aff]]], $page_tid ? [['target_id' => $page_tid]] : []);
        foreach ($clusters as $cluster => $members) {
          if (in_array($n, $members, TRUE)) {
            $affiliation[] = ['target_id' => $cluster_tids[$cluster]];
          }
        }
        // Hub batch 2 (history staff: "are these profiles on this site?"):
        // someone who already has a profile (a D7 account or person node, or
        // an earlier list page) keeps it. It joins this page's directory, and
        // only its empty fields are filled.
        if ($existing = $this->existingProfile($e)) {
          $have = array_column($existing->get('field_affiliation')->getValue(), 'target_id');
          foreach ($affiliation as $a) {
            if (!in_array($a['target_id'], $have)) {
              $existing->get('field_affiliation')->appendItem($a);
            }
          }
          foreach (self::personFields($e) as $field => $value) {
            // Not the name, and not an external source: their own profile page
            // stays where the directory links.
            if (!in_array($field, ['title', 'field_first_name', 'field_last_name', 'field_external_source'], TRUE) && $value !== NULL && $value !== '' && $existing->get($field)->isEmpty()) {
              $existing->set($field, $value);
            }
          }
          $existing->save();
          $this->report('People list page: reused the existing profile of ' . $e['name']);
          continue;
        }
        $fields = self::personFields($e) + [
          'type' => 'profile',
          'field_affiliation' => $affiliation,
          'status' => 1,
          'moderation_state' => 'published',
          'uid' => 1,
        ];
        if (!empty($e['photo']) && ($media = $this->mediaForSrc($e['photo'], $e['name']))) {
          $fields['field_media'] = ['target_id' => $media->id()];
        }
        $node = $nodes->create($fields);
        $bio = !empty($e['bio']) ? [['layout' => 'layout_onecol', 'regions' => ['content' => [$this->textBlock($e['bio'])]]]] : [];
        $node->set('layout_builder__layout', $this->bundleSections('profile', $bio));
        $node->save();
      }
      if ($clusters && !empty($grouped)) {
        $out = $plan['intro_html'] ?? '';
        foreach ($clusters as $cluster => $members) {
          $photos = count(array_filter($members, static fn($n) => !empty($plan['entries'][$n]['photo'])));
          $mode = $photos >= 0.5 * count($members) ? 'card' : 'list_item';
          $out .= '<p>[[spike:profiles:' . $cluster_tids[$cluster] . ':' . $mode . '|' . htmlspecialchars((string) $cluster, ENT_NOQUOTES) . ']]</p>';
        }
        $this->report(sprintf('People list page with group headings: %d profiles, one profile View per group (%d), each filtered by its group\'s affiliation term', count($plan['entries']), count($clusters)));
        return $out . ($plan['rest_html'] ?? '');
      }
      if ($clusters) {
        $cluster_markers = [];
        foreach ($clusters as $cluster => $members) {
          $photos = count(array_filter($members, static fn($n) => !empty($plan['entries'][$n]['photo'])));
          $mode = $photos >= 0.5 * count($members) ? 'card' : 'list_item';
          $cluster_markers[$cluster] = '<p>[[spike:profiles:' . $cluster_tids[$cluster] . ':' . $mode . '|]]</p>';
        }
        $out = self::withClusterMarkers(($plan['intro_html'] ?? '') . ($plan['rest_html'] ?? ''), $cluster_markers, self::accordionEnds($body));
        if ($out !== NULL) {
          $this->report(sprintf('People list page (accordion-people-view-per-cluster ruling): %d profiles, one profile View per cluster (%d clusters), each filtered by its cluster\'s affiliation term', count($plan['entries']), count($clusters)));
          foreach ($plan['misses'] as $miss) {
            $this->report('List line not parsed, kept as text: ' . $miss);
          }
          return $out;
        }
        $this->report('Accordion people page: a cluster heading was not found, so the page has one directory instead of a View per cluster');
      }
      foreach (['Current' => 'Current', 'Alumni' => 'Alumni'] as $aff => $heading) {
        if (isset($terms[$aff])) {
          // Cards when most people in the group have a photo; otherwise a list
          // (round 6: the alumni had none, and empty cards looked broken).
          $group = array_filter($plan['entries'], static fn($e) => ($e['affiliation'] ?? 'Current') === $aff);
          $photos = count(array_filter($group, static fn($e) => !empty($e['photo'])));
          $mode = $photos >= 0.5 * count($group) ? 'card' : 'list_item';
          $markers .= '<p>[[spike:profiles:' . ($page_tid ?: $terms[$aff]) . ':' . $mode . '|' . (count($terms) > 1 ? $heading : '') . ']]</p>';
        }
      }
      $this->report(sprintf('People list page: %d profiles created (%s)', count($plan['entries']), implode(', ', array_keys($terms))));
    }
    elseif ($plan['kind'] === 'documents') {
      // Batch-2 calls board (document-list-pages): each document or link is
      // a Resource titled with its link text. A migrated file is the
      // Resource's Document media (its Download button); a web link is its
      // external source. Like citations, the page's own category filters
      // its Resource View.
      $name = trim(html_entity_decode(strip_tags($title)));
      $tid = $name !== '' ? $this->term('resource_category', mb_substr($name, 0, 255)) : 0;
      [$made, $kept] = $this->documentResources($plan['entries'], $tid);
      $this->report(sprintf('Document list page (document-list-pages ruling): %d resources created; the Resource View keeps the D7 order (older first, as they have no dates)', $made));
      foreach ($plan['misses'] as $miss) {
        $this->report('List line not parsed, kept as text: ' . $miss);
      }
      return str_replace('<p>[[spike:documents]]</p>', ($made ? self::d7OrderResourcesMarker($tid) : '') . $kept, $plan['html']);
    }
    elseif ($plan['kind'] === 'document_groups') {
      // Open-calls board (samples-student-work): each heading's documents
      // are Resources in a category named after the heading, and its own
      // Resource View takes the list's place under the heading.
      $html = $plan['html'];
      $made = 0;
      foreach ($plan['groups'] as $i => $group) {
        $tid = $this->term('resource_category', mb_substr($group['heading'], 0, 255));
        [$n, $kept] = $this->documentResources($group['entries'], $tid);
        $made += $n;
        $html = str_replace('<p>[[spike:documents:' . $i . ']]</p>', ($n ? self::d7OrderResourcesMarker($tid) : '') . $kept, $html);
      }
      $this->report(sprintf('Document page grouped under headings (samples-student-work ruling): %d resources created, one Resource View per heading (%d); each View lists them by publish date, so check their order', $made, count($plan['groups'])));
      return $html;
    }
    else {
      // Round 9 (trna.research): four year pages each showed every resource.
      // D7 showed each page's own list, so its resources share a category
      // named after the page and its Resource View shows only that category.
      $name = trim(html_entity_decode(strip_tags($title)));
      $tid = $name !== '' ? $this->term('resource_category', mb_substr($name, 0, 255)) : 0;
      $dup_citations = 0;
      foreach ($plan['entries'] as $e) {
        $link = $e['doi'] ?? $e['link'] ?? '';
        if ($link !== '' && !preg_match('#^https?://#', $link)) {
          $link = 'https://doi.org/' . preg_replace('#^doi:\s*#i', '', $link);
        }
        $fields = [
          'type' => 'resource',
          'title' => mb_substr($e['title'] !== '' ? $e['title'] : self::citationHtmlTitle($e['html']), 0, 250),
          'field_publish_date' => $e['year'] . '-01-01',
          // Round 2 (cie.research): a parse that took an abstract for the
          // venue overflowed the 255-character field and stopped the whole
          // site's migration. The full text is in the citation anyway.
          'field_journal_publication_name' => mb_strlen((string) ($e['venue'] ?? '')) <= 250 ? ($e['venue'] ?? NULL) : NULL,
          'field_citation' => ['value' => $this->a11yClean('<p>' . $e['html'] . '</p>'), 'format' => 'basic_html'],
          'status' => 1,
          'moderation_state' => 'published',
          'uid' => 1,
        ];
        if ($link !== '') {
          $fields['field_external_source'] = ['uri' => $link];
        }
        if ($tid) {
          $fields['field_category'] = [['target_id' => $tid]];
        }
        // Board 2026-10-24: the entry's authors are the resource's authors.
        $authors = ResourceAuthors::forText((string) ($e['authors'] ?? ''));
        $fields['field_authors'] = array_map(static fn($nid) => ['target_id' => $nid], $authors['affiliated']);
        $fields['field_nonaffiliated_authors'] = $authors['nonaffiliated'];
        // Post Lab duplicates (Michael, 2026-12-22, keep public copy): a
        // citation an earlier list already made (Post Lab's two publication
        // pages share 30) is one Resource in both pages' categories.
        if ($same = $this->citationAlreadyMade((string) $fields['title'])) {
          if ($tid && $same->hasField('field_category') && !in_array($tid, array_map('intval', array_column($same->get('field_category')->getValue(), 'target_id')), TRUE)) {
            $same->get('field_category')->appendItem(['target_id' => $tid]);
            $same->save();
          }
          $dup_citations++;
          continue;
        }
        // One bad entry is reported, never fatal for the site (round 2).
        try {
          $node = $nodes->create($fields);
          $node->set('layout_builder__layout', $this->bundleSections('resource', []));
          $node->save();
        }
        catch (\Throwable $t) {
          $this->report('Citation not saved as a resource (' . mb_substr($t->getMessage(), 0, 80) . '): ' . mb_substr(strip_tags($e['html']), 0, 120));
        }
      }
      $markers = '<p>[[spike:resources:' . ($tid ?: '') . '|]]</p>';
      $this->report(sprintf('Citation list page: %d resources created', count($plan['entries']) - $dup_citations));
      if ($dup_citations) {
        $this->report(sprintf('Citation list page: %d citation(s) an earlier list already made were not made twice; that Resource is in this page\'s category too (call-duplicate-publications)', $dup_citations));
      }
    }
    foreach ($plan['misses'] as $miss) {
      $this->report('List line not parsed, kept as text: ' . $miss);
    }
    // Text before the list stays first; lines that didn't parse follow the list.
    return ($plan['intro_html'] ?? '') . $markers . ($plan['rest_html'] ?? '');
  }

  /**
   * Titles compared the way the duplicates rule does: case and punctuation
   * ignored.
   */
  public static function titleKey(string $title): string {
    // Spaces count as punctuation too: "intra-cohort" and "intracohort",
    // "BIOLOGICAL-CONTROL" and "Biological control" are the same title.
    return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(html_entity_decode(strip_tags($title), ENT_QUOTES | ENT_HTML5)));
  }

  /**
   * A Resource a citation list already made with this title, or NULL.
   *
   * Only citation Resources count (not ones from D7 publication nodes,
   * which the post phase compares itself).
   */
  private function citationAlreadyMade(string $title): ?NodeInterface {
    $key = self::titleKey($title);
    if ($key === '') {
      return NULL;
    }
    $db = \Drupal::database();
    $mapped = $db->schema()->tableExists('migrate_map_spike_resources') ? array_flip(array_map('intval', $db->query('SELECT destid1 FROM {migrate_map_spike_resources} WHERE destid1 IS NOT NULL')->fetchCol())) : [];
    $ids = \Drupal::entityQuery('node')->accessCheck(FALSE)->condition('type', 'resource')->condition('title', mb_substr($title, 0, 250))->execute();
    foreach ($this->entityTypeManager->getStorage('node')->loadMultiple($ids) as $n) {
      if (!isset($mapped[(int) $n->id()]) && self::titleKey($n->label()) === $key) {
        return $n;
      }
    }
    return NULL;
  }

  /**
   * A citation's plain-text title from its HTML, for a Resource title.
   *
   * Overnight Dec 16 (odonnelllab-research-yale-edu): strip_tags() alone
   * kept the D7 entities ("O&rsquo;Donnell", "&nbsp;"), and the plain-text
   * title showed them as visible text. They are decoded, and runs of spaces
   * (non-breaking ones included) read as one space, as on the D7 page.
   */
  public static function citationHtmlTitle(string $html): string {
    return self::trimSpace(preg_replace('/[\s\x{00a0}]+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
  }

  /**
   * Resources for document list entries, in a category: [made, kept HTML].
   *
   * Batch-2 calls board (document-list-pages): each document or link is a
   * Resource titled with its link text. A migrated file is the Resource's
   * Document media (its Download button); a web link is its external
   * source. An item that can't be a Resource is kept as text.
   */
  private function documentResources(array $entries, int $tid): array {
    $made = 0;
    // An item that can't be a Resource stays as text after the View.
    $kept = '';
    foreach ($entries as $e) {
      $fields = [
        'type' => 'resource',
        'title' => mb_substr($e['title'], 0, 250),
        // No date in D7 means no date (resource-no-year-no-date).
        'field_publish_date' => NULL,
        'status' => 1,
        'moderation_state' => 'published',
        'uid' => 1,
      ];
      // The item's words when they say more than the title (a student's
      // name), as text: the link itself is the Resource's file or source.
      $words = self::trimSpace(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($e['html']), ENT_QUOTES | ENT_HTML5)));
      if ($words !== $e['title']) {
        $fields['field_citation'] = ['value' => '<p>' . htmlspecialchars($words, ENT_NOQUOTES) . '</p>', 'format' => 'basic_html'];
      }
      $href = self::documentHref($e['href'], $this->destDir());
      $dest = preg_quote($this->destDir(), '#');
      if (preg_match('#^(?:https?://[^/]+)?/sites/default/files/' . $dest . '/(.+)$#i', $href, $m)) {
        if (!($media = $this->documentMedia($m[1]))) {
          $this->report('Document list item not saved as a resource (file not found in the D7 files): ' . $e['title']);
          $kept .= '<p>' . $e['html'] . '</p>';
          continue;
        }
        $fields['field_media'] = ['target_id' => $media->id()];
      }
      elseif (preg_match('#^https?://#i', $href)) {
        $fields['field_external_source'] = ['uri' => $href];
      }
      else {
        $this->report('Document list item not saved as a resource (link is not a migrated file or a web address): ' . $e['title']);
        $kept .= '<p>' . $e['html'] . '</p>';
        continue;
      }
      if ($tid) {
        $fields['field_category'] = [['target_id' => $tid]];
      }
      try {
        $node = $this->entityTypeManager->getStorage('node')->create($fields);
        $node->set('layout_builder__layout', $this->bundleSections('resource', []));
        $node->save();
        $made++;
        // Open-calls board (samples-student-work): a line with two files is
        // one Resource, but a Resource holds one document. The first is
        // attached; the rest are migrated and reported, not guessed at.
        foreach ($e['more'] ?? [] as $extra) {
          if (preg_match('#^(?:https?://[^/]+)?/sites/default/files/' . $dest . '/(.+)$#i', self::documentHref($extra['href'], $this->destDir()), $xm)) {
            $this->documentMedia($xm[1]);
          }
          $this->report(sprintf('Resource "%s" has a second file, "%s" (%s): a Resource holds one document, so only the first is attached. Add the second as its own Resource or link it in this one\'s text.', $fields['title'], $extra['title'], basename(rawurldecode((string) parse_url($extra['href'], PHP_URL_PATH)))));
        }
      }
      catch (\Throwable $t) {
        $this->report('Document list item not saved as a resource (' . mb_substr($t->getMessage(), 0, 80) . '): ' . $e['title']);
        $kept .= '<p>' . $e['html'] . '</p>';
      }
    }
    return [$made, $kept];
  }

  /**
   * Whether a list line's title is quoted outside its link.
   *
   * Parity scan (2026-11-03, EPE /lectures): "<a>Ben Wizner</a> - “Above
   * the Law, or Beneath It”" links a lecture poster on the speaker's name;
   * the line is a talk, titled by the quoted words outside the link. As a
   * document list, each Resource was named for the speaker, the talk title
   * was hidden and lines with a second link were split off below. Such a
   * line isn't a titled document, so the list stays as D7 showed it. Only
   * a line that starts with its link counts: Hebrew's 'Shira Winter, The
   * story "Pocket knife" ... <a>Haolar Report</a>' is a titled document.
   */
  public static function titledOutsideLink(string $text, string $link_text): bool {
    $at = $link_text !== '' ? mb_strpos($text, $link_text) : FALSE;
    if ($at === FALSE || self::trimSpace(mb_substr($text, 0, $at)) !== '') {
      return FALSE;
    }
    $outside = mb_substr($text, $at + mb_strlen($link_text));
    return (bool) preg_match('/["\x{201C}\x{201D}][^"\x{201C}\x{201D}]*\p{L}\s+\p{L}[^"\x{201C}\x{201D}]*["\x{201C}\x{201D}]/u', $outside);
  }

  /**
   * The list plan of a page that is mainly a list of titled documents, or NULL.
   *
   * Batch-2 calls board (Michael, 2026-10-29, confirmed medium): a page that
   * lists titled documents or links becomes Resources plus a Resource View,
   * like citation-list-pages. Conservative: one list (a <ul>/<ol>, or a run
   * of sibling paragraphs) of 4+ items, each one link with its title, where
   * document links (pdf, doc, xls, ppt) are 70%+ of the page's links. Two
   * such lists (a page grouped by headings) is left alone.
   *
   * @return array|null
   *   kind 'documents'; entries (title, href, html of the whole item);
   *   misses (items kept as text); html (the page with the list replaced by
   *   <p>[[spike:documents]]</p>, misses after it).
   */
  public static function documentListPlan(string $html): ?array {
    if (!preg_match('/\.(?:pdf|docx?|xlsx?|pptx?)\b/i', $html)) {
      return NULL;
    }
    $doc = new \DOMDocument();
    libxml_use_internal_errors(TRUE);
    $doc->loadHTML('<?xml encoding="utf-8"?><div id="spike-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $root = $doc->getElementById('spike-root');
    $clean = static fn(string $t): string => self::trimSpace(preg_replace('/\s+/u', ' ', html_entity_decode($t, ENT_QUOTES | ENT_HTML5)));
    $is_doc = static fn(string $href): bool => (bool) preg_match('/\.(?:pdf|docx?|xlsx?|pptx?)$/i', rawurldecode((string) parse_url(trim($href), PHP_URL_PATH)));
    $links = 0;
    foreach ($root->getElementsByTagName('a') as $a) {
      $href = trim((string) $a->getAttribute('href'));
      // Email and phone links (a contact line) aren't list candidates.
      $links += $href !== '' && !str_starts_with($href, '#') && !preg_match('#^(mailto|tel):#i', $href) ? 1 : 0;
    }
    // One item: a single document or web link with its title, a short lead-in
    // or follow-on at most, and nothing else (no image, video or embed).
    $item = static function (\DOMElement $el) use ($clean, $is_doc): ?array {
      $a = $el->getElementsByTagName('a');
      if ($a->length !== 1 || preg_match('/<(img|iframe|video|object|embed|table)\b/i', $el->ownerDocument->saveHTML($el))) {
        return NULL;
      }
      $href = trim((string) $a->item(0)->getAttribute('href'));
      $title = $clean($a->item(0)->textContent);
      if ($title === '' || !($is_doc($href) || preg_match('#^https?://#i', $href)) || mb_strlen($clean($el->textContent)) - mb_strlen($title) > 120
        || self::titledOutsideLink($clean($el->textContent), $title)) {
        return NULL;
      }
      return ['title' => $title, 'href' => html_entity_decode($href), 'doc' => $is_doc($href)];
    };
    // Candidate lists: each <ul>/<ol>, and each run of sibling paragraphs
    // (empty paragraphs between them don't break the run).
    $runs = [];
    $walk = static function (\DOMElement $el) use (&$walk, &$runs, $clean): void {
      $run = [];
      foreach (iterator_to_array($el->childNodes) as $c) {
        if ($c->nodeType === XML_TEXT_NODE && $clean($c->textContent) === '') {
          continue;
        }
        if ($c instanceof \DOMElement && $c->nodeName === 'p') {
          if ($clean($c->textContent) !== '' || $c->getElementsByTagName('a')->length) {
            $run[] = $c;
          }
          continue;
        }
        if ($run) {
          $runs[] = $run;
          $run = [];
        }
        if ($c instanceof \DOMElement && in_array($c->nodeName, ['ul', 'ol'], TRUE)) {
          $runs[] = array_values(array_filter(iterator_to_array($c->childNodes), static fn($li) => $li instanceof \DOMElement && $li->nodeName === 'li'));
        }
        elseif ($c instanceof \DOMElement && in_array($c->nodeName, ['div', 'section', 'article'], TRUE)) {
          $walk($c);
        }
      }
      if ($run) {
        $runs[] = $run;
      }
    };
    $walk($root);
    $found = [];
    foreach ($runs as $run) {
      $items = array_map($item, $run);
      $hits = array_filter($items);
      // Every document link in the list, two-link lines too.
      $docs = 0;
      foreach ($run as $el) {
        foreach ($el->getElementsByTagName('a') as $a) {
          $docs += $is_doc((string) $a->getAttribute('href')) ? 1 : 0;
        }
      }
      if (count($hits) >= 4 && count($hits) >= 0.8 * count($run) && $links && $docs >= 0.7 * $links) {
        $found[] = [$run, $items];
      }
    }
    if (count($found) !== 1) {
      return NULL;
    }
    [$run, $items] = $found[0];
    // Regrade (2026-10-30, yalesite389): a paragraph run's lead-in ("Below
    // are the full issues...") isn't part of the list. It stays where it is,
    // above the View, instead of moving below it with the lines that didn't
    // parse.
    if ($run[0]->nodeName !== 'li') {
      while ($run && !$items[0]) {
        array_shift($run);
        array_shift($items);
      }
    }
    $plan = ['kind' => 'documents', 'entries' => [], 'misses' => []];
    $kept = '';
    foreach ($run as $i => $el) {
      if ($items[$i]) {
        $plan['entries'][] = ['title' => $items[$i]['title'], 'href' => $items[$i]['href'], 'html' => trim(self::innerHtml($el))];
      }
      else {
        $plan['misses'][] = $clean($el->textContent);
        $kept .= $el->nodeName === 'li' ? '<p>' . self::innerHtml($el) . '</p>' : $doc->saveHTML($el);
      }
    }
    // The list (the <ul>/<ol>, or the first paragraph) becomes the marker.
    $first = $run[0]->nodeName === 'li' ? $run[0]->parentNode : $run[0];
    $marker = $doc->createElement('p', '[[spike:documents]]');
    $first->parentNode->insertBefore($marker, $first);
    foreach ($run[0]->nodeName === 'li' ? [$first] : $run as $el) {
      $el->parentNode->removeChild($el);
    }
    $out = '';
    foreach ($root->childNodes as $c) {
      $out .= $doc->saveHTML($c);
    }
    $plan['html'] = str_replace('<p>[[spike:documents]]</p>', '<p>[[spike:documents]]</p>' . $kept, trim($out));
    return $plan;
  }

  /**
   * The list plan of a document page grouped under headings, or NULL.
   *
   * Open-calls board (Michael, 2026-10-29, samples-student-work): extends
   * documentListPlan(). A page whose documents sit under headings (h2-h4,
   * or a paragraph that is all bold) gets one Resource category and View per
   * heading, in place of that heading's items; intro text, videos and other
   * lines stay where they are. A line with two or more files ("Poem: typed,
   * handwritten") is one item: named by its lead-in when that ends in a
   * colon, else by its first link. Conservative: document links are 70%+ of
   * the page's links, and 2+ headings have 2+ items each.
   *
   * @return array|null
   *   kind 'document_groups'; groups (heading, entries of title, href, more
   *   (the other files: title, href), html); html (each group's items
   *   replaced by <p>[[spike:documents:N]]</p>).
   */
  public static function documentGroupsPlan(string $html): ?array {
    if (!preg_match('/\.(?:pdf|docx?|xlsx?|pptx?)\b/i', $html)) {
      return NULL;
    }
    $doc = new \DOMDocument();
    libxml_use_internal_errors(TRUE);
    $doc->loadHTML('<?xml encoding="utf-8"?><div id="spike-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $root = $doc->getElementById('spike-root');
    $clean = static fn(string $t): string => self::trimSpace(preg_replace('/\s+/u', ' ', html_entity_decode($t, ENT_QUOTES | ENT_HTML5)));
    $is_doc = static fn(string $href): bool => (bool) preg_match('/\.(?:pdf|docx?|xlsx?|pptx?)$/i', rawurldecode((string) parse_url(trim($href), PHP_URL_PATH)));
    $links = 0;
    $docs = 0;
    foreach ($root->getElementsByTagName('a') as $a) {
      $href = trim((string) $a->getAttribute('href'));
      if ($href !== '' && !str_starts_with($href, '#') && !preg_match('#^(mailto|tel):#i', $href)) {
        $links++;
        $docs += $is_doc($href) ? 1 : 0;
      }
    }
    if (!$links || $docs < 0.7 * $links) {
      return NULL;
    }
    // One item: one or more links (one web link, or documents), a short
    // lead-in or follow-on at most, and nothing else.
    $item = static function (\DOMElement $el) use ($clean, $is_doc): ?array {
      $as = iterator_to_array($el->getElementsByTagName('a'));
      if (!$as || preg_match('/<(img|iframe|video|object|embed|table)\b/i', $el->ownerDocument->saveHTML($el))) {
        return NULL;
      }
      $files = [];
      $link_words = 0;
      foreach ($as as $a) {
        $href = trim((string) $a->getAttribute('href'));
        $title = $clean($a->textContent);
        if ($title === '' || !($is_doc($href) || (count($as) === 1 && preg_match('#^https?://#i', $href)))) {
          return NULL;
        }
        $files[] = ['title' => $title, 'href' => html_entity_decode($href)];
        $link_words += mb_strlen($title);
      }
      $text = $el->textContent;
      if (mb_strlen($clean($text)) - $link_words > 120 || self::titledOutsideLink($clean($text), $files[0]['title'])) {
        return NULL;
      }
      // Regrade (2026-10-30, yalesite39 Scholars' Day): two links with words
      // between them ("Presenter: <bio>, Title: <slides>") are two labeled
      // things, not one document in two versions, and naming the Resource by
      // its lead-in lost the presenter. Only separators may sit between the
      // files of one item ("typed, handwritten", "analysis and PowerPoint").
      if (count($as) > 1) {
        $between = $text;
        $between = mb_substr($between, (int) mb_strpos($between, $as[0]->textContent) + mb_strlen($as[0]->textContent));
        foreach (array_slice($as, 1) as $a) {
          $at = mb_strpos($between, $a->textContent);
          if ($at === FALSE || !preg_match('/^[\s,;\/|&]*(?:and|or)?[\s,;\/|&]*$/iu', $clean(mb_substr($between, 0, $at)))) {
            return NULL;
          }
          $between = mb_substr($between, $at + mb_strlen($a->textContent));
        }
      }
      $title = $files[0]['title'];
      $lead = $clean(mb_substr($text, 0, (int) mb_strpos($text, $as[0]->textContent)));
      if (count($files) > 1 && preg_match('/^(.+?)\s*:$/u', $lead, $m)) {
        $title = $m[1];
      }
      return ['title' => $title, 'href' => $files[0]['href'], 'more' => array_slice($files, 1)];
    };
    $heading_of = static function (\DOMElement $el) use ($clean): ?string {
      if (in_array($el->nodeName, ['h2', 'h3', 'h4'], TRUE)) {
        $text = $clean($el->textContent);
        return $text !== '' ? $text : NULL;
      }
      if ($el->nodeName !== 'p' || $el->getElementsByTagName('a')->length || ($text = $clean($el->textContent)) === '' || mb_strlen($text) > 80) {
        return NULL;
      }
      $bold = '';
      foreach ($el->childNodes as $c) {
        if (in_array($c->nodeName, ['strong', 'b'], TRUE)) {
          $bold .= $c->textContent;
        }
        elseif ($c->nodeName !== 'br' && $clean($c->textContent) !== '') {
          return NULL;
        }
      }
      return $clean($bold) === $text ? rtrim($text, ': ') : NULL;
    };
    $groups = [];
    // What else sits under each heading, in order ('item'; 'media' for an
    // image, video or embed; 'link' for another line with a link, like
    // Hebrew's JPG projects; 'other' for a line of text with no link), for
    // the check below.
    $other = static function (\DOMElement $el) use ($clean): ?string {
      if (preg_match('/^(img|iframe|video|object|embed)$/', $el->nodeName) || preg_match('/<(img|iframe|video|object|embed)\b/i', $el->ownerDocument->saveHTML($el))) {
        return 'media';
      }
      if ($clean($el->textContent) === '') {
        return NULL;
      }
      return $el->getElementsByTagName('a')->length ? 'link' : 'other';
    };
    $walk = static function (\DOMElement $el) use (&$walk, &$groups, $item, $heading_of, $other): void {
      foreach (iterator_to_array($el->childNodes) as $c) {
        if (!$c instanceof \DOMElement) {
          continue;
        }
        $last = array_key_last($groups);
        if (($heading = $heading_of($c)) !== NULL) {
          $groups[] = ['heading' => $heading, 'items' => [], 'seq' => []];
        }
        elseif ($groups && $c->nodeName === 'p' && ($it = $item($c))) {
          $groups[$last]['items'][] = [$c, $it];
          $groups[$last]['seq'][] = 'item';
        }
        elseif ($groups && in_array($c->nodeName, ['ul', 'ol'], TRUE)) {
          foreach (iterator_to_array($c->childNodes) as $li) {
            if ($li instanceof \DOMElement && $li->nodeName === 'li' && ($it = $item($li))) {
              $groups[$last]['items'][] = [$li, $it];
              $groups[$last]['seq'][] = 'item';
            }
            elseif ($li instanceof \DOMElement && ($kind = $other($li))) {
              $groups[$last]['seq'][] = $kind;
            }
          }
        }
        elseif (in_array($c->nodeName, ['div', 'section', 'article'], TRUE)) {
          $walk($c);
        }
        elseif ($groups && ($kind = $other($c))) {
          $groups[$last]['seq'][] = $kind;
        }
      }
    };
    $walk($root);
    // Regrade (2026-10-30, yalesite39 Scholars' Day): each poster there is an
    // image, a "Title:" line with the PDF, then authors and contact lines.
    // Only the title lines looked like items, so the View kept bare titles
    // and lost the rest. When a heading's documents are interleaved with
    // images or embeds, or with more lines of plain text (no link) than there
    // are gaps between the documents, the documents aren't the list: they
    // carry things a Resource can't keep, so the whole page stays as it was.
    // Other link lines between them (Hebrew's JPG projects) don't count.
    foreach ($groups as $g) {
      $at = array_keys($g['seq'], 'item', TRUE);
      if (!$at) {
        continue;
      }
      $inside = array_count_values(array_slice($g['seq'], $at[0], end($at) - $at[0] + 1)) + ['other' => 0, 'media' => 0];
      if ($inside['media'] || $inside['other'] > count($at) - 1) {
        return NULL;
      }
    }
    $groups = array_values(array_filter($groups, static fn($g) => $g['items']));
    if (count(array_filter($groups, static fn($g) => count($g['items']) >= 2)) < 2) {
      return NULL;
    }
    $plan = ['kind' => 'document_groups', 'groups' => []];
    foreach ($groups as $i => $group) {
      [$first] = $group['items'][0];
      $at = $first->nodeName === 'li' ? $first->parentNode : $first;
      $at->parentNode->insertBefore($doc->createElement('p', '[[spike:documents:' . $i . ']]'), $at);
      $entries = [];
      foreach ($group['items'] as [$el, $it]) {
        $entries[] = $it + ['html' => trim(self::innerHtml($el))];
        $list = $el->nodeName === 'li' ? $el->parentNode : NULL;
        $el->parentNode->removeChild($el);
        if ($list && !$list->getElementsByTagName('li')->length) {
          $list->parentNode->removeChild($list);
        }
      }
      $plan['groups'][] = ['heading' => $group['heading'], 'entries' => $entries];
    }
    $plan['html'] = '';
    foreach ($root->childNodes as $c) {
      $plan['html'] .= $doc->saveHTML($c);
    }
    $plan['html'] = trim($plan['html']);
    return $plan;
  }

  /**
   * Trims whitespace and non-breaking spaces without splitting characters.
   *
   * Scale run (2026-10-30): trim($s, " \u{00a0}") is byte-based, so it took
   * the 0xC2 and 0xA0 bytes off the ends of characters like ®, § and † and
   * left invalid UTF-8 behind. Every /u regex then fails on it (preg_split
   * returned FALSE and count() threw on seven sites). This trims whole
   * characters only.
   *
   * @param string|null $s
   *   The text (NULL, e.g. from a failed preg_replace, counts as empty).
   * @param string $extra
   *   Extra characters to trim, e.g. ',;'.
   * @param string $side
   *   'both', 'left' or 'right'.
   */
  public static function trimSpace(?string $s, string $extra = '', string $side = 'both'): string {
    $s = (string) $s;
    $set = '\s\x{00a0}\x00' . preg_quote($extra, '/');
    $pattern = match ($side) {
      'left' => "/^[$set]+/u",
      'right' => "/[$set]+\$/Du",
      default => "/^[$set]+|[$set]+\$/Du",
    };
    $out = preg_replace($pattern, '', $s);
    if ($out !== NULL) {
      return $out;
    }
    // Already invalid UTF-8: trim ASCII only, which never splits a character.
    $ascii = " \t\n\r\0\x0B" . $extra;
    return match ($side) {
      'left' => ltrim($s, $ascii),
      'right' => rtrim($s, $ascii),
      default => trim($s, $ascii),
    };
  }

  /**
   * An element's inner HTML.
   */
  private static function innerHtml(\DOMElement $el): string {
    $html = '';
    foreach ($el->childNodes as $c) {
      $html .= $el->ownerDocument->saveHTML($c);
    }
    return $html;
  }

  /**
   * A taxonomy term id by name, created when missing.
   */
  private function term(string $vid, string $name): int {
    $storage = $this->entityTypeManager->getStorage('taxonomy_term');
    $found = $storage->loadByProperties(['vid' => $vid, 'name' => $name]);
    $term = reset($found) ?: $storage->create(['vid' => $vid, 'name' => $name]);
    if ($term->isNew()) {
      $term->save();
    }
    return (int) $term->id();
  }

  /**
   * Creates the Events of a homepage event plan; returns the new homepage HTML.
   *
   * Homepage board (homepage-events-list): the homepage shows an events
   * list only when D7 showed upcoming events. Past-only items stay as text.
   */
  private function homepageEvents(array $plan): string {
    if (max(array_column($plan['entries'], 'start')) < \Drupal::time()->getRequestTime()) {
      $this->report(sprintf('Homepage items that read as events (%d) are all past: kept as text, no events list (homepage-events-list ruling)', count($plan['entries'])));
      return $plan['original'];
    }
    $nodes = $this->entityTypeManager->getStorage('node');
    $made = 0;
    $kept = '';
    foreach ($plan['entries'] as $e) {
      $fields = [
        'type' => 'event',
        'title' => mb_substr($e['title'], 0, 255),
        'field_event_date' => [
          'value' => $e['start'],
          'end_value' => $e['end'],
          'duration' => intdiv($e['end'] - $e['start'], 60),
          'timezone' => 'America/New_York',
        ],
        'status' => 1,
        'moderation_state' => 'published',
        'uid' => 1,
      ];
      if ($e['href'] !== '') {
        $fields['field_event_cta'] = ['uri' => self::linkUri($e['href']), 'title' => 'More information'];
      }
      if ($e['description'] !== '') {
        $fields['field_teaser_text'] = ['value' => '<p>' . htmlspecialchars($e['description'], ENT_NOQUOTES) . '</p>', 'format' => 'basic_html'];
      }
      try {
        $node = $nodes->create($fields);
        $text = $e['description'] !== '' ? [['layout' => 'layout_onecol', 'regions' => ['content' => [$this->textBlock('<p>' . htmlspecialchars($e['description'], ENT_NOQUOTES) . '</p>')]]]] : [];
        $node->set('layout_builder__layout', $this->bundleSections('event', $text));
        $node->save();
        $made++;
      }
      catch (\Throwable $t) {
        $this->report('Homepage item not saved as an event (' . mb_substr($t->getMessage(), 0, 80) . '): ' . $e['title']);
        $kept .= $e['html'];
      }
    }
    $this->report(sprintf('Homepage items that read as events (homepage-items-as-events ruling): %d events created, shown in an upcoming Event View in their place; their format and place were not in D7, so check them', $made));
    return str_replace('<p>[[spike:events]]</p>', ($made ? '<p>[[spike:event_list:@future||3||]]</p>' : '') . $kept, $plan['html']);
  }

  /**
   * The homepage items that read as events, or NULL.
   *
   * Batch-2 calls board (Michael, 2026-10-29, Yale College Science): dated
   * homepage lines become Events. Conservative: a run of 3+ lines in a row,
   * each a bold or linked title first, then exactly one date ("Friday,
   * October 2, 2026") and a time span ("4:00-5:00pm"). Deadlines ("due",
   * "deadline") and repeating dates ("every", "each", "beginning") are not
   * events and stay as text. Two such runs is left alone.
   *
   * @param string $html
   *   The homepage HTML.
   * @param string $zone
   *   The timezone the dates are in.
   *
   * @return array|null
   *   entries (title, start, end as timestamps, href, description, html);
   *   html (the page with the run replaced by <p>[[spike:events]]</p>);
   *   original (the page as it was).
   */
  public static function homepageEventPlan(string $html, string $zone = 'America/New_York'): ?array {
    $months = 'January|February|March|April|May|June|July|August|September|October|November|December';
    if (!preg_match('/\b(?:' . $months . ')\s+\d{1,2},?\s+\d{4}\b/', $html)) {
      return NULL;
    }
    $doc = new \DOMDocument();
    libxml_use_internal_errors(TRUE);
    $doc->loadHTML('<?xml encoding="utf-8"?><div id="spike-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $root = $doc->getElementById('spike-root');
    $clean = static fn(string $t): string => trim(preg_replace('/[\s\x{00a0}]+/u', ' ', $t));
    $date_re = '/(?:(?:Mon|Tues|Wednes|Thurs|Fri|Satur|Sun)day,?\s+)?(' . $months . ')\s+(\d{1,2}),?\s+(\d{4})/';
    $time_re = '/(\d{1,2})(?::(\d{2}))?\s*([ap])?\.?m?\.?\s*[-\x{2013}\x{2014}]\s*(\d{1,2})(?::(\d{2}))?\s*([ap])\.?m\.?/iu';
    $item = static function (\DOMElement $p) use ($clean, $date_re, $time_re, $zone): ?array {
      $lead = $p->firstChild;
      while ($lead && $clean($lead->textContent) === '') {
        $lead = $lead->nextSibling;
      }
      if (!$lead instanceof \DOMElement || !in_array($lead->nodeName, ['strong', 'b', 'a'], TRUE)) {
        return NULL;
      }
      $text = $clean($p->textContent);
      $title = trim($clean($lead->textContent), " ,:;\u{2013}-");
      if (mb_strlen($title) < 3 || mb_strlen($title) > 200 || preg_match('/\b(deadline|due|every|each|beginning|starting)\b/i', $text)
        || preg_match_all($date_re, $text, $dates, PREG_SET_ORDER) !== 1 || preg_match('/\d{4}/', $title)) {
        return NULL;
      }
      $after = substr($text, strpos($text, $dates[0][0]) + strlen($dates[0][0]));
      if (!preg_match($time_re, $after, $t)) {
        return NULL;
      }
      $end_ap = strtolower($t[6]);
      $start_ap = strtolower($t[3] ?? '') ?: ((int) $t[1] % 12 > (int) $t[4] % 12 && $end_ap === 'p' ? 'a' : $end_ap);
      $hour = static fn(string $h, string $ap): int => (int) $h % 12 + ($ap === 'p' ? 12 : 0);
      $day = sprintf('%04d-%02d-%02d', $dates[0][3], date('n', strtotime($dates[0][1] . ' 1 2000')), $dates[0][2]);
      $tz = new \DateTimeZone($zone);
      $start = (new \DateTime(sprintf('%s %02d:%02d', $day, $hour($t[1], $start_ap), (int) ($t[2] ?: 0)), $tz))->getTimestamp();
      $end = (new \DateTime(sprintf('%s %02d:%02d', $day, $hour($t[4], $end_ap), (int) ($t[5] ?: 0)), $tz))->getTimestamp();
      if ($end <= $start) {
        return NULL;
      }
      // What the line says besides its title, date and time.
      $rest = str_replace([$clean($lead->textContent), $dates[0][0], $t[0]], '', $text);
      $rest = trim(preg_replace('/^[\s,.:;\x{2013}-]+|[\s,.:;\x{2013}-]+$/u', '', $rest));
      $href = '';
      foreach ($p->getElementsByTagName('a') as $a) {
        $href = trim((string) $a->getAttribute('href'));
        break;
      }
      return [
        'title' => $title,
        'start' => $start,
        'end' => $end,
        'href' => html_entity_decode($href),
        'description' => str_word_count($rest) >= 3 ? $rest : '',
        'html' => $p->ownerDocument->saveHTML($p),
      ];
    };
    $runs = [];
    $run = [];
    $walk = static function (\DOMElement $el) use (&$walk, &$runs, &$run, $item, $clean): void {
      foreach (iterator_to_array($el->childNodes) as $c) {
        if (!$c instanceof \DOMElement) {
          if ($clean($c->textContent) !== '' && $run) {
            $runs[] = $run;
            $run = [];
          }
          continue;
        }
        if ($c->nodeName === 'p' && $clean($c->textContent) === '') {
          continue;
        }
        if ($c->nodeName === 'p' && ($e = $item($c))) {
          $run[] = [$c, $e];
          continue;
        }
        if ($run) {
          $runs[] = $run;
          $run = [];
        }
        if (in_array($c->nodeName, ['div', 'section'], TRUE)) {
          $walk($c);
        }
      }
      if ($run) {
        $runs[] = $run;
        $run = [];
      }
    };
    $walk($root);
    $runs = array_values(array_filter($runs, static fn($r) => count($r) >= 3));
    if (count($runs) !== 1) {
      return NULL;
    }
    $marker = $doc->createElement('p', '[[spike:events]]');
    $runs[0][0][0]->parentNode->insertBefore($marker, $runs[0][0][0]);
    foreach ($runs[0] as [$p]) {
      $p->parentNode->removeChild($p);
    }
    $out = '';
    foreach ($root->childNodes as $c) {
      $out .= $doc->saveHTML($c);
    }
    return ['entries' => array_column($runs[0], 1), 'html' => trim($out), 'original' => $html];
  }

  /**
   * The one person a letter page is from: their name, and the page without it.
   *
   * Batch-2 calls board (Michael, 2026-10-29, History /welcome-dus): a
   * letter that opens with the writer's name (a heading or a bold line) and
   * photo. Conservative: exactly one name line next to a photo-only line in
   * the page, and a letter's worth of text (60+ words) besides. Whether the
   * person has a profile is checked by the caller.
   *
   * @return array|null
   *   name; email (a mailto on the name line, or NULL); html (the page with
   *   the name and photo replaced by <p>[[spike:person]]</p>). NULL when the
   *   page doesn't fit.
   */
  public static function letterPerson(string $html): ?array {
    if (stripos($html, '<img') === FALSE) {
      return NULL;
    }
    $doc = new \DOMDocument();
    libxml_use_internal_errors(TRUE);
    $doc->loadHTML('<?xml encoding="utf-8"?><div id="spike-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $root = $doc->getElementById('spike-root');
    $clean = static fn(string $t): string => trim(preg_replace('/[\s\x{00a0}]+/u', ' ', $t));
    // Top-level lines that say something (empty spacers don't count).
    $lines = [];
    foreach ($root->childNodes as $c) {
      if ($c instanceof \DOMElement && ($clean($c->textContent) !== '' || $c->getElementsByTagName('img')->length || $c->nodeName === 'img')) {
        $lines[] = $c;
      }
    }
    $is_photo = static function (\DOMElement $el) use ($clean): bool {
      return $el->nodeName === 'img' || ($clean($el->textContent) === '' && $el->getElementsByTagName('img')->length === 1 && in_array($el->nodeName, ['p', 'div', 'a'], TRUE));
    };
    $is_name = static function (\DOMElement $el) use ($clean): bool {
      $text = $clean($el->textContent);
      if ($el->getElementsByTagName('img')->length || str_contains($text, ',') || count(explode(' ', $text)) > 5 || !self::isNameLine($text)) {
        return FALSE;
      }
      if (preg_match('/^h[1-4]$/', $el->nodeName)) {
        return TRUE;
      }
      $bold = '';
      foreach ($el->getElementsByTagName('*') as $b) {
        $bold .= in_array($b->nodeName, ['strong', 'b'], TRUE) ? $b->textContent : '';
      }
      return in_array($el->nodeName, ['p', 'div'], TRUE) && $clean($bold) === $text;
    };
    $pairs = [];
    foreach ($lines as $i => $el) {
      if (!$is_name($el)) {
        continue;
      }
      foreach ([$i - 1, $i + 1] as $j) {
        if (isset($lines[$j]) && $is_photo($lines[$j])) {
          $pairs[] = [$el, $lines[$j]];
        }
      }
    }
    if (count($pairs) !== 1) {
      return NULL;
    }
    [$name_el, $photo_el] = $pairs[0];
    $name = $clean($name_el->textContent);
    $words = str_word_count($clean($root->textContent)) - str_word_count($name);
    if ($words < 60) {
      return NULL;
    }
    $email = NULL;
    foreach ($name_el->getElementsByTagName('a') as $a) {
      if (preg_match('/^mailto:([^?]+)/i', trim($a->getAttribute('href')), $m)) {
        $email = rawurldecode($m[1]);
      }
    }
    $marker = $doc->createElement('p', '[[spike:person]]');
    $first = self::precedes($name_el, $photo_el) ? $name_el : $photo_el;
    $root->insertBefore($marker, $first);
    $root->removeChild($name_el);
    $root->removeChild($photo_el);
    $out = '';
    foreach ($root->childNodes as $c) {
      $out .= $doc->saveHTML($c);
    }
    return ['name' => $name, 'email' => $email, 'html' => trim($out)];
  }

  /**
   * Whether sibling $a comes before sibling $b.
   */
  private static function precedes(\DOMNode $a, \DOMNode $b): bool {
    for ($n = $a->nextSibling; $n; $n = $n->nextSibling) {
      if ($n === $b) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * The people of each accordion cluster on a people list page.
   *
   * Batch-2 calls board (Michael, 2026-10-29, YIBS /hutchinson-fellows): an
   * accordion (<dt> title, <dd> panel) per research cluster, each listing
   * its mentors. A person is in a cluster when their name is in its panel;
   * one person can be in several. Conservative: two or more clusters with
   * people, and every entry in at least one; otherwise none.
   *
   * @param string $html
   *   The D7 page body.
   * @param array $entries
   *   The people list entries (merged, one per person).
   *
   * @return array
   *   Cluster title => entry indexes, in page order. Empty when it doesn't fit.
   */
  public static function accordionClusters(string $html, array $entries): array {
    if (!$entries || stripos($html, '<dt') === FALSE) {
      return [];
    }
    $norm = static fn(string $t): string => mb_strtolower(trim(preg_replace('/[\s\x{00a0}]+/u', ' ', html_entity_decode($t, ENT_QUOTES | ENT_HTML5))));
    $doc = new \DOMDocument();
    libxml_use_internal_errors(TRUE);
    $doc->loadHTML('<?xml encoding="utf-8"?><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $clusters = [];
    $in = [];
    foreach ($doc->getElementsByTagName('dt') as $dt) {
      $title = trim(preg_replace('/[\s\x{00a0}]+/u', ' ', $dt->textContent));
      $dd = $dt->nextSibling;
      while ($dd && !($dd instanceof \DOMElement)) {
        $dd = $dd->nextSibling;
      }
      if ($title === '' || !$dd || strtolower($dd->nodeName) !== 'dd') {
        continue;
      }
      $panel = ' ' . $norm(self::blockText($dd)) . ' ';
      $members = [];
      foreach ($entries as $n => $e) {
        $name = $norm((string) ($e['name'] ?? ''));
        if ($name !== '' && preg_match('/(?<![\p{L}])' . preg_quote($name, '/') . '(?![\p{L}])/u', $panel)) {
          $members[] = $n;
          $in[$n] = TRUE;
        }
      }
      if ($members) {
        $clusters[$title] = $members;
      }
    }
    return count($clusters) >= 2 && count($in) === count($entries) ? $clusters : [];
  }

  /**
   * The text of the first heading after each accordion (<dl>), if any.
   *
   * The list plan turns accordion titles into headings, so the end of the
   * last panel is only known from the D7 page: the heading after the <dl>
   * ("Meet our current Hutchinson Postdoctoral Associates").
   *
   * @return string[]
   *   Heading texts.
   */
  public static function accordionEnds(string $html): array {
    if (stripos($html, '<dl') === FALSE) {
      return [];
    }
    $doc = new \DOMDocument();
    libxml_use_internal_errors(TRUE);
    $doc->loadHTML('<?xml encoding="utf-8"?><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $ends = [];
    foreach ($doc->getElementsByTagName('dl') as $dl) {
      for ($n = $dl->nextSibling; $n; $n = $n->nextSibling) {
        if (!$n instanceof \DOMElement) {
          continue;
        }
        if (preg_match('/^h[1-6]$/i', $n->nodeName)) {
          $ends[] = $n->textContent;
          break;
        }
        if (in_array(strtolower($n->nodeName), ['dl', 'table', 'ul', 'ol'], TRUE)) {
          break;
        }
      }
    }
    return $ends;
  }

  /**
   * An element's text with a space between block elements.
   *
   * TextContent runs "<p>Faculty</p><p>Vanessa Ezenwa</p>" together into
   * "FacultyVanessa Ezenwa"; inline tags ("Mu<span>ñ</span>oz") stay joined.
   */
  private static function blockText(\DOMNode $node): string {
    if ($node instanceof \DOMText) {
      return $node->data;
    }
    $text = '';
    foreach ($node->childNodes as $c) {
      $text .= self::blockText($c);
    }
    $inline = !$node instanceof \DOMElement || in_array(strtolower($node->nodeName), ['a', 'span', 'strong', 'b', 'em', 'i', 'u', 'sup', 'sub', 'font', 'small'], TRUE);
    return $inline ? $text : " $text ";
  }

  /**
   * A people page's text with each cluster's profile View under its heading.
   *
   * The cluster's View goes at the end of its section: before the next
   * cluster heading, the next h1/h2, the heading after the accordion
   * ($stops), or the end of the page.
   *
   * @param string $html
   *   The page's text (accordion titles are headings).
   * @param array $markers
   *   Cluster title => list marker HTML.
   * @param string[] $stops
   *   Texts of headings that end a section (see accordionEnds()).
   *
   * @return string|null
   *   The HTML, or NULL when a cluster's heading isn't there.
   */
  public static function withClusterMarkers(string $html, array $markers, array $stops = []): ?string {
    $norm = static fn(string $t): string => mb_strtolower(trim(preg_replace('/[\s\x{00a0}]+/u', ' ', html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5))));
    $titles = [];
    foreach (array_keys($markers) as $title) {
      $titles[$norm((string) $title)] = (string) $title;
    }
    $stops = array_flip(array_map($norm, $stops));
    preg_match_all('#<h([1-6])\b[^>]*>(.*?)</h\1>#is', $html, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
    $at = [];
    $open = NULL;
    foreach ($m as $h) {
      $cluster = $titles[$norm($h[2][0])] ?? NULL;
      if ($open !== NULL && ($cluster !== NULL || (int) $h[1][0] <= 2 || isset($stops[$norm($h[2][0])]))) {
        $at[$open] = $h[0][1];
        $open = NULL;
      }
      if ($cluster !== NULL && !isset($at[$cluster])) {
        $open = $cluster;
      }
    }
    if ($open !== NULL) {
      $at[$open] = strlen($html);
    }
    if (count($at) !== count($markers)) {
      return NULL;
    }
    // From the end, so earlier offsets stay right.
    arsort($at);
    foreach ($at as $cluster => $offset) {
      $html = substr_replace($html, $markers[$cluster], $offset, 0);
    }
    return $html;
  }

  /**
   * People list entries with one entry per person, in first-seen order.
   *
   * The same name (case and spacing aside) is one person; a later entry only
   * fills what the first one lacks (hub batch 2, hutchinson-fellows).
   */
  public static function mergePeople(array $entries): array {
    $out = [];
    foreach ($entries as $e) {
      $key = mb_strtolower(preg_replace('/[\s\x{00a0}]+/u', ' ', trim((string) ($e['name'] ?? ''))));
      if (!isset($out[$key])) {
        $out[$key] = $e;
        continue;
      }
      foreach ($e as $k => $v) {
        if (($out[$key][$k] ?? NULL) === NULL || ($out[$key][$k] ?? NULL) === '') {
          $out[$key][$k] = $v;
        }
      }
    }
    return array_values($out);
  }

  /**
   * A people list entry's own profile fields.
   *
   * Hub batch 2 (yibs leadership: "external links as the profile?"): someone
   * with no bio whose name links to an outside page gets that page as the
   * profile's external source, so the directory links there.
   */
  public static function personFields(array $e): array {
    $parts = preg_split('/\s+/', trim((string) $e['name']));
    $last = array_pop($parts);
    $link = (string) ($e['link'] ?? '');
    return [
      'title' => $e['name'],
      'field_first_name' => implode(' ', $parts),
      'field_last_name' => $last,
      // A position with its place and research topic (winterlab) can run past
      // the field's 255 characters.
      'field_position' => mb_substr((string) ($e['title'] ?? ''), 0, 255),
      'field_email' => $e['email'] ?? NULL,
      'field_telephone' => $e['phone'] ?? NULL,
      'field_external_source' => empty($e['bio']) && preg_match('#^https?://#i', $link) ? ['uri' => $link] : NULL,
    ];
  }

  /**
   * The site's profile of a people list entry: same email, else same name.
   */
  private function existingProfile(array $e): ?NodeInterface {
    $nodes = $this->entityTypeManager->getStorage('node');
    foreach (array_filter(['field_email' => $e['email'] ?? NULL, 'title' => $e['name'] ?? NULL]) as $field => $value) {
      $ids = $nodes->getQuery()->accessCheck(FALSE)->condition('type', 'profile')->condition($field, $value)->range(0, 1)->execute();
      if ($ids) {
        return $nodes->load(reset($ids));
      }
    }
    return NULL;
  }

  /**
   * The D7 event contact (link field, email, phone) as one line of text.
   */
  public static function contactLine(array $name, string $email, string $phone): string {
    $bits = [];
    $title = trim((string) ($name['title'] ?? ''));
    $url = trim((string) ($name['url'] ?? ''));
    // Sample-30 fix (Dec 6, yalesite956, yalesite1048): a contact link typed
    // with no scheme ("www.x.org") opened as a broken relative URL.
    if ($url !== '' && !preg_match('#^([a-z][a-z0-9+.-]*:|/|\#)#i', $url)) {
      $url = (str_contains($url, '@') && !str_contains($url, '/') ? 'mailto:' : 'https://') . $url;
    }
    if ($title !== '' || $url !== '') {
      $label = htmlspecialchars($title !== '' ? $title : $url, ENT_NOQUOTES);
      $bits[] = $url !== '' ? '<a href="' . htmlspecialchars($url, ENT_QUOTES) . "\">$label</a>" : $label;
    }
    if (trim($email) !== '') {
      $bits[] = '<a href="mailto:' . htmlspecialchars(trim($email), ENT_QUOTES) . '">' . htmlspecialchars(trim($email), ENT_NOQUOTES) . '</a>';
    }
    if (trim($phone) !== '') {
      $bits[] = htmlspecialchars(trim($phone), ENT_NOQUOTES);
    }
    // Sample-30 fix (Dec 6): name, email and phone on their own lines, as D7
    // stacked them.
    return $bits ? '<p><strong>Contact:</strong><br>' . implode('<br>', $bits) . '</p>' : '';
  }

  /**
   * Why a D7 page reads as a page about one person, or '' when it doesn't.
   *
   * Ruling 7 (Michael, Dec 6, e.g. yalesite218 /bio): a "Bio" title or a
   * title that is a person's name, exactly one image (the headshot), and an
   * email address or phone number. Listing only; nothing is converted.
   */
  public static function likelyPersonPage(string $title, string $html): string {
    $title = self::trimSpace($title);
    $bio = (bool) preg_match('/^(bio|biography|about me|cv|curriculum vitae)$/i', $title) || (bool) preg_match('/\b(bio|biography)\b/i', $title);
    $name = (bool) preg_match("/^(dr\.?\s+|prof\.?\s+)?\p{Lu}[\p{L}'.-]+(\s+\p{Lu}\.?)?(\s+\p{Lu}[\p{L}'-]+){1,2}(,\s*(ph\.?d\.?|m\.?d\.?))?$/u", $title)
      && !preg_match('/\b(lab|center|centre|program|group|office|project|people|news|events|research|about|contact|home|welcome|resources|publications)\b/i', $title);
    if (!$bio && !$name) {
      return '';
    }
    if (preg_match_all('/<img\b/i', $html) !== 1) {
      return '';
    }
    $contact = preg_match('/mailto:|[\w.+-]+@[\w-]+\.[\w.]+/i', $html) || preg_match('/\(?\d{3}\)?[\s.-]\d{3}[\s.-]\d{4}/', $html);
    if (!$contact && !$bio) {
      return '';
    }
    return ($bio ? 'a Bio title' : 'a name as title') . ', one photo' . ($contact ? ', email or phone' : '');
  }

  /**
   * Whether a D7 body is the Yale template's sample page.
   */
  public static function isTemplateSample(string $html): bool {
    return str_starts_with(trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)), self::TEMPLATE_SAMPLE);
  }

  /**
   * Sidebar blocks for a page, from what D7 shows beside it.
   *
   * Custom blocks come over as sidebar blocks (title as a heading). Menus,
   * views and anything else are reported. Posts, events, profiles and
   * resources have no sidebar to put them in, so theirs are reported too.
   *
   * @return \Drupal\block_content\BlockContentInterface[]
   *   Sidebar blocks, in D7 order.
   */
  private function sidebarFor(int $nid, string $type, string $bundle, bool $is_front): array {
    try {
      $placed = D7Context::blocksOn($nid, $type, D7Context::SIDEBAR_REGIONS, $is_front);
    }
    catch (\Exception) {
      return [];
    }
    $blocks = [];
    $sides = [];
    $sidebar_ok = self::allowedBundles('ys_layout_two_column', 'sidebar') ?? self::SIDEBAR_BLOCKS;
    foreach ($placed as $b) {
      $label = trim((string) $b->title) !== '' && $b->title !== '<none>' ? (string) $b->title : '';
      if ($b->module === 'system' && $b->delta === 'user-menu') {
        continue;
      }
      // Section rules board (Michael, 2026-12-03, sidebars): the side the
      // live D7 theme draws this region on (poc/d7probe.cjs). A field block
      // with nothing to show on this page (Nursing's featured people box on
      // the right) draws no sidebar there (call-left-sidebar, loop 2026-12-21).
      if ($b->module !== 'fieldblock' || D7Context::fieldblockHasValue($nid, (string) $b->delta)) {
        $sides[D7Context::sidebarSide((string) ($b->region ?? ''))] = TRUE;
      }
      // Ruling 4 (Michael, Dec 6): the monthly news archive is dropped on
      // purpose (YaleSites has no archive by month), with a line for the owner.
      if ($b->module === 'views' && (preg_match('/^archive\b|archive-block|_archive/i', (string) $b->delta) || preg_match('/^(news\s+)?archives?$/i', $label))) {
        $this->report('Monthly news archive not migrated on purpose (ruling 4): ' . ($label ?: $b->delta));
        continue;
      }
      // Sidebar boxes ruling (Michael, audit board 2026-12-18,
      // yalesites-org/d7-migration#45): custom boxes and fields beside the
      // body go in a profile's sidebar too, and below a post's body. Events
      // have no editable sections, so theirs stay listed for the owner.
      $place = self::sideBoxPlace($bundle, (string) $b->module);
      // A field block on a node with no value for it showed nothing on D7
      // (yalesite39 listed empty "Related Links" on every event).
      if ($place === 'drop' && $b->module === 'fieldblock' && !D7Context::fieldblockHasValue($nid, (string) $b->delta)) {
        continue;
      }
      if ($place === 'drop') {
        $this->report("Sidebar block not carried over (a $bundle has no sidebar): {$b->module} " . ($label ?: $b->delta));
        continue;
      }
      if ($b->php) {
        $this->report("Sidebar block with PHP visibility, check by hand: {$b->module} " . ($label ?: $b->delta));
      }
      if (in_array($b->module, ['menu_block', 'menu'], TRUE)) {
        // A menu_block showing the top level of its own small menu (hebrew's
        // seminar menu): the whole menu is the section. Its landing page is the
        // non-wildcard page in the block's visibility that isn't in the menu.
        $flat = $b->module === 'menu_block' ? D7Context::flatMenuSection((string) $b->delta, (string) ($b->pages ?? '')) : NULL;
        if ($flat) {
          $roots = \Drupal::state()->get('ys_migrate_spike.collections', []);
          $roots['flat:' . $b->delta] = $flat;
          \Drupal::state()->set('ys_migrate_spike.collections', $roots);
          continue;
        }
        $menu = D7Context::menuLinksOn($nid, $b->module, (string) $b->delta);
        if ($menu && !empty($menu['root_mlid'])) {
          // Board (round 3, hebrew Seminar Accommodations): a D7 section menu
          // is a YaleSites content collection. The site settings step builds the
          // collection from the D7 menu after the pages exist.
          $roots = \Drupal::state()->get('ys_migrate_spike.collections', []);
          $roots[$menu['root_mlid']] = $menu['title'];
          \Drupal::state()->set('ys_migrate_spike.collections', $roots);
          continue;
        }
        // A whole menu in the sidebar (not a section): rebuild it as links.
        if ($menu) {
          $heading = $label !== '' ? $label : $menu['title'];
          $pairs = array_map(static fn($l) => ['title' => $l['title'], 'url' => $l['href']], $menu['links']);
          if ($is_front && $this->band($heading, $pairs, $b->delta)) {
            continue;
          }
          $items = '';
          foreach ($menu['links'] as $l) {
            $items .= '<li><a href="' . htmlspecialchars($l['href'], ENT_QUOTES) . '">' . htmlspecialchars($l['title'], ENT_NOQUOTES) . '</a></li>';
          }
          $block = $this->textBlock(($heading !== '' ? '<h2>' . htmlspecialchars($heading, ENT_NOQUOTES) . '</h2>' : '') . "<ul>$items</ul>");
          $block->set('field_padding_options', 'no_top');
          $block->save();
          $blocks[] = $block;
        }
        continue;
      }
      // Section rules board (Michael, 2026-12-03, lists): a D7 news or events
      // list in the sidebar is the condensed list block there.
      if ($b->module === 'views' && in_array($kind = D7Context::listKindFor((string) $b->delta), ['post_list', 'event_list'], TRUE)) {
        // Board (round 3, reimaginingchurch), now in the sidebar too (loop
        // round 4, caas): a list placed on the page but empty there (D7
        // showed nothing: a "Tags" list of events with no tags) doesn't come
        // over.
        if (!self::liveShowsBlock($bundle === 'page' ? D7Context::liveBlockIds($nid) : NULL, D7Context::blockCssId('views', (string) $b->delta))) {
          continue;
        }
        $filter = $kind === 'event_list' ? '@' . D7Context::eventPeriod((string) $b->delta) : '';
        // Demo board (Michael, Dec 8, Chubb "Fall 2026 Chubb Fellow"): a
        // sidebar list of only some of the post types shows only those.
        if ($kind === 'post_list' && ($type_tid = D7Context::postTypeCategory((string) $b->delta))) {
          $filter = (string) $type_tid;
        }
        $more = D7Context::moreLink($nid, D7Context::blockCssId('views', (string) $b->delta));
        // Sample-30 fix (Dec 6, yalesite260, yalesite313): a sidebar news box
        // keeps the heading D7 showed (the view's title when the block has
        // none) and D7's item count.
        if ($label === '' && $b->title !== '<none>') {
          try {
            $label = D7Context::viewDisplayTitle((string) $b->delta);
          }
          catch (\Exception) {
          }
        }
        $marker = self::markerWithDelta('<p>[[spike:' . $kind . ':' . $filter . '|' . htmlspecialchars($label, ENT_NOQUOTES) . '|' . self::d7Count((string) $b->delta) . '|'
          . ($more ? str_replace('|', '', $more['href']) . '|' . str_replace('|', '', htmlspecialchars($more['text'], ENT_NOQUOTES)) : '|') . ']]</p>', (string) $b->delta);
        // Dec 7 second pass (Michael's hub note, yalesite956) moved a homepage
        // sidebar events list into the main section. Demo board round 3
        // (Michael, Dec 8, Environmental Humanities): it stays where D7 had
        // it, the condensed Event list in the side column, like any other
        // sidebar list (below).
        $this->listSlot = 'condensed';
        foreach (self::splitHtml($marker, $this->destDir()) as $part) {
          foreach ($this->blocksFor($part, TRUE) as $block) {
            if (in_array($block->bundle(), $sidebar_ok, TRUE)) {
              $blocks[] = $block;
            }
            else {
              $this->sidebarOverflow[] = $block;
            }
          }
        }
        $this->listSlot = '';
        $this->report("Sidebar list became a condensed list block: " . ($label ?: $b->delta));
        continue;
      }
      // Sidebar boxes ruling (yalesites-org/d7-migration#45): a D7 field
      // shown as a sidebar block (fieldblock) is that page's own value: a
      // link field is Quick Links, a text field a Text block, references
      // and field collections as on the body. A page with no value for the
      // field had nothing there.
      if ($b->module === 'fieldblock') {
        $field = D7Context::fieldblockField((string) $b->delta);
        // The raw D7 title, not $label: <none> (no heading) and a blank title
        // (the field's label) differ here (Dave's review, d7-migration#54).
        $chunk = self::fieldblockChunk($nid, $b, $bundle);
        if ($chunk === NULL) {
          continue;
        }
        if ($chunk === '') {
          $this->report("Sidebar fieldblock not carried over: " . ($label ?: $b->delta));
          continue;
        }
        $this->listSlot = 'condensed';
        $this->inSidebarBox = TRUE;
        foreach (self::splitHtml($chunk, $this->destDir()) as $part) {
          // Michael (approvals board, 2026-12-19): a link field in a page's
          // or profile's sidebar is a Link Grid there, not Quick Links
          // moved under the main content.
          $part = self::sidebarLinkPart($bundle, $part);
          foreach ($this->blocksFor($part, TRUE) as $block) {
            if (in_array($block->bundle(), $sidebar_ok, TRUE)) {
              $blocks[] = $block;
            }
            else {
              $this->sidebarOverflow[] = $block;
              if (self::sideBoxPlace($bundle, 'fieldblock') !== 'below') {
                $this->report("Sidebar block part a YaleSites sidebar can't hold ({$block->bundle()}) moved under the main content: " . ($label ?: ($field[3] ?? $b->delta)));
              }
            }
          }
        }
        $this->listSlot = '';
        $this->inSidebarBox = FALSE;
        continue;
      }
      if ($b->module !== 'block') {
        $what = match ($b->module) {
          'menu_block', 'menu' => 'menu',
          'views' => 'view',
          default => $b->module,
        };
        $this->report("Sidebar $what not carried over: " . ($label ?: $b->delta));
        continue;
      }
      $custom = D7Context::customBlock((string) $b->delta);
      if (!$custom) {
        continue;
      }
      $label = $label ?: '';
      // Shared sidebar boxes (Michael, chat, 2026-12-15): a D7 box shown on
      // many pages is one reusable block, placed on each of them, so the
      // owner edits it once. A box already built for an earlier page is
      // reused as is.
      $share_key = 'sidebar:' . $b->delta . ($is_front ? ':front' : '');
      if ($shared = $this->sharedSidebarBox($share_key)) {
        array_push($blocks, ...$shared);
        continue;
      }
      $start = count($blocks);
      $overflow_before = count($this->sidebarOverflow);
      $logo_only = FALSE;
      if ($is_front && ($custom->body = $this->logosToFooter((string) $custom->body)) === '') {
        if (!self::keepsTitleAfterLogos($label)) {
          continue;
        }
        $logo_only = TRUE;
        $this->report('Homepage sidebar block title kept after its logo moved to the footer: ' . $label);
      }
      // Michael's ruling 2 (Dec 6): boxed sidebar items (contact, social,
      // About boxes) stay in the sidebar, on the homepage too. They no longer
      // move to the footer contact block, a Callout or a Quick Links band
      // (the sample lost contact boxes on eight sites that way). A box that
      // is only links is a Link Grid under the box's heading.
      $only_links = $logo_only ? [] : self::linkListLinks((string) $custom->body);
      if ($only_links) {
        $items = array_map(static fn($l) => ['uri' => self::linkUri($l['url']), 'title' => $l['title']], $only_links);
        // Cycle 7 (ygscf): a box with no block title but its own heading
        // above the links keeps that heading.
        $list_heading = $label !== '' ? $label : self::leadHeading((string) $custom->body);
        $list = $this->paragraph('link_list', ['field_links' => $items, 'field_list_heading' => $list_heading]);
        $blocks[] = $this->block('link_grid', 'Link Grid', ['field_link_lists' => [$list]]);
        $this->report('Sidebar box of links became a Link Grid in the sidebar (ruling 2): ' . ($list_heading ?: $b->delta));
        $this->shareSidebarBox($share_key, array_slice($blocks, $start), $label, (string) $b->delta, 0);
        continue;
      }
      // A normal-size heading (h3), not the big H2 the sample showed. The
      // Text block's Emphasized style only enlarges the text (body-xl in
      // component-library-twig), it draws no box, so the default style is used.
      $html = ($label !== '' ? '<h3>' . htmlspecialchars($label, ENT_NOQUOTES) . '</h3>' : '') . (string) $custom->body;
      $parts = self::splitHtml($html, $this->destDir());
      array_map([$this, 'report'], self::splitNotes());
      $this->listSlot = 'condensed';
      $this->inSidebarBox = TRUE;
      foreach ($parts as $part) {
        foreach ($this->blocksFor($part, TRUE) as $block) {
          if (in_array($block->bundle(), $sidebar_ok, TRUE)) {
            $blocks[] = $block;
          }
          else {
            // Section rules board (Michael, 2026-12-03, sidebars): moved
            // under the main content, not dropped. A post's whole box is
            // below the body anyway (yalesites-org/d7-migration#45), and a
            // resource's (Michael, approvals board, 2026-12-19).
            $this->sidebarOverflow[] = $block;
            if (self::sideBoxPlace($bundle, 'block') !== 'below') {
              $this->report("Sidebar block part a YaleSites sidebar can't hold ({$block->bundle()}) moved under the main content: " . ($label ?: $b->delta));
            }
          }
        }
      }
      $this->listSlot = '';
      $this->inSidebarBox = FALSE;
      // Space between D7 sidebar blocks: text blocks have no padding by default.
      $last = count($blocks) > $start ? end($blocks) : NULL;
      if ($last && $last->bundle() === 'text') {
        $last->set('field_padding_options', 'no_top');
        $last->save();
      }
      $this->shareSidebarBox($share_key, array_slice($blocks, $start), $label, (string) $b->delta, count($this->sidebarOverflow) - $overflow_before);
    }
    // Section rules board (Michael, 2026-12-03, sidebars): only a sidebar
    // the live theme draws on the left is a 30/70 section.
    $this->sidebarSide = $sides && array_keys($sides) === ['left'] ? 'left' : NULL;
    // Sidebar boxes ruling (yalesites-org/d7-migration#45): a post has no
    // sidebar, so its boxes are a section below the body, in D7 order. A
    // resource's too (Michael, approvals board, 2026-12-19).
    if (($below = self::postBelowBody($bundle, $blocks, $this->sidebarOverflow)) !== NULL) {
      $this->sidebarOverflow = $below;
      $this->report("Sidebar boxes came over below the body (a $bundle has no sidebar): " . count($blocks) . ' block' . (count($blocks) === 1 ? '' : 's'));
      return [];
    }
    return $blocks;
  }

  /**
   * A D7 field block's HTML on node $nid, for the sidebar or beside the body.
   *
   * Sidebar boxes ruling (yalesites-org/d7-migration#45). The block's raw D7
   * title is the heading: <none> means none, and a blank title means the
   * field's own label (D7Context::fieldblockHtml()).
   *
   * @return string|null
   *   NULL when D7 showed nothing (the node's own body, or no value in the
   *   field), '' when the field can't come over on $bundle or its type
   *   isn't read, else the HTML.
   */
  public static function fieldblockChunk(int $nid, object $b, string $bundle): ?string {
    if (D7Context::fieldblockIsBody(D7Context::fieldblockField((string) $b->delta)) || !D7Context::fieldblockHasValue($nid, (string) $b->delta)) {
      return NULL;
    }
    if (self::sideBoxPlace($bundle, 'fieldblock') === 'drop') {
      return '';
    }
    return D7Context::fieldblockHtml($nid, (string) $b->delta, trim((string) $b->title));
  }

  /**
   * [page sidebar, profile sidebar] for the sidebar blocks of a $bundle node.
   *
   * Sidebar boxes ruling (yalesites-org/d7-migration#45): a profile's boxes
   * go under its contact info in the display's own 70/30 Content Section
   * (bundleSections()), not in a second sidebar section.
   */
  public static function splitProfileSidebar(string $bundle, array $sidebar): array {
    return $bundle === 'profile' ? [[], $sidebar] : [$sidebar, []];
  }

  /**
   * A profile's sidebar blocks: its Website and CV buttons, then its boxes.
   */
  public static function profileSidebarBlocks(array $buttons, array $boxes): array {
    return array_merge($buttons, $boxes);
  }

  /**
   * A post's sidebar boxes followed by its other parts below the body, or NULL.
   *
   * Sidebar boxes ruling (yalesites-org/d7-migration#45): a post has no
   * sidebar, so its boxes (in D7 order) open the section below the body.
   * Resources the same (Michael, approvals board, 2026-12-19: "treat them
   * like posts"). NULL for any other bundle, or a node with no boxes.
   */
  public static function postBelowBody(string $bundle, array $blocks, array $overflow): ?array {
    return $blocks && self::sideBoxPlace($bundle, 'block') === 'below' ? array_merge($blocks, $overflow) : NULL;
  }

  /**
   * A sidebar link field's part as a Link Grid, on a node with a sidebar.
   *
   * Michael (approvals board, 2026-12-19, nursing.yale.edu's 121 "Related
   * Links"): a D7 link field shown in the sidebar of a page or profile is a
   * Link Grid in that sidebar under the block's heading, as a sidebar box of
   * only links already is (ruling 2, Dec 6). Quick Links can't sit in a
   * YaleSites sidebar; develop's page and profile displays allow Link Grid
   * in the two-column sidebar. Posts and resources keep Quick Links below
   * the body. Any other part is returned as it is.
   */
  public static function sidebarLinkPart(string $bundle, array $part): array {
    if (($part['type'] ?? '') !== 'quick_links' || self::sideBoxPlace($bundle, 'fieldblock') !== 'sidebar'
      || ($part['html'] ?? '') !== '' || !empty($part['media_id'])) {
      return $part;
    }
    return [
      'type' => 'link_grid',
      'heading' => (string) ($part['heading'] ?? ''),
      'links' => array_map(static fn($l) => ['url' => (string) $l['href'], 'title' => (string) $l['title']], (array) ($part['links'] ?? [])),
    ];
  }

  /**
   * Where a D7 sidebar block goes on a YaleSites node of $bundle.
   *
   * Sidebar boxes ruling (Michael, audit board 2026-12-18,
   * yalesites-org/d7-migration#45). Pages keep their whole sidebar, as
   * before. Custom boxes (block) and fields shown as blocks (fieldblock) go
   * in a profile's sidebar (develop's profile display has a 70/30 Content
   * Section, its sidebar under the contact block) and in a section below a
   * post's body, and a resource's (Michael, approvals board, 2026-12-19:
   * "treat them like posts"). Everything else on those, and any block on an
   * event, is reported as before; events have no editable sections.
   *
   * @return string
   *   'sidebar', 'below' or 'drop'.
   */
  public static function sideBoxPlace(string $bundle, string $module): string {
    if ($bundle === 'page') {
      return 'sidebar';
    }
    if (!in_array($module, ['block', 'fieldblock'], TRUE)) {
      return 'drop';
    }
    return match ($bundle) {
      'profile' => 'sidebar',
      // Michael (approvals board, 2026-12-19): resources like posts.
      'post', 'resource' => 'below',
      default => 'drop',
    };
  }

  /**
   * A banner-like last block: no bottom padding, not the footer's color.
   *
   * Callout and CTA Banner colors (one to six) share the footer's theme
   * names (one to five); a block in the footer's color takes the next one.
   */
  public static function closeOnBanner(object $block, string $footer_theme): void {
    if ($block->hasField('field_padding_options')) {
      $block->set('field_padding_options', 'no_bottom');
    }
    if ($block->hasField('field_style_color')) {
      $color = (string) ($block->get('field_style_color')->value ?: 'one');
      if ($footer_theme !== '' && $color === $footer_theme) {
        $order = ['one', 'two', 'three', 'four', 'five', 'six'];
        $block->set('field_style_color', $order[(array_search($color, $order, TRUE) + 1) % count($order)]);
      }
    }
  }

  /**
   * Sets a homepage contact block aside for the Contact information block.
   *
   * Homepage board ruling 6 (Michael): contact, address and hours leave the
   * homepage, as people did by hand (ipch, ehs, marsh). Footer-no-contact
   * (2026-11-02 evening): the site settings step makes them part of the
   * reusable Contact information block, not the footer.
   *
   * @return bool
   *   TRUE when the block was set aside.
   */
  private function toFooter(string $title, string $body): bool {
    if (!self::isContactBlock($title, $body)) {
      return FALSE;
    }
    $stash = \Drupal::state()->get('ys_migrate_spike.footer_contact', []);
    $stash[] = ($title !== '' ? '<h2>' . htmlspecialchars($title, ENT_NOQUOTES) . '</h2>' : '') . trim($body);
    \Drupal::state()->set('ys_migrate_spike.footer_contact', $stash);
    $this->report('Homepage contact block moved to the reusable Contact information block: ' . ($title ?: 'untitled'));
    return TRUE;
  }

  /**
   * Whether a homepage sidebar block whose logo went to the footer stays.
   *
   * Regrade (2026-10-30, yscscicomm): the sidebar block held the site's logo
   * under a title that was its tagline ("Graduate students and postdoctoral
   * fellows communicate science."). The logo moved to the footer and the
   * whole block was dropped with it, tagline and all. A block with a title
   * keeps the title where D7 showed it; an untitled one has nothing left.
   */
  public static function keepsTitleAfterLogos(string $label): bool {
    return self::trimSpace(html_entity_decode(strip_tags($label), ENT_QUOTES | ENT_HTML5)) !== '';
  }

  /**
   * Sends partner or school logos on the homepage to the site footer.
   *
   * Batch-2 calls board (Michael, 2026-10-29, Yale-Smithsonian): a logo D7
   * placed as homepage content goes to the footer's logo slot, not the body.
   * The site settings step adds them to the footer logos. Yale's own logo is
   * left out: the YaleSites footer already shows the Yale wordmark.
   *
   * @return string
   *   The HTML without those paragraphs; '' when nothing else was left.
   */
  private function logosToFooter(string $html): string {
    $dest = $this->destDir();
    $measure = static fn(string $src): ?array => ($uri = self::srcToUri($src, $dest)) ? self::imageSize($uri, $src) : NULL;
    $found = self::footerLogos($html, (string) \Drupal::state()->get('ys_migrate_spike.host', ''), $measure);
    if (!$found['logos'] && !$found['yale']) {
      return $html;
    }
    if ($found['logos']) {
      $stash = \Drupal::state()->get('ys_migrate_spike.footer_logos', []);
      \Drupal::state()->set('ys_migrate_spike.footer_logos', array_merge($stash, $found['logos']));
      $this->report('Homepage logo moved to the site footer logos: ' . implode(', ', array_map(static fn($l) => $l['alt'] ?: basename($l['src']), $found['logos'])));
    }
    if ($found['yale']) {
      $this->report('Homepage Yale logo left out (the YaleSites footer shows the Yale wordmark)');
    }
    return $found['html'];
  }

  /**
   * Paragraphs that hold only logos (partner or school), and the HTML without.
   *
   * A logo: an image whose file name or alt says "logo", or a small image
   * (200px or less) linking to an outside site. A paragraph qualifies only
   * when every image in it is a logo and it has no text of its own.
   *
   * Hub fix (2026-10-29, YIBS): social media icons (an image linking to
   * Facebook, X, Instagram and the like, or named facebook.png, twitter.png)
   * aren't partner logos; a paragraph with one stays where it is.
   *
   * Regrade (2026-10-30, instrumentation): the YaleSites footer shows each
   * logo in a square crop (the image_logos style, 1:1), so Wright Lab's
   * 251x58 two-line logo came out cropped to "igh / bor". A logo goes only
   * when it is near square (width over height between 2:3 and 3:2) as D7
   * sized it, or as the file is when D7 gave no size; when the size can't be
   * told, or the logo is wider or taller than that, its paragraph stays.
   *
   * @param string $html
   *   The homepage body or block HTML.
   * @param string $own_host
   *   The D7 site's host (links there aren't outside links).
   * @param callable|null $measure
   *   Given an image src, its [width, height] or NULL; used when D7's markup
   *   doesn't give both.
   *
   * @return array
   *   'logos' (each src, alt, url), 'yale' (count of Yale's own logos left
   *   out) and 'html' ('' when only rules and empty paragraphs are left).
   */

  /**
   * The menu a D7 menu_block block shows, when it starts at the menu's top.
   *
   * Michael (chat, 2026-12-14, yale.edu): header links in a menu_block block
   * are utility navigation like a plain menu block's. The block's settings
   * live in variables: parent "menu-name:mlid" and level. Only a block that
   * shows a menu from its first level (parent mlid 0, level 1) stands for
   * that menu; a submenu block doesn't.
   *
   * @param string $parent
   *   The unserialized menu_block_<delta>_parent variable.
   * @param string $level
   *   The unserialized menu_block_<delta>_level variable ('' when unset).
   *
   * @return string|null
   *   The menu machine name, or NULL.
   */
  public static function menuBlockMenu(string $parent, string $level = ''): ?string {
    if (!preg_match('/^([a-z0-9_\-]+):(\d+)$/', trim($parent), $m) || $m[2] !== '0') {
      return NULL;
    }
    return in_array(trim($level), ['', '1'], TRUE) ? $m[1] : NULL;
  }

  /**
   * Whether a D7 theme region sits in the page header (above the main nav).
   *
   * Loop 2026-12-21 (Michael, nursing-notes board, utility-nav-by-position):
   * the utility navigation is decided by where D7 drew the links, not by
   * which module drew them. Yale D7 themes name their header regions
   * header_*, topper_*, branding, utility, page_top or menu (Nursing's
   * Superfish utility menu sits in branding).
   */
  public static function isHeaderRegion(string $region): bool {
    return (bool) preg_match('/^(header|topper|branding|utility|page_top|top_|menu|navigation|nav_|secondary)/i', trim($region));
  }

  /**
   * The D7 menu a header block shows from its first level, or NULL.
   *
   * Loop 2026-12-21 (utility-nav-by-position): a core menu block, the
   * system secondary or main menu, a menu_block, a Superfish block or a Nice
   * Menus block all draw a menu; which one doesn't matter to the visitor.
   *
   * @param string $module
   *   The D7 block module.
   * @param string $delta
   *   The D7 block delta.
   * @param callable $var
   *   Returns an unserialized D7 variable by name ('' when unset).
   *
   * @return string|null
   *   The menu machine name ('secondary-menu' for core's secondary links,
   *   which the caller resolves), or NULL when the block isn't a menu.
   */
  public static function headerBlockMenu(string $module, string $delta, callable $var): ?string {
    return match ($module) {
      'menu' => $delta,
      'system' => in_array($delta, ['main-menu', 'secondary-menu', 'user-menu'], TRUE) ? $delta : NULL,
      'menu_block' => self::menuBlockMenu((string) $var("menu_block_{$delta}_parent"), (string) $var("menu_block_{$delta}_level")),
      'superfish' => self::menuBlockMenu((string) $var("superfish_menu_{$delta}")),
      'nice_menus' => self::menuBlockMenu((string) $var("nice_menus_menu_{$delta}")),
      default => NULL,
    };
  }

  /**
   * HTML without the text D7 never showed on screen.
   *
   * Loop 2026-12-21 (mbb.yale.edu footer): D7 drew the Yale mark in its footer
   * as an icon-font link whose only words, "Yale", were a screen-reader label
   * (class element-invisible). Copied as text, it showed as a stray "Yale"
   * link in the YaleSites footer (5 of 405 run sites). Screen-reader-only
   * labels go, and then any link left with no words and no image.
   */
  public static function dropHiddenText(string $html): string {
    if (!preg_match('/element-invisible|visually-hidden|sr-only|element-hidden|y-icons/i', $html)) {
      return $html;
    }
    $doc = new \DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?><div id="spike-hidden-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    $xp = new \DOMXPath($doc);
    $hidden = '//*[contains(concat(" ", normalize-space(@class), " "), " element-invisible ") or contains(concat(" ", normalize-space(@class), " "), " visually-hidden ")'
      . ' or contains(concat(" ", normalize-space(@class), " "), " sr-only ") or contains(concat(" ", normalize-space(@class), " "), " element-hidden ")]';
    foreach (iterator_to_array($xp->query($hidden)) as $n) {
      $n->parentNode?->removeChild($n);
    }
    // An icon-font link (the Yale mark) shows a glyph, not its words.
    foreach (iterator_to_array($xp->query('//a[contains(concat(" ", normalize-space(@class), " "), " y-icons ")]')) as $a) {
      if (!$a->getElementsByTagName('img')->length) {
        $a->parentNode?->removeChild($a);
      }
    }
    foreach (iterator_to_array($xp->query('//a')) as $a) {
      if (self::trimSpace(html_entity_decode($a->textContent)) === '' && !$a->getElementsByTagName('img')->length) {
        $a->parentNode?->removeChild($a);
      }
    }
    $root = $doc->getElementById('spike-hidden-root');
    $out = '';
    foreach ($root->childNodes as $c) {
      $out .= $doc->saveHTML($c);
    }
    return $out;
  }

  /**
   * Footer link columns with one long D7 link group flowed into two.
   *
   * Michael (chat 2026-12-21, footer-one-link-group-flows): when the D7
   * footer has one link group of more than 5 links, the first YaleSites
   * column keeps D7's heading and the first 5 links, and the rest flow into
   * the second column with no heading, so the footer stays short.
   *
   * @param array<int, array{heading: string, links: array}> $columns
   *   The footer link columns.
   */
  public static function flowFooterColumns(array $columns, int $per = 5): array {
    if (count($columns) !== 1 || count($columns[0]['links']) <= $per) {
      return $columns;
    }
    return [
      ['heading' => $columns[0]['heading'], 'links' => array_slice($columns[0]['links'], 0, $per)],
      ['heading' => '', 'links' => array_slice($columns[0]['links'], $per)],
    ];
  }

  /**
   * The group headings a D7 list view showed, in D7's order, or [].
   *
   * Loop 2026-12-21 (Michael, Post Lab /people; mbb.yale.edu /people/faculty):
   * the Yale people template groups its list under headings by a field
   * (Principal Investigator, Graduate Students, Staff; Primary Faculty,
   * Secondary Faculty), and the migrated page ran everyone together A to Z,
   * the PI lost in the middle. A display grouped by a field that its filter
   * also limits to named values shows one group per value, in the filter's
   * order (how the editor listed them).
   *
   * @param array $opts
   *   The display's options merged over the default display's.
   *
   * @return string[]
   *   Group headings, or [] when the list isn't grouped that way.
   */
  public static function viewGroups(array $opts): array {
    $field = (string) ($opts['style_options']['grouping'][0]['field'] ?? '');
    if ($field === '') {
      return [];
    }
    foreach ((array) ($opts['filters'] ?? []) as $f) {
      if (!is_array($f) || !in_array((string) ($f['field'] ?? ''), ["{$field}_value", "{$field}_tid", $field], TRUE) || !empty($f['exposed'])) {
        continue;
      }
      $values = is_array($f['value'] ?? NULL) ? array_values(array_filter(array_map('strval', array_keys($f['value'])), static fn($v) => trim($v) !== '')) : [];
      return count($values) >= 2 ? $values : [];
    }
    return [];
  }

  /**
   * TRUE for a link to the yale.edu home page (the footer's own Yale mark).
   */
  public static function isYaleHomeLink(string $url): bool {
    return (bool) preg_match('#^(https?:)?//(www\.)?yale\.edu/?(index\.html?)?$#i', trim($url));
  }

  /**
   * A footer heading or link label in Title Case (footer-title-case).
   *
   * Michael (chat, 2026-12-21, mbb): no ALL CAPS in footers, whether D7
   * typed the caps or styled them with CSS. Each main word gets a capital
   * first letter and, when D7 typed it all in caps, lowercase after it.
   * Words with marks or digits (MB&B, U.S., 2026), known acronyms (NIH,
   * YSN) and small words mid-label (of, and, the) are handled as a person
   * would write them. A label already in mixed case keeps its own letters
   * (PhD, McDonald) and only gains capitals on main words.
   *
   * @param string $label
   *   The label as D7 had it.
   * @param string[] $acronyms
   *   Extra words to keep in caps (the site's own initials).
   */
  public static function footerTitleCase(string $label, array $acronyms = []): string {
    $small = ['a', 'an', 'and', 'as', 'at', 'by', 'for', 'from', 'in', 'of', 'on', 'or', 'the', 'to', 'with'];
    $keep = array_map('mb_strtoupper', array_merge(['NIH', 'NSF', 'YSN', 'YSM', 'USA', 'UK', 'LGBTQ', 'DEI', 'FAQ', 'FAQS', 'CV', 'PDF', 'RSS', 'MD', 'PHD', 'II', 'III', 'IV', 'OPAC', 'HR', 'CT'], $acronyms));
    $all_caps = (bool) preg_match('/\p{Lu}/u', $label) && !preg_match('/\p{Ll}/u', $label);
    $words = preg_split('/(\s+)/u', trim($label), -1, PREG_SPLIT_DELIM_CAPTURE);
    $n = 0;
    foreach ($words as $i => $w) {
      if ($w === '' || preg_match('/^\s+$/u', $w)) {
        continue;
      }
      $parts = explode('-', $w);
      foreach ($parts as $k => $p) {
        $letters = preg_replace('/[^\p{L}]/u', '', $p);
        if ($letters === '') {
          continue;
        }
        $first = $n === 0 && $k === 0;
        if ($all_caps) {
          if (preg_match('/[^\p{L}\'\x{2019}(),:;!?"]/u', $p) || in_array(mb_strtoupper($letters), $keep, TRUE)) {
            continue;
          }
          $lower = mb_strtolower($p);
          $parts[$k] = !$first && in_array($lower, $small, TRUE) ? $lower : self::upperFirstLetter($lower);
        }
        elseif (!($first === FALSE && in_array($p, $small, TRUE))) {
          $parts[$k] = self::upperFirstLetter($p);
        }
      }
      $words[$i] = implode('-', $parts);
      $n++;
    }
    return implode('', $words);
  }

  /**
   * The string with its first letter (after any punctuation) capitalized.
   */
  private static function upperFirstLetter(string $s): string {
    return preg_replace_callback('/\p{L}/u', static fn($m) => mb_strtoupper($m[0]), $s, 1);
  }

  /**
   * Group headings in the order D7 showed them: first appearance in its rows.
   *
   * Loop 2026-12-21 (Post Lab /people, Michael: "PI first"): a D7 list
   * sorted by hand (Draggable Views) shows its groups in the order their
   * first member comes, so the filter's order (Graduate Students first) was
   * wrong. Groups no row names keep their order, after the others.
   *
   * @param string[] $groups
   *   Group values, as viewGroups() returns them.
   * @param string[] $row_values
   *   The group field's value for each D7 row, in D7's sort order.
   *
   * @return string[]
   *   The same groups, reordered.
   */
  public static function orderGroupsBySeen(array $groups, array $row_values): array {
    $first = [];
    foreach (array_values($row_values) as $i => $v) {
      $first[(string) $v] ??= $i;
    }
    $pos = array_flip(array_values($groups));
    $sorted = array_values($groups);
    usort($sorted, static fn($a, $b) => [$first[$a] ?? PHP_INT_MAX, $pos[$a]] <=> [$first[$b] ?? PHP_INT_MAX, $pos[$b]]);
    return $sorted;
  }

  /**
   * Links of a D7 side menu worth a page check, in D7's order.
   *
   * Loop 2026-12-21 (mbb.yale.edu): the People section's side menu linked
   * eight D7 people lists (Emeritus, Staff, Graduate Students...) that no
   * main menu link pointed at, so none of them came over and their profiles
   * were reachable from nowhere. Every list a visitor could open from a menu
   * D7 showed comes over, not only main menu ones. Top-level visible links
   * to site paths, sorted as D7 sorts a menu (weight, then title), one per
   * path and per title, minus paths the main menu already links.
   *
   * @param array<int, array{title: string, path: string, depth: int, hidden: int, weight: int}> $rows
   *   The menu's links.
   * @param string[] $main_paths
   *   Site paths (no leading slash) the main menu links.
   *
   * @return array<int, array{title: string, path: string}>
   *   The links to check.
   */
  public static function sideMenuLinks(array $rows, array $main_paths): array {
    usort($rows, static fn($a, $b) => [(int) $a['weight'], strtolower(trim($a['title']))] <=> [(int) $b['weight'], strtolower(trim($b['title']))]);
    $main = array_flip(array_map(static fn($p) => strtolower(trim($p, '/')), $main_paths));
    $out = [];
    $paths = [];
    $titles = [];
    foreach ($rows as $r) {
      $path = strtolower(trim((string) $r['path'], '/ '));
      $title = self::trimSpace(preg_replace('/\s+/u', ' ', html_entity_decode((string) $r['title'])));
      if ((int) $r['depth'] !== 1 || (int) $r['hidden'] || $title === '' || $path === '' || $path === '<front>'
        || preg_match('#^(https?:|mailto:|tel:|\#)#i', $path) || isset($main[$path]) || isset($paths[$path]) || isset($titles[strtolower($title)])) {
        continue;
      }
      $paths[$path] = TRUE;
      $titles[strtolower($title)] = TRUE;
      $out[] = ['title' => $title, 'path' => $path];
    }
    return $out;
  }

  /**
   * The main menu path a side-menu link's section hangs under, or NULL.
   *
   * Loop 2026-12-21 (mbb): /people/emeritus belongs under the main menu's
   * People link (/people/faculty): the same first path word.
   *
   * @param string $path
   *   The side-menu link's site path.
   * @param string[] $main_paths
   *   Main menu top-level link paths, keyed by anything (the key is returned).
   */
  public static function sectionParentKey(string $path, array $main_paths): int|string|null {
    $first = explode('/', strtolower(trim($path, '/')))[0];
    if ($first === '' || !str_contains(trim($path, '/'), '/')) {
      return NULL;
    }
    foreach ($main_paths as $key => $main) {
      $main = strtolower(trim((string) $main, '/'));
      if ($main === $first || str_starts_with($main, $first . '/')) {
        return $key;
      }
    }
    return NULL;
  }

  /**
   * The links of a hand-written header block that is only a row of links.
   *
   * Loop 2026-12-21 (utility-nav-by-position): some D7 themes typed the
   * utility links into a custom block instead of a menu. Two or more links,
   * the links' words most of the block's words, no image or form (a logo
   * block is not a link row).
   *
   * @return array<int, array{title: string, href: string}>|null
   *   The links in order, or NULL.
   */
  public static function headerLinkRow(string $html): ?array {
    if (trim($html) === '' || preg_match('/<(img|form|iframe|svg|video)\b/i', $html)) {
      return NULL;
    }
    $doc = new \DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?><div>' . $html . '</div>');
    $plain = self::trimSpace(preg_replace('/\s+/u', ' ', html_entity_decode($doc->textContent)));
    $links = [];
    $words = '';
    foreach ($doc->getElementsByTagName('a') as $a) {
      $title = self::trimSpace(preg_replace('/\s+/u', ' ', html_entity_decode($a->textContent)));
      $href = trim((string) $a->getAttribute('href'));
      if ($title === '' || $href === '' || str_starts_with($href, '#')) {
        continue;
      }
      $links[] = ['title' => $title, 'href' => $href];
      $words .= $title;
    }
    if (count($links) < 2 || mb_strlen(str_replace(' ', '', $words)) < 0.6 * mb_strlen(str_replace(' ', '', $plain))) {
      return NULL;
    }
    return $links;
  }

  /**
   * The YaleSites site name for a D7 site name.
   *
   * Michael (chat, 2026-12-14, yale.edu): YaleSites' brand bar above the
   * header already says "Yale University", so a site named just that shows
   * it twice. The university's own site is "Yale" (its D7 header showed only
   * the Yale wordmark).
   */
  public static function siteName(string $d7_name): string {
    $name = trim(preg_replace('/\s+/u', ' ', $d7_name));
    return preg_match('/^yale\s+university$/i', $name) ? 'Yale' : $name;
  }

  /**
   * Whether a D7 footer block is a social account promo (its images aren't logos).
   *
   * Michael (chat, 2026-12-14, yale.edu): the "Yale on Instagram" footer tile
   * (a campus photo) became a footer logo. The YaleSites footer shows the
   * social icons, so a block whose title, description or region names a
   * social network keeps its images out of the footer logos.
   */
  public static function isSocialPromoBlock(string $title, string $info = '', string $region = ''): bool {
    $networks = 'instagram|facebook|twitter|linkedin|youtube|flickr|tiktok|pinterest|threads|bluesky|mastodon|snapchat|tumblr|vimeo';
    $title = $title === '<none>' ? '' : $title;
    return (bool) preg_match('/\b(' . $networks . ')\b/i', "$title $info")
      || (bool) preg_match('/(^|_)(ig|insta|instagram|social|fb|twitter)(_|$)/i', $region);
  }

  /**
   * Parts for the sections a D7 homepage node picks (FEATURE_REFS field).
   *
   * The first home_page_feature is the banner (homepageSlides); the others
   * are reported until a rule covers them.
   */
  private function homepageRefParts(int $nid): array {
    $parts = [];
    $banner_done = FALSE;
    foreach (D7Context::referencedSections($nid) as $s) {
      if ($s['type'] === 'home_page_feature' && !$banner_done) {
        $banner_done = TRUE;
        continue;
      }
      if ($s['type'] === 'single_image_callout' && ($part = $this->imageCalloutPart((int) $s['nid']))) {
        $parts[] = $part;
        continue;
      }
      if ($s['type'] === 'explore_news') {
        array_push($parts, ...$this->newsSectionParts((int) $s['nid'], (string) $s['title']));
        continue;
      }
      $this->report(sprintf('Homepage section not migrated yet: "%s" (%s)', $s['title'], $s['type']));
    }
    array_push($parts, ...$this->exploreGridParts());
    return $parts;
  }

  /**
   * The Fellowships family's homepage panels as parts (homePanels()).
   *
   * Michael (chat, 2026-12-15, funding.yale.edu): the mission statement in a
   * gray section with D7's button, the three icon columns in a three-column
   * section, the path boxes as Custom Cards. Only boxes the live page shows.
   */
  private function homePanelParts(int $nid): array {
    try {
      $panels = D7Context::homePanels($nid);
    }
    catch (\Exception) {
      return [];
    }
    if (!$panels) {
      return [];
    }
    // The live page holds the theme's button and the boxes it shows.
    try {
      D7Context::liveBlockIds($nid);
    }
    catch (\Exception) {
    }
    $live = D7Context::homeLive(D7Context::liveHtml($nid));
    // Michael (hub note, 2026-12-15, funding.yale.edu): D7's mission panel
    // had a world map behind it, set in the site's own CSS. It comes over as
    // the image of a Content Spotlight, map on the right.
    if ($live !== NULL && ($media = $this->panelBackgroundMedia((string) D7Context::liveHtml($nid), 'front_mission'))) {
      $live['mission_media'] = (string) $media->id();
    }
    return self::homePanelPlan($panels, $live, fn(string $m) => $this->report($m));
  }

  /**
   * The background image the live D7 CSS gives #$id, as media, or NULL.
   *
   * The image is cropped to its picture: D7 faded a wide strip to white, and
   * the spotlight's crop would otherwise show only the white part.
   */
  private function panelBackgroundMedia(string $html, string $id): ?object {
    $host = (string) \Drupal::state()->get('ys_migrate_spike.host', '');
    if ($html === '' || $host === '' || !preg_match_all('#<link[^>]+href="([^"]+\.css[^"]*)"#i', $html, $m)) {
      return NULL;
    }
    $url = NULL;
    foreach ($m[1] as $css) {
      $css = html_entity_decode($css);
      $css = str_starts_with($css, '//') ? 'https:' . $css : (str_starts_with($css, '/') ? "https://$host$css" : $css);
      if (strtolower((string) parse_url($css, PHP_URL_HOST)) !== strtolower($host)) {
        continue;
      }
      try {
        $body = (string) \Drupal::httpClient()->get($css, ['timeout' => 20, 'headers' => ['User-Agent' => 'YaleSites D7 migration POC (read-only)']])->getBody();
      }
      catch (\Exception) {
        continue;
      }
      if (preg_match('/#' . preg_quote($id, '/') . '\s*\{[^}]*background(?:-image)?\s*:[^;}]*url\(\s*[\'"]?([^\'")]+)/i', $body, $u)) {
        $url = str_starts_with($u[1], '/') ? "https://$host{$u[1]}" : $u[1];
        break;
      }
    }
    if (!$url) {
      return NULL;
    }
    try {
      $bytes = (string) \Drupal::httpClient()->get($url, ['timeout' => 30, 'headers' => ['User-Agent' => 'YaleSites D7 migration POC (read-only)']])->getBody();
    }
    catch (\Exception) {
      $this->report("Homepage panel background image could not be fetched: $url");
      return NULL;
    }
    $img = @imagecreatefromstring($bytes);
    if (!$img) {
      return NULL;
    }
    if (!imageistruecolor($img)) {
      imagepalettetotruecolor($img);
    }
    imagealphablending($img, FALSE);
    imagesavealpha($img, TRUE);
    $box = self::inkBox($img);
    if ($box) {
      $crop = imagecrop($img, ['x' => $box[0], 'y' => $box[1], 'width' => $box[2], 'height' => $box[3]]);
      if ($crop) {
        imagealphablending($crop, FALSE);
        imagesavealpha($crop, TRUE);
        ob_start();
        imagepng($crop);
        $bytes = (string) ob_get_clean();
      }
    }
    $name = preg_replace('/\.[a-z0-9]+$/i', '', basename((string) parse_url($url, PHP_URL_PATH))) . '.png';
    $staged = 'public://d7_source/inline/' . $name;
    $dir = dirname($staged);
    \Drupal::service('file_system')->prepareDirectory($dir, FileSystemInterface::CREATE_DIRECTORY);
    file_put_contents($staged, $bytes);
    $this->report("Homepage panel background image (from the D7 site's CSS) became the spotlight image, cropped to its picture: " . basename($url));
    return $this->mediaForSrc('/sites/default/files/inline/' . $name, '');
  }

  /**
   * The x, y, width, height of an image's non-white part, or NULL.
   */
  public static function inkBox(\GdImage $img): ?array {
    $w = imagesx($img);
    $h = imagesy($img);
    [$x0, $y0, $x1, $y1] = [$w, $h, -1, -1];
    for ($y = 0; $y < $h; $y += 2) {
      for ($x = 0; $x < $w; $x += 2) {
        $c = imagecolorsforindex($img, imagecolorat($img, $x, $y));
        // Seen over white: D7's map is a faint, half-transparent picture.
        $clear = $c['alpha'] / 127;
        if (min($c['red'], $c['green'], $c['blue']) * (1 - $clear) + 255 * $clear < 250) {
          $x0 = min($x0, $x);
          $y0 = min($y0, $y);
          $x1 = max($x1, $x);
          $y1 = max($y1, $y);
        }
      }
    }
    if ($x1 < 0 || ($x1 - $x0) < 40) {
      return NULL;
    }
    return [$x0, $y0, $x1 - $x0 + 1, $y1 - $y0 + 1];
  }

  /**
   * Parts for homePanels() output; $live is homeLive() or NULL.
   */
  public static function homePanelPlan(array $panels, ?array $live, ?callable $report = NULL): array {
    $report ??= static function (string $m): void {};
    $plain = static fn(string $s): string => self::trimSpace(html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5));
    $parts = [];
    $title = $plain((string) $panels['mission']['title']);
    $body = trim((string) $panels['mission']['body']);
    if ($title !== '' || $body !== '') {
      $html = ($title !== '' ? '<h2>' . htmlspecialchars($title, ENT_NOQUOTES) . '</h2>' : '') . $body;
      $inner = [['type' => 'text', 'html' => $html]];
      if (!empty($live['mission_media'])) {
        // Hub note (2026-12-15): the D7 map behind the mission sits on the
        // right of a Content Spotlight inside the gray section.
        $inner = [[
          'type' => 'spotlight',
          'position' => 'right',
          'heading' => $title,
          'html' => $body,
          'links' => !empty($live['button']) ? [['href' => $live['button']['href'], 'title' => $live['button']['title']]] : [],
          'media_id' => $live['mission_media'],
          'src' => '',
          'alt' => '',
        ],
        ];
        $report('Homepage mission became a Content Spotlight with the D7 map image on the right');
      }
      elseif (!empty($live['button'])) {
        $inner[] = ['type' => 'button', 'href' => $live['button']['href'], 'title' => $live['button']['title']];
      }
      elseif ($live === NULL) {
        $report('Homepage mission button not carried over: the live D7 page could not be read');
      }
      // D7 draws the mission on a light gray panel.
      // Section Theme "two" is the theme's Gray 100 (SECTION_THEME_SLOTS).
      $parts[] = ['type' => 'band', 'color' => '#f2f2f2', 'theme' => 'two', 'parts' => $inner];
      $report('Homepage mission statement became a gray section' . (!empty($live['button']) ? ' with its button ("' . $live['button']['title'] . '")' : ''));
    }
    $cells = [];
    foreach ($panels['columns'] as $c) {
      $html = '';
      if ($plain($c['title']) !== '') {
        $html .= '<h3>' . htmlspecialchars($plain($c['title']), ENT_NOQUOTES) . '</h3>';
      }
      if ($plain($c['subtitle']) !== '') {
        $html .= '<p><em>' . htmlspecialchars($plain($c['subtitle']), ENT_NOQUOTES) . '</em></p>';
      }
      if ($plain($c['text']) !== '') {
        $html .= '<p>' . htmlspecialchars($plain($c['text']), ENT_NOQUOTES) . '</p>';
      }
      $href = preg_replace('#^https?://[^/]+(?=/)#i', '', trim((string) $c['link']));
      if ($href !== '') {
        $html .= '<p><a href="' . htmlspecialchars($href, ENT_QUOTES) . '">Learn More</a></p>';
      }
      $cells[] = [['type' => 'text', 'html' => $html]];
    }
    if (count($cells) >= 2) {
      $parts[] = ['type' => 'columns', 'cells' => $cells];
      $report(sprintf('Homepage icon columns became a %d-column section (their icons were left out)', count($cells)));
    }
    elseif ($cells) {
      $parts[] = $cells[0][0];
    }
    $cards = $panels['cards'];
    if ($live !== NULL) {
      $cards = array_slice($cards, 0, (int) $live['cards']);
    }
    if ($cards) {
      $parts[] = [
        'type' => 'cards',
        'cards' => array_map(static fn($c) => [
          'heading' => $plain((string) $c['title']),
          'text' => $plain((string) $c['teaser']),
          'href' => (string) $c['alias'],
          'title' => 'Learn more',
          'fid' => (string) $c['fid'],
        ] + (!empty($c['src']) ? ['img' => ['src' => (string) $c['src'], 'alt' => '']] : []), $cards),
      ];
      $report(sprintf('Homepage path boxes became Custom Cards (%d)', count($cards)));
    }
    return $parts;
  }

  /**
   * The yale.edu homepage photo callout as a Content Spotlight part.
   *
   * Michael (chat, 2026-12-14, yale.edu "Making a difference for America"):
   * label, heading, sentence and button beside a photo become a Content
   * Spotlight, photo on the right, the label as its overline.
   */
  private function exploreGridParts(): array {
    $tiles = D7Context::exploreTiles(9);
    if (!$tiles) {
      return [];
    }
    $items = [];
    foreach ($tiles as $t) {
      $href = preg_replace('#^https?://(www\.)?yale\.edu(?=/|$)#i', '', trim((string) $t['href'])) ?: '/';
      $items[] = [
        'heading' => trim(html_entity_decode((string) $t['title'], ENT_QUOTES | ENT_HTML5)),
        'text' => self::trimSpace(html_entity_decode(strip_tags((string) $t['text']), ENT_QUOTES | ENT_HTML5)),
        'href' => $href,
        'title' => self::trimSpace((string) $t['link_text']) ?: 'Learn more',
        'fid' => (string) $t['fid'],
      ];
    }
    $this->report(sprintf('Homepage "closer look" grid: D7 drew 9 tiles at random from its explore items; the Tiles block holds a fixed 9, the newest of each topic in turn (%s). The topic filter, shuffle and the tiles\' small labels were left out.', implode(', ', array_map(static fn($t) => $t['title'], $tiles))));
    return [
      // The grid's heading lives in the D7 theme, not in content.
      ['type' => 'text', 'html' => '<p><strong>The parts that make Yale whole</strong></p><h2>A closer look for the curious</h2>'],
      ['type' => 'tiles', 'tiles' => $items],
    ];
  }

  /**
   * Top-level section parts swapped for the parts they build.
   *
   * Michael (chat, 2026-12-14, yale.edu Leadership & Organization: "people
   * should be profiles", the core people-list rule): a run of sections that
   * are people (sectionProfile()) is a Profile list of their Profiles. Each
   * joins an affiliation term named for the heading above the run, and the
   * list filters on it, one list per group like a people list page.
   */
  private function expandSections(array $parts, string $page_title = ''): array {
    $out = [];
    $heading = '';
    $run = [];
    $listed = [];
    $flush = function () use (&$out, &$run, &$heading, &$listed, $page_title): void {
      if (!$run) {
        return;
      }
      // One group per heading on this page: the page's title keeps two pages'
      // "University Cabinet" (or two unheaded lists) from sharing a term.
      $page = trim(html_entity_decode(strip_tags($page_title), ENT_QUOTES | ENT_HTML5));
      $group = $heading !== '' ? ($page !== '' ? "$page: $heading" : $heading) : ($page !== '' ? $page : 'People');
      $tid = $this->term('affiliation', mb_substr($group, 0, 255));
      $nodes = $this->entityTypeManager->getStorage('node');
      $photos = 0;
      foreach ($nodes->loadMultiple($run) as $profile) {
        $have = array_column($profile->get('field_affiliation')->getValue(), 'target_id');
        if (!in_array($tid, $have)) {
          $profile->get('field_affiliation')->appendItem(['target_id' => $tid]);
          $profile->save();
        }
        $photos += $profile->hasField('field_media') && !$profile->get('field_media')->isEmpty() ? 1 : 0;
      }
      $mode = $photos * 2 >= count($run) ? 'card' : 'list_item';
      // The list filters on the group, so a later run under the same heading
      // (after a non-person entry) is already in it: no second list.
      if (isset($listed[$tid])) {
        $this->report(sprintf('yale.edu people sections under "%s": %d more joined the same Profile list', $group, count($run)));
        $run = [];
        return;
      }
      $listed[$tid] = TRUE;
      $out[] = ['type' => 'list', 'bundle' => 'profiles', 'heading' => '', 'filter' => $tid . ':' . $mode, 'delta' => '', 'limit' => 0, 'more' => NULL];
      $this->report(sprintf('yale.edu people sections under "%s": %d linked to their Profiles, shown as a Profile list (affiliation "%s")', $group, count($run), $group));
      $run = [];
    };
    $note_heading = static function (array $p) use (&$heading): void {
      if (($p['type'] ?? '') === 'text' && preg_match_all('#<h[23][^>]*>(.*?)</h[23]>#is', (string) $p['html'], $m)) {
        $heading = trim(html_entity_decode(strip_tags(end($m[1])), ENT_QUOTES | ENT_HTML5));
      }
    };
    foreach ($parts as $p) {
      if (($p['type'] ?? '') === 'section' && ($pid = $this->sectionProfile((int) $p['nid']))) {
        $run[] = $pid;
        continue;
      }
      $flush();
      if (($p['type'] ?? '') === 'section') {
        foreach ($this->sectionParts((int) $p['nid']) as $q) {
          $note_heading($q);
          $out[] = $q;
        }
        continue;
      }
      $note_heading($p);
      $out[] = $p;
    }
    $flush();
    return $out;
  }

  /**
   * The YaleSites Profile id a yale.edu people section stands for, or NULL.
   *
   * A related links section whose "View Biography" link is a D7 person
   * page (core rule: D7 person pages are Profiles), or a person node picked
   * directly. Its other links (an office) are left out, logged.
   */
  private function sectionProfile(int $d7_nid): ?int {
    try {
      $person = D7Context::sectionPerson($d7_nid);
      if ($person === NULL) {
        return NULL;
      }
      $pid = $person['person'] ? \Drupal::database()->query('SELECT destid1 FROM {migrate_map_spike_person_nodes} WHERE sourceid1 = :n', [':n' => $person['person']])->fetchField() : NULL;
      if (!$pid) {
        // Their biography lives elsewhere (a school's site): a Profile that
        // links out to it, the core people-list rule for a list entry.
        $e = ['name' => $person['title'], 'title' => $person['position'], 'link' => $person['bio_link']];
        $profile = $this->existingProfile($e);
        if (!$profile) {
          $fields = self::personFields($e) + ['type' => 'profile', 'status' => 1, 'moderation_state' => 'published', 'uid' => 1];
          if ($person['fid'] !== '' && ($media_id = $this->migratedMediaId($person['fid']))) {
            $fields['field_media'] = ['target_id' => $media_id];
          }
          $profile = $this->entityTypeManager->getStorage('node')->create($fields);
          $profile->set('layout_builder__layout', $this->bundleSections('profile', []));
          $profile->save();
          $this->report(sprintf('yale.edu people section "%s": new Profile, linking out to their biography', $person['title']));
        }
        $pid = $profile->id();
      }
    }
    catch (\Exception $e) {
      $this->report("yale.edu people section $d7_nid not linked to a Profile: " . mb_substr($e->getMessage(), 0, 100));
      return NULL;
    }
    if (!$pid) {
      return NULL;
    }
    foreach ($person['other_links'] as $l) {
      $this->report(sprintf('yale.edu people section "%s": link "%s" left out (the Profile holds the person)', $person['title'], $l));
    }
    return (int) $pid;
  }

  /**
   * A yale.edu section node as YaleSites parts.
   *
   * Michael (chat, 2026-12-14, yale.edu): custom-site rule.
   * - related links (wide, compact, full, sidebar): Quick Links (heading,
   *   text, links, image). One whose "View Biography" link is a D7 person
   *   page is that person's Profile instead (expandSections()). A body with its own layout (stat columns, tables,
   *   images) goes through the body rules instead, then the links.
   * - yale_facts: Facts (heading, text plus footnote, number and label per
   *   fact, background image), then its link as a button.
   * - bold_visual_callout: Callout over the image (heading, text, link).
   * - text_callout: Callout; its heading is the body's first heading.
   * - callout_pair: Custom Cards (live, its pairs are image-on-top cards).
   * - card_pair: Tiles (live, its pairs are text over the image); the small
   *   label over each title is left out.
   * - announcement: Callout (its label is the heading, its title the text).
   * - accordion: Accordion.
   * - text_region and anything else: the body through the body rules.
   * Titles show as headings only where the theme printed them
   * (D7Context::SECTION_TITLED).
   */
  private function sectionParts(int $d7_nid): array {
    try {
      $s = D7Context::sectionComponent($d7_nid);
    }
    catch (\Exception $e) {
      $this->report("yale.edu section $d7_nid not read: " . mb_substr($e->getMessage(), 0, 100));
      return [];
    }
    if (!$s) {
      return [];
    }
    $own = static fn(string $href): string => preg_replace('#^https?://(www\.)?yale\.edu(?=/|$)#i', '', trim($href)) ?: '/';
    $title = trim(html_entity_decode($s['title'], ENT_QUOTES | ENT_HTML5));
    $heading = in_array($s['type'], D7Context::SECTION_TITLED, TRUE) ? $title : '';
    $body = trim($s['body']);
    if ($body !== '' && !preg_match('/^\s*</', $body)) {
      $body = '<p>' . $body . '</p>';
    }
    $media = $s['image'] ? $this->migratedMediaId($s['image']['fid']) : NULL;
    $links = array_map(static fn($l) => ['href' => $own($l['href']), 'title' => $l['title'] ?: 'Learn more'], $s['links']);
    if ($s['link']) {
      $links[] = ['href' => $own($s['link']['href']), 'title' => $s['link']['title'] ?: 'Learn more'];
    }
    $heading_part = $heading !== '' ? [['type' => 'text', 'html' => '<h2>' . htmlspecialchars($heading, ENT_NOQUOTES) . '</h2>']] : [];
    $body_parts = fn(): array => $body !== '' ? self::splitHtml($body, $this->destDir()) : [];
    $laid_out = (bool) preg_match('/<(table|img|iframe)\b|class="div\d?ColTable/i', $body);
    $note = fn(string $what) => $this->report(sprintf('yale.edu section "%s" (%s) became %s', $title, $s['type'], $what));

    switch ($s['type']) {
      case 'related_links':
      case 'related_links_wide':
      case 'related_links_compact':
      case 'related_links_sidebar':
        if ($laid_out || (!$links && !$media)) {
          $note('its body, through the body rules' . ($links ? ', then a Quick Links of its links' : ''));
          return array_merge($heading_part, $body_parts(), $links ? [['type' => 'quick_links', 'heading' => '', 'html' => '', 'links' => $links, 'media_id' => NULL]] : []);
        }
        $note('a Quick Links block');
        return [['type' => 'quick_links', 'heading' => $heading, 'html' => $body, 'links' => $links, 'media_id' => $media]];

      case 'yale_facts':
        $facts = array_values(array_filter($s['items'], static fn($i) => $i['number'] !== '' || $i['label'] !== ''));
        $text = $body . ($s['footnote'] !== '' ? '<p><small>' . strip_tags($s['footnote'], '<em><strong><a>') . '</small></p>' : '');
        $note('a Facts block (' . count($facts) . ' facts)');
        $parts = [[
          'type' => 'facts',
          'heading' => $heading,
          'html' => $text,
          'items' => array_map(static fn($i) => ['number' => strip_tags($i['number']), 'label' => strip_tags($i['label'])], $facts),
          'media_id' => $media,
        ],
        ];
        foreach ($links as $l) {
          $parts[] = ['type' => 'button', 'href' => $l['href'], 'title' => $l['title']];
        }
        return $parts;

      case 'bold_visual_callout':
      case 'text_callout':
        $item_heading = $heading;
        if ($s['type'] === 'text_callout' && preg_match('#<h[2-4][^>]*>(.*?)</h[2-4]>#is', $body, $hm)) {
          $item_heading = trim(html_entity_decode(strip_tags($hm[1]), ENT_QUOTES | ENT_HTML5));
          $body = str_replace($hm[0], '', $body);
        }
        $first = $links[0] ?? ['href' => '', 'title' => ''];
        $note('a Callout' . ($media ? ' over its image' : ''));
        if (count($links) > 1) {
          $this->report(sprintf('yale.edu section "%s": a Callout holds one link; %d more left out', $title, count($links) - 1));
        }
        return [[
          'type' => 'callout',
          'items' => [['heading' => $item_heading, 'html' => $body, 'href' => $first['href'], 'title' => $first['title']]],
          'media_id' => $s['type'] === 'bold_visual_callout' ? $media : NULL,
        ],
        ];

      case 'callout_pair':
        $note('Custom Cards (' . count($s['items']) . ')');
        return [[
          'type' => 'cards',
          'cards' => array_map(static fn($i) => [
            'heading' => html_entity_decode(strip_tags($i['title']), ENT_QUOTES | ENT_HTML5),
            'text' => self::trimSpace(html_entity_decode(strip_tags($i['text']), ENT_QUOTES | ENT_HTML5)),
            'href' => $own($i['href']),
            'title' => 'Learn more',
            'fid' => (string) $i['fid'],
          ], $s['items']),
        ],
        ];

      case 'card_pair':
        $note('Tiles (' . count($s['items']) . ')' . (array_filter(array_column($s['items'], 'context')) ? '; the small label over each title was left out' : ''));
        return [[
          'type' => 'tiles',
          'tiles' => array_map(static fn($i) => [
            'heading' => html_entity_decode(strip_tags($i['title']), ENT_QUOTES | ENT_HTML5),
            'text' => self::trimSpace(html_entity_decode(strip_tags($i['text']), ENT_QUOTES | ENT_HTML5)),
            'href' => $own($i['href']),
            'title' => 'Learn more',
            'fid' => (string) $i['fid'],
          ], $s['items']),
        ],
        ];

      case 'announcement':
        $first = $links[0] ?? ['href' => '', 'title' => ''];
        $label = trim(html_entity_decode(strip_tags((string) D7Context::db()->query("SELECT field_context_value FROM {field_data_field_context} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0", [':n' => $d7_nid])->fetchField()), ENT_QUOTES | ENT_HTML5));
        $note('a Callout');
        return [[
          'type' => 'callout',
          'items' => [['heading' => $label, 'html' => '<p>' . htmlspecialchars($title, ENT_NOQUOTES) . '</p>' . $body, 'href' => $first['href'], 'title' => $first['title']]],
          'media_id' => NULL,
        ],
        ];

      case 'accordion':
        $note('an Accordion (' . count($s['items']) . ' panes)');
        return array_merge($body_parts(), [[
          'type' => 'accordion',
          'items' => array_map(static fn($i) => ['heading' => html_entity_decode(strip_tags($i['title']), ENT_QUOTES | ENT_HTML5), 'html' => $i['text']], $s['items']),
        ],
        ]);

      case 'text_region':
        return $body_parts();
    }
    $this->report(sprintf('yale.edu section "%s" (%s) has no rule yet: its title and body came over as text', $title, $s['type']));
    return array_merge([['type' => 'text', 'html' => '<h2>' . htmlspecialchars($title, ENT_NOQUOTES) . '</h2>']], $body_parts());
  }

  private function imageCalloutPart(int $d7_nid): ?array {
    $c = D7Context::imageCallout($d7_nid);
    $media_id = $c ? $this->migratedMediaId((string) $c['fid']) : NULL;
    if (!$c || !$media_id) {
      return NULL;
    }
    $html = trim($c['text']);
    if ($html !== '' && !preg_match('/^\s*</', $html)) {
      $html = '<p>' . $html . '</p>';
    }
    // Links to the site's own pages stay on the new site.
    $links = array_map(static function ($l) {
      $l['href'] = preg_replace('#^https?://(www\.)?yale\.edu(?=/|$)#i', '', $l['href']) ?: '/';
      return $l;
    }, $c['links']);
    return [
      'type' => 'spotlight',
      // yale.edu draws the photo on the right, the words in a box on the left.
      'position' => 'right',
      'heading' => $c['title'],
      'overline' => $c['label'],
      'html' => $html,
      'links' => $links,
      'media_id' => $media_id,
      'src' => '',
      'alt' => (string) $c['alt'],
    ];
  }

  /**
   * The yale.edu Yale News section: posts that link out, in a 50/50.
   *
   * Michael (chat, 2026-12-14, yale.edu): each story is a Post whose
   * external source is the story, in a "Yale News" post category. The
   * section is the D7 heading, then a 50/50: a post card of the lead story
   * on the left, a post list of the next four on the right (skipping the
   * lead), and a "More from Yale News" button. D7's topic dropdown is
   * left out (logged). Posts sort newest first with ties broken newest
   * node first, so the lead story is created last to stay on top.
   */
  private function newsSectionParts(int $d7_nid, string $heading): array {
    $stories = D7Context::newsStories($d7_nid);
    if (!$stories) {
      $this->report("Homepage news section \"$heading\" has no stories: left out");
      return [];
    }
    $tid = $this->term('post_category', 'Yale News');
    $made = 0;
    foreach (array_reverse($stories) as $story) {
      $fields = [
        'type' => 'post',
        'title' => mb_substr($story['title'] !== '' ? $story['title'] : $story['url'], 0, 250),
        'field_publish_date' => $story['date'],
        'field_external_source' => ['uri' => $story['url']],
        'field_category' => [['target_id' => $tid]],
        'status' => 1,
        'moderation_state' => 'published',
        'uid' => 1,
      ];
      if (!empty($story['fid']) && ($media_id = $this->migratedMediaId((string) $story['fid']))) {
        $fields['field_teaser_media'] = ['target_id' => $media_id];
      }
      try {
        $node = $this->entityTypeManager->getStorage('node')->create($fields);
        $node->set('layout_builder__layout', $this->bundleSections('post', []));
        $node->save();
        $made++;
      }
      catch (\Throwable $t) {
        $this->report('Yale News story not saved as a post (' . mb_substr($t->getMessage(), 0, 80) . '): ' . $story['title']);
      }
    }
    $this->report(sprintf('Homepage news section "%s": %d stories became posts that link out (post category "Yale News"), shown as a 50/50 (lead card, then a list of the rest). The "Explore more news" topic dropdown was left out.', $heading, $made));
    $rest = count($stories) - 1;
    $right = $rest > 0 ? [[
      // A 50/50 column takes the card or condensed post block, not the list
      // (first build, Dec 14: the list moved out under the section).
      'type' => 'list',
      'bundle' => 'post_list',
      'heading' => '',
      'filter' => (string) $tid,
      'slot' => 'condensed',
      'delta' => '',
      'limit' => $rest,
      'offset' => 1,
      'more' => ['href' => 'https://news.yale.edu/', 'text' => 'More from Yale News'],
    ],
    ] : [];
    return [
      ['type' => 'text', 'html' => '<h2>' . htmlspecialchars($heading, ENT_NOQUOTES) . '</h2>'],
      [
        'type' => 'columns',
        'cells' => [
        [['type' => 'list', 'bundle' => 'post_list', 'heading' => '', 'filter' => (string) $tid, 'delta' => '', 'limit' => 1, 'more' => NULL]],
          $right,
        ],
      ],
    ];
  }

  public static function footerLogos(string $html, string $own_host = '', ?callable $measure = NULL): array {
    $none = ['logos' => [], 'yale' => 0, 'html' => $html];
    if (!preg_match('/<img\b/i', $html)) {
      return $none;
    }
    $doc = new \DOMDocument();
    libxml_use_internal_errors(TRUE);
    $doc->loadHTML('<?xml encoding="utf-8"?><div id="spike-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $xp = new \DOMXPath($doc);
    $logos = [];
    $yale = 0;
    foreach (iterator_to_array($xp->query('//*[@id="spike-root"]//p[.//img] | //*[@id="spike-root"]/div[.//img]')) as $p) {
      if (!$p->parentNode || trim(preg_replace('/[\s\x{00a0}|\x{00b7}]+/u', '', $p->textContent)) !== '' || $xp->query('.//*[not(self::img or self::a or self::span or self::br or self::strong or self::em)]', $p)->length) {
        continue;
      }
      $found = [];
      foreach ($xp->query('.//img', $p) as $img) {
        $src = (string) $img->getAttribute('src');
        $alt = trim((string) $img->getAttribute('alt'));
        $link = $xp->query('ancestor::a[1]', $img)->item(0);
        $href = $link ? trim((string) $link->getAttribute('href')) : '';
        preg_match_all('/(?:^|[\s;])(width|height)\s*[:=]\s*"?(\d+)/i', $img->getAttribute('style') . ' width=' . $img->getAttribute('width') . ' height=' . $img->getAttribute('height'), $dims, PREG_SET_ORDER);
        $size = $dims ? max(array_map(static fn($d) => (int) $d[2], $dims)) : 0;
        if (self::isSocialLink($href) || preg_match('/^(facebook|fb|twitter|x|instagram|insta|ig|linkedin|youtube|yt|flickr|tiktok|pinterest|vimeo|threads|bluesky|mastodon|snapchat|tumblr|social)([_\-\s]?(icon|logo|link|button|square|circle|round|white|black|blue|color|\d+))*$/i', pathinfo(rawurldecode(basename((string) parse_url($src, PHP_URL_PATH))), PATHINFO_FILENAME))) {
          continue 2;
        }
        $named = (bool) preg_match('/\blogos?\b|[_\-]logos?\b|\blogos?[_\-]/i', rawurldecode(basename((string) parse_url($src, PHP_URL_PATH))) . ' ' . $alt);
        if (!$named && !($size > 0 && $size <= 200 && $href !== '' && self::isExternal($href, $own_host))) {
          continue 2;
        }
        $own = preg_match('#^(https?:)?//(www\.)?yale\.edu/?$#i', $href) || preg_match('/yale[_ -]?(univ|university|logo|wordmark)/i', rawurldecode(basename((string) parse_url($src, PHP_URL_PATH))) . ' ' . $alt);
        if (!$own) {
          $wh = [0, 0];
          foreach ($dims as $d) {
            $wh[strtolower($d[1]) === 'width' ? 0 : 1] = $wh[strtolower($d[1]) === 'width' ? 0 : 1] ?: (int) $d[2];
          }
          if ((!$wh[0] || !$wh[1]) && $measure && ($real = $measure($src))) {
            $wh = [(int) $real[0], (int) $real[1]];
          }
          if (!$wh[0] || !$wh[1] || $wh[0] / $wh[1] > 1.5 || $wh[0] / $wh[1] < 2 / 3) {
            continue 2;
          }
        }
        $found[] = $own ? NULL : ['src' => $src, 'alt' => $alt, 'url' => $href];
      }
      if (!$found) {
        continue;
      }
      $yale += count(array_filter($found, 'is_null'));
      $logos = array_merge($logos, array_values(array_filter($found)));
      $p->parentNode->removeChild($p);
    }
    if (!$logos && !$yale) {
      return $none;
    }
    $root = $doc->getElementById('spike-root');
    $out = '';
    foreach ($root->childNodes as $child) {
      $out .= $doc->saveHTML($child);
    }
    $rest = preg_replace('#<hr\b[^>]*>|<p\b[^>]*>(\s|&nbsp;|\x{00a0})*</p>#iu', '', $out);
    return ['logos' => $logos, 'yale' => $yale, 'html' => trim(strip_tags($rest, '<img><iframe><video><audio><object><embed><table><form>')) === '' ? '' : $out];
  }

  /**
   * Long footer text as contact text plus link columns.
   *
   * Batch-2 calls board (Michael, 2026-10-29, EEB): a list of links in the
   * footer text (a <ul> of links, or a heading or bold label followed by
   * links) moves to a footer link column; the address, phone and email stay
   * as the footer text. A list with more links than a column holds stays in
   * the text, so nothing is dropped. Email and phone links are contact
   * details, never a column.
   *
   * @param string $html
   *   One footer text.
   * @param int $max_columns
   *   Free link columns (the mega footer has 2).
   * @param int $max_links
   *   Links a column holds (4 in the footer settings form).
   *
   * @return array
   *   'text' (the HTML left) and 'columns' (each heading and links of
   *   link_url and link_title, in order).
   */
  public static function footerSplit(string $html, int $max_columns = 2, int $max_links = 4): array {
    $result = ['text' => $html, 'columns' => []];
    if ($max_columns < 1 || !preg_match('/<a\b/i', $html)) {
      return $result;
    }
    $doc = new \DOMDocument();
    libxml_use_internal_errors(TRUE);
    $doc->loadHTML('<?xml encoding="utf-8"?><div id="spike-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $root = $doc->getElementById('spike-root');
    $clean = static fn(string $t): string => self::trimSpace(preg_replace('/\s+/u', ' ', $t));
    // Only links, separated by line breaks, bars or dots: the links, else NULL.
    $links_of = static function (\DOMNode $el) use ($clean): ?array {
      $links = [];
      $rest = '';
      foreach ($el->childNodes as $c) {
        if ($c->nodeName === 'li') {
          if ($c->getElementsByTagName('a')->length !== 1 || $clean($c->textContent) !== $clean($c->getElementsByTagName('a')->item(0)->textContent)) {
            return NULL;
          }
          $c = $c->getElementsByTagName('a')->item(0);
        }
        if ($c->nodeName === 'a') {
          $href = trim((string) $c->getAttribute('href'));
          if ($href === '' || preg_match('#^(mailto|tel):#i', $href) || $clean($c->textContent) === '') {
            return NULL;
          }
          $links[] = ['link_url' => $href, 'link_title' => $clean($c->textContent)];
        }
        elseif ($c->nodeName !== 'br') {
          $rest .= $c->textContent;
        }
      }
      return count($links) >= 2 && preg_match('/^[\s\x{00a0}|\x{00b7}\x{2022},;-]*$/u', $rest) ? $links : NULL;
    };
    // A heading or a paragraph that is all bold: its words, else NULL.
    $label_of = static function (?\DOMNode $el) use ($clean): ?string {
      if (!$el || !in_array($el->nodeName, ['h2', 'h3', 'h4', 'h5', 'h6', 'p'], TRUE)) {
        return NULL;
      }
      $text = $clean($el->textContent);
      if ($text === '' || mb_strlen($text) > 60 || $el->getElementsByTagName('a')->length) {
        return NULL;
      }
      if ($el->nodeName === 'p') {
        $bold = '';
        foreach ($el->childNodes as $c) {
          if (in_array($c->nodeName, ['strong', 'b'], TRUE)) {
            $bold .= $c->textContent;
          }
          elseif ($c->nodeName !== 'br' && $clean($c->textContent) !== '') {
            return NULL;
          }
        }
        if ($clean($bold) !== $text) {
          return NULL;
        }
      }
      return rtrim($text, ': ');
    };
    $kids = [];
    foreach ($root->childNodes as $c) {
      if ($c->nodeType === XML_ELEMENT_NODE) {
        $kids[] = $c;
      }
    }
    foreach ($kids as $i => $el) {
      if (count($result['columns']) >= $max_columns || !$el->parentNode) {
        continue;
      }
      $heading = NULL;
      $links = NULL;
      $drop = [$el];
      if (in_array($el->nodeName, ['ul', 'ol', 'p'], TRUE) && ($links = $links_of($el))) {
        $prev = $kids[$i - 1] ?? NULL;
        if ($prev && $prev->parentNode && ($heading = $label_of($prev)) !== NULL) {
          $drop[] = $prev;
        }
      }
      // A paragraph led by a bold label and a line break, then only links.
      elseif ($el->nodeName === 'p' && $el->firstChild && in_array($el->firstChild->nodeName, ['strong', 'b'], TRUE) && !$el->firstChild->getElementsByTagName('a')->length) {
        $label = $el->firstChild;
        $el->removeChild($label);
        $links = $links_of($el);
        $el->insertBefore($label, $el->firstChild);
        $heading = $links ? rtrim($clean($label->textContent), ': ') : NULL;
      }
      if (!$links || count($links) > $max_links) {
        continue;
      }
      $result['columns'][] = ['heading' => (string) $heading, 'links' => $links];
      foreach ($drop as $d) {
        $d->parentNode->removeChild($d);
      }
    }
    if ($result['columns']) {
      $result['text'] = '';
      foreach ($root->childNodes as $c) {
        $result['text'] .= $doc->saveHTML($c);
      }
      $result['text'] = trim($result['text']);
    }
    return $result;
  }

  /**
   * Long footer text, trimmed: a repeated address goes, role emails move.
   *
   * Open-calls board (Michael, 2026-10-29, eeb-footer-trim): extends
   * footerSplit(). An address shown twice in the footer text (compared with
   * spaces and case ignored; a shorter copy that ends a fuller one counts)
   * loses its shorter copy. A line that is a role label and one email
   * ("DUS: name@yale.edu", "Director of Graduate Studies ... email") becomes
   * a mailto footer link in a free link column; with no free column, or past
   * a column's links, it stays in the text.
   *
   * @param string[] $texts
   *   The footer texts, in order.
   * @param int $max_columns
   *   Free link columns.
   * @param int $max_links
   *   Links a column holds.
   *
   * @return array
   *   'texts' (empty ones dropped), 'columns' (0 or 1, as footerSplit()) and
   *   'notes' (one per change, for the run report).
   */
  public static function footerTrim(array $texts, int $max_columns = 2, int $max_links = 4): array {
    $notes = [];
    $clean = static fn(string $h): string => self::trimSpace(preg_replace('/[\s\x{00a0}]+/u', ' ', html_entity_decode(strip_tags($h), ENT_QUOTES | ENT_HTML5)));
    $norm = static fn(string $h): string => mb_strtolower(preg_replace('/[\s\x{00a0}]+/u', '', $clean($h)));
    $sep = '/(\s*(?:\||&middot;|&bull;|\x{00b7}|\x{2022})\s*)/u';
    $zip = '/\b(?:[A-Z]{2}|Connecticut)\.?,?\s+\d{5}(?:-\d{4})?\b/i';
    $label = '/^\s*(?:<(strong|b)>\s*)?[\p{L} ]{1,30}:\s*(?:<\/\1>)?\s*/u';
    // Every paragraph of every text, as lines.
    $paras = static function (array $texts): array {
      $out = [];
      foreach ($texts as $t => $html) {
        preg_match_all('#(<p\b[^>]*>)(.*?)</p>#is', $html, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        foreach ($m as $pm) {
          $out[] = ['t' => $t, 'off' => $pm[0][1], 'len' => strlen($pm[0][0]), 'open' => $pm[1][0], 'lines' => preg_split('#<br\s*/?>#i', $pm[2][0])];
        }
      }
      return $out;
    };
    // Writes changed paragraphs back (last first, so offsets hold).
    $write = static function (array $texts, array $paras, array $changed) use ($clean): array {
      krsort($changed);
      foreach (array_keys($changed) as $i) {
        $p = $paras[$i];
        $lines = array_values(array_filter($p['lines'], static fn($l) => $clean($l) !== '' || preg_match('/<img\b/i', $l)));
        $html = $lines ? $p['open'] . implode('<br />', array_map('trim', $lines)) . '</p>' : '';
        $texts[$p['t']] = substr_replace($texts[$p['t']], $html, $p['off'], $p['len']);
      }
      return $texts;
    };

    // 1. An address shown twice: each copy is the run of lines ending in a
    // ZIP line (or the one segment of a "a | b" line holding the ZIP).
    $ps = $paras($texts);
    $copies = [];
    foreach ($ps as $pi => $p) {
      foreach ($p['lines'] as $li => $line) {
        $segs = preg_split($sep, $line);
        $hit = NULL;
        foreach ($segs as $si => $seg) {
          if (preg_match($zip, $clean($seg))) {
            $hit = $si;
            break;
          }
        }
        if ($hit === NULL) {
          continue;
        }
        $from = $li;
        if (count($segs) > 1) {
          $parts = [$segs[$hit]];
        }
        else {
          while ($from > 0 && $li - $from < 4) {
            $prev = $clean($p['lines'][$from - 1]);
            if ($prev === '' || str_ends_with($prev, ':') || count(preg_split($sep, $p['lines'][$from - 1])) > 1) {
              break;
            }
            $from--;
          }
          $parts = array_slice($p['lines'], $from, $li - $from + 1);
          $hit = NULL;
        }
        $parts[0] = preg_replace($label, '', $parts[0]);
        $copies[] = ['p' => $pi, 'from' => $from, 'to' => $li, 'seg' => $hit, 'norm' => $norm(implode(' ', $parts)), 'text' => $clean(implode(' ', $parts))];
      }
    }
    $drop = [];
    foreach ($copies as $i => $a) {
      // A street number or box before the ZIP: an address, not just a town.
      if (mb_strlen($a['norm']) < 20 || !preg_match('/\d.*[a-z]{2}\.?,?\d{5}/', $a['norm'])) {
        continue;
      }
      foreach ($copies as $j => $b) {
        if ($a['p'] !== $b['p'] && !isset($drop[$j]) && ($a['norm'] === $b['norm'] ? $i > $j : str_ends_with($b['norm'], $a['norm']))) {
          $drop[$i] = TRUE;
          break;
        }
      }
    }
    $changed = [];
    foreach (array_keys($drop) as $i) {
      $c = $copies[$i];
      $lines = &$ps[$c['p']]['lines'];
      if ($c['seg'] !== NULL) {
        // Drop the segment and the separator next to it.
        $bits = preg_split($sep, $lines[$c['to']], -1, PREG_SPLIT_DELIM_CAPTURE);
        $k = 2 * $c['seg'];
        array_splice($bits, $k === count($bits) - 1 ? $k - 1 : $k, 2);
        $lines[$c['to']] = implode('', $bits);
      }
      else {
        // A label line just above ("Mail:") goes with the address it labels.
        $from = $c['from'] > 0 && !isset($lines[$c['to'] + 1]) && preg_match('/^[\p{L} ]{1,30}:$/u', $clean($lines[$c['from'] - 1])) ? $c['from'] - 1 : $c['from'];
        for ($l = $from; $l <= $c['to']; $l++) {
          $lines[$l] = '';
        }
      }
      unset($lines);
      $changed[$c['p']] = TRUE;
      $notes[] = 'Footer text: dropped an address shown twice ("' . $c['text'] . '").';
    }
    $texts = $write($texts, $ps, $changed);

    // 2. Role email lines become footer links, while a column is free.
    $column = ['heading' => '', 'links' => []];
    $role = '/\b(DUS|DGS|Director of (?:Undergraduate|Graduate) Studies)\b/';
    $email = '/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/';
    $ps = $paras($texts);
    $changed = [];
    foreach ($ps as $pi => $p) {
      foreach ($p['lines'] as $li => $line) {
        $text = $clean($line);
        if ($max_columns < 1 || count($column['links']) >= $max_links || mb_strlen($text) > 200 || !preg_match_all($role, $text, $roles)) {
          continue;
        }
        preg_match_all('#<a\b[^>]*\bhref=(["\'])(.*?)\1[^>]*>(.*?)</a>#is', $line, $a, PREG_SET_ORDER);
        $outside = $clean(preg_replace('#<a\b.*?</a>#is', '', $line));
        if (count($a) === 1 && preg_match('#^mailto:\s*(' . trim($email, '/') . ')#i', html_entity_decode(trim($a[0][2])), $to) && !preg_match($email, $outside)) {
          [$url, $shown, $before] = ['mailto:' . $to[1], $clean($a[0][3]), $clean(strstr($line, $a[0][0], TRUE))];
        }
        elseif (!$a && preg_match_all($email, $text, $plain) === 1) {
          [$url, $shown, $before] = ['mailto:' . $plain[0][0], $plain[0][0], trim(strstr($text, $plain[0][0], TRUE))];
        }
        else {
          continue;
        }
        // The person's name: the link's words, or a name between the role
        // and the email; else the email shown.
        $after_role = self::trimSpace(preg_replace('/^.*' . trim($role, '/') . '\s*[:,-]?\s*/s', '', $before), ',:-');
        $name = match (TRUE) {
          !preg_match($email, $shown) && $shown !== '' && mb_strlen($shown) <= 60 => $shown,
          (bool) preg_match('/^(?:(?:Prof|Dr)\.?\s+)?\p{Lu}[\p{L}.\'-]*(?:\s+\p{Lu}[\p{L}.\'-]*){1,3}$/u', $after_role) => $after_role,
          default => $shown,
        };
        $title = implode(' and ', array_unique($roles[1])) . ': ' . $name;
        $column['links'][] = ['link_url' => $url, 'link_title' => $title];
        $ps[$pi]['lines'][$li] = '';
        $changed[$pi] = TRUE;
        $shown_to = preg_match($email, $shown, $sm) && strcasecmp($sm[0], substr($url, 7)) !== 0 ? sprintf(' (its link text says %s but it emails %s)', $sm[0], substr($url, 7)) : '';
        $notes[] = sprintf('Footer text: the line "%s" became the footer link "%s"%s.', $text, $title, $shown_to);
      }
    }
    $texts = $write($texts, $ps, $changed);
    $texts = array_values(array_filter($texts, static fn($t) => $clean($t) !== ''));
    return ['texts' => $texts, 'columns' => $column['links'] ? [$column] : [], 'notes' => $notes];
  }

  /**
   * The site's contact info, short: one address, one phone, one email.
   *
   * Footer-no-contact (Michael, chat, 2026-11-02 evening) replaces
   * footer-short-contact: the migrated footer carries no contact text. The
   * contact details D7 showed in its footer (or in a homepage contact block)
   * become one reusable Text block, "Contact information": its street
   * address (else its postal one), its first phone that isn't a fax, and one
   * email, the first that isn't a person's (no dot, dash or underscore before
   * the @). With only people's emails, none is listed (a roster of them goes
   * to the Contact page). Lines the YaleSites footer already shows
   * (Accessibility at Yale, privacy policy, copyright) never count.
   *
   * @param string[] $texts
   *   The footer texts (and homepage contact blocks), in order.
   *
   * @return array
   *   'text': the Contact information block's HTML ('' for none). 'found':
   *   TRUE when the texts hold an address, a phone or any email. 'kept': the
   *   texts' lines without the platform lines, as one paragraph ('' for
   *   none), for a footer text that holds no contact info. 'roster': the text
   *   without the platform lines when it named two or more people's emails
   *   (for a Contact page), else ''. 'notes': what was left out.
   */
  public static function contactBlock(array $texts): array {
    $clean = static fn(string $h): string => self::trimSpace(preg_replace('/[\s\x{00a0}]+/u', ' ', html_entity_decode(strip_tags($h), ENT_QUOTES | ENT_HTML5)));
    $dupe = '/accessibility at yale|privacy policy|copyright|\x{00a9}|all rights reserved/iu';
    $sep = '/\s*(?:\||&middot;|&bull;|\x{00b7}|\x{2022})\s*/u';
    $zip = '/\b(?:[A-Z]{2}|Connecticut)\.?,?\s+\d{5}(?:-\d{4})?\b/i';
    $street = '/^\d+[\p{L}]?\s+[\p{L} .\']+\b(?:st(?:reet)?|ave(?:nue)?|road|rd|walk|place|pl|drive|dr|way|lane|ln|blvd|boulevard|court|ct)\.?$/iu';
    $building = '/\b(?:hall|lab(?:oratory)?|building|center|centre|house|room|suite|floor|library)\b/i';
    $phone = '/\(?(?<!\d)\d{3}\)?[-.\s)]*\d{3}[-.\s]\d{4}(?!\d)/';
    $email = '/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/';
    $label = '/^[\p{L} ()]{1,40}:\s*/u';

    // Every line of every text (<br> and block ends split lines).
    $lines = [];
    $emails = [];
    foreach ($texts as $html) {
      preg_match_all('#mailto:([^"\'?]+)#i', $html, $m);
      $emails = array_merge($emails, array_map('strtolower', array_map('rawurldecode', $m[1])));
      foreach (preg_split('#<br\s*/?>|</?(?:p|div|h[1-6]|li|ul|ol|tr|td|table|tbody)\b[^>]*>#i', $html) as $raw) {
        $plain = $clean($raw);
        if ($plain !== '' && !preg_match($dupe, $plain)) {
          $lines[] = ['raw' => trim(strip_tags($raw, '<a><strong><em><b><i>')), 'plain' => $plain];
        }
      }
    }
    $dropped_dupes = count($lines) < count(array_filter(array_map($clean, preg_split('#<br\s*/?>|</?(?:p|div|h[1-6]|li)\b[^>]*>#i', implode("\n", $texts)))));
    foreach ($lines as $l) {
      preg_match_all($email, $l['plain'], $m);
      $emails = array_merge($emails, array_map('strtolower', $m[0]));
    }
    $emails = array_values(array_unique($emails));
    $person = array_values(array_filter($emails, static fn($e) => preg_match('/[._-]/', strstr($e, '@', TRUE))));
    $notes = $dropped_dupes ? ['Footer text: left out the accessibility, privacy and copyright lines the YaleSites footer already shows.'] : [];

    // Addresses: a ZIP segment, or a street line, with the street and
    // building lines just before it.
    $segs = [];
    foreach ($lines as $l) {
      foreach (preg_split($sep, $l['plain']) as $s) {
        if (trim($s) !== '') {
          $segs[] = trim($s);
        }
      }
    }
    $addresses = [];
    $used = [];
    foreach ($segs as $i => $s) {
      $bare = preg_replace($label, '', $s);
      if (isset($used[$i]) || !(preg_match($zip, $bare) || preg_match($street, $bare)) || preg_match($email, $s)) {
        continue;
      }
      $parts = [$bare];
      for ($j = $i - 1; $j >= 0 && $i - $j <= 3; $j--) {
        $prev = $segs[$j];
        if (str_ends_with($prev, ':') || preg_match($email, $prev) || preg_match($phone, $prev) || isset($used[$j])
          || !(preg_match('/\d/', $prev) || preg_match($building, $prev))) {
          break;
        }
        array_unshift($parts, preg_replace($label, '', $prev));
        $used[$j] = TRUE;
      }
      // "New Haven, CT 06511" right after its own street line: one address.
      if ($addresses && !preg_match('/\d/', preg_replace($zip, '', $bare)) && $i > 0 && end($addresses)['end'] === $i - 1) {
        $last = array_pop($addresses);
        $parts = array_merge($last['parts'], [$bare]);
      }
      $used[$i] = TRUE;
      $phone_in = preg_match($phone, preg_replace($zip, '', $bare));
      $addresses[] = ['parts' => $phone_in ? array_slice($parts, 0, -1) : $parts, 'end' => $i];
    }
    $addresses = array_values(array_filter($addresses, static fn($a) => $a['parts'] !== []));

    $kept = $lines ? '<p>' . implode('<br />', array_column($lines, 'raw')) . '</p>' : '';
    if (!$lines) {
      return ['text' => '', 'found' => FALSE, 'kept' => '', 'roster' => '', 'notes' => $notes];
    }

    $street_first = array_values(array_filter($addresses, static fn($a) => !preg_match('/\bp\.?\s*o\.?\s*box\b|mail ?code/i', implode(' ', $a['parts']))));
    $address = ($street_first ?: $addresses)[0]['parts'] ?? [];
    $tel = '';
    foreach ($segs as $s) {
      if (!preg_match('/fax/i', $s) && preg_match($phone, preg_replace($zip, '', $s), $pm)) {
        $tel = trim($pm[0]);
        break;
      }
    }
    $generic = array_values(array_diff($emails, $person));
    $mail = $generic[0] ?? '';

    $out = [];
    if ($address) {
      $out[] = '<p>' . implode('<br />', array_map('htmlspecialchars', $address)) . '</p>';
    }
    $contact = array_filter([$tel !== '' ? 'Phone: ' . htmlspecialchars($tel) : '', $mail !== '' ? '<a href="mailto:' . htmlspecialchars($mail) . '">' . htmlspecialchars($mail) . '</a>' : '']);
    if ($contact) {
      $out[] = '<p>' . implode('<br />', $contact) . '</p>';
    }
    $found = $address || $tel !== '' || $emails;
    if ($found) {
      $notes[] = sprintf('Contact information block (footer-no-contact ruling) holds %s; left out %d other line(s).',
        implode(', ', array_filter([$address ? 'the address' : '', $tel !== '' ? 'the phone' : '', $mail !== '' ? $mail : ''])) ?: 'nothing',
        max(0, count($lines) - count($address) - ($tel !== '' ? 1 : 0) - ($mail !== '' ? 1 : 0)));
    }
    $roster = '';
    if (count($person) >= 2) {
      $roster = implode("\n", array_map(static fn($l) => '<p>' . $l['raw'] . '</p>', $lines));
      $notes[] = sprintf('Footer named %d people\'s emails: the full list moved to a Contact page.', count($person));
    }
    return ['text' => implode("\n", $out), 'found' => (bool) $found, 'kept' => $found ? '' : $kept, 'roster' => $roster, 'notes' => $notes];
  }

  /**
   * A Contact page's sections with the Contact information block on top.
   *
   * Footer-no-contact (placement, our read, proposed): the reusable block
   * goes in its own section right under the banner and title sections.
   *
   * @param \Drupal\layout_builder\Section[] $sections
   *   The Contact page's sections.
   * @param string $block_uuid
   *   The reusable block_content's UUID.
   * @param string $component_uuid
   *   A new UUID for the section component.
   *
   * @return \Drupal\layout_builder\Section[]
   *   The sections, the block's section inserted.
   */
  public static function placeContactBlock(array $sections, string $block_uuid, string $component_uuid): array {
    $at = 0;
    foreach (array_values($sections) as $i => $section) {
      if (!in_array($section->getLayoutId(), ['ys_layout_banner', 'ys_layout_page_meta'], TRUE)) {
        break;
      }
      $at = $i + 1;
    }
    $new = new Section('layout_onecol', ['label' => 'Content Section'], [
      new SectionComponent($component_uuid, 'content', [
        'id' => 'block_content:' . $block_uuid,
        'label' => 'Contact information',
        'provider' => 'block_content',
        'label_display' => FALSE,
        'status' => TRUE,
        'info' => '',
        'view_mode' => 'full',
        'context_mapping' => [],
      ]),
    ], ['layout_builder_lock' => ['lock' => []]]);
    $sections = array_values($sections);
    array_splice($sections, $at, 0, [$new]);
    return $sections;
  }

  /**
   * Sections with one more block at the end of the page's main content.
   *
   * Michael (approvals board, 2026-12-19): the FAQ page link on a page that
   * showed FAQs goes where the FAQ list was, under the body: the content
   * region of the last section that has one (not the banner or page meta).
   * A page with none gets a one-column Content Section for it.
   *
   * @param \Drupal\layout_builder\Section[] $sections
   *   The page's layout sections.
   */
  public static function appendToContent(array $sections, SectionComponent $component): array {
    $sections = array_values($sections);
    for ($i = count($sections) - 1; $i >= 0; $i--) {
      if (in_array($sections[$i]->getLayoutId(), ['ys_layout_banner', 'ys_layout_page_meta'], TRUE)) {
        continue;
      }
      $regions = array_map(static fn($c) => $c->getRegion(), $sections[$i]->getComponents());
      if (in_array('content', $regions, TRUE) || in_array($sections[$i]->getLayoutId(), ['layout_onecol', 'ys_layout_two_column', 'ys_layout_two_column_30_70'], TRUE)) {
        $sections[$i] = clone $sections[$i];
        $sections[$i]->appendComponent($component->setRegion('content'));
        return $sections;
      }
    }
    $sections[] = new Section('layout_onecol', ['label' => 'Content Section'], [$component->setRegion('content')], ['layout_builder_lock' => ['lock' => []]]);
    return $sections;
  }

  /**
   * The run note saying where the Contact information block is.
   *
   * @param string|null $page
   *   The Contact page's path when the block was placed on it, else NULL.
   */
  public static function contactBlockNote(?string $page): string {
    return $page !== NULL
      ? "Contact information block (footer-no-contact): the footer has no contact info; the reusable block is at the top of the Contact page ($page)."
      : 'Contact information block (footer-no-contact): the footer has no contact info; the reusable block is in the block library, not placed (no Contact page).';
  }

  /**
   * Sends a homepage social or newsletter block to Callouts closing the page.
   *
   * Homepage board ruling 7 (Michael): a Callout with a button for each link.
   * A Callout holds 2 items, so more links make more Callouts. Every item
   * needs a heading; without one from D7 the block stays as it is (a soft
   * blocker, no-new-content rule).
   *
   * @return bool
   *   TRUE when the block became Callouts.
   */
  private function toCallouts(string $title, string $body): bool {
    $host = (string) \Drupal::state()->get('ys_migrate_spike.host', '');
    if ($path = self::moduleSignupPath($body, $host)) {
      $this->report("Soft blocker: homepage newsletter signup runs on a D7 module page ($path); YaleSites has no signup module, so it stays as is for a person to decide");
      return FALSE;
    }
    $items = self::calloutItems($title, $body, $host);
    if ($items === NULL) {
      return FALSE;
    }
    if (!$items) {
      $this->report('Soft blocker: homepage social or newsletter block could be a Callout, but D7 gives it no heading; kept as is');
      return FALSE;
    }
    foreach (array_chunk($items, 2) as $chunk) {
      $paragraphs = [];
      foreach ($chunk as $it) {
        $paragraphs[] = $this->paragraph('callout_item', [
          'field_heading' => ['value' => htmlspecialchars($it['heading'], ENT_NOQUOTES), 'format' => 'heading_html'],
          'field_text' => ['value' => $it['text'] !== '' ? '<p>' . htmlspecialchars($it['text'], ENT_NOQUOTES) . '</p>' : '', 'format' => 'heading_html'],
          'field_link' => ['uri' => self::linkUri($it['href']), 'title' => $it['title']],
        ]);
      }
      $this->tail[] = $this->block('callout', 'Callout', ['field_callout' => $paragraphs]);
    }
    $this->report('Homepage social or newsletter block became ' . count($items) . ' Callout button(s): ' . ($title ?: $items[0]['heading']));
    return TRUE;
  }

  /**
   * The Callout items of a social or newsletter block.
   *
   * @return array|null
   *   NULL when the block isn't one; [] when it is but has no D7 heading;
   *   else items with heading, text, href and title (all D7 words).
   */
  public static function calloutItems(string $title, string $body, string $own_host = ''): ?array {
    if (preg_match('/<(iframe|form|table|script)\b/i', $body)) {
      return NULL;
    }
    $doc = new \DOMDocument();
    libxml_use_internal_errors(TRUE);
    $doc->loadHTML('<?xml encoding="utf-8"?><div id="spike-root">' . $body . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $root = $doc->getElementById('spike-root');
    if (!$root) {
      return NULL;
    }
    $clean = static fn(string $t): string => self::trimSpace(preg_replace('/\s+/u', ' ', html_entity_decode($t)));
    $social = '#^(https?:)?//([\w-]+\.)*(facebook\.com|twitter\.com|x\.com|instagram\.com|linkedin\.com|youtube\.com|youtu\.be|bsky\.app|threads\.net|tiktok\.com|flickr\.com|vimeo\.com|mastodon\.social)(/|$)#i';
    $news_words = '/\b(newsletters?|subscribe|mailing list|listserv|e-?mail list|sign up for)\b/i';
    $news_href = '#list-manage\.com|mailchi\.mp|eepurl\.com|constantcontact\.com|lists\.yale\.edu|/newsletter#i';
    $heading = $clean($title);
    foreach (['h2', 'h3', 'h4', 'h5'] as $h) {
      if ($heading === '' && $root->getElementsByTagName($h)->length) {
        $heading = $clean($root->getElementsByTagName($h)->item(0)->textContent);
      }
    }
    $anchors = iterator_to_array($root->getElementsByTagName('a'));
    if (!$anchors || count($anchors) > 6) {
      return NULL;
    }
    $all_social = TRUE;
    $links = [];
    $rest = $root->textContent;
    foreach ($anchors as $a) {
      $href = trim((string) $a->getAttribute('href'));
      $label = $clean($a->textContent);
      $img = $a->getElementsByTagName('img')->item(0);
      if ($label === '' && $img) {
        $label = $clean((string) $img->getAttribute('alt'));
      }
      // A profile link, not a video (iedl's YouTube thumbnails aren't "follow us").
      $all_social = $all_social && preg_match($social, $href) && !preg_match('#youtu\.be/|youtube\.com/(embed|watch|shorts|v)/?|vimeo\.com/(video/)?\d#i', $href);
      $links[] = ['href' => $href, 'title' => $label];
      $rest = str_replace($a->textContent, '', $rest);
    }
    foreach (['h2', 'h3', 'h4', 'h5'] as $h) {
      foreach ($root->getElementsByTagName($h) as $el) {
        $rest = str_replace($el->textContent, '', $rest);
      }
    }
    $text = $clean($rest);
    $external = !array_filter($links, static fn($l) => !self::isExternal($l['href'], $own_host));
    $newsletter = !$all_social && $external && count($links) <= 2
      && (preg_match($news_words, $title . ' ' . $root->textContent) || array_filter($links, static fn($l) => preg_match($news_href, $l['href'])));
    if ((!$all_social && !$newsletter) || mb_strlen($text) > 300) {
      return NULL;
    }
    if ($heading === '' || array_filter($links, static fn($l) => $l['title'] === '' || $l['href'] === '')) {
      return [];
    }
    return array_map(static fn($l) => ['heading' => $heading, 'text' => count($links) === 1 ? $text : '', 'href' => $l['href'], 'title' => $l['title']], $links);
  }

  /**
   * A link that leaves the D7 site (http or https, another host).
   */

  /**
   * A link to a social network profile (Facebook, X, Instagram and the like).
   */
  public static function isSocialLink(string $href): bool {
    $host = preg_replace('/^(www|m|mobile)\./', '', strtolower((string) parse_url(trim($href), PHP_URL_HOST)));
    return (bool) preg_match('/^(facebook\.com|fb\.com|fb\.me|twitter\.com|x\.com|instagram\.com|linkedin\.com|youtube\.com|youtu\.be|flickr\.com|tiktok\.com|pinterest\.com|vimeo\.com|threads\.net|bsky\.app|tumblr\.com|snapchat\.com|mastodon\.social)$/', $host);
  }

  /**
   *
   */
  public static function isExternal(string $href, string $own_host = ''): bool {
    $host = strtolower((string) parse_url(trim($href), PHP_URL_HOST));
    return (bool) preg_match('#^(https?:)?//#i', trim($href)) && $host !== '' && ($own_host === '' || $host !== strtolower($own_host));
  }

  /**
   * The D7 module page a newsletter signup block links to, if any.
   *
   * Michael (2026-10-24): a signup run by a D7 module (simplenews,
   * mailchimp_signup, subscriptions) has nothing behind it on YaleSites, so it
   * never becomes a Callout button. A plain link to an outside list is fine.
   */
  public static function moduleSignupPath(string $body, string $own_host = ''): string {
    if (!preg_match_all('/<a\b[^>]*href=["\']([^"\']+)["\']/i', $body, $m)) {
      return '';
    }
    foreach ($m[1] as $href) {
      if (self::isExternal($href, $own_host) || preg_match('#^(mailto|tel):#i', $href)) {
        continue;
      }
      $path = (string) parse_url($href, PHP_URL_PATH);
      if (preg_match('#(^|/)(newsletters?|simplenews|mailchimp|subscriptions?|subscribe|signup|sign-up)(/|$)#i', $path)) {
        return $path;
      }
    }
    return '';
  }

  /**
   * A short block of contact details: address, phone, email or hours.
   *
   * A contact-like title is enough; untitled, the text needs two of a phone
   * number, an email and a street address or opening hours.
   */
  public static function isContactBlock(string $title, string $body): bool {
    if (preg_match('/<(img|iframe|form|table|script)\b/i', $body)) {
      return FALSE;
    }
    $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(preg_replace('/<(br|\/p|\/div|\/li)\b[^>]*>/i', ' $0', $body)))));
    if ($text === '' || mb_strlen($text) > 600) {
      return FALSE;
    }
    if (preg_match('/^(contact( us| info(rmation)?)?|address|our address|mailing address|location|locations?( and| &) hours|hours|office hours|visit( us)?|find us|get in touch|directions)$/i', trim($title))) {
      return TRUE;
    }
    $signals = (int) (bool) preg_match('/\(?\b\d{3}\)?[\s.\-]\d{3}[\s.\-]\d{4}\b/', $text)
      + (int) (bool) preg_match('/mailto:|[\w.+-]+@[\w-]+\.[\w.]+/i', $body . ' ' . $text)
      + (int) (bool) preg_match('/\b\d{1,5} [A-Z][\w.]*( [A-Z][\w.]*)* (St|Street|Ave|Avenue|Rd|Road|Blvd|Way|Place|Pl|Lane|Hall)\b|\bNew Haven,? (CT|Connecticut)\b|\b065\d\d\b|\b(Mon|Monday)(day)?\s*[-–]\s*(Fri|Friday)/', $text);
    return $signals >= 2;
  }

  /**
   * A homepage sidebar link list of 5+ links as a full-width Quick Links band.
   *
   * Homepage board ruling 5 (Michael): short lists stay in the sidebar, longer
   * ones become a band. Quick Links needs a heading, and the scripts never
   * write one (no-new-content rule), so an untitled list stays in the sidebar
   * as a soft blocker.
   *
   * @return bool
   *   TRUE when the list became a band.
   */
  private function band(string $heading, array $links, string $delta): bool {
    if (count($links) < 5) {
      return FALSE;
    }
    if (trim($heading) === '') {
      $this->report("Soft blocker: homepage sidebar list of " . count($links) . " links could be a Quick Links band, but D7 gives it no title; kept in the sidebar: $delta");
      return FALSE;
    }
    $items = [];
    foreach ($links as $l) {
      $items[] = ['uri' => self::linkUri($l['url']), 'title' => $l['title']];
    }
    $this->bands[] = $this->block('quick_links', 'Quick Links', ['field_heading' => ['value' => self::plainHeading($heading), 'format' => 'heading_html'], 'field_links' => $items]);
    return TRUE;
  }

  /**
   * The links of a block that is only a list of links (headings aside).
   *
   * @return array
   *   ['title' => ..., 'url' => ...] pairs, or [] when the block has text,
   *   images or forms outside its links.
   */
  public static function linkListLinks(string $html): array {
    if (trim($html) === '') {
      return [];
    }
    $doc = new \DOMDocument();
    libxml_use_internal_errors(TRUE);
    $doc->loadHTML('<?xml encoding="utf-8"?><div id="spike-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $root = $doc->getElementById('spike-root');
    if (!$root || $root->getElementsByTagName('img')->length || $root->getElementsByTagName('form')->length
      || $root->getElementsByTagName('iframe')->length) {
      return [];
    }
    // Dec 7 (bug review finding 6): a heading above the first link is the
    // box's own title and goes. A heading after a link starts a second group
    // ("Related sites"), which one Link Grid under the box title would lose,
    // so that box is not a plain list of links.
    $seen_link = FALSE;
    foreach (iterator_to_array((new \DOMXPath($doc))->query('.//a | .//h1 | .//h2 | .//h3 | .//h4 | .//h5 | .//h6', $root)) as $el) {
      if (strtolower($el->nodeName) === 'a') {
        $seen_link = TRUE;
        continue;
      }
      // Demo board (Michael, Dec 8, CBB "Useful Resources"): a heading that
      // is only a link (<h5><a>BBS</a></h5>) is one of the links, drawn big,
      // not a title or a group heading.
      $inner = $el->getElementsByTagName('a');
      if ($inner->length === 1 && self::trimSpace(preg_replace('/\s+/u', ' ', $inner->item(0)->textContent)) === self::trimSpace(preg_replace('/\s+/u', ' ', $el->textContent))) {
        continue;
      }
      if ($seen_link) {
        return [];
      }
      if ($el->parentNode) {
        $el->parentNode->removeChild($el);
      }
    }
    $links = [];
    $outside = $root->textContent;
    foreach ($root->getElementsByTagName('a') as $a) {
      $text = self::trimSpace(preg_replace('/\s+/u', ' ', $a->textContent));
      $href = trim((string) $a->getAttribute('href'));
      if ($text === '' || $href === '') {
        return [];
      }
      $links[] = ['title' => $text, 'url' => $href];
      $outside = preg_replace('/' . preg_quote($a->textContent, '/') . '/u', '', $outside, 1);
    }
    // Separators (| • ·) and spaces are fine between links; words are not.
    return preg_match('/[\p{L}\p{N}]/u', (string) $outside) ? [] : $links;
  }

  /**
   * Wraps a run of question headings in the accordion shortcode markers.
   *
   * Dec 7 second pass (FAQ pages): when 3 or more top-level headings of one
   * level in a row end in "?" (each with its answer below it) and they are
   * most of the page's headings, that stretch is marked [accordion] ...
   * [/accordion], which splitHtml() already builds into an Accordion. Any
   * other heading inside the stretch, or headings that are mostly not
   * questions, leave the HTML as it was.
   */
  public static function faqHeadingsAccordion(string $html): string {
    if (str_contains($html, '[accordion') || !preg_match('/\?/', $html)) {
      return $html;
    }
    $doc = new \DOMDocument();
    libxml_use_internal_errors(TRUE);
    $doc->loadHTML('<?xml encoding="utf-8"?><div id="spike-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $root = $doc->getElementById('spike-root');
    if (!$root) {
      return $html;
    }
    // Hub note (yalesite170 /faq): questions written as bold paragraphs
    // (<p><strong>...?</strong></p>) count as h3 question headings. The
    // HTML only changes if a question run is found below.
    if (!preg_match('/<h[2-6]\b/i', $html)) {
      foreach (iterator_to_array($root->childNodes) as $c) {
        if ($c instanceof \DOMElement && strtolower($c->nodeName) === 'p' && preg_match('/\?\s*$/u', self::trimSpace($c->textContent))) {
          $kids_el = array_values(array_filter(iterator_to_array($c->childNodes), static fn($n) => !($n instanceof \DOMText && trim($n->textContent) === '')));
          if (count($kids_el) === 1 && in_array(strtolower($kids_el[0]->nodeName), ['strong', 'b'], TRUE)) {
            self::rename($doc, $c, 'h3', TRUE);
          }
        }
      }
    }
    $all = [[]];
    foreach (['h2', 'h3', 'h4', 'h5', 'h6'] as $h) {
      foreach ($root->getElementsByTagName($h) as $el) {
        $all[0][] = $el;
      }
    }
    if (count($all[0]) < 3) {
      return $html;
    }
    $kids = [];
    foreach ($root->childNodes as $c) {
      if ($c instanceof \DOMElement || trim($c->textContent) !== '') {
        $kids[] = $c;
      }
    }
    $level = static fn($n) => $n instanceof \DOMElement && preg_match('/^h([2-6])$/i', $n->nodeName, $m) ? (int) $m[1] : 0;
    $question = static fn($n) => (bool) preg_match('/\?\s*$/u', self::trimSpace(html_entity_decode($n->textContent, ENT_QUOTES | ENT_HTML5)));
    // The longest run of same-level question headings, each with its answer.
    $best = NULL;
    for ($i = 0; $i < count($kids); $i++) {
      $l = $level($kids[$i]);
      // The accordion takes h2 to h4 as its item headings.
      if (!$l || $l > 4 || !$question($kids[$i])) {
        continue;
      }
      $n = 0;
      $end = $i;
      for ($j = $i; $j < count($kids); $j++) {
        $lj = $level($kids[$j]);
        if ($lj && !($lj === $l && $question($kids[$j]))) {
          break;
        }
        $n += $lj ? 1 : 0;
        $end = $j;
      }
      if ($n >= 3 && (!$best || $n > $best[2])) {
        $best = [$i, $end, $n];
      }
      $i = $end;
    }
    if (!$best || $best[2] * 2 <= count($all[0])) {
      return $html;
    }
    $open = $doc->createElement('p', '[accordion]');
    $close = $doc->createElement('p', '[/accordion]');
    $root->insertBefore($open, $kids[$best[0]]);
    $kids[$best[1]]->nextSibling ? $root->insertBefore($close, $kids[$best[1]]->nextSibling) : $root->appendChild($close);
    $out = '';
    foreach ($root->childNodes as $c) {
      $out .= $doc->saveHTML($c);
    }
    return $out;
  }

  /**
   * Whether a table's cells hold headings (a layout table, not data).
   */
  public static function tableHoldsHeadings(\DOMElement $table): bool {
    foreach (['td', 'th'] as $cell) {
      foreach ($table->getElementsByTagName($cell) as $c) {
        foreach (['h1', 'h2', 'h3', 'h4', 'h5', 'h6'] as $h) {
          if ($c->getElementsByTagName($h)->length) {
            return TRUE;
          }
        }
      }
    }
    return FALSE;
  }

  /**
   * An image's file name, the same for every style or size of it.
   */
  public static function imageKey(string $src): string {
    $path = rawurldecode((string) parse_url(html_entity_decode($src), PHP_URL_PATH));
    $name = strtolower(basename($path));
    // D7 resize module copies are name-WxH.ext.
    return (string) preg_replace('/-\d+x\d+(\.\w+)$/', '$1', $name);
  }

  /**
   * The image keys (imageKey()) of every <img> in some HTML.
   */
  public static function imageKeys(string $html): array {
    preg_match_all('/<img\b[^>]*\bsrc="([^"]+)"/i', $html, $m);
    return array_values(array_unique(array_map([self::class, 'imageKey'], $m[1])));
  }

  /**
   * The body with the D7 custom blocks shown above and below it, on pages.
   *
   * Each block's title becomes an h2, so the converter's usual rules apply to
   * its content (images, floats, quotes, columns).
   */
  private function withContentBlocks(string $html, int $nid, string $type, string $bundle, bool $is_front): string {
    $html = self::dropStrayClosers($html);
    try {
      $around = D7Context::contentBlocksOn($nid, $type, $is_front, $bundle === 'page');
    }
    catch (\Exception) {
      return $html;
    }
    // Holdout: lists and custom blocks interleave in the live page's order.
    $markers = ['above' => [], 'below' => []];
    $live = $bundle === 'page' ? D7Context::liveBlockIds($nid) : NULL;
    $placed = [];
    foreach ($around['other'] as $b) {
      $kind = $b->module === 'views' && $bundle === 'page' ? D7Context::listKindFor((string) $b->delta) : NULL;
      // Board (round 3, reimaginingchurch): a list placed on the page but
      // empty there (D7 showed nothing) doesn't come over.
      if ($kind && $live !== NULL && !in_array(D7Context::blockCssId('views', (string) $b->delta), $live, TRUE)) {
        continue;
      }
      // Hub feedback (2026-10-27, Title IX coordinators): a page can hold
      // several people lists, each for its own role and section. Michael's
      // P6: lead people (a small group) as a list, everyone else as cards.
      if ($kind === 'profiles') {
        [$groups, $count] = D7Context::personViewGroups((string) $b->delta);
        $tids = [];
        foreach ($groups as $names) {
          $ids = $names ? \Drupal::entityQuery('taxonomy_term')->accessCheck(FALSE)->condition('vid', 'affiliation')->condition('name', $names, 'IN')->execute() : [];
          // One value of a filter is a term; several are any of them, which
          // the View block can't mix with "all of", so the first stands in.
          if ($ids) {
            $tids[] = reset($ids);
          }
        }
        $key = 'profiles:' . implode('&', $tids);
        if (isset($placed[$key]) || !$count) {
          continue;
        }
        $placed[$key] = TRUE;
        $title = trim((string) $b->title);
        $markers[$b->side ?? ($b->region === 'content' || in_array($b->region, D7Context::BELOW_REGIONS, TRUE) ? 'below' : 'above')][]
          = [$b->pos ?? PHP_INT_MAX, '<p>[[spike:profiles:' . implode('&', $tids) . ':' . (D7Context::liveListMode((string) $b->delta, TRUE) ?? ($count <= 3 ? 'list_item' : 'card')) . '|'
            . ($title === '<none>' ? '' : htmlspecialchars($title, ENT_NOQUOTES)) . ']]</p>',
          ];
        continue;
      }
      // Dec 7 second pass (pbe-yale-edu meetings): an Upcoming and a Past
      // events list on one page are two lists, so event lists are kept apart
      // by their period. Other kinds still come over once per page.
      $place_key = $kind === 'event_list' ? 'event_list@' . D7Context::eventPeriod((string) $b->delta) : $kind;
      if ($kind && isset($placed[$place_key])) {
        continue;
      }
      if ($kind) {
        $placed[$place_key] = TRUE;
        $placed[$kind] = TRUE;
        $title = trim((string) $b->title);
        // Gap board (Michael, 2026-10-30, homepage-list-headings): a homepage
        // news or events list keeps the heading D7 showed over it, which for a
        // blank block title is the view's own title. Never invented.
        // Loop board (Michael, 2026-12-21, call-dated-talk-lists: "the D7
        // heading Departmental Colloquia 2026-2027 comes along"): the same on
        // any page, since D7 shows the view's title over a blank block title.
        if (in_array($kind, ['post_list', 'event_list'], TRUE)) {
          $view_title = '';
          try {
            $view_title = $title === '' ? D7Context::viewDisplayTitle((string) $b->delta) : '';
          }
          catch (\Exception) {
          }
          $title = self::listHeading($title, $view_title);
        }
        $markers[$b->side ?? ($b->region === 'content' || in_array($b->region, D7Context::BELOW_REGIONS, TRUE) ? 'below' : 'above')][]
          = [$b->pos ?? PHP_INT_MAX, self::markerWithDelta('<p>[[spike:' . $kind . ':'
          // Day round 13 (directedstudies): the D7 list's own date filter
          // says upcoming, past or all events.
          // Michael (chat 2026-11-13, andovernewton): homepage news is a card
          // grid (site_settings.php turns it back to a list when its first
          // page mostly has no teaser images).
          // Ruling 5 (Michael, Dec 6): an image-left D7 news list is the
          // post List block (":list"); only a D7 grid stays cards.
            // Demo board (Michael, Dec 8, Chubb): a list of only some of the
            // site's post types shows only those (a post category per list).
            . ($kind === 'post_list' && ($type_tid = D7Context::postTypeCategory((string) $b->delta)) ? (string) $type_tid : '')
            . ($kind === 'event_list' ? '@' . D7Context::eventPeriod((string) $b->delta) . '|' : ($is_front && $kind === 'post_list' ? (D7Context::viewLooksGrid((string) $b->delta) ? ':card|' : ':list|') : '|'))
            . ($title === '<none>' ? '' : htmlspecialchars($title, ENT_NOQUOTES))
            . self::homepageListTail($is_front, $kind, (string) $b->delta, $nid) . ']]</p>', (string) $b->delta),
          ];
        continue;
      }
      // Hub feedback (2026-10-28, Yale-Smithsonian): a homepage slideshow in
      // a body region is the homepage Image Banner (homepageBanner), not a
      // list of its images.
      if ($is_front && $b->module === 'views' && D7Context::slideshowFor((string) $b->delta)) {
        continue;
      }
      // Chat board ruling (round 4): a D7 list of a custom type that the live
      // page shows brings its items over as plain video and image blocks.
      if ($b->module === 'views' && $bundle === 'page' && $live !== NULL && in_array($css = D7Context::blockCssId('views', (string) $b->delta), $live, TRUE)) {
        // Loop board (Michael, 2026-12-21, call-collection-lists "a View"):
        // a list of one migrated type narrowed to fixed D7 terms (YRIHS's
        // research guides) is a View of those records by a category named
        // for the terms, in D7's order. The post phase gives each record its
        // category (ys_migrate_spike.term_lists state).
        if (($tl = D7Context::termListFor((string) $b->delta)) !== NULL) {
          $rtypes = (array) \Drupal::state()->get('ys_migrate_spike.resource_types', []);
          $ctypes = (array) \Drupal::state()->get('ys_migrate_spike.catalog_types', []);
          $ltype = $tl['types'][0];
          $label = D7Context::termListLabel($tl['tids']);
          if ($label !== '' && (isset($rtypes[$ltype]) || isset($ctypes[$ltype]))) {
            $is_res = isset($rtypes[$ltype]);
            $vocab = $is_res ? 'resource_category' : 'tags';
            $ltid = $this->term($vocab, mb_substr($label, 0, 255));
            if ($ltid) {
              $pending = (array) \Drupal::state()->get('ys_migrate_spike.term_lists', []);
              $pending["$vocab:$ltid"] = ['type' => $ltype, 'd7' => $tl['tids'], 'field' => $is_res ? 'field_category' : 'field_tags', 'tid' => $ltid];
              \Drupal::state()->set('ys_migrate_spike.term_lists', $pending);
              $title = trim((string) $b->title);
              $title = $title === '<none>' ? '' : ($title !== '' ? $title : self::plainViewTitle(D7Context::viewDisplayTitle((string) $b->delta)));
              $filter = $is_res ? $ltid . '~d7order~list' : 'tag.' . $ltid . ':list_item';
              $markers[$b->side ?? (in_array($b->region, D7Context::ABOVE_REGIONS, TRUE) ? 'above' : 'below')][] = [$b->pos ?? PHP_INT_MAX,
                '<p>[[spike:' . ($is_res ? 'resources' : 'pages') . ':' . $filter . '|' . htmlspecialchars(str_replace('|', '', $title), ENT_NOQUOTES) . ']]</p>',
              ];
              $this->report(sprintf('D7 list of %s narrowed to "%s" came over as a %s View of that category (call-collection-lists)', $ltype, $label, $is_res ? 'Resource' : 'Pages'));
              continue;
            }
          }
        }
        // Loop board call-highlights-list (Michael, 2026-12-22, "Pages View
        // in List mode with photos, both places"): a list of one D7 type
        // whose items came over as their own pages (Meg Urry's homepage
        // Research & Science Highlights) is a Pages View of a tag named for
        // the type, not loose images. The post phase tags each page.
        $one = D7Context::viewDisplayTypes((string) $b->delta);
        $listed_types = (array) \Drupal::state()->get('ys_migrate_spike.listed_types', []);
        // Only a list D7 drew with photos (the ruling is List with photos);
        // a text-only list (Psychology's research areas) keeps its own rules.
        $one_shape = [];
        try {
          $one_shape = D7Context::viewDisplayShape((string) $b->delta);
        }
        catch (\Exception) {
        }
        // A block display that was never measured falls back on its fields,
        // which can name an image the live page never drew (Psychology's
        // research areas, page_1 measured with no photos). A measured
        // display of the same view that shows no photos settles it.
        $view_name = explode('-', D7Context::viewDelta((string) $b->delta), 2)[0];
        foreach ((array) \Drupal::state()->get('ys_migrate_spike.views_layout', []) as $lk => $lv) {
          if (str_starts_with((string) $lk, $view_name . '-') && array_key_exists('image', (array) $lv) && empty($lv['image'])) {
            $one_shape['image'] = FALSE;
          }
        }
        if (count($one) === 1 && !empty($one_shape['image']) && ($listed_types[$one[0]] ?? '') === 'page' && (D7Context::viewMergedOptions((string) $b->delta)['style_plugin'] ?? '') !== 'views_accordion') {
          $type_name = trim((string) D7Context::db()->query('SELECT name FROM {node_type} WHERE type = :t', [':t' => $one[0]])->fetchField());
          $tag = $type_name !== '' ? $this->term('tags', mb_substr($type_name, 0, 255)) : 0;
          if ($tag) {
            $pending = (array) \Drupal::state()->get('ys_migrate_spike.term_lists', []);
            $pending["tags:$tag"] = ['type' => $one[0], 'nids' => array_map('intval', D7Context::db()->query('SELECT nid FROM {node} WHERE type = :t AND status = 1', [':t' => $one[0]])->fetchCol()), 'field' => 'field_tags', 'tid' => $tag];
            \Drupal::state()->set('ys_migrate_spike.term_lists', $pending);
            $title = trim((string) $b->title);
            $title = $title === '<none>' ? '' : $title;
            $markers[$b->side ?? (in_array($b->region, D7Context::ABOVE_REGIONS, TRUE) ? 'above' : 'below')][] = [$b->pos ?? PHP_INT_MAX,
              '<p>[[spike:pages:tag.' . $tag . ':list_item|' . htmlspecialchars(str_replace('|', '', $title), ENT_NOQUOTES) . ']]</p>',
            ];
            $this->report(sprintf('D7 list of "%s" pages came over as a Pages View of the tag "%s", List with photos (call-highlights-list)', $one[0], $type_name));
            continue;
          }
        }
        // Parity scan (2026-11-03, WGSS /academics): a views accordion of a
        // custom type is an Accordion under the block's heading.
        $acc = D7Context::liveBlockAccordion(D7Context::liveHtml($nid), $css);
        if ($acc['items']) {
          $title = trim((string) $b->title);
          $title = $title === '<none>' ? '' : ($title !== '' ? $title : $acc['title']);
          $chunk = ($title !== '' ? '<h2>' . htmlspecialchars($title, ENT_NOQUOTES) . '</h2>' : '') . D7Context::faqHtml($acc['items']);
          $markers[$b->side ?? (in_array($b->region, D7Context::ABOVE_REGIONS, TRUE) ? 'above' : 'below')][] = [$b->pos ?? PHP_INT_MAX, $chunk];
          $this->report(sprintf('D7 views accordion of a custom type came over as an Accordion (%d items): %s', count($acc['items']), $title ?: $b->delta));
          continue;
        }
        // Michael (chat, 2026-12-15, funding.yale.edu): the Fellowships
        // family's path boxes are Custom Cards (homePanelParts()).
        if (str_starts_with((string) $b->delta, 'front_page-') && D7Context::homePanels($nid) !== NULL) {
          continue;
        }
        $items = D7Context::liveBlockMedia($nid, $css);
        if ($items['videos'] || $items['images']) {
          $title = trim((string) $b->title);
          $chunk = $title !== '' && $title !== '<none>' ? '<h2>' . htmlspecialchars($title, ENT_NOQUOTES) . '</h2>' : '';
          foreach ($items['videos'] as $v) {
            $vt = $items['titles'][$v] ?? '';
            $chunk .= ($vt !== '' ? '<h3>' . htmlspecialchars($vt, ENT_NOQUOTES) . '</h3>' : '') . '<p><iframe src="' . htmlspecialchars($v, ENT_QUOTES) . '"></iframe></p>';
          }
          // Several images (a D7 slideshow) become one Gallery (3+), not a stack.
          // Dec 7 second pass (yalesite561 books): every image comes over (the
          // 12-image cap dropped books), and a list whose images are all
          // already on the page (the same books twice) adds no second gallery.
          $page_imgs ??= self::imageKeys($html);
          $keys = array_map(static fn($img) => self::imageKey((string) $img['src']), $items['images']);
          $repeat = $keys && !array_diff($keys, $page_imgs);
          if ($repeat) {
            $this->report('D7 list of a custom type: its images are already on the page, so no second gallery: ' . ($title ?: $b->delta));
          }
          $page_imgs = array_merge($page_imgs, $keys);
          if ($repeat && !$items['videos']) {
            continue;
          }
          $imgs = '';
          foreach ($repeat ? [] : $items['images'] as $img) {
            $imgs .= '<img src="' . htmlspecialchars($img['src'], ENT_QUOTES) . '" alt="' . htmlspecialchars($img['alt'], ENT_QUOTES) . '" data-spike-title="' . htmlspecialchars($img['title'] ?? '', ENT_QUOTES) . '">';
          }
          $chunk .= $imgs !== '' ? "<div>$imgs</div>" : '';
          $markers[$b->side ?? (in_array($b->region, D7Context::ABOVE_REGIONS, TRUE) ? 'above' : 'below')][] = [$b->pos ?? PHP_INT_MAX, $chunk];
          $this->report("D7 list of a custom type came over as its videos and images: " . ($title ?: $b->delta));
          continue;
        }
        // Hub feedback (2026-12-03, archaeology): a list of a custom type
        // whose rows are heading, line and button is a Custom Cards block.
        if (($cards = D7Context::liveBlockCards(D7Context::liveHtml($nid), $css)) !== '') {
          $title = trim((string) $b->title);
          $chunk = ($title !== '' && $title !== '<none>' ? '<h2>' . htmlspecialchars($title, ENT_NOQUOTES) . '</h2>' : '') . $cards;
          $markers[$b->side ?? (in_array($b->region, D7Context::ABOVE_REGIONS, TRUE) ? 'above' : 'below')][] = [$b->pos ?? PHP_INT_MAX, $chunk];
          $this->report('D7 list of a custom type came over as Custom Cards (heading, line and button per row): ' . ($title ?: $b->delta));
          continue;
        }
      }
      // Michael (chat 2026-10-27, andovernewton): homepage news is always a
      // dynamic news list, even when D7 hand-picked the items in a field.
      $field = $b->module === 'fieldblock' ? (D7Context::fieldblockField((string) $b->delta) ?? []) : [];
      if ($is_front && $bundle === 'page' && $field && preg_match('/news/', (string) ($field[3] ?? '')) && !isset($placed['post_list'])) {
        $placed['post_list'] = TRUE;
        $title = trim((string) $b->title);
        $more = D7Context::moreLink($nid, D7Context::blockCssId('fieldblock', (string) $b->delta));
        $markers[$b->side ?? (in_array($b->region, D7Context::ABOVE_REGIONS, TRUE) ? 'above' : 'below')][]
          = [$b->pos ?? PHP_INT_MAX, '<p>[[spike:post_list::card|' . ($title === '<none>' ? '' : htmlspecialchars($title, ENT_NOQUOTES))
            . '|3|' . ($more ? str_replace('|', '', $more['href']) . '|' . str_replace('|', '', htmlspecialchars($more['text'], ENT_NOQUOTES)) : '|') . ']]</p>',
          ];
        $this->report("Homepage news D7 hand-picked ({$field[3]}) became a news card grid of the latest posts; each post keeps its own D7 teaser.");
        continue;
      }
      // Parity scan (2026-11-03, Film Studies / and /undergraduate): a
      // fieldblock of the node's own body is the body itself, which already
      // came over as the page text. Placing it too showed the text twice.
      if ($b->module === 'fieldblock' && D7Context::fieldblockIsBody($field)) {
        continue;
      }
      // Sidebar boxes ruling (yalesites-org/d7-migration#45): a page with no
      // value for the field had nothing there to carry over.
      $chunk = $b->module === 'fieldblock' ? self::fieldblockChunk($nid, $b, $bundle) : '';
      if ($chunk === NULL) {
        continue;
      }
      // Day round 16 (andovernewton): a fieldblock shows a field of this node.
      // Sidebar boxes ruling (yalesites-org/d7-migration#45): on posts and
      // profiles too.
      if ($chunk !== '') {
        $more = D7Context::moreLink($nid, D7Context::blockCssId('fieldblock', (string) $b->delta));
        $chunk .= $more ? '<p><a href="' . htmlspecialchars($more['href'], ENT_QUOTES) . '">' . htmlspecialchars($more['text'], ENT_NOQUOTES) . '</a></p>' : '';
        $markers[$b->side ?? (in_array($b->region, D7Context::ABOVE_REGIONS, TRUE) ? 'above' : 'below')][] = [$b->pos ?? PHP_INT_MAX, $chunk];
        continue;
      }
      // Gap board (Michael, 2026-10-30, tabs-quicktabs): text tabs become a
      // Tabs block; list tabs become stacked lists under their tab labels.
      if ($b->module === 'quicktabs' && $bundle === 'page' && ($chunk = $this->quicktabsHtml((string) $b->delta, $is_front, $nid)) !== NULL) {
        $markers[$b->side ?? (in_array($b->region, D7Context::ABOVE_REGIONS, TRUE) ? 'above' : 'below')][] = [$b->pos ?? PHP_INT_MAX, $chunk];
        continue;
      }
      $this->report("Block beside the body not carried over ({$b->module}): " . (trim((string) $b->title) ?: $b->delta));
    }
    // Loop board call-homepage-three-columns (Michael, 2026-12-22,
    // two-then-one): which D7 region each placed block sat in, by its place
    // on the live page.
    $region_at = [];
    foreach (array_merge($around['above'] ?? [], $around['below'] ?? [], $around['other'] ?? []) as $rb) {
      if (isset($rb->pos) && $rb->pos !== PHP_INT_MAX) {
        $region_at[(int) $rb->pos] = (string) $rb->region;
      }
    }
    // Nursing a11y (2026-12-22): D7 pages link to a block on the page by its
    // wrapper id ("#block-block-353"). The wrapper doesn't come over, so a
    // block a link jumps to starts with that id as an empty anchor.
    $jump_text = $html;
    foreach (array_merge($around['above'] ?? [], $around['below'] ?? []) as $rb) {
      if ($rb->module === 'block' && ($c = D7Context::customBlock((string) $rb->delta))) {
        $jump_text .= (string) $c->body;
      }
    }
    preg_match_all('/href\s*=\s*["\'][^"\'#]*#(block-[A-Za-z0-9_-]+)["\']/i', $jump_text, $jm);
    $jump = array_flip($jm[1]);
    $render = function (array $rows, array $extra, bool $above = FALSE) use ($bundle, $is_front, $region_at, $jump): string {
      $out = [];
      foreach ($rows as $b) {
        $custom = D7Context::customBlock((string) $b->delta);
        if (!$custom) {
          continue;
        }
        if ($is_front && $bundle === 'page' && ($custom->body = $this->logosToFooter((string) $custom->body)) === '') {
          continue;
        }
        if (!empty($custom->php)) {
          $this->report('D7 block ran PHP code; only its plain HTML came over: ' . $custom->info);
          if (trim(strip_tags((string) $custom->body)) === '') {
            continue;
          }
        }
        $title = trim((string) $b->title);
        // Sidebar boxes ruling (yalesites-org/d7-migration#45): posts and
        // profiles keep a box beside the body where D7 had it, as pages do.
        if (self::sideBoxPlace($bundle, 'block') === 'drop') {
          $this->report("Block beside the body not carried over (a $bundle): block " . ($title ?: $custom->info));
          continue;
        }
        if ($is_front && ($this->toFooter($title === '<none>' ? '' : $title, (string) $custom->body)
          || $this->toCallouts($title === '<none>' ? '' : $title, (string) $custom->body))) {
          continue;
        }
        // Night-calls board (Michael, 2026-10-25): a short notice at the top
        // of a page becomes an Inline Message.
        if ($above && ($notice = self::noticeHtml($title === '<none>' ? '' : $title, (string) $custom->body))) {
          $out[] = [$b->pos ?? PHP_INT_MAX, $notice, NULL];
          continue;
        }
        $body = ($title !== '' && $title !== '<none>' ? '<h2>' . htmlspecialchars($title, ENT_NOQUOTES) . '</h2>' : '') . self::dropStrayClosers((string) $custom->body);
        if (isset($jump[$css_id = D7Context::blockCssId('block', (string) $b->delta)])) {
          $body = '<a id="' . $css_id . '"></a>' . $body;
        }
        // Hub feedback (2026-12-03, archaeology): a block the D7 theme draws
        // as image beside text keeps that layout (sidePieces).
        if ($side = D7Context::blockImageSide('block', (string) $b->delta)) {
          $body = '<div data-spike-side="' . $side . '">' . $body . '</div>';
        }
        // Section rules board (Michael, 2026-12-03, colors): a block D7 drew
        // as a full-width colored band becomes its own colored section.
        if ($bundle === 'page' && ($band = D7Context::bandColor(D7Context::blockCssId('block', (string) $b->delta)))) {
          $body = '<div data-spike-band="' . htmlspecialchars($band, ENT_QUOTES) . '">' . $body . '</div>';
        }
        $out[] = [$b->pos ?? PHP_INT_MAX, $body, $b->mini ?? NULL];
      }
      $out = self::cardGroups($out, $is_front);
      // Stable: equal positions (no live page) keep custom blocks first.
      $out = array_merge($out, $extra);
      $i = 0;
      $keyed = array_map(static function ($c) use (&$i) {
        return [$c[0], $i++, $c[1]];
      }, $out);
      usort($keyed, static fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
      if (!$above && $is_front && $bundle === 'page') {
        return $this->homepageColumns($keyed, $region_at);
      }
      return implode('', array_column($keyed, 2));
    };
    return $render($around['above'], $markers['above'], TRUE) . $html . $render($around['below'], $markers['below']);
  }

  /**
   * A D7 Quick Tabs set as the HTML the converter places, or NULL.
   *
   * Gap board (Michael, 2026-10-30, tabs-quicktabs): a set whose tabs all
   * hold text becomes a YaleSites Tabs block, same labels and order. One
   * with any list becomes the lists stacked in tab order, each under its tab
   * label as the list block's heading; text and embed tabs in it follow as
   * a heading plus their content (a tab can't hold an embed).
   */
  private function quicktabsHtml(string $machine, bool $is_front, int $nid): ?string {
    try {
      $tabs = D7Context::quicktabsTabs($machine);
    }
    catch (\Exception) {
      return NULL;
    }
    if (!$tabs) {
      return NULL;
    }
    $plan = self::quicktabsPlan($tabs);
    if ($plan['route'] === 'tabs') {
      $out = '<div data-spike-tabs="1">';
      foreach ($tabs as $t) {
        $out .= '<div data-spike-tab="' . htmlspecialchars($t['label'], ENT_QUOTES) . '">' . $t['html'] . '</div>';
      }
      $this->report(sprintf('Quick Tabs (tabs-quicktabs ruling): %d text tabs became a Tabs block, same labels and order', count($tabs)));
      return $out . '</div>';
    }
    $markers = [];
    foreach ($tabs as $i => $t) {
      if ($t['source'] === 'html') {
        continue;
      }
      if ($t['source'] !== 'view') {
        $this->report("Quick Tabs tab not carried over ({$t['detail']}): " . ($t['label'] ?: $machine));
        continue;
      }
      $kind = NULL;
      $filter = '';
      try {
        $kind = D7Context::listKindFor($t['view']);
        $types = NULL;
        // cie: a people view with no type filter, only a people-type field
        // filter, lists the type that has that field.
        if ($kind === NULL && !D7Context::viewDisplayTypes($t['view'])) {
          $types = D7Context::viewFilterBundles($t['view']);
          $map = \Drupal::state()->get('ys_migrate_spike.type_map', []);
          // D7 accounts became profiles (spike_profiles).
          $kind = D7Context::listsPeople($types, $map) ? 'profiles' : NULL;
        }
        if ($kind === 'event_list') {
          $filter = '@' . D7Context::eventPeriod($t['view']);
        }
        elseif ($kind === 'profiles') {
          [$groups, $count] = D7Context::personViewGroups($t['view'], $types);
          $tids = [];
          foreach ($groups as $names) {
            $ids = $names ? \Drupal::entityQuery('taxonomy_term')->accessCheck(FALSE)->condition('vid', 'affiliation')->condition('name', $names, 'IN')->execute() : [];
            if ($ids) {
              $tids[] = reset($ids);
            }
          }
          $filter = implode('&', $tids) . ':' . (D7Context::liveListMode($t['view'], TRUE) ?? ($count <= 3 ? 'list_item' : 'card'));
          // No published people, or a role with no YaleSites term (the list
          // would show everyone): like an empty D7 list, it doesn't come over.
          if (!$count || (array_filter($groups) && !$tids)) {
            $this->report('Quick Tabs tab lists no published people that came over as profiles, not carried over: ' . ($t['label'] ?: $t['view']));
            continue;
          }
        }
      }
      catch (\Exception) {
      }
      if (!$kind) {
        $this->report('Quick Tabs tab shows a D7 list with no YaleSites list to match, not carried over: ' . ($t['label'] ?: $t['view']));
        continue;
      }
      $markers[$i] = self::markerWithDelta('<p>[[spike:' . $kind . ':' . $filter . '|{{tab-heading}}' . ($kind === 'resources' || $is_front ? self::homepageListTail($is_front, $kind, $t['view'], $nid) : '') . ']]</p>', (string) $t['view']);
    }
    $out = self::quicktabsStack($tabs, $markers);
    // Michael (chat 2026-10-31): "Keep split, flag it.".
    foreach (self::sameListTabs($tabs, $markers) as $group) {
      $this->report(self::sameListReport($group['kind'], $group['labels']));
    }
    $this->report(sprintf('Quick Tabs (tabs-quicktabs ruling): %d tabs became %d stacked list(s) under their tab labels%s', count($tabs), count($markers), $plan['embeds'] ? ', with their text and embed tabs as headings plus content' : ''));
    return $out;
  }

  /**
   * A stacked Quick Tabs set in tab order: each list under its tab label.
   *
   * Michael (chat 2026-10-31, familyweekend): "Yes, split them." Tabs that
   * come out as the same YaleSites list (Friday, Saturday, Sunday) still
   * stack one per tab, each with its own D7 label as the heading.
   *
   * @param array[] $tabs
   *   From D7Context::quicktabsTabs().
   * @param string[] $markers
   *   List markers by tab index, with {{tab-heading}} for the label. Tabs
   *   with no marker and no HTML are left out.
   */
  public static function quicktabsStack(array $tabs, array $markers): string {
    $out = '';
    foreach ($tabs as $i => $t) {
      $label = htmlspecialchars($t['label'], ENT_NOQUOTES);
      if ($t['source'] === 'html') {
        $out .= ($label !== '' ? "<h2>$label</h2>" : '') . $t['html'];
      }
      elseif (isset($markers[$i])) {
        $out .= str_replace('{{tab-heading}}', str_replace('|', ' ', $label), $markers[$i]);
      }
    }
    return $out;
  }

  /**
   * Quick Tabs whose lists came out the same, grouped: kind and tab labels.
   *
   * Michael (chat 2026-10-31, familyweekend): "Keep split, flag it." D7
   * showed something different in each tab (a day's events); the YaleSites
   * lists can't split them that way, so the owner sets each one by hand.
   * Lists that differ (cie's people by role) aren't flagged.
   */
  public static function sameListTabs(array $tabs, array $markers): array {
    $groups = [];
    foreach ($markers as $i => $marker) {
      $groups[$marker][] = $tabs[$i]['label'];
    }
    $out = [];
    foreach ($groups as $marker => $labels) {
      if (count($labels) > 1 && preg_match('/^<p>\[\[spike:([a-z_]+):/', $marker, $m)) {
        $out[] = ['kind' => $m[1], 'labels' => $labels];
      }
    }
    return $out;
  }

  /**
   * The report line for same-list Quick Tabs (handoff: "show the same").
   */
  public static function sameListReport(string $kind, array $labels): string {
    $items = ['event_list' => 'events', 'post_list' => 'news', 'profiles' => 'people', 'resources' => 'resources'][$kind] ?? 'items';
    return "Quick Tabs lists show the same $items (quicktabs-same-list): " . implode(', ', array_map(static fn($l) => '"' . $l . '"', $labels))
      . ". D7 showed different items in each tab; set each list's dates or filters by hand";
  }

  /**
   * Which way a Quick Tabs set goes: a Tabs block, or stacked lists.
   *
   * @param array[] $tabs
   *   From D7Context::quicktabsTabs().
   *
   * @return array
   *   route (tabs or lists), embeds (TRUE when a text tab holds an embed).
   */
  public static function quicktabsPlan(array $tabs): array {
    // A YaleSites tab holds text: images and embeds take the list route.
    $embed = static fn(string $html) => (bool) preg_match('#<(iframe|embed|object|script|form|video|audio|img)\b#i', $html);
    $text = TRUE;
    $embeds = FALSE;
    foreach ($tabs as $t) {
      if ($t['source'] !== 'html') {
        $text = FALSE;
        continue;
      }
      if ($embed((string) $t['html'])) {
        $text = FALSE;
        $embeds = TRUE;
      }
    }
    return ['route' => $text ? 'tabs' : 'lists', 'embeds' => $embeds];
  }

  /**
   * Whether the live D7 page draws a block: TRUE unless the page was fetched
   * and the block is not on it.
   *
   * @param string[]|null $live
   *   D7Context::liveBlockIds() for the page, NULL when unknown.
   */
  public static function liveShowsBlock(?array $live, string $css_id): bool {
    return $live === NULL || in_array($css_id, $live, TRUE);
  }

  /**
   * D7 insert_block and insert_view tokens, the way D7 filled them in.
   *
   * [block:views=name-display] and [view:name=display] become the list they
   * show (a list marker) when it is a known kind; [block:block=N] becomes the
   * custom block's HTML. Anything else is dropped and reported, never left
   * as raw text on the page.
   */
  private function inlineBlockTokens(string $html): string {
    return preg_replace_callback('/(?:<p>\s*)?\[(block|view):([a-z0-9_]+)(?:=([a-z0-9_\-]+))?(?:=[^\]]*)?\](?:\s*<\/p>)?/i', function (array $m): string {
      [$all, $kind, $a, $b] = array_pad($m, 4, '');
      try {
        if (strtolower($kind) === 'view' || strtolower($a) === 'views') {
          $delta = strtolower($kind) === 'view' ? $a . '-' . ($b ?: 'default') : $b;
          $list = D7Context::listKindFor($delta);
          if ($list) {
            return self::markerWithDelta('<p>[[spike:' . $list . ':' . ($list === 'event_list' ? '@' . D7Context::eventPeriod($delta) . '|' : '|') . ']]</p>', $delta);
          }
        }
        elseif (strtolower($a) === 'block' && $b !== '' && ($custom = D7Context::customBlock($b))) {
          return (string) $custom->body;
        }
      }
      catch (\Exception) {
      }
      $this->report('D7 inline block token not carried over: ' . trim(strip_tags($all)));
      return '';
    }, $html) ?? $html;
  }

  /**
   * The heading D7 shows over a views block: its block title, '<none>' for
   * none, or the view's own title when the block title is blank.
   */
  public static function listHeading(string $block_title, string $view_title): string {
    $block_title = trim($block_title);
    if ($block_title === '<none>') {
      return '<none>';
    }
    return $block_title !== '' ? $block_title : trim($view_title);
  }

  /**
   * How many items a D7 list block showed, 3 when D7 doesn't say (Dec 6).
   */
  private static function d7Count(string $delta, int $fallback = 3): int {
    try {
      $n = D7Context::viewItemsPerPage($delta);
    }
    catch (\Exception) {
      $n = 0;
    }
    return $n > 0 && $n <= 20 ? $n : $fallback;
  }

  /**
   * The homepage list tail of a list marker: |limit|more url|more text.
   *
   * Homepage board (Michael, 2026-10-24): a homepage news list shows 3 items
   * and D7's own "More news" link as a button; an events list does the same
   * only when D7 showed upcoming events.
   */
  private static function homepageListTail(bool $is_front, string $kind, string $delta, int $nid): string {
    // Day round 18 (bell-lab): a D7 publications list keeps its own item
    // count and "All Publications" link, on any page.
    if ($kind === 'resources') {
      $count = 0;
      try {
        $count = D7Context::viewItemsPerPage($delta);
      }
      catch (\Exception) {
      }
      $more = D7Context::moreLink($nid, D7Context::blockCssId('views', $delta));
      return '|' . ($count ?: '') . '|' . ($more ? str_replace('|', '', $more['href']) . '|' . str_replace('|', '', htmlspecialchars($more['text'], ENT_NOQUOTES)) : '|');
    }
    if (!$is_front || ($kind === 'event_list' && D7Context::eventPeriod($delta) !== 'future')) {
      return '';
    }
    $more = D7Context::moreLink($nid, D7Context::blockCssId('views', $delta));
    // Sample-30 fix (Dec 6, yalesite317 showed 3 of D7's 5): D7's count.
    return '|' . self::d7Count($delta) . '|' . ($more ? str_replace('|', '', $more['href']) . '|' . str_replace('|', '', htmlspecialchars($more['text'], ENT_NOQUOTES)) : '|');
  }

  /**
   * Mini panel blocks that are all cards, as one cards group in place.
   *
   * @param array $out
   *   Each [position, html, mini panel name or NULL], in order.
   *
   * @return array
   *   Each [position, html].
   */
  public static function cardGroups(array $out, bool $is_front = FALSE): array {
    // Dec 7 second pass (yalesite170 homepage program boxes): homepage cards
    // carry up to 800 characters of text (300 elsewhere), and the group is
    // marked "long" so walk() reads its cards with the same limit.
    $max = $is_front ? 800 : 300;
    $groups = [];
    foreach ($out as $i => $o) {
      if (!empty($o[2])) {
        $groups[$o[2]][] = $i;
      }
    }
    // Homepage board ruling 4: on the homepage, back-to-back blocks that are
    // each a card (a tile or image button) group too, outside mini panels.
    // Section rules board (Michael, 2026-12-03, side-by-side): on any other
    // page, three or more in a row do.
    if ($out) {
      $doc = new \DOMDocument();
      $run = [];
      foreach ([...array_keys($out), NULL] as $i) {
        $card = FALSE;
        if ($i !== NULL && empty($out[$i][2]) && !str_contains($out[$i][1], 'data-spike-notice') && !str_contains($out[$i][1], 'data-spike-side') && !str_contains($out[$i][1], 'data-spike-band')) {
          @$doc->loadHTML('<?xml encoding="utf-8"?><div>' . $out[$i][1] . '</div>');
          $card = (bool) self::cardPiece($doc->getElementsByTagName('div')->item(0), $max);
        }
        if ($card) {
          $run[] = $i;
          continue;
        }
        if (count($run) >= ($is_front ? 2 : 3)) {
          $groups['run:' . $run[0]] = $run;
        }
        $run = [];
      }
    }
    foreach ($groups as $idx) {
      if (count($idx) < 2) {
        continue;
      }
      $doc = new \DOMDocument();
      $all = TRUE;
      foreach ($idx as $i) {
        @$doc->loadHTML('<?xml encoding="utf-8"?><div>' . $out[$i][1] . '</div>');
        $all = $all && self::cardPiece($doc->getElementsByTagName('div')->item(0), $max);
      }
      if (!$all) {
        continue;
      }
      $first = array_shift($idx);
      $out[$first][1] = '<div data-spike-cards="' . ($is_front ? 'long' : '1') . '">' . implode('', array_map(static fn($i) => '<div>' . $out[$i][1] . '</div>', [$first, ...$idx])) . '</div>';
      foreach ($idx as $i) {
        unset($out[$i]);
      }
    }
    return array_values(array_map(static fn($o) => [$o[0], $o[1]], $out));
  }

  /**
   * The homepage hero from a D7 header image block.
   *
   * Board (round 3, sharecenter): an action banner with the image. The text
   * on the image can't be read by machine, so a per-site override can give the
   * heading (poc/overrides.json -> state ys_migrate_spike.banner_heading).
   * Images with baked-in text are an accessibility problem: always reported.
   */
  private function headerHero(array $hb): ?BlockContentInterface {
    $media = $this->mediaForSrc($hb['src'], $hb['alt']);
    if (!$media) {
      return NULL;
    }
    // Chat board ruling (round 4): image banner only, no overlaid heading
    // (the words are baked into the D7 image; the owner swaps in a clean one).
    $heading = '';
    $this->report('D7 header image: page banner; check it for text baked into the image (accessibility)');
    if ($heading === '') {
      return $this->block('image_banner', 'Image Banner', ['field_media' => ['target_id' => $media->id()]]);
    }
    return $this->block('cta_banner', 'Action Banner', [
      'field_media' => ['target_id' => $media->id()],
      'field_heading' => $heading,
    ]);
  }

  /**
   * The page banner for a D7 page that isn't a node (a menu-linked Views page).
   *
   * Card-landing-banner-intro (2026-11-02, greenchemistry /education/high-
   * school): the D7 header image block shown on that path becomes the same
   * Image Banner a migrated page gets (headerHero).
   */
  public function pathBanner(string $path): ?BlockContentInterface {
    foreach (D7Context::headerImageBlocks(0, '', FALSE, [trim($path, '/')]) as $hb) {
      if (($hb['shape'] ?? 'banner') === 'banner' && ($banner = $this->headerHero($hb))) {
        return $banner;
      }
    }
    return NULL;
  }

  /**
   * The intro D7 shows above a Views list: its header area text, as HTML.
   *
   * Card-landing-banner-intro (2026-11-02, greenchemistry): a "Global: Text
   * area" (area, with its text format) or "Global: Unfiltered text"
   * (area_text_custom) in the view's header. Plain text keeps its paragraphs;
   * other header handlers (result summaries, attached views) don't come over.
   *
   * @param array $header
   *   The display's (or default display's) header handlers, in order.
   */
  public static function viewHeaderHtml(array $header): string {
    $out = [];
    foreach ($header as $area) {
      $field = (string) ($area['field'] ?? '');
      $content = trim((string) ($area['content'] ?? ''));
      if (!in_array($field, ['area', 'area_text_custom'], TRUE) || self::trimSpace(html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5)) === '') {
        continue;
      }
      if ($field === 'area' && ($area['format'] ?? '') === 'plain_text') {
        $content = implode("\n", array_map(static fn($p) => '<p>' . nl2br(htmlspecialchars(trim($p), ENT_NOQUOTES), FALSE) . '</p>', preg_split('/\R\s*\R/', $content)));
      }
      elseif (!preg_match('/^<(p|h\d|div|ul|ol|table|blockquote)\b/i', $content)) {
        $content = "<p>$content</p>";
      }
      $out[] = $content;
    }
    return implode("\n", $out);
  }

  /**
   * The galleries a menu-linked Views list shows, newest first, with headings.
   *
   * Eall-galleries-one-page (Michael, Nov 2 evening calls board): a Views
   * list of multi-image items becomes one page with a Gallery per item,
   * newest first by the item's D7 date (its created date when it has none),
   * each headed by its D7 title and that date.
   *
   * @param array $items
   *   Each: 'nid', 'title', 'date' (a D7 date, datetime or datestamp value,
   *   or '') and 'created' (a Unix time).
   *
   * @return array
   *   The items, newest first, each with 'heading' (heading_html) added.
   */
  public static function galleryLandingOrder(array $items): array {
    foreach ($items as &$it) {
      $date = trim((string) ($it['date'] ?? ''));
      $ts = NULL;
      if (ctype_digit($date)) {
        $ts = (int) $date;
      }
      elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $date, $dm) && checkdate((int) $dm[2], max(1, (int) $dm[3]), (int) $dm[1])) {
        $ts = gmmktime(0, 0, 0, (int) $dm[2], max(1, (int) $dm[3]), (int) $dm[1]);
      }
      $it['sort'] = $ts ?? (int) ($it['created'] ?? 0);
      $title = self::trimSpace(html_entity_decode(strip_tags((string) ($it['title'] ?? '')), ENT_QUOTES | ENT_HTML5));
      $it['heading'] = htmlspecialchars($title, ENT_NOQUOTES) . ($it['sort'] ? ' (' . gmdate('F j, Y', $it['sort']) . ')' : '');
    }
    unset($it);
    usort($items, static fn($a, $b) => [$b['sort'], (int) ($b['created'] ?? 0), (int) ($b['nid'] ?? 0)] <=> [$a['sort'], (int) ($a['created'] ?? 0), (int) ($a['nid'] ?? 0)]);
    return array_map(static function ($it) {
      unset($it['sort']);
      return $it;
    }, $items);
  }

  /**
   * A Gallery block of D7 images under a heading (eall-galleries-one-page).
   *
   * @param string $heading
   *   The Gallery's own heading (heading_html).
   * @param array $images
   *   Each: 'src' and 'alt', as ExtraFields::galleryImages().
   */
  public function galleryBlock(string $heading, array $images): ?BlockContentInterface {
    $items = [];
    foreach ($images as $img) {
      if ($media = $this->mediaForSrc($img['src'], $img['alt'])) {
        $items[] = $this->paragraph('gallery_item', ['field_media' => ['target_id' => $media->id()]]);
      }
    }
    return $items ? $this->block('gallery', 'Gallery', ['field_heading' => ['value' => $heading, 'format' => 'heading_html'], 'field_gallery_items' => $items]) : NULL;
  }

  /**
   * One reusable image block per D7 header block, shared by every page.
   */
  private function reusableImage(array $hb): ?BlockContentInterface {
    $map = \Drupal::state()->get('ys_migrate_spike.reusable', []);
    $storage = $this->entityTypeManager->getStorage('block_content');
    if (!empty($map[$hb['bid']]) && ($existing = $storage->load($map[$hb['bid']]))) {
      return $existing;
    }
    $media = $this->mediaForSrc($hb['src'], $hb['alt']);
    if (!$media) {
      return NULL;
    }
    $block = $storage->create([
      'type' => 'image',
      'info' => 'D7 header: ' . ($hb['info'] ?: 'image'),
      'reusable' => TRUE,
      'field_media' => ['target_id' => $media->id()],
    ]);
    $block->save();
    $map[$hb['bid']] = $block->id();
    \Drupal::state()->set('ys_migrate_spike.reusable', $map);
    return $block;
  }

  /**
   * Block types a YaleSites sidebar takes as reusable blocks.
   *
   * The "Custom block types" the sidebar region allows in
   * core.entity_view_display.node.page.default (develop, 2026-12-15).
   */
  private const SIDEBAR_SHAREABLE = ['button_link', 'divider', 'image', 'link_grid', 'pull_quote', 'text', 'video', 'webform', 'office_hours'];

  /**
   * TRUE when a converted D7 sidebar box can be one shared reusable block.
   *
   * Every piece has to be a type the sidebar takes as a reusable block, and
   * nothing can have moved under the main content (that part is per page).
   *
   * @param string[] $bundles
   *   The block types the box became.
   * @param int $overflow
   *   How many of its pieces moved under the main content.
   */
  public static function sidebarBoxShareable(array $bundles, int $overflow): bool {
    return $bundles && !$overflow && !array_diff($bundles, self::SIDEBAR_SHAREABLE);
  }

  /**
   * The shared blocks already made for a D7 sidebar box, or [] if none.
   *
   * @return \Drupal\block_content\BlockContentInterface[]
   *   The box's reusable blocks, in order.
   */
  private function sharedSidebarBox(string $key): array {
    $ids = \Drupal::state()->get('ys_migrate_spike.reusable', [])[$key] ?? [];
    if (!$ids) {
      return [];
    }
    $loaded = $this->entityTypeManager->getStorage('block_content')->loadMultiple($ids);
    // A block deleted since (a rollback): build the box again.
    return count($loaded) === count($ids) ? array_values(array_map(static fn($id) => $loaded[$id], $ids)) : [];
  }

  /**
   * Makes a just-built D7 sidebar box reusable, for the next pages.
   *
   * A box that can't be shared stays a per-page copy, as before.
   *
   * @param \Drupal\block_content\BlockContentInterface[] $made
   *   The blocks the box became on this page, not placed anywhere yet.
   * @param string $label
   *   The box's D7 title, '' if it had none.
   * @param string $delta
   *   The D7 block delta, naming the block in the library when untitled.
   * @param int $overflow
   *   How many of its pieces moved under the main content.
   */
  private function shareSidebarBox(string $key, array $made, string $label, string $delta, int $overflow): void {
    if (!self::sidebarBoxShareable(array_map(static fn($b) => $b->bundle(), $made), $overflow)) {
      return;
    }
    foreach ($made as $i => $block) {
      $block->setReusable();
      $block->set('info', 'D7 sidebar: ' . ($label ?: $delta) . (count($made) > 1 ? ' (' . ($i + 1) . ')' : ''));
      $block->save();
    }
    $map = \Drupal::state()->get('ys_migrate_spike.reusable', []);
    $map[$key] = array_map(static fn($b) => $b->id(), $made);
    \Drupal::state()->set('ys_migrate_spike.reusable', $map);
    $this->report(self::sharedSidebarBoxNote($label));
  }

  /**
   * The owner-log line for a D7 sidebar box that became one shared block.
   *
   * Wording (Michael, chat, 2026-12-22). A title that is blank or only
   * punctuation (nursing has many boxes titled ".") names nothing, so the
   * line leaves the name out.
   *
   * @param string $label
   *   The box's D7 title.
   */
  public static function sharedSidebarBoxNote(string $label): string {
    $label = trim($label);
    $what = preg_match('/[\p{L}\p{N}]/u', $label) ? 'Sidebar box "' . $label . '"' : 'Sidebar box';
    return $what . ' is one shared block: edit it once and it changes on every page that shows it.';
  }

  /**
   * The homepage image banner, from the D7 rotating feature slides.
   *
   * A YaleSites banner holds one image: the first slide (the D7 view's order)
   * comes over, the rest are reported.
   */
  private function homepageBanner(int $nid = 0, string $type = 'page'): ?BlockContentInterface {
    try {
      $slides = D7Context::homepageSlides($nid, $type);
    }
    catch (\Exception) {
      return NULL;
    }
    if (!$slides) {
      return NULL;
    }
    $slide = $slides[0];
    if (count($slides) > 1) {
      $this->report(sprintf('Homepage slideshow has %d slides; the YaleSites banner holds one (the first came over)', count($slides)));
      // Ruling 3 (Michael, Dec 6): slides 2+ aren't migrated; each is listed
      // for the owner (poc/handoff.py "Slideshow slide not migrated").
      foreach (array_slice($slides, 1) as $i => $extra) {
        $what = self::trimSpace(html_entity_decode(strip_tags((string) ($extra['title'] ?? '') ?: (string) ($extra['caption'] ?? '')), ENT_QUOTES | ENT_HTML5));
        $file = basename((string) ($extra['uri'] ?? ''));
        $link = self::slideLink((string) ($extra['link'] ?? ''));
        $this->report(sprintf('Slideshow slide not migrated (slide %d): %s%s%s', $i + 2, $what !== '' ? '"' . mb_substr($what, 0, 100) . '"' : 'untitled', $file !== '' ? ", image $file" : '', $link !== '' ? ", link $link" : ''));
      }
    }
    $media_id = NULL;
    $map = 'migrate_map_spike_media';
    if (\Drupal::database()->schema()->tableExists($map)) {
      $media_id = \Drupal::database()->query("SELECT destid1 FROM {{$map}} WHERE sourceid1 = :f", [':f' => $slide['fid']])->fetchField();
    }
    if ($media_id) {
      $this->bannerFocus((int) $media_id);
    }
    if (!$media_id) {
      $caption = trim(strip_tags((string) ($slide['caption'] ?? '')));
      $this->report('Homepage banner image was not among the migrated media' . ($caption !== '' ? ": its caption text was not carried over (\"" . mb_substr($caption, 0, 80) . '")' : ''));
      return NULL;
    }
    // Gap board (Michael, 2026-10-30, homepage-slide-text): a slide with its
    // own text (title, sentence, link fields) is an Action Banner when a call
    // to action leads, a Grand Hero when the image does. Slides with no text
    // fields (rotating header images, slideshow nodes) and wide text strips
    // stay an Image Banner.
    if (!empty($slide['kind']) && !in_array($slide['kind'], ['rotating_header_image', 'slideshow'], TRUE)) {
      [$w, $h] = $this->mediaSize((int) $media_id);
      $plan = self::slideBlock($slide, $w, $h);
      if ($plan['type'] !== 'image_banner') {
        $fields = [
          'field_media' => ['target_id' => $media_id],
          'field_heading' => $plan['heading'],
        ];
        if ($plan['text'] !== '') {
          $fields['field_text'] = ['value' => '<p>' . htmlspecialchars($plan['text'], ENT_NOQUOTES) . '</p>', 'format' => 'basic_html'];
        }
        if ($plan['link'] !== '') {
          $fields['field_link'] = [['uri' => self::linkUri($plan['link']), 'title' => $plan['link_text']]];
        }
        // Sample-30 fix (Dec 6, earthweek, yalesite26): the full Grand Hero
        // laid a heavy color overlay across the photo; the Floating Box
        // keeps the photo clear and puts the words in a box.
        if ($plan['type'] === 'grand_hero') {
          $fields['field_style_position'] = 'contained';
          // Michael (hub note, 2026-12-15, funding.yale.edu: "shorter
          // banner"): a D7 slider image is a wide banner crop, so its Grand
          // Hero is Short, like the always-Short Image Banner (2026-12-02).
          $fields['field_style_variation'] = 'reduced';
        }
        // yale.edu (Dec 14): a feature's small label above its heading
        // ("SHARK TALES") has no place on the banner.
        $label = self::trimSpace(strip_tags((string) ($slide['label'] ?? '')));
        if ($label !== '') {
          $this->report("Homepage feature label \"$label\" not carried over: the banner has no label above its heading");
        }
        $this->report(sprintf('Homepage slide with its own text became %s (homepage-slide-text ruling): %s', $plan['type'] === 'cta_banner' ? 'an Action Banner' : 'a Grand Hero', $plan['reason']));
        return $this->block($plan['type'], $plan['type'] === 'cta_banner' ? 'Action Banner' : 'Grand Hero', $fields);
      }
    }
    // D7 slides show the image (and a caption when there is one), not the
    // node title.
    $fields = ['field_media' => ['target_id' => $media_id]];
    // Round 1 (world-toolkit): entities decoded, so no literal "&nbsp;".
    $caption = self::trimSpace(html_entity_decode(strip_tags((string) ($slide['caption'] ?? '')), ENT_QUOTES | ENT_HTML5));
    if ($caption !== '') {
      $caption = htmlspecialchars($caption, ENT_NOQUOTES);
      $link = self::slideLink((string) ($slide['link'] ?? ''));
      $text = $link !== '' ? '<p><a href="' . htmlspecialchars($link, ENT_QUOTES) . "\">$caption</a></p>" : "<p>$caption</p>";
      $fields['field_text'] = ['value' => $text, 'format' => 'basic_html'];
    }
    return $this->block('image_banner', 'Image Banner', $fields);
  }

  /**
   * A top-level section page's banner, from the D7 rotating header.
   *
   * Loop board call-inner-page-banners (Michael, 2026-12-22, "top-level
   * section pages"): D7's rotating header (Psychology's 75 images) drew a
   * photo across every page. Each main menu landing page gets one Image
   * Banner, a different image from the rotation each (its menu place picks
   * it; the homepage keeps the first). Other inner pages get none.
   */
  private function sectionBanner(int $nid, string $type): ?BlockContentInterface {
    try {
      $k = D7Context::topMenuIndex($nid);
      $slides = $k !== NULL ? D7Context::homepageSlides($nid, $type) : [];
    }
    catch (\Exception) {
      return NULL;
    }
    $slides = array_values(array_filter($slides, static fn($s) => ($s['kind'] ?? '') === 'rotating_header_image'));
    if (!$slides) {
      return NULL;
    }
    $slide = $slides[$k % count($slides)];
    $media_id = \Drupal::database()->schema()->tableExists('migrate_map_spike_media')
      ? \Drupal::database()->query('SELECT destid1 FROM {migrate_map_spike_media} WHERE sourceid1 = :f', [':f' => $slide['fid']])->fetchField() : NULL;
    if (!$media_id) {
      return NULL;
    }
    $this->bannerFocus((int) $media_id);
    $this->report(sprintf('Top-level section page banner: one image from the D7 rotating header (%s; image %d of %d), call-inner-page-banners', basename((string) ($slide['uri'] ?? '')), $k % count($slides) + 1, count($slides)));
    return $this->block('image_banner', 'Image Banner', ['field_media' => ['target_id' => $media_id]]);
  }

  /**
   * Link text that asks the visitor to act (homepage-slide-text heuristic).
   */
  private const ACTION_LINK = '/^\s*(apply|register|join|sign\s*up|subscribe|donate|give|rsvp|enroll|nominate|attend|get\s+involved|learn\s+more|find\s+out\s+more|contact\s+us|submit|reserve|book|watch|listen|explore|discover|visit|start|request|download)\b/i';

  /**
   * Which banner a homepage slide with its own text becomes, and with what.
   *
   * Gap board (Michael, 2026-10-30, homepage-slide-text): "Action Banner
   * when there is a clear call to action as a primary focus, and Grand Hero
   * when the image is the primary focus, text/links are secondary. Its not
   * black/white." A link is a signal, not the whole rule. The heuristic:
   * - No sentence and no link: no text of its own, so an Image Banner.
   * - A wide text strip (4:1 or wider, text baked in) stays an Image Banner
   *   (homepage-banner-text-strip).
   * - Action Banner: a link whose own words ask the visitor to act (Apply,
   *   Register, Join, Learn more...), a heading of 10 words or fewer and a
   *   sentence of 30 words or fewer. The call to action leads.
   * - Anything else is a Grand Hero: a story teaser ("Read more", or a link
   *   with no words of its own), a long statement, or no link. The image
   *   leads; the words and link come along.
   * Placeholder titles ("Image 1", "Feature Image", a file name) aren't
   * headings. A Grand Hero with no usable title takes the sentence as its
   * statement (up to 200 characters; longer, it stays an Image Banner with a
   * caption). A link with no words of its own gets "Read more", the button
   * the Yale D7 themes drew for it.
   *
   * @param array $slide
   *   title, caption, link, link_text.
   *
   * @return array
   *   type (image_banner, cta_banner, grand_hero), heading, text, link,
   *   link_text, reason.
   */
  public static function slideBlock(array $slide, int $width = 0, int $height = 0): array {
    $clean = static fn($s) => self::trimSpace(html_entity_decode(strip_tags((string) $s), ENT_QUOTES | ENT_HTML5));
    $words = static fn(string $s) => $s === '' ? 0 : count(preg_split('/\s+/u', $s));
    $title = $clean($slide['title'] ?? '');
    $text = $clean($slide['caption'] ?? '');
    $link = self::slideLink((string) ($slide['link'] ?? ''));
    $link_text = $clean($slide['link_text'] ?? '');
    if (preg_match('/^(image|slide|photo|picture|banner|feature(\s+image)?|slideshow|rotating\s+feature)\s*#?\s*\d*$/i', $title) || preg_match('/\.(jpe?g|png|gif|webp)$/i', $title) || $title === $text) {
      $title = '';
    }
    $out = ['type' => 'image_banner', 'heading' => '', 'text' => '', 'link' => '', 'link_text' => '', 'reason' => ''];
    if ($text === '' && $link === '') {
      $out['reason'] = 'no text of its own';
      return $out;
    }
    if ($width > 0 && $height > 0 && $width >= 4 * $height) {
      $out['reason'] = 'a wide text strip';
      return $out;
    }
    // Michael (chat, 2026-12-15, funding.yale.edu): a slide whose image is the
    // point (the Fellowships family's scholar banners) is a Grand Hero even
    // with a "Learn more" link.
    $action = empty($slide['image_leads']) && $link !== '' && $link_text !== '' && preg_match(self::ACTION_LINK, $link_text);
    if ($action && $title !== '' && $words($title) <= 10 && $words($text) <= 30) {
      return [
        'type' => 'cta_banner',
        'heading' => $title,
        'text' => $text,
        'link' => $link,
        'link_text' => $link_text,
        'reason' => "short heading and an action link (\"$link_text\")",
      ];
    }
    // A Grand Hero heading holds a statement, not a paragraph: with no title
    // and a long sentence, the slide stays an Image Banner with its caption.
    if ($title === '' && mb_strlen($text) > 200) {
      $out['reason'] = 'no heading and a sentence too long for one';
      return $out;
    }
    $reason = match (TRUE) {
      $link === '' => 'no link, so the image and its words lead',
      $action => 'a long heading or statement, so the image and its words lead',
      default => 'the link reads as more of the story ("' . ($link_text ?: 'Read more') . '"), not a call to action',
    };
    return [
      'type' => 'grand_hero',
      'heading' => $title !== '' ? $title : $text,
      'text' => $title !== '' ? $text : '',
      'link' => $link,
      'link_text' => $link !== '' ? ($link_text ?: 'Read more') : '',
      'reason' => $reason,
    ];
  }

  /**
   * A D7 slide link as an href.
   *
   * D7's link field took "www.example.org" and "bit.ly/x" as outside links.
   * Batch-3 hub (2026-11-01, Global Justice homepage): written as is, the
   * Image Banner caption linked to /www.academicsstand.org on the new site.
   */
  public static function slideLink(string $link): string {
    $link = trim($link);
    if ($link !== '' && !preg_match('#^([a-z][a-z0-9+.-]*:|/|\#)#i', $link) && preg_match('#^[a-z0-9-]+(\.[a-z0-9-]+)+(/|$)#i', $link)) {
      $link = 'http://' . $link;
    }
    return $link;
  }

  /**
   * Sets a slide banner image's focal point toward its top third.
   *
   * Sample-30 fix (Dec 6, yalesite665, bcsp): the wide banner crop is taken
   * from the middle of the photo and cut heads off. People in a photo sit in
   * its upper part, so the crop centers on the upper third instead. No face
   * detection; an image that already has a focal point is left alone.
   */
  private function bannerFocus(int $media_id): void {
    try {
      $media = $this->entityTypeManager->getStorage('media')->load($media_id);
      $file = $media ? $this->entityTypeManager->getStorage('file')->load((int) $media->getSource()->getSourceFieldValue($media)) : NULL;
      if (!$file || !$this->entityTypeManager->hasDefinition('crop')) {
        return;
      }
      [$w, $h] = self::imageSize($file->getFileUri()) ?? [0, 0];
      $crops = $this->entityTypeManager->getStorage('crop');
      if (!$w || !$h || $crops->loadByProperties(['type' => 'focal_point', 'uri' => $file->getFileUri()])) {
        return;
      }
      [$x, $y] = self::bannerFocusPoint($w, $h);
      $crops->create(['type' => 'focal_point', 'entity_id' => $file->id(), 'entity_type' => 'file', 'uri' => $file->getFileUri(), 'x' => $x, 'y' => $y])->save();
    }
    catch (\Exception $e) {
      $this->report('Banner focal point not set: ' . $e->getMessage());
    }
  }

  /**
   * The focal point (pixels, center of the crop) for a slide banner image.
   */
  public static function bannerFocusPoint(int $width, int $height): array {
    return [intdiv($width, 2), intdiv($height, 3)];
  }

  /**
   * A migrated media entity's image size, or [0, 0].
   */
  private function mediaSize(int $media_id): array {
    $media = $media_id ? $this->entityTypeManager->getStorage('media')->load($media_id) : NULL;
    $file = $media ? $this->entityTypeManager->getStorage('file')->load((int) $media->getSource()->getSourceFieldValue($media)) : NULL;
    return ($file ? self::imageSize($file->getFileUri()) : NULL) ?? [0, 0];
  }

  /**
   * The executable, for migrate messages.
   */
  private ?MigrateExecutableInterface $executable = NULL;

  /**
   * Homepage Quick Links bands lifted out of the sidebar, for this row.
   *
   * @var \Drupal\block_content\BlockContentInterface[]
   */
  private array $bands = [];

  /**
   * Homepage social and newsletter Callouts, closing the page, for this row.
   *
   * @var \Drupal\block_content\BlockContentInterface[]
   */
  private array $tail = [];

  /**
   * Heading levels seen so far in this page's text, as [D7 level, new level].
   *
   * Rule gaps (Michael, 2026-12-03, heading-order). Kept across the page's
   * text blocks in order; the sidebar keeps its own.
   */
  private array $headingStack = [];

  /**
   * Whether text blocks being made are a sidebar box's (ruling 2, Dec 6).
   */
  private bool $inSidebarBox = FALSE;

  /**
   * Headings re-leveled or turned into text on this page.
   */
  private int $headingFixes = 0;

  /**
   * Data tables on this page given a header row.
   */
  private int $tableFixes = 0;

  /**
   * Links on this page whose whole text is vague ("click here").
   */
  private int $vagueLinks = 0;

  /**
   * The side D7 drew this page's sidebar on ('left' or NULL for right).
   *
   * Section rules board (Michael, 2026-12-03, sidebars).
   */
  private ?string $sidebarSide = NULL;

  /**
   * Sidebar blocks a YaleSites sidebar can't hold, for the main column.
   *
   * Section rules board (Michael, 2026-12-03, sidebars): moved under the
   * main content, not dropped.
   *
   * @var \Drupal\block_content\BlockContentInterface[]
   */
  private array $sidebarOverflow = [];

  /**
   * Which list display a list part takes where it lands ('' is the View).
   *
   * Section rules board (Michael, 2026-12-03, lists): 'condensed' in a
   * sidebar, 'card' in a column.
   */
  private string $listSlot = '';

  /**
   * Section Theme option to the palette slot it paints (ColorTokenResolver,
   * layout sections). Section rules board (Michael, 2026-12-03, colors).
   */
  public const SECTION_THEME_SLOTS = ['one' => 'one', 'two' => 'four', 'three' => 'five', 'four' => 'two', 'five' => 'nine', 'six' => 'three'];

  /**
   * Reports something the converter couldn't place (shown in migrate:messages).
   */
  private function report(string $message): void {
    $this->executable?->saveMessage($message, 3);
  }

  /**
   * Takes the owner-facing notes the static HTML rules left in splitHtml().
   *
   * @return string[]
   *   Messages for report(), oldest first.
   */
  public static function splitNotes(): array {
    $notes = self::$splitNotes;
    self::$splitNotes = [];
    return $notes;
  }

  /**
   * Notes a context pattern that came over as plain text but has no rule yet.
   *
   * Informational (level 4). The POC runner counts these across every run so
   * the most common ones go to the review board first.
   */
  private function note(string $message): void {
    $this->executable?->saveMessage('Context pattern, needs a rule: ' . $message, 4);
  }

  /**
   * Notes the context patterns (converter-design-notes section 2) in a text block.
   */
  private function noteContextPatterns(string $html): void {
    if (stripos($html, '<table') !== FALSE) {
      $this->note('table kept as a table (data or layout?)');
    }
    if (stripos($html, '<blockquote') !== FALSE) {
      $this->note('blockquote kept as text (quote or indentation?)');
    }
    if (preg_match_all('#href="\#[^"]+#i', $html) >= 3) {
      $this->note('set of 3+ anchor links (jump links or secondary nav?)');
    }
    foreach ([] + (preg_match_all('#<ul[^>]*>(.*?)</ul>#is', $html, $m) ? $m[1] : []) as $list) {
      if (preg_match_all('#<li[^>]*>\s*<a #i', $list) >= 6) {
        $this->note('list of 6+ links (Link Grid or Quick Links?)');
        break;
      }
    }
    if (preg_match('#<a [^>]*class="[^"]*\b(btn|button)#i', $html)) {
      $this->note('button-styled link (Button?)');
    }
  }

  /**
   * The destination folder (under public://) migrated files live in.
   */
  private function destDir(): string {
    return trim($this->configuration['file_dest_dir'] ?? 'd7', '/');
  }

  /**
   * Turns one part into blocks. In columns, one-column-only blocks downgrade.
   *
   * @return \Drupal\block_content\BlockContentInterface[]
   *   The blocks, in order.
   */
  private function blocksFor(array $part, bool|array $in_columns): array {
    $type = $part['type'];
    $safe = $in_columns === TRUE ? self::COLUMN_SAFE : ($in_columns ?: NULL);
    // Block gaps board (2026-12-19): where Spotlight - Portrait or In-Line
    // Message isn't allowed (columns, beside a sidebar), the part is built
    // as it was before the rule.
    if ($safe !== NULL && $type === 'portrait_spotlight') {
      return $this->blocksFor($part['fallback'], $in_columns);
    }
    if ($safe !== NULL && $type === 'notice' && !empty($part['rule'])) {
      return $this->blocksFor(['type' => 'text', 'html' => $part['html']], $in_columns);
    }
    if ($safe !== NULL && !in_array($type, $safe, TRUE)) {
      // Wrapped images, galleries and accordions only fit one-column sections.
      $part = match ($type) {
        'wrapped' => ['type' => 'flat_wrapped'] + $part,
        'gallery' => ['type' => 'flat_gallery'] + $part,
        'accordion' => ['type' => 'flat_accordion'] + $part,
        'quote_callout' => ['type' => 'flat_quote_callout'] + $part,
        'audio' => ['type' => 'flat_audio'] + $part,
        default => $part,
      };
      $type = $part['type'];
    }
    $blocks = [];
    $this->pendingShape = NULL;
    switch ($type) {
      case 'text':
        $blocks[] = $this->textBlock($this->ensureDocuments($part['html']));
        break;

      case 'button':
        $blocks[] = $this->block('button_link', 'Button Link', ['field_button_link' => [['uri' => self::linkUri($part['href']), 'title' => $part['title']]]]);
        $this->report('D7 button became a Button Link: ' . $part['title']);
        break;

      case 'emphasized':
        // Demo board round 3 (Michael, Dec 8, Archaeology intros): a lead
        // line D7 styled for emphasis is a Text block in the Emphasized style.
        $block = $this->textBlock($this->ensureDocuments($part['html']));
        if ($block->hasField('field_style_variation')) {
          $block->set('field_style_variation', 'emphasized');
          $block->save();
        }
        $blocks[] = $block;
        break;

      case 'image':
        // Michael (chat 2026-11-13): an image D7 drew narrow is a Small
        // Wrapped Image; the Image block always fills its column.
        if (!empty($part['small']) && empty($part['link'])) {
          array_push($blocks, ...$this->blocksFor(['type' => 'wrapped', 'position' => 'left', 'html' => ''] + $part, $in_columns));
          break;
        }
        if ($media = ($part['media'] ?? NULL) ?: $this->mediaForSrc($part['src'], $part['alt'])) {
          $fields = ['field_media' => ['target_id' => $media->id()]];
          if (!empty($part['caption'])) {
            $fields['field_text'] = [
              'value' => '<p>' . htmlspecialchars($part['caption'], ENT_NOQUOTES) . '</p>',
              'format' => 'restricted_html',
            ];
          }
          $blocks[] = $this->block('image', 'Image', $fields);
          if (!empty($part['link'])) {
            // Pattern ruling: a linked image becomes an Image plus a link.
            $label = $part['link_text'] ?: ($part['alt'] ?: 'Learn more');
            $blocks[] = $this->textBlock('<p><a href="' . htmlspecialchars($part['link'], ENT_QUOTES) . '">' . htmlspecialchars($label, ENT_NOQUOTES) . '</a></p>');
          }
        }
        else {
          $this->report("Image not found among migrated media: {$part['src']}");
          // Queue ruling (round 3): an image from another site that couldn't be
          // copied keeps a text link to the original.
          if (preg_match('#^https?://#i', $part['src'])) {
            $label = $part['alt'] !== '' ? $part['alt'] : (string) parse_url($part['src'], PHP_URL_HOST);
            $blocks[] = $this->textBlock('<p><a href="' . htmlspecialchars(html_entity_decode($part['src']), ENT_QUOTES) . '">Image: '
              . htmlspecialchars($label, ENT_NOQUOTES) . '</a></p>');
          }
        }
        break;

      case 'office_hours':
        // Rule gaps (Michael, 2026-12-03, office-hours).
        $blocks[] = $this->block('office_hours', 'Office Hours', ['field_office_hours' => $part['hours']]);
        $this->report('Office hours text became an Office Hours block (office-hours)');
        break;

      case 'spotlight':
        // Michael (chat 2026-12-03): image beside text with a link.
        // yale.edu homepage (Dec 14): a callout part brings its media id and
        // its label, which is the spotlight's overline.
        $spot_media = !empty($part['media_id']) ? (string) $part['media_id'] : (($m = $this->mediaForSrc($part['src'], $part['alt'])) ? (string) $m->id() : NULL);
        if ($spot_media) {
          $fields = [
            'field_media' => ['target_id' => $spot_media],
            'field_heading' => $part['heading'],
            'field_style_position' => $part['position'] === 'right' ? 'image-right' : 'image-left',
          ];
          if ($part['html'] !== '') {
            $fields['field_text'] = ['value' => $part['html'], 'format' => 'basic_html'];
          }
          foreach (array_values($part['links']) as $i => $l) {
            $fields[$i ? 'field_link_two' : 'field_link'] = [['uri' => self::linkUri($l['href']), 'title' => $l['title']]];
          }
          if (!empty($part['overline'])) {
            $fields['field_overline'] = $part['overline'];
          }
          // Overnight Dec 15 (gap-spotlight-portrait, proposed): a clearly tall
          // image (a headshot) uses Spotlight - Portrait, so it isn't
          // cropped into a landscape frame.
          $spot_entity = $this->entityTypeManager->getStorage('media')->load($spot_media);
          $spot_img = $spot_entity && $spot_entity->hasField('field_media_image') ? $spot_entity->get('field_media_image') : NULL;
          if ($spot_img && BlockGaps::portrait((int) $spot_img->width, (int) $spot_img->height)) {
            $blocks[] = $this->block('content_spotlight_portrait', 'Content Spotlight Portrait', $fields);
            $this->report('D7 tall image beside text with a link became a Spotlight - Portrait (gap-spotlight-portrait, proposed): ' . $part['heading']);
          }
          else {
            $blocks[] = $this->block('content_spotlight', 'Content Spotlight', $fields);
            $this->report('D7 image beside text with a link became a Content Spotlight: ' . $part['heading']);
          }
        }
        else {
          $this->report("Content Spotlight image not found among migrated media: {$part['src']}");
          $links = implode('', array_map(static fn($l) => '<p><a href="' . htmlspecialchars($l['href'], ENT_QUOTES) . '">' . htmlspecialchars($l['title'], ENT_NOQUOTES) . '</a></p>', $part['links']));
          $blocks[] = $this->textBlock('<h2>' . htmlspecialchars($part['heading'], ENT_NOQUOTES) . '</h2>' . $part['html'] . $links);
        }
        break;

      case 'portrait_spotlight':
        // Block gaps board (Michael, 2026-12-19, block-gap-spotlight-portrait):
        // a clearly tall photo (BlockGaps::portraitSpotlights()) with the text
        // beside it. A wide, tiny or missing photo is built as it was.
        $ps_media = $this->mediaForSrc($part['src'], $part['alt']);
        $ps_img = $ps_media && $ps_media->hasField('field_media_image') ? $ps_media->get('field_media_image') : NULL;
        if ($ps_img && (int) $ps_img->width >= 120 && BlockGaps::portrait((int) $ps_img->width, (int) $ps_img->height)) {
          $fields = [
            'field_media' => ['target_id' => $ps_media->id()],
            'field_text' => ['value' => $this->ensureDocuments($part['html']), 'format' => 'basic_html'],
            'field_style_position' => $part['position'] === 'right' ? 'image-right' : 'image-left',
          ];
          if ($part['heading'] !== '') {
            $fields['field_heading'] = $part['heading'];
          }
          $blocks[] = $this->block('content_spotlight_portrait', 'Content Spotlight Portrait', $fields);
          $this->report('A tall photo beside short text became a Spotlight - Portrait (block-gap-spotlight-portrait): ' . ($part['heading'] ?: basename($part['src'])));
          break;
        }
        array_push($blocks, ...$this->blocksFor($part['fallback'], $in_columns));
        break;

      case 'wrapped':
        // Spike + pattern rulings: floated images become Wrapped Image. A
        // narrow one uses the Small size (Michael, chat 2026-11-13).
        if ($media = ($part['media'] ?? NULL) ?: $this->mediaForSrc($part['src'], $part['alt'])) {
          $blocks[] = $this->block('wrapped_image', 'Wrapped Image', [
            'field_media' => ['target_id' => $media->id()],
            'field_text' => ['value' => $part['html'], 'format' => 'basic_html'],
            'field_style_position' => $part['position'] === 'right' ? 'right' : 'left',
            'field_style_variation' => 'floated',
            'field_style_width' => !empty($part['small']) ? 'small' : 'large',
          ] + (!empty($part['caption']) ? [
            // Day round 18 (eeb, history, eall): the Yale D7 theme shows a
            // floated image's title as its caption.
            'field_caption' => ['value' => '<p>' . htmlspecialchars($part['caption'], ENT_NOQUOTES) . '</p>', 'format' => 'restricted_html'],
          ] : []));
        }
        else {
          $this->report("Wrapped image not found among migrated media: {$part['src']}");
          if ($part['html'] !== '') {
            $blocks[] = $this->textBlock($part['html']);
          }
        }
        break;

      case 'merged':
        if ($media = $this->mergedImage($part['images'])) {
          $blocks[] = $this->block('image', 'Image', ['field_media' => ['target_id' => $media->id()]]);
        }
        else {
          foreach ($part['images'] as $img) {
            array_push($blocks, ...$this->blocksFor(['type' => 'image'] + $img, $in_columns));
          }
        }
        break;

      case 'tiles':
        // yale.edu homepage grid (Michael, chat 2026-12-14).
        $items = [];
        foreach ($part['tiles'] as $t) {
          $fields = [
            'field_heading' => ['value' => self::plainHeading($t['heading']), 'format' => 'heading_html'],
            'field_text' => ['value' => $t['text'] !== '' ? '<p>' . htmlspecialchars($t['text'], ENT_NOQUOTES) . '</p>' : '', 'format' => 'heading_html'],
            'field_link' => ['uri' => self::linkUri($t['href']), 'title' => $t['title']],
          ];
          if ($t['fid'] !== '' && ($media_id = $this->migratedMediaId($t['fid']))) {
            $fields['field_media'] = ['target_id' => $media_id];
          }
          $items[] = $this->paragraph('tile', $fields);
        }
        $blocks[] = $this->block('tiles', 'Tiles', ['field_tiles' => $items]);
        break;

      case 'section':
        // A section left inside columns: build it where it sits.
        foreach ($this->sectionParts((int) $part['nid']) as $p) {
          array_push($blocks, ...$this->blocksFor($p, $in_columns));
        }
        break;

      case 'quick_links':
        $fields = [
          'field_heading' => ['value' => self::plainHeading($part['heading']), 'format' => 'heading_html'],
          'field_links' => array_map(static fn($l) => ['uri' => self::linkUri($l['href']), 'title' => $l['title']], $part['links']),
        ];
        if ($part['html'] !== '') {
          $fields['field_text'] = ['value' => $part['html'], 'format' => 'basic_html'];
        }
        if (!empty($part['media_id'])) {
          $fields['field_media'] = ['target_id' => $part['media_id']];
        }
        $blocks[] = $this->block('quick_links', 'Quick Links', $fields);
        break;

      case 'facts':
        $items = [];
        foreach ($part['items'] as $f) {
          $items[] = $this->paragraph('facts_item', [
            'field_heading' => ['value' => htmlspecialchars($f['number'], ENT_NOQUOTES), 'format' => 'heading_html'],
            'field_text' => ['value' => '<p>' . htmlspecialchars($f['label'], ENT_NOQUOTES) . '</p>', 'format' => 'heading_html'],
          ]);
        }
        $fields = [
          'field_heading' => ['value' => self::plainHeading($part['heading']), 'format' => 'heading_html'],
          'field_facts_items' => $items,
        ];
        if ($part['html'] !== '') {
          $fields['field_text'] = ['value' => $part['html'], 'format' => 'basic_html'];
        }
        if (!empty($part['media_id'])) {
          $fields['field_media'] = ['target_id' => $part['media_id']];
        }
        $blocks[] = $this->block('facts', 'Facts', $fields);
        break;

      case 'callout':
        $items = [];
        foreach ($part['items'] as $c) {
          $items[] = $this->paragraph('callout_item', [
            'field_heading' => ['value' => self::plainHeading($c['heading']), 'format' => 'heading_html'],
            'field_text' => ['value' => $c['html'], 'format' => 'basic_html'],
          ] + ($c['href'] !== '' ? ['field_link' => ['uri' => self::linkUri($c['href']), 'title' => $c['title'] ?: 'Learn more']] : []));
        }
        $fields = ['field_callout' => $items];
        if (!empty($part['media_id'])) {
          $fields['field_overlay_background_image'] = ['target_id' => $part['media_id']];
        }
        $blocks[] = $this->block('callout', 'Callout', $fields);
        break;

      case 'cards':
        $items = [];
        foreach ($part['cards'] as $c) {
          $items[] = $this->paragraph('custom_card', [
            'field_heading' => ['value' => self::plainHeading($c['heading']), 'format' => 'heading_html'],
            'field_text' => ['value' => $c['text'] !== '' ? '<p>' . htmlspecialchars($c['text'], ENT_NOQUOTES) . '</p>' : '', 'format' => 'heading_html'],
            'field_link' => ['uri' => self::linkUri($c['href']), 'title' => $c['title']],
          ] + (!empty($c['fid']) && ($fid_media = $this->migratedMediaId((string) $c['fid'])) ? ['field_image' => ['target_id' => $fid_media]] : [])
            + (!empty($c['img']) && ($media = $this->mediaForSrc($c['img']['src'], $c['img']['alt'])) ? ['field_image' => ['target_id' => $media->id()]] : []));
        }
        $blocks[] = $this->block('custom_cards', 'Custom Cards', ['field_cards' => $items]
          + (trim((string) ($part['heading'] ?? '')) !== '' ? ['field_heading' => ['value' => self::plainHeading((string) $part['heading']), 'format' => 'heading_html']] : []));
        break;

      case 'link_grid':
        // Block gaps board (Michael, 2026-12-19, block-gap-link-grid-multi):
        // back-to-back headed lists are one grid, a column per list.
        if (!empty($part['lists'])) {
          $lists = [];
          foreach ($part['lists'] as $list) {
            $lists[] = $this->paragraph('link_list', [
              'field_links' => array_map(static fn($l) => ['uri' => self::linkUri($l['url']), 'title' => $l['title']], $list['links']),
              'field_list_heading' => (string) $list['heading'],
            ]);
          }
          $blocks[] = $this->block('link_grid', 'Link Grid', ['field_link_lists' => $lists]);
          $this->report(sprintf('%d headed link lists became one Link Grid (block-gap-link-grid-multi)', count($lists)));
          break;
        }
        $items = [];
        foreach ($part['links'] as $l) {
          $items[] = ['uri' => self::linkUri($l['url']), 'title' => $l['title']];
        }
        // A sidebar link field keeps its D7 heading (sidebarLinkPart()).
        $list = $this->paragraph('link_list', ['field_links' => $items, 'field_list_heading' => (string) ($part['heading'] ?? '')]);
        $blocks[] = $this->block('link_grid', 'Link Grid', ['field_link_lists' => [$list]]);
        break;

      case 'list':
        $heading = $part['heading'] !== '' ? ['field_heading' => $part['heading']] : [];
        $this->pendingShape = NULL;
        if (($part['delta'] ?? '') !== '' && $part['bundle'] !== 'resources') {
          try {
            $this->pendingShape = D7Context::viewDisplayShape((string) $part['delta']);
          }
          catch (\Exception) {
          }
        }
        if ($part['bundle'] === 'resources') {
          // Round 6: citations are Resources; Resource View, condensed (Michael:
          // Resource View is the exception to "prefer the View block").
          $rfilter = (string) ($part['filter'] ?? '');
          // call-collection-lists: "~list" shows photo, title and text rows.
          $rmode = str_ends_with($rfilter, '~list') ? 'list_item' : 'condensed';
          [$filter, $sort] = self::resourceFilterSort($rmode === 'list_item' ? substr($rfilter, 0, -5) : $rfilter);
          // Section rules board (Michael, 2026-12-03, lists): in a column or
          // sidebar, the resource card or condensed list block.
          // Dec 7 second pass (Michael's hub note, yalesite218 /publications):
          // a citation list in a column is the condensed Resource block, as it
          // is in a one-column page (Resource View, condensed), not cards.
          $slot = $this->listSlot !== '' ? $this->listSlot : ($in_columns ? 'condensed' : '');
          // call-collection-lists: photo, title and text rows keep that shape
          // in a column too (the Resources list item block fits one).
          if ($slot !== '' && $rmode === 'list_item') {
            $slot = 'list_item';
          }
          if ($slot !== '') {
            $blocks[] = $this->block("resource_$slot", 'Resource ' . ucfirst(str_replace('_', ' ', $slot)), ['field_view_params' => ['params' => self::resourceViewParams($filter, (int) ($part['limit'] ?? 0), $sort, FALSE, $slot === 'card' || $slot === 'list_item' ? $slot : 'condensed', $slot === 'list_item' ? ['show_thumbnail' => 'show_thumbnail', 'show_teaser_text' => 'show_teaser_text'] : [])]] + $heading);
            if (!empty($part['more'])) {
              $blocks[] = $this->block('button_link', 'Button Link', ['field_button_link' => [['uri' => self::linkUri($part['more']['href']), 'title' => $part['more']['text']]]]);
            }
            break;
          }
          $blocks[] = $this->block('resource_view', 'Resource View', ['field_view_resource_params' => ['params' => self::resourceViewParams($filter, (int) ($part['limit'] ?? 0), $sort, FALSE, $rmode, $rmode === 'list_item' ? ['show_thumbnail' => 'show_thumbnail', 'show_teaser_text' => 'show_teaser_text'] : [])]] + $heading);
          if (!empty($part['more'])) {
            $blocks[] = $this->block('button_link', 'Button Link', ['field_button_link' => [['uri' => self::linkUri($part['more']['href']), 'title' => $part['more']['text']]]]);
          }
          break;
        }
        // Michael (chat 2026-11-13, andovernewton): a landing page's
        // hand-picked pages are a pages View filtered by the landing page's
        // own tag; the post phase tags the pages (featured_pages state).
        if ($part['bundle'] === 'pages' && preg_match('/^tag\.(\d+):([a-z_]+)$/', (string) ($part['filter'] ?? ''), $tm)) {
          // call-collection-lists: catalog pages D7 listed by a term, a pages
          // View of the tag the post phase gives them, A to Z as in D7.
          $blocks[] = $this->block('view', 'View', ['field_view_params' => ['params' => self::viewParams('pages', $tm[1], $tm[2])]] + $heading);
          break;
        }
        if ($part['bundle'] === 'pages') {
          [$ref, $mode] = array_pad(explode(':', (string) ($part['filter'] ?? '')), 2, 'card');
          [$field, $d7_nid] = array_pad(explode('.', $ref), 2, '');
          $name = trim((string) D7Context::db()->query('SELECT title FROM {node} WHERE nid = :n', [':n' => (int) $d7_nid])->fetchField());
          if ($name === '' || !preg_match('/^field_[a-z0-9_]+$/', $field)) {
            break;
          }
          $tid = $this->term('tags', $name);
          $pending = (array) \Drupal::state()->get('ys_migrate_spike.featured_pages', []);
          $pending[$tid] = ['field' => $field, 'nid' => (int) $d7_nid];
          \Drupal::state()->set('ys_migrate_spike.featured_pages', $pending);
          $blocks[] = $this->block('view', 'View', ['field_view_params' => ['params' => self::viewParams('pages', (string) $tid, $mode)]] + $heading);
          $this->report("Landing page's hand-picked pages became a pages View (tag \"$name\", $mode); it sorts A to Z, not in D7's hand-picked order.");
          break;
        }
        // Chat board ruling (round 4): lists use the View block, preferred
        // over other dynamic blocks (except Resource View and the calendar).
        $filter = (string) ($part['filter'] ?? '');
        $period = str_starts_with($filter, '@') ? substr($filter, 1) : '';
        [$tid, $mode] = array_pad(explode(':', $period !== '' ? '' : $filter), 2, '');
        // Section rules board (Michael, 2026-12-03, lists): in a column or a
        // sidebar, the card or condensed list block (the View block only fits
        // a one-column section).
        $slot = $this->listSlot !== '' ? $this->listSlot : (!empty($part['slot']) ? (string) $part['slot'] : ($in_columns ? 'card' : ''));
        // Ruling 5 (Michael, Dec 6): "Posts - List listing block", D7's count.
        if ($mode === 'list' && $this->listSlot === '' && ($list_bundle = self::columnListBundle((string) $part['bundle'], 'list_item'))) {
          $list_params = self::viewParams($part['bundle'], $tid, 'list_item', $period, (int) ($part['limit'] ?? 0));
          if (!empty($part['offset'])) {
            $list_params = json_encode(['offset' => (int) $part['offset']] + json_decode($list_params, TRUE));
          }
          $blocks[] = $this->block($list_bundle, ucfirst(str_replace('_', ' ', $list_bundle)), ['field_view_params' => ['params' => $list_params]] + $heading);
          if (!empty($part['more'])) {
            $blocks[] = $this->block('button_link', 'Button Link', ['field_button_link' => [['uri' => self::linkUri($part['more']['href']), 'title' => $part['more']['text']]]]);
          }
          $this->report('Homepage news list D7 drew as a list became the post List block (ruling 5): ' . ($part['heading'] ?: 'untitled'));
          break;
        }
        if ($slot !== '' && ($list_bundle = self::columnListBundle((string) $part['bundle'], $slot))) {
          $slot_params = self::slotViewParams((string) $part['bundle'], (string) $tid, $slot, $period, (int) ($part['limit'] ?? 0));
          if (!empty($part['offset'])) {
            $slot_params = json_encode(['offset' => (int) $part['offset']] + json_decode($slot_params, TRUE));
          }
          $blocks[] = $this->block($list_bundle, ucfirst(str_replace('_', ' ', $list_bundle)), ['field_view_params' => ['params' => $slot_params]] + $heading);
          if (!empty($part['more'])) {
            $blocks[] = $this->block('button_link', 'Button Link', ['field_button_link' => [['uri' => self::linkUri($part['more']['href']), 'title' => $part['more']['text']]]]);
          }
          break;
        }
        $blocks[] = $this->block('view', 'View', ['field_view_params' => ['params' => self::viewParams($part['bundle'], $tid, $mode, $period, (int) ($part['limit'] ?? 0))]] + $heading);
        // Homepage board (Michael, 2026-10-24): D7's own "More news" or
        // calendar link follows the list as a button.
        if (!empty($part['more'])) {
          $blocks[] = $this->block('button_link', 'Button Link', ['field_button_link' => [['uri' => self::linkUri($part['more']['href']), 'title' => $part['more']['text']]]]);
        }
        break;

      case 'reference':
        $blocks[] = $this->block('reference_card', 'Reference Card', ['field_content_ref' => ['target_id' => $part['nid']]]);
        break;

      case 'quote':
        $fields = ['field_text' => ['value' => '<p>' . htmlspecialchars($part['text'], ENT_NOQUOTES) . '</p>', 'format' => 'heading_html']];
        if ($part['cite'] !== '') {
          $fields['field_caption'] = ['value' => '<p>' . htmlspecialchars($part['cite'], ENT_NOQUOTES) . '</p>', 'format' => 'heading_html'];
        }
        $blocks[] = $this->block('pull_quote', 'Pull Quote', $fields);
        break;

      case 'quote_callout':
      case 'flat_quote_callout':
        // Overnight Dec 15 (gap-quote-callout, proposed): a pull quote with
        // a portrait or square photo beside it is one Quote Callout. A wide
        // photo, a missing one, or a spot the block doesn't fit keeps the
        // pull quote and the image as they were.
        $qc_media = $type === 'quote_callout' ? $this->mediaForSrc($part['image']['src'], $part['image']['alt'] ?? '') : NULL;
        $qc_img = $qc_media && $qc_media->hasField('field_media_image') ? $qc_media->get('field_media_image') : NULL;
        if ($qc_img && BlockGaps::portraitish((int) $qc_img->width, (int) $qc_img->height)) {
          $fields = [
            'field_text' => ['value' => '<p>' . htmlspecialchars($part['text'], ENT_NOQUOTES) . '</p>', 'format' => 'heading_html'],
            'field_media' => ['target_id' => $qc_media->id()],
            'field_style_alignment' => $part['position'] === 'right' ? 'right' : 'left',
          ];
          if ($part['cite'] !== '') {
            $fields['field_caption'] = ['value' => '<p>' . htmlspecialchars($part['cite'], ENT_NOQUOTES) . '</p>', 'format' => 'heading_html'];
          }
          $blocks[] = $this->block('quote_callout', 'Quote Callout', $fields);
          $this->report('Pull quote beside a photo became a Quote Callout (gap-quote-callout, proposed)');
          break;
        }
        $quote = ['type' => 'quote', 'text' => $part['text'], 'cite' => $part['cite']];
        $pair = $part['position'] === 'right' ? [$quote, $part['image']] : [$part['image'], $quote];
        foreach ($pair as $p) {
          array_push($blocks, ...$this->blocksFor($p, $in_columns));
        }
        break;

      case 'audio':
      case 'flat_audio':
        // Overnight Dec 15 (gap-audio, proposed).
        $audio_uri = self::srcToUri($part['src'], $this->destDir());
        $audio = $type === 'audio' && $audio_uri ? $this->mediaFromStaged($audio_uri, 'audio', 'field_media_audio_file', '') : NULL;
        if ($audio) {
          $blocks[] = $this->block('audio', 'Audio', ['field_media' => ['target_id' => $audio->id()]]);
          $this->report('Self-hosted audio became an Audio Player (gap-audio, proposed): ' . basename($part['src']));
          break;
        }
        $file = rawurldecode(basename($part['src'])) ?: 'audio file';
        $this->report('Self-hosted audio could not be copied, kept as a note: ' . $part['src']);
        $blocks[] = $this->textBlock('<p><strong>Audio to re-upload:</strong> ' . htmlspecialchars($file, ENT_NOQUOTES)
          . '. This audio file was stored on the old site; add it here with an Audio block.</p>');
        break;

      case 'notice':
        $fields = ['field_text' => ['value' => $this->ensureDocuments($part['html']), 'format' => 'basic_html']];
        if ($part['heading'] !== '') {
          $fields['field_heading'] = ['value' => htmlspecialchars($part['heading'], ENT_NOQUOTES), 'format' => 'heading_html'];
        }
        $blocks[] = $this->block('inline_message', 'Inline Message', $fields);
        $this->report(!empty($part['rule'])
          ? 'A short "Note:" paragraph became an In-Line Message (block-gap-inline-message): ' . mb_substr(trim(html_entity_decode(strip_tags($part['html']))), 0, 60)
          : 'D7 notice became an Inline Message: ' . ($part['heading'] ?: 'untitled'));
        break;

      case 'flat_wrapped':
        // Issue 28: a heading pulled into the wrap stays above the image here.
        $lead = (string) ($part['lead'] ?? '');
        $rest = $lead !== '' && str_starts_with($part['html'], $lead) ? trim(substr($part['html'], strlen($lead))) : $part['html'];
        if ($lead !== '' && $rest !== $part['html']) {
          $blocks[] = $this->textBlock($lead);
        }
        array_push($blocks, ...$this->blocksFor(['type' => 'image', 'src' => $part['src'], 'alt' => $part['alt'], 'caption' => $part['caption'] ?? ''], TRUE));
        if ($rest !== '') {
          $blocks[] = $this->textBlock($rest);
        }
        break;

      case 'gallery':
        // Pattern ruling: several images together become a Gallery block.
        $items = [];
        foreach ($part['images'] as $img) {
          if ($media = $this->mediaForSrc($img['src'], $img['alt'])) {
            $items[] = $this->paragraph('gallery_item', ['field_media' => ['target_id' => $media->id()]] + (($img['title'] ?? '') !== '' ? ['field_heading' => $img['title']] : []));
          }
          else {
            $this->report("Gallery image not found among migrated media: {$img['src']}");
          }
        }
        if ($items) {
          $blocks[] = $this->block('gallery', 'Gallery', ['field_gallery_items' => $items]);
        }
        break;

      case 'flat_gallery':
        foreach ($part['images'] as $img) {
          array_push($blocks, ...$this->blocksFor(['type' => 'image'] + $img, TRUE));
        }
        break;

      case 'accordion':
      case 'flat_accordion':
        // Pattern ruling: accordion shortcodes become an Accordion block.
        if ($type === 'flat_accordion') {
          foreach ($part['items'] as $item) {
            $blocks[] = $this->textBlock('<h3>' . htmlspecialchars($item['heading'], ENT_NOQUOTES) . '</h3>' . $item['html']);
          }
          break;
        }
        $items = [];
        foreach ($part['items'] as $item) {
          // Loop board (call-accordion-images): photos in a pane don't show
          // (text only), so they are listed for the owner.
          if (stripos($item['html'], '<img') !== FALSE) {
            $this->report('Accordion photo not carried over (accordion panes take text only), owner to re-add if it matters: ' . ($item['heading'] ?: 'a pane') . ' (call-accordion-images)');
          }
          $text = $this->paragraph('text', ['field_text' => ['value' => $item['html'], 'format' => 'basic_html']]);
          $items[] = $this->paragraph('accordion_item', [
            'field_heading' => ['value' => $item['heading'], 'format' => 'heading_html'],
            'field_content' => [$text],
          ]);
        }
        if ($items) {
          $blocks[] = $this->block('accordion', 'Accordion', ['field_accordion_items' => $items]);
        }
        break;

      case 'divider':
        // Pattern ruling: <hr> becomes a Divider block.
        $blocks[] = $this->block('divider', 'Divider', []);
        break;

      case 'video':
        if (!self::videoExists($part['url'])) {
          // Spike ruling: dead videos are skipped and reported.
          $this->report("Video no longer exists, skipped: {$part['url']}");
          // A heading or caption BlockGaps::videoTitles() moved in stays.
          $back = ($part['heading_html'] ?? '') . ($part['caption_html'] ?? '');
          if ($back !== '') {
            $blocks[] = $this->textBlock($back);
          }
          break;
        }
        // Block gaps board (Michael, 2026-12-19, block-gap-video-heading).
        $video_fields = [];
        if (($part['heading'] ?? '') !== '') {
          $video_fields['field_heading'] = [
            'value' => htmlspecialchars($part['heading'], ENT_NOQUOTES),
            'format' => 'heading_html',
          ];
        }
        if (($part['caption_html'] ?? '') !== '') {
          $video_fields['field_text'] = ['value' => $part['caption_html'], 'format' => 'restricted_html'];
        }
        $blocks[] = $this->videoBlock($part['url'], $video_fields);
        if ($video_fields) {
          $what = array_filter([
            'heading' => isset($video_fields['field_heading']),
            'caption' => isset($video_fields['field_text']),
          ]);
          $this->report('A video\'s ' . implode(' and ', array_keys($what)) . ' moved into its Video block (block-gap-video-heading)');
        }
        break;

      case 'embed':
        // Pattern ruling: supported embeds become an Embed block.
        if ($block = $this->embedBlock($part['code'])) {
          $blocks[] = $block;
          break;
        }
        // My-maps (Michael, loop-bucket board 2026-12-21): not built; the
        // platform ticket yalesites-org/YaleSites-Internal#1315 covers it.
        $this->report(self::isMyMaps((string) $part['src'])
          ? "Google My Maps map not carried over (yalesites-org/YaleSites-Internal#1315): {$part['src']}"
          : "Embed didn't match a ys_embed source, flagged for the embed audit: {$part['src']}");
        $blocks[] = $this->placeholder($part['src']);
        break;

      case 'embed_unsupported':
        // Pattern ruling: unsupported embeds are flagged for the embed audit.
        $this->report("Unsupported embed flagged for the embed audit ({$part['host']}): {$part['src']}");
        $blocks[] = $this->placeholder($part['src']);
        break;

      case 'tabs':
        $items = [];
        foreach ($part['items'] as $item) {
          $text = $this->paragraph('text', ['field_text' => ['value' => $this->ensureDocuments($item['html']), 'format' => 'basic_html']]);
          $items[] = $this->paragraph('tab', [
            'field_heading' => ['value' => $item['heading'], 'format' => 'plain_text'],
            'field_content' => [$text],
          ]);
        }
        $blocks[] = $this->block('tabs', 'Tabs', ['field_tabs' => $items]);
        break;

      case 'newsletter_form':
        $named = $part['service'] === 'signup' ? 'signup' : $part['service'] . ' signup';
        $this->report(self::newsletterReport($part['service'], $part['action']));
        $blocks[] = $this->textBlock('<p><strong>Signup form to rebuild:</strong> this ' . htmlspecialchars($named, ENT_NOQUOTES)
          . " form couldn't come over. Rebuild it as a Microsoft Form and add it here with an Embed block.</p>");
        break;

      case 'unsupported':
        if (in_array($part['tag'], ['video', 'audio'], TRUE)) {
          // Queue ruling: the owner re-hosts self-hosted video on YouTube or
          // Vimeo. Board (round 3): leave a visible note where it was, so the
          // gap shows on the page instead of only in the report.
          $file = basename(preg_replace('/^self-hosted file /', '', $part['detail'])) ?: 'video file';
          $this->report("Dropped <{$part['tag']}>: {$part['detail']}");
          $blocks[] = $this->textBlock('<p><strong>Video to re-host:</strong> ' . htmlspecialchars(rawurldecode($file), ENT_NOQUOTES)
            . '. This video was stored on the old site; upload it to YouTube or Vimeo to show it here.</p>');
          break;
        }
        // Pattern ruling: scripts, Flash and objects are dropped and reported.
        $this->report("Dropped <{$part['tag']}>: {$part['detail']}");
        break;
    }
    return $blocks;
  }

  /**
   * Strips Word and IE conditional markup from pasted HTML.
   *
   * Hub fix (2026-10-29, batch-2): HTML pasted from Word carries
   * "<!--[if gte mso 9]>...<![endif]-->" comments (only Word or old IE read
   * them, so they go with their content) and "<![if !supportLists]>"
   * marked sections, which browsers show. Their content stays, except a
   * Word list bullet ("·", "o", "§") on its own: the text after it is the
   * item. Numbers ("1.", "a)") stay, they're the owner's numbering.
   */
  public static function wordConditionals(string $html): string {
    if (!str_contains($html, '<![') && !str_contains($html, '<!--[if')) {
      return $html;
    }
    // Downlevel-revealed wrappers: "<!--[if gte IE 9]><!-->" and "<!--<![endif]-->".
    $html = preg_replace('/<!--\[if[^\]]*\]><!-->|<!--<!\[endif\]-->/i', '', $html);
    // Downlevel-hidden comments, with what's inside.
    $html = preg_replace('/<!--\[if[^\]]*\]>.*?<!\[endif\]-->/is', '', $html);
    $html = preg_replace_callback('/<!\[if\s+!supportLists\]>(.*?)<!\[endif\]>/is', static function ($m) {
      $text = preg_replace('/[\s\x{00a0}]+/u', '', html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
      return preg_match('/^[\x{00b7}\x{2022}\x{25aa}\x{25cf}\x{00a7}o\-\x{2013}*]?$/u', $text) ? '' : $m[1];
    }, $html);
    // Any other marked section keeps its content.
    return preg_replace('/<!\[if[^\]]*\]>|<!\[endif\]>/i', '', $html);
  }

  /**
   * Lifts an [accordion] shortcode out of the boxes it sits in.
   *
   * Nursing-notes board (Michael, 2026-12-21, accordion-tags-anywhere): the
   * shortcode becomes an Accordion wherever D7 put it, not only at the top
   * of the body. Nursing's Master of Nursing page wraps it in a spacing div.
   * A box sitting next to a column with a picture is a people grid (CCAB),
   * where the people View wins over the accordion ("views > collapsable
   * content"), so that one stays as it is.
   *
   * @return int
   *   How many wrappers were lifted.
   */
  public static function liftAccordionWrappers(\DOMElement $root): int {
    $lifted = 0;
    $wrappers = ['div', 'section', 'article', 'center', 'span', 'font'];
    do {
      $changed = FALSE;
      foreach (iterator_to_array($root->getElementsByTagName('*')) as $el) {
        if ($el === $root || !$el->parentNode || !in_array(strtolower($el->tagName), $wrappers, TRUE)) {
          continue;
        }
        $opens = FALSE;
        foreach ($el->childNodes as $c) {
          if (($c instanceof \DOMElement || $c instanceof \DOMText) && preg_match('/^\[accordion[^\]]*\]$/i', self::trimSpace($c->textContent))) {
            $opens = TRUE;
            break;
          }
        }
        if (!$opens) {
          continue;
        }
        // A people grid is a row of a few columns: a picture column beside
        // the box. A picture elsewhere on the page (a photo above the text)
        // doesn't count.
        $beside_picture = FALSE;
        $row = array_filter(iterator_to_array($el->parentNode->childNodes), static fn($n) => $n instanceof \DOMElement);
        if ($el->parentNode !== $root && count($row) <= 4) {
          foreach ($row as $sib) {
            if ($sib !== $el && in_array(strtolower($sib->tagName), ['div', 'td', 'section'], TRUE) && $sib->getElementsByTagName('img')->length
              && mb_strlen(self::trimSpace($sib->textContent)) < 200) {
              $beside_picture = TRUE;
              break;
            }
          }
        }
        if ($beside_picture) {
          continue;
        }
        while ($el->firstChild) {
          $el->parentNode->insertBefore($el->firstChild, $el);
        }
        $el->parentNode->removeChild($el);
        $lifted++;
        $changed = TRUE;
        break;
      }
    } while ($changed);
    return $lifted;
  }

  /**
   * Splits body HTML into ordered parts.
   *
   * @return array<int, array<string, mixed>>
   *   Parts: text, image, wrapped, gallery, video, embed, embed_unsupported,
   *   divider, accordion, columns (cells of parts) or unsupported.
   */
  public static function splitHtml(string $html, string $dest_dir = 'd7', string $title = ''): array {
    if (trim($html) === '') {
      return [];
    }
    $html = self::dropStrayClosers(self::wordConditionals($html));
    $doc = new \DOMDocument();
    libxml_use_internal_errors(TRUE);
    $doc->loadHTML('<?xml encoding="utf-8"?><div id="spike-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $root = $doc->getElementById('spike-root') ?? $doc->documentElement;
    self::$splitNotes = [];

    // Block gaps board (Michael, 2026-12-19): typed lines become <hr> and
    // quote-styled paragraphs <blockquote>, before divParagraphs() drops the
    // styles and classes they're found by.
    if (BlockGaps::drawnLines($doc, $root)) {
      self::$splitNotes[] = 'A line D7 drew with typed dashes, a border or a line image became a Divider (block-gap-divider)';
    }
    if (BlockGaps::styledQuotes($doc, $root)) {
      self::$splitNotes[] = 'A quote-styled or italic quoted paragraph became a Quote block (block-gap-quote-classed)';
    }
    // Cycle 1 (changlab /people): a small envelope icon as an email link
    // became a full-width image. The link keeps words instead: the icon's
    // alt text, else "Email".
    foreach (iterator_to_array($doc->getElementsByTagName('img')) as $img) {
      if ($img->parentNode && ($mail = self::mailIconText($img)) !== NULL) {
        $img->parentNode->replaceChild($doc->createTextNode($mail), $img);
      }
    }
    self::unclosedHeadings($root);
    self::proseHeadings($root);
    self::fileLinkHeadings($doc, $root);
    self::shiftH1($doc, $root);
    self::divParagraphs($doc, $root);
    self::numberedParagraphs($doc, $root);
    self::invertedCapsHeaders($root);
    self::mailtoShownAddress($root);
    self::mergeAdjacentLinks($root);
    self::emptyLinks($root);
    self::proseSubSup($root);
    self::listItemParagraphs($root);
    self::nameLinesToList($doc, $root);
    // Sample-30 fix (Dec 6): bold-only labels (dates, greetings, "Dear
    // Colleagues") stay bold text; only real headings are re-leveled.
    // boldParagraphsToHeadings() is no longer called.
    // Demo board round 3 (Michael, Dec 8): lines Editoria11y flags as
    // possible headings become headings (fakeHeadings()); dates, greetings,
    // lead-ins and name lists still stay bold.
    self::emphasisLines($doc, $root);
    self::joinSplitBoldLines($root);
    self::fakeHeadings($doc, $root);
    self::anchorTargets($doc, $root);
    self::definitionLists($doc, $root);
    if (BlockGaps::markLinkGrids($doc, $root)) {
      self::$splitNotes[] = 'Back-to-back headed link lists became one Link Grid, a column per list (block-gap-link-grid-multi)';
    }
    if (self::liftAccordionWrappers($root)) {
      self::$splitNotes[] = 'An accordion shortcode inside a box was lifted out so it became an Accordion (accordion-tags-anywhere)';
    }

    $pieces = [];
    $children = iterator_to_array($root->childNodes);
    for ($i = 0; $i < count($children); $i++) {
      $child = $children[$i];
      // Pattern ruling: [accordion] ... [/accordion] shortcodes become an
      // Accordion block, one item per <h3>.
      // Day round 16 (nursing): the tag can be a bare text node between divs.
      if (($child instanceof \DOMElement || $child instanceof \DOMText) && preg_match('/^\[accordion[^\]]*\]$/i', trim($child->textContent))) {
        $items = [];
        for ($i++; $i < count($children); $i++) {
          $node = $children[$i];
          if (($node instanceof \DOMElement || $node instanceof \DOMText) && preg_match('/^\[\/accordion\]$/i', trim($node->textContent))) {
            break;
          }
          if ($node instanceof \DOMElement && in_array(strtolower($node->tagName), ['h2', 'h3', 'h4'], TRUE)) {
            $items[] = ['heading' => self::trimSpace(preg_replace('/\s+/u', ' ', $node->textContent)), 'html' => ''];
            continue;
          }
          if (!$items) {
            // Day round 16 (legacy.yalesites): content before the first
            // heading stays above the accordion. No invented "More" item
            // (no-new-content rule); blank space is dropped.
            if (self::trimSpace($node->textContent) !== '' || ($node instanceof \DOMElement && $node->getElementsByTagName('img')->length + $node->getElementsByTagName('iframe')->length)) {
              array_push($pieces, ...self::walk($node, $dest_dir));
            }
            continue;
          }
          foreach (self::walk($node, $dest_dir) as $p) {
            if ($p['type'] === 'text') {
              $items[count($items) - 1]['html'] .= $p['html'];
            }
            // Loop board (Michael, 2026-12-21, call-accordion-images): an
            // Accordion pane takes text only; a photo in it is listed for
            // the owner to re-add.
            elseif (in_array($p['type'], ['image', 'wrapped', 'portrait_spotlight'], TRUE)) {
              self::$splitNotes[] = 'Accordion photo not carried over (accordion panes take text only), owner to re-add if it matters: ' . ($items[count($items) - 1]['heading'] ?: 'a pane') . ' (call-accordion-images)';
            }
          }
        }
        $items = array_map(static fn($it) => [
          'heading' => $it['heading'],
          'html' => trim($it['html']),
        ], $items);
        $items = array_values(array_filter($items, static fn($it) => $it['heading'] !== '' || $it['html'] !== ''));
        $pieces[] = ['type' => 'accordion', 'items' => $items];
        continue;
      }
      array_push($pieces, ...self::walk($child, $dest_dir));
    }
    // Block playbook gap rules (overnight Dec 15, #12, proposed): FAQ
    // accordions, quote callouts and media grids. See BlockGaps.
    return BlockGaps::apply(self::headLinkGrids(self::redundantImageLinks(self::mergeOfficeHours(self::mergeText($pieces)))), self::$splitNotes, BlockGaps::faqPage($title, $html));
  }

  /**
   * A D7 view title usable as a page title, or ''.
   *
   * Titles with a views argument placeholder (%1, !1) or a token ([...])
   * change per request, so they aren't one page title.
   */
  public static function plainViewTitle(string $title): string {
    $title = self::trimSpace(html_entity_decode(strip_tags($title), ENT_QUOTES | ENT_HTML5));
    return preg_match('/[%!]\d|\[[a-z_:-]+\]/i', $title) ? '' : mb_substr($title, 0, 255);
  }

  /**
   * Back-to-back Office Hours parts become one.
   *
   * Loop round 11 (walpole "Hours" block): D7 put each line in its own
   * paragraph (MON - TUE, WED, THU - FRI), so each became its own Office
   * Hours block, each with its own "Closed now" badge. Office Hours parts
   * with only blank text between them are one block, in D7's order.
   */
  public static function mergeOfficeHours(array $parts): array {
    $out = [];
    $last = NULL;
    foreach ($parts as $part) {
      $type = $part['type'] ?? '';
      $blank = $type === 'text' && self::trimSpace(html_entity_decode(strip_tags((string) ($part['html'] ?? '')), ENT_QUOTES | ENT_HTML5)) === '';
      if ($type === 'office_hours' && $last !== NULL && ($out[$last]['type'] ?? '') === 'office_hours') {
        $out[$last]['hours'] = array_merge($out[$last]['hours'], $part['hours']);
        // Blank text between two of them goes.
        $out = array_slice($out, 0, $last + 1);
        continue;
      }
      $out[] = $part;
      if ($type === 'office_hours') {
        $last = count($out) - 1;
      }
      elseif (!$blank) {
        $last = NULL;
      }
    }
    return $out;
  }

  /**
   * Drops a linked image's link when it adds nothing (Dec 7 leftover fix).
   *
   * Sample 30 (yalesite561 homepage, yalesite317 in-the-media): D7 linked an
   * image to the same address as the text link right above or below it, or
   * to the image file itself. Each became an extra "Learn more" link under
   * the Image block. The link goes when it points at an image file or when
   * the text next to the image already links to the same address; a linked
   * image whose link is found nowhere else keeps its link.
   */
  public static function redundantImageLinks(array $parts): array {
    $norm = static fn(string $h): string => rtrim(preg_replace('#^(https?:)?//(www\.)?#i', '', trim(html_entity_decode($h, ENT_QUOTES | ENT_HTML5))), '/');
    $hrefs = static function (array $part) use ($norm): array {
      if (($part['type'] ?? '') !== 'text' || !preg_match_all('/href="([^"]*)"/i', (string) $part['html'], $m)) {
        return [];
      }
      return array_map($norm, $m[1]);
    };
    foreach ($parts as $i => $part) {
      if (($part['type'] ?? '') !== 'image' || empty($part['link'])) {
        continue;
      }
      $link = $norm((string) $part['link']);
      $path = strtolower(rawurldecode((string) parse_url(html_entity_decode((string) $part['link']), PHP_URL_PATH)));
      $image_file = (bool) preg_match('/\.(jpe?g|png|gif|webp|bmp|tiff?|svg)$/', $path);
      $nearby = in_array($link, array_merge($hrefs($parts[$i - 1] ?? []), $hrefs($parts[$i + 1] ?? [])), TRUE);
      if ($image_file || $nearby) {
        $parts[$i]['link'] = '';
        $parts[$i]['link_text'] = '';
        self::$splitNotes[] = 'Image link dropped (' . ($image_file ? 'it pointed at the image file' : 'the text beside it already links there') . ')';
      }
    }
    return $parts;
  }

  /**
   * Merges neighbouring text pieces; floated images absorb the text after them.
   */
  private static function mergeText(array $pieces): array {
    $parts = [];
    $text = '';
    $flush = static function () use (&$text, &$parts): void {
      $clean = trim(preg_replace('/(<p>\s*(&nbsp;|\x{00a0})?\s*<\/p>\s*)+/u', '', $text) ?? '');
      if ($clean !== '' && self::trimSpace(html_entity_decode(strip_tags($clean))) !== '') {
        $parts[] = ['type' => 'text', 'html' => $clean];
      }
      $text = '';
    };
    // Michael (chat 2026-12-18, issue 28): a heading or bold label right above
    // a floated image's paragraph goes in the Wrapped Image with it, so it
    // sits beside the photo as in D7. Kept as 'lead' so a column fallback
    // (flat_wrapped) can still put it above the image.
    $close = static function (array $wrap) use (&$text, &$parts, $flush): void {
      $lead = $wrap['lead'] ?? '';
      unset($wrap['lead']);
      $wrap['html'] = trim($wrap['html']);
      if ($lead !== '' && $wrap['absorbed']) {
        // The image wrapped the next heading (hebrew ruling): in D7 it floats
        // beside that heading, so the lead stays above as text.
        $text = $lead;
        $flush();
      }
      elseif ($lead !== '') {
        $wrap['lead'] = $lead;
        $wrap['html'] = $lead . $wrap['html'];
      }
      unset($wrap['absorbed']);
      $parts[] = $wrap;
    };
    $wrap = NULL;
    foreach ($pieces as $piece) {
      if ($wrap !== NULL) {
        // Spike ruling: text after a wrapped image keeps wrapping until the
        // next heading or non-text piece.
        // POC round 2 (board, hebrew Subpage 1): an image floated just before a
        // heading wraps that heading and its text, instead of wrapping nothing.
        if ($piece['type'] === 'text' && (!($heading = (bool) preg_match('/^\s*<h[2-6]/', $piece['html'])) || trim(strip_tags($wrap['html'])) === '')) {
          $wrap['absorbed'] = $wrap['absorbed'] || ($heading && trim(strip_tags($wrap['html'])) === '');
          $wrap['html'] .= $piece['html'];
          continue;
        }
        $close($wrap);
        $wrap = NULL;
      }
      if ($piece['type'] === 'text') {
        $text .= $piece['html'];
        continue;
      }
      $lead = '';
      if ($piece['type'] === 'wrapped' && preg_match(self::WRAP_LEAD, $text, $m, PREG_OFFSET_CAPTURE) && self::trimSpace(html_entity_decode(strip_tags($m[1][0]))) !== '') {
        $lead = trim($m[1][0]);
        $text = substr($text, 0, $m[0][1]);
      }
      $flush();
      if ($piece['type'] === 'wrapped') {
        $wrap = $piece + ['lead' => $lead, 'absorbed' => FALSE];
        continue;
      }
      unset($piece['float']);
      $parts[] = $piece;
    }
    if ($wrap !== NULL) {
      $close($wrap);
    }
    $flush();
    return $parts;
  }

  /**
   * Turns a DOM node into ordered pieces.
   *
   * @return array<int, array<string, mixed>>
   *   Pieces (text pieces carry an html fragment).
   */
  private static function walk(\DOMNode $node, string $dest_dir): array {
    if ($node instanceof \DOMText) {
      // Spike ruling: collapse whitespace; basic_html's filter_autop would
      // turn D7's "<br />\n" into two breaks. Round 2 (developers): not inside
      // <pre>, where line breaks are the content (code samples ran together);
      // filter_autop leaves <pre> alone.
      for ($up = $node->parentNode, $in_pre = FALSE; $up && !$in_pre; $up = $up->parentNode) {
        $in_pre = $up instanceof \DOMElement && strtolower($up->tagName) === 'pre';
      }
      // ->data, not ->wholeText: wholeText is the text of every adjacent text
      // node, so two side by side (left by a DOM edit) each printed both.
      $text = $in_pre ? $node->data : preg_replace('/\s+/u', ' ', $node->data);
      return [['type' => 'text', 'html' => htmlspecialchars($text, ENT_NOQUOTES)]];
    }
    if (!$node instanceof \DOMElement) {
      return [];
    }
    $tag = strtolower($node->tagName);

    if ($tag === 'hr') {
      return [['type' => 'divider']];
    }
    if ($tag === 'img') {
      // Pasted image data D7's filter broke never showed on D7: skip quietly.
      if (preg_match('#^image/[a-z]+;base64,#i', trim((string) $node->getAttribute('src')))) {
        return [];
      }
      // Night-calls board (Michael, 2026-10-25): an icon under 100 pixels
      // beside its own words (Title IX's lock by "Confidential") is left out
      // and logged; YaleSites would show it full width
      // (yalesites-org/YaleSites-Internal#1954).
      if (self::isTinyIcon($node, $dest_dir)) {
        return [['type' => 'unsupported', 'tag' => 'img', 'detail' => 'icon under 100 pixels beside its own words, left out: ' . $node->getAttribute('src')]];
      }
      return [self::imagePiece($node)];
    }
    if ($tag === 'iframe') {
      return [self::iframePiece($node)];
    }
    // POC round 2 (board, hebrew): self-hosted HTML5 video. YaleSites' video
    // block only plays YouTube and Vimeo, so this needs a ruling; report the file.
    if (in_array($tag, ['video', 'audio'], TRUE)) {
      $src = $node->getAttribute('src');
      foreach ($node->getElementsByTagName('source') as $source) {
        $src = $src ?: $source->getAttribute('src');
      }
      // Overnight Dec 15 (gap-audio, proposed): self-hosted audio goes into
      // an Audio Player instead of a "video to re-host" note.
      if ($tag === 'audio' && preg_match('/\.(mp3|wav|aac)(\?.*)?$/i', (string) $src)) {
        return [['type' => 'audio', 'src' => preg_replace('/[?#].*$/', '', (string) $src)]];
      }
      return [['type' => 'unsupported', 'tag' => $tag, 'detail' => 'self-hosted file ' . preg_replace('/#.*$/', '', (string) $src)]];
    }
    // Round 4 (ygdp): a <style> block in the body never showed as text on D7;
    // unwrapping it printed raw CSS at the top of five pages.
    if (in_array($tag, ['style', 'link', 'meta'], TRUE)) {
      return [];
    }
    // Gap board (Michael, 2026-10-30, tabs-quicktabs): a Quick Tabs set of
    // text tabs (quicktabsHtml) is one Tabs block, a tab per D7 tab.
    if ($tag === 'div' && $node->hasAttribute('data-spike-tabs')) {
      $items = [];
      foreach ($node->childNodes as $tab) {
        if ($tab instanceof \DOMElement && $tab->hasAttribute('data-spike-tab')) {
          $html = '';
          foreach (self::mergeText(self::walkChildren($tab, $dest_dir)) as $p) {
            $html .= $p['type'] === 'text' ? $p['html'] : '';
          }
          $items[] = ['heading' => $tab->getAttribute('data-spike-tab'), 'html' => trim($html)];
        }
      }
      return $items ? [['type' => 'tabs', 'items' => $items]] : [];
    }
    // Block gaps board (Michael, 2026-12-19, block-gap-link-grid-multi):
    // back-to-back headed link lists (BlockGaps::markLinkGrids()).
    if ($tag === 'div' && $node->hasAttribute('data-spike-linkgrid')) {
      return [BlockGaps::linkGridLists($node)];
    }
    // Block gaps board (Michael, 2026-12-19, block-gap-inline-message): a
    // short "Note:" paragraph is an In-Line Message.
    if ($tag === 'p' && BlockGaps::shortNote($node)) {
      $kids = self::mergeText(self::walkChildren($node, $dest_dir));
      if ($kids && !array_filter($kids, static fn($k) => $k['type'] !== 'text')) {
        return [
          [
            'type' => 'notice',
            'heading' => '',
            'html' => '<p>' . implode('', array_column($kids, 'html')) . '</p>',
            'rule' => 'block-gap-inline-message',
          ],
        ];
      }
    }
    // Gap board (Michael, 2026-10-30, newsletter-embedded-forms): a signup
    // form pasted into the page leaves a placeholder; the owner rebuilds it
    // as a Microsoft Form.
    // Demo board round 3 (Michael, Dec 8, CBB "Apply through GSAS"): a
    // button D7 drew (a one-button form going to a page, or a paragraph that
    // is only a link styled as a button) is a Button Link where it was.
    if (in_array($tag, ['form', 'p', 'div'], TRUE) && ($button = self::buttonPiece($node))) {
      return [$button];
    }
    if ($tag === 'form' && ($service = self::newsletterService($node))) {
      return [['type' => 'newsletter_form', 'service' => $service, 'action' => trim((string) $node->getAttribute('action'))]];
    }
    if (in_array($tag, self::UNSUPPORTED_TAGS, TRUE)) {
      return [[
        'type' => 'unsupported',
        'tag' => $tag,
        'detail' => (string) ($node->getAttribute('src') ?: $node->getAttribute('data') ?: substr(trim($node->textContent), 0, 80)),
      ],
      ];
    }
    if ($tag === 'br') {
      return [['type' => 'text', 'html' => '<br>']];
    }
    // Chat board ruling (round 4, stem-perl): two images side by side with no
    // text, fitting the page width, are one picture on D7: merge them.
    // Board 2026-10-24 (Michael): D7 homepage cards (a mini panel of
    // heading + line + link blocks, Title IX) become a Custom Cards block.
    // Night-calls board (Michael, 2026-10-25): a short notice above the body
    // (marker from withContentBlocks) becomes an Inline Message.
    if ($tag === 'div' && $node->hasAttribute('data-spike-band')) {
      $inner = self::mergeText(self::walkChildren($node, $dest_dir));
      return $inner ? [['type' => 'band', 'color' => (string) $node->getAttribute('data-spike-band'), 'parts' => $inner]] : [];
    }
    if ($tag === 'div' && $node->hasAttribute('data-spike-side') && ($side = self::sidePieces($node, $dest_dir)) !== NULL) {
      return $side;
    }
    if ($tag === 'div' && $node->hasAttribute('data-spike-emphasis')) {
      $inner = '';
      foreach ($node->childNodes as $c) {
        $inner .= $node->ownerDocument->saveHTML($c);
      }
      return trim(strip_tags($inner)) !== '' ? [['type' => 'emphasized', 'html' => trim($inner)]] : [];
    }
    if ($tag === 'div' && $node->hasAttribute('data-spike-notice')) {
      $kids = self::mergeText(self::walkChildren($node, $dest_dir));
      if ($kids && !array_filter($kids, static fn($k) => $k['type'] !== 'text')) {
        return [['type' => 'notice', 'heading' => (string) $node->getAttribute('data-spike-notice'), 'html' => implode('', array_column($kids, 'html'))]];
      }
      return $kids;
    }
    // Sidebar boxes ruling (yalesites-org/d7-migration#45): a D7 link field
    // (D7Context::linkFieldHtml()) is a Quick Links block.
    if ($tag === 'div' && $node->hasAttribute('data-spike-quicklinks')) {
      $links = [];
      foreach ($node->getElementsByTagName('a') as $a) {
        $href = trim((string) $a->getAttribute('href'));
        if ($href !== '') {
          $links[] = ['href' => $href, 'title' => self::trimSpace((string) $a->textContent) ?: $href];
        }
      }
      if ($links) {
        return [['type' => 'quick_links', 'heading' => (string) $node->getAttribute('data-spike-quicklinks'), 'html' => '', 'links' => $links, 'media_id' => NULL]];
      }
      return [];
    }
    if ($tag === 'div' && $node->hasAttribute('data-spike-cards')) {
      $cards = [];
      foreach ($node->childNodes as $child) {
        if ($child instanceof \DOMElement && ($card = self::cardPiece($child, $node->getAttribute('data-spike-cards') === 'long' ? 800 : 300))) {
          $cards[] = $card;
        }
      }
      if ($cards) {
        return [['type' => 'cards', 'cards' => $cards]];
      }
    }
    // Rule gaps (Michael, 2026-12-03, office-hours): a paragraph that is only
    // office hours (days plus times on every line) is an Office Hours block.
    if ($tag === 'p' && ($hours = self::parseOfficeHours(self::brLines($node))) !== NULL) {
      return [['type' => 'office_hours', 'hours' => $hours]];
    }
    if (in_array($tag, ['p', 'div'], TRUE) && ($merged = self::mergedPiece($node))) {
      return [$merged];
    }
    // Pattern ruling: several images together (3+, little text) -> Gallery.
    if (in_array($tag, ['p', 'div', 'td', 'figure'], TRUE) && ($gallery = self::galleryPiece($node))) {
      return [$gallery];
    }
    // Pattern ruling: layout tables and div columns -> column sections.
    if ($tag === 'table' && self::isLayoutTable($node)) {
      return self::tableColumns($node, $dest_dir);
    }
    // Dec 7 second pass (yalesite801 faculty searches page): a table kept as
    // a table but used to lay out the page (headings inside its cells) is
    // flagged for the owner.
    if ($tag === 'table' && self::tableHoldsHeadings($node)) {
      self::$splitNotes[] = 'Table used for page layout (headings inside its cells) kept as a table: rebuild it as headings and text, since layout tables read badly on phones and with screen readers';
    }
    if (in_array($tag, ['div', 'section'], TRUE) && ($cols = self::columnChildren($node))) {
      // Section rules board (Michael, 2026-12-03, side-by-side): three or
      // more boxes of the same shape are Custom Cards, not columns.
      if ($cards = self::repeatingCards($cols)) {
        return [$cards];
      }
      return [[
        'type' => 'columns',
        'cells' => array_map(
        static fn(\DOMElement $c) => self::flattenColumns(self::mergeText(self::walkChildren($c, $dest_dir))), $cols),
      ],
      ];
    }
    // Queue ruling (POC round 2): D7 news/events lists placed by the body
    // become Post List / Event List blocks (marker from withContentBlocks).
    if ($tag === 'p' && preg_match('/^\[\[spike:(post_list|event_list|profiles|resources|pages):(.*)\]\]$/s', trim($node->textContent), $m)) {
      // Round 6: profiles|<affiliation tid>|<heading>, resources||<heading>.
      // Homepage board: ...|<heading>|<limit>|<more link url>|<more link text>.
      [$filter, $heading, $limit, $href, $text] = str_contains($m[2], '|') ? array_pad(explode('|', $m[2], 5), 5, '') : ['', $m[2], '', '', ''];
      // Demo board round 3: "!view-display" after the filter names the D7
      // view the list came from (markerWithDelta()).
      $delta = '';
      if (preg_match('/^(.*)!([A-Za-z0-9_\-]+)$/s', trim($filter), $dm)) {
        [$filter, $delta] = [$dm[1], $dm[2]];
      }
      return [[
        'type' => 'list',
        'bundle' => $m[1],
        'heading' => trim($heading),
        'filter' => trim($filter),
        'delta' => $delta,
        'limit' => (int) $limit,
        'more' => trim($href) !== '' ? ['href' => html_entity_decode(trim($href)), 'text' => html_entity_decode(trim($text))] : NULL,
      ],
      ];
    }
    // Batch-2 calls board: a reference card of a profile (letterPerson()).
    // yale.edu inside pages (Michael, chat 2026-12-14): a picked section.
    if ($tag === 'p' && preg_match('/^\[\[spike:section:(\d+)\]\]$/', trim($node->textContent), $m)) {
      return [['type' => 'section', 'nid' => (int) $m[1]]];
    }
    if ($tag === 'p' && preg_match('/^\[\[spike:reference:(\d+)\]\]$/', trim($node->textContent), $m)) {
      return [['type' => 'reference', 'nid' => (int) $m[1]]];
    }
    // Board ruling (POC round 2, hebrew Subpage 2): a blockquote that reads as
    // a quote becomes a Pull Quote. Long or structured ones stay as text.
    if ($tag === 'blockquote' && ($quote = self::quotePiece($node))) {
      return [$quote];
    }
    // Pattern ruling: image with a caption -> Image block with its caption.
    if ($caption = self::captionPiece($node)) {
      return [$caption];
    }
    // Pattern ruling: a linked image -> Image block + a link below it.
    if ($tag === 'a' && ($img = self::soleImage($node)) && trim($node->textContent) === '') {
      return [
        self::imagePiece($img) + [
          'link' => (string) $node->getAttribute('href'),
          'link_text' => trim((string) $node->getAttribute('title')),
        ],
      ];
    }

    // Board (POC round 2): link lists of 6+ items become a Link Grid.
    if (in_array($tag, ['ul', 'ol'], TRUE) && ($grid = self::linkGridPiece($node))) {
      return [$grid];
    }
    $children = self::walkChildren($node, $dest_dir);
    $own_anchor = trim((string) $node->getAttribute('id'));
    if ($own_anchor !== '' && preg_match('/^[A-Za-z][\w:.-]*$/', $own_anchor) && !preg_match('/^(a|h[2-6])$/', $tag)) {
      // An id on another element: keep it as an empty anchor before its content.
      array_unshift($children, ['type' => 'text', 'html' => '<a id="' . htmlspecialchars($own_anchor, ENT_QUOTES) . '"></a>']);
    }
    if (!in_array($tag, self::KEEP_TAGS, TRUE)) {
      return $children;
    }
    $attrs = '';
    // Queue ruling (POC round 2): jump links keep working, so anchor targets
    // keep their ids (basic_html allows id on <a> and h2-h6).
    $anchor = trim((string) ($node->getAttribute('id') ?: ($tag === 'a' ? $node->getAttribute('name') : '')));
    $anchor = preg_match('/^[A-Za-z][\w:.-]*$/', $anchor) ? $anchor : '';
    if ($anchor !== '' && ($tag === 'a' || preg_match('/^h[2-6]$/', $tag))) {
      $attrs .= ' id="' . htmlspecialchars($anchor, ENT_QUOTES) . '"';
      $anchor = '';
    }
    if ($tag === 'a' && $node->hasAttribute('href')) {
      // .=: a link that is also a jump target (Word footnotes) keeps its id.
      $attrs .= ' href="' . htmlspecialchars(self::documentHref((string) $node->getAttribute('href'), $dest_dir), ENT_QUOTES) . '"';
    }
    if (in_array($tag, ['th', 'td'], TRUE)) {
      foreach (['colspan', 'rowspan'] as $a) {
        if ($node->hasAttribute($a)) {
          $attrs .= " $a=\"" . (int) $node->getAttribute($a) . '"';
        }
      }
    }
    // A floated image inside a paragraph: the paragraph wraps around it.
    // Dec 7 second pass (yalesite218 /bio): not for an inline tag (a span
    // around the image): the image passes up to the enclosing paragraph, so
    // the whole paragraph wraps it instead of being split in two.
    $non_text = array_values(array_filter($children, static fn($c) => $c['type'] !== 'text'));
    if (!in_array($tag, ['span', 'a', 'strong', 'b', 'em', 'i', 'sup', 'sub', 'cite', 'code'], TRUE) && count($non_text) === 1 && $non_text[0]['type'] === 'image' && (!empty($non_text[0]['float']) || !empty($non_text[0]['small']))) {
      $inner = trim(implode('', array_map(static fn($c) => $c['html'], array_filter($children, static fn($c) => $c['type'] === 'text'))));
      $img = $non_text[0];
      return [[
        'type' => 'wrapped',
        'src' => $img['src'],
        'alt' => $img['alt'],
        'caption' => $img['caption'] ?? '',
        'position' => $img['float'] ?? 'left',
        'small' => !empty($img['small']),
        'width' => $img['width'] ?? 0,
        'floated' => !empty($img['float']),
        'html' => $inner === '' ? '' : "<$tag$attrs>$inner</$tag>",
      ],
      ];
    }
    // Wrap each run of text in this tag; other pieces pass through between.
    $out = [];
    $run = '';
    foreach ($children as $child) {
      if ($child['type'] === 'text') {
        $run .= $child['html'];
        continue;
      }
      if ($run !== '') {
        $out[] = ['type' => 'text', 'html' => "<$tag$attrs>$run</$tag>"];
        $run = '';
      }
      $out[] = $child;
    }
    if ($run !== '' || !$out) {
      $out[] = ['type' => 'text', 'html' => "<$tag$attrs>$run</$tag>"];
    }
    return $out;
  }

  /**
   * Walks an element's children.
   */
  private static function walkChildren(\DOMNode $node, string $dest_dir): array {
    $out = [];
    foreach (iterator_to_array($node->childNodes) as $child) {
      array_push($out, ...self::walk($child, $dest_dir));
    }
    return $out;
  }

  /**
   * A heading or bold-only label paragraph at the very end of a text run.
   *
   * Issue 28: it moves into the Wrapped Image that follows it.
   */
  private const WRAP_LEAD = '#(<h([2-6])\b[^>]*>(?:(?!</?h[2-6]\b).)*</h\2>|<p\b[^>]*>\s*<(strong|b)>[^<]{1,80}</\3>\s*</p>)\s*$#s';

  /**
   * Widest an image D7 draws can be and still come over Small.
   */
  const SMALL_IMAGE_PX = 240;

  /**
   * Widest a no-alt image beside a sidebar can be and count as decoration.
   *
   * Loop board call-small-image-beside-sidebar: walpole's hand is 100px.
   */
  const DECORATIVE_PX = 120;

  /**
   * The width D7 draws an image at, from its style or width attribute.
   */
  public static function drawnWidth(\DOMElement $img): ?int {
    if (preg_match('/(?:^|;)\s*width\s*:\s*(\d+)px/i', (string) $img->getAttribute('style'), $m)) {
      return (int) $m[1];
    }
    $w = trim((string) $img->getAttribute('width'));
    if (ctype_digit($w)) {
      return (int) $w;
    }
    // Sample-30 fix (Dec 6): an image with no width set is drawn at its file
    // size; D7's resize module names that file "-WxH", and core's thumbnail
    // and medium styles are 100 and 220 pixels wide.
    $src = (string) $img->getAttribute('src');
    if (preg_match('#/resize/.*-(\d+)x\d+\.[a-z]+(\?|$)#i', $src, $m)) {
      return (int) $m[1];
    }
    if (preg_match('#/styles/(thumbnail|medium)/#', $src, $m)) {
      return $m[1] === 'thumbnail' ? 100 : 220;
    }
    return NULL;
  }

  /**
   * An image piece, with float (left/right) when it floats.
   */
  private static function imagePiece(\DOMElement $img): array {
    $piece = [
      'type' => 'image',
      'src' => (string) $img->getAttribute('src'),
      'alt' => trim((string) $img->getAttribute('alt')),
    ];
    if ($float = self::floatOf($img)) {
      $piece['float'] = $float;
    }
    // Michael (chat 2026-11-13, andovernewton signature): an image D7 draws
    // narrow (a signature, an icon) stays small.
    if (($w = self::drawnWidth($img)) && $w <= self::SMALL_IMAGE_PX) {
      $piece['small'] = TRUE;
      $piece['width'] = $w;
    }
    // Board (POC round 2, rotc): the Yale D7 theme shows an image's title as
    // its caption, so it comes over as the caption.
    $title = trim(preg_replace('/\s+/u', ' ', (string) $img->getAttribute('title')));
    if ($title !== '' && $title !== $piece['alt']) {
      $piece['caption'] = $title;
    }
    return $piece;
  }

  /**
   * An iframe piece: video, supported embed, or unsupported embed.
   */
  private static function iframePiece(\DOMElement $frame): array {
    $src = (string) $frame->getAttribute('src');
    if ($video = self::videoUrl($src)) {
      return ['type' => 'video', 'url' => $video];
    }
    $host = self::hostOf($src);
    foreach (self::EMBED_HOSTS as $ok) {
      if ($host === $ok || str_ends_with($host, '.' . $ok)) {
        return ['type' => 'embed', 'src' => $src, 'code' => $frame->ownerDocument->saveHTML($frame)];
      }
    }
    return ['type' => 'embed_unsupported', 'src' => $src, 'host' => $host];
  }

  /**
   * A gallery piece if the element holds 3+ images and little text.
   */

  /**
   * Exactly two images side by side, no text, together at most page width.
   */
  public static function mergedPiece(\DOMElement $el): ?array {
    $imgs = iterator_to_array($el->getElementsByTagName('img'));
    if (count($imgs) !== 2 || self::trimSpace(html_entity_decode($el->textContent)) !== '') {
      return NULL;
    }
    $width = 0;
    foreach ($imgs as $img) {
      if (self::floatOf($img)) {
        return NULL;
      }
      $w = (int) $img->getAttribute('width') ?: (preg_match('/width\s*:\s*(\d+)px/i', (string) $img->getAttribute('style'), $m) ? (int) $m[1] : 0);
      if (!$w) {
        return NULL;
      }
      $width += $w;
    }
    if ($width > 980) {
      return NULL;
    }
    return ['type' => 'merged', 'images' => array_map(static fn($i) => ['src' => (string) $i->getAttribute('src'), 'alt' => trim((string) $i->getAttribute('alt'))], $imgs)];
  }

  /**
   * A short D7 notice, marked for an Inline Message; NULL when it isn't one.
   *
   * Night-calls board (Michael, 2026-10-25): a hand-typed block that only
   * links to a page or file (privacy's "NEWS": a PDF and a video) is a notice,
   * not news. Real news items are nodes and never come through here. A notice
   * is 1 to 3 short paragraphs, each with a link, and nothing else: no images,
   * lists, tables, headings or embeds.
   */
  public static function noticeHtml(string $title, string $body): ?string {
    if (trim($body) === '' || preg_match('/<(img|iframe|table|ul|ol|h[1-6]|form|script|video|object|embed)\b/i', $body)) {
      return NULL;
    }
    $doc = new \DOMDocument();
    libxml_use_internal_errors(TRUE);
    $doc->loadHTML('<?xml encoding="utf-8"?><div id="n">' . $body . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $root = $doc->getElementById('n');
    $clean = static fn(string $t): string => self::trimSpace(preg_replace('/\s+/u', ' ', html_entity_decode($t)));
    if (!$root || mb_strlen($clean($root->textContent)) > 400) {
      return NULL;
    }
    $paras = 0;
    foreach (iterator_to_array($root->childNodes) as $child) {
      if ($child instanceof \DOMText && $clean($child->textContent) === '') {
        continue;
      }
      if (!$child instanceof \DOMElement || !in_array(strtolower($child->tagName), ['p', 'div'], TRUE)) {
        return NULL;
      }
      if ($clean($child->textContent) === '') {
        continue;
      }
      if (!$child->getElementsByTagName('a')->length || ++$paras > 3) {
        return NULL;
      }
    }
    return $paras ? '<div data-spike-notice="' . htmlspecialchars($title, ENT_QUOTES) . '">' . $body . '</div>' : NULL;
  }

  /**
   * A heading that holds prose becomes a paragraph.
   *
   * Cycle 7 (OIS homepage): D7 styled h5 as small capitals, so editors typed
   * whole paragraphs and a "Dear Class of 2030," salutation as h5. An h5 or
   * h6 over 160 characters, of 6 or more words ending in "." or "!", or
   * ending in a comma reads as text. Larger headings keep the emphasized-line
   * rule, and questions stay headings (FAQ accordions).
   */
  public static function proseHeadings(\DOMElement $root): int {
    $changed = 0;
    foreach (iterator_to_array((new \DOMXPath($root->ownerDocument))->query('.//h5|.//h6', $root)) as $h) {
      $text = trim(preg_replace('/\s+/u', ' ', $h->textContent));
      if ($text === '') {
        continue;
      }
      $words = count(explode(' ', $text));
      $prose = mb_strlen($text) > 160
        || ($words >= 6 && preg_match('/[.!]["\x{201D}\x{2019}\)]?$/u', $text))
        || ($words >= 2 && str_ends_with($text, ','));
      if (!$prose) {
        continue;
      }
      $p = $root->ownerDocument->createElement('p');
      while ($h->firstChild) {
        $p->appendChild($h->firstChild);
      }
      $h->parentNode->replaceChild($p, $h);
      $changed++;
    }
    return $changed;
  }

  /**
   * Ends a heading D7 left unclosed, at its first block-level child.
   *
   * Cycle 4 (microprobe homepage): "<h1><img>Title" with no </h1> made the
   * whole body one heading, and the floated photo in it was lost. The
   * heading keeps its own inline start; the rest moves out after it.
   */
  public static function unclosedHeadings(\DOMElement $root): int {
    $moved = 0;
    $block = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'div', 'p', 'ul', 'ol', 'table', 'blockquote', 'section', 'article', 'dl', 'pre', 'figure', 'hr'];
    foreach (iterator_to_array((new \DOMXPath($root->ownerDocument))->query('.//h1|.//h2|.//h3|.//h4|.//h5|.//h6', $root)) as $h) {
      $first = NULL;
      foreach ($h->childNodes as $child) {
        if ($child instanceof \DOMElement && in_array(strtolower($child->nodeName), $block, TRUE)) {
          $first = $child;
          break;
        }
      }
      if (!$first || !$h->parentNode) {
        continue;
      }
      $after = $h->nextSibling;
      while ($first) {
        $next = $first->nextSibling;
        $h->parentNode->insertBefore($first, $after);
        $first = $next;
      }
      $moved++;
    }
    return $moved;
  }

  /**
   * The words for an icon-sized image (32 pixels or less) in an email link.
   *
   * NULL when the image isn't one: not in a mailto link, or bigger, or with
   * no size in its tag.
   */
  public static function mailIconText(\DOMElement $img): ?string {
    $a = $img->parentNode;
    while ($a instanceof \DOMElement && !in_array(strtolower($a->tagName), ['a', 'p', 'div', 'li', 'td'], TRUE)) {
      $a = $a->parentNode;
    }
    if (!$a instanceof \DOMElement || strtolower($a->tagName) !== 'a' || !preg_match('/^\s*mailto:/i', (string) $a->getAttribute('href'))) {
      return NULL;
    }
    $dim = static fn(string $d): int => (int) $img->getAttribute($d) ?: (preg_match('/(?:^|;)\s*' . $d . '\s*:\s*(\d+)px/i', (string) $img->getAttribute('style'), $m) ? (int) $m[1] : 0);
    [$w, $h] = [$dim('width'), $dim('height')];
    if (!$w || !$h || $w > 32 || $h > 32) {
      return NULL;
    }
    $alt = self::trimSpace((string) $img->getAttribute('alt'));
    return $alt !== '' && mb_strlen($alt) <= 60 && !preg_match('/\.(png|gif|jpe?g|svg)$/i', $alt) ? $alt : 'Email';
  }

  /**
   * TRUE for an icon under 100 pixels that sits beside its own words.
   *
   * An icon is an image D7 named or classed as one ("icon" in its file name
   * or class).
   *
   * The size comes from the tag (width/height or style) or, when D7 gave
   * none, from the staged file. A linked image or one alone in its paragraph
   * is not an icon beside words. $sizer is for tests.
   */
  public static function isTinyIcon(\DOMElement $img, string $dest_dir, ?callable $sizer = NULL): bool {
    $parent = $img->parentNode;
    if (!$parent instanceof \DOMElement || strtolower($parent->tagName) === 'a') {
      return FALSE;
    }
    // Only images D7 named or styled as icons (lock-icon-2.jpg): small book
    // covers beside their titles (english) are content, not icons.
    if (!preg_match('/icon/i', basename((string) parse_url((string) $img->getAttribute('src'), PHP_URL_PATH)) . ' ' . $img->getAttribute('class'))) {
      return FALSE;
    }
    $words = self::trimSpace(preg_replace('/\s+/u', ' ', html_entity_decode($parent->textContent)));
    if ($words === '') {
      return FALSE;
    }
    $dim = static function (string $a) use ($img): int {
      return (int) $img->getAttribute($a) ?: (preg_match('/(?:^|;)\s*' . $a . '\s*:\s*(\d+)px/i', (string) $img->getAttribute('style'), $m) ? (int) $m[1] : 0);
    };
    [$w, $h] = [$dim('width'), $dim('height')];
    if (!$w || !$h) {
      $sizer ??= [self::class, 'imageSize'];
      $uri = self::srcToUri((string) $img->getAttribute('src'), $dest_dir);
      $size = $uri ? $sizer($uri, (string) $img->getAttribute('src')) : NULL;
      if (!$size) {
        return FALSE;
      }
      [$w, $h] = [$w ?: (int) $size[0], $h ?: (int) $size[1]];
    }
    return $w > 0 && $h > 0 && $w < 100 && $h < 100;
  }

  /**
   * An image's [width, height]: the staged file, else the live D7 image.
   *
   * Images D7 doesn't track as files (Title IX's lock icon) aren't staged;
   * they are read from the live site, like externalImage() copies them.
   */
  public static function imageSize(string $uri, string $src = ''): ?array {
    static $cache = [];
    if (!\Drupal::hasContainer()) {
      return NULL;
    }
    if (!array_key_exists($uri, $cache)) {
      $cache[$uri] = NULL;
      $fs = \Drupal::service('file_system');
      foreach ([$uri, preg_replace('#^public://[^/]+/#', 'public://d7_source/', $uri)] as $u) {
        if (($path = $fs->realpath($u)) && is_file($path) && ($size = @getimagesize($path))) {
          return $cache[$uri] = $size;
        }
      }
      $host = (string) \Drupal::state()->get('ys_migrate_spike.host', '');
      $url = preg_match('#^https?://#i', $src) ? $src : ($host !== '' ? 'https://' . $host . '/' . ltrim((string) parse_url($src, PHP_URL_PATH), '/') : '');
      try {
        $body = $url !== '' ? (string) \Drupal::httpClient()->get(html_entity_decode($url), ['timeout' => 15, 'headers' => ['User-Agent' => 'YaleSites D7 migration POC (read-only)']])->getBody() : '';
        $cache[$uri] = ($body !== '' ? @getimagesizefromstring($body) : FALSE) ?: NULL;
      }
      catch (\Exception) {
      }
    }
    return $cache[$uri];
  }

  /**
   * One D7 card: a heading, an optional short line and exactly one link.
   *
   * The link label ("LINK" on Title IX) was never shown; the whole card was
   * the link. A generic label becomes "Learn more".
   */

  /**
   * An image-beside-text block as a Content Spotlight or a 50/50 section.
   *
   * Michael (chat 2026-12-03, archaeology "Our Faculty"): a D7 section with
   * its image beside its text is a Content Spotlight when it has a link (a
   * call to act on it), else a 50/50 two-column section with a Text block and
   * an Image block, the image on the side D7 drew it.
   *
   * @return array|null
   *   Pieces, or NULL when the block isn't one image plus text.
   */
  public static function sidePieces(\DOMElement $node, string $dest_dir): ?array {
    $side = $node->getAttribute('data-spike-side') === 'right' ? 'right' : 'left';
    $imgs = $node->getElementsByTagName('img');
    if ($imgs->length !== 1) {
      return NULL;
    }
    $img = $imgs->item(0);
    $image = [
      'type' => 'image',
      'src' => (string) $img->getAttribute('src'),
      'alt' => self::trimSpace(html_entity_decode((string) $img->getAttribute('alt'), ENT_QUOTES | ENT_HTML5)),
    ];
    // The text side: everything but the image (and a wrapper it leaves empty).
    $text = $node->cloneNode(TRUE);
    $timg = $text->getElementsByTagName('img')->item(0);
    $wrap = $timg->parentNode;
    $wrap->removeChild($timg);
    while ($wrap instanceof \DOMElement && $wrap !== $text && trim($wrap->textContent) === '' && !$wrap->getElementsByTagName('*')->length) {
      $up = $wrap->parentNode;
      $up->removeChild($wrap);
      $wrap = $up;
    }
    if (trim($text->textContent) === '') {
      return NULL;
    }
    $heading = NULL;
    foreach (['h2', 'h3', 'h4'] as $h) {
      if ($text->getElementsByTagName($h)->length) {
        $heading = $text->getElementsByTagName($h)->item(0);
        break;
      }
    }
    $links = [];
    foreach ($text->getElementsByTagName('a') as $a) {
      if (!$heading || !$heading->contains($a)) {
        $links[] = $a;
      }
    }
    if ($links && $heading) {
      // Spotlight: heading, text, up to two links. A paragraph that is only
      // a link becomes the block's link, not text.
      $out = [];
      foreach (array_slice($links, 0, 2) as $a) {
        $out[] = ['href' => (string) $a->getAttribute('href'), 'title' => self::trimSpace(preg_replace('/\s+/u', ' ', $a->textContent))];
        $p = $a->parentNode;
        if ($p instanceof \DOMElement && in_array(strtolower($p->tagName), ['p', 'div'], TRUE) && trim($p->textContent) === trim($a->textContent)) {
          $p->parentNode->removeChild($p);
        }
      }
      $heading_text = self::trimSpace(preg_replace('/\s+/u', ' ', $heading->textContent));
      $heading->parentNode->removeChild($heading);
      $html = '';
      foreach (self::mergeText(self::walkChildren($text, $dest_dir)) as $p) {
        $html .= $p['type'] === 'text' ? $p['html'] : '';
      }
      return [['type' => 'spotlight', 'position' => $side, 'heading' => $heading_text, 'html' => trim($html), 'links' => $out] + $image];
    }
    $text_parts = self::mergeText(self::walkChildren($text, $dest_dir));
    $cells = $side === 'right' ? [$text_parts, [$image]] : [[$image], $text_parts];
    return [['type' => 'columns', 'cells' => $cells]];
  }

  /**
   * An element's text with <br> as line breaks.
   */
  private static function brLines(\DOMElement $el): string {
    $html = $el->ownerDocument->saveHTML($el);
    return html_entity_decode(strip_tags(preg_replace('#<br\s*/?>#i', "\n", (string) $html)), ENT_QUOTES | ENT_HTML5);
  }

  /**
   * Office hours as Office Hours field items, or NULL when not clean.
   *
   * Rule gaps (Michael, 2026-12-03, office-hours): every line (or ";"
   * segment) must read as days plus a time range ("Mon-Fri 9:00 am - 5:00
   * pm", "Monday through Thursday, 9 to 4", "Weekdays 9am-5pm"); an
   * "Office hours:" or "Hours:" label may lead. A time with no am or pm is
   * read as office hours: 8 to 11 morning, 12 to 7 afternoon. Anything else,
   * or any line that doesn't read cleanly, keeps the whole text as text.
   *
   * @return array|null
   *   [['day' => 0-6 (Sunday 0), 'starthours' => HHMM, 'endhours' => HHMM]].
   */
  public static function parseOfficeHours(string $text): ?array {
    $days = ['sun' => 0, 'mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6];
    $day = '(?:sun(?:day)?|mon(?:day)?|tue(?:s|sday)?|wed(?:nesday)?|thu(?:r|rs|rsday)?|fri(?:day)?|sat(?:urday)?)\.?';
    $time = '(?:noon|\d{1,2}(?::\d{2})?\s*(?:a\.?m\.?|p\.?m\.?)?)';
    $to = '\s*(?:-|\x{2013}|\x{2014}|to|until|through|thru)\s*';
    // Loop round 11 (walpole): a trailing no-break space ("4:45 PM&nbsp;")
    // kept the line from reading.
    $text = str_replace("\u{00A0}", ' ', $text);
    $text = trim(preg_replace('/^\s*(?:office\s+)?hours\s*[:\-]?\s*/iu', '', trim($text)));
    $segments = array_values(array_filter(array_map('trim', preg_split('/\n|;/u', $text)), static fn($l) => $l !== ''));
    if (!$segments) {
      return NULL;
    }
    $clock = static function (string $t, ?int $other = NULL): ?int {
      $t = strtolower(str_replace('.', '', trim($t)));
      if ($t === 'noon') {
        return 1200;
      }
      if (!preg_match('/^(\d{1,2})(?::(\d{2}))?\s*(am|pm)?$/', $t, $m)) {
        return NULL;
      }
      [$h, $min] = [(int) $m[1], (int) ($m[2] ?? 0)];
      if ($h > 12 || $min > 59) {
        return NULL;
      }
      $mer = $m[3] ?? '';
      if ($mer === 'pm' && $h < 12) {
        $h += 12;
      }
      elseif ($mer === 'am' && $h === 12) {
        $h = 0;
      }
      elseif ($mer === '' && $h >= 1 && $h <= 7) {
        $h += 12;
      }
      return $h * 100 + $min;
    };
    $items = [];
    foreach ($segments as $seg) {
      if (!preg_match("/^(weekdays|$day(?:$to$day)?(?:\s*(?:,|&|and)\s*$day)*)\s*[:,]?\s*($time)$to($time)\.?$/iu", $seg, $m)) {
        return NULL;
      }
      $spec = strtolower($m[1]);
      if ($spec === 'weekdays') {
        $list = [1, 2, 3, 4, 5];
      }
      elseif (preg_match("/^($day)$to($day)$/iu", $spec, $r)) {
        $a = $days[substr($r[1], 0, 3)];
        $b = $days[substr($r[2], 0, 3)];
        if ($b < $a) {
          return NULL;
        }
        $list = range($a, $b);
      }
      else {
        preg_match_all("/$day/iu", $spec, $all);
        $list = array_map(static fn($d) => $days[substr(strtolower($d), 0, 3)], $all[0]);
      }
      $start = $clock($m[2]);
      $end = $clock($m[3]);
      if ($start === NULL || $end === NULL || $end <= $start) {
        return NULL;
      }
      foreach ($list as $d) {
        $items[] = ['day' => $d, 'starthours' => $start, 'endhours' => $end];
      }
    }
    return $items;
  }

  /**
   * Links whose whole text says nothing about where they go.
   *
   * Rule gaps (Michael, 2026-12-03, vague-links): "click here", "here",
   * "read more", "more", "learn more", "this link", "link", "this",
   * "details". Bare URLs aren't counted. The wording is never changed; the
   * hand-off report lists the pages.
   */
  public static function vagueLinkCount(string $html): int {
    if (!preg_match_all('#<a\b[^>]*>(.*?)</a>#is', $html, $m)) {
      return 0;
    }
    $n = 0;
    foreach ($m[1] as $inner) {
      $t = mb_strtolower(self::trimSpace(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($inner), ENT_QUOTES | ENT_HTML5))));
      $t = trim($t, " .:!>»\u{2192}\u{203A}");
      if (preg_match('/^(?:click here|here|read more|more|learn more|this link|link|this|details|more info|more information|click)$/u', $t)) {
        $n++;
      }
    }
    return $n;
  }

  /**
   * Whether a heading's text is only a date, a time or a range of them.
   *
   * Rule gaps (Michael, 2026-12-03, heading-order): "7:00 PM - 9:00 PM" or
   * "March 3, 2026" is never a heading.
   */
  public static function isDateTimeText(string $text): bool {
    $t = mb_strtolower(self::trimSpace(html_entity_decode($text, ENT_QUOTES | ENT_HTML5)));
    if ($t === '' || !preg_match('/\d/', $t)) {
      return FALSE;
    }
    // Dec 7 (bug review finding 5): a year, a year range or a month and year
    // ("2024", "2025-2026", "May 2024") heads a section of a publications or
    // archive page, so it stays a heading. Only text with a clock time or a
    // day of the month (the ruling's "March 3, 2026") is demoted.
    $time = preg_match('/\d\s*(?:a\.?m\.?|p\.?m\.?)(?![a-z])|\d:\d\d|\b(?:noon|midnight)\b/u', $t);
    // An academic year ("2025-26") is a year range, not a day.
    // Loop cycle 17 (koleskelab Select Publications): a count in brackets
    // after a year ("2024 (4)") is not a day of the month.
    $day = preg_match('/(?<!\d)\d{1,2}(?!\d)/u', preg_replace(['/\d{4}\s*[-\x{2013}\x{2014}\/]\s*\d{2}(?!\d)/u', '/\(\s*\d+\s*\)/u'], '', $t));
    if (!$time && !$day) {
      return FALSE;
    }
    $words = '(?:a\.?m\.?|p\.?m\.?|noon|midnight|to|through|and|from|at|'
      . 'jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|june?|july?|aug(?:ust)?|sept?(?:ember)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?|'
      . 'mon(?:day)?|tues?(?:day)?|wed(?:nesday)?|thu(?:rs?)?(?:day)?|fri(?:day)?|sat(?:urday)?|sun(?:day)?|st|nd|rd|th|edt|est|et)';
    $rest = preg_replace('/(?<![a-z])' . $words . '(?![a-z])/u', ' ', $t);
    return (bool) preg_match('/^[\d\s:.,\/\-\x{2013}\x{2014}()]+$/u', $rest);
  }

  /**
   * Text HTML with heading levels that start at H2 and never skip.
   *
   * Rule gaps (Michael, 2026-12-03, heading-order): the page title is the
   * H1. Relative nesting is kept and gaps are closed (H2 then H4 becomes H2
   * then H3). A heading that is only a date or time becomes a bold
   * paragraph. Headings the converter puts in block fields (a list's or a
   * card group's heading) aren't in this HTML and aren't counted.
   *
   * @param string $html
   *   The text.
   * @param array $stack
   *   [D7 level, new level] pairs open so far on the page (updated).
   *
   * @return array
   *   [html, number of headings changed].
   */
  public static function fixHeadings(string $html, array &$stack = []): array {
    if (!preg_match('/<h[1-6]\b/i', $html)) {
      return [$html, 0];
    }
    $changed = 0;
    $out = preg_replace_callback('#<h([1-6])\b([^>]*)>(.*?)</h\1\s*>#is', function ($m) use (&$stack, &$changed) {
      $level = (int) $m[1];
      // Sample-30 fix (Dec 6, yalesite1048 inscriptions): an h5/h6 with no
      // heading above it to nest under is a small label, not a section
      // heading; it becomes bold text instead of being promoted to an H2 or
      // H3, and doesn't count toward the order.
      // Demo board round 3 (Michael, Dec 8, CBB Master's tracks): an h5 or
      // h6 is a heading at the next level down like any other (a bold line
      // is what Editoria11y flags). Only a full date or time stays bold.
      if (self::isDateTimeText(strip_tags($m[3]))) {
        $changed++;
        return '<p><strong>' . $m[3] . '</strong></p>';
      }
      while ($stack && end($stack)[0] >= $level) {
        array_pop($stack);
      }
      $new = $stack ? min(6, end($stack)[1] + 1) : 2;
      $stack[] = [$level, $new];
      // D7 showed a lowercase heading capitalized (theme text-transform): the
      // heading keeps the case visitors saw, as Title Case.
      $inner = self::headingCase($m[3], $m[2]);
      if ($new === $level && $inner === $m[3]) {
        return $m[0];
      }
      $changed++;
      return "<h$new{$m[2]}>{$inner}</h$new>";
    }, $html);
    return [$out ?? $html, $changed];
  }

  /**
   * Text HTML whose data tables have a header row, and how many changed.
   *
   * Rule gaps (Michael, 2026-12-03, table-headers): a table with no <th>
   * whose first row reads as column labels (every cell bold, or every cell a
   * short label over rows that differ from it) gets that row as
   * <thead><tr><th scope="col">. Single-row or single-column tables and a
   * first row that reads as data are left alone. basic_html keeps thead and
   * th but not the scope attribute; browsers read th in thead as column
   * headers either way.
   */
  public static function tableHeaders(string $html): array {
    if (stripos($html, '<table') === FALSE) {
      return [$html, 0];
    }
    $doc = new \DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?><div id="spike-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    $root = $doc->getElementById('spike-root');
    if (!$root) {
      return [$html, 0];
    }
    $changed = 0;
    foreach (iterator_to_array($root->getElementsByTagName('table')) as $table) {
      if ($table->getElementsByTagName('th')->length || $table->getElementsByTagName('table')->length) {
        continue;
      }
      $rows = [];
      foreach (iterator_to_array($table->getElementsByTagName('tr')) as $tr) {
        $rows[] = $tr;
      }
      if (count($rows) < 2) {
        continue;
      }
      $cells = static fn(\DOMElement $tr) => array_values(array_filter(iterator_to_array($tr->childNodes), static fn($n) => $n instanceof \DOMElement && strtolower($n->tagName) === 'td'));
      $first = $cells($rows[0]);
      if (count($first) < 2) {
        continue;
      }
      $text = static fn(\DOMElement $c) => self::trimSpace(preg_replace('/\s+/u', ' ', $c->textContent));
      $bold = !array_filter($first, static function ($c) use ($text) {
        $t = $text($c);
        $strong = '';
        foreach (['strong', 'b'] as $tag) {
          foreach ($c->getElementsByTagName($tag) as $s) {
            $strong .= $s->textContent;
          }
        }
        return $t === '' || self::trimSpace(preg_replace('/\s+/u', ' ', $strong)) !== $t;
      });
      $labels = array_map($text, $first);
      $short = !array_filter($labels, static fn($t) => $t === '' || mb_strlen($t) > 40 || preg_match('/^[\d\s$%.,:\/-]+$/', $t));
      // The rows below differ from the first (not a repeat of labels).
      $below = [];
      foreach (array_slice($rows, 1) as $tr) {
        $below = array_merge($below, array_map($text, $cells($tr)));
      }
      $differs = !array_intersect($labels, $below);
      $data_like = $short && $differs && count(array_filter($below, static fn($t) => mb_strlen($t) > 40 || preg_match('/\d/', $t))) > 0;
      if (!($bold && $differs) && !$data_like) {
        continue;
      }
      $thead = $doc->createElement('thead');
      $tr = $doc->createElement('tr');
      foreach ($first as $td) {
        $th = $doc->createElement('th');
        $th->setAttribute('scope', 'col');
        foreach (['colspan', 'rowspan'] as $attr) {
          if ($td->hasAttribute($attr)) {
            $th->setAttribute($attr, $td->getAttribute($attr));
          }
        }
        while ($td->firstChild) {
          $th->appendChild($td->firstChild);
        }
        $tr->appendChild($th);
      }
      $thead->appendChild($tr);
      $old = $rows[0];
      $old->parentNode->removeChild($old);
      $table->insertBefore($thead, $table->firstChild);
      $changed++;
    }
    if (!$changed) {
      return [$html, 0];
    }
    $out = '';
    foreach ($root->childNodes as $child) {
      $out .= $doc->saveHTML($child);
    }
    return [$out, $changed];
  }

  /**
   * Three or more card-shaped boxes as one Custom Cards piece, or NULL.
   *
   * Section rules board (Michael, 2026-12-03, side-by-side): boxes that
   * repeat (heading, short text, one link, optional image) become Custom
   * Cards; two or three unlike boxes stay columns.
   *
   * @param \DOMElement[] $els
   *   The boxes, in order.
   */
  public static function repeatingCards(array $els): ?array {
    if (count($els) < 3) {
      return NULL;
    }
    $cards = [];
    foreach ($els as $el) {
      if (!$card = self::cardPiece($el)) {
        return NULL;
      }
      $cards[] = $card;
    }
    return ['type' => 'cards', 'cards' => $cards];
  }

  /**
   * The inline blocks a page section region allows, from the platform.
   *
   * Section rules board (Michael, 2026-12-03, allowed). DAVE TO REVIEW: an
   * architecture call Michael ruled to build first and have Dave review
   * after. The converter used to carry its own typed-in lists (the old
   * COLUMN_SAFE / SIDEBAR_BLOCKS); this reads the page display's Layout
   * Builder Restrictions instead, so a release that opens a block to a
   * section reaches the converter without a code change.
   *
   * @param array $by_region
   *   entity_view_mode_restriction_by_region from the page display.
   *
   * @return string[]|null
   *   Block bundles, or NULL when the region doesn't restrict inline blocks.
   */
  public static function allowedFromRestrictions(array $by_region, string $layout, string $region): ?array {
    $category = 'Inline blocks';
    foreach ([$region, 'all_regions'] as $key) {
      $list = $by_region['allowlisted_blocks'][$layout][$key][$category] ?? NULL;
      if (is_array($list)) {
        return array_values(array_unique(array_map(static fn($id) => preg_replace('/^inline_block:/', '', (string) $id), $list)));
      }
      if (in_array($category, (array) ($by_region['restricted_categories'][$layout][$key] ?? []), TRUE)) {
        return [];
      }
    }
    return NULL;
  }

  /**
   * AllowedFromRestrictions() for the site's page display, or NULL.
   */
  public static function allowedBundles(string $layout, string $region): ?array {
    static $by_region = NULL;
    if ($by_region === NULL) {
      try {
        $by_region = (array) (\Drupal::config('core.entity_view_display.node.page.default')->get('third_party_settings.layout_builder_restrictions.entity_view_mode_restriction_by_region') ?? []);
      }
      catch (\Throwable) {
        $by_region = [];
      }
    }
    return $by_region ? self::allowedFromRestrictions($by_region, $layout, $region) : NULL;
  }

  /**
   * A short, settled D7 list of pages as Text: one chunk of HTML per item.
   *
   * Loop board call-static-items-are-text (Michael, 2026-12-22): a D7 list
   * of 2 to 10 pages, none added in the last two years, where the live page
   * shows each with real text (200 or more characters each, 300 on average;
   * Psychology's Clinical Psychology shows 292) comes over as text: a heading, the text D7 showed, and a
   * link to the page. Otherwise NULL, and the list stays a View.
   *
   * @param string $live
   *   The live D7 landing page's HTML.
   * @param array $items
   *   ['title' => string, 'href' => string, 'created' => int] per page.
   * @param int $now
   *   The current time.
   */
  public static function staticItemsText(string $live, array $items, int $now): ?array {
    if ($live === '' || count($items) < 2 || count($items) > 10) {
      return NULL;
    }
    foreach ($items as $it) {
      if ((int) $it['created'] > $now - 2 * 365 * 86400) {
        return NULL;
      }
    }
    $doc = new \DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?>' . $live);
    $xp = new \DOMXPath($doc);
    $rows = $xp->query('//*[contains(concat(" ", normalize-space(@class), " "), " views-row ")]');
    $norm = static fn(string $t): string => strtolower(trim(preg_replace('/\s+/u', ' ', html_entity_decode($t, ENT_QUOTES | ENT_HTML5))));
    $out = [];
    $total = 0;
    foreach ($items as $it) {
      $title = $norm((string) $it['title']);
      $found = NULL;
      foreach ($rows as $row) {
        if (str_starts_with($norm($row->textContent), $title)) {
          $found = $row;
          break;
        }
      }
      if (!$found) {
        return NULL;
      }
      $paras = '';
      $chars = 0;
      foreach ($found->getElementsByTagName('p') as $para) {
        $t = trim(preg_replace('/\s+/u', ' ', $para->textContent));
        if ($t === '' || $norm($t) === $title || preg_match('/^read more$/i', $t)) {
          continue;
        }
        $chars += mb_strlen($t);
        $paras .= '<p>' . htmlspecialchars($t, ENT_NOQUOTES) . '</p>';
      }
      if ($chars < 200) {
        return NULL;
      }
      $total += $chars;
      $label = htmlspecialchars(trim((string) $it['title']), ENT_NOQUOTES);
      $out[] = '<h2>' . $label . '</h2>' . $paras . '<p><a href="' . htmlspecialchars((string) $it['href'], ENT_QUOTES) . '">Read more about ' . $label . '</a></p>';
    }
    return $total >= 300 * count($items) ? $out : NULL;
  }

  /**
   * Homepage blocks below the body, with D7's three columns kept as columns.
   *
   * Loop board call-homepage-three-columns (Michael, 2026-12-22, "two
   * columns, then one"): the yalenew theme draws postscript_first, second
   * and third side by side (Psychology's Upcoming Events, News and Contact
   * Information). When all three hold blocks, the first two become a 50/50
   * section and the third follows below, so nothing reads as missing.
   *
   * @param array $keyed
   *   [position, order, html] rows, sorted.
   * @param array $region_at
   *   D7 region by live page position.
   */
  public function homepageColumns(array $keyed, array $region_at): string {
    $cols = ['postscript_first' => '', 'postscript_second' => '', 'postscript_third' => ''];
    $before = '';
    $after = '';
    $seen = FALSE;
    foreach ($keyed as [$pos, , $html]) {
      $region = $region_at[(int) $pos] ?? '';
      if (isset($cols[$region])) {
        $cols[$region] .= $html;
        $seen = TRUE;
      }
      elseif ($seen) {
        $after .= $html;
      }
      else {
        $before .= $html;
      }
    }
    if (in_array('', array_map(static fn($c) => trim(strip_tags($c, '<img><iframe><script>')), $cols), TRUE)) {
      return implode('', array_column($keyed, 2));
    }
    // A list (View) can't sit inside a text column; Psychology's News box
    // split into a lone More news button beside Events with the list below.
    // Keep the boxes stacked when either of the first two holds a list.
    if (str_contains($cols['postscript_first'] . $cols['postscript_second'], '[[spike:')) {
      $this->report('Homepage: D7\'s three side-by-side boxes stay stacked, because one of the first two is a list that can\'t sit in a text column (call-homepage-three-columns)');
      return implode('', array_column($keyed, 2));
    }
    $this->report('Homepage: D7\'s three side-by-side boxes became two columns (the first two), then the third below (call-homepage-three-columns)');
    return $before . '<div class="row"><div>' . $cols['postscript_first'] . '</div><div>' . $cols['postscript_second'] . '</div></div>' . $cols['postscript_third'] . $after;
  }

  /**
   * The bundle a block will have once the page is finished.
   *
   * Loop board built-collection-lists (Michael, 2026-12-22, change: "move
   * view into this section"): a View block becomes its per-type list block
   * last (site_settings.php), and the 70/30 main column allows those (YRIHS's
   * Pages lists), so it is judged as that block, not as a View.
   */
  public static function placedBundle(object $block): string {
    $bundle = (string) $block->bundle();
    if (!in_array($bundle, ['view', 'resource_view'], TRUE)) {
      return $bundle;
    }
    $field = $bundle === 'resource_view' ? 'field_view_resource_params' : 'field_view_params';
    $raw = $block->hasField($field) && !$block->get($field)->isEmpty() ? (string) ($block->get($field)->first()->getValue()['params'] ?? '') : '';
    $params = json_decode($raw, TRUE);
    return (is_array($params) ? self::listBlockType($params, $bundle === 'resource_view') : NULL) ?? $bundle;
  }

  /**
   * Content sections with every block in a region that allows it.
   *
   * Section rules board (Michael, 2026-12-03, allowed): a block a section
   * region doesn't allow moves out. A sidebar's goes to the bottom of its
   * main column (sidebars rule); anything else goes to a one-column section
   * right after its own. DAVE TO REVIEW (see allowedBundles()).
   *
   * @param array $sections
   *   Content sections: ['layout', 'regions' => [region => blocks], ...].
   * @param callable $allowed
   *   (layout, region) => allowed bundles or NULL for no restriction.
   * @param callable $bundle_of
   *   (block) => its bundle.
   * @param callable|null $note
   *   (message) => void, for the hand-off report.
   */
  public static function enforceAllowed(array $sections, callable $allowed, callable $bundle_of, ?callable $note = NULL): array {
    $out = [];
    foreach ($sections as $cs) {
      if ($cs['layout'] === 'layout_onecol' || !empty($cs['header'])) {
        $out[] = $cs;
        continue;
      }
      $moved = [];
      $regions = $cs['regions'];
      // The sidebar first: what it can't hold joins the main column.
      if (isset($regions['sidebar'], $regions['content']) && ($ok = $allowed($cs['layout'], 'sidebar')) !== NULL) {
        $keep = [];
        foreach ($regions['sidebar'] as $block) {
          if (in_array($bundle_of($block), $ok, TRUE)) {
            $keep[] = $block;
          }
          else {
            $regions['content'][] = $block;
            $note && $note(sprintf('Sidebar %s block moved under the main content (a YaleSites sidebar can\'t hold it)', $bundle_of($block)));
          }
        }
        $regions['sidebar'] = $keep;
      }
      foreach ($regions as $region => $blocks) {
        if (($ok = $allowed($cs['layout'], $region)) === NULL) {
          continue;
        }
        $keep = [];
        foreach ($blocks as $block) {
          if (in_array($bundle_of($block), $ok, TRUE)) {
            $keep[] = $block;
          }
          else {
            $moved[] = $block;
            $note && $note(sprintf('%s block isn\'t allowed in a %s %s region on YaleSites; it has its own one-column section below', $bundle_of($block), $cs['layout'], $region));
          }
        }
        $regions[$region] = $keep;
      }
      $cs['regions'] = $regions;
      if (array_filter($regions)) {
        $out[] = $cs;
      }
      if ($moved) {
        $out[] = ['layout' => 'layout_onecol', 'regions' => ['content' => $moved]] + (isset($cs['settings']['theme']) ? ['settings' => ['theme' => $cs['settings']['theme']]] : []);
      }
    }
    return $out;
  }

  /**
   * The search and filter options a D7 list's exposed filters match.
   *
   * Rule gaps (Michael, 2026-12-03, list-search): a keyword filter (title,
   * combined fields, full text) is the list's search box; a taxonomy filter
   * is its Category filter. Other exposed filters (dates, other fields) and
   * exposed sorts are returned as unmatched, by their D7 label.
   *
   * @param array $display
   *   D7 Views display options.
   *
   * @return array
   *   ['options' => exposed_filter_options, 'unmatched' => labels,
   *   'category_label' => the taxonomy filter's label or NULL].
   */
  public static function listSearchOptions(array $display): array {
    $options = [];
    $unmatched = [];
    $category_label = NULL;
    foreach ((array) ($display['filters'] ?? []) as $id => $f) {
      if (!is_array($f) || empty($f['exposed'])) {
        continue;
      }
      $field = (string) ($f['field'] ?? $id);
      $label = trim((string) ($f['expose']['label'] ?? '')) ?: $field;
      if (in_array($field, ['title', 'combine', 'keys', 'search_api_views_fulltext', 'body_value'], TRUE)) {
        $options['show_search_filter'] = 'show_search_filter';
      }
      elseif (in_array($field, ['tid', 'term_node_tid_depth', 'tid_raw'], TRUE) || str_ends_with($field, '_tid')) {
        $options['show_category_filter'] = 'show_category_filter';
        $category_label ??= trim((string) ($f['expose']['label'] ?? '')) ?: NULL;
      }
      elseif ($field !== 'type' && $field !== 'status') {
        $unmatched[] = $label;
      }
    }
    foreach ((array) ($display['sorts'] ?? []) as $sort) {
      if (is_array($sort) && !empty($sort['exposed'])) {
        $unmatched[] = 'sort order';
        break;
      }
    }
    return ['options' => $options, 'unmatched' => array_values(array_unique($unmatched)), 'category_label' => $category_label];
  }

  /**
   * The per-type list block for a list's params, or NULL.
   *
   * Rule gaps (Michael, 2026-12-03, list-blocks): one content type and a
   * known display ('card', 'condensed', 'list_item', or a resource portrait
   * grid) make a per-type block, e.g. post_card or event_list_item. Several
   * types, or a display the per-type blocks don't have, stay the View block.
   *
   * @param array $params
   *   Decoded View or Resource View params.
   * @param bool $resource
   *   TRUE for a Resource View block's params.
   * @param string $slot
   *   A display that overrides the params' own (a column or sidebar).
   */
  public static function listBlockType(array $params, bool $resource = FALSE, string $slot = ''): ?string {
    $types = $resource ? ['resource'] : array_values(array_unique((array) ($params['filters']['types'] ?? [])));
    if (count($types) !== 1 || !in_array($types[0], ['post', 'event', 'page', 'profile', 'resource'], TRUE)) {
      return NULL;
    }
    $display = $slot !== '' ? $slot : (string) ($params['view_mode'] ?? '');
    if ($display === 'portrait_grid') {
      return $types[0] === 'resource' ? 'resource_portrait_grid' : NULL;
    }
    $display = $display === '' ? 'list_item' : $display;
    return in_array($display, ['card', 'condensed', 'list_item'], TRUE) ? "{$types[0]}_$display" : NULL;
  }

  /**
   * The list block for a list placed in a column or a sidebar, or NULL.
   *
   * Section rules board (Michael, 2026-12-03, lists): lists in columns use
   * the card display, lists in a sidebar the condensed one.
   */
  public static function columnListBundle(string $kind, string $slot): ?string {
    $type = ['post_list' => 'post', 'event_list' => 'event', 'profiles' => 'profile', 'pages' => 'page'][$kind] ?? NULL;
    return $type && in_array($slot, ['card', 'condensed', 'list_item'], TRUE) ? "{$type}_$slot" : NULL;
  }

  /**
   * The Section Theme option nearest a D7 color, or NULL.
   *
   * Section rules board (Michael, 2026-12-03, colors): the same nearest-color
   * rule site settings uses for the header accent (hue, then lightness).
   *
   * @param string $rgb
   *   "rgb(r, g, b)" or "#rrggbb".
   * @param array $option_hex
   *   Section Theme option => the hex it paints.
   */
  public static function nearestSectionTheme(string $rgb, array $option_hex, bool $light = FALSE): ?string {
    $hsl = static function (string $c): ?array {
      if (preg_match('/^#?([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i', trim($c), $m)) {
        [$r, $g, $b] = [hexdec($m[1]), hexdec($m[2]), hexdec($m[3])];
      }
      elseif (preg_match('/(\d+),\s*(\d+),\s*(\d+)/', $c, $m)) {
        [$r, $g, $b] = [(int) $m[1], (int) $m[2], (int) $m[3]];
      }
      else {
        return NULL;
      }
      [$r, $g, $b] = [$r / 255, $g / 255, $b / 255];
      $max = max($r, $g, $b);
      $min = min($r, $g, $b);
      $l = ($max + $min) / 2;
      $d = $max - $min;
      if ($d == 0) {
        return [0.0, 0.0, $l];
      }
      $s = $l > 0.5 ? $d / (2 - $max - $min) : $d / ($max + $min);
      $h = match ($max) {
        $r => 60 * fmod((($g - $b) / $d), 6),
        $g => 60 * ((($b - $r) / $d) + 2),
        default => 60 * ((($r - $g) / $d) + 4),
      };
      return [$h < 0 ? $h + 360 : $h, $s, $l];
    };
    if (!$from = $hsl($rgb)) {
      return NULL;
    }
    [$h, $s, $l] = $from;
    // White and near-white is the default section, not a color.
    // Loop board call-section-background-colors (Michael, 2026-12-22,
    // homepage only): on the homepage a light gray box D7's theme painted
    // (WGSS's rgb(240, 240, 240)) counts, so it becomes the nearest light
    // Section Theme; pure white never does.
    if ($l > 0.97 || ($l > 0.93 && $s < 0.25 && !$light)) {
      return NULL;
    }
    $best = INF;
    $pick = NULL;
    foreach ($option_hex as $option => $hex) {
      if (!$hex || !($to = $hsl((string) $hex))) {
        continue;
      }
      [$ph, $ps, $pl] = $to;
      $dh = $s < 0.15 || $ps < 0.15 ? 180 * abs($s - $ps) : min(abs($h - $ph), 360 - abs($h - $ph));
      $dist = $dh + 100 * abs($l - $pl);
      if ($dist < $best) {
        $best = $dist;
        $pick = (string) $option;
      }
    }
    return $pick;
  }

  /**
   * Section colors kept within the page limit.
   *
   * Section rules board (Michael, 2026-12-03, colors): at most two colored
   * sections a page, and never two in a row in the same color.
   *
   * @param array $themes
   *   One Section Theme option (or NULL) per section, in page order.
   */
  public static function limitSectionColors(array $themes, int $max = 2): array {
    $used = 0;
    $prev = NULL;
    $out = [];
    foreach ($themes as $t) {
      if ($t !== NULL && ($used >= $max || $t === $prev)) {
        $t = NULL;
      }
      $used += $t !== NULL ? 1 : 0;
      $out[] = $t;
      $prev = $t;
    }
    return $out;
  }

  /**
   * The Section Theme option for a D7 band color on this site, or NULL.
   */
  private function sectionTheme(string $rgb, bool $light = FALSE): ?string {
    try {
      $theme = (string) \Drupal::config('ys_themes.theme_settings')->get('global_theme');
      $palettes = \Drupal::service('ys_themes.color_token_resolver')->getGlobalThemeColors();
    }
    catch (\Throwable) {
      return NULL;
    }
    $hex = [];
    foreach (self::SECTION_THEME_SLOTS as $option => $slot) {
      $hex[$option] = $palettes[$theme]['colors']["slot-$slot"]['hex'] ?? NULL;
    }
    $pick = self::nearestSectionTheme($rgb, array_filter($hex), $light);
    if ($pick) {
      $this->report("D7 colored band ($rgb) became a section in Section Theme \"$pick\"");
    }
    return $pick;
  }

  /**
   *
   */
  public static function cardPiece(\DOMElement $el, int $max = 300): ?array {
    $clean = static fn(string $t): string => self::trimSpace(preg_replace('/\s+/u', ' ', html_entity_decode($t)));
    $heading = NULL;
    foreach (['h2', 'h3', 'h4'] as $h) {
      if ($el->getElementsByTagName($h)->length === 1) {
        $heading = $el->getElementsByTagName($h)->item(0);
        break;
      }
    }
    $links = $el->getElementsByTagName('a');
    $imgs = $el->getElementsByTagName('img');
    if ($links->length !== 1 || $imgs->length > 1) {
      return NULL;
    }
    $a = $links->item(0);
    $label = $clean($a->textContent);
    $generic = static fn(string $t): bool => (bool) preg_match('/^(link|more|read more|learn more|click here|here)?$/i', $t);
    // Homepage board ruling 4: image tiles are cards too. The heading is D7
    // text: a heading, else bold text, else the link's own words, else the
    // image's alt text. The image is optional (never forced).
    $img = $imgs->length ? $imgs->item(0) : NULL;
    $alt = $img ? $clean((string) $img->getAttribute('alt')) : '';
    if (preg_match('/\.(jpe?g|png|gif|webp)$/i', $alt)) {
      $alt = '';
    }
    $strong = NULL;
    foreach (['strong', 'b'] as $t) {
      if (!$heading && $el->getElementsByTagName($t)->length === 1) {
        $strong = $el->getElementsByTagName($t)->item(0);
      }
    }
    $heading_text = $heading ? $clean($heading->textContent) : ($strong ? $clean($strong->textContent) : (!$generic($label) ? $label : $alt));
    if (!$heading && !$img) {
      // Without an image, only a real heading makes a card (not a stray link).
      return NULL;
    }
    // The card text is the box's words without the heading's and the
    // link's own nodes. Taking them out by node, not by first match (Nursing
    // tonight-list, 2026-12-22): "Master of Science in Nursing" also starts
    // its description, which lost the words while the link's copy stayed.
    // A link that holds the whole box (heading and text) stays in.
    $skip = array_filter([$heading ?? $strong]);
    $wraps = $heading ? ($a === $heading || self::isInside($heading, $a)) : FALSE;
    if (!$wraps && !($strong && self::isInside($strong, $a))) {
      $skip[] = $a;
    }
    $text = $clean(self::textSkipping($el, $skip));
    if ($heading_text === '' || mb_strlen($text) > $max) {
      return NULL;
    }
    return [
      'heading' => $heading_text,
      'text' => $text,
      'href' => (string) $a->getAttribute('href'),
      'title' => $generic($label) ? 'Learn more' : $label,
      'img' => $img ? ['src' => (string) $img->getAttribute('src'), 'alt' => $alt] : NULL,
    ];
  }

  /**
   *
   */
  private static function galleryPiece(\DOMElement $el): ?array {
    $imgs = iterator_to_array($el->getElementsByTagName('img'));
    if (count($imgs) < 3 || mb_strlen(trim($el->textContent)) >= 80) {
      return NULL;
    }
    foreach ($el->childNodes as $child) {
      if ($child instanceof \DOMElement && $child->getElementsByTagName('img')->length >= 3) {
        // A child holds the images itself; let that child be the gallery.
        return NULL;
      }
    }
    $linked = FALSE;
    foreach ($imgs as $i) {
      for ($up = $i->parentNode; $up instanceof \DOMElement && $up !== $el->parentNode; $up = $up->parentNode) {
        if (strtolower($up->tagName) === 'a') {
          $linked = TRUE;
          break 2;
        }
      }
    }
    return [
      'type' => 'gallery',
      'linked' => $linked,
      'images' => array_map(
      static fn(\DOMElement $i) => [
        'src' => (string) $i->getAttribute('src'),
        'alt' => trim((string) $i->getAttribute('alt')),
        'title' => trim((string) $i->getAttribute('data-spike-title')),
      ], $imgs),
    ];
  }

  /**
   * Whether a table is used for layout rather than data.
   *
   * Layout tables hold images or nested tables, or a single row of cells
   * without headers.
   */
  public static function isLayoutTable(\DOMElement $table): bool {
    $rows = $table->getElementsByTagName('tr')->length;
    $cells = $table->getElementsByTagName('td')->length;
    if ($table->getElementsByTagName('table')->length > 0 || $table->getElementsByTagName('img')->length > 0) {
      return TRUE;
    }
    if (!($rows <= 2 && $cells >= 2 && $table->getElementsByTagName('th')->length === 0)) {
      return FALSE;
    }
    // Loop cycle 16 (caccone /publications): a one-column table of two rows
    // (one year's papers) in a series of one-column tables with more rows is
    // data like the rest of the series, not layout.
    if ($cells === $rows && $table->ownerDocument) {
      foreach ($table->ownerDocument->getElementsByTagName('table') as $other) {
        $o_rows = $other->getElementsByTagName('tr')->length;
        if ($other !== $table && $o_rows >= 3 && $other->getElementsByTagName('td')->length === $o_rows
          && !$other->getElementsByTagName('img')->length && !$other->getElementsByTagName('table')->length) {
          return FALSE;
        }
      }
    }
    return TRUE;
  }

  /**
   * A cell's pieces with nested column pieces laid out in order.
   *
   * Day round 13 (ywcmatsci): a layout table inside a layout table held the
   * campus map and floor plan; sections hold one level of columns, so the
   * inner columns were dropped without a word.
   */
  public static function flattenColumns(array $parts): array {
    $out = [];
    foreach ($parts as $p) {
      if (($p['type'] ?? '') === 'columns') {
        foreach ($p['cells'] as $cell) {
          array_push($out, ...self::flattenColumns($cell));
        }
      }
      else {
        $out[] = $p;
      }
    }
    return $out;
  }

  /**
   * One columns piece per layout-table row (single cells are flattened later).
   */
  private static function tableColumns(\DOMElement $table, string $dest_dir): array {
    if ($cards = self::rowCards($table)) {
      return [$cards];
    }
    $out = [];
    foreach (iterator_to_array($table->getElementsByTagName('tr')) as $tr) {
      // Only direct rows of this table, not of nested tables.
      $parent = $tr->parentNode;
      while ($parent && strtolower($parent->nodeName) !== 'table') {
        $parent = $parent->parentNode;
      }
      if ($parent !== $table) {
        continue;
      }
      $cells = [];
      $tds = [];
      foreach ($tr->childNodes as $td) {
        if ($td instanceof \DOMElement && in_array(strtolower($td->tagName), ['td', 'th'], TRUE)) {
          $tds[] = $td;
        }
      }
      // Section rules board (Michael, 2026-12-03, side-by-side): a row of
      // three or more boxes of the same shape is Custom Cards (empty spacer
      // cells don't count).
      if ($cards = self::repeatingCards(array_values(array_filter($tds, static fn($td) => trim($td->textContent) !== '' || $td->getElementsByTagName('img')->length)))) {
        $out[] = $cards;
        continue;
      }
      foreach ($tds as $td) {
        $parts = self::flattenColumns(self::mergeText(self::walkChildren($td, $dest_dir)));
        if ($parts) {
          $cells[] = $parts;
        }
      }
      if ($cells) {
        $out[] = ['type' => 'columns', 'cells' => $cells];
      }
    }
    return $out;
  }

  /**
   * A layout table whose rows are each a picture and a link, as Custom Cards.
   *
   * Loop 2026-12-21 (mbb.yale.edu /wellness): seven rows of "photo | link to
   * a Wellness page" came over as seven pairs of columns, a big photo with a
   * "Learn more" under it and the page's name off to the side. A row of
   * same-shape boxes was already Custom Cards (repeatingCards()); the same
   * boxes stacked down a table's rows are too. Each text link in a row is a
   * card: its words are the heading, the photo linking to the same page (or
   * the row's only photo) is the image. Three or more cards from three or
   * more rows, every non-empty row a card row, no other words in a row.
   */
  public static function rowCards(\DOMElement $table): ?array {
    $norm = static fn(string $h): string => strtolower(rtrim(preg_replace('#^(https?:)?//[^/]+#i', '', preg_replace('/#.*$/', '', trim($h))), '/'));
    $clean = static fn(string $t): string => self::trimSpace(preg_replace('/\s+/u', ' ', html_entity_decode($t)));
    $cards = [];
    $rows = 0;
    foreach (iterator_to_array($table->getElementsByTagName('tr')) as $tr) {
      $owner = $tr->parentNode;
      while ($owner && strtolower($owner->nodeName) !== 'table') {
        $owner = $owner->parentNode;
      }
      if ($owner !== $table) {
        continue;
      }
      $imgs = iterator_to_array($tr->getElementsByTagName('img'));
      if ($clean($tr->textContent) === '' && !$imgs) {
        continue;
      }
      if (!$imgs || $tr->getElementsByTagName('table')->length) {
        return NULL;
      }
      $row_cards = [];
      $link_words = '';
      foreach (iterator_to_array($tr->getElementsByTagName('a')) as $a) {
        $label = $clean($a->textContent);
        $href = trim((string) $a->getAttribute('href'));
        if ($label === '' || $href === '' || $a->getElementsByTagName('img')->length) {
          continue;
        }
        $link_words .= $label;
        $img = NULL;
        foreach ($imgs as $i) {
          for ($up = $i->parentNode; $up instanceof \DOMElement && $up !== $tr; $up = $up->parentNode) {
            if (strtolower($up->tagName) === 'a' && $norm((string) $up->getAttribute('href')) === $norm($href)) {
              $img = $i;
              break 2;
            }
          }
        }
        $img ??= count($imgs) === 1 ? $imgs[0] : NULL;
        if (!$img) {
          return NULL;
        }
        $alt = $clean((string) $img->getAttribute('alt'));
        $row_cards[] = [
          'heading' => $label,
          'text' => '',
          'href' => $href,
          'title' => $label,
          'img' => ['src' => (string) $img->getAttribute('src'), 'alt' => preg_match('/\.(jpe?g|png|gif|webp)$/i', $alt) ? '' : $alt],
        ];
      }
      $rest = mb_strlen(str_replace(' ', '', $clean($tr->textContent))) - mb_strlen(str_replace(' ', '', $link_words));
      // Only a picture and its link: a row with more words (a person's title
      // and email) keeps its columns, so nothing is lost.
      if (!$row_cards || $rest > 20) {
        return NULL;
      }
      array_push($cards, ...$row_cards);
      $rows++;
    }
    return $rows >= 3 && count($cards) >= 3 ? ['type' => 'cards', 'cards' => $cards] : NULL;
  }

  /**
   * The column children of a div laid out as columns, or NULL.
   *
   * @return \DOMElement[]|null
   *   Two or more child divs.
   */
  private static function columnChildren(\DOMElement $el): ?array {
    $kids = [];
    foreach ($el->childNodes as $k) {
      if ($k instanceof \DOMElement && in_array(strtolower($k->tagName), ['div', 'section'], TRUE)) {
        $kids[] = $k;
      }
    }
    if (count($kids) < 2) {
      return NULL;
    }
    $class = strtolower((string) $el->getAttribute('class'));
    if (preg_match('/\b(col-|col\b|span\d|column|grid|two-col|three-col|row\b|flex)/', $class)) {
      return $kids;
    }
    $styled = array_filter($kids, static fn($k) => preg_match('/float:\s*(left|right)|width:\s*\d+%|display:\s*inline-block/', strtolower((string) $k->getAttribute('style'))));
    return count($styled) >= 2 ? $kids : NULL;
  }

  /**
   * An image-with-caption piece, or NULL.
   *
   * A <figure> with <figcaption>, or a paragraph that starts with one
   * unfloated image followed by a short line of text.
   */
  private static function captionPiece(\DOMElement $el): ?array {
    $tag = strtolower($el->tagName);
    if ($tag === 'figure') {
      $img = $el->getElementsByTagName('img')->item(0);
      $cap = $el->getElementsByTagName('figcaption')->item(0);
      if ($img) {
        return self::imagePiece($img) + ['caption' => $cap ? trim(preg_replace('/\s+/u', ' ', $cap->textContent)) : ''];
      }
      return NULL;
    }
    if ($tag !== 'p' || $el->getElementsByTagName('img')->length !== 1) {
      return NULL;
    }
    $img = $el->getElementsByTagName('img')->item(0);
    if (self::floatOf($img)) {
      return NULL;
    }
    // The image has to come first: text before it is not a caption.
    $before = '';
    for ($n = $el->firstChild; $n && $n !== $img && !($n instanceof \DOMElement && $n->getElementsByTagName('img')->length); $n = $n->nextSibling) {
      $before .= $n->textContent;
    }
    $text = trim(preg_replace('/\s+/u', ' ', $el->textContent));
    if (trim($before) !== '' || $text === '' || mb_strlen($text) > 220) {
      return NULL;
    }
    // Cycle 1 (changlab sidebar): an address under a logo, three or more
    // lines split by <br>, is text, not a caption (a caption lost its lines).
    $lines = preg_split('#<br\s*/?>#i', (string) $el->ownerDocument->saveHTML($el));
    if (count(array_filter($lines, static fn($l) => trim(html_entity_decode(strip_tags($l), ENT_QUOTES | ENT_HTML5), " \t\n\r\0\x0B\xC2\xA0") !== '')) >= 3) {
      return NULL;
    }
    return self::imagePiece($img) + ['caption' => $text];
  }

  /**
   * The text of a heading that opens an HTML body, else ''.
   */
  public static function leadHeading(string $html): string {
    if (!preg_match('#^\s*(?:<p>\s*(?:&nbsp;|\xC2\xA0)?\s*</p>\s*)*<h([2-6])\b[^>]*>(.*?)</h\1>#is', $html, $m)) {
      return '';
    }
    $text = self::trimSpace(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($m[2]), ENT_QUOTES | ENT_HTML5)));
    return mb_strlen($text) <= 120 ? $text : '';
  }

  /**
   * A heading right above a one-list Link Grid becomes the list's heading.
   *
   * Cycle 7 (ygscf sidebar): "Other Christian Organizations at Yale" sat
   * above a list of 6+ links and was lost when the list became a Link Grid.
   * The Link Grid's own list heading keeps it.
   */
  public static function headLinkGrids(array $pieces): array {
    $out = [];
    foreach ($pieces as $piece) {
      $prev = $out ? count($out) - 1 : NULL;
      if (($piece['type'] ?? '') === 'link_grid' && empty($piece['lists']) && ($piece['heading'] ?? '') === ''
        && $prev !== NULL && ($out[$prev]['type'] ?? '') === 'text'
        && preg_match('#^(.*?)<h([2-6])\b[^>]*>((?:(?!</?h[2-6]\b).)*)</h\2>\s*$#s', (string) $out[$prev]['html'], $m)) {
        $heading = self::trimSpace(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($m[3]), ENT_QUOTES | ENT_HTML5)));
        if ($heading !== '' && mb_strlen($heading) <= 120) {
          $piece['heading'] = $heading;
          if (trim(strip_tags($m[1], '<img><iframe>')) === '') {
            array_pop($out);
          }
          else {
            $out[$prev]['html'] = rtrim($m[1]);
          }
        }
      }
      $out[] = $piece;
    }
    return $out;
  }

  /**
   * A list of 6+ items that are each just a link, as a Link Grid piece.
   */
  public static function linkGridPiece(\DOMElement $list): ?array {
    $links = [];
    foreach ($list->childNodes as $li) {
      if (!$li instanceof \DOMElement) {
        continue;
      }
      if (strtolower($li->tagName) !== 'li') {
        return NULL;
      }
      $as = $li->getElementsByTagName('a');
      $text = self::trimSpace(preg_replace('/\s+/u', ' ', $li->textContent));
      if ($as->length !== 1 || self::trimSpace(preg_replace('/\s+/u', ' ', $as->item(0)->textContent)) !== $text || $text === '') {
        return NULL;
      }
      $links[] = ['title' => $text, 'url' => (string) $as->item(0)->getAttribute('href')];
    }
    return count($links) >= 6 ? ['type' => 'link_grid', 'links' => $links] : NULL;
  }

  /**
   * Share of a list's first page, as D7 sorted it, that has a teaser image.
   *
   * Batch-2 calls board (Michael, 2026-10-29): sparse teaser images are judged
   * by D7's first page (sticky items first, then by date), so a list whose
   * newest items all have images keeps them.
   *
   * @param array $items
   *   Each ['sticky' => bool, 'sort' => comparable date, 'image' => bool].
   * @param int $per_page
   *   D7's page size (10 when unknown).
   * @param bool $descending
   *   Newest first (FALSE for an upcoming-events list).
   *
   * @return float
   *   0 to 1; 1 for an empty list.
   */
  public static function firstPageImageShare(array $items, int $per_page = 10, bool $descending = TRUE): float {
    usort($items, static fn($a, $b) => [!empty($b['sticky']), $descending ? $b['sort'] : $a['sort']] <=> [!empty($a['sticky']), $descending ? $a['sort'] : $b['sort']]);
    $page = array_slice($items, 0, max(1, $per_page));
    return $page ? count(array_filter($page, static fn($i) => !empty($i['image']))) / count($page) : 1.0;
  }

  /**
   * View params for a list in a sidebar or column (card or condensed block).
   *
   * Dec 7 (bug review finding 3): the params' view_mode is what YaleSites
   * renders, so it has to match the block (the slot), not the list's own
   * mode, which was usually empty and so became list_item.
   */
  public static function slotViewParams(string $kind, string $filter, string $slot, string $period = '', int $limit = 0): string {
    return self::viewParams($kind, $filter, $slot, $period, $limit);
  }

  /**
   * A list marker naming the D7 view it came from: "!view-display" after
   * its filter (before the first "|"), read back by walk().
   */
  public static function markerWithDelta(string $marker, string $delta): string {
    $delta = D7Context::viewDelta($delta);
    if (!preg_match('/^[A-Za-z0-9_\-]+$/', $delta) || !preg_match('/^(<p>\[\[spike:[a-z_]+:)([^|\]]*)(.*)$/s', $marker, $m)) {
      return $marker;
    }
    return $m[1] . $m[2] . '!' . $delta . $m[3];
  }

  /**
   * The View card size that shows D7's cards per row, or NULL if unknown.
   *
   * List-cards-per-row (Michael, loop-bucket board 2026-12-21): Small cards
   * are 4 to a row in a full-width section, Large 3.
   */
  public static function cardSizeFor(int $per_row): ?string {
    if ($per_row <= 1) {
      return NULL;
    }
    return $per_row >= 4 ? 'small' : 'large';
  }

  /**
   * Staged URI of a D7 logo for the Site Name Image, or NULL if not SVG.
   *
   * Call-nursing-crest (Michael, loop-bucket board 2026-12-21): the
   * platform-admin Site Name Image accepts SVG files only.
   */
  public static function siteNameImageUri(string $src): ?string {
    $path = (string) parse_url($src, PHP_URL_PATH);
    return preg_match('/\.svg$/i', $path) ? self::srcToUri($src, 'd7') : NULL;
  }

  /**
   * Whether a D7 router entry is the Yale template's photo galleries list.
   *
   * Call-galleries (Michael, loop-bucket board 2026-12-21, "a page per
   * gallery plus a list page"): the Yale D7 template lists its "slideshow"
   * posts on /galleries, a view defined in code (no views_display row), so
   * only D7's router shows it: views_page with the "galleries" view.
   */
  public static function isTemplateGalleriesRoute(string $page_callback, string $page_arguments): bool {
    $args = @unserialize($page_arguments, ['allowed_classes' => FALSE]);
    return $page_callback === 'views_page' && is_array($args) && ($args[0] ?? NULL) === 'galleries';
  }

  /**
   * An SVG with its own width and height, taken from its viewBox.
   *
   * Call-nursing-crest (loop round 3, Nursing): the YaleSites header inlines
   * the Site Name Image, and an SVG with only a viewBox (Nursing's logo)
   * collapses to zero width there, so the header showed no site name. Width
   * and height from the viewBox let the theme's max-width scale it. An SVG
   * that already has both, or has no usable viewBox, is unchanged.
   */
  public static function svgWithSize(string $svg): string {
    if (!preg_match('/<svg\b[^>]*>/i', $svg, $m)) {
      return $svg;
    }
    $tag = $m[0];
    if (preg_match('/\swidth\s*=/i', $tag) && preg_match('/\sheight\s*=/i', $tag)) {
      return $svg;
    }
    if (!preg_match('/\sviewBox\s*=\s*["\']\s*[-\d.]+[\s,]+[-\d.]+[\s,]+([\d.]+)[\s,]+([\d.]+)\s*["\']/i', $tag, $vb) || (float) $vb[1] <= 0 || (float) $vb[2] <= 0) {
      return $svg;
    }
    $clean = preg_replace('/\s(width|height)\s*=\s*("[^"]*"|\'[^\']*\')/i', '', $tag);
    $sized = preg_replace('/^<svg\b/i', sprintf('<svg width="%s" height="%s"', $vb[1], $vb[2]), $clean);
    return substr_replace($svg, $sized, strpos($svg, $tag), strlen($tag));
  }

  /**
   * The child pages a landing page's list shows, or NULL for no list.
   *
   * Call-landing-children (loop-bucket board 2026-12-21): a landing page that
   * already links to half or more of its children gets no list. Loop round 3
   * (Nursing's Giving, decided overnight, low): children the page already
   * links to are left out of the list, so no page shows twice.
   *
   * @param int[] $children
   *   D7 nids of the child pages, in D7 menu order.
   * @param int[] $linked
   *   D7 nids the landing page links to (D7Context::linkedNids()).
   */
  public static function childrenToList(array $children, array $linked): ?array {
    $children = array_map('intval', $children);
    $already = array_intersect($children, array_map('intval', $linked));
    if (!$children || count($already) * 2 >= count($children)) {
      return NULL;
    }
    return array_values(array_diff($children, $already));
  }

  /**
   * Whether a D7 menu path led nowhere on D7 itself.
   *
   * Dead-menu-links (Michael, loop-bucket board 2026-12-21): an internal
   * path with no node, alias, view or router entry was a page not found on
   * D7. External links and the front page never count as dead.
   */
  public static function deadOnD7(string $path, bool $has_target, bool $routed): bool {
    $path = trim($path, '/');
    if ($path === '' || $path === '<front>' || preg_match('#^(https?:|mailto:|tel:|//)#i', $path)) {
      return FALSE;
    }
    return !$has_target && !$routed;
  }

  /**
   * Whether an embed is a Google My Maps map (google.com/maps/d/...).
   */
  public static function isMyMaps(string $src): bool {
    return (bool) preg_match('#^(https?:)?//(www\.)?google\.[a-z.]+/maps/d/#i', trim($src));
  }

  /**
   * View block params set the way the D7 view showed its list.
   *
   * Demo board round 3 (Michael, Dec 8, findings 6 and 10): every View uses
   * what the View block offers to match D7, not a default.
   * - Display: a grid (measured side by side, or a grid style) is the Card
   *   Grid; a list or table with images is the List; without images, the
   *   Condensed list. A block type with a fixed display keeps it.
   * - Images: the List shows teaser images only when D7's rows had them.
   * - Pager: D7's full or mini pager is a pager with D7's count; a fixed
   *   count is a limited list; no pager is all items.
   * - Exposed filters: a filter visitors could set on a term or list field
   *   is the Category filter (the caller fills in its terms); any exposed
   *   filter also turns on the search box (Michael's ruling, Dec 8).
   * - Sort: D7's first sort, when the View block offers it for the type.
   *
   * @param array $p
   *   View block params (decoded).
   * @param array $shape
   *   D7Context::viewDisplayShape().
   */
  public static function applyD7Shape(array $p, array $shape, bool $fixed_mode = FALSE): array {
    $type = (string) (($p['filters']['types'] ?? ['post'])[0] ?? 'post');
    // Loop board call-small-headshots (Michael, 2026-12-22): a small headshot
    // counts as a photo in a list of people.
    if ($type === 'profile' && !empty($shape['headshot'])) {
      $shape['image'] = TRUE;
    }
    if (!$fixed_mode) {
      $grid = $shape['layout'] === 'grid' || ($shape['layout'] === '' && D7Context::isGridStyle((string) $shape['style']));
      // Loop board call-list-text-rows (Michael, 2026-12-22): D7 rows with a
      // summary and no photo are the List display without photos, so the
      // summary stays (W1YU News); Condensed shows only title and date.
      $p['view_mode'] = $grid ? 'card' : ($shape['image'] || !empty($shape['summary']) ? 'list_item' : 'condensed');
    }
    if (in_array($p['view_mode'] ?? '', ['card', 'list_item'], TRUE)) {
      // List rule order, level 2 (Michael, 2026-12-21): images or none is
      // part of the shape D7 showed. A grid measured on the live D7 page
      // without images stays a grid without them (and so is never turned
      // into a list later by the sparse-teaser rule, a level 3 detail).
      $measured_bare_grid = ($p['view_mode'] ?? '') === 'card' && $shape['layout'] === 'grid' && !$shape['image'];
      $p['field_options'] = !$measured_bare_grid && ($shape['image'] || ($p['view_mode'] ?? '') === 'card') ? ['show_thumbnail' => 'show_thumbnail'] + (array) ($p['field_options'] ?? []) : array_diff_key((array) ($p['field_options'] ?? []), ['show_thumbnail' => 1]);
    }
    // List-cards-per-row (Michael, loop-bucket board 2026-12-21, change to
    // the list shape fix): the card size that gives D7's cards per row. Small
    // cards sit 4 to a row in a full-width section, Large 3 (ys_views_basic
    // CARD_SIZE_OPTIONS). mbb Faculty showed 4 per row: Small.
    if (($p['view_mode'] ?? '') === 'card' && ($size = self::cardSizeFor((int) ($shape['per_row'] ?? 0))) !== NULL) {
      $p['card_size'] = $size;
    }
    $per = (int) $shape['per_page'];
    if (in_array($shape['pager'], ['full', 'mini'], TRUE) && $per > 0) {
      $p['display'] = 'pager';
      $p['limit'] = $per;
    }
    elseif (in_array($shape['pager'], ['full', 'mini'], TRUE)) {
      // A pager over 0 items a page: D7 showed them all.
      $p['display'] = 'all';
    }
    elseif ($shape['pager'] === 'some' && $per > 0) {
      $p['display'] = 'limit';
      $p['limit'] = $per;
    }
    elseif ($shape['pager'] === 'none' || ($shape['pager'] === 'some' && $per === 0)) {
      $p['display'] = 'all';
    }
    // Loop cycle 17 (koleskelab homepage News, 3 items and More news): a
    // view defined in code keeps the count the page showed; it showed all
    // 39 posts.
    elseif ($shape['pager'] === 'unknown' && ($p['display'] ?? '') !== 'limit') {
      $p['display'] = 'all';
    }
    // A card or condensed block in a column or sidebar has no room for
    // filters; only a full View offers them.
    if ($shape['exposed'] && !$fixed_mode) {
      $opts = (array) ($p['exposed_filter_options'] ?? []);
      $opts['show_search_filter'] = 'show_search_filter';
      foreach ($shape['exposed'] as $e) {
        if (!$e['search'] && in_array($e['column'], ['value', 'tid', 'target_id'], TRUE)) {
          $opts['show_category_filter'] = 'show_category_filter';
          if ($e['label'] !== '' && empty($p['category_filter_label'])) {
            $p['category_filter_label'] = preg_replace('/^(search|filter)\s+by\s+/i', '', $e['label']);
          }
        }
        if ($type === 'post' && preg_match('/year|date/i', $e['field'] . ' ' . $e['label'])) {
          $opts['show_year_filter'] = 'show_year_filter';
        }
      }
      $p['exposed_filter_options'] = $opts;
    }
    if ($shape['sort']) {
      $f = $shape['sort']['field'];
      $dir = $shape['sort']['order'] === 'DESC' ? 'DESC' : 'ASC';
      $want = match (TRUE) {
        $f === 'title' => $type === 'page' ? "title:$dir" : NULL,
        (bool) preg_match('/last_?name/', $f) => $type === 'profile' ? "field_last_name:$dir" : NULL,
        (bool) preg_match('/created|changed|date|year/', $f) => match ($type) {
          'post', 'resource' => "field_publish_date:$dir",
          'event' => "field_event_date:$dir",
          default => NULL,
        },
        default => NULL,
      };
      if ($want !== NULL) {
        $p['sort_by'] = $want;
      }
    }
    return $p;
  }

  /**
   * View block params for a D7 list page of posts in one category.
   *
   * Demo board round 3 (Michael, Dec 8, Chubb /past-fellows-date): newest
   * first, with teaser image and text, and on a long list (20 or more) the
   * Year filter and search box the post View offers. A fixed count (D7's
   * "current fellow" page showed one) is a limited list with no filters.
   */
  public static function postListPageParams(string $tid, int $limit, int $count): string {
    $p = json_decode(self::viewParams('post_list', $tid, 'list_item', '', $limit), TRUE);
    $p['sort_by'] = 'field_publish_date:DESC';
    if (!$limit && $count >= 20) {
      $p['display'] = 'pager';
      $p['limit'] = 20;
      $p['exposed_filter_options'] = ['show_year_filter' => 'show_year_filter', 'show_search_filter' => 'show_search_filter'];
    }
    return json_encode($p);
  }

  /**
   * View block params for a list of video or podcast pages (media ruling).
   *
   * Media ruling (Michael, 2026-12-18, yalesites-org/d7-migration#44): a
   * Pages View of the "Video" or "Podcast" page Category, cards with their
   * thumbnails, A to Z (the only order a Pages View has); 20 a page with a
   * pager on a long list (20 or more).
   */
  public static function mediaListParams(string $tid, int $count): string {
    $p = json_decode(self::viewParams('pages', $tid, 'card'), TRUE);
    if ($count >= 20) {
      $p['display'] = 'pager';
      $p['limit'] = 20;
    }
    return json_encode($p);
  }

  /**
   * View block (views_basic) params for a D7 list: post_list or event_list.
   */
  public static function viewParams(string $kind, string $filter = '', string $mode = '', string $period = '', int $limit = 0): string {
    $event = $kind === 'event_list';
    $people = $kind === 'profiles';
    $pages = $kind === 'pages';
    return json_encode([
      'view_mode' => $mode !== '' ? $mode : ($people ? 'card' : 'list_item'),
      'filters' => [
        'types' => [$event ? 'event' : ($people ? 'profile' : ($pages ? 'page' : 'post'))],
        // Round 6: a directory list is the profiles with one affiliation term.
        // A comma list is several terms (a D7 people page of several types).
        // Hub feedback (2026-10-27, Title IX): '&' between terms means all of them.
        'terms_include' => $filter !== '' ? array_map('intval', preg_split('/[,&]/', $filter)) : NULL,
        'terms_exclude' => NULL,
        'event_time_period' => $event ? ($period ?: 'future') : NULL,
      ],
      // The editor default for a new View block: teaser images on (round 5:
      // the D7 list showed thumbnails).
      // Teaser images on, except a people list without photos (round 6: the
      // alumni list showed an empty image slot beside every name).
      'field_options' => $people && $mode === 'list_item' ? [] : ['show_thumbnail' => 'show_thumbnail'],
      'event_field_options' => [],
      'post_field_options' => [],
      'exposed_filter_options' => [],
      'category_filter_label' => NULL,
      'category_included_terms' => NULL,
      'custom_vocab_included_terms' => NULL,
      'operator' => str_contains($filter, '&') ? ',' : '+',
      // Upcoming events read soonest first, so a limited list shows the next
      // ones, not the furthest out (2026-10-29). Past lists stay newest first.
      'sort_by' => $pages ? 'title:ASC' : ($people ? 'field_last_name:ASC' : ($event ? (($period ?: 'future') === 'future' ? 'field_event_date:ASC' : 'field_event_date:DESC') : 'field_publish_date:DESC')),
      'display' => $people || $pages ? 'all' : ($limit ? 'limit' : 'pager'),
      'limit' => $limit ?: 10,
      'offset' => 0,
      'show_current_entity' => 0,
      'pinned_to_top' => 0,
      'pin_label' => NULL,
    ]);
  }

  /**
   * View block params for a D7 calendar landing page: upcoming, then past.
   *
   * Batch-2 calls board (Michael, 2026-10-29): a calendar landing page is an
   * upcoming-events View (soonest first) with a "Past events" View under it
   * that shows only a few, then pagination (newest first).
   *
   * @return string[]
   *   The upcoming and the past View block params.
   */
  public static function calendarViewParams(int $past_per_page = 5): array {
    $upcoming = json_decode(self::viewParams('event_list', '', '', 'future'), TRUE);
    $upcoming['sort_by'] = 'field_event_date:ASC';
    $past = json_decode(self::viewParams('event_list', '', '', 'past'), TRUE);
    $past['display'] = 'pager';
    $past['limit'] = $past_per_page;
    return [json_encode($upcoming), json_encode($past)];
  }

  /**
   * The marker of a Resource View that keeps D7's order (document lists).
   *
   * Regrade (2026-10-30, yalesite389): document list Resources have no date
   * (resource-no-year-no-date), so a View sorted newest first fell back on
   * its tiebreaker, node ID newest first, and listed Reflections' issues in
   * reverse. They are created in D7's order, so "older first" (node ID
   * oldest first among equal dates) shows them as D7 did.
   */
  public static function d7OrderResourcesMarker(int $tid): string {
    return '<p>[[spike:resources:' . ($tid ?: '') . '~d7order|]]</p>';
  }

  /**
   * A resources marker's filter, split into its category filter and sort.
   *
   * @return string[]
   *   [filter, sort_by].
   */
  public static function resourceFilterSort(string $filter): array {
    if (str_ends_with($filter, '~d7order')) {
      return [substr($filter, 0, -strlen('~d7order')), 'field_publish_date:ASC'];
    }
    return [$filter, 'field_publish_date:DESC'];
  }

  /**
   * Resource View block params: condensed, newest first, one category or all.
   *
   * With $pager, $limit items per page with a pager (a D7 Views page that
   * paged its list, Green Chemistry's /publications at 25). $mode and
   * $field_options carry what D7 showed per item (D7Context::resourceListShows()).
   */
  public static function resourceViewParams(string $filter = '', int $limit = 0, string $sort = 'field_publish_date:DESC', bool $pager = FALSE, string $mode = 'condensed', array $field_options = []): string {
    // call-collection-lists: the teaser text switch is a resource option
    // (resource_field_options, yalesites-org/YaleSites-Internal#1723).
    $resource_options = isset($field_options['show_teaser_text']) ? ['show_teaser_text' => 'show_teaser_text'] : [];
    unset($field_options['show_teaser_text']);
    return json_encode([
      'view_mode' => $mode,
      'filters' => ['types' => ['resource'], 'terms_include' => $filter !== '' ? [(int) $filter] : NULL, 'terms_exclude' => NULL],
      'field_options' => $field_options,
    ] + ($resource_options ? ['resource_field_options' => $resource_options] : []) + [
      'exposed_filter_options' => [],
      'search_fields' => [],
      'category_filter_label' => NULL,
      'category_included_terms' => NULL,
      'custom_vocab_included_terms' => NULL,
      'operator' => '+',
      'sort_by' => $sort,
      'display' => $limit ? ($pager ? 'pager' : 'limit') : 'all',
      'limit' => $limit,
      'offset' => 0,
      'show_current_entity' => 0,
      'pinned_to_top' => 0,
      'pin_label' => NULL,
    ]);
  }

  /**
   * A list's filters with the ones that would offer no choices taken off.
   *
   * Loop round 4 (EPE, 2026-12-21): the Essay Library list showed a Category
   * filter reading "No options available" and a Published Year filter, but
   * none of its 41 publications had a category or a year. A filter with
   * nothing to pick is dropped; the search box stays.
   *
   * @return array
   *   [the params, the labels of the filters dropped].
   */
  public static function withoutEmptyFilters(array $params, bool $has_category, bool $has_year): array {
    $opts = (array) ($params['exposed_filter_options'] ?? []);
    $dropped = [];
    if (!$has_category && isset($opts['show_category_filter'])) {
      unset($opts['show_category_filter']);
      $params['category_filter_label'] = NULL;
      $dropped[] = 'Category';
    }
    if (!$has_year && isset($opts['show_year_filter'])) {
      unset($opts['show_year_filter']);
      $dropped[] = 'Year';
    }
    $params['exposed_filter_options'] = $opts;
    return [$params, $dropped];
  }

  /**
   * Resource View params with the Year and Category filters turned on.
   *
   * Publications ruling (Michael, 2026-12-18, yalesites-org/d7-migration#42):
   * an old publications list page is a Resources View visitors can filter
   * by Year and Category.
   */
  public static function withYearAndCategory(string $params): string {
    $p = json_decode($params, TRUE) ?: [];
    $p['exposed_filter_options'] = array_merge((array) ($p['exposed_filter_options'] ?? []), [
      'show_year_filter' => 'show_year_filter',
      'show_category_filter' => 'show_category_filter',
    ]);
    return json_encode($p);
  }

  /**
   * Whether a listed type's items carry their own text, not just photos.
   *
   * Loop round 7 (naturewalk): tree items with long write-ups were read as
   * photo galleries (a multi-image field) and put on one page as Galleries.
   *
   * @param int[] $word_counts
   *   Body word counts of the published items that have a body.
   */
  public static function itemsCarryText(array $word_counts, int $published): bool {
    if (!$word_counts || $published <= 0) {
      return FALSE;
    }
    // At least half the published items have a real write-up (40+ words).
    return count(array_filter($word_counts, static fn($n) => (int) $n >= 40)) * 2 >= $published;
  }

  /**
   * How a menu-linked D7 Views page's list comes over, for this display.
   *
   * Parity scan (2026-11-03, Green Chemistry): the list kind is chosen per D7
   * type (menu-linked-views-pages), but one type can be listed by several
   * Views pages. A views accordion of page items (Yale University Courses,
   * the "education" type that /education/high-school shows as cards) is an
   * Accordion, as D7 showed it.
   */
  public static function viewListMode(array $view_options, string $type_mode): string {
    return $type_mode === 'page' && ($view_options['style_plugin'] ?? '') === 'views_accordion' ? 'accordion' : $type_mode;
  }

  /**
   * The text a D7 Views list showed under each item's title, as one <p>.
   *
   * Parity scan (2026-11-03, Green Chemistry /partners/partners-at-yale):
   * a fields view that shows the body gives each card its text. A trimmed or
   * summary formatter shows the summary when there is one; else the start of
   * the body (TeaserText::fromBody()). No body field shown: ''.
   */
  public static function viewItemText(array $view_options, string $body, string $summary = '', int $max = 600): string {
    $field = $view_options['fields']['body'] ?? NULL;
    if (!is_array($field) || !empty($field['exclude'])) {
      return '';
    }
    $plain = self::trimSpace(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($summary), ENT_QUOTES | ENT_HTML5)));
    if ($plain !== '' && in_array($field['type'] ?? '', ['text_summary_or_trimmed', 'text_trimmed'], TRUE)) {
      return '<p>' . htmlspecialchars($plain, ENT_NOQUOTES) . '</p>';
    }
    return (string) TeaserText::fromBody($body, $max);
  }

  /**
   * A heading the theme prints as plain text, as that text.
   *
   * Parity scan (2026-11-03, Green Chemistry): custom card, card collection
   * and quick links headings print the field's raw text, and Twig escapes
   * it, so an escaped "F&amp;ES" showed as "F&amp;amp;ES". The value is the
   * plain words: no tags, entities decoded.
   */
  public static function plainHeading(string $heading): string {
    return self::trimSpace(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($heading), ENT_QUOTES | ENT_HTML5)));
  }

  /**
   * A D7 href as a link field URI.
   */
  public static function linkUri(string $href): string {
    $href = trim(html_entity_decode($href));
    if (preg_match('#^(https?:|mailto:|tel:)#i', $href)) {
      return $href;
    }
    if (str_starts_with($href, '#')) {
      return 'internal:/' . $href;
    }
    return 'internal:/' . ltrim($href, '/');
  }

  /**
   * A blockquote as a pull quote, or NULL when it's really a section/indent.
   *
   * Signals: no headings, lists, tables or images inside, and short (a pull
   * quote is a sentence or two). A trailing dash line, <cite> or <footer> is
   * the attribution.
   */
  public static function quotePiece(\DOMElement $bq): ?array {
    // Work on a copy: taking the attribution out must not touch the original.
    $bq = $bq->cloneNode(TRUE);
    foreach (['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'table', 'img', 'iframe'] as $t) {
      if ($bq->getElementsByTagName($t)->length) {
        return NULL;
      }
    }
    $cite = '';
    foreach (['cite', 'footer'] as $t) {
      $el = $bq->getElementsByTagName($t)->item(0);
      if ($el) {
        $cite = trim(preg_replace('/\s+/u', ' ', $el->textContent));
        $el->parentNode->removeChild($el);
        break;
      }
    }
    $paras = [];
    foreach ($bq->childNodes as $c) {
      $t = self::trimSpace(preg_replace('/\s+/u', ' ', $c->textContent));
      if ($t !== '') {
        $paras[] = $t;
      }
    }
    if ($cite === '' && count($paras) > 1 && preg_match('/^[\x{2014}\x{2013}-]\s*(.+)$/u', end($paras), $m)) {
      $cite = $m[1];
      array_pop($paras);
    }
    $text = implode(' ', $paras);
    if ($text === '' || mb_strlen($text) > 600) {
      return NULL;
    }
    return ['type' => 'quote', 'text' => $text, 'cite' => $cite];
  }

  /**
   * The only element child of an <a> when it's an image (possibly wrapped).
   */
  private static function soleImage(\DOMElement $a): ?\DOMElement {
    $imgs = $a->getElementsByTagName('img');
    return $imgs->length === 1 ? $imgs->item(0) : NULL;
  }

  /**
   * A heading that is only a link to a file becomes bold link text.
   *
   * Loop board call-link-only-headings (Michael, 2026-12-22, bold): Caccone
   * Lab's "Download a complete CV" is an h4 holding one PDF link. No section
   * follows it, so the heading order rule made it the biggest text on the
   * page. It stays a bold link in a paragraph.
   */
  private static function fileLinkHeadings(\DOMDocument $doc, \DOMElement $root): void {
    $xpath = new \DOMXPath($doc);
    foreach (iterator_to_array($xpath->query('.//h1 | .//h2 | .//h3 | .//h4 | .//h5 | .//h6', $root)) as $h) {
      $links = $h->getElementsByTagName('a');
      if ($links->length !== 1 || $h->getElementsByTagName('img')->length) {
        continue;
      }
      $a = $links->item(0);
      $path = rawurldecode((string) parse_url(trim($a->getAttribute('href')), PHP_URL_PATH));
      if (!preg_match('/\.(?:' . self::DOC_EXT . ')$/i', $path) || self::trimSpace($a->textContent) === '' || self::trimSpace($a->textContent) !== self::trimSpace($h->textContent)) {
        continue;
      }
      // A file link heading over its own write-up ("Sexual Consent", then a
      // paragraph about it) heads a section and stays. Only one followed by
      // nothing, another heading or a short line (an email, a phone) changes.
      $next = self::elementSibling($h, 1);
      if ($next && !preg_match('/^h[1-6]$/', strtolower($next->tagName)) && mb_strlen(self::trimSpace($next->textContent)) >= 60) {
        continue;
      }
      $p = $doc->createElement('p');
      $strong = $p->appendChild($doc->createElement('strong'));
      $link = $a->cloneNode(TRUE);
      foreach (['strong', 'b'] as $tag) {
        foreach (iterator_to_array($link->getElementsByTagName($tag)) as $b) {
          while ($b->firstChild) {
            $b->parentNode->insertBefore($b->firstChild, $b);
          }
          $b->parentNode->removeChild($b);
        }
      }
      $strong->appendChild($link);
      $h->parentNode->replaceChild($p, $h);
      self::$splitNotes[] = "A heading that was only a file link became bold link text: '" . self::trimSpace($a->textContent) . "'";
    }
  }

  /**
   * Pattern ruling: an <h1> in the body becomes h2, and lower headings shift.
   */
  private static function shiftH1(\DOMDocument $doc, \DOMElement $root): void {
    if ($root->getElementsByTagName('h1')->length === 0) {
      return;
    }
    foreach (['h5', 'h4', 'h3', 'h2', 'h1'] as $h) {
      foreach (iterator_to_array($root->getElementsByTagName($h)) as $el) {
        self::rename($doc, $el, 'h' . ((int) $h[1] + 1));
      }
    }
  }

  /**
   * Heading HTML in the case D7 showed it: Title Case when every letter is
   * lowercase (a theme's text-transform made it read capitalized) or the
   * heading's own style transforms it. Markup is kept; only text changes.
   */
  public static function headingCase(string $inner, string $attrs = ''): string {
    $text = html_entity_decode(strip_tags($inner), ENT_QUOTES | ENT_HTML5);
    $styled = (bool) preg_match('/text-transform\s*:\s*(uppercase|capitalize)/i', $attrs . ' ' . $inner);
    $lower = preg_match('/\p{Ll}/u', $text) && !preg_match('/\p{Lu}/u', $text);
    if (!$lower && !$styled) {
      return $inner;
    }
    $first = TRUE;
    $out = preg_replace_callback('/>([^<]*)</u', static function ($m) use (&$first) {
      return '>' . self::titleCase($m[1], $first) . '<';
    }, '>' . $inner . '<');
    return $out === NULL ? $inner : substr($out, 1, -1);
  }

  /**
   * Title Case for plain text: small words lowercase except first.
   */
  public static function titleCase(string $text, bool &$first = TRUE): string {
    $small = ['a', 'an', 'and', 'as', 'at', 'but', 'by', 'for', 'in', 'nor', 'of', 'on', 'or', 'the', 'to', 'with', 'vs'];
    return preg_replace_callback('/[\p{L}][\p{L}\p{N}\'’]*/u', static function ($m) use (&$first, $small) {
      $w = $m[0];
      $lw = mb_strtolower($w);
      $out = (!$first && in_array($lw, $small, TRUE)) ? $lw : (preg_match('/\p{Lu}/u', mb_substr($w, 1)) ? mb_strtoupper(mb_substr($w, 0, 1)) . mb_substr($w, 1) : mb_strtoupper(mb_substr($lw, 0, 1)) . mb_substr($lw, 1));
      $first = FALSE;
      return $out;
    }, $text) ?? $text;
  }

  /**
   * A D7 button as a button piece (href, title), or NULL.
   *
   * A form whose only visible control is one submit button (hidden fields
   * aside) is a link to its action, the hidden fields as the query when it
   * sends by GET. A paragraph or div whose only content is one link with a
   * button class (btn, button) is that link.
   */
  public static function buttonPiece(\DOMElement $el): ?array {
    $tag = strtolower($el->tagName);
    if ($tag === 'form') {
      $action = trim((string) $el->getAttribute('action'));
      if ($action === '' || preg_match('#^(javascript:|mailto:)#i', $action)) {
        return NULL;
      }
      $submit = NULL;
      $query = [];
      foreach ((new \DOMXPath($el->ownerDocument))->query('.//input | .//button | .//select | .//textarea', $el) as $c) {
        $ctag = strtolower($c->tagName);
        $type = strtolower((string) ($c->getAttribute('type') ?: ($ctag === 'button' ? 'submit' : 'text')));
        if ($ctag === 'input' && $type === 'hidden') {
          if ($c->getAttribute('name') !== '') {
            $query[(string) $c->getAttribute('name')] = (string) $c->getAttribute('value');
          }
          continue;
        }
        if (($ctag === 'input' && in_array($type, ['submit', 'button'], TRUE)) || ($ctag === 'button' && $type !== 'reset')) {
          if ($submit !== NULL) {
            return NULL;
          }
          $submit = $c;
          continue;
        }
        // A field to fill in: a real form, not a button.
        return NULL;
      }
      if (!$submit) {
        return NULL;
      }
      $title = self::trimSpace(preg_replace('/\s+/u', ' ', strtolower($submit->tagName) === 'button' ? $submit->textContent : (string) $submit->getAttribute('value')));
      if ($title === '') {
        return NULL;
      }
      $get = strtolower((string) ($el->getAttribute('method') ?: 'get')) === 'get';
      $href = $action . ($get && $query ? (str_contains($action, '?') ? '&' : '?') . http_build_query($query) : '');
      return ['type' => 'button', 'href' => $href, 'title' => $title];
    }
    $as = $el->getElementsByTagName('a');
    if ($as->length !== 1 || $el->getElementsByTagName('img')->length) {
      return NULL;
    }
    $a = $as->item(0);
    $text = self::trimSpace(preg_replace('/\s+/u', ' ', $a->textContent));
    if ($text === '' || self::trimSpace(preg_replace('/\s+/u', ' ', $el->textContent)) !== $text || !preg_match('/(^|\s)(btn|button)([-_\s]|$)/i', (string) $a->getAttribute('class'))) {
      return NULL;
    }
    $href = trim((string) $a->getAttribute('href'));
    return $href !== '' ? ['type' => 'button', 'href' => $href, 'title' => $text] : NULL;
  }

  /**
   * Lead lines D7 styled for emphasis become emphasized text, not headings.
   *
   * Demo board round 3 (Michael, Dec 8, Archaeology /resources and
   * /opportunities): a paragraph with D7's "intro" (or "lead") class; a
   * paragraph set in large type that reads as a sentence; and a heading at
   * the top of the page that is really a sentence (8 or more words ending in
   * . ! or ?, or over 120 characters). Each is wrapped for an Emphasized
   * Text block (walk() reads data-spike-emphasis), its inline font size
   * dropped. Sentence-like lines are never headings (fakeHeadings()).
   */
  private static function emphasisLines(\DOMDocument $doc, \DOMElement $root): void {
    $first = TRUE;
    foreach (iterator_to_array($root->childNodes) as $el) {
      if (!$el instanceof \DOMElement) {
        continue;
      }
      $text = self::trimSpace(preg_replace('/\s+/u', ' ', str_replace("\u{a0}", ' ', $el->textContent)));
      if ($text === '' && !$el->getElementsByTagName('img')->length) {
        continue;
      }
      $tag = strtolower($el->tagName);
      $class = ' ' . strtolower((string) $el->getAttribute('class')) . ' ';
      $hit = FALSE;
      if ($tag === 'p' && preg_match('/ (intro|lead|lede) /', $class)) {
        $hit = TRUE;
      }
      elseif ($tag === 'p' && self::isSentence($text) && self::largeStyled($el)) {
        $hit = TRUE;
      }
      // A question is a heading (an FAQ), never a lead line.
      elseif ($first && preg_match('/^h[2-6]$/', $tag) && self::isSentence($text) && !preg_match('/\?["\x{201D}\')]?$/u', $text)) {
        $hit = TRUE;
      }
      // Loop cycle 16 (caccone /publications): two sentence headings in a
      // row at the top ("To visit ..., click here." then "To download ...,
      // click here.") are both lead lines; only the first was, so the second
      // became a large H2. The top run of sentence headings counts.
      $first = $hit && preg_match('/^h[2-6]$/', $tag);
      if (!$hit) {
        continue;
      }
      $p = $doc->createElement('p');
      foreach (iterator_to_array($el->childNodes) as $n) {
        $p->appendChild($n);
      }
      // The platform style sets the size; D7's inline sizes and stray breaks go.
      foreach (iterator_to_array((new \DOMXPath($doc))->query('.//*[@style]', $p)) as $styled) {
        $styled->setAttribute('style', trim(preg_replace('/font-size\s*:[^;]*;?/i', '', (string) $styled->getAttribute('style'))));
        if ($styled->getAttribute('style') === '') {
          $styled->removeAttribute('style');
        }
      }
      while ($p->lastChild && ($p->lastChild instanceof \DOMText ? trim(str_replace("\u{a0}", ' ', $p->lastChild->nodeValue)) === '' : strtolower($p->lastChild->nodeName) === 'br')) {
        $p->removeChild($p->lastChild);
      }
      $wrap = $doc->createElement('div');
      $wrap->setAttribute('data-spike-emphasis', '1');
      $wrap->appendChild($p);
      $root->replaceChild($wrap, $el);
    }
  }

  /**
   * A line that reads as a sentence: 8+ words ending in . ! ?, or long.
   */
  public static function isSentence(string $text): bool {
    $text = self::trimSpace($text);
    $words = count(preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY));
    return mb_strlen($text) > 120 || ($words >= 8 && (bool) preg_match('/[.!?]["\x{201D}\')]?$/u', $text));
  }

  /**
   * An element (or the one element it wraps) set in 20px type or more.
   */
  private static function largeStyled(\DOMElement $el): bool {
    $els = [$el];
    foreach ($el->getElementsByTagName('*') as $c) {
      $els[] = $c;
    }
    foreach ($els as $e) {
      if (preg_match('/font-size\s*:\s*([\d.]+)\s*(px|pt|em|rem|%)/i', (string) $e->getAttribute('style'), $m)) {
        $px = match (strtolower($m[2])) {
          'pt' => (float) $m[1] * 4 / 3,
          'em', 'rem' => (float) $m[1] * 16,
          '%' => (float) $m[1] * 0.16,
          default => (float) $m[1],
        };
        if ($px >= 20 && self::trimSpace($e->textContent) === self::trimSpace($el->textContent)) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * This node's styled-line decisions from the run's overrides, by D7 path.
   *
   * @return array[]
   *   Each: match (the line's first words) and as (heading, emphasized or
   *   text).
   */
  public static function styledLineDecisionsFor(int $nid): array {
    $all = (array) \Drupal::state()->get('ys_migrate_spike.styled_lines', []);
    if (!$all) {
      return [];
    }
    try {
      $paths = D7Context::db()->query('SELECT alias FROM {url_alias} WHERE source = :s', [':s' => "node/$nid"])->fetchCol();
    }
    catch (\Exception) {
      $paths = [];
    }
    $out = [];
    foreach (array_merge(["node/$nid"], $paths) as $path) {
      foreach ((array) ($all['/' . ltrim((string) $path, '/')] ?? []) as $d) {
        $out[] = $d;
      }
    }
    return $out;
  }

  /**
   * Applies styled-line decisions: the top-level element whose text starts
   * with a decision's words becomes an h2 (heading), an emphasized line or a
   * plain paragraph. Lines with no decision are left to the rules.
   */
  public static function applyStyledLines(string $html, array $decisions): string {
    if (!$decisions || trim($html) === '') {
      return $html;
    }
    $doc = new \DOMDocument();
    libxml_use_internal_errors(TRUE);
    $doc->loadHTML('<?xml encoding="utf-8"?><div id="spike-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $root = $doc->getElementById('spike-root');
    if (!$root) {
      return $html;
    }
    $norm = static fn(string $t): string => mb_strtolower(self::trimSpace(preg_replace('/\s+/u', ' ', str_replace("\u{a0}", ' ', html_entity_decode($t, ENT_QUOTES | ENT_HTML5)))));
    $changed = FALSE;
    foreach (iterator_to_array((new \DOMXPath($doc))->query('.//p | .//h1 | .//h2 | .//h3 | .//h4 | .//h5 | .//h6', $root)) as $el) {
      $text = $norm($el->textContent);
      foreach ($decisions as $d) {
        $match = $norm((string) ($d['match'] ?? ''));
        if ($match === '' || !str_starts_with($text, $match)) {
          continue;
        }
        $as = (string) ($d['as'] ?? '');
        $new = $as === 'heading' ? $doc->createElement('h2') : $doc->createElement('p');
        foreach (iterator_to_array($el->childNodes) as $n) {
          $new->appendChild($n);
        }
        // Plain text is plain: no bold or size left for the heading rules.
        if ($as !== 'emphasized') {
          foreach (iterator_to_array((new \DOMXPath($doc))->query('.//*[@style]', $new)) as $styled) {
            $styled->removeAttribute('style');
          }
        }
        if ($as === 'heading' || $as === 'text') {
          foreach (['strong', 'b'] as $tag) {
            foreach (iterator_to_array($new->getElementsByTagName($tag)) as $b) {
              while ($b->firstChild) {
                $b->parentNode->insertBefore($b->firstChild, $b);
              }
              $b->parentNode->removeChild($b);
            }
          }
          $el->parentNode->replaceChild($new, $el);
        }
        elseif ($as === 'emphasized') {
          $wrap = $doc->createElement('div');
          $wrap->setAttribute('data-spike-emphasis', '1');
          $wrap->appendChild($new);
          $el->parentNode->replaceChild($wrap, $el);
        }
        else {
          $el->parentNode->replaceChild($new, $el);
        }
        $changed = TRUE;
        break;
      }
    }
    if (!$changed) {
      return $html;
    }
    $out = '';
    foreach ($root->childNodes as $c) {
      $out .= $doc->saveHTML($c);
    }
    return $out;
  }

  /**
   * HTML without </div> tags that close nothing.
   *
   * Nursing a11y (2026-12-22, /about/year-review-2024-2025): a D7 block
   * ended with more </div> than it opened. Joined with the blocks after it,
   * the extra closer ended the converter's wrapper and every later block
   * was lost. Unmatched closers are dropped; nothing else changes.
   */
  public static function dropStrayClosers(string $html): string {
    if (stripos($html, '</div') === FALSE || preg_match_all('#<div\b#i', $html) >= preg_match_all('#</div\s*>#i', $html)) {
      return $html;
    }
    $depth = 0;
    return preg_replace_callback('#<(/?)div\b[^>]*>#i', static function ($m) use (&$depth) {
      if ($m[1] === '') {
        $depth++;
        return $m[0];
      }
      if ($depth === 0) {
        return '';
      }
      $depth--;
      return $m[0];
    }, $html);
  }

  /**
   * A jump-link target id the platform keeps and browsers jump to.
   *
   * Demo board round 3 (Michael, Dec 8, CBB /students-alumni): D7 targets
   * like name="2025" are written as ids; an id that doesn't start with a
   * letter (or holds other characters) gets a safe form, "anchor-2025". The
   * same function rewrites every link to it, on this page and others.
   */
  public static function safeAnchorId(string $id): string {
    $id = trim(rawurldecode($id));
    if ($id === '' || preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $id)) {
      return $id;
    }
    $slug = trim(preg_replace('/[^A-Za-z0-9_-]+/', '-', $id), '-');
    return 'anchor-' . ($slug !== '' ? $slug : substr(md5($id), 0, 8));
  }

  /**
   * D7 jump-link targets as ids the text format keeps, links to match.
   *
   * Basic_html keeps id on h2-h6 and on <a>, never name. A named anchor
   * (<a name="2025">) inside or right before a heading gives the heading its
   * id and goes; elsewhere it becomes <a id="...">. Ids and the fragments of
   * links on this site (#2025, /page#2025, same-domain URLs) go through
   * safeAnchorId(), so they keep matching.
   */
  private static function anchorTargets(\DOMDocument $doc, \DOMElement $root): void {
    $xpath = new \DOMXPath($doc);
    foreach (iterator_to_array($xpath->query('.//a[@name and not(@href)] | .//a[@id and not(@href)]', $root)) as $a) {
      $id = self::safeAnchorId((string) ($a->getAttribute('id') ?: $a->getAttribute('name')));
      if ($id === '' || !$a->parentNode) {
        continue;
      }
      $heading = NULL;
      for ($p = $a->parentNode; $p instanceof \DOMElement && $p !== $root; $p = $p->parentNode) {
        if (preg_match('/^h[1-6]$/', strtolower($p->tagName))) {
          $heading = $p;
          break;
        }
      }
      if (!$heading && trim($a->textContent) === '' && ($next = self::elementSibling($a->parentNode instanceof \DOMElement && strtolower($a->parentNode->tagName) === 'p' && trim($a->parentNode->textContent) === '' ? $a->parentNode : $a, 1))
        && preg_match('/^h[1-6]$/', strtolower($next->tagName))) {
        $heading = $next;
      }
      if ($heading && !$heading->hasAttribute('id')) {
        $heading->setAttribute('id', $id);
        $holder = $a->parentNode;
        while ($a->firstChild) {
          $holder->insertBefore($a->firstChild, $a);
        }
        $holder->removeChild($a);
        if ($holder instanceof \DOMElement && strtolower($holder->tagName) === 'p' && trim($holder->textContent) === '' && !$holder->getElementsByTagName('*')->length && $holder->parentNode) {
          $holder->parentNode->removeChild($holder);
        }
        continue;
      }
      $a->removeAttribute('name');
      $a->setAttribute('id', $id);
    }
    // Word footnotes are links that are targets too: <a href="#_ftn1"
    // name="_ftnref1">. basic_html drops name, so it becomes the id.
    foreach (iterator_to_array($xpath->query('.//a[@name and @href and not(@id)]', $root)) as $a) {
      $id = self::safeAnchorId((string) $a->getAttribute('name'));
      $a->removeAttribute('name');
      if ($id !== '') {
        $a->setAttribute('id', $id);
      }
    }
    foreach (iterator_to_array($xpath->query('.//*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6][@id]', $root)) as $h) {
      $h->setAttribute('id', self::safeAnchorId((string) $h->getAttribute('id')));
    }
    $host = preg_replace('/^www\./', '', strtolower((string) (\Drupal::hasContainer() ? \Drupal::state()->get('ys_migrate_spike.host', '') : '')));
    foreach (iterator_to_array($xpath->query('.//a[@href]', $root)) as $a) {
      $a->setAttribute('href', self::withSafeFragment((string) $a->getAttribute('href'), $host));
    }
  }

  /**
   * A link with its fragment in safeAnchorId() form, when it points at this
   * site (a fragment only, a site path or the site's own domain).
   */
  public static function withSafeFragment(string $href, string $host = ''): string {
    $hash = strpos($href, '#');
    if ($hash === FALSE) {
      return $href;
    }
    $base = substr($href, 0, $hash);
    $own = $base === '' || (str_starts_with($base, '/') && !str_starts_with($base, '//'));
    if (!$own && $host !== '') {
      $h = preg_replace('/^www\./', '', strtolower((string) parse_url($base, PHP_URL_HOST)));
      $own = $h === $host;
    }
    return $own ? $base . '#' . self::safeAnchorId(substr($href, $hash + 1)) : $href;
  }

  /**
   * A bold heading D7 split over two lines becomes one line.
   *
   * Loop board call-split-heading-lines (Michael, 2026-12-22, yes): caas
   * shows "The Connecticut Academy" / "of Arts and Sciences" in bold on two
   * lines. Exactly two bold-only lines join when the second starts lowercase
   * or the first ends on a joining word (of, and, the). Three or more bold
   * lines stay a list of names.
   */
  private static function joinSplitBoldLines(\DOMElement $root): void {
    $xpath = new \DOMXPath($root->ownerDocument);
    $bold = static fn($n): bool => $n instanceof \DOMElement && strtolower($n->tagName) === 'p' && self::isBoldOnly($n) && mb_strlen(self::trimSpace($n->textContent)) <= 80;
    foreach (iterator_to_array($xpath->query('.//p', $root)) as $p) {
      if (!$p->parentNode || !$bold($p) || $bold(self::elementSibling($p, -1)) || !$bold($next = self::elementSibling($p, 1)) || $bold(self::elementSibling($next, 1))) {
        continue;
      }
      $a = self::trimSpace(str_replace("\u{a0}", ' ', $p->textContent));
      $b = self::trimSpace(str_replace("\u{a0}", ' ', $next->textContent));
      if (!preg_match('/^\p{Ll}/u', $b) && !preg_match('/\b(of|and|the|for|in|to|at|on|with|a|an|&)$/iu', $a)) {
        continue;
      }
      // Regressions: phone and fax lines (Nursing), a lettered item under a
      // label (yalesite585) and a byline (yalesite389) are separate lines.
      if (preg_match('/[\d:]/u', $a . $b) || preg_match('/^(\(?[a-z]{1,4}[.)]\s|by\s)/iu', $b)) {
        continue;
      }
      // Bold-only lines hold no links or images, so the joined text is all
      // that needs keeping.
      while ($p->firstChild) {
        $p->removeChild($p->firstChild);
      }
      $p->appendChild($p->ownerDocument->createElement('strong'))->appendChild($p->ownerDocument->createTextNode("$a $b"));
      $next->parentNode->removeChild($next);
      self::$splitNotes[] = "A bold line D7 split over two lines was joined: '$a $b'";
    }
  }

  /**
   * Whether a part is a small decorative image (no alt text, unlinked).
   *
   * Loop board call-small-image-beside-sidebar (Michael, 2026-12-22).
   */
  public static function decorativeBesideSidebar(array $part): bool {
    // Icon or ornament size, set in the line of text (walpole's hand is
    // inline, and linked). A floated photo beside text is content: caas's
    // 100px speaker headshots float beside each bio (regression).
    return in_array($part['type'] ?? '', ['image', 'wrapped'], TRUE) && !empty($part['small'])
      && ($part['width'] ?? 0) > 0 && $part['width'] <= self::DECORATIVE_PX
      && empty($part['float']) && empty($part['floated'])
      && trim((string) ($part['alt'] ?? '')) === '' && empty($part['caption']);
  }

  /**
   * Lines D7 editors styled to look like headings become headings.
   *
   * Demo board round 3 (Michael, Dec 8): Editoria11y's "possible heading"
   * check (QA_FAKE_HEADING in the editoria11y library) flags a paragraph
   * that starts with a bold run (3 to 120 characters, none of . : ; ? ! " ')
   * ending at the paragraph's end or a line break, when the rest is empty or
   * over 250 characters; and a paragraph set in large type (24px or more, 4
   * to 120 characters, no sentence punctuation) that doesn't follow a
   * heading. Each such line that has content after it becomes a heading
   * (the bold line split from a long paragraph under it). Left as they are:
   * full dates and times, greetings ("Dear ..."), a bold link on its own
   * line (a link, stem-perl ruling), three or more bold lines in a row (a
   * list of names), lines in list items, quotes and data tables. Inside a
   * layout table (columns) the rule applies as in the main column.
   */
  private static function fakeHeadings(\DOMDocument $doc, \DOMElement $root): void {
    $xpath = new \DOMXPath($doc);
    $last = 0;
    $last_fake = 0;
    // Demo board round 3 (Michael, Dec 8, EH Undergraduate Courses): a page
    // that repeats "bold title, then its own details" (courses, events,
    // positions) gets every title in that run promoted alike, when at least
    // half of them pass the strict test on their own. No words change.
    $titles = [];
    $strict = 0;
    foreach (iterator_to_array($xpath->query('.//p', $root)) as $p) {
      if (self::fakeHeadingIgnored($p) || !($loose = self::fakeHeadingLine($p, TRUE, TRUE)) || $loose['kind'] !== 'bold' || $loose['rest'] !== NULL) {
        continue;
      }
      $next = self::elementSibling($p, 1);
      if (!$next || preg_match('/^h[1-6]$/', strtolower($next->tagName)) || (strtolower($next->tagName) === 'p' && self::fakeHeadingLine($next, TRUE, TRUE))) {
        continue;
      }
      $titles[] = $p;
      $strict += self::fakeHeadingLine($p, FALSE, TRUE) ? 1 : 0;
    }
    $forced = count($titles) >= 3 && $strict * 2 >= count($titles) ? $titles : [];
    foreach (iterator_to_array($xpath->query('.//h1 | .//h2 | .//h3 | .//h4 | .//h5 | .//h6 | .//p', $root)) as $el) {
      $tag = strtolower($el->tagName);
      if ($tag !== 'p') {
        $last = (int) $tag[1];
        $last_fake = 0;
        continue;
      }
      if (!$el->parentNode || self::fakeHeadingIgnored($el)) {
        continue;
      }
      $relaxed = in_array($el, $forced, TRUE);
      // Decide on a dry run; the line's nodes move only once it's promoted.
      $hit = self::fakeHeadingLine($el, $relaxed, TRUE);
      if ($hit === NULL) {
        continue;
      }
      // Three or more bold lines in a row are a list (of names), not headings.
      if ($hit['kind'] === 'bold' && $hit['rest'] === NULL && !in_array($el, $forced, TRUE)) {
        $run = 1;
        foreach ([-1, 1] as $dir) {
          for ($n = $el; ($n = self::elementSibling($n, $dir)) && strtolower($n->tagName) === 'p' && ($h = self::fakeHeadingLine($n, FALSE, TRUE)) && $h['kind'] === 'bold' && $h['rest'] === NULL;) {
            $run++;
          }
        }
        if ($run >= 3) {
          continue;
        }
      }
      // Content has to follow: in the same paragraph, or the next element.
      $next = self::elementSibling($el, 1);
      if ($hit['rest'] === NULL && (!$next || preg_match('/^h[1-6]$/', strtolower($next->tagName)))) {
        continue;
      }
      $hit = self::fakeHeadingLine($el, $relaxed);
      if ($hit === NULL) {
        continue;
      }
      $level = $last_fake ?: ($last ? min(6, $last + 1) : 2);
      $h = $doc->createElement('h' . $level);
      foreach ($hit['nodes'] as $n) {
        $h->appendChild($n);
      }
      self::unwrapBold($h);
      $el->parentNode->insertBefore($h, $el);
      if ($hit['rest'] === NULL) {
        $el->parentNode->removeChild($el);
      }
      else {
        // The bold line and its <br> are gone from the paragraph; the long
        // text stays under the new heading.
        while ($el->firstChild && ($el->firstChild instanceof \DOMText ? trim($el->firstChild->nodeValue) === '' : strtolower($el->firstChild->nodeName) === 'br')) {
          $el->removeChild($el->firstChild);
        }
      }
      $last_fake = $level;
    }
  }

  /**
   * Whether a D7 page draws its main content block.
   *
   * Only a page that is clearly a D7 block layout counts as not drawing it:
   * blocks present, main content block absent.
   */
  public static function pageDrawsMain(string $html, string $nid = ''): bool {
    if (!str_contains($html, 'id="block-') || str_contains($html, 'id="block-system-main"')) {
      return TRUE;
    }
    // Loop cycle 22 (nursing): the theme draws the front node in full with no
    // block-system-main wrapper around it. Only that node counts: reflections
    // draws a different "home hero" node in full and hides the front text.
    if ($nid === '') {
      return FALSE;
    }
    $own = '(?:id="node-[\w-]*-' . $nid . '"|about="/node/' . $nid . '"|data-history-node-id="' . $nid . '")';
    return (bool) preg_match('#<[^>]*' . $own . '[^>]*\bview-mode-full\b|<[^>]*\bview-mode-full\b[^>]*' . $own . '#', $html);
  }

  /**
   * Whether a layout has no blocks in its content sections.
   *
   * The page's own title and banner sections (page meta, moderation control)
   * don't count.
   *
   * @param array $sections
   *   Layout Builder sections (getLayoutId() and getComponents()).
   */
  public static function layoutIsEmpty(array $sections): bool {
    foreach ($sections as $section) {
      if (in_array($section->getLayoutId(), ['ys_layout_banner', 'ys_layout_page_meta'], TRUE)) {
        continue;
      }
      if ($section->getComponents()) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Text HTML without the accessibility errors the converter can fix.
   *
   * Nursing a11y check (tonight list, 2026-12-22): headings with no text,
   * links with no words (only spaces or punctuation, no image) and tables
   * with no header cells. A table whose rows each start with a short label
   * (a date, a footnote number) gets those as row headers; other tables are
   * left for the owner. Reported once per kind.
   */
  public function a11yClean(string $html): string {
    [$out, $fixed] = self::a11yFix($html);
    foreach ($fixed as $kind => $n) {
      $this->a11yFixed[$kind] = ($this->a11yFixed[$kind] ?? 0) + $n;
    }
    return $out;
  }

  /**
   * Counts of a11yFix() changes on the page being built, by kind.
   */
  private array $a11yFixed = [];

  /**
   * See a11yClean(): [html, [kind => count]].
   */
  public static function a11yFix(string $html): array {
    $fixed = [];
    if ($html === '' || !preg_match('/<(h[1-6]|a|table)\b/i', $html)) {
      return [$html, $fixed];
    }
    $doc = new \DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?><div id="a11y-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    $root = $doc->getElementById('a11y-root') ?? $doc->documentElement;
    $xp = new \DOMXPath($doc);
    $blank = static fn(string $t): bool => trim(preg_replace('/[\s\x{00a0}\x{200b}]+/u', '', $t)) === '';
    foreach (iterator_to_array($xp->query('.//h1|.//h2|.//h3|.//h4|.//h5|.//h6', $root)) as $h) {
      if ($blank($h->textContent) && !$xp->query('.//img|.//iframe', $h)->length) {
        // A jump-link target keeps its id on an empty <a>, which isn't a link.
        if (($hid = $h->getAttribute('id')) !== '') {
          $t = $doc->createElement('a');
          $t->setAttribute('id', $hid);
          $h->parentNode->insertBefore($t, $h);
        }
        $h->parentNode->removeChild($h);
        $fixed['empty heading'] = ($fixed['empty heading'] ?? 0) + 1;
      }
    }
    // Only real links: an <a id> with no href is a jump-link target.
    foreach (iterator_to_array($xp->query('.//a[@href]', $root)) as $a) {
      if ($xp->query('.//img', $a)->length || trim((string) $a->getAttribute('aria-label')) !== '') {
        continue;
      }
      $words = preg_match('/[\p{L}\p{N}]/u', $a->textContent);
      if ($blank($a->textContent)) {
        $a->parentNode->removeChild($a);
        $fixed['link with no words'] = ($fixed['link with no words'] ?? 0) + 1;
      }
      elseif (!$words) {
        while ($a->firstChild) {
          $a->parentNode->insertBefore($a->firstChild, $a);
        }
        $a->parentNode->removeChild($a);
        $fixed['link with no words'] = ($fixed['link with no words'] ?? 0) + 1;
      }
    }
    foreach (iterator_to_array($xp->query('.//table', $root)) as $table) {
      if ($xp->query('.//th', $table)->length) {
        continue;
      }
      $rows = iterator_to_array($xp->query('.//tr', $table));
      $firsts = [];
      foreach ($rows as $tr) {
        $cells = $xp->query('./td', $tr);
        if ($cells->length < 2) {
          $firsts = [];
          break;
        }
        $firsts[] = $cells->item(0);
      }
      if (count($firsts) < 2 || array_filter($firsts, static fn($td) => mb_strlen(trim(preg_replace('/\s+/u', ' ', $td->textContent))) > 40)) {
        continue;
      }
      foreach ($firsts as $td) {
        $th = $doc->createElement('th');
        foreach (['colspan', 'rowspan'] as $attr) {
          if ($td->hasAttribute($attr)) {
            $th->setAttribute($attr, $td->getAttribute($attr));
          }
        }
        while ($td->firstChild) {
          $th->appendChild($td->firstChild);
        }
        $td->parentNode->replaceChild($th, $td);
      }
      $fixed['table with no header cells'] = ($fixed['table with no header cells'] ?? 0) + 1;
    }
    if (!$fixed) {
      return [$html, $fixed];
    }
    $out = '';
    foreach ($root->childNodes as $child) {
      $out .= $doc->saveHTML($child);
    }
    return [$out, $fixed];
  }

  /**
   * A heading alone right above cards becomes the Custom Cards title.
   *
   * Nursing tonight-list (Michael, 2026-12-22): the homepage's "Academic
   * Programs" stayed in the sidebar section while its cards moved to their
   * own section below the news. As the block's own title it goes with them.
   */
  public static function headingIntoCards(array $parts): array {
    foreach ($parts as $i => $p) {
      if (($p['type'] ?? '') === 'text' && isset($parts[$i + 1]) && ($parts[$i + 1]['type'] ?? '') === 'cards' && empty($parts[$i + 1]['heading'])
        && preg_match('#^\s*<h([2-6])\b[^>]*>(.*?)</h\1>\s*$#s', (string) $p['html'], $m)) {
        $parts[$i + 1]['heading'] = self::trimSpace(html_entity_decode(strip_tags($m[2]), ENT_QUOTES | ENT_HTML5));
        unset($parts[$i]);
      }
    }
    return array_values($parts);
  }

  /**
   * Whether a node sits inside another.
   */
  public static function isInside(\DOMNode $node, \DOMNode $ancestor): bool {
    for ($n = $node->parentNode; $n; $n = $n->parentNode) {
      if ($n === $ancestor) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * A node's text without the given nodes, block elements kept apart.
   *
   * @param \DOMNode[] $skip
   *   Nodes whose text is left out.
   */
  public static function textSkipping(\DOMNode $node, array $skip): string {
    if (in_array($node, $skip, TRUE)) {
      return ' ';
    }
    if ($node instanceof \DOMText) {
      return $node->data;
    }
    $out = '';
    foreach ($node->childNodes ?? [] as $child) {
      $out .= self::textSkipping($child, $skip);
    }
    return $node instanceof \DOMElement && preg_match('/^(p|div|h[1-6]|li|br|ul|ol)$/', $node->tagName) ? " $out " : $out;
  }

  /**
   * The text with only the first occurrence of a part removed.
   *
   * Loop round 6 (psychology): removing every occurrence of a card's
   * heading also cut it out of its text ("The Clinical Psychology area").
   */
  public static function withoutFirst(string $text, string $part): string {
    if ($part === '' || ($at = strpos($text, $part)) === FALSE) {
      return $text;
    }
    return substr($text, 0, $at) . substr($text, $at + strlen($part));
  }

  /**
   * Footer text with no line break left after a <br>.
   *
   * Basic HTML's line-break filter adds a second break for the newline D7
   * kept after each "<br />", so address lines got a blank line between them.
   */
  public static function footerTextBreaks(string $html): string {
    return (string) preg_replace('#(<br\s*/?>)[ \t]*\r?\n\s*#i', '$1', $html);
  }

  /**
   * Whether a header link's path could be a D7 Views page: a site path, not
   * a node, a file, the front page or an external, mail or phone link.
   */
  public static function headerViewsPathCandidate(string $path): bool {
    return $path !== '' && $path !== '<front>' && !preg_match('#^(node/\d+|https?:|mailto:|tel:|sites/|user)#i', $path) && (bool) preg_match('#^[a-z0-9_\-/]+$#i', $path);
  }

  /**
   * Lines the fake-heading rule never touches: in a list, quote, heading,
   * data table or link context.
   */
  private static function fakeHeadingIgnored(\DOMElement $p): bool {
    for ($a = $p->parentNode; $a instanceof \DOMElement; $a = $a->parentNode) {
      $t = strtolower($a->tagName);
      if (in_array($t, ['li', 'blockquote', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'a', 'figure', 'dd', 'dt'], TRUE)) {
        return TRUE;
      }
      if ($t === 'table' && !self::isLayoutTable($a)) {
        return TRUE;
      }
      if ($a->hasAttribute('data-spike-emphasis')) {
        return TRUE;
      }
      if ($a->getAttribute('id') === 'spike-root') {
        break;
      }
    }
    return FALSE;
  }

  /**
   * What Editoria11y would flag in one paragraph, or NULL.
   *
   * @return array|null
   *   kind (bold or large), text, nodes (the heading's child nodes, already
   *   detached from the paragraph) and rest (the remaining text, or NULL).
   */
  public static function fakeHeadingLine(\DOMElement $p, bool $relaxed = FALSE, bool $dry = FALSE): ?array {
    if ($p->getElementsByTagName('img')->length || $p->getElementsByTagName('iframe')->length) {
      return NULL;
    }
    $kids = array_values(array_filter(iterator_to_array($p->childNodes), static fn($n) => !($n instanceof \DOMText && trim(str_replace("\u{a0}", ' ', $n->nodeValue)) === '')));
    if (!$kids) {
      return NULL;
    }
    $plain = static fn(string $t): string => self::trimSpace(preg_replace('/\s+/u', ' ', str_replace("\u{a0}", ' ', $t)));
    $first = $kids[0];
    // Bold: the paragraph starts with <strong>/<b>, ending at the end or a <br>.
    if ($first instanceof \DOMElement && in_array(strtolower($first->tagName), ['strong', 'b'], TRUE)) {
      $text = $plain($first->textContent);
      $after = $kids[1] ?? NULL;
      $ends = $after === NULL || ($after instanceof \DOMElement && strtolower($after->tagName) === 'br');
      // Demo board round 3 (Michael, Dec 8, EH Graduate Certificate): a
      // numbered line ("1. Elective Coursework", "2. Workshop: \u{201C}Topics\u{201D}")
      // is a heading too; past its number only a sentence ending rules it out.
      $numbered = preg_match('/^\(?([IVXLC]+|\d{1,2}|[A-H])[.)]\s*(.+)$/u', $text, $nm);
      // Loop round 4 (EPE Lectures): a middle initial is not sentence
      // punctuation ("The Robert H. Litowitz Lecture Series").
      $bad = $numbered ? preg_match('/[.;?!]$|[.;?!]\s/u', $nm[2]) : preg_match('/[.:;?!"\'\x{201C}\x{201D}\x{2018}\x{2019}]/u', preg_replace('/(?<=\s)\p{Lu}\.(?=\s\p{Lu})/u', '', $text));
      // In a repeated run of bold titles (fakeHeadings()), the punctuation
      // and length limits give way: a course title may hold a colon.
      if (!$ends || mb_strlen($text) < 3 || mb_strlen($text) > ($relaxed ? 200 : 120) || ($bad && !$relaxed)) {
        return NULL;
      }
      if ($first->getElementsByTagName('a')->length || self::isDateTimeText($text) || preg_match('/^dear\b/i', $text) || preg_match('#^(https?://|www\.)#i', $text)) {
        return NULL;
      }
      $rest = '';
      foreach (array_slice($kids, 1) as $n) {
        $rest .= $n->textContent;
      }
      $rest = $plain($rest);
      if ($rest !== '' && mb_strlen($rest) <= 250) {
        // A bold lead-in to a short paragraph.
        return NULL;
      }
      if ($dry) {
        return ['kind' => 'bold', 'text' => $text, 'nodes' => [], 'rest' => $rest !== '' ? $rest : NULL];
      }
      $p->removeChild($first);
      return ['kind' => 'bold', 'text' => $text, 'nodes' => [$first], 'rest' => $rest !== '' ? $rest : NULL];
    }
    // Large type: the paragraph's own style, or one element wrapping it all.
    $styled = static function (\DOMElement $e): bool {
      $style = strtolower((string) $e->getAttribute('style'));
      if (preg_match('/font-size\s*:\s*([\d.]+)\s*(px|pt|em|rem|%)/', $style, $m)) {
        $px = match ($m[2]) {
          'pt' => (float) $m[1] * 4 / 3,
          'em', 'rem' => (float) $m[1] * 16,
          '%' => (float) $m[1] * 0.16,
          default => (float) $m[1],
        };
        return $px >= 24;
      }
      if (preg_match('/font-size\s*:\s*(x-large|xx-large|xxx-large)/', $style)) {
        return TRUE;
      }
      return strtolower($e->tagName) === 'font' && (int) $e->getAttribute('size') >= 5;
    };
    $wrapper = count($kids) === 1 && $first instanceof \DOMElement ? $first : NULL;
    if ($styled($p) || ($wrapper && $styled($wrapper))) {
      $text = $plain($p->textContent);
      $prev = self::elementSibling($p, -1);
      if (mb_strlen($text) < 4 || mb_strlen($text) > 120 || preg_match('/[.;?!"]/', $text) || $p->getElementsByTagName('a')->length
        || ($prev && preg_match('/^h[1-6]$/', strtolower($prev->tagName))) || self::isDateTimeText($text)) {
        return NULL;
      }
      if ($dry) {
        return ['kind' => 'large', 'text' => $text, 'nodes' => [], 'rest' => NULL];
      }
      $nodes = [];
      foreach (iterator_to_array(($wrapper && $styled($wrapper) ? $wrapper : $p)->childNodes) as $n) {
        $nodes[] = $n->parentNode->removeChild($n);
      }
      return ['kind' => 'large', 'text' => $text, 'nodes' => $nodes, 'rest' => NULL];
    }
    return NULL;
  }

  /**
   * Unwraps <strong>/<b> inside a heading (headings are bold already).
   */
  private static function unwrapBold(\DOMElement $h): void {
    foreach (['strong', 'b'] as $tag) {
      foreach (iterator_to_array($h->getElementsByTagName($tag)) as $b) {
        while ($b->firstChild) {
          $b->parentNode->insertBefore($b->firstChild, $b);
        }
        $b->parentNode->removeChild($b);
      }
    }
  }

  /**
   * Pattern ruling: short bold-only paragraphs become headings.
   *
   * The level is one below the last real heading (h2 when there is none).
   */
  private static function boldParagraphsToHeadings(\DOMDocument $doc, \DOMElement $root, string $title = ''): void {
    $last = 0;
    $proper = NULL;
    $walk = static function (\DOMElement $el) use (&$walk, &$last, &$proper, $doc, $root, $title): void {
      foreach (iterator_to_array($el->childNodes) as $child) {
        if (!$child instanceof \DOMElement) {
          continue;
        }
        $tag = strtolower($child->tagName);
        if (preg_match('/^h([2-6])$/', $tag, $m)) {
          $last = (int) $m[1];
          continue;
        }
        if ($tag === 'p' && self::isBoldOnly($child)) {
          // Hub feedback (2026-10-27, environment review former staff): three
          // or more bold lines in a row are a list of names, not headings.
          $run = [$child];
          foreach ([-1, 1] as $dir) {
            for ($n = $child; ($n = self::elementSibling($n, $dir)) && strtolower($n->tagName) === 'p' && self::isBoldOnly($n, TRUE);) {
              $run[] = $n;
            }
          }
          if (count($run) < 3) {
            $proper ??= self::properWords($root, $title);
            self::sentenceCaseHeading(self::rename($doc, $child, 'h' . min(4, $last ? $last + 1 : 2), TRUE), $proper);
          }
          continue;
        }
        if (in_array($tag, ['div', 'section', 'article'], TRUE)) {
          $walk($child);
        }
      }
    };
    $walk($root);
  }

  /**
   * An all-caps bold label promoted to a heading goes to sentence case.
   *
   * Ruling (Michael, 2026-10-29, history funding opportunities): "OUTSIDE
   * FELLOWSHIPS OR GRANTS:" reads as shouting on YaleSites. Sentence case,
   * trailing colon dropped, logged for the owner. Yale, I, a leading section
   * number, short tokens with a digit and known acronyms stay capitalized.
   *
   * Hub fix (2026-10-29, Jewish studies, Telly Awards, Franke Lectures): a
   * word the page writes capitalized mid-sentence ($proper, from
   * properWords()) is a proper noun and keeps its capital.
   *
   * @param \DOMElement $h
   *   The heading.
   * @param string[] $proper
   *   Proper nouns, keyed by their lowercase form.
   */
  private static function sentenceCaseHeading(\DOMElement $h, array $proper = []): void {
    $old = trim(preg_replace('/\s+/u', ' ', str_replace("\u{a0}", ' ', $h->textContent)));
    if (preg_match('/\p{Ll}/u', $old) || preg_match_all('/\p{L}{2,}/u', $old) < 2) {
      return;
    }
    $xpath = new \DOMXPath($h->ownerDocument);
    $texts = array_values(array_filter(iterator_to_array($xpath->query('.//text()', $h)), static fn($t) => self::trimSpace($t->nodeValue) !== ''));
    $first = TRUE;
    foreach ($texts as $i => $t) {
      // A leading section number ("II.", "3)") stays as typed.
      $number = $i === 0 && preg_match('/^\s*\(?([IVXLC]+|\d{1,2}|[A-H])[.)]\s*/u', $t->nodeValue, $m) ? $m[0] : '';
      $t->nodeValue = $number . preg_replace_callback('/[\p{L}\p{N}]+/u', static function (array $m) use (&$first, $proper): string {
        $word = $m[0];
        $lead = $first;
        $first = FALSE;
        if ($word === 'PHD') {
          return 'PhD';
        }
        if (in_array($word, self::HEADING_ACRONYMS, TRUE) || (mb_strlen($word) <= 4 && preg_match('/\d/', $word) && preg_match('/\p{L}/u', $word))) {
          return $word;
        }
        $lower = mb_strtolower($word);
        if ($lower === 'yale' || $lower === 'i') {
          return mb_strtoupper(mb_substr($lower, 0, 1)) . mb_substr($lower, 1);
        }
        if (isset($proper[$lower])) {
          return $proper[$lower];
        }
        return $lead ? mb_strtoupper(mb_substr($lower, 0, 1)) . mb_substr($lower, 1) : $lower;
      }, substr($t->nodeValue, strlen($number)));
    }
    if ($texts) {
      $last = end($texts);
      $last->nodeValue = preg_replace('/[\s\x{a0}]*:[\s\x{a0}]*$/u', '', $last->nodeValue);
    }
    $new = trim(preg_replace('/\s+/u', ' ', str_replace("\u{a0}", ' ', $h->textContent)));
    if ($new !== $old) {
      self::$splitNotes[] = "Heading changed from all caps to sentence case: '$old' -> '$new'";
    }
  }

  /**
   * Words the page capitalizes mid-sentence: proper nouns.
   *
   * A Title-case word (Hyman, Telly) in the body text, not at the start of a
   * sentence or line, and not inside a heading. The page title counts the
   * same way (its first word doesn't). Short function words (The, Of, In)
   * never count.
   *
   * @return string[]
   *   The words as written, keyed by their lowercase form.
   */
  public static function properWords(\DOMElement $root, string $title = ''): array {
    $xp = new \DOMXPath($root->ownerDocument);
    $blocks = [];
    foreach ($xp->query('.//p | .//li | .//td | .//th | .//dd | .//dt | .//figcaption | .//blockquote | .//div[not(.//p or .//div or .//li or .//table)]', $root) as $el) {
      if (!$xp->query('ancestor-or-self::*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6]', $el)->length) {
        $blocks[] = $el->textContent;
      }
    }
    $blocks[] = $title;
    $skip = ['the', 'a', 'an', 'and', 'or', 'of', 'in', 'on', 'at', 'to', 'for', 'by', 'with', 'from', 'about', 'as'];
    $words = [];
    foreach ($blocks as $text) {
      $text = trim(preg_replace('/[\s\x{a0}]+/u', ' ', $text));
      // A word after a letter, digit, comma, semicolon, quote or closing
      // bracket and one space is mid-sentence.
      preg_match_all('/(?<=[\p{L}\p{N},;\'"\x{2019}\x{201D})] )\p{Lu}\p{Ll}+\b/u', $text, $m);
      foreach ($m[0] as $word) {
        $lower = mb_strtolower($word);
        if (!in_array($lower, $skip, TRUE)) {
          $words[$lower] = $word;
        }
      }
    }
    return $words;
  }

  /**
   * A paragraph of 4+ lines that are each a name becomes a bulleted list.
   *
   * Ruling (Michael, 2026-10-29, Yale-Smithsonian Advisory Committee): one
   * name per line, split by <br>, optionally with ", title". Needs 4+ lines
   * and 80% of them reading as a name. Inline markup (links, em) stays on its
   * line. A first line ending in ":" is a lead-in: it stays a paragraph above
   * the list and isn't counted.
   *
   * Hub fix (2026-10-29, Yale-Smithsonian /about-us): the 80-character cap is
   * on the name (before the first comma), not the whole line, so a long title
   * after the name doesn't sink the list. A line over 300 characters is prose.
   */
  private static function nameLinesToList(\DOMDocument $doc, \DOMElement $root): void {
    foreach (iterator_to_array($root->getElementsByTagName('p')) as $p) {
      $brs = 0;
      foreach ($p->childNodes as $n) {
        $brs += $n instanceof \DOMElement && strtolower($n->tagName) === 'br' ? 1 : 0;
      }
      if ($brs < 3 || $brs !== $p->getElementsByTagName('br')->length) {
        continue;
      }
      for ($up = $p->parentNode; $up instanceof \DOMElement; $up = $up->parentNode) {
        if (strtolower($up->tagName) === 'li') {
          continue 2;
        }
      }
      $lines = [[]];
      foreach (iterator_to_array($p->childNodes) as $n) {
        if ($n instanceof \DOMElement && strtolower($n->tagName) === 'br') {
          $lines[] = [];
          continue;
        }
        $lines[count($lines) - 1][] = $n;
      }
      $text = static fn(array $nodes) => trim(preg_replace('/\s+/u', ' ', str_replace("\u{a0}", ' ', implode('', array_map(static fn($n) => $n->textContent, $nodes)))));
      $lines = array_values(array_filter($lines, static fn($nodes) => $text($nodes) !== ''));
      // A lead-in line ("Committee members:") stays a paragraph above the list.
      $lead = $lines && str_ends_with($text($lines[0]), ':') ? array_shift($lines) : NULL;
      if (count($lines) < 4) {
        continue;
      }
      $names = 0;
      foreach ($lines as $nodes) {
        $line = $text($nodes);
        if (mb_strlen(explode(',', $line, 2)[0]) > 80 || mb_strlen($line) > 300) {
          continue 2;
        }
        $names += self::isNameLine($line) ? 1 : 0;
      }
      if ($names < 0.8 * count($lines)) {
        continue;
      }
      $ul = $doc->createElement('ul');
      foreach ($lines as $nodes) {
        $li = $ul->appendChild($doc->createElement('li'));
        foreach ($nodes as $n) {
          $li->appendChild($n);
        }
        if ($li->firstChild instanceof \DOMText) {
          $li->firstChild->nodeValue = self::trimSpace($li->firstChild->nodeValue, '', 'left');
        }
        if ($li->lastChild instanceof \DOMText) {
          $li->lastChild->nodeValue = self::trimSpace($li->lastChild->nodeValue, '', 'right');
        }
      }
      if ($lead) {
        $intro = $doc->createElement('p');
        foreach ($lead as $n) {
          $intro->appendChild($n);
        }
        $p->parentNode->insertBefore($intro, $p);
      }
      $p->parentNode->replaceChild($ul, $p);
      self::$splitNotes[] = sprintf('Line-per-name paragraph turned into a bulleted list (%d names)', count($lines));
    }
  }

  /**
   * A line that starts with a person's name: 2-4 capitalized words or initials.
   *
   * Particles (de, van) and suffixes (Jr., III) are allowed; whatever follows
   * a comma is the title or affiliation. No URLs, no sentence break mid-line.
   * A role in parentheses after the name ("Tamar Gendler (Faculty co-chair),
   * Dean") and zero-width spaces pasted from Word are ignored.
   */
  public static function isNameLine(string $line): bool {
    $line = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $line);
    if (preg_match('#https?://|www\.|@#i', $line) || preg_match('/\p{Ll}{2}[.!?]\s+\p{Lu}/u', $line)) {
      return FALSE;
    }
    $name = trim(preg_replace('/\s*\([^()]{1,40}\)\s*$/u', '', trim(explode(',', $line, 2)[0])));
    $word = "(?:\p{Lu}\.(?:\s?\p{Lu}\.)?|\p{Lu}[\p{L}'\x{2019}]*(?:-\p{Lu}?[\p{L}'\x{2019}]+)*)";
    $particle = "(?:de|del|della|der|den|di|da|du|la|le|van|von|bin|al|y)";
    $suffix = "(?:\s+(?:Jr\.?|Sr\.?|II|III|IV))?";
    return (bool) preg_match("/^$word(?:\s+(?:$particle\s+)*$word){1,3}$suffix\$/u", $name);
  }

  /**
   * A paragraph that's only one <strong>/<b>, short, with content after it.
   */

  /**
   * A <div> holding only inline content is a paragraph.
   *
   * Board (POC round 2, saga FAQ): paragraphs written as <div>s, with
   * <div>&nbsp;</div> spacers, ran together once the divs were unwrapped.
   */
  /**
   * Paragraphs numbered by hand ("1)", "2.", "(a)") as a real ordered list.
   *
   * Hub feedback (2026-10-27, privacy advisory council): text pasted from
   * Word was a run of paragraphs with typed numbers, indented by inline
   * margins. YaleSites drops the margins, so the list lost its shape. Two or
   * more numbered paragraphs in a row become an <ol>; lettered ones under a
   * number become a nested list.
   */
  /**
   * Table header cells typed with caps lock inverted, in title case.
   *
   * Hub feedback (2026-10-27, andover newton job board): "OrgANIZATION/cOMPANY
   * nAME" showed as capitals on D7, whose theme uppercased table headers.
   * YaleSites shows the text as typed.
   */

  /**
   * A mailto link shows the address its words show (Dec 7 leftover fix).
   *
   * Sample 30 (yalesite283 /about/director-and-assistant-director): D7 stored
   * <a href="mailto:richard.prum@yale.edu">ty.kamp@yale.edu</a>. D7's email
   * filter wrapped the shown address in its own mailto link, which is the one
   * a visitor clicked, so D7 sent mail to the shown address. Without that
   * filter the stale href won. When a mailto link's words are exactly one
   * email address, the href follows the words.
   */
  public static function mailtoShownAddress(\DOMElement $root): void {
    foreach (iterator_to_array($root->getElementsByTagName('a')) as $a) {
      $href = trim(html_entity_decode((string) $a->getAttribute('href'), ENT_QUOTES | ENT_HTML5));
      $shown = self::trimSpace(preg_replace('/[\s\x{a0}]+/u', ' ', $a->textContent));
      if (!preg_match('/^mailto:\s*([^?]*)(\?.*)?$/i', $href, $m) || !preg_match('/^[\w.+\'-]+@[\w-]+(\.[\w-]+)+$/u', $shown)) {
        continue;
      }
      if (strcasecmp(trim(rawurldecode($m[1])), $shown) !== 0) {
        $a->setAttribute('href', 'mailto:' . $shown . ($m[2] ?? ''));
        self::$splitNotes[] = "Email link pointed at another address than it showed; it now goes to $shown";
      }
    }
  }

  /**
   * Sample-30 fix (Dec 6, yalesite956): adjacent links to the same URL merge.
   *
   * D7 editors left "U", "C" and " Berkeley CDIPS" as three links to one
   * page; YaleSites drew each with its own external-link arrow.
   */
  public static function mergeAdjacentLinks(\DOMElement $root): void {
    foreach (iterator_to_array($root->getElementsByTagName('a')) as $a) {
      if (!$a->parentNode || !$a->hasAttribute('href')) {
        continue;
      }
      // Dec 7 second pass (yalesite801 /resources/teaching): "<a>t</a>
      // <span><a>o be ...</a></span>", one link split at a span edge, drew an
      // external-link icon after the "t". The first part moves into the span
      // so the two merge below.
      $next = $a->nextSibling;
      if ($next instanceof \DOMElement && strtolower($next->tagName) === 'span' && ($inner = $next->firstChild) instanceof \DOMElement
        && strtolower($inner->tagName) === 'a' && $inner->getAttribute('href') === $a->getAttribute('href')) {
        $next->insertBefore($a, $inner);
      }
      while (($next = $a->nextSibling) instanceof \DOMElement && strtolower($next->tagName) === 'a'
        && $next->getAttribute('href') === $a->getAttribute('href')) {
        while ($next->firstChild) {
          $a->appendChild($next->firstChild);
        }
        $next->parentNode->removeChild($next);
      }
    }
  }

  /**
   * Unwraps links with no words or image in them (their spaces are kept).
   *
   * Batch-3 hub feedback (2026-11-01, Environmental Humanities archived
   * courses): D7 had a link around a lone &nbsp; right after a link to
   * another file. YaleSites adds a file icon to every file link, so the
   * empty one showed a second download icon beside the first. A link with
   * no text reads as nothing to a screen reader either. Named anchors (no
   * href) stay.
   */
  private static function emptyLinks(\DOMElement $root): void {
    foreach (iterator_to_array($root->getElementsByTagName('a')) as $a) {
      if (trim((string) $a->getAttribute('href')) === ''
        || preg_replace('/[\s\x{a0}\x{200b}]+/u', '', $a->textContent) !== ''
        || $a->getElementsByTagName('img')->length || $a->getElementsByTagName('svg')->length
        || $a->getElementsByTagName('picture')->length || $a->getElementsByTagName('drupal-media')->length) {
        continue;
      }
      // Only spaces in plain inline wrappers: an icon-font element (<i
      // class="fa ...">) is a link's visible face, so it stays.
      foreach ($a->getElementsByTagName('*') as $el) {
        if (!in_array($el->nodeName, ['span', 'strong', 'em', 'b', 'u', 'font', 'br'], TRUE) || $el->getAttribute('class') !== '') {
          continue 2;
        }
      }
      $parent = $a->parentNode;
      while ($a->firstChild) {
        $parent->insertBefore($a->firstChild, $a);
      }
      $parent->removeChild($a);
      // One text node again, as if the link had never been there.
      $parent->normalize();
      self::$splitNotes[] = 'Link with no words unwrapped (it showed a stray link or file icon)';
    }
  }

  /**
   *
   */
  private static function invertedCapsHeaders(\DOMElement $root): void {
    foreach ($root->getElementsByTagName('th') as $th) {
      $xpath = new \DOMXPath($th->ownerDocument);
      foreach ($xpath->query('.//text()', $th) as $t) {
        if (preg_match('/\b[a-z][A-Z]{2,}|[a-z]{2,}[A-Z]{3,}/', $t->nodeValue)) {
          $t->nodeValue = ucwords(strtolower($t->nodeValue), " /-(");
        }
      }
    }
  }

  /**
   *
   */
  private static function numberedParagraphs(\DOMDocument $doc, \DOMElement $root): void {
    $marker = static function (\DOMElement $p): ?array {
      $text = ltrim(str_replace("\u{a0}", ' ', $p->textContent));
      if (preg_match('/^(\(?\d{1,2}[.)])\s+\S/u', $text, $m)) {
        return [0, $m[1]];
      }
      if (preg_match('/^(\(?(?:[a-h]|i{1,3}|iv|vi{0,3})\))\s+\S/u', $text, $m)) {
        return [1, $m[1]];
      }
      return NULL;
    };
    // Removes the typed marker, then the spaces after it, across text nodes.
    $strip = static function (\DOMElement $el, string $token): void {
      $xpath = new \DOMXPath($el->ownerDocument);
      $todo = $token;
      foreach ($xpath->query('.//text()', $el) as $t) {
        $v = preg_replace('/^[\s\x{a0}]+/u', '', $t->nodeValue);
        if ($todo !== '') {
          if (!str_starts_with($v, $todo)) {
            if ($v === '') {
              $t->nodeValue = '';
              continue;
            }
            break;
          }
          $v = substr($v, strlen($todo));
          $todo = '';
        }
        $v = preg_replace('/^[\s\x{a0}]+/u', '', $v);
        $t->nodeValue = $v;
        if ($v !== '') {
          break;
        }
      }
    };
    $kids = array_values(array_filter(iterator_to_array($root->childNodes), static fn($n) => !($n instanceof \DOMText && trim($n->textContent) === '')));
    for ($i = 0; $i < count($kids); $i++) {
      $run = [];
      for ($j = $i; $j < count($kids) && $kids[$j] instanceof \DOMElement && $kids[$j]->tagName === 'p' && ($mk = $marker($kids[$j])); $j++) {
        if (!$run && $mk[0] !== 0) {
          break;
        }
        $run[] = [$kids[$j], $mk];
      }
      if (count(array_filter($run, static fn($r) => $r[1][0] === 0)) < 2) {
        continue;
      }
      // The numbering carries on after an image or other break, e.g. (1) (2)
      // [image] (3): turning only the first steps into a list would mix two
      // styles, so the whole series stays as typed.
      $tops = array_values(array_filter($run, static fn($r) => $r[1][0] === 0));
      $next = (int) preg_replace('/\D/', '', end($tops)[1][1]) + 1;
      // Only the next numbered paragraphs count: a series that restarts at 1
      // (author notes, then references) is a new list, not a continuation.
      $last = NULL;
      // Counting down (a newest-first publication list) is left as before.
      $first_n = (int) preg_replace('/\D/', '', $tops[0][1][1]);
      for ($k = $first_n < $next - 1 ? $j : count($kids); $k < count($kids); $k++) {
        if (!($kids[$k] instanceof \DOMElement && $kids[$k]->tagName === 'p' && ($mk = $marker($kids[$k])) && $mk[0] === 0)) {
          continue;
        }
        if ((int) preg_replace('/\D/', '', $mk[1]) !== $next) {
          break;
        }
        [$last, $next] = [$k, $next + 1];
      }
      if ($last !== NULL) {
        $i = $last;
        continue;
      }
      $ol = $doc->createElement('ol');
      $kids[$i]->parentNode->insertBefore($ol, $kids[$i]);
      $li = NULL;
      $sub = NULL;
      foreach ($run as [$p, [$level, $token]]) {
        $strip($p, $token);
        $item = $doc->createElement('li');
        while ($p->firstChild) {
          $item->appendChild($p->firstChild);
        }
        if ($level === 0) {
          $ol->appendChild($item);
          [$li, $sub] = [$item, NULL];
        }
        else {
          if (!$sub) {
            $sub = $doc->createElement('ol');
            $sub->setAttribute('type', 'a');
            $li->appendChild($sub);
          }
          $sub->appendChild($item);
        }
        $p->parentNode->removeChild($p);
      }
      $i = $j - 1;
    }
  }

  /**
   *
   */
  private static function divParagraphs(\DOMDocument $doc, \DOMElement $root): void {
    $block = ['p', 'div', 'ul', 'ol', 'dl', 'table', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'iframe', 'section', 'figure', 'hr', 'form', 'video'];
    $divs = iterator_to_array($root->getElementsByTagName('div'));
    foreach (array_reverse($divs) as $div) {
      if ($div === $root || self::columnChildren($div)) {
        continue;
      }
      foreach ($div->childNodes as $c) {
        if ($c instanceof \DOMElement && in_array(strtolower($c->tagName), $block, TRUE)) {
          continue 2;
        }
      }
      self::rename($doc, $div, 'p');
    }
  }

  /**
   * <li><p>text</p></li> is just <li>text</li>.
   *
   * Board (POC round 2, sharecenter): lists of single-paragraph items looked
   * double spaced.
   */
  private static function listItemParagraphs(\DOMElement $root): void {
    foreach (iterator_to_array($root->getElementsByTagName('li')) as $li) {
      $els = array_values(array_filter(iterator_to_array($li->childNodes), static fn($n) => $n instanceof \DOMElement));
      $text = '';
      foreach ($li->childNodes as $n) {
        if ($n instanceof \DOMText) {
          $text .= $n->wholeText;
        }
      }
      if (count($els) === 1 && strtolower($els[0]->tagName) === 'p' && self::trimSpace($text) === '') {
        // Drop the whitespace around the <p> first: libxml merges a moved text
        // node into an adjacent one and PHP then shows it twice (round 5,
        // sharecenter: "[undergraduate students] [undergraduate students]").
        foreach (iterator_to_array($li->childNodes) as $n) {
          if ($n instanceof \DOMText) {
            $li->removeChild($n);
          }
        }
        while ($els[0]->firstChild) {
          $li->insertBefore($els[0]->firstChild, $els[0]);
        }
        $li->removeChild($els[0]);
      }
    }
  }

  /**
   *
   */
  private static function isBoldOnly(\DOMElement $p, bool $any_next = FALSE): bool {
    // Board (POC round 2, stem-perl): a bold link or URL on its own line is a
    // link, not a heading.
    if ($p->getElementsByTagName('a')->length || $p->getElementsByTagName('img')->length || preg_match('#^\s*(https?://|www\.)#i', $p->textContent)) {
      return FALSE;
    }
    // Every word is bold. Hub feedback (2026-10-27, andover newton strategic
    // plan): the bold can sit inside italics or spans, and a section number
    // ("I.", "2)") in front of it can be plain.
    $xpath = new \DOMXPath($p->ownerDocument);
    $bold = 0;
    $first = TRUE;
    foreach ($xpath->query('.//text()', $p) as $t) {
      $v = self::trimSpace($t->nodeValue);
      if ($v === '') {
        continue;
      }
      $in_bold = FALSE;
      for ($a = $t->parentNode; $a && $a !== $p; $a = $a->parentNode) {
        if ($a instanceof \DOMElement && in_array(strtolower($a->tagName), ['strong', 'b'], TRUE)) {
          $in_bold = TRUE;
        }
      }
      if ($in_bold) {
        $bold++;
      }
      elseif (!preg_match('/^[.):\-\x{2013}]+$/u', $v) && !($first && preg_match('/^\(?([IVXLC]+|\d{1,2}|[A-H])[.)]?$/', $v))) {
        return FALSE;
      }
      $first = FALSE;
    }
    if (!$bold) {
      return FALSE;
    }
    $text = trim(str_replace("\u{a0}", ' ', $p->textContent));
    $len = mb_strlen($text);
    $numbered = (bool) preg_match('/^\(?([IVXLC]+|\d{1,2}|[A-H])[.)]\s/', $text);
    $next = $p->nextSibling;
    while ($next && $next instanceof \DOMText && trim($next->wholeText) === '') {
      $next = $next->nextSibling;
    }
    return $len > 3 && $len < ($numbered ? 160 : 90) && ($any_next || $next !== NULL);
  }

  /**
   * The previous (-1) or next (1) element sibling, skipping blank text.
   */
  private static function elementSibling(\DOMNode $n, int $dir): ?\DOMElement {
    do {
      $n = $dir < 0 ? $n->previousSibling : $n->nextSibling;
    } while ($n && !$n instanceof \DOMElement && trim($n->textContent) === '');
    return $n instanceof \DOMElement ? $n : NULL;
  }

  /**
   * Pattern ruling: <dl> becomes bold terms with their text.
   */
  private static function definitionLists(\DOMDocument $doc, \DOMElement $root): void {
    foreach (iterator_to_array($root->getElementsByTagName('dl')) as $dl) {
      foreach (iterator_to_array($dl->childNodes) as $item) {
        if (!$item instanceof \DOMElement) {
          continue;
        }
        $p = $doc->createElement('p');
        if (strtolower($item->tagName) === 'dt') {
          $strong = $doc->createElement('strong');
          while ($item->firstChild) {
            $strong->appendChild($item->firstChild);
          }
          $p->appendChild($strong);
        }
        else {
          while ($item->firstChild) {
            $p->appendChild($item->firstChild);
          }
        }
        $dl->parentNode->insertBefore($p, $dl);
      }
      $dl->parentNode->removeChild($dl);
    }
  }

  /**
   * Unwraps <sub>/<sup> used to shrink whole sentences (words kept).
   *
   * Hub feedback (2026-10-28, hebrew /courses, history phd overview): D7
   * editors wrapped notes in <sub><sup> or <sup> to make them small. In
   * YaleSites each level is 75% and nested ones compound, so the note came
   * out unreadably tiny. Real footnote marks, ordinals and formulas (one or
   * two words) keep their tag.
   */
  private static function proseSubSup(\DOMElement $root): void {
    $els = [];
    foreach (['sub', 'sup'] as $tag) {
      foreach ($root->getElementsByTagName($tag) as $el) {
        $els[] = $el;
      }
    }
    foreach ($els as $el) {
      // FALSE only on invalid UTF-8; then leave the tag alone.
      $words = preg_split('/[\s\x{00a0}]+/u', self::trimSpace($el->textContent), -1, PREG_SPLIT_NO_EMPTY) ?: [];
      if (count($words) < 3 || !$el->parentNode) {
        continue;
      }
      while ($el->firstChild) {
        $el->parentNode->insertBefore($el->firstChild, $el);
      }
      $el->parentNode->removeChild($el);
    }
  }

  /**
   * Renames an element, keeping its children. Optionally unwraps one <strong>.
   */
  private static function rename(\DOMDocument $doc, \DOMElement $el, string $tag, bool $unwrap_bold = FALSE): \DOMElement {
    $new = $doc->createElement($tag);
    $source = $el;
    if ($unwrap_bold) {
      foreach ($el->childNodes as $n) {
        if ($n instanceof \DOMElement) {
          $source = $n;
        }
      }
    }
    while ($source->firstChild) {
      $new->appendChild($source->firstChild);
    }
    $el->parentNode->replaceChild($new, $el);
    return $new;
  }

  /**
   * Pattern ruling: document links point at the migrated file itself.
   *
   * Ys_core's getUrlType() shows the download icon for URLs ending in a
   * document extension, so the link has to be the file URL, not /media/N.
   */
  public static function documentHref(string $href, string $dest_dir, ?string $own_host = NULL): string {
    // Dec 7 leftover fix (yalesite313 Yale Chemical Hygiene Plan): a document
    // on another site (ehs.yale.edu/sites/default/files/...) is not one of
    // this site's files. It used to be pointed at a local copy that never
    // existed, and then the link was removed as dead.
    $host = preg_replace('/^www\./', '', strtolower((string) parse_url(trim($href), PHP_URL_HOST)));
    if ($host !== '') {
      if ($own_host === NULL) {
        try {
          $own_host = \Drupal::hasContainer() ? (string) \Drupal::state()->get('ys_migrate_spike.host', '') : '';
        }
        catch (\Throwable) {
          $own_host = '';
        }
      }
      $own = preg_replace('/^www\./', '', strtolower(trim($own_host)));
      if ($own !== '' && $host !== $own) {
        return $href;
      }
    }
    if (preg_match('#^(?:https?://[^/]+)?/sites/default/files/(?!' . preg_quote($dest_dir, '#') . '/)(.+\.(?:' . self::DOC_EXT . '))$#i', $href, $m)) {
      return '/sites/default/files/' . $dest_dir . '/' . $m[1];
    }
    return $href;
  }

  /**
   * Left or right if an <img> floats (style, align or a left/right class).
   */
  private static function floatOf(\DOMElement $img): ?string {
    $style = strtolower((string) $img->getAttribute('style'));
    if (preg_match('/float\s*:\s*(left|right)/', $style, $m)) {
      return $m[1];
    }
    $align = strtolower((string) $img->getAttribute('align'));
    if (in_array($align, ['left', 'right'], TRUE)) {
      return $align;
    }
    // POC round 2: the Yale D7 templates float with class="floatright".
    if (preg_match('/\b(?:image-|img-|align-|float-?|pull-)?(left|right)\b/', strtolower((string) $img->getAttribute('class')), $m)) {
      return $m[1];
    }
    return NULL;
  }

  /**
   * The host of a URL, without www.
   */
  private static function hostOf(string $src): string {
    if (str_starts_with($src, '//')) {
      $src = 'https:' . $src;
    }
    return preg_replace('/^www\./', '', strtolower((string) parse_url($src, PHP_URL_HOST)));
  }

  /**
   * Turns a YouTube or Vimeo URL into the oEmbed watch URL, or NULL.
   *
   * Core's oEmbed providers only match https://*.youtube.com/watch,
   * https://youtu.be/ and https://vimeo.com/, so http://, protocol-relative,
   * bare youtube.com, /embed/, youtube-nocookie and player.vimeo.com URLs
   * all become https://www.youtube.com/watch?v=ID or https://vimeo.com/ID.
   */
  public static function videoUrl(string $src): ?string {
    $src = html_entity_decode($src, ENT_QUOTES | ENT_HTML5);
    if (str_starts_with($src, '//')) {
      $src = 'https:' . $src;
    }
    if (preg_match('#(?:youtube(?:-nocookie)?\.com/(?:embed/|v/|watch\?(?:[^\#\s"\']*?&)?v=)|youtu\.be/)([A-Za-z0-9_-]{11})#i', $src, $m)) {
      return 'https://www.youtube.com/watch?v=' . $m[1];
    }
    if (preg_match('#vimeo\.com/(?:video/)?(\d+)#', $src, $m)) {
      return 'https://vimeo.com/' . $m[1];
    }
    return NULL;
  }

  /**
   * Maps an <img src> to the public:// URI the migrated file lives at.
   */
  public static function srcToUri(string $src, string $dest_dir): ?string {
    $path = parse_url($src, PHP_URL_PATH) ?: $src;
    if (preg_match('#/files/styles/[^/]+/public/(.+)$#', $path, $m)) {
      $rel = $m[1];
    }
    elseif (preg_match('#/files/(.+)$#', $path, $m)) {
      $rel = $m[1];
    }
    else {
      return NULL;
    }
    return 'public://' . trim($dest_dir, '/') . '/' . rawurldecode($rel);
  }

  /**
   * Creates a non-reusable block.
   */
  /**
   * The D7 view a list block being built came from (finding 6 and 10).
   */
  private ?array $pendingShape = NULL;

  private function block(string $type, string $info, array $fields): BlockContentInterface {
    // Demo board round 3 (findings 6 and 10): a View built for a D7 views
    // block matches how D7 showed it (applyD7Shape()). The generic View block
    // picks its display; the card, list and condensed blocks keep theirs.
    if ($this->pendingShape !== NULL && isset($fields['field_view_params']['params'])) {
      $decoded = json_decode((string) $fields['field_view_params']['params'], TRUE);
      if (is_array($decoded)) {
        $fields['field_view_params']['params'] = json_encode(self::applyD7Shape($decoded, $this->pendingShape, $type !== 'view'));
      }
    }
    if ($type === 'image_banner' && !isset($fields['field_style_variation'])) {
      $fields['field_style_variation'] = $this->bannerSizeFor((int) ($fields['field_media']['target_id'] ?? 0));
    }
    $fields = $this->fitLinks($fields);
    foreach ($fields as $fname => $fval) {
      if (is_array($fval) && isset($fval['value']) && is_string($fval['value']) && ($fval['format'] ?? '') === 'basic_html') {
        $fields[$fname]['value'] = $this->a11yClean($fval['value']);
      }
    }
    $block = $this->entityTypeManager->getStorage('block_content')->create([
      'type' => $type,
      'info' => $info,
      'reusable' => FALSE,
    ] + $fields);
    $block->save();
    return $block;
  }

  /**
   * The "Migration: broken links" page's text, from the hub scan.
   *
   * Node-shortlinks ruling (Michael, open-calls board and chat 2026-10-29):
   * old D7 /node/N links stay broken (no redirects), and every broken link
   * the scan found is listed on an unpublished page on the site, so it shows
   * on a multidev alongside the handoff. Grouped by why it's broken: old
   * /node/N addresses, pages the migration lost (D7 serves them), links
   * already broken on D7, and the rest. Each lists the pages that link to it.
   *
   * @param array $broken
   *   poc/hub_scan.py entries: path, status, linked_from, linked_from_count,
   *   and cause (migration, inherited, unknown) when D7 was checked.
   * @param int $pages
   *   How many pages the scan checked.
   * @param string $scanned
   *   When it ran, as words ("October 29, 2026").
   * @param string $host
   *   The D7 site's host, for links to the old page.
   */
  public static function brokenLinksHtml(array $broken, int $pages, string $scanned, string $host = ''): string {
    $esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES);
    $n = count($broken);
    $html = '<p>This page is for the site team, not visitors, and stays unpublished. '
      . ($scanned !== '' ? 'Our scan on ' . $esc($scanned) : 'Our scan')
      . ($pages ? ' checked ' . $pages . ' page' . ($pages === 1 ? '' : 's') . ' and' : '')
      . ($n ? ' found ' . $n . ' link' . ($n === 1 ? '' : 's') . ' that go' . ($n === 1 ? 'es' : '') . ' nowhere. Fix or remove each one on the pages listed, then delete this page.</p>' : ' found no broken links. You can delete this page.</p>');
    $groups = [
      'node' => ['Old /node/ addresses', 'The old site\'s numbered addresses don\'t carry over and don\'t redirect, on purpose. Point these links at the page\'s new address.'],
      'migration' => ['Pages that didn\'t come over', 'The old site has a page at these addresses. Rebuild the page, or point the links somewhere else.'],
      'inherited' => ['Already broken on the old site', 'These went nowhere on the old site too.'],
      'unknown' => ['Not checked against the old site', ''],
    ];
    $by = array_fill_keys(array_keys($groups), []);
    foreach ($broken as $b) {
      $path = (string) ($b['path'] ?? '');
      $by[preg_match('#^/node/\d+$#', $path) ? 'node' : (in_array($b['cause'] ?? '', ['migration', 'inherited'], TRUE) ? $b['cause'] : 'unknown')][] = $b;
    }
    foreach ($groups as $key => [$heading, $intro]) {
      if (!$by[$key]) {
        continue;
      }
      $html .= '<h2>' . $esc($heading) . ' (' . count($by[$key]) . ')</h2>' . ($intro !== '' ? '<p>' . $esc($intro) . '</p>' : '') . '<ul>';
      foreach ($by[$key] as $b) {
        $path = (string) $b['path'];
        $status = is_numeric($b['status'] ?? NULL) ? (string) $b['status'] : 'error page';
        $from = array_map(static fn($p) => '<a href="' . $esc((string) $p) . '">' . $esc((string) $p) . '</a>', (array) ($b['linked_from'] ?? []));
        $more = (int) ($b['linked_from_count'] ?? count($from)) - count($from);
        $old = $host !== '' && $key === 'migration' ? ' (<a href="https://' . $esc($host . $path) . '">on the old site</a>)' : '';
        $html .= '<li><code>' . $esc($path) . '</code> (' . $esc($status) . ')' . $old
          . ($from ? '. Linked from ' . implode(', ', $from) . ($more > 0 ? ' and ' . $more . ' more' : '') : '') . '</li>';
      }
      $html .= '</ul>';
    }
    return $html;
  }

  /**
   * Rewrites links to D7 node numbers (/node/1280) in HTML.
   *
   * $map gets the D7 node number and returns the path to link to (the
   * migrated page, or the D7 alias of a node that didn't migrate), FALSE to
   * drop the link and keep its text (dead-link ruling), or NULL to leave the
   * link alone. Only relative links: the own-domain step has already made the
   * site's own absolute links relative, and /node/N on another site is that
   * site's node. Links to a node's sub-pages (/node/1280/edit) are left alone.
   */
  public static function remapNodeLinks(string $html, callable $map): string {
    // Hub feedback (2026-10-28): /node/N on the new site is a different node,
    // so a link to an unmigrated D7 node can't stay /node/N.
    return preg_replace_callback('#(<a\b[^>]*?\bhref=["\'])/node/(\d+)/?(?=["\'?\#])([^>]*>)(.*?)(</a>)#is',
      static function ($m) use ($map) {
        $p = $map((int) $m[2]);
        return $p === FALSE ? $m[4] : ($p !== NULL ? $m[1] . $p . $m[3] . $m[4] . $m[5] : $m[0]);
      }, $html);
  }

  /**
   * Drops links to the given site paths, keeping their text.
   *
   * Open-calls board (Michael, 2026-10-29, webforms): a link to a D7 webform
   * (not rebuilt) by its address loses the link and keeps its text, like the
   * dead-link ruling. Relative links, and absolute links to the site's own
   * domain.
   *
   * @param string $html
   *   The HTML.
   * @param string[] $paths
   *   Site paths (no leading slash), any case.
   * @param string $own
   *   The site's own host (links to it count as relative).
   *
   * @return array
   *   The HTML, and how many links were dropped.
   */
  public static function unlinkPaths(string $html, array $paths, string $own = '', bool|string $keep = FALSE, ?array &$hits = NULL): array {
    $set = [];
    foreach ($paths as $p) {
      $set[mb_strtolower(trim(rawurldecode((string) $p), '/'))] = TRUE;
    }
    unset($set['']);
    $own = preg_replace('/^www\./', '', mb_strtolower($own));
    $n = 0;
    if (!$set) {
      return [$html, 0];
    }
    $html = preg_replace_callback('#<a\b[^>]*?\bhref=(["\'])([^"\']*)\1[^>]*>(.*?)</a>#is', static function ($m) use ($set, $own, $keep, &$n, &$hits) {
      $url = html_entity_decode(trim($m[2]));
      $host = preg_replace('/^www\./', '', mb_strtolower((string) parse_url($url, PHP_URL_HOST)));
      $relative = str_starts_with($url, '/') && !str_starts_with($url, '//');
      if (!$relative && !($own !== '' && $host === $own && preg_match('#^https?://#i', $url))) {
        return $m[0];
      }
      $path = mb_strtolower(trim(rawurldecode((string) parse_url($url, PHP_URL_PATH)), '/'));
      if (!isset($set[$path])) {
        return $m[0];
      }
      $n++;
      if ($keep !== FALSE) {
        // Demo board round 3 (Michael, Dec 8, EH certificate "click here"):
        // the link stays. With a host (webforms, Michael's ruling): the live
        // D7 form's address, which still works, flagged for the owner to
        // rebuild the form; otherwise the site's own address for the page.
        $rel = '/' . trim((string) parse_url($url, PHP_URL_PATH), '/') . (parse_url($url, PHP_URL_QUERY) ? '?' . parse_url($url, PHP_URL_QUERY) : '') . (parse_url($url, PHP_URL_FRAGMENT) ? '#' . parse_url($url, PHP_URL_FRAGMENT) : '');
        $to = is_string($keep) && $keep !== '' ? 'https://' . $keep . $rel : $rel;
        if ($hits !== NULL || is_string($keep)) {
          $hits[$to] = ($hits[$to] ?? 0) + 1;
        }
        return str_replace($m[1] . $m[2] . $m[1], $m[1] . htmlspecialchars($to, ENT_QUOTES) . $m[1], $m[0]);
      }
      return $m[3];
    }, $html);
    return [$html, $n];
  }

  /**
   * The owner handoff line for a D7 webform that wasn't rebuilt.
   *
   * Open-calls board (Michael, 2026-10-29, webforms): D7 webforms aren't
   * rebuilt; the handoff lists each one with its fields and who it emailed,
   * so the owner can rebuild it with the form tool they want.
   *
   * @param string $title
   *   The webform node's title.
   * @param string $path
   *   Its D7 address.
   * @param array $components
   *   webform_component rows (cid, name, type, required), in form order.
   * @param array $emails
   *   Enabled webform_emails addresses: an address list, or a component cid.
   */
  public static function webformNote(string $title, string $path, array $components, array $emails): string {
    $kinds = [
      'textfield' => 'text',
      'textarea' => 'long text',
      'email' => 'email',
      'select' => 'choice',
      'number' => 'number',
      'date' => 'date',
      'time' => 'time',
      'file' => 'file upload',
      'grid' => 'grid',
      'phone' => 'phone',
    ];
    $names = [];
    $fields = [];
    foreach ($components as $c) {
      $c = (array) $c;
      $label = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $c['name']), ENT_QUOTES | ENT_HTML5)));
      $names[(string) $c['cid']] = $label;
      // Text, layout and hidden parts aren't fields a visitor fills in.
      if (in_array($c['type'], ['markup', 'fieldset', 'pagebreak', 'hidden', 'layout_box'], TRUE) || $label === '') {
        continue;
      }
      $fields[] = $label . ' (' . ($kinds[$c['type']] ?? $c['type']) . (!empty($c['required']) ? ', required' : '') . ')';
    }
    $to = [];
    foreach ($emails as $e) {
      $e = trim((string) $e);
      if (ctype_digit($e)) {
        $to[] = isset($names[$e]) ? 'the address typed in "' . $names[$e] . '"' : 'an address typed in the form';
      }
      else {
        foreach (preg_split('/[\s,;]+/', $e, -1, PREG_SPLIT_NO_EMPTY) as $address) {
          $to[] = $address === 'default' ? "the old site's default address" : $address;
        }
      }
    }
    $to = array_values(array_unique($to));
    return sprintf('Webform not rebuilt: "%s" (%s). Fields: %s. %s',
      $title, $path, $fields ? implode(', ', $fields) : 'none', $to ? 'Sent each entry to: ' . implode(', ', $to) . '.' : 'Sent no email (entries were only kept on the old site).');
  }

  /**
   * Image Banner Media Size for a D7 banner image.
   *
   * The shortest size at least as tall as D7 showed the banner (a little
   * under is fine); Tall only for a banner D7 showed about 625px or more.
   * Unknown sizes stay Short.
   */
  public static function bannerSize(int $width, int $height): string {
    // Closest height (Michael, 2026-12-15, replaces "Always Short" from
    // 2026-12-02), narrowed by banner-never-shorter (loop 2026-12-21, Michael's
    // Post Lab note: the homepage banner looked squished). "Closest" picked
    // Mini for any banner D7 showed under 336px, so a typical 978x325 header
    // photo was cut to a thin strip. A banner is never set shorter than D7
    // showed it, with about 10% slack for thin strips. D7 drew header images
    // at most D7_PAGE_WIDTH wide, so a wider file is scaled down to that
    // first. YaleSites heights (component-library-twig yds-image-banner.scss):
    // Mini 14rem (224px), Short 28rem (448px), Tall 95vh minus the header
    // (about 800px on a laptop).
    if ($width <= 0 || $height <= 0) {
      return 'short';
    }
    $shown = $height * min(1, self::D7_PAGE_WIDTH / $width);
    if ($shown <= 224 * 1.1) {
      return 'mini';
    }
    // Tall stays where "closest" put it: nearer 800px than 448px.
    return $shown >= (448 + 800) / 2 ? 'tall' : 'short';
  }

  /**
   * The widest a D7 Yale theme drew a header image (yalenew page width).
   */
  private const D7_PAGE_WIDTH = 978;

  /**
   * The banner size for a migrated media entity; low-res images are reported.
   */
  private function bannerSizeFor(int $media_id): string {
    $media = $media_id ? $this->entityTypeManager->getStorage('media')->load($media_id) : NULL;
    $file = $media ? $this->entityTypeManager->getStorage('file')->load((int) $media->getSource()->getSourceFieldValue($media)) : NULL;
    [$w, $h] = ($file ? self::imageSize($file->getFileUri()) : NULL) ?? [0, 0];
    if ($w > 0 && $w < 1600) {
      $this->report('Banner image is low-res for a banner (under 1600px wide): owner to swap in a larger image');
    }
    return self::bannerSize($w, $h);
  }

  /**
   * Creates a text block.
   */
  private function textBlock(string $html): BlockContentInterface {
    // Rule gaps (Michael, 2026-12-03, heading-order and table-headers).
    // Ruling 2 (Dec 6): a sidebar box's headings sit under the page's H2s,
    // so they keep their own small levels (h3 and below).
    $sidebar_stack = [[2, 2]];
    [$html, $fixed] = $this->inSidebarBox ? self::fixHeadings($html, $sidebar_stack) : self::fixHeadings($html, $this->headingStack);
    $this->headingFixes += $fixed;
    [$html, $headed] = self::tableHeaders($html);
    $this->tableFixes += $headed;
    // Rule gaps (Michael, 2026-12-03, vague-links): counted, never reworded.
    $this->vagueLinks += self::vagueLinkCount($html);
    $this->noteContextPatterns($html);
    return $this->block('text', 'Text', ['field_text' => ['value' => $html, 'format' => 'basic_html']]);
  }

  /**
   * The mailing tool a pasted signup form posts to, or NULL for other forms.
   *
   * Gap board (Michael, 2026-10-30, newsletter-embedded-forms): Mailchimp
   * (fore, iedl), Constant Contact (ypps), Mailman (archaeology) and Yale's
   * own subscribe forms (frankeprogram). Search forms and D7 webforms are
   * not signup forms.
   */
  public static function newsletterService(\DOMElement $form): ?string {
    $action = (string) $form->getAttribute('action');
    $id = $form->getAttribute('id') . ' ' . $form->getAttribute('class') . ' ' . $form->getAttribute('name');
    if (preg_match('/search|webform/i', $id)) {
      return NULL;
    }
    $all = $action . ' ' . $id;
    return match (TRUE) {
      (bool) preg_match('/list-manage\.com|mailchimp|mc-embedded|mc_embed/i', $all) => 'Mailchimp',
      (bool) preg_match('/constantcontact|constant-contact|ctctcdn|\bctct/i', $all) => 'Constant Contact',
      (bool) preg_match('#/mailman/#i', $action) => 'Mailman',
      (bool) preg_match('/subscribe|sign-?up|newsletter|mailing-?list|listserv/i', $all) => 'signup',
      default => NULL,
    };
  }

  /**
   * The report line for a pasted signup form (handoff: "Newsletter signup form").
   */
  public static function newsletterReport(string $service, string $action = ''): string {
    $host = (string) (parse_url(str_starts_with($action, '//') ? 'https:' . $action : $action, PHP_URL_HOST) ?: '');
    return 'Newsletter signup form (' . ($service === 'signup' ? 'signup form' : $service) . ($host !== '' ? ", posts to $host" : '')
      . ") pasted into the page couldn't come over (newsletter-embedded-forms ruling): a placeholder marks the spot; rebuild it as a Microsoft Form and embed it there";
  }

  /**
   * A visible placeholder for an embed that can't come over yet.
   */
  private function placeholder(string $src): BlockContentInterface {
    return $this->textBlock('<p><a href="' . htmlspecialchars($src, ENT_QUOTES) . '">View this embedded content</a></p>');
  }

  /**
   * Link fields with their text cut to fit, each cut reported for the owner.
   */
  private function fitLinks(array $fields): array {
    $cut = [];
    $fields = self::fitLinkTitles($fields, $cut);
    foreach ($cut as $title) {
      $this->report('Link text was over ' . self::LINK_TITLE_MAX . ' characters and was shortened, owner to check it: ' . mb_substr($title, 0, 120) . '…');
    }
    return $fields;
  }

  /**
   * Shortens link titles longer than the link field's title column.
   *
   * Scale run (2026-10-30, yalesite378): a D7 page listed whole citations as
   * link text, and one over 255 characters ("Data too long for column
   * 'field_links_title'") stopped the pages migration for the whole site.
   * Titles are cut at a word boundary with an ellipsis.
   *
   * @param array $fields
   *   Entity field values; link items are arrays with 'uri' and 'title'.
   * @param string[] $cut
   *   Collects the original text of every title that was shortened.
   */
  public static function fitLinkTitles(array $fields, array &$cut = []): array {
    foreach ($fields as $name => $value) {
      if (!is_array($value)) {
        continue;
      }
      if (array_key_exists('uri', $value) && is_string($value['title'] ?? NULL)) {
        if (mb_strlen($value['title']) > self::LINK_TITLE_MAX) {
          $cut[] = $value['title'];
          $short = mb_substr($value['title'], 0, self::LINK_TITLE_MAX - 1);
          $space = mb_strrpos($short, ' ');
          if ($space !== FALSE && $space > self::LINK_TITLE_MAX / 2) {
            $short = mb_substr($short, 0, $space);
          }
          $fields[$name]['title'] = rtrim($short, ' ,;:-') . '…';
        }
      }
      elseif (array_is_list($value)) {
        $fields[$name] = self::fitLinkTitles($value, $cut);
      }
    }
    return $fields;
  }

  /**
   * Creates and saves a paragraph, returning a reference value for a field.
   */
  private function paragraph(string $type, array $fields): array {
    $paragraph = $this->entityTypeManager->getStorage('paragraph')->create(['type' => $type] + $this->fitLinks($fields));
    $paragraph->save();
    return ['target_id' => $paragraph->id(), 'target_revision_id' => $paragraph->getRevisionId()];
  }

  /**
   * Whether an oEmbed video still exists (YouTube or Vimeo answer 200).
   */
  public static function videoExists(string $url): bool {
    $endpoint = str_contains($url, 'vimeo.com')
      ? 'https://vimeo.com/api/oembed.json?url=' . rawurlencode($url)
      : 'https://www.youtube.com/oembed?format=json&url=' . rawurlencode($url);
    try {
      return \Drupal::httpClient()->get($endpoint, ['timeout' => 10, 'http_errors' => FALSE])->getStatusCode() === 200;
    }
    catch (\Throwable) {
      return FALSE;
    }
  }

  /**
   * The parts for a media item's audio (media ruling, 2026-12-18).
   *
   * @param array $files
   *   D7Context::mediaFiles(): audio file URIs and SoundCloud links.
   * @param string $title
   *   The item's title, for the player's title.
   * @param string $in_body
   *   What the body already shows (a player there isn't added twice).
   */
  private function mediaAudioParts(array $files, string $title, string $in_body): array {
    $parts = [];
    foreach ((array) ($files['audio'] ?? []) as $uri) {
      if (str_starts_with((string) $uri, 'public://')) {
        $parts[] = ['type' => 'audio', 'src' => '/sites/default/files/' . substr((string) $uri, strlen('public://'))];
      }
    }
    foreach ((array) ($files['soundcloud'] ?? []) as $url) {
      $track = self::soundcloudLookup((string) $url);
      if ($track && str_contains($in_body, $track[1])) {
        continue;
      }
      if ($track) {
        $code = D7Context::soundcloudEmbedCode($track[0], $track[1], trim(strip_tags(html_entity_decode($title))));
        $parts[] = ['type' => 'embed', 'code' => $code, 'src' => (string) $url];
        $this->report('SoundCloud audio became a SoundCloud Embed (media ruling): ' . $url);
        continue;
      }
      $this->report('SoundCloud audio could not be looked up, kept as a link (media ruling): ' . $url);
      $parts[] = ['type' => 'text', 'html' => '<p><a href="' . htmlspecialchars((string) $url, ENT_QUOTES) . '">' . htmlspecialchars((string) $url, ENT_NOQUOTES) . '</a></p>'];
    }
    return $parts;
  }

  /**
   * The SoundCloud track behind a soundcloud.com page link, from its oEmbed.
   *
   * @return array|null
   *   ['tracks' or 'playlists', id], or NULL when SoundCloud doesn't answer.
   */
  public static function soundcloudLookup(string $url): ?array {
    $url = preg_replace('#^http://#i', 'https://', trim($url));
    try {
      $response = \Drupal::httpClient()->get('https://soundcloud.com/oembed?format=json&url=' . rawurlencode($url), ['timeout' => 10, 'http_errors' => FALSE]);
      if ($response->getStatusCode() !== 200) {
        return NULL;
      }
      $data = json_decode((string) $response->getBody(), TRUE);
      return D7Context::soundcloudTrack((string) ($data['html'] ?? ''));
    }
    catch (\Throwable) {
      return NULL;
    }
  }

  /**
   * Creates a video block on a (reused) oEmbed video media item.
   */
  private function videoBlock(string $url, array $fields = []): BlockContentInterface {
    $url = self::videoUrl($url) ?? $url;
    $storage = $this->entityTypeManager->getStorage('media');
    $existing = $storage->loadByProperties(['bundle' => 'video', 'field_media_oembed_video' => $url]);
    $media = reset($existing) ?: $storage->create([
      'bundle' => 'video',
      'name' => $url,
      'field_media_oembed_video' => $url,
      'status' => 1,
    ]);
    if ($media->isNew()) {
      $media->save();
    }
    return $this->block('video', 'Video', ['field_media' => ['target_id' => $media->id()]] + $fields);
  }

  /**
   * An old-style Google Maps iframe (maps.google.com/maps?q=...&output=embed)
   * as the google.com/maps/embed?pb= form the Embed block accepts.
   *
   * Hub feedback (2026-10-27, music /contact): the D7 map came over as a
   * placeholder link. Google itself redirects the old form to this one.
   */
  public static function modernMapEmbed(string $code): string {
    return preg_replace_callback('#src=(["\'])(https?:)?//(maps|www)\.google\.com/maps\?([^"\']*)\1#i', static function (array $m): string {
      parse_str(html_entity_decode($m[4]), $q);
      $place = trim((string) ($q['q'] ?? $q['hnear'] ?? ''));
      if ($place === '' || ($q['output'] ?? '') !== 'embed') {
        return $m[0];
      }
      return 'src=' . $m[1] . 'https://www.google.com/maps/embed?pb=!1m2!2m1!1s' . rawurlencode($place) . $m[1];
    }, $code) ?? $code;
  }

  /**
   * The D7 header's color: its own background, or a dark band covering at
   * least 40% of it when the header itself is light.
   *
   * @return array{0: ?string, 1: string}
   *   The rgb() color and why.
   */
  public static function headerColor(?string $header_bg, $fill): array {
    $luma = static function (?string $rgb): ?float {
      if (!$rgb || !preg_match('/(\d+),\s*(\d+),\s*(\d+)/', $rgb, $m)) {
        return NULL;
      }
      return (0.2126 * (int) $m[1] + 0.7152 * (int) $m[2] + 0.0722 * (int) $m[3]) / 255;
    };
    $own = $luma($header_bg);
    $color = is_array($fill) ? (string) ($fill['color'] ?? '') : '';
    $share = is_array($fill) ? (float) ($fill['share'] ?? 0) : 0.0;
    if (($own === NULL || $own > 0.6) && $color !== '' && $share >= 0.4 && ($l = $luma($color)) !== NULL && $l <= 0.6) {
      return [$color, sprintf('D7 header band %s covers %d%% of the header (header background %s)', $color, round($share * 100), $header_bg ?? 'none')];
    }
    return [$header_bg, "D7 header background $header_bg"];
  }

  /**
   * Absolute links to the site's own domain as site-relative links.
   *
   * The link and its text stay; only the old domain goes (http or https,
   * with or without www.), path, query and fragment kept.
   */
  public static function ownDomainLinksRelative(string $html, string $host, ?int &$count = 0, array $skip = []): string {
    $count = 0;
    $skip = array_flip(array_map(static fn($p) => mb_strtolower(trim(rawurldecode((string) $p), '/')), $skip));
    $bare = preg_quote(preg_replace('/^www\./', '', strtolower($host)), '#');
    if ($bare === '') {
      return $html;
    }
    return preg_replace_callback('#(<a\b[^>]*\bhref=)(["\'])https?://(?:www\.)?' . $bare . '((?:[/?\#][^"\']*)?)\2#i', static function ($m) use (&$count, $skip) {
      // Webforms point at the live D7 form on purpose (Michael, Dec 8).
      if ($skip && isset($skip[mb_strtolower(trim(rawurldecode((string) parse_url('https://x' . $m[3], PHP_URL_PATH)), '/'))])) {
        return $m[0];
      }
      $count++;
      $rest = $m[3] === '' ? '/' : (str_starts_with($m[3], '/') ? $m[3] : '/' . $m[3]);
      return $m[1] . $m[2] . $rest . $m[2];
    }, $html) ?? $html;
  }

  /**
   * A regex for absolute links to the site's own domain (http or https, with
   * or without www.): group 1 the path, group 2 the query and fragment.
   */
  public static function ownSitePattern(string $host): string {
    $bare = preg_quote(preg_replace('/^www\./', '', strtolower($host)), '#');
    return '#https?://(?:www\.)?' . $bare . '(/[^"\'\s<>?\#]*)?([?\#][^"\'\s<>]*)?#i';
  }

  /**
   * What to try against the ys_embed sources for a pasted embed, in order.
   *
   * The code as pasted (old Google Maps and Calendar addresses moved to their
   * current embed addresses), then its iframe's src URL.
   *
   * @return string[]
   */
  public static function embedCandidates(string $code): array {
    $code = self::modernCalendarEmbed(self::modernMapEmbed($code));
    // Loop round 6 (psychology /events): the iframe comes back from the DOM
    // with "&amp;" between its address parameters, and the embed source kept
    // them, so Google Calendar got broken parameters and asked visitors to
    // sign in. The address keeps plain "&", as Google's own embed code has.
    $code = (string) preg_replace_callback('/(<iframe\b[^>]*\bsrc\s*=\s*")(https:\/\/calendar\.google\.com\/[^"]*)(")/i', static fn($m) => $m[1] . str_replace('&amp;', '&', $m[2]) . $m[3], $code);
    $out = [$code];
    if (preg_match('/<iframe\b[^>]*\bsrc\s*=\s*(["\'])(.*?)\1/is', $code, $m) || preg_match('/<iframe\b[^>]*\bsrc\s*=\s*([^\s>]+)/is', $code, $m)) {
      $src = html_entity_decode(trim(end($m)), ENT_QUOTES | ENT_HTML5);
      if (str_starts_with($src, '//')) {
        $src = 'https:' . $src;
      }
      $src = preg_replace('#^http://#i', 'https://', $src);
      if ($src !== '' && $src !== $code) {
        $out[] = $src;
      }
    }
    elseif (preg_match('#^(https?:)?//#i', trim($code))) {
      $out[] = preg_replace('#^(https?:)?//#i', 'https://', trim($code));
    }
    return array_values(array_unique($out));
  }

  /**
   * An old www.google.com/calendar/embed address as calendar.google.com's.
   *
   * Demo board (Dec 8): the GoogleCalendar source matches only the current
   * address; Google serves the old one from the new.
   */
  public static function modernCalendarEmbed(string $code): string {
    return preg_replace('#(https?:)?//www\.google\.com/calendar/embed#i', 'https://calendar.google.com/calendar/embed', $code) ?? $code;
  }

  /**
   * Creates an Embed block, or NULL when no ys_embed source matches the code.
   */
  /**
   * The accessible title for an Embed: the D7 iframe title, else a label.
   */
  public static function embedTitle(string $code, string $label): string {
    if (preg_match('/<iframe\b[^>]*\btitle\s*=\s*("([^"]*)"|\'([^\']*)\')/i', $code, $m)) {
      $title = trim(html_entity_decode(($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? ''), ENT_QUOTES | ENT_HTML5));
      if ($title !== '') {
        return mb_substr(preg_replace('/\s+/u', ' ', $title), 0, 120);
      }
    }
    return $label !== '' ? $label : 'Embedded content';
  }

  private function embedBlock(string $code): ?BlockContentInterface {
    $manager = \Drupal::service('plugin.manager.embed_source');
    $source = NULL;
    // Demo board (Michael, Dec 8, faculty /faculty-demographics): some
    // ys_embed sources (Power BI, Qualtrics, 25Live) match only the bare
    // URL, so a pasted <iframe> missed them. The code first, then its src.
    foreach (self::embedCandidates($code) as $candidate) {
      $found = $manager->loadPluginByCode($candidate);
      if ($found && $found->getPluginId() !== 'broken') {
        $source = $found;
        $code = $candidate;
        break;
      }
    }
    if (!$source) {
      return NULL;
    }
    $media = $this->entityTypeManager->getStorage('media')->create([
      'bundle' => 'embed',
      'name' => 'Embed: ' . $source->getPluginId(),
      'status' => 1,
      'field_media_embed' => [
        'input' => $code,
        'embed_source' => $source->getPluginId(),
        'params' => $source->getParams($code),
        // Loop cycle 2 (getc map): the platform prints this as the iframe
        // title, which screen readers need. D7's own title, else the
        // source's name ("Google Maps").
        'title' => self::embedTitle($code, (string) $source->getPluginDefinition()['label']),
      ],
    ]);
    $media->save();
    return $this->block('embed', 'Embed', ['field_media' => ['target_id' => $media->id()]]);
  }

  /**
   * The image media for an <img src>, migrated or made from an upload.
   */

  /**
   * The D7 site-relative src of a public:// file (D7 staged files).
   *
   * Loop cycle 3 (EPE): video_embed_field stores each video's thumbnail as
   * public://video_embed_field_thumbnails/<provider>/<id>.jpg. NULL for
   * anything that isn't a public file.
   */
  public static function publicUriSrc(string $uri): ?string {
    if (!preg_match('#^public://(.+)$#', $uri, $m) || str_contains($m[1], '..')) {
      return NULL;
    }
    return '/sites/default/files/' . implode('/', array_map('rawurlencode', explode('/', $m[1])));
  }

  /**
   * A Media image for a D7 image src, made the way body images are.
   */
  public function imageMediaFor(string $src, string $alt = ''): ?object {
    return $this->mediaForSrc($src, $alt);
  }

  private function mediaForSrc(string $src, string $alt): ?object {
    // POC round 2 (saga): editors pasted images inline as data: URIs. Save
    // each one as a file so it comes over like any other image. When D7's
    // filter stripped the "data:", the image never showed on D7 (board: saga's
    // sidebar poster came over twice), so those are dropped, not revived.
    if (preg_match('#^image/(png|jpe?g|gif|webp);base64,#i', trim($src))) {
      return NULL;
    }
    if (preg_match('#^data:image/(png|jpe?g|gif|webp);base64,(.+)$#is', trim($src), $m)) {
      $bytes = base64_decode(preg_replace('/\s+/', '', $m[2]), TRUE);
      if ($bytes === FALSE) {
        return NULL;
      }
      $ext = $m[1] === 'jpeg' ? 'jpg' : strtolower($m[1]);
      $staged = 'public://d7_source/inline/' . md5($bytes) . ".$ext";
      $dir = dirname($staged);
      \Drupal::service('file_system')->prepareDirectory($dir, FileSystemInterface::CREATE_DIRECTORY);
      file_put_contents($staged, $bytes);
      $src = '/sites/default/files/inline/' . basename($staged);
    }
    // Queue ruling (POC round 2): images hosted on other sites are copied in.
    $host = (string) \Drupal::state()->get('ys_migrate_spike.host', '');
    $src_host = strtolower((string) parse_url($src, PHP_URL_HOST));
    if ($src_host !== '' && $host !== '' && preg_replace('/^www\./', '', $src_host) !== preg_replace('/^www\./', '', strtolower($host))) {
      return $this->externalImage($src, $alt);
    }
    $uri = self::srcToUri($src, $this->destDir());
    if (!$uri) {
      return NULL;
    }
    $files = $this->entityTypeManager->getStorage('file')->loadByProperties(['uri' => self::fitFileUri($uri)]);
    $file = reset($files);
    $media = NULL;
    if ($file) {
      $found = $this->entityTypeManager->getStorage('media')->loadByProperties(['field_media_image.target_id' => $file->id()]);
      $media = reset($found) ?: NULL;
    }
    // Rule gaps (Michael, 2026-12-03, gif-still): spike_media made the GIF's
    // media from a PNG beside it.
    if (!$media && preg_match('/\.gif$/i', $uri)) {
      $pngs = $this->entityTypeManager->getStorage('file')->loadByProperties(['uri' => preg_replace('/\.gif$/i', '', self::fitFileUri($uri)) . '.png']);
      if ($png = reset($pngs)) {
        $found = $this->entityTypeManager->getStorage('media')->loadByProperties(['field_media_image.target_id' => $png->id()]);
        $media = reset($found) ?: NULL;
      }
    }
    $media = $media ?? $this->mediaFromStaged($uri, 'image', 'field_media_image', $alt);
    // Calls board (alt-filename): an inline alt that's only a file name isn't one.
    $alt = ImageAlt::clean($alt, basename($uri));
    if ($media && $alt !== '' && !$media->get('field_media_image')->alt) {
      $media->get('field_media_image')->alt = $alt;
      $media->save();
    }
    return $media;
  }

  /**
   * The media a D7 file id became, via the media migration's map.
   */
  private function migratedMediaId(string $fid): ?string {
    $map = 'migrate_map_spike_media';
    if (!\Drupal::database()->schema()->tableExists($map)) {
      return NULL;
    }
    return \Drupal::database()->query("SELECT destid1 FROM {{$map}} WHERE sourceid1 = :f", [':f' => $fid])->fetchField() ?: NULL;
  }

  /**
   * Two migrated images joined side by side (same height) as one new image.
   */
  private function mergedImage(array $images): ?object {
    $fs = \Drupal::service('file_system');
    $gd = [];
    $alts = [];
    foreach ($images as $img) {
      $media = $this->mediaForSrc($img['src'], $img['alt']);
      $file = $media && !$media->get('field_media_image')->isEmpty() ? $media->get('field_media_image')->entity : NULL;
      $data = $file ? @file_get_contents($fs->realpath($file->getFileUri())) : FALSE;
      $im = $data !== FALSE && $data !== NULL ? @imagecreatefromstring($data) : FALSE;
      if (!$im) {
        return NULL;
      }
      $gd[] = $im;
      $alts[] = $img['alt'];
    }
    $h = min(array_map('imagesy', $gd));
    $parts = array_map(static fn($im) => imagescale($im, (int) round(imagesx($im) * $h / imagesy($im)), $h), $gd);
    $out = imagecreatetruecolor(array_sum(array_map('imagesx', $parts)), $h);
    $x = 0;
    foreach ($parts as $im) {
      imagecopy($out, $im, $x, 0, 0, 0, imagesx($im), $h);
      $x += imagesx($im);
    }
    $key = md5(implode('|', array_column($images, 'src')));
    $dir = 'public://d7_source/merged';
    $fs->prepareDirectory($dir, FileSystemInterface::CREATE_DIRECTORY);
    imagejpeg($out, $fs->realpath($dir) . "/$key.jpg", 88);
    $alt = trim(implode(' and ', array_filter($alts)));
    $this->report('Two side-by-side images merged into one: ' . implode(' + ', array_map('basename', array_column($images, 'src'))));
    return $this->mediaFromStaged('public://' . $this->destDir() . "/merged/$key.jpg", 'image', 'field_media_image', $alt ?: 'Combined image');
  }

  /**
   * Copies an image from another site into media (GET only), once per URL.
   */
  private function externalImage(string $src, string $alt): ?object {
    $staged_dir = 'public://d7_source/external';
    $key = md5($src);
    $existing = glob(\Drupal::service('file_system')->realpath('public://d7/external') . "/$key.*") ?: [];
    if ($existing) {
      $files = $this->entityTypeManager->getStorage('file')->loadByProperties(['uri' => 'public://d7/external/' . basename($existing[0])]);
      if ($file = reset($files)) {
        $found = $this->entityTypeManager->getStorage('media')->loadByProperties(['field_media_image.target_id' => $file->id()]);
        return reset($found) ?: NULL;
      }
    }
    try {
      $res = \Drupal::httpClient()->get(html_entity_decode($src), ['timeout' => 30, 'headers' => ['User-Agent' => 'YaleSites D7 migration POC (read-only)']]);
    }
    catch (\Exception $e) {
      $this->report("Image hosted elsewhere could not be copied: $src");
      return NULL;
    }
    $type = strtolower($res->getHeaderLine('Content-Type'));
    $ext = match (TRUE) {
      str_contains($type, 'png') => 'png',
      str_contains($type, 'gif') => 'gif',
      str_contains($type, 'webp') => 'webp',
      str_contains($type, 'jpeg'), str_contains($type, 'jpg') => 'jpg',
      default => NULL,
    };
    if (!$ext) {
      $this->report("Image hosted elsewhere is not an image ($type): $src");
      return NULL;
    }
    \Drupal::service('file_system')->prepareDirectory($staged_dir, FileSystemInterface::CREATE_DIRECTORY);
    file_put_contents("$staged_dir/$key.$ext", (string) $res->getBody());
    return $this->mediaFromStaged($this->destDir() === 'd7' ? "public://d7/external/$key.$ext" : 'public://' . $this->destDir() . "/external/$key.$ext", 'image', 'field_media_image', $alt);
  }

  /**
   * Makes sure every migrated document a text block links to exists.
   *
   * Pattern ruling: documents migrate as Document media, and the link points
   * at the file URL (that's what shows the download icon).
   */
  private function ensureDocuments(string $html): string {
    $dest = preg_quote($this->destDir(), '#');
    if (!preg_match_all('#href="/sites/default/files/' . $dest . '/([^"]+\.(?:' . self::DOC_EXT . '))"#i', $html, $m)) {
      return $html;
    }
    foreach (array_unique($m[1]) as $rel) {
      $uri = 'public://' . $this->destDir() . '/' . rawurldecode(html_entity_decode($rel));
      if (($fitted = self::fitFileUri($uri)) !== $uri && $this->documentMedia($rel)) {
        // The file name was too long and the file was saved shorter: follow it.
        $html = str_replace('href="/sites/default/files/' . $this->destDir() . '/' . $rel . '"', 'href="' . self::fileUrlPath($fitted) . '"', $html);
        continue;
      }
      if (!$this->documentMedia($rel)) {
        // Queue ruling (POC round 2): keep the text, remove the dead link.
        $this->report("Linked document not found in the D7 files: $rel");
        $html = preg_replace('#<a [^>]*href="/sites/default/files/' . $dest . '/' . preg_quote($rel, '#') . '"[^>]*>(.*?)</a>#is', '$1', $html);
      }
    }
    return $html;
  }

  /**
   * The Document media of a migrated file (path under the dest dir), or NULL.
   */
  private function documentMedia(string $rel): ?object {
    // POC round 2 (hebrew): hrefs keep their %20s; staged files don't.
    $uri = 'public://' . $this->destDir() . '/' . rawurldecode(html_entity_decode($rel));
    $files = $this->entityTypeManager->getStorage('file')->loadByProperties(['uri' => self::fitFileUri($uri)]);
    $file = reset($files);
    if ($file) {
      $has = $this->entityTypeManager->getStorage('media')->loadByProperties(['field_media_file.target_id' => $file->id()]);
      if ($has) {
        return reset($has);
      }
      $media = $this->entityTypeManager->getStorage('media')->create([
        'bundle' => 'document',
        'name' => basename($uri),
        'status' => 1,
        'field_media_file' => ['target_id' => $file->id()],
      ]);
      $media->save();
      return $media;
    }
    return $this->mediaFromStaged($uri, 'document', 'field_media_file', '');
  }

  /**
   * Whether a file can be YaleSites image media (raster types image styles take).
   *
   * The file's own type decides when known (an upload named "Unknown" is a
   * JPEG); else the extension.
   */
  public static function imageMediaType(string $uri, string $mime = ''): bool {
    // Only SVG (and non-images) are kept out: SVG broke the render, while
    // BMP and GIF came over and showed before (dimitrovalab's Rot2.BMP).
    if ($mime !== '' && $mime !== 'application/octet-stream') {
      return str_starts_with($mime, 'image/') && !str_contains($mime, 'svg');
    }
    return (bool) preg_match('#\.(png|jpe?g|gif|webp|bmp)$#i', parse_url($uri, PHP_URL_PATH) ?: $uri);
  }

  /**
   * A public:// file URI that fits file_managed.uri, shortened if needed.
   *
   * Scale run (2026-10-30, yalesite833): a linked PDF named after a whole
   * book citation made a URI over 255 characters, and saving its file entity
   * stopped the posts migration. The file name is cut (extension kept) and
   * a short hash of the full name keeps it unique.
   *
   * Loop round 7 (wggc): a PDF's preview image is saved next to it as
   * "<name>.pdf.jpg", so a PDF fitted to exactly 255 still overflowed when
   * its preview was saved, and the posts migration stopped again. A PDF
   * leaves room for that suffix.
   */
  public static function fitFileUri(string $uri): string {
    $max = preg_match('/\.pdf$/i', $uri) ? self::FILE_URI_MAX - 4 : self::FILE_URI_MAX;
    if (mb_strlen($uri) <= $max) {
      return $uri;
    }
    $dir = dirname($uri);
    $base = basename($uri);
    $dot = strrpos($base, '.');
    $ext = $dot !== FALSE && strlen($base) - $dot <= 6 ? substr($base, $dot) : '';
    $name = $ext !== '' ? substr($base, 0, $dot) : $base;
    $hash = '-' . substr(md5($base), 0, 8);
    $room = $max - mb_strlen($dir . '/') - mb_strlen($hash . $ext);
    return $dir . '/' . rtrim(mb_substr($name, 0, max(1, $room)), ' ._-') . $hash . $ext;
  }

  /**
   * The site-relative URL path of a public:// file URI.
   */
  public static function fileUrlPath(string $uri): string {
    return '/sites/default/files/' . implode('/', array_map('rawurlencode', explode('/', substr($uri, strlen('public://')))));
  }

  /**
   * Creates file + media from the staged D7 files.
   *
   * Covers editor uploads D7 never tracked in file_managed, and documents
   * linked from text.
   */
  private function mediaFromStaged(string $uri, string $bundle, string $field, string $alt): ?object {
    $staged = str_replace('public://' . $this->destDir() . '/', 'public://d7_source/', $uri);
    $file_system = \Drupal::service('file_system');
    if (!file_exists($file_system->realpath($staged) ?: $staged)) {
      return NULL;
    }
    // Round 10 (theopenlabs): an SVG logo made image media, and rendering it
    // through a responsive image style threw, so the whole About page failed.
    $real = $file_system->realpath($staged) ?: $staged;
    $mime = function_exists('mime_content_type') ? (string) @mime_content_type($real) : '';
    if ($bundle === 'image' && !self::imageMediaType($uri, $mime)) {
      $this->report('Image type YaleSites image media cannot show, kept as a link: ' . basename($uri));
      return NULL;
    }
    if (($fitted = self::fitFileUri($uri)) !== $uri) {
      $this->report('File name too long for YaleSites (' . self::FILE_URI_MAX . ' characters with its folder), saved as ' . basename($fitted) . ', owner to check it: ' . basename($uri));
      $uri = $fitted;
    }
    $dir = dirname($uri);
    $file_system->prepareDirectory($dir, FileSystemInterface::CREATE_DIRECTORY);
    // Day round 18 (yalemusic): browsers show a BMP, but YaleSites image
    // styles can't resize one, so it showed broken. The same picture as PNG.
    if ($bundle === 'image' && (str_contains($mime, 'bmp') || preg_match('/\.bmp$/i', $uri)) && function_exists('imagecreatefrombmp')
      && ($gd = @imagecreatefrombmp($real))) {
      $uri = preg_replace('/\.bmp$/i', '', $uri) . '.png';
      imagepng($gd, $file_system->realpath($uri) ?: $uri);
      unset($gd);
    }
    // Rule gaps (Michael, 2026-12-03, gif-still): YaleSites image media
    // takes png, jpg and webp; a GIF comes over as a still PNG of its first
    // frame (GD reads the first frame).
    elseif ($bundle === 'image' && (str_contains($mime, 'gif') || preg_match('/\.gif$/i', $uri)) && GifStill::toPng($real, $file_system->realpath(dirname($uri)) . '/' . preg_replace('/\.gif$/i', '', basename($uri)) . '.png')) {
      $uri = preg_replace('/\.gif$/i', '', $uri) . '.png';
      $this->report('Animated image (GIF) came over as a still image (gif-still): ' . basename($uri));
    }
    else {
      $file_system->copy($staged, $uri, FileExists::Replace);
    }
    $file = $this->entityTypeManager->getStorage('file')->create(['uri' => $uri, 'status' => 1, 'uid' => 1]);
    $file->save();
    // Round 7 (egyptology): an alt text over the field's 512 characters was a
    // fatal error that stopped the site's page migration at 20 of 125.
    // Calls board (alt-filename): never the file name; empty is logged.
    $alt = ImageAlt::clean((string) $alt, basename($uri));
    if ($bundle === 'image' && $alt === '') {
      // Issue 11 (Michael, 2026-12-18): alt Claude wrote in the runner's prep
      // step, used only when D7 had none.
      $alt = ImageAlt::missingAlt(ImageAlt::stagedRel($staged), basename($uri), fn(string $m) => $this->report($m));
    }
    $value = ['target_id' => $file->id()] + ($bundle === 'image' ? ['alt' => $alt] : []);
    $media = $this->entityTypeManager->getStorage('media')->create([
      'bundle' => $bundle,
      'name' => basename($uri),
      'status' => 1,
      $field => $value,
    ]);
    $media->save();
    return $media;
  }

  /**
   * The node.page default sections, then the content sections.
   *
   * @param array $content_sections
   *   Each ['layout' => id, 'regions' => [region => blocks]].
   * @param bool $is_front
   *   Whether this was the D7 front page.
   *
   * @return \Drupal\layout_builder\Section[]
   *   Banner, Title and Metadata, then the content sections.
   */
  private function pageSections(array $content_sections, bool $is_front = FALSE, ?BlockContentInterface $banner = NULL): array {
    $banner_components = [
      new SectionComponent($this->uuid->generate(), 'content', [
        'id' => 'extra_field_block:node:page:content_moderation_control',
        'label_display' => '0',
        'context_mapping' => ['entity' => 'layout_builder.entity'],
      ]),
    ];
    if ($banner) {
      $banner_components[] = $this->inlineComponent('content', $banner);
    }
    $sections = [
      new Section('ys_layout_banner', ['label' => 'Banner Section'], $banner_components,
        ['layout_builder_lock' => ['lock' => [2 => 2, 5 => 5, 6 => 6, 7 => 7, 8 => 8]]]),
      new Section('ys_layout_page_meta', ['label' => 'Title and Metadata'], [
        new SectionComponent($this->uuid->generate(), 'page_meta', [
          'id' => 'page_meta_block',
          'label' => 'Page Meta Block',
          'label_display' => '',
          'provider' => 'ys_layouts',
          'context_mapping' => [],
          // Spike ruling: the D7 front page didn't show its title; visually
          // hidden keeps the H1 for screen readers.
          'page_title_display' => $is_front ? 'visually-hidden' : 'visible',
          'breadcrumb_display' => 'visible',
        ]),
      ], ['layout_builder_lock' => ['lock' => [2 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 6, 8 => 8]]]),
    ];
    foreach ($content_sections as $i => $cs) {
      $label = in_array($cs['layout'], ['layout_onecol', 'ys_layout_two_column', 'ys_layout_two_column_30_70'], TRUE) ? ($i === 0 ? 'Content Section' : 'Content Section ' . ($i + 1)) : 'Columns';
      $components = [];
      foreach ($cs['regions'] as $region => $blocks) {
        foreach ($blocks as $block) {
          $components[] = $this->inlineComponent($region, $block);
        }
      }
      foreach (self::sizedChunks($components) as $n => $chunk) {
        $sections[] = new Section($cs['layout'], ['label' => $n ? "$label (continued)" : $label] + ($cs['settings'] ?? []), $chunk, ['layout_builder_lock' => ['lock' => []]]);
      }
    }
    return $sections;
  }

  /**
   * Components split so each section fits its database column.
   *
   * Round 10 (changlab, theopenlabs): news archive pages with 100+ blocks
   * overflowed the 64 KB layout section column and the page was lost. Later
   * chunks continue in a section with the same layout.
   *
   * @param array $components
   *   The section's components, in order.
   * @param int $max_bytes
   *   The serialized size to stay under.
   *
   * @return array[]
   *   One list of components per section.
   */
  public static function sizedChunks(array $components, int $max_bytes = 48000): array {
    $chunks = [[]];
    $size = 0;
    foreach ($components as $c) {
      $bytes = strlen(serialize($c));
      if ($size + $bytes > $max_bytes && end($chunks)) {
        $chunks[] = [];
        $size = 0;
      }
      $chunks[array_key_last($chunks)][] = $c;
      $size += $bytes;
    }
    return $chunks;
  }

  /**
   * A non-page bundle's default sections, with the content placed in them.
   *
   * POC round 2: posts, events, profiles and resources keep their default
   * Layout Builder sections (meta block, contact sidebar, related content).
   * The first one-column content section fills the region "content" of the
   * default section labeled "Content Section"; any further sections follow it.
   */
  private function bundleSections(string $bundle, array $content_sections, array $sidebar = []): array {
    $display = $this->entityTypeManager->getStorage('entity_view_display')->load("node.$bundle.default");
    $out = [];
    $placed = FALSE;
    foreach ($display ? $display->getThirdPartySetting('layout_builder', 'sections', []) : [] as $default) {
      $default = is_array($default) ? $default : $default->toArray();
      $components = [];
      foreach ($default['components'] as $c) {
        $components[] = new SectionComponent($this->uuid->generate(), $c['region'], $c['configuration'], $c['additional'] ?? []);
      }
      $label = (string) ($default['layout_settings']['label'] ?? '');
      if (!$placed && str_starts_with($label, 'Content Section')) {
        $placed = TRUE;
        $first = $content_sections && $content_sections[0]['layout'] === 'layout_onecol' ? array_shift($content_sections) : NULL;
        foreach ($first ? $first['regions']['content'] : [] as $block) {
          $components[] = $this->inlineComponent('content', $block);
        }
        // Board 2026-10-24: blocks under the default sidebar blocks (a
        // profile's contact info).
        foreach ($sidebar as $block) {
          $components[] = $this->inlineComponent('sidebar', $block);
        }
        $out[] = new Section($default['layout_id'], $default['layout_settings'], $components, $default['third_party_settings'] ?? []);
        foreach ($content_sections as $cs) {
          $out[] = $this->contentSection($cs, 'Content Section ' . (count($out) + 1));
        }
        continue;
      }
      $out[] = new Section($default['layout_id'], $default['layout_settings'], $components, $default['third_party_settings'] ?? []);
    }
    if (!$placed) {
      foreach ($content_sections as $cs) {
        $out[] = $this->contentSection($cs, 'Content Section');
      }
    }
    return $out;
  }

  /**
   * One content section of inline blocks.
   */
  private function contentSection(array $cs, string $label): Section {
    $components = [];
    foreach ($cs['regions'] as $region => $blocks) {
      foreach ($blocks as $block) {
        $components[] = $this->inlineComponent($region, $block);
      }
    }
    return new Section($cs['layout'], ['label' => $cs['layout'] === 'layout_onecol' ? $label : 'Columns'] + ($cs['settings'] ?? []), $components, ['layout_builder_lock' => ['lock' => []]]);
  }

  /**
   * A profile's D7 Website and CV links as a button block for its sidebar.
   *
   * Board 2026-10-24 (Michael): profile websites go behind a button under
   * the contact info in the right sidebar; the CV link the same way.
   */
  private function profileButtons(Row $row): array {
    $links = [];
    $web = trim((string) ($row->getSourceProperty('field_website')[0]['url'] ?? ''));
    if ($web !== '' && D7Context::userFieldShown('field_website')) {
      $links[] = ['uri' => self::linkUri(LinkUri::uri($web)), 'title' => 'Website'];
    }
    // Yalesites-org/d7-migration#56 (nelc): the CV may be hidden on the
    // user display and shown in the people card block instead.
    $cv_link = trim((string) ($row->getSourceProperty('field_cv')[0]['url'] ?? ''));
    $cv = (string) ($row->getSourceProperty('field_cv')[0]['fid'] ?? '');
    $cv_shown = ($cv_link !== '' || $cv !== '') && D7Context::userFieldOnProfile('field_cv');
    // Luogroup's CV is a link field (a Google Drive URL), not a file.
    if ($cv_link !== '' && $cv_shown) {
      $links[] = ['uri' => self::linkUri(LinkUri::uri($cv_link)), 'title' => 'CV'];
    }
    $uri = $cv !== '' && $cv_shown ? D7Context::fileUri((int) $cv) : '';
    if (str_starts_with($uri, 'public://')) {
      $rel = substr($uri, strlen('public://'));
      if ($this->mediaFromStaged('public://' . $this->destDir() . '/' . $rel, 'document', 'field_media_file', '')) {
        $links[] = ['uri' => 'internal:' . self::fileUrlPath(self::fitFileUri('public://' . $this->destDir() . '/' . $rel)), 'title' => 'CV'];
      }
    }
    return $links ? [$this->block('button_link', 'Button Link', ['field_button_link' => $links])] : [];
  }

  /**
   * An inline block component for a block made by the converter.
   */
  private function inlineComponent(string $region, BlockContentInterface $block): SectionComponent {
    if ($block->isReusable()) {
      return new SectionComponent($this->uuid->generate(), $region, [
        'id' => 'block_content:' . $block->uuid(),
        'label' => $block->label(),
        'provider' => 'block_content',
        'label_display' => FALSE,
        'status' => TRUE,
        'info' => '',
        'view_mode' => 'full',
        'context_mapping' => [],
      ]);
    }
    return new SectionComponent($this->uuid->generate(), $region, [
      'id' => 'inline_block:' . $block->bundle(),
      'label' => $block->label(),
      'provider' => 'layout_builder',
      'label_display' => FALSE,
      'view_mode' => 'full',
      'block_revision_id' => $block->getRevisionId(),
      'context_mapping' => [],
    ]);
  }

}
