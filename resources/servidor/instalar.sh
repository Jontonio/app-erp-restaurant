#!/usr/bin/env bash
#
# Prepara un servidor Ubuntu 24.04 nuevo: PHP 8.4, MariaDB, Nginx, HTTPS y los procesos
# que deben estar siempre encendidos. Se puede repetir: no cambia la base ni el .env
# si ya existen.
#
#   sudo bash instalar.sh --dominio pedidos.ejemplo.com --correo soporte@ejemplo.com \
#       --repositorio git@github.com:cuenta/proyecto.git [--rama main]

set -euo pipefail

DOMINIO='' CORREO='' REPOSITORIO='' RAMA='main'
APP=/var/www/erp
USUARIO=erp
PHP=8.4

fallar() { echo "ERROR: $*" >&2; exit 1; }
paso() { echo; echo "==> $*"; }
como_erp() { sudo -u "$USUARIO" -H "$@"; }

while [ $# -gt 0 ]; do
    [ $# -ge 2 ] || fallar "falta el valor de $1"
    case "$1" in
        --dominio) DOMINIO=$2 ;;
        --correo) CORREO=$2 ;;
        --repositorio) REPOSITORIO=$2 ;;
        --rama) RAMA=$2 ;;
        *) fallar "opción desconocida: $1" ;;
    esac
    shift 2
done

[ "$(id -u)" -eq 0 ] || fallar 'ejecútalo con sudo'
# El usuario del sistema no puede entrar a la carpeta de root.
cd /
[[ "$DOMINIO" =~ ^([a-z0-9-]+\.)+[a-z]{2,}$ ]] || fallar 'indica --dominio, por ejemplo pedidos.ejemplo.com'
[[ "$CORREO" =~ ^[^@[:space:]]+@[^@[:space:]]+\.[^@[:space:]]+$ ]] || fallar 'indica --correo'
[ -n "$REPOSITORIO" ] || fallar 'indica --repositorio'
. /etc/os-release
[ "$ID" = ubuntu ] && [ "$VERSION_ID" = 24.04 ] || fallar "está preparado para Ubuntu 24.04, y este es $PRETTY_NAME"

paso 'Programas'
export DEBIAN_FRONTEND=noninteractive
apt-get update -q
apt-get install -yq software-properties-common ca-certificates curl gnupg git unzip openssl
add-apt-repository -y ppa:ondrej/php
curl -fsSL https://deb.nodesource.com/gpgkey/nodesource.gpg.key | gpg --dearmor --yes -o /usr/share/keyrings/nodesource.gpg
echo 'deb [signed-by=/usr/share/keyrings/nodesource.gpg] https://deb.nodesource.com/node_24.x nodistro main' > /etc/apt/sources.list.d/nodesource.list
apt-get update -q
apt-get install -yq nginx mariadb-server mariadb-client nodejs certbot python3-certbot-nginx ufw unattended-upgrades \
    "php$PHP-fpm" "php$PHP-cli" "php$PHP-mysql" "php$PHP-curl" "php$PHP-gd" "php$PHP-mbstring" \
    "php$PHP-soap" "php$PHP-xml" "php$PHP-zip" "php$PHP-bcmath" "php$PHP-intl"

