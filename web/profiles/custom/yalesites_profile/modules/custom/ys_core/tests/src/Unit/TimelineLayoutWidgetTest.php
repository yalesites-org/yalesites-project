<?php

namespace Drupal\Tests\ys_core\Unit;

use Drupal\block_content\BlockContentInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\ys_core\TimelineLayoutWidget;

/**
 * Tests the help shown with the Timeline block's Layout setting.
 *
 * @coversDefaultClass \Drupal\ys_core\TimelineLayoutWidget
 * @group ys_core
 * @group yalesites
 */
class TimelineLayoutWidgetTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Casting translated text to a string asks the container for translation.
    $container = new ContainerBuilder();
    $container->set('string_translation', $this->getStringTranslationStub());
    \Drupal::setContainer($container);
  }

  /**
   * Runs the alter on a widget for the given bundle and field.
   */
  protected function alter(string $bundle, string $field, array $parents): array {
    $entity = $this->createMock(BlockContentInterface::class);
    $entity->method('getEntityTypeId')->willReturn('block_content');
    $entity->method('bundle')->willReturn($bundle);
    $items = $this->createMock(FieldItemListInterface::class);
    $items->method('getEntity')->willReturn($entity);
    $items->method('getName')->willReturn($field);
    $element = ['widget' => ['#type' => 'radios']];
    TimelineLayoutWidget::alter($element, ['items' => $items, 'form' => ['#parents' => $parents]]);
    return $element;
  }

  /**
   * Each layout choice says what it does.
   */
  public function testChoiceDescriptions(): void {
    $element = $this->alter('timeline', 'field_style_variation', []);
    $this->assertSame('Lists every event down the page with all details shown.', (string) $element['widget']['vertical']['#description']);
    $this->assertSame('Lists every event down the page with only the date and heading. Visitors open an event to read more.', (string) $element['widget']['collapsed']['#description']);
    $this->assertSame('Shows a few events at a time, with arrows to see the rest.', (string) $element['widget']['horizontal']['#description']);
  }

  /**
   * The narrow-screen note shows only while Horizontal is selected.
   *
   * @dataProvider formPlacements
   */
  public function testHorizontalNote(array $parents, string $name): void {
    $note = $this->alter('timeline', 'field_style_variation', $parents)['timeline_note'];
    $this->assertSame(['visible' => [':input[name="' . $name . '"]' => ['value' => 'horizontal']]], $note['#states']);
    $this->assertSame('On smaller screens and in narrow regions, the horizontal timeline displays as vertical.', (string) $note['text']['#markup']);
  }

  /**
   * The radios are named differently in Layout Builder and on the library form.
   */
  public static function formPlacements(): array {
    return [
      'library form' => [[], 'field_style_variation'],
      'Layout Builder' => [['settings', 'block_form'], 'settings[block_form][field_style_variation]'],
    ];
  }

  /**
   * Other blocks and fields are left alone.
   */
  public function testOtherWidgetsUntouched(): void {
    $untouched = ['widget' => ['#type' => 'radios']];
    $this->assertSame($untouched, $this->alter('pull_quote', 'field_style_variation', []));
    $this->assertSame($untouched, $this->alter('timeline', 'field_heading', []));
  }

}
