<?php

namespace Drupal\Tests\ys_core\Unit;

use Drupal\block_content\BlockContentInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\ys_core\Plugin\Validation\Constraint\BlockItemCountConstraint;
use Drupal\ys_core\Plugin\Validation\Constraint\BlockItemCountConstraintValidator;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Violation\ConstraintViolationBuilderInterface;

/**
 * Tests the server-side item limits on Tabs, Quick Links and friends.
 *
 * @coversDefaultClass \Drupal\ys_core\Plugin\Validation\Constraint\BlockItemCountConstraintValidator
 * @group ys_core
 * @group yalesites
 */
class BlockItemCountConstraintValidatorTest extends UnitTestCase {

  /**
   * Builds a field item list holding the given items.
   */
  protected function list(array $items, ?array $entities = NULL): FieldItemListInterface {
    $list = $this->createMock(TestItemList::class);
    $list->method('getIterator')->willReturn(new \ArrayIterator($items));
    $list->method('count')->willReturn(count($items));
    $list->method('referencedEntities')->willReturn($entities ?? []);
    return $list;
  }

  /**
   * Builds a block of the given bundle with one field.
   */
  protected function block(string $bundle, string $field, FieldItemListInterface $list, ?string $layout = NULL): BlockContentInterface {
    $block = $this->createMock(BlockContentInterface::class);
    $block->method('bundle')->willReturn($bundle);
    $block->method('hasField')->willReturnCallback(fn($name) => $name === $field || ($layout !== NULL && $name === 'field_style_variation'));
    $layout_list = $this->createMock(TestItemList::class);
    $layout_list->method('getString')->willReturn((string) $layout);
    $block->method('get')->willReturnCallback(fn($name) => $name === 'field_style_variation' ? $layout_list : $list);
    return $block;
  }

  /**
   * Paths the last violations() run attached its messages to.
   *
   * @var string[]
   */
  protected array $paths = [];

  /**
   * Runs the validator and returns the violation messages.
   */
  protected function violations(BlockContentInterface $block): array {
    $messages = [];
    $this->paths = [];
    $context = $this->createMock(ExecutionContextInterface::class);
    $context->method('buildViolation')->willReturnCallback(function ($message) use (&$messages) {
      $messages[] = $message;
      $builder = $this->createMock(ConstraintViolationBuilderInterface::class);
      $builder->method('atPath')->willReturnCallback(function ($path) use ($builder) {
        $this->paths[] = $path;
        return $builder;
      });
      return $builder;
    });
    $validator = new BlockItemCountConstraintValidator();
    $validator->initialize($context);
    $validator->validate($block, new BlockItemCountConstraint());
    return $messages;
  }

  /**
   * Builds link items; an empty string is a blank "add another" row.
   */
  protected function links(array $uris): array {
    return array_map(fn($uri) => (object) ['uri' => $uri], $uris);
  }

  /**
   * Tabs allow 2 to 5.
   */
  public function testTabs(): void {
    $one = $this->block('tabs', 'field_tabs', $this->list([1]));
    $this->assertSame(['Number of tabs must be between 2 and 5. Number of tabs added: 1.'], $this->violations($one));
    // The error sits on the items field, not on the whole block.
    $this->assertSame(['field_tabs'], $this->paths);
    $this->assertSame([], $this->violations($this->block('tabs', 'field_tabs', $this->list([1, 2]))));
    $this->assertSame([], $this->violations($this->block('tabs', 'field_tabs', $this->list([1, 2, 3, 4, 5]))));
    $this->assertCount(1, $this->violations($this->block('tabs', 'field_tabs', $this->list([1, 2, 3, 4, 5, 6]))));
  }

  /**
   * Quick Links allow 3 to 9 filled links and ignore blank rows.
   */
  public function testQuickLinks(): void {
    $field = 'field_links';
    $make = fn(array $uris) => $this->block('quick_links', $field, $this->list($this->links($uris)));
    $this->assertSame(['Number of links must be between 3 and 9. Number of links added: 1.'], $this->violations($make(['a'])));
    $this->assertCount(1, $this->violations($make(['a', 'b', ''])));
    $this->assertSame([], $this->violations($make(['a', 'b', 'c', ''])));
    $this->assertCount(1, $this->violations($make(array_fill(0, 10, 'x'))));
  }

  /**
   * Gallery and Media Grid need 2 or more.
   */
  public function testGalleryAndMediaGrid(): void {
    $message = 'Number of gallery items must be 2 or more. Number of gallery items added: 1.';
    $this->assertSame([$message], $this->violations($this->block('gallery', 'field_gallery_items', $this->list([1]))));
    $this->assertSame([], $this->violations($this->block('gallery', 'field_gallery_items', $this->list(range(1, 30)))));
    $this->assertCount(1, $this->violations($this->block('media_grid', 'field_media_grid_items', $this->list([1]))));
    $this->assertSame([], $this->violations($this->block('media_grid', 'field_media_grid_items', $this->list([1, 2]))));
  }

  /**
   * Slideshow allows 24 images and Grid has no upper limit.
   */
  public function testGalleryLayoutLimits(): void {
    $make = fn(string $layout, int $count) => $this->block('gallery', 'field_gallery_items', $this->list(range(1, $count)), $layout);

    $this->assertSame([], $this->violations($make('slideshow', 24)), '24 images save on Slideshow.');
    $this->assertSame(
      ['Slideshow can show up to 24 images. This gallery has 25. Remove 1 image, or choose another layout.'],
      $this->violations($make('slideshow', 25))
    );
    $this->assertSame(
      ['Slideshow can show up to 24 images. This gallery has 27. Remove 3 images, or choose another layout.'],
      $this->violations($make('slideshow', 27))
    );
    // The error is shown on the Images field.
    $this->assertSame(['field_gallery_items'], $this->paths);
    $this->assertSame([], $this->violations($make('grid', 40)), 'Grid has no limit.');
    // The minimum of 2 still applies to every layout.
    $this->assertCount(1, $this->violations($make('slideshow', 1)));
    $this->assertCount(1, $this->violations($make('grid', 1)));
  }

  /**
   * Link Grid counts filled links across its lists, by its own rule.
   */
  public function testLinkGrid(): void {
    $paragraph = function (array $uris) {
      $p = $this->createMock(FieldableEntityInterface::class);
      $p->method('hasField')->willReturn(TRUE);
      $p->method('get')->willReturn($this->list($this->links($uris)));
      return $p;
    };
    $grid = fn(array $lists) => $this->block('link_grid', 'field_link_lists', $this->list($lists, $lists));
    $this->assertCount(1, $this->violations($grid([$paragraph(['a', 'b'])])));
    $this->assertSame([], $this->violations($grid([$paragraph(['a', 'b']), $paragraph(['c'])])));
  }

  /**
   * Other block types are left alone.
   */
  public function testOtherBundleIgnored(): void {
    $this->assertSame([], $this->violations($this->block('text', 'field_text', $this->list([]))));
  }

}

/**
 * Field item list stand-in that is both iterable and countable.
 */
abstract class TestItemList implements EntityReferenceFieldItemListInterface, \IteratorAggregate {

}
