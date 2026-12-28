<?php

declare(strict_types=1);

namespace Drupal\Tests\metsis_drupal\Unit\Plugin\views\row;

use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\GeneratedUrl;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\metsis_drupal\Hook\MetsisThemeHooks;
use Drupal\metsis_drupal\Service\MetVocabServiceInterface;
use Drupal\metsis_drupal\Plugin\views\row\MetsisSearchRow;
use Drupal\search_api\IndexInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Tests METSIS search result row rendering.
 */
#[CoversClass(MetsisSearchRow::class)]
#[Group('metsis_drupal')]
final class MetsisSearchRowTest extends TestCase {

  /**
   * Tests the opt-in setting is available and saved by the row options form.
   */
  public function testRelatedCollectionOption(): void {
    $row = (new \ReflectionClass(MetsisSearchRow::class))->newInstanceWithoutConstructor();
    $translation = $this->createMock(TranslationInterface::class);
    $translation->method('translateString')->willReturnCallback(static fn ($markup): string => $markup->getUntranslatedString());
    $row->setStringTranslation($translation);
    $index = $this->createMock(IndexInterface::class);
    $index->method('getDatasources')->willReturn([]);
    (new \ReflectionProperty($row, 'index'))->setValue($row, $index);
    $defaults = (new \ReflectionMethod($row, 'defineOptions'))->invoke($row);
    self::assertFalse($defaults['show_related_collection']['default']);
    $row->options = array_map(static fn (array $definition) => $definition['default'] ?? NULL, $defaults);
    $form = ['#parents' => ['row_options']];
    $state = new FormState();
    $row->buildOptionsForm($form, $state);
    self::assertFalse($form['show_related_collection']['#default_value']);
    $state->setValues(['row_options' => ['show_related_collection' => '1']]);
    $row->submitOptionsForm($form, $state);
    self::assertSame('1', $state->getValue(['row_options', 'show_related_collection']));
    $form = ['#parents' => ['row_options']];
    $row->buildOptionsForm($form, $state);
    self::assertTrue($form['show_related_collection']['#default_value']);
    $state->setValues(['row_options' => ['show_related_collection' => '0']]);
    $row->submitOptionsForm($form, $state);
    self::assertSame('0', $state->getValue(['row_options', 'show_related_collection']));
  }

  /**
   * Tests the actual default Twig row with and without parent metadata.
   */
  public function testRelatedCollectionRendering(): void {
    $twig = new Environment(new ArrayLoader(), ['autoescape' => 'html']);
    $twig->addFilter(new TwigFilter('t', static fn (string $text): string => $text));
    $twig->addFunction(new TwigFunction('attach_library', static fn (string $library): string => ''));
    $twig->addFunction(new TwigFunction('icon', static fn (): string => ''));
    $template = $twig->createTemplate(file_get_contents(dirname(__DIR__, 6) . '/templates/rows/metsis-search-row-default.html.twig'));
    $fields = [
      'id' => 'child',
      'metadata_identifier' => 'child',
      'title' => 'Child dataset',
      'parent_metadata' => ['title' => 'Parent & collection', 'metadata_identifier' => 'parent-id'],
    ];
    foreach ([[], ['show_related_collection' => FALSE]] as $options) {
      $html = $template->render(['fields' => $fields, 'options' => $options]);
      self::assertStringNotContainsString('Related collection', $html);
    }
    $html = $template->render(['fields' => $fields, 'options' => ['show_related_collection' => TRUE]]);
    self::assertStringContainsString('Related collection', $html);
    self::assertStringContainsString('Parent &amp; collection', $html);
    self::assertStringContainsString('(parent-id)', $html);
    unset($fields['parent_metadata']);
    $html = $template->render(['fields' => $fields, 'options' => ['show_related_collection' => TRUE]]);
    self::assertStringNotContainsString('Related collection', $html);
  }

  /**
   * Tests named custom row validation and compatibility template fallback.
   */
  public function testCustomStyleValidationAndFallback(): void {
    $row = (new \ReflectionClass(MetsisSearchRow::class))->newInstanceWithoutConstructor();
    $translation = $this->createMock(TranslationInterface::class);
    $translation->method('translateString')->willReturnCallback(static fn ($markup): string => $markup->getUntranslatedString());
    $row->setStringTranslation($translation);
    $form = [
      'custom_style_name' => ['#parents' => ['custom_style_name']],
      'view_modes' => ['#parents' => ['view_modes']],
    ];
    $state = (new FormState())->setValues([
      'style' => 'custom',
      'custom_style_name' => '../invalid',
      'view_modes' => [],
    ]);
    $row->validateOptionsForm($form, $state);
    self::assertArrayHasKey('custom_style_name', $state->getErrors());
    $state = (new FormState())->setValues([
      'style' => 'custom',
      'custom_style_name' => 'my_dataset',
      'view_modes' => [],
    ]);
    $row->validateOptionsForm($form, $state);
    self::assertSame([], $state->getErrors());
    $hooks = new MetsisThemeHooks($this->createMock(MetVocabServiceInterface::class));
    self::assertSame('rows/metsis-search-row-default', $hooks->themeHook()['metsis_search_row_custom']['template']);
    self::assertFalse($row::styleNameExists('my_dataset'));
  }

