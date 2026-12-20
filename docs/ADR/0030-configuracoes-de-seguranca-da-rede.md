# ADR-0030 — Configurações de segurança da rede

- **Status:** Aceito
- **Data:** 2026-12-20
- **Contexto:** `app/Modules/Seguranca/Configuracoes/` (catálogo e itens), `ConfiguracoesDeSegurancaController`,
  `resources/js/seguranca-configuracoes.js`, middleware `exportar.exige.2fa`; complementa as ADR-0022 e
  ADR-0028. Spec: `docs/superpowers/specs/2026-12-20-configuracoes-de-seguranca-design.md`

## Contexto

A única política de segurança que o Admin controlava era "exigir 2FA da rede", um botão escondido na
listagem de usuários (ADR-0022). Faltava um lugar para o Admin enxergar **como a rede está
configurada**, entender o que cada medida muda para a equipe e acrescentar medidas aos poucos. Além
disso, a senha mínima era de 8 caracteres sem outra regra, e exportar dados (o ato de maior risco) não
tinha uma exigência própria.

## Decisão

**Tela Segurança › Configurações** (`seguranca.configuracoes`), só do Admin da rede: lista de itens
ativos e inativos, nota de 0 a 100 e nível (Básica, Boa, Forte, Excelente), com ícone informativo e um
painel "o que muda / sem isso / como funciona" por item.

- **Catálogo em código** (`CatalogoDeSeguranca` + interface `ItemDeSeguranca`): cada medida é uma
  classe com chave estável, peso, texto e a leitura/escrita do próprio estado. Item novo = classe nova
  + uma linha no registro do catálogo; tela, nota e rota de mudança não mudam. Nota =
  `round(100 × pesos ativos ÷ pesos de todos)`, então item novo não quebra a escala.
- **Itens de hoje:** senha forte (peso 20, regra do sistema, **sem chave**: conta na nota e não se
  desliga), 2FA obrigatório na rede (50, coluna `redes.exigir_2fa`) e 2FA para exportar (30, coluna nova
  `redes.exigir_2fa_exportar`).
- **Senha forte é padrão do sistema**: mínimo de 10 caracteres com letra e número, e a nova senha não
  pode repetir a atual (Meu Perfil e redefinição por e-mail). A edição de usuário pelo Admin **não**
  aplica o "não repetir": o Admin define a senha de outra pessoa.
- **Mudar um item exige o código de 6 dígitos do app autenticador**, de quem muda. Não aceita senha nem
  código de recuperação, e a rota **não** passa por `confirmar.identidade`. Quem ainda não tem 2FA vê a
  tela, mas não altera nada. Limite de 5 tentativas por minuto; a conferência usa
  `DoisFatoresService::conferirCodigo`, que devolve um `ResultadoCodigo` (anti-replay incluído).
- **2FA para exportar:** o middleware `exportar.exige.2fa` fica à frente de `confirmar.identidade` nas
  quatro rotas de exportação. Com a exigência ligada, quem não tem 2FA cai numa tela que leva a
  configurar (JSON: 403) e quem tem precisa de uma janela de confirmação **aberta por segundo fator**
  (`ConfirmacaoDeIdentidade::CHAVE_CONFIRMADA_POR`; a confirmação feita por senha não vale). A barreira
  **ignora `CONFIRMACAO_IDENTIDADE_MODO`**: o modo desliga a confirmação das rotas críticas, não uma
  política que a própria rede escolheu.
- A rota `rede.exigir-2fa` e seu request saem; a listagem de usuários mantém só o **alerta de
  recomendação**, que leva à tela nova.
- Cada mudança entra na trilha de auditoria (ADR-0026) e avisa os outros Admins por e-mail.

## Consequências

- **Positivas:** a postura da rede cabe numa tela; trocar uma política deixa de ser um clique distraído
  (exige o segundo fator); a próxima medida custa uma classe.
- **Quem não tem 2FA não configura nada** — de propósito: a tela é o incentivo para ligá-lo.
- **Nota é relativa ao catálogo:** acrescentar itens reduz a nota de redes existentes até que ativem
  o novo; é o efeito desejado, mas pode surpreender.
- **Exportação mais lenta com a exigência ligada** (um código do app por janela de 15 min).
- **Desligar o próprio 2FA tem custo visível:** o Meu Perfil avisa, antes de desativar, que sem ele a
  pessoa não exporta (com a exigência de exportação ligada) e que o Admin perde a tela de configurações.
- **A exigência de 2FA fala uma vez só:** quem é barrado vai ao Meu Perfil sem flash de erro — o aviso
  da aba Segurança explica, ao lado do botão de configurar (antes eram faixa, janela "Erro" e aviso).
- **Limites de tentativa por pessoa, não por escritório:** com a exigência ligada, todo login passa pelo
  desafio do código. Login (5/min por e-mail + IP, 20/min por IP) e desafio (10/min por login pendente
  + IP, 30/min por IP) deixaram de barrar a sexta/décima primeira pessoa da mesma clínica. Força bruta
  distribuída por muitos IPs segue contida pelo GuardaBot, pelo Turnstile e pelo teto de erros da
  pendência do 2FA — não por estes limites.
- **SweetAlert do tema** (9.7.1) não tem `isConfirmed`: o JS lê `result.value`.

## Alternativas consideradas

- **Confirmar com a senha:** descartada. Senha vaza e se reaproveita; trocar política de segurança
  com o que o atacante mais provavelmente já tem esvaziaria a medida.
- **Aceitar o código de recuperação:** descartado; é de uso único e pensado para perder o aparelho,
  não para configurar. Quem perdeu o aparelho entra, mas não muda a política.
- **Tabela chave/valor de configurações:** descartada por ora; são duas colunas booleanas, tipadas e
  simples de consultar no middleware. Reavaliar se os itens passarem de uma dezena ou ganharem
  parâmetros.
- **Senha forte como item com chave:** descartado; regra que alguém desliga não é padrão do sistema.
