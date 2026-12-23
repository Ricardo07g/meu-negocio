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
- `Services/BloqueioDeConta` (ADR-0031), `Services/PoliticaDeConfirmacao` (ADR-0038), `Support/PasseDeDownload`, enums
  `OrigemDoBloqueio`, `ModoExportacao`, `ParteDaConfirmacao` e `MetodoDeConfirmacao`.
- Colunas: `usuarios.suspenso_em`, `usuarios.motivo_suspensao`, `usuarios.bloqueado_ate`, `usuarios.senha_alterada_em`, `redes.confirmacao_*` (ADR-0038), `redes.troca_senha_*` (ADR-0034), `redes.computador_autorizado*` (ADR-0037). Limites e modos em `config/seguranca.php`.

## Configuracoes da rede (ADR-0030)
- Tela `seguranca.configuracoes` + `PATCH seguranca.configuracoes.alterar` (so Admin da rede). Catalogo
  em `Configuracoes/`: interface `ItemDeSeguranca` (chave estavel, peso, textos, `ativo`/`definir`),
  `CatalogoDeSeguranca` (nota = `round(100 x pesos ativos / pesos totais)`), `NivelDeSeguranca`
  (Basica < 40 <= Boa < 70 <= Forte < 100 = Excelente) e `Itens/` (`SenhaForte` 20, sempre ativo e sem
  chave; `DoisFatoresObrigatorio` 50; `ConfirmacaoDaRede` 20 ("Confirmacao de identidade", chave
  `dois_fatores_exportar`); `TrocaDeSenhaPeriodica` 10;
  `ComputadorAutorizado` 0, opcional). **Os pesos devem somar 100**: a nota
  e normalizada, mas a tela mostra o peso cru ("+N pts"); ao adicionar item, rebalanceie
  (`test_pesos_do_catalogo_somam_100` barra) — ou marque-o `ItemOpcional` (peso 0, fora da nota e do
  "O que falta", "Opcional: nao muda a nota" na tela, fora do contador "X de N ativas"; ADR-0037).
- Interfaces opcionais do catalogo: `ItemComAlertaDosModos` (aviso fixo sob as opcoes + alerta vermelho
  na janela ANTES do efeito + texto do botao; `data-alerta`/`data-botao` nos radios) e
  `ItemComConfirmacaoPropria` (a frase de ligar/desligar, quando "<nome> ativada" nao concorda) e
  `ItemComAjustes` (varias escolhas por item, cada uma um `AjusteDoItem` de radios ou caixas, gravada
  por `PATCH seguranca.configuracoes.ajuste` — `ConfiguracoesDeSeguranca::alterarAjuste`: recusas que
  nao dependem do codigo vem antes dele e nao contam; balde proprio `throttle:10,1,configuracoes-ajustes`).
- **Item novo:** classe em `Itens/` implementando `ItemDeSeguranca` + uma linha no
  `singleton(CatalogoDeSeguranca)` do `AppServiceProvider` (+ coluna em `redes`, se o estado for
  novo) + teste de nota e de mudanca. Chave publicada nunca muda.
- Mudar um item = **so o codigo de 6 digitos do app** (`DoisFatoresService::conferirCodigo` ->
  `ResultadoCodigo`): sem senha, sem codigo de recuperacao, **fora** do `confirmar.identidade`, throttle
  5/min. Quem nao tem 2FA ve a tela e nao altera.
- **Barreira de exportacao:** `exportar.exige.2fa` (`ExigirDoisFatoresParaExportar`) antes do
  `confirmar.identidade:exportacoes` nas rotas de exportacao; so age com Exportacoes marcada e "so o
  codigo do app" (ADR-0038) e cuida do "um codigo a cada arquivo" (`PasseDeDownload`). Sem 2FA: tela
  `seguranca.exige-2fa` (JSON 403 `{exige_2fa: true}`). **Ignora `CONFIRMACAO_IDENTIDADE_MODO`**
  (politica da rede, nao do ambiente).
- JS da tela: `resources/js/seguranca-configuracoes.js` (entrada no `vite.config.js`); SweetAlert 9.7.1
  = `result.value`.

## Confirmacao de identidade escolhida pela rede (ADR-0038, altera 0028/0030/0031)
- **Padrao: nao pede.** Sempre pedem so tres excecoes: trocar o e-mail (`confirmar.identidade:email`),
  a suspeita do anti-robo (`CHAVE_EXIGIDA`, `VerificarSituacaoDaConta`) e aprovar computador
  (`confirmar.identidade:computador`). `CONFIRMACAO_IDENTIDADE_MODO=desligado` solta so e-mail e computador.
