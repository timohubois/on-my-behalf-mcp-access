# Integrations

Use the registered ability schemas and native provider APIs as the source of truth for executable behavior. This guide describes the WordPress, ACF, Flynt and MCP client boundaries without introducing a second registry or content model.

## Native APIs

The managed server offers MCP-exposed native abilities from WordPress and installed plugins under their original IDs. The originating provider owns its schema, data targets, and operation permissions. Exposure makes the ability a candidate for approval; it does not grant access to any application. This plugin's built-in editorial abilities use native WordPress, ACF and Flynt APIs.

| Responsibility | Native API | Integration responsibility |
| --- | --- | --- |
| Post discovery | `WP_Query`, `get_post_stati()`, `WP_Post::to_array()` | Native arguments, object permission checks, and complete native exports—not a post-property whitelist. |
| URL/homepage resolution | `url_to_postid()`, `get_option()` | Accept connected-site URLs and explain a posts-index homepage. |
| Access | `current_user_can('edit_post', ...)` | Enforce post scope before schema/value access. |
| Media lookup | `WP_REST_Attachments_Controller::prepare_item_for_response()`, native REST response serialization | Enforce per-attachment `edit_post` before preparation, return complete edit-context body/links; no URL fetching. |
| Media search | `WP_Query` and the authorized media lookup | Native query selectors/pagination, omit denied objects before preparation, preserve native records and underlying counts. |
| Applicable fields | `acf_get_field_groups(['post_id' => ...])`, `acf_get_fields()` | Respect native field-group location rules; include every field type. |
| Field definition lookup/ancestry | `acf_get_field()`, `acf_get_field_ancestors()` | Prove a nested definition belongs to an applicable root. |
| Layout selection | `acf_search_fields()` | Search the authorized definition's native layouts by key/name. |
| Value schemas | `acf_get_field_rest_schema()` | Return the native result unchanged, or null when absent. |
| Complete values | `get_field(..., false)`, `acf_format_value_for_rest(..., 'light')` | Return the whole selected root; no field-type interpretation or alternate formats. |
| JSON transport | `wp_json_encode()` | Report unencodable results, never silently replace them. |
| MCP | `wp_register_ability()` and official MCP Adapter | Declare useful operation contracts, not another protocol. |

`acf_search_fields()` searches one list and preserves native key/name precedence. `acf_get_field_ancestors()` handles native parent IDs/keys; no custom recursive inventory or path interpreter is necessary. Definitions inside a group are available through its full native definition; child saved occurrences are read through their owning root.

### Defaults and explicit scope

- Delegate defaults, ordering, validation, normalization and save hooks to the **API actually used**, not an unrelated WordPress interface with a similar name.
- Require explicit input when an omitted selector would make scope ambiguous. Use native ability-schema validation for required inputs; do not invent a preferred type, an all-types query or a fallback chain.
- Derive an existing object's type, parent and other native context from its resolved record. Do not make callers repeat known context merely to satisfy a wrapper default. If an optional constraint is supplied, enforce it rather than silently ignoring it.
- Send post, revision and attachment IDs as integers without decimal or exponent notation. Built-in abilities reject IDs that could change during numeric conversion before WordPress checks or uses the record. WordPress-native callers can also pass plain decimal integer strings within PHP's integer range.
- Pass optional query selectors only when supplied. An absent search is not an empty search: `WP_Query` treats the presence of `s` as search context even when its value is empty.
- On updates, preserve omitted fields; do not replay create/form defaults into patches. Explicit empty values retain the chosen native API's semantics.
- A deviation needs a concrete authorization, safety, transport or demonstrated workflow requirement. Document the reason, keep it narrow and test it against native behavior. Do not add a defaults registry, generic normalization layer or speculative compatibility framework.

#### Wrapper contracts and intentional boundaries

