<?php

declare(strict_types=1);

namespace Drupal\Tests\metsis_drupal\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Core\Utility\UpdateException;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the map-area migration preserves customized View headers.
 */
#[Group('metsis_drupal')]
final class MetsisMapUpdateTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'filter', 'views', 'search_api',
    'search_api_solr', 'leaflet', 'geofield', 'honeypot', 'metsis_drupal',
  ];

  /**
   * Tests extender activation, display inheritance, overrides, and schema.
   */
  public function testSidebarLayout(): void {
    \Drupal::moduleHandler()->loadInclude('metsis_drupal', 'install');
    $settings = $this->config('views.settings');
    $settings->set('display_extenders', ['existing' => 'existing'])->save();
    metsis_drupal_update_11003();
    metsis_drupal_update_11003();
    self::assertSame([
      'existing' => 'existing',
      0 => 'metsis_layout',
    ], $this->config('views.settings')->get('display_extenders'));
    // Do not instantiate the deliberately unknown extender used above.
    $settings->set('display_extenders', ['metsis_layout' => 'metsis_layout'])->save();
    $view = View::create([
      'id' => 'sidebar_test',
      'base_table' => 'search_api_index_metsis',
      'display' => [
        'default' => [
          'id' => 'default',
          'display_plugin' => 'default',
          'display_options' => ['metsis_sidebar_width' => '30em'],
        ],
        'page' => [
          'id' => 'page',
          'display_plugin' => 'page',
          'display_options' => [],
        ],
        'custom' => [
          'id' => 'custom',
          'display_plugin' => 'page',
          'display_options' => [
            'defaults' => ['metsis_sidebar_width' => FALSE],
            'metsis_sidebar_width' => '320px',
          ],
        ],
      ],
    ])->getExecutable();
    $view->setDisplay('page');
    self::assertSame('30em', $view->getDisplay()->getOption('metsis_sidebar_width'));
    self::assertSame(['metsis_sidebar_width'], $view->getDisplay()->defaultableSections('metsis_layout'));
    $view->setDisplay('custom');
    self::assertSame('320px', $view->getDisplay()->getOption('metsis_sidebar_width'));
    $definition = $this->container->get('config.typed')->getDefinition('views_display');
    self::assertSame('string', $definition['mapping']['metsis_sidebar_width']['type']);
  }

  /**
   * Tests migration defaults, inherited headers, and repeated execution.
   */
  public function testMapUpdate(): void {
    \Drupal::moduleHandler()->loadInclude('metsis_drupal', 'install');
    $custom_area = ['id' => 'custom', 'table' => 'views', 'field' => 'area', 'plugin_id' => 'text'];
    $existing_map = [
      'id' => 'existing',
      'table' => 'views',
      'field' => 'metsis_map',
      'plugin_id' => 'metsis_map',
      'map_height' => 750,
    ];
    $view = View::create([
      'id' => 'metsis_search',
      'label' => 'Search',
      'display' => [
        'default' => [
          'id' => 'default',
          'display_plugin' => 'default',
          'display_options' => ['header' => ['custom' => $custom_area]],
        ],
        'page' => ['id' => 'page', 'display_plugin' => 'page', 'display_options' => []],
        'custom' => [
          'id' => 'custom',
          'display_plugin' => 'page',
          'display_options' => [
            'defaults' => ['header' => FALSE],
            'header' => ['existing' => $existing_map],
          ],
        ],
      ],
    ]);
    $view->save();
    metsis_drupal_update_11002();
    $storage = \Drupal::entityTypeManager()->getStorage('view');
    $storage->resetCache();
    $displays = $storage->load('metsis_search')->get('display');
    self::assertSame(400, $displays['default']['display_options']['header']['metsis_map']['map_height']);
    self::assertSame('text', $displays['default']['display_options']['header']['custom']['plugin_id']);
    self::assertArrayNotHasKey('header', $displays['page']['display_options']);
    self::assertCount(1, $displays['custom']['display_options']['header']);
    self::assertSame(750, $displays['custom']['display_options']['header']['existing']['map_height']);
    metsis_drupal_update_11002();
    $storage->resetCache();
    self::assertSame($displays, $storage->load('metsis_search')->get('display'));
  }

  /**
   * Tests every explicit METSIS row is migrated without altering other rows.
   */
  public function testRelatedCollectionUpdate(): void {
    \Drupal::moduleHandler()->loadInclude('metsis_drupal', 'install');
    $row = ['type' => 'metsis_search_row', 'options' => ['style' => 'default']];
    $displays = [
      'default' => [
        'id' => 'default',
        'display_plugin' => 'default',
        'display_options' => ['row' => $row],
      ],
      'inherited' => [
        'id' => 'inherited',
        'display_plugin' => 'page',
        'display_options' => [],
      ],
      'override' => [
        'id' => 'override',
        'display_plugin' => 'page',
        'display_options' => ['defaults' => ['row' => FALSE], 'row' => $row],
      ],
      'enabled' => [
        'id' => 'enabled',
        'display_plugin' => 'page',
        'display_options' => [
          'row' => ['type' => 'metsis_search_row', 'options' => ['show_related_collection' => TRUE]],
        ],
      ],
      'other' => [
        'id' => 'other',
        'display_plugin' => 'page',
        'display_options' => ['row' => ['type' => 'fields', 'options' => []]],
      ],
    ];
    foreach (['related_collection_test', 'another_view'] as $id) {
      $this->config("views.view.$id")->set('id', $id)->set('display', $displays)->save();
    }

    metsis_drupal_update_11004();
    $expected = $displays;
    $expected['default']['display_options']['row']['options']['show_related_collection'] = FALSE;
    $expected['override']['display_options']['row']['options']['show_related_collection'] = FALSE;
    foreach (['related_collection_test', 'another_view'] as $id) {
      self::assertEquals($expected, $this->config("views.view.$id")->get('display'));
    }
    metsis_drupal_update_11004();
    self::assertEquals($expected, $this->config('views.view.related_collection_test')->get('display'));
  }

  /**
   * Tests removal of the obsolete processor and test View fields.
   */
  public function testLegacyGeoJsonUpdate(): void {
    \Drupal::moduleHandler()->loadInclude('metsis_drupal', 'install');
    self::assertNull($this->container->get('plugin.manager.search_api.processor')->getDefinition('solr_geojson_field_transformer', FALSE));
    metsis_drupal_update_11005();

    $processors = [
      'geojson_transformer' => ['weights' => ['postprocess_query' => 3]],
      'solr_geojson_field_transformer' => ['weights' => ['preprocess_query' => 0]],
    ];
    $index = [
      'id' => 'metsis',
      'processor_settings' => $processors,
      'field_settings' => ['geometry_geojson' => ['property_path' => 'geometry_geojson']],
    ];
    $this->config('search_api.index.metsis')->setData($index)->save();
    $this->config('search_api.index.another')->setData($index)->save();
    $other = ['id' => 'unaffected', 'processor_settings' => ['geojson_transformer' => []]];
    $this->config('search_api.index.unaffected')->setData($other)->save();

    $old = ['table' => 'search_api_index_metsis', 'field' => 'geospatial_bounds', 'plugin_id' => 'search_api'];
    $old_geojson = [
      'table' => 'search_api_index_metsis',
      'field' => 'metsis_drupal_geojson_field',
      'plugin_id' => 'search_api',
    ];
    $keep = ['table' => 'search_api_index_metsis', 'field' => 'bbox', 'plugin_id' => 'search_api'];
    $same_name_other_table = ['table' => 'other_table', 'field' => 'geospatial_bounds', 'plugin_id' => 'search_api'];
    $displays = [
      'default' => ['display_plugin' => 'default', 'display_options' => ['fields' => [
        'old' => $old,
        'geo' => $old_geojson,
        'bbox' => $keep,
        'other' => $same_name_other_table,
      ]]],
      'inherited' => ['display_plugin' => 'page', 'display_options' => []],
      'override' => [
        'display_plugin' => 'page',
        'display_options' => ['fields' => ['geo' => $old_geojson, 'bbox' => $keep]],
      ],
    ];
    $this->config('views.view.metsis_search_ajax')->set('display', $displays)->save();
    $this->config('views.view.other')->set('display', $displays)->save();

    metsis_drupal_update_11005();
    unset($index['processor_settings']['solr_geojson_field_transformer']);
    self::assertEquals($index, $this->config('search_api.index.metsis')->getRawData());
    self::assertEquals($index, $this->config('search_api.index.another')->getRawData());
    self::assertEquals($other, $this->config('search_api.index.unaffected')->getRawData());
    $expected = $displays;
    unset($expected['default']['display_options']['fields']['old'], $expected['default']['display_options']['fields']['geo'], $expected['override']['display_options']['fields']['geo']);
    self::assertSame($expected, $this->config('views.view.metsis_search_ajax')->get('display'));
    self::assertSame($displays, $this->config('views.view.other')->get('display'));
    metsis_drupal_update_11005();
    self::assertEquals($index, $this->config('search_api.index.metsis')->getRawData());
    self::assertSame($expected, $this->config('views.view.metsis_search_ajax')->get('display'));
  }

  /**
   * Tests configured legacy properties stop the update without changes.
   */
  public function testLegacyGeoJsonUpdateRejectsConfiguredField(): void {
    \Drupal::moduleHandler()->loadInclude('metsis_drupal', 'install');
    $index = [
      'processor_settings' => ['solr_geojson_field_transformer' => []],
      'field_settings' => ['alias' => ['property_path' => 'metsis_drupal_geojson_field']],
    ];
    $this->config('search_api.index.metsis')->setData($index)->save();
    try {
      metsis_drupal_update_11005();
      self::fail('A configured legacy field must stop the update.');
    }
    catch (UpdateException $exception) {
      self::assertStringContainsString('alias', $exception->getMessage());
      self::assertStringContainsString('search_api.index.metsis', $exception->getMessage());
    }
    self::assertEquals($index, $this->config('search_api.index.metsis')->getRawData());
  }

}
