<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\Auditoria\DTOs\{FiltrosAuditoria, LinhaAuditoria, Mudanca, ResumoDoDia};
use App\Modules\Auditoria\Enums\{CategoriaAuditoria, DescricaoAtividade, TipoAtor, TipoPontoDeAtencao};
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auditoria\Narrador\Narrador;
use App\Modules\Auditoria\Services\AuditoriaService;
use App\Modules\Seguranca\Listeners\ResponderAAutomacao;
use App\Modules\Seguranca\Services\SuspensaoDeConta;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use App\Providers\SegurancaServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Log, Mail, Route};
use Ricardo07g\GuardaBot\{Contexto, Modo, NivelDeRisco, RegistroDeVeredito, Veredito};
use Ricardo07g\GuardaBot\Eventos\AutomacaoSuspeita;
use Tests\TestCase;

/**
 * Eventos de seguranca da fase B na trilha de auditoria (log `acessos`) e no canal de log
 * `seguranca`: suspensao, reativacao, confirmacao de identidade, entrada do suspenso e
 * automacao detectada — com frase propria, ponto de atencao e isolamento por rede.
 */
class TrilhaDeSegurancaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        // Emite o evento do pacote dentro da requisicao de quem esta logado, como o
        // `guarda-bot.sessao` faz na area logada.
        Route::middleware('web')->get('/_teste/disparar', function (Request $request) {
            event(new AutomacaoSuspeita(
                NivelDeRisco::from((string) $request->query('nivel', 'alto')),
                ['automacao_declarada' => 100, 'sem_accept_language' => 30],
                Contexto::de($request),
                $request->boolean('observacao'),
            ));

            return 'ok';
        });
    }

    // ── Apoio ─────────────────────────────────────────────────────────────

    /** @return array{0: array{rede: Rede, empresa: Empresa, usuario: Usuario}, 1: Usuario} */
    private function redeComJoana(string $sufixo = 'a'): array
    {
        $ctx = $this->criarRede($sufixo);
        $ctx['usuario']->forceFill(['nome' => 'Maria'])->saveQuietly();
        $joana = $this->criarUsuarioComum($ctx['rede'], $ctx['empresa']);
        $joana->forceFill(['nome' => 'Joana'])->saveQuietly();

        return [$ctx, $joana->fresh()];
    }

    private function unica(DescricaoAtividade $descricao): Atividade
    {
        return Atividade::withoutGlobalScopes()->where('description', $descricao->value)->sole();
    }

    private function narrar(Atividade $atividade, Rede $rede): LinhaAuditoria
    {
        return app(Narrador::class)->narrar(collect([$atividade]), (int) $rede->id)->sole();
    }

    /** @return array<string, array{0: ?string, 1: ?string}> rotulo => [antes, depois] */
    private function mudancas(LinhaAuditoria $linha): array
    {
        return collect($linha->mudancas)->mapWithKeys(fn (Mudanca $m) => [$m->campo => [$m->antes, $m->depois]])->all();
    }

    private function resumo(Rede $rede): ResumoDoDia
    {
        return app(AuditoriaService::class)->resumoDoDia($rede, now((string) config('auditoria.fuso'))->toDateString(), new FiltrosAuditoria);
    }

    private function assertLinhaDeAcesso(Atividade $linha, Rede $rede, Usuario $sujeito, ?Usuario $autor): void
    {
        $this->assertSame(CategoriaAuditoria::Acessos->value, $linha->log_name);
        $this->assertSame($rede->id, $linha->rede_id);
        $this->assertSame((new Usuario)->getMorphClass(), $linha->subject_type);
        $this->assertSame($sujeito->id, (int) $linha->subject_id);
        $this->assertSame($autor?->id, $linha->causer_id === null ? null : (int) $linha->causer_id);
        // Registro manual: a descricao e a constante, sem o `event` dos diffs automaticos.
        $this->assertNull($linha->event);
    }

    // ── Suspensao e reativacao ────────────────────────────────────────────

    public function test_suspensao_grava_linha_de_acesso_da_rede_com_motivo(): void
    {
        [$ctx, $joana] = $this->redeComJoana();

        app(SuspensaoDeConta::class)->suspender($joana, ResponderAAutomacao::MOTIVO_AUTOMACAO);

        $linha = $this->unica(DescricaoAtividade::ContaSuspensa);
        $this->assertLinhaDeAcesso($linha, $ctx['rede'], $joana, null);
        $this->assertSame(['motivo' => 'automacao'], $linha->properties->except('request_id')->all());

        $narrada = $this->narrar($linha, $ctx['rede']);
        $this->assertSame('O sistema suspendeu a conta de Joana por segurança', $narrada->frase);
        $this->assertSame(TipoAtor::Sistema, $narrada->tipoAtor);
        $this->assertSame(['Motivo' => [null, 'Automação detectada na sessão']], $this->mudancas($narrada));
        $this->assertSame([TipoPontoDeAtencao::Automacao], $narrada->tiposDeAtencao);
    }

    public function test_suspensao_por_confirmacao_estourada_traduz_o_motivo(): void
    {
        [$ctx, $joana] = $this->redeComJoana();

        app(SuspensaoDeConta::class)->suspender($joana, ResponderAAutomacao::MOTIVO_CONFIRMACAO_ESTOURADA);

        $narrada = $this->narrar($this->unica(DescricaoAtividade::ContaSuspensa), $ctx['rede']);
        $this->assertSame(['Motivo' => [null, 'Tentativas de confirmar a identidade esgotadas']], $this->mudancas($narrada));
    }

    public function test_reativacao_grava_linha_com_o_admin_como_autor(): void
    {
        [$ctx, $joana] = $this->redeComJoana();
        $maria = $ctx['usuario']->fresh();
        app(SuspensaoDeConta::class)->suspender($joana, ResponderAAutomacao::MOTIVO_AUTOMACAO);

        app(SuspensaoDeConta::class)->reativar($joana->fresh(), $maria);

        $linha = $this->unica(DescricaoAtividade::ContaReativada);
        $this->assertLinhaDeAcesso($linha, $ctx['rede'], $joana, $maria);

        $narrada = $this->narrar($linha, $ctx['rede']);
        $this->assertSame('Maria reativou a conta de Joana', $narrada->frase);
        $this->assertSame('Maria', $narrada->pessoa);
        $this->assertSame(TipoAtor::Pessoa, $narrada->tipoAtor);
    }

    // ── Confirmacao de identidade ─────────────────────────────────────────

    public function test_confirmacao_e_recusa_gravam_linhas(): void
    {
        [$ctx, $joana] = $this->redeComJoana();
        $this->actingAs($joana);
        session(['empresas_atuais' => [$ctx['empresa']->id]]);

        $this->post(route('identidade.confirmar.enviar'), ['valor' => 'errada'])->assertSessionHasErrors('valor');
        $this->post(route('identidade.confirmar.enviar'), ['valor' => 'password'])->assertRedirect();

        $recusa = $this->unica(DescricaoAtividade::IdentidadeRecusada);
        $this->assertLinhaDeAcesso($recusa, $ctx['rede'], $joana, $joana);
        $this->assertSame('Joana errou o código ou a senha ao confirmar a identidade', $this->narrar($recusa, $ctx['rede'])->frase);

        $confirmacao = $this->unica(DescricaoAtividade::IdentidadeConfirmada);
        $this->assertLinhaDeAcesso($confirmacao, $ctx['rede'], $joana, $joana);
        $this->assertSame('Joana confirmou a identidade', $this->narrar($confirmacao, $ctx['rede'])->frase);

        // O valor digitado nunca vai para a trilha.
        foreach ([$recusa, $confirmacao] as $linha) {
            $this->assertStringNotContainsString('errada', (string) json_encode($linha->properties));
            $this->assertStringNotContainsString('password', (string) json_encode($linha->properties));
        }
    }

    // ── Entrada do suspenso ───────────────────────────────────────────────

    public function test_login_de_suspenso_grava_tentativa(): void
    {
        [$ctx, $joana] = $this->redeComJoana();
        app(SuspensaoDeConta::class)->suspender($joana, ResponderAAutomacao::MOTIVO_AUTOMACAO);

        $this->post(route('login'), ['email' => $joana->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();

        $linha = $this->unica(DescricaoAtividade::EntradaDeContaSuspensa);
        $this->assertLinhaDeAcesso($linha, $ctx['rede'], $joana, null);

        $narrada = $this->narrar($linha, $ctx['rede']);
        $this->assertSame('Tentativa de entrada na conta suspensa de Joana', $narrada->frase);
        $this->assertSame('Não identificado', $narrada->pessoa);
        $this->assertSame(TipoAtor::NaoIdentificado, $narrada->tipoAtor);
        $this->assertSame([TipoPontoDeAtencao::EntradaFalha], $narrada->tiposDeAtencao);
    }

    // ── Automacao detectada ───────────────────────────────────────────────

    public function test_automacao_ativa_grava_linha_e_vira_ponto_de_atencao(): void
    {
        config(['guarda-bot.area_logada.modo' => 'ativo']);
        [$ctx, $joana] = $this->redeComJoana();
        $this->actingAs($joana);

        $this->get('/_teste/disparar')->assertOk();

        $linha = $this->unica(DescricaoAtividade::AutomacaoDetectada);
        $this->assertLinhaDeAcesso($linha, $ctx['rede'], $joana, null);
        // So o nivel e os NOMES dos motivos: nada de cabecalho, User-Agent nem peso.
        $this->assertSame(
            ['nivel' => 'alto', 'motivos' => ['automacao_declarada', 'sem_accept_language']],
            $linha->properties->except('request_id')->all(),
        );

        $narrada = $this->narrar($linha, $ctx['rede']);
        $this->assertSame('O sistema detectou atividade automatizada na sessão de Joana', $narrada->frase);
        $this->assertSame(TipoAtor::Sistema, $narrada->tipoAtor);
        $this->assertSame([
            'Nível de risco' => [null, 'Alto'],
            'Motivos' => [null, 'Ferramenta de automação declarada, Sem idioma do navegador'],
        ], $this->mudancas($narrada));
        $this->assertSame([TipoPontoDeAtencao::Automacao], $narrada->tiposDeAtencao);

        // Risco alto em usuario comum: a suspensao tambem entra, e as duas viram pontos do dia.
        $suspensao = $this->unica(DescricaoAtividade::ContaSuspensa);
        $resumo = $this->resumo($ctx['rede']);
        $this->assertSame(2, $resumo->pontosPorTipo[TipoPontoDeAtencao::Automacao->value]);
        $this->assertEqualsCanonicalizing(
            [$linha->id, $suspensao->id],
            $resumo->pontos->map(fn ($ponto) => (int) $ponto->atividade->id)->all(),
        );
        $this->assertSame('Suspeita de automação', TipoPontoDeAtencao::Automacao->label());
        $this->assertSame('danger', TipoPontoDeAtencao::Automacao->cor());
    }

    public function test_automacao_media_grava_linha_sem_suspender(): void
    {
        config(['guarda-bot.area_logada.modo' => 'ativo']);
        [$ctx, $joana] = $this->redeComJoana();
        $this->actingAs($joana);

        $this->get('/_teste/disparar?nivel=medio')->assertOk();

        $linha = $this->unica(DescricaoAtividade::AutomacaoDetectada);
        $this->assertSame('medio', $linha->properties['nivel']);
        $this->assertSame(['Nível de risco' => [null, 'Médio']], array_slice($this->mudancas($this->narrar($linha, $ctx['rede'])), 0, 1));
        $this->assertFalse($joana->fresh()->estaSuspenso());
        $this->assertSame(0, Atividade::withoutGlobalScopes()->where('description', DescricaoAtividade::ContaSuspensa->value)->count());
    }

    public function test_automacao_em_observacao_nao_grava_linha(): void
    {
        config(['guarda-bot.area_logada.modo' => 'ativo']);
        Log::spy();
        Log::shouldReceive('channel')->andReturnSelf();
        [, $joana] = $this->redeComJoana();
        $this->actingAs($joana);

        $this->get('/_teste/disparar?observacao=1')->assertOk();

        $this->assertSame(0, Atividade::withoutGlobalScopes()->where('log_name', CategoriaAuditoria::Acessos->value)
            ->whereIn('description', [DescricaoAtividade::AutomacaoDetectada->value, DescricaoAtividade::ContaSuspensa->value])
            ->count());
        // Vai so para o canal `seguranca`, com o evento em notacao de ponto.
        Log::shouldHaveReceived('channel')->with('seguranca');
        Log::shouldHaveReceived('info')->withArgs(fn ($mensagem, $contexto) => is_array($contexto)
            && ($contexto['evento'] ?? null) === 'seguranca.automacao'
            && ($contexto['observacao'] ?? null) === true);
    }

    // ── Isolamento ────────────────────────────────────────────────────────

    public function test_linha_de_uma_rede_nao_aparece_na_outra(): void
    {
        config(['guarda-bot.area_logada.modo' => 'ativo']);
        [$a, $joana] = $this->redeComJoana('a');
        $b = $this->criarRede('b');
        $this->actingAs($joana);
        $this->get('/_teste/disparar')->assertOk();

        $this->assertSame(2, $this->resumo($a['rede'])->pontosPorTipo[TipoPontoDeAtencao::Automacao->value]);
        $this->assertSame(0, $this->resumo($b['rede'])->pontosPorTipo[TipoPontoDeAtencao::Automacao->value]);

        // O Admin da rede B nao le, e o Narrador da rede B descarta a linha da rede A.
        $this->actingAs($b['usuario']);
        $this->assertSame(0, Atividade::query()->where('description', DescricaoAtividade::AutomacaoDetectada->value)->count());
        $daOutra = $this->unica(DescricaoAtividade::AutomacaoDetectada);
        $this->assertCount(0, app(Narrador::class)->narrar(collect([$daOutra]), (int) $b['rede']->id));
        $this->get(route('auditoria.index'))->assertOk()->assertDontSee('Joana');
    }

    // ── Diff automatico ───────────────────────────────────────────────────

    public function test_colunas_de_suspensao_nao_duplicam_no_diff_automatico(): void
    {
        [$ctx, $joana] = $this->redeComJoana();
        $usuarios = fn () => Atividade::withoutGlobalScopes()
            ->where('subject_type', (new Usuario)->getMorphClass())
            ->where('subject_id', $joana->id)
            ->where('event', 'updated')
            ->count();

        app(SuspensaoDeConta::class)->suspender($joana, ResponderAAutomacao::MOTIVO_AUTOMACAO);
        app(SuspensaoDeConta::class)->reativar($joana->fresh(), $ctx['usuario']);

        // Qualquer outro caminho que salve o model tambem fica de fora do diff.
        $joana->fresh()->forceFill(['suspenso_em' => now(), 'motivo_suspensao' => 'teste'])->save();

        $this->assertSame(0, $usuarios());
        $this->assertSame(1, Atividade::withoutGlobalScopes()->where('description', DescricaoAtividade::ContaSuspensa->value)->count());
        $this->assertSame(1, Atividade::withoutGlobalScopes()->where('description', DescricaoAtividade::ContaReativada->value)->count());
    }

    // ── Canal de log ──────────────────────────────────────────────────────

    public function test_vereditos_do_pacote_usam_o_canal_seguranca_por_padrao(): void
    {
        $this->assertSame('seguranca', config('seguranca.log_canal'));
        $this->assertSame('seguranca', config('guarda-bot.log_canal'));

        Log::spy();
        Log::shouldReceive('channel')->andReturnSelf();
        app(RegistroDeVeredito::class)->registrar(Request::create('/login', 'POST'), new Veredito(40, ['sem_prova_js' => 40], 70), Modo::Observar, 'observar');
        Log::shouldHaveReceived('channel')->with('seguranca');

        // Canal do pacote informado explicitamente continua valendo.
        config(['guarda-bot.log_canal' => 'outro']);
        (new SegurancaServiceProvider($this->app))->boot();
        $this->assertSame('outro', config('guarda-bot.log_canal'));
    }
}
