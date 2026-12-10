<?php

declare(strict_types=1);

namespace Drupal\Tests\metsis_drupal\Unit;

use Drupal\search_api\IndexInterface;
use Drupal\search_api\Query\QueryInterface;
use Drupal\search_api\ServerInterface;
use Drupal\search_api_autocomplete\SearchInterface;
use Drupal\search_api_autocomplete\Suggestion\SuggestionInterface;
use Drupal\search_api_solr\SolrBackendInterface;
use Drupal\search_api_solr_autocomplete\Plugin\search_api_autocomplete\suggester\Terms;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Solr Terms suggester against supported autocomplete releases.
 */
#[RunTestsInSeparateProcesses]
final class SolrAutocompleteCompatibilityTest extends UnitTestCase {

  /**
   * Tests an unavailable backend returns no suggestions.
   */
  public function testMissingBackend(): void {
    $index = $this->createMock(IndexInterface::class);
    $index->method('hasValidServer')->willReturn(FALSE);
    $search = $this->createMock(SearchInterface::class);
    $search->method('getIndex')->willReturn($index);
    $suggester = new Terms(['#search' => $search], 'search_api_solr_terms', []);

    self::assertSame([], $suggester->getAutocompleteSuggestions($this->createMock(QueryInterface::class), 'wea', 'wea'));
  }

  /**
   * Tests configured fields and backend suggestions are preserved.
   */
  public function testBackendSuggestions(): void {
    $query = $this->createMock(QueryInterface::class);
    $query->expects(self::once())->method('setFulltextFields')->with(['title']);
    $search = $this->createMock(SearchInterface::class);
    $suggestion = $this->createMock(SuggestionInterface::class);
    $backend = $this->createMock(SolrBackendInterface::class);
    $backend->expects(self::once())
      ->method('getAutocompleteSuggestions')
      ->with($query, $search, 'wea', 'wea')
      ->willReturn([$suggestion]);
    $server = $this->createMock(ServerInterface::class);
    $server->method('getBackend')->willReturn($backend);
    $server->method('supportsFeature')->with('search_api_autocomplete')->willReturn(TRUE);
    $index = $this->createMock(IndexInterface::class);
    $index->method('hasValidServer')->willReturn(TRUE);
    $index->method('getServerInstance')->willReturn($server);
    $search->method('getIndex')->willReturn($index);
    $suggester = new Terms(['#search' => $search, 'fields' => ['title']], 'search_api_solr_terms', []);

    self::assertSame([$suggestion], $suggester->getAutocompleteSuggestions($query, 'wea', 'wea'));
  }

}
