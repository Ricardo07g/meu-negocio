<?php

declare(strict_types=1);

namespace App\Modules\PerfilAcesso\Models;

use App\Exceptions\NegocioException;
use App\Modules\PerfilAcesso\Scopes\PerfilDaRedeScope;
use App\Modules\Tenant\Models\Rede;
use App\Modules\Usuario\Models\Usuario;
use App\Support\Percentual;
use App\Traits\ResolveIdNumericoNaRota;
use Illuminate\Database\Eloquent\{Builder, Collection};
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\{Carbon, Str};
use Spatie\Permission\Contracts\Role as RoleContract;
use Spatie\Permission\Exceptions\RoleAlreadyExists;
use Spatie\Permission\Guard;
use Spatie\Permission\Models\Role;

/**
 * Perfil de acesso (role do Spatie) com dono: a rede.
 *
 * Cada rede ve, edita e atribui so os proprios perfis (PerfilDaRedeScope). O "Admin" e o
 * perfil de SISTEMA: rede_id nulo, compartilhado por todas as redes e somente leitura.
 * Como o app autoriza por `hasRole('Admin')` PELO NOME, "admin" em qualquer caixa e
 * reservado a ele.
 *
 * Fora do contexto de um usuario logado, resolva perfis pelos metodos explicitos
 * `admin()` e `daRede()`: sem login, uma busca por nome nao sabe de qual rede e o perfil
 * e so resolve o Admin. Pelo mesmo motivo, so o Admin nasce sem rede.
 *
 * @property int $id
 * @property int|null $rede_id
 * @property string $name
 * @property string $guard_name
 * @property float $limite_desconto Limite de desconto em % (0-100); o Admin de sistema o ignora.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Rede|null $rede
 * @property-read Collection<int, Permissao> $permissions
 * @property-read Collection<int, Usuario> $users
 */
class PerfilAcesso extends Role
{
    use ResolveIdNumericoNaRota;

    /** Nome do perfil de sistema (rede_id nulo), dono de todas as permissoes. */
    public const ADMIN = 'Admin';

    /** Permissao de aprovar o desconto que outra pessoa pediu, ate o limite do perfil (ADR-0040). */
    public const APROVAR_DESCONTO = 'desconto.aprovar';

    private const GUARD = 'web';

    protected static function booted(): void
    {
        static::addGlobalScope(new PerfilDaRedeScope);

        // `saving` dispara ANTES do `creating`: na criacao, as regras rodam depois de
        // preencher a rede; na edicao, no `updating`.
        static::creating(function (self $perfil): void {
            // Mesma semantica do RedeTrait: rede vazia (null/0) e "nao informada".
            if (! $perfil->rede_id) {
                $perfil->rede_id = self::redePadraoPara((string) $perfil->name);
            } elseif (PerfilDaRedeScope::haUsuarioLogado() && $perfil->rede_id !== PerfilDaRedeScope::redeDoUsuarioLogado()) {
                throw new NegocioException('Não é possível criar perfil de acesso em outra rede.');
            }

            // So o Admin e de sistema: sem rede (sem login e sem rede explicita), o perfil nao nasce.
            // O backfill da migracao usa query builder e nao passa por aqui.
            if ($perfil->rede_id === null && $perfil->name !== self::ADMIN) {
                throw new NegocioException('O perfil de acesso precisa de uma rede.');
            }

            $perfil->garantirRegrasDeNome();
        });

        static::updating(function (self $perfil): void {
            if ($perfil->isDirty('rede_id')) {
                throw new NegocioException('A rede de um perfil de acesso não pode ser alterada.');
            }

            $perfil->garantirRegrasDeNome();
        });
    }

    protected function casts(): array
    {
        return [
            'rede_id' => 'integer',
            'limite_desconto' => 'float',
        ];
    }

