# Development and CI

[Back to README](../../README.md#5-development-and-testing) |
[Installation](../installation.md)

## 1. DDEV setup

The repository is a module-first workspace; `web/` is the local test site.
Use the project's DDEV configuration/add-ons and prepare a Drupal 11.4+
site with PHP 8.4 and the dependencies from the
[installation guide](../installation.md).

Run these commands **on the host** for an already prepared project:

```bash
ddev start
ddev composer install
ddev drush en metsis_drupal -y
ddev drush cr
ddev drush config:status
```

Inside the web container, omit the `ddev` prefix; use `vendor/bin/drush` if
Drush is not on PATH. Never edit generated dependencies under `web/core`,
`web/modules/contrib`, `vendor`, or `node_modules`.
Export only intentional configuration changes.

The historical [`simple_metsis_documents.json`](../../tests/assets/simple_metsis_documents.json)
contains sample Solr documents used by a notebook, not by the tracked automated
test suite. Its `geospatial_bounds` values include WKT geometry examples and
its `bbox` values are envelopes; it contains neither `geospatial_bounds3d`
nor `geometry_geojson`. It is not a current-schema import or spatial-filter
test fixture. Browser tests use a mock backend, and GeoJSON processor unit
tests provide their own inline geometry. Current spatial filtering uses the
configured `bbox` or `geospatial_bounds3d` field, while result maps use
`geometry_geojson`; renaming the historical field does not test those paths.

**Existing VS Code/Copilot history must be migrated before restarting or
recreating the container.** Follow the [history storage guide](vscode-history.md)
before any such operation. Local DDEV customizations are not all tracked and
are not reproduced by installing the upstream add-ons alone.

### Search profiling

The `metsis_row_profiler` debug channel records Views lifecycle, Search API Solr
pipeline, and raw Solarium select-request timings only when either:

- The process environment variable `IS_DDEV_PROJECT` parses as boolean true:
  `true`, `1`, `on`, or `yes` (case-insensitive).
- Drupal's settings contain `$settings['environment'] = 'development';`.

The conditions use OR: a development setting enables profiling even without
DDEV. Unset, empty, false (`false`, `0`, `off`, `no`), and invalid DDEV values
do not enable profiling on their own. The Drupal environment name must match
`development` exactly.

Otherwise no profiling timers are recorded, response bodies are not decoded
for diagnostics, and no profiling messages are emitted. Functional query
alterations, Solr debug-query suppression, and ordinary warnings/errors remain
unchanged. The runtime guard is not cached and needs no module configuration
or database update. Do not set either opt-in on production sites.

## 2. Frontend development

Install root lint/format dependencies and map application dependencies:

```bash
ddev exec npm ci
ddev exec npm --prefix js/metsis ci
ddev exec npm --prefix js/metsis run build
```

Use `npm install` instead of `npm ci` where a lockfile is not present.
The Vite development server uses `npm --prefix js/metsis run dev` inside the
container; expose it through the local DDEV configuration.
Drupal libraries consume the deployment assets/manifest under `js/metsis/dist`.

### Release versions

The main module, both submodules, and their custom libraries are versioned
in lockstep. Before each release:

1. Update `version` in the three module `.info.yml` files and all custom
   library entries in their `.libraries.yml` files. Do not change dependency,
   protocol, internal cache, or test fixture versions.
2. Verify the Vite production build and its manifest are included in the
   release package, run the quality checks, and rebuild Drupal caches after
   deployment. Do not overwrite unrelated working-tree changes when building.
3. Review the release contents and create the matching Git tag as part of the
   release process. Git hooks are not required.

Explicit library versions participate in unaggregated JavaScript cache
invalidation: bump the affected library version whenever its assets change,
including between releases. Drupal's `VERSION` keyword means the Drupal core
version, not the METSIS module version.

The result map uses Preact 11. Numeric inline CSS lengths must include units,
and `useEffect` cleanup on unmount is deferred; use `useLayoutEffect` when
synchronous cleanup is required. See the
[Preact 11 upgrade guide](https://preactjs.com/guide/v11/upgrade-guide/) for
browser support and other compatibility changes. The bbox app uses plain
JavaScript and OpenLayers.

## 3. Quality checks

From the module root **inside the container**:

```bash
vendor/bin/phpcs -s --report-full --report-summary
vendor/bin/phpstan analyse --configuration=phpstan.neon
vendor/bin/phpunit --configuration=phpunit.xml tests/src/Unit tests/src/Kernel modules/nbs_extensions/tests/src/Unit
npx eslint .
npx prettier --check .
```

For changed PHP files, run PHPCBF, PHPCS, PHPStan, then relevant PHPUnit tests.
Prefer focused tests, for example:

```bash
vendor/bin/phpunit tests/src/Unit/Plugin/views/area/MetsisMapAreaTest.php
vendor/bin/phpunit tests/src/Unit/SdcComponentsTest.php
vendor/bin/drush sdc-devel:validate metsis_drupal
```

SDC Devel is optional: its PHPUnit checks are skipped when unavailable,
while core schema and rendering checks still run. Vocabulary tests require
`vendor/metno/mmd` resources.

SDC Devel reports five required-prop errors for temporal start dates, DOI URLs,
person-link URLs and icon IDs, and citation lists. These values have no safe
non-empty defaults: callers must provide them, and display-builder previews
may fail until they do. The component test checks these known findings
separately so new validator findings still fail the test.

## 4. Browser tests and CI

For interactive UI diagnosis with the VS Code browser/Playwright MCP tools,
agents can load the workspace
[playwright-development skill](../../.agents/skills/playwright-development/SKILL.md).
It covers page sharing, computed dimensions, map isolation, Views AJAX/HTMX,
safe fixtures, and the distinction from PHPUnit WebDriver infrastructure.

Local browser-suite execution requires a compatible ChromeDriver/WebDriver
endpoint, `SIMPLETEST_BASE_URL`, a test database via `SIMPLETEST_DB`, and
`MINK_DRIVER_ARGS_WEBDRIVER`.

```bash
vendor/bin/phpunit --configuration=phpunit.xml tests/src/FunctionalJavascript/MetsisMapsTest.php
```

Map-height assertions measure `.metsis-search-map .map-container`, not the
outer `.metsis-search-map` wrapper, which also contains the projection selector.
The test explicitly configures 400px result-map and 250px bbox-map heights,
checks canvas backing dimensions, and reports measured dimensions on failure.

The `metsis_map_test` fixture replaces both search execution and Solr field
discovery. Its service provider selects a config-only field manager after all
service definitions load, preserving configured datasource fields without a
Solr connection. The browser test clears the field-definition cache and checks
the bbox field type before saving the View, covering fresh CI installations.

The responsive scenario enables deterministic default-row fixtures with and
without thumbnails, long abstracts/titles/license URLs, and collection buttons.
It includes an unbroken active-search label and checks Stark, Olivero, and
Claro at seven desktop/tablet/mobile widths,
including either side of the old 768px breakpoint. Assertions measure page and
result overflow, date-input bounds, search-button alignment, and usable
abstract widths; mobile expansion is exercised by normal WebDriver clicks.
It also assigns stale coordinates to hidden map tooltips to guard against
resize-induced overflow. These fixtures are confined to the test module and
enabled by test state; they do not query live Solr.

Filter-layout regressions cover Solo and d8w3css sidebars and front-page
exposed-form blocks at 1440, 820, 390, and 320px. They measure control bounds,
date grid-cell widths, search-button alignment, fieldset separation, horizontal
overflow, and actual one/two/three-column placement in normal and compact modes.
The sidebar is checked again after Views AJAX. Temporal and bbox mode scenarios
also include d8w3css alongside Solo, Olivero, and Stark.

The [quality workflow](../../.github/workflows/quality.yml) runs ESLint, Prettier,
PHPStan, PHPCS, and PHPUnit. The reusable
[Drupal preparation action](../../.github/actions/drupal-prepare/action.yml)
installs dependencies, symlinks the module, and provisions MMD for tests.

The PHPUnit job provisions pinned matching Chrome/ChromeDriver, starts
WebDriver on `127.0.0.1:4444` and a single-worker PHP Drupal server on
`127.0.0.1:8888`, and checks both services before testing. Start the PHP server
with `web/` as its working directory and an
absolute router path: Drupal plugin discovery uses paths relative to the
document root, and a module-root working directory can produce an HTTP 500
reporting that `block_page` does not exist.

The Composer patch for Search API Solr 4.4.0 fixes a return-type incompatibility
with Search API Autocomplete 1.13; see the
[installation guide](../installation.md#2-enable-the-module). Remove the patch
when a compatible Search API Solr release is adopted.

CI runs the suites configured in `phpunit.xml` without a positional `tests/`
argument. That argument limits discovery to the parent module and omits the
20 NBS submodule tests (159 tests instead of 179 in the current checkout).
Headless Chrome uses software WebGL
for map canvases. Failed runs upload server/driver logs and browser output as
`phpunit-browser-diagnostics`.
