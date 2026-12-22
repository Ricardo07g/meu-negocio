#!/usr/bin/env bash
# Testa o bin/tratar-saida-da-revisao.sh (revisao automatica do CI) com saidas simuladas do
# `claude -p --output-format json` — sem LLM e sem rede. Roda no CI (job "Tests + Pint") e no
# host: precisa de bash e jq.
#
# Cada caso: <nome> <codigo de saida do claude> <comenta|nao> <trecho esperado no log> <saida> [cobranca]
set -u

raiz=$(cd "$(dirname "$0")/.." && pwd)
script="$raiz/bin/tratar-saida-da-revisao.sh"
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT

falhas=0
caso() {
    local nome=$1 status=$2 espera=$3 trecho=$4 saida=$5 cobranca=${6:-}
    printf '%s' "$saida" > "$tmp/saida.json"
    : > "$tmp/resumo"
    COBRANCA="$cobranca" GITHUB_STEP_SUMMARY="$tmp/resumo" bash "$script" "$tmp/saida.json" "$status" "$tmp/comentario.md" \
        > "$tmp/log" 2>&1
    local rc=$?
    local comentou=nao
    [ -s "$tmp/comentario.md" ] && comentou=comenta

    local erro=""
    [ "$rc" = "0" ] || erro="saiu com $rc (a revisao nunca reprova)"
    [ "$comentou" = "$espera" ] || erro="${erro:+$erro; }esperava '$espera', veio '$comentou'"
    grep -qF -- "$trecho" "$tmp/log" || erro="${erro:+$erro; }log sem '$trecho'"
    if [ "$espera" = "comenta" ] && [ "$(head -n 1 "$tmp/comentario.md")" != "## Revisão automática" ]; then
        erro="${erro:+$erro; }comentario nao comeca pelo titulo"
    fi

    if [ -z "$erro" ]; then
        echo "ok    $nome"
    else
        echo "FALHA $nome: $erro"
        sed 's/^/        log: /' "$tmp/log"
        falhas=$((falhas + 1))
    fi
}

caso "revisao normal" 0 comenta "Custo da revisao: US\$ 0.4213 em 17 passos." \
    '{"type":"result","subtype":"success","is_error":false,"result":"## Revisão automática\n\nNada crítico.","total_cost_usd":0.42130000000000004,"num_turns":17}'

caso "preambulo antes do titulo e descartado" 0 comenta "Custo da revisao" \
    '{"type":"result","subtype":"success","is_error":false,"result":"Segue a revisão:\n\n## Revisão automática\n\nOk.","total_cost_usd":0.38,"num_turns":12}'

caso "sem credito, com is_error" 0 nao "nada comentado: Credit balance is too low" \
    '{"type":"result","subtype":"success","is_error":true,"result":"Credit balance is too low","total_cost_usd":0,"num_turns":1}'

caso "sem credito, sem is_error (fora do formato)" 0 nao "fora do formato pedido, nada comentado. Inicio: Credit balance is too low" \
    '{"type":"result","subtype":"success","is_error":false,"result":"Credit balance is too low","total_cost_usd":0,"num_turns":1}'

caso "teto de passos com codigo 1 ainda registra o custo" 1 nao "Custo da revisao: US\$ 1.91 em 51 passos." \
    '{"type":"result","subtype":"error_max_turns","is_error":true,"total_cost_usd":1.91,"num_turns":51}'

caso "teto de passos diz o motivo" 1 nao "nada comentado: error_max_turns" \
    '{"type":"result","subtype":"error_max_turns","is_error":true,"total_cost_usd":1.91,"num_turns":51}'

caso "saida em texto puro" 0 nao "a saida da revisao nao e JSON" \
    'Credit balance is too low'

caso "JSON de sucesso com codigo 1 nao comenta" 1 nao "o CLI saiu com codigo 1" \
    '{"type":"result","subtype":"success","is_error":false,"result":"## Revisão automática\n\nOk.","total_cost_usd":0.2,"num_turns":5}'

caso "resultado vazio" 0 nao "Revisao voltou vazia" \
    '{"type":"result","subtype":"success","is_error":false,"result":"","total_cost_usd":0.1,"num_turns":3}'

caso "pela assinatura o valor e so equivalencia" 0 comenta "equivale a US\$ 0.252 em 7 passos (pago pela assinatura, sem cobranca por token)" \
    '{"type":"result","subtype":"success","is_error":false,"result":"## Revisão automática\n\nOk.","total_cost_usd":0.25202800000000003,"num_turns":7}' \
    assinatura

if [ "$falhas" -gt 0 ]; then
    echo "$falhas caso(s) falharam."
    exit 1
fi
echo "Todos os casos passaram."
