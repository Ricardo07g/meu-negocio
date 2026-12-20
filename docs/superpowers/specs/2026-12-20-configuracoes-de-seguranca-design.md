# Segurança › Configurações: nota de segurança da rede e mudanças só com o código do app

> Spec de design. Base visual: protótipo v2 aprovado pelo dono do projeto (opção "medidor com
> nota"), mantido fora do repositório. Esta spec descreve o que o protótipo mostra; onde os dois
> divergirem, vale a spec.

## 1. Intenção e porquê

Hoje a única configuração de segurança que o Admin controla — exigir a verificação em duas etapas
(2FA) de toda a equipe — mora num card no topo da listagem de usuários, e nada diz ao dono do
negócio **quão protegida a rede dele está** nem **o que falta**. A ideia é uma tela própria,
**Administração › Segurança › Configurações**, com:

- uma **nota de 0 a 100** num medidor, com um **nível** (Básica, Boa, Forte, Excelente) e a lista
  "O que falta", que aponta o próximo passo de maior impacto;
- a **lista das configurações**, cada uma com estado (ativa/inativa), quanto vale na nota e um
  ícone **ⓘ** que explica o que muda para a equipe, o risco sem ela e como funciona.

O dono quer **melhorar a segurança do sistema um item por vez**: esta entrega cria a tela e os três
primeiros itens; os próximos entram depois, cada um com a própria spec. Por isso o desenho precisa
tornar barato acrescentar um item, e a regra de ouro é: **um item só aparece na tela quando já
funciona no sistema.** Uma chave que liga e não muda nada é o pior resultado possível numa tela de
segurança.

Mudar uma configuração é um ato sério e deve **parecer sério**: cada mudança abre uma janela de
confirmação que explica o efeito e pede o **código do aplicativo autenticador**. A senha não vale —
o produto ainda não incentiva troca periódica de senha, então a senha é a credencial mais fraca que
o Admin tem.

## 2. O que já existe

- `redes.exigir_2fa` (bool) + middleware `exigir.2fa`: com a exigência ligada, quem não configurou o
  2FA só acessa `perfil.*` até configurar (ADR-0022).
- Rota `PATCH rede/exigir-2fa` (`rede.exigir-2fa`, `DoisFatoresController::exigir`,
  `ExigirDoisFatoresRequest`), autorizada por `RedePolicy::configurarSeguranca` (Admin da própria
  rede) e protegida por `confirmar.identidade`. A regra mora em
  `DoisFatoresService::definirExigencia`, que grava, registra na trilha (`activity('acessos')`) e
  avisa os outros Admins por e-mail (`TipoAviso::ExigenciaDoisFatoresAlterada`).
- Card "Verificação em duas etapas" com o botão "Exigir de todos"/"Tornar opcional" no topo de
  `app/Modules/Usuario/Views/index.blade.php`.
- `DoisFatoresService::verificarCodigo` valida um código TOTP **e consome o passo de tempo**: o
  mesmo código (ou um anterior) não passa duas vezes (anti-replay).
- Confirmação de identidade (`confirmar.identidade`, ADR-0028): pede o código do 2FA a quem tem o
  2FA e a **senha** a quem não tem; vale 15 min na sessão; `CONFIRMACAO_IDENTIDADE_MODO=desligado`
  a desliga (a suíte roda assim).
- Exportações protegidas por `confirmar.identidade` hoje: `contas.exportar` (POST de formulário),
  `contas.exportacoes.baixar` (download), `auditoria.exportar` e `auditoria.pdf` (downloads).
- Senha: `min:8` e nada mais em `RegistrarRequest`, `RedefinirSenhaController`,
  `SalvarUsuarioRequest` e `AtualizarSenhaPerfilRequest`. Só o Meu Perfil recusa repetir a senha
  atual (`Rule::notIn([senha_atual])`).
- Menu: o submenu **Segurança** (Auditoria, Perfis de Acesso), primeiro item da seção
  Administração, já existe na branch local `feat/menu-seguranca`, ainda sem commit. Esta entrega
  parte dela.

## 3. Objetivos

1. Tela **Segurança › Configurações** com medidor, nível, "O que falta" e a lista com ⓘ.
2. Três itens, todos funcionando de verdade:
   - **Senha forte** — regra do sistema, sempre ativa, sem chave (seção 8.4);
   - **Verificação em duas etapas obrigatória** — o `exigir_2fa` de hoje, que muda de casa;
   - **Verificação em duas etapas para exportar** — nova (seção 8.5).
3. Ligar ou desligar um item exige o **código do app autenticador** a cada mudança.
4. A listagem de usuários perde o card de configuração e ganha um **alerta de recomendação** com o
   botão **"Configurar"** (ícone de escudo) que leva à tela nova.
5. Acrescentar um item no futuro = escrever o item e registrá-lo num catálogo; a tela, a nota e o
   fluxo de confirmação não mudam.

## 4. Não objetivos (ficam para depois, um por vez)

- Sessão que expira por inatividade, aviso por e-mail escolhido por rede, bloqueio de automação
  escolhido por rede (hoje os dois últimos são globais, por variável de ambiente).
- Recusar senha vazada (consulta a serviço externo), histórico das últimas N senhas, troca
  periódica de senha.
- Configurações por **empresa**: tudo aqui é da **rede**.
- Mudar o 2FA do Admin pela tela nova: o próprio 2FA continua no Meu Perfil.

## 5. Anti-objetivos (seria fracasso mesmo funcionando)

- **A tela mentir.** Item que aparece ativo mas não é aplicado em algum caminho do sistema (uma rota
  de exportação esquecida, um modo de ambiente que desliga a regra sem a tela saber).
- **Mudar uma configuração com a senha**, com código de recuperação ou sem código.
- **Uma rede alcançar a configuração de outra**, ler ou gravar.
- **Oráculo de senha:** qualquer mensagem que permita ao Admin descobrir a senha de um funcionário
  (ver 8.4).
- **Trancar alguém sem saída:** quem é barrado (Admin sem 2FA na tela, pessoa sem 2FA ao exportar)
  sempre vê o motivo e um botão que leva a resolver.

## 6. Restrições

- Tudo do `CLAUDE.md`: módulos, controller fino, Service com `DB::transaction`, Request e Policy,
  `@nonce` em script inline, sem `on*=`, SQL que roda em **SQLite e Postgres**, migration com
  `down()`, tipo de coluna aceito pelo `ImportadorDoSqlite` (bool é aceito).
- **SweetAlert do Duralux é antigo** (anterior à v9, resolve com `{value: true}`, sem
  `isConfirmed`). Ver 8.3.
- CSP com nonce; JS de tela em entry do Vite (como `resources/js/auditoria.js`); chamadas AJAX usam
  `window.MN.cabecalhosAjax` e `MN.pedirConfirmacaoSeNecessario`.
- Repositório público: nada de dado real em teste, ADR ou PR.

## 7. Decisões já tomadas pelo dono do projeto

- Visual: **opção A, medidor com nota**, com ícone ⓘ de detalhes em cada item.
- **Mudar qualquer item pede o código do app**; senha não é aceita.
- **O Admin precisa ter o 2FA ativo na própria conta para mudar qualquer item.** Sem ele, a tela
  abre só para leitura.
- **Senha forte é padrão do sistema** (não é chave) e inclui **não repetir a senha atual**.
- **Verificação em duas etapas para exportar** entra como item novo; quem não tem o 2FA não exporta
  até configurar.
- Listagem de usuários: some a configuração, fica o alerta de recomendação; o botão é só
  **"Configurar"**, com o ícone de segurança.
- Evolução **um item por vez**.

## 8. Desenho

### 8.1 A tela

Rota `GET seguranca/configuracoes` (`seguranca.configuracoes`), só para quem passa em
`RedePolicy::configurarSeguranca` com a própria rede (403 para os demais). Layout padrão do admin,
breadcrumb Administração › Segurança › Configurações.

- **Coluna esquerda (card):** medidor semicircular com a nota, o nível em destaque, "N de 100
  pontos", a escala Básica · Boa · Forte · Excelente e **O que falta**: os itens inativos, do maior
  peso para o menor, cada um com "+peso". Tudo ativo: "Tudo ativo. Sua rede está no nível máximo."
- **Coluna direita (card "Configurações da rede", com "X de Y ativas"):** uma linha por item, na
  ordem do catálogo: ícone, nome, selo (**Ativa** / **Inativa** / **Sempre ativa**), botão ⓘ,
  descrição de uma linha, "+peso pts" e o controle — uma chave (switch) ou, para item sempre
  ativo, um cadeado com "padrão".
- **ⓘ** abre e fecha, na própria linha, um painel com três blocos: **O que muda para a equipe**
  (lista curta), **Sem isso** (o risco em uma frase) e **Como funciona**. Botão com `aria-expanded`
  e `aria-controls`.
- **Admin sem 2FA:** acima dos cards, um aviso "**Só leitura.** Para mudar as configurações de
  segurança, ative a verificação em duas etapas na sua conta…" com o botão **Ativar no Meu
  Perfil** (`perfil?aba=seguranca`). As chaves aparecem desabilitadas, com dica do motivo. Nota e ⓘ
  continuam disponíveis.
- Rodapé: "Toda mudança fica registrada na Auditoria: quem mudou, o quê e quando."
- Em telas estreitas as colunas empilham e o painel do ⓘ vira uma coluna.

### 8.2 Catálogo de itens e nota

Cada item é uma classe que implementa um contrato do módulo Seguranca, com: chave estável (ex.:
`senha_forte`, `dois_fatores_obrigatorio`, `dois_fatores_exportar`), nome, descrição, ícone Feather,
peso, os três textos do ⓘ, se é sempre ativo, como ler o estado da rede e como gravar a mudança.
Um catálogo lista os itens em ordem; a tela, a nota e a rota de mudança leem só o catálogo.

**Pesos desta entrega:** senha forte **20** (sempre ativa), duas etapas obrigatória **50**, duas
etapas para exportar **30**.

**Nota** = `round(100 × soma dos pesos ativos ÷ soma de todos os pesos)` — assim um item novo não
quebra a escala. **Níveis:** Básica < 40 ≤ Boa < 70 ≤ Forte < 100 = Excelente. Cores: Básica em
vermelho, Boa em âmbar, Forte e Excelente em verde. Com os pesos acima: só a senha = 20 (Básica);
+ exportar = 50 (Boa); + obrigatória = 70 (Forte); tudo = 100 (Excelente).

Textos dos itens (podem ser polidos, não reinventados):

| Item | Descrição | O que muda para a equipe | Sem isso | Como funciona |
|---|---|---|---|---|
| Senha forte | Regra do sistema para todas as redes: senha mais longa, com letras e números, e sem repetir a atual. | Vale na próxima troca de senha, no cadastro e na redefinição por e-mail. Quem já tem senha continua entrando normalmente. | Senhas curtas e repetidas são as primeiras que robôs testam. | Não tem chave: está sempre ligada e já conta na nota da sua rede. |
| Verificação em duas etapas obrigatória | Todos da equipe precisam do código do aplicativo autenticador para entrar, além da senha. | Quem ainda não configurou é levado a configurar no próximo acesso. Sem configurar, a pessoa só acessa o Meu Perfil. | Quem descobrir a senha de alguém da equipe entra no sistema como essa pessoa. | Cada pessoa usa um aplicativo como Google Authenticator ou Microsoft Authenticator no celular. |
| Verificação em duas etapas para exportar | Exportar extratos e a auditoria passa a pedir o código do aplicativo; a senha deixa de bastar. | Quem tem a verificação digita o código ao exportar, como já acontece hoje. Quem não tem é levado a configurá-la antes de conseguir exportar. | Com a senha de alguém, dá para baixar o extrato financeiro e a lista de atividades da rede. | Vale para todas as exportações: extrato de conta e relatório de auditoria (CSV, Excel e PDF). |

### 8.3 Mudar um item

**Fluxo na tela.** Clicar na chave abre uma janela de confirmação com: título "Ativar *nome*?" ou
"Desativar *nome*?"; um bloco com o efeito (ao ativar, o "O que muda para a equipe"; ao desativar,
"A nota da sua rede cai *peso* pontos." + o "Sem isso"); o campo **Código do aplicativo
autenticador** (6 dígitos, `inputmode="numeric"`, `autocomplete="one-time-code"`, só aceita
números); a ajuda "Abra o aplicativo autenticador no celular e digite o código de 6 dígitos. A
senha não vale para mudar configurações de segurança."; e os botões **Cancelar** e
**Ativar**/**Desativar**. Foco vai para o campo ao abrir; Enter confirma; Esc cancela e devolve o
foco à chave.

- Código errado, repetido ou com formato inválido: a mensagem aparece **dentro da janela**, o
  campo continua lá, selecionado, e a chave não muda. Mensagens: formato — "Digite os 6 números do
  aplicativo."; inválido — "Código inválido. Confira o horário do celular e tente o código atual do
  aplicativo."; já usado — "Esse código já foi usado. Espere o aplicativo mostrar o próximo (até 30
  segundos)."
- Sucesso: a tela é recarregada com o estado novo (nota e nível recalculados) e um aviso de sucesso
  "*Nome* ativada/desativada. Registrado na auditoria."
- **Janela:** SweetAlert do tema se a versão embarcada permitir mostrar erro dentro da janela sem
  fechá-la; se não permitir, modal do Bootstrap do tema com o mesmo visual (ícone de alerta,
  título centralizado, botões lado a lado). Quem implementa confere a versão antes de escolher.

**No servidor.** `PATCH seguranca/configuracoes/{chave}` (`seguranca.configuracoes.alterar`),
chamado por AJAX (JSON), com `ativa` (bool) e `codigo`. Em ordem:

1. `RedePolicy::configurarSeguranca` com a rede do usuário logado — a rede **nunca** vem da URL ou
   do corpo. Falha: 403.
2. Chave fora do catálogo: 404. Item sempre ativo: 422 ("Esta configuração é padrão do sistema e não
   pode ser alterada.").
3. Usuário sem 2FA ativo: 422 com a mensagem do aviso de só leitura.
4. Código validado por `DoisFatoresService::verificarCodigo` (consome o passo). **Só código do
   app**: código de recuperação e senha são recusados como código inválido.
5. Mesmo estado já gravado: sucesso sem gravar nem registrar nada.
6. Grava pelo item, numa transação. O item "duas etapas obrigatória" continua usando
   `definirExigencia` (trilha e aviso por e-mail). O item novo grava, registra na trilha e avisa os
   outros Admins do mesmo jeito.

Limite: **5 tentativas por minuto por usuário** nessa rota. A rota **não** passa por
`confirmar.identidade`: o código a cada mudança é mais forte, e empilhar as duas pediria código
duas vezes. A exigência de código desta rota **não** obedece a `CONFIRMACAO_IDENTIDADE_MODO`: é
regra do produto, não interruptor de operação.

A rota antiga `rede.exigir-2fa`, o `DoisFatoresController::exigir` e o `ExigirDoisFatoresRequest`
saem; seus testes migram para a rota nova.

### 8.4 Senha forte (padrão do sistema)

- Uma regra única de senha (`Password::defaults`) usada nas quatro entradas: registro, redefinição
  por e-mail, criação/edição de usuário pelo Admin e troca no Meu Perfil. Regra desta entrega:
  **mínimo de 10 caracteres, com letras e números**.
- **Não repetir a senha atual:** no Meu Perfil (já existe, mantém) e na **redefinição por e-mail**
  (comparar com o hash atual do dono do token): "A nova senha precisa ser diferente da atual."
- **Na edição pelo Admin, essa comparação não é feita** — avisar o Admin que a senha digitada é a
  atual do funcionário revelaria a senha dele.
- Senhas existentes continuam valendo; a regra só age quando alguém define uma senha nova.
  Seeders, factory e `CriaTenant` não passam pela validação e não mudam.

### 8.5 Verificação em duas etapas para exportar

Coluna nova `redes.exigir_2fa_exportar` (bool, padrão `false`, fora do `$fillable`, cast boolean),
com migration reversível no módulo Tenant.

Com a coluna ligada, as quatro rotas de exportação (`contas.exportar`,
`contas.exportacoes.baixar`, `auditoria.exportar`, `auditoria.pdf`) passam por uma barreira nova,
antes do `confirmar.identidade`:

- **Pessoa sem 2FA:** não exporta. Requisição de página vai para uma tela
  (`seguranca.exportacao-exige-2fa`) com o título "Sua rede exige a verificação em duas etapas para
  exportar", o texto "Para baixar o extrato, configure a verificação em duas etapas na sua conta.
  Leva uns 2 minutos: você precisa do celular com um aplicativo autenticador." (o "extrato" vira um
  texto genérico quando a origem não for o extrato) e os botões **Configurar agora**
  (`perfil?aba=seguranca`) e **Voltar** (página anterior). Requisição JSON recebe 403 com a mesma
  mensagem.
- **Pessoa com 2FA:** precisa de uma confirmação de identidade válida **aberta por segundo fator**
  — código do app ou código de recuperação, nunca a senha —, com a janela de 15 min de hoje,
  **mesmo com `CONFIRMACAO_IDENTIDADE_MODO=desligado`** (senão a tela diria "pede o código" e não
  pediria). Para isso a confirmação passa a **guardar na sessão como foi aberta** (código do app,
  código de recuperação ou senha); janela aberta com senha — por exemplo, antes de a pessoa ligar o
  2FA — não vale para exportar com a coluna ligada, e a pessoa é mandada confirmar de novo (a tela
  de confirmação de quem tem 2FA já pede o código). O código de recuperação vale aqui de propósito:
  quem perdeu o celular continua exportando com ele, que também é segundo fator.
- Coluna desligada: tudo como hoje.

Vale para todos os perfis, inclusive Admin.

### 8.6 Listagem de usuários

Sai o card com "Exigir de todos"/"Tornar opcional". Para quem passa em `configurarSeguranca`:

- **Exigência desligada:** alerta âmbar com ícone de escudo — "**Recomendação:** exija a
  verificação em duas etapas de toda a equipe. Hoje cada pessoa decide se usa, e *N* de *M* ainda
  não configuraram." — e o botão **Configurar** (`feather-shield` + "Configurar") para
  `seguranca.configuracoes`. *M* = usuários da rede com `ativo = true` e não
  suspensos (`suspenso_em` nulo); *N* = desses, os sem 2FA ativo.
- **Exigência ligada:** linha verde discreta — "A verificação em duas etapas é **obrigatória** na sua
  rede. Quem ainda não configurou é levado a configurar no próximo acesso." — com o mesmo botão
  **Configurar**.

Quem não é Admin não vê nenhum dos dois.

### 8.7 Menu

No submenu **Segurança**, o item **Configurações** entra **primeiro** (antes de Auditoria e Perfis
de Acesso), visível só para quem passa em `configurarSeguranca`. O submenu continua aparecendo para
quem vê ao menos um dos seus itens e fica aberto, com o item marcado, em `seguranca.configuracoes`.
A tela de bloqueio de exportação não marca o menu: quem a vê pode não ser Admin.

### 8.8 Auditoria e avisos

- Toda mudança vira atividade na trilha da rede, narrada na tela de Auditoria em português ("ligou
  a exigência de verificação em duas etapas para exportar"). O descritor de `Rede` ganha o campo
  `exigir_2fa_exportar` ("a exigência de verificação em duas etapas para exportar").
- Os outros Admins da rede recebem e-mail a cada mudança, como já acontece com a exigência de 2FA.
- Tentativa com código errado não vira atividade nem e-mail; o limite por minuto basta.

## 9. Testes e validação

Pela régua de `.claude/rules/testes-por-feature.md`:

- **Tela:** Admin vê 200 com nota, nível e os três itens; não-Admin (inclusive com `papel.ver`)
  recebe 403 no GET e no PATCH. (Não existe "Admin de outra rede" na URL: a rede sai sempre do
  usuário logado; o isolamento abaixo cobre esse caso.)
- **Isolamento:** o Admin da rede A muda só a rede A; a rede B fica intacta, e a nota de B não
  muda.
- **Recusas (um teste cada):** Admin sem 2FA; código errado; código já usado (mesmo passo);
  código de recuperação; senha no lugar do código; formato inválido; chave desconhecida (404); item
  sempre ativo (422); sexta tentativa no minuto (429).
- **Caminho feliz:** ligar e desligar cada item com código válido; atividade registrada; e-mail
  para os outros Admins e não para quem mudou; mesmo estado não registra.
- **Nota:** cálculo e nível nas quatro combinações; item novo fictício no catálogo mantém a escala
  0–100.
- **Exportar:** com a coluna ligada e pessoa sem 2FA, as **quatro** rotas barram (página e JSON);
  com 2FA, pedem confirmação **mesmo com `CONFIRMACAO_IDENTIDADE_MODO=desligado`**; janela aberta
  com código do app ou de recuperação passa; janela aberta com senha não passa; com a coluna
  desligada, tudo como hoje.
- **Senha:** recusa curta e sem número nas quatro entradas; recusa repetir a atual no Meu Perfil e
  na redefinição; a edição pelo Admin com a senha atual do funcionário **não** mostra a mensagem
  de "igual à atual". Testes antigos que usam senha fraca como senha nova são atualizados.
- **Listagem:** card antigo some; alerta com *N* de *M* corretos; botão "Configurar" leva à tela;
  não-Admin não vê.
- **Migration:** sobe e desce; coluna aceita pelo importador.
- **JS (clique real no navegador):** abrir a janela pela chave; código errado mostra o erro na
  janela e a chave não muda; código válido liga e a nota muda; ⓘ abre e fecha; Admin sem 2FA vê as
  chaves travadas; zero erros de console e de CSP.

## 10. Documentação

- ADR novo (**0030**): configurações de segurança por rede com nota, catálogo de itens e mudança só
  com o código do app (por que não a senha; por que a regra ignora `CONFIRMACAO_IDENTIDADE_MODO`).
- `CLAUDE.md`: 2FA (a exigência mora na tela nova), confirmação de identidade (exceção da rota de
  configurações), senha forte, tabelas/colunas, contagem de testes.
- `.claude/rules/modulos/seguranca.md` (e `usuario.md`, que cita `rede.exigir-2fa`): catálogo, como
  acrescentar um item, a barreira de exportação.

## 11. Deixado para quem implementa

- Nomes de classes, do contrato e do catálogo; onde o catálogo é registrado.
- SweetAlert do tema ou modal Bootstrap (8.3), depois de conferir a versão do bundle.
- Como a barreira de exportação força a confirmação quando o modo global está desligado (middleware
  novo, parâmetro no existente ou outra forma), desde que a seção 8.5 seja cumprida.
- Desenho exato do medidor (SVG inline ou CSS), desde que sem script inline sem `@nonce`.

## 12. Decisões do autor da spec (a conferir pelo dono)

1. **Senha forte = mínimo 10, letras e números.** Sem exigir maiúscula ou símbolo (atrito alto,
   ganho baixo) e sem consulta a senhas vazadas nesta entrega.
2. **Um código por mudança**, sem janela: duas mudanças seguidas esperam o próximo código (até 30 s).
3. **Código de recuperação não serve** para mudar configuração, **mas serve para exportar** com a
   barreira ligada (8.5): mudar a política da rede é mais grave que baixar um arquivo, e quem
   perdeu o celular não pode ficar sem exportar.
4. **A edição de senha pelo Admin não checa "igual à atual"** (evita oráculo de senha).
5. **Pesos 20/50/30 e cortes 40/70/100**; nota normalizada pela soma dos pesos.
6. **Configurações em colunas da tabela `redes`**, uma por item (como `exigir_2fa`), em vez de uma
   tabela genérica de chave/valor.
7. **Configurações** é o primeiro item do submenu Segurança.
8. **Barreira de exportação vale para o Admin também.**
9. **Admin que hoje não tem 2FA perde a capacidade de mudar a exigência** até ativar o próprio 2FA
   (hoje ele confirma com a senha).

## 13. Fora do escopo, mas registrado (próximos itens, um por vez)

Sessão que expira por inatividade · aviso por e-mail escolhido por rede · bloqueio de automação
escolhido por rede · recusa de senha vazada · histórico de senhas · exigir 2FA para ver dados
sensíveis em volume (lista completa de clientes).
