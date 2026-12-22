# Segurança › Computador autorizado: a equipe só entra pelos computadores que o Admin aprovou

> Spec de design. Base visual: protótipo aprovado pelo dono do projeto em 2026-12-22 (mantido fora
> do repositório), com um ajuste pedido: as 6 caixas do código **centralizadas** na janela. Esta spec
> descreve o que o protótipo mostra; onde os dois divergirem, vale a spec.

## 1. Intenção e porquê

Em muitos negócios pequenos (salão, clínica, loja) a equipe só deveria usar o sistema **no computador
da empresa**. Hoje quem tem login entra de qualquer lugar: em casa, longe de quem cuida do negócio, a
pessoa pode mostrar a agenda ou a carteira de clientes a terceiros, ou mexer em coisas fora do
expediente. O dono quer **poder** restringir o acesso aos computadores que ele aprovou.

Não serve para todo negócio (autônomo, equipe que atende fora). Por isso é **opcional**: um item a
mais em **Segurança › Configurações**, desligado por padrão.

Ligado, quem entra por um computador ainda não aprovado **não usa o sistema**: cai numa tela que abre
um **pedido de autorização** e fica esperando. Só o **Admin** aprova. Aprovado, aquele navegador passa
a entrar normalmente até o **prazo** que o Admin escolheu (1, 3, 6 meses ou 1 ano); vencido, a pessoa
pede de novo. O Admin também está sujeito à regra, mas aprova o próprio computador **por um link no
e-mail** — assim nunca fica trancado para fora.

A medida é uma **barreira de rotina, não blindagem**: tira o uso casual de casa. Quem copiar de
propósito o cookie do computador da loja para outro passa — e a tela não promete mais que isso.

## 2. O que já existe

- Catálogo de itens (`ItemDeSeguranca`, `ItemComModos`, `CatalogoDeSeguranca`, ADR-0030) com nota
  normalizada; pesos atuais 20/50/20/10 (senha forte, 2FA obrigatória, 2FA para exportar, troca
  periódica). `test_pesos_do_catalogo_somam_100` barra soma diferente de 100.
- Mudança de item e de modo = PATCH por AJAX com o **código do app** (`ConfiguracoesDeSeguranca`),
  com o contador da conta (5 erros = bloqueio de 10 min, `BloqueioDeConta`) e o código já usado sem
  contar. A janela (SweetAlert 9.7.1, `resources/js/seguranca-configuracoes.js`) usa o componente de 6
  espaços (`criarCodigo` + `montarCodigo`), que **já centraliza** as caixas (`margin-inline: auto`).
- Barreiras "até resolver" no grupo autenticado, como molde: `exigir.troca.senha`
  (`ExigirTrocaDeSenha`: página → redirect com destino guardado; JSON → 403 + cabeçalho lido pelo
  `MN.pedirConfirmacaoSeNecessario` em `public/js/mn-admin.js`) e `exigir.2fa`.
- `confirmar.identidade` (código ou senha, janela de 15 min); em POST, volta à página anterior com
  "repita a ação".
- Avisos por e-mail aos Admins (`AvisosDeSeguranca`, `TipoAviso`, teto por rede) e o escopo
  `Usuario::adminsDoSistema()` / `ehAdminDoSistema()`.
- Trilha `activity('acessos')` com `DescricaoAtividade` e frases no Narrador.
- O tema Duralux traz o padrão de **notificações no cabeçalho** (`nxl-notifications-menu` no
  `theme.min.css`), ainda não usado pelo sistema.

## 3. Objetivos

- Item **Acesso só por computador autorizado** no catálogo, com chave e prazo (modos 1/3/6/12 meses).
- Barreira `exigir.computador.autorizado`: num navegador sem autorização válida, a pessoa só alcança a
  **tela de pedido** (e sair).
- **Pedido** de autorização pela pessoa, com nome opcional do computador; **aprovação** só pelo Admin.
- **Admin aprova o próprio computador por link no e-mail**.
- Os Admins ficam sabendo pelo **e-mail** e pelo **sino** no cabeçalho; gestão na tela nova
  **Segurança › Computadores** (pedidos, autorizados, encerrados; aprovar, recusar, revogar).
- **Mudar o prazo cancela todas as autorizações** — dito com todas as letras antes de confirmar.
- Tudo na auditoria; os outros Admins recebem aviso quando o item muda.

