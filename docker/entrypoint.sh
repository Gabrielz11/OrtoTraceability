#!/bin/sh
set -e

echo "=============================================="
echo "    Iniciando OrtoTraceability Container     "
echo "=============================================="

# Garantir existência do .env caso não exista
if [ ! -f .env ]; then
    echo "==> Arquivo .env não encontrado. Copiando de .env.example..."
    cp .env.example .env
    php artisan key:generate --force
fi

# Sincronizar hosts de rede Docker no .env para subprocessos do PHP
sed -i "s/^DB_HOST=.*/DB_HOST=${DB_HOST:-mysql}/" .env
sed -i "s/^REDIS_HOST=.*/REDIS_HOST=${REDIS_HOST:-redis}/" .env
sed -i "s/^REVERB_HOST=.*/REVERB_HOST=${REVERB_HOST:-reverb}/" .env

# Garantir diretórios e permissões de escrita em storage e cache
mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views bootstrap/cache
chmod -R 777 storage bootstrap/cache 2>/dev/null || true

# Aguardar disponibilidade do MySQL
echo "==> Aguardando MySQL em ${DB_HOST:-mysql}:${DB_PORT:-3306}..."
while ! nc -z "${DB_HOST:-mysql}" "${DB_PORT:-3306}"; do
    sleep 1
done
echo "==> MySQL pronto para conexões!"

# Aguardar disponibilidade do Redis
echo "==> Aguardando Redis em ${REDIS_HOST:-redis}:${REDIS_PORT:-6379}..."
while ! nc -z "${REDIS_HOST:-redis}" "${REDIS_PORT:-6379}"; do
    sleep 1
done
echo "==> Redis pronto para conexões!"

# Comportamento conforme o papel do serviço
SERVICE_ROLE="${1:-app}"

if [ "$SERVICE_ROLE" = "app" ]; then
    echo "==> Executando migrações do banco de dados..."
    php artisan migrate --force

    echo "==> Verificando dados iniciais (Seeds)..."
    USER_COUNT=$(php -r "require 'vendor/autoload.php'; \$app = require_once 'bootstrap/app.php'; \$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo \App\Models\User::count();")
    if [ "$USER_COUNT" = "0" ]; then
        echo "==> Banco vazio. Populando dados iniciais (Seeds)..."
        php artisan db:seed --force
    else
        echo "==> Dados iniciais já existentes ($USER_COUNT usuários). Pulando seed."
    fi

    echo "==> Limpando e otimizando caches..."
    php artisan config:clear
    php artisan route:clear
    php artisan view:clear

    echo "==> Servidor Web pronto! Acessível em http://localhost:8000"
    exec php artisan serve --host=0.0.0.0 --port=8000
fi

if [ "$SERVICE_ROLE" = "queue" ]; then
    echo "==> Iniciando Worker de Filas (Queue)..."
    exec php artisan queue:work --tries=3 --timeout=90 --verbose
fi

if [ "$SERVICE_ROLE" = "reverb" ]; then
    echo "==> Iniciando Servidor WebSockets Laravel Reverb (porta 8080)..."
    exec php artisan reverb:start --host=0.0.0.0 --port=8080
fi

# Fallback para outros comandos
exec "$@"

