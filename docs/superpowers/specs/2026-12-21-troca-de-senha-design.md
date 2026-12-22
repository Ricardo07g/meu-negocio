# Segurança › Configurações: troca de senha periódica e troca pedida pelo Admin

> Spec de design. Base visual: protótipo 1 aprovado pelo dono do projeto em 2026-12-21 (mantido
> fora do repositório). Esta spec descreve o que o protótipo mostra; onde os dois divergirem, vale
> a spec.

## 1. Intenção e porquê

A tela **Segurança › Configurações** (ADR-0030) cresce um item por vez. O próximo é a **senha com
prazo de validade**, em duas formas que o Admin da rede controla:

1. **Troca de senha periódica** — item novo da lista, com chave e período (30, 45, 60 ou 90 dias).
   Cada pessoa da rede, **inclusive o Admin**, cria uma senha nova quando o prazo dela vence.
2. **Pedir troca de senha a toda a equipe** — uma *ação* para incidente (senha que vazou, alguém
   que saiu levando acessos, computador roubado). O Admin escolhe **agora** ou **a partir de
   amanhã**.

Nos dois casos, quem precisa trocar é interceptado no próximo acesso: o sistema para tudo e leva à
tela **"Crie uma senha nova"**, com senha atual, senha nova e repetição da senha nova.

## 2. O que já existe

- Catálogo de itens (`ItemDeSeguranca`, `ItemComModos`, `CatalogoDeSeguranca`) com nota
  normalizada; pesos atuais 20/50/30 (senha forte, 2FA obrigatória, 2FA para exportar).
- Mudança de item = PATCH por AJAX com o **código do app** (`ConfiguracoesDeSeguranca`): erro conta
  no contador da conta (`ConfirmacaoDeIdentidade::registrarErroDeCodigo`), o 5º bloqueia
  (`BloqueioDeConta`), código já usado não conta.
- Item com modos (exportação: janela/cada download) renderiza radios e abre a janela do código.
- Troca de senha no Meu Perfil (`perfil.senha`, atrás de `confirmar.identidade`), redefinição por
  e-mail e edição pelo Admin. A do Perfil e a redefinição já mandam o e-mail
  `TipoAviso::SenhaAlterada` à pessoa e registram `AlterouAPropriaSenha`/`RedefiniuASenha`.
- `auth.session` derruba as outras sessões quando o hash da senha muda (inclusive "lembrar-me").
- Middleware `exigir.2fa` como molde de "barreira até resolver" (libera `perfil.*`/`identidade.*`).

## 3. Objetivos

- Item **Troca de senha periódica** no catálogo, com chave, período (modos 30/45/60/90) e peso.
- Ação **Pedir troca de senha a toda a equipe** (agora / amanhã) num cartão abaixo da lista, com
  acompanhamento: quantos já trocaram e quem falta.
- Barreira `exigir.troca.senha` no grupo autenticado: quem precisa trocar só alcança a tela de
  troca (e sair).
- Faixa de aviso no topo do sistema **7 dias antes** do vencimento e quando há troca agendada.
- Tela **"Crie uma senha nova"** com o motivo (periódica ou pedido do Admin).
- Tudo registrado na auditoria; os outros Admins recebem aviso por e-mail das mudanças.

## 4. Não objetivos

- Cancelar uma troca agendada (o Admin pode pedir de novo; cancelar fica para depois).
- Pedir troca a **uma** pessoa (só à equipe inteira nesta entrega).
- Histórico de senhas (impedir reusar as N últimas) e senha vazada — itens futuros do catálogo.
- Período livre (só 30/45/60/90).

## 5. Anti-objetivos (fracasso mesmo funcionando)

- Barrar a equipe inteira **no dia em que o item é ligado**.
- Laço de redirecionamento entre a troca de senha e a exigência de 2FA.
- Uma segunda porta para trocar senha **mais fraca** que o Meu Perfil (sem senha atual, sem limite
  de tentativas).
- Um invasor que conhece a senha trocá-la **em silêncio**.

## 6. Restrições

- SQL portável (SQLite e Postgres); colunas só com tipos do `ImportadorDoSqlite::TIPOS`.
- Datas exibidas no fuso `auditoria.fuso` (São Paulo); gravadas em UTC.
- CSP com nonce: JS só em `resources/js/seguranca-configuracoes.js`; SweetAlert 9.7.1 (`result.value`).
- Política de segurança fora do `$fillable` (`forceFill`), como as exigências de 2FA.
- Pesos do catálogo somam 100 (`test_pesos_do_catalogo_somam_100`).

## 7. Decisões já tomadas pelo dono do projeto

- Duas ferramentas: troca periódica (30/45/60) e pedido de troca para incidente (agora ou amanhã).
- Vale para **toda a equipe, inclusive o Admin**.
- Interceptação no próximo acesso pelo middleware; a tela pede **senha atual + senha nova**.
- O protótipo 1 como está ("tudo nos conformes").

