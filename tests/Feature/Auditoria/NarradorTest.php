<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Enums\{FormatoExportacao, StatusAgendamento};
use App\Enums\{StatusVendaProduto, TipoMovimentoEstoque};
use App\Enums\TipoFormaPagamento;
use App\Modules\Auditoria\DTOs\{FiltrosAuditoria, LinhaAuditoria, Mudanca};
use App\Modules\Auditoria\Enums\{CategoriaAuditoria, DescricaoAtividade, ModuloAuditoria, TipoAtor, TipoPontoDeAtencao};
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auditoria\Narrador\Descritores\Generico;
use App\Modules\Auditoria\Narrador\Narrador;
use App\Modules\Auditoria\Services\{AuditoriaService, ExportacaoAuditoriaService};
use App\Modules\Auth\Services\DoisFatoresService;
use App\Modules\Caixa\Services\CaixaService;
use App\Modules\Conta\Models\{Conta, Exportacao};
use App\Modules\Conta\Services\ExportacaoService;
use App\Modules\Estoque\Models\MovimentoEstoque;
use App\Modules\PerfilAcesso\Services\PerfilAcessoService;
use App\Modules\Tenant\Models\{Empresa, HorarioAtendimento, Plano, Rede};
use App\Modules\Usuario\DTOs\UsuarioData;
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Usuario\Services\UsuarioService;
use App\Modules\Venda\Models\VendaProduto;
use Carbon\CarbonImmutable;
use Database\Factories\{AgendamentoFactory, BaixaPagamentoFactory, ClienteFactory, DespesaFactory, PagamentoFactory, ParcelaPagamentoFactory, ServicoFactory};
use Database\Factories\ProdutoFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{Bus, DB};
use Spatie\Activitylog\Facades\LogBatch;
use Tests\Concerns\{CriaTenant, DoisFatores};
use Tests\TestCase;

/**
 * O Narrador transforma as linhas cruas da trilha em frases que o dono le: quem, o que, em
 * qual registro e quanto — com campos rotulados, valores formatados e nomes buscados em
 * lote, sempre dentro da rede.
 */
class NarradorTest extends TestCase
{
    use CriaTenant;
    use DoisFatores;
    use RefreshDatabase;

    private const SP = 'America/Sao_Paulo';