if ! command -v composer > /dev/null; then
    ESPERADA=$(curl -fsSL https://composer.github.io/installer.sig)
    curl -fsSL https://getcomposer.org/installer -o /tmp/composer-setup.php
    [ "$(sha384sum /tmp/composer-setup.php | cut -d' ' -f1)" = "$ESPERADA" ] || fallar 'el instalador de Composer no coincide con su firma'
    "php$PHP" /tmp/composer-setup.php --quiet --install-dir=/usr/local/bin --filename=composer
    rm /tmp/composer-setup.php
fi

paso 'Hora, cortafuegos y actualizaciones de seguridad'
timedatectl set-timezone America/Lima
# El puerto por el que se administra el servidor puede no ser el 22.
PUERTOS_SSH=$(sshd -T 2> /dev/null | awk '/^port /{print $2}')
for PUERTO in ${PUERTOS_SSH:-22}; do ufw allow "$PUERTO/tcp"; done
ufw allow 'Nginx Full'
ufw --force enable
printf 'APT::Periodic::Update-Package-Lists "1";\nAPT::Periodic::Unattended-Upgrade "1";\n' > /etc/apt/apt.conf.d/20auto-upgrades

paso 'Código'
id "$USUARIO" > /dev/null 2>&1 || useradd --create-home --shell /bin/bash "$USUARIO"
CASA=$(getent passwd "$USUARIO" | cut -d: -f6)
install -d -m 700 -o "$USUARIO" -g "$USUARIO" "$CASA/.ssh"
[ -f "$CASA/.ssh/id_ed25519" ] || como_erp ssh-keygen -q -t ed25519 -N '' -C "erp@$DOMINIO" -f "$CASA/.ssh/id_ed25519"

if ! como_erp env GIT_SSH_COMMAND='ssh -o StrictHostKeyChecking=accept-new' GIT_TERMINAL_PROMPT=0 git ls-remote "$REPOSITORIO" > /dev/null; then
    echo
    echo 'Este servidor todavía no puede leer el repositorio. Agrega esta clave en GitHub:'
    echo 'Settings > Deploy keys > Add deploy key, sin permiso de escritura.'
    echo
    cat "$CASA/.ssh/id_ed25519.pub"
    echo
    fallar 'agrega la clave y vuelve a ejecutar este comando'
fi

install -d -o "$USUARIO" -g "$USUARIO" "$APP"
[ -d "$APP/.git" ] || como_erp git clone --quiet --branch "$RAMA" "$REPOSITORIO" "$APP"

paso 'Base de datos y configuración'
if [ ! -f "$APP/.env" ]; then
    CLAVE_BASE=$(openssl rand -hex 24)
    # En MariaDB, 127.0.0.1 y localhost son usuarios distintos.
    for HOST in localhost 127.0.0.1; do
        mariadb <<SQL
CREATE USER IF NOT EXISTS 'erp'@'$HOST';
ALTER USER 'erp'@'$HOST' IDENTIFIED BY '$CLAVE_BASE';
SQL
    done
    mariadb <<'SQL'
CREATE DATABASE IF NOT EXISTS erp CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL ON `erp`.* TO 'erp'@'localhost', 'erp'@'127.0.0.1';
-- Las bases donde se prueba restaurar cada copia.
GRANT ALL ON `erp\_restaurada\_%`.* TO 'erp'@'localhost', 'erp'@'127.0.0.1';
SQL

    TEMPORAL=$(mktemp)
    cp "$APP/.env.example" "$TEMPORAL"
    poner() {
        # En su sitio: otras variables más abajo pueden usar su valor.
        NOMBRE=$1 VALOR=$2 awk '
            BEGIN { nueva = ENVIRON["NOMBRE"] "=\"" ENVIRON["VALOR"] "\"" }
            !puesta && $0 ~ "^(# ?)?" ENVIRON["NOMBRE"] "=" { print nueva; puesta = 1; next }
            { print }
            END { if (!puesta) print nueva }
        ' "$TEMPORAL" > "$TEMPORAL.nuevo"
        mv "$TEMPORAL.nuevo" "$TEMPORAL"
    }
    poner APP_ENV production
    poner APP_DEBUG false
    poner APP_KEY "base64:$(openssl rand -base64 32)"
    poner APP_URL "https://$DOMINIO"
    poner LOG_STACK daily
    poner LOG_LEVEL warning
    poner DB_DATABASE erp
    poner DB_USERNAME erp
    poner DB_PASSWORD "$CLAVE_BASE"
    poner SESSION_SECURE_COOKIE true
    poner REVERB_APP_ID "$(shuf -i 100000-999999 -n 1)"
    poner REVERB_APP_KEY "$(openssl rand -hex 16)"
    poner REVERB_APP_SECRET "$(openssl rand -hex 32)"
    poner REVERB_HOST "$DOMINIO"
    poner REVERB_PORT 443
    poner REVERB_SCHEME https
    # Solo lo alcanza Nginx, en este mismo servidor.
    poner REVERB_SERVER_HOST 127.0.0.1
    poner REVERB_SERVER_PORT 8080
    poner SOPORTE_CORREO "$CORREO"
    poner RESPALDO_CLAVE "$(openssl rand -base64 32)"
    install -m 600 -o "$USUARIO" -g "$USUARIO" "$TEMPORAL" "$APP/.env"
    rm "$TEMPORAL"
fi

paso 'PHP'
cat > "/etc/php/$PHP/fpm/pool.d/erp.conf" <<POOL
[erp]
user = $USUARIO
group = $USUARIO
listen = /run/php/erp.sock
listen.owner = www-data
listen.group = www-data
pm = dynamic
pm.max_children = 20
pm.start_servers = 4
pm.min_spare_servers = 2
pm.max_spare_servers = 6
pm.max_requests = 500
php_admin_value[upload_max_filesize] = 10M
php_admin_value[post_max_size] = 12M
php_admin_value[memory_limit] = 256M
php_admin_flag[expose_php] = off
POOL
systemctl restart "php$PHP-fpm"

paso 'Procesos permanentes'
servicio() {
    cat > "/etc/systemd/system/$1.service" <<UNIDAD
[Unit]
Description=$2
After=network.target mariadb.service

[Service]
User=$USUARIO
WorkingDirectory=$APP
ExecStart=/usr/bin/php$PHP artisan $3
Restart=always
RestartSec=3
TimeoutStopSec=100
LimitNOFILE=10000

[Install]
WantedBy=multi-user.target
UNIDAD
}
servicio erp-cola 'ERP: cola de trabajos' 'queue:work --sleep=1 --max-time=3600'
servicio erp-programador 'ERP: tareas programadas' 'schedule:work'
servicio erp-reverb 'ERP: tiempo real' 'reverb:start'
systemctl daemon-reload
# Los enciende erp-desplegar, cuando ya hay código instalado.
systemctl enable --quiet erp-cola erp-programador erp-reverb

paso 'Nginx y HTTPS'
if [ ! -f /etc/nginx/sites-available/erp ]; then
    sed "s/__DOMINIO__/$DOMINIO/g" "$APP/resources/servidor/nginx.conf" > /etc/nginx/sites-available/erp
fi
ln -sfn /etc/nginx/sites-available/erp /etc/nginx/sites-enabled/erp
rm -f /etc/nginx/sites-enabled/default
nginx -t
systemctl reload nginx

if ! certbot --nginx --non-interactive --agree-tos --redirect --email "$CORREO" --domain "$DOMINIO"; then
    fallar "no se pudo crear el certificado. Comprueba que $DOMINIO apunte a este servidor y repite el comando"
fi

# Fuera de la carpeta de la aplicación: lo ejecuta root y ella no debe poder cambiarlo.
install -m 755 -o root -g root "$APP/resources/servidor/desplegar.sh" /usr/local/sbin/erp-desplegar

paso 'Listo'
cat <<FIN
1. Guarda fuera de este servidor las líneas APP_KEY y RESPALDO_CLAVE de $APP/.env.
   Sin ellas no se pueden recuperar las copias.
2. Completa en ese archivo el correo (MAIL_*) y las copias (AWS_* y RESPALDO_DISCO=s3).
3. Instala la aplicación: sudo erp-desplegar $RAMA
FIN
