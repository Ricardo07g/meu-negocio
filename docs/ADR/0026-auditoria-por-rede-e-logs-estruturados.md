# ADR-0026 — Auditoria por rede e logs estruturados

## Status

Aceito — dezembro/2026. Estende o modelo de tenancy do ADR-0001 à trilha de auditoria e usa a
fronteira de perfis do ADR-0025 (só o `Admin` consulta).

## Contexto

O dono da rede precisa saber **o que ele e a equipe fizeram** em cada dia: quem cancelou uma venda,
quem mudou um preço, quem tentou entrar na conta de quem. O sistema já gravava atividades com o
`spatie/laravel-activitylog` (`activity_log`), mas a tabela **não tinha dono**: nenhuma coluna de
rede, nenhuma tela lendo. Dois problemas a resolver:

1. **Trilha por rede.** Sem `rede_id` não há como mostrar a uma rede só o que é dela, nem podar com
   segurança.
2. **Logs de operação.** Os logs de aplicação (arquivo) não tinham correlação entre linhas de uma
   mesma requisição nem o tenant, o que dificulta investigar um relato sem olhar dado de cliente.

Fatos do ambiente que condicionam o desenho: produção usa SQLite em volume e `QUEUE_CONNECTION=sync`
(ADR-0016); dev usa MySQL; testes, SQLite em memória — a migration precisa valer nos três. O app roda
em UTC, mas o "dia" que o dono consulta é o de São Paulo.

## Decisão

### Trilha guardada no banco, por rede

1. **Sobre o Spatie, com model próprio.** `App\Modules\Auditoria\Models\Atividade` estende o
   `Activity` do pacote (registrado em `config/activitylog.php`). A `activity_log` ganha `rede_id`,
   `empresa_id`, `ip`, `navegador` e `causer_nome` (o nome na época: renomear a pessoa não reescreve a
   história). O tenant é preenchido no evento `creating` do model — o `tapActivity` do pacote só roda
   para quem usa `LogsActivity`, e os registros manuais precisam do mesmo tratamento. Ordem: o
   registro afetado, o autor, o usuário logado, o `Context`; uma empresa informada só vale se for da
   rede resolvida.
2. **Leitura sempre pelo model `Atividade`**, cujo escopo recorta pela rede do usuário logado, e sempre
   com `rede_id` **explícito** em quem lê fora de uma requisição (exportação, comando): sem usuário
   logado o escopo não filtra.
3. **Imutável.** Não há rota de editar ou excluir; o model recusa `update` e `delete` (inclusive
   `saveQuietly`/`deleteQuietly`), e o builder recusa `update` em massa. Só a **poda por retenção**
   apaga, por `activitylog:clean --force` (delete em massa, sem eventos) agendado em `config/cron.php`
   — vale no `schedule:work` e no cron HTTP de produção (ADR-0016). O `model:prune` não serve: só
   descobre models em `app/Models`.
4. **Retenção igual para todos os planos**: 365 dias, configurável por `AUDITORIA_RETENCAO_DIAS`
   (vazio, zero ou inválido volta ao padrão: "0 dias" apagaria a trilha inteira).

### O que se registra — e o que não

- **Alterações** (`alteracoes`): criar/alterar/excluir dos models de negócio pelo trait
  `RegistraAtividade`, só os campos que mudaram. Nunca vão para a trilha carimbos, senhas, segredos e
  estado técnico de 2FA (`CamposForaDaTrilha`, também usada pelo Narrador na leitura).
- **Acessos** (`acessos`): entrada, saída, redefinição de senha, confirmação de e-mail, tentativas
  recusadas (senha, conta inativa, código errado) e mudanças do 2FA. Senha e códigos nunca entram.
- **Exportações** (`exportacoes`): extrato e a própria auditoria — a auditoria da auditoria.
- Registros manuais com diff próprio (perfil de acesso criado/alterado/excluído, perfil atribuído ou
  alterado no usuário, caixa reaberto) usam as descrições constantes de `DescricaoAtividade`.
- **Não se registra navegação** (tela aberta). E um **e-mail inexistente** no login vai só para o canal
  de log `seguranca`, nunca para a trilha: é texto digitado por quem não é da rede, sem dono e sem
  rede para ler.
- **Uma operação = um lote.** Um middleware abre um `LogBatch` por requisição de escrita (e fecha num
  `finally`); a tela agrupa as atividades do lote numa linha só.

### Relatório

- Rota `/auditoria`, **só para o `Admin`** (`AtividadePolicy`, no molde da `FaturaPolicy`; nenhuma
  permissão avulsa abre). O dia é o de São Paulo (`AUDITORIA_FUSO`), convertido para UTC num lugar só.
- O **Narrador** transforma as atividades em frases em português ("Maria cancelou a venda #12") com
  um número fixo de consultas por página, sempre dentro da rede. Cada model tem um `Descritor` próprio
  em `Narrador/Descritores`, achado pelo nome.
