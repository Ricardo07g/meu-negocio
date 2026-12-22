# ADR-0034 — Troca de senha periódica e troca pedida pelo Admin

- **Status:** Aceito
- **Data:** 2026-12-21
- **Contexto:** item `TrocaDeSenhaPeriodica` do catálogo de Segurança › Configurações, serviço
  `TrocaDeSenha`, middleware `exigir.troca.senha`, tela `senha.trocar`; complementa as ADR-0030 e
  ADR-0031. Spec: `docs/superpowers/specs/2026-12-21-troca-de-senha-design.md`

## Contexto

O Admin não tinha como responder a um incidente com senha (alguém que saiu levando acessos, um
computador roubado, uma senha que circulou) a não ser editando usuário por usuário. Também não havia
prazo de validade para senha, um pedido comum de clínicas e escritórios que passam por auditoria. A tela
de Configurações (ADR-0030) já é o lugar dessas políticas e cresce um item por vez.

## Decisão

- **`usuarios.senha_alterada_em`**, preenchida pelo próprio model ao salvar uma senha nova
  (`Usuario::saving`). Cobre todo caminho que grava senha sem que cada um precise lembrar. **Refazer o
  hash da mesma senha não conta** (login com custo novo do bcrypt, `logoutOtherDevices` ao ligar o 2FA):
  o provedor de usuários próprio (`ProvedorDeUsuarios`, driver `usuarios` em `config/auth.php`) grava
  esse hash sem marcar a troca; senão, ligar o 2FA livraria a pessoa do pedido. Fica fora da trilha (a
  troca tem linha própria). Sem backfill: nulo vale como "antes de qualquer pedido".
- **Troca periódica** (item `troca_senha_periodica`, peso 10, períodos 30/45/60/90, padrão 45): a senha
  vence em `max(última troca, troca_senha_desde) + dias`. **Ligar e mudar o período regravam
  `troca_senha_desde`**: todos ganham o prazo inteiro a partir dali, e ninguém é barrado pela própria
  mudança. Uma faixa avisa 7 dias antes.
- **Pedido do Admin** (ação, não item da nota): grava `troca_senha_pedida_em` e
  `troca_senha_vale_a_partir` (agora, ou meia-noite de amanhã no fuso da auditoria). Precisa trocar
  quem tem a senha de antes do pedido. Um único carimbo na rede, sem marcar usuário por usuário: quem
  troca por qualquer caminho, ou entra depois, já está livre. Pedir de novo substitui o pedido anterior.
  O cartão mostra quantos já trocaram e quem falta.
- **Barreira `exigir.troca.senha`** antes do `exigir.2fa`, que passa a liberar `senha.trocar*`
  (primeiro a senha, depois o 2FA, sem laço). Ela própria libera `identidade.*`: a confirmação exigida
  por risco vem antes da troca. Página guarda o destino; JSON recebe 403.
- **Tela "Crie uma senha nova"** no layout de autenticação. Na troca obrigatória, a única saída é "Sair
  do sistema"; na antecipada (vinda da faixa, opcional) há também "Voltar ao sistema". Pede **senha
  atual**, senha nova e repetição; a senha atual não volta para a sessão quando a validação recusa
  (`dontFlash`). O erro da senha atual soma no contador da conta: o 5º encerra a sessão e bloqueia por
  10 min (`OrigemDoBloqueio::TrocaDeSenha`, ADR-0031), **sem** o evento que suspende o usuário comum com
  a área logada do GuardaBot ativa — num pedido por incidente a equipe inteira digita a senha antiga ao
  mesmo tempo, e esquecer não é sinal de automação. A troca registra o motivo na trilha e manda o e-mail
  "Senha alterada" ao dono.
- Ligar, desligar e mudar o período do item, e pedir a troca, exigem o **código do app** do Admin, com
  as mesmas recusas e o mesmo contador das outras mudanças (ADR-0030). Cada um tem linha própria na
  trilha e avisa os outros Admins.
- **Pesos do catálogo: 20/50/20/10.** A chegada do item não derruba o nível de nenhuma rede; só quem
  estava em 100 cai para 90 até ligá-lo.
- `ItemComModos` passa a carregar os textos de cada item (legenda, pergunta, confirmação e recusas). A
  exportação continua com os mesmos textos.

## Consequências

- **Positivas:** o Admin responde a um incidente com um clique e acompanha quem já trocou; a política
  de prazo existe sem barrar a equipe no dia em que é ligada.
- **A senha atual não prova que é o dono quem troca:** quem roubou a senha também a conhece. As
  proteções são: o código do 2FA no login (para quem o usa), o e-mail "Senha alterada" ao dono (o
  "Esqueci minha senha" devolve a conta e derruba a sessão do intruso pelo `auth.session`), as outras
  sessões caindo na troca e o limite de 5 erros. Exigir um link por e-mail na troca seria mais forte e
  fica como evolução.
- **Troca periódica tem valor discutido**: guias atuais (NIST 800-63B) desaconselham troca forçada sem
  sinal de vazamento, porque leva a senhas previsíveis. Por isso o peso baixo (10) e a senha forte
  continuando obrigatória; o item existe porque o público do produto costuma ser cobrado por ele.
- **Um pedido agendado não se cancela**; o Admin pode pedir de novo (substitui). Cancelar fica para
  depois, assim como pedir a uma pessoa só.
- **Algumas consultas a mais na tela de Configurações** (o progresso do pedido); a barreira e a
  faixa não fazem consulta própria (leem a rede já carregada).
