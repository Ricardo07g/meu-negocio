<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\Auditoria\DTOs\{LinhaAuditoria, Mudanca};
use App\Modules\Auditoria\Enums\{CategoriaAuditoria, DescricaoAtividade};
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auditoria\Narrador\Narrador;
use App\Modules\Seguranca\Models\AutorizacaoDeComputador;
use App\Modules\Seguranca\Services\ComputadorAutorizado;
use App\Modules\Tenant\Models\Rede;
use App\Modules\Usuario\Models\Usuario;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Pedido e decisoes do computador autorizado na trilha (log `acessos`), com frase propria e na rede certa. */
class ComputadorAutorizadoNaTrilhaTest extends TestCase
{
    use RefreshDatabase;

    private Rede $rede;

    private Usuario $maria;

    private Usuario $joana;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-22 15:00:00', 'UTC'));
        $ctx = $this->criarRede('a');
        $ctx['rede']->forceFill(['computador_autorizado' => true])->save();
        $ctx['usuario']->forceFill(['nome' => 'Maria'])->saveQuietly();
        $joana = $this->criarUsuarioComum($ctx['rede'], $ctx['empresa']);
        $joana->forceFill(['nome' => 'Joana'])->saveQuietly();
        $this->rede = $ctx['rede'];
        $this->maria = $ctx['usuario']->fresh();
        $this->joana = $joana->fresh();
    }

    private function pedidoDaJoana(): AutorizacaoDeComputador
    {
        $this->actingAs($this->joana);
        $request = Request::create('/', 'GET', [], [ComputadorAutorizado::COOKIE => Str::random(40)], [], [
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
        ]);

        return app(ComputadorAutorizado::class)->pedir($this->joana, $request, 'Recepção');
    }

    private function narrar(DescricaoAtividade $descricao): LinhaAuditoria
    {
        $atividade = Atividade::withoutGlobalScopes()->where('description', $descricao->value)->sole();
        $this->assertSame(CategoriaAuditoria::Acessos->value, $atividade->log_name);
        $this->assertSame($this->rede->id, $atividade->rede_id);

        return app(Narrador::class)->narrar(collect([$atividade]), (int) $this->rede->id)->sole();
    }

    /** @return array<string, ?string> */
    private function depois(LinhaAuditoria $linha): array
    {
        return collect($linha->mudancas)->mapWithKeys(fn (Mudanca $m) => [$m->campo => $m->depois])->all();
    }

    public function test_pedido_e_narrado_com_o_computador(): void
    {
        $this->pedidoDaJoana();

        $linha = $this->narrar(DescricaoAtividade::PediuAutorizacaoDeComputador);
        $this->assertSame('Joana pediu autorização para usar um computador novo', $linha->frase);
        $this->assertSame(['Computador' => 'Recepção', 'Navegador' => 'Chrome no Windows'], $this->depois($linha));
    }

    public function test_aprovacao_e_narrada_com_quem_aprovou_e_ate_quando(): void
    {
        $pedido = $this->pedidoDaJoana();
        $this->actingAs($this->maria);
        app(ComputadorAutorizado::class)->aprovar($pedido, $this->maria);

        $linha = $this->narrar(DescricaoAtividade::AutorizouComputador);
        $this->assertSame('Maria autorizou um computador de Joana', $linha->frase);
        $this->assertSame('pelo Admin', $this->depois($linha)['Aprovado']);
        $this->assertSame('22/03/2027', $this->depois($linha)['Vale até']);
    }

    public function test_recusa_e_revogacao_sao_narradas(): void
    {
        $servico = app(ComputadorAutorizado::class);
        $recusado = $this->pedidoDaJoana();
        $this->actingAs($this->maria);
        $servico->recusar($recusado, $this->maria);
        $this->assertSame('Maria recusou um computador de Joana', $this->narrar(DescricaoAtividade::RecusouComputador)->frase);

        $aprovado = $this->pedidoDaJoana();
        $this->actingAs($this->maria);
        $servico->aprovar($aprovado, $this->maria);
        $servico->revogar($aprovado, $this->maria, Request::create('/'));
        $this->assertSame('Maria revogou um computador de Joana', $this->narrar(DescricaoAtividade::RevogouComputador)->frase);
    }
}
