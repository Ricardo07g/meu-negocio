# ADR-0027 — Postgres 17 como banco do projeto

- **Status:** Aceito — **troca concluída:** a produção roda o Postgres 18 da plataforma; local, testes e CI
  passaram para o 18 no ADR-0032
- **Data:** 2026-12-19
- **Contexto:** `docker-compose.yml`, `phpunit.xml`, `.github/workflows/ci.yml`; `Dockerfile`,
  `docker/railway/entrypoint.sh` e `banco:importar-sqlite` (Etapa 1); a troca da produção, em etapas seguintes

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
   rodando em Postgres (`postgres:17` como serviço do GitHub Actions). **A produção segue em SQLite**; a única mudança visível
   dela é que o filtro de mês de referência de Pagamentos e Despesas, que dava erro (`DATE_FORMAT` não existe no
   SQLite), passa a funcionar.
2. código portável (filtros de mês por intervalo de datas, buscas sem diferenciar maiúscula e com o
   curinga escapado);
3. importador de dados (seção **Etapa 1** abaixo) e troca da produção — etapas próprias, com plano e
   autorização separados.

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

## Etapa 1 — o importador (sem efeito em produção, fora a correção do filtro de mês)

A troca leva os dados do SQLite para o Postgres no próprio deploy. O comando
`php artisan banco:importar-sqlite {arquivo} {--pular=*}` (`App\Support\Banco\ImportadorDoSqlite`) é
adaptado do importador que o build-os, outro projeto do mesmo dono, já usou em produção: mesmo
algoritmo, com as diferenças abaixo. **O schema vem das migrations**; do SQLite só vêm as linhas.

### O que o importador garante

- **Mesmo schema:** recusa se os dois bancos não rodaram as mesmas migrations, se uma tabela ou
  coluna existe só de um lado, ou se uma coluna tem um tipo que ele não sabe conferir.
- **"Destino novo" = `redes` e `usuarios` vazias.** Aqui o Postgres da troca nunca está vazio: uma
  migration grava os planos e o seed grava as permissões a cada deploy. Com uma linha em qualquer
  uma das duas, o comando não faz nada — nem exige o arquivo, nem confere as migrations —, então um
  reinício durante a troca não duplica nem apaga nada. Isso não torna a variável inofensiva depois
  da troca: ver **A variável sai logo depois da troca**, abaixo.
- **Uma transação só.** Dentro dela: trava `redes` e `usuarios` e confere de novo; esvazia as tabelas
  a copiar (`TRUNCATE ... RESTART IDENTITY CASCADE`, o que tira os planos da migration e o seed de um
  deploy anterior); copia em lotes de 500, na ordem das chaves estrangeiras e sem desligá-las (ciclo
  ou autorreferência: a coluna entra vazia e é preenchida no fim); acerta as sequências de id pelo
  dono da sequência (`redes` herdou a `contas_id_seq` da tabela renomeada); confere a contagem de
  cada tabela. Qualquer falha desfaz tudo, inclusive o esvaziamento.
- **Fica de fora** o que é do servidor antigo: `cache`, `cache_locks`, `sessions`, `jobs`,
  `failed_jobs` e `job_batches` (as sessões não vêm: todo mundo entra de novo). Recusa pular `redes`
  ou `usuarios`, e recusa pular uma tabela que outra copiada referencia — `empresas.plano_id` ligado
  aos planos do Postgres pelo id trocaria a licença de cada empresa, calado.
- **Recusa um SQLite sem nenhuma rede** (arquivo vazio, de outro ambiente, caminho errado): copiar
  "nada" esvaziaria os planos do Postgres.
- **Cada valor é conferido contra o tipo da coluna no Postgres antes de gravar**, e a recusa diz
  tabela, id, coluna e motivo — **nunca o conteúdo da linha**, que pode ser dado pessoal. Lista até
  20 problemas da tabela de uma vez. Quando é o Postgres que recusa (chave órfã, data que não
  existe), o importador acha a linha e mostra só o SQLSTATE: o erro do banco traz os valores.

| Coluna no Postgres | O que o SQLite tem | O que o importador faz |
|---|---|---|
| `boolean` | `0`/`1` | aceita só `0`/`1` (outro número recusa) |
| `smallint`/`integer`/`bigint` | inteiro | aceita inteiro ou texto só de dígitos |
| `numeric` (dinheiro) | REAL ou inteiro (`79.9`, `0.30000000000000004`) | aceita número finito; o Postgres arredonda na escala da coluna (`79.90`, `0.30`), o mesmo do cast `decimal:2` |
| `varchar`/`text` | texto | recusa byte UTF-8 inválido, byte nulo e texto maior que a coluna |
| `json` | texto | recusa JSON inválido; o texto chega idêntico |
| `uuid` | texto | recusa fora do formato |
| `date` | `AAAA-MM-DD HH:MM:SS` (o cast `date` grava a hora) | aceita só `AAAA-MM-DD`, com ou sem a hora; o Postgres guarda a data, que é o que o cast sempre mostrou |
| `timestamp` | `AAAA-MM-DD HH:MM:SS` | aceita só `AAAA-MM-DD`, com ou sem a hora; chega idêntico |
| `time` | `HH:MM` ou `HH:MM:SS` | aceita só esses; `08:30` vira `08:30:00` (o model já normaliza) |

