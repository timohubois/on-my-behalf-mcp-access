# Tests

| Path | What it checks | How to run |
| --- | --- | --- |
| [standalone/](standalone/) | Protocol and input contracts, fault injection, and isolated cases with selected Core classes or doubles | `composer test` |
| [native/](native/README.md) | Installed WordPress, MCP Adapter, editorial/admin flows, and optional providers | Required in Commit Checks; use the [same runner locally](native/README.md#run-the-ci-suite-locally) |
| [package.php](package.php) | Files, dependency isolation and metadata in a staged or unpacked plugin | `php tests/package.php /path/to/on-my-behalf-mcp-access` |
| [support/](support/) | Shared assertions, fixture infrastructure, and the optional standalone SQL check | Used by the tests |

## Standalone

Complete the [development setup](../docs/development.md#setup-from-a-fresh-checkout) first. Composer runs the cases listed in `composer.json`; `test:bootstrap`, `test:admin`, `test:mcp` and `test:oauth` select subsets. These checks do not load a site's configuration. Unexpected PHP diagnostics fail the test, even when caught by the plugin.

Use the [shared CLI helpers](support/assertions.php) to report results and preserve failure messages without HTML escaping. Prefer real Core classes and functions from `WORDPRESS_ROOT` when they can run without site bootstrap. Keep doubles for deliberate behavior such as an unavailable service or asserting that a rejected request never reads its body.

## Optional SQL check

[`tests/support/oauth-test-database.sh`](support/oauth-test-database.sh) runs the OAuth suite against its own temporary, socket-only MariaDB instance. WordPress account records use Core classes without loading real accounts or options. Use the same `WORDPRESS_ROOT` as the standalone suite and set `MARIADB_BIN` to the directory containing `mariadbd`, `mariadb-install-db` and `mariadb-admin` before running it.

## Native and release verification

Use a native test for WordPress routing, permissions, queries or persistence. The native suite owns installed provider registration, Core admin screens and account roles, and the HTTP referrer policy for consent and account pages. Use the standalone suite for cases that need isolated protocol or input data, unavailable providers, or controlled failures—not as a second version of a native success case.

Read the [native fixture requirements](native/README.md) before running an individual WP-CLI check. The suite uses real WordPress HTTP where needed, but browser, HTTPS deployment and intended-client acceptance still belong to the [release checks](../docs/development.md#github-actions-and-releases) on the exact candidate package.
