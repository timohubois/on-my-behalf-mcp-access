# Architecture

On My Behalf – MCP Access manages application access and contributes native WordPress abilities. It does not replace WordPress, ACF, Flynt or the official MCP Adapter. Requirements are WordPress 7.2+, a PHP 8.3 minimum, single-site and MCP Adapter 0.7.2+. See [development setup](development.md#setup-from-a-fresh-checkout) for the separate source-build requirements.

## Ownership

| Responsibility | Owner |
| --- | --- |
| Accounts, login, capabilities, object permissions, records and native history | WordPress and the originating providers |
| MCP exposure | MCP Adapter resolves native ability metadata set by providers and optional integrations |
| MCP transport, sessions, discovery, protocol and dispatch | Official WordPress MCP Adapter |
| OAuth protocol foundation | Bundled League OAuth2 Server |
| Exact-resource application approvals, native integration and serialized OAuth storage | On My Behalf – MCP Access |
| Conversation, planning, credential storage and serialized refresh | External application |

The plugin configures server `on-my-behalf` at its advertised resource, normally `/wp-json/on-my-behalf/v1/mcp`. It leaves the Adapter's default server and other native access paths alone. There is no second ability registry, generic CRUD dispatcher, editor or revision store.

An application approval selects which exact abilities an app may call. WordPress and the originating provider decide which records those abilities can target and how they run. Reuse their settings, permissions, validation and hooks rather than defining a parallel site policy. For example, MCP uploads use the site’s WordPress upload size and MIME policy, not a plugin cap or file-type list.

## Implementation layout

- The **entry file** loads first-party classes and attaches activation/deactivation hooks. **`Plugin.php`** explicitly wires features, admin handlers and integrations. Startup does not open storage, check application permissions or execute abilities.
- **`Features/AbilitySelectors`** rejects ambiguous record IDs for built-in abilities before native input conversion. **`Features/McpServer`** registers the managed server with the Adapter. **`Features/AccessManagement`** enforces the site's application approvals at the managed discovery and execution hooks. **`Features/OAuth`** attaches OAuth's WordPress lifecycle and HTTP hooks; the OAuth classes implement those operations.
- **`Admin/McpAccess`** owns the native page, view selection, screen options and access editor. **`Admin/Applications`** prepares the application list and revocation review, validates POST intent and the exact-set nonce, and displays the result. **`Admin/Consent`** owns the signed-in, session-bound flow that creates the initial grant through the OAuth store. **`Admin/Settings`** renders Setup and dispatches explicit maintenance requests; it does not perform key or storage maintenance. **`Admin/SiteHealth`** registers the native Status check and reports managed server registration, address availability, and the read-only result from `OAuth/Setup`. List tables own row presentation, filters and list navigation. **`Admin/UserApprovals`** exposes the separate revoke-only Edit User flow. Nonces establish intent, not authority.
- **`OAuth/Server`** owns OAuth endpoints, URL policy and bearer authentication. **`OAuth/ManagedHttpTransport`** binds that authentication to the managed Adapter’s registered HTTP permission and request callbacks; the Adapter still handles the protocol and dispatch. **`OAuth/Repository`** adapts League's entity and repository interfaces to site-bound records. **`OAuth/Approvals`** owns current-account reads (including the validated client for the editor), exact Allow/Disallow updates, and exact-set revocation. It validates every selected approval before writing under the lock, without requiring working keys or a live client. **`OAuth/UserRevocations`** owns other-user revocation authorization and writes. **`OAuth/Setup`** owns verified setup and reset. **`OAuth/Runtime`** loads dependencies and verifies the stored identity; `isReady()` is a read-only verification of the marker, storage and keys, not a marker lookup. `Approvals::hasSetupMarker()` is only a display hint.
- **`OAuth/Store`** owns table and record persistence, locks, transaction outcomes and cleanup. **`OAuth/Database`** owns the dedicated native database connection and its close/no-reconnect behavior. Neither renders UI or decides which abilities a WordPress user may execute.
- **`Integrations/`** registers each provider explicitly through native hooks. Optional providers check availability at registry time. In **`Abilities/`**, each class owns one operation's schema, native permission callback and execution. **`Resources/`** and **`Prompts/`** keep each item's PHP implementation beside its runtime Markdown.
- **`Utils/`** contains shared policy queries and native field, editor context, write, lock, media and preview operations. It is not bootstrapped. **`tests/`** separates standalone regressions, opt-in native checks and shared support.

File names match classes and namespaces. Helpers do not call back into registration wiring. No container, base-class framework or compatibility facade is needed.

## Application access

OAuth HTTP access is **effective MCP exposure ∩ native WordPress and provider permissions ∩ valid exact-resource application approval**. The provider's registered permission callback and input/object conditions remain final.

- New consent writes `policy='self-service'`, `expires=0`; exact action IDs are stored server-side.
- An empty choice grants no actions. Newly offered actions receive no automatic approval; unavailable/private actions cannot execute even if retained in old selections.
- Explicit owner Allow/Disallow changes just the selected authorization. Allow checks the same declared capabilities as initial consent. Losing a capability makes a saved ability unavailable without deleting the approval; the owner can still disallow it. Refresh never adds actions or changes its user/client/resource.
- Earlier/unmarked grants are unsupported and cannot authorize, mint, refresh or be managed as current approvals. Old account options have no authority. Reconnect for fresh explicit consent; existing records are neither converted nor deleted.
- Revoked/expired credentials never revive. Current native user existence/read and live grant/client/resource are checked on use, not only when the JWT was minted.

On My Behalf – MCP Access HTTP requires a verified current OAuth bearer; native cookies and Application Passwords cannot substitute. Native administration/login/consent and development CLI identities remain separate, not alternate OAuth backends. Per-application restrictions do not redefine ordinary WordPress editing authority. Other REST identities and Adapter servers remain independent.

The bearer does not set WordPress’s global login identity during request routing. The managed transport verifies the actual HTTP request after WordPress matches the registered callbacks. It checks the live approval before both permission and execution and restores the prior WordPress user on exit. Nested REST dispatch does not inherit the delegated user. If WordPress cannot signal completion of a nested dispatch, the outer callback stays anonymous until its scope exits.

Bundled tools, prompts and resources register with `meta.mcp.public = false`. WordPress AI’s optional MCP Access experiment can change exposure at registration. If its overrides no longer apply, the Adapter can see provider defaults again. On My Behalf does not track the source of exposure or store a second site policy. Hiding an ability does not erase its ID from saved approvals. Signed previews require the preview ability to remain in the managed catalog.

`Utils/AbilityAccess` reads the native registry and applies the Adapter's MCP exposure resolver to abilities from Core, this plugin, and other providers. It preserves the original `WP_Ability` objects and exact IDs. Adapter infrastructure follows separate approval rules; this plugin's theme-wide Flynt component registry is not offered on the managed endpoint. Consent and access changes offer eligible IDs; discovery, details and execution are restricted to the same current catalog and exact approval. An ability that becomes privately exposed or unavailable cannot run merely because its ID was saved.

`Utils/EditorialContent` limits first-party content operations to native posts and pages, with media limited to unattached items or attachments associated with those types. Post-backed navigation, reusable blocks, site styles and arbitrary custom post types are outside scope. ACF operates on applicable fields on an admitted post or page. Draft preview issuance and opening both require an admitted target. Native saves can affect related records through configured ACF relationships or installed hooks; these first-party bounds restrict direct targets, not the effects of the site's code or the behavior of another provider's approved ability.

An approval covers tools, resources and prompts. HTTP listing, details and retrieval require their exact backing ability to be allowed and the provider's native checks to pass. Direct Adapter components without backing abilities aren't implicitly authorized. Registration, discovery and prompt retrieval do not approve or execute suggested tools. Managed local STDIO uses its selected native user and the same provider catalog, without HTTP OAuth or shareable previews. The Adapter's separate default server and direct WordPress routes have their own permissions and do not accept managed OAuth approvals.

### Approval and consent

Native WordPress login authenticates the account owner. A native reader can approve exact offered abilities; declared capabilities determine the choices, not access to particular objects. Application names are self-asserted for all registration methods. The account owner must approve; an administrator cannot consent on someone else's behalf.

Explicit approval or denial completes session-bound, one-use consent and returns only to the validated callback. The application redeems a code with S256 and authenticates a confidential client where applicable. JWT audience is the exact MCP resource, not the client ID; user, client and grant identities remain separate. The client must correlate its own state, issuer and callback.

`Admin/AbilityPresets` derives consent shortcuts from the current choices: Flynt editing intersects the catalog with a fixed set of IDs, and YOLO selects every offered ID. The [`OnMyBehalf/consentAbilityPresets` filter](integrations.md#consent-ability-presets) can change the shortcuts, but their IDs must still come from those choices. Applying a preset checks individual boxes in the existing form; the preset itself is never submitted or stored. New abilities and preset changes cannot expand an existing approval.

Approval validates selected IDs against the current allowed catalog. The enhanced form submits the checked IDs in a single field to avoid PHP's input-count limit; the no-JavaScript form submits individual checkboxes. Cancel has its own form and sends only the transaction binding and explicit denial. For denial, the server ignores unused selections and approval-name fields without enumerating providers; transaction, client, user, session and nonce checks still apply. A valid cancellation consumes the bound one-use transaction and returns `access_denied` with its original state, even when prior choices are stale or the catalog is unavailable. An optional custom approval name must be a scalar UTF-8 string of at most 100 bytes before sanitization. Invalid input fails before writing or consuming consent. Only a nonempty sanitized value that differs from the registered name is saved as the grant's `label`; later ability edits preserve it.

### Native administration

See the [connection guide](usage.md#connect-from-the-application) for the screens and controls. The canonical views are `applications`, `abilities`, `actions`, and `setup`; unknown views fall back to Applications. Type filters the catalog/editor, not the view. Applications distinguishes an exact **Approved ability** filter from advisory **Review access for** context. Setup and the empty Applications page verify the address, OAuth identity, and managed server registration before offering connection details. `Features/McpServer` uses WordPress's native REST initialization to observe successful registration in the Adapter registry. This neither dispatches a REST request nor verifies external reachability. Browsing populated application lists does not initialize REST just to check the server.

Registered uses the client's `issued_at`, not approval time or last use; missing dates show Unknown. Optional personal names are grant labels, not client identity. Bulk Revoke prepares an exact 1–128-target confirmation; final authorization binds the sorted exact set and freshly validates every target before the first serialized write. No activity tracking is added.

Native POST forms check ownership, an application-bound nonce and the exact operation and selection. Saves merge against fresh state under serialization and verify read-back. Native Screen Options are preferences, not policy writes. Applications, Abilities and the per-application editor have distinct native hidden-column preferences; editor choices are shared across that user's approvals. Each list uses only its own native column preferences, including an intentionally empty array. A row save redirects to the result notice and preserves validated list filters. Known rejection differs from attempted-write uncertainty; uncertainty blocks further mutation until reload/inspection. No optimistic success, retry loop or rollback promise is provided.

Personal approvals are managed by their owner. **Edit User** requires native `edit_user` for the target account and permits revocation only. Setup’s **Reset all app connections** requires `manage_options`. The read-only Site Health check also requires the native `view_site_health_checks` capability. See [backup and recovery](usage.md#backup-and-recovery) for reset and initialization.

## Credential lifetime and refresh

League's repository contracts use site-local authoritative InnoDB storage, not transients or duplicate grant stores. Grant records retain exact ID, user, client, resource, selected actions, policy and revocation/lifetime data.

[RFC 9700 §4.14](https://www.rfc-editor.org/rfc/rfc9700.html#section-4.14) informs refresh protection. The implemented profile is not a blanket standards-conformance claim.

Refresh is issued only to a client registered for that grant after code exchange and explicit account-owner consent. Public clients cannot be assumed to protect a client secret. Application names and stored software ownership do not attest publisher identity.

Five-minute access and a rolling 30-day refresh inactivity window are product choices, not RFC requirements. Persistent consent is separate from credential validity. Background refresh counts as activity, not human/browser presence; code-only clients receive no refresh.

League provides authenticated-encrypted refresh credentials and unpredictable identifiers. The plugin stores identifier-to-grant records rather than raw refresh credentials. Serialized redemption marks each refresh used and retains its linkage until the encrypted credential expires.

Authentic, still-unexpired used-refresh replay revokes the bound family, including successor access/refresh authority, even during temporary loss of the existing account's native `read`. Present native eligibility still gates ordinary issuance/use. Expired, unauthentic, unsupported, wrong-client or wrong-resource attempts gain no authority to revoke another family. Restoring permissions cannot revive a revoked family.

Clients must serialize refresh and must not automatically retry a lost exchange response: replay protection cannot distinguish an attacker from a legitimate duplicate. A failed response does not establish rollback. Database uncertainty likewise fails closed without automatic reconnect or mutation retry.

Refresh supports delegated use beyond one short access token without collecting a WordPress password. Rotation, live native authorization, exact approvals and revocation reduce risk; they do not make all available actions low-risk. Users must trust the client, which may receive confidential records or publish content.

### OAuth limitations

- Access credentials are bearers, not DPoP/mTLS sender-constrained tokens. A stolen valid bearer may be usable within its authorized lifetime.
- No mTLS or `private_key_jwt` client authentication. Supported confidential clients use verified secrets; signing access tokens is not asymmetric client authentication.
- No RFC 9207 authorization-response `iss` parameter. Server-side state/issuer checks do not prove external-client mix-up defenses.
- Browser logout/password changes do not revoke OAuth approvals. Explicit revocation, user eligibility/deletion and deactivation have distinct effects; deactivation retains data.
- No client reputation/attestation engine, account-wide product ceiling, immutable audit log or automatic rollback.
- Client storage, TLS termination, trusted proxy headers, internal channels, logging, cache exclusions, request limits, callback handling and login/SSO/2FA need their own review.

Not implementing an optional mechanism is different from meeting every recommendation. Do not infer public/cloud-client, hosting, multisite or future-core compatibility from a component test.

Consent applies restrictive CSP, frame denial and strict-origin referrers. MCP Access leaves core's admin referrer policy intact for native Screen Options. These controls do not certify third-party callbacks, login/SSO pages, extensions or infrastructure logs.

## OAuth key storage

OAuth key storage requires PHP's OpenSSL and Sodium extensions and persistent WordPress `AUTH_KEY` and `AUTH_SALT` constants. Each must be an independently generated, high-entropy string of at least 32 bytes. Runtime uses the configured constants directly. The `wp_salt()` fallback is outside this contract.

Runtime stores the credential bundle in one site-local, non-autoloaded option, `on_my_behalf_oauth_keys`. Its JSON-encoded version-1 envelope contains `version` (integer `1`) and `ciphertext` (base64-encoded nonce followed by ciphertext and authentication tag).

PHP Sodium encrypts the bundle with XChaCha20-Poly1305 using a 32-byte wrapping key derived with PHP's HKDF-SHA256: `AUTH_KEY` is the input key material, `AUTH_SALT` is the salt, and `on-my-behalf/oauth-keys/v1` is the domain-separation context. The encryption authenticates the storage context and version. The plaintext JSON contains `version` (integer `1`) and `keys`: `signing` holds 32 random bytes encoded as lowercase hexadecimal, and `encryption` holds an independent random Defuse key for League's authorization codes and refresh tokens. Both keys stay in memory while in use. There are no key files or plugin master-key constants.

The same WordPress installation issues and verifies access tokens. Both paths use Lcobucci's HS256 (HMAC-SHA-256) with the decoded signing secret. The token header cannot select another algorithm. Anyone with the verification secret can also sign tokens, so it must never be published or shared with clients or external verifiers. Clients treat the bearer as opaque; the JWT claims are authenticated, not encrypted. This site-local format does not implement the RFC 9068 interoperability profile.

The site's prefixed `on_my_behalf_oauth` InnoDB table holds clients, grants, pending consent, codes, access-token and refresh records. A fresh table uses the dedicated WordPress connection's charset and collation. Setup does not alter an existing table; record identity still requires an exact byte match. The `on_my_behalf_oauth_key_fingerprint` option records the original bundle's identity. The `on_my_behalf_oauth_setup_version` option records readiness.

### Setup and retained identity

Native activation can provision a fresh site. On an active site, an administrator can also initialize explicitly from **MCP Access → Setup** when the storage check offers that action. Constructors, reads, ordinary saves and code updates leave stored identity in place. Activation checks the [setup and transport requirements](usage.md#website-setup), verifies InnoDB storage, and uses a site advisory lock to serialize credential provisioning. It reads existing setup evidence uncached and changes the readiness marker directly to `incomplete`, without a deletion window. It verifies the original bundle and fingerprint and confirms read-back before recording readiness as `on_my_behalf_oauth_setup_version='1'`.

Activation generates new keys only for genuinely unprovisioned state. An existing setup marker, key fingerprint or retained authority record, including an access-token record of kind `token`, prevents automatic replacement when the key option is missing. An unreadable or changed bundle also blocks OAuth. When the bundle and fingerprint already exist, activation verifies rather than replaces them.

The OAuth store reads the key and fingerprint options directly through its dedicated database connection, bypassing the WordPress options cache. Inserts for those options are insert-only, which preserves an existing value if another writer creates it first. Read-back also bypasses the options cache, and credential caches are invalidated after the provisioning transaction ends. Credential inserts use the same dedicated connection and provisioning transaction, but the native options table's storage engine and separate readiness/scheduling operations prevent a whole-activation rollback guarantee. A failed activation can leave partial state, so inspect it before another attempt.

The plugin neither reads nor imports credentials from other plugins or development builds. A missing credential option for an established identity blocks authorization until the matching option is restored or the identity is explicitly reset.

Schema installation supports native non-routed `wpdb` on the configured database. Unsupported custom/routed global connections fail before DDL rather than installing on one backend and using another. Runtime retains its dedicated no-reconnect connection; this is not general database-drop-in support. Queries and writes use `wpdb`, including prepared identifiers and values. The dedicated connection reads `mysqli_errno()` only after a failed native `wpdb` query to classify the failure; this call does not execute SQL. See [backup and recovery](usage.md#backup-and-recovery) for site operations.

## Draft preview implementation

A versioned HMAC binds the fixed expiry and the exact site, MCP resource, draft ID and approval ID. It uses a preview-specific key derived from the WordPress `AUTH_KEY` and `AUTH_SALT` already required by OAuth. The URL uses `on_my_behalf_preview_id` and `on_my_behalf_preview_token`. There is no compatibility path for older permanent or unsigned links. Issuing and opening links creates no per-link storage, OAuth bearer exchange, login cookie, or change to the viewer’s native identity. The optional sign-in is ordinary WordPress login. There is no individual link revocation. WordPress authentication-salt rotation invalidates links but also affects native authentication. Cloned environments should have distinct keys and salts.

The URL uses a native preview permalink and honors WordPress preview URL filters that retain `preview=true`. The endpoint requires that marker so page caches that recognize native preview links also recognize these requests. Only the matching main singular GET/HEAD query is authorized. A detached result crosses core’s draft visibility check; the saved draft’s actual status is restored before rendering. Opening a link does not change the stored or cached post status or enable revision-preview context. Unrelated query parameters, such as tracking tags, are allowed. Secondary queries, search, feeds, REST, admin, and editing/publishing authority are outside the link’s scope. Ordinary WordPress signed-in Preview is unchanged. Native password protection still applies. Theme and plugin behavior, including forms and scripts, remains active; this is not a sandbox.

See [using draft previews](usage.md#draft-previews) for expiry, revocation and deployment precautions.

## Provider content

[Native APIs](integrations.md#native-apis) own defaults, validation and complete records. Existing objects supply their context; ambiguous collection scope requires explicit input. [Content writes](integrations.md#content-writes) preserve omitted properties and native hooks/history. ACF saving follows `wp_update_post(..., true, false)` → `acf_save_post()` → `wp_after_insert_post()`. Locks remain advisory; exceptions can follow partial persistence.

[Flynt integration](integrations.md#flynt) reads the initialized registry, not a component-to-layout mapping or renderer. [Draft previews](usage.md#draft-previews) show current saved drafts through the native frontend.

The three Flynt Markdown bodies are runtime inputs, not disposable documentation. Fixed sibling files are read with a local `WP_Filesystem_Direct` instance after permission/availability checks; missing or blank files return errors. Prompts keep user input in a separate JSON message, without interpolation. Labels/descriptions/errors use gettext; long Markdown bodies remain English.

See [development](development.md) for the scoped runtime build and verification boundaries.
