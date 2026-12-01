<?php

declare(strict_types=1);

namespace Drupal\Tests\metsis_drupal\Unit;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Site\Settings;
use Drupal\metsis_drupal\EventSubscriber\SearchApiSolrSubscriber;
use Drupal\metsis_drupal\EventSubscriber\SolariumRequestTimingSubscriber;
use Drupal\metsis_drupal\Service\ConfigProvider;
use Drupal\metsis_drupal\Utility\MetsisHelper;
use Drupal\metsis_drupal\Utility\MetsisProfiling;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Query\QueryInterface;
use Drupal\search_api\Query\ResultSetInterface;
use Drupal\search_api_solr\Event\PostExtractResultsEvent;
use Drupal\search_api_solr\Event\PreQueryEvent;
use Drupal\Tests\UnitTestCase;
use Drupal\views\Plugin\views\cache\CachePluginBase;
use Drupal\views\ViewExecutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Solarium\Core\Client\Endpoint;
use Solarium\Core\Client\Request;
use Solarium\Core\Client\Response;
use Solarium\Core\Event\PostExecuteRequest;
use Solarium\Core\Event\PreExecuteRequest;
use Solarium\QueryType\Select\Query\Query;
use Solarium\QueryType\Select\Result\Result;

/**
 * Tests development-only timing and diagnostic logging across search layers.
 */
final class MetsisProfilingTest extends UnitTestCase {

  /**
   * Original DDEV environment variable.
   */
  private string|false $originalDdev;

  /**
   * Original Drupal settings singleton.
   */
  private ?Settings $originalSettings;

