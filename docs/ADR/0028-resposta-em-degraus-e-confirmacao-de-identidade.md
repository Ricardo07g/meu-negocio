# ADR-0028 — Resposta em degraus e confirmação de identidade

## Status

Aceito — dezembro/2026. Fecha a Parte 2 do ADR-0024 (o app passa a agir sobre o que o pacote
detecta). Usa a trilha por rede do ADR-0026 e o 2FA do ADR-0022.

## Contexto

A Parte 1 do GuardaBot (ADR-0024) barra bot nos POSTs públicos; a fase A da Parte 2 entregou o
pacote capaz de **detectar** comportamento suspeito na área logada (score da sessão, volume de acesso
a dado sensível) e de **emitir eventos** (`AutomacaoSuspeita`, `VolumeExcedido`, `VerificacaoExigida`,
`RequisicaoRecusada`). Até aqui o app só detectava: nenhum evento tinha ouvinte, nenhuma rota
aplicava volume ou sessão, e ninguém era avisado.

Limite honesto que molda o desenho: um agente de IA dirigindo o Chrome real da pessoa não é
detectável com confiabilidade. A defesa mira o **efeito** (volume de leitura e exportação de dados
sensíveis) e a **ação crítica** (gestão de quem entra e com que permissão), não a ferramenta; sinal de
comportamento nunca bloqueia sozinho.

## Decisão

### Resposta em degraus, por nível e por papel

O pacote detecta e emite; o **app decide**. O ouvinte `ResponderAAutomacao` aplica:

| Situação | Resposta |
|---|---|
| Risco baixo, evento de observação, evento sem usuário | só o log `seguranca` |
| Risco médio ou alto (evento que não é de observação, com usuário) | linha "automação detectada" na trilha + log — no alto, somada à resposta abaixo |
| Risco alto, usuário comum | **suspende a conta**, avisa os Admins da rede |
| Risco alto, `Admin` | **nunca suspende**: exige a confirmação de identidade naquela sessão e avisa os Admins (no máximo um aviso por hora) |
| Estourar a confirmação de identidade | evidência forte: mesma regra (comum é suspenso; Admin só avisa) |

O **ouvinte** só age (suspende, marca a confirmação exigida, avisa) quando o evento não é de
observação **e** a capacidade `area_logada` está em `ativo`; fora disso, só registra. A resposta à
**própria requisição** segue o modo de cada capacidade: `guarda-bot.sessao` só pede a confirmação com
`area_logada` em `ativo`, e `guarda-bot.volume` em `ativo` — mesmo com `area_logada` em `observar` —
já pede a confirmação acima do limite suave e recusa acima do duro. "Admin" é o Admin de sistema; um
perfil de rede com o mesmo nome não escapa da suspensão. Uma falha de infraestrutura na resposta
(banco, cache, e-mail) é reportada e nunca derruba a requisição de quem navegava. A proteção vem
**antes** da trilha: a linha de auditoria é escrita depois e uma falha dela não desfaz a suspensão.

### Suspensão é diferente de desativação

`usuarios` ganha `suspenso_em` e `motivo_suspensao`. A suspensão é uma marca de segurança reversível
só por um Admin da mesma rede (nunca a própria conta), e não mexe em `ativo`. O efeito é imediato: a
própria requisição que suspendeu já encerra a sessão (em risco alto a resposta do app consulta o banco,
porque o usuário daquela requisição ainda está carregado como ativo — vale até dentro da janela de
confirmação); o middleware `verificar.conta` derruba o usuário suspenso **a cada requisição** (logout +
mensagem genérica, sem revelar o sinal), com qualquer driver de sessão; e o `remember_token` é
rotacionado (cookie "lembrar-me" deixa de valer). As sessões **não** são apagadas do banco: a
requisição seguinte chegaria sem sessão e a pessoa cairia no login sem a mensagem. Suspender e
reativar são **atômicos** (um `UPDATE` condicional decide quem chegou primeiro), então dois eventos
simultâneos não avisam duas vezes nem duplicam a trilha. A reativação pela gestão de usuários exige a
confirmação de identidade e fica na trilha com o autor.

### Confirmação de identidade ("confirme que é você")

Rotas críticas passam por `confirmar.identidade`: a pessoa digita o código do 2FA (ou o de
recuperação) ou, sem 2FA, a senha. A senha vale como foi digitada (espaço nas pontas conta, como no
cadastro e no login); no 2FA, seis dígitos são o código do app e o resto é tratado como código de
recuperação (com ou sem hífen). Vale por uma janela configurável (padrão 15 min) na sessão. Há
limite de tentativas; a tentativa que o esgota emite um evento e conta como evidência forte, e depois
disso a tela só diz para **aguardar** alguns minutos (sem logout, sem novo evento). O middleware aceita
dois parâmetros: `:email` (só exige quando o e-mail enviado difere do atual — o perfil mistura nome e
e-mail, e só a troca de e-mail é crítica) e `:voltar` (rotas de download: depois de confirmar, a
pessoa volta à página de onde clicou, com o aviso "repita a ação"). A tela e a rota de confirmação
ficam fora do próprio middleware (sem laço), e `exigir.2fa` libera `identidade.*` para quem ainda
precisa ligar o 2FA.

O GuardaBot também pode pedir a confirmação (decisão `ExigirVerificacao`): a resposta do app
(`RespostaDoApp`) a transforma nessa mesma tela quando há usuário logado.

### Rotas cobertas

