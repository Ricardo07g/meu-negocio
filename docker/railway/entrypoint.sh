#!/usr/bin/env sh
# Entrypoint de producao (Railway). Um unico entrypoint para varios papeis,
# selecionado pela variavel PROCESS (web | worker | scheduler). Mesma imagem/codigo,
# comandos diferentes — o padrao do Railway (um processo em primeiro plano por servico).
set -e

ROLE="${PROCESS:-web}"

# SQLite: o banco e um arquivo num volume persistente. Precisa existir antes de
# qualquer comando artisan que abra conexao — inclusive no worker/scheduler.
if [ "${DB_CONNECTION}" = "sqlite" ] && [ -n "${DB_DATABASE}" ]; then
    mkdir -p "$(dirname "${DB_DATABASE}")"
    [ -f "${DB_DATABASE}" ] || touch "${DB_DATABASE}"
fi

if [ "$ROLE" = "worker" ]; then
    echo "==> [worker] processando fila (driver de QUEUE_CONNECTION)"
    exec php artisan queue:work --tries=3 --sleep=3 --max-time=3600
fi

if [ "$ROLE" = "scheduler" ]; then
    echo "==> [scheduler] agendador (schedule:work)"
    exec php artisan schedule:work
fi

# ---------------------------------------------------------------------------
# web (padrao)
# ---------------------------------------------------------------------------
export PORT="${PORT:-8080}"

# Configuracao de producao errada aparece aqui, uma vez por deploy. Com APP_ENV de
# producao o app ja ignora o APP_DEBUG ligado (App\Support\GuardaDeDebug); sem ele
# a trava nao tem como saber que e producao — por isso os dois avisos.
if [ "${APP_ENV}" != "production" ]; then
    echo "!! ATENCAO: APP_ENV='${APP_ENV}' — em producao deve ser 'production'."
fi
if [ "${APP_DEBUG}" = "true" ] || [ "${APP_DEBUG}" = "1" ]; then
    echo "!! ATENCAO: APP_DEBUG ligado — defina APP_DEBUG=false nas variaveis do servico."
fi

echo "==> Limpando caches de config/rotas..."
php artisan config:clear || true
php artisan route:clear || true

echo "==> Rodando migrations..."
# Nao derruba o container se o banco ainda nao estiver pronto — o log mostra a causa.
php artisan migrate --force || echo "!! migrate falhou (veja o log acima)"

# Troca do SQLite pelo Postgres (ADR-0027, Etapa 1): copia os dados do arquivo antigo
# para o Postgres que as migrations acabaram de montar. Entre o migrate e o seed: o
# seed grava planos e permissoes, e o importador substitui o que achar dessas tabelas
# pelo que vem do SQLite. Com rede ou usuario no Postgres (a troca ja foi feita), o
# comando nao faz nada (nem procura o arquivo). SEM `|| echo` de proposito: se a copia
# falhar, o `set -e` derruba o container — no ar com o banco vazio, ele receberia
# cadastros novos e a copia nunca mais rodaria.
# REMOVA DB_IMPORT_SQLITE assim que a troca for confirmada. Com ela definida, um
# Postgres fora do ar no boot derruba o container (em vez de subir e esperar o banco),
# e `redes`/`usuarios` vazias um dia fariam o deploy seguinte esvaziar o Postgres e
# trazer de volta o SQLite antigo. Ver ADR-0027, "A variavel sai logo depois da troca".
if [ "${DB_CONNECTION}" = "pgsql" ] && [ -n "${DB_IMPORT_SQLITE}" ]; then
    echo "==> Importando ${DB_IMPORT_SQLITE} para o Postgres..."
    php artisan banco:importar-sqlite "${DB_IMPORT_SQLITE}"
fi

echo "==> Seed essencial (planos + permissoes) — idempotente (updateOrCreate/firstOrCreate)..."
php artisan db:seed --force || echo "!! seed falhou (veja o log acima)"

# O link public/storage ja vem na imagem (Dockerfile): o processo roda sem root e o codigo,
# public/ inclusive, e so de leitura para ele.

# Configuracao, rotas, eventos e views em cache (ADR-0033): cada requisicao deixa de reler
# dezenas de arquivos de config e de montar as rotas do zero. Depois do migrate/seed, com as
# variaveis da plataforma ja no ambiente. Se falhar, segue sem cache, como antes.
# Sem o passo do spatie/laravel-data (`laravel-data`): ele grava as estruturas dos DTOs na
# tabela `cache`, sem validade, e faria o boot depender do banco; o comportamento fica o de antes.
echo "==> Cache de configuracao, rotas, eventos e views (php artisan optimize)..."
if ! php artisan optimize --except=laravel-data; then
    echo "!! optimize falhou (veja o log acima) — seguindo sem cache"
    php artisan config:clear || true
    php artisan route:clear || true
    php artisan event:clear || true
fi

echo "==> Servindo em 0.0.0.0:${PORT} (FrankenPHP)"
# O Caddyfile le a porta de ${PORT} e serve /app/public com cache nos estaticos.
exec frankenphp run --config /etc/frankenphp/Caddyfile