| Wrapper family | Defaults and scope decision |
| --- | --- |
| Content listing/search (`get-posts`) | Require an explicit `post_type` of `post` or `page`. Omit unsupplied `s`, `paged` and `posts_per_page`; native query size, ordering, relevance and project filters apply. The returned page number uses the first-page representation `1` when omitted. |
| URL/static-front-page lookup (`get-posts`) | Resolve with native APIs, require an actual post or page and enforce object edit permission before export. An optional `post_type` must match. Same-site validation/no fetching and the posts-index explanation remain integration boundaries. |
| Editable content statuses | Retain `get_post_stati(['show_in_admin_all_list' => true])` and native readable/object-edit filtering when no status is supplied. This intentionally includes editable drafts and other normal editor statuses instead of silently switching to a public-only frontend read. |
| Media search | The operation fixes attachment type/`inherit` status. Omit unsupplied page, page size, search and MIME selectors so WordPress query settings, ordering and hooks apply. |
| Revision history | Derive the parent/type from `post_id`; keep parent/revision/`inherit` scope and native date/ID ordering. Like native revision history, the default is unpaged; callers can specify a page size. Native revision support/autosave rules still apply. |
| Post creation and existing-ID writes/locks/history/preview | Creation already requires `post_type`; existing IDs determine their own type. Current-user author and initial draft context match native creation/backend preparation. Updates merge existing context only for native validation/status handling, then save supplied fields without unrelated form defaults. Keep permissions, advisory locks, draft-only sharing, no permanent-delete fallback and uncertain-write handling. |
| Signed draft preview URL | Pass the native permalink as the explicit base of `get_preview_post_link()`. The native default reapplies the current request scheme, which can downgrade an HTTPS permalink in WP-CLI. Keep native preview arguments and filters; reject a missing permalink instead of borrowing the current request URL. |
| Attachment reads/writes | The operation itself identifies attachments; supplied IDs determine the object. Keep native edit-context records, controller validation and omitted-field preservation. Upload takes client-supplied bytes and uses the site’s WordPress media policy. Missing inputs use rejection sentinels, never ambient post/file values. |
| ACF reads/writes | Require native target IDs and field keys. Keep native field defaults, definitions, formatting and save handlers; empty collections/null schema represent native absence, not guessed replacement content. Use native editor context and only field groups applicable to the selected post. No synthetic example values or alternate value formats are inserted. |
| Flynt context | Use the registered editorial guide and prompts, and discover layouts from applicable ACF fields. The theme-wide component registry is not in the managed catalog. |

Post and ACF operations are limited to posts and pages. Attachment operations use the dedicated media abilities. These collections use `WP_Query`, not REST collection routes: native query hooks apply, but filters specific to a REST route do not run. Explicit date updates carry native `edit_date` intent and derive a missing date counterpart only after backend translation; native validation and publication capabilities remain authoritative. These are concrete scope and scheduling-safety requirements, not a second type/defaults framework.

Protocol/security policy is not erased by this rule. OAuth token lifetimes, exact resource/approval binding, transport restrictions, request limits and administrative preferences retain their separately documented contracts. No third-party provider's schema or behavior is rewritten to match ours. The public agent-guidance endpoint is connection/safety documentation, not the source of executable defaults.

### What remains custom, and why

- A lightweight root/layout inventory, separate from the complete native group, avoids repeating full configuration during discovery. Only native identifiers, labels, and types are selected. Full metadata and schemas remain available via explicit `get-field-definition`/`get-layout`; complete saved values are returned separately without projection.
- Ability envelopes and JSON error reporting: necessary transport contracts, not a second content model.

The generic registered schemas describe selectors/envelopes. Content schema and formatting belong to ACF. Native post exports deliberately include editor-sensitive properties such as `post_password`; `edit_post` is checked before export, and this is a trusted-editor surface, not public REST output. Custom field types must implement native REST behavior; unknown behavior is not guessed or emulated. Native schemas may omit unsupported nested fields and retain nonportable WordPress schema conventions.

### APIs not substituted blindly

- `acf_get_sub_field()` is not a generic recursive definition lookup; Flexible Content can consult active row state.
- The Flexible Content field-type object's `get_layout()` matches names only; `acf_search_fields()` supports native keys and names.
- Full REST dispatch maintains additional registrations/request state. Direct native schema/format functions meet the read requirement without temporarily changing exposure or manipulating private state.

### ACF discovery and values

ACF and compatible providers are separate plugins, not libraries loaded by On My Behalf. The integration registers field abilities only if an active provider already supplies `acf_format_value_for_rest()`.

- `get-fields` takes `post_id` and returns `fields` entries containing a complete native `field_group` and lightweight `field` inventory. Use `entry.field.key`. Layout keys/names/labels retain native order; discovery invents no component mappings or child occurrences.
- `get-field` takes `post_id` and `field_key` and returns the complete native REST-light `value`, with identifiers and separate layout-control metadata. No path, format or field-value pagination selector is added.
- `get-field-definition` returns the complete unchanged native `field` and native `rest_schema`, without loading saved values.
- `get-layout` selects a native layout by key/name and returns the complete layout plus direct-child `rest_schemas` records `{field_key, schema}`.

