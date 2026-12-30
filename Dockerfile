# ── Stage 1: Compilação de Frontend (Vite) ───────────────────────
FROM node:20-alpine AS frontend
WORKDIR /app

COPY package*.json ./
RUN npm install

COPY . .

# O Vite grava estas variáveis no bundle. O host é o que o NAVEGADOR enxerga.
ARG VITE_REVERB_APP_KEY
ARG VITE_REVERB_HOST=localhost
ARG VITE_REVERB_PORT=8080
ARG VITE_REVERB_SCHEME=http
ENV VITE_REVERB_APP_KEY=$VITE_REVERB_APP_KEY \
    VITE_REVERB_HOST=$VITE_REVERB_HOST \
    VITE_REVERB_PORT=$VITE_REVERB_PORT \
    VITE_REVERB_SCHEME=$VITE_REVERB_SCHEME

RUN npm run build

# ── Stage 2: Runtime PHP da Aplicação ───────────────────────────
FROM php:8.4-cli-alpine

WORKDIR /var/www/html

# Instalar utilitário oficial para compilar extensões PHP no Alpine
ADD --chmod=0755 https://github.com/mlocati/docker-php-extension-installer/releases/latest/download/install-php-extensions /usr/local/bin/

# Instalar extensões necessárias do Laravel e utilitários de rede (netcat para healthcheck)
RUN apk add --no-cache netcat-openbsd bash git curl \
    && install-php-extensions pdo_mysql pcntl bcmath redis zip opcache

# Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Copiar arquivos do projeto
COPY . .

# Copiar os assets compilados do stage 1
COPY --from=frontend /app/public/build ./public/build

# Instalar dependências do Composer
RUN composer install --no-interaction --prefer-dist --optimize-autoloader

# Garantir permissões e executabilidade do entrypoint
RUN chmod -R 777 storage bootstrap/cache \
    && chmod +x docker/entrypoint.sh

# Variáveis padrão de ambiente para concorrência no servidor embutido do PHP
ENV PHP_CLI_SERVER_WORKERS=4

EXPOSE 8000 8080

ENTRYPOINT ["docker/entrypoint.sh"]
CMD ["app"]

