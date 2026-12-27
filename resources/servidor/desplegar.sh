#!/usr/bin/env bash
#
# Instala o actualiza la aplicación. Antes de cambiar nada hace una copia de seguridad,
# y no vuelve a abrir si "sistema:revisar" encuentra errores.
#
# instalar.sh lo deja como un comando:
#
#   sudo erp-desplegar [rama]

# Entre llaves, para que se lea entero antes de empezar.
{
    set -euo pipefail

    RAMA=${1:-main}
    APP=/var/www/erp
    USUARIO=erp
    PHP=8.4
    ANTERIOR=''

    fallar() { echo "ERROR: $*" >&2; exit 1; }
    paso() { echo; echo "==> $*"; }
    como_erp() { sudo -u "$USUARIO" -H "$@"; }
    artisan() { como_erp "php$PHP" artisan "$@" --no-interaction; }

    [ "$(id -u)" -eq 0 ] || fallar 'ejecútalo con sudo'
    cd "$APP"
    exec 9> /run/erp-desplegar.lock
    flock -n 9 || fallar 'ya hay otra instalación en curso'

    al_fallar() {
        echo
        echo 'La instalación no terminó. Si el sistema quedó cerrado, las tabletas guardan sus pedidos.'
        echo "Corrige el problema y repite el comando. Versión anterior: ${ANTERIOR:-ninguna}"
    }
    trap al_fallar ERR

    # En la primera instalación todavía no hay nada que copiar ni que cerrar.
    if [ -f vendor/autoload.php ] && artisan migrate:status > /dev/null 2>&1; then
        ANTERIOR=$(como_erp git rev-parse --short HEAD)
        paso 'Copia de seguridad'
        artisan respaldo:crear
        paso 'Cerrar el sistema'
        artisan down --retry=15
    fi

    paso "Código de la rama $RAMA"
    como_erp git fetch --quiet origin "$RAMA"
    como_erp git checkout --quiet --force -B "$RAMA" FETCH_HEAD
    # La configuración guardada puede nombrar paquetes que ya no están.
    rm -f bootstrap/cache/*.php
    como_erp composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-progress
    como_erp npm ci --no-fund
    como_erp npm run build

    paso 'Base de datos'
    artisan migrate --force
    artisan db:seed --class=RolSeeder --force

    paso 'Configuración'
    artisan optimize

    if ! artisan sistema:revisar; then
        artisan down --retry=15 > /dev/null
        trap - ERR
        fallar 'el sistema queda cerrado. Corrige lo anterior y repite el comando'
    fi

    paso 'Procesos'
    systemctl reload "php$PHP-fpm"
    systemctl restart erp-cola erp-programador erp-reverb
    artisan up

    echo
    echo "Instalada la versión $(como_erp git rev-parse --short HEAD). En unos minutos, Vigilancia debe decir que todo funciona."
    exit 0
}
