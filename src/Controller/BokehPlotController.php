<?php

declare(strict_types=1);

namespace Drupal\metsis_drupal\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\metsis_drupal\Service\BokehPlotService;
use Symfony\Component\HttpFoundation\Request;
use Drupal\metsis_drupal\LoggerTrait;

/**
 * Returns responses for METSIS Search routes.
 */
class BokehPlotController extends ControllerBase {
  use LoggerTrait;

  /**
   * The Bokeh plot service.
   *
   * @var \Drupal\metsis_drupal\Service\BokehPlotService
   */
  protected BokehPlotService $bokehPlotService;

  /**
   * TSPlotController constructor.
   */
  public function __construct(
    BokehPlotService $bokehPlotService,
    protected readonly KillSwitch $pageCacheKillSwitch,
  ) {
    $this->bokehPlotService = $bokehPlotService;
  }

  /**
   * {@inheritdoc}
   */
  public static function create($container) {
    return new static(
      $container->get('metsis_drupal.bokeh_plot_service'),
      $container->get('page_cache_kill_switch'),
    );
  }

  /**
   * HTMX endpoint for Bokeh plot rendering.
   *
   * Accepts 'url' and 'feature_type' as query parameters.
   */
  public function getPlot(Request $request): array {
    $url = $request->query->get('url');
    $featureType = $request->query->get('feature_type');

    // Validate required parameters.
    if (empty($url)) {
      $this->pageCacheKillSwitch->trigger();
      return [
        '#type' => 'markup',
        '#markup' => $this->t('Missing required parameter: url'),
        '#cache' => ['max-age' => 0],
      ];
    }

    // Prepare parameters for the service.
    $params = [
      'feature_type' => $featureType,
      'url' => $url,
    ];

    $plotMarkup = $this->bokehPlotService->fetchBokehPlot($params);

    if ($plotMarkup === NULL) {
      $this->pageCacheKillSwitch->trigger();
      return [
        '#type' => 'markup',
        '#markup' => $this->t('Failed to fetch bokeh plot markup.'),
        '#cache' => ['max-age' => 0],
      ];
    }

    // Return the bokeh plot markup.
    return [
      '#type' => 'markup',
      '#markup' => $plotMarkup,
      '#allowed_tags' => ['div', 'script'],
      '#cache' => [
        'contexts' => [
          'url.query_args:url',
          'url.query_args:feature_type',
        ],
        'tags' => ['config:metsis_drupal.settings'],
      ],
    ];
  }

}
