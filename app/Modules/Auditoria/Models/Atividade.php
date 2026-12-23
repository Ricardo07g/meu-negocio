<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Models;

use App\Modules\Auditoria\Builders\AtividadeBuilder;
use App\Modules\Auditoria\Exceptions\AtividadeImutavelException;
use App\Modules\Auditoria\Scopes\AtividadeDaRedeScope;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Database\Eloquent\{Builder, Model};
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Context;
use Spatie\Activitylog\Models\Activity;

/**
 * Um registro da trilha de auditoria (activity_log), com dono: a rede.
 *
 * Append-only: nasce com o tenant e a origem da acao e nunca mais muda. So a poda por
 * retencao (`activitylog:clean`, delete em massa sem eventos) remove registros.
 *
 * Tenant, no `creating`, nesta ordem (o primeiro que responder vence):
 *  1. o registro afetado (subject) — uma Rede e a propria rede; uma Empresa da a rede e a
 *     empresa; um Usuario so a rede (e rede-level); os demais, as colunas `rede_id`/`empresa_id` deles;
 *  2. o causer (so a rede);
 *  3. o usuario logado (so a rede);
 *  4. o Context da requisicao/job (`rede_id`, `empresa_id`).
 * A empresa so acompanha a rede resolvida: a do Context entra apenas se o Context for da
 * MESMA rede e o registro afetado nao for de nivel de rede (catalogo, rede, perfil, usuario
 * — esses nunca tem unidade). Nenhuma fonte = rede nula (a linha existe, mas nenhum usuario
 * logado a le).
 *
 * @property int|null $rede_id
 * @property int|null $empresa_id
 * @property string|null $ip
 * @property string|null $navegador
 * @property string|null $causer_nome
 * @property-read Rede|null $rede
 * @property-read Empresa|null $empresa
 */
class Atividade extends Activity
{
    private const TAMANHO_TEXTO = 255;

    /** Acao do sistema percebida durante a requisicao de alguem: nada dela entra na linha. */
    private bool $semOrigem = false;

    /** Rota do agendador HTTP (ADR-0016): requisicao do Cron Trigger, nao de uma pessoa. */
    private const ROTA_DO_AGENDADOR = 'cron.executar';

    /**
     * Tenant e origem sao do `creating` (atribuicao direta), nunca de atribuicao em massa: o
     * `Activity` do Spatie libera tudo (`$guarded = []`).
     *
     * @var list<string>
     */
    public $guarded = ['id', 'rede_id', 'empresa_id', 'ip', 'navegador', 'causer_nome'];

    protected static function booted(): void
    {
        static::addGlobalScope(new AtividadeDaRedeScope);

        static::creating(function (self $atividade): void {
            $atividade->preencherTenant();
            $atividade->preencherOrigem();
        });

        static::updating(fn () => throw AtividadeImutavelException::alteracao());
        static::deleting(fn () => throw AtividadeImutavelException::exclusao());
    }

    /** @param \Illuminate\Database\Query\Builder $query */
    public function newEloquentBuilder($query): AtividadeBuilder
    {
        return new AtividadeBuilder($query);
    }

    protected function casts(): array
    {
        return [
            'properties' => 'collection',
            'rede_id' => 'integer',
            'empresa_id' => 'integer',
        ];
    }