## 4. Não objetivos

- Central de notificações genérica (o sino desta entrega lista só pedidos de computador).
- Vínculo com IP, rede Wi-Fi ou geolocalização; identificar a máquina física.
- Aviso antecipado de vencimento para a pessoa (faixa "vence em N dias") e renovação antecipada.
- Aprovar pelo próprio e-mail o pedido de outra pessoa (o e-mail do Admin só leva ao sistema).
- Exigência por perfil ou por pessoa (a regra vale para a rede inteira).
- Lista "meus computadores" no Meu Perfil.

## 5. Anti-objetivos (fracasso mesmo funcionando)

- O **único Admin trancado para fora** da própria rede.
- O Admin que liga o item ou muda o prazo **ser barrado no mesmo clique**.
- Um e-mail encaminhado, vazado ou **pré-aberto por antivírus** liberar alguém.
- Laço de redirecionamento entre esta barreira, a troca de senha, o 2FA e a confirmação de identidade.
- Prometer mais do que entrega ("seu sistema está blindado").
- O token do navegador (ou seu hash) aparecer em log, trilha, tela ou e-mail.

## 6. Restrições

- SQL portável; colunas só com tipos do `ImportadorDoSqlite::TIPOS`. Datas gravadas em UTC e
  exibidas no fuso `auditoria.fuso`.
- CSP com nonce: nenhum script inline sem `@nonce`, nenhum `on*=`; SweetAlert 9.7.1 (`result.value`).
- Política de segurança fora do `$fillable` (`forceFill`).
- Pesos do catálogo somam 100.
- Todo POST público passa pelo `guarda-bot` (o `IntegracaoTest` do GuardaBot confere).
- Tabela nova tenant-aware: `BaseModel` (rede); `withoutGlobalScope` só com justificativa (a rota
  pública do link do e-mail).
- Público inclui idosos: Voltar/Sair e ações secundárias são **botões**, nunca link de texto.

## 7. Decisões já tomadas pelo dono do projeto

- Item opcional em Configurações; quem aprova é **sempre** o perfil Admin.
- **Uma autorização por pessoa por computador** (não por computador): três funcionárias no mesmo
  computador = três aprovações.
- Prazo escolhido pelo Admin: **1 mês, 3 meses, 6 meses ou 1 ano**; vencido, o processo recomeça.
- **Mudar o prazo invalida as autorizações de todos**, e isso precisa estar muito bem explicado.
- Admin autoriza o próprio dispositivo **por e-mail**.
- Aviso por **e-mail** e **na tela** (o desenho do sino + tela de gestão ficou com o autor; o
  protótipo foi aprovado).
- As 6 caixas do código **centralizadas** na janela.

## 8. Desenho

### 8.1 Conceito: crachá do navegador + autorização da pessoa

- **Crachá**: cookie `mn_computador` com um token aleatório (40 caracteres), `HttpOnly`,
  `SameSite=Lax`, `Secure` em HTTPS, validade de 400 dias, criptografado pelo Laravel como os
  demais. Ele só identifica o navegador e **não libera nada sozinho**. É emitido na primeira vez que a
  barreira precisa dele (na tela de pedido) ou quando o Admin liga o item / muda o prazo. **Não sai
  no logout** (é do navegador, não da sessão). No banco, só o **hash SHA-256** do token.
- **Autorização**: uma linha por pessoa + crachá, com situação e validade. A cada requisição a
  barreira confere se há autorização **aprovada e no prazo** para `(usuário logado, hash do crachá)`.
- Revogar, cancelar por mudança de prazo ou vencer = a linha deixa de valer; a próxima requisição
  daquele navegador cai na tela de pedido. Nada precisa ser apagado no computador de ninguém.

### 8.2 Dados

Em `redes` (fora do `$fillable`):

| Coluna | Tipo | Uso |
|---|---|---|
| `computador_autorizado` | boolean, padrão false | a chave do item |
| `computador_autorizado_meses` | smallint, padrão 3 | o prazo (modo); sobrevive a desligar/ligar |

Tabela nova `autorizacoes_computador` (model `AutorizacaoDeComputador`, `BaseModel`, sem empresa —
o usuário é da rede):

