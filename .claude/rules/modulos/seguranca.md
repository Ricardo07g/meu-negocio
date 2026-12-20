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
- `Services/SuspensaoDeConta` (suspender/reativar, `suspensaNoBanco`), `ConfirmacaoDeIdentidade`
  (janela na sessao, tentativas, `ResultadoConfirmacao`), `AvisosDeSeguranca` (e-mails com teto),
  `RespostaDoApp`, `EncerramentoDeSessao` (logout + login com a mensagem / 401: a resposta unica de
  "conta suspensa ou desativada").
- `Support/LimitesDeVolume`: monta o `guarda-bot.volume:...` das rotas a partir da config.
- Middlewares: `verificar.conta` (derruba suspenso/desativado a cada requisicao) e
  `confirmar.identidade` (tela `identidade.confirmar`, fora do proprio middleware).
- Colunas: `usuarios.suspenso_em`, `usuarios.motivo_suspensao`. Limites e modos em `config/seguranca.php`.

## Configuracoes da rede (ADR-0030)
- Tela `seguranca.configuracoes` + `PATCH seguranca.configuracoes.alterar` (so Admin da rede). Catalogo
  em `Configuracoes/`: interface `ItemDeSeguranca` (chave estavel, peso, textos, `ativo`/`definir`),
  `CatalogoDeSeguranca` (nota = `round(100 x pesos ativos / pesos totais)`), `NivelDeSeguranca`
  (Basica < 40 <= Boa < 70 <= Forte < 100 = Excelente) e `Itens/` (`SenhaForte` 20, sempre ativo e sem
  chave; `DoisFatoresObrigatorio` 50; `DoisFatoresParaExportar` 30). **Os pesos devem somar 100**: a nota
  e normalizada, mas a tela mostra o peso cru ("+N pts"); ao adicionar item, rebalanceie
  (`test_pesos_do_catalogo_somam_100` barra).
- **Item novo:** classe em `Itens/` implementando `ItemDeSeguranca` + uma linha no
  `singleton(CatalogoDeSeguranca)` do `AppServiceProvider` (+ coluna em `redes`, se o estado for
  novo) + teste de nota e de mudanca. Chave publicada nunca muda.
- Mudar um item = **so o codigo de 6 digitos do app** (`DoisFatoresService::conferirCodigo` ->
  `ResultadoCodigo`): sem senha, sem codigo de recuperacao, **fora** do `confirmar.identidade`, throttle
  5/min. Quem nao tem 2FA ve a tela e nao altera.
- **Barreira de exportacao:** `exportar.exige.2fa` (`ExigirDoisFatoresParaExportar`) antes do
  `confirmar.identidade` nas 4 rotas de exportacao. Sem 2FA: tela `seguranca.exportacao-exige-2fa`
  (JSON 403). Com 2FA: exige janela aberta por segundo fator
  (`ConfirmacaoDeIdentidade::CHAVE_CONFIRMADA_POR`, `validaPorSegundoFator`; senha nao vale). **Ignora
  `CONFIRMACAO_IDENTIDADE_MODO`** (politica da rede, nao do ambiente).
- JS da tela: `resources/js/seguranca-configuracoes.js` (entrada no `vite.config.js`); SweetAlert 9.7.1
  = `result.value`.

## Armadilhas
- **Admin nunca e suspenso** (Admin de SISTEMA: `ehAdminDoSistema`; perfil de rede homonimo nao escapa).
  Admin em risco alto: confirmacao exigida so na sessao que subiu de nivel + aviso (1/h por motivo).
- **O ouvinte so age (suspende, marca a confirmacao exigida, avisa) quando o evento NAO e de observacao
  E `area_logada` esta `ativo`.** Evento de observacao vai so para o log `seguranca` — nunca para a
  trilha (senao vira ponto de atencao de falso positivo). A linha "automacao detectada" sai no medio
  **e** no alto. Ja a resposta a requisicao segue o modo de cada capacidade: `guarda-bot.volume` em
  `ativo` sozinho (area logada em `observar`) pede a confirmacao no suave e recusa no duro.