  /**
   * Original Views profiling globals.
   *
   * @var array<string, mixed>
   */
  private array $originalTimers = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->originalDdev = getenv('IS_DDEV_PROJECT');
    $this->originalSettings = (new \ReflectionProperty(Settings::class, 'instance'))->getValue();
    foreach (['pre_build', 'pre_execute', 'post_execute', 'pre_render'] as $phase) {
      $key = '_metsis_views_t_' . $phase;
      if (array_key_exists($key, $GLOBALS)) {
        $this->originalTimers[$key] = $GLOBALS[$key];
      }
      unset($GLOBALS[$key]);
    }
    require_once dirname(__DIR__, 3) . '/metsis_drupal.module';
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    putenv($this->originalDdev === FALSE ? 'IS_DDEV_PROJECT' : 'IS_DDEV_PROJECT=' . $this->originalDdev);
    (new \ReflectionProperty(Settings::class, 'instance'))->setValue(NULL, $this->originalSettings);
    foreach (['pre_build', 'pre_execute', 'post_execute', 'pre_render'] as $phase) {
      $key = '_metsis_views_t_' . $phase;
      unset($GLOBALS[$key]);
      if (array_key_exists($key, $this->originalTimers)) {
        $GLOBALS[$key] = $this->originalTimers[$key];
      }
    }
    \Drupal::unsetContainer();
    parent::tearDown();
  }

  /**
   * Tests explicit boolean parsing and strict development-setting matching.
   */
  #[DataProvider('environments')]
  public function testEnvironment(?string $ddev, ?string $environment, bool $enabled): void {
    putenv($ddev === NULL ? 'IS_DDEV_PROJECT' : 'IS_DDEV_PROJECT=' . $ddev);
    new Settings($environment === NULL ? [] : ['environment' => $environment]);
    self::assertSame($enabled, MetsisProfiling::isEnabled());
  }

  /**
   * Provides supported and invalid environment combinations.
   */
  public static function environments(): array {
    return [
      'unset' => [NULL, NULL, FALSE],
      'production' => [NULL, 'production', FALSE],
      'empty' => ['', NULL, FALSE],
      'false' => ['false', NULL, FALSE],
      'zero' => ['0', NULL, FALSE],
      'off' => ['off', NULL, FALSE],
      'no' => ['no', NULL, FALSE],
      'invalid' => ['not-a-boolean', NULL, FALSE],
      'true' => ['true', NULL, TRUE],
      'mixed case' => ['TrUe', 'production', TRUE],
      'one' => ['1', NULL, TRUE],
      'on' => ['on', NULL, TRUE],
      'yes' => ['yes', NULL, TRUE],
      'development only' => [NULL, 'development', TRUE],
      'false with development' => ['false', 'development', TRUE],
      'invalid with development' => ['invalid', 'development', TRUE],
      'both enabled' => ['true', 'development', TRUE],
      'strict setting' => ['false', 'Development', FALSE],
      'staging' => ['false', 'staging', FALSE],
    ];
  }

  /**
   * Tests timing state, logs, and response access at every profiling layer.
   */
  #[DataProvider('profilingModes')]
  public function testInstrumentation(string $ddev, string $environment, bool $enabled): void {
    putenv('IS_DDEV_PROJECT=' . $ddev);
    new Settings(['environment' => $environment]);
    $messages = [];
    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger->expects($enabled ? $this->exactly(5) : $this->never())
      ->method('debug')
      ->willReturnCallback(static function (string $message, array $context) use (&$messages): void {
        $messages[$message] = $context;
      });
    $factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $factory->method('get')->with('metsis_row_profiler')->willReturn($logger);
    $container = new ContainerBuilder();
    $container->set('logger.factory', $factory);
    \Drupal::setContainer($container);

    $view = $this->createMock(ViewExecutable::class);
    $view->method('id')->willReturn('metsis_search');
    $view->result = [];
    $output = [];
    metsis_drupal_views_pre_build($view);
    metsis_drupal_views_pre_execute($view);
    metsis_drupal_views_post_execute($view);
    metsis_drupal_views_pre_render($view);
    metsis_drupal_views_post_render($view, $output, $this->createMock(CachePluginBase::class));
    foreach (['pre_build', 'pre_execute', 'post_execute', 'pre_render'] as $phase) {
      self::assertSame($enabled, isset($GLOBALS['_metsis_views_t_' . $phase]));
    }

    $body = '{"responseHeader":{"QTime":7,"params":{"debugQuery":"false"}}}';
    $response = $this->createMock(Response::class);
    $response->expects($enabled ? $this->exactly(2) : $this->never())
      ->method('getBody')->willReturn($body);
    $response->expects($enabled ? $this->once() : $this->never())
      ->method('getHeaders')->willReturn(['content-type' => 'application/json']);
    $request = new Request();
    $request->setHandler('select');
    $endpoint = new Endpoint(['host' => 'localhost', 'core' => 'test']);
    $http = new SolariumRequestTimingSubscriber($factory);
    $http->preExecuteRequest(new PreExecuteRequest($request, $endpoint));
    $http_timers = new \ReflectionProperty($http, 'timers');
    self::assertCount($enabled ? 1 : 0, $http_timers->getValue($http));
    $http->postExecuteRequest(new PostExecuteRequest($request, $endpoint, $response));
    self::assertSame([], $http_timers->getValue($http));

    $subscriber = new SearchApiSolrSubscriber(
      new ConfigProvider($this->getConfigFactoryStub()),
      (new \ReflectionClass(MetsisHelper::class))->newInstanceWithoutConstructor(),
      $factory,
    );
    $index = $this->createMock(IndexInterface::class);
    $index->method('id')->willReturn('other');
    $query = $this->createMock(QueryInterface::class);
    $query->method('getIndex')->willReturn($index);
    $subscriber->preQuery(new PreQueryEvent($query, new Query()));
    $query_timers = new \ReflectionProperty($subscriber, 'queryTimers');
    self::assertCount($enabled ? 1 : 0, $query_timers->getValue($subscriber));
    $result = $this->createMock(Result::class);
    $result->expects($enabled ? $this->once() : $this->never())
      ->method('getResponse')->willReturn($response);
    $result->expects($enabled ? $this->once() : $this->never())
      ->method('getQueryTime')->willReturn(7);
    $result->expects($enabled ? $this->once() : $this->never())
      ->method('getNumFound')->willReturn(3);
    $subscriber->postExtractResults(new PostExtractResultsEvent(
      $this->createMock(ResultSetInterface::class), $query, $result,
    ));
    self::assertSame([], $query_timers->getValue($subscriber));

    if ($enabled) {
      $contexts = array_values($messages);
      self::assertSame('7', $contexts[3]['@qtime']);
      self::assertSame(strlen($body), $contexts[3]['@bytes']);
      self::assertSame(7.0, $contexts[4]['@qtime']);
      self::assertSame(3, $contexts[4]['@num']);
      self::assertSame('false', $contexts[4]['@dq']);
    }
  }

  /**
   * Provides production and each independent profiling opt-in.
   */
  public static function profilingModes(): array {
    return [
      'production' => ['false', 'production', FALSE],
      'DDEV' => ['true', 'production', TRUE],
      'development without DDEV' => ['false', 'development', TRUE],
    ];
  }

}
