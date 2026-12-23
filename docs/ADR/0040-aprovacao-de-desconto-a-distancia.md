# ADR-0040 — Aprovação de desconto a distância

- **Status:** Aceito
- **Data:** 2026-12-23
- **Contexto:** etapa 2 da spec `docs/superpowers/specs/2026-12-22-aprovacao-de-desconto-design.md`.
  Tabela `aprovacoes_desconto`, serviço `App\Modules\Venda\Services\AprovacoesDeDesconto`,
  `App\Modules\Venda\Support\FotoDaVenda`, permissão `desconto.aprovar`, `App\Support\Sino\PendenciasDoSino`.
  Encerra a recusa transitória do ADR-0039; amplia os ADRs 0025, 0035, 0037 e 0038.

## Contexto

Com o ADR-0039, a venda acima do limite de desconto do perfil era simplesmente recusada. Na prática o
vendedor chamava alguém com mais poder até o balcão, ou essa pessoa emprestava o próprio acesso. O dono
quer que quem tem alçada decida **de onde estiver**, vendo exatamente o que está sendo vendido, e que a
venda só saia do jeito que foi aprovada.

## Decisão

- **Acima do limite, a venda vira um pedido.** O vendedor escreve o motivo e espera na própria tela, que
  consulta a situação a cada 5 s. A venda fica só leitura; "Editar venda" cancela o pedido e
  "Desistir da venda" cancela e sai. Recarregar volta ao mesmo estado, com tudo preenchido.
- **Quem aprova.** O Admin, ou quem tem a permissão nova **`desconto.aprovar`** até o **próprio limite**
  (o mesmo `roles.limite_desconto` que vale para dar desconto) e com acesso à unidade do pedido.
  **Ninguém aprova o próprio pedido**, nem o Admin. Com mais de um perfil, o teto é o maior limite entre os perfis que
  têm a permissão. Tudo é conferido na hora de decidir, não só ao listar.
- **Só o Admin mexe nesse poder.** Conceder ou tirar `desconto.aprovar` de um perfil, e dar, trocar ou
  tirar de alguém um perfil com limite acima de zero **ou** com a permissão.
- **A aprovação vale para aquela venda.** O servidor monta uma **foto** com tudo o que muda valor, quem,
  o quê e como paga (unidade, cliente, itens com tabela e cobrado em centavos, serviço, profissional,
  sessões, recebimentos, carnê), em ordem canônica, e guarda o hash dela. Ao gravar, a foto é refeita com
  o cadastro atual: qualquer diferença recusa **e cancela** a aprovação. Observação, data da venda de
  produto e competência ficam fora: não mudam o negócio.
- **Vale uma vez, para aquela pessoa e unidade.** O uso é um `UPDATE` condicional no começo da transação
  da venda: de dois envios simultâneos, o segundo é recusado; se a venda falhar, o rollback devolve a
  aprovação. O título guarda a ligação (`aprovacoes_desconto.pagamento_id`).
- **Prazo de 15 minutos** para o pedido e, de novo, para usar a aprovação. Sem agendador: quem lê fecha
  o que venceu. **Um pedido vivo por vendedor**, garantido por índice único parcial no banco; pedir de
  novo cancela o anterior.
- **O pedido confere antes** o que a gravação recusaria por outro motivo (caixa fechado, horário
  ocupado, fora do expediente), para ninguém esperar por uma venda que não vai gravar.
- **Aviso só pelo sino**, que passa a reunir as pendências de quem decide: computadores (só o Admin) e
  descontos que a pessoa pode aprovar. Consulta a cada 15 s (era 60 s), com as regras de antes. O sino
  **leva** ao pedido e não aprova: quem decide vê itens, motivo e pagamento.
- **Confirmação de identidade é escolha da rede.** Parte nova "Aprovação de desconto" no item do ADR-0038,
  **desmarcada** em toda rede. Só aprovar pede; recusar nunca.
- **Trilha.** Pedir, aprovar, recusar, cancelar, vencer e usar têm linha própria. Desconto recusado é
  ponto de atenção no relatório do dia. A listagem mostra a etiqueta vermelha "Desconto X% · aprovado", e
  o detalhe diz quem pediu, por quê, e quem aprovou.
- **O formulário do pedido** (para a tela voltar preenchida) só existe enquanto o pedido vive: é apagado
  quando ele é usado, recusado, cancelado ou vence.

## Consequências

- **Positivas:** ninguém empresta acesso para dar desconto; a decisão fica registrada com motivo e
  autor; formulário adulterado depois da aprovação não grava.
- **Vale em todos os planos**, e todo perfil continua nascendo com 0%: até o Admin configurar limites,
  todo desconto de quem não é Admin vira pedido, e só o Admin aprova.
- **Quem decide precisa estar com o sistema aberto.** Sem e-mail nem notificação no celular, um pedido
  pode vencer sem ninguém ver. Foi decisão do dono; preferências de aviso ficam para depois.
- **O sino consulta quatro vezes mais.** São poucas consultas por volta, só com alguém mexendo na página.
- O vencimento entra na trilha quando alguém lê o pedido, então o horário da linha pode ser posterior ao
  do vencimento.
- Se o preço do cadastro mudar entre o pedido e a gravação, é preciso pedir de novo. Se a mudança puser a
  venda dentro do limite, ela grava sem gastar a aprovação.

## Fora desta decisão

Desconto na cobrança de atendimento, "Finalizar sem cobrar" e cancelamento depois do horário: são do
projeto seguinte, "a agenda nasce da venda".

## Alternativas consideradas

1. **Quem aprova digitar a senha na máquina do vendedor.** Exige presença e ensina a digitar a senha no
   aparelho dos outros. Descartada pelo dono.
2. **Aprovar um percentual ("pode dar até 10%") em vez da venda.** O vendedor poderia trocar itens,
   cliente ou pagamento depois. Descartada.
3. **Guardar a venda como rascunho e efetivá-la ao aprovar.** Mexeria em estoque, agenda e caixa sem o
   vendedor presente, e criaria um estado novo em todos os relatórios. Descartada.
4. **WebSocket no lugar da consulta periódica.** A produção não tem processo de fundo (ADR-0032), e 5 s
   bastam. Descartada.
