---
paths:
  - "app/Modules/PerfilAcesso/**"
---

# Modulo: PerfilAcesso

CRUD de perfis de acesso (papeis) e suas permissoes, sobre o `spatie/laravel-permission`. Os perfis
**pertencem a uma rede** — ADR-0025. Renomeado do antigo modulo "Papel".

## Entidades & status
- Model `PerfilAcesso` (extende o `Role` do Spatie; registrado em `config/permission.php`, guard `web`)
  com `rede_id` e `PerfilDaRedeScope` (recorta pela rede do usuario logado). `Permissao` e o model de
  permissao: sua relacao `roles()` e **sem o escopo de rede** (o cache do Spatie e unico).
- **Nunca importe `Spatie\Permission\Models\Role`/`Permission` em `app/`, `database/` ou `routes/`** —
  teste de arquitetura barra.
- `config/permission.php` -> `teams => false` (o recurso `teams` foi descartado, ADR-0025).
- Resolvedores: `PerfilAcesso::admin()` (perfil de sistema), `daRede($redeId, $nome)` e
  `atribuivelNaRede($redeId, $nome)` (usado ao atribuir a usuario; confere a posse). Sem usuario logado,
  `findByName`/`assignRole('X')` so resolvem o `Admin`: seeders e comandos usam `daRede()`.
- Criar perfil **sempre com a rede**; ela nao muda depois. Unicidade do nome e por rede.
- Backfill da migration (`up()`): `Support/RepartirPerfisPorRede` (clona perfil compartilhado entre
  redes; perfil sem usuario fica sem rede — e precisa ser recriado pela rede). O `up()` e
  re-executavel (pula coluna/indices ja criados). Rollback (`down()`): `fundirClones()` na propria
  migration funde os homonimos (GROUP BY no banco, seguindo a collation) antes de recriar o unique
  `(name, guard_name)`.
- Permissoes nomeadas `modulo.acao` (ex.: `cliente.criar`, `usuario.editar`). Catalogo completo em `database/seeders/PermissaoSeeder.php`.
- **Toda permissao do catalogo tem efeito** (ADR-0035): `CatalogoDePermissoesTest` falha se uma permissao do seeder nao e citada em `app/`, `resources/` ou `routes/`. Remover permissao exige **migration** (o deploy roda `migrate` -> `db:seed`, e o seeder so acrescenta) — modelo: `Migrations/2026_12_22_100001_remove_permissoes_sem_efeito.php` (`down()` recria).
- **Slug do proprio modulo e `papel.*`** (`papel.ver/criar/editar/excluir`) — mantido por compat com codigo legado, apesar do modulo se chamar PerfilAcesso.
- Perfil `Admin` e o unico de sistema (`rede_id` nulo), seedado com TODAS as permissoes (`$admin->syncPermissions($permissoes)`). Demais perfis sao criados pelo Admin da rede via `/perfis-acesso`. O nome "Admin" e reservado em qualquer grafia (caixa, acento, espacos, invisiveis): `PerfilAcesso::nomeReservado`.

- **Limite de desconto** (ADR-0039): `roles.limite_desconto decimal(5,2)` padrao **0** (cast `float`).
  `temPoderSobreDesconto()` (= limite > 0 **ou** `desconto.aprovar`), `temLimiteDeDesconto()`, `limiteDeDescontoTexto()` ("7,5%", via
  `App\Support\Percentual`) e `temPoderSobreDescontoNaRede($redeId, $nome)`. **So o Admin muda**
  (`PerfilAcessoPolicy::alterarPoderSobreDesconto`): o controller so autoriza quando o valor muda (o
  `_form` de quem nao e Admin mostra o campo travado, sem `name`, e reenviar o mesmo valor passa). O
  perfil `Admin` nao tem o campo: nao tem limite. A lista mostra a etiqueta "Desconto ate X%" e o
  detalhe o limite. Quem **da ou tira** perfil com poder sobre desconto de um usuario e so o Admin: ver
  `rules/modulos/usuario.md`.
