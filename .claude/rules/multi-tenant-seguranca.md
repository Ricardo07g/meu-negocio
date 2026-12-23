---
paths:
  - "app/Modules/**"
  - "app/Models/**"
  - "app/Traits/**"
  - "app/Http/Middleware/**"
  - "app/Support/**"
  - "**/Migrations/**"
---

# Multi-tenant e seguranca (rede + empresa)

Regras de isolamento. Vazar dado entre redes/empresas e o erro mais grave do projeto. Carrega ao
mexer em codigo de modulo, models, traits, middleware, support ou migrations.

## Estrategia
Single DB + colunas de tenant, em dois niveis:
- **`rede_id`** (sempre): `RedeTrait` aplica global scope via `App\Models\BaseModel`.
- **`empresa_id`** (transacional): `EmpresaTrait` aplica global scope; Admin ve todas as empresas da
  SUA rede.

## Catalogo (rede) x Transacional (empresa)
- **Catalogo — rede-level, sem `empresa_id`** (compartilhado entre empresas da rede): Cliente,
  Servico, Produto, CategoriaProduto, CategoriaDespesa.
- **Transacional — com `empresa_id`** (isolado por empresa): Agendamento, Venda, Pagamento, Despesa,
  Caixa, Estoque, **FormaPagamento** (+ FormaPagamentoTaxa) e **Conta** (+ Lancamento). Config
  financeira e por empresa: cada unidade tem suas maquinas/taxas e suas contas.

## BaseModel
`App\Models\BaseModel` (extends Model + `RedeTrait`). Todo model tenant-aware estende BaseModel.
- Excecoes (Model direto): Plano, Rede.
- `Usuario` e Authenticatable + traits direto, **rede-level apenas** (NAO usa EmpresaTrait — aplicar
  quebraria `auth()->user()` quando o contexto vigente difere do `usuario.empresa_id` default).
- Caixa, Conta e Lancamento = BaseModel + EmpresaTrait (`Lancamento` substituiu o antigo
  `MovimentoCaixa` — razao unificado, ADR-0010).

## Acesso do usuario as empresas
- `usuarios.empresa_id` = empresa default ao logar (preferencia). **NAO e barreira de tenancy.**
- Pivot `empresa_usuario` (`rede_id`, `empresa_id`, `usuario_id`) = fonte de verdade do conjunto de
  empresas acessiveis.
- Admin (`hasRole('Admin')`) acessa todas as empresas da rede (pivot dispensavel).
- `SalvarUsuarioRequest` exige >=1 empresa para nao-admin.
- `Usuario::atendentesDaEmpresa($empresaId)` filtra atendentes via pivot (ou Role Admin).
- `Usuario::podeAcessarEmpresa(?int)` — usado por TODAS as Policies.
- `App\Support\ContextoEmpresa::resolver()` -> id da empresa em contexto (URL > sessao com 1 empresa)
  ou null.

## Sessao / contexto corrente (modelo ME-010 v3)
- **`empresas_atuais`** (multi): universo acessivel, nao editavel manualmente. Populado pelo
  middleware `VerificarEmpresa` a cada request (Admin = todas da rede; nao-admin = pivot), podando
  ids invalidos.
- **`empresa_contexto_atual`** (single int): contexto vigente da listagem; empresa-base para criar
  registros e filtrar.
- Filtro `partials/filtro-empresa-listagem.blade.php` -> submit leva `?empresa_id=X`; middleware
  `AplicarContextoEmpresa` (alias `aplicar.contexto.empresa`) interpreta: `X` (em `empresas_atuais`)
  seta contexto; `todas` limpa; sem param respeita o existente (poda se stale).
- `EmpresaTrait` prioriza `empresa_contexto_atual` sobre `empresas_atuais` no scope e no `creating`.
  Forms criados a partir da listagem herdam a empresa do contexto silenciosamente.

## Defesa em profundidade na escrita
- Escrita transacional multi-empresa: envolva em
  `$this->comEmpresaDeCriacao($empresaId, fn () => ...)` (trait `DefineEmpresaDeCriacao`). **Nunca**
  mexa na chave de sessao `empresa_criacao_atual` na mao. O EmpresaTrait le o **filtro da listagem** antes
  dela: quando a unidade da operacao pode ser outra (a venda), use `naUnidade($empresaId, ...)`, que fixa
  as duas e devolve o filtro no fim.
- Consulta de fundo repetida pela pagina (sino, espera do desconto) leva `sessao.leitura`: le a sessao e nao
  a regrava por cima de um envio da pessoa.
- Baixa/renegociar/cancelar parcela (Pagamento/Despesa): o controller seta
  `session('empresa_criacao_atual', $parcela->empresa_id)` no try e `forget()` no finally — garante
  `empresa_id` correto em `BaixaPagamento`/`BaixaDespesa` (NOT NULL) mesmo via link direto.
- **Caixa Diario** exige 1 empresa unica: aceita contexto (URL) OU 1 empresa no header; com varias
  sem contexto, exibe aviso pedindo escolha.

## Camadas de autorizacao (todas obrigatorias)
1. **Auth**: middleware `auth` + `auth.session` (sessao cai se o hash da senha mudar) em toda rota protegida, seguido de `verified:verificacao.aviso`
   (e-mail confirmado) e, depois do `verificar.rede`, `exigir.2fa` (rede que exige 2FA so libera
   `perfil.*` a quem nao configurou) — ADR-0022.
2. **Rede**: middleware `verificar.rede` (`VerificarRede`) — usuario tem rede ativa? Traits
   auto-filtram por `rede_id`.
3. **Empresa**: middleware `verificar.empresa` (`VerificarEmpresa`) — Admin passa; demais precisam de
   `empresa_id` valida na mesma rede.
