<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Modules\Auditoria\DTOs\FiltrosAuditoria;
use App\Modules\Auditoria\Enums\TipoPontoDeAtencao;
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auditoria\Services\AuditoriaService;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Facades\LogBatch;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * A auditoria por periodo: pagina, totais e a coluna Resumo (escopo = periodo + unidade).
 */
class ResumoDoPeriodoTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    private const SP = 'America/Sao_Paulo';

    /** @var array{rede: Rede, empresa: Empresa, usuario: Usuario} */
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-19 15:00:00', self::SP)->utc());
        $this->a = $this->criarRedeAutenticada();
    }

    private function servico(): AuditoriaService
    {
        return app(AuditoriaService::class);
    }

    private function registrar(string $momentoSp, Model $sujeito, ?Usuario $quem, string $descricao, ?string $evento = null): Atividade
    {
        $logger = activity('alteracoes')
            ->performedOn($sujeito)
            ->createdAt(CarbonImmutable::parse($momentoSp, self::SP)->utc());

        $quem !== null ? $logger->causedBy($quem) : $logger->causedByAnonymous();

        if ($evento !== null) {
            $logger->event($evento);
        }

        return $logger->log($descricao);
    }

    /** @return list<string> */
    private function descricoes(string $de, string $ate, ?FiltrosAuditoria $filtros = null, ?Rede $rede = null): array
    {
        return collect($this->servico()->paginaDoPeriodo($rede ?? $this->a['rede'], $de, $ate, $filtros ?? new FiltrosAuditoria)->items())
            ->pluck('description')->all();
    }

    public function test_periodo_traz_os_dois_dias_locais_e_nada_de_fora(): void
    {
        $s = $this->a['empresa'];
        $u = $this->a['usuario'];
        $this->registrar('2026-12-09 23:59', $s, $u, 'antes');
        $this->registrar('2026-12-10 00:00', $s, $u, 'primeiro dia');
        $this->registrar('2026-12-11 23:30', $s, $u, 'ultimo dia 23h30');
        $this->registrar('2026-12-12 00:00', $s, $u, 'depois');

        $this->assertSame(['ultimo dia 23h30', 'primeiro dia'], $this->descricoes('2026-12-10', '2026-12-11'));
    }

    public function test_ponto_filtra_so_o_tipo_escolhido(): void
    {
        $s = $this->a['empresa'];
        $u = $this->a['usuario'];
        $this->registrar('2026-12-10 10:00', $s, $u, 'excluiu', 'deleted');
        $this->registrar('2026-12-10 11:00', $s, $u, 'editou', 'updated');

        $filtros = new FiltrosAuditoria(ponto: TipoPontoDeAtencao::Exclusao);

        $this->assertSame(['excluiu'], $this->descricoes('2026-12-10', '2026-12-10', $filtros));
    }

    public function test_so_atencao_traz_apenas_linhas_com_algum_ponto(): void
    {
        $s = $this->a['empresa'];
        $u = $this->a['usuario'];
        $this->registrar('2026-12-10 10:00', $s, $u, 'excluiu', 'deleted');
        $this->registrar('2026-12-10 11:00', $s, $u, 'editou', 'updated');

        $this->assertSame(['excluiu'], $this->descricoes('2026-12-10', '2026-12-10', new FiltrosAuditoria(soAtencao: true)));
    }

    public function test_ponto_e_atencao_entram_nos_parametros_da_url(): void
    {
        $filtros = new FiltrosAuditoria(ponto: TipoPontoDeAtencao::Exclusao, soAtencao: true);

        $this->assertSame(['ponto' => 'exclusao', 'atencao' => 1], $filtros->parametros());
        $this->assertTrue($filtros->algum());
        $this->assertSame([], (new FiltrosAuditoria(pessoa: 5, ponto: TipoPontoDeAtencao::Exclusao))->escopo()->parametros());
    }

    public function test_totais_contam_linhas_e_operacoes(): void
    {
        $s = $this->a['empresa'];
        $u = $this->a['usuario'];

        LogBatch::startBatch();
        $this->registrar('2026-12-10 10:00', $s, $u, 'lote 1');
        $this->registrar('2026-12-10 10:00', $s, $u, 'lote 2');
        LogBatch::endBatch();
        $this->registrar('2026-12-11 10:00', $s, $u, 'sozinha');

        $this->assertSame(
            ['atividades' => 3, 'operacoes' => 2],
            $this->servico()->totais($this->a['rede'], '2026-12-10', '2026-12-11', new FiltrosAuditoria),
        );
    }

    public function test_resumo_conta_operacoes_e_atencao_por_pessoa_e_por_tipo(): void
    {
        $s = $this->a['empresa'];
        $ana = $this->a['usuario'];
        $bia = $this->criarUsuarioComum($this->a['rede'], $s, 'Bia');

        LogBatch::startBatch();
        $this->registrar('2026-12-10 10:00', $s, $ana, 'a1');
        $this->registrar('2026-12-10 10:00', $s, $ana, 'a2');
        LogBatch::endBatch();
        $this->registrar('2026-12-11 10:00', $s, $ana, 'excluiu', 'deleted');
        $this->registrar('2026-12-11 11:00', $s, $bia, 'b1');

        $resumo = $this->servico()->resumoDoPeriodo($this->a['rede'], '2026-12-10', '2026-12-11', new FiltrosAuditoria);

        $ana = $resumo->porPessoa->firstWhere('id', $this->a['usuario']->id);
        $this->assertSame(['atividades' => 3, 'operacoes' => 2, 'atencao' => 1], [
            'atividades' => $ana['atividades'], 'operacoes' => $ana['operacoes'], 'atencao' => $ana['atencao'],
        ]);
        $this->assertSame(0, $resumo->porPessoa->firstWhere('id', $bia->id)['atencao']);
        $this->assertSame($this->a['usuario']->id, $resumo->porPessoa->first()['id'], 'mais operacoes primeiro');
        $this->assertSame(1, $resumo->totalPontos);
        $this->assertSame(1, $resumo->pontosPorTipo[TipoPontoDeAtencao::Exclusao->value]);
    }

    public function test_resumo_ignora_pessoa_e_ponto_mas_respeita_a_unidade(): void
    {
        $matriz = $this->a['empresa'];
        $filial = $this->criarEmpresaExtra($this->a['rede']->id, 'Filial');
        $ana = $this->a['usuario'];
        $bia = $this->criarUsuarioComum($this->a['rede'], $matriz, 'Bia');

        $this->registrar('2026-12-10 10:00', $matriz, $ana, 'da ana', 'deleted');
        $this->registrar('2026-12-10 11:00', $matriz, $bia, 'da bia');
        $this->registrar('2026-12-10 12:00', $filial, $bia, 'da bia na filial');

        $filtros = new FiltrosAuditoria(pessoa: $ana->id, unidade: $matriz->id, ponto: TipoPontoDeAtencao::Exclusao, soAtencao: true);
        $resumo = $this->servico()->resumoDoPeriodo($this->a['rede'], '2026-12-10', '2026-12-10', $filtros);

        $this->assertEqualsCanonicalizing([$ana->id, $bia->id], $resumo->porPessoa->pluck('id')->all());
        $this->assertSame(1, $resumo->porPessoa->firstWhere('id', $bia->id)['operacoes'], 'a atividade da filial fica de fora');
    }

    public function test_outra_rede_nao_aparece_na_pagina_nos_totais_nem_no_resumo(): void
    {
        $b = $this->criarRede('b');
        $this->registrar('2026-12-10 10:00', $this->a['empresa'], $this->a['usuario'], 'da rede A');
        // A trilha da rede B nasce de uma requisicao da rede B (o escopo de rede do model).
        $this->actingAs($b['usuario']);
        $this->registrar('2026-12-10 10:30', $b['empresa'], $b['usuario'], 'da rede B', 'deleted');
        $this->actingAs($this->a['usuario']);

        // Sem usuario logado (console, fila, cron) o escopo do model nao filtra nada: so o
        // filtro explicito do servico separa as redes.
        auth()->logout();
        $this->assertNull(auth()->user());

        $filtros = new FiltrosAuditoria;
        $this->assertSame(['da rede A'], $this->descricoes('2026-12-10', '2026-12-10'));
        $this->assertSame(['da rede B'], $this->descricoes('2026-12-10', '2026-12-10', null, $b['rede']));

        $this->assertSame(1, $this->servico()->totais($this->a['rede'], '2026-12-10', '2026-12-10', $filtros)['atividades']);
        $this->assertSame(1, $this->servico()->totais($b['rede'], '2026-12-10', '2026-12-10', $filtros)['atividades']);

        $resumo = $this->servico()->resumoDoPeriodo($this->a['rede'], '2026-12-10', '2026-12-10', $filtros);
        $this->assertSame([$this->a['usuario']->id], $resumo->porPessoa->pluck('id')->all());
        $this->assertSame(0, $resumo->totalPontos);
        $this->assertSame(0, $resumo->pontosPorTipo[TipoPontoDeAtencao::Exclusao->value]);

        $daB = $this->servico()->resumoDoPeriodo($b['rede'], '2026-12-10', '2026-12-10', $filtros);
        $this->assertSame([$b['usuario']->id], $daB->porPessoa->pluck('id')->all());
        $this->assertSame(1, $daB->totalPontos);
        $this->assertSame(1, $daB->pontosPorTipo[TipoPontoDeAtencao::Exclusao->value]);
    }

    public function test_pessoas_ordenam_por_operacoes_e_nao_por_atividades(): void
    {
        $s = $this->a['empresa'];
        $ana = $this->a['usuario'];
        $bia = $this->criarUsuarioComum($this->a['rede'], $s, 'Bia');

        // Ana: 4 linhas numa operacao so. Bia: 2 linhas em 2 operacoes.
        LogBatch::startBatch();
        foreach (range(1, 4) as $n) {
            $this->registrar('2026-12-10 10:00', $s, $ana, "ana {$n}");
        }
        LogBatch::endBatch();
        $this->registrar('2026-12-10 11:00', $s, $bia, 'bia 1');
        $this->registrar('2026-12-10 12:00', $s, $bia, 'bia 2');

        $resumo = $this->servico()->resumoDoPeriodo($this->a['rede'], '2026-12-10', '2026-12-10', new FiltrosAuditoria);

        $this->assertSame([$bia->id, $ana->id], $resumo->porPessoa->pluck('id')->all());
        $this->assertSame([2, 1], $resumo->porPessoa->pluck('operacoes')->all());
        $this->assertSame([2, 4], $resumo->porPessoa->pluck('atividades')->all());
    }

    public function test_ponto_invalido_e_422_em_json(): void
    {
        $this->getJson(route('auditoria.index', ['ponto' => 'xyz']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['ponto' => 'Ponto de atenção inválido.']);
    }

    public function test_atencao_so_aceita_1(): void
    {
        $this->getJson(route('auditoria.index', ['atencao' => '2']))->assertStatus(422)->assertJsonValidationErrors(['atencao']);
        $this->getJson(route('auditoria.index', ['atencao' => '1']))->assertOk();
    }
}
