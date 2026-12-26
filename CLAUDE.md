# Meu Negocio - Contexto do Projeto

SaaS multi-tenant para pequenos negocios (clinicas, saloes, massoterapia, autonomos).
Projeto de portfolio, preparado para open source.

> **Conhecimento por contexto (lazy).** Este arquivo e o indice sempre-carregado e enxuto. O detalhe
> vive em `.claude/rules/*.md` (carregados sob demanda via `paths:` quando voce edita arquivos do
> escopo) e nas skills em `.claude/skills/`. Veja a secao **Automacao** no fim.

## Stack
- PHP ^8.3, Laravel ^13.0 · **Postgres 18** — a mesma versao em producao, local, testes e CI (ADR-0027)
- **Local igual a producao (ADR-0032/ADR-0033).** Docker Compose sobe por padrao so `app` (FrankenPHP na
  8080) e **`pgsql:5433`** (Postgres 18) — **nao ha PHP no host**; rode tudo via `docker exec meu-negocio-app <cmd>`.
  Como na producao: fila `sync` (o job roda na hora, sem worker), sessao em arquivo, CSP em `relatorio`,
  GuardaBot e confirmacao de identidade em `ativo`, e nenhum processo de agendador. Perfis opcionais:
  `processos` (`queue` = `queue:work`, `scheduler` = `schedule:work`) e `legado` (MySQL 8 e Redis, com os
  dados preservados) — `docker compose --profile <perfil> up -d <servico>`. Diferem de proposito: e-mail
  no log, arquivos no disco local, debug ligado e nenhuma chave da producao. **A lista de tarefas mora em
  `config/cron.php`** (comando => expressao cron) e tem dois consumidores: `routes/console.php`
  (`schedule:work`) e o endpoint `POST /cron/executar` — o caminho de producao, acionado por um Cron
  Trigger do Cloudflare Workers, onde nao ha processo de scheduler (ADR-0016).
- **Banco de producao: Postgres 18 (troca do SQLite concluida — ADR-0027).** O SQL nao precisa mais
  rodar em SQLite; continue preferindo o query builder (`whereLike`, `whereBetween`) a SQL cru. O
  importador (`banco:importar-sqlite`) e o volume `/data` com o SQLite antigo ficam ate existir o backup
  diario do Postgres; nao recrie `DB_IMPORT_SQLITE` na producao.
- **Servidor: FrankenPHP (Caddy + PHP embarcado) na producao E no local** — uma imagem so, do
  `Dockerfile` da raiz (estagios `base`, `dev` para o compose, `app` para o Railway), com o MESMO
  `docker/railway/Caddyfile` e `docker/railway/php.ini` (ADR-0017, ADR-0033). O local so difere no codigo
  montado e no OPcache que revalida (`docker/frankenphp/dev.ini`). O servidor garante: so o `index.php`
  executa PHP (qualquer outro `.php`/`.phtml`/`.phar` da 404), processo sem root com o codigo so de
  leitura, funcoes de processo (`exec`, `proc_open`...) desligadas no PHP da web, arquivo ate 20 MB, post
  ate 24 MB e corpo ate 32 MiB no Caddy (acima do anexo de 8 MB do app, para a validacao responder —
  `LimitesDoServidorTest` vigia), dotfiles bloqueados,
  `nosniff`, `expose_php`/`display_errors` desligados (ADR-0023). O entrypoint de producao roda
  `php artisan optimize --except=laravel-data` (nunca chame `env()` fora de `config/`). A imagem de producao
  nao carrega composer/git/unzip (estagio `vendor`), e a do FrankenPHP e fixa por versao + digest:
  atualizacao (inclusive de seguranca do PHP) chega por PR do Dependabot (`.github/dependabot.yml`). No dev, o servidor
  le Caddyfile e `.ini` do projeto montado (editou: `docker compose restart app`); o PHP tem 128M tambem
  no CLI, entao PHPStan so com `--memory-limit=512M` (ou `composer stan`). **Producao exige
  `APP_ENV=production` e `APP_DEBUG=false`**; com `production`, `GuardaDeDebug` desliga o debug de
  qualquer jeito.
- Vite + Tailwind CSS 4 + @toast-ui/calendar ^2.1.3 (Node so no host).
- Template UI: Duralux Admin 1.0.0 (template comercial; mantenha uma copia local para referencia
  visual — ver `NOTICE.md`).
- **Visual novo das telas publicas** (spec `2026-12-23-visual-novo-telas-publicas-design.md`): telas de
  entrada (`layouts/auth`) por uma camada propria (`public/css/mn-entrada.css` + `public/js/mn-entrada.js`,
  Bootstrap e tema continuam por baixo) e pagina inicial reescrita em partes (`resources/views/landing/`,
  `PaginaInicialController`, planos vindos da tabela). **Cores, fontes e medidas moram so em
  `public/css/mn-tokens.css`** (`--mn-*`): a camada e o `@theme` da landing so usam as variaveis.
