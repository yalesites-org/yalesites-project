<?php

namespace Drupal\ys_core\Plugin\Validation\Constraint;

use Drupal\block_content\BlockContentInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Validates item counts on blocks that hold a list of items.
 *
 * The limits match the field descriptions editors see and the messages match
 * js/block-form.js, so the browser and server say the same thing.
 */
class BlockItemCountConstraintValidator extends ConstraintValidator {

  /**
   * Limits per block bundle.
   *
   * 'max' of 0 means no upper limit. 'mode' is how items are counted:
   * 'items' counts every value of the field, 'links' counts link values that
   * have a URI, and 'nested_links' counts the filled links across every list
   * paragraph in the field (Link Grid).
   *
   * A 'message' replaces the generated sentence.
   *
   * Link Grid has no documented limit. It keeps the 3 to 9 range it
   * effectively had on Drupal 10, where the Quick Links rule counted its rows.
   *
   * @var array<string, array<string, mixed>>
   */
  public const LIMITS = [
    'tabs' => [
      'field' => 'field_tabs',
      'mode' => 'items',
      'min' => 2,
      'max' => 5,
      'type' => 'tabs',
    ],
    'quick_links' => [
      'field' => 'field_links',
      'mode' => 'links',
      'min' => 3,
      'max' => 9,
      'type' => 'links',
    ],
    'link_grid' => [
      'field' => 'field_link_lists',
      'mode' => 'nested_links',
      'min' => 3,
      'max' => 9,
      'type' => 'links',
    ],
    'media_grid' => [
      'field' => 'field_media_grid_items',
      'mode' => 'items',
      'min' => 2,
      'max' => 0,
      'type' => 'media grid items',
    ],
    'gallery' => [
      'field' => 'field_gallery_items',
      'mode' => 'items',
      'min' => 2,
      'max' => 0,
      'type' => 'gallery items',
    ],
    'timeline' => [
      'field' => 'field_timeline_items',
      'mode' => 'items',
      'min' => 1,
      'max' => 0,
      'type' => 'events',
      'message' => 'Add at least one event.',
    ],
  ];

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $entity, Constraint $constraint): void {
    if (!$entity instanceof BlockContentInterface) {
      return;
    }
    $limit = self::LIMITS[$entity->bundle()] ?? NULL;
    if ($limit === NULL || !$entity->hasField($limit['field'])) {
      return;
    }

    $count = $this->countItems($entity, $limit);
    if ($count >= $limit['min'] && ($limit['max'] === 0 || $count <= $limit['max'])) {
      return;
    }

    // Attach to the items field so the form shows the message once, beside
    // that field, instead of flagging every field on the block.
    $this->context->buildViolation(self::message($limit, $count))
      ->atPath($limit['field'])
      ->addViolation();
  }

  /**
   * Builds the error message, worded like js/block-form.js.
   *
   * @param array<string, mixed> $limit
   *   One entry of self::LIMITS.
   * @param int $count
   *   The number of items found.
   */
  public static function message(array $limit, int $count): string {
    if (isset($limit['message'])) {
      return $limit['message'];
    }
    $range = $limit['max'] > 0
      ? sprintf('must be between %d and %d.', $limit['min'], $limit['max'])
      : sprintf('must be %d or more.', $limit['min']);
    return sprintf('Number of %s %s Number of %s added: %d.', $limit['type'], $range, $limit['type'], $count);
  }

  /**
   * Counts the items the block holds.
   *
   * @param \Drupal\block_content\BlockContentInterface $block
   *   The block.
   * @param array<string, mixed> $limit
   *   One entry of self::LIMITS.
   */
  protected function countItems(BlockContentInterface $block, array $limit): int {
    $items = $block->get($limit['field']);
    switch ($limit['mode']) {
      case 'links':
        return $this->countFilledLinks($items);

      case 'nested_links':
        $count = 0;
        foreach ($items->referencedEntities() as $list) {
          if ($list->hasField('field_links')) {
            $count += $this->countFilledLinks($list->get('field_links'));
          }
        }
        return $count;

      default:
        return $items->count();
    }
  }

  /**
   * Counts link values that have a URI.
   *
   * Core leaves an empty "add another" row that must not count.
   *
   * @param \Traversable $links
   *   A link field item list.
   */
  protected function countFilledLinks(\Traversable $links): int {
    $count = 0;
    foreach ($links as $link) {
      if (trim((string) ($link->uri ?? '')) !== '') {
        $count++;
      }
    }
    return $count;
  }

}
