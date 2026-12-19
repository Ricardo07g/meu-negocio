# GuardaBot — Parte 2: sinais do navegador, área logada e resposta em degraus

- **Status:** desenho para revisão (nada implementado)
- **Data:** 2026-12-19
- **Contexto:** `packages/guarda-bot` (pacote `ricardo07g/laravel-guarda-bot`) + módulos do app que expõem
  dados sensíveis. Continua o [ADR-0024](../../ADR/0024-guarda-bot-pacote-anti-bot.md).

---

## 1. Intenção e porquê

A Parte 1 colocou uma barreira na **porta**: todo POST público passa por um score de risco local e pelo
Turnstile. A Parte 2 cuida do que acontece **depois da porta**, dentro da área logada, onde estão os dados
que valem alguma coisa: a carteira de clientes com telefones, o financeiro, as exportações.

Duas ameaças diferentes motivam o trabalho:

1. **Conta tomada.** Alguém com a senha de outra pessoa opera a conta com um robô ou um agente de IA para
   extrair dados ou mexer em dinheiro sem que o dono perceba. Aqui, pedir de novo a prova de que é o dono
   (senha ou 2FA) resolve.
2. **Automação de quem tem acesso legítimo.** Um funcionário que, antes de sair, solta um agente para copiar
   a carteira inteira, ou a própria empresa ligando um script no sistema. Aqui a reautenticação **não**
   resolve, porque a pessoa sabe a senha e tem o 2FA. O que resolve é **perceber** a automação, **notar o
   volume** de acesso a dados e **avisar quem manda na conta** (o Admin da rede).

Há um segundo propósito, tão importante quanto o primeiro: o Meu Negócio é um projeto de **portfólio e de
estudo de segurança**. A Parte 2 precisa ser bem feita, documentada e **ensinável**. Cada defesa vem com o
porquê, com o ataque que ela pega, com o que ela **não** pega e com o teste que prova isso. O material deve
servir para ensinar outras pessoas a proteger os próprios sistemas contra automação.

### O princípio que organiza o desenho: pegar o efeito, não a ferramenta

Os testes adversariais da Parte 1 confirmaram o limite registrado no ADR-0024: um navegador real dirigido
por automação (e, por extensão, um agente de IA no Chrome do usuário) é praticamente indistinguível de uma
pessoa pelos sinais que o servidor enxerga. O que ele **faz**, porém, é visível: uma pessoa não abre
centenas de fichas de cliente em poucos minutos nem exporta tudo várias vezes numa tarde.

Por isso o **limite por volume** de acesso a dados sensíveis é a espinha dorsal da Parte 2 (é a defesa
recomendada pela OWASP contra extração de dados, *OAT-011 Scraping*). Os **sinais do navegador** entram
como reforço de confiança, não como base. E a resposta é sempre **proporcional à certeza**.

---

## 2. O que já existe

- **Parte 1 (em produção):** `AvaliadorDeRisco` com detectores locais (`AgenteDeUsuario`,
  `CabecalhosDeNavegador`, `Armadilha`), middlewares `guarda-bot` e `guarda-bot.turnstile`, componentes
  `<x-guarda-bot::protecao />`, modos `desligado|observar|ativo`, log dos vereditos.
- **Autenticação:** 2FA TOTP opcional por usuário e exigível pela rede (ADR-0022); ações do 2FA conferem a
  senha cada uma por conta própria; `auth.session` derruba sessões quando o hash da senha muda.
