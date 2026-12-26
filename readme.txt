=== On My Behalf – MCP Access ===
Contributors: timohubois
Tags: mcp, abilities, oauth, access-management
Requires at least: 7.2
Tested up to: 7.2
Requires PHP: 8.3
Requires Plugins: mcp-adapter
Stable tag: 1.0.0
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Connect MCP apps to WordPress and choose what each app can do on your behalf.

== Description ==

On My Behalf – MCP Access lets you connect an MCP application to your WordPress account and approve just the abilities it needs. For example, you can let an application help edit a draft without approving every available action. WordPress still checks what your account can do.

**Features**

* Choose which MCP-enabled WordPress and plugin abilities each application can use. None are selected in advance.
* Browse available abilities and review, change or revoke your approvals under **Users / Profile > MCP Access**.
* Work with WordPress posts, pages, media and revision history when you allow the relevant abilities.
* Share a preview of a saved draft through your site's theme.
* Work with ACF fields and Flynt editorial guidance when those integrations are available.

On My Behalf uses the official MCP Adapter. It is not an AI service or a hosted connector. You bring a compatible MCP application and decide what access to allow.

== Installation ==

1. Install and activate the [MCP Adapter](https://wordpress.org/plugins/mcp-adapter/) 0.7.2 or later.
2. Install and activate **On My Behalf – MCP Access** through **Plugins > Add New**, or upload an installable plugin ZIP using **Upload Plugin**.
3. Open **Users / Profile > MCP Access > Setup**. Use **Copy setup instructions** or **Copy address**.
4. Start the connection in the application, sign in to WordPress and select the abilities you want to allow. You can change or revoke an approval later under **Applications**.

Use a single-site WordPress installation over HTTPS, with OpenSSL, mbstring, Sodium and InnoDB. The site needs persistent WordPress AUTH_KEY and AUTH_SALT constants, each an independently generated, high-entropy string of at least 32 bytes. If Setup cannot offer a connection, a site administrator can check **Tools > Site Health > Status** for details. A healthy connection check appears under **Passed tests**.

== Frequently Asked Questions ==

= Which applications can connect? =

Use an MCP application that supports OAuth discovery, Dynamic Client Registration (DCR), and authorization code with S256 PKCE. It also needs refresh-token support to stay connected when its initial access token expires. Enter the address in the application, not in a browser. Application names are supplied by the apps, not verified by WordPress.

= Do I need WordPress AI? =

No. On My Behalf uses the abilities the MCP Adapter exposes. The bundled editing tools, prompts and resources are off by default for MCP. To enable them, you can use the optional [WordPress AI](https://wordpress.org/plugins/ai/) experiment in **Settings > AI** and choose abilities under **Tools > MCP Access**. For app approvals, use the address in **Setup**. The Adapter’s separate default server, when enabled, does not enforce On My Behalf approvals.

= What happens if site-wide exposure changes? =

Hiding an ability stops its use while the exposure setting applies. Provider defaults can return if you disable WordPress AI or its experiment, or if another plugin loads abilities before the settings apply. A previously hidden ability can then be used again if the app still has approval and the account has permission. Revoke the approval to prevent that.

= Do I need ACF or Flynt? =

No. The built-in WordPress content abilities work without either. ACF adds per-post field discovery and editing; Flynt adds editorial guidance for composing and editing pages.

= What can an approved app see or change? =

An app can act remotely as you, even while you’re signed out, using only the MCP-enabled abilities you approve and only where your WordPress account and the provider allow it. Depending on the site and installed plugins, approved abilities can send private data to the app or change live content, other records, or site settings. Review each ability and approve only applications you trust. Our own content tools target posts, pages, eligible media, and applicable ACF fields.

Revoking an approval stops future access through that approval. Other approvals for the same app stay in place. Revocation does not undo completed changes.

= Who can open a draft preview link? =

Anyone with the URL can view the latest saved draft for one hour, while the app still has permission to create preview links and the approving account can edit the draft. The link does not show unsaved changes, create a private copy of a published page, or make uploaded media private.

After one hour, a WordPress user who can edit the draft can still sign in and open the same URL. Other people need a fresh link. Revoking the approval stops its links; disallowing preview access blocks them while that action is disallowed. Treat the URL as private and keep preview requests out of page caches and CDNs.

= Does the plugin send content to an AI service? =

The plugin has no telemetry and does not call an AI provider. An app you approve can receive data from your site and may send it to its own provider. Review the application's privacy policy and settings before connecting it.

= What happens when I deactivate or delete the plugin? =

Deactivation stops the connection endpoint, but deactivation and deletion retain registrations, approvals and the plugin's OAuth data. The site stores its OAuth signing and encryption keys encrypted using its WordPress authentication secrets. Routine plugin updates do not need fresh approval. A changed MCP address needs a fresh connection, and changing the site's authentication keys can block existing connections.

Permanent removal of retained data is a separate site maintenance task.

= How do I disconnect apps? =

Use **Revoke** on the **Applications** tab to withdraw an approval. An app can have more than one approval, so revoke each affected approval and disconnect the app. To disconnect everyone’s apps, a site administrator can open **Setup > Reset all app connections** and choose **Review reset**. Nothing changes until you confirm. Resetting doesn’t undo changes apps made.

App connections stay off after the reset. If you suspect a breach, secure the WordPress site first. When you’re ready, click **Set up application connections** in **Setup**. Users can then reconnect and approve their apps again.

= Does it support Multisite? =

No. Multisite and network activation are not supported.

== Want to contribute? ==

Report issues or contribute on [GitHub](https://github.com/timohubois/on-my-behalf-mcp-access/).

== Changelog ==

= 1.0.0 =
* Initial release: per-application approval for WordPress abilities, built-in editorial tools and draft previews, and optional ACF and Flynt integrations.