- **Partes** (`ParteDaConfirmacao`, colunas `redes.confirmacao_<parte>`): `exportacoes`, `contas_admin`,
  `usuarios`, `perfis`, `descontos` (aprovar desconto, ADR-0040; nasce desmarcada). Rota com parte: `confirmar.identidade:<parte>` -> `PoliticaDeConfirmacao::exige`;
  `partesDaAcao` troca `usuarios` por `contas_admin` quando o alvo e Admin de sistema e soma quando o
  `papel` enviado e o Admin. Parte marcada vale mesmo com o ambiente `desligado`.
- **Metodo** (`confirmacao_metodo`): `senha_ou_codigo` | `so_codigo` (sem 2FA ->
  `ConfirmacaoDeIdentidade::explicarQueFaltaO2fa`; so vale janela por segundo fator). **Validade:** senha 5
  min sempre; codigo `confirmacao_minutos` (15/30/60; 15 com o item desligado) — `minutosDaJanela`.
- **So ao gravar**, nunca ao abrir. Form marcado `data-confirmar-identidade="<partes>"` (+
  `data-confirmar-se-admin` le o `select[name=papel]`) abre a janela de `resources/js/confirmar-identidade.js`
  (`GET identidade.situacao` -> `POST identidade.confirmar.enviar` em JSON: 200 `confirmada`, 422
  `errors.valor`/`restantes`, 401 `encerrada`). `MN.confirmarIdentidade(partes)` para acao sem form.
- **Meu Perfil:** `perfil.senha` sem confirmacao (senha atual errada conta no bloqueio, origem
  `TrocaDeSenha`); codigos e desligar o 2FA pedem o codigo do app (`CodigoDoisFatoresRequest`; desligar
  aceita recuperacao com `origem=recuperacao`); ligar segue com senha + codigo.
- Trilha: `ConfirmacaoDaRedeLigada`/`Desligada`, `AjusteDaConfirmacaoAlterado`; aviso
  `TipoAviso::ConfirmacaoDaRedeAlterada` (valor gravado antigo). Colunas fora da trilha generica.

## Bloqueio por erros de codigo (ADR-0031, altera o 0028)
- **5 erros de codigo na confirmacao, em qualquer lugar (login, "Confirme que e voce", janela das
  Configuracoes), encerram a sessao e bloqueiam a conta por 10 min.** Porta unica:
  `BloqueioDeConta` (`OrigemDoBloqueio`: Login/Confirmacao/Configuracoes/TrocaDeSenha — esta tambem
  para a senha atual do Meu Perfil; o 2FA do Meu Perfil conta como Confirmacao). Estado em
  `usuarios.bloqueado_ate` (sobrevive a cache limpo); fora do `$fillable` (`forceFill`).
- **Contador compartilhado**: `ConfirmacaoDeIdentidade::chaveDasTentativas` (`confirmacao-identidade:{id}`,
  5 erros em 10 min, zera no acerto). A janela das Configuracoes soma nele via `registrarErroDeCodigo`;
  conta codigo do app, de recuperacao e, sem 2FA, a senha. O 422 leva `restantes`; sessao ja encerrada
  devolve 401 `encerrada` (a janela leva ao login com a mensagem). `estourar($usuario, $origem)` encerra
  e bloqueia; o bloqueio zera este contador e o do login.
- **Login**: alem do teto da pendencia, os erros do codigo contam por conta
  (`PendenciaDoisFatores::chaveDosErrosDaConta`, 5 em 10 min entre pendencias/navegadores); o 5o de
  qualquer um bloqueia (origem `Login`); acerto zera (`concluir`).
- **Codigo ja usado nao conta** (`ResultadoCodigo::JaUsado`/`ResultadoConfirmacao::JaUsado`): recusado com
  "Esse codigo ja foi usado...", sem hit no contador, sem `IdentidadeRecusada` na trilha e sem "Restam N"
  (422 com `restantes: null`); so uma linha no log `seguranca` com ids. Vale na confirmacao, nas
  Configuracoes e na troca de modo.
- **Mensagem do bloqueio** (`BloqueioDeConta::mensagem`) segue o metodo da pessoa: com 2FA, "codigo
  errado"; sem 2FA, "senha errada". Suspenso no mesmo estouro (comum, `area_logada` ativo) ve
  `SuspensaoDeConta::MENSAGEM`. E-mails genericos (codigo do aplicativo ou senha).