    // ██████╗ ███████╗██╗      █████╗ ████████╗██╗ ██████╗ ███╗   ██╗███████╗
    // ██╔══██╗██╔════╝██║     ██╔══██╗╚══██╔══╝██║██╔═══██╗████╗  ██║██╔════╝
    // ██████╔╝█████╗  ██║     ███████║   ██║   ██║██║   ██║██╔██╗ ██║███████╗
    // ██╔══██╗██╔══╝  ██║     ██╔══██║   ██║   ██║██║   ██║██║╚██╗██║╚════██║
    // ██║  ██║███████╗███████╗██║  ██║   ██║   ██║╚██████╔╝██║ ╚████║███████║
    // ╚═╝  ╚═╝╚══════╝╚══════╝╚═╝  ╚═╝   ╚═╝   ╚═╝ ╚═════╝ ╚═╝  ╚═══╝╚══════╝

    /** @return BelongsTo<Rede, $this> */
    public function rede(): BelongsTo
    {
        return $this->belongsTo(Rede::class, 'rede_id');
    }

    // ███╗   ███╗███████╗████████╗██╗  ██╗ ██████╗ ██████╗ ███████╗
    // ████╗ ████║██╔════╝╚══██╔══╝██║  ██║██╔═══██╗██╔══██╗██╔════╝
    // ██╔████╔██║█████╗     ██║   ███████║██║   ██║██║  ██║███████╗
    // ██║╚██╔╝██║██╔══╝     ██║   ██╔══██║██║   ██║██║  ██║╚════██║
    // ██║ ╚═╝ ██║███████╗   ██║   ██║  ██║╚██████╔╝██████╔╝███████║
    // ╚═╝     ╚═╝╚══════╝   ╚═╝   ╚═╝  ╚═╝ ╚═════╝ ╚═════╝ ╚══════╝

    /**
     * O perfil da poder sobre desconto: quem o tem da desconto sem pedir a ninguem (limite) ou
     * aprova o dos outros (`desconto.aprovar`). Por isso so o Admin de sistema o atribui ou o
     * tira de alguem (spec 2026-12-22, secao 9).
     */
    public function temPoderSobreDesconto(): bool
    {
        return $this->temLimiteDeDesconto() || $this->aprovaDesconto();
    }

    public function temLimiteDeDesconto(): bool
    {
        return (float) $this->limite_desconto > 0;
    }

    /** Le a relacao (carregue `permissions` ao listar): a checagem do Spatie falha sem a permissao no catalogo. */
    public function aprovaDesconto(): bool
    {
        return $this->permissions->contains('name', self::APROVAR_DESCONTO);
    }

    /** O limite para a tela: "10%", "7,5%", "0%". */
    public function limiteDeDescontoTexto(): string
    {
        return Percentual::texto((float) $this->limite_desconto);
    }

    /** O perfil `$nome` da rede da ou aprova desconto? Nome que nao existe na rede: nao. */
    public static function temPoderSobreDescontoNaRede(int $redeId, string $nome): bool
    {
        return self::deTodasAsRedes()
            ->where('rede_id', $redeId)
            ->where('name', $nome)
            ->where('guard_name', self::GUARD)
            ->where(fn (Builder $q) => $q
                ->where('limite_desconto', '>', 0)
                ->orWhereHas('permissions', fn (Builder $p) => $p->where('name', self::APROVAR_DESCONTO)))
            ->exists();
    }

    /** O perfil de sistema, independente de quem esta logado. */
    public static function admin(): self
    {
        return self::deTodasAsRedes()
            ->whereNull('rede_id')
            ->where('name', self::ADMIN)
            ->where('guard_name', self::GUARD)
            ->firstOrFail();
    }

    /** O perfil `$nome` da rede informada, independente de quem esta logado. */
    public static function daRede(int $redeId, string $nome): self
    {
        return self::deTodasAsRedes()
            ->where('rede_id', $redeId)
            ->where('name', $nome)
            ->where('guard_name', self::GUARD)
            ->firstOrFail();
    }

    /**
     * O perfil que um usuario da rede informada pode receber: o Admin de sistema ou um
     * perfil da propria rede. Resolve pelo model (nunca pelo nome solto do Spatie) e confere
     * a posse antes de devolver.
     *
     * @throws NegocioException perfil inexistente ou de outra rede
     */
    public static function atribuivelNaRede(int $redeId, string $nome): self
    {
        try {
            $perfil = $nome === self::ADMIN ? self::admin() : self::daRede($redeId, $nome);
        } catch (ModelNotFoundException) {
            throw new NegocioException('Perfil de acesso inválido para esta rede.');
        }

        $doSistema = $perfil->rede_id === null && $perfil->name === self::ADMIN;

        if (! $doSistema && (int) $perfil->rede_id !== $redeId) {
            throw new NegocioException('Perfil de acesso inválido para esta rede.');
        }

        return $perfil;
    }