Dois desses casos o Postgres **aceitaria calado, com o valor errado** — por isso a conferência: o
driver corta o texto no byte nulo (a contagem bate e o resto do texto some), e uma data em outro
formato (`03/01/2027`) é lida pelo `DateStyle` do servidor (`MDY`: 1º de março). Tipo de coluna fora
da tabela (uma migration futura com `bytea`, `jsonb`, `timestamptz`): o importador recusa antes de
começar, e a conferência é acrescentada aqui.

### A ordem no deploy: migrate → importar → seed

O `docker/railway/entrypoint.sh` roda o comando **entre** o `migrate --force` e o `db:seed --force`,
só quando `DB_CONNECTION=pgsql` e `DB_IMPORT_SQLITE` aponta para o arquivo SQLite (o mesmo do
`DB_DATABASE`). Entre os dois porque o seed grava planos e permissões: depois da cópia, ele encontra
os da produção (com os ids dela) e só faz o `updateOrCreate`/`firstOrCreate` de sempre.

- **Sem `|| echo`.** Se a cópia falhar, o `set -e` derruba o container. No ar com o banco vazio,
  ele receberia cadastros novos, `redes` deixaria de estar vazia e a cópia nunca mais rodaria.
- **Se o migrate falhar com a variável definida** (o migrate continua com `|| echo`): banco
  inacessível → o importador também não conecta e o container cai; migrations pela metade → as
  listas de migrations não batem e o importador recusa; `redes`/`usuarios` ainda nem existem → recusa
  dizendo que as migrations não rodaram. Em todos, nada é gravado e o container não sobe. Depois da
  troca, com o banco no ar, um migrate que falha segue como hoje (o importador vê `redes` com linhas
  e não faz nada); com o banco fora do ar, o container cai — mais um motivo para tirar a variável.
- **Com `DB_CONNECTION=sqlite`** o bloco não roda: o deploy deste código só muda, em produção, o filtro de mês de
  Pagamentos/Despesas, que passa a funcionar em vez de dar erro.
- **A imagem de produção ganha `pdo_pgsql`** e mantém o `pdo_sqlite`, que lê o arquivo na troca e
  garante a volta.
- Ao fim da cópia o comando limpa o cache do spatie/permission: os papéis e permissões passam a ser
  os da origem, com os ids dela.

### A variável sai logo depois da troca

`DB_IMPORT_SQLITE` é **removida assim que a troca for confirmada** (o mesmo que o build-os fez). Ela
existe para o deploy da troca falhar fechado; deixada para trás, o mesmo comportamento vira risco:

- **Postgres inacessível no boot** (instabilidade, manutenção): sem a variável, o entrypoint segue
  (`migrate`/`seed` com `|| echo`) e o app volta quando o banco volta. Com ela, o importador não
  conecta, o container cai e entra em loop de restart — e, esgotada a política de restart, fica fora
  do ar mesmo depois que o banco volta.
- **`redes` e `usuarios` vazias um dia** (limpeza, `migrate:fresh`, expurgo): o deploy seguinte vê um
  "destino novo", esvazia as tabelas e **traz de volta o snapshot antigo do SQLite**, inclusive o que
  alguém quis apagar.
- **O arquivo ou o volume do SQLite removido** (a limpeza natural depois da troca): esse caso não
  derruba nada — com o Postgres em uso, o comando sai com sucesso antes de procurar o arquivo
  (coberto por teste). Só com o destino novo a falta do arquivo é erro.

### A volta atrás

`DB_CONNECTION=sqlite` de novo. A importação só lê o arquivo SQLite, e a conexão `sqlite` **não lê a
`DB_URL`**: com a `DB_URL` do Postgres ainda definida, o Laravel trocaria o driver pelo da URL e a
"volta" continuaria no Postgres (coberto por teste). O que for gravado no Postgres depois da troca
não volta junto. Para tentar a troca de novo depois de uma volta, o Postgres precisa estar zerado
(`migrate:fresh` nele, ou o banco recriado): com os dados da primeira tentativa, o importador não
faria nada, e o que foi gravado no SQLite durante a volta ficaria de fora.

Desde o ADR-0033 o processo roda sem root, e o volume `/data` é montado como root: para gravar no
SQLite de novo, a volta também exige que o processo rode como root (`RAILWAY_RUN_UID=0` no serviço)
ou que o volume passe para o usuário `app`.

### Ensaio local (dados sintéticos)

Com o `DesenvolvimentoSeeder` num SQLite e um Postgres local, na ordem do entrypoint: um deploy
com só migrations e seed; depois o da troca (4.813 linhas de 39 tabelas); depois um reinício
("nada foi importado"). A comparação linha a linha deu as 39 tabelas idênticas — as únicas
diferenças são as de representação da tabela acima (data sem a hora, `08:00` → `08:00:00`) —, as
sequências seguem do maior id e um cadastro novo pega o id seguinte. O ensaio com uma cópia da
produção é a Etapa 2.
