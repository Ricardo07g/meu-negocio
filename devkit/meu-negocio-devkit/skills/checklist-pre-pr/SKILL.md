---
name: checklist-pre-pr
description: "Prepara uma branch do Meu Negocio para abrir PR: roda a porta de qualidade (Pint, PHPStan, testes), audita tenancy, roda a revisao independente local, confere migrations e docs, e organiza commits. Use quando o usuario for abrir PR, fechar uma feature, 'preparar para revisao/merge', ou perguntar se o codigo esta pronto para subir."
---

# Checklist pre-PR — Meu Negocio

Garante que a branch sobe **verde** e sem regressao de isolamento. A execucao mecanica esta no
comando `/pre-pr`; esta skill e o roteiro completo (o que checar e por que).

## 1. Porta de qualidade (tudo no Docker)

Rode e exija sucesso antes de seguir:
- **Estilo**: `docker exec meu-negocio-app vendor/bin/pint --test` → zero diffs.
- **Analise estatica**: `docker exec meu-negocio-app vendor/bin/phpstan analyse --no-progress --memory-limit=512M` → sem erros no nivel configurado.
- **Testes**: `docker exec meu-negocio-app php artisan test` → todos verdes.

Atalho: `/pre-pr` encadeia os tres e resume. So prossiga com tudo verde — o CI repete esses passos e
vai barrar o PR se algo falhar.

Mexeu no `Dockerfile`, em `docker/`, nas dependencias (`composer.*`, `package*.json`) ou no CSS/JS do
Vite? Rode tambem `bash bin/conferir-imagem.sh` (no host, nao no conteiner): monta a imagem de producao,
sobe contra um Postgres descartavel e confere o servidor. O job `Imagem Docker` do CI repete isso no PR.

## 2. Auditoria de tenancy

Para mudancas que tocam dados tenant-aware (Model/Service/Controller/query), rode a auditoria de
isolamento — comando `/auditar-tenancy` ou o subagente **tenancy-security-reviewer**. Confirme:
nenhum vazamento `rede_id`/`empresa_id`, Policies registradas, `authorize()` nas acoes mutaveis.

## 3. Revisao independente (local)

A revisao de nuvem (`.github/workflows/code-review.yml`) esta **desativada no GitHub** desde 2026-12-22
(cobrava credito da API a cada PR; religar: `gh workflow enable code-review.yml`). A revisao que nao
escreveu o codigo roda aqui, antes do PR:

- Um **subagente com contexto limpo** (sem o raciocinio de quem implementou), somente leitura, recebe o
  diff (`git diff origin/main...HEAD`), le os arquivos ao redor e as regras do repo.
- Prioridades, nesta ordem: tenancy; JS de tela (o que Pint, PHPStan e a suite HTTP nao veem —
  SweetAlert 9.7.1, estado travado sem saida, Voltar pelo cache do navegador); a regua de
  `testes-por-feature`; bug concreto (entrada -> saida errada); padroes. "Nada critico" e resposta valida.
- Critico e Importante se corrigem antes do PR, cada um com teste ou clique que falhou antes. O
  resultado vai na descricao do PR (secao "Revisoes").

## 4. Migrations e dados

- Toda migration nova tem `down()` reversivel?
- Precisa de seed/factory novo para o CI conseguir testar? (a suite roda em Postgres 18).
- Nada de SQL exclusivo de MySQL/SQLite que quebre no Postgres dos testes (ex.: `LIKE` direto — use `whereLike` + `Busca::termo`).

## 5. Documentacao

- Se a **arquitetura** mudou (novo modulo, novo padrao, mudanca de escopo de tenancy), atualize
  `CLAUDE.md` e, se for decisao relevante, registre um ADR em `docs/ADR/`.
- Mudou automacao (agents/skills/hooks/commands)? Atualize `docs/AUTOMACAO.md`.

## 6. Commits e PR

- Commits no padrao `tipo(modulo): mensagem` (`feat`/`fix`/`refactor`/`docs`/`chore`/`test`),
  agrupados por tema (nao um commitao).
- Mensagem do PR: o que mudou, por que, como testar. Confirme que a branch nao e a `main`.

## Saida

Um resumo objetivo: cada item acima como ✅/⚠️/❌, com o que falta corrigir antes de abrir o PR.
Nunca declare "pronto" sem colar a saida real de Pint/PHPStan/testes verdes.
