#!/usr/bin/env bash
# Install and configure Kamailio as the shared SIP entry point for tenants.
set -Eeuo pipefail
[[ ${EUID} -eq 0 ]] || { echo "Run with sudo." >&2; exit 1; }

APP_ROOT="${APP_ROOT:-$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)}"
apt-get update
DEBIAN_FRONTEND=noninteractive apt-get install -y kamailio

install -d -m 0755 /etc/kamailio /etc/sudoers.d /run/kamailio
chown kamailio:kamailio /run/kamailio

# Generate routes from the panel database and write the full config.
APP_ROOT="$APP_ROOT" php -r '
$root = getenv("APP_ROOT");
define("BASE_PATH", $root);
define("PUBLIC_PATH", $root . "/public");
putenv("DB_DRIVER=sqlite");
require $root . "/app/bootstrap.php";
$app = App\Core\App::getInstance();
$app->boot();
$routes = App\Services\SipProxyManager::routes();
file_put_contents("/etc/kamailio/tenant-routes.conf", App\Services\SipProxyManager::renderRoutes($routes));
file_put_contents("/etc/kamailio/kamailio.cfg", App\Services\SipProxyManager::kamailioConfig(file_get_contents("/etc/kamailio/tenant-routes.conf")));
'
chown root:root /etc/kamailio/kamailio.cfg /etc/kamailio/tenant-routes.conf
chmod 0644 /etc/kamailio/kamailio.cfg /etc/kamailio/tenant-routes.conf

cat >/usr/local/sbin/asterisk-panel-proxy <<EOF
#!/usr/bin/env bash
set -Eeuo pipefail
[[ "\${1:-}" == reload ]] || { echo "Usage: asterisk-panel-proxy reload" >&2; exit 2; }
APP_ROOT=${APP_ROOT}
cd "\$APP_ROOT"
DB_DRIVER=sqlite DB_NAME="\$APP_ROOT/storage/database/asterisk_panel.sqlite" \\
    php -r '
define("BASE_PATH", getcwd());
define("PUBLIC_PATH", BASE_PATH . "/public");
require BASE_PATH . "/app/bootstrap.php";
\$app = App\\Core\\App::getInstance();
\$app->boot();
\$routes = App\\Services\\SipProxyManager::routes();
file_put_contents("/etc/kamailio/tenant-routes.conf", App\\Services\\SipProxyManager::renderRoutes(\$routes));
file_put_contents("/etc/kamailio/kamailio.cfg", App\\Services\\SipProxyManager::kamailioConfig(file_get_contents("/etc/kamailio/tenant-routes.conf")));
'
systemctl restart kamailio
EOF
chmod 0755 /usr/local/sbin/asterisk-panel-proxy
cat >/etc/sudoers.d/asterisk-panel-proxy <<'EOF'
www-data ALL=(root) NOPASSWD: /usr/local/sbin/asterisk-panel-proxy reload
EOF
chmod 0440 /etc/sudoers.d/asterisk-panel-proxy
visudo -cf /etc/sudoers.d/asterisk-panel-proxy >/dev/null

systemctl enable --now kamailio
echo "Kamailio installed on UDP 5060 with tenant routes from the panel."
