# ADR-0026 — Auditoria por rede e logs estruturados

## Status

Aceito — dezembro/2026. Estende o modelo de tenancy do ADR-0001 à trilha de auditoria e usa a
fronteira de perfis do ADR-0025 (só o `Admin` consulta).

> **Nota:** a tela deixou de ser um relatório de um dia e passou a trabalhar por período (1 a 31 dias) —
> ver ADR-0028. O PDF continua sendo de um dia.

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
   rede resolvida, e um registro afetado **de nível de rede** (cliente, serviço, produto, categorias,
   rede, perfil, usuário) nunca recebe a unidade do `Context` — não é de unidade nenhuma. Tenant e
   origem não entram por atribuição em massa; o nome, o IP e o navegador de quem fez só ficam na
   linha quando essa pessoa é da mesma rede (senão a linha mostra só "Usuário #id"); tarefa rodada
   pelo agendador HTTP não grava a origem do gatilho.
2. **Leitura sempre pelo model `Atividade`**, cujo escopo recorta pela rede do usuário logado, e sempre
   com `rede_id` **explícito** em quem lê fora de uma requisição (exportação, comando): sem usuário
   logado o escopo não filtra.
3. **Imutável.** Não há rota de editar ou excluir; o model recusa `update` e `delete` (inclusive
   `saveQuietly`/`deleteQuietly`), e o builder recusa toda escrita em massa que vira um UPDATE
   (`update`, `increment`/`decrement` e os `Each`, `touch`, `upsert`, `updateOrInsert`,
   `updateFrom`). Texto com UTF-8 inválido não derruba a linha: o byte vira o caractere de
   substituição na gravação das propriedades. Só a **poda por retenção**
   apaga, por `activitylog:clean --force` (delete em massa, sem eventos) agendado em `config/cron.php`
   — vale no `schedule:work` e no cron HTTP de produção (ADR-0016). O `model:prune` não serve: só
   descobre models em `app/Models`.
4. **Retenção igual para todos os planos**: 365 dias, configurável por `AUDITORIA_RETENCAO_DIAS`
   (vazio, zero ou inválido volta ao padrão: "0 dias" apagaria a trilha inteira).

### O que se registra — e o que não

- **Alterações** (`alteracoes`): criar/alterar/excluir dos models de negócio pelo trait
  `RegistraAtividade`, só os campos que mudaram. Nunca vão para a trilha carimbos, senhas, segredos e
  estado técnico de 2FA (`CamposForaDaTrilha::SEMPRE`, também usada pelo Narrador na leitura); a
  confirmação do e-mail também fica fora (já é um acesso).
- **Dado pessoal mascarado** (`CamposForaDaTrilha::MASCARAR`): CPF, data de nascimento e observações
  (texto livre, em qualquer model) entram só como fato — a linha diz "alterou o CPF", mas guarda um
  marcador fixo no lugar do valor (vazio continua vazio). O relatório, a planilha e o PDF mostram
  "valor oculto", inclusive numa linha antiga gravada antes da máscara.
