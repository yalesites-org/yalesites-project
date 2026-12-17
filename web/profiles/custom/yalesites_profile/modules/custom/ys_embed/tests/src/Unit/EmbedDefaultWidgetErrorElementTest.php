<?php

namespace Drupal\Tests\ys_embed\Unit;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\ys_embed\Plugin\EmbedSourceManager;
use Drupal\ys_embed\Plugin\Field\FieldWidget\EmbedDefaultWidget;
use Drupal\Core\Field\FieldDefinitionInterface;
use Symfony\Component\Validator\ConstraintViolationInterface;

/**
 * Tests the embed widget pins a validation error on one input.
 *
 * See yalesites-org/YaleSites-Internal#2416.
 *
 * @coversDefaultClass \Drupal\ys_embed\Plugin\Field\FieldWidget\EmbedDefaultWidget
 *
 * @group ys_embed
 * @group yalesites
 */
class EmbedDefaultWidgetErrorElementTest extends UnitTestCase {

  /**
   * The error lands on the property the violation names, default the code.
   *
   * @covers ::errorElement
   *
   * @dataProvider pathProvider
   */
  public function testErrorElement(string $path, string $expected): void {
    $widget = new EmbedDefaultWidget(
      'embed_default',
      [],
      $this->createMock(FieldDefinitionInterface::class),
      [],
      [],
      $this->createMock(EmbedSourceManager::class),
    );
    $violation = $this->createMock(ConstraintViolationInterface::class);
    $violation->method('getPropertyPath')->willReturn($path);
    $element = ['title' => ['#id' => 'title'], 'input' => ['#id' => 'input']];
    $result = $widget->errorElement($element, $violation, [], $this->createMock(FormStateInterface::class));
    $this->assertSame($expected, $result['#id']);
  }

  /**
   * Violation paths.
   */
  public static function pathProvider(): array {
    return [
      'item level, input' => ['0.input', 'input'],
      'item level, title' => ['0.title', 'title'],
      'no property' => ['0', 'input'],
    ];
  }

}
