# ADR-0037 — Acesso só por computador autorizado

- **Status:** Aceito
- **Data:** 2026-12-22
- **Contexto:** item `ComputadorAutorizado` do catálogo de Segurança › Configurações, serviço
  `ComputadorAutorizado`, middleware `exigir.computador.autorizado`, telas `computador.autorizacao` e
  `seguranca.computadores`; complementa as ADR-0030 e ADR-0034. Spec:
  `docs/superpowers/specs/2026-12-22-computador-autorizado-design.md`

> **Alterado pelo ADR-0040** (2026-12-23): o sino deixa de ser só dos computadores. Ele reúne também os
> descontos a aprovar, consulta a cada 15 s (era 60 s) pela rota `sino.pendencias` e continua sem aparecer
> em navegador não autorizado e nas telas de identidade.

## Contexto

Em muitos negócios pequenos a equipe só deveria usar o sistema no computador da empresa. Quem tem
login entra de qualquer lugar: em casa, longe de quem cuida do negócio, a pessoa pode mostrar a agenda
ou a carteira de clientes a terceiros, ou mexer em coisas fora do expediente. O dono quer **poder**
restringir o acesso aos computadores que aprovou. Não serve para todo negócio (autônomo, equipe que
atende fora), então a restrição é opcional.

## Decisão

- **Crachá do navegador + autorização da pessoa.** Cada navegador recebe um cookie próprio
  (`mn_computador`: 40 caracteres aleatórios, HttpOnly, SameSite=Lax, `Secure` em HTTPS, criptografado
  pelo Laravel, 400 dias contados de quando sai; reemitido uma vez por dia de uso autorizado, para não
  vencer no meio do expediente). No banco fica **só o hash SHA-256**. A autorização é de uma **pessoa num
  navegador** (`autorizacoes_computador`: rede, usuário, hash, nome opcional do computador, rótulo do
  navegador, situação, quem decidiu, forma, vencimento, encerramento): três funcionárias no mesmo
  computador são três aprovações. O token nunca aparece em log, trilha, tela ou e-mail.
- **Item opcional, fora da nota.** `redes.computador_autorizado` (desligado por padrão) e
  `redes.computador_autorizado_meses` (1, 3, 6 ou 12; padrão 3). Peso 0, marcado pela interface
  `ItemOpcional`: a linha diz "Opcional: não muda a nota", o item não entra em "O que falta" e o
  contador "X de N ativas" fala só dos itens da nota. Os pesos dos outros quatro seguem 20/50/20/10.
- **Barreira `exigir.computador.autorizado`** logo depois do `verificar.rede` e antes do
  `exigir.troca.senha` e do `exigir.2fa`. Sem autorização válida, a página guarda o destino e leva à
  tela de pedido; JSON recebe 403 com o cabeçalho `X-Computador-Autorizado: 1`, que o
  `MN.pedirConfirmacaoSeNecessario` lê. Ela libera `identidade.*`, como a troca de senha.
- **Pedido e decisão.** A pessoa barrada pede (com um nome opcional, como "Recepção") e espera numa
  tela que consulta a situação a cada 5 s e abre o sistema sozinha quando aprovam. Só o **Admin do
  sistema da mesma rede** aprova, recusa ou revoga, em **Segurança › Computadores** ou no **sino** do
  cabeçalho (padrão de notificações do Duralux). Aprovar passa por "confirme que é você" (é dar
  acesso); recusar e revogar tiram acesso e pedem só a confirmação da tela. No máximo 3 pedidos abertos
  por pessoa. Pedido de pessoa desativada, suspensa ou excluída não aparece. O sino consulta o total a
  cada 60 s só com alguém mexendo na página (senão manteria a sessão viva para sempre) e não aparece
  nas telas de identidade.
- **O Admin aprova o próprio computador pelo e-mail.** Barrado, ele recebe um link **público,
  assinado, de 30 min e de uso único** (só o hash do token no banco; um link novo invalida o
  anterior), montado sobre o `APP_URL` e não sobre o endereço da requisição. Chegar à tela não substitui
  pedidos abertos em outros navegadores: com o máximo aberto, o Admin pede o link de propósito. O GET só
  mostra a página com o botão, porque antivírus e pré-visualização de e-mail abrem
  links sozinhos; quem aprova é o POST, que passa pelo GuardaBot. Link vencido, usado ou adulterado
  recebe a mesma página (410), sem dizer o motivo. Ligar o item e mudar o prazo autorizam o navegador
  de quem mudou: o Admin nunca se tranca no mesmo clique.
- **Vencimento na virada do dia:** 00:00 (fuso da auditoria) do dia seguinte a "aprovação + N meses",
  gravado em UTC. Vencida, a pessoa pede de novo naquele computador.
- **Mudar o prazo cancela todas as autorizações valendo** da rede (motivo "Cancelado pela mudança de
  prazo"). A tela diz isso duas vezes: num aviso fixo sob as opções, com quantas estão valendo, e em
  vermelho na janela do código, antes do efeito, com o botão "Mudar e cancelar autorizações". Pedidos
  esperando não são cancelados: aprovados, já valem o prazo novo. Desligar o item mantém as
  autorizações aprovadas e encerra os pedidos que esperavam: ao religar, quem for barrado pede de novo.
- Ligar, desligar e mudar o prazo pedem o **código do app** (ADR-0030), têm linha própria na trilha
  e avisam os outros Admins (`TipoAviso::ComputadorAutorizadoAlterado`). Pedido, aprovação, recusa e
  revogação também vão para a trilha (`acessos`), com o nome e o navegador, nunca o hash.
- **Saída de emergência:** `COMPUTADOR_AUTORIZADO_MODO=desligado` desliga a barreira no ambiente
  inteiro (valor desconhecido vale `ativo`; cada requisição que seria barrada deixa uma linha no log
  `seguranca`, só com ids), e o suporte desliga uma rede com
  `php artisan seguranca:desligar-computador-autorizado {rede} --motivo=` (trilha narrada como "O
  suporte desligou...", aviso a todos os Admins).
- Vale para **todos os planos**.

## Consequências

- **Positivas:** o dono decide onde a equipe usa o sistema e acompanha quem está autorizado e até
  quando; o pedido chega por e-mail e no sino, e a aprovação abre o sistema sozinho do outro lado.
- **É uma barreira de rotina, não blindagem.** Identifica o navegador, não a máquina física: outro
  navegador, janela anônima ou limpar os dados do navegador pedem nova aprovação, e a política não
  substitui o controle de quem tem acesso técnico ao computador autorizado. A tela não promete mais
  que isso.
- **Mudar o prazo para a equipe inteira** até o Admin aprovar de novo: por isso o aviso em vermelho
  recomenda fazer fora do horário de atendimento.
- O sino lista só pedidos de computador; uma central de notificações genérica fica para depois.