- **Usuário:** `usuarios.ativo` já impede o login de conta desativada.
- **Auditoria (PR #43, depende do #42 — ainda não está na `main`):** trilha `activity_log` por rede,
  somente de acréscimo, com IP e navegador; registros `alteracoes`, `acessos` e `exportacoes`; relatório
  diário só para o Admin, com pontos de atenção; canal de log `seguranca`; logs em JSON com id de
  requisição; limite de exportações por usuário. Decisões no ADR-0026 (no PR).
- **Infra de produção:** serviço único no Railway com App Sleeping e banco SQLite num volume (ADR-0016);
  o cache usa o driver `database`, no mesmo arquivo. Não há processo de fila contínuo; o agendador roda
  por HTTP, disparado por um Cron Trigger do Cloudflare duas vezes por dia. O e-mail sai pela API do
  Resend, cujo plano gratuito limita o envio a 100 e-mails por dia e 3.000 por mês, divididos com o link
  de redefinição de senha e o de confirmação de e-mail (ADR-0020).
- **CSP com nonce** (ADR-0023): nenhum `<script>` inline sem nonce, nenhum atributo `on*=`; origem externa
  nova precisa entrar em `config/seguranca.php`.

---

## 3. Objetivos

1. **Sinais do navegador (pacote).** Um script do próprio pacote coleta, no navegador, evidências de que o
   JavaScript rodou e de automação, e o servidor as pontua com um detector novo.
2. **Limite por volume (pacote + app).** Contar o acesso a dados sensíveis por usuário e reagir quando o
   ritmo deixa de ser humano (OWASP OAT-011).
3. **Confirmação de identidade (app).** Um mecanismo único de "confirme que é você", com janela de
   validade, nos pontos críticos e quando o risco da sessão sobe (OWASP ASVS, reautenticação para operação
   sensível; NIST SP 800-63B).
4. **Resposta em degraus.** Força proporcional à certeza, atingindo primeiro a ação, depois a sessão, e só
   então a conta.
5. **Política por papel**, decidida pelo dono do projeto (seção 7): usuário comum suspenso no degrau forte,
   com aviso ao Admin; Admin permitido, registrado, avisado e reautenticado nos pontos críticos.
6. **Avisos de segurança por e-mail** ao Admin da rede (e ao próprio usuário, quando a mudança é na conta
   dele).
7. **Tudo registrado na trilha de auditoria** do #43, com os eventos de automação aparecendo como pontos de
   atenção.
8. **Armadilha mais rígida:** o carimbo de tempo tem validade e é vinculado à sessão.
9. **Material didático:** ADR, README do pacote e testes adversariais reproduzíveis que ensinam como pensar
   a defesa.

---

## 4. Não objetivos (ficam para depois)

- **Menu de segurança centralizado.** É um projeto futuro do dono. A Parte 2 só deixa os dados prontos para
  ele (eventos com nível, motivos e decisões pendentes na trilha).
- **Borda Cloudflare (Parte 4).** Domínio próprio com proxy, Bot Fight Mode, faixas de IP da Cloudflare.
- **Web Bot Auth (Parte 3), driver pago (Parte 5), publicação no Packagist (Parte 6).**
- **API oficial com tokens** para automação sancionada. É o caminho recomendado para quem quer automatizar
  legitimamente, mas é outro projeto.
- **Detectar com certeza um agente de IA no Chrome real do usuário.** Continua fora de alcance; a Parte 2
  limita o que ele consegue **fazer**, não tenta reconhecê-lo.
- **Reconhecimento de dispositivo** ("novo aparelho") por impressão digital do navegador.

## 5. Anti-objetivos (seria fracasso mesmo funcionando)

- **Bloquear ou suspender uma pessoa só por sinal de comportamento** (ADR-0024). Sinal de interação nunca
  passa do degrau médio.
- **Piorar a vida de quem usa leitor de tela, só o teclado, controle por voz ou gerenciador de senha.**
- **Segurança de fachada:** defesa sem teste que prove o que ela pega e o que não pega.
- **Coleta invasiva:** guardar trajetória de mouse, conteúdo acessado ou uma impressão digital persistente
  que identifique a pessoa fora do sistema.
- **Ensinar a contornar.** O repositório é público: a documentação descreve defesas e limites conhecidos,
  nunca a receita para passar por uma defesa que ainda não foi corrigida (regra 10 do `CLAUDE.md`).
- **Deixar o pacote enxergar o app** (`App\...`), o que mataria a publicação e o reaproveitamento.
- **Tornar o request pesado:** nada de chamada de rede nova dentro da requisição.

---

## 6. Restrições

- **Fronteira do pacote** (ADR-0024, `.claude/rules/modulos/guarda-bot.md`): o pacote nunca importa
  `App\...`; o que precisa do hospedeiro entra por config, contratos ou eventos. Ele pode usar o que é do
  Laravel (`Auth::id()`, cache, sessão, eventos).
- **CSP estrita:** o script do pacote é arquivo estático servido pela própria origem (`'self'`), carregado
  com `defer`; nada de inline sem nonce, nada de `on*=`, nada de origem externa nova. As chamadas do script
  só vão para `'self'` (`connect-src`).
- **Custo no caminho da requisição:** só leitura de sessão, leitura e incremento de contadores em cache e
  cálculo local. Nenhuma chamada de rede nova.
- **SQLite aceita um escritor por vez:** toda escrita nova no caminho da requisição disputa o mesmo
  arquivo com o resto do sistema. Os contadores precisam ser poucos, atômicos e medidos; um store em
  memória do processo é uma alternativa aceitável para eles, porque perdê-los num reinício não é grave.
- **Cota de e-mail:** hoje não é restrição de desenho. O projeto é de portfólio, com uso baixo. Fica
  registrada como risco conhecido (seção 15), com o teto por rede contra enxurrada da seção 8.9.
- **Sem fila contínua em produção:** nada pode depender de um worker rodando o tempo todo. O cron roda duas
  vezes por dia, então "enfileirar" equivale a atrasar horas.
- **Multi-tenant:** todo aviso, todo registro e toda decisão ficam dentro da rede. O Admin da rede A nunca
  vê, recebe ou decide nada da rede B (`.claude/rules/multi-tenant-seguranca.md`).
- **Modos:** toda capacidade nova respeita `desligado|observar|ativo` e cai em `observar` com valor
  desconhecido.
- **Idioma e padrões:** português em nomes, config, eventos e textos; padrões do projeto (Service/Action,
  Request e DTO unificados, Policy, testes por feature).
- **Regra 10:** commits, PR, ADR e README sem segredo, IP, e-mail de usuário, URL de infraestrutura ou
  descrição de fraqueza ainda não corrigida.

---

## 7. Decisões já tomadas pelo dono do projeto

1. **Resposta em degraus**, com a suspensão da conta reservada ao degrau de evidência forte.
2. **Usuário comum (não Admin) com evidência forte:** a conta é suspensa e as sessões são encerradas até o
   Admin decidir; o Admin é avisado.
3. **Admin automatizando:** é permitido, mas fica tudo registrado, ele é avisado por e-mail (o canal
   disponível hoje) e precisa confirmar a identidade com 2FA nos pontos críticos, como a exportação.
4. **Os três complementos da OWASP entram:** limite por volume; reautenticação também em gestão de
   usuários e permissões, configurações de segurança e troca de e-mail e senha; e avisos ao Admin sobre
   mudanças de segurança.
5. **Arquitetura orientada a eventos:** o pacote detecta e emite; o app decide a política. O que é barato
   roda na requisição; o que fala com o mundo sai dela.
6. **Ordem:** a spec agora; a implementação do pacote primeiro; a integração com o app depois do merge do
   #42 e do #43, em cima da trilha de auditoria.
7. **Notificação por e-mail** por enquanto; outros canais ficam para o menu de segurança.
8. **A cota do provedor de e-mail não é preocupação agora** (projeto de portfólio, uso baixo). Os avisos
   da seção 8.9 saem por e-mail como combinado, inclusive os de rotina.
9. **A política de privacidade fica para a próxima etapa.** Na Parte 2, o monitoramento de automação é
   documentado no README do pacote e no ADR.

---

## 8. Desenho

### 8.1 Visão geral e fronteira

```
Navegador                       Pacote (GuardaBot)                         App (Meu Negócio)
---------                       ------------------                         -----------------
script do pacote  --campo/      detector SinaisDoNavegador  -+
 (prova de JS,     cabeçalho->  limite por volume            +-> risco da sessão -> evento ---> ouvintes:
  sinais)                       armadilha (carimbo rígido)  -+   (baixo/médio/alto)              - trilha (#43)
                                                                  |                               - política por papel
                                                                  +-> decisão imediata            - e-mail ao Admin
                                                                      (permitir / exigir           - suspensão
                                                                       verificação / recusar)      - confirmação de identidade
```

- **Pacote:** coleta, pontua, mantém o risco da sessão, aplica a decisão imediata conforme o modo e
  **emite eventos**. Não sabe quem é Admin, não manda e-mail, não suspende ninguém.
- **App:** escuta os eventos e aplica a política (seções 8.7 a 8.10). Oferece a tela de confirmação de
  identidade.

### 8.2 Sinais do navegador (pacote)

Um script do pacote, incluído por componente Blade nas páginas que importam (formulários públicos e telas
da área logada que expõem dados sensíveis).

**O que ele coleta:**

- **Prova de que o JavaScript rodou.** O servidor emite um desafio por renderização, vinculado à sessão; o
  script devolve uma resposta que só um motor de JavaScript produz (por exemplo, um hash com a Web Crypto).
  A falta da resposta é o sinal mais forte contra clientes HTTP que imitam um navegador. Ela não prova que
  há um humano: um navegador automatizado também a produz.
- **Sinais de automação do ambiente:** `navigator.webdriver`, artefatos conhecidos de ferramentas de
  automação, incoerências típicas de navegador sem interface e incoerência entre o User-Agent declarado e
  o que o navegador informa sobre si (`userAgentData`, plataforma). A lista é extensível e mora no pacote;
  a documentação descreve as categorias, não uma receita de evasão.
- **Resumo da interação (agregado):** quantos eventos confiáveis (`isTrusted`) de teclado e ponteiro
  houve antes do envio, tempo até a primeira interação, uso de colar e mudanças de foco. **Nunca** a
  trajetória do mouse nem o texto digitado.

**Como chega ao servidor:**

- Em formulários: um campo oculto preenchido no envio.
- Em chamadas AJAX sensíveis (como a busca de clientes): um cabeçalho.
- Carga pequena (ordem de centenas de bytes), sem dado pessoal.

**Como o servidor lê:** um detector novo (`SinaisDoNavegador`) implementa o contrato `Detector` e devolve
sinais por motivo, com pesos em `config/guarda-bot.php`. Regra de desenho herdada da Parte 1: sinal que um
humano produz sem querer fica abaixo do limiar. Sinais de interação **nunca** levam sozinhos ao degrau
alto. O peso padrão da falta de prova de JS fica abaixo do limiar no pacote (que é genérico); o app pode
elevá-lo onde o JavaScript já é obrigatório (o Turnstile e a interface logada já exigem JS).

**Honestidade:** o navegador é território do cliente. Todo sinal pode ser forjado por quem sabe o que está
fazendo. Os sinais encarecem o ataque barato e alimentam a confiança; não são prova. Isso vai escrito no
README.

### 8.3 Armadilha com carimbo rígido (pacote)

Requisito: o carimbo de tempo da armadilha (campo `guarda_bot_t`) tem **validade** e é **vinculado à
sessão** que renderizou o formulário. Carimbo vencido ou de outra sessão vira sinal de peso abaixo do
limiar (uma aba deixada aberta por muito tempo não pode trancar ninguém). A validade fica em config.

**Armadilha na área logada (opcional, a critério de quem implementa):** um controle invisível que só um
robô aciona é evidência forte. Cuidado obrigatório: precisa ser acionado por **POST** com CSRF, nunca por
link, porque extensões e pré-carregamento de navegador seguem links sozinhos e gerariam suspensão por
engano. Fora da ordem de tab e escondido de leitor de tela, como o honeypot da Parte 1.

### 8.4 Limite por volume (pacote fornece, app aplica)

**Pacote:** um middleware parametrizável por rota, algo como
`guarda-bot.volume:{balde},{limite_suave},{limite_duro},{janela}`, que conta por usuário autenticado (e por
sessão, para quem não está logado) usando o cache do Laravel com incremento atômico.

- Passou do **limite suave**: sinal de nível médio (evento + decisão "exigir verificação").
- Passou do **limite duro**: evidência forte (evento de nível alto).
- No modo `observar`, só conta e registra.

**App: onde aplicar (superfície atual):**

| Recurso | Rotas |
|---|---|
| Carteira de clientes | listagem, ficha, busca AJAX (`clientes.*`, `clientes.buscar`) |
| Análise da carteira | `clientes.carteira`, `clientes.carteira.analisar` |
| Exportação de extrato | `contas.exportar`, `contas.exportacoes.baixar` |
| Exportações da auditoria | as rotas de planilha e PDF do #43 (além do limite que o #43 já tem) |
| Gestão de usuários | listagem e ficha |

Os números dos limites saem de uso real: começar em `observar`, olhar a trilha e os logs, e só então
fixar. A unidade de contagem (requisições ou registros devolvidos) fica com quem implementa; uma página de
listagem paginada deve pesar mais que uma ficha.

### 8.5 Risco da sessão e níveis (pacote)

O pacote acumula, por sessão, os sinais e eventos de volume numa janela deslizante (com decaimento), em
cache. O resultado é um nível:

| Nível | O que leva a ele |
|---|---|
| **baixo** | nenhum sinal, ou sinais fracos isolados |
| **médio** | soma de sinais acima do limiar de atenção; limite suave de volume; falta de prova de JS onde ela é exigida |
| **alto** | evidência forte: automação declarada, armadilha acionada, limite duro de volume, combinação de sinais de automação do ambiente com volume |

Sinais de interação contam para o médio, nunca para o alto.

### 8.6 Eventos: o contrato entre pacote e app

O pacote emite eventos do Laravel, de forma síncrona e barata, carregando só ids e motivos:

| Evento (nome provisório) | Quando | Dados |
|---|---|---|
| `AutomacaoSuspeita` | o nível da sessão sobe | nível, motivos, `usuario_id` ou nulo, hash da sessão, rota, modo |
| `VolumeExcedido` | limite suave ou duro de um balde | balde, contagem, janela, limite atingido, `usuario_id` |
| `VerificacaoExigida` | a decisão imediata pede confirmação | motivo, rota pretendida |
| `RequisicaoRecusada` | o modo `ativo` recusou a requisição | motivos, rota |

Sem dado pessoal no evento: o app busca o que precisar pelo id. No modo `observar`, os eventos saem
marcados como observação, para o app registrar sem agir.

### 8.7 Resposta em degraus (política do app)

| Nível | Usuário comum | Admin |
|---|---|---|
| **baixo** | registra | registra |
| **médio** | segura a ação sensível e pede a confirmação de identidade; ponto de atenção no relatório diário | pede a confirmação de identidade; ponto de atenção no relatório diário |
| **alto** | encerra as sessões, **suspende a conta** e manda e-mail imediato aos Admins da rede | exige a confirmação de identidade para continuar e manda e-mail imediato ao próprio Admin (e aos demais Admins da rede, se houver); **não suspende** |

**Suspensão:**
- Distinta da desativação manual: guarda quando e por quê (motivos genéricos), para a tela e a trilha
  mostrarem "suspenso por segurança".
- Quem está suspenso cai na próxima requisição: uma checagem barata a cada requisição encerra a sessão
  de quem está suspenso. A suspensão também troca o `remember_token`, invalidando o "manter conectado"
  (mesmo padrão da redefinição de senha). Não depende do driver de sessão.
- No login, a pessoa suspensa vê uma mensagem genérica orientando a falar com o administrador, sem
  revelar o sinal.
- O Admin decide pela gestão de usuários: reativa ou mantém. A decisão vai para a trilha.
- Nunca cruza rede: só os Admins da rede do usuário são avisados e podem decidir.

### 8.8 Confirmação de identidade (app)

Um mecanismo único de "confirme que é você":

- **Gatilhos:** estáticos (rotas críticas, abaixo) e dinâmicos (decisão "exigir verificação" vinda do
  pacote).
- **Método:** código do 2FA quando o usuário tem o 2FA ligado; senha quando não tem. Para o Admin sem 2FA,
  a tela também convida a ligar o 2FA. A exigência de 2FA da rede (`redes.exigir_2fa`) continua valendo.
- **Janela:** depois de confirmar, vale por alguns minutos naquela sessão (valor em config).
- **Proteção:** limite de tentativas com balde próprio; erros vão para o registro `acessos`; estourar o
  limite encerra a sessão e conta como evidência forte.
- **Experiência:** tela no padrão Duralux, acessível pelo teclado, que devolve a pessoa para onde ia. Em
  ação por POST (como exportar), a confirmação acontece antes e a pessoa reenvia.

**Rotas críticas iniciais:**
- exportações (extrato e auditoria);
- gestão de usuários (criar, editar, excluir, ativar/reativar);
- perfis de acesso (permissões);
- troca de e-mail e de senha no Meu Perfil;
- desligar o 2FA e regenerar códigos de recuperação (unificar com a conferência de senha que já existe);
- exigência de 2FA da rede.

### 8.9 Avisos de segurança por e-mail (app)

**Quando avisar os Admins da rede:**
- usuário criado, suspenso ou reativado;
- perfil ou permissão alterados;
- exigência de 2FA da rede alterada;
- automação de nível alto.

**Quando avisar o próprio usuário:** e-mail ou senha trocados (o aviso de troca de e-mail vai também para o
endereço antigo) e 2FA desligado.

**Conteúdo:** genérico, sem dado sensível, com o que aconteceu, quando e um link para o sistema. Sem rastreio.

**Entrega:** não há fila contínua em produção, então o envio acontece **depois da resposta** (callback ao fim
da requisição), se o runtime de produção (FrankenPHP) liberar a resposta antes; senão, síncrono com timeout
curto. Esses eventos são raros. Falha no envio é registrada e nunca derruba a ação (no molde do envio da
verificação de e-mail).

**Contra enxurrada:** um teto de avisos por rede numa janela, agregando o excedente num único e-mail, para
um ataque não virar spam na caixa do Admin.

### 8.10 Registro na trilha de auditoria (app, depende do #43)

- Os eventos do pacote viram linhas no `activity_log` por meio do model `Atividade` do #43, num registro
  novo (`automacao`), com nível e motivos.
- Nível médio e alto aparecem como **pontos de atenção** no relatório diário; o narrador ganha frases para
  esses tipos.
- Suspensão, reativação, confirmação de identidade (sucesso e falha) e avisos enviados também entram na
  trilha.
- O log de vereditos do pacote vai para o canal `seguranca` do #43 (`GUARDA_BOT_LOG_CANAL`).
- Retenção: a mesma da auditoria (`AUDITORIA_RETENCAO_DIAS`).

### 8.11 Infraestrutura

- **Dentro da requisição:** ler a sessão, ler e incrementar poucos contadores, calcular o nível, decidir.
- **Depois da resposta:** e-mail. A linha na trilha é uma escrita barata e pode ser síncrona.
- **Sessões:** a Parte 2 não muda o driver de sessão. Encerrar a sessão de quem é suspenso é feito pela
  checagem por requisição e pela troca do `remember_token` (seção 8.7).
- **Cache e contadores:** ver a restrição do SQLite na seção 6. Medir as escritas antes de ligar o
  limite por volume no modo `ativo`.

### 8.12 Modos e implantação

- Cada capacidade nova tem a própria chave de modo, com `observar` como padrão:
  - sinais do navegador;
  - volume;
  - resposta na área logada, inclusive a suspensão.

  A chave da Parte 1 continua governando os POSTs públicos.
- **Em `observar`:** calcula, registra e emite eventos marcados como observação. Não pede confirmação, não
  suspende e não manda e-mail de automação.
- **Rollout sugerido:** subir em `observar`, ler a trilha por alguns dias, fixar os limites e só então
  ligar o `ativo`. O dono pode escolher ligar direto, como fez na Parte 1; com suspensão de conta em jogo,
  a recomendação é observar primeiro.

---

## 9. Privacidade (LGPD) e acessibilidade

**Privacidade (LGPD):**
- **Base:** segurança do sistema e prevenção a fraude.
- **Princípio da necessidade (art. 6º):** guardar o sinal derivado (o nome do motivo), nunca o dado
  bruto.
- **Segurança e incidente (arts. 46 e 48):** a trilha e os avisos sustentam a resposta a incidentes.
- **Transparência:** o README e o ADR documentam o monitoramento de automação. A política de privacidade
  do sistema, que hoje não existe, é item da próxima etapa (seção 15) e deve mencionar esse
  monitoramento.

**Acessibilidade:** a validação inclui navegação só por teclado, leitor de tela (VoiceOver), controle por
voz e preenchimento automático de gerenciador de senha. Nenhum desses caminhos pode passar do degrau médio
por si só. A tela de confirmação de identidade precisa ser acessível.

---

## 10. Testes e validação

**Pacote (testbench):**
- cada sinal do detector;
- prova de JS: válida, ausente, reaproveitada e de outra sessão;
- carimbo: vencido e de outra sessão;
- volume: limites suave e duro, janela, modos;
- nível da sessão e decaimento;
- eventos emitidos com os dados certos;
- componente Blade sem inline e sem `on*=`.

**App** (régua de `.claude/rules/testes-por-feature.md`):
- **Isolamento:** o aviso e a decisão ficam na rede; o Admin da rede A não recebe nem decide nada da rede
  B.
- **403:** reativar usuário e decidir suspensão sem permissão.
- **Recusas:** cada recusa da confirmação de identidade (código errado, senha errada, teto estourado,
  janela vencida).
- **Política por papel:** usuário comum suspenso no alto; Admin não suspenso, mas reautenticado e avisado.
- **Suspensão:** sessões encerradas e queda na requisição seguinte.
- **E-mails:** quem recebe cada aviso; o teto contra enxurrada; falha de envio que não derruba a ação.
- **Trilha:** linhas gravadas e pontos de atenção no relatório.
- **JS de tela com clique real:** o script do pacote preenche o campo, e a confirmação de identidade
  funciona e devolve a pessoa para onde ia.

**Validação no navegador real, logado:** os fluxos humanos (inclusive só por teclado e com preenchimento
automático) sem falso positivo, e o console sem erro de CSP.

**Suíte adversarial reproduzível:** a matriz por sinal (como a da Parte 1) e o protocolo do "robô cego"
(subagente sem acesso ao código).
- **O que vai para o repositório:** os testes de defesas que funcionam e o registro dos limites
  conhecidos.
- **O que não vai:** scripts que contornam uma defesa ainda não corrigida (regra 10).

---

## 11. Documentação e material didático

- **ADR novo** para a Parte 2, com o próximo número livre depois dos ADRs do #42 e do #43 (hoje,
  provavelmente o 0027): degraus, política por papel, eventos como contrato, entrega de e-mail sem fila,
  suspensão sem depender do driver de sessão.