- Erro da confirmacao: "Codigo invalido." com 2FA (a senha nao vale ali), "Senha incorreta." sem 2FA; o
  campo de senha tambem mostra as tentativas restantes (texto unico em
  `ConfirmacaoDeIdentidade::textoDasTentativasRestantes`).
- **Derrubar sessoes**: gira o `remember_token`; o `verificar.conta` encerra a sessao autenticada antes
  de `bloqueado_ate` (marca na sessao pelo evento `Login`). Vence sozinho; **redefinir a senha libera**.
  Sem desbloqueio manual do Admin.
- **Vale com qualquer modo do GuardaBot**: os modos governam so suspensao e avisos de automacao (o
  ouvinte que suspende no estouro seguiu como estava). Mensagem com horario (`auditoria.fuso`) so para
  quem acertou a senha; erro de senha segue "Credenciais invalidas." (nao revela contas bloqueadas).
- E-mails (pessoa + Admins sem a propria pessoa) com teto de 1/h por pessoa, via `defer()`; trilha
  `ContaBloqueadaPorErrosDeCodigo` (ponto de atencao); log `seguranca` so com ids e o lugar.

## Modos da exportacao (ADR-0031)
- `redes.confirmacao_exportacao_modo` (`ModoExportacao`: `janela` padrao | `cada_download`), fora do
  `$fillable`. Desde o ADR-0038 e o ajuste `exportacao` do item Confirmacao de identidade (codigo do app,
  `alterarAjuste`, trilha e aviso aos Admins); `cada_download` so com "so o codigo" e Exportacoes
  marcada — mudar o metodo ou desmarcar a parte o devolve a `janela`. A nota nao muda com o modo.
- `cada_download` cobre `PasseDeDownload::ROTAS` (`contas.exportacoes.baixar`, `auditoria.exportar`,
  `auditoria.pdf`): um codigo (app ou recuperacao, nunca senha) por arquivo; a janela de 15 min e
  **ignorada** neles. `contas.exportar` (pedir o extrato) segue a confirmacao normal.
- **`PasseDeDownload`** (sessao): `pedir` (URL exata que pediu o codigo, feito pelo
  `exportar.exige.2fa`), `emitir` (so no acerto por codigo no "Confirme que e voce"; senha so descarta o
  pedido), `consumir` (download com a mesma `fullUrl()`, apaga a passagem). O pedido espera o codigo
  por 15 min (`VALIDADE_PEDIDO_MINUTOS`); a passagem vale 5 min (`VALIDADE_PASSE_MINUTOS`). Um codigo
  digitado para outra acao nunca vira passagem. Mesmo codigo do app no mesmo passo de 30 s e recusado
  (`ResultadoConfirmacao::JaUsado`, sem contar) e nao cria passagem.
- **Download automatico**: apos confirmar, o controller poe `download_automatico` (URL) no flash; os
  layouts publicam `<meta name="download-automatico">` e o `public/js/mn-admin.js` navega para ela e
  troca o botao `[data-download-automatico-botao]` pelo aviso "O download comecou..." (sem JS, o
  botao "Baixar o arquivo" continua).
- **Janela de ligar o item com modos**: mostra `ItemComModos::oQueMudaAoLigar` (so o modo gravado +
  "Da para mudar em..."); os tres estados ficam no (i). A tela entrega `data-restantes`/
  `data-limite-tentativas` (contador da conta) para a janela abrir dizendo quanto resta.
- `Rede` tem `$attributes` com os padroes de `confirmacao_*` (instancia nova nunca tem escolha nula).
- **`ItemComModos` carrega os textos do item** (legenda, explicacao, efeito, pergunta da janela,
  confirmacao, aviso de desligado e as duas recusas): a tela, o JS (`data-pergunta`/`data-efeito`) e o
  service so os leem. Opcoes sem explicacao ficam lado a lado (`.seg-modos-em-linha`).

## Troca de senha (ADR-0034)
- **`usuarios.senha_alterada_em`**: o `Usuario::saving` grava quando `password` muda — todo caminho
  (cadastro, Perfil, redefinicao, edicao pelo Admin, troca obrigatoria). Fora da trilha. Nulo = "antes
  de qualquer pedido". Para simular senha antiga em teste, `update` pelo query builder (o model regrava).
  **Refazer o hash da mesma senha nao conta**: o `ProvedorDeUsuarios` (`App\Modules\Auth\Support`, driver
  `usuarios` em `config/auth.php`) envolve o `rehashPasswordIfRequired` (login com custo novo,
  `logoutOtherDevices` ao ligar o 2FA) em `Usuario::semMarcarTrocaDeSenha`.
