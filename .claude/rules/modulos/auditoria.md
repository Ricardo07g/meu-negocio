---
paths:
  - "app/Modules/Auditoria/**"
  - "app/Traits/RegistraAtividade.php"
  - "app/Support/CamposForaDaTrilha.php"
  - "config/auditoria.php"
  - "config/activitylog.php"
---

# Modulo: Auditoria

Trilha de auditoria **por rede**, guardada no banco, que o dono (perfil `Admin`) le num relatorio por
periodo (1 a 31 dias). Sobre o `spatie/laravel-activitylog` — ADR-0026.

## Entidades
- Model `Atividade` (extende o `Activity` do Spatie; `activity_model` em `config/activitylog.php`) sobre
  a tabela `activity_log`, que tem `rede_id`, `empresa_id`, `ip`, `navegador` e `causer_nome`. O tenant e
  a origem sao preenchidos no `creating` do model, nao no codigo de quem registra (e ficam fora da
  atribuicao em massa — `$guarded`). O que o sistema so percebeu na requisicao de alguem (prazo vencido)
  nao leva origem: `->tap(fn (Atividade $a) => $a->semOrigem())`.
  - Rede: registro afetado > quem fez > usuario logado > Context. **Registro afetado de nivel de rede**
    (sem `empresa_id`: Cliente, Servico, Produto, categorias, Rede, PerfilAcesso, Usuario) **nunca herda
    a unidade do Context** — a linha fica sem empresa; o filtro por unidade nao a mostra.
  - Origem: nome, IP e navegador de quem fez so quando essa pessoa e da MESMA rede da linha (senao so
    o id, "Usuario #id"); tentativa anonima guarda o IP de quem tentou. Sem IP/navegador no console,
    na fila e nas tarefas do agendador HTTP (`cron.executar`).
  - `properties` e serializado com `JSON_INVALID_UTF8_SUBSTITUTE`: texto com UTF-8 invalido nao
    derruba a linha.
- **Leia sempre pelo model `Atividade`** (escopo por rede do usuario logado). Quem le **fora de uma
  requisicao** (exportacao, comando, job) nao tem usuario logado e o escopo nao filtra: passe `rede_id`
  explicito na consulta.
- **Imutavel**: sem rota de editar/excluir; o model recusa `update`/`delete` (inclusive quietly) e o
  builder recusa toda escrita em massa que vira UPDATE (`update`, `increment`/`decrement` e os `Each`,
  `touch`, `upsert`, `updateOrInsert`, `updateFrom`). So a poda apaga: `activitylog:clean --force` em
  `config/cron.php` (retencao `config('auditoria.retencao_dias')`, igual para todos os planos).
- `AtividadePolicy` (registrada no `AppServiceProvider`): `viewAny` e `exportar` so para o `Admin`.

## Como registrar algo novo
- **Alteracoes de um model de negocio** -> trait `App\Traits\RegistraAtividade` (log `alteracoes`,
  `logAll` + `logOnlyDirty`). Campo de ruido ou derivado: `protected array $atividadeIgnorar = [...]`.
  Nomes **exatos** (o `logExcept` compara por igualdade, sem curinga).
- **Evento sem model** (acesso, reabertura, exportacao, mudanca de perfil) -> registro manual com
  `activity('acessos'|'alteracoes'|'exportacoes')->...->log(DescricaoAtividade::Caso->value)`.
  Descricoes **constantes em `DescricaoAtividade`**: so acrescente casos (mudar um valor deixa de
  reconhecer as linhas antigas) e diga a categoria deles em `categoria()` (o backfill usa). O que
  varia (conta, periodo, motivo, perfil) vai nas `properties`, nunca no texto.
- **Acessos** em `Support/RegistroDeAcessos`: entrada (`via` = `senha`, `senha+2fa` ou `lembrar_me` —
  o guard revivendo a sessao pelo cookie), saida, tentativas e **troca de senha** (`senhaAlterada`:
  a propria e rotina; a de outra pessoa e ponto de atencao). So o fato, nunca o valor.
- **Nunca PII nem segredo**: nada de senha, token, codigo do 2FA, e-mail ou nome digitado por quem nao
  e da rede. `CamposForaDaTrilha::SEMPRE` lista o que nao entra e o que o Narrador nunca mostra.
  Campo ignorado so de um model: `$atividadeIgnorar` (ex.: `email_verified_at` no Usuario).
- **Dado pessoal mascarado**: `CamposForaDaTrilha::MASCARAR` (`cpf`, `data_nascimento`, `observacoes`,
  `observacao`) entra so como fato — o `tapActivity` do trait grava `VALOR_OCULTO` no lugar do valor
  (vazio continua vazio) e o Formatador mostra "valor oculto" (inclusive em linha antiga com o
  valor). Campo pessoal novo num model auditado: acrescente a lista.
- **Acao negada** (`Support/RegistroDeNegacoes`, gancho `renderable` no `AppServiceProvider`): 403 de
  Policy/Gate de usuario logado, **qualquer metodo** (GET negado tambem). Nao grava: `abort(403)`
  generico, plano, 404, visitante, sem rede. So `rota` e `metodo` — nunca payload/query/mensagem.
  Dedup por pessoa+rota+alvo (10 min) e teto de 30/hora por pessoa (constantes da classe).
- **Nao registre navegacao** (tela aberta). **E-mail inexistente no login** vai so para o canal de log
  `seguranca`, nunca para a trilha.
