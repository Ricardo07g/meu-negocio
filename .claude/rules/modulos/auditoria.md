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
dia. Sobre o `spatie/laravel-activitylog` — ADR-0026.

## Entidades
- Model `Atividade` (extende o `Activity` do Spatie; `activity_model` em `config/activitylog.php`) sobre
  a tabela `activity_log`, que tem `rede_id`, `empresa_id`, `ip`, `navegador` e `causer_nome`. O tenant e
  a origem sao preenchidos no `creating` do model, nao no codigo de quem registra.
- **Leia sempre pelo model `Atividade`** (escopo por rede do usuario logado). Quem le **fora de uma
  requisicao** (exportacao, comando, job) nao tem usuario logado e o escopo nao filtra: passe `rede_id`
  explicito na consulta.
- **Imutavel**: sem rota de editar/excluir; o model recusa `update`/`delete` (inclusive quietly) e o
  builder recusa `update` em massa. So a poda apaga: `activitylog:clean --force` em `config/cron.php`
  (retencao `config('auditoria.retencao_dias')`, igual para todos os planos).
- `AtividadePolicy` (registrada no `AppServiceProvider`): `viewAny` e `exportar` so para o `Admin`.

## Como registrar algo novo
- **Alteracoes de um model de negocio** -> trait `App\Traits\RegistraAtividade` (log `alteracoes`,
  `logAll` + `logOnlyDirty`). Campo de ruido ou derivado: `protected array $atividadeIgnorar = [...]`.
  Nomes **exatos** (o `logExcept` compara por igualdade, sem curinga).
- **Evento sem model** (acesso, reabertura, exportacao, mudanca de perfil) -> registro manual com
  `activity('acessos'|'alteracoes'|'exportacoes')->...->log(DescricaoAtividade::Caso->value)`.
  Descricoes **constantes em `DescricaoAtividade`**: so acrescente casos (mudar um valor deixa de
  reconhecer as linhas antigas). O que varia (conta, periodo, motivo, perfil) vai nas `properties`,
  nunca no texto.
- **Nunca PII nem segredo**: nada de senha, token, codigo do 2FA, e-mail ou nome digitado por quem nao
  e da rede. `CamposForaDaTrilha::SEMPRE` lista o que nao entra e o que o Narrador nunca mostra.
- **Nao registre navegacao** (tela aberta). **E-mail inexistente no login** vai so para o canal de log
  `seguranca`, nunca para a trilha.
- Uma requisicao de escrita = um lote (`AgruparAtividadesDaRequisicao`); nao abra outro por fora.

## Como o Narrador acha os rotulos
- Um `Descritor` por model em `Narrador/Descritores/{NomeDoModel}` — achado **pelo nome da classe**, sem
  mapa global. Ele diz a entidade ("a venda"), o campo que da nome ao registro, os rotulos dos campos
  (com artigo: "o preco"), o que e dinheiro/percentual, referencias a outros models e verbos de estado.
- Model novo no trait **sem descritor**: a linha aparece com o nome da coluna humanizado. Crie o
  descritor junto e cubra com teste.
- Frases dos registros manuais: `Narrador/FrasesManuais`. A busca de nomes e em lote e **dentro da rede**
  (id de outra rede vira "#id").

## Exportacao
CSV/XLSX por streaming (`EscritorAuditoria`, openspout; lotes de 500; ate 31 dias; teto de linhas e de
PDF em `config/auditoria.php`, com linha de aviso), PDF do dia. Celulas como texto e, no CSV, apostrofo
antes de `=`, `+`, `-`, `@`, tab e CR. Cada exportacao aceita grava uma linha no log `exportacoes`.

## Logs estruturados
`IdentificarRequisicao` poe `request_id` no Context (e no cabecalho `X-Request-Id`); o listener de
`Authenticated` poe `usuario_id`/`rede_id`. **So ids no Context.** Canal `seguranca`
(`LOG_SEGURANCA_CANAIS`): hoje so a tentativa de entrada com e-mail sem conta.