| Coluna | Tipo | Uso |
|---|---|---|
| `rede_id` | FK | tenant |
| `usuario_id` | FK usuarios | quem pediu / quem fica autorizado |
| `computador_hash` | char(64) | SHA-256 do token do crachá |
| `nome` | string(40), nulo | "Recepção", "Caixa" — digitado pela pessoa, opcional |
| `navegador` | string(60) | rótulo derivado do User-Agent ("Chrome no Windows"); o UA cru não é guardado |
| `situacao` | string(20) | `pendente` · `aprovada` · `recusada` · `encerrada` |
| `pedida_em` | timestamp | |
| `decidida_em` | timestamp, nulo | aprovação ou recusa |
| `decidida_por_id` | FK usuarios, nulo | quem aprovou/recusou; nulo quando foi pelo e-mail ou ao configurar |
| `forma` | string(20), nulo | `admin` (pela tela) · `email` (Admin, link) · `ao_configurar` (Admin, ao ligar/mudar prazo) |
| `expira_em` | timestamp, nulo | aprovada + N meses da rede no momento da aprovação |
| `encerrada_em` | timestamp, nulo | |
| `motivo_encerramento` | string(30), nulo | `revogada` · `prazo_alterado` · `substituida` |
| `encerrada_por_id` | FK usuarios, nulo | quem revogou |
| `link_hash` | char(64), nulo | hash do token de uso único do e-mail do Admin |
| `link_expira_em` | timestamp, nulo | 30 min |

Índices: `(rede_id, situacao)`, `(usuario_id, computador_hash)`. **No máximo uma linha viva**
(`pendente` ou `aprovada`) por `(usuario_id, computador_hash)` — garantido no service, dentro de
transação com trava; pedir de novo substitui a pendente/recusada anterior (a antiga vai a `encerrada`,
motivo `substituida`, ou é reaproveitada — à escolha de quem implementa, desde que o histórico das
decisões do Admin não se perca).

"Vencida" não é situação gravada: é `aprovada` com `expira_em` no passado.

### 8.3 A regra (`Services/ComputadorAutorizado`, nome livre)

- **Precisa de autorização** quem é da rede com o item ligado — **todos, inclusive o Admin**.
- **Autorizado** = linha `aprovada`, `expira_em` no futuro, do usuário e do hash do crachá enviado.
- **Vencimento de madrugada**: `expira_em` = 00:00 (fuso `auditoria.fuso`) do dia **seguinte** a
  "aprovação + N meses" — ninguém é barrado no meio do atendimento; a tela mostra "vale até" o último
  dia inteiro.
- **Pedir** (pessoa comum): cria/renova a pendente com `nome` e `navegador`; avisa os Admins (8.9).
  Limite: `throttle` na rota (5/min) e no máximo 3 pendentes vivas por pessoa (a 4ª substitui a mais
  antiga).
- **Pedir** (Admin): cria/renova a pendente e manda o link ao próprio e-mail (8.6). Os pedidos de
  Admin **não aparecem** para aprovação de outros Admins: só o link do e-mail aprova.
- **Aprovar** (Admin, pela tela): só pendente, só de pessoa comum da **mesma rede**; grava `forma =
  admin`, `decidida_por_id`, `expira_em = agora + meses`.
- **Recusar**: só pendente; a pessoa vê "recusado" e pode pedir de novo.
- **Revogar**: só aprovada; `encerrada`, motivo `revogada`. Um Admin pode revogar a de outro Admin
  (ele se recupera pelo e-mail), mas **não a do próprio navegador em uso** (botão desabilitado e
  recusa no servidor) — senão ele se trancaria.
- **Ligar o item**: grava a chave e **autoriza na hora o navegador do Admin que ligou** (`forma =
  ao_configurar`): ele acabou de digitar o código do app. Os demais caem na tela de pedido na próxima
  requisição. Autorizações antigas ainda no prazo (de um período anterior ligado) **voltam a valer**.
- **Desligar**: a barreira para; as linhas ficam como estão (religar reaproveita as que estão no prazo).
- **Mudar o prazo**: encerra **todas** as aprovadas da rede (motivo `prazo_alterado`, numa
  atualização só) e autoriza de novo o navegador do Admin que mudou, já com o prazo novo. Pendentes
  continuam pendentes; quando aprovadas, valem pelo prazo novo.

