<?php

namespace Drupal\ys_core\Plugin\metatag\Group;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\metatag\Attribute\MetatagGroup;
use Drupal\metatag\Plugin\metatag\Group\GroupBase;

/**
 * Gives editors the Robots tag without the rest of metatag's Advanced group.
 *
 * Metatag ships Robots in its Advanced group, beside canonical URL, rights,
 * cache-control, geo position and about twenty more tags that editors should
 * not set per page. The firehose widget can only show or hide whole groups
 * (metatag.settings:entity_type_groups), so ys_core_metatag_tags_alter() moves
 * Robots into this group, and the bundles that should offer it list this group
 * in that setting (yalesites-org/YaleSites-Internal#2482).
 */
#[MetatagGroup(
  id: 'ys_search_engines',
  label: new TranslatableMarkup('Search engines'),
  description: new TranslatableMarkup('Ask search engines such as Google not to list this page in their results (noindex) or not to follow its links (nofollow). A page already listed can take a few weeks to drop out. This does not stop bots from visiting the page or reading what is on it.'),
  weight: -8,
)]
class SearchEngines extends GroupBase {
}
