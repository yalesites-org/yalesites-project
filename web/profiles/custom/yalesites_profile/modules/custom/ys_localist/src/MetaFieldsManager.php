<?php

namespace Drupal\ys_localist;

use Drupal\Core\Datetime\DateFormatter;
use Drupal\Core\Entity\EntityTypeManager;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Url;
use Drupal\calendar_link\Twig\CalendarLinkTwigExtension;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Retrieves field data from nodes for event meta block and all view modes.
 */
class MetaFieldsManager implements ContainerFactoryPluginInterface {

  /**
   * The date formatter service.
   *
   * @var \Drupal\Core\Datetime\DateFormatter
   */
  protected $dateFormatter;

  /**
   * The entity type manager service.
   *
   * @var \Drupal\Core\Entity\EntityTypeManager
   */
  protected $entityTypeManager;

  /**
   * Calendar link twig extension.
   *
   * @var \Drupal\calendar_link\Twig
   */
  protected $calendarLink;

  /**
   * Localist Manager.
   *
   * @var \Drupal\ys_localist\LocalistManager
   */
  protected $localistManager;

  /**
   * Event data already built during this request, keyed by node ID.
   *
   * @var array
   */
  protected $eventDataCache = [];

  /**
   * Constructs a new EventMetaBlock instance.
   *
   * @param \Drupal\Core\Datetime\DateFormatter $date_formatter
   *   The date formatter service.
   * @param \Drupal\Core\Entity\EntityTypeManager $entity_type_manager
   *   The entity type manager service.
   * @param \Drupal\ys_localist\LocalistManager $localist_manager
   *   The Localist manager service.
   */
  public function __construct(
    DateFormatter $date_formatter,
    EntityTypeManager $entity_type_manager,
    LocalistManager $localist_manager,
  ) {
    $this->dateFormatter = $date_formatter;
    $this->entityTypeManager = $entity_type_manager;
    $this->localistManager = $localist_manager;
    $this->calendarLink = new CalendarLinkTwigExtension();
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $container->get('date.formatter'),
      $container->get('entity_type.manager'),
      $container->get('ys_localist.manager'),
    );
  }

  /**
   * Calculates if an event is set to all day.
   *
   * Code copied from contrib module smart_date/src/SmartDateTrait.php because
   * with version 3.6 of smart_date and PHP 8.1, calling static traits
   * in this way is deprecated. Patches to fix failed to apply.
   */
  private function isAllDay($start_ts, $end_ts, $timezone = NULL) {
    if ($timezone) {
      if ($timezone instanceof \DateTimeZone) {
        // If provided as an object, convert to a string.
        $timezone = $timezone->getName();
      }
      // Apply a specific timezone provided.
      $default_tz = date_default_timezone_get();
      date_default_timezone_set($timezone);
    }
    // Format timestamps to predictable format for comparison.
    $temp_start = date('H:i', $start_ts);
    $temp_end = date('H:i', $end_ts);
    if ($timezone) {
      // Revert to previous timezone.
      date_default_timezone_set($default_tz);
    }
    if ($temp_start == '00:00' && $temp_end == '23:59') {
      return TRUE;
    }
    return FALSE;
  }

  /**
   * Loads a taxonomy term, tolerating an ID that resolves to nothing.
   *
   * @param mixed $termId
   *   The term ID, which may be NULL or empty.
   *
   * @return \Drupal\taxonomy\TermInterface|null
   *   The term, or NULL when there is no ID or no such term.
   */
  private function loadTerm($termId) {
    // EntityStorageBase::load() asserts a non-NULL ID, so an empty reference
    // must never reach it.
    if (empty($termId)) {
      return NULL;
    }

    return $this->entityTypeManager->getStorage('taxonomy_term')->load($termId);
  }

  /**
   * Gets a taxonomy term's name, or an empty string if it cannot be resolved.
   *
   * @param mixed $termId
   *   The term ID, which may be NULL or empty.
   *
   * @return string
   *   The term name, or an empty string when the term does not resolve.
   */
  private function getTermName($termId): string {
    $term = $this->loadTerm($termId);

    return $term ? $term->getName() : '';
  }

  /**
   * Returns filter values for a given filter field.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node object.
   * @param string $filterField
   *   The field machine name.
   *
   * @return array
   *   An array of filter names and URL to visit the taxonomy term view page.
   */
  private function getFilterValues($node, $filterField) {
    $filterValues = [];
    if ($node->$filterField) {
      $values = $node->$filterField->getValue();
      if ($values) {
        foreach ($values as $value) {
          // An item with no target would reach load() as a NULL ID, which
          // trips its assertion.
          if (empty($value['target_id'])) {
            continue;
          }

          /** @var \Drupal\taxonomy\Entity\Term $typeInfo */
          $typeInfo = $this->loadTerm($value['target_id']);
          $name = $url = "";
          if ($typeInfo) {
            $name = $typeInfo->getName();
            $url = $typeInfo->toUrl()->toString();
          }
          $filterValues[] = [
            'name' => $name,
            'url' => $url,
          ];
        }
      }
    }
    return $filterValues;
  }

  /**
   * Removes Localist's empty filler paragraphs from an event description.
   *
   * Localist's editor pads descriptions with empty paragraphs between real
   * ones, and they reach the page verbatim: the event page prints this
   * description as a plain string instead of rendering the field, so no text
   * format and none of the platform's filters ever run on it. Each one shows
   * up as an extra blank line.
   *
   * This used to delegate to improve_line_breaks_filter's own replacement,
   * the same one the platform applies to editor-authored rich text sitewide.
   * That turned out to be a no-op on real Localist data: its pattern
   * (/<p>(&nbsp;|\s)*<\/p>/ui) only matches a bare <p> with no attributes,
   * and Localist's editor attaches a text-align style to essentially
   * everything it emits, including its filler paragraphs, e.g.
   * <p style="text-align:start">&nbsp;</p>. Matching an optional attribute
   * list ourselves is a small enough addition that writing the pattern
   * directly is simpler than working around contrib's shape - and keeps the
   * <b>, <i> and <u> tags Localist emits and basic_html does not allow,
   * which is why this still isn't done by filtering through a text format.
   *
   * "Blank" covers plain whitespace and every way Localist can represent a
   * non-breaking space: the HTML entity (&nbsp;), its numeric character
   * reference (&#160;), and the literal UTF-8 character (U+00A0). Only the
   * entity form appears in real data; the other two are the same concept and
   * cost nothing to also handle.
   *
   * Trade-off accepted: contrib's version skipped over <pre>, <code>,
   * <script> and <iframe> content, so an empty-looking <p> quoted inside one
   * of those tags would not be touched. A plain regex does not make that
   * distinction. Measured against all 38 real event descriptions on the
   * pr-1426 Pantheon multidev: zero contain any of those four tags, so this
   * does not affect real data today.
   *
   * @param string|null $description
   *   The description as stored by the Localist migration.
   *
   * @return string|null
   *   The description without empty paragraphs, or NULL if there was none.
   *
   * @see https://github.com/yalesites-org/YaleSites-Internal/issues/986
   */
  public function stripEmptyParagraphs(?string $description): ?string {
    if ($description === NULL) {
      return NULL;
    }

    // No /u modifier, so the only non-ASCII byte sequence in the pattern -
    // the UTF-8 encoding of U+00A0 - is matched byte-for-byte rather than as
    // a Unicode code point. That means invalid UTF-8 elsewhere in the
    // description cannot make preg_replace() fail the way it could with the
    // contrib delegate this replaced, so no encoding guard is needed here.
    $nonBreakingSpace = "\xC2\xA0";
    $blank = '(?:\s|&nbsp;|&#160;|' . $nonBreakingSpace . ')*';
    return preg_replace('/<p(?:\s+[^>]*)?>' . $blank . '<\/p>/i', '', $description);
  }

  /**
   * Gets the room and free-form location details shown on the event page.
   *
   * Room is shown only on Localist events. Localist sets it, and a deploy hook
   * moved it into Location details on every other event (issue #750).
   *
   * @param \Drupal\node\NodeInterface $node
   *   The event node.
   *
   * @return array
   *   'room': the room string or NULL. 'location_details': a processed_text
   *   render array or NULL.
   */
  public function getLocation(NodeInterface $node): array {
    $room = $node->get('field_localist_id')->isEmpty() ? '' : $node->get('field_event_room')->getString();
    $details = $node->get('field_event_location_details')->first()?->getValue();
    return [
      'room' => $room !== '' ? $room : NULL,
      'location_details' => trim($details['value'] ?? '') !== '' ? [
        '#type' => 'processed_text',
        '#text' => $details['value'],
        '#format' => $details['format'],
      ] : NULL,
    ];
  }

  /**
   * Gets the speaker name shown under an event title.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The event node.
   *
   * @return string|null
   *   The speaker, or NULL when there is no speaker.
   */
  public function getSpeakerLine(NodeInterface $node): ?string {
    $speaker = trim($node->get('field_event_speaker')->getString());
    return $speaker !== '' ? $speaker : NULL;
  }

  /**
   * Gets event all fields.
   *
   * The result is kept per node ID for the rest of the request, so the
   * structured data and the event meta block share one Localist ticket lookup.
   */
  public function getEventData($node) {
    if (!($node instanceof NodeInterface)) {
      return [];
    }

    $nid = $node->id();
    if ($nid === NULL) {
      return $this->buildEventData($node);
    }
    if (!isset($this->eventDataCache[$nid])) {
      $this->eventDataCache[$nid] = $this->buildEventData($node);
    }
    return $this->eventDataCache[$nid];
  }

  /**
   * Builds event all fields, including the Localist ticket lookup.
   */
  protected function buildEventData(NodeInterface $node) {

    // Event basic fields.
    $localistId = $node->field_localist_id->first() ? $node->field_localist_id->first()->getValue()['value'] : NULL;
    $experience = $this->getFilterValues($node, 'field_localist_event_experience');
    $eventTypes = $this->getFilterValues($node, 'field_localist_event_type');
    $eventAudience = $this->getFilterValues($node, 'field_event_audience');
    $eventTopics = $this->getFilterValues($node, 'field_event_topics');
    $ticketLink = $node->field_ticket_registration_url->first() ? $node->field_ticket_registration_url->first()->getValue()['uri'] : NULL;
    $ticketCost = $node->field_ticket_cost->first() ? $node->field_ticket_cost->first()->getValue()['value'] : NULL;
    $costButtonText = $ticketCost ? 'Buy Tickets' : 'Register';
    $storedDescription = $node->field_event_description->first() ? $node->field_event_description->first()->getValue()['value'] : NULL;
    // Only Localist's own import fills in field_localist_id, so this leaves
    // a manually-authored event's description untouched even if an editor's
    // own empty paragraph happens to match the filler shape.
    $description = $localistId ? $this->stripEmptyParagraphs($storedDescription) : $storedDescription;
    $location = $this->getLocation($node);
    $externalEventWebsiteUrl = ($node->field_event_cta->first()) ? Url::fromUri($node->field_event_cta->first()->getValue()['uri'])->toString() : NULL;
    $externalEventWebsiteTitle = ($node->field_event_cta->first()) ? $node->field_event_cta->first()->getValue()['title'] : NULL;
    $localistImageUrl = ($node->field_localist_event_image_url->first()) ? Url::fromUri($node->field_localist_event_image_url->first()->getValue()['uri'])->toString() : NULL;
    $localistImageAlt = $node->field_localist_event_image_alt->first() ? $node->field_localist_event_image_alt->first()->getValue()['value'] : NULL;
    $hasRegister = $node->field_localist_register_enabled->first() ? (bool) $node->field_localist_register_enabled->first()->getValue()['value'] : FALSE;
    $localistUrl = ($node->field_localist_event_url->first()) ? Url::fromUri($node->field_localist_event_url->first()->getValue()['uri'])->toString() : NULL;
    $streamUrl = ($node->field_stream_url->first()) ? Url::fromUri($node->field_stream_url->first()->getValue()['uri'])->toString() : NULL;
    $streamEmbedCode = $node->field_stream_embed_code->first() ? $node->field_stream_embed_code->first()->getValue()['value'] : NULL;

    // Retrieve the source taxonomy term name.
    $sourceTerm = $node->field_event_source->first();
    $eventSource = $sourceTerm ? $this->getTermName($sourceTerm->getValue()['target_id'] ?? NULL) : '';

    // Localist register ticket changes.
    $localistRegisterTickets = $hasRegister ? $this->localistManager->getTicketInfo($localistId) : NULL;
    if ($localistRegisterTickets) {
      $costButtonText = 'Register';
      foreach ($localistRegisterTickets as $ticketInfo) {
        if ($ticketInfo['price'] > 0) {
          $costButtonText = 'Buy Tickets';
        }
        $ticketCost[] = $ticketInfo['name'] . ": $" . $ticketInfo['price'];
      }
      $ticketLink = $localistUrl . "#tickets=1";
    }
    else {
      $hasRegister = FALSE;
    }

    // Dates.
    $dates = $node->field_event_date->getValue();
    $this->orderEventDates($dates);
    $featuredIndex = $this->getFeaturedDateIndex($dates);
    $featuredDate = $this->getFeaturedDateFromIndex($dates, $featuredIndex);

    // Teaser responsive image.
    $teaserMediaRender = [];
    $teaserMediaId = ($node->field_teaser_media->first()) ? $node->field_teaser_media->getValue()[0]['target_id'] : NULL;
    if ($teaserMediaId) {
      /** @var Drupal\media\Entity\Media $teaserMedia */
      if ($teaserMedia = $this->entityTypeManager->getStorage('media')->load($teaserMediaId)) {
        /** @var Drupal\file\FileStorage $fileEntityStorage */
        $fileEntityStorage = $this->entityTypeManager->getStorage('file');
        $teaserImageFileId = $teaserMedia->field_media_image->target_id ?? NULL;
        $teaserImageFile = $teaserImageFileId ? $fileEntityStorage->load($teaserImageFileId) : NULL;

        // Only render the teaser once the image file actually resolves --
        // the referenced file can have been deleted, and getFileUri() was
        // previously called straight off the load().
        if ($teaserImageFile) {
          $isTeaserImageLandscape = $teaserMedia->get('thumbnail')->width > $teaserMedia->get('thumbnail')->height;

          $teaserMediaRender = [
            '#type' => 'responsive_image',
            '#responsive_image_style_id' => $isTeaserImageLandscape ? 'card_featured_3_2' : 'content_spotlight_portrait',
            '#uri' => $teaserImageFile->getFileUri(),
            '#attributes' => [
              'alt' => $teaserMedia->get('field_media_image')->first()->get('alt')->getValue(),
            ],
          ];
        }
      }
    }

    // Place info.
    $place = [];
    if ($placeRef = $node->field_event_place->first()) {
      /** @var \Drupal\taxonomy\Entity\Term $placeInfo */
      $placeInfo = $this->loadTerm($placeRef->getValue()['target_id'] ?? NULL);
      if ($placeInfo) {
        $place = [
          'name' => $placeInfo->getName(),
          'address' => $placeInfo->field_address->address_line1 ?? NULL,
          'city' => $placeInfo->field_address->locality ?? NULL,
          'state' => $placeInfo->field_address->administrative_area ?? NULL,
          'postal_code' => $placeInfo->field_address->postal_code ?? NULL,
          'country_code' => $placeInfo->field_address->country_code ?? NULL,
          'latitude' => $placeInfo->field_latitude->first() ? $placeInfo->field_latitude->first()->getValue()['value'] : NULL,
          'longitude' => $placeInfo->field_longitude->first() ? $placeInfo->field_longitude->first()->getValue()['value'] : NULL,
        ];
      }
    }

    return [
      'title' => $node->getTitle(),
      'dates' => $dates,
      'ics' => $this->getIcsUrl($node, $dates),
      'canonical_url' => $node->toUrl()->setAbsolute()->toString(),
      'experience' => $experience,
      'ticket_url' => $ticketLink,
      'ticket_cost' => $ticketCost,
      'description' => $description,
      'speaker' => $this->getSpeakerLine($node),
      'room' => $location['room'],
      'location_details' => $location['location_details'],
      'external_website_url' => $externalEventWebsiteUrl,
      'external_website_title' => $externalEventWebsiteTitle,
      'localist_image_url' => $localistImageUrl,
      'localist_image_alt' => $localistImageAlt,
      'teaser_media' => $teaserMediaRender,
      'place_info' => $place,
      'event_types' => $eventTypes,
      'event_audience' => $eventAudience,
      'event_topics' => $eventTopics,
      'has_register' => $hasRegister,
      'cost_button_text' => $costButtonText,
      'localist_url' => $localistUrl,
      'stream_url' => $streamUrl,
      'stream_embed_code' => $streamEmbedCode,
      'event_source' => $eventSource,
      'event_featured_date' => $featuredDate,
      'event_featured_index' => $featuredIndex,
    ];
  }

  /**
   * Gets the Add to Calendar URL for an event.
   *
   * A Localist event links to the ICS file Localist publishes, which lists
   * every instance. Any other event gets a calendar file built here with one
   * date: the featured date, which is the one the page heading shows. On a
   * multi-date or recurring event that is the next date that has not ended,
   * or the last date once all of them have.
   *
   * The built file used to take the earliest date. Once that date had passed,
   * visitors saved a day the event was already over.
   *
   * One date rather than every upcoming one: Outlook for Windows imports only
   * the first event when a visitor opens a file holding several.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The event node.
   * @param array $dates
   *   The event's dates, as prepared by orderEventDates().
   *
   * @return string|null
   *   The ICS URL, or NULL when the event has no Localist ICS URL and no dates.
   */
  protected function getIcsUrl(NodeInterface $node, array $dates): ?string {
    $localistIcsUrl = $node->get('field_localist_ics_url')->first()?->getValue()['uri'] ?? NULL;
    if ($localistIcsUrl) {
      return $localistIcsUrl;
    }

    if (!$dates) {
      return NULL;
    }

    $calendarDate = $this->getFeaturedDateFromIndex($dates, $this->getFeaturedDateIndex($dates));
    $tz = new \DateTimeZone('America/New_York');
    $start = \DateTime::createFromFormat('U', $calendarDate['value'], $tz);
    $end = \DateTime::createFromFormat('U', $calendarDate['end_value'], $tz);

    /* Note one additional argument at the end of this function can create an
     * address in the ICS file.
     * @see calendar_link/src/Twig/CalendarLinkTwigExtension.php
     */
    return $this->calendarLink->calendarLink(
      'ics',
      $node->getTitle(),
      $start,
      $end,
      $calendarDate['is_all_day'],
      $node->toUrl()->setAbsolute()->toString()
    );
  }

  /**
   * Orders event dates by start date.
   *
   * @param array $dates
   *   An array of dates.
   *
   * @return void
   *   The array is passed by reference.
   */
  protected function orderEventDates(&$dates) {
    if ($dates) {
      foreach ($dates as $key => $date) {
        $dates[$key]['formatted_start_date'] = $this->dateFormatter->format($date['value'], 'event_date_only');
        $dates[$key]['formatted_start_time'] = $this->dateFormatter->format($date['value'], 'event_time_only');
        $dates[$key]['formatted_end_date'] = $this->dateFormatter->format($date['end_value'], 'event_date_only');
        $dates[$key]['formatted_end_time'] = $this->dateFormatter->format($date['end_value'], 'event_time_only');
        $dates[$key]['original_start'] = $date['value'];
        $dates[$key]['original_end'] = $date['end_value'];
        $dates[$key]['is_all_day'] = $this->isAllDay($date['value'], $date['end_value']);
        $dates[$key]['is_past_event'] = $date['end_value'] < time();
      }
      // Sort dates - first date is next upcoming date.
      asort($dates);
      // Reindex the array so position matches array keys.
      $dates = array_values($dates);
    }
  }

  /**
   * Get the index of the featured date from the list of dates.
   *
   * @param array $dates
   *   An array of dates.
   *
   * @return int|null
   *   The index of the featured date or NULL.
   */
  protected function getFeaturedDateIndex($dates) {
    $featuredIndex = NULL;

    if (!is_array($dates)) {
      return $dates;
    }

    // Track the position (0, 1, 2...) not the array key.
    $position = 0;
    foreach ($dates as $date) {
      if ($date['end_value'] >= time()) {
        $featuredIndex = $position;
        break;
      }
      $position++;
    }

    if (!isset($featuredIndex)) {
      // If no upcoming date, use the last position.
      $featuredIndex = count($dates) - 1;
    }

    return $featuredIndex;
  }

  /**
   * Get the first upcoming date from the list of dates.
   *
   * @param array $dates
   *   An array of dates.
   *
   * @return array|NodeInterface
   *   The first upcoming date or what was passed.
   */
  protected function getFeaturedDate($dates) {
    $featuredDate = NULL;

    if (!is_array($dates)) {
      return $dates;
    }

    // Get the first date that is not in the past.
    foreach ($dates as $date) {
      if ($date['end_value'] >= time()) {
        $featuredDate = $date;
        break;
      }
    }

    // If none were found, use the last element.
    if (!$featuredDate) {
      $featuredDate = end($dates);
    }

    return $featuredDate;
  }

  /**
   * Get the featured date from the list of dates by index.
   *
   * @param array $dates
   *   An array of dates.
   * @param int $index
   *   The index of the date to return.
   *
   * @return array|NodeInterface
   *   The date at the given index or what was passed.
   */
  protected function getFeaturedDateFromIndex($dates, $index) {
    if (!is_array($dates)) {
      return $dates;
    }

    if (isset($dates[$index])) {
      return $dates[$index];
    }

    return end($dates);
  }

}
