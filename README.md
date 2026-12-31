# METSIS Drupal Module

![Drupal](https://img.shields.io/badge/Drupal-11-0678BE?style=for-the-badge&logo=drupal&logoColor=white)
![PHP](https://img.shields.io/badge/PHP-8.4-777BB4?style=for-the-badge&logo=php&logoColor=white)

[![ESLint](https://img.shields.io/github/check-runs/metno/metsis_drupal/4.x?nameFilter=ESLint&label=ESLint&style=flat-square)](https://github.com/metno/metsis_drupal/actions/workflows/quality.yml)
[![Prettier](https://img.shields.io/github/check-runs/metno/metsis_drupal/4.x?nameFilter=Prettier%20Check&label=Prettier&style=flat-square)](https://github.com/metno/metsis_drupal/actions/workflows/quality.yml)
[![PHPStan](https://img.shields.io/github/check-runs/metno/metsis_drupal/4.x?nameFilter=PHPStan&label=PHPStan&style=flat-square)](https://github.com/metno/metsis_drupal/actions/workflows/quality.yml)
[![PHPCS](https://img.shields.io/github/check-runs/metno/metsis_drupal/4.x?nameFilter=PHPCS&label=PHPCS&style=flat-square)](https://github.com/metno/metsis_drupal/actions/workflows/quality.yml)
[![PHPUnit](https://img.shields.io/github/check-runs/metno/metsis_drupal/4.x?nameFilter=PHPUnit&label=PHPUnit&style=flat-square)](https://github.com/metno/metsis_drupal/actions/workflows/quality.yml)

## Table of contents

1. [Overview](#1-overview)
2. [Runtime and architecture](#2-runtime-and-architecture)
3. [Installation](#3-installation)
4. [Functionality and documentation](#4-functionality-and-documentation)
5. [Development and testing](#5-development-and-testing)
6. [Project context](#6-project-context)

## 1. Overview

`metsis_drupal` provides the interactive dataset search frontend for the
MET Norway Scientific Information System (METSIS). It combines Solr-backed
discovery with geographic and temporal filtering, metadata dialogs, vocabulary
labels, metadata export, and dataset visualisation.

## 2. Runtime and architecture

- **Drupal:** `^11.4 || ^12`; primary development/CI runtime is PHP **8.4**.
- **Search:** Views, Search API, Solr, Facets, Better Exposed Filters, and autocomplete.
- **UI:** Drupal render arrays, Twig/SDC, core HTMX, and Leaflet previews.
- **Interactive maps:** Vite applications using Preact 11 and OpenLayers.
- **Data:** search results are external Solr documents, not loaded node entities.

The module source lives at the repository root; `web/` is the disposable local
Drupal test site. See the [architecture guide](docs/architecture.md),
[module dependencies](metsis_drupal.info.yml), and [Composer manifest](composer.json).

## 3. Installation

Search API Solr 4.4.0 requires a Composer patch for compatibility with Search
API Autocomplete 1.13; see the installation guide.

Follow the [installation and configuration guide](docs/installation.md) for
dependencies, enabling the module, Solr setup, shipped autocomplete, and upgrades.
For a local checkout, use the [DDEV development guide](docs/development/README.md#1-ddev-setup).

After installation, configure **Configuration → METNO → METSIS Drupal**
at `/admin/config/metno/metsis-drupal` and open `/metsis/search`.
Fresh installations grant metadata export access to both anonymous and
authenticated users; existing role permissions are not changed by updates.
Existing installations should follow the
[legacy GeoJSON processor upgrade instructions](docs/installation.md#5-optional-extensions-and-upgrades)
before deploying its removal.

## 4. Functionality and documentation

| Topic                                                              | Guide                                              |
| ------------------------------------------------------------------ | -------------------------------------------------- |
| Custom Views, query modes, sidebar layout, and exposed-form blocks | [Search and Views](docs/search-and-views.md)       |
| Result maps, bbox heights, WMS, and map isolation                  | [Maps and visualisation](docs/maps.md)             |
| Metadata dialogs, exports, vocabularies, and landing pages         | [Metadata](docs/metadata.md)                       |
| Vocabulary service integration examples                            | [MetVocabService](docs/met-vocab-service-usage.md) |
| Services, templates, frontend libraries, and SDC contracts         | [Architecture](docs/architecture.md)               |
| NetCDF requests and in-dialog login                                | [NBS Extensions](modules/nbs_extensions/README.md) |

Optional submodules include `dynamic_landing_pages` for dataset landing pages
and `nbs_extensions` for product-aware NetCDF on-demand requests.

Metadata details and dynamic landing pages share an accessible
[Data center section](docs/metadata.md#data-center) with name fallbacks and
optional short-name subtext, and a [Project section](docs/metadata.md#project)
using `project_name`, with bulleted lists for multiple projects.
Collection landing pages also provide the metadata dialog's
[catalog button](docs/metadata.md#3-dynamic-landing-pages).

The shared [search layout](docs/search-and-views.md#2-layout-and-templates)
adapts to the theme's available content width. Result cards and temporal
controls reflow within narrow columns, retaining usable mobile abstracts
and collection actions. Sidebar filters and front-page exposed-form block
columns support both Solo and d8w3css, including compact and mobile layouts.
Row export/download popovers use paired system surface/text colors to keep
transparent menu options readable in both themes.
Download data options use HTMX buttons that resolve indexed resource URLs on
request rather than exposing direct links in the result row. This is not access
control or bot protection; resource URLs may also appear in metadata.

Geographic [filter summaries](docs/search-and-views.md#geographic-filter-summaries)
support `bbox` and `geospatial_bounds3d`, renamed exposed identifiers, and
removal of map-only or manually entered coordinates.
[WMS maps](docs/maps.md#3-wms-and-dataset-visualisation) provide an opacity
slider for standalone layers and all-products overlays, defaulting to 70%.
Map-only, coordinates-only, combined, and tabbed
[bbox layouts](docs/maps.md#2-bounding-box-filter) share responsive sizing and
keep the predicate and live map readout from displacing adjacent controls.
The [temporal filter](docs/search-and-views.md#temporal-filter-layout) similarly
keeps exposed predicates above the date inputs, including with renamed identifiers.

Honeypot automatically protects every METSIS-index exposed form, including the
search block, and metadata export forms with a hidden trap and a submission
time restriction. See [form protection](docs/search-and-views.md#honeypot-protection)
for configuration, bypass permissions, and caching implications.

Result-row [component settings](docs/search-and-views.md#2-layout-and-templates)
configure temporal extent notation/icon, DOI and icon sizes, and optionally
link WMS thumbnails to their visualisation page. Related collections in default
rows are opt-in per View display. Metadata details
and landing pages fall back to the [license text](docs/metadata.md#license)
when no license identifier exists. Result maps list overlapping feature titles
on hover and open a [feature popup](docs/maps.md) with dataset details on click.
Single-product WMS visualisations retain zoom and position when changing layers.
Bokeh plots are [cached per dataset URL and feature type](docs/maps.md#3-wms-and-dataset-visualisation);
failed plot requests are not cached.

## 5. Development and testing

Search timing and `metsis_row_profiler` diagnostics run only when
`IS_DDEV_PROJECT` is boolean true or `$settings['environment'] = 'development';`.
Otherwise profiling timers and response diagnostics are skipped. See
[profiling enablement](docs/development/README.md#search-profiling).

See [development and CI](docs/development/README.md) for DDEV commands, builds,
PHP/frontend checks, and browser-test prerequisites. Local VS Code/Copilot
storage is documented separately in the [chat-history guide](docs/development/vscode-history.md).
The [release checklist](docs/development/README.md#release-versions) covers
module, submodule, and library version bumps.

The [quality workflow](.github/workflows/quality.yml) runs ESLint, Prettier,
PHPStan, PHPCS, and PHPUnit, with ChromeDriver infrastructure for browser tests.

## 6. Project context

About the data catalogue: <https://adc.met.no/about>.
