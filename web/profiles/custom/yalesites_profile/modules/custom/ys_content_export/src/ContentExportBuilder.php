<?php

namespace Drupal\ys_content_export;

use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\node\NodeInterface;

/**
 * Builds the columns and rows for a content-list CSV export.
 *
 * Kept free of injected services so its column mapping and cell sanitisation
 * can be unit tested directly; row building reads only node methods.
 */
class ContentExportBuilder {

  /**
   * Taxonomy columns shared by every content type.
   *
   * Keyed by field machine name; the value is the column header.
   */
  const SHARED_TAXONOMY = [
    'field_tags' => 'Tags',
    'field_audience' => 'Audience',
    'field_custom_vocab' => 'Custom Vocab',
  ];

  /**
   * Taxonomy columns specific to each content type.
   *
   * `field_category` is one field whose label differs per bundle; profiles use
   * `field_affiliation` instead and have no category.
   */
  const BUNDLE_TAXONOMY = [
    'page' => ['field_category' => 'Category'],
    'post' => ['field_category' => 'Category'],
    'event' => ['field_category' => 'Event Category'],
    'resource' => ['field_category' => 'Resource Category'],
    'profile' => ['field_affiliation' => 'Affiliation'],
  ];

  /**
   * The date columns specific to each content type.
   *
   * Keyed by bundle, then by field machine name (or the event_start/event_end
   * pseudo keys), with the column header as the value. Headers match the
   * wording editors already see on the matching Manage screen, or for posts,
   * which have no date column there, the field's own label (also the header
   * the Post CSV importer reads). Events add Start and End, the headers the
   * Event CSV importer reads, since the readable Dates cell cannot be read
   * back in. Bundles absent from this map export no date column.
   */
  const BUNDLE_DATE = [
    'post' => ['field_publish_date' => 'Publish Date'],
    'event' => [
      'field_event_date' => 'Dates',
      'event_start' => 'Start',
      'event_end' => 'End',
    ],
    'resource' => ['field_publish_date' => 'Resource Publication Date'],
  ];

  /**
   * The node field each content type's Updated column reads.
   *
   * Matches the matching Manage view. Most render the current revision's
   * creation time; Manage Profiles renders the node's changed time instead.
   * The two differ when a node is saved without a new revision, so the export
   * reads whichever one the screen shows. Bundles absent from this map use
   * revision_timestamp.
   */
  const BUNDLE_UPDATED = [
    'profile' => 'changed',
  ];

  /**
   * The date pattern used by the Updated column.
   *
   * Sortable in a spreadsheet, unlike the screen's "short" and "medium"
   * formats, which lead with the month or weekday.
   */
  const UPDATED_FORMAT = 'Y-m-d H:i';

  /**
   * Further content columns specific to each content type.
   *
   * Keyed by bundle, then by field machine name (or the event_website_text and
   * display_name pseudo keys), with the column header as the value. Events and
   * profiles carry the fields their CSV importer reads, under its own headers,
   * so an export can be backed up, or edited and imported again.
   *
   * Profiles follow the Profile CSV importer's template, in its order. Display
   * Name repeats Title because the importer requires that header; Title stays
   * first so existing spreadsheets keep their column order. Affiliation,
   * Audience and Tags are already in the row under the importer's headers, and
   * the importer reads Custom Vocab as Custom Vocabulary, so none of them
   * repeat.
   */
  const BUNDLE_CONTENT = [
    'event' => [
      'field_event_description' => 'Description',
      'field_event_location_details' => 'Location Details',
      'field_localist_event_experience' => 'Event Experience',
      'field_event_cta' => 'Event Website',
      'event_website_text' => 'Event Website Text',
      'field_ticket_cost' => 'Ticket Cost',
      'field_ticket_registration_url' => 'Ticket Registration URL',
      'field_stream_url' => 'Stream URL',
    ],
    'profile' => [
      'display_name' => 'Display Name',
      'field_first_name' => 'First Name',
      'field_last_name' => 'Last Name',
      'field_honorific_prefix' => 'Honorific Prefix',
      'field_pronouns' => 'Pronouns',
      'field_position' => 'Position',
      'field_subtitle' => 'Subtitle',
      'field_department' => 'Department',
      'field_email' => 'Email',
      'field_telephone' => 'Telephone',
      'field_address' => 'Address',
      'field_teaser_title' => 'Teaser Title',
      'field_teaser_text' => 'Teaser Text',
    ],
  ];

