---
paths:
  - "app/Modules/Seguranca/**"
  - "app/Providers/SegurancaServiceProvider.php"
  - "app/Http/Middleware/VerificarSituacaoDaConta.php"
  - "app/Http/Middleware/ConfirmarIdentidade.php"
  - "config/seguranca.php"
  - "tests/Feature/Seguranca/**"
---

# Modulo: Seguranca

O app **reage** ao GuardaBot (ADR-0028, spec `docs/superpowers/specs/2026-12-19-guarda-bot-parte-2-design.md`):
suspensao de conta, confirmacao de identidade, avisos por e-mail e eventos na trilha. O pacote
(`packages/guarda-bot`) detecta e emite; aqui o app decide. Nunca importe `App\` no pacote.

## Mapa
- `SegurancaServiceProvider`: liga `RespostaDoApp` ao contrato do pacote, ouve os 4 eventos do pacote
  + `ConfirmacaoDeIdentidadeEstourada`, aponta `guarda-bot.log_canal` para o canal `seguranca` quando
  nulo e define o gate `reativar-usuario`.
- `Listeners/ResponderAAutomacao`: a resposta em degraus (comum alto -> suspende; Admin alto ->
  exige confirmacao + aviso; resto so registra).
- `Services/SuspensaoDeConta` (suspender/reativar), `ConfirmacaoDeIdentidade` (janela na sessao,
  tentativas, `ResultadoConfirmacao`), `AvisosDeSeguranca` (e-mails com teto), `RespostaDoApp`.
- Middlewares: `verificar.conta` (derruba suspenso/desativado a cada requisicao) e
  `confirmar.identidade` (tela `identidade.confirmar`, fora do proprio middleware).
- Colunas: `usuarios.suspenso_em`, `usuarios.motivo_suspensao`. Limites e modos em `config/seguranca.php`.

## Armadilhas
- **Admin nunca e suspenso** (Admin de SISTEMA: `ehAdminDoSistema`; perfil de rede homonimo nao escapa).
  Admin em risco alto: confirmacao exigida so na sessao que subiu de nivel + aviso (1/h por motivo).
- **So age quando o evento NAO e de observacao E `area_logada` esta `ativo`.** Evento de observacao vai
  so para o log `seguranca` — nunca para a trilha (senao vira ponto de atencao de falso positivo).
- **Protecao antes da trilha**: a linha de auditoria vem depois (`finally`/try) e nao desfaz a acao.
- **Suspender e reativar sao atomicos** (`UPDATE ... whereNull/whereNotNull('suspenso_em')`, retorno
  bool = "fui eu que mudei"): so quem mudou avisa e grava trilha. Suspender rotaciona o
  `remember_token` e, com sessao em `database`, apaga as sessoes.
- Mensagens ao suspenso sao genericas (`SuspensaoDeConta::MENSAGEM`): nunca nomeie o sinal.
- **E-mails via `defer()`** (nao `app()->terminating`, que acumula entre requisicoes nos testes); teto
  por rede/usuario em `config/seguranca.php` (`avisos`); falha de envio e reportada, nunca derruba.
- **`confirmar.identidade`**: sem parametro, sempre exige na janela; `:email` so quando o e-mail
  enviado difere do atual; `:voltar` (downloads) volta a `url()->previous()` com "repita a acao".
  `exigir.2fa` libera `identidade.*` (senao quem deve ligar o 2FA nao chega a tela). Esgotar as
  tentativas emite `ConfirmacaoDeIdentidadeEstourada`; com limite ja esgotado o resultado e `Aguardar`
  (sem logout, evento nem novo hit).
- **Trilha**: `activity('acessos')` + casos de `DescricaoAtividade` (`ContaSuspensa`, `ContaReativada`,
  `EntradaDeContaSuspensa`, `IdentidadeConfirmada`, `IdentidadeRecusada`, `AutomacaoDetectada`);
  `TipoPontoDeAtencao::Automacao` no relatorio. Propriedades so com nivel e NOMES dos motivos.
- Limites de volume sao lidos ao registrar as rotas (`routes/web.php`): com `route:cache`, mudar a
  variavel pede cache novo. `middlewareFor` SUBSTITUI o que o metodo ja tinha (o `edit` de usuarios
  leva confirmacao + volume na mesma chamada).
- SQL portavel (Postgres/SQLite): sem funcao de um banco so.

## Testes
- `phpunit.xml` roda tudo `desligado` (GuardaBot e `CONFIRMACAO_IDENTIDADE_MODO`); o teste liga o modo
  de que precisa (`config([...])`), inclusive `area_logada` `ativo` para a resposta agir.
- Cenario entre redes: respeite o #42 (perfis por rede) — crie o perfil/usuario de cada rede com o
  tenant correto, sem reaproveitar perfil de outra rede.
- Regua: suspensao/reativacao (isolamento entre redes, 403 de nao-Admin, atomicidade), cada recusa da
  confirmacao, Admin nunca suspenso, evento de observacao fora da trilha.
