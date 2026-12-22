#!/usr/bin/env bash
# Trata a saida do `claude -p --output-format json` da revisao automatica
# (.github/workflows/code-review.yml):
#   - registra o custo e os passos no log e no resumo do job, mesmo quando a revisao falha;
#   - erro (codigo de saida, `is_error`, `subtype`, saida que nao e JSON) vira aviso no log;
#   - so escreve o comentario quando o texto segue o formato pedido (titulo
#     "## Revisão automática"; um preambulo antes dele e descartado).
#
# Uso: tratar-saida-da-revisao.sh <saida.json> <codigo de saida do claude> <comentario.md>
# Sempre sai com 0: a revisao nunca reprova o PR. Nao recebe o secret da API.
# Testes (sem LLM): bin/testar-saida-da-revisao.sh
set -u

saida=$1
status=$2
comentario=$3
: > "$comentario"

# Uma linha, curta: texto da API ou do modelo vai para o log sem quebrar o comando do Actions.
uma_linha() { tr '\r\n' '  ' | head -c 300; }

custo=$(jq -r '(.total_cost_usd // .cost_usd) // empty | (. * 10000 | round) / 10000' "$saida" 2>/dev/null || true)
passos=$(jq -r '.num_turns // empty' "$saida" 2>/dev/null || true)
if [ -n "$custo" ]; then
    echo "::notice::Custo da revisao: US\$ ${custo} em ${passos:-?} passos."
    if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
        echo "Custo da revisão: US\$ ${custo} em ${passos:-?} passos." >> "$GITHUB_STEP_SUMMARY"
    fi
fi

erro=$(jq -r 'if (.is_error // false) or ((.subtype // "success") != "success")
              then (.result // .subtype // "sem detalhe") else empty end' "$saida" 2>/dev/null) \
    || erro="a saida da revisao nao e JSON"
if [ -z "$erro" ] && [ "$status" != "0" ]; then
    erro="o CLI saiu com codigo $status"
fi
if [ -n "$erro" ]; then
    echo "::warning::Revisao automatica nao concluiu, nada comentado: $(printf '%s' "$erro" | uma_linha)"
    exit 0
fi

resultado=$(jq -r '.result // empty' "$saida")
printf '%s\n' "$resultado" | sed -n '/^## Revisão automática/,$p' > "$comentario"
if [ ! -s "$comentario" ]; then
    : > "$comentario"
    if [ -n "$resultado" ]; then
        echo "::warning::Revisao fora do formato pedido, nada comentado. Inicio: $(printf '%s' "$resultado" | uma_linha)"
    else
        echo "::warning::Revisao voltou vazia, nada comentado."
    fi
fi
exit 0
