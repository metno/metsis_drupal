<?php

declare(strict_types=1);

namespace Drupal\Tests\metsis_drupal\Unit;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\metsis_drupal\Controller\DataAccessController;
use Drupal\metsis_drupal\Service\SolrConnectorProvider;
use Drupal\metsis_drupal\Service\SolrDocumentLoader;
use Drupal\metsis_drupal\Service\SolrQueryFactory;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;
use Solarium\QueryType\Select\Query\Query;
use Solarium\QueryType\Select\Result\Result;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Tests redirects resolve only the selected indexed resource.
 */
#[Group('metsis_drupal')]
final class DataAccessControllerTest extends UnitTestCase {

  /**
   * Tests direct, OPeNDAP and WMS destinations and stale selections.
   */
  public function testRedirectsAndRejectsChangedResources(): void {
    $controller = $this->controller([[
      ['type' => 'HTTP', 'resource' => 'https://example.test/a.nc?x=1'],
      ['type' => 'OPeNDAP', 'resource' => ['https://example.test/data?x=1#part']],
      ['type' => 'OGC WMS', 'resource' => 'https://example.test/wms?version=1.3.0#map'],
    ]]);
    $destinations = [
      'https://example.test/a.nc?x=1',
      'https://example.test/data.html?x=1#part',
      'https://example.test/wms?version=1.3.0&service=WMS&request=GetCapabilities#map',
    ];
    foreach ($destinations as $index => $destination) {
      $response = $controller->htmxRedirect('dataset-1', (string) $index, hash('sha256', $destination));
      self::assertSame(200, $response->getStatusCode());
      self::assertSame($destination, $response->headers->get('HX-Redirect'));
      self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
      self::assertSame('', $response->getContent());
    }

    $this->expectException(NotFoundHttpException::class);
    $controller->htmxRedirect('dataset-1', '0', hash('sha256', 'https://attacker.test/'));
  }

  /**
   * Tests missing, invalid, and unsupported resources are not redirected.
   */
  public function testMissingResource(): void {
    $controller = $this->controller([['type' => 'HTTP', 'resource' => 'file:///etc/passwd']]);
    $this->expectException(NotFoundHttpException::class);
    $controller->htmxRedirect('dataset-1', '0', hash('sha256', 'file:///etc/passwd'));
  }

  /**
   * Tests identifier validation happens before the Solr query.
   */
  public function testInvalidIdentifier(): void {
    $controller = $this->controller([]);
    $this->expectException(BadRequestHttpException::class);
    $controller->htmxRedirect('invalid" OR *:*', '0', str_repeat('a', 64));
  }

  /**
   * Creates a real document loader backed by a deterministic Solr result.
   */
  private function controller(array $rows): DataAccessController {
    $result = $this->createMock(Result::class);
    $result->method('getData')->willReturn(['response' => ['docs' => [['data_access_json' => $rows]]]]);
    $connector = new class($result) {

      public function __construct(private readonly Result $result) {}

      /**
       * Creates a select query.
       */
      public function getSelectQuery(): Query {
        return new Query();
      }

      /**
       * Returns the fixture result.
       */
      public function execute(Query $query): Result {
        return $this->result;
      }

    };
    $provider = new SolrConnectorProvider($this->createMock(EntityTypeManagerInterface::class));
    (new \ReflectionProperty(SolrConnectorProvider::class, 'connector'))->setValue($provider, $connector);
    return new DataAccessController(new SolrDocumentLoader(new SolrQueryFactory($provider), $provider));
  }

}