- **README do pacote:**
  - sinais do navegador, volume, níveis e eventos (como ouvir);
  - modos;
  - tabela "o que pega / o que não pega" atualizada;
  - uma seção didática sobre como pensar a defesa contra automação: camadas, efeito em vez de ferramenta,
    resposta em degraus, limites honestos.
- **Atualizações:** `.claude/rules/modulos/guarda-bot.md`, `.claude/rules/modulos/auth.md` e `CLAUDE.md`.

---

## 12. Fases e dependências

| Fase | Conteúdo | Depende de | Entrega |
|---|---|---|---|
| **A — pacote** | 8.2, 8.3, 8.4 (middleware), 8.5, 8.6, modos, testes do pacote, README | nada | PR próprio |
| **B — app** | 8.4 (onde aplicar), 8.7 a 8.11, rotas críticas, textos, ADR, validação no navegador | merge do #42 e do #43 | PR próprio |


---

## 13. Deixado para quem implementa

- Pesos, limiares, limites de volume, janelas, validade do carimbo e da confirmação (todos em config,
  começando em `observar`).
- A lista exata de sinais de automação do ambiente e o formato da carga.
- A forma de servir o script do pacote (arquivo publicado ou rota do pacote), respeitando a seção 6.
- Os nomes finais de eventos, chaves de config e middlewares (em português).
- Os textos das telas e dos e-mails.
- O teto contra enxurrada de avisos.
- Se a armadilha da área logada entra (seção 8.3) e onde.

