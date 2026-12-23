# ADR-0038 — Confirmação de identidade escolhida pela rede

- **Status:** Aceito
- **Data:** 2026-12-22
- **Contexto:** item `ConfirmacaoDaRede` do catálogo de Segurança › Configurações (chave
  `dois_fatores_exportar`), serviço `PoliticaDeConfirmacao`, middleware `confirmar.identidade` por
  parte, janela `resources/js/confirmar-identidade.js`, interruptor `usuarios.ativo`; **altera os
  ADR-0028, ADR-0030 e ADR-0031**. Spec: `docs/superpowers/specs/2026-12-22-confirmacao-de-identidade-design.md`

> **Ampliado pelo ADR-0040** (2026-12-23): quinta parte, **Aprovação de desconto** (`descontos`),
> desmarcada por padrão, inclusive nas redes que já usavam o item. Só aprovar pede; recusar nunca.

## Contexto

O sistema pedia "Confirme que é você" em lugares fixos, inclusive ao **abrir** telas (novo usuário,
editar usuário, novo/editar perfil) e ao trocar a própria senha. Na gestão de usuários isso atrapalhava
o dia a dia de quem só queria corrigir o telefone da recepcionista, e confirmar numa ação fazia a pessoa
voltar e digitar o formulário de novo. O dono quis um sistema "mais flexível ao usuário final, sem tanta
burocracia, mas mantendo o mínimo de segurança". Junto veio um pedido antigo: ativar e inativar
usuários pela lista (só dava para excluir).

## Decisão

- **Por padrão o sistema não pede confirmação**, salvo três exceções sempre ligadas: **trocar o
  e-mail** no Meu Perfil, a **suspeita do anti-robô** (risco alto, volume) e **aprovar um computador**
  (ADR-0037). Nelas vale a regra padrão: quem tem 2FA confirma com o código do app (ou de recuperação),
  quem não tem, com a senha. A exceção dentro da exceção: com o item ligado, **aprovar um computador**
  segue o método e a validade do item.
- **O item "Confirmação de identidade"** (peso 20; a chave `dois_fatores_exportar` continua, e o item
  substitui o "2FA para exportar" do ADR-0030) liga a confirmação nas partes que o Admin escolhe:
  **Exportações**, **Contas de Admin** (alvo com o Admin de sistema: criar, editar, dar ou tirar o
  perfil, inativar, reativar, excluir), **Gestão de usuários** (os outros alvos) e **Perfis de acesso**.
  Ligado, o cartão tem quatro escolhas (`ItemComAjustes` + `AjusteDoItem`): partes (pelo menos uma),
  método ("senha ou código" | "só o código do app"), validade do código (15 min, 30 min ou 1 h — a
  senha vale sempre 5 min) e o modo da exportação ("uma confirmação vale pelo tempo" | "um código a
  cada arquivo", este só com "só o código" e Exportações marcada; mudar o método ou desmarcar a parte o
  devolve à janela de tempo). Cada mudança pede o código do app no próprio PATCH, tem linha na trilha e
  avisa os outros Admins. Ligar pela primeira vez marca Exportações e Contas de Admin com "senha ou
  código" e 15 min; desligar guarda as escolhas.
- **Colunas de `redes`:** `confirmacao_ligada` e `confirmacao_exportacao_modo` (renomeadas das do
  ADR-0030/0031), `confirmacao_exportacoes`, `confirmacao_contas_admin`, `confirmacao_usuarios`,
  `confirmacao_perfis`, `confirmacao_metodo`, `confirmacao_minutos`. A migração preserva o estado de
  hoje: quem exigia 2FA para exportar fica com o item ligado, "só o código" e só Exportações; ninguém
  muda de nota no deploy. Fora da trilha genérica (a linha é a do item).
- **Middleware por parte:** `confirmar.identidade:<parte>` consulta `PoliticaDeConfirmacao`
  (`partesDaAcao` soma Contas de Admin quando o alvo é, ou passa a ser, Admin). Uma parte marcada vale
  mesmo com `CONFIRMACAO_IDENTIDADE_MODO=desligado`, que desliga só as exceções por rota (e-mail e
  computador). Com "só o código", quem não tem 2FA vai a `seguranca.exige-2fa` (JSON: 403
  `{exige_2fa: true}`) e só vale janela aberta por segundo fator. `CONFIRMACAO_IDENTIDADE_MINUTOS`
  saiu: a validade é da rede (15 min com o item desligado).
- **Ao salvar, por cima do formulário.** A confirmação sai das rotas de abrir e fica nas de gravar.
  `form[data-confirmar-identidade="<partes>"]` pergunta `GET identidade.situacao` antes de enviar; se
  precisa, abre a janela (6 caixas ou senha, com o incentivo "Com o código do celular, você fica
  liberado por N"), confirma por JSON (`POST identidade.confirmar.enviar` com `Accept: application/json`)
  e reenvia o formulário intacto. Cancelar não envia. O "Tem certeza?" vem antes do código. Sem
  JavaScript, o fluxo de antes (tela + repetir); o servidor continua sendo a barreira.
  `MN.confirmarIdentidade(partes)` serve ações que não são formulário.
- **Meu Perfil:** trocar a senha pede só a senha atual (o erro conta no bloqueio de 5, origem "Troca de
  senha"); gerar códigos de recuperação pede o código do app; desligar o 2FA, o código do app ou um de
  recuperação (a rede exigindo o 2FA recusa antes do código). Ligar continua com senha + código.
- **Ativar e inativar pela lista** (`PATCH usuarios/{usuario}/ativo`, parte Gestão de usuários ou
  Contas de Admin): inativar pergunta antes e diz quantos agendamentos a pessoa tem a partir de hoje (eles
  ficam). O inativo sai das listas de profissionais para agendamento e venda **novos**; calendário,
  filtro de vendas, edição e cobrança do que já era dele continuam o mostrando, com "(inativo)". O
  assento continua contando. Linhas próprias na trilha; inativar um Admin avisa os outros.
- **A rede nunca fica sem Admin ativo:** inativar, excluir ou tirar o perfil do último é recusado
  ("A rede precisa de pelo menos um Admin ativo."). A trava prende a **linha da rede** na transação da
  ação e só depois conta os Admins, numa consulta nova: no Postgres (read committed) a consulta que
  espera uma trava lê os perfis de quando começou, então travar só as linhas dos Admins deixava dois
  rebaixamentos simultâneos passarem. A edição do usuário inteira é uma transação só.
  Ninguém se inativa nem se exclui.
- **Muda o ADR-0028:** a confirmação deixa de ser fixa nas rotas críticas; trocar a senha sai dela. **Muda
  o ADR-0030:** o item "2FA para exportar" vira "Confirmação de identidade". **Muda o ADR-0031:** o modo
  da exportação é uma das escolhas do item. As regras do código (5 erros bloqueiam 10 min, código já
  usado recusado sem contar, código de recuperação aceito) não mudam.

## Consequências

- **Positivas:** quem não liga o item trabalha sem interrupção; quem liga escolhe onde e como, e o que
  foi digitado não se perde. A nota mostra o custo de deixar desligado: o sistema informa, não impõe.
  Inativar substitui o excluir no dia a dia e preserva o histórico.
- **Negativas:** uma rede pode ficar sem confirmação nenhuma nas partes opcionais (escolha do dono). A
  validade de 1 h amplia a janela de um computador esquecido aberto (o texto do item diz isso).
- **Neutras:** a janela sobre o formulário depende de JavaScript; sem ele, o fluxo antigo continua.