    /**
     * A linha nunca se perde por causa do texto que registra: um byte que nao e UTF-8 valido
     * (o SQLite aceita grava-lo no registro de origem) vira o caractere de substituicao, em
     * vez de o `json_encode` das propriedades falhar depois de a alteracao ja estar feita.
     */
    protected function getJsonCastFlags($key): int
    {
        $flags = (int) parent::getJsonCastFlags($key);

        return $key === 'properties' ? $flags | JSON_INVALID_UTF8_SUBSTITUTE : $flags;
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

    /** @return BelongsTo<Empresa, $this> */
    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class, 'empresa_id');
    }

    // ███╗   ███╗███████╗████████╗██╗  ██╗ ██████╗ ██████╗ ███████╗
    // ████╗ ████║██╔════╝╚══██╔══╝██║  ██║██╔═══██╗██╔══██╗██╔════╝
    // ██╔████╔██║█████╗     ██║   ███████║██║   ██║██║  ██║███████╗
    // ██║╚██╔╝██║██╔══╝     ██║   ██╔══██║██║   ██║██║  ██║╚════██║
    // ██║ ╚═╝ ██║███████╗   ██║   ██║  ██║╚██████╔╝██████╔╝███████║
    // ╚═╝     ╚═╝╚══════╝   ╚═╝   ╚═╝  ╚═╝ ╚═════╝ ╚═════╝ ╚══════╝

    /**
     * Para o que o sistema conclui sozinho e so e notado quando alguem abre uma pagina (um prazo que
     * venceu): ip, navegador e `request_id` seriam de quem nao fez nada, como no agendador.
     */
    public function semOrigem(): static
    {
        $this->semOrigem = true;

        return $this;
    }

    /**
     * Rede de seguranca do append-only: `saveQuietly()`/`withoutEvents()` pulam o evento
     * `updating`, mas nao este metodo.
     */
    protected function performUpdate(Builder $query): bool
    {
        throw AtividadeImutavelException::alteracao();
    }

    /** Idem para `deleteQuietly()`. A poda usa delete em massa e nao passa por aqui. */
    protected function performDeleteOnModel(): void
    {
        throw AtividadeImutavelException::exclusao();
    }

    /** Valor explicito vence, como no RedeTrait; a empresa so acompanha a rede resolvida. */
    private function preencherTenant(): void
    {
        [$rede, $empresa] = $this->tenantDoRegistroAfetado();

        $rede ??= self::inteiro($this->relacionado('causer')?->getAttributes()['rede_id'] ?? null);
        $rede ??= AtividadeDaRedeScope::redeDoUsuarioLogado();
        $rede ??= self::inteiro(Context::get('rede_id'));

        // Registro de nivel de rede (sem `empresa_id`: catalogo, rede, perfil — e o Usuario,
        // cujo `empresa_id` e so a preferencia de login) nao e de nenhuma unidade: a do
        // Context (a tela aberta) nao entra; so a que quem chama informar.
        $redeLevel = self::deNivelDeRede($this->relacionado('subject'));

        if (! $redeLevel && $empresa === null && $rede !== null && self::inteiro(Context::get('rede_id')) === $rede) {
            $empresa = self::inteiro(Context::get('empresa_id'));
        }

        if (! $this->rede_id) {
            $this->rede_id = $rede;
        }

        // Empresa explicita so vale se for da rede resolvida (query crua, sem o escopo de tenant).
        if ($this->empresa_id && ! Empresa::withoutGlobalScopes()
            ->whereKey($this->empresa_id)->where('rede_id', $this->rede_id)->exists()) {
            $this->empresa_id = null;
        }

        if (! $this->empresa_id && $this->rede_id !== null && $this->rede_id === $rede) {
            $this->empresa_id = $empresa;
        }
    }

    /** @return array{0: int|null, 1: int|null} [rede, empresa] */
    private function tenantDoRegistroAfetado(): array
    {
        $sujeito = $this->relacionado('subject');

        if ($sujeito === null) {
            return [null, null];
        }

        if ($sujeito instanceof Rede) {
            return [self::inteiro($sujeito->getKey()), null];
        }

        $atributos = $sujeito->getAttributes();
        $rede = self::inteiro($atributos['rede_id'] ?? null);

        if ($rede === null) {
            return [null, null];
        }

        if ($sujeito instanceof Usuario) {
            return [$rede, null];
        }

        $empresa = $sujeito instanceof Empresa ? $sujeito->getKey() : ($atributos['empresa_id'] ?? null);

        return [$rede, self::inteiro($empresa)];
    }

    /** Registro afetado sem unidade: Rede, Usuario ou um model sem a coluna `empresa_id`. */
    private static function deNivelDeRede(?Model $sujeito): bool
    {
        return $sujeito instanceof Rede
            || $sujeito instanceof Usuario
            || ($sujeito !== null && ! $sujeito instanceof Empresa && ! array_key_exists('empresa_id', $sujeito->getAttributes()));
    }

    /**
     * Origem da acao: ip e navegador so de uma requisicao HTTP de verdade; o nome do causer
     * como foto do momento; o `request_id` do Context (tambem em jobs despachados por ela).
     *
     * Quem fez sendo de OUTRA rede que a da linha, nada da requisicao dele entra (nome, ip,
     * navegador, request_id): a linha fica so com o id ("Usuario #id"). Sem quem fez
     * (tentativa de entrada), a origem e a de quem tentou e fica.
     */
    private function preencherOrigem(): void
    {
        if ($this->semOrigem) {
            $this->ip = $this->navegador = null;

            return;
        }

        $causer = $this->relacionado('causer');

        if ($causer !== null && ! $this->causerDaMesmaRede($causer)) {
            $this->ip = $this->navegador = $this->causer_nome = null;

            return;
        }

        $requisicao = self::requisicaoHttp();

        if ($requisicao !== null) {
            $this->ip ??= $requisicao->ip();
            $this->navegador ??= self::texto($requisicao->userAgent());
        }

        $this->causer_nome ??= self::texto($causer?->getAttributes()['nome'] ?? null);

        $requestId = Context::get('request_id');

        if (is_string($requestId) && $requestId !== '') {
            $propriedades = $this->properties instanceof Collection ? $this->properties : new Collection;

            if (! $propriedades->has('request_id')) {
                $this->properties = $propriedades->put('request_id', $requestId);
            }
        }
    }

    private function causerDaMesmaRede(Model $causer): bool
    {
        $rede = self::inteiro($causer->getAttributes()['rede_id'] ?? null);

        return $rede !== null && $rede === $this->rede_id;
    }

    /**
     * A relacao so vale com tipo e id preenchidos: `causedByAnonymous()` zera as colunas mas
     * deixa carregado o usuario que o logger associou antes.
     */
    private function relacionado(string $relacao): ?Model
    {
        if ($this->getAttribute("{$relacao}_type") === null || $this->getAttribute("{$relacao}_id") === null) {
            return null;
        }

        $modelo = $this->getRelationValue($relacao);

        return $modelo instanceof Model ? $modelo : null;
    }

    /**
     * O request so conta quando o roteador o esta atendendo. No console (e no worker da
     * fila) o Laravel instala um Request sintetico — 127.0.0.1, navegador "Symfony" — que
     * nao e de ninguem e nao pode ir para a trilha. O agendador HTTP tambem nao: as tarefas
     * rodam dentro da requisicao do Cron Trigger, e a origem seria a do Worker.
     */
    private static function requisicaoHttp(): ?Request
    {
        if (! app()->bound('request')) {
            return null;
        }

        $requisicao = app('request');

        if ($requisicao->route() === null || $requisicao->routeIs(self::ROTA_DO_AGENDADOR)) {
            return null;
        }

        return $requisicao;
    }

    private static function texto(mixed $valor): ?string
    {
        return is_string($valor) && $valor !== '' ? mb_substr($valor, 0, self::TAMANHO_TEXTO) : null;
    }

    private static function inteiro(mixed $valor): ?int
    {
        return is_numeric($valor) && (int) $valor > 0 ? (int) $valor : null;
    }
}
