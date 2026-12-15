<?php

declare(strict_types=1);

namespace Drupal\Tests\metsis_drupal\Kernel;

use Drupal\Core\PageCache\ChainRequestPolicy;
use Drupal\Core\PageCache\RequestPolicy\CommandLineOrUnsafeMethod;
use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\Core\PageCache\ResponsePolicyInterface;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\Core\Session\UserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\metsis_drupal\Controller\BokehPlotController;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as BackendRequest;
use GuzzleHttp\Psr7\Response as BackendResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Route;

/**
 * Tests plot response variation through HTMX rendering and Dynamic Page Cache.
 */
#[Group('metsis_drupal')]
final class BokehPlotCacheTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'dynamic_page_cache', 'search_api', 'search_api_solr',
    'leaflet', 'geofield', 'honeypot', 'metsis_drupal',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system']);
    $this->container->get('theme_installer')->install(['stark']);
    $this->config('system.theme')->set('default', 'stark')->save();
    $this->config('metsis_drupal.settings')
      ->set('bokeh_plot_service_url', 'https://example.com/plots')
      ->save();

    // Exercise HTTP caching in PHPUnit despite its CLI process.
    $http_policy = $this->createPartialMock(CommandLineOrUnsafeMethod::class, ['isCli']);
    $http_policy->method('isCli')->willReturn(FALSE);
    $this->container->set('dynamic_page_cache_request_policy', (new ChainRequestPolicy())->addPolicy($http_policy));
  }

  /**
   * Tests distinct query variants, repeat cache hits, and config invalidation.
   */
  #[DataProvider('userProvider')]
  public function testPlotCacheVariation(int $uid): void {
    $this->container->get('current_user')->setAccount(new UserSession(['uid' => $uid]));
    $client = $this->createMock(ClientInterface::class);
    $client->expects($this->exactly(4))->method('request')
      ->willReturnCallback(function (string $method, string $endpoint, array $options): BackendResponse {
        return new BackendResponse(200, [], '<div>' . $options['query']['url'] . ':' . $options['query']['feature_type'] . '</div>');
      });
    $this->container->set('http_client', $client);

    foreach ([
      ['https://example.com/a.nc', 'timeSeries', 'MISS'],
      ['https://example.com/b.nc', 'timeSeries', 'MISS'],
      ['https://example.com/a.nc', 'trajectory', 'MISS'],
      ['https://example.com/a.nc', 'timeSeries', 'HIT'],
      ['https://example.com/b.nc', 'timeSeries', 'HIT'],
    ] as [$url, $feature_type, $cache_status]) {
      $response = $this->getPlot(['url' => $url, 'feature_type' => $feature_type]);
      $this->assertSame($cache_status, $response->headers->get('X-Drupal-Dynamic-Cache'));
      $this->assertStringContainsString('<div>' . $url . ':' . $feature_type . '</div>', $response->getContent());
    }

    $this->config('metsis_drupal.settings')
      ->set('bokeh_plot_service_url', 'https://example.com/new-plots')
      ->save();
    $response = $this->getPlot(['url' => 'https://example.com/a.nc', 'feature_type' => 'timeSeries']);
    $this->assertSame('MISS', $response->headers->get('X-Drupal-Dynamic-Cache'));
  }

  /**
   * Provides anonymous and authenticated users.
   */
  public static function userProvider(): array {
    return [
      'anonymous' => [0],
      'authenticated' => [1],
    ];
  }

  /**
   * Tests errors cannot poison the cache or prevent a later successful plot.
   */
  public function testErrorsAreNotCached(): void {
    $client = $this->createMock(ClientInterface::class);
    $client->expects($this->exactly(2))->method('request')
      ->willReturnOnConsecutiveCalls(
        $this->throwException(new ConnectException('Unavailable', new BackendRequest('GET', 'https://example.com/plots'))),
        new BackendResponse(200, [], '<div>Recovered plot</div>'),
      );
    $this->container->set('http_client', $client);

    $missing = $this->getPlot([]);
    $this->assertStringContainsString('Missing required parameter: url', $missing->getContent());
    $this->assertSame('UNCACHEABLE (poor cacheability)', $missing->headers->get('X-Drupal-Dynamic-Cache'));

    $query = ['url' => 'https://example.com/a.nc', 'feature_type' => 'timeSeries'];
    $failed = $this->getPlot($query);
    $this->assertStringContainsString('Failed to fetch bokeh plot markup.', $failed->getContent());
    $this->assertSame('UNCACHEABLE (poor cacheability)', $failed->headers->get('X-Drupal-Dynamic-Cache'));

    $recovered = $this->getPlot($query);
    $this->assertSame('MISS', $recovered->headers->get('X-Drupal-Dynamic-Cache'));
    $this->assertStringContainsString('<div>Recovered plot</div>', $recovered->getContent());
  }

  /**
   * Runs the controller through real HTMX rendering and cache subscribers.
   *
   * @param array<string, string> $query
   *   Plot request query parameters.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   The generated or cached response.
   */
  private function getPlot(array $query): Response {
    $request = Request::create('/services/bokeh-plot/get', 'GET', $query);
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, 'metsis_drupal.bokeh_plot');
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, new Route(
      '/services/bokeh-plot/get',
      ['_title' => 'Bokeh Plot'],
      options: ['_htmx_route' => TRUE],
    ));
    $request->headers->set('HX-Request', 'true');
    $stack = $this->container->get('request_stack');
    $stack->push($request);
    $route_match = $this->container->get('current_route_match');
    $route_match->resetRouteMatch();
    $kernel = $this->container->get('http_kernel');
    $subscriber = $this->container->get('dynamic_page_cache_subscriber');
    $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);

    try {
      $subscriber->onRequest($event);
      if ($event->hasResponse()) {
        return $event->getResponse();
      }

      $kill_switch = new KillSwitch();
      $controller = new BokehPlotController(
        $this->container->get('metsis_drupal.bokeh_plot_service'),
        $kill_switch,
      );
      $build = $controller->getPlot($request);
      $response = $this->container->get('main_content_renderer.htmx')
        ->renderResponse($build, $request, $route_match);

      if (($build['#cache']['max-age'] ?? NULL) === 0) {
        // Internal Page Cache ignores render max-age; its policy must deny too.
        $this->assertSame(ResponsePolicyInterface::DENY, $kill_switch->check($response, $request));
      }
      $subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
      return $response;
    }
    finally {
      $stack->pop();
      $route_match->resetRouteMatch();
    }
  }

}