- **Visual novo do painel** (etapa 2, spec `2026-12-23-visual-novo-moldura-painel-design.md`): a moldura
  do `layouts/app` por `public/css/mn-painel.css` + `public/js/mn-painel.js` (mesmos tokens) — menu azul em
  grupos com **Ajustes** recolhido, faixa de cima (titulo, `@section('subtitulo-pagina')`, trilha, unidade,
  sino e pessoa) e, no celular, gaveta + barra azul lida do menu (`BarraDoCelular`). Tela por unidade pede
  o seletor no topo com `@section('unidade-no-topo', '1')` e tira o filtro do meio. Painel inicial sem
  atalhos (aviso do caixa, numeros do dia, agenda de hoje). O miolo das telas segue no Duralux ate a parte
  de cada area. -> `.claude/rules/ui-duralux.md` ("Moldura do painel").
- **Paginas de erro no visual novo** (404, 403, 419, 500...): numero grande ao lado do titulo, tudo no
  centro no celular; textos e botoes em `App\Support\PaginaDeErro`, camada `public/css/mn-erro.css`.
  Sem script e sem banco; o "Voltar" so leva a pagina anterior do proprio sistema.

## Pacotes obrigatorios
- `spatie/laravel-permission` ^7.2 (papeis/permissoes) · `spatie/laravel-data` ^4.20 (DTOs) ·
  `spatie/laravel-activitylog` ^4.12 (auditoria).
- **Pacote local** `packages/guarda-bot` (`ricardo07g/laravel-guarda-bot`, anti-bot — ADR-0024): via
  *path repository*, com testes e `vendor/` proprios; sera publicado no Packagist. Unica excecao a
  `app/Modules/`: **nunca** importa `App\...`. -> `.claude/rules/modulos/guarda-bot.md`.

## Idioma
Tudo em portugues: tabelas, models, controllers, campos, permissoes, rotas.

---

## Arquitetura (visao geral)

- **Estrutura modular**: `app/Modules/{NomeModulo}/` com Controllers, Services, Actions, DTOs,
  Requests, Policies, Models, Views, Migrations.
- **Multi-tenant single-DB**: `rede_id` sempre (`RedeTrait` via `BaseModel`); `empresa_id` no
  transacional (`EmpresaTrait`, Admin ve tudo). Catalogo (Cliente/Servico/Produto/categorias) e
  rede-level; transacional (Agendamento/Venda/Pagamento/Despesa/Caixa/Estoque/FormaPagamento/Conta) e
  por empresa (config financeira — formas e contas — e por empresa).
  -> isolamento, ME-010 e camadas de auth em `.claude/rules/multi-tenant-seguranca.md`.
- **Licenca por empresa (ADR-0013)**: o `Plano` e da **Empresa** (`empresas.plano_id`), nao da rede —
  cada unidade e um contrato. Feature flags e assentos resolvem pela empresa em contexto via
  `App\Support\PlanoVigente`; **nunca** `$rede->plano` (nao existe). Dois planos: Gratis e Pro. Com
  "Todas as empresas" o menu vale pelo plano mais completo da selecao; a tela do recurso opera na
  unidade licenciada e confere a unidade de cada registro (`VerificarPlano`).
- **Modelo financeiro**: Titulo (`Pagamento`/`Despesa`) + Parcela + Baixa; `forma_pagamento` mora na
  parcela/baixa. -> `.claude/rules/modelo-financeiro.md`.
- **BaseModel**: `App\Models\BaseModel` (Model + `RedeTrait`). Excecoes (Model direto): Plano, Rede.
  `Usuario` = Authenticatable rede-level. Caixa/Conta/Lancamento = BaseModel + EmpresaTrait.
- **Auditoria por rede (ADR-0026)**: `activity_log` tem `rede_id`/`empresa_id`; leia sempre pelo model
  `App\Modules\Auditoria\Models\Atividade` (imutavel, escopo por rede). So o Admin consulta.
- **Perfis de acesso por rede (ADR-0025)**: `roles.rede_id` — cada rede ve/edita/atribui so os seus; o
  `Admin` e o unico perfil de sistema (global, somente leitura, nome reservado). Model `PerfilAcesso`
  (nunca `Spatie\...\Role` em `app/`/`database/`/`routes/`); resolva por
  `admin()`/`daRede()`/`atribuivelNaRede()`.
- **Desconto pela tabela e limite por perfil (ADR-0039)**: a tela de venda manda so o **cobrado**; a
  tabela vem do cadastro e `App\Support\Venda\CalculoDoDesconto` (centavos, pelos totais) calcula o
  desconto. `roles.limite_desconto` (padrao **0%**) so o Admin define, e so o Admin da/tira perfil com
  limite > 0 ou com `desconto.aprovar`. Acima do limite, so com aprovacao (proximo item). A venda guarda `pagamentos.valor_tabela`/`vendedor_id`/
  `limite_desconto_vendedor`.