- **Acessos** (`acessos`): entrada (pela senha, pela senha e o 2FA, ou pelo cookie do "manter
  conectado" — esta sem senha, com frase própria), saída, redefinição de senha pelo link, troca da
  própria senha e senha definida por outra pessoa (só o fato, nunca o valor), confirmação de e-mail,
  tentativas recusadas (senha, conta inativa, código errado) e mudanças do 2FA. Senha e códigos nunca
  entram.
- **Ação negada** (`acessos`, "Ação negada por falta de permissão"): usuário **logado** que recebe 403
  de Policy/Gate (`AuthorizationException`). Vale para **qualquer método, GET inclusive**: negação não é
  navegação, é uma tentativa de passar do limite — abrir a auditoria sem ser Admin é o caso típico.
  Fora: `abort(403)` genérico, limite de plano (nem é 403), 404 (registro de outra rede), visitante e
  usuário sem rede. Grava só o nome da rota e o método — **nunca o payload, a query string ou a
  mensagem da exceção** — e, como registro afetado, o primeiro parâmetro de rota que for um model da
  mesma rede de quem tentou. Anti-enxurrada: a mesma pessoa + rota + alvo grava uma vez a cada 10
  minutos e cada pessoa no máximo 30 negações por hora (cache `add`/`increment`); falhar ao gravar nunca
  vira 500 (capturado e reportado). O gancho é um `renderable` do Handler registrado no
  `AppServiceProvider`. É ponto de atenção (`acao_negada`).
- **Exportações** (`exportacoes`): extrato e a própria auditoria — a auditoria da auditoria.
- Registros manuais com diff próprio (perfil de acesso criado/alterado/excluído, perfil atribuído ou
  alterado no usuário, caixa reaberto) usam as descrições constantes de `DescricaoAtividade`.
- **Não se registra navegação** (tela aberta). E um **e-mail inexistente** no login vai só para o canal
  de log `seguranca`, nunca para a trilha: é texto digitado por quem não é da rede, sem dono e sem
  rede para ler.
- **Uma operação = um lote.** Um middleware abre um `LogBatch` por requisição de escrita (e fecha num
  `finally`); a tela agrupa as atividades do lote numa linha só.
- **Junção na leitura.** Na tela e no PDF, as linhas do **mesmo registro** na mesma operação viram uma
  (criado + alterações = um criado com os valores finais; alterações = uma, com o primeiro "antes" e o
  último "depois"; o campo que volta ao início some). Exclusão e registro manual não se juntam, e os
  pontos de atenção da linha juntada são a união dos originais. **Só leitura:** o banco guarda tudo, o
  KPI "registros" conta o banco e a planilha CSV/XLSX continua uma linha por registro da trilha.
  A cobrança do atendimento (agendamento finalizado + título criado para ele) é narrada como
  "cobrou o atendimento … — R$ valor", com o valor da própria trilha.

### Relatório

- Rota `/auditoria`, **só para o `Admin`** (`AtividadePolicy`, no molde da `FaturaPolicy`; nenhuma
  permissão avulsa abre). O dia é o de São Paulo (`AUDITORIA_FUSO`), convertido para UTC num lugar só.
- O **Narrador** transforma as atividades em frases em português ("Maria cancelou a venda #12") com
  um número fixo de consultas por página, sempre dentro da rede. Cada model tem um `Descritor` próprio
  em `Narrador/Descritores`, achado pelo nome.
- **Pontos de atenção** no topo do dia (exclusões, cancelamentos, estornos, caixa reaberto, valores
  alterados, perfis e permissões, 2FA desligado, senha de outra pessoa redefinida — a mesma família
  do 2FA redefinido pelo administrador —, tentativas de entrada falhas, ações negadas por falta de permissão), pela mesma regra SQL do
  resumo. Trocar a própria senha é rotina e não é ponto.
- Um recorte inválido na tela volta para a **última tela da auditoria que abriu com sucesso**
  (guardada na sessão; sem ela, a tela de hoje sem filtros) — nunca para a URL "anterior", que pode
  ser outro endereço inválido e fecharia um laço de redirecionamento.
- **IP e navegador só aparecem para o Admin**, e só da requisição HTTP real (nunca do console ou do
  worker).

### Exportação

Sem fila e sem arquivo guardado — em produção a fila é `sync`, e a trilha não deve ficar em disco:

- **CSV e XLSX por streaming** (`openspout` em `php://output`), de um período de até 31 dias, lido e
  narrado em lotes de 500; teto de 20 000 linhas com uma linha de aviso ao fim. Células gravadas como
  texto e, no CSV, apóstrofo antes de `=`, `+`, `-`, `@`, tabulação e retorno de carro (proteção contra injeção de fórmula).
- **PDF do dia**, gerado na hora, com as **90 atividades mais recentes** e aviso no teto. O dompdf
  monta o documento inteiro na memória e produção roda com o limite padrão do PHP (128 MB): no pior
  caso medido — 90 cadastros de cliente com todos os campos, IP e navegador — o pico fica perto de
  90 MB (com 2 mudanças por linha, cerca de 58 MB). O aviso diz que a operação mais antiga da lista
  pode estar incompleta e manda exportar a planilha para o dia inteiro.
- Cada exportação aceita grava **uma linha** no log `exportacoes`, com período, formato e filtros. A
  leitura leva `rede_id` explícito.
- **Limite por pessoa**: planilha e PDF dividem um balde de 10 exportações por minuto por usuário
  (`throttle` com prefixo próprio); a recusada pelo limite não fica na trilha. As rotas continuam
  `GET`, como o download do extrato.
- Os tetos moram em `config/auditoria.php`.

### Logs estruturados

- Em produção, `LOG_STACK=stderr`: **JSON**, uma linha por evento, direto para o log da plataforma.
- Um middleware dá a cada requisição um `request_id` (sempre gerado no servidor; o cabeçalho enviado
  pelo cliente é ignorado) devolvido em `X-Request-Id`. O **Laravel Context** carrega `request_id`,
  `usuario_id`, `rede_id` e `empresa_id` para toda linha e para os jobs despachados — **só ids, nunca
  nome, e-mail ou outro dado pessoal**. Sair limpa os ids. O `request_id` também vai nas propriedades
  da atividade, ligando relato, log e trilha.
- O canal `seguranca` (`LOG_SEGURANCA_CANAIS`, padrão o `LOG_STACK`) recebe hoje a tentativa de entrada com e-mail sem conta (com hash do e-mail, nunca em claro). Senha errada e 2FA vão para a trilha (`acessos`).

### LGPD — o que a trilha guarda de dado pessoal

- **Guarda**: nome, contato (telefone, e-mail) e endereço de clientes e da equipe quando eles são
  criados ou alterados (o diff do campo), o nome de quem fez na época e, de cada ação feita por uma
  requisição, o **IP e o navegador** — estes só aparecem para o Admin da própria rede.
- **Mascara**: CPF, data de nascimento e observações (texto livre) — a trilha registra que o campo
  mudou, nunca o valor.
- **Nunca guarda**: o valor da senha (só o fato de que ela mudou), segredo e códigos do 2FA, token, e-mail digitado
  por quem não tem conta (vai só para o canal `seguranca`, com hash). Os logs técnicos levam só ids.
- **Por quanto tempo**: a linha fica até a retenção (365 dias por padrão, igual para todos os
  planos), **mesmo depois de o cliente ou a pessoa ser excluído** do cadastro — a exclusão também é
  uma linha da trilha.
- **Imutável**: nenhuma tela ou rota edita ou apaga uma linha; só a poda por retenção remove. Um
  pedido de eliminação de dados de um cliente não apaga as linhas dele na trilha antes da retenção —
  este documento descreve o comportamento do sistema, não a base legal, que não foi decidida aqui.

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
- O PDF do dia cobre só as 90 atividades mais recentes: num dia movimentado, o dia inteiro vai pela
  planilha.
- O dono não vê o valor antigo nem o novo de CPF, nascimento e observações; mostrar exigiria mudar a
  lista `MASCARAR`.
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