- **Protecao antes da trilha**: a linha de auditoria vem depois (`finally`/try) e nao desfaz a acao.
- **Suspender e reativar sao atomicos** (`UPDATE ... whereNull/whereNotNull('suspenso_em')`, retorno
  bool = "fui eu que mudei"): so quem mudou avisa e grava trilha. Suspender rotaciona o
  `remember_token` e **nao apaga sessoes**: o `verificar.conta` encerra na proxima requisicao, com a
  mensagem (apagar no banco faria a pessoa cair no login sem explicacao).
- **A requisicao que suspendeu nao e servida**: o ouvinte suspende uma instancia nova do usuario e o
  `$request->user()` continua "ativo"; em risco alto a `RespostaDoApp` consulta o banco
  (`suspensaNoBanco`) e responde com o `EncerramentoDeSessao` — ate dentro da janela de confirmacao.
- Mensagens ao suspenso sao genericas (`SuspensaoDeConta::MENSAGEM`): nunca nomeie o sinal.
- **E-mails via `defer()`** (nao `app()->terminating`, que acumula entre requisicoes nos testes); teto
  por rede/usuario em `config/seguranca.php` (`avisos`); falha de envio e reportada, nunca derruba.
  Nome digitado pelo usuario no e-mail: `Markdown::withSecuredEncoding()` (AppServiceProvider) +
  `Str::squish` no template — link, imagem e titulo viram texto. Horarios no fuso `auditoria.fuso`.
- **Campo `valor` da confirmacao nao e aparado**: o `TrimStrings` pula o POST de `confirmar-identidade`
  (`bootstrap/app.php`) — a senha vale como foi digitada, igual ao login. No 2FA, exatamente 6 digitos
  (espacos ignorados) = codigo do app; o resto = codigo de recuperacao (com ou sem hifen).
- `CONFIRMACAO_IDENTIDADE_MODO`: so `desligado` (normalizado) desliga, e so a confirmacao das rotas
  criticas; valor desconhecido = `ativo`. Risco e volume se soltam pelos modos do GuardaBot.
- **`confirmar.identidade`**: sem parametro, sempre exige na janela; `:email` so quando o e-mail
  enviado difere do atual; `:voltar` (downloads) volta a `url()->previous()` com "repita a acao".
  `exigir.2fa` libera `identidade.*` (senao quem deve ligar o 2FA nao chega a tela). Esgotar as
  tentativas emite `ConfirmacaoDeIdentidadeEstourada`; com limite ja esgotado o resultado e `Aguardar`
  (sem logout, evento nem novo hit).
- **Trilha**: `activity('acessos')` + casos de `DescricaoAtividade` (`ContaSuspensa`, `ContaReativada`,
  `EntradaDeContaSuspensa`, `IdentidadeConfirmada`, `IdentidadeRecusada`, `AutomacaoDetectada`);
  `TipoPontoDeAtencao::Automacao` no relatorio. Propriedades so com nivel e NOMES dos motivos.
- Limites de volume sao lidos ao registrar as rotas (`routes/web.php`, via `LimitesDeVolume`): com
  `route:cache`, mudar a variavel pede cache novo. Valor malformado cai em `volume_padrao` com aviso
  no canal `seguranca` (o middleware do pacote lancaria excecao em toda requisicao do balde).
  `middlewareFor` SUBSTITUI o que o metodo ja tinha (o `edit` de usuarios leva confirmacao + volume
  na mesma chamada).
- SQL portavel (Postgres/SQLite): sem funcao de um banco so.

## Testes
- `phpunit.xml` roda tudo `desligado` (GuardaBot e `CONFIRMACAO_IDENTIDADE_MODO`); o teste liga o modo
  de que precisa (`config([...])`), inclusive `area_logada` `ativo` para a resposta agir.
- Cenario entre redes: respeite o #42 (perfis por rede) — crie o perfil/usuario de cada rede com o
  tenant correto, sem reaproveitar perfil de outra rede.
- Regua: suspensao/reativacao (isolamento entre redes, 403 de nao-Admin, atomicidade), cada recusa da
  confirmacao, Admin nunca suspenso, evento de observacao fora da trilha.