- **Aprovacao de desconto a distancia (ADR-0040)**: o vendedor pede com motivo e espera na tela; aprova o
  Admin ou quem tem `desconto.aprovar` ate o proprio limite e na unidade, **nunca o proprio pedido**. O
  servidor guarda a **foto** da venda (`FotoDaVenda`): vale uma vez, 15 min, so para a venda identica —
  campo novo que mude valor, quem, o que ou como paga entra na foto. Situacao so muda por UPDATE
  condicional em `Venda/Services/AprovacoesDeDesconto`. Aviso so pelo sino (`App\Support\Sino`). Senha e
  e-mail de quem da ou aprova desconto so o Admin (ou a propria pessoa) troca; quem nao e Admin so da acesso
  as unidades que ele acessa. Consulta de fundo (sino, espera) leva `sessao.leitura`: nao regrava a sessao.
- **Relogio do negocio (ADR-0036)**: o app roda em UTC, mas o "hoje"/"agora" do negocio vem de
  `App\Support\Relogio` (fuso `app.fuso_local`, padrao Sao Paulo) — nunca `today()` para dia de
  caixa, vencimento, painel ou filtro. Coluna `date` compara com `Relogio::hoje()`; instante UTC
  (baixa, `created_at`) filtra por `diaEmUtc`/`mesEmUtc` e exibe por `Relogio::local()`; horario do
  agendamento e relogio de parede (`Relogio::parede()`). A suite roda com `APP_FUSO_LOCAL=UTC`.
- **Interface pelo perfil (ADR-0035)**: painel por blocos (`Dashboard/Support/BlocosDoPainel`: o que
  nao aparece nao e calculado), menu como dado (`App\Support\Menu\MenuLateral`: secao sem item some) e
  **botao e rota dizem a mesma coisa** (se a rota recusa, o botao nao aparece). Toda permissao do
  catalogo tem efeito (`CatalogoDePermissoesTest`); remover permissao exige migration.

### Padroes de codigo (resumo — detalhe na skill `padroes-projeto`)
- **Controller fino**: request/response + `$this->authorize(...)`, delega a Service/Action;
  `try/catch` por metodo via `tratarErro`; escrita transacional multi-empresa em
  `comEmpresaDeCriacao(...)`.
- **Service**: regra de negocio; transacao via `DB::transaction(fn)` (nunca `DB::` no controller).
- **Request unificado** `SalvarXxxRequest` (distingue por `isMethod('post')`). **DTO unificado**
  `XxxData` (spatie/laravel-data).
- **View**: `_form.blade.php` partial + busca AJAX. -> padroes visuais em `.claude/rules/ui-duralux.md`.
- **Formatacao**: `pint.json` versionado — `declare(strict_types=1)` + imports agrupados/ordenados.
  Rode `vendor/bin/pint`.
- **Commits**: `tipo(modulo): mensagem` (feat/fix/refactor/docs/chore/test).
- **Fluxo git**: trabalho novo **sempre a partir da `main` atualizada**, em branch
  `tipo/descricao-curta`, com PR. **A `main` publica em producao** (Railway) — mergear e publicar,
  entao confirme antes. `/nova-feature <descricao>` prepara o terreno; skill `fluxo-git` tem o ciclo
  completo. Um hook recusa commit/push direto na main.

---

## Modulos — completos
Auth, Tenant (Rede/Empresa/Plano), Usuario, Perfil (Meu Perfil), PerfilAcesso, Cliente, Servico,
Agenda (agendamento e operacao, venda e financeiro: cobranca na finalizacao — ADR-0018; expediente
da unidade + encaixe autorizado — ADR-0019),
Pagamento, Despesa, Estoque, Produto, Venda (VendaEtapas + VendaProduto; desconto pela tabela e limite
por perfil — ADR-0039; aprovacao de desconto a distancia — ADR-0040), FormaPagamento
(formas por empresa + recebiveis de cartao — ADR-0009), Caixa, Dashboard (blocos por perfil e plano — ADR-0035; sem atalhos e com a agenda do dia no visual novo),
Auditoria (trilha por rede e relatorio diario so do Admin, com exportacao — ADR-0026),
Seguranca (suspensao de conta, confirmacao de identidade e avisos por e-mail sobre o GuardaBot — ADR-0028;
tela **Configuracoes** com itens ativos/inativos e nota 0-100 da rede — ADR-0030; troca de senha
periodica e pedida pelo Admin — ADR-0034; acesso so por computador autorizado, com pedido, sino e
tela **Computadores** — ADR-0037; confirmacao de identidade escolhida pela rede, ao salvar por cima do
formulario — ADR-0038),
Assinatura (licenca por empresa + trial de 15 dias renovavel, so Admin ve — ADR-0013),
**Ia** (analise por IA com driver trocavel, cache por hash e cota diaria por empresa — ADR-0021;
primeira consumidora: carteira RFM em `clientes/carteira`), Arquivo (uploads genericos —
imagens/PDFs via trait `TemArquivos`, storage R2 — ADR-0008; imagens normalizadas em WebP — ADR-0015).
-> dominio de cada modulo em `.claude/rules/modulos/{modulo}.md` (lazy).