  /**
   * Tests data-access buttons hide resource URLs and announce file details.
   */
  #[Test]
  public function testDataAccessButtonsHideUrlsAndHaveAccessibleLabels(): void {
    $generator = $this->createMock(UrlGeneratorInterface::class);
    $generator->method('generateFromRoute')
      ->willReturnCallback(static function (string $route, array $parameters): GeneratedUrl {
        return (new GeneratedUrl())->setGeneratedUrl('/metsis/data-access/htmx/' . implode('/', $parameters));
      });
    $container = new ContainerBuilder();
    $container->set('url_generator', $generator);
    \Drupal::setContainer($container);

    $row = (new \ReflectionClass(MetsisSearchRow::class))->newInstanceWithoutConstructor();
    $translation = $this->createMock(TranslationInterface::class);
    $translation->method('translateString')
      ->willReturnCallback(static fn ($markup): string => $markup->getUntranslatedString());
    $row->setStringTranslation($translation);

    /** @var array<string, mixed> $operations */
    $operations = [];
    $method = new \ReflectionMethod(MetsisSearchRow::class, 'buildDataAccessOptions');
    $method->invokeArgs($row, [
      &$operations,
      [
        'id' => 'dataset-1',
        'data_access_json' => [
          [
            'type' => 'HTTP',
            'resource' => 'https://example.test/files/data.nc?download=1',
            'description' => 'Direct access to the full data file.',
          ],
          [
            'type' => 'OPeNDAP',
            'resource' => 'https://example.test/thredds/dodsC/data',
          ],
          [
            'type' => 'HTTP',
            'resource' => 'https://nbstds.example/files/archive.zip?download=1',
          ],
          [
            'type' => 'OGC WMS',
            'resource' => 'https://example.test/wms?version=1.3.0',
            'description' => 'https://example.test/wms?version=1.3.0',
          ],
        ],
      ],
      'row-1',
    ]);

    $netcdf_link = $operations['data_access_popover']['item_0']['#slots']['button'];
    self::assertSame('button', $netcdf_link['#type']);
    self::assertFalse($netcdf_link['#submit_button']);
    self::assertSame('Direct HTTP download (NetCDF file)', (string) $netcdf_link['#value']);
    self::assertArrayNotHasKey('aria-label', $netcdf_link['#attributes']);
    self::assertSame('Direct access to the full data file.', $netcdf_link['#attributes']['title']);
    self::assertArrayNotHasKey('#url', $netcdf_link);
    self::assertArrayNotHasKey('data-metsis-new-tab', $netcdf_link['#attributes']);
    self::assertSame(
      '/metsis/data-access/htmx/dataset-1/0/' . hash('sha256', 'https://example.test/files/data.nc?download=1'),
      (string) $netcdf_link['#attributes']['data-hx-get'],
    );

    $opendap_link = $operations['data_access_popover']['item_1']['#slots']['button'];
    self::assertSame(
      'OPeNDAP access (opens in a new tab)',
      (string) $opendap_link['#value'],
    );
    self::assertSame('true', $opendap_link['#attributes']['data-metsis-new-tab']);
    self::assertSame(
      '/metsis/data-access/htmx/dataset-1/1/' . hash('sha256', 'https://example.test/thredds/dodsC/data.html'),
      (string) $opendap_link['#attributes']['data-hx-get'],
    );

    $zip_link = $operations['data_access_popover']['item_2']['#slots']['button'];
    self::assertSame(
      'Direct HTTP download (ZIP archive, SAFE)',
      (string) $zip_link['#value'],
    );
    $wms_button = $operations['data_access_popover']['item_3']['#slots']['button'];
    self::assertSame('true', $wms_button['#attributes']['data-metsis-new-tab']);
    self::assertArrayNotHasKey('title', $wms_button['#attributes']);
    self::assertSame(
      '/metsis/data-access/htmx/dataset-1/3/' . hash('sha256', 'https://example.test/wms?version=1.3.0&service=WMS&request=GetCapabilities'),
      (string) $wms_button['#attributes']['data-hx-get'],
    );
    \Drupal::unsetContainer();
  }

  /**
   * Tests nested component settings are flattened into the saved options.
   */
  #[Test]
  public function testSubmitOptionsFormFlattensComponentSettings(): void {
    $row = (new \ReflectionClass(MetsisSearchRow::class))->newInstanceWithoutConstructor();
    $row->options = ['show_operations' => TRUE, 'style' => 'default'];
    $form = ['#parents' => ['row_options']];
    $state = (new FormState())->setValues([
      'row_options' => [
        'show_operations' => '1',
        'style' => 'nbs',
        'custom_style_name' => '',
        'component_settings' => [
          'shared_icons' => ['component_icon_width' => '4'],
          'thumbnail' => ['thumbnail_link_to_wms' => '1'],
          'doi_component' => [
            'doi_show_identifier' => '1',
            'doi_icon_size' => '32',
            'doi_logo_color' => '0',
          ],
          'temporal_extent_component' => [
            'temporal_extent_short_notation' => '1',
            'temporal_extent_compact_labels' => '0',
            'temporal_extent_add_icon' => '0',
            'temporal_extent_icon_id' => ' ',
          ],
        ],
      ],
    ]);
    $row->submitOptionsForm($form, $state);
    $saved = $state->getValue('row_options');

    self::assertArrayNotHasKey('component_settings', $saved);
    self::assertSame('nbs', $saved['style']);
    self::assertSame(16, $saved['component_icon_width']);
    self::assertTrue($saved['thumbnail_link_to_wms']);
    self::assertTrue($saved['doi_show_identifier']);
    self::assertSame(32, $saved['doi_icon_size']);
    self::assertFalse($saved['doi_logo_color']);
    self::assertTrue($saved['temporal_extent_short_notation']);
    self::assertFalse($saved['temporal_extent_compact_labels']);
    self::assertFalse($saved['temporal_extent_add_icon']);
    self::assertSame('date-time', $saved['temporal_extent_icon_id']);
    // The flattened values are also merged into the plugin options.
    self::assertSame($saved, array_intersect_key($row->options, $saved));
  }

}