- **Confirmação de identidade:** troca de e-mail e de senha no Meu Perfil; exigência de 2FA da rede;
  redefinição de 2FA e reativação de conta; criar, editar e excluir usuários e perfis de acesso;
  exportações e downloads (extrato e auditoria).
- **`guarda-bot.sessao`** nos dados sensíveis (clientes, exportações) e **`guarda-bot.volume`** por
  balde — clientes, exportações e usuários — com limite suave (pede confirmação) e duro (recusa), em
  `config/seguranca.php`.
- **Telas públicas** (login, registro, recuperação, 2FA) seguem com o middleware `guarda-bot` da
  Parte 1.

### Avisos por e-mail

Saem **depois da resposta** (`defer()`), nunca dentro da requisição: usuário criado, suspenso ou
reativado, permissão alterada, exigência de 2FA alterada, automação em nível alto, e-mail, senha e 2FA
do próprio usuário. Há um **teto por rede e por usuário** (10 por hora): passado o teto sai um único
resumo e o resto é retido. Só Admins de sistema ativos e não suspensos recebem os avisos da rede. Os
textos nunca nomeiam o sinal de automação. O nome do usuário entra escapado também no Markdown
(`Markdown::withSecuredEncoding`, em todo e-mail do sistema): link, imagem ou título digitados no
nome chegam como texto.

### Registro: trilha, ponto de atenção e log

- **Trilha** (log `acessos`): conta suspensa e reativada, tentativa de entrada em conta suspensa,
  identidade confirmada ou recusada, automação detectada (nível e só os **nomes** dos motivos). A
  suspensão e a automação são do sistema (sem autor).
- **Ponto de atenção** novo no relatório do dia (`TipoPontoDeAtencao::Automacao`): é o "relatório do
  dia" — não há e-mail diário.
- **Canal `seguranca`**: recebe todos os eventos, inclusive os vereditos do pacote (por padrão
  `guarda-bot.log_canal` aponta para ele, sem variável nova). **Evento marcado como observação vai só
  para o log**, nunca para a trilha — senão o Admin veria pontos de atenção de falso positivo enquanto
  o sistema só observa.

### Modos e kill switch

Cada capacidade tem modo próprio (`GUARDA_BOT_SINAIS_MODO`, `_VOLUME_MODO`, `_AREA_LOGADA_MODO`;
padrão `observar`). `CONFIRMACAO_IDENTIDADE_MODO=desligado` desliga **só** a confirmação das rotas
críticas (`confirmar.identidade`); qualquer outro valor vale como `ativo`. A confirmação pedida por
risco da sessão sai com `GUARDA_BOT_AREA_LOGADA_MODO`, e a resposta ao volume (confirmação no suave,
recusa no duro) com `GUARDA_BOT_VOLUME_MODO`: para soltar quem ficou preso por um falso positivo,
essas voltam para `observar`. A suíte roda tudo `desligado` (`phpunit.xml`) e cada teste liga o que
precisa.

## Alternativas consideradas

- **Apagar as sessões do suspenso no banco.** Com o driver `database`, a requisição seguinte chegaria
  sem sessão e a pessoa cairia no login sem explicação. O `verificar.conta` já encerra a sessão a cada
  requisição, com qualquer driver e com a mensagem; o `remember_token` girado derruba o "lembrar-me".
- **Fila para os e-mails.** Em produção a fila é `sync` (ADR-0016): não tira o envio da requisição.
  `defer()` roda após a resposta, inclusive no FrankenPHP, sem infraestrutura nova.
- **Suspender o Admin.** Trancaria a rede inteira para fora (o Admin é quem reativa) e transformaria
  um falso positivo em indisponibilidade. O Admin é reautenticado e avisado.
- **Gravar na trilha os eventos de observação.** Geraria pontos de atenção para falsos positivos
  enquanto o sistema só observa; a calibragem usa o log.

## Consequências

- **Rollout:** primeiro deploy em `observar` (padrão): só log. Os números reais do log calibram os
  limites antes de passar `GUARDA_BOT_AREA_LOGADA_MODO` para `ativo`.
- **Limites conhecidos:** um agente de IA no Chrome real da pessoa não é detectável com
  confiabilidade; a defesa pega o efeito (volume), não a ferramenta.
- **Front-end:** as chamadas AJAX tratam o 423 (vão para a tela de confirmação) e o 401 (recarregam a
  página; a sessão já acabou e o servidor manda para o login). Nesse caminho a mensagem de suspensão
  não aparece no login: a pessoa a vê ao tentar entrar de novo.
- **Formulário aberto quando a janela vence:** o que foi digitado num POST se perde — a pessoa
  confirma a identidade, volta à página e repete. Aceito: guardar o corpo de um POST crítico na
  sessão para reenviar depois seria mais superfície do que o atrito justifica.
- **Limites de volume são palpites:** os padrões de `config/seguranca.php` precisam de calibragem com
  uso real. Os limites são lidos ao registrar as rotas: com `route:cache`, mudar a variável pede
  cache novo. Valor malformado na variável cai no padrão, com aviso no canal `seguranca`.
- **Atrito aceito:** quem exporta ou gere usuários confirma a identidade uma vez por janela; quem
  troca a senha sem 2FA digita a senha duas vezes; quem erra a confirmação cinco vezes tem a sessão
  encerrada e, com `area_logada` em `ativo`, é suspenso até um Admin reativar.
- **Log com IP:** os vereditos do pacote no canal `seguranca` incluem o IP do cliente; o destino do
  canal deve ter acesso restrito.