## Banco de Dados — tabelas
planos, redes (com `exigir_2fa`/`confirmacao_*`/`troca_senha_*`/`computador_autorizado*`), empresas (com `plano_id` = licenca), usuarios (com `suspenso_em`/`motivo_suspensao`/`bloqueado_ate`/`senha_alterada_em`), clientes, servicos, agendamentos, vendas_etapas, vendas_produto,
venda_produto_itens, **pagamentos** (com `valor_tabela`/`vendedor_id`/`limite_desconto_vendedor`),
**parcelas_pagamento, baixas_pagamento**, **aprovacoes_desconto** (pedido, foto da venda e decisao; ADR-0040), roles (perfis por rede, com `limite_desconto`), **despesas,
parcelas_despesa, baixas_despesa, categorias_despesa**, produtos, categorias_produto,
movimentos_estoque, caixas, **formas_pagamento**, **formas_pagamento_taxas**, **recebiveis**,
**contas**, **lancamentos**, **exportacoes**, **faturas**, **horarios_atendimento**,
**arquivos** (polimorfica), **activity_log** (auditoria; com `rede_id`/`empresa_id`), **analises_ia** (polimorfica; cache + historico + razao de consumo de IA),
**autorizacoes_computador** (pessoa x navegador: so o hash do cracha; ADR-0037).
-> convencoes de migration em `.claude/rules/banco-de-dados.md` e skill `criar-migration`.

## Traits
| Trait | Uso |
|---|---|
| RedeTrait | Global scope rede_id (via BaseModel) |
| EmpresaTrait | Global scope empresa_id (Admin ve tudo) |
| RegistraAtividade | Spatie ActivityLog |
| TratamentoErros | Error handling controllers (`tratarErro`) |
| DefineEmpresaDeCriacao | Helper `comEmpresaDeCriacao` (contexto ME-010 em escrita); `naUnidade` fixa tambem o contexto da listagem (venda) |
| TemArquivos | Anexos polimorficos (imagens/PDFs) via tabela `arquivos` + colecoes |
| ResolveIdNumericoNaRota | Id nao numerico na URL = 404 sem consultar o banco (BaseModel + models de rota fora dele) |

## UI — comportamentos globais
- **Loading de submit**: `public/js/mn-admin.js` (asset() + `?v=filemtime` nos dois layouts, fora do
  Vite). Um listener delegado troca o rotulo do botao por spinner e trava contra duplo clique. Opt-out
  por `<form data-sem-loading>`; texto por `<button data-texto-carregando="...">`. Nao acende quando o
  submit foi cancelado (respeita o `data-confirm` do SweetAlert).
- **Email**: producao envia pela **API HTTPS do Resend** (`MAIL_MAILER=resend` + `RESEND_API_KEY`),
  nunca SMTP — o Railway descarta conexao SMTP em silencio e o request pendura ate o timeout
  (ADR-0020). Dev usa `log`, testes usam `array`. Ha dois emails no sistema: o link de
  redefinicao de senha e o de **confirmacao de e-mail**. Remetente precisa de dominio verificado
  (DKIM/SPF/MX de retorno).
- **Verificacao de e-mail** (ADR-0022): `Usuario` e `MustVerifyEmail`; `verified:verificacao.aviso`
  no grupo autenticado inteiro — sem confirmar, so a tela de aviso. Vale para o registro **e** para
  usuario criado pelo Admin; trocar o e-mail zera a verificacao. Seeders, factory e `CriaTenant`
  criam usuarios ja verificados.
- **2FA** (ADR-0022): app autenticador (TOTP, `pragmarx/google2fa` + QR SVG do `bacon/bacon-qr-code`,
  sem Fortify). Opcional por usuario (aba Seguranca do Meu Perfil); o Admin pode exigir na rede
  (`redes.exigir_2fa` + middleware `exigir.2fa`) em **Seguranca › Configuracoes** (ADR-0030); mudar
  essa exigencia pede o codigo de 6 digitos do app (nada de senha ou codigo de recuperacao). Login
  em duas etapas: senha certa so cria uma pendencia de 5 min (teto de 5 erros) — autentica apos o
  codigo do app ou de recuperacao. Ligar o 2FA pede a senha e derruba as outras sessoes
  (`auth.session` + `logoutOtherDevices`). 2FA de **Admin** so o suporte redefine:
  `php artisan usuarios:redefinir-2fa {email} --motivo=`. Regra em
  `App\Modules\Auth\Services\DoisFatoresService`. Limites por pessoa, com teto por IP (escritorio
  inteiro atras do mesmo Wi-Fi entra): login 5/min por e-mail + IP e 20/min por IP (`throttle:login`);
  codigo do desafio 10/min por login pendente + IP e 30/min por IP (`throttle:dois-fatores`).
  **Codigo em 6 espacos** (componente `<x-codigo-verificacao>` + `<x-ajuda-codigo>`, ADR-0031) no login,
  "Confirme que e voce", Meu Perfil e Configuracoes; **5 erros de codigo em qualquer lugar encerram a
  sessao e bloqueiam a conta 10 min** (`BloqueioDeConta`, `usuarios.bloqueado_ate`; vale com qualquer
  modo do GuardaBot; redefinir a senha libera; mensagem so a quem acerta a senha, falando do codigo ou
  da senha conforme o metodo da pessoa). No login, os erros do codigo contam tambem por conta (5 em 10
  min entre pendencias), alem do teto da pendencia.