- **Juncao na leitura** (`Narrador::narrar(..., juntar: true)`): linhas do mesmo registro na mesma
  operacao viram uma (tela e PDF). A planilha chama com `juntar: false` — 1:1 com o banco. Exclusao e
  manual nao se juntam; tipos de atencao = uniao. Cobranca do atendimento: frase "cobrou o atendimento".
- **Aprovacao de desconto** (ADR-0040): o model nao usa `RegistraAtividade`; cada passo (pediu, aprovou,
  recusou, cancelou, venceu, usou) e registro manual do `AprovacoesDeDesconto`, com os valores e o motivo nas
  `properties`. Vencer nao tem autor (`causedByAnonymous`). Recusa = ponto de atencao `desconto_recusado`.
- Uma requisicao de escrita = um lote (`AgruparAtividadesDaRequisicao`); nao abra outro por fora.

## Como o Narrador acha os rotulos
- Um `Descritor` por model em `Narrador/Descritores/{NomeDoModel}` — achado **pelo nome da classe**, sem
  mapa global. Ele diz a entidade ("a venda"), o campo que da nome ao registro, os rotulos dos campos
  (com artigo: "o preco"), o que e dinheiro/percentual, referencias a outros models e verbos de estado.
  `percentuais()` sai com 2 casas ("2,50%", taxas); `percentuaisCurtos()` no formato da venda e do perfil
  ("7,5%", `App\Support\Percentual`) — e o do limite de desconto (ADR-0039).
- Coluna nova num model ja auditado: rotule no descritor no mesmo PR (senao a trilha mostra "Vendedor id: 12").
- Model novo no trait **sem descritor**: a linha aparece com o nome da coluna humanizado. Crie o
  descritor junto e cubra com teste.
- Frases dos registros manuais: `Narrador/FrasesManuais`. A busca de nomes e em lote e **dentro da rede**
  (id de outra rede vira "#id").

## Tela
ADR-0029. Periodo `de`/`ate` (1 a 31 dias, `config('auditoria.tela_max_dias')`; fuso de Sao Paulo
convertido por `DiaLocal::intervaloUtc`, nunca `whereDate`) em `Support/PeriodoAuditoria`, com atalhos
(semana comeca na segunda) e setas. `?dia=` ainda vale (`de = ate`); com `de`/`ate`, eles vencem. Sem
validacao de retencao: periodo antigo volta vazio.
- **Coluna Resumo usa o ESCOPO** (periodo + unidade), nao pessoa/categoria/modulo/ponto — senao filtrar
  uma pessoa some com as outras. O total da linha do tempo ("N acoes · M registros") usa todos os filtros.
- **"Acoes" = operacoes** (`batch_uuid`, ou a linha sozinha).
- Filtros `ponto` (`TipoPontoDeAtencao`) e `atencao=1`: um desliga o outro; valem para tela, planilha e
  PDF (vem do `RecorteAuditoriaRequest`).
- **Bloco seguinte em JSON na mesma rota** (rolagem infinita; so Admin, rede sempre filtrada). Tela e bloco
  mandam `Vary: Accept`. JS (`resources/js/auditoria.js`) so clona no que o servidor ja escapou ou insere o
  `html` do JSON; nunca `innerHTML` com texto de entrada. Cabecalho de grupo sem contagem; o JS tira o
  repetido na emenda dos blocos.
- Gavetas (resumo e detalhe) usam offcanvas do Bootstrap 5.0.2, com contorno no JS para a corrida de
  reabrir durante o fechamento e para a gaveta que vira coluna.
- Recorte invalido (GET HTML) volta para a **ultima tela renderizada com sucesso** (o controller guarda
  em `RecorteAuditoriaRequest::ULTIMA_TELA`); sem ela, a tela de hoje sem filtros. Nunca a URL anterior
  da sessao (pode ser outra invalida -> laco de redirecionamento). Os erros aparecem uma vez, na barra
  (o layout tem opt-out da secao de erros).

## Exportacao
CSV/XLSX por streaming (`EscritorAuditoria`, openspout; lidos e narrados em lotes de 500; ate 31 dias;
teto de 20 000 linhas, com linha de aviso). PDF **so de um dia** (a rota recusa periodo maior; o formulario ja leva o periodo e os filtros da tela) com as **90 atividades mais recentes**
(`pdf_max_linhas`): o dompdf monta tudo na memoria e 90 e o que cabe com folga em 128 MB no pior caso
medido (~90 MB) — nao suba sem medir. Celulas como texto e, no CSV, apostrofo antes de `=`, `+`, `-`,
`@`, tab e CR. Cada exportacao aceita grava uma linha no log `exportacoes`. As duas rotas dividem o
`throttle:10,1,auditoria-exportar` (por usuario).

## Backfill (migration da trilha por rede)
`Support/PreencherTenantDasAtividades`, idempotente: rede pelo registro afetado e depois pelo causer;
empresa so do registro afetado (nunca de Usuario); log `default` antigo ganha `alteracoes` (eventos e
caixa reaberto) ou `acessos` (pela `DescricaoAtividade::categoria()`).

## Logs estruturados
`IdentificarRequisicao` poe `request_id` no Context (e no cabecalho `X-Request-Id`); o listener de
`Authenticated` poe `usuario_id`/`rede_id`. **So ids no Context.** Canal `seguranca`
(`LOG_SEGURANCA_CANAIS`): a tentativa de entrada com e-mail sem conta, os vereditos do pacote GuardaBot
(incluem o IP do cliente) e os eventos do modulo Seguranca (ADR-0028).
