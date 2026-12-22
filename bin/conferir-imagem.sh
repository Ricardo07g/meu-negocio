#!/usr/bin/env bash
#
# Confere a imagem de PRODUCAO (o alvo padrao do Dockerfile, o mesmo que o Railway monta) antes do
# merge: sobe a imagem contra um Postgres descartavel, como no deploy, e confere o que o servidor
# garante (ADR-0033). Os testes do app nao enxergam nada disso: eles rodam o PHP direto, sem a imagem.
#
#   bash bin/conferir-imagem.sh            # monta a imagem e confere
#   bash bin/conferir-imagem.sh <imagem>   # confere uma imagem ja montada (o CI usa assim)
#
# Tudo o que sobe e descartavel (banco, rede, conteiner) e sai no fim, com ou sem falha. Nenhuma
# chave real: APP_KEY e senha do banco sao geradas na hora. PORTA muda a porta local (padrao 8097).
set -euo pipefail

cd "$(git rev-parse --show-toplevel)"

IMAGEM="${1:-}"
PORTA="${PORTA:-8097}"
ID="conferir-imagem-$$"
REDE="$ID-rede"
BANCO="$ID-banco"
APP="$ID-app"
BASE="http://localhost:$PORTA"

limpar() {
  docker rm -f "$APP" "$BANCO" >/dev/null 2>&1 || true
  docker network rm "$REDE" >/dev/null 2>&1 || true
}
trap limpar EXIT

if [ -z "$IMAGEM" ]; then
  IMAGEM="meu-negocio-conferencia"
  echo "==> Montando a imagem de producao ($IMAGEM)..."
  docker build -t "$IMAGEM" .
fi

SENHA="$(openssl rand -hex 16)"
CHAVE="base64:$(openssl rand -base64 32)"

echo "==> Subindo Postgres descartavel e a imagem $IMAGEM em $BASE..."
docker network create "$REDE" >/dev/null
docker run -d --name "$BANCO" --network "$REDE" \
  -e POSTGRES_DB=app -e POSTGRES_USER=app -e POSTGRES_PASSWORD="$SENHA" \
  postgres:18-alpine >/dev/null

for _ in $(seq 1 60); do
  docker exec "$BANCO" pg_isready -U app -d app >/dev/null 2>&1 && break
  sleep 1
done

# As variaveis imitam a producao (APP_ENV/APP_DEBUG, sessao em arquivo, fila sync, log no stderr);
# e-mail no log e arquivos no disco local para nao depender de servico externo.
docker run -d --name "$APP" --network "$REDE" -p "127.0.0.1:$PORTA:8080" \
  -e APP_ENV=production -e APP_DEBUG=false -e APP_KEY="$CHAVE" -e APP_URL="$BASE" \
  -e DB_CONNECTION=pgsql -e DB_HOST="$BANCO" -e DB_PORT=5432 -e DB_DATABASE=app \
  -e DB_USERNAME=app -e DB_PASSWORD="$SENHA" \
  -e SESSION_DRIVER=file -e QUEUE_CONNECTION=sync -e LOG_CHANNEL=stack -e LOG_STACK=stderr \
  -e MAIL_MAILER=log -e ARQUIVOS_DISCO=public \
  "$IMAGEM" >/dev/null

codigo() { curl -s -o /dev/null -w '%{http_code}' "$BASE$1"; }

# O entrypoint roda migrations, seed e optimize antes de servir: espera o /up responder.
for _ in $(seq 1 120); do
  [ "$(codigo /up)" = 200 ] && break
  sleep 1
done

FALHAS=0
confere() { # confere "descricao" "obtido" "esperado"
  if [ "$2" = "$3" ]; then
    echo "OK     $1"
  else
    echo "FALHA  $1 (veio: $2, esperado: $3)"
    FALHAS=$((FALHAS + 1))
  fi
}

echo "==> Conferindo..."
confere "o servidor responde em /up" "$(codigo /up)" 200
confere "a tela de login abre" "$(codigo /login)" 200
confere "o CSS/JS montado esta na imagem (/build/manifest.json)" "$(codigo /build/manifest.json)" 200
confere "o entrypoint subiu sem aviso (linhas !! no log)" "$(docker logs "$APP" 2>&1 | grep -c '^!!' || true)" 0

# So o index.php executa PHP: um .php plantado dentro de public/ responde 404, sem executar.
docker exec -u 0 "$APP" sh -c 'printf "<?php echo \"executou\";\n" > /app/public/sonda-conferencia.php' || true
confere "um .php fora do index.php nao executa" "$(codigo /sonda-conferencia.php)" 404
confere "arquivo oculto (/.env) bloqueado" "$(codigo /.env)" 404

CABECALHOS="$(curl -s -D - -o /dev/null "$BASE/login" | tr -d '\r')"
confere "cabecalho nosniff presente" "$(echo "$CABECALHOS" | grep -ci '^x-content-type-options: nosniff' || true)" 1
confere "versao do PHP escondida (sem X-Powered-By)" "$(echo "$CABECALHOS" | grep -ci '^x-powered-by' || true)" 0

UID_SERVIDOR="$(docker exec "$APP" sh -c "awk '/^Uid:/ {print \$2}' /proc/1/status" || echo '?')"
SEM_ROOT="sim"
if [ "$UID_SERVIDOR" = 0 ] || [ "$UID_SERVIDOR" = "?" ] || [ -z "$UID_SERVIDOR" ]; then
  SEM_ROOT="nao (uid $UID_SERVIDOR)"
fi
confere "o servidor nao roda como root" "$SEM_ROOT" sim

FERRAMENTAS="$(docker exec "$APP" sh -c 'for f in composer git unzip node npm; do command -v "$f" || true; done' || echo 'sem acesso ao conteiner')"
confere "nenhuma ferramenta de build na imagem (composer, git, unzip, node, npm)" "${FERRAMENTAS:-nenhuma}" nenhuma

if [ "$FALHAS" -gt 0 ]; then
  echo
  echo "==> $FALHAS conferencia(s) falharam. Final do log do conteiner:"
  docker logs --tail 40 "$APP" 2>&1 || true
  exit 1
fi

echo
echo "==> Imagem conferida: tudo OK."
