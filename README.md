# On My Behalf – MCP Access

On My Behalf – MCP Access connects MCP applications to WordPress. Choose which abilities each application can use on your behalf. WordPress still controls what your account can read or edit, and the official MCP Adapter handles the connection.

## Requirements

- WordPress 7.2 or later on a single-site installation.
- PHP 8.3 minimum with OpenSSL, mbstring and Sodium, and an InnoDB database.
- The official [MCP Adapter](https://wordpress.org/plugins/mcp-adapter/) 0.7.2 or later.
- HTTPS for normal connections. See the [loopback HTTP development exception](docs/usage.md#local-http-development-exception).
- Persistent WordPress `AUTH_KEY` and `AUTH_SALT` constants. See the [key storage requirements](docs/architecture.md#oauth-key-storage).

The built-in content, media and revision abilities work without ACF or Flynt. Optional integrations add ACF field editing and Flynt component guidance.

## Installation

1. Place a source checkout in `wp-content/plugins/on-my-behalf-mcp-access/` and run `composer install && composer build:oauth` from that directory.
2. Activate MCP Adapter and **On My Behalf – MCP Access**.
3. Copy the managed server address from **Users / Profile → MCP Access → Setup**. Connect your application and approve only what it needs.

Bundled abilities are off by default for MCP. To expose them, you can use the optional [WordPress AI](https://wordpress.org/plugins/ai/) **MCP Access** experiment or another integration that sets native MCP exposure. [Review what happens when exposure changes](docs/usage.md#website-setup).

Installable packages already include the scoped libraries. A checkout or GitHub's automatic source ZIP requires a build. Use [PHP 8.3 to build from source](docs/development.md#setup-from-a-fresh-checkout); the current Composer lock cannot be installed on PHP 8.6.

## Usage

Approve individual tools, resources, and prompts that WordPress or an installed plugin makes available for MCP. On My Behalf also provides editing tools for posts, pages, media, and optional ACF and Flynt. WordPress and the originating provider still check your permissions for each operation.

In **Setup**, use **Copy setup instructions** for your agent or **Copy address** to configure your MCP application yourself. Sign in to WordPress and select only the abilities the application needs. To allow or remove abilities later, or to revoke the connection, open **Applications**.

To disconnect everyone’s apps, see [Reset all app connections](docs/usage.md#reset-all-app-connections). For more on setup and draft previews, see [Usage](docs/usage.md). The [listing FAQ](readme.txt) covers privacy and retained data.

## Limitations

- Your MCP application must support public-client registration and OAuth authorization code with S256 PKCE. Refresh support is needed to stay connected beyond the initial access token.
- Approval does not grant capabilities the WordPress account lacks. Authorized operations can still return sensitive content or change published content. Use clients you trust.
- Shareable links show the latest **saved draft**, not unsaved changes or a private version of a published page. Anyone holding a valid link can open it during its one-hour lifetime while the approval remains valid and the approving account can still edit the draft.
- Multisite and network activation are not supported. Deactivation and deletion retain connection data. See [retention and removal](docs/usage.md#retention-and-removal).

## Development

Follow the [development setup](docs/development.md#setup-from-a-fresh-checkout), then run `composer test` and `composer lint`. The default tests do not need a running WordPress site.

See [development and release instructions](docs/development.md), [architecture](docs/architecture.md), and [integration contracts](docs/integrations.md).

## License

GPLv3 or later. See [LICENSE](LICENSE). Bundled dependencies retain their own licenses.