- **IA**: um contrato (`App\Modules\Ia\Contracts\Ia`) com drivers trocaveis por `IA_DRIVER` —
  **Workers AI** (padrao), **Gemini** (escape hatch) e **Fake** (a suite, fixado em `phpunit.xml`).
  **Desligada sem credencial**, no molde do Turnstile. Regra inegociavel: **o SQL calcula, o modelo
  so redige** — o payload chega ja classificado e arredondado, o que tambem mantem o hash do cache
  estavel. **Franquia diaria de ANALISES** (nao tokens) por empresa em
  `planos.limite_analises_ia_dia` (10 no Pro), resetando no fuso de Sao Paulo (o app roda em UTC).
  Cache hit e erro do provedor **nao** consomem franquia. ADR-0021.
- **Anti-bot — pacote GuardaBot** (ADR-0024): todo POST publico (login, registro, recuperacao,
  redefinicao, 2FA) passa pelo middleware `guarda-bot`, que soma sinais locais (UA declarado,
  cabecalhos incoerentes, honeypot + carimbo com validade e vinculo a sessao, prova de JS do script
  do pacote) num score 0-100. `GUARDA_BOT_MODO=desligado|observar|ativo` — `observar` so registra
  (1o deploy); valor desconhecido cai em `observar`. O pacote tambem traz `guarda-bot.volume` (limite
  de acesso a dado sensivel), `guarda-bot.sessao` (risco da sessao na area logada) e eventos
  (`AutomacaoSuspeita`, `VolumeExcedido`...), cada capacidade com modo proprio
  (`GUARDA_BOT_SINAIS_MODO`, `_VOLUME_MODO`, `_AREA_LOGADA_MODO`, padrao `observar`) que
  `GUARDA_BOT_MODO=desligado` **nao** desliga. O app ouve os eventos e responde em degraus
  (modulo Seguranca, ADR-0028): risco alto suspende o usuario comum e avisa os Admins; o Admin nunca
  e suspenso (so reautentica e avisa); `guarda-bot.volume`/`.sessao` cobrem clientes, exportacoes e
  usuarios (limites em `config/seguranca.php`). Suspensao, confirmacao exigida por risco e avisos so
  com `GUARDA_BOT_AREA_LOGADA_MODO=ativo`; `GUARDA_BOT_VOLUME_MODO=ativo` sozinho ja pede a confirmacao
  no limite suave e recusa no duro. Em `observar` so registra (canal de log `seguranca`). A suite
  roda `desligado` (`phpunit.xml`). Configuracao guiada: `php artisan guarda-bot:instalar`;
  conferencia: `guarda-bot:diagnosticar --ua=`. **Limite honesto:** agente de IA no Chrome real do usuario nao e
  detectavel com confiabilidade — a defesa e pegar o efeito (volume), nao a ferramenta; sinal de
  comportamento nunca bloqueia sozinho.
- **Confirmacao de identidade** (ADR-0028, **escolhida pela rede** desde o ADR-0038): por padrao o
  sistema **nao pede**, salvo tres excecoes sempre ligadas — trocar o e-mail (`confirmar.identidade:email`),
  a suspeita do anti-robo (risco/volume) e aprovar computador (`:computador`). O item **Confirmacao de
  identidade** das Configuracoes (peso 20, chave `dois_fatores_exportar`) liga as **partes**
  (`confirmar.identidade:<parte>`: `exportacoes`, `contas_admin` — alvo Admin —, `usuarios`, `perfis`,
  `descontos` — so ao aprovar, desmarcada por padrao),
  com **metodo** ("senha ou codigo" | "so o codigo do app"), **validade** do codigo (15/30/60 min; a senha
  vale sempre 5) e o **modo da exportacao** (`janela` | `cada_download` — um codigo por arquivo,
  `PasseDeDownload`). Regra em `PoliticaDeConfirmacao`. Pede **so ao gravar**, numa janela sobre o
  formulario (`data-confirmar-identidade` + `resources/js/confirmar-identidade.js`; sem JS, o fluxo da
  tela + repetir). `CONFIRMACAO_IDENTIDADE_MODO=desligado` solta so e-mail e computador (parte marcada
  vale mesmo assim); a suspeita sai com `GUARDA_BOT_AREA_LOGADA_MODO`/`_VOLUME_MODO` em `observar`. Meu
  Perfil: trocar a senha pede so a senha atual; gerar codigos e desligar o 2FA, o codigo do app. Conta
  suspensa so o Admin da rede reativa. O 5o erro de codigo (ou da senha atual) **bloqueia a conta por 10
  min** (`ConfirmacaoDeIdentidade::chaveDasTentativas`; ADR-0031). Codigo certo ja usado (anti-replay) e
  recusado sem contar. **Ativar/inativar usuario** pela lista (interruptor; o inativo sai das listas de
  atendimento novo, os agendamentos ficam) e a rede nunca fica sem Admin ativo.