    /** @var array{rede: Rede, empresa: Empresa, usuario: Usuario} */
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo($this->emSaoPaulo('2026-11-18 10:00:00'));
        $this->a = $this->criarRedeAutenticada();
        $this->a['usuario']->forceFill(['nome' => 'Maria'])->saveQuietly();
        $this->a['empresa']->forceFill(['nome' => 'Matriz Centro'])->saveQuietly();
    }

    // ── Apoio ─────────────────────────────────────────────────────────────

    /**
     * Um momento de Sao Paulo como instante UTC. Com o relogio de teste num fuso diferente do
     * app, o Carbon le as datas do banco nesse fuso (so em teste) — por isso sempre em UTC.
     */
    private function emSaoPaulo(string $momento): CarbonImmutable
    {
        return CarbonImmutable::parse($momento, self::SP)->utc();
    }

    /** @return Collection<int, LinhaAuditoria> todas as linhas da rede, mais recentes primeiro */
    private function narrar(?Rede $rede = null, int $depoisDe = 0): Collection
    {
        $rede ??= $this->a['rede'];
        $atividades = Atividade::withoutGlobalScopes()->where('rede_id', $rede->id)
            ->where('id', '>', $depoisDe)->orderByDesc('created_at')->orderByDesc('id')->get();

        return app(Narrador::class)->narrar($atividades, (int) $rede->id);
    }

    /** A ultima atividade gravada, narrada sozinha. */
    private function ultimaLinha(): LinhaAuditoria
    {
        $ultima = Atividade::withoutGlobalScopes()->where('rede_id', $this->a['rede']->id)->latest('id')->firstOrFail();

        return app(Narrador::class)->narrar(collect([$ultima]), (int) $this->a['rede']->id)->sole();
    }

    private function marca(): int
    {
        return (int) Atividade::withoutGlobalScopes()->max('id');
    }

    private function gravar(string $log, ?Model $sujeito, ?Usuario $causer, string $descricao, array $propriedades = []): Atividade
    {
        $logger = activity($log)->withProperties($propriedades);
        if ($sujeito !== null) {
            $logger->performedOn($sujeito);
        }
        $causer !== null ? $logger->causedBy($causer) : $logger->causedByAnonymous();

        return $logger->log($descricao);
    }

    private function pessoaDaRede(string $nome): Usuario
    {
        $pessoa = $this->criarUsuarioComum($this->a['rede'], $this->a['empresa'], 'Recepcao');
        $pessoa->forceFill(['nome' => $nome])->saveQuietly();

        return $pessoa->fresh();
    }

    /** @return array<string, array{0: ?string, 1: ?string}> rotulo => [antes, depois] */
    private function mudancas(LinhaAuditoria $linha): array
    {
        return collect($linha->mudancas)->mapWithKeys(fn (Mudanca $m) => [$m->campo => [$m->antes, $m->depois]])->all();
    }

    // ── Criou / alterou / excluiu ─────────────────────────────────────────

    public function test_criar_uma_venda_vira_frase_com_o_numero_o_cliente_e_o_valor(): void
    {
        $ana = ClienteFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Ana']);

        $venda = VendaProduto::create([
            'cliente_id' => $ana->id, 'usuario_id' => $this->a['usuario']->id, 'data' => '2026-11-18',
            'subtotal' => 150, 'valor_total' => 150, 'status' => StatusVendaProduto::Ativa,
        ]);

        $linha = $this->ultimaLinha();
        $this->assertSame("Maria registrou a venda #{$venda->id} de Ana — R$ 150,00", $linha->frase);
        $this->assertSame('Maria', $linha->pessoa);
        $this->assertSame($this->a['usuario']->id, $linha->pessoaId);
        $this->assertSame(ModuloAuditoria::Vendas, $linha->modulo);
        $this->assertSame('Venda', $linha->entidade);
        $this->assertSame('Matriz Centro', $linha->unidade);
        $this->assertSame(CategoriaAuditoria::Alteracoes, $linha->categoria);
        $this->assertSame('10:00', $linha->hora);
    }

    public function test_alterar_um_campo_mostra_o_valor_de_antes_e_o_de_depois(): void
    {
        $servico = ServicoFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Corte', 'valor' => 50]);
        $this->actingAs($this->pessoaDaRede('Ana'));

        $servico->update(['valor' => 60]);

        $linha = $this->ultimaLinha();
        $this->assertSame("Ana alterou o preço do serviço 'Corte' de R$ 50,00 para R$ 60,00", $linha->frase);
        $this->assertSame(['Preço' => ['R$ 50,00', 'R$ 60,00']], $this->mudancas($linha));
    }

    public function test_alterar_varios_campos_cita_os_rotulos_e_detalha_cada_um(): void
    {
        $cliente = ClienteFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Ana', 'telefone' => '11999990000']);

        $cliente->update(['nome' => 'Ana Souza', 'telefone' => '11888880000']);

        $linha = $this->ultimaLinha();
        $this->assertSame("Maria alterou o cliente 'Ana Souza' (nome e telefone)", $linha->frase);
        $this->assertSame(['Nome' => ['Ana', 'Ana Souza'], 'Telefone' => ['11999990000', '11888880000']], $this->mudancas($linha));
    }

    public function test_excluir_vira_frase_com_o_nome_e_o_valor_do_registro(): void
    {
        $despesa = DespesaFactory::new()->create(['empresa_id' => $this->a['empresa']->id, 'nome' => 'Aluguel', 'valor_total' => 2000]);
        $this->actingAs($this->pessoaDaRede('João'));

        $despesa->delete();

        $linha = $this->ultimaLinha();
        $this->assertSame("João excluiu a despesa 'Aluguel' (R$ 2.000,00)", $linha->frase);
        $this->assertSame([TipoPontoDeAtencao::Exclusao], $linha->tiposDeAtencao);
        $this->assertTrue($linha->pontoDeAtencao());
        $this->assertSame(['R$ 2.000,00', null], $this->mudancas($linha)['Valor total']);
    }

    public function test_mudanca_de_status_vira_o_verbo_da_acao(): void
    {
        $ana = ClienteFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Ana']);
        $corte = ServicoFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Corte']);
        $agendamento = AgendamentoFactory::new()->create([
            'empresa_id' => $this->a['empresa']->id, 'cliente_id' => $ana->id, 'servico_id' => $corte->id,
            'atendente_id' => $this->a['usuario']->id, 'inicio' => '2026-11-20 14:00:00', 'fim' => '2026-11-20 15:00:00',
        ]);

        $agendamento->fresh()->update(['status' => StatusAgendamento::Cancelado]);

        $linha = $this->ultimaLinha();
        $this->assertSame('Maria cancelou o agendamento de Ana (Corte, 20/11/2026 14:00)', $linha->frase);
        $this->assertSame(['Situação' => ['Agendado', 'Cancelado']], $this->mudancas($linha));
        $this->assertSame([TipoPontoDeAtencao::Cancelamento], $linha->tiposDeAtencao);
    }

    public function test_atividade_rotineira_nao_e_ponto_de_atencao(): void
    {
        ClienteFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Ana']);

        $linha = $this->ultimaLinha();
        $this->assertSame("Maria cadastrou o cliente 'Ana'", $linha->frase);
        $this->assertSame([], $linha->tiposDeAtencao);
        $this->assertFalse($linha->pontoDeAtencao());
    }

    // ── Formatacao ────────────────────────────────────────────────────────

    public function test_enum_dinheiro_data_booleano_e_referencia_saem_formatados(): void
    {
        $ana = ClienteFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Ana']);
        $corte = ServicoFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Corte']);

        AgendamentoFactory::new()->create([
            'empresa_id' => $this->a['empresa']->id, 'cliente_id' => $ana->id, 'servico_id' => $corte->id,
            'atendente_id' => $this->a['usuario']->id, 'inicio' => '2026-11-20 14:00:00', 'fim' => '2026-11-20 15:00:00',
            'fora_expediente' => true,
        ]);

        $mudancas = $this->mudancas($this->ultimaLinha());
        $this->assertSame([null, 'Ana'], $mudancas['Cliente']);
        $this->assertSame([null, 'Corte'], $mudancas['Serviço']);
        $this->assertSame([null, 'Maria'], $mudancas['Atendente']);
        $this->assertSame([null, 'Agendado'], $mudancas['Situação']);
        $this->assertSame([null, '20/11/2026 14:00'], $mudancas['Início'], 'horario marcado: sem troca de fuso');
        $this->assertSame([null, 'Sim'], $mudancas['Encaixe fora do expediente']);
        $this->assertArrayNotHasKey('Rede', $mudancas);
        $this->assertArrayNotHasKey('Id', $mudancas);
    }

    /** ADR-0039: o que a venda guarda sobre o desconto sai legivel na trilha, com o nome de quem vendeu. */
    public function test_tabela_vendedor_e_limite_da_venda_saem_legiveis_na_trilha(): void
    {
        $carla = $this->pessoaDaRede('Carla');

        PagamentoFactory::new()->create([
            'empresa_id' => $this->a['empresa']->id, 'valor_total' => 190,
            'valor_tabela' => 200, 'vendedor_id' => $carla->id, 'limite_desconto_vendedor' => 7.5,
        ]);

        $mudancas = $this->mudancas($this->ultimaLinha());
        $this->assertSame([null, 'R$ 200,00'], $mudancas['Preço de tabela']);
        $this->assertSame([null, 'Carla'], $mudancas['Quem vendeu']);
        $this->assertSame([null, '7,5%'], $mudancas['Limite de desconto de quem vendeu'], 'mesmo formato do perfil e do detalhe');
        $this->assertArrayNotHasKey('Vendedor id', $mudancas);
    }

    public function test_data_sem_hora_e_instante_em_utc_sao_lidos_no_dia_e_na_hora_de_sao_paulo(): void
    {
        $despesa = DespesaFactory::new()->create(['empresa_id' => $this->a['empresa']->id, 'data_emissao' => '2026-11-18']);
        $despesa->update(['data_emissao' => '2026-11-01', 'valor_total' => 1234.5]);
        $this->assertSame(['18/11/2026', '01/11/2026'], $this->mudancas($this->ultimaLinha())['Data de emissão']);
        $this->assertSame('R$ 1.234,50', $this->mudancas($this->ultimaLinha())['Valor total'][1]);

        $service = app(CaixaService::class);
        $caixa = $service->abrir(100.00, '2026-11-18');
        $this->travelTo($this->emSaoPaulo('2026-11-18 22:30:00')); // ja e dia 19 em UTC
        $service->fechar($caixa, 100.00);

        $linha = $this->ultimaLinha();
        $this->assertSame([null, '18/11/2026 22:30'], $this->mudancas($linha)['Horário do fechamento']);
        $this->assertSame('22:30', $linha->hora);
        $this->assertSame('Maria fechou o caixa de 18/11/2026 — R$ 100,00', $linha->frase);
    }

    /** Rotulo sem artigo nao cabe em "alterou X do ...": vira "o campo «X»". */
    public function test_um_campo_com_rotulo_sem_artigo_le_naturalmente(): void
    {
        $joana = $this->pessoaDaRede('Joana');
        $joana->fresh()->update(['atende' => false]);
        $this->assertSame("Maria alterou o campo «Atende clientes» do usuário 'Joana' de Sim para Não", $this->ultimaLinha()->frase);

        $forma = $this->formaPagamento($this->a['rede'], TipoFormaPagamento::CartaoCredito);
        $forma->fresh()->update(['permite_parcelas' => false]);
        $this->assertSame("Maria alterou o campo «Permite parcelar» da forma de pagamento '{$forma->nome}' de Sim para Não", $this->ultimaLinha()->frase);

        $caixa = app(CaixaService::class)->abrir(100.00, '2026-11-18');
        $caixa->fresh()->update(['fechado_por' => $joana->id]);
        $this->assertSame('Maria alterou o responsável pelo fechamento do caixa de 18/11/2026 de (vazio) para Joana', $this->ultimaLinha()->frase);
    }

    public function test_percentual_dia_da_semana_e_plano_saem_legiveis(): void
    {
        $forma = $this->formaPagamento($this->a['rede'], TipoFormaPagamento::CartaoCredito);
        $forma->fresh()->update(['taxa_percentual' => 2.5]);
        $this->assertSame("Maria alterou a taxa da forma de pagamento '{$forma->nome}' de "
            .number_format((float) $forma->taxa_percentual, 2, ',', '.').'% para 2,50%', $this->ultimaLinha()->frase);

        HorarioAtendimento::create(['dia_semana' => 1, 'hora_inicio' => '08:00', 'hora_fim' => '18:00', 'ativo' => true]);
        $linha = $this->ultimaLinha();
        $this->assertSame('Maria criou o horário de atendimento de Segunda', $linha->frase);
        $this->assertSame([null, 'Segunda'], $this->mudancas($linha)['Dia da semana']);

        // O plano e catalogo do sistema (sem rede): o nome aparece mesmo sem filtro de rede.
        $this->a['empresa']->fresh()->update(['plano_id' => Plano::where('slug', Plano::GRATIS)->value('id')]);
        $this->assertSame("Maria alterou o plano da unidade 'Matriz Centro' de Pro para Grátis", $this->ultimaLinha()->frase);
    }

    /**
     * Defesa em profundidade: mesmo que um segredo chegue as propriedades (linha antiga,
     * registro manual descuidado), o detalhe nunca o mostra — a lista e a mesma do RegistraAtividade.
     */
    public function test_segredo_que_chegue_a_trilha_nunca_e_mostrado(): void
    {
        $joana = $this->pessoaDaRede('Joana');
        activity('alteracoes')->performedOn($joana)->causedBy($this->a['usuario'])->event('updated')
            ->withProperties([
                'attributes' => [
                    'nome' => 'Joana Lima', 'password' => 'hash-novo', 'remember_token' => 'token-novo',
                    'two_factor_secret' => 'segredo-novo', 'two_factor_recovery_codes' => ['codigo-novo'],
                ],
                'old' => ['nome' => 'Joana', 'password' => 'hash-velho', 'two_factor_secret' => 'segredo-velho'],
            ])
            ->log('updated');

        $linha = $this->ultimaLinha();
        $this->assertSame(['Nome' => ['Joana', 'Joana Lima']], $this->mudancas($linha));
        $tudo = $linha->frase.json_encode($linha->mudancas);
        foreach (['hash', 'token', 'segredo', 'codigo-novo', 'Password', 'Two factor'] as $proibido) {
            $this->assertStringNotContainsString($proibido, $tudo);
        }
    }

    /** Coluna nova que ninguem rotulou ainda: fora da frase, no detalhe com o nome humanizado. */
    public function test_campo_sem_rotulo_fica_fora_da_frase_mas_aparece_humanizado_no_detalhe(): void
    {
        $servico = ServicoFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Corte']);

        activity('alteracoes')->performedOn($servico)->causedBy($this->a['usuario'])->event('updated')
            ->withProperties(['attributes' => ['tempo_de_preparo' => 15], 'old' => ['tempo_de_preparo' => null]])
            ->log('updated');

        $linha = $this->ultimaLinha();
        $this->assertSame("Maria alterou o serviço 'Corte'", $linha->frase);
        $this->assertSame(['Tempo de preparo' => [null, '15']], $this->mudancas($linha));
    }

    // ── Referencias: em lote e sempre dentro da rede ──────────────────────

    public function test_referencia_a_registro_excluido_ainda_mostra_o_nome(): void
    {
        $ana = ClienteFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Ana']);
        $venda = VendaProduto::create([
            'cliente_id' => $ana->id, 'usuario_id' => $this->a['usuario']->id, 'data' => '2026-11-18',
            'subtotal' => 80, 'valor_total' => 80, 'status' => StatusVendaProduto::Ativa,
        ]);

        $ana->delete();
        $venda->delete();

        $linhas = $this->narrar();
        $this->assertSame("Maria excluiu a venda #{$venda->id} de Ana (R$ 80,00)", $linhas[0]->frase);
        $this->assertSame("Maria excluiu o cliente 'Ana'", $linhas[1]->frase);
        $this->assertSame("Maria registrou a venda #{$venda->id} de Ana — R$ 80,00", $linhas[2]->frase);
    }

    public function test_referencia_de_outra_rede_nunca_e_resolvida(): void
    {
        $b = $this->criarRede('b');
        $daOutraRede = ClienteFactory::new()->create(['rede_id' => $b['rede']->id, 'nome' => 'Cliente Sigiloso']);
        $usuarioDeFora = $b['usuario'];
        $venda = VendaProduto::create(['usuario_id' => $this->a['usuario']->id, 'data' => '2026-11-18', 'subtotal' => 10, 'valor_total' => 10, 'status' => StatusVendaProduto::Ativa]);

        // Trilha adulterada/antiga apontando ids da rede B dentro de uma linha da rede A.
        activity('alteracoes')->performedOn($venda)->causedBy($this->a['usuario'])->event('updated')
            ->withProperties([
                'attributes' => ['cliente_id' => $daOutraRede->id, 'usuario_id' => $usuarioDeFora->id],
                'old' => ['cliente_id' => null, 'usuario_id' => null],
            ])
            ->log('updated');

        $linha = $this->ultimaLinha();
        $this->assertSame([null, "#{$daOutraRede->id}"], $this->mudancas($linha)['Cliente']);
        $this->assertSame([null, "#{$usuarioDeFora->id}"], $this->mudancas($linha)['Vendedor']);
        $this->assertStringNotContainsString('Sigiloso', $linha->frase.json_encode($linha->mudancas));
        $this->assertStringNotContainsString($usuarioDeFora->nome, $linha->frase.json_encode($linha->mudancas));
    }

    public function test_tentativa_na_conta_de_um_usuario_de_outra_rede_nao_mostra_o_nome(): void
    {
        $b = $this->criarRede('b');
        $linha = $this->gravar('acessos', $b['usuario'], null, DescricaoAtividade::SenhaIncorreta->value);
        // Linha antiga/adulterada: a trilha diz rede A, o registro afetado e da rede B.
        DB::table('activity_log')->where('id', $linha->id)->update(['rede_id' => $this->a['rede']->id]);

        $narrada = $this->ultimaLinha();
        $this->assertSame("Tentativa de entrada com senha incorreta na conta #{$b['usuario']->id}", $narrada->frase);
        $this->assertStringNotContainsString($b['usuario']->nome, $narrada->frase);
    }

    public function test_linha_de_outra_rede_entregue_por_engano_nao_e_narrada(): void
    {
        $b = $this->criarRede('b');
        $daOutra = $this->gravar('acessos', $b['usuario'], $b['usuario'], DescricaoAtividade::Entrou->value);

        $this->assertCount(0, app(Narrador::class)->narrar(collect([$daOutra->fresh()]), (int) $this->a['rede']->id));
    }

    // ── Acessos ───────────────────────────────────────────────────────────

    public function test_cada_evento_de_acesso_vira_uma_frase(): void
    {
        $joana = $this->pessoaDaRede('Joana');
        $rede = $this->a['rede'];
        $maria = $this->a['usuario'];

        $casos = [
            [DescricaoAtividade::Entrou, $joana, $joana, ['via' => 'senha', 'lembrar_me' => false], 'Joana entrou no sistema', 'Joana'],
            [DescricaoAtividade::Entrou, $joana, $joana, ['via' => 'senha+2fa', 'lembrar_me' => true], 'Joana entrou no sistema com verificação em duas etapas', 'Joana'],
            [DescricaoAtividade::Entrou, $joana, $joana, ['via' => 'lembrar_me', 'lembrar_me' => true], "Joana voltou a entrar pelo 'manter conectado'", 'Joana'],
            [DescricaoAtividade::Saiu, $joana, $joana, [], 'Joana saiu do sistema', 'Joana'],
            [DescricaoAtividade::RedefiniuASenha, $joana, $joana, [], 'Joana redefiniu a senha', 'Joana'],
            [DescricaoAtividade::AlterouAPropriaSenha, $joana, $joana, [], 'Joana alterou a própria senha', 'Joana'],
            [DescricaoAtividade::SenhaRedefinidaPorOutraPessoa, $joana, $maria, [], 'Maria redefiniu a senha de Joana', 'Maria'],
            [DescricaoAtividade::ConfirmouOEmail, $joana, $joana, [], 'Joana confirmou o e-mail', 'Joana'],
            [DescricaoAtividade::SenhaIncorreta, $joana, null, [], 'Tentativa de entrada com senha incorreta na conta de Joana', 'Não identificado'],
            [DescricaoAtividade::ContaInativa, $joana, null, [], 'Tentativa de entrada na conta desativada de Joana', 'Não identificado'],
            [DescricaoAtividade::CodigoIncorreto, $joana, null, [], 'Tentativa de entrada com código de verificação incorreto na conta de Joana', 'Não identificado'],
            [DescricaoAtividade::DoisFatoresAtivado, $joana, $joana, [], 'Joana ativou a verificação em duas etapas', 'Joana'],
            [DescricaoAtividade::DoisFatoresDesativado, $joana, $joana, [], 'Joana desativou a verificação em duas etapas', 'Joana'],
            [DescricaoAtividade::DoisFatoresRedefinidoPeloAdministrador, $joana, $maria, [], 'Maria redefiniu a verificação em duas etapas de Joana', 'Maria'],
            [DescricaoAtividade::DoisFatoresRedefinidoPeloSuporte, $joana, null, ['motivo' => 'Perdeu o aparelho', 'operador' => 'op'], 'O suporte redefiniu a verificação em duas etapas de Joana', 'Suporte'],
            [DescricaoAtividade::CodigoDeRecuperacaoUsado, $joana, $joana, [], 'Joana entrou com um código de recuperação', 'Joana'],
            [DescricaoAtividade::CodigosDeRecuperacaoRegenerados, $joana, $joana, [], 'Joana gerou novos códigos de recuperação', 'Joana'],
            [DescricaoAtividade::RedePassouAExigirDoisFatores, $rede, $maria, [], 'Maria passou a exigir verificação em duas etapas na rede', 'Maria'],
            [DescricaoAtividade::RedeDeixouDeExigirDoisFatores, $rede, $maria, [], 'Maria deixou de exigir verificação em duas etapas na rede', 'Maria'],
        ];

        foreach ($casos as [$descricao, $sujeito, $causer, $propriedades, $frase, $pessoa]) {
            $this->gravar('acessos', $sujeito, $causer, $descricao->value, $propriedades);
            $linha = $this->ultimaLinha();

            $this->assertSame($frase, $linha->frase, $descricao->name);
            $this->assertSame($pessoa, $linha->pessoa, $descricao->name);
            $this->assertSame(CategoriaAuditoria::Acessos, $linha->categoria, $descricao->name);
        }
    }

    /** O tipo de quem agiu e um valor proprio: a view nao adivinha pelo texto exibido. */
    public function test_a_linha_expoe_o_tipo_de_quem_agiu(): void
    {
        $joana = $this->pessoaDaRede('Joana');

        $casos = [
            [DescricaoAtividade::Saiu, $joana, $joana, TipoAtor::Pessoa],
            [DescricaoAtividade::SenhaIncorreta, $joana, null, TipoAtor::NaoIdentificado],
            [DescricaoAtividade::DoisFatoresRedefinidoPeloSuporte, $joana, null, TipoAtor::Suporte],
            [DescricaoAtividade::CaixaReaberto, $joana, null, TipoAtor::Sistema],
        ];

        foreach ($casos as [$descricao, $sujeito, $causer, $tipo]) {
            $this->gravar('acessos', $sujeito, $causer, $descricao->value, []);

            $this->assertSame($tipo, $this->ultimaLinha()->tipoAtor, $descricao->name);
        }
    }

    public function test_entrada_detalha_a_forma_e_o_manter_conectado(): void
    {
        $this->gravar('acessos', $this->a['usuario'], $this->a['usuario'], DescricaoAtividade::Entrou->value, ['via' => 'senha+2fa', 'lembrar_me' => true]);

        $this->assertSame([
            'Forma de entrada' => [null, 'Senha e verificação em duas etapas'],
            'Manter conectado' => [null, 'Sim'],
        ], $this->mudancas($this->ultimaLinha()));
    }

    public function test_entrada_pelo_manter_conectado_detalha_a_forma(): void
    {
        $this->gravar('acessos', $this->a['usuario'], $this->a['usuario'], DescricaoAtividade::Entrou->value, ['via' => 'lembrar_me', 'lembrar_me' => true]);

        $this->assertSame([
            'Forma de entrada' => [null, "Pelo 'manter conectado', sem digitar a senha"],
        ], $this->mudancas($this->ultimaLinha()));
    }

    /** Tentativa anonima nao e do "Sistema": ninguem se identificou, e a conta-alvo vai na frase. */
    public function test_tentativa_de_entrada_pelo_login_real_nao_e_atribuida_ao_sistema(): void
    {
        $joana = $this->pessoaDaRede('Joana');
        auth()->logout();

        $this->post(route('login'), ['email' => $joana->email, 'password' => 'senha-errada']);

        $linha = $this->ultimaLinha();
        $this->assertSame('Não identificado', $linha->pessoa);
        $this->assertNull($linha->pessoaId);
        $this->assertSame('Tentativa de entrada com senha incorreta na conta de Joana', $linha->frase);
        $this->assertSame([TipoPontoDeAtencao::EntradaFalha], $linha->tiposDeAtencao);
    }

    public function test_redefinicao_pelo_suporte_mostra_o_motivo(): void
    {
        $this->ativarDoisFatores($this->a['usuario']);

        app(DoisFatoresService::class)->redefinirPeloSuporte($this->a['usuario']->fresh(), 'Perdeu o aparelho', 'operador');

        $linha = $this->ultimaLinha();
        $this->assertSame('Suporte', $linha->pessoa);
        $this->assertSame(['Motivo' => [null, 'Perdeu o aparelho']], $this->mudancas($linha));
        $this->assertSame([TipoPontoDeAtencao::DoisFatoresDesligado], $linha->tiposDeAtencao);
    }

    public function test_sem_ninguem_logado_quem_fez_e_o_sistema(): void
    {
        auth()->logout();

        ClienteFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Ana']);

        $linha = $this->ultimaLinha();
        $this->assertSame('Sistema', $linha->pessoa);
        $this->assertSame("O sistema cadastrou o cliente 'Ana'", $linha->frase);
    }

    /** Quem fez e a foto do momento: trocar o proprio nome depois nao reescreve o passado. */
    public function test_quem_fez_aparece_com_o_nome_da_epoca_mesmo_depois_de_renomeado(): void
    {
        $joana = $this->pessoaDaRede('Joana');
        $this->actingAs($joana);
        ClienteFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Ana']);
        $acao = $this->marca();

        $joana->fresh()->update(['nome' => 'Maria']);

        $linha = app(Narrador::class)->narrar(
            Atividade::withoutGlobalScopes()->whereKey($acao)->get(),
            (int) $this->a['rede']->id,
        )->sole();
        $this->assertSame('Joana', $linha->pessoa);
        $this->assertSame($joana->id, $linha->pessoaId);
        $this->assertSame("Joana cadastrou o cliente 'Ana'", $linha->frase);
    }

    /** O nome e de quem digitou: "Sistema" como nome de pessoa nao vira o sistema na frase. */
    public function test_usuario_chamado_sistema_continua_sendo_uma_pessoa_na_frase(): void
    {
        $pessoa = $this->pessoaDaRede('Sistema');
        $this->actingAs($pessoa);

        ClienteFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Ana']);

        $linha = $this->ultimaLinha();
        $this->assertSame('Sistema', $linha->pessoa);
        $this->assertSame($pessoa->id, $linha->pessoaId);
        $this->assertSame("Sistema cadastrou o cliente 'Ana'", $linha->frase);
    }

    /** Linha antiga, de antes da foto do nome: cai no nome atual (buscado dentro da rede). */
    public function test_sem_a_foto_do_nome_usa_o_nome_atual_de_quem_fez(): void
    {
        ClienteFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Ana']);
        DB::table('activity_log')->where('id', $this->marca())->update(['causer_nome' => null]);

        $this->assertSame("Maria cadastrou o cliente 'Ana'", $this->ultimaLinha()->frase);
    }

    // ── Registros com diff proprio e exportacoes ──────────────────────────

    public function test_exportacao_do_extrato_vira_frase_com_conta_periodo_e_formato(): void
    {
        Bus::fake();
        $conta = Conta::where('empresa_id', $this->a['empresa']->id)->where('eh_caixa_padrao', true)->firstOrFail();

        app(ExportacaoService::class)->solicitar($conta, FormatoExportacao::Csv, '2026-07-01', '2026-07-31', $this->a['usuario']->id);

        $linha = $this->ultimaLinha();
        $this->assertSame("Maria exportou o extrato da conta '{$conta->nome}' de 01/07/2026 a 31/07/2026 em CSV", $linha->frase);
        $this->assertSame(CategoriaAuditoria::Exportacoes, $linha->categoria);
        $this->assertSame(ModuloAuditoria::Extrato, $linha->modulo);
        $this->assertSame([
            'Conta' => [null, $conta->nome],
            'Período' => [null, '01/07/2026 a 31/07/2026'],
            'Formato' => [null, 'CSV'],
        ], $this->mudancas($linha));

        app(ExportacaoService::class)->registrarDownload(Exportacao::latest('id')->firstOrFail(), $conta);
        $this->assertSame("Maria baixou o extrato da conta '{$conta->nome}' de 01/07/2026 a 31/07/2026 em CSV", $this->ultimaLinha()->frase);
    }

    public function test_exportacao_da_auditoria_vira_frase_com_periodo_formato_e_filtros(): void
    {
        $joana = $this->pessoaDaRede('Joana');
        $exportacao = app(ExportacaoAuditoriaService::class);

        $exportacao->registrarPlanilha($this->a['usuario'], '2026-11-01', '2026-11-05', FormatoExportacao::Csv, new FiltrosAuditoria(
            pessoa: $joana->id,
            unidade: $this->a['empresa']->id,
            categoria: CategoriaAuditoria::Acessos,
            modulo: ModuloAuditoria::Vendas,
        ));

        $linha = $this->ultimaLinha();
        $this->assertSame('Maria exportou a auditoria de 01/11/2026 a 05/11/2026 em CSV', $linha->frase);
        $this->assertSame(CategoriaAuditoria::Exportacoes, $linha->categoria);
        $this->assertSame([
            'Período' => [null, '01/11/2026 a 05/11/2026'],
            'Formato' => [null, 'CSV'],
            'Filtros' => [null, 'Pessoa: Joana · Unidade: Matriz Centro · Categoria: Acessos · Módulo: Vendas'],
        ], $this->mudancas($linha));

        $exportacao->registrarPlanilha($this->a['usuario'], '2026-11-01', '2026-11-05', FormatoExportacao::Xlsx, new FiltrosAuditoria);
        $this->assertSame('Maria exportou a auditoria de 01/11/2026 a 05/11/2026 em Excel (XLSX)', $this->ultimaLinha()->frase);

        $exportacao->registrarPdf($this->a['usuario'], '2026-11-05', new FiltrosAuditoria);
        $linha = $this->ultimaLinha();
        $this->assertSame('Maria exportou a auditoria do dia 05/11/2026 em PDF', $linha->frase);
        $this->assertSame(['Período' => [null, '05/11/2026'], 'Formato' => [null, 'PDF']], $this->mudancas($linha));
    }

    /** Um PDF de "so as exclusoes" (ou "so os pontos de atencao") nao pode virar "sem filtro" na trilha. */
    public function test_exportacao_da_auditoria_diz_o_ponto_ou_o_so_eles_nos_filtros(): void
    {
        $exportacao = app(ExportacaoAuditoriaService::class);

        $exportacao->registrarPdf($this->a['usuario'], '2026-11-05', new FiltrosAuditoria(ponto: TipoPontoDeAtencao::Exclusao));
        $this->assertSame(
            ['Período' => [null, '05/11/2026'], 'Formato' => [null, 'PDF'], 'Filtros' => [null, 'Ponto de atenção: Exclusão']],
            $this->mudancas($this->ultimaLinha()),
        );

        $exportacao->registrarPlanilha($this->a['usuario'], '2026-11-01', '2026-11-05', FormatoExportacao::Csv, new FiltrosAuditoria(
            categoria: CategoriaAuditoria::Alteracoes,
            soAtencao: true,
        ));
        $this->assertSame(
            'Categoria: Alterações · Atenção: só os pontos de atenção',
            $this->mudancas($this->ultimaLinha())['Filtros'][1],
        );
    }

    public function test_caixa_reaberto_vira_frase_com_o_motivo(): void
    {
        $service = app(CaixaService::class);
        $caixa = $service->abrir(100.00, '2026-11-18');
        $service->fechar($caixa, 100.00);

        $service->reabrir($caixa->fresh(), 'Erro de lancamento no fechamento');

        $linha = $this->ultimaLinha();
        $this->assertSame('Maria reabriu o caixa de 18/11/2026', $linha->frase);
        $this->assertSame(['Motivo' => [null, 'Erro de lancamento no fechamento']], $this->mudancas($linha));
        $this->assertSame([TipoPontoDeAtencao::CaixaReaberto], $linha->tiposDeAtencao);
    }

    public function test_perfil_de_acesso_criado_alterado_e_excluido(): void
    {
        $perfis = app(PerfilAcessoService::class);

        $perfil = $perfis->criar($this->a['rede']->id, 'Caixa', ['cliente.ver']);
        $this->assertSame("Maria criou o perfil de acesso 'Caixa'", $this->ultimaLinha()->frase);
        $this->assertSame([null, 'cliente.ver'], $this->mudancas($this->ultimaLinha())['Permissões']);

        $perfis->atualizar($perfil, 'Operador de caixa', ['financeiro.ver']);
        $linha = $this->ultimaLinha();
        $this->assertSame("Maria alterou o perfil de acesso 'Operador de caixa'", $linha->frase);
        $this->assertSame([
            'Nome' => ['Caixa', 'Operador de caixa'],
            'Permissões adicionadas' => [null, 'financeiro.ver'],
            'Permissões removidas' => [null, 'cliente.ver'],
        ], $this->mudancas($linha));

        $perfis->excluir($perfil->fresh());
        $this->assertSame("Maria excluiu o perfil de acesso 'Operador de caixa'", $this->ultimaLinha()->frase);
    }

    public function test_perfil_dado_e_trocado_de_um_usuario(): void
    {
        $this->garantirRole('Recepcao', $this->a['rede']);
        $this->garantirRole('Gerente', $this->a['rede']);

        $joana = app(UsuarioService::class)->criar($this->a['rede'], new UsuarioData(
            nome: 'Joana', email: 'joana@teste.com', password: 'senha-forte-123', papel: 'Recepcao', empresas: [$this->a['empresa']->id],
        ));
        $linha = $this->ultimaLinha();
        $this->assertSame("Maria criou o usuário 'Joana' com o perfil Recepcao", $linha->frase);
        $this->assertSame(['Perfil' => [null, 'Recepcao']], $this->mudancas($linha));

        app(UsuarioService::class)->atualizar($joana, new UsuarioData(nome: 'Joana', email: 'joana@teste.com', papel: 'Gerente'));
        $linha = $this->ultimaLinha();
        $this->assertSame("Maria trocou o perfil de 'Joana' de Recepcao para Gerente", $linha->frase);
        $this->assertSame([TipoPontoDeAtencao::PerfilOuPermissao], $linha->tiposDeAtencao);
    }

    public function test_descricao_desconhecida_aparece_como_foi_gravada(): void
    {
        $this->gravar('alteracoes', $this->a['empresa'], $this->a['usuario'], 'Registro antigo de teste');

        $this->assertSame('Registro antigo de teste', $this->ultimaLinha()->frase);
    }

    // ── Agrupamento por operacao ──────────────────────────────────────────

    public function test_uma_operacao_vira_uma_linha_com_as_demais_como_sub_itens(): void
    {
        $ana = ClienteFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Ana']);
        $pagamento = PagamentoFactory::new()->create(['empresa_id' => $this->a['empresa']->id, 'cliente_id' => $ana->id, 'valor_total' => 200]);
        $paga = ParcelaPagamentoFactory::new()->paga()->create(['pagamento_id' => $pagamento->id, 'numero' => 1, 'total' => 2, 'valor' => 100]);
        ParcelaPagamentoFactory::new()->create(['pagamento_id' => $pagamento->id, 'numero' => 2, 'total' => 2, 'valor' => 100]);
        BaixaPagamentoFactory::new()->create(['parcela_pagamento_id' => $paga->id, 'valor' => 100, 'forma_pagamento_nome' => 'Pix']);
        $marca = $this->marca();

        LogBatch::startBatch();
        try {
            app(CaixaService::class)->estornarPagamento($pagamento->fresh());
        } finally {
            LogBatch::endBatch();
        }
        ClienteFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Bia']);

        $linhas = $this->narrar(depoisDe: $marca);

        $this->assertCount(2, $linhas, 'o cadastro avulso e a operacao de estorno');
        $this->assertSame("Maria cadastrou o cliente 'Bia'", $linhas[0]->frase);
        $estorno = $linhas[1];
        $this->assertSame("Maria estornou a conta a receber #{$pagamento->id} de Ana — R$ 200,00", $estorno->frase);
        $this->assertNotNull($estorno->operacao);
        $this->assertSame([
            'Maria estornou o recebimento de R$ 100,00 (Pix)',
            "Maria cancelou a parcela 2/2 da conta a receber #{$pagamento->id} — R$ 100,00",
        ], collect($estorno->subItens)->pluck('frase')->all());
        $this->assertSame([TipoPontoDeAtencao::Estorno], $estorno->tiposDeAtencao);
        $this->assertSame([TipoPontoDeAtencao::Cancelamento, TipoPontoDeAtencao::Estorno], $estorno->tiposDaOperacao());
        $this->assertTrue($estorno->pontoDeAtencao());
    }

    public function test_na_operacao_o_que_foi_criado_vence_as_alteracoes_em_cascata(): void
    {
        $produto = ProdutoFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Shampoo', 'quantidade' => 10]);
        $marca = $this->marca();

        LogBatch::startBatch();
        try {
            $venda = VendaProduto::create(['usuario_id' => $this->a['usuario']->id, 'data' => '2026-11-18', 'subtotal' => 30, 'valor_total' => 30, 'status' => StatusVendaProduto::Ativa]);
            MovimentoEstoque::create(['produto_id' => $produto->id, 'tipo' => TipoMovimentoEstoque::Saida, 'quantidade' => 2]);
            $produto->update(['quantidade' => 8]);
        } finally {
            LogBatch::endBatch();
        }

        $linha = $this->narrar(depoisDe: $marca)->sole();
        $this->assertSame("Maria registrou a venda #{$venda->id} — R$ 30,00", $linha->frase);
        $this->assertSame([
            "Maria registrou saída de 2 no estoque de 'Shampoo'",
            "Maria alterou a quantidade em estoque do produto 'Shampoo' de 10 para 8",
        ], collect($linha->subItens)->pluck('frase')->all());
    }

    /** Lista longa (o PDF do dia): narrada em pedacos, sem partir uma operacao entre dois deles. */
    public function test_narrar_em_pedacos_nao_parte_uma_operacao(): void
    {
        $produto = ProdutoFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Shampoo', 'quantidade' => 10]);
        $marca = $this->marca();

        ClienteFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Ana']);
        LogBatch::startBatch();
        try {
            VendaProduto::create(['usuario_id' => $this->a['usuario']->id, 'data' => '2026-11-18', 'subtotal' => 30, 'valor_total' => 30, 'status' => StatusVendaProduto::Ativa]);
            MovimentoEstoque::create(['produto_id' => $produto->id, 'tipo' => TipoMovimentoEstoque::Saida, 'quantidade' => 2]);
            $produto->update(['quantidade' => 8]);
        } finally {
            LogBatch::endBatch();
        }
        ClienteFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Bia']);

        $atividades = Atividade::withoutGlobalScopes()->where('rede_id', $this->a['rede']->id)
            ->where('id', '>', $marca)->orderByDesc('created_at')->orderByDesc('id')->get();
        $redeId = (int) $this->a['rede']->id;
        $resumir = fn (Collection $linhas): array => $linhas
            ->map(fn (LinhaAuditoria $linha): array => [$linha->frase, collect($linha->subItens)->pluck('frase')->all()])
            ->all();

        // Pedacos de 2 com uma operacao de 3 no meio: so fica inteira se o pedaco nao a partir.
        $emPedacos = app(Narrador::class)->narrarEmPedacos($atividades, $redeId, 2);

        $this->assertCount(3, $emPedacos, 'Bia, a venda (com 2 sub-itens) e Ana');
        $this->assertSame($resumir(app(Narrador::class)->narrar($atividades, $redeId)), $resumir($emPedacos));
    }

    /**
     * Os pontos do resumo saem narrados com os tipos da operacao INTEIRA: a linha que
     * representa o estorno (o titulo) so tem "Estorno", mas a operacao tambem cancelou a
     * parcela em aberto.
     */
    public function test_pontos_de_atencao_do_resumo_saem_narrados_com_os_tipos_da_operacao(): void
    {
        $ana = ClienteFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Ana']);
        $bia = ClienteFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Bia']);
        $pagamento = PagamentoFactory::new()->create(['empresa_id' => $this->a['empresa']->id, 'cliente_id' => $ana->id, 'valor_total' => 200]);
        $paga = ParcelaPagamentoFactory::new()->paga()->create(['pagamento_id' => $pagamento->id, 'numero' => 1, 'total' => 2, 'valor' => 100]);
        ParcelaPagamentoFactory::new()->create(['pagamento_id' => $pagamento->id, 'numero' => 2, 'total' => 2, 'valor' => 100]);
        BaixaPagamentoFactory::new()->create(['parcela_pagamento_id' => $paga->id, 'valor' => 100, 'forma_pagamento_nome' => 'Pix']);

        LogBatch::startBatch();
        try {
            app(CaixaService::class)->estornarPagamento($pagamento->fresh());
        } finally {
            LogBatch::endBatch();
        }
        $bia->delete();

        $resumo = app(AuditoriaService::class)->resumoDoDia($this->a['rede'], '2026-11-18', new FiltrosAuditoria);
        $pontos = app(Narrador::class)->narrarPontos($resumo->pontos, (int) $this->a['rede']->id);

        $this->assertCount(2, $pontos);
        $this->assertSame("Maria excluiu o cliente 'Bia'", $pontos[0]['linha']->frase);
        $this->assertSame([TipoPontoDeAtencao::Exclusao], $pontos[0]['tipos']);
        $this->assertSame("Maria estornou a conta a receber #{$pagamento->id} de Ana — R$ 200,00", $pontos[1]['linha']->frase);
        $this->assertSame([TipoPontoDeAtencao::Estorno], $pontos[1]['linha']->tiposDeAtencao);
        $this->assertSame([TipoPontoDeAtencao::Cancelamento, TipoPontoDeAtencao::Estorno], $pontos[1]['tipos']);
    }

    public function test_ponto_de_atencao_de_outra_rede_nao_e_narrado(): void
    {
        $b = $this->criarRede('b');
        $daOutraRede = ClienteFactory::new()->create(['rede_id' => $b['rede']->id, 'nome' => 'Cliente Sigiloso']);
        $this->actingAs($b['usuario']);
        $daOutraRede->delete();
        $resumoDeB = app(AuditoriaService::class)->resumoDoDia($b['rede']->id, '2026-11-18', new FiltrosAuditoria);
        $this->assertCount(1, $resumoDeB->pontos);

        // Pedindo a narracao para a rede A, o ponto de B e descartado — nem a frase sai.
        $this->assertCount(0, app(Narrador::class)->narrarPontos($resumoDeB->pontos, (int) $this->a['rede']->id));
        $this->assertCount(1, app(Narrador::class)->narrarPontos($resumoDeB->pontos, (int) $b['rede']->id));
    }

    // ── Sem N+1 ───────────────────────────────────────────────────────────

    /** Uma rodada de operacoes variadas (~10 linhas na trilha, de varios tipos e categorias). */
    private function umaRodada(int $n): void
    {
        $empresa = $this->a['empresa']->id;
        $rede = $this->a['rede']->id;
        $cliente = ClienteFactory::new()->create(['rede_id' => $rede, 'nome' => "Cliente {$n}"]);
        $servico = ServicoFactory::new()->create(['rede_id' => $rede, 'nome' => "Servico {$n}", 'valor' => 50]);
        $servico->update(['valor' => 60]);
        DespesaFactory::new()->create(['empresa_id' => $empresa, 'nome' => "Despesa {$n}"])->delete();
        VendaProduto::create(['cliente_id' => $cliente->id, 'usuario_id' => $this->a['usuario']->id, 'data' => '2026-11-18', 'subtotal' => 10, 'valor_total' => 10, 'status' => StatusVendaProduto::Ativa]);
        $this->gravar('acessos', $this->a['usuario'], null, DescricaoAtividade::SenhaIncorreta->value);
        $this->gravar('acessos', $this->a['usuario'], $this->a['usuario'], DescricaoAtividade::Entrou->value, ['via' => 'senha']);
        $this->gravar('alteracoes', $this->a['empresa'], $this->a['usuario'], 'updated', ['attributes' => ['nome' => "Unidade {$n}"], 'old' => ['nome' => 'Matriz Centro']]);
    }

    public function test_narrar_uma_pagina_nao_faz_uma_consulta_por_linha(): void
    {
        $marca = $this->marca();
        $this->umaRodada(1);
        $fimDaPrimeira = $this->marca();
        foreach (range(2, 6) as $n) {
            $this->umaRodada($n);
        }

        $todas = Atividade::withoutGlobalScopes()->where('id', '>', $marca)->orderByDesc('id')->get();
        $primeira = $todas->filter(fn (Atividade $a) => $a->id <= $fimDaPrimeira)->values();
        $this->assertGreaterThanOrEqual(50, $todas->count());

        $consultas = function (Collection $atividades): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(Narrador::class)->narrar($atividades, (int) $this->a['rede']->id);
            $total = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $total;
        };

        $paraUmaRodada = $consultas($primeira);
        $paraSeisRodadas = $consultas($todas);

        $this->assertSame($paraUmaRodada, $paraSeisRodadas, 'seis vezes mais linhas, as mesmas consultas');
        // Hoje: afetados por tipo + citados que faltaram + pontos de atencao = 7.
        $this->assertLessThanOrEqual(10, $paraSeisRodadas);
    }

    // ── Cobertura dos descritores ─────────────────────────────────────────

    /** Model auditado sem descritor proprio cairia no generico ("alterou o registro #12"). */
    public function test_todo_model_auditado_tem_um_descritor_proprio(): void
    {
        $narrador = app(Narrador::class);

        foreach (ModuloAuditoria::cases() as $modulo) {
            foreach ($modulo->models() as $classe) {
                $descritor = $narrador->descritorDe((new $classe)->getMorphClass());
                $this->assertNotInstanceOf(Generico::class, $descritor, "{$classe} sem descritor");
                $this->assertSame($classe, $descritor->modelo(), "{$classe} com o descritor de outro model");
            }
        }
    }

    /** Toda descricao manual que alguem grava tem frase propria (nao cai no texto cru). */
    public function test_toda_descricao_manual_tem_frase_propria(): void
    {
        $conta = Conta::where('empresa_id', $this->a['empresa']->id)->firstOrFail();

        foreach (DescricaoAtividade::cases() as $descricao) {
            $this->gravar('alteracoes', $this->a['usuario'], $this->a['usuario'], $descricao->value, ['conta_id' => $conta->id]);

            $this->assertNotSame($descricao->value, $this->ultimaLinha()->frase, $descricao->name);
        }
    }
}
