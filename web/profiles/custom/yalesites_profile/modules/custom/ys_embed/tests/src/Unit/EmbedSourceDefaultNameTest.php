<?php

namespace Drupal\Tests\ys_embed\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldItemInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FieldTypePluginManagerInterface;
use Drupal\Core\TypedData\TypedDataInterface;
use Drupal\media\MediaInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\ys_embed\Plugin\EmbedSourceManager;
use Drupal\ys_embed\Plugin\media\Source\Embed;

/**
 * Tests that the Embed media source always returns a string default name.
 *
 * The name is the title, or an empty string so the name is filled from the
 * title at save instead of sticking as a fallback.
 *
 * A NULL name breaks Html::escape() on Drupal 11 and PHP 8.5, which made
 * adding a new embed from the Media Library dialog fail.
 *
 * @coversDefaultClass \Drupal\ys_embed\Plugin\media\Source\Embed
 *
 * @group yalesites
 * @group ys_embed
 */
class EmbedSourceDefaultNameTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $container = new ContainerBuilder();
    $container->set('string_translation', $this->getStringTranslationStub());
    \Drupal::setContainer($container);
  }

  /**
   * Builds the source plugin under test.
   */
  protected function source(): Embed {
    return new Embed(
      ['source_field' => 'field_media_embed'],
      'embed',
      ['id' => 'embed'],
      $this->createMock(EntityTypeManagerInterface::class),
      $this->createMock(EntityFieldManagerInterface::class),
      $this->createMock(ConfigFactoryInterface::class),
      $this->createMock(FieldTypePluginManagerInterface::class),
      $this->createMock(EmbedSourceManager::class),
    );
  }

  /**
   * Builds a media entity whose embed field holds the given title.
   */
  protected function media(bool $empty, mixed $title = NULL): MediaInterface {
    $property = $this->createMock(TypedDataInterface::class);
    $property->method('getValue')->willReturn($title);
    $item = $this->createMock(FieldItemInterface::class);
    $item->method('get')->with('title')->willReturn($property);
    $items = $this->createMock(FieldItemListInterface::class);
    $items->method('isEmpty')->willReturn($empty);
    $items->method('first')->willReturn($item);
    $media = $this->createMock(MediaInterface::class);
    $media->method('get')->with('field_media_embed')->willReturn($items);
    return $media;
  }

  /**
   * An empty source field yields an empty string, not NULL.
   *
   * @covers ::getMetadata
   * @covers ::getDefaultName
   */
  public function testEmptyFieldReturnsString(): void {
    $name = $this->source()->getMetadata($this->media(TRUE), 'default_name');
    $this->assertSame('', $name);
  }

  /**
   * A blank or NULL title yields an empty string, not NULL or a fallback name.
   *
   * @covers ::getDefaultName
   *
   * @dataProvider blankTitleProvider
   */
  public function testBlankTitleReturnsFallback(mixed $title): void {
    $name = $this->source()->getMetadata($this->media(FALSE, $title), 'default_name');
    $this->assertSame('', $name);
  }

  /**
   * Blank title values.
   */
  public static function blankTitleProvider(): array {
    return [[NULL], ['']];
  }

  /**
   * A real title is kept.
   *
   * @covers ::getDefaultName
   */
  public function testTitleIsKept(): void {
    $name = $this->source()->getMetadata($this->media(FALSE, 'My video'), 'default_name');
    $this->assertSame('My video', $name);
  }

}
