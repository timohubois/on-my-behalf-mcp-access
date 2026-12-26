# Development

## Setup from a fresh checkout

Build with PHP 8.3, the version used in Commit Checks. Install the required PHP extensions, including DOM for lint tooling and ZIP for WP-CLI. You also need Composer 2, standard shell utilities, WP-CLI and Node.js. The locked OAuth and JWT dependencies do not allow a Composer install on PHP 8.6. This is a source-build constraint; compatibility of the already-built plugin on PHP 8.6 is not established by the build check.

From a development checkout, not a live installed plugin:

```sh
composer install
composer build:oauth
wp core download https://downloads.wordpress.org/release/wordpress-7.2.zip --path=/path/to/wordpress-source
wp core verify-checksums --version=7.2 --path=/path/to/wordpress-source
export WORDPRESS_ROOT=/path/to/wordpress-source
```

Like Commit Checks, use the ZIP because PHP’s tar extractor can truncate long WordPress filenames.

`composer install` prepares `vendor/`. `composer build:oauth` installs the locked production packages in a separate workspace, runs PHP-Scoper with [scoper.inc.php](../scoper.inc.php), and generates a separate autoloader for `vendor-prefixed/`. It replaces that generated directory, not `vendor/`. Do not rebuild on a running site, edit generated files by hand, or run `composer update` just to package a release.

The full test suite needs the scoped bundle. Neither vendor directory is checked into Git; reuse a current build and matching core source download when available. `WORDPRESS_ROOT` points to source only; it needs no site configuration or database.

## Checks

```sh
composer test
composer lint
composer validate --no-interaction
composer audit --locked
```

Run only the checks needed for the change; dependency auditing is separate from behavioral testing.

- `composer test` runs the explicit standalone PHP suites without a running WordPress site or database.
- `test:admin`, `test:mcp`, `test:oauth` and `test:bootstrap` select subsets. Bootstrap includes registration, static guidance and native core declaration compatibility.
- `composer php:lint` runs PHP CodeSniffer with `phpcs.xml`. `composer lint` also checks PHP and JavaScript syntax.
- Commit Checks verify the staged plugin directory without creating a ZIP. Check the exact ZIP separately before release or submission.

See the [test overview](../tests/README.md) for what the standalone, SQL and native checks cover.

## Native verification

The [native suite](../tests/native/README.md) runs against fresh WordPress installations in Commit Checks. Use the same runner locally or run one check on a fixture you own. The suite includes native permissions, persistence and loopback HTTP; it does not verify browser interaction, deployment proxies or the intended MCP client.

For draft previews, use an approved application and a fresh anonymous browser. Check that the same URL renders a later saved edit, expiry requires the viewer's own edit permission, disallowing preview blocks subsequent opens, and native signed-in Preview still works. Verify cache/CDN behavior and media exposure separately. See [draft preview usage](usage.md#draft-previews).

## Coding and PHPCS

Follow [native API contracts](integrations.md#native-apis) and [architecture](architecture.md). Prefer explicit guards and native APIs; add no competing authority, defaults framework or speculative wrapper.

Use the same PSR-12 and WordPress correctness baseline as Meet the Frontend. Use camelCase for plugin-owned methods and keep the exact names of native WordPress overrides. Keep PHP lines within 120 characters.

For long translatable copy, use complete sentences or paragraphs as translation units where they make sense on their own. Translate each unit before joining it. Use `sprintf()` for values such as URLs or link markup, not to splice together pieces of a sentence. If one intact message still needs a line-length exception, limit it to that literal.

PHPCS applies the same rules to first-party PHP, including tests and build configuration. Explain any fixture-specific exception in the test itself, for example when a double must use a native WordPress method name or a CLI test must read raw database state. Generated dependencies are excluded.

When PHPCS flags code, first check whether a suitable native API or a clearer expression can fix it without changing behavior. Use `--ignore-annotations` to see which warnings an existing exception still covers. Keep the exception as narrow as possible and explain why it is needed. Do not normalize opaque inputs, add nonces to read-only navigation or disable prepared-query/security checks merely to silence tooling.

## GitHub Actions and releases

Commit Checks install locked dependencies, build the scoped runtime, and run standalone and lint checks. They use `.distignore` to stage the plugin, verify the directory without creating an archive, and install it into disposable WordPress for the native suite. The installable package includes runtime PHP, assets and Flynt Markdown, the scoped production libraries and their licenses, and the Composer and PHP-Scoper inputs to rebuild them. The repository README, docs and tests do not ship.

For a local verification ZIP, start from a clean checkout after `composer build:oauth`:

```sh
slug=on-my-behalf-mcp-access
stage="$(mktemp -d)"
mkdir "$stage/$slug"
rsync -a --no-links --exclude-from=.distignore ./ "$stage/$slug/"
php tests/package.php "$stage/$slug"
(cd "$stage" && zip -qr "$slug.zip" "$slug")
printf '%s\n' "$stage/$slug.zip"
```

Install that exact ZIP on a clean site with WordPress and MCP Adapter. Check provider defaults before enabling the required abilities through an integration such as WordPress AI’s optional **Tools → MCP Access** screen. Run Plugin Check and verify activation, the main workflow in an intended MCP client, and the relevant assets, integrations and localization.

The first directory submission is manual. After WordPress.org approval, deploy through GitHub Actions using the checked staging directory as `BUILD_DIR` for the same [10up Plugin Deploy action](https://github.com/10up/action-wordpress-plugin-deploy) used by the other plugins. The release tag, plugin version, and `readme.txt` stable tag must match. Commit Checks do not publish anything.