## 8. Desenho

### 8.1 Dados

`usuarios.senha_alterada_em` (timestamp, nulo): quando a senha foi gravada pela última vez.
Preenchido pelo **próprio model** (`Usuario::saving`, se `password` mudou) — cobre registro, criação
pelo Admin, Meu Perfil, redefinição por e-mail, edição pelo Admin, a tela nova e os seeders. Fica
fora da trilha (`$atividadeIgnorar`): a troca já tem linha própria. Sem backfill: nulo significa
"antes de qualquer pedido" e, na periódica, o prazo conta da ativação.

Em `redes` (fora do `$fillable`):

| Coluna | Tipo | Uso |
|---|---|---|
| `troca_senha_periodica` | boolean, padrão false | a chave do item |
| `troca_senha_dias` | smallint, padrão 45 | o modo (período); sobrevive a desligar/ligar |
| `troca_senha_desde` | timestamp nulo | ligar ou mudar o período grava *agora* |
| `troca_senha_pedida_em` | timestamp nulo | quando o Admin pediu a troca à equipe |
| `troca_senha_vale_a_partir` | timestamp nulo | quando o pedido passa a barrar (agora ou amanhã 00:00 SP) |

### 8.2 A regra (`Services/TrocaDeSenha`)

- **Pedido do Admin**: precisa trocar quem tem `senha_alterada_em` nula ou anterior a
  `troca_senha_pedida_em`, a partir de `troca_senha_vale_a_partir`. Quem trocou depois do pedido
  (mesmo antes de valer) está livre; quem entrou na rede depois também.
- **Periódica**: com o item ligado, vence em `max(senha_alterada_em, troca_senha_desde) + dias`.
  Ligar ou mudar o período dá o prazo inteiro a todos a partir de agora.
- O pedido vence a periódica no motivo mostrado (é o mais urgente).
- **Aviso**: faixa no topo quando faltam ≤ 7 dias para vencer ou quando há pedido agendado ainda não
  cumprido. "Trocar agora" leva à tela de troca.
- A tela de troca só abre para quem tem motivo ou aviso; sem nenhum dos dois volta ao início (a
  troca voluntária continua no Meu Perfil, atrás da confirmação de identidade).

### 8.3 Barreira `exigir.troca.senha` (`ExigirTrocaDeSenha`)

No grupo autenticado, depois de `verificar.rede` e **antes** de `exigir.2fa`. Quem precisa trocar só
alcança `senha.trocar*`; GET de página guarda o destino (`url.intended`) e redireciona à tela; JSON
recebe 403 com a mensagem. `exigir.2fa` passa a liberar `senha.trocar*` (sem isso, laço). Depois da
troca, a pessoa segue para o destino guardado — e, se a rede exige 2FA e ela não tem, o `exigir.2fa`
a leva ao Meu Perfil como hoje.

### 8.4 Tela "Crie uma senha nova" (`GET/POST senha/trocar`, `senha.trocar`)

Layout de autenticação (sem o menu do sistema). Texto conforme o motivo:
- periódica: "Sua senha tem mais de N dias. Na sua rede, cada pessoa cria uma senha nova a cada N dias.";
- pedido: "O administrador da sua rede pediu que toda a equipe crie uma senha nova. É uma medida de segurança.";
- aviso (troca antecipada): "Sua senha vence em N dias." / "A partir de DD/MM, o sistema vai pedir uma senha nova.".

Campos: senha atual, senha nova, repetir. Regras: a senha forte do sistema
(`Password::defaults()`), confirmação igual, diferente da atual. Botões: "Salvar senha nova"
(primário) e "Sair do sistema" (`btn btn-light`, POST logout).

Segurança da tela:
- `throttle:5,1,trocar-senha`;
- senha atual errada **soma no contador da conta** (`registrarErroDeCodigo`, origem nova
  `TrocaDeSenha`): o 5º erro encerra a sessão e bloqueia a conta 10 min, como em todo lugar;
- no sucesso: grava a senha, registra `AlterouAPropriaSenha` com `motivo`, **manda o e-mail
  "Senha alterada"** à pessoa (se não foi ela, recupera pelo "Esqueci minha senha", que derruba a
  sessão do invasor) e as outras sessões caem pelo `auth.session`.

### 8.5 Configurações (Admin)

- Item `TrocaDeSenhaPeriodica` (`troca_senha_periodica`, ícone `feather-refresh-cw`, peso 10), com
  modos `30`/`45`/`60`/`90` ("N dias"), legenda "Pedir senha nova a cada" e radios em linha.
  Ligar, desligar e mudar o período: trilha própria e aviso aos outros Admins.
