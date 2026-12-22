<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ExtraFields;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Loop round 8 (naturewalk.yale.edu) fixes.
 *
 * @group ys_migrate_spike
 */
class LoopRoundEightTest extends UnitTestCase {

  /**
   * Items with their own write-ups are not photo-only galleries.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::itemsCarryText
   */
  public function testItemsCarryText(): void {
    // Trees: most items have long write-ups.
    $this->assertTrue(HtmlToLayoutBuilder::itemsCarryText([878, 867, 479, 12, 525], 5));
    // Photo galleries: captions at most.
    $this->assertFalse(HtmlToLayoutBuilder::itemsCarryText([0, 8, 15, 3], 4));
    // Half with text is enough; fewer is not.
    $this->assertTrue(HtmlToLayoutBuilder::itemsCarryText([100, 0], 2));
    $this->assertFalse(HtmlToLayoutBuilder::itemsCarryText([100], 3));
    $this->assertFalse(HtmlToLayoutBuilder::itemsCarryText([], 3));
  }

  /**
   * Number fields show as D7 showed them.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ExtraFields::numberText
   */
  public function testNumberText(): void {
    $d = ['thousand_separator' => '', 'decimal_separator' => '.', 'scale' => '2', 'prefix_suffix' => 1];
    $this->assertSame('5.85 m', ExtraFields::numberText('5.85', $d, ['prefix' => '', 'suffix' => ' m ']));
    $this->assertSame('195', ExtraFields::numberText('195.00', ['scale' => '0', 'prefix_suffix' => 0], ['suffix' => ' m']));
    $this->assertSame('1 item', ExtraFields::numberText('1', ['scale' => 0, 'prefix_suffix' => 1], ['suffix' => ' item| items']));
    $this->assertSame('3 items', ExtraFields::numberText('3', ['scale' => 0, 'prefix_suffix' => 1], ['suffix' => ' item| items']));
    $this->assertSame('', ExtraFields::numberText('', $d, []));
    $this->assertSame('0.95 m', ExtraFields::numberText('0.95', $d, ['suffix' => ' m <p>']));
  }

  /**
   * Field groups set the field order, and a fieldset's label heads it.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ExtraFields::groupKeys
   */
  public function testGroupKeys(): void {
    $groups = [
      'group_basic' => ['label' => 'Basic Information', 'weight' => 1, 'children' => ['body', 'field_tree_id'], 'format' => 'fieldset'],
      'group_data' => ['label' => 'Collected Data', 'weight' => 3, 'children' => ['field_height', 'group_inner'], 'format' => 'fieldset'],
      'group_inner' => ['label' => 'Inner', 'weight' => 2, 'children' => ['field_dbh'], 'format' => 'fieldset'],
      'group_bark' => ['label' => 'Bark', 'weight' => 4, 'children' => ['field_bark'], 'format' => 'div'],
    ];
    $k = ExtraFields::groupKeys($groups, ['field_tree_id' => 2, 'field_height' => 9, 'field_dbh' => 1, 'field_bark' => 0]);
    // The body's group has no heading: its fields follow the page text.
    $this->assertSame(['key' => [1, 2], 'heading' => ''], $k['field_tree_id']);
    $this->assertSame(['key' => [3, 9], 'heading' => 'Collected Data'], $k['field_height']);
    // Nested: the outer group's weight first, under the outer heading.
    $this->assertSame(['key' => [3, 2, 1], 'heading' => 'Collected Data'], $k['field_dbh']);
    // Only a fieldset shows its label.
    $this->assertSame('', $k['field_bark']['heading']);
    $this->assertArrayNotHasKey('group_inner', $k);
    $this->assertArrayNotHasKey('field_none', $k);
  }

}