- **Regra em `Services/TrocaDeSenha`** (`motivo`, `venceEm`, `aviso`, `podeTrocar`, `pedir`, `progresso`,
  `totalDaEquipe`); enums `MotivoTrocaDeSenha` (Periodica/PedidoDoAdmin) e `QuandoTrocarSenha`.
- **Item `TrocaDeSenhaPeriodica`** (peso 10; modos `30/45/60/90`, padrao 45 em `redes.troca_senha_dias`):
  vence em `max(senha_alterada_em, troca_senha_desde) + dias`. **Ligar e mudar o periodo regravam
  `troca_senha_desde`** (ninguem e barrado pela mudanca). Faixa no layout 7 dias antes (`DIAS_DE_AVISO`).
- **Pedido do Admin** (`POST seguranca.configuracoes.troca-senha`, mesmo codigo/contador/throttle das
  Configuracoes): `troca_senha_pedida_em` + `troca_senha_vale_a_partir` (agora ou 00:00 de amanha no
  `auditoria.fuso`). Precisa trocar quem tem senha anterior ao pedido. Pedir de novo substitui. Na
  janela, o 6o digito **nao** envia sozinho (`envioAutomatico: false`).
- **Barreira `exigir.troca.senha`** (`App\Http\Middleware\ExigirTrocaDeSenha`) depois do `verificar.rede`
  e ANTES do `exigir.2fa`, que libera `senha.trocar*`. Ela libera `identidade.*` (a confirmacao exigida
  por risco vem antes; sem isso as duas telas se mandam uma para a outra). Pagina: `setIntendedUrl` +
  redirect, mantendo o flash `sucesso` (o Admin que pede "Agora" ve a confirmacao na tela de troca);
  JSON: 403 `troca_senha: true` + `trocar_url` + cabecalho `X-Troca-Senha: 1`, que o
  `MN.pedirConfirmacaoSeNecessario` (`public/js/mn-admin.js`) le para levar as telas AJAX a troca.
- **Tela `senha.trocar`** (`TrocaDeSenhaController`, `layouts.auth` com `@section('sem-voltar-ao-site')`):
  senha atual (nao aparada — `bootstrap/app.php`), nova e repeticao. Senha atual errada =
  `registrarErroDeCodigo(..., OrigemDoBloqueio::TrocaDeSenha)`; 5o = encerra e bloqueia 10 min, **sem**
  `ConfirmacaoDeIdentidadeEstourada` (nao suspende o comum com `area_logada` ativo) e com a mensagem
  falando da senha (`BloqueioDeConta::mensagem($u, OrigemDoBloqueio::TrocaDeSenha)`). Sucesso: trilha
  `AlterouAPropriaSenha` com `motivo`, e-mail `SenhaAlterada`, `redirect()->intended`. Sem motivo nem
  aviso, volta ao inicio (troca voluntaria e no Meu Perfil). Troca antecipada (`opcional`, vinda da
  faixa) ganha o botao "Voltar ao sistema".
- **Segredos fora do `withInput()`**: lista unica em `App\Support\CamposSecretos::CAMPOS`, usada pelo
  `dontFlash` da validacao (`bootstrap/app.php`) e pelo `TratamentoErros` (a sessao fica no banco).
  **Nunca** acrescente `valor` nem `codigo` ali: sao o dinheiro dos pagamentos e o SKU do produto.
- **Origem do bloqueio no cache** (`bloqueio-origem:{id}`, ate o `bloqueado_ate`): o
  `BloqueioDeConta::mensagem` sem origem a le, entao o login e as sessoes abertas falam da senha quando o
  bloqueio veio da troca. Sem o cache, cai na regra do metodo (so texto). O log
  `seguranca.identidade_estourada` traz a `origem`.
- O `ConfiguracoesDeSeguranca` confere a alcada de novo (`exigirAlcada`, `RedePolicy::configurarSeguranca`)
  em `alterar`/`alterarModo`/`pedirTrocaDeSenha`: comando ou job que chame o service direto e recusado.
  A recusa de modo vazio vem do item (`ItemComModos::recusaDoModoInvalido`) no `AlterarModoRequest`.
- As datas `troca_senha_desde/pedida_em/vale_a_partir` ficam fora da trilha de alteracoes da Rede
  (`$atividadeIgnorar`); cada acao tem linha propria (`RedePassouAExigirTrocaDeSenhaPeriodica`,
  `RedeDeixouDe...`, `PeriodoDaTrocaDeSenhaAlterado`, `PediuTrocaDeSenhaDaEquipe`).