- **Senha forte** (ADR-0030): padrao do sistema, sem chave — minimo de 10 caracteres com letra e
  numero; Meu Perfil e redefinicao por e-mail tambem recusam repetir a senha atual (a edicao pelo
  Admin, nao).
- **Troca de senha** (ADR-0034): item **Troca de senha periodica** (30/45/60/90 dias, peso 10) e o
  cartao **Pedir troca de senha a toda a equipe** (agora ou amanha) nas Configuracoes, os dois com o
  codigo do app. O middleware `exigir.troca.senha` (antes do `exigir.2fa`) leva quem precisa trocar a
  tela `senha.trocar` (senha atual + nova; o erro da atual conta no bloqueio de 5, sem suspender);
  faixa no layout 7 dias antes. `usuarios.senha_alterada_em` e gravada pelo model; refazer o hash da
  mesma senha nao conta (`ProvedorDeUsuarios`, driver `usuarios`). Pesos do catalogo: 20/50/20/10.
- **Computador autorizado** (ADR-0037): item **opcional, fora da nota** (peso 0, `ItemOpcional`) nas
  Configuracoes, com o prazo 1/3/6/12 meses. Cada navegador ganha um cracha (cookie `mn_computador`, so o
  hash no banco) e a autorizacao e de uma **pessoa naquele navegador**. A barreira
  `exigir.computador.autorizado` (antes do `exigir.troca.senha`) leva quem nao esta autorizado a tela de
  pedido, que abre o sistema sozinha quando o Admin aprova (e-mail + **sino** no cabecalho, que tambem
  traz os descontos a aprovar e consulta a cada 15 s + tela
  **Seguranca > Computadores**). O Admin aprova o proprio computador por **link no e-mail** (publico,
  assinado, 30 min, uso unico; o GET so mostra). **Mudar o prazo cancela todas as autorizacoes** (aviso
  fixo + alerta vermelho na janela); ligar e mudar autorizam o navegador de quem mudou. Saidas de
  emergencia: `COMPUTADOR_AUTORIZADO_MODO=desligado` e
  `php artisan seguranca:desligar-computador-autorizado {rede} --motivo=`.
- **Turnstile** (Cloudflare) e o desafio do GuardaBot em login/registro/recuperacao: middleware
  `guarda-bot.turnstile` + `<x-guarda-bot::protecao />` (armadilha + widget) na view. **Desligado sem
  chave** (`TURNSTILE_SITE_KEY`/`SECRET_KEY` vazias): widget nao renderiza e o middleware passa
  direto — dev, CI e testes rodam sem chave e sem rede. Se a Cloudflare falhar, libera (fail-open).
- **Cabecalhos de seguranca + CSP com nonce** (ADR-0023): middleware global `CabecalhosSeguranca`
  (nosniff, XFO `SAMEORIGIN`, Referrer/Permissions-Policy, COOP/CORP, HSTS so em HTTPS). A CSP nao
  tem `'unsafe-inline'` em `script-src`: **todo `<script>` inline leva `@nonce`** e nada de atributo
  `on*=` (use listener ou `data-submeter-ao-mudar`) — o lint de Blade barra os dois. Origem externa
  nova no navegador entra em `config/seguranca.php`. `CSP_MODO=ativo|relatorio|desligado`
  (`relatorio` = so avisa no console; use no 1o deploy de mudanca de politica). O cookie
  `XSRF-TOKEN` nao e emitido (`VerificarCsrf`): o JS usa o meta `csrf-token`.
- **Auditoria** (ADR-0026): trilha por rede no banco (`activity_log`), imutavel, podada por
  `activitylog:clean` (`AUDITORIA_RETENCAO_DIAS`, 365 por padrao, igual para todos os planos). Registra
  alteracoes, acessos (inclusive troca de senha, so o fato) e exportacoes; **nunca** navegacao, senha,
  segredo ou codigo; o bloqueio por erros de codigo e ponto de atencao; CPF, nascimento e observacoes so como fato (`CamposForaDaTrilha::MASCARAR`).
  Relatorio por periodo (1 a 31 dias, fuso de Sao Paulo) em `/auditoria`, so Admin (ADR-0029); exporta CSV/XLSX (ate 31 dias,
  streaming) e PDF do dia (90 atividades mais recentes — o teto cabe em 128 MB; nao suba sem medir),
  10 exportacoes/min por pessoa. Logs em JSON no stderr (`LOG_STACK=stderr`) com `request_id` e ids do
  tenant (Context) — so ids, nunca PII. Registro novo: `.claude/rules/modulos/auditoria.md`.

## Seeds (ao registrar)
Conta nova nasce **enxuta**: 1 categoria `Geral`, 1 `Produto exemplo`, 1 `Servico exemplo`,
1 `Cliente exemplo` — catalogo ficticio so gera faxina para quem acabou de entrar. Contas (Caixa +
Banco) e formas de pagamento continuam vindo do `CriarEmpresaAction`: sao infraestrutura da unidade.
A primeira empresa nasce no plano Pro com **15 dias de teste** (`empresas.trial_expira_em`,
`Empresa::DIAS_DE_TRIAL`); ao vencer, o comando `assinaturas:expirar-trial` a rebaixa para o Gratis
**sem apagar a data** — dali o Admin escolhe entre contratar o Pro ou **renovar o teste por mais 15
dias** (mesma constante, ilimitadamente, enquanto nao houver gateway). Toda a assinatura (menu, aviso de teste no layout e tela) e
**exclusiva do Admin** via `FaturaPolicy` — ADR-0013.