- **Pontos de atenção** no topo do dia (exclusões, cancelamentos, estornos, caixa reaberto, valores
  alterados, perfis e permissões, 2FA desligado, tentativas de entrada falhas), pela mesma regra SQL
  do resumo.
- **IP e navegador só aparecem para o Admin**, e só da requisição HTTP real (nunca do console ou do
  worker).

### Exportação

Sem fila e sem arquivo guardado — em produção a fila é `sync`, e a trilha não deve ficar em disco:

- **CSV e XLSX por streaming** (`openspout` em `php://output`), de um período de até 31 dias, lido e
  narrado em lotes de 500; teto de 20 000 linhas com uma linha de aviso ao fim. Células gravadas como
  texto e, no CSV, apóstrofo antes de `=`, `+`, `-`, `@`, tabulação e retorno de carro (proteção contra injeção de fórmula).
- **PDF do dia**, gerado na hora, com teto de 2 000 linhas e aviso.
- Cada exportação aceita grava **uma linha** no log `exportacoes`, com período, formato e filtros. A
  leitura leva `rede_id` explícito.
- Os tetos moram em `config/auditoria.php`.

### Logs estruturados

- Em produção, `LOG_STACK=stderr`: **JSON**, uma linha por evento, direto para o log da plataforma.
- Um middleware dá a cada requisição um `request_id` (sempre gerado no servidor; o cabeçalho enviado
  pelo cliente é ignorado) devolvido em `X-Request-Id`. O **Laravel Context** carrega `request_id`,
  `usuario_id`, `rede_id` e `empresa_id` para toda linha e para os jobs despachados — **só ids, nunca
  nome, e-mail ou outro dado pessoal**. Sair limpa os ids. O `request_id` também vai nas propriedades
  da atividade, ligando relato, log e trilha.
- O canal `seguranca` (`LOG_SEGURANCA_CANAIS`, padrão o `LOG_STACK`) recebe hoje a tentativa de entrada com e-mail sem conta (com hash do e-mail, nunca em claro). Senha errada e 2FA vão para a trilha (`acessos`).

### LGPD

Guarda-se o mínimo: IP e navegador só para o Admin da própria rede, retenção limitada e igual para
todos, nada de senha, segredo ou código, logs técnicos sem dado pessoal.

### Exceção à regra 7 do CLAUDE.md

A regra 7 diz "busca AJAX, nunca select com tudo". Os filtros de **pessoa** e de **unidade** do
relatório são `<select>` com **todos os usuários e todas as unidades da rede**, inclusive quem já saiu
(usuário excluído aparece como "saiu da equipe") e unidades encerradas: o dono precisa filtrar quem
agiu naquele dia, mesmo que a pessoa não esteja mais na equipe. Aceito porque a lista de atuais é
limitada pelos assentos do plano e um seletor com busca seria mais código para um ganho pequeno. O
custo: ex-membros e unidades encerradas fazem a lista **crescer além dos assentos** com a rotatividade
(e os assentos são por plano/empresa, não por rede), e numa rede grande ou antiga ela fica longa.
Revisar se isso acontecer.

## Consequências

**Positivas**

- O dono vê, por dia, o que a equipe fez, com a mesma regra de dono do resto do cadastro.
- Trilha imutável e podada por um único caminho, igual em MySQL e SQLite.
- Exportar não exige worker nem guarda arquivo; memória constante no CSV/XLSX.
- Um relato com `X-Request-Id` leva direto às linhas de log e às atividades da operação.

**Negativas**

- A `activity_log` cresce: 365 dias de todas as redes, e o índice de rede precisa acompanhar.
- Quem escreve registro novo precisa conhecer `Atividade`, `DescricaoAtividade` e o `Descritor`; sem
  descritor a linha aparece com o nome da coluna humanizado.
- O teto de 20 000 linhas corta períodos muito movimentados: o aviso manda reduzir o período.
- A exceção à regra 7 (acima).

**Neutras**

- O tenant do registro vem do que foi afetado, então uma linha sem nenhuma fonte fica com rede nula —
  existe, mas nenhum usuário logado a lê.
- A `exportacoes` (tabela do extrato, ADR-0012) não é a mesma coisa que o log `exportacoes`.

## Alternativas consideradas

1. **Nightwatch/Sentry.** Fora por decisão de produto: dependência externa e dado de cliente em
   terceiro, para uma necessidade que o banco resolve.
2. **Tabela própria de auditoria, sem o Spatie.** Reescreveria batch, causer e subject que já
   funcionam e são usados pelos models. Descartada em favor de estender o `Activity`.
3. **Generalizar a tabela `exportacoes` para registrar a exportação da auditoria.** Rejeitada:
   `empresa_id` e `conta_id` são `NOT NULL` e ela usa `EmpresaTrait`; a auditoria é da rede, não de uma
   conta de uma empresa. O log `exportacoes` da própria trilha cumpre o papel.
4. **Exportar por fila.** Descartada: produção roda `sync`, então não ganharia nada, e o arquivo
   precisaria ficar guardado.
5. **Registrar navegação.** Descartada: volume alto, valor baixo e mais dado pessoal guardado.