  /**
   * Returns the ordered export columns for a content type.
   *
   * @param string $bundle
   *   The node bundle machine name.
   *
   * @return array
   *   Ordered map of column key (a node field name, or one of the pseudo keys
   *   title/url/published/cas_protected/event_start/event_end/
   *   event_website_text/display_name) to its header label.
   */
  public static function getColumns(string $bundle): array {
    // The date column sits immediately after Title so the file reads in roughly
    // the same order as the on-screen Manage table it was exported from.
    $columns = ['title' => 'Title'];
    $columns += self::BUNDLE_DATE[$bundle] ?? [];
    $columns += [
      'url' => 'URL',
      'published' => 'Published',
      'cas_protected' => 'CAS Protected',
    ];
    $columns += self::SHARED_TAXONOMY;
    $columns += self::BUNDLE_TAXONOMY[$bundle] ?? [];
    $columns += self::BUNDLE_CONTENT[$bundle] ?? [];
    // Updated and Last Updated By close every row, after the columns earlier
    // exports already had, so a spreadsheet built against those keeps working.
    $columns[self::BUNDLE_UPDATED[$bundle] ?? 'revision_timestamp'] = 'Updated';
    $columns['revision_uid'] = 'Last Updated By';
    return $columns;
  }

  /**
   * Builds one sanitised CSV row for a node.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node to export.
   * @param string $bundle
   *   The node bundle machine name.
   * @param \Drupal\Core\Datetime\DateFormatterInterface $date_formatter
   *   The date formatter, used for the event date column. Passed in rather than
   *   injected so this class stays service-free and directly unit testable.
   *
   * @return array
   *   The row values, in the same order as getColumns(), each passed through
   *   sanitizeCell().
   */
  public static function getRow(NodeInterface $node, string $bundle, DateFormatterInterface $date_formatter): array {
    $row = [];
    foreach (array_keys(self::getColumns($bundle)) as $key) {
      $row[] = self::sanitizeCell(self::cellValue($node, $key, $date_formatter));
    }
    return $row;
  }

  /**
   * Resolves the raw value for a single column of a node.
   */
  protected static function cellValue(NodeInterface $node, string $key, DateFormatterInterface $date_formatter): string {
    switch ($key) {
      case 'title':
      case 'display_name':
        return (string) $node->label();

      case 'url':
        return $node->toUrl()->toString();

      case 'published':
        return $node->isPublished() ? 'Yes' : 'No';

      case 'cas_protected':
        return $node->hasField('field_login_required') && $node->get('field_login_required')->value
          ? 'Yes' : 'No';

      case 'field_event_date':
        return self::eventDates($node, $date_formatter);

      case 'event_start':
      case 'event_end':
        return self::eventBoundary($node, $key, $date_formatter);

      case 'field_publish_date':
        return self::publishDate($node);

      case 'revision_timestamp':
        return self::updated((int) $node->getRevisionCreationTime(), $date_formatter);

      case 'changed':
        return self::updated((int) $node->getChangedTime(), $date_formatter);

      case 'revision_uid':
        // A deleted account leaves the revision pointing at a user that no
        // longer loads, so there is no user here; the Manage screen shows an
        // empty cell for it, and so does the export.
        $user = $node->getRevisionUser();
        return $user ? (string) $user->getDisplayName() : '';

      case 'field_event_description':
      case 'field_event_location_details':
      case 'field_ticket_cost':
      case 'field_first_name':
      case 'field_last_name':
      case 'field_honorific_prefix':
      case 'field_pronouns':
      case 'field_position':
      case 'field_department':
      case 'field_email':
      case 'field_telephone':
      case 'field_teaser_title':
        return $node->hasField($key) ? (string) $node->get($key)->value : '';

      case 'field_subtitle':
      case 'field_address':
      case 'field_teaser_text':
        if (!$node->hasField($key)) {
          return '';
        }
        $item = $node->get($key);
        return self::plainText((string) $item->value, $item->format);

      case 'field_event_cta':
      case 'field_ticket_registration_url':
      case 'field_stream_url':
        return $node->hasField($key) ? self::linkAddress((string) $node->get($key)->uri) : '';

      case 'event_website_text':
        return $node->hasField('field_event_cta') ? (string) $node->get('field_event_cta')->title : '';

      default:
        // Any remaining column is assumed to be an entity reference, so a new
        // non-reference field needs an explicit case above rather than relying
        // on this branch.
        if (!$node->hasField($key)) {
          return '';
        }
        $names = [];
        foreach ($node->get($key)->referencedEntities() as $term) {
          $names[] = $term->label();
        }
        return implode(', ', $names);
    }
  }

