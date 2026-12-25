<?php

namespace Drupal\ys_core\Plugin\Validation\Constraint;

use Symfony\Component\Validator\Constraint;

/**
 * Requires item-limited blocks to hold an allowed number of items.
 *
 * Tabs, Quick Links, Link Grid, Gallery and Media Grid tell editors how many
 * items they need. The browser check in js/block-form.js can be skipped (the
 * Layout Builder dialog submits over AJAX before its click listener runs on
 * Drupal 11), so the rule is also enforced here, on the entity, which covers
 * inline and reusable blocks on both add and edit.
 *
 * @Constraint(
 *   id = "YsBlockItemCount",
 *   label = @Translation("Block item count", context = "Validation")
 * )
 */
class BlockItemCountConstraint extends Constraint {

}
