#!/bin/sh
# Prepara a aplicação para subir do zero com um único `docker compose up`.
# Só o container "app" (BOOTSTRAP=1) faz o setup; os workers apenas esperam por ele.
set -e
cd /var/www

# O compose roda o container com o UID do host (user: 1000:1000), então tudo
# aqui já executa como o dono dos arquivos do volume.
as_app() { sh -c "$*"; }

if [ "${BOOTSTRAP:-0}" = "1" ]; then
    [ -f .env ] || as_app "cp .env.example .env"
    [ -f vendor/autoload.php ] || as_app "composer install --no-interaction --prefer-dist"
    grep -q '^APP_KEY=base64' .env || as_app "php artisan key:generate --force"
    as_app "php artisan migrate --force"
    [ "${SEED:-1}" = "1" ] && as_app "php artisan db:seed --force"   # seeders são idempotentes
    if [ ! -f public/build/manifest.json ]; then
        [ -d node_modules ] || as_app "npm ci --no-audit --no-fund"
        as_app "npm run build"
    fi
    touch /tmp/ready
else
    # workers: aguardam o app terminar composer/migrations (o compose também espera o healthcheck)
    until [ -f vendor/autoload.php ] && php artisan migrate:status --pending >/dev/null 2>&1; do
        echo "aguardando app ficar pronto..."; sleep 3
    done
fi

exec "$@"
