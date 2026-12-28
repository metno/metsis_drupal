<?php

declare(strict_types=1);

namespace Drupal\metsis_drupal\Utility;

/**
 * Resolves data-access entries from Solr documents.
 */
final class DataAccess {

  /**
   * Returns the same ordered entries for search rows and redirects.
   *
   * @return array<int, array<string, mixed>>
   *   Data-access entries.
   */
  public static function rows(mixed $value): array {
    if (!is_array($value) || $value === [] || !array_is_list($value)) {
      return [];
    }

    $first = reset($value);
    if (is_array($first) && array_is_list($first)) {
      $value = $first;
    }

    return array_values(array_filter($value, 'is_array'));
  }

  /**
   * Returns a supported absolute resource URL, if present.
   */
  public static function resource(mixed $value): string {
    if (is_array($value)) {
      foreach ($value as $item) {
        $uri = self::resource($item);
        if ($uri !== '') {
          return $uri;
        }
      }
      return '';
    }

    if (!is_scalar($value)) {
      return '';
    }

    $uri = trim((string) $value);
    $scheme = strtolower((string) parse_url($uri, PHP_URL_SCHEME));
    return filter_var($uri, FILTER_VALIDATE_URL) && in_array($scheme, ['http', 'https', 'ftp'], TRUE) ? $uri : '';
  }

  /**
   * Returns the destination used for an access entry.
   */
  public static function destination(string $type, string $resource): string {
    $type = strtolower(trim($type));
    if ($type === 'opendap') {
      if (preg_match('/\.html?(?:[?#]|$)/i', $resource) === 1) {
        return $resource;
      }
      if (preg_match('/^([^?#]+)([?#].*)?$/', $resource, $matches) === 1) {
        return $matches[1] . '.html' . ($matches[2] ?? '');
      }
    }
    elseif ($type === 'ogc wms') {
      $parts = parse_url($resource);
      if (!is_array($parts)) {
        return $resource;
      }
      $query = [];
      if (!empty($parts['query']) && is_string($parts['query'])) {
        parse_str($parts['query'], $query);
      }
      $query['service'] = 'WMS';
      $query['request'] = 'GetCapabilities';

      $rebuilt = ($parts['scheme'] ?? '') . '://';
      if (!empty($parts['user'])) {
        $rebuilt .= $parts['user'];
        if (!empty($parts['pass'])) {
          $rebuilt .= ':' . $parts['pass'];
        }
        $rebuilt .= '@';
      }
      $rebuilt .= $parts['host'] ?? '';
      if (!empty($parts['port'])) {
        $rebuilt .= ':' . $parts['port'];
      }
      $rebuilt .= $parts['path'] ?? '';
      $rebuilt .= '?' . http_build_query($query);
      if (!empty($parts['fragment'])) {
        $rebuilt .= '#' . $parts['fragment'];
      }
      return $rebuilt;
    }

    return $resource;
  }

}