### 8.4 Barreira `exigir.computador.autorizado` (`ExigirComputadorAutorizado`)

Ordem no grupo autenticado: `… verificar.rede, exigir.computador.autorizado, exigir.troca.senha,
exigir.2fa`. Vem **antes** da troca de senha e do 2FA: num computador não aprovado não se troca senha
nem se configura 2FA.

- Passa: rede com o item desligado; autorização válida; rotas `identidade.*` (a confirmação exigida
  por risco, no `verificar.conta`, vem antes — sem isso, laço, como já acontece na troca de senha).
- Barra: GET de página → guarda o destino (`url.intended`) e redireciona à tela de pedido; JSON →
  403 com mensagem, `computador_url` e o cabeçalho `X-Computador-Autorizado: 1`, que o
  `MN.pedirConfirmacaoSeNecessario` passa a tratar como o da troca de senha (leva à tela).
- As rotas da tela de pedido ficam num grupo **próprio**, sem `exigir.troca.senha`/`exigir.2fa`/a
  própria barreira: `auth, auth.session, verificar.conta, verified:verificacao.aviso, verificar.rede`.
- Revogar ou cancelar derruba o uso na **próxima ação** daquele navegador (não precisa matar sessão).
- **Chave de emergência do ambiente**: `COMPUTADOR_AUTORIZADO_MODO=ativo|desligado` em
  `config/seguranca.php`, como as outras barreiras (`CONFIRMACAO_IDENTIDADE_MODO`). Só `desligado`
  (normalizado) desliga a barreira de **todas** as redes — para um defeito ou o provedor de e-mail
  fora do ar, sem publicar código; valor desconhecido vale `ativo`. Com `desligado`, a tela de
  Configurações continua mostrando o item como a rede deixou e uma linha vai ao log `seguranca` uma
  vez por requisição barrável (ou só ids). `phpunit.xml` fixa `ativo`.
- **Plano**: vale para **todos os planos** (como os demais itens de segurança; nenhum olha o plano).

### 8.5 Tela de pedido (`computador.autorizacao`, layout de autenticação)

Estados (conforme o protótipo, aba 2):

1. **Antes de pedir**: "Este computador ainda não foi liberado para você" + explicação com o nome da
   pessoa; campo opcional **"Onde fica este computador?"** (até 40 caracteres, dica "Ex.: Recepção,
   Caixa, Sala 2"; "Ajuda o Admin a reconhecer o pedido"); botões **Pedir autorização** e **Sair**.
2. **Esperando**: indicador girando, "Pedido enviado. Aguardando aprovação", "Avisamos os Admins por
   e-mail e no sistema. Pode deixar esta tela aberta: assim que aprovarem, você entra sozinha(o)"
   (texto neutro em gênero na implementação), hora do pedido, nome e navegador; botão **Sair**. A
   tela consulta a situação a cada 5 s (`GET computador/autorizacao/situacao`, JSON) e, aprovada,
   segue ao destino guardado. Sem JS: botão "Já fui aprovado(a)" recarrega.
3. **Recusado**: quem recusou e quando; "Se isso for um engano, fale com o responsável da sua
   empresa"; botões **Pedir de novo** e **Sair**.
4. **Encerrado**: mesma tela do estado 1 com a frase do motivo acima do título — "A autorização deste
   computador venceu em DD/MM.", "…foi revogada.", "O Admin mudou o prazo das autorizações: peça de
   novo.".
5. **Admin** (aba 5): "Confirme este computador pelo seu e-mail" — o pedido e o e-mail saem
   **automaticamente** na primeira chegada à tela (não a cada recarga); e-mail mascarado
   (`r•••••@dominio`); "Pode abrir o e-mail no celular: assim que você clicar no link, este computador
   entra sozinho. O link vale por 30 minutos e funciona uma vez só."; botões **Reenviar e-mail**
   (1/min, 5/h) e **Sair**; mesma consulta de 5 s.

O (i) do item e a tela explicam que **outro navegador, janela anônima ou limpar os dados do
navegador** pedem nova autorização.

### 8.6 O link do e-mail do Admin

- E-mail "Autorizar um computador novo na sua conta?" (aba 5): "Alguém entrou com a sua senha em um
  computador novo e pediu para autorizá-lo", hora, nome e navegador; botão "Sim, fui eu: autorizar
  este computador"; em vermelho: "Não foi você? Não clique. Alguém tem a sua senha: troque-a agora em
  Meu Perfil."
- O link é uma **rota pública** (sem login: o Admin pode abri-lo no celular), **assinada e temporária
  (30 min)**, com um token de **uso único** cujo hash fica em `link_hash`.
- **GET não aprova**: mostra uma página de confirmação (o que, quando, onde) com o botão
  **Autorizar este computador** (POST, com `guarda-bot`). Antivírus e pré-visualizações de e-mail
  abrem links sozinhos — o GET não pode mudar nada.
- O POST aprova (`forma = email`), apaga o token e mostra "Pronto. Pode voltar ao computador: ele
  entra sozinho.". Link vencido, já usado ou de pedido que não está mais pendente: mensagem clara e o
  caminho ("peça um link novo na tela do computador").
- Busca da linha sem escopo de tenant (não há usuário logado), por id + hash do token — a única
  exceção justificada.

### 8.7 Configurações (Admin)

- Item `ComputadorAutorizado` (chave `computador_autorizado`, ícone `feather-monitor`), nome **"Acesso
  só por computador autorizado"**, descrição "A equipe só usa o sistema nos computadores que um Admin
  aprovou. Num computador novo, a pessoa pede autorização e espera a aprovação."
- Modos `1`/`3`/`6`/`12` com rótulos "1 mês", "3 meses", "6 meses", "1 ano"; legenda **"A
  autorização vale por"**; opções em linha (como a troca periódica).
- **Aviso fixo** (âmbar) sob as opções, com o item ligado: "**Mudar o prazo cancela todas as
  autorizações.** Cada pessoa, inclusive você, vai precisar pedir autorização de novo no próximo
  acesso. Hoje são **N autorizações** valendo." — exige um texto novo por item (ex.: `avisoDosModos(Rede)`
  opcional), que a tela lê.