    /**
     * Mesmo contrato do Spatie, mas a duplicata e checada na rede de destino. O original
     * checa so (name, guard) pelo escopo de quem esta logado: com rede explicita (ou sem
     * login) acusaria o perfil homonimo de outra rede.
     *
     * @return static
     *
     * @throws RoleAlreadyExists
     */
    public static function create(array $attributes = [])
    {
        $attributes['guard_name'] ??= Guard::getDefaultName(static::class);
        $redeId = ($attributes['rede_id'] ?? null) ?: self::redePadraoPara((string) $attributes['name']);

        $existe = self::deTodasAsRedes()
            ->where('rede_id', $redeId)
            ->where('name', $attributes['name'])
            ->where('guard_name', $attributes['guard_name'])
            ->exists();

        if ($existe) {
            throw RoleAlreadyExists::create($attributes['name'], $attributes['guard_name']);
        }

        return static::query()->create($attributes);
    }

    /**
     * Ponto unico por onde o Spatie resolve perfil por NOME (findByName, findOrCreate,
     * assignRole('X'), syncRoles(['X'])). Sem usuario logado nao ha rede para desempatar:
     * a busca por nome fecha e so resolve o perfil de sistema (`Admin`, rede nula) — nem
     * perfil de rede, nem perfil sem rede de outro nome (sobra do backfill). O resto passa
     * por `daRede()`. Busca por id nao e afetada.
     *
     * @return RoleContract|Role|null
     */
    protected static function findByParam(array $params = []): ?RoleContract
    {
        if (isset($params['name']) && ! PerfilDaRedeScope::haUsuarioLogado()) {
            if ($params['name'] !== self::ADMIN) {
                return null;
            }

            return static::query()
                ->whereNull('rede_id')
                ->where($params)
                ->first();
        }

        return parent::findByParam($params);
    }

    /**
     * "admin" e reservado ao perfil de sistema em qualquer grafia que se leia assim na tela:
     * caixa, acento, espacos, caracteres invisiveis (largura zero, hifen suave), largura
     * total ou letra de outro alfabeto que vira "admin" em ASCII.
     */
    public static function nomeReservado(string $nome): bool
    {
        $compativel = \Normalizer::normalize($nome, \Normalizer::FORM_KC) ?: $nome;
        $semInvisiveis = preg_replace('/[\s\p{Z}\p{Cf}]+/u', '', $compativel) ?? $compativel;

        return mb_strtolower(Str::ascii($semInvisiveis)) === mb_strtolower(self::ADMIN);
    }

    /** @return Builder<static> */
    private static function deTodasAsRedes(): Builder
    {
        return static::query()->withoutGlobalScope(PerfilDaRedeScope::class);
    }

    /** O Admin nasce sem rede; os demais, na rede de quem esta logado (se houver). */
    private static function redePadraoPara(string $nome): ?int
    {
        return $nome === self::ADMIN ? null : PerfilDaRedeScope::redeDoUsuarioLogado();
    }

    /**
     * "admin" (qualquer grafia, ver `nomeReservado`) so existe como o perfil de sistema, e
     * o perfil sem rede (o Admin) nao se repete: o unique (rede_id, name, guard_name) nao
     * barra duplicata com rede nula.
     */
    private function garantirRegrasDeNome(): void
    {
        $nome = (string) $this->name;
        $sistema = $this->rede_id === null && $nome === self::ADMIN;

        if (! $sistema && self::nomeReservado($nome)) {
            throw new NegocioException('O nome "Admin" é reservado ao perfil de sistema.');
        }

        if ($this->rede_id !== null) {
            return;
        }

        $repetido = self::deTodasAsRedes()
            ->whereNull('rede_id')
            ->where('name', $this->name)
            ->where('guard_name', $this->guard_name)
            ->when($this->exists, fn (Builder $q) => $q->whereKeyNot($this->getKey()))
            ->exists();

        if ($repetido) {
            throw RoleAlreadyExists::create($this->name, $this->guard_name);
        }
    }
}
