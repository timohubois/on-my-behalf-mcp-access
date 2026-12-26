#!/usr/bin/env bash
# Run WordPress integration checks against the staged plugin, never an existing installation.
set -euo pipefail

usage='Usage: bash tests/support/native-wordpress.sh WORDPRESS_SOURCE STAGED_PLUGIN'
[[ $# == 2 ]] || { printf '%s\n' "$usage" >&2; exit 2; }
source_root=$(realpath "$1")
stage=$(realpath "$2")
repo=$(cd "$(dirname "$0")/../.." && pwd -P)
wp_cli=${WP_CLI_BIN:-wp}
if [[ -n ${MARIADB_BIN:-} ]]; then
  export PATH="$MARIADB_BIN:$PATH"
fi
if [[ ! -r $source_root/wp-includes/version.php || -e $source_root/wp-config.php ||
      ! -r $source_root/wp-content/themes/twentytwentyfive/style.css ||
      ! -r $stage/on-my-behalf-mcp-access.php || ${stage##*/} != on-my-behalf-mcp-access ]]; then
  printf '%s\n' 'Use a fresh core source download with its bundled theme and the staged plugin directory.' >&2
  exit 2
fi

umask 077
owned=$(mktemp -d /tmp/on-my-behalf-native.XXXXXXXX)
export ON_MY_BEHALF_TEST_ROOT="$owned" WP_CLI_CONFIG_PATH=/dev/null
cd "$owned"
socket="$owned/mysql.sock"
db_pid=''
http_pid=''
cleanup() {
  if [[ -n "$http_pid" ]]; then
    kill "$http_pid" 2>/dev/null || true
    wait "$http_pid" 2>/dev/null || true
  fi
  if [[ -n "$db_pid" ]]; then
    kill "$db_pid" 2>/dev/null || true
    wait "$db_pid" 2>/dev/null || true
  fi
  rm -rf -- "$owned"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

mariadb-install-db --no-defaults --datadir="$owned/data" --auth-root-authentication-method=normal \
  >"$owned/install.log" 2>&1 || { tail -30 "$owned/install.log" >&2; exit 1; }
mariadbd --no-defaults --datadir="$owned/data" --socket="$socket" --skip-networking \
  --pid-file="$owned/mariadb.pid" --log-error="$owned/mariadb.log" &
db_pid=$!
for ((i = 0; i < 100; i++)); do
  if mariadb-admin --no-defaults --socket="$socket" -u root ping >/dev/null 2>&1; then break; fi
  sleep 0.1
done
if ! mariadb-admin --no-defaults --socket="$socket" -u root ping >/dev/null 2>&1; then
  tail -30 "$owned/mariadb.log" >&2
  exit 1
fi

# Public fixture packages, independent of anyone's installed plugins or checkout.
for artifact in ai.1.6.0 mcp-adapter.0.7.2 secure-custom-fields.6.9.10 acf-hide-layout.1.2.1 wordpress-seo.29.0; do
  curl --fail --silent --show-error --location --retry 2 --max-time 60 \
    "https://downloads.wordpress.org/plugin/$artifact.zip" -o "$owned/$artifact.zip"
done
curl --fail --silent --show-error --location --retry 2 --max-time 60 \
  https://github.com/flyntwp/flynt/releases/download/v2.1.2/flynt-v2.1.2.zip -o "$owned/flynt.zip"

wp_site() {
  # WP-CLI 3 can select an administrator automatically in its default context.
  "$wp_cli" --context=cli --path="$site" "$@"
}

install_site() {
  local name=$1 password
  site="$owned/sites/$name"
  mkdir -p "$site/wp-content/plugins/on-my-behalf-mcp-access" "$site/wp-content/themes/twentytwentyfive" \
    "$site/wp-content/uploads"
  rsync -a --no-links --exclude='/wp-content/' "$source_root/" "$site/"
  rsync -a --no-links "$source_root/wp-content/themes/twentytwentyfive/" "$site/wp-content/themes/twentytwentyfive/"
  rsync -a --no-links "$stage/" "$site/wp-content/plugins/on-my-behalf-mcp-access/"
  # The two names are constants supplied below, not user input.
  mariadb --no-defaults --socket="$socket" -u root -e "CREATE DATABASE $name;"
  {
    printf "%s\n" "define('WP_ENVIRONMENT_TYPE', 'development');" "define('WP_DEBUG', true);" \
      "define('DISABLE_WP_CRON', true);" "define('WP_HTTP_BLOCK_EXTERNAL', true);" \
      "define('WP_ACCESSIBLE_HOSTS', '127.0.0.1');" \
      "define('WP_DISABLE_FATAL_ERROR_HANDLER', true);" "define('WP_DEBUG_LOG', true);" \
      "define('WP_DEBUG_DISPLAY', false);" \
      "ini_set('zend.exception_ignore_args', '1');"
    php -r 'foreach (["AUTH_KEY", "SECURE_AUTH_KEY", "LOGGED_IN_KEY", "NONCE_KEY", "AUTH_SALT", "SECURE_AUTH_SALT", "LOGGED_IN_SALT", "NONCE_SALT"] as $key) { printf("define(%s, %s);\n", var_export($key, true), var_export(bin2hex(random_bytes(32)), true)); }'
  } | wp_site config create --dbname="$name" --dbuser=root --dbhost="localhost:$socket" \
    --dbcharset=utf8mb4 --dbcollate=utf8mb4_swedish_ci --skip-salts --skip-check --extra-php --quiet
  password=$(php -r 'echo bin2hex(random_bytes(24));')
  wp_site core install --url=https://on-my-behalf.test --title='Disposable integration fixture' \
    --admin_user=fixtureadmin --admin_email=fixture@example.test --admin_password="$password" --skip-email --quiet
  wp_site theme activate twentytwentyfive --quiet
  unzip -q "$owned/mcp-adapter.0.7.2.zip" -d "$site/wp-content/plugins"
  wp_site plugin activate mcp-adapter on-my-behalf-mcp-access --quiet
  if [[ $name == block ]]; then
    ON_MY_BEHALF_EXPECT_DEFAULTS=1 check wordpress-ai
  fi
  unzip -q "$owned/ai.1.6.0.zip" -d "$site/wp-content/plugins"
  wp_site plugin activate ai --quiet
  wp_site option update wpai_feature_mcp-adapter_enabled 1 --quiet
  editor_password=$(php -r 'echo bin2hex(random_bytes(24));')
  wp_site user create fixtureeditor editor@example.test --role=editor --user_pass="$editor_password" \
    --porcelain >/dev/null
  local home
  home=$(wp_site --user=fixtureadmin post create --post_type=page --post_status=publish \
    --post_title='Fixture Home' --porcelain)
  wp_site --user=fixtureadmin post create --post_type=page --post_status=publish \
    --post_title='Fixture Second Page' --porcelain >/dev/null
  wp_site option update show_on_front page --quiet
  wp_site option update page_on_front "$home" --quiet
  wp_site option update blog_public 0 --quiet
  printf 'WordPress %s / AI %s / MCP Adapter %s (%s)\n' "$(wp_site core version)" \
    "$(wp_site plugin get ai --field=version)" "$(wp_site plugin get mcp-adapter --field=version)" "$name"
}

check() {
  local file=$1
  shift
  printf '\n-- %s: %s --\n' "${site##*/}" "$file"
  wp_site --user=fixtureadmin "$@" eval-file "$repo/tests/native/$file.php" --use-include || {
    if [[ -r $site/wp-content/debug.log ]]; then tail -30 "$site/wp-content/debug.log" >&2; fi
    return 1
  }
}

install_site block
check wordpress-ai
php -r '$image = imagecreatetruecolor(4, 4); imagepng($image, $argv[1]);' "$owned/fixture-image.png"
for title in 'Fixture Image One' 'Fixture Image Two'; do
  wp_site --user=fixtureadmin media import "$owned/fixture-image.png" --title="$title" --porcelain >/dev/null
done
for test in dependencies agent-instructions agent-interface mcp-integration query-defaults media media-writes \
  post-state post-trash wordpress-writes; do
  check "$test"
done
check post-trash --exec='define("EMPTY_TRASH_DAYS", 0);'
# Check default uninitialized discovery above; use real activation with an admin for the admin flows below.
wp_site plugin deactivate on-my-behalf-mcp-access --quiet
wp_site --user=fixtureadmin plugin activate on-my-behalf-mcp-access --quiet
collation=$(mariadb --no-defaults --socket="$socket" -u root --batch --skip-column-names -e \
  "SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA='block' AND TABLE_NAME='wp_on_my_behalf_oauth'")
[[ "$collation" == utf8mb4_swedish_ci ]]
printf 'Fresh OAuth table uses the configured WordPress collation: %s\n' "$collation"
check admin-access

# An early read captures provider defaults before WordPress AI installs its exposure filter.
mkdir "$site/wp-content/mu-plugins"
early="$site/wp-content/mu-plugins/early-registry.php"
printf '%s\n' '<?php' "add_action('init', 'wp_get_abilities', 10, 0);" > "$early"
ON_MY_BEHALF_EXPECT_DEFAULTS=1 check wordpress-ai
rm -- "$early"
wp_site option update wpai_feature_mcp-adapter_enabled 0 --quiet
ON_MY_BEHALF_EXPECT_DEFAULTS=1 check wordpress-ai
wp_site option update wpai_feature_mcp-adapter_enabled 1 --quiet
wp_site plugin deactivate ai --quiet
ON_MY_BEHALF_EXPECT_DEFAULTS=1 check wordpress-ai

install_site fields
unzip -q "$owned/secure-custom-fields.6.9.10.zip" -d "$site/wp-content/plugins"
unzip -q "$owned/acf-hide-layout.1.2.1.zip" -d "$site/wp-content/plugins"
wp_site plugin activate secure-custom-fields acf-hide-layout --quiet
wp_site eval '
    if (!function_exists("acf_get_field_type") || !acf_get_field_type("repeater") || !acf_get_field_type("flexible_content")) {
        WP_CLI::error("Secure Custom Fields must provide the Repeater and Flexible Content APIs.");
    }
    if (!class_exists("ACF_Hide_Layout")) {
        WP_CLI::error("The released ACF Hide Layout provider must load its native filters.");
    }
    WP_CLI::success("Secure Custom Fields " . acf_get_setting("version") . " and ACF Hide Layout are active.");
'
wp_site --user=fixtureadmin media import "$owned/fixture-image.png" --title='Fixture Field Image' --porcelain >/dev/null
for test in wordpress-ai dependencies integration editor-value-context wordpress-writes; do
  check "$test"
done

# Separate native requests are required for frontend previews. Only this fixture listens, on loopback.
port=$(php -r '$socket = stream_socket_server("tcp://127.0.0.1:0"); echo substr(strrchr(stream_socket_get_name($socket, false), ":"), 1);')
origin="http://127.0.0.1:$port"
wp_site config set OWNED_MCP_FIXTURE true --raw --quiet
wp_site config set ON_MY_BEHALF_ORIGIN "$origin" --quiet
wp_site option update home "$origin" --quiet
wp_site option update siteurl "$origin" --quiet
wp_site plugin deactivate on-my-behalf-mcp-access --quiet
# The fields fixture starts with the submitted build's table and keeps it through native enrollment.
mariadb --no-defaults --socket="$socket" -u root fields <<'SQL'
CREATE TABLE wp_on_my_behalf_oauth (
    kind varchar(16) NOT NULL,
    id varchar(128) NOT NULL,
    data longtext NOT NULL,
    expires bigint unsigned NOT NULL DEFAULT 0,
    PRIMARY KEY (kind,id),
    KEY expires (expires)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SQL
wp_site --user=fixtureadmin plugin activate on-my-behalf-mcp-access --quiet
mkdir "$site/wp-content/mu-plugins"
# Core update polling is unrelated to these offline requests; leave all authorization hooks intact.
printf '%s\n' '<?php' \
  "remove_action('admin_init', '_maybe_update_core');" \
  "remove_action('admin_init', '_maybe_update_plugins');" \
  "remove_action('admin_init', '_maybe_update_themes');" > "$site/wp-content/mu-plugins/offline-fixture.php"
php -S "127.0.0.1:$port" -t "$site" >/dev/null 2>&1 &
http_pid=$!
probe=$(php -r 'echo bin2hex(random_bytes(16));')
printf '%s' "$probe" > "$site/$probe.txt"
for ((i = 0; i < 50; i++)); do
  if ! kill -0 "$http_pid" 2>/dev/null; then
    printf '%s\n' 'Cannot start the owned WordPress loopback listener.' >&2
    exit 1
  fi
  if [[ $(curl -fs --noproxy '*' --max-time 1 "$origin/$probe.txt" || true) == "$probe" ]]; then break; fi
  sleep 0.1
done
[[ $i -lt 50 ]]
rm -- "$site/$probe.txt"

check_approved() {
  local run_yoast=$1 receipt
  if ! receipt=$(ON_MY_BEHALF_FIXTURE_EDITOR_PASSWORD="$editor_password" wp_site --user=fixtureadmin \
    eval-file "$repo/tests/support/native-enrollment.php" --use-include); then
    printf '%s\n' 'Native fixture enrollment failed.' >&2
    if [[ -r $site/wp-content/debug.log ]]; then tail -30 "$site/wp-content/debug.log" >&2; fi
    return 1
  fi
  local token grant editor admin
  token=$(jq -er '.token' <<< "$receipt")
  grant=$(jq -er '.grant' <<< "$receipt")
  editor=$(jq -er '.editor' <<< "$receipt")
  admin=$(jq -er '.admin' <<< "$receipt")
  if [[ $run_yoast == yes ]]; then
    ON_MY_BEHALF_OWNED_TOKEN="$token" ON_MY_BEHALF_TEST_USER_ID="$editor" \
      ON_MY_BEHALF_TEST_PRIOR_USER_ID="$admin" check oauth-user-reentry
    wp_site plugin deactivate wordpress-seo --quiet
  fi
  ON_MY_BEHALF_OWNED_TOKEN="$token" ON_MY_BEHALF_TEST_PREVIEW_APPROVAL="$grant" check managed-editorial
  ON_MY_BEHALF_OWNED_TOKEN="$token" ON_MY_BEHALF_TEST_PREVIEW_APPROVAL="$grant" check draft-previews
}

unzip -q "$owned/wordpress-seo.29.0.zip" -d "$site/wp-content/plugins"
wp_site plugin activate wordpress-seo --quiet
check_approved yes

mkdir "$site/wp-content/themes/flynt"
unzip -q "$owned/flynt.zip" -d "$site/wp-content/themes/flynt"
wp_site theme activate flynt --quiet
wp_site eval '
    if (!OnMyBehalf\Abilities\Flynt\GetComponents::isAvailable()
        || !acf_get_field("field_pageComponents_pageComponents")) {
        WP_CLI::error("The released Flynt theme must register its components and native page fields.");
    }
    WP_CLI::success("Flynt " . wp_get_theme()->get("Version") . " is active.");
'
for test in wordpress-ai dependencies agent-interface wordpress-writes; do
  check "$test"
done
check_approved no
collation=$(mariadb --no-defaults --socket="$socket" -u root --batch --skip-column-names -e \
  "SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA='fields' AND TABLE_NAME='wp_on_my_behalf_oauth'")
[[ "$collation" == utf8mb4_unicode_ci ]]
printf 'Existing OAuth table kept %s through setup, enrollment and MCP requests.\n' "$collation"

# Run in a fresh WP-CLI process so the real Adapter sees the filter before it registers anything.
no_default="$site/wp-content/mu-plugins/on-my-behalf-no-default-adapter.php"
printf '%s\n' '<?php' "add_filter('mcp_adapter_create_default_server', '__return_false');" > "$no_default"
check mcp-without-default
rm -- "$no_default"
