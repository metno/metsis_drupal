<?php

declare(strict_types=1);

namespace Drupal\metsis_drupal\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\metsis_drupal\Service\SolrDocumentLoader;
use Drupal\metsis_drupal\Utility\DataAccess;
use Drupal\metsis_drupal\Utility\MetsisSolrUtilities;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Resolves data-access destinations for HTMX requests.
 */
final class DataAccessController extends ControllerBase {

  /**
   * Constructs the controller.
   */
  public function __construct(
    private readonly SolrDocumentLoader $documentLoader,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self($container->get('metsis_drupal.solr_document_loader'));
  }

  /**
   * Redirects to the matching current Solr data-access resource.
   */
  public function htmxRedirect(string $id, string $index, string $fingerprint): Response {
    if (!MetsisSolrUtilities::isValidIdentifier($id)) {
      throw new BadRequestHttpException('Invalid dataset identifier.');
    }

    $document = $this->documentLoader->loadDocumentById($id, ['data_access_json:[json]']);
    $rows = DataAccess::rows($document['data_access_json'] ?? []);
    $entry = $rows[(int) $index] ?? NULL;
    if ($entry === NULL || !is_string($entry['type'] ?? NULL)) {
      throw new NotFoundHttpException('Data access resource not found.');
    }

    $type = trim($entry['type']);
    $resource = DataAccess::resource($entry['resource'] ?? NULL);
    if ($type === '' || $resource === '') {
      throw new NotFoundHttpException('Data access resource not found.');
    }
    $destination = DataAccess::destination($type, $resource);
    if (!hash_equals(hash('sha256', $destination), $fingerprint)) {
      throw new NotFoundHttpException('Data access resource has changed.');
    }

    return new Response('', 200, [
      'HX-Redirect' => $destination,
      'Cache-Control' => 'no-store, private',
      'X-Robots-Tag' => 'noindex, nofollow, noarchive, nosnippet',
    ]);
  }

}
