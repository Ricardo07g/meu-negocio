# ADR-0039 — Desconto pela tabela do cadastro e limite por perfil

- **Status:** Aceito
- **Data:** 2026-12-23
- **Contexto:** etapa 1 da spec `docs/superpowers/specs/2026-12-22-aprovacao-de-desconto-design.md`
  (aprovação de desconto a distância). Classe `App\Support\Venda\CalculoDoDesconto`, coluna
  `roles.limite_desconto`, colunas `pagamentos.valor_tabela`, `vendedor_id` e
  `limite_desconto_vendedor`; amplia o ADR-0025 (perfis de acesso por rede).

> **Alterado pelo ADR-0040** (2026-12-23): acima do limite a venda deixa de ser recusada de vez e vira
> pedido de aprovação a distância. "Poder de desconto" passa a ser limite acima de zero **ou** a
> permissão `desconto.aprovar`.

## Contexto

O vendedor dava o desconto que quisesse e ninguém ficava sabendo. Nem precisava do campo "Desconto":
o servidor aceitava o **preço unitário** que a tela mandava, e no serviço em etapas o valor total era
digitado livre. O dono quer que o Admin defina, por perfil, até quanto de desconto cada pessoa pode
dar e que, acima disso, alguém com alçada aprove a distância (etapa 2 da spec). Para isso, o desconto
precisa ser um número que o servidor calcula, e não um campo que a tela informa.

## Decisão

- **O desconto é a diferença para o preço do cadastro, calculada no servidor.** A tela manda só o que
  se cobra (`itens.*.valor_cobrado` no produto, `valor_cobrado` no serviço único, `valor_total` nas
  etapas). A tabela vem sempre do banco: `produtos.valor_venda` e `servicos.valor`. Nas etapas, ela
  acompanha as sessões vendidas na proporção do pacote do cadastro (preço fechado quando o cadastro não
  tem quantidade). Abaixo da tabela é desconto; acima, acréscimo. A conta é em **centavos inteiros** e
  pelos **totais** (linha e venda), não pelo preço unitário. `CalculoDoDesconto` é a única fonte da
  conta. Sem `valor_cobrado`, uma chamada interna vende pela tabela. A cobrança de um atendimento já
  marcado segue o valor do cadastro, sem campo de cobrado.
- **Limite por perfil, em %.** `roles.limite_desconto decimal(5,2)`, padrão **0** para os perfis
  existentes (migration) e para os novos. O limite de uma pessoa é o **maior** entre os perfis dela
  (`Usuario::limiteDeDesconto()`). O Admin do sistema não tem limite (`null`). Vale para todos os planos.
- **Só o Admin define o limite** (`PerfilAcessoPolicy::alterarPoderSobreDesconto`). Quem edita perfis sem
  ser Admin vê o campo travado, com o aviso "Só um administrador muda o limite de desconto."; reenviar
  o mesmo valor passa, mudar é recusado.
- **Só o Admin dá, troca ou tira um perfil com poder de desconto** (limite > 0). `UsuarioPolicy`
  (`create`, `alterarPapel`) recusa quem não é Admin. O select de perfil não oferece esses perfis e, se
  o colega já tem um, o campo fica travado com o motivo da Policy. Sem isso, quem cadastra usuários
  poderia se promover, ou promover um colega, a um perfil com mais desconto.
- **Acima do limite, a venda é recusada** (`NegocioException` antes da transação, no `VendaService`),
  com o percentual da venda e o limite no mesmo formato da tela ("8,7%", "5%"). É **transitório**: a
  etapa 2 troca a recusa pelo pedido de aprovação.
- **A venda guarda o que foi decidido**: `pagamentos.valor_tabela` (total de tabela),
  `vendedor_id` e `limite_desconto_vendedor` (o limite **daquele momento**; `null` = Admin). Os itens de
  produto guardam a tabela unitária em `valor_unitario`, além do desconto e do acréscimo da linha. A
  listagem mostra a etiqueta cinza "Desconto X%"; o detalhe mostra tabela, desconto, quem vendeu e o
  limite. Venda antiga (sem `valor_tabela`) não ganha etiqueta nem bloco.
- **A tela antecipa, o servidor decide.** O resumo da venda mostra tabela, desconto, total e o aviso do
  limite com uma barra, e trava o botão acima do limite. A conta é a mesma do servidor, mas é só um
  aviso: formulário adulterado é recusado do mesmo jeito.

## Consequências

- **Positivas:** o desconto deixa de ser invisível: aparece na tela antes de salvar, na listagem, no
  detalhe e no recibo, com quem vendeu e qual era o limite. Preço adulterado no formulário não muda a
  tabela, que vem do banco.
- **No deploy, todo desconto de quem não é Admin passa a ser recusado** até o Admin configurar os
  limites (todo perfil nasce com 0%). Foi decisão do dono: quem opera precisa configurar. Até a etapa 2,
  a saída é ajustar o valor ou pedir ao Admin para registrar a venda.
- O limite é sobre o **total** da venda: um item com desconto grande passa se os outros compensarem.
- O acréscimo não tem limite nem aviso; só é registrado.
- Mudar o preço do cadastro depois não altera vendas antigas: a tabela fica gravada na venda.

## Alternativas consideradas

1. **Validar o campo "Desconto" que a tela já mandava.** O desconto continuaria sendo um número informado
   pelo cliente, e o preço unitário seguiria livre. Descartada.
2. **Limite por usuário em vez de por perfil.** Mais fino, mas muito mais cadastro para o dono e fácil
   de esquecer. O perfil já é onde o dono pensa "quem pode o quê". Descartada nesta entrega.
3. **Limite por item.** O dono decidiu que o limite vale para o total da venda. Descartada.
4. **Deixar o não-Admin com `usuario.editar` atribuir qualquer perfil, como antes.** Abriria a
   autopromoção a um perfil com mais desconto. Descartada.
