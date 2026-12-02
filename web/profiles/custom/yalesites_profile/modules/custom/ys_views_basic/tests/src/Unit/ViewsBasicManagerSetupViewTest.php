<?php

namespace Drupal\Tests\ys_views_basic\Unit;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Entity\EntityDisplayRepository;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\ys_views_basic\Traits\ViewsAjaxArgumentsTrait;
use Drupal\taxonomy\TermStorageInterface;
use Drupal\views\Plugin\views\display\DisplayPluginBase;
use Drupal\views\ViewExecutable;
use Drupal\views\ViewExecutableFactory;
use Drupal\ys_views_basic\Service\ExposedTaxonomyFilterOptions;
use Drupal\ys_views_basic\ViewsBasicManager;

/**
 * Unit tests for ViewsBasicManager::setupView() and getView().
 *
 * Drives setupView() against a mock view and checks the contextual
 * arguments and display options it sets from the stored JSON parameters.
 *
 * SetupView() keeps a function-static re-entry flag. Every path exercised
 * here either returns before setting it or resets it at the end, so the
 * tests do not depend on run order and need no process isolation.
 *
 * @coversDefaultClass \Drupal\ys_views_basic\ViewsBasicManager
 * @group ys_views_basic
 * @group yalesites
 */
class ViewsBasicManagerSetupViewTest extends UnitTestCase {

  use ViewsAjaxArgumentsTrait;

  /**
   * The manager under test.
   *
   * @var \Drupal\ys_views_basic\ViewsBasicManager
   */
  protected $manager;

  /**
   * Display options passed to setOption(), keyed by option name.
   *
   * @var array
   */
  protected $displayOptions = [];

  /**
   * Arguments passed to the view's setArguments(), or NULL if never called.
   *
   * @var array|null
   */
  protected $viewArgs;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getStorage')
      ->willReturn($this->createMock(TermStorageInterface::class));

