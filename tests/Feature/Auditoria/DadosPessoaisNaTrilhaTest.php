<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Modules\Auditoria\DTOs\{LinhaAuditoria, Mudanca};
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auditoria\Narrador\Narrador;
use App\Modules\Cliente\Models\Cliente;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use App\Support\CamposForaDaTrilha;
use Carbon\CarbonImmutable;
use Database\Factories\{AgendamentoFactory, ClienteFactory, PagamentoFactory, ParcelaPagamentoFactory, ServicoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * Dado pessoal na trilha: CPF, data de nascimento e observacoes (texto livre) ficam MASCARADOS
 * — a linha diz que o campo mudou, mas guarda um marcador no lugar do valor. O relatorio, a
 * planilha e o PDF mostram "valor oculto", inclusive numa linha antiga gravada com o valor.
 */
class DadosPessoaisNaTrilhaTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    private const SP = 'America/Sao_Paulo';

    /** Numero ficticio (digito verificador invalido): nao e o CPF de ninguem. */
    private const CPF = '111.222.333-00';

    private const NASCIMENTO = '1990-04-12';

    private const OBSERVACAO = 'Prefere atendimento pela manha';

    /** @var array{rede: Rede, empresa: Empresa, usuario: Usuario} */
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00', self::SP)->utc());
        $this->a = $this->criarRedeAutenticada();
        $this->a['usuario']->forceFill(['nome' => 'Maria'])->saveQuietly();
    }

    private function linhaDe(Cliente $cliente, string $evento): Atividade
    {
        return Atividade::where('subject_type', $cliente->getMorphClass())
            ->where('subject_id', $cliente->id)
            ->where('event', $evento)
            ->latest('id')
            ->firstOrFail();
    }

    private function narrar(Atividade $atividade): LinhaAuditoria
    {
        return app(Narrador::class)->narrar(collect([$atividade]), (int) $this->a['rede']->id)->sole();
    }

    /** @return array<string, array{0: ?string, 1: ?string}> */
    private function mudancas(LinhaAuditoria $linha): array
    {
        return collect($linha->mudancas)->mapWithKeys(fn (Mudanca $m) => [$m->campo => [$m->antes, $m->depois]])->all();
    }

    private function assertSemOsValores(string $texto): void
    {
        foreach ([self::CPF, '11122233300', self::NASCIMENTO, '12/04/1990', self::OBSERVACAO] as $valor) {
            $this->assertStringNotContainsString($valor, $texto);
        }
    }

    public function test_criar_cliente_guarda_que_os_campos_existem_sem_os_valores(): void
    {
        $cliente = ClienteFactory::new()->create([
            'rede_id' => $this->a['rede']->id,
            'nome' => 'Ana',
            'cpf' => self::CPF,
            'data_nascimento' => self::NASCIMENTO,
            'observacoes' => self::OBSERVACAO,
        ]);

        $linha = $this->linhaDe($cliente, 'created');
        $atributos = $linha->properties['attributes'];
        $this->assertSame(CamposForaDaTrilha::VALOR_OCULTO, $atributos['cpf']);
        $this->assertSame(CamposForaDaTrilha::VALOR_OCULTO, $atributos['data_nascimento']);
        $this->assertSame(CamposForaDaTrilha::VALOR_OCULTO, $atributos['observacoes']);
        $this->assertSame('Ana', $atributos['nome']);
        $this->assertSemOsValores((string) DB::table('activity_log')->where('id', $linha->id)->value('properties'));

        $mudancas = $this->mudancas($this->narrar($linha));
        $this->assertSame([null, 'valor oculto'], $mudancas['CPF']);
        $this->assertSame([null, 'valor oculto'], $mudancas['Data de nascimento']);
        $this->assertSame([null, 'valor oculto'], $mudancas['Observações']);
    }

    public function test_campo_pessoal_vazio_continua_vazio(): void
    {
        $cliente = ClienteFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Ana', 'cpf' => null]);

        $this->assertNull($this->linhaDe($cliente, 'created')->properties['attributes']['cpf']);
    }

    public function test_mudar_so_o_cpf_ainda_gera_a_linha_que_cita_o_campo(): void
    {
        $cliente = ClienteFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Ana', 'cpf' => '987.654.321-11']);

        $cliente->update(['cpf' => self::CPF]);

        $linha = $this->linhaDe($cliente, 'updated');
        $this->assertSame(['cpf' => CamposForaDaTrilha::VALOR_OCULTO], $linha->properties['attributes']);
        $this->assertSame(['cpf' => CamposForaDaTrilha::VALOR_OCULTO], $linha->properties['old']);

        $narrada = $this->narrar($linha);
        $this->assertSame("Maria alterou o CPF do cliente 'Ana'", $narrada->frase);
        $this->assertSame(['CPF' => ['valor oculto', 'valor oculto']], $this->mudancas($narrada));
    }

    public function test_observacao_de_outros_models_tambem_fica_mascarada(): void
    {
        $ana = ClienteFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Ana']);
        $corte = ServicoFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Corte']);
        $agendamento = AgendamentoFactory::new()->create([
            'empresa_id' => $this->a['empresa']->id, 'cliente_id' => $ana->id, 'servico_id' => $corte->id,
            'atendente_id' => $this->a['usuario']->id, 'observacoes' => self::OBSERVACAO,
        ]);
        $parcela = ParcelaPagamentoFactory::new()->create([
            'pagamento_id' => PagamentoFactory::new()->create(['rede_id' => $this->a['rede']->id, 'empresa_id' => $this->a['empresa']->id])->id,
        ]);
        $parcela->update(['observacao' => self::OBSERVACAO]);

        foreach ([[$agendamento, 'created', 'observacoes'], [$parcela, 'updated', 'observacao']] as [$modelo, $evento, $campo]) {
            $linha = Atividade::where('subject_type', $modelo->getMorphClass())->where('subject_id', $modelo->getKey())
                ->where('event', $evento)->latest('id')->firstOrFail();

            $this->assertSame(CamposForaDaTrilha::VALOR_OCULTO, $linha->properties['attributes'][$campo], $modelo::class);
            $this->assertSemOsValores((string) DB::table('activity_log')->where('id', $linha->id)->value('properties'));
        }
    }

    /**
     * Linha gravada antes da mascara (a trilha e imutavel): o relatorio, a planilha e o PDF
     * mostram "valor oculto", nunca o valor guardado.
     */
    public function test_linha_antiga_com_o_valor_e_narrada_e_exportada_sem_ele(): void
    {
        $cliente = ClienteFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Ana']);
        DB::table('activity_log')->insert([
            'log_name' => 'alteracoes',
            'description' => 'updated',
            'event' => 'updated',
            'rede_id' => $this->a['rede']->id,
            'subject_type' => $cliente->getMorphClass(),
            'subject_id' => $cliente->id,
            'causer_type' => $this->a['usuario']->getMorphClass(),
            'causer_id' => $this->a['usuario']->id,
            'properties' => json_encode([
                'attributes' => ['cpf' => self::CPF, 'data_nascimento' => self::NASCIMENTO, 'observacoes' => self::OBSERVACAO],
                'old' => ['cpf' => null, 'data_nascimento' => null, 'observacoes' => 'Antes'],
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $antiga = $this->linhaDe($cliente, 'updated');

        $narrada = $this->narrar($antiga);
        $this->assertSame([
            'Data de nascimento' => [null, 'valor oculto'],
            'CPF' => [null, 'valor oculto'],
            'Observações' => ['valor oculto', 'valor oculto'],
        ], $this->mudancas($narrada));
        $this->assertSemOsValores($narrada->frase);

        $csv = $this->get(route('auditoria.exportar', ['de' => '2026-11-18', 'ate' => '2026-11-18', 'formato' => 'csv']))
            ->assertOk()
            ->streamedContent();
        $this->assertStringContainsString('valor oculto', $csv);
        $this->assertSemOsValores($csv);
    }
}
