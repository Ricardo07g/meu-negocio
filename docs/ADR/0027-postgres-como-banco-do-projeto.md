# ADR-0027 — Postgres 17 como banco do projeto

- **Status:** Aceito
- **Data:** 2026-12-19
- **Contexto:** `docker-compose.yml`, `phpunit.xml`, `.github/workflows/ci.yml`; produção, em etapas seguintes

## Contexto

Hoje cada ambiente roda um banco diferente: SQLite em produção (volume persistente), MySQL 8 no
desenvolvimento e SQLite em memória nos testes. Isso tem custo:

- **A suíte não prova o que roda em produção.** Ela passa em SQLite em memória; o dev usa MySQL; um
  terceiro dialeto entra em produção. Uma consulta que só funciona num deles passa despercebida.
- **SQLite em produção limita o crescimento:** um único escritor, arquivo preso a um volume, relatórios
  e exportações maiores disputando o mesmo lock e sessões que se perdem a cada deploy.
- **MySQL gerenciado na plataforma de produção é mais caro** que Postgres.

## Decisão

**Postgres 17 passa a ser o banco do projeto**, em etapas:

1. **(esta etapa)** serviço `pgsql` no Docker Compose (`postgres:17-alpine`, porta `5433` no host, banco
   `meu_negocio` e banco separado `meu_negocio_testes`), `pdo_pgsql` na imagem de dev, a suíte e o CI
   rodando em Postgres (`postgres:17` como serviço do GitHub Actions). **Sem efeito em produção.**
2. código portável (filtros de mês por intervalo de datas, buscas sem diferenciar maiúscula e com o
   curinga escapado);
3. importador de dados e troca da produção — etapas próprias, com plano e autorização separados.

O **MySQL continua no Compose** e `pdo_mysql` continua na imagem até que o ambiente local seja trocado
(outra frente de trabalho ainda o usa). Por isso `pgsql` ainda não está em `depends_on` do app: isso
forçaria recriar containers em uso. O `.env.example` já aponta para Postgres; um `.env` antigo continua
funcionando com MySQL.

Comando da suíte: `docker compose run --rm --no-deps app php artisan test`. O banco de testes é criado
por `docker/pgsql/criar-banco-de-testes.sql`, que só roda na primeira subida de um volume vazio; em um
volume já existente, crie-o à mão (`CREATE DATABASE meu_negocio_testes OWNER meu_negocio;`).

## Consequências

- **Positivas:** a suíte exercita um motor de produção de verdade (chaves estrangeiras, tipos e
  transações reais), e dev, testes e CI passam a coincidir; o caminho fica aberto para sessões no
  banco, concorrência de escrita e relatórios maiores.
- **Negativas:** a suíte deixa de ser "sem dependências" — precisa do serviço `pgsql` de pé; ficam
  temporariamente dois bancos no Compose; o primeiro `docker compose build` baixa a imagem nova.
- **Diferença conhecida — busca sem acento:** no MySQL de desenvolvimento (collation `_ci`) "joao"
  encontrava "João"; no Postgres não encontra. Não é regressão de produção, pois o SQLite de hoje
  também não encontra. Resolver exigiria a extensão `unaccent`, fora do escopo desta decisão.
- **Curinga digitado na busca:** `Busca::termo` escapa `%`, `_` e `\` no Postgres e no MySQL; até a troca de banco o SQLite de produção mantém o curinga digitado como curinga, porque o `LIKE` do SQLite não usa `\` como escape sem `ESCAPE` explícito.
- **Credenciais:** `meu_negocio`/`secret` são de desenvolvimento local (mesmo padrão do MySQL do
  Compose); no CI vale o padrão documentado da imagem oficial. Nenhum segredo real entra no repositório.
