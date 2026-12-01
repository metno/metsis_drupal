<?php

declare(strict_types=1);

namespace Drupal\metsis_drupal\Utility;

use Drupal\Core\Site\Settings;

/**
 * Restricts search profiling to explicitly enabled development environments.
 */
final class MetsisProfiling {

  /**
   * Whether DDEV or Drupal settings enable development profiling.
   */
  public static function isEnabled(): bool {
    return filter_var(getenv('IS_DDEV_PROJECT'), FILTER_VALIDATE_BOOLEAN)
      || Settings::get('environment') === 'development';
  }

}