Native empty schemas become null; nonempty schemas are not translated into a portable replacement validator. REST-light values/schemas are read representations, not editor-style save payloads. Use field keys, actual layouts and complete selected roots when [saving](#content-writes).

### Media reads

`get-media` requires a positive attachment `id` and returns `{media}` containing the complete native attachment REST body in edit context, including links. This is not a raw postmeta export. `search-media` accepts `search`, `mime_type`, `page` and `per_page`, returning `media`, `page`, `max_num_pages` and `notes`. Page counts precede editorial-scope and per-object permission filtering, so a page can be empty.

Check native `edit_post` before preparing each attachment. Search additionally requires the attachment type's native `edit_posts`; reading does not require upload permission. Unauthorized records are never prepared.

Use `WP_REST_Attachments_Controller::prepare_item_for_response()` and native REST serialization. The preparer is not an authorization method. Do not dispatch REST or invoke its permission callback merely for formatting; the posts callback can install a request-global password filter. Public `rest_get_server()` initialization allows native additional fields without temporary routes/exposure.

Native preparation/metadata filters remain active. Report formatter/JSON failures rather than skipping them or returning a raw fallback. There is no remote URL fetching. Returned metadata or URLs do not prove file availability, visible pixels, suitability, asset rights or media confidentiality.

### Media uploads

The native attachment controller decides permissions and accepted file types, including the site’s upload filters. The ability checks decoded bytes against `wp_max_upload_size()` because files carried in MCP JSON do not pass through PHP’s normal multipart upload limit. There is no separate plugin size cap or MIME allowlist. The client, web server and PHP still limit the overall request; base64 adds about a third to the file size before JSON overhead.

### Complete responses and clients

Complete native records can be large and editor-sensitive. Process them client-side rather than silently truncating server output or projecting a second content model. Inspect transport/MCP errors before reading data: native failures can arrive with HTTP 200 and `isError=true`, and adapters may omit native error code/data. Possible-persistence/no-retry messages remain operational warnings.

Prefer `structuredContent` when provided; otherwise decode the declared text response. Client display/model limits are not WordPress or MCP response limits. Read the returned `value` for saved content, not definition defaults. Task-specific client summaries do not change the server contract.

### Verification

Query regressions exercise explicit scope, omitted selectors, URL/front-page permissions and native media/history defaults. Native comparisons must use actual WordPress queries and schema validation; doubles alone do not establish native behavior.

Select the relevant [native checks](../tests/native/README.md) for ACF definitions/formatting, media, permissions and isolation. Project filters and dependency combinations require their own compatibility testing, not speculative fallbacks. See [development](development.md) for execution boundaries.

## Content writes

Native APIs own capabilities, normalization, hooks and history. The bridge supplies explicit intent, authorized scope and the appropriate save lifecycle.

### Inputs and authorization

- `create-post`: `post_type` of `post` or `page` and optional `post_title`, `post_content`, `post_excerpt`, `post_name`, `post_status`, `post_date`, `post_date_gmt`. Current author. Native create capability is required. Default status remains draft; native editable statuses are available. Attachment upload is not this operation.
- `update-post`: authorized native post or page `post_id` plus at least one supported native property above (not `post_type`). Native object-level edit capability is required. Omitted properties, including publication status, retain native semantics. Use the media abilities for generic attachment-property updates.
- `save-acf-fields`: authorized native post or page `post_id`, non-empty editor-style `fields` keyed by applicable root field keys, and optional supported post properties. Children use native field keys; Flexible Content uses `acf_fc_layout`. Selected roots are explicit complete input units, not name-keyed REST-light read values or a security sandbox around native effects. Omitted roots are not replayed.
- `restore-post-revision`: authorized parent `post_id` and its native `revision_id`; entire native parent restoration, not selected-field restoration.

`update-post` and `save-acf-fields` do not edit posts in Trash. Restore the post through WordPress or the separately approved `untrash-post` operation first so native Trash cleanup and hooks run.

Existing schemas still reject arbitrary metadata, author/type reassignment and permanent deletion. Content operations do not target attachments through generic post calls, site configuration stored as posts, ACF definitions, or custom post types; `show_ui` does not qualify a type. Not every backend action is exposed. Internal statuses such as trash/inherit are not editable status-selector inputs. Native `_wp_translate_postdata()` performs backend capability/status normalization before low-level saving, without copied transition logic. Unsupported publishing capability can yield pending review rather than publication; the actual returned native post status is authoritative.

Explicit `post_date` or `post_date_gmt` inputs carry native `edit_date` intent after backend translation, so an existing floating draft is not accidentally published at the current time. A missing local/GMT counterpart is derived with native date APIs instead of retaining a stale stored counterpart. Both supplied date values retain native insert/update semantics; no independent date-consistency policy is added. With neither date supplied, no date pair or edit intent is injected. This shared preparation also applies to combined ACF saves.

### Execution and context

`Utils/EditorContext.php` owns public native screen context for both platform operations and ACF reads/saves. It restores screen globals and invalidates public ACF value caches when ACF is present. WordPress-only abilities continue working without ACF or a Flynt theme. No admin page lifecycle, fabricated nonce or private vendor-state repair is involved.

`Utils/PostWrites.php` scopes POST/GET/REQUEST/global-post state and rejects nested ability-level content writes. It reuses the native backend translator but passes only supported prepared properties to `wp_insert_post()` / `wp_update_post()` using native slashing/sanitization. Native hooks remain active. Every existing-target write checks/acquires its own advisory native lock; creation acquires after a native ID exists. Native locks are user-based, non-atomic and do not identify individual sessions.

ACF saving scopes form data and validation errors. Draft saves skip ACF value validation, like the native Save Draft action. Other saves call `acf_validate_save_post(false)` with the prepared post properties before changing the post or acquiring the lock. Applicable root and layout checks apply to both. The write uses `wp_update_post(..., true, false)`, `acf_save_post()` and `wp_after_insert_post()`. Native validation can skip omitted children and is not a publish-ready completeness validator. KSES and persistence remain native. The ordinary form handler is skipped only while this ability owns saving, avoiding a second save; no fake form nonce or REST exposure toggle.

Configured ACF behavior, including bidirectional relationships, taxonomy `save_terms`, attachment reparenting and add-on hooks, runs through native handlers and can affect related records. ACF/installed hooks are authoritative, not a parallel permission checker for each internal metadata write. Administrators must trust configured fields/hooks as they do in the backend.

Native Flexible Content control metadata is separate in `get-field.layout_meta`. Callers explicitly include `acf_fc_layout_disabled` / `acf_fc_layout_custom_label` on relevant rows to preserve those controls. Add-ons use their own native payloads. There is no invented universal add-on mapping or server-side historical-state merge.

### History and results

The ACF batch supplies the native `_acf_changed` signal and leaves native revision handlers active. Revision IDs are observed, not manufactured. A combined explicit post/ACF edit finishes both before final revision hooks. `update-post` remains WordPress-only and does not promise an ACF snapshot or repair preview history; an empty ACF save does not manufacture one.

Whole-post restoration calls `wp_restore_post_revision()` after parent ownership, capability, history/autosave and lock checks. It does not compare historical field references against the currently applicable ACF roots, so native add-on metadata need not be registered as an ordinary ACF definition. Native copy semantics remain unchanged: no missing-key deletion, metadata-only operation, extra snapshot or stronger undo is added. Linked records, taxonomy membership, attachment parenting and shared settings are not rolled back. `get-field` with `revision_id` reads that exact storage revision under the authorized parent and current field definitions, without falling back to parent values or claiming historical schema versioning. `get-post-revisions` retains native stored autosaves even when ordinary history is disabled; native retention and autosave reuse remain authoritative. Context-free native diffs are not full editor/AJAX ACF comparisons.

Return complete native post records and complete selected-root native read-back, native save-action result and revision observations. Save read-back uses the native root definitions already authorized at the start of that operation: publishing can change native location matching without invalidating the submitted root's read-back. This does not broaden accepted inputs or change independent `get-field` calls, which still resolve the current applicable inventory. If native read-back itself fails after saving, the error message includes the post ID and warns that data may already be saved; inspect actual state and do not automatically retry. They are not all-field/all-related-record write receipts. Validation failures precede persistence; later exceptions can leave partial changes. Known created IDs are included in failure messages where available because the adapter may omit error data. Never auto-retry or auto-delete uncertain writes.

Thrown generic post/lock hooks produce operation-specific `may_be_partial` errors with explicit no-retry text; caught exception messages are not returned to clients. Updates and locks retain their known target ID. Creation reports `post_id` only after WordPress returned it. A temporary public insert observer can report non-exhaustive `observed_post_ids`, including related same-type hook insertions, without guessing a primary target. Hooks that fail before that event can leave a saved row with no observed ID. The observer is removed in `finally`; absence of IDs never proves absence of changes.

Native action counters/static caches/private state are not repaired across the development STDIO loop. HTTP provides ordinary fresh PHP requests; STDIO is not equivalent for arbitrary vendor exception recovery. Inspect state and restart a development connection after a thrown native hook before continuing. This is a documented runtime boundary, not permission to reset vendor internals.

### Verification

Use the selected content/state/media checks in [tests/native](../tests/native/README.md) only on fresh, explicitly owned disposable records/files. `editor-value-context.php` checks request-local read context; `wordpress-writes.php` checks scheduling, scope and uncertain-hook paths. These opt-in checks are separate from authenticated HTTP/browser workflows.

Inspect persisted results, native editor save/reopen and frontend rendering where relevant. Cleanup must be limited to newly created test-owned records/uploads and verified against preserved fixture state. Read-back is not proof of rollback or safe retry. See [development](development.md).

## Flynt

`on-my-behalf/get-flynt-components` is a native ability, not offered through managed MCP. It reads the initialized native Flynt component registry. Input: `{}`. Requires native `edit_theme_options`; discovery is not authorization. It never renders components or writes data.

### Registration and availability

`classes/Integrations/Flynt.php` attaches native category/ability actions in its constructor. It constructs `classes/Abilities/Flynt/GetComponents.php`; the integration entry point does not contain the operation implementation. When `wp_abilities_api_init` runs, it consults `GetComponents::isAvailable()`, which checks `Flynt/afterRegisterComponents` and the registry methods actually used: `ComponentManager::getInstance()` and `getAll()`. Loading that class definition does not register the ability; construction happens only when the initialized API is available. Execution reuses its own availability predicate, never the integration wiring class.

No reflection, class-file ownership, filesystem/symlink inspection, rendering API prerequisite or dependency notice is needed. WordPress, PHP and MCP Adapter requirements are declared in the plugin header, not reimplemented. Other integrations remain independent of Flynt.

This intentionally does **not** prove loaded classes belong to the currently selected theme. Theme/blog switching inside a long-lived process is not supported by this context contract; reconnect after such changes. Ordinary fresh WordPress requests, including child themes, use the initialized native registry.

### Response

```text
{
  components: <complete unchanged ComponentManager::getInstance()->getAll()>,
  theme: { template: <native parent slug>, stylesheet: <native stylesheet slug> },
  guidance: [<two concise editorial notes>]
}
```

Use post-scoped ACF definitions for available layouts and field instructions. Read complete saved roots before editing; verify frontend output after saving. Component names are not automatic ACF layout mappings or proof of rendered output.

The native Adapter owns transport serialization. The operation adds no source-file retrieval, renderer, component-to-layout mapping or compatibility envelope.

Native theme save hooks remain active. In Flynt themes using the content fix for non-editor post types, ACF components are authoritative and the theme owns its `post_content` shortcode rewrite. Do not restore an arbitrary raw body afterward or bypass that lifecycle. Ordinary editor-supported types retain normal body behavior.

### Validation

`tests/native/agent-interface.php` checks native registry equality, parent/stylesheet IDs, theme-management authorization, schemas and unknown-input rejection alongside the Flynt prompts/resource. It also checks state preservation and provider/file failure handling. Read its prerequisites in the [native test guide](../tests/native/README.md); the Flynt branch requires an owned writable plugin copy and an unprivileged operating-system process. This is not a generic command for an existing development site.

HTTP, child-theme behavior and rendered content require separate workflow checks; registry equality alone does not establish them.

## Configuration filters

Add these filters in site code, such as a must-use plugin loaded before the MCP server is initialized.

### MCP origin

`OnMyBehalf/mcpOrigin` runs when the [configured origin](usage.md#optional-mcp-origin) is first resolved in a request, and only if `ON_MY_BEHALF_ORIGIN` is defined. It receives the constant's value and must return an origin string: scheme, host, and optional port, not a full endpoint URL. Without a callback, the constant's value is used as-is.

For example, a deployment can supply a site-specific origin from a trusted environment variable:

```php
add_filter('OnMyBehalf/mcpOrigin', static function ($origin) {
    $override = getenv('MY_SITE_MCP_ORIGIN');
    return $override !== false && $override !== '' ? $override : $origin;
});
```

Return stable installation configuration, not a value derived from incoming headers or query parameters. The result still goes through transport and origin validation. It does not change the site's native login URL.

### Per-account MCP access

`OnMyBehalf/isMcpAccessAvailableForUser` runs when managed MCP access is checked for an existing WordPress account with the native `read` capability. It receives the availability decision (initially `true`) and the `WP_User` being checked. Return a boolean and preserve any earlier denial.

For example, to restrict managed MCP to accounts that can edit posts:

```php
add_filter('OnMyBehalf/isMcpAccessAvailableForUser', static function (bool $available, WP_User $user): bool {
    return $available && user_can($user, 'edit_posts');
}, 10, 2);
```

Returning `false` blocks new connections and stops existing apps from using or refreshing this account's access. It does not delete approvals or stop the user from revoking them. Returning `true` does not grant WordPress capabilities or approve an app. Other MCP servers are unaffected.

### Consent ability presets

`OnMyBehalf/consentAbilityPresets` runs when the consent screen has at least one ability to offer. The first argument is an array of presets: `yolo` by default, plus `flynt-editing` when Flynt guidance and ACF saving are offered. The second argument is the list of exact ability IDs offered to the current account on that screen.

Return the presets in the order you want them shown. You can append, replace, or remove entries by key; return `[]` to hide all shortcuts. Each preset needs a nonempty plain-text `label`, a plain-text `description` of what it can do, and an `abilities` array of exact IDs. Duplicate and unavailable IDs are removed, and empty or malformed presets are not shown. A non-array result hides all shortcuts.

For example, replace **YOLO** with a narrower review shortcut and keep **Flynt editing** when available:

```php
add_filter('OnMyBehalf/consentAbilityPresets', static function (array $presets): array {
    unset($presets['yolo']);
    $presets['editorial-review'] = [
        'label' => 'Editorial review',
        'description' => 'Read content and revisions. Reads may include private content.',
        'abilities' => ['on-my-behalf/get-posts', 'on-my-behalf/get-post-revisions'],
    ];
    return $presets;
});
```

This changes only the shortcuts. It does not change the checkbox list, grant permissions, or modify existing approvals. The user must still select, review, and approve the exact abilities.

## MCP clients

Only Authorization Code with PKCE S256 and optional refresh are supported. Metadata, exact resource/audience, client/redirect binding, short access life, rotation/replay protection and revocation are required parts of the supported profile.

Current MCP guidance prefers Client ID Metadata Documents (CIMD), with pre-registration also supported; DCR is a compatibility option deprecated in the latest specification. On My Behalf – MCP Access advertises bounded public-client DCR. Supported existing registrations are retained, but no manual public/confidential creation UI is exposed. **CIMD is not implemented** and no remote metadata is fetched. Do not advertise mechanisms or ChatGPT/Claude/public-cloud interoperability that have not been verified. Supporting all OAuth/native callback profiles is not claimed.

The application uses the advertised authorization and resource metadata. It registers a public client or uses supported existing credentials. Native WordPress login and explicit consent are still required; software registration alone grants no account access.

### Dynamic client registration

Authorization-server metadata advertises `registration_endpoint` at `/wp-json/on-my-behalf/v1/oauth/register` (use the advertised URL, not a hard-coded REST prefix). It accepts anonymous POST requests with `Content-Type: application/json` over HTTPS or the [strict loopback HTTP development exception](usage.md#local-http-development-exception). It is unavailable without completed activation setup, allowed request/canonical/advertised URLs, or valid existing key/storage setup. The HTTP exception needs no environment flag and does not allow public proxies/tunnels; non-local browser origins are forbidden before registration. Some clients still require HTTPS. Requests never provision storage or keys.

Example request metadata:

```json
{
  "client_name": "Example application",
  "redirect_uris": ["https://application.example/callback"],
  "grant_types": ["authorization_code", "refresh_token"],
  "response_types": ["code"],
  "token_endpoint_auth_method": "none",
  "scope": "mcp"
}
```

A successful response is HTTP 201 with the assigned `client_id`, `client_id_issued_at` and accepted metadata. Responses use `Cache-Control: no-store`. No client secret is issued. This is a public-client-only registration profile; `none` is its default authentication method, not a claim that this is RFC 7591's general-purpose default. Applications should explicitly request `none`. No manual-registration or client-secret creation path is exposed. Previously stored supported confidential clients retain their normal secret-verification/PKCE requirements; their records are not converted or deleted.

`redirect_uris` is required: 1–10 distinct exact URLs, at most 2,048 bytes each. HTTPS is required except literal `http://127.0.0.1` and `http://[::1]` callbacks for native clients. Credentials, fragments, whitespace/control characters, custom schemes and non-loopback HTTP are rejected. Authorization matches the complete registered URI except the required variable-port exception for supported literal native HTTP loopback callbacks. Only that port may vary: scheme/host/path/query and every other byte remain exact. Code redemption binds the actual callback chosen at authorization; it cannot switch back to a different registered port. `localhost` HTTP callbacks are intentionally not accepted. The distinct local HTTP *server* exception does not change callback validation.

Only authorization-code and optional refresh grants, `code` responses and `mcp` scope are accepted. Omitting grant types defaults to authorization-code only, including no refresh issuance or refresh exchange. S256 and the exact MCP resource are enforced at authorization/exchange for every client. Registered grant restrictions are enforced by both the repository and League client entity.

Names are bounded untrusted text. Unknown metadata is ignored and never fetched or rendered; no software-statement trust, logos, CIMD or remote URL retrieval is introduced. Consent labels every application identity as unverified, including existing registrations, and shows the exact return address. A supplied application name is not proof of its publisher.

### Registration limits

All state uses the existing site-local transactional `on_my_behalf_oauth` table and existing database serialization:

- Maximum 8 KiB request body and 100-byte UTF-8 application name.
- Ten successful registrations per directly connected peer per hour.
- Fifty successful registrations site-wide per hour.
- Maximum 500 outstanding unused automatic registrations.
- Limit failures return HTTP 429 with `Retry-After: 3600` and do not issue a registration. The pending-registration cap can require waiting for expiry, not just the retry interval.
- Unused registrations expire after 24 hours. Denial, merely visiting consent and failed consent do not retain them.
- An explicit approval retains the client registration in the same transaction as the new grant. This does not authorize other users; each approval remains independently user-owned. New consent persists until revoked, separately from five-minute access tokens and rotated 30-day-inactivity refresh credentials; unmarked/earlier approvals have no authority and are retained without conversion.
- Rate records stop counting after one hour. [Scheduled cleanup](usage.md#retention-and-removal) removes a bounded batch of recognized expired rate records and unused dynamic registrations marked with the current OAuth identity.

Peer addresses are normalized and HMACed with a site salt; raw addresses and forwarded headers are not stored. Forwarded headers cannot create new rate-limit identities. Behind a reverse proxy, the directly connected peer can be shared; configure trustworthy address handling at the hosting layer rather than trusting arbitrary client headers in this plugin. These are coarse local bounds, not a DDoS/abuse-prevention service; public hosting still needs deployment-specific request limits and monitoring.

There is no manual-registration list, creation form, secret handoff or registration-wide revoke screen. No replacement management API, import route or compatibility page is added. Existing client/approval records remain stored unchanged and must satisfy normal validation; no ownership is inferred or reassigned. Users manage only their own supported approvals in Applications. Native permissions remain authoritative.

### REST preflight

Ordinary MCP `OPTIONS` requests pass through to native REST after the same transport and Origin checks; this creates no authenticated application connection and does not replace an earlier native authentication error. Requests containing `_method` or `X-HTTP-Method-Override` are not exempt because WordPress can apply those overrides before dispatch. Actual MCP methods remain bearer-only. Literal one-or-more SP is accepted after the Bearer scheme; tabs, combined credentials and malformed headers are not normalized into acceptance. Native preflight support is not full browser-client/CORS acceptance.

### Agent setup instructions

The setup prompt asks an agent to read the generated public guidance URL and help connect this application. The user still performs login and consent. If the agent cannot configure MCP or reach the guidance, it should explain manual steps rather than change the website.

`GET /wp-json/on-my-behalf/v1/agent-instructions` returns a no-store JSON `instructions` string. It reads no account, catalog, OAuth storage or keys and does not establish readiness. It needs no login or completed setup, but normal REST authentication restrictions and the HTTPS/validated-loopback policy still apply.

The endpoint is documentation, not automatic MCP discovery or an additional tool/resource/prompt. Working instructions use the official Adapter's native server instructions; they do not grant access. Resolve a known client/address incompatibility before repeating login—another approval cannot fix an incompatible transport.