  /**
   * Lists every instance of an event's date field, oldest first.
   *
   * Smart Date stores each occurrence as its own field item, and stored delta
   * order is not chronological, so the instances are sorted before rendering.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The event node.
   * @param \Drupal\Core\Datetime\DateFormatterInterface $date_formatter
   *   The date formatter.
   *
   * @return string
   *   Every instance, comma separated, or an empty string when the event has
   *   no dates.
   */
  protected static function eventDates(NodeInterface $node, DateFormatterInterface $date_formatter): string {
    $rendered = [];
    foreach (self::eventInstances($node) as [$start, $end]) {
      $rendered[] = self::eventInstance($start, $end, $date_formatter);
    }
    return implode(', ', $rendered);
  }

  /**
   * Returns the start or end of an event's first occurrence.
   *
   * Written in the format the Event CSV importer reads: Y-m-d H:i, or the
   * date alone for an all-day occurrence, which the importer reads back as
   * all day. Only the first occurrence is written because the importer
   * creates one date per event; the Dates column still lists them all.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The event node.
   * @param string $key
   *   The pseudo column key, event_start or event_end.
   * @param \Drupal\Core\Datetime\DateFormatterInterface $date_formatter
   *   The date formatter.
   *
   * @return string
   *   The formatted start or end, or an empty string when the event has no
   *   dates.
   */
  protected static function eventBoundary(NodeInterface $node, string $key, DateFormatterInterface $date_formatter): string {
    $instances = self::eventInstances($node);
    if (!$instances) {
      return '';
    }

    [$start, $end] = $instances[0];
    $format = self::isAllDay($start, $end, $date_formatter) ? 'Y-m-d' : 'Y-m-d H:i';
    return $date_formatter->format($key === 'event_start' ? $start : $end, 'custom', $format);
  }

  /**
   * Lists an event's occurrences as [start, end] timestamps, oldest first.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The event node.
   *
   * @return array
   *   The occurrences, or an empty array when the event has no dates.
   */
  protected static function eventInstances(NodeInterface $node): array {
    if (!$node->hasField('field_event_date')) {
      return [];
    }

    $instances = [];
    foreach ($node->get('field_event_date') as $item) {
      $start = (int) $item->value;
      if (!$start) {
        continue;
      }
      // A Smart Date item always stores an end, but fall back to the start so a
      // partially written value still exports as a point in time.
      $instances[] = [$start, (int) $item->end_value ?: $start];
    }
    usort($instances, fn(array $a, array $b) => $a <=> $b);

    return $instances;
  }

  /**
   * Writes a link field's stored URI as the address an editor would type.
   *
   * Paths on this site are stored with an internal: or entity: scheme that
   * nobody types; they are written back as the path itself, which is also
   * what the Event CSV importer accepts.
   *
   * @param string $uri
   *   The stored URI, or an empty string.
   *
   * @return string
   *   The address.
   */
  protected static function linkAddress(string $uri): string {
    if (str_starts_with($uri, 'internal:')) {
      return substr($uri, strlen('internal:'));
    }
    if (str_starts_with($uri, 'entity:')) {
      return '/' . substr($uri, strlen('entity:'));
    }
    return $uri;
  }