    $this->manager = new ViewsBasicManager(
      $entityTypeManager,
      $this->createMock(EntityDisplayRepository::class),
      $this->createMock(RouteMatchInterface::class),
      $this->createMock(CacheTagsInvalidatorInterface::class),
      $this->createMock(ViewExecutableFactory::class),
      $this->createMock(ExposedTaxonomyFilterOptions::class),
    );
  }

  /**
   * Builds a mock view that records the options and arguments it receives.
   *
   * @return \Drupal\views\ViewExecutable|\PHPUnit\Framework\MockObject\MockObject
   *   The mock view.
   */
  protected function createView() {
    $this->displayOptions = [];
    $this->viewArgs = NULL;

    $display = $this->createMock(DisplayPluginBase::class);
    $display->method('getOption')->willReturn([]);
    $display->method('setOption')->willReturnCallback(function ($option, $value) {
      $this->displayOptions[$option] = $value;
    });

    $view = $this->createMock(ViewExecutable::class);
    $view->method('getDisplay')->willReturn($display);
    $view->method('setArguments')->willReturnCallback(function (array $args) {
      $this->viewArgs = $args;
    });
    $view->method('preview')->willReturn(['#rows' => []]);

    return $view;
  }

  /**
   * Runs setupView() with the given parameters.
   *
   * @param array $params
   *   The parameters, JSON encoded before being passed in.
   *
   * @return array
   *   [0] => the view variable after the call, [1] => the original mock.
   */
  protected function runSetupView(array $params): array {
    $mock = $this->createView();
    $view = $mock;
    $this->manager->setupView($view, json_encode($params));
    return [$view, $mock];
  }

  /**
   * An absent sort and an unlisted view mode are replaced by the defaults.
   *
   * An unlisted sort is refused outright instead (#1161, see
   * testUnlistedSortRendersNothing()).
   *
   * @covers ::setupView
   */
  public function testMissingSortAndUnknownViewModeUseTypeDefaults() {
    $this->runSetupView([
      'filters' => ['types' => ['post']],
      'view_mode' => 'nope',
    ]);

    $this->assertSame('post', $this->viewArgs['type']);
    $this->assertSame('field_publish_date:DESC', $this->viewArgs['sort']);
    $this->assertSame('card', $this->viewArgs['view']);
  }

  /**
   * A listed sort and view mode are passed through unchanged.
   *
   * @covers ::setupView
   */
  public function testListedSortAndViewModePassThrough() {
    $this->runSetupView([
      'filters' => ['types' => ['page']],
      'sort_by' => 'title:DESC',
      'view_mode' => 'condensed',
    ]);

    $this->assertSame('title:DESC', $this->viewArgs['sort']);
    $this->assertSame('condensed', $this->viewArgs['view']);
  }

  /**
   * Limit and offset are passed as non-negative integers.
   *
   * @covers ::setupView
   */
  public function testLimitAndOffsetAreNonNegativeIntegers() {
    $this->runSetupView([
      'filters' => ['types' => ['post']],
      'limit' => '5',
      'offset' => -3,
    ]);

    $this->assertSame(5, $this->viewArgs['items']);
    $this->assertSame(0, $this->viewArgs['offset']);
  }

  /**
   * An events view takes its sort direction from a listed sort.
   *
   * @covers ::setupView
   */
  public function testEventSortDirectionComesFromListedSort() {
    $this->runSetupView([
      'filters' => ['types' => ['event']],
      'sort_by' => 'field_event_date:ASC',
    ]);

    $this->assertSame('ASC', $this->displayOptions['sorts'][0]['order']);
    $this->assertSame('field_event_date:ASC', $this->viewArgs['sort']);
    // The display gets the event sorts, node ID tie-break included (#1969).
    $this->assertSame(ViewsBasicManager::eventSorts('ASC', FALSE), $this->displayOptions['sorts']);
  }

  /**
   * An events view with no sort uses the default, soonest first (#1864).
   *
   * @covers ::setupView
   */
  public function testEventWithoutSortUsesDefaultDirection() {
    $this->runSetupView([
      'filters' => ['types' => ['event']],
    ]);

    $this->assertSame('ASC', $this->displayOptions['sorts'][0]['order']);
    $this->assertSame('field_event_date:ASC', $this->viewArgs['sort']);
  }

  /**
   * A sort no content type offers is refused, so the listing renders nothing.
   *
   * The sort reaches the query as an ORDER BY expression, and on the
   * views/ajax path it comes from the browser (#1161).
   *
   * @covers ::setupView
   */
  public function testUnlistedSortRendersNothing() {
    foreach (['(1):ASC', 'field_event_date:SIDEWAYS'] as $sort) {
      [$view] = $this->runSetupView([
        'filters' => ['types' => ['event']],
        'sort_by' => $sort,
      ]);
      $this->assertNull($this->viewArgs, $sort);
      $this->assertSame([], $view, $sort);
    }
  }

  /**
   * With no known content type the view is marked failed and not run.
   *
   * @covers ::setupView
   */
  public function testUnknownTypeRendersNothing() {
    $mock = $this->createView();
    $mock->expects($this->never())->method('setArguments');
    $mock->expects($this->never())->method('execute');
    $view = $mock;

    $this->manager->setupView($view, json_encode(['filters' => ['types' => ['bogus']]]));

    $this->assertSame([], $view);
    $this->assertTrue($mock->build_info['fail']);
    $this->assertTrue($mock->executed);

    // A later call with valid parameters still runs normally.
    $this->runSetupView(['filters' => ['types' => ['page']]]);
    $this->assertSame('title:ASC', $this->viewArgs['sort']);
  }

  /**
   * A slash in a label survives a visitor's search or page change.
   *
   * Core joins the view arguments with "/" for the browser and splits them
   * on "/" again on the views/ajax request, where
   * ys_views_basic_views_pre_view() rebuilds the listing from them. A slash
   * in the stored JSON split it, so decodeParams() refused what it got and
   * the listing rendered nothing (YaleSites-Internal#2086).
   *
   * @covers ::configureView
   */
  public function testSlashInLabelSurvivesAjaxRequest() {
    $stored = json_encode([
      'filters' => ['types' => ['post']],
      'exposed_filter_options' => [
        'show_search_filter' => 'show_search_filter',
        'show_category_filter' => 'show_category_filter',
      ],
      'category_filter_label' => 'K-12/Higher Ed',
      'pinned_to_top' => 1,
      'pin_label' => 'News/Events',
      'display' => 'pager',
      'limit' => 2,
    ]);

    // The page load.
    $this->manager->configureView($this->createView(), $stored, 'block-uuid', TRUE);
    $received = self::sendThroughViewsAjax($this->viewArgs);
    $this->assertCount(count($this->viewArgs), $received, 'No argument was split on its way through views/ajax.');

    // The search or pager request, as ys_views_basic_views_pre_view() runs it.
    $params = $received[ViewsBasicManager::viewArgumentIndex('original_settings')];
    $this->assertNotNull(ViewsBasicManager::decodeParams($params));
    $context = ViewsBasicManager::incomingDisplayContext($received);
    $display = $this->manager->configureView(
      $this->createView(),
      $params,
      $context['block_uuid'],
      $context['block_has_heading'],
      $context['host_nid'],
      ViewsBasicManager::listingKeyFromArgs($received),
    );

    $this->assertSame('News/Events', $display['pin']['pin_label']);
    $this->assertSame('K-12/Higher Ed', $this->displayOptions['filters']['field_category_target_id']['expose']['label'] ?? NULL);
    // The next page or search after that.
    $this->assertSame($received, self::sendThroughViewsAjax($this->viewArgs));
  }

  /**
   * Parameters that are not valid JSON render nothing.
   *
   * @covers ::setupView
   */
  public function testInvalidJsonRendersNothing() {
    $mock = $this->createView();
    $mock->expects($this->never())->method('execute');
    $view = $mock;

    $this->manager->setupView($view, 'not json');

    $this->assertSame([], $view);
  }

  /**
   * Provides stored parameters with no usable content type.
   *
   * @return array
   *   Test cases keyed by description.
   */
  public static function noKnownTypeProvider(): array {
    return [
      'invalid json' => ['not json'],
      'missing filters' => ['{}'],
      'types not an array' => ['{"filters":{"types":"post"}}'],
      'unknown type' => ['{"filters":{"types":["bogus"]}}'],
      'empty string' => [''],
    ];
  }

  /**
   * GetView() returns NULL when no type is known.
   *
   * Valid parameters are not covered here: initView() loads the view through
   * the Views static service, which needs a container and database.
   *
   * @dataProvider noKnownTypeProvider
   * @covers ::getView
   */
  public function testGetViewWithNoKnownTypeReturnsNull($params) {
    $this->assertNull($this->manager->getView('rendered', $params));
    // The re-entry flag was not left set: a second call still returns NULL.
    $this->assertNull($this->manager->getView('rendered', $params));
  }

}