- `ItemComModos` ganha os textos que eram fixos da exportação (legenda, explicações, pergunta da
  janela, confirmação, aviso de desligado); a exportação continua com os mesmos textos.
- **Pesos**: 20 / 50 / 20 / 10 (senha forte, 2FA obrigatória, 2FA para exportar, troca periódica).
- Cartão **"Pedir troca de senha a toda a equipe"** abaixo da lista: descrição, botão
  "Pedir troca de senha" (desabilitado sem 2FA do Admin). A janela (SweetAlert) mostra quantas
  pessoas, a escolha **Agora**/**Amanhã** e o código do app; `POST seguranca/configuracoes/troca-de-senha`
  (`seguranca.configuracoes.troca-senha`), mesmo throttle, mesmas recusas e contador da mudança de
  item. Sucesso: trilha `PediuTrocaDeSenhaDaEquipe` (quando, vale a partir), aviso aos outros Admins,
  flash e recarga.
- Depois de um pedido, o cartão mostra: "Troca pedida em DD/MM às HH:MM. X de N pessoas já
  trocaram." (ou "agendada para DD/MM, a partir da meia-noite"), uma barra e quem falta (até 10
  nomes + "e mais N"). N = usuários ativos da rede.

### 8.6 Auditoria e avisos

- `DescricaoAtividade`: `RedePassouAExigirTrocaDeSenhaPeriodica` (dias),
  `RedeDeixouDeExigirTrocaDeSenhaPeriodica`, `PeriodoDaTrocaDeSenhaAlterado` (de/para),
  `PediuTrocaDeSenhaDaEquipe` (quando, vale_a_partir) — categoria Acessos, frase no Narrador.
  `AlterouAPropriaSenha` ganha a propriedade opcional `motivo` (mostrada como "Motivo").
- `TipoAviso`: `TrocaDeSenhaPeriodicaAlterada`, `TrocaDeSenhaPedida` (aos outros Admins).
- `OrigemDoBloqueio::TrocaDeSenha` ("Troca de senha obrigatória").

## 9. Testes e validação

Régua de `.claude/rules/testes-por-feature.md`:
- **Isolamento**: pedido/período da rede A não barra nem aparece na rede B.
- **403**: não-Admin não liga o item, não muda o período, não pede a troca.
- **Recusas** (uma cada): sem 2FA, código inválido (conta), código já usado (não conta), 5º erro
  (bloqueia e encerra), quando inválido; na tela de troca: senha atual errada (conta; 5º bloqueia),
  senha fraca, confirmação diferente, igual à atual, sem motivo (volta ao início).
- **Regra**: vencida/não vencida, aviso aos 7 dias, ligar dá prazo inteiro, mudar período reinicia,
  pedido agora/amanhã (com viagem no tempo), quem trocou depois do pedido passa, usuário novo passa.
- **Barreira**: redireciona página, 403 em JSON, guarda destino, sem laço com `exigir.2fa`.
- `senha_alterada_em` gravado em todo caminho que grava senha.
- Nota com os pesos novos; frases do Narrador; migrations reversíveis.
- **Clique real** no Chrome: ligar o item, mudar o período, pedir a troca (agora e amanhã), ser
  barrado, trocar a senha, ver o progresso e a faixa de aviso.

## 10. Documentação

ADR-0034 (troca de senha), regras `.claude/rules/modulos/seguranca.md`, `CLAUDE.md` (módulo
Segurança, tabelas, contagem de testes), devkit sincronizado.

## 11. Deixado para quem implementa

Nomes internos de classes e métodos, a ordem dos commits, o texto exato das mensagens de recusa
(no tom das existentes) e o CSS do cartão.

## 12. Decisões do autor da spec (a conferir pelo dono)

1. **Pesos 20/50/20/10** em vez dos 20/45/25/10 do protótipo: assim nenhuma rede cai de nível com a
   chegada do item (2FA obrigatória + senha forte continua em 70, "Forte"; senha forte + exportar
   continua em "Boa"). Só quem estava em 100 vai a 90 até ligar o item novo.
2. **Senha atual na tela de troca, mesmo no incidente** (o desenho do dono), com três proteções: o
   e-mail "Senha alterada" à pessoa, as outras sessões caindo na troca e o limite de 5 erros. Quem tem
   2FA já passou pelo código no login.
3. **Período padrão 45 dias** (o marcado no protótipo).
4. **Mudar o período reinicia o prazo de todos**, como ligar (ninguém é barrado pela mudança).
5. **Erro da senha atual conta no contador da conta** (5 = bloqueio de 10 min), como a confirmação de
   identidade sem 2FA.
6. **Troca antecipada só pela faixa de aviso**; fora dela, a troca voluntária segue no Meu Perfil.
7. ADR **0034**: a 0032 e a 0033 estão reservadas no PR #50, ainda aberto.