## 14. Decisões do autor da spec (a conferir pelo dono)

- **E-mail sem fila,** enviado depois da resposta ou de forma síncrona com timeout curto. A recomendação
  anterior (processar a fila pelo cron) foi descartada porque o cron de produção roda duas vezes por dia.
- **Sem sessões no banco.** A suspensão derruba a pessoa por uma checagem a cada requisição e pela troca
  do `remember_token`. Mudar o driver de sessão em produção (SQLite) traria risco de travamento e de
  deixar todo mundo sem entrar, por um ganho que a Parte 2 não precisa.
- **Modos próprios para as capacidades novas,** com `observar` como padrão.
- **Médio vai para o relatório diário; alto gera e-mail imediato,** para não transformar o Admin em
  destinatário de spam.
- **Admin no nível alto** precisa confirmar a identidade para continuar, sem suspensão.
- **Admin sem 2FA** confirma com a senha e recebe o convite para ligar o 2FA.
- **Duas fases, dois PRs** (pacote, depois app).
- **Armadilha da área logada,** se existir, só por POST.

## 15. Fora do escopo, mas registrado

- **Política de privacidade (próxima etapa).** O sistema ainda não tem página nem aviso de privacidade.
  Quando tiver, ela deve mencionar o monitoramento de automação para segurança.
- **Cota de e-mail (risco conhecido).** O plano gratuito do provedor limita o envio por dia e por mês, e
  a cota é dividida com os e-mails de acesso. Quando houver uso real, os avisos precisam de um teto
  global abaixo da cota, com os e-mails de acesso sempre na frente, e os avisos de rotina podem migrar
  para o relatório diário.
- A tabela de variáveis de produção do `README.md` afirma que `SESSION_DRIVER=database` não funciona por
  falta da migration de `sessions`, mas a tabela é criada na migration de usuários desde o primeiro
  commit. O motivo real da falha não está registrado; vale investigar e corrigir o README à parte.
