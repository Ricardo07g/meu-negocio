# ADR-0032 — Ambiente local igual à produção

- **Status:** Aceito
- **Data:** 2026-12-21
- **Contexto:** `docker-compose.yml`, `.env.example`, `phpunit.xml`, `.github/workflows/ci.yml`;
  complementa o ADR-0027 (Postgres) e o ADR-0016 (agendador por HTTP)

## Contexto

A produção concluiu a troca do SQLite pelo Postgres (ADR-0027) e roda o **Postgres 18** da
plataforma. O ambiente local e o CI ainda usavam o 17. O local também diferia em pontos que mudam o
comportamento do sistema:

- fila em `database`, com um worker, quando a produção usa `sync`;
- sessão no banco, quando a produção usa arquivo;
- CSP em `ativo`, quando a produção está em `relatorio`;
- GuardaBot em `observar`, quando a produção está em `ativo`;
- um processo de agendador e os containers de MySQL e Redis, que a produção não tem.

Cada diferença é um lugar onde algo passa no dev e quebra no ar, ou o contrário.

## Decisão

**O ambiente local copia o comportamento da produção, sem efeito externo.**

- **Postgres 18 em todo lugar.** A versão é a mesma no local (`postgres:18-alpine`), nos testes e no CI
  (`postgres:18`). A imagem 18 guarda os dados em `/var/lib/postgresql/18/docker`, por isso o volume
  novo (`pgsql18-data`) monta `/var/lib/postgresql`. O volume antigo do 17 não é apagado pelo compose.
- **Mesma configuração de comportamento no `.env.example`:**
  - fila `sync`;
  - sessão em arquivo;
  - CSP em `relatorio`;
  - GuardaBot em `ativo`: modo geral, sinais, volume e área logada;
  - confirmação de identidade em `ativo`.
- **Mesmos processos.** Por padrão sobem só `app` e `pgsql` (o servidor web é o mesmo da produção desde o
  ADR-0033). O worker e o agendador vão para o
  perfil `processos`, porque na produção a fila é síncrona e as tarefas agendadas chegam por HTTP
  (`POST /cron/executar`). MySQL e Redis vão para o perfil `legado`, com os volumes intactos.
- **A suíte não herda o `.env`.** O `phpunit.xml` já fixava os modos do GuardaBot e da confirmação e agora
  também fixa `CSP_MODO=ativo`. Assim os testes continuam validando a política que bloqueia, qualquer
  que seja o modo do ambiente.

**Diferem de propósito:**
- o e-mail vai para o log, nunca para o Resend;
- os arquivos ficam no disco local, nunca no R2 da produção;
- o debug fica ligado;
- nenhuma chave da produção entra no ambiente local (Turnstile, IA, R2, e-mail).

O servidor web ficou para uma decisão própria. O ADR-0033 a tomou: o local passou a rodar o mesmo
FrankenPHP da produção, com o mesmo Caddyfile e o mesmo `php.ini`.

## Consequências

- Uma consulta, migration ou comportamento de fila que só funciona no dev deixa de passar despercebida.
  O mesmo vale para a CSP e o GuardaBot.
- Navegador automatizado (headless) pode ser barrado pelo GuardaBot em `ativo`, como na produção. Para
  roteiro de clique, use `observar` no `.env` local enquanto ele roda.
- O que dependia do worker ou do agendador locais precisa do perfil `processos`. Os jobs, porém, já
  rodam na hora com a fila `sync`.
- Na produção, a variável `DB_DATABASE`, que sobrou do SQLite, foi removida; o banco vem do `DB_URL`.
  O volume `/data` com o SQLite antigo fica como cópia congelada até existir o backup diário do
  Postgres.