- **Janela de mudar o prazo**: título "Autorização valer por 6 meses?"; primeiro o efeito **em
  vermelho** ("As N autorizações de hoje serão canceladas agora. Toda a equipe vai ver a tela de
  pedido no próximo acesso e precisa de uma nova aprovação. Faça isso fora do horário de
  atendimento."), depois o efeito normal ("Daqui para a frente, cada aprovação vale por 6 meses. Este
  computador continua autorizado para você."), depois o código de 6 dígitos **centralizado**
  (componente existente) e o botão "Mudar e cancelar autorizações". O N é o da hora em que a tela
  abriu (o servidor reconta ao gravar).
- **Janela de ligar**: "A partir de agora, cada pessoa da equipe precisa de aprovação para usar o
  sistema num computador novo. Este computador fica autorizado para você. Se ligar em horário de
  atendimento, a equipe vai parar no próximo clique até você aprovar." + o prazo gravado.
- (i): "O que muda para a equipe" / "Sem isso" / "Como funciona" conforme o protótipo (aba 1).
- Ligar, desligar e mudar o prazo: trilha própria e aviso por e-mail aos outros Admins
  (`TipoAviso::ComputadorAutorizadoAlterado`).
- **Fora da nota** (decisão do dono): o item é **opcional** — não faz sentido para todo negócio. Peso
  0; no lugar de "+N pts" a linha mostra **"Opcional: não muda a nota"**; não entra em "O que falta"
  (o `CatalogoDeSeguranca::faltam()` ignora item opcional); a nota e o nível de nenhuma rede mudam.
  Conceito novo no catálogo (ex.: `ItemDeSeguranca::opcional()` ou peso 0 tratado como opcional, à
  escolha de quem implementa), com teste. Os pesos dos outros quatro continuam 20/50/20/10 e a soma,
  100.

### 8.8 Tela **Segurança › Computadores** (`seguranca.computadores`) e o sino

- Item novo no submenu Segurança, entre Configurações e Auditoria, **só para o Admin do sistema**, com
  o número de pedidos pendentes em destaque.
- Faixa azul no topo: "Cada autorização vale por N meses. Para mudar o prazo, vá em Configurações
  (isso cancela todas as autorizações)." Com o item desligado, a faixa diz que a exigência está
  desligada (a tela continua acessível para revogar).
- Abas: **Pedidos (N)** — pessoa (nome e perfil), computador (nome + navegador), pedido em, botões
  **Aprovar** / **Recusar**; **Autorizados (N)** — pessoa (selo "Admin" quando for), computador,
  aprovado por (nome, "pelo e-mail" ou "ao ligar"), vale até (selo âmbar "vence em N dias" a 15 dias
  do fim), botão **Revogar**; **Recusados e encerrados** — histórico com o motivo. Paginação simples.
- Aprovar passa por `confirmar.identidade` (é dar acesso, como criar usuário); recusar e revogar não
  (tiram acesso). Recusar e revogar pedem confirmação pelo `data-confirm` do layout.
- **Sino** no cabeçalho (padrão `nxl-notifications-menu` do Duralux), só para o Admin do sistema,
  quando o item está ligado ou há pendentes: contador vermelho; o menu lista até 5 pedidos (pessoa,
  "quer usar o sistema num computador novo", nome · navegador · há quanto tempo) com **Aprovar** e
  **Recusar** (os mesmos formulários POST) e o botão **Ver todos os pedidos**. O contador se atualiza
  sozinho a cada 60 s (consulta leve, JSON); quando mudar, o menu oferece "Há pedidos novos —
  atualizar".
- Sem modal que interrompa o Admin.

### 8.9 E-mails

- **Pedido de pessoa comum → todos os Admins** da rede (ativos, não suspensos): assunto "NOME pediu
  acesso por um computador novo — Meu Negócio"; corpo da aba 3; botão **Ver o pedido no sistema**
  (link para `seguranca.computadores`); "A aprovação é feita dentro do sistema: este e-mail não aprova
  nada sozinho. Se você não reconhece este pedido, recuse." Nome digitado pela pessoa passa pelo
  `Str::squish` + markdown seguro, como os avisos existentes. Envio via `defer()`, falha registrada e
  nunca derruba o pedido. **Teto próprio por rede** (ex.: 20/h), separado do teto dos avisos de
  segurança — no dia em que o item é ligado a equipe inteira pede ao mesmo tempo; passado o teto, o
  e-mail é retido e o sino continua mostrando.
- **Pedido do Admin → o próprio Admin**: o e-mail da 8.6, sem teto compartilhado (o limite é o do
  reenviar).

### 8.10 Auditoria

`DescricaoAtividade`, categoria Acessos, com frase no Narrador:
`PediuAutorizacaoDeComputador` (nome, navegador), `AutorizouComputador` (pessoa, forma, nome,
navegador, vale até), `RecusouComputador`, `RevogouComputador`,
`RedePassouAExigirComputadorAutorizado` (meses), `RedeDeixouDeExigirComputadorAutorizado`,
`PrazoDoComputadorAutorizadoAlterado` (de, para, canceladas). **Nunca** o token ou o hash.

### 8.11 Saída de emergência (suporte)

Comando `php artisan seguranca:desligar-computador-autorizado {rede} --motivo=` — desliga o item de uma
rede cujo único Admin perdeu o acesso ao e-mail. Registra na trilha (sem causador) e avisa os Admins.
Mesmo molde do `usuarios:redefinir-2fa`.

## 9. Testes e validação

Régua de `.claude/rules/testes-por-feature.md`:
- **Isolamento**: autorização, pedido e lista da rede A não valem nem aparecem na rede B; Admin da
  rede B não aprova/recusa/revoga pedido da A (404/403); o link do e-mail de A não aprova linha de B.
- **403**: não-Admin não abre a tela Computadores, não aprova, não recusa, não revoga, não liga o item,
  não muda o prazo; Admin não aprova pedido de outro Admin pela tela; Admin não revoga a autorização do
  próprio navegador em uso.
- **Nota**: o item ligado ou desligado não muda a nota nem aparece em "O que falta".
- **Chave do ambiente**: `desligado` deixa passar mesmo com o item ligado; valor desconhecido = `ativo`.
- **Vencimento**: a autorização vale o dia inteiro do vencimento e cai na virada (viagem no tempo).
- **Recusas** (uma cada): aprovar o que não está pendente; revogar o que não está aprovado; link
  vencido, já usado, adulterado, de pedido já decidido; GET do link não aprova; pedir com nome acima
  de 40; throttle do pedido e do reenvio; janela de prazo com código inválido (conta), já usado (não
  conta), sem 2FA, prazo fora da lista, item desligado.
- **Barreira**: item desligado passa; sem crachá → tela; crachá sem autorização → tela; aprovada passa;
  vencida, revogada, cancelada por prazo → tela com a frase certa; crachá de outra pessoa não vale
  (Maria aprovada, Ana no mesmo navegador é barrada); JSON → 403 + cabeçalho; destino guardado; sem
  laço com `identidade.*`, troca de senha e 2FA; Admin também é barrado.
- **Regra**: ligar autoriza o navegador do Admin; mudar o prazo encerra todas e reautoriza o Admin;
  desligar/religar reaproveita as válidas; expira_em respeita o prazo vigente na aprovação; uma linha
  viva por pessoa + crachá; o token nunca vai ao banco em claro.
- E-mails enviados (aos Admins, ao próprio Admin) e retidos acima do teto; frases do Narrador; pesos
  somam 100; migrations reversíveis; o comando de suporte.
- **Clique real** no navegador, com usuários de **todos os perfis**: Admin liga o item (janela,
  código centralizado), muda o prazo (aviso vermelho, todos barrados), funcionário pede, Admin vê o
  sino e aprova, a tela de espera entra sozinha, recusa e "pedir de novo", revogação derruba na
  próxima ação, Admin num navegador novo recebe o link, abre a página de confirmação e aprova, o
  navegador original entra sozinho.

## 10. Documentação

ADR-0035 (computador autorizado), `.claude/rules/modulos/seguranca.md`, `CLAUDE.md` (módulo Segurança,
tabelas, contagem de testes), devkit sincronizado.

## 11. Deixado para quem implementa

Nomes internos de classes e métodos (os da spec são sugestões), a ordem dos commits, o parser do
navegador (tabela simples: Chrome/Edge/Firefox/Safari/Opera × Windows/macOS/Android/iOS/Linux, o resto
"Navegador desconhecido"), o texto exato das recusas (no tom das existentes), o CSS do sino e da tela,
reaproveitar ou encerrar a linha anterior no "pedir de novo", se o JS do sino mora no
`public/js/mn-admin.js` ou numa entrada própria, e **como o item recebe quem mudou e o cookie** para
autorizar o navegador do Admin ao ligar/mudar o prazo (`ItemDeSeguranca::definir` e
`ItemComModos::definirModo` hoje só recebem a `Rede`: ampliar as assinaturas ou tratar o item à parte
no `ConfiguracoesDeSeguranca`).

## 12. Decisões do autor da spec (a conferir pelo dono)

1. **Fora da nota** — *decidido pelo dono em 2026-12-22*: item opcional, peso 0, fora de "O que
   falta".
2. **Sino + tela de gestão + e-mail, sem modal** (aprovado no protótipo).
3. **O e-mail do pedido de funcionário não aprova**: só leva ao sistema.
4. **O link do Admin abre uma página com botão** (GET não muda nada), por causa de antivírus que
   pré-abrem links.
5. **Ligar o item autoriza na hora o navegador do Admin que ligou**, e mudar o prazo reautoriza o
   navegador de quem mudou: ninguém se tranca no próprio clique.
6. **Ligar vale na hora** para a equipe (sem "a partir de amanhã"), com o aviso na janela.
7. **Aprovar pede "Confirme que é você"** (janela de 15 min); recusar e revogar, não.
8. **Pedido de Admin só se aprova pelo e-mail** (outro Admin não aprova pela tela).
9. **Desligar não apaga autorizações**; religar reaproveita as que estão no prazo.
10. **Prazo padrão 3 meses** (o marcado no protótipo).
11. **Campo "Onde fica este computador?"** opcional e **"Pedir de novo"** após recusa.
12. **Comando de suporte** para desligar o item de uma rede trancada.
13. **Teto próprio dos e-mails de pedido**, separado dos avisos de segurança.
14. ADR **0035**.
15. **Todos os planos** (nenhum item de segurança olha o plano).
16. **Chave de emergência `COMPUTADOR_AUTORIZADO_MODO`** no ambiente, além do comando por rede.
17. **Vencimento na virada do dia** (São Paulo), nunca no meio do atendimento.
18. **Admin revoga a de outro Admin, nunca a do próprio navegador em uso.**