---

## Testes
- `tests/Feature/` por contexto (Auth, Venda, Pagamento, Caixa, MultiTenant, MultiEmpresa, Usuario,
  Produto, Servico, Estoque, Despesa, Agenda, Dashboard, PerfilAcesso, Tenant, GuardaBot, **Seguranca**, **Auditoria** —
  trilha, relatorio, exportacao e dados pessoais —, **Logs** — logs estruturados) + `_FactoriesSmokeTest`.
  O pacote GuardaBot tem a propria suite em `packages/guarda-bot/tests` (testbench).
- **O que cada feature precisa ter de teste e uma regua, nao um conselho**:
  `.claude/rules/testes-por-feature.md` (carrega ao editar `app/Modules/**` ou `tests/**`).
  Tenant-aware -> isolamento; rota mutavel -> 403; dinheiro -> estorno; regra de recusa -> um teste
  por recusa; JS de tela -> clique real. **Suite verde nao e cobertura.**
- **3389 testes** (14176 asserts) no app + **194** no pacote GuardaBot, cobrindo CRUD, isolamento
  multi-tenant/empresa, autorizacao (403), fluxos financeiros, estoque, agenda (cobranca do atendimento, estorno ao cancelar,
  expediente e encaixe autorizado), dashboard, licenca por empresa, trial (incluindo renovacao e
  visibilidade Admin-only), uploads (normalizacao em WebP e staging preservado no erro de
  validacao), recuperacao de senha (inclusive falha de envio que nao vaza cadastro), verificacao
  de e-mail (link assinado, expirado, adulterado e de outro usuario), 2FA (desafio, anti-replay,
  codigo de recuperacao, exigencia da rede, alcada e isolamento do Admin) e o
  agendador HTTP, a auditoria (tenant da trilha, imutabilidade, narracao, relatorio, exportacao,
  mascara de dado pessoal, troca de senha e logs estruturados), e a analise por IA (cache por hash, cota diaria, degradacao com provedor
  desligado e segmentacao RFM), e os cabecalhos de seguranca (todo script inline renderizado com o
  nonce do cabecalho, modos de rollout da CSP, debug travado em producao), o anti-bot (todo POST
  publico protegido, robo barrado em modo ativo, navegador real passando) e os perfis de acesso
  por rede (isolamento, nome reservado, migracao reversivel e alcada sobre o perfil Admin), o desconto
  pela tabela (conta em centavos, limite por perfil so do Admin, recusa acima do limite e formulario
  adulterado), a aprovacao de desconto (alcada, foto da venda, uso unico, vencimento, isolamento, sino), e a interface pelo perfil (painel e menu por permissao e plano, botoes e rotas alinhados, catalogo sem
  permissao morta), e a confirmacao de identidade escolhida pela rede (partes, metodo, validade, janela
  sobre o formulario, modo da exportacao) com o interruptor de usuario (trava do ultimo Admin), e a moldura
  do painel (menu em grupos, barra do celular lida do menu, unidade na faixa de cima, painel sem atalhos)
  e as paginas de erro (textos por codigo, "Voltar" so para o proprio sistema, 500 sem banco).
- `composer test` em **Postgres 18** (banco `meu_negocio_testes` do servico `pgsql`; `docker exec
  meu-negocio-app php artisan test` ou `docker compose run --rm --no-deps app php artisan test`; o CI usa um
  servico `postgres:18`) — ADR-0027. O `phpunit.xml` fixa os modos (GuardaBot e confirmacao desligados, CSP
  `ativo`), entao a suite nao depende do `.env`. Models **NAO usam `HasFactory`** — instancie via
  `XxxFactory::new()->create([...])`. Trait `tests/Concerns/CriaTenant.php`.
- Skills `gerar-teste-model` (escrever testes/factories) e `validar-implementacao` (validar uma
  feature ponta-a-ponta: testes + pint + phpstan + smoke).

## CI/CD
- `.github/workflows/ci.yml` em `push`/`pull_request` para `main`: setup PHP 8.3 (pcov) -> composer
  install -> key:generate -> **PHPStan** (nivel 5 + baseline) -> **testes** (`--coverage --min=30`)
  -> **Pint** (`--test`) -> **pacote GuardaBot** (testes isolados, testbench) -> **sync devkit**
  (`bin/sync-devkit.sh --check`).
- `.github/workflows/imagem.yml` em `push`/`pull_request` para `main`, **so quando muda o que entra na
  imagem** (`Dockerfile`, `docker/`, `composer.*`, `package*.json`, CSS/JS do Vite): monta a imagem de
  producao com cache e roda `bin/conferir-imagem.sh` (sobe contra Postgres descartavel e confere o
  servidor). E o que valida os PRs do Dependabot antes do merge. Local: `bash bin/conferir-imagem.sh`.