  /**
   * Writes a formatted text field as the plain text the Profile importer reads.
   *
   * The Profile CSV importer saves these cells with no text format, so the
   * profile shows them as plain text and any markup in a cell would show as
   * literal tags. Markup is therefore turned into text: a line break and the
   * end of a paragraph become a newline and a blank line, so the cell keeps
   * the value's lines. The platform's plain text format does not show those
   * newlines as line breaks, so a profile the importer creates from the cell
   * shows it on one line. Emphasis is lost, since the importer could not store
   * it. A value saved with no format or as plain text, as the importer itself
   * saves one, is already plain text and is written as stored.
   *
   * @param string $value
   *   The stored value.
   * @param string|null $format
   *   The stored text format id, or NULL when none was saved.
   *
   * @return string
   *   The value as plain text.
   */
  protected static function plainText(string $value, ?string $format): string {
    if ($format === NULL || $format === '' || $format === 'plain_text') {
      return $value;
    }

    // Line breaks in the markup source carry no meaning; only tags do.
    $text = preg_replace('/[ \t\r\n]+/', ' ', $value);
    $text = preg_replace('/<br\s*\/?>/i', "\n", $text);
    $text = preg_replace('/<\/p\s*>/i', "\n\n", $text);
    // Tags come off before entities are decoded, so an escaped "&lt;b&gt;"
    // the editor typed is kept as text.
    $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = str_replace("\u{00A0}", ' ', $text);
    $text = preg_replace('/ *\n */', "\n", $text);
    $text = preg_replace('/\n{3,}/', "\n\n", $text);

    return trim($text);
  }

  /**
   * Renders one event occurrence in the site's configured timezone.
   *
   * Uses the platform's existing event_date_only and event_time_only date
   * formats rather than a new pattern. The end date is only repeated when the
   * occurrence crosses midnight, and an all-day occurrence is labelled instead
   * of being shown as a 12:00 am to 11:59 pm range.
   *
   * @param int $start
   *   The occurrence start, as a UNIX timestamp.
   * @param int $end
   *   The occurrence end, as a UNIX timestamp.
   * @param \Drupal\Core\Datetime\DateFormatterInterface $date_formatter
   *   The date formatter.
   *
   * @return string
   *   The rendered occurrence.
   */
  protected static function eventInstance(int $start, int $end, DateFormatterInterface $date_formatter): string {
    $start_date = $date_formatter->format($start, 'event_date_only');
    $end_date = $date_formatter->format($end, 'event_date_only');
    $spans_days = $end_date !== $start_date;

    if (self::isAllDay($start, $end, $date_formatter)) {
      return $spans_days
        ? $start_date . ' - ' . $end_date . ' (All day)'
        : $start_date . ' (All day)';
    }

    $start_time = $date_formatter->format($start, 'event_time_only');
    $end_time = $date_formatter->format($end, 'event_time_only');
    // A zero-duration occurrence is a point in time, not a range.
    if (!$spans_days && $start_time === $end_time) {
      return $start_date . ' ' . $start_time;
    }
    // The end date is only repeated when the occurrence crosses midnight.
    $end_label = $spans_days ? $end_date . ' ' . $end_time : $end_time;
    return $start_date . ' ' . $start_time . ' - ' . $end_label;
  }

  /**
   * Determines whether an occurrence covers whole days.
   *
   * Mirrors how Smart Date itself defines all-day (see
   * SmartDateTrait::isAllDay): the occurrence starts at midnight and ends a
   * minute before it. Compared through the date formatter so the clock times
   * are read in the site's timezone. The 'custom' format type is what lets the
   * formatter use the pattern directly; a named type would make it load a date
   * format config entity on every call.
   *
   * @param int $start
   *   The occurrence start, as a UNIX timestamp.
   * @param int $end
   *   The occurrence end, as a UNIX timestamp.
   * @param \Drupal\Core\Datetime\DateFormatterInterface $date_formatter
   *   The date formatter.
   *
   * @return bool
   *   TRUE when the occurrence is all-day.
   */
  protected static function isAllDay(int $start, int $end, DateFormatterInterface $date_formatter): bool {
    return $date_formatter->format($start, 'custom', 'H:i') === '00:00'
      && $date_formatter->format($end, 'custom', 'H:i') === '23:59';
  }

