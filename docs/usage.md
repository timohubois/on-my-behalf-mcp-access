# Usage

Connect a compatible MCP application, approve only the abilities it needs, and review or revoke its access in WordPress. See the [listing FAQ](../readme.txt) for installation, privacy and limitations.

## Website setup

Use a single-site installation with the packaged runtime and the [required WordPress authentication constants](architecture.md#oauth-key-storage). HTTPS is the normal transport. The [local HTTP exception](usage.md#local-http-development-exception) is strictly private/loopback-only; some clients still require HTTPS. An [explicit MCP origin](usage.md#optional-mcp-origin) can change machine addresses without changing native website login. Use a hostname or a supported IPv4 address for the website URL. A literal IPv6 website URL such as `http://[::1]:8084` is not supported because WordPress's native safe redirects reject it.

Activate MCP Adapter and On My Behalf. The managed server follows the Adapter’s effective exposure settings. Core and other providers may expose abilities by default. All bundled abilities start off for MCP.

**Optional:** To configure exposure with [WordPress AI](https://wordpress.org/plugins/ai/) (tested with 1.6.0), enable **MCP Access** under **Settings → AI**. In **Tools → MCP Access**, search for `on-my-behalf` and enable only the abilities you need. These settings also affect the Adapter’s default server, which does not enforce On My Behalf approvals. Connect using **Users / Profile → MCP Access → Setup** instead.

**Before disabling WordPress AI or the experiment**, review saved approvals. Provider defaults can return, including for previously hidden abilities. This can also happen if another plugin loads abilities before the exposure settings apply. Hiding an ability does not revoke it: a still-approved app can use it again if exposed and permitted. Revoke the approval to prevent that.

Native plugin activation prepares and verifies OAuth. Only activation or explicit initialization can provision storage and keys. **Setup** verifies the connection address, stored OAuth identity and MCP server registration before showing connection details. If setup is blocked, the page explains what to do next. Administrators can check **MCP application connections** under **Tools → Site Health → Status** without changing anything. A healthy result appears under **Passed tests**. This checks local readiness, not whether an external app can reach the site. If **Setup** shows **Set up application connections**, an administrator can use that button to let people connect their apps. **Manage access** verifies the stored OAuth identity before offering **Allow**. You can still remove or revoke an approval when credentials cannot be verified. Missing original keys are never silently replaced. See [backup, recovery and planned rotation](usage.md#backup-and-recovery) for the administrator's choices. Blockers appear in MCP Access; native Help explains the appropriate user and administrator steps.

## Connect from the application

1. Open **Users / Profile → MCP Access**. If your account can connect and the site is ready, **Setup** shows **Connect an application**. If you have no approvals yet, **Applications** shows the same card as **Connect your first application**.
2. Use **Copy setup instructions** and paste the prompt into your agent for help connecting. **View setup instructions** reveals selectable text even without JavaScript. If the agent cannot configure MCP, add the **Server address** under **Set up manually** to your application's MCP connection settings and start the connection there. The application discovers and registers automatically.
3. Sign in through native WordPress login.
4. Review the unverified app name, your account and where WordPress will return you. The full return address is under **Connection details**. Select only the abilities the app needs. The screen offers abilities whose declared WordPress capabilities your account has; all start unchecked. WordPress still checks access to the actual content when the app acts. You can optionally name this approval in your Applications list.
5. Approve and return to the application. It completes the S256/code exchange for the exact resource.

Registration alone grants no account access. After approval, an app can use its approved abilities remotely as you, without asking again and even while you’re signed out. What it can see or change depends on your choices and current WordPress and provider permissions. This can include private data and administrative actions. Approve only applications you trust.

Do not use the return address as a connection launch URL, paste credentials into chat or consent for another account. A direct browser visit to the MCP address normally returns 401: it is an authenticated connection endpoint, not a web page.

### Review the request

When Flynt guidance and ACF saving are available to your account, **Flynt editing** can select the available abilities for content creation and editing, ACF fields, media, revisions and shareable draft previews. This can allow edits to live content and links that let anyone with the URL view a draft. The Flynt shortcut does not select Trash or Restore from Trash.

**YOLO** adds every ability offered to your account, including eligible WordPress and third-party abilities. Depending on the providers, this can expose private data or settings, change live content, move content to Trash or create shareable draft links. Both shortcuts only check boxes. You can uncheck any ability before approving, and the approval does not include abilities added later.

The provider's read-only labels are hints, not permission rules or promises about what an application can share. Search matches titles, IDs and descriptions. **Review selected abilities** shows every selected ability with its description and type, including choices hidden by the search. You can remove individual choices before approving. Approving with nothing selected grants no abilities. Without JavaScript, use the same individual checkboxes and the native approval form. If WordPress reports that the consent form was incomplete, use your browser’s Back button and try again with fewer abilities or with JavaScript enabled.

**Approval name** is optional. It labels this approval in your Applications list; it doesn't change the name supplied by the app. A blank name uses the app's registered name.

## Manage your approval

- **Applications** lists your account's supported approvals, not live connections. Personal labels do not verify software identity; callback addresses are identifying context, not trusted links. A site operator who can edit another user may revoke that user's approvals from **Edit User**, but cannot approve an app or change its allowed abilities on their behalf.
- **Abilities** lists MCP-exposed tools, resources and prompts from the available providers. **Mine** shows what your account can approve and is the default when it differs from **All**, the site's full MCP catalog. Search, type and category only affect the list. Prompt retrieval neither runs nor approves suggested tools. Site administrators with `manage_options` can enable **Required capabilities** in **Screen Options**. **None declared** means the provider listed no minimum capabilities here; it may still check permissions when an ability runs.
- **Manage access** shows abilities your account can allow and any still-listed abilities you already allowed. **Approved** and **Not approved** filter by saved approval. If your account loses a required capability, **Status** shows **Unavailable** and **Approval saved**; you can still **Disallow** the ability. Checkboxes select rows; explicit Allow/Disallow or bulk Apply changes only those exact IDs. Off-page and unselected approvals are unchanged.
- Catalog links open an approval editor, a filtered Applications list or advisory **Review access for** context. With no available approval they lead to Setup. No navigation link preselects permission checkboxes or grants access.
- An ability that is no longer offered cannot run. Its saved approval can apply again if the provider offers the same ability ID. Revoke the approval if you want to remove those saved choices.
- **Revoke** withdraws the selected approval and its credential authority, without undoing completed edits. Other approvals for the same app remain in place. If you no longer trust the app, review and revoke all its approvals, and disconnect it there as well.

Native search/sort/paging, Screen Options, Help and no-JavaScript forms remain available. List preferences are separate for Applications, Abilities and the editor; they are not policy changes. If a save has an uncertain outcome, reload/inspect before another mutation.

## Reconnect

Approval persists separately from the credentials the app uses. An app that cannot refresh its credentials needs a new connection when its access token expires. See [credential lifetime](architecture.md#credential-lifetime-and-refresh) for the details.

If the MCP address changes, copy its new value from **Setup** and reconnect from the application. An old-address approval cannot grant access at the new address. It remains available to revoke.

## Draft previews

An approved application can use **Create agent preview link** if the approving account can edit the draft post or page. Ask before sharing a draft without WordPress login. Trusted local STDIO and direct native calls do not issue shareable links; editors can use WordPress's normal signed-in Preview instead.

Anyone holding the link can open it without signing in for **one hour after issuance**. It renders the latest saved draft through the native WordPress frontend and the active theme, including ACF where the theme uses it. It is not a frozen snapshot, an unsaved or revision preview, or approval to publish. The target must still be a saved draft of a frontend-viewable post or page. Saving changes to an already published page is not a private working copy.

Every open checks the signature and the same live approval and application registration. The preview action must still be exposed through the Adapter and included in that approval. Before expiry the link grants access only while the approving WordPress account remains eligible and able to edit this specific draft. There is no cached authorization across opens. Revoking the approval stops its links; a new approval does not reactivate them. Disallowing the preview action blocks opens while it is disallowed. If preview is reallowed **on the same approval** before expiry, an existing link can grant access again. The same applies if eligibility or object permission returns, or the post returns to draft status before expiry.

After expiry the URL no longer grants access, but a WordPress user who can edit that draft can still use the same URL and see the same saved preview. A signed-out visitor can follow **Sign in to WordPress** and return to it after WordPress login. People without edit permission need a new link; an approved application can request one without extending the existing link. Invalid, revoked or disallowed links do not offer this handoff. WordPress’s own Preview button remains available to editors.

### Cache and privacy

Use HTTPS and treat the full URL as a secret until expiry. The token stays in the URL: redact it from logs, analytics, traces and error reports. Keep the full preview URL unchanged, including WordPress’s `preview=true` parameter. Responses send private/no-store caching, no-referrer and noindex/nofollow/noarchive headers. Caches can run before WordPress or ignore the response headers: configure CDNs, proxies and full-page caches to bypass requests with either `on_my_behalf_preview_id` or `on_my_behalf_preview_token`. Protecting draft HTML does not make uploaded-media URLs private.

## Server addresses

On a normal installation, copy the server address from **MCP Access → Setup**. WordPress supplies it from the site's existing configuration. You don't need an extra constant.

### Local HTTP development exception

The default single-origin exception needs no `WP_ENVIRONMENT_TYPE`, plugin checkbox or custom constant. Its guards use the actual configured URLs and request, not a claim that an environment is “local”. An optional configured MCP origin is described below; it does not relax the HTTP boundary.

- By default, all seven advertised/canonical URLs—MCP resource, issuer, authorization, token, registration and both metadata URLs—must use HTTP and share one normalized scheme/host/port origin. Mixed HTTP/HTTPS or different local origins without the explicit exception below are rejected. HTTPS deployments retain the existing HTTPS policy.
- For a local HTTP website, use `localhost`, a valid `*.localhost` hostname or literal `127.0.0.1`. There is no DNS-resolution, arbitrary `.test`, private/LAN network, alternate numeric IP or remote-development-domain exception.
- Each HTTP request must have actual peer `127.0.0.1` or `::1`, and a structurally valid Host matching its entry point's configured origin, including the effective port. Machine API requests use the resource origin; native browser/admin requests use the website origin. Forwarded headers do not repair either check.
- Native clients may omit Origin. If present, Origin must be a valid HTTP/HTTPS loopback origin with no path/query, credentials or fragment; opaque `null`, malformed and non-local origins are rejected. Local browser tools may use another loopback hostname/port: this is not an exact server-origin requirement and does not assert that other local software is trusted.
- One shared policy covers activation, native OAuth REST permission callbacks, standalone consent before login, code/token/refresh validation, managed MCP bearer enforcement and new-access administration. Invalid browser Origin receives HTTP 403 through the native permission/authentication callbacks. Unsupported transport fails closed before protocol processing.
- CLI activation has no incoming browser/HTTP request to validate, but must validate every configured URL and satisfy all normal storage/original-key/read-back prerequisites. Web activation additionally validates the incoming request.
- Incoming Host values never select resource/issuer identity, and saved grants are never migrated or rebound. A change from HTTP to HTTPS (or another resource URL) requires fresh authorization. The transport exception does not change application approval or native permissions.

### Optional MCP origin

Set `ON_MY_BEHALF_ORIGIN` only when MCP apps need a different base address from the one people use to sign in to WordPress. For example, a site might use `https://www.example.com` for WordPress and route MCP traffic through `https://mcp.example.com` to the same installation. On a local development machine, a client might need `http://127.0.0.1:8084` instead of `http://site.localhost:8084`. An HTTP override works only within the loopback rules above.

For a standard installation, add this to `wp-config.php` before WordPress loads, using your own address:

```php
define('ON_MY_BEHALF_ORIGIN', 'https://mcp.example.com');
```

Supply the scheme, host and optional port, not the full MCP endpoint URL. WordPress generates the endpoint paths and keeps the existing website and login addresses. This constant doesn't set up DNS, routing or TLS. It works with any WordPress setup that defines it before plugins load; putting a value in `.env` alone does not define the PHP constant.

Leave the constant undefined to use the normal WordPress addresses. If the configured value is invalid, MCP connection setup becomes unavailable rather than falling back to another address. Changing an existing MCP address requires users to connect and approve again.

- Site code can [filter the explicitly configured origin](integrations.md#mcp-origin) before validation. An environment label or boolean enable flag is not permission to use HTTP.
- The origin cannot include a path, query, credentials or fragment. A trailing slash is accepted. WordPress's native paths and query routes are preserved.
- **HTTPS:** the website and configured machine origin must both use HTTPS. A separate configured HTTPS host/port is supported. Its routing and TLS must reach this installation. With an explicit override, requests must use TLS and the exact Host/port of their entry point.
- **HTTP:** the website must use `localhost`, a valid `*.localhost` hostname or literal `127.0.0.1`; the separate machine origin must be exact `localhost`, `127.0.0.1` or `[::1]`, on the same effective port. Actual peers must be exact loopback and the existing browser-Origin checks still apply. Mixed schemes, LAN addresses, arbitrary DNS names, proxies and public tunnels are not an HTTP exception.
- MCP resource, issuer, registration, token and metadata use the configured origin. Native login, consent, access management, public connection guidance, other REST endpoints, content and media keep their website addresses. The native website REST, home and admin URLs must share their website origin for this override. There is no global URL or Host-header rewrite.
- Verify that the configured address actually reaches this installation before connecting an app. The plugin doesn't check this over the network.

**Local HTTP deployment prerequisite:** bind the server to loopback and do not publish it through a proxy or tunnel. A loopback proxy peer does not prove that the upstream caller is local; PHP cannot establish listener isolation or detect a public proxy that rewrites Host and omits Origin. Request checks are defense in depth, not a guarantee of private deployment.

**Standards and compatibility:** HTTP authorization servers are a development accommodation, not equivalent production or standards-conforming HTTPS support. [RFC 8414 §2](https://www.rfc-editor.org/rfc/rfc8414.html#section-2) requires an HTTPS issuer, and MCP/OAuth clients may refuse HTTP discovery or token endpoints even when On My Behalf – MCP Access allows them. Verify the intended client and listener/proxy isolation separately. The separate literal-loopback *client callback* exception is unchanged and still does not allow `localhost` HTTP callbacks.

## Backup and recovery

For backups and a move of the **same site**, preserve the database and retain its matching `AUTH_KEY` and `AUTH_SALT` in protected configuration. Restoring an established setup requires the matching key option and both constants. An older restore can lose later revocations and permission changes. Keep client traffic off until you reconcile those changes or reset access. Encryption protects the bundle in a database-only disclosure. PHP code with access to the matching configuration can decrypt it.

### Reset all app connections

To withdraw specific app approvals, use **Revoke** on the **Applications** tab. To disconnect everyone’s apps, a site administrator can open **MCP Access → Setup → Reset all app connections** and choose **Review reset**. Nothing changes until you confirm. Resetting doesn’t undo changes apps made.

For immediate containment when you cannot complete a reset, deactivate the plugin on the affected site. This stops its managed endpoints and preview links without deleting the approvals. It does not stop independent endpoints provided by other plugins or undo work already performed. If you must reactivate to revoke approvals or reset the OAuth identity, first have your host block external access to the site, or use an isolated maintenance environment on the affected site. Keep client traffic blocked until you have confirmed the intended revocation or reset.

Once reset closes app connections, existing shared draft links are blocked even if the reset is interrupted. App connections stay off after the reset. This only stops access through On My Behalf. If you suspect a breach, secure the WordPress site and affected accounts before turning app connections back on.

When you’re ready, click **Set up application connections** in **Setup**. The plugin creates new connection keys for the site. Users can then reconnect and approve their own apps again. The reset keeps app registrations but invalidates old approvals, credentials and pending consent.

## Deployments, moves and copies

- **Local → staging → production:** Promote plugin code, not the database or configuration from the earlier environment. Use a separate client connection and OAuth identity in each environment. Use HTTPS on staging and production; loopback-only HTTP is a local development exception.
- **Code update or host move:** Keep the destination site's OAuth table, three options, matching secrets, public MCP address and OAuth issuer. Routine updates do not require new approvals. New abilities are never added to existing approvals automatically.
- **New MCP address:** Existing approvals stay bound to the old address. In **Applications**, users can revoke these approvals, but they cannot grant access at the new address. Copy the new address from **Setup**, change or recreate the connection in the client, and approve again in WordPress. An old address that still serves the old site is a separate connection; retire it if it should no longer serve requests.
- **Staging or local database refresh:** Exclude the source site's prefixed `on_my_behalf_oauth` table and the rows `on_my_behalf_oauth_keys`, `on_my_behalf_oauth_key_fingerprint` and `on_my_behalf_oauth_setup_version` from its options table. Do not copy the source site's authentication secrets or MCP origin configuration. Preserve the destination's OAuth state only if its WordPress user IDs still identify the same accounts. Otherwise leave OAuth state out of the refreshed site and run Setup before allowing client traffic; users then connect and approve independently. Check that the destination has its own address and that its cleanup event is scheduled after initialization. Never restore a staging or local snapshot as production approval data.

## Planned WordPress secret rotation

Changing either `AUTH_KEY` or `AUTH_SALT` makes the saved OAuth keys unreadable. There is no automatic re-encryption. Other WordPress authentication settings can affect login, but are not used to encrypt this bundle.

For a planned rotation, schedule a maintenance window, back up the matching database and configuration, and warn users that their apps will need fresh approval. [Review and confirm the site-wide reset](#reset-all-app-connections), rotate the WordPress secrets, then sign in again and choose **Set up application connections** on the Setup tab. Verify the connection status in **Tools → Site Health** before users reconnect.

If the secrets have already changed, see **MCP application connections** in **Tools → Site Health** for details. Recover the matching original configuration only if it is still trusted and continuity is required. If the secrets may be compromised, do not restore them to keep connections alive; review a reset under the new trusted configuration instead. If a maintenance action reports an uncertain outcome, check current state before retrying.

## Retention and removal

Native deactivation stops the endpoint and clears the `on_my_behalf_oauth_cleanup` scheduled event. Deactivation and native plugin deletion retain the OAuth table and all three plugin options. A later deliberate activation verifies retained identity before enabling OAuth and attempting to reschedule cleanup. Users can revoke their own supported approvals through Applications.

Cleanup is scheduled on a best-effort basis through WP-Cron. It removes recognized expired authorization codes, access-token records, refresh records and consent transactions for the current OAuth identity. A separate bounded batch removes expired unused dynamic registrations and rate records belonging to that identity. Expiry is enforced without waiting for cleanup. Cleanup preserves approvals, registrations retained by approval, unrecognized records and records not marked with the current identity. A passed connection check in Site Health does not verify that cleanup is scheduled or running.

A deliberate purge requires a trusted site operator and a maintenance window with no OAuth traffic. Before removal, users can revoke supported approvals and disconnect their clients. Preserve the database and matching configuration if recovery is required.

1. Deactivate the plugin and verify that the `on_my_behalf_oauth_cleanup` event is cleared.
2. Remove only this site's `on_my_behalf_oauth_keys` option and verify its absence.
3. Remove this site's exact prefixed `on_my_behalf_oauth` table, `on_my_behalf_oauth_setup_version` and `on_my_behalf_oauth_key_fingerprint`.
4. Verify the intended table, options and event are absent before deleting the plugin. Inspect partial failures before proceeding. Review retained backups separately under the site's retention policy.

Scope removal to those exact records. Leave shared WordPress storage, other plugins’ data and WordPress authentication configuration untouched.
