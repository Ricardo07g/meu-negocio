<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Modules\Seguranca\Enums\{FormaDeAprovacao, SituacaoDaAutorizacao};
use App\Modules\Seguranca\Models\AutorizacaoDeComputador;
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Pedido pendente por padrao, na rede do usuario. `aprovada()` da 3 meses de prazo.
 *
 * @extends Factory<AutorizacaoDeComputador>
 */
class AutorizacaoDeComputadorFactory extends Factory
{
    protected $model = AutorizacaoDeComputador::class;

    public function definition(): array
    {
        return [
            'usuario_id' => UsuarioFactory::new(),
            'rede_id' => fn (array $atributos) => Usuario::withoutGlobalScopes()->findOrFail($atributos['usuario_id'])->rede_id,
            'computador_hash' => hash('sha256', Str::random(40)),
            'nome' => null,
            'navegador' => 'Chrome no Windows',
            'situacao' => SituacaoDaAutorizacao::Pendente,
            'pedida_em' => now(),
        ];
    }

    public function aprovada(?Usuario $por = null): static
    {
        return $this->state(fn () => [
            'situacao' => SituacaoDaAutorizacao::Aprovada,
            'decidida_em' => now(),
            'decidida_por_id' => $por?->id,
            'forma' => FormaDeAprovacao::Admin,
            'expira_em' => now()->addMonthsNoOverflow(3),
        ]);
    }

    /** Para o navegador cujo token e este (o hash e o que o banco guarda). */
    public function doToken(string $token): static
    {
        return $this->state(fn () => ['computador_hash' => hash('sha256', $token)]);
    }
}