4. **Permissao**: `XxxPolicy` em todo model sensivel + `$this->authorize(...)` em todo metodo de
   escrita do controller (spatie/laravel-permission). A Policy precisa estar **registrada** em
   `app/Providers/AppServiceProvider.php`.
5. **Plano/licenca** (quando aplicavel): `verificar.plano:{modulo}` — feature flags (`tem_estoque`,
   `tem_financeiro`) + assentos (`max_usuarios`). **A licenca e da EMPRESA, nao da rede**
   (ADR-0013): duas unidades da mesma rede podem estar em planos diferentes. Resolva sempre via
   `App\Support\PlanoVigente` — nunca `$rede->plano`, que nao existe mais. Flags:
   `PlanoVigente::resolver()` (uma unidade em contexto = o plano dela; **"Todas as empresas" = o
   mais completo da selecao**, para menu e painel). Com planos misturados, o `VerificarPlano` fixa o
   contexto na unidade licenciada ao abrir a tela do recurso, e confere a unidade de cada model da
   rota (tambem em GET) e o `empresa_id` do formulario (em escrita, dentro de `empresas_atuais`). Uma unidade so (assentos, assinatura, IA): `PlanoVigente::empresa()`/`empresaId()`. Todo limite e finito: a convencao `0 = ilimitado` foi
   removida junto com `max_empresas`.

### Permissoes (spatie/laravel-permission)
- **Permissoes** (catalogo) sao globais e vem de seed. **Perfis de acesso (roles) pertencem a uma rede**
  (`roles.rede_id`, ADR-0025): model `App\Modules\PerfilAcesso\Models\PerfilAcesso` + `PerfilDaRedeScope`.
  `teams => false` continua (nao usamos o recurso `teams` do Spatie).
- **`Admin` e o unico perfil de sistema** (`rede_id` nulo, somente-leitura na UI, nome reservado em
  qualquer grafia — `PerfilAcesso::nomeReservado`). Por isso `hasRole('Admin')` (comparacao pelo
  nome) e seguro. Novas permissoes entram via seed, nao pela tela.
- **Nunca importe `Spatie\Permission\Models\Role`/`Permission` em `app/`, `database/` ou `routes/`**
  (teste de arquitetura barra). Resolva perfis por `PerfilAcesso::admin()`,
  `PerfilAcesso::daRede($redeId, $nome)` e, ao atribuir a usuario,
  `PerfilAcesso::atribuivelNaRede($redeId, $nome)`. Nunca passe nome solto de perfil ao
  `assignRole`/`syncRoles` vindo de input.
- Criar perfil sempre com a rede (`rede_id`); ela nao muda depois. Sem usuario logado (seeders,
  comandos, cron) a busca por nome so acha o `Admin`: informe a rede e use `daRede()`.
- Slugs no formato `recurso.acao` (`cliente.ver`, `pagamento.editar`, ...). O modulo foi renomeado de
  Papel -> PerfilAcesso, mas o slug **`papel.*`** foi mantido por compatibilidade.
- `usuarios.atende` (flag operacional de atendente) e **independente** do Role — nao e autorizacao.
- Toda Policy precisa estar registrada em `app/Providers/AppServiceProvider.php` (`$policies`).

## Auditoria (`activity_log`)
- A `activity_log` **tem `rede_id`** (e `empresa_id`). **Leia sempre pelo model `Atividade`**
  (`App\Modules\Auditoria\Models\Atividade`), nunca por `DB::table('activity_log')` nem pelo `Activity`
  do Spatie.
- Fora de uma requisicao (exportacao, comando, job) nao ha usuario logado e o escopo nao filtra: filtre
  `rede_id` **explicitamente**. So o `Admin` consulta (`AtividadePolicy`). Detalhe em
  `.claude/rules/modulos/auditoria.md`.

## Id na URL
Id que nao e numero (`/clientes/abc`, `/clientes/create`) responde **404 sem consultar o banco**:
`BaseModel` e os models fora dele usados em rota (`Usuario`, `PerfilAcesso`, `Rede`, `Plano`) usam a
trait `App\Traits\ResolveIdNumericoNaRota`; parametro cru `{id}` leva
`->where('id', App\Support\IdDeRota::PADRAO)`. Registro inexistente ou de outro tenant num
`findOrFail` dentro do `try` tambem vira 404 (o `tratarErro` repassa o `ModelNotFoundException`).
Rota nova com parametro de texto (slug) entra em `$parametrosDeTexto` do `IdInvalidoNaRotaTest`,
que varre todas as rotas.

## Isolamento — invioláveis
- Global scopes filtram `rede_id`/`empresa_id` automaticamente; auto-assign no evento `creating`.
- **Nunca** confiar em input para tenant — sempre o usuario logado/contexto.
- **Nunca** acesso cruzado entre redes. Admin ve so empresas da SUA rede.
- `withoutGlobalScope` / `DB::` cru exigem justificativa explicita; prefira o scope dos models.

## Excecoes customizadas
| Excecao | Quando |
|---|---|
| TenantNaoEncontradoException | usuario sem rede ou rede inativa |
| EmpresaNaoEncontradaException | usuario sem empresa (e nao e admin) |
| PlanoLimiteException | recurso excede limite do plano |
| ConflitoAgendamentoException | horario conflita com outro agendamento |
| ForaDoExpedienteException | horario fora do expediente da unidade (422 + `codigo`; encaixe exige `agendamento.forcar_horario`) |
| NegocioException | regra de negocio generica violada |

`TratamentoErros`: NegocioException -> warning no log + msg amigavel; Validation/Authorization ->
repassa (Laravel trata, vira 422/403); outros -> error + stack trace + msg generica.