## Computador autorizado (ADR-0037)
- **Regra em `Services/ComputadorAutorizado`**; tabela `autorizacoes_computador` (model
  `AutorizacaoDeComputador`, BaseModel; enums `SituacaoDaAutorizacao` Pendente/Aprovada/Recusada/Encerrada,
  `FormaDeAprovacao` Admin/Email/AoConfigurar, `MotivoDoEncerramento` Revogada/PrazoAlterado/Substituida/Vencida/ItemDesligado).
  Colunas `redes.computador_autorizado` e `redes.computador_autorizado_meses` (1/3/6/12, padrao 3), fora
  do `$fillable`.
- **Cracha**: cookie `mn_computador` (`ComputadorAutorizado::COOKIE`), token `^[A-Za-z0-9]{40}$`, 400 dias
  (reemitido 1x por dia de uso autorizado: `renovarCracha`, marca na sessao),
  HttpOnly/Lax, criptografado. **So o hash SHA-256 vai ao banco**; token e hash nunca em log, trilha, tela
  ou e-mail. Uma autorizacao por pessoa por navegador.
- **Barreira `exigir.computador.autorizado`** (`ExigirComputadorAutorizado`) depois do `verificar.rede` e
  antes do `exigir.troca.senha`; libera `identidade.*`. Pagina: `setIntendedUrl` + tela
  `computador.autorizacao`; JSON: 403 `computador_autorizado: true` + `computador_url` + cabecalho
  `X-Computador-Autorizado: 1` (lido pelo `MN.pedirConfirmacaoSeNecessario`). `COMPUTADOR_AUTORIZADO_MODO`:
  so `desligado` (normalizado) desliga no ambiente.
- **Pedido** (`AutorizacaoDoComputadorController`): no maximo 3 pendentes por pessoa (`max_pendentes`); a
  tela consulta `computador.autorizacao.situacao` a cada 5 s (`resources/js/computador-autorizacao.js`).
  E-mail do pedido aos Admins com teto proprio por rede (`teto_emails_por_hora`); o botao so leva ao sistema.
- **Admin barrado** recebe o link do e-mail (`ConfirmacaoDoComputadorPorEmailController`): rota publica,
  assinada (conferida no controller, 410 claro), 30 min, token de uso unico (`link_hash`); GET so mostra,
  POST aprova (com `guarda-bot`). Links dos e-mails montados no `app.url` (assinatura `absolute: false`).
  O GET da tela so abre pedido se couber sem substituir (`temEspacoParaPedido`) e so reenvia o link quando
  o anterior nao vale (`linkValido`); sem link valendo, estado `admin-sem-link` (sem consulta automatica).
  Limites do link: 1/min no reenviar (aviso na tela) e 5/h por Admin (`LINKS_POR_HORA`). Ligar o item e
  mudar o prazo autorizam o navegador de quem mudou (`autorizarNavegadorDoAdmin`, forma AoConfigurar).
- **Gestao** em `seguranca.computadores` (`ComputadoresController` + `AutorizacaoDeComputadorPolicy`: Admin
  do sistema da mesma rede). Aprovar passa por `confirmar.identidade`; o Admin nao revoga o navegador que
  esta usando. **Sino** (ADR-0040): `App\Support\Sino\PendenciasDoSino::para()` reune computadores (so o
  Admin) e descontos que a pessoa pode aprovar; `partials/sino`, consulta `sino.pendencias` a cada 15 s pelo
  `public/js/mn-admin.js`, so com interacao nos ultimos 15 min, sem nunca navegar (nao-200 para o sino).
  Nada em navegador nao liberado nem em `identidade.*`. Descontos sao so links, trocados inteiros
  (`partials/sino-descontos`); computadores tem formularios com `data-confirm`, entao a lista so muda
  recarregando. Pendencia nova de outro tipo: um grupo a mais ali, nunca outro sino.
  Pedido de pessoa desativada/suspensa/excluida e de Admin ficam fora da lista (`pedidosPendentes`).
- **Mudar o prazo** = `encerrarTodasPorPrazo` (um UPDATE nas aprovadas valendo) + prazo novo + reautoriza
  quem mudou; pendentes ficam. **Desligar** (tela ou comando) encerra os pendentes
  (`encerrarPedidosAoDesligar`, motivo ItemDesligado) e mantem as aprovadas. Download barrado guarda a
  pagina anterior como destino. Vencimento: 00:00 (`auditoria.fuso`) do dia seguinte a aprovacao + N meses.
- Saida de emergencia do suporte: `php artisan seguranca:desligar-computador-autorizado {rede} --motivo=`
  (trilha sem causador, narrada como "O suporte..."; aviso a todos os Admins).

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