  /**
   * Returns a post's or resource's publish date.
   *
   * The field is date-only, stored as Y-m-d, which is already the format the
   * Manage Resources column renders and the Post CSV importer reads. The
   * stored value is emitted verbatim so there is no timestamp round-trip whose
   * only possible effect would be shifting the date by a day across a timezone
   * boundary.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The post or resource node.
   *
   * @return string
   *   The publish date, or an empty string when unset.
   */
  protected static function publishDate(NodeInterface $node): string {
    if (!$node->hasField('field_publish_date')) {
      return '';
    }
    return (string) $node->get('field_publish_date')->value;
  }

  /**
   * Renders the Updated timestamp as a sortable date and time.
   *
   * Rendered in the site's timezone, as the Manage screen is. The 'custom'
   * format type lets the formatter use the pattern directly; a named type would
   * make it load a date format config entity on every call.
   *
   * @param int $timestamp
   *   The UNIX timestamp.
   * @param \Drupal\Core\Datetime\DateFormatterInterface $date_formatter
   *   The date formatter.
   *
   * @return string
   *   The formatted date and time, or an empty string when the timestamp is
   *   unset, which the Manage screen also leaves blank.
   */
  protected static function updated(int $timestamp, DateFormatterInterface $date_formatter): string {
    return $timestamp ? $date_formatter->format($timestamp, 'custom', self::UPDATED_FORMAT) : '';
  }

  /**
   * Writes one CSV row, with PHP's legacy backslash escaping disabled.
   *
   * Every row in the export goes through here so the escape setting cannot
   * drift between the header and the data rows. The empty $escape matters for
   * security: with PHP's default, a value containing \" is written with an
   * un-doubled quote, which terminates the field early for an RFC 4180 reader
   * such as Excel, Numbers or Google Sheets. Everything after it in that value
   * is then re-parsed as additional cells that never passed through
   * sanitizeCell() — defeating the formula guard entirely. Disabling the
   * escape always doubles the quote, so a value cannot leave its own field.
   * It also removes a PHP 8.4 deprecation warning.
   *
   * @param resource $handle
   *   The open stream to write to.
   * @param array $values
   *   The row values, already passed through sanitizeCell().
   */
  public static function writeRow($handle, array $values): void {
    fputcsv($handle, $values, ',', '"', '');
  }

  /**
   * Neutralises CSV formula injection (CWE-1236).
   *
   * Spreadsheet apps treat a cell beginning with =, +, -, @, tab, carriage
   * return or newline as a formula, including when the trigger hides behind
   * leading whitespace that the spreadsheet trims on import. Prefixing such a
   * value with a single quote forces it to be read as text.
   *
   * Deliberately kept identical to
   * \Drupal\ys_ai_tester\RunExporter::csvCell(). Sharing one
   * helper would mean ys_content_export (which depends only on node) taking a
   * dependency on a heavier module to reuse six lines; see
   * yalesites-org/YaleSites-Internal#1759.
   *
   * The resource and profile CSV imports reverse this in
   * \Drupal\ys_migrate\Service\CsvValidatorService::removeFormulaGuard(), so
   * an exported file can be imported back. A change to which values are
   * guarded must be made there too.
   *
   * @param string $value
   *   The raw cell value.
   *
   * @return string
   *   The value, safe to write to a CSV cell.
   */
  public static function sanitizeCell(string $value): string {
    if ($value === '') {
      return $value;
    }

    $trimmed = ltrim($value, " \t\r\n");
    if (in_array($value[0], ["\t", "\r", "\n"], TRUE)
      || ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@'], TRUE))) {
      return "'" . $value;
    }
    return $value;
  }

}