- **Revisao independente: local.** Antes do PR, um subagente com contexto limpo revisa o diff
  (tenancy, JS de tela, regua de testes, bug concreto, padroes) e o resultado vai na descricao do PR
  (skill `checklist-pre-pr`, secao 3). E o unico revisor do fluxo que nao escreveu o codigo. O job de
  nuvem que fazia isso (`.github/workflows/code-review.yml`, comenta no PR) esta **desativado no GitHub**
  desde 2026-12-22 — cobrava credito da API; religar: `gh workflow enable code-review.yml`.
- Skill `checklist-pre-pr` + comando `/pre-pr` rodam a porta de qualidade localmente.

## Documentacao
- `README.md` (portfolio), `CONTRIBUTING.md`, `docs/ADR/` (40 ADRs), `docs/AUTOMACAO.md` (esta
  automacao), `docs/GUIA_DE_INTERFACE.md` (principios de UI com fontes, componentes e recomendacoes),
  `docs/FECHAMENTO_PORTFOLIO.md` e `docs/FASE_1_5_MULTI_EMPRESA.md` (historicos).

---

## Automacao de Desenvolvimento (Claude Code)

Fonte canonica em `.claude/` (versionado, auto-descoberto); espelhada como plugin em `devkit/` via
`bin/sync-devkit.sh` (o CI valida a sincronia). Detalhes em `docs/AUTOMACAO.md`. Execucao sempre no
container (`docker exec meu-negocio-app <cmd>`).

- **Rules lazy** (`.claude/rules/`): conhecimento ativado por `paths:` —
  `multi-tenant-seguranca`, `modelo-financeiro`, `ui-duralux`, `javascript-telas`,
  `testes-por-feature`, `banco-de-dados`, `modulos/{modulo}`, `arquivos`, `fluxos`. Carregam so ao
  editar arquivos do escopo (contexto enxuto).
- **Skills** (`.claude/skills/`): `padroes-projeto`, `scaffold-modulo`, `gerar-teste-model`,
  `checklist-pre-pr`, `validar-implementacao`, `revisar-codigo`, `depurar`, `criar-migration`,
  `adicionar-permissao`, `documentar-adr`, `escrever-commit`, `fluxo-git`.
- **Subagents** (`.claude/agents/`): `laravel-test-writer`, `laravel-module-scaffolder`,
  `tenancy-security-reviewer`, `tech-product-owner` (+ global `laravel-senior-architect`).
- **Slash commands** (`.claude/commands/`): `/nova-feature`, `/testar`, `/migrar`, `/auditar-tenancy`,
  `/pre-pr`.
- **Hooks** (`.claude/settings.json` + `hooks/lib.sh`): Pint ao editar `.php`; **lint de Blade**
  (SweetAlert/`@json`/diretivas); bloqueio de `.env`; **bloqueio de commit/push na main**; **bloqueio
  de edicao no `devkit/`** (e gerado) + **re-sync automatico** ao mexer em `.claude/`; lembrete de
  `down()` em migrations. Os hooks leem o stdin via `lib.sh` (jq **ou** python3) — dependia so de
  `jq`, que nao existe no macOS, e falhavam calados.
- **Evals** (`evals/`): a automacao e medida, nao so escrita. Nivel 1 (integridade, no CI, sem LLM),
  nivel 2 (`bash evals/bin/triggering.sh`), nivel 3 (A/B com grader). Ver `evals/README.md`.
- **Diagnostico**: `bash bin/doctor.sh` (hooks ativos? container? main protegida? branches obsoletas?).

---

## Regras para IA
1. **Buscar padroes visuais** no Duralux antes de criar UI.
2. **Perguntar antes** de criar algo grande.
3. **Nunca pular etapas.**
4. **Validar sempre**: auth, tenant, permissao, plano.
5. **Nunca** permitir acesso cruzado entre redes/empresas.
6. **Requests unificados** (SalvarXxxRequest) · **DTOs unificados** (XxxData).
7. **Views com partial** (_form.blade.php + $entidade) · **busca AJAX** (nunca select com tudo).
8. **Models**: BaseModel + secoes ASCII art.
9. **Apos implementar**: valide com a skill `validar-implementacao` (testes + pint + phpstan + smoke).
10. **Repositorio publico (portfolio).** Commit, PR, ADR, issue e comentario sao publicos e
    permanentes — o historico do git nao esquece. **Nunca** inclua: segredos, chaves e tokens (mesmo
    de teste, salvo os publicos documentados pelo proprio fornecedor), conteudo de `.env`, valores de
    cookie/sessao, IPs, request IDs, e-mails ou dados de usuarios e clientes, saida bruta de
    scanner/log, nem URL de painel ou infraestrutura interna. **Vulnerabilidade so e descrita depois
    de corrigida em producao**, e pela correcao ("garante o debug desligado em producao"), nunca como
    receita para explorar o estado atual. Antes de commitar, revise o `git diff --cached` com isso em
    mente. Na duvida, deixe de fora e pergunte.
