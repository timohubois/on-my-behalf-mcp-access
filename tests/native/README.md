# Native WordPress checks

Commit Checks run every PHP file in this directory against disposable sites with the staged plugin installed. This suite is separate from `composer test`.

The runner starts with WordPress 7.2, Twenty Twenty-Five, WordPress AI 1.6.0 and MCP Adapter 0.7.2, then checks the optional integrations with Secure Custom Fields 6.9.10, ACF Hide Layout 1.2.1, Yoast SEO 29.0 and Flynt 2.1.2. The runner explicitly selects the CLI context and supplies an administrator only when needed. Each check runs in a separate WP-CLI process. For Yoast bearer authentication and the two frontend preview runs, the runner opens an owned loopback listener and enrolls a disposable editor through the actual WordPress login, unchecked consent form and OAuth exchange. It removes the sites, database, listener and credentials on exit. This is scripted HTTP, not browser or intended-client acceptance.

## Run the CI suite locally

From the checkout after [building the scoped runtime](../../docs/development.md#setup-from-a-fresh-checkout), run as an unprivileged user with PHP 8.3+ (including cURL, DOM, GD, MySQLi and ZIP), WP-CLI, MariaDB server and client tools, rsync, curl, unzip and jq:

```bash
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
slug=on-my-behalf-mcp-access
stage="$work/$slug"
wp core download https://downloads.wordpress.org/release/wordpress-7.2.zip --path="$work/wordpress"
wp core verify-checksums --version=7.2 --path="$work/wordpress"
mkdir "$stage"
rsync -a --no-links --exclude-from=.distignore ./ "$stage/"
php tests/package.php "$stage"
bash tests/support/native-wordpress.sh "$work/wordpress" "$stage"
```

The source download must include Twenty Twenty-Five; it must not contain a site configuration. The runner downloads the pinned optional packages. Use `WP_CLI_BIN` or `MARIADB_BIN` to point to a different WP-CLI executable or MariaDB bin directory. The runner does not use a system database or a shared WordPress site.

## Fixture boundary

Each native check requires [`tests/support/native-fixture.php`](../support/native-fixture.php) before selecting users or mutating state:

- Explicit `ON_MY_BEHALF_TEST_ROOT`: a canonical, freshly authorized `/tmp/on-my-behalf-*` directory.
- Development WordPress and its content directory physically inside that root's `sites/` directory; symlink escapes are rejected.
- `DB_HOST=localhost:/absolute/socket/path`, resolving to a real Unix socket inside the same root. The standard native WordPress connection must match its database constants; routed/drop-in connections are refused. A copied directory pointed at another site's database is not sufficient.
- An independently established, exclusively owned installation, database, accounts and services. The path/opt-in guard does not provision them, prove service ownership or permit reuse of closed fixtures.

Never borrow the original/shared site's database, configuration, salts, credentials or MCP connection. Keep native permissions intact. Obtain OAuth credentials through real authorized enrollment; keep bearers, cookies and signed previews private. Inspect effects after a failed wrapper/report instead of automatically repeating mutations, exchanges, refreshes or cleanup.

## Select by contract and prerequisites

| File | Contract and additional prerequisites |
| --- | --- |
| `admin-access.php` | Users/Profile routing, real permissions, native list tables, Screen Options, the official Tools → MCP Access link, Setup and Site Health, consent choices, personal approval changes and Edit User revocation. Requires an administrator and empty, initialized OAuth storage. |
| `agent-instructions.php` | Public REST instructions, role-independent output, transport, cache policy and no OAuth storage access. Requires an administrator and editor. |
| `wordpress-ai.php` | Check private defaults, then opt in through the official settings REST controller as administrator. The Flynt run retains earlier SCF and WordPress choices. Separate processes verify provider defaults before AI is installed, on early registration, with the experiment off and with AI inactive. |
| `dependencies.php` | Installed entry, provider/category registration and optional-provider gating. Use a fresh process after the WordPress AI opt-ins for each dependency configuration. |
| `agent-interface.php` | Flynt registry, prompt/resource payloads, schemas, permissions and failure recovery. Present-Flynt branch needs Flynt/ACF, an unprivileged process and an owned writable plugin copy. |
| `mcp-integration.php` | Real Adapter routes, managed and default protocol records, original provider objects, permissions, denial without a grant and native response preparation. Uses a fresh stock fixture with OAuth setup unavailable. |
| `mcp-without-default.php` | Real Adapter registration and native WordPress/Flynt tools, resource and prompts with the default server disabled before WordPress initializes. |
| `query-defaults.php` | Native query forwarding and defaults, role-dependent visibility, URL/front page selectors, media filters and parent-scoped revision reads. |
| `integration.php` | ACF complete definitions/values, layout and applicable root scope, native filters, JSON failures, native schema and REST/read isolation. Requires Flexible Content/repeater support, two distinct published pages, an attachment image and an administrator. |
| `editor-value-context.php` | Frontend-to-editor ACF context, cache restoration and layout-control occurrences. Requires the actual layout-filtering provider and request-local object caching. |
| `managed-editorial.php` | Real OAuth/Adapter checks: Direct and generic Core settings calls require site exposure, explicit approval and the native capability; a navigation record stays outside first-party editorial scope while approved page editing works. Uses the dedicated fixture editor and preview approval and restores both before returning. |
| `draft-previews.php` | Managed HTTP issuance and native frontend saved-state rendering, expiry, exposure and experiment changes, live approval and object permissions, identity/route/query boundaries, and headers. Requires reachable fixture HTTP, a compatible theme, an existing owned writable MU-plugin directory, and a fresh legitimately issued token for a distinct editor’s disposable approval that allows Preview. The test revokes that approval. |
| `media.php` | Native controller records, query ordering/pagination, permission-before-preparation and formatter failures. Requires two attachments, a page and an administrator; no incidental ACF requirement. |
| `media-writes.php` | Actual uploaded bytes/files, metadata/omissions, native serialization, locks and partial insertion. Requires an existing writable uploads directory physically inside the fixture and image support. |
| `wordpress-writes.php` | Publication/date intent, revisions, combined ACF lifecycle, definition exclusions and uncertain writes. Requires revisions; select with/without ACF separately. |
| `post-state.php` | Read-only lock/history semantics, autosaves, pagination, foreign-record filtering and JSON failures. Requires a static homepage, administrator and distinct existing user. |
| `post-trash.php` | Native registration, comment/status lifecycle, authorization, veto/exception persistence, locks and no permanent deletion. Run disabled Trash (`EMPTY_TRASH_DAYS=0`) in a **separate process**. |
| `oauth-user-reentry.php` | Real WordPress/Yoast authentication recursion, bearer subject, reader checks and guard recovery. Requires the owned fixture marker (`OWNED_MCP_FIXTURE`), active Yoast, explicit loopback origin, a legitimately issued bearer and distinct existing subject/prior users. |

Synthetic post-cache cases refuse external object caching and require unused IDs. Provider/schema equality and saved-record read-back are not substitutes for browser rendering or genuine HTTP/MCP/client workflows.

## Invoke one selected file

Read its prerequisites before preparing a fixture. Some cases create records/files, change locks or add temporary HTTP instrumentation. For example, after independently preparing a compatible fresh fixture:

```sh
: "${ON_MY_BEHALF_TEST_ROOT:?Fresh owned fixture root required}"
: "${PLUGIN_SOURCE:?Absolute path to this plugin source required}"
: "${FIXTURE_ADMIN_ID:?Administrator in this disposable fixture required}"
export ON_MY_BEHALF_TEST_ROOT
wp --path="$ON_MY_BEHALF_TEST_ROOT/sites/block" \
  --user="$FIXTURE_ADMIN_ID" eval-file "$PLUGIN_SOURCE/tests/native/dependencies.php" --use-include
```

This example neither provisions the fixture nor authorizes another case. For the OAuth regression, privately supply the file's required `ON_MY_BEHALF_OWNED_TOKEN`, `ON_MY_BEHALF_TEST_USER_ID` and `ON_MY_BEHALF_TEST_PRIOR_USER_ID`; do not put credentials in a transcript or shell history.

For the preview regression, privately supply `ON_MY_BEHALF_OWNED_TOKEN` and `ON_MY_BEHALF_TEST_PREVIEW_APPROVAL` (the exact newly enrolled approval ID for that token). The selected administrator must be distinct from the test editor, and the approval must be dedicated to this disposable run; the suite changes its selected preview action and revokes it at the end. Use a fresh bearer so the HTTP cases fit inside its lifetime.

## Browser check: large consent selections

On a disposable Flynt/ACF fixture, set `max_input_vars=12` in the fixture’s HTTP PHP process only. Make sure the consent screen offers more than 12 choices. Use a fresh application request through the client and the native login for each case:

1. With JavaScript enabled, choose **YOLO**, **Add**, and **Review**. Approve and verify that the code exchange succeeds and the saved grant contains exactly the reviewed IDs.
2. Repeat through **Review**, then choose **Cancel connection**. Verify that the client receives `access_denied` and no grant or authorization code is created.
3. Disable JavaScript, check every ability manually, and approve. Expect the native incomplete-form page (HTTP 400), no callback, and no new grant or code. Use the browser’s Back button, leave one ability checked, and approve again. Verify that the same request succeeds and only that ability is saved.

This is a manual browser check; the native suite above does not run it. See [development and release checks](../../docs/development.md#github-actions-and-releases) for verification beyond these WP-CLI tests.
