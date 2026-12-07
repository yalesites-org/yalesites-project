<?php

namespace Drupal\ys_views_basic\Service;

use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\path_alias\AliasManagerInterface;
use Drupal\smart_date_recur\Entity\SmartDateRule;

/**
 * Provides an Event Calendar service for generating calendar views.
 */
class EventsCalendar {

  use StringTranslationTrait;

  /**
   * The entity type manager service.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * The path alias manager.
   *
   * @var \Drupal\path_alias\AliasManagerInterface
   */
  protected AliasManagerInterface $aliasManager;

  /**
   * The node storage.
   *
   * @var \Drupal\Core\Entity\EntityStorageInterface
   */
  protected EntityStorageInterface $nodeStorage;

  /**
   * Constructs a EventsCalendar object.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager service.
   * @param \Drupal\path_alias\AliasManagerInterface $alias_manager
   *   The path alias manager.
   */
  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    AliasManagerInterface $alias_manager,
  ) {
    $this->entityTypeManager = $entity_type_manager;
    $this->aliasManager = $alias_manager;
    $this->nodeStorage = $entity_type_manager->getStorage('node');
  }

  /**
   * Prepares events calendar for a given month and year.
   *
   * @param string $month
   *   The month as a two-digit string (e.g., '06').
   * @param string $year
   *   The year as a four-digit string (e.g., 'yyyy').
   * @param array $filters
   *   (optional) An associative array of filters, e.g. taxonomy term IDs.
   *
   * @return array
   *   A two-dimensional array representing the calendar grid.
   */
  public function getCalendar(string $month, string $year, array $filters = []): array {
    // Create a date object for the first day of the given month and year.
    $firstDayOfMonth = new DrupalDateTime("$year-$month-01");
    $totalDaysInMonth = (int) $firstDayOfMonth->format('t');
    $startDayOfWeek = (int) $firstDayOfMonth->format('w');
    $lastDayOfMonth = new DrupalDateTime("$year-$month-$totalDaysInMonth");
    $endDayOfWeek = (int) $lastDayOfMonth->format('w');

    $paddingStart = $startDayOfWeek;
    $paddingEnd = 6 - $endDayOfWeek;
    $totalCells = $totalDaysInMonth + $paddingStart + $paddingEnd;
    $totalRows = (int) ceil($totalCells / 7);
    $calendarRows = [];

    // Calculate the previous month and year.
    $previousMonthDate = clone $firstDayOfMonth;
    $previousMonthDate->modify('-1 month');
    $daysInPreviousMonth = (int) $previousMonthDate->format('t');
    $previousMonth = $previousMonthDate->format('m');
    $previousYear = $previousMonthDate->format('Y');

    // Calculate the next month and year. Anchor on the first of the month, not
    // the last day: modifying a 31st by '+1 month' overflows when the following
    // month is shorter (e.g. Aug 31 + 1 month lands on Oct 1), which would tag
    // the trailing overflow cells with the wrong month.
    $nextMonthDate = clone $firstDayOfMonth;
    $nextMonthDate->modify('+1 month');
    $nextMonth = $nextMonthDate->format('m');
    $nextYear = $nextMonthDate->format('Y');

    // Load every event that touches the visible grid, not just the viewed
    // month: the greyed overflow days at either end show their own events.
    $gridStart = clone $firstDayOfMonth;
    $gridStart->modify("-{$paddingStart} days")->setTime(0, 0, 0);
    $gridEnd = clone $lastDayOfMonth;
    $gridEnd->modify("+{$paddingEnd} days")->setTime(23, 59, 59);
    $monthlyEvents = $this->loadEventsBetween($gridStart, $gridEnd);

    // Text search filtering by title when 3+ chars.
    $search = isset($filters['search']) ? trim((string) $filters['search']) : '';
    if ($search !== '' && mb_strlen($search) >= 3) {
      $needle = mb_strtolower($search);
      $monthlyEvents = array_filter($monthlyEvents, function ($node) use ($needle) {
        $title = $node->label();
        return mb_strpos(mb_strtolower($title), $needle) !== FALSE;
      });
    }

    // Taxonomy filtering logic.
    // Only apply filtering if there are actual filters to apply.
    // Note: event_time_period must be checked separately as 'all' means
    // no time filtering.
    $has_time_filter = !empty($filters['event_time_period']) && $filters['event_time_period'] !== 'all';
    if (!empty($filters['category_included_terms']) || !empty($filters['audience_included_terms']) || !empty($filters['custom_vocab_included_terms']) || !empty($filters['terms_include']) || !empty($filters['terms_exclude']) || $has_time_filter) {
      $category_tids = [];
      $audience_tids = [];
      $custom_vocab_tids = [];
      $terms_include = $filters['terms_include'] ?? [];
      $terms_exclude = $filters['terms_exclude'] ?? [];
      $term_operator = $filters['term_operator'] ?? '+';
      $event_time_period = $filters['event_time_period'] ?? 'all';

      // Helper to get all descendant term IDs for a given tid and vocab.
      $getDescendantTids = function ($tid, $vid) {
        $descendants = [$tid];
        $tree = $this->entityTypeManager->getStorage('taxonomy_term')->loadTree($vid, $tid, NULL);
        foreach ($tree as $term) {
          $descendants[] = $term->tid;
        }
        return $descendants;
      };

      // Handle multi-select for category.
      if (!empty($filters['category_included_terms'])) {
        $selected = is_array($filters['category_included_terms']) ? $filters['category_included_terms'] : [$filters['category_included_terms']];
        foreach ($selected as $tid) {
          if ($tid) {
            $category_tids = array_merge($category_tids, $getDescendantTids($tid, 'event_category'));
          }
        }
      }
      // Handle multi-select for audience.
      if (!empty($filters['audience_included_terms'])) {
        $selected = is_array($filters['audience_included_terms']) ? $filters['audience_included_terms'] : [$filters['audience_included_terms']];
        foreach ($selected as $tid) {
          if ($tid) {
            $audience_tids = array_merge($audience_tids, $getDescendantTids($tid, 'audience'));
          }
        }
      }
      // Handle multi-select for custom vocab.
      if (!empty($filters['custom_vocab_included_terms'])) {
        $selected = is_array($filters['custom_vocab_included_terms']) ? $filters['custom_vocab_included_terms'] : [$filters['custom_vocab_included_terms']];
        foreach ($selected as $tid) {
          if ($tid) {
            $custom_vocab_tids = array_merge($custom_vocab_tids, $getDescendantTids($tid, 'custom_vocab'));
          }
        }
      }

      $monthlyEvents = array_filter($monthlyEvents, function ($node) use ($category_tids, $audience_tids, $custom_vocab_tids, $terms_include, $terms_exclude, $term_operator, $event_time_period) {
        // Time period filtering.
        if ($event_time_period && $event_time_period !== 'all') {
          $current_timestamp = time();
          $event_has_valid_time = FALSE;

          if (!$node->get('field_event_date')->isEmpty()) {
            // Check recurrence rules if present.
            if ($node->field_event_date?->rrule) {
              /** @var \Drupal\smart_date_recur\Entity\SmartDateRule $rule */
              $rule = $this->entityTypeManager->getStorage('smart_date_rule')
                ->load($node->field_event_date->rrule);

              if ($rule instanceof SmartDateRule) {
                foreach ($rule->getStoredInstances() as $instance) {
                  $instance_end_timestamp = $instance['end_value'];

                  if ($event_time_period === 'future' && $instance_end_timestamp > $current_timestamp) {
                    $event_has_valid_time = TRUE;
                    break;
                  }
                  elseif ($event_time_period === 'past' && $instance_end_timestamp < $current_timestamp) {
                    $event_has_valid_time = TRUE;
                    break;
                  }
                }
              }
            }
            else {
              // Check regular event dates.
              foreach ($node->get('field_event_date')->getValue() as $eventDate) {
                $event_end_timestamp = $eventDate['end_value'];

                if ($event_time_period === 'future' && $event_end_timestamp > $current_timestamp) {
                  $event_has_valid_time = TRUE;
                  break;
                }
                elseif ($event_time_period === 'past' && $event_end_timestamp < $current_timestamp) {
                  $event_has_valid_time = TRUE;
                  break;
                }
              }
            }
          }

          if (!$event_has_valid_time) {
            return FALSE;
          }
        }
        // Check category.
        if ($category_tids) {
          $node_tids = array_map(function ($term) {
            return $term->id();
          }, $node->get('field_category')->referencedEntities());
          if (!array_intersect($category_tids, $node_tids)) {
            return FALSE;
          }
        }
        // Check audience.
        if ($audience_tids) {
          $node_tids = array_map(function ($term) {
            return $term->id();
          }, $node->get('field_audience')->referencedEntities());
          if (!array_intersect($audience_tids, $node_tids)) {
            return FALSE;
          }
        }
        // Check custom vocab.
        if ($custom_vocab_tids) {
          $node_tids = array_map(function ($term) {
            return $term->id();
          }, $node->get('field_custom_vocab')->referencedEntities());
          if (!array_intersect($custom_vocab_tids, $node_tids)) {
            return FALSE;
          }
        }
        // Check terms_include (tags/categories/audience/custom_vocab).
        if ($terms_include && is_array($terms_include)) {
          $all_node_tids = [];
          foreach (['field_category', 'field_audience', 'field_custom_vocab', 'field_tags'] as $field) {
            if ($node->hasField($field)) {
              $all_node_tids = array_merge($all_node_tids, array_map(function ($term) {
                return $term->id();
              }, $node->get($field)->referencedEntities()));
            }
          }
          // AND: must have all terms.
          if ($term_operator === ',') {
            if (count(array_intersect($terms_include, $all_node_tids)) < count($terms_include)) {
              return FALSE;
            }
            // OR: must have any term.
          }
          else {
            if (!array_intersect($terms_include, $all_node_tids)) {
              return FALSE;
            }
          }
        }
        // Check terms_exclude (tags/categories/audience/custom_vocab).
        if ($terms_exclude && is_array($terms_exclude)) {
          $all_node_tids = [];
          foreach (['field_category', 'field_audience', 'field_custom_vocab', 'field_tags'] as $field) {
            if ($node->hasField($field)) {
              $all_node_tids = array_merge($all_node_tids, array_map(function ($term) {
                return $term->id();
              }, $node->get($field)->referencedEntities()));
            }
          }
          // Cast both arrays to int for type consistency.
          $all_node_tids = array_map('intval', $all_node_tids);
          $terms_exclude = array_map('intval', $terms_exclude);

          if ($term_operator === ',') {
            // AND: must have all terms to exclude.
            if (count(array_intersect($terms_exclude, $all_node_tids)) === count($terms_exclude)) {
              return FALSE;
            }
          }
          else {
            // OR: exclude if has any term.
            if (array_intersect($terms_exclude, $all_node_tids)) {
              return FALSE;
            }
          }
        }
        return TRUE;
      });
    }

    $currentDay = 1;

    for ($row = 0; $row < $totalRows; $row++) {
      $calendarRows[$row] = [];
      for ($cell = 0; $cell < 7; $cell++) {
        if ($row == 0 && $cell < $paddingStart) {
          // Fill in days from the previous month.
          $day = $daysInPreviousMonth - ($paddingStart - $cell - 1);
          $calendarRows[$row][] = $this->createCalendarCell($day, $previousMonth, $previousYear, $monthlyEvents);
        }
        elseif ($row == $totalRows - 1 && $cell > $endDayOfWeek) {
          // Fill in days from the next month.
          $day = $cell - $endDayOfWeek;
          $calendarRows[$row][] = $this->createCalendarCell($day, $nextMonth, $nextYear, $monthlyEvents);
        }
        else {
          // Normal date cell within the current month.
          $calendarRows[$row][] = $this->createCalendarCell($currentDay, $month, $year, $monthlyEvents);
          $currentDay++;
        }
      }
    }

    return $calendarRows;
  }

  /**
   * Creates a calendar cell array for a given day.
   *
   * @param int $day
   *   The day of the month for the calendar cell.
   * @param string $month
   *   The month of the calendar cell in 'mm' format.
   * @param string $year
   *   The year of the calendar cell in 'yyyy' format.
   * @param array $events
   *   The node events.
   *
   * @return array
   *   The calendar cell array.
   */
  protected function createCalendarCell(int $day, string $month, string $year, array $events): array {
    return [
      'date' => [
        'day' => str_pad($day, 2, '0', STR_PAD_LEFT),
        'month' => $month,
        'year' => $year,
      ],
      'events' => $this->getEvents($day, $month, $year, $events),
    ];
  }

  /**
   * Retrieves events for a specific day.
   *
   * @param int $day
   *   The day of the month.
   * @param string $month
   *   The month in numeric format (e.g., "01" for January).
   * @param string $year
   *   The year in four-digit format (e.g., "2024").
   * @param \Drupal\node\NodeInterface[] $events
   *   The node events.
   *
   * @return array
   *   The events list.
   */
  protected function getEvents(int $day, string $month, string $year, array $events): array {
    $startDate = new DrupalDateTime("$year-$month-$day 00:00:00");
    $endDate = new DrupalDateTime("$year-$month-$day 23:59:59");

    $startTimestamp = $startDate->getTimestamp();
    $endTimestamp = $endDate->getTimestamp();

    $events_data = [];
    foreach ($events as $event) {
      if (!$event->get('field_event_date')->isEmpty()) {
        // Handle recurrence rules if present.
        if ($event->field_event_date?->rrule) {

          /** @var \Drupal\smart_date_recur\Entity\SmartDateRule $rule */
          $rule = $this->entityTypeManager->getStorage('smart_date_rule')
            ->load($event->field_event_date->rrule);

          if ($rule instanceof SmartDateRule) {
            // Iterate over the stored instances to find occurrences for the
            // current day.
            foreach ($rule->getStoredInstances() as $instance) {
              $instanceStartTimestamp = $instance['value'];
              $instanceEndTimestamp = $instance['end_value'];

              // Check if the instance overlaps with the current day.
              if ($instanceStartTimestamp <= $endTimestamp && $instanceEndTimestamp >= $startTimestamp) {
                $time = $this->isAllDay($instanceStartTimestamp, $instanceEndTimestamp)
                  ? $this->t('All Day')
                  : $this->formatTimes($instanceStartTimestamp, $instanceEndTimestamp);

                $events_data[] = $this->createEventArray($event, $time, $instanceStartTimestamp);
              }
            }
          }
        }
        else {
          // Iterate through the nodes to extract event details.
          foreach ($event->get('field_event_date')->getValue() as $eventDate) {
            $eventStartTimestamp = $eventDate['value'];
            $eventEndTimestamp = $eventDate['end_value'];

            // Check if the event overlaps with the current day.
            if ($eventStartTimestamp <= $endTimestamp && $eventEndTimestamp >= $startTimestamp) {
              if (date('Y-m-d', $eventStartTimestamp) !== date('Y-m-d', $eventEndTimestamp)) {
                $time = $this->t('Multi-day Event');
              }
              else {
                $time = $this->isAllDay($eventStartTimestamp, $eventEndTimestamp)
                  ? $this->t('All Day')
                  : $this->formatTimes($eventStartTimestamp, $eventEndTimestamp);
              }

              // Add event to the list if it overlaps with the current day.
              $events_data[] = $this->createEventArray($event, $time, $eventStartTimestamp);
            }
          }
        }
      }
    }

    // Sort events by the start timestamp.
    usort($events_data, function ($a, $b) {
      return $a['timestamp'] <=> $b['timestamp'];
    });

    return $events_data;
  }

  /**
   * Creates an array representing an event with relevant details.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The event node from which to extract information.
   * @param string $time
   *   The formatted time of the event.
   * @param int $timestamp
   *   The timestamp of the event occurrence.
   *
   * @return array
   *   An associative array containing details of the event
   */
  protected function createEventArray($node, string $time, int $timestamp): array {
    // Extract the event's categories.
    $categories = implode(' | ', array_map(function ($term) {
      return $term->label();
    }, $node->get('field_category')->referencedEntities()));

    // Extract the event's tags.
    $tags = array_map(fn($term) => $term->label(), $node->get('field_tags')->referencedEntities());

    // Build and return the event array.
    return [
      'category' => $categories,
      'title' => $node->label(),
      'url' => $this->aliasManager->getAliasByPath('/node/' . $node->id()),
      'time' => $time,
      'type' => $tags,
      'timestamp' => $timestamp,
    ];
  }

  /**
   * Formats a timed event's start and end times for a calendar day.
   *
   * Smart Date stores an event with no end time with its end equal to its
   * start, so that event shows its start time alone.
   *
   * @param int $start_ts
   *   Start timestamp.
   * @param int $end_ts
   *   End timestamp.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|string
   *   The times, such as "7:00PM to 8:00PM", or "7:00PM" alone.
   */
  protected function formatTimes(int $start_ts, int $end_ts) {
    if ($start_ts === $end_ts) {
      return date('g:iA', $start_ts);
    }

    return $this->t('@start to @end', [
      '@start' => date('g:iA', $start_ts),
      '@end' => date('g:iA', $end_ts),
    ]);
  }

  /**
   * Determines if an event is set to all day.
   *
   * @param int $start_ts
   *   Start timestamp.
   * @param int $end_ts
   *   End timestamp.
   * @param string|null $timezone
   *   Optional timezone.
   *
   * @return bool
   *   TRUE if the event is all day, FALSE otherwise.
   */
  protected function isAllDay(int $start_ts, int $end_ts, ?string $timezone = NULL): bool {
    if ($timezone) {
      $default_tz = date_default_timezone_get();
      date_default_timezone_set($timezone);
    }

    $temp_start = date('H:i', $start_ts);
    $temp_end = date('H:i', $end_ts);

    if ($timezone) {
      date_default_timezone_set($default_tz);
    }

    return $temp_start == '00:00' && $temp_end == '23:59';
  }

  /**
   * Gets published event nodes that overlap a date range.
   *
   * @param \Drupal\Core\Datetime\DrupalDateTime $start
   *   The start of the range.
   * @param \Drupal\Core\Datetime\DrupalDateTime $end
   *   The end of the range.
   *
   * @return \Drupal\node\NodeInterface[]
   *   An array of event nodes.
   */
  protected function loadEventsBetween(DrupalDateTime $start, DrupalDateTime $end): array {
    $query = $this->nodeStorage->getQuery()
      ->accessCheck()
      ->condition('type', 'event')
      ->condition('status', 1)
      ->condition('field_event_date.value', $end->getTimestamp(), '<=')
      ->condition('field_event_date.end_value', $start->getTimestamp(), '>=');

    $nids = $query->execute();
    return $this->nodeStorage->loadMultiple($nids);
  }

}
