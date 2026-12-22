# Imagem do Meu Negocio — PRODUCAO (Railway) e ambiente LOCAL saem deste mesmo arquivo
# (ADR-0017, ADR-0032 e ADR-0033): mesmo FrankenPHP, mesmas extensoes, mesmo php.ini e mesmo
# Caddyfile. Estagios:
#   assets  -> Node builda os assets do Vite (so producao; no dev o `npm run build` e no host)
#   base    -> runtime comum (FrankenPHP + extensoes + php.ini + Caddyfile + usuario sem root)
#   dev     -> o `app` do docker-compose: codigo montado do host, OPcache revalidando
#   vendor  -> composer install + autoloader da producao (com composer, git e unzip)
#   app     -> producao: so o runtime e o resultado do `vendor`, sem ferramenta de build.
#              E o ULTIMO estagio: o Railway builda o alvo padrao, que e este.
#
# Versoes fixas: a imagem de execucao vai por versao e digest (o que roda e sempre o que foi
# testado); as de build, pela versao maior. O Dependabot (.github/dependabot.yml) abre um PR
# quando sai versao nova — e assim que as correcoes de seguranca do PHP chegam aqui.

# ---------------------------------------------------------------------------
# assets — Vite / Tailwind
# ---------------------------------------------------------------------------
FROM node:24-alpine AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY . .
RUN npm run build

# ---------------------------------------------------------------------------
# base — runtime PHP (FrankenPHP) comum a producao e ao dev
# ---------------------------------------------------------------------------
# FrankenPHP no lugar do `php artisan serve`: o servidor embutido do PHP atende um
# request por vez e entrega estaticos sem passar pelo Laravel — sem Cache-Control
# possivel. Aqui o Caddy serve os estaticos com cache e ETag, e atende em paralelo.
FROM dunglas/frankenphp:1.14.2-php8.3@sha256:5f8d5ae528ef306f7627412821677e1f2c018027bdfa9db997b3a1075f815d55 AS base

# A imagem ja traz mbstring, xml, pdo_sqlite e opcache. Faltam estas. O
# install-php-extensions compila o gd com webp, exigido pela normalizacao de imagens
# (ADR-0015). pdo_pgsql e o banco (ADR-0027); o pdo_sqlite fica para o importador.
RUN install-php-extensions \
        pdo_mysql \
        pdo_pgsql \
        zip \
        bcmath \
        gd \
        intl \
        pcntl \
        redis

# php.ini principal = o de producao do proprio PHP; por cima, o deste sistema (`zz-` para
# carregar por ultimo e vencer qualquer ini das extensoes).
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/railway/php.ini /usr/local/etc/php/conf.d/zz-producao.ini

# Configuracao do servidor: estaticos com cache, so o index.php executa PHP, limites de
# corpo e de tempo, funcoes de processo desligadas no PHP da web.
COPY docker/railway/Caddyfile /etc/frankenphp/Caddyfile

# Por padrao o Caddy guarda estado em $XDG_DATA_HOME/caddy = /data/caddy — e /data e o
# volume do Railway. Tirar daqui evita misturar estado de servidor com dado da aplicacao.
ENV XDG_DATA_HOME=/var/lib/frankenphp \
    XDG_CONFIG_HOME=/var/lib/frankenphp

# Processo sem root. A porta 8080 dispensa a capacidade de abrir porta baixa. UID/GID sao
# argumentos de build, 1000 por padrao. No Linux, se o seu usuario tiver outro id, builde com
# `UID=$(id -u) GID=$(id -g) docker compose build` para o container gravar no projeto montado.
# `--non-unique`: o GID pode ja existir na imagem (no macOS, o grupo staff e o 20). A pasta
# pessoal guarda o cache do composer no dev.
ARG UID=1000
ARG GID=1000
RUN groupadd --non-unique --gid "${GID}" app \
    && useradd --non-unique --uid "${UID}" --gid "${GID}" --create-home --home-dir /home/app --shell /usr/sbin/nologin app \
    && mkdir -p /var/lib/frankenphp \
    && chown -R app:app /var/lib/frankenphp

EXPOSE 8080

# ---------------------------------------------------------------------------
# dev — o servico `app` do docker-compose.yml
# ---------------------------------------------------------------------------
FROM base AS dev
# Ferramentas de dependencia, so no dev e no build (a imagem de producao nao as carrega).
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
# O compose monta o projeto aqui (os hooks do Claude Code contam com este caminho). O servidor
# le o Caddyfile e os .ini DIRETO do projeto montado, nao das copias da imagem: editou, basta
# `docker compose restart app` — o que roda e sempre o que esta no repositorio. Ordem dos .ini:
# os das extensoes, o de producao (docker/railway/php.ini) e, por ultimo, o do dev.
ENV APP_ROOT=/var/www/html \
    PHP_INI_SCAN_DIR=/usr/local/etc/php/conf.d:/var/www/html/docker/railway:/var/www/html/docker/frankenphp
RUN rm /usr/local/etc/php/conf.d/zz-producao.ini /etc/frankenphp/Caddyfile
WORKDIR /var/www/html
USER app
# A imagem base confere a saude pelo painel do Caddy, que o Caddyfile desliga (`admin off`):
# aqui a conferencia e o /up do proprio Laravel.
HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
    CMD curl -fsS "http://127.0.0.1:${PORT:-8080}/up" > /dev/null || exit 1
CMD ["frankenphp", "run", "--config", "/var/www/html/docker/railway/Caddyfile"]

# ---------------------------------------------------------------------------
# vendor — dependencias e autoloader da producao (estagio de build, nao vai para o ar)
# ---------------------------------------------------------------------------
FROM base AS vendor
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app

# Dependencias PHP (camada cacheavel) — sem scripts/autoloader ainda (codigo nao copiado).
# packages/ entra antes do install: o GuardaBot vem de um path repository (ADR-0024).
COPY composer.json composer.lock ./
COPY packages/ ./packages/
RUN composer install --no-dev --no-interaction --no-scripts --no-autoloader --prefer-dist

# Codigo + assets ja buildados. Autoloader otimizado (dispara package:discover via
# post-autoload-dump).
COPY . .
COPY --from=assets /app/public/build ./public/build
RUN composer dump-autoload --optimize --no-dev --no-interaction

# ---------------------------------------------------------------------------
# app — PRODUCAO (Railway). Mantenha como ultimo estagio.
# ---------------------------------------------------------------------------
FROM base AS app
WORKDIR /app

# So o resultado do build: sem composer, git nem unzip. O codigo fica do root e so de leitura
# para o processo; ele escreve apenas em storage/ e bootstrap/cache/. O link public/storage
# nasce aqui (antes o entrypoint o criava a cada subida).
COPY --from=vendor /app /app
RUN ln -sfn ../storage/app/public public/storage \
    && chown -R app:app storage bootstrap/cache \
    && chmod -R u+rwX,g+rwX storage bootstrap/cache \
    && chmod +x docker/railway/entrypoint.sh

# A imagem base traz um HEALTHCHECK que consulta o painel do Caddy, desligado no Caddyfile
# (`admin off`) — ele so falharia. Em producao a saude e conferida pela plataforma.
HEALTHCHECK NONE

USER app
CMD ["sh", "docker/railway/entrypoint.sh"]