- **`desconto.aprovar`** (ADR-0040, `PerfilAcesso::APROVAR_DESCONTO`): aprova pedidos dos outros ate o limite
  do **mesmo** perfil (com limite 0% nao aprova nada; o formulario avisa). So o Admin concede ou tira
  (`PerfilAcessoPolicy::alterarPoderSobreDesconto`); para quem nao e Admin a caixa aparece travada.

## Auditoria
Mudanca de perfil entra na trilha (ADR-0026) com diff proprio e descricao constante de
`DescricaoAtividade`: permissoes do perfil (criou/alterou/excluiu o perfil de acesso) e perfil atribuido
ou alterado no usuario. O limite de desconto vai no mesmo registro (`limite_desconto`, antes e depois),
narrado como "Limite de desconto: 0% -> 10%" (`FrasesManuais`); ao criar, so quando > 0. Ao criar fluxo novo de perfil, registre pelo mesmo caminho — nao use texto solto.

## Camadas-chave
- `PerfilAcessoController` — `index/create/store/show/edit/update/destroy`. Tem `show`. Type-hint `PerfilAcesso $perfilAcesso` (route-model binding, ja recortado pela rede).
- `PerfilAcessoService` — `listar` (PerfilAcesso::with('permissions')), `permissoesAgrupadas()` (= `agrupar(Permissao::all())`), `agrupar(iterable)` (agrupa por prefixo `modulo.`, na ordem de `GRUPOS`, cada grupo com `label`/`icone`/`descricao` e permissoes com `rotulo`; usado tambem pelo `show` com as permissoes do perfil), `criar`, `atualizar`, `excluir`.
- `PerfilAcessoPolicy` — registrada como `PerfilAcesso::class => PerfilAcessoPolicy::class` no `AppServiceProvider`. Metodos por permissao `papel.*`; `update`/`delete` exigem a mesma rede do perfil e bloqueiam o perfil de sistema (`Admin`).
- `SalvarPerfilAcessoRequest` (unico, `isMethod('post')`). Valida `name` (unico na rede, ignore no edit; "Admin" reservado), `permissoes[]` (`exists:permissions,name`).

## Regras de negocio / gotchas
- **Perfil `Admin` e do sistema (read-only via UI)**: nao pode ser editado nem excluido. Defesa em dois pontos:
  Policy (`$perfil->name !== 'Admin'`) E Service (`atualizar`/`excluir` lançam `NegocioException`).
- **Adicionar novas permissoes e via seed** (`PermissaoSeeder`), nao pela UI. O Admin recebe-as automaticamente no `syncPermissions`.
- `excluir`: bloqueia se houver usuarios vinculados (`$perfil->users()->count() > 0`) -> `NegocioException`.
- `agrupar()` deriva o grupo do prefixo antes do primeiro `.`; as consts **`GRUPOS`** (prefixo => rotulo, icone, descricao — na ordem do menu) e **`ACOES`** (rotulo e ordem das acoes: Visualizar, Criar, Editar, Cancelar, Excluir, ...) controlam a UI. Prefixo novo entra em `GRUPOS` (o teste do catalogo confere rotulos e ordem).
- Rota: `Route::resource('perfis-acesso', PerfilAcessoController::class)->parameters(['perfis-acesso' => 'perfil_acesso'])` — parametro de rota e `perfil_acesso` (usado em `$this->route('perfil_acesso')` no Request). Nao ha `PapelEnum` no projeto (lista de 7 papeis do doc antigo era stale).
- Views em `perfilacesso::` (`index/create/edit/show/_form`).

## Veja tambem
- `.claude/rules/multi-tenant-seguranca.md` — camada de Permissao (Policies + `can(...)`), registro de Policy no `AppServiceProvider`.
- `.claude/rules/modulos/usuario.md` — atribuicao de papel ao usuario (`assignRole`/`syncRoles`).
