<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auth\Enums\ResultadoCodigo;
use App\Modules\Auth\Services\DoisFatoresService;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Seguranca\Enums\{OrigemDoBloqueio, TipoAviso};
use App\Modules\Seguranca\Mail\AvisoDeSegurancaMailable;
use App\Modules\Seguranca\Services\{BloqueioDeConta, ConfirmacaoDeIdentidade};
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Vite;
use Illuminate\Support\{Arr, HtmlString};
use Illuminate\Support\Facades\{Log, Mail, Route};
use Illuminate\Support\Facades\Vite as ViteFacade;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\DoisFatores;
use Tests\TestCase;

/**
 * Seguranca > Configuracoes (spec 8.1, 8.3, 8.7, 8.8): a tela do Admin com a nota da rede e a
 * mudanca de item, que so aceita o codigo do app autenticador (senha e codigo de recuperacao nao).
 */
class ConfiguracoesDeSegurancaTest extends TestCase
{
    use DoisFatores;
    use RefreshDatabase;

    private const MSG_FORMATO = 'Digite os 6 números do aplicativo.';

    private const MSG_INVALIDO = 'Código inválido. Confira o horário do celular e tente o código atual do aplicativo.';

    private const MSG_JA_USADO = 'Esse código já foi usado. Espere o aplicativo mostrar o próximo (até 30 segundos).';

    private const MSG_SEM_2FA = 'Para mudar as configurações de segurança, ative a verificação em duas etapas na sua conta.';

    private const MSG_SEMPRE_ATIVA = 'Esta configuração é padrão do sistema e não pode ser alterada.';

    // ── Apoio ─────────────────────────────────────────────────────────────

    /** @return array{rede: Rede, empresa: Empresa, usuario: Usuario} */
    private function adminComDoisFatores(): array
    {
        $contexto = $this->criarRedeAutenticada();
        $this->ativarDoisFatores($contexto['usuario']);

        return $contexto;
    }

    /** @param array<string, mixed> $dados */
    private function alterar(string $chave, array $dados): TestResponse
    {
        return $this->patchJson(route('seguranca.configuracoes.alterar', $chave), $dados);
    }

    /**
     * O google2fa le `time()`, nao o Carbon: para um segundo codigo valido no mesmo teste,
     * libera o passo ja consumido (como o helper `ativarDoisFatores` faz).
     */
    private function liberarProximoCodigo(Usuario $usuario): void
    {
        $usuario->forceFill(['two_factor_ultimo_passo' => null])->save();
    }

    /** Um codigo de 6 digitos que nao vale em nenhum passo perto de agora. */
    private function codigoErrado(Usuario $usuario): string
    {
        $google2fa = app(Google2FA::class);
        $segredo = (string) $usuario->refresh()->two_factor_secret;
        $passo = $google2fa->getTimestamp();
        $validos = array_map(fn (int $d): string => $google2fa->oathTotp($segredo, $passo + $d), range(-2, 2));

        foreach (['000000', '111111', '222222', '333333', '444444'] as $candidato) {
            if (! in_array($candidato, $validos, true)) {
                return $candidato;
            }
        }

        $this->fail('Nenhum candidato a codigo errado.');
    }

    private function atividadesDaRede(): int
    {
        return Activity::query()->whereIn('description', [
            DescricaoAtividade::RedePassouAExigirDoisFatores->value,
            DescricaoAtividade::RedeDeixouDeExigirDoisFatores->value,
            DescricaoAtividade::RedePassouAExigirDoisFatoresParaExportar->value,
            DescricaoAtividade::RedeDeixouDeExigirDoisFatoresParaExportar->value,
        ])->count();
    }

    private function assertEstadoIntacto(Rede $rede): void
    {
        $rede->refresh();
        $this->assertFalse($rede->exigir_2fa);
        $this->assertFalse($rede->exigir_2fa_exportar);
        $this->assertSame(0, $this->atividadesDaRede());
    }

    /** @return list<string> a tag de abertura de cada chave (switch) da tela */
    private function chaves(TestResponse $resposta): array
    {
        preg_match_all('/<button\b[^>]*\bchave-seguranca\b[^>]*>/', (string) $resposta->getContent(), $tags);

        return $tags[0];
    }

    // ── Tela ──────────────────────────────────────────────────────────────

    public function test_admin_ve_nota_nivel_e_os_quatro_itens(): void
    {
        $this->adminComDoisFatores();

        $resposta = $this->get(route('seguranca.configuracoes'))->assertOk();

        // O nivel vem antes dos pontos; a escala (que tambem diz "Básica") vem depois.
        $resposta->assertSeeInOrder(['data-nivel="basica"', '>Básica<', '20 de 100 pontos'], false)
            ->assertSee('Senha forte')
            ->assertSee('Verificação em duas etapas obrigatória')
            ->assertSee('Verificação em duas etapas para exportar')
            ->assertSee('Troca de senha periódica')
            ->assertSee('Sempre ativa')
            ->assertSee('1 de 4 ativas')
            ->assertSee('O que muda para a equipe')
            ->assertSee('Sem isso')
            ->assertSee('Como funciona')
            ->assertSee('Toda mudança fica registrada na Auditoria: quem mudou, o quê e quando.')
            ->assertDontSee('Só leitura.');

        // O que falta: do maior peso para o menor.
        $resposta->assertSeeInOrder(['O que falta', 'verificação em duas etapas obrigatória', '+50', 'verificação em duas etapas para exportar', '+20', 'troca de senha periódica', '+10']);

        // Ganchos do JS (Task 5): quatro chaves (a senha forte e cadeado; a quarta e o computador
        // autorizado, opcional), habilitadas, com o estado.
        $chaves = $this->chaves($resposta);
        $this->assertCount(4, $chaves);
        foreach ($chaves as $tag) {
            $this->assertStringContainsString('role="switch"', $tag);
            $this->assertStringContainsString('aria-checked="false"', $tag);
            $this->assertDoesNotMatchRegularExpression('/\sdisabled\b/', $tag);
        }
        $resposta->assertSee('data-chave="dois_fatores_exportar"', false)
            ->assertSee('data-peso="20"', false)
            ->assertSee('data-configuracoes-seguranca', false)
            ->assertSee('data-url-base="'.url('seguranca/configuracoes').'"', false)
            ->assertSee('data-detalhe-seguranca', false)
            ->assertSee('aria-expanded="false"', false);
    }

    public function test_rede_com_tudo_ativo_mostra_o_nivel_maximo(): void
    {
        $contexto = $this->adminComDoisFatores();
        $contexto['rede']->forceFill(['exigir_2fa' => true, 'exigir_2fa_exportar' => true, 'troca_senha_periodica' => true, 'troca_senha_desde' => now()])->save();

        $resposta = $this->get(route('seguranca.configuracoes'))->assertOk()
            ->assertSeeInOrder(['data-nivel="excelente"', '>Excelente<', '100 de 100 pontos'], false)
            ->assertSee('4 de 4 ativas')
            ->assertSee('Tudo ativo. Sua rede está no nível máximo.');

        // "Tudo ativo" fala da nota: o item opcional (ADR-0037) pode estar desligado.
        foreach ($this->chaves($resposta) as $tag) {
            $esperado = str_contains($tag, 'data-chave="computador_autorizado"') ? 'aria-checked="false"' : 'aria-checked="true"';
            $this->assertStringContainsString($esperado, $tag);
        }
    }

    public function test_admin_sem_2fa_ve_so_leitura(): void
    {
        $this->criarRedeAutenticada();

        $resposta = $this->get(route('seguranca.configuracoes'))->assertOk()
            ->assertSee('Só leitura.')
            ->assertSee(route('perfil.index', ['aba' => 'seguranca']), false)
            ->assertSee('20 de 100 pontos');

        // As tres que contam na nota e a do computador autorizado (opcional).
        $chaves = $this->chaves($resposta);
        $this->assertCount(4, $chaves);
        foreach ($chaves as $tag) {
            $this->assertMatchesRegularExpression('/\sdisabled\b/', $tag);
        }
    }

    public function test_tela_carrega_o_script_da_janela_e_dos_detalhes(): void
    {
        $this->adminComDoisFatores();

        // O TestCase desliga o Vite (o CI nao roda build); aqui ele so escreve os entries pedidos,
        // para provar que o `@vite` da tela chega ao HTML (e nao a um @stack que o layout nao tem).
        ViteFacade::clearResolvedInstance();
        $this->swap(Vite::class, new class extends Vite
        {
            public function __invoke($entrypoints, $buildDirectory = null): HtmlString
            {
                return new HtmlString(collect(Arr::wrap($entrypoints))
                    ->map(fn (string $entry): string => '<script type="module" data-entry="'.e($entry).'"></script>')
                    ->implode(''));
            }
        });

        $this->get(route('seguranca.configuracoes'))->assertOk()
            ->assertSee('data-entry="resources/js/seguranca-configuracoes.js"', false);

        // Fora do `input` do Vite o build nao gera o arquivo, e a tela da 500 em producao.
        $this->assertStringContainsString(
            "'resources/js/seguranca-configuracoes.js'",
            (string) file_get_contents(base_path('vite.config.js')),
        );
    }

    public function test_nao_admin_nao_ve_a_tela_nem_altera(): void
    {
        $contexto = $this->criarRede();
        $gerente = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Gerente');
        $gerente->givePermissionTo(['papel.ver', 'usuario.ver', 'usuario.editar']);
        $this->ativarDoisFatores($gerente);
        $this->actingAs($gerente);

        $this->get(route('seguranca.configuracoes'))->assertForbidden();
        $this->alterar('dois_fatores_exportar', ['ativa' => true, 'codigo' => $this->codigoAtual($gerente)])->assertForbidden();

        $this->assertEstadoIntacto($contexto['rede']);
    }

    public function test_menu_mostra_configuracoes_so_para_o_admin(): void
    {
        $contexto = $this->criarRede();
        $gerente = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Gerente');
        $gerente->givePermissionTo(['papel.ver']);
        $link = 'href="'.route('seguranca.configuracoes').'"';

        $this->actingAs($contexto['usuario']);
        $this->get(route('perfis-acesso.index'))->assertOk()
            ->assertSeeInOrder(['Segurança', $link, 'Configurações', route('auditoria.index'), route('perfis-acesso.index')], false);

        // Na propria tela, o submenu abre com o item marcado (tambem para leitor de tela).
        $tela = (string) $this->get(route('seguranca.configuracoes'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<li class="nxl-item active">\s*<a class="nxl-link" '.preg_quote($link, '/').'\s+aria-current="page"\s*>/', $tela);

        $this->actingAs($gerente);
        $this->get(route('perfis-acesso.index'))->assertOk()
            ->assertSee(route('perfis-acesso.index'), false)
            ->assertDontSee($link, false);
    }

    // ── Mudanca ───────────────────────────────────────────────────────────

    public function test_admin_liga_e_desliga_a_exigencia_para_exportar(): void
    {
        Mail::fake();
        $contexto = $this->criarRede('a');
        $outroAdmin = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], PerfilAcesso::ADMIN);
        $admin = $contexto['usuario'];
        $this->actingAs($admin);
        $this->ativarDoisFatores($admin);

        $this->alterar('dois_fatores_exportar', ['ativa' => true, 'codigo' => $this->codigoAtual($admin)])
            ->assertOk()
            ->assertExactJson(['mensagem' => 'Verificação em duas etapas para exportar ativada. Registrado na auditoria.'])
            ->assertSessionHas('sucesso', 'Verificação em duas etapas para exportar ativada. Registrado na auditoria.');

        $this->assertTrue($contexto['rede']->refresh()->exigir_2fa_exportar);
        $ligou = Activity::query()->where('description', DescricaoAtividade::RedePassouAExigirDoisFatoresParaExportar->value)->sole();
        $this->assertSame($admin->id, (int) $ligou->causer_id);
        $this->assertSame($contexto['rede']->id, (int) $ligou->subject_id);
        $avisados = Mail::sent(AvisoDeSegurancaMailable::class, fn (AvisoDeSegurancaMailable $m) => $m->tipo === TipoAviso::ExigenciaDoisFatoresExportarAlterada)
            ->flatMap(fn ($m) => collect($m->to)->pluck('address'))->all();
        $this->assertSame([$outroAdmin->email], $avisados);

        $this->liberarProximoCodigo($admin);
        $this->alterar('dois_fatores_exportar', ['ativa' => false, 'codigo' => $this->codigoAtual($admin)])
            ->assertOk()
            ->assertExactJson(['mensagem' => 'Verificação em duas etapas para exportar desativada. Registrado na auditoria.']);

        $this->assertFalse($contexto['rede']->refresh()->exigir_2fa_exportar);
        $this->assertSame(1, Activity::query()->where('description', DescricaoAtividade::RedeDeixouDeExigirDoisFatoresParaExportar->value)->count());

        // O aviso de sucesso aparece na tela recarregada.
        $this->get(route('seguranca.configuracoes'))->assertOk()
            ->assertSee('Verificação em duas etapas para exportar desativada. Registrado na auditoria.');
    }

    public function test_admin_desliga_a_exigencia_obrigatoria(): void
    {
        Mail::fake();
        $contexto = $this->criarRede('a');
        $contexto['rede']->forceFill(['exigir_2fa' => true])->save();
        $outroAdmin = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], PerfilAcesso::ADMIN);
        $this->ativarDoisFatores($outroAdmin);
        $admin = $contexto['usuario'];
        $this->actingAs($admin);
        $this->ativarDoisFatores($admin);

        $this->alterar('dois_fatores_obrigatorio', ['ativa' => false, 'codigo' => $this->codigoAtual($admin)])
            ->assertOk()
            ->assertExactJson(['mensagem' => 'Verificação em duas etapas obrigatória desativada. Registrado na auditoria.']);

        $this->assertFalse($contexto['rede']->refresh()->exigir_2fa);
        $atividade = Activity::query()->where('description', DescricaoAtividade::RedeDeixouDeExigirDoisFatores->value)->sole();
        $this->assertSame($admin->id, (int) $atividade->causer_id);
        $avisados = Mail::sent(AvisoDeSegurancaMailable::class, fn (AvisoDeSegurancaMailable $m) => $m->tipo === TipoAviso::ExigenciaDoisFatoresAlterada)
            ->flatMap(fn ($m) => collect($m->to)->pluck('address'))->all();
        $this->assertSame([$outroAdmin->email], $avisados);
    }

    public function test_mesmo_estado_diz_que_ja_estava_e_nao_grava(): void
    {
        Mail::fake();
        $contexto = $this->adminComDoisFatores();

        $this->alterar('dois_fatores_exportar', ['ativa' => false, 'codigo' => $this->codigoAtual($contexto['usuario'])])
            ->assertOk()
            ->assertExactJson(['mensagem' => 'Verificação em duas etapas para exportar já estava desativada.'])
            ->assertSessionHas('sucesso', 'Verificação em duas etapas para exportar já estava desativada.');

        $contexto['rede']->forceFill(['exigir_2fa_exportar' => true])->save();
        $this->liberarProximoCodigo($contexto['usuario']);

        $this->alterar('dois_fatores_exportar', ['ativa' => true, 'codigo' => $this->codigoAtual($contexto['usuario'])])
            ->assertOk()
            ->assertExactJson(['mensagem' => 'Verificação em duas etapas para exportar já estava ativada.']);

        $this->assertSame(0, $this->atividadesDaRede());
    }

    public function test_codigo_recusado_vai_para_o_canal_seguranca_so_com_ids(): void
    {
        Log::spy();
        Log::shouldReceive('channel')->andReturnSelf();
        $contexto = $this->adminComDoisFatores();
        $errado = $this->codigoErrado($contexto['usuario']);

        $this->alterar('dois_fatores_exportar', ['ativa' => true, 'codigo' => $errado])->assertStatus(422);

        Log::shouldHaveReceived('channel')->with(config('seguranca.log_canal'));
        Log::shouldHaveReceived('warning')->withArgs(function ($mensagem, $ctx) use ($contexto, $errado) {
            return is_array($ctx)
                && ($ctx['evento'] ?? null) === 'seguranca.configuracao_codigo_recusado'
                && ($ctx['usuario_id'] ?? null) === $contexto['usuario']->id
                && ($ctx['rede_id'] ?? null) === $contexto['rede']->id
                && ($ctx['chave'] ?? null) === 'dois_fatores_exportar'
                && ! str_contains(json_encode($ctx), $errado)
                && array_keys($ctx) === ['evento', 'usuario_id', 'rede_id', 'chave'];
        })->once();
    }

    public function test_codigo_ja_usado_tambem_e_registrado(): void
    {
        Log::spy();
        Log::shouldReceive('channel')->andReturnSelf();
        $contexto = $this->adminComDoisFatores();
        $codigo = $this->codigoAtual($contexto['usuario']);

        $this->alterar('dois_fatores_exportar', ['ativa' => true, 'codigo' => $codigo])->assertOk();
        $this->alterar('dois_fatores_exportar', ['ativa' => false, 'codigo' => $codigo])->assertStatus(422);

        Log::shouldHaveReceived('warning')->withArgs(fn ($m, $ctx) => ($ctx['evento'] ?? null) === 'seguranca.configuracao_codigo_recusado')->once();
    }

    public function test_admin_liga_a_exigencia_obrigatoria(): void
    {
        Mail::fake();
        $contexto = $this->adminComDoisFatores();

        $this->alterar('dois_fatores_obrigatorio', ['ativa' => true, 'codigo' => $this->codigoAtual($contexto['usuario'])])
            ->assertOk()
            ->assertExactJson(['mensagem' => 'Verificação em duas etapas obrigatória ativada. Registrado na auditoria.']);

        $this->assertTrue($contexto['rede']->refresh()->exigir_2fa);
        $this->assertFalse($contexto['rede']->exigir_2fa_exportar);
        $this->assertSame(1, Activity::query()->where('description', DescricaoAtividade::RedePassouAExigirDoisFatores->value)->count());

        $this->get(route('seguranca.configuracoes'))->assertOk()->assertSeeInOrder(['data-nivel="forte"', '>Forte<', '70 de 100 pontos'], false);
    }

    // ── Recusas (cada uma deixa o estado igual) ───────────────────────────

    public function test_recusa_sem_2fa_na_conta(): void
    {
        $contexto = $this->criarRedeAutenticada();

        $this->alterar('dois_fatores_exportar', ['ativa' => true, 'codigo' => '123456'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['configuracao' => self::MSG_SEM_2FA]);

        $this->assertEstadoIntacto($contexto['rede']);
    }

    public function test_recusa_codigo_errado(): void
    {
        $contexto = $this->adminComDoisFatores();

        $this->alterar('dois_fatores_exportar', ['ativa' => true, 'codigo' => $this->codigoErrado($contexto['usuario'])])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['codigo' => self::MSG_INVALIDO]);

        $this->assertEstadoIntacto($contexto['rede']);
    }

    public function test_recusa_codigo_ja_usado(): void
    {
        $contexto = $this->adminComDoisFatores();
        $codigo = $this->codigoAtual($contexto['usuario']);

        $this->alterar('dois_fatores_exportar', ['ativa' => true, 'codigo' => $codigo])->assertOk();
        $this->assertTrue($contexto['rede']->refresh()->exigir_2fa_exportar);

        $this->alterar('dois_fatores_exportar', ['ativa' => false, 'codigo' => $codigo])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['codigo' => self::MSG_JA_USADO])
            ->assertJsonPath('restantes', null);

        $this->assertTrue($contexto['rede']->refresh()->exigir_2fa_exportar);
        $this->assertSame(0, Activity::query()->where('description', DescricaoAtividade::RedeDeixouDeExigirDoisFatoresParaExportar->value)->count());
    }

    /**
     * Codigo certo de um passo ja usado: a janela pede para esperar o proximo, mas nao e erro de
     * quem digita — o contador do bloqueio nao anda e a trilha nao ganha a linha de recusa.
     */
    public function test_codigo_ja_usado_nao_conta_para_o_bloqueio(): void
    {
        $contexto = $this->adminComDoisFatores();
        $usuario = $contexto['usuario'];
        $codigo = $this->codigoAtual($usuario);

        $this->alterar('dois_fatores_exportar', ['ativa' => true, 'codigo' => $codigo])->assertOk();
        $this->alterar('dois_fatores_exportar', ['ativa' => false, 'codigo' => $this->codigoErrado($usuario)])
            ->assertJsonPath('restantes', 4);

        // Tres repeticoes (o freio da rota e de 5 por minuto): o contador fica onde estava.
        for ($i = 0; $i < 3; $i++) {
            $this->alterar('dois_fatores_exportar', ['ativa' => false, 'codigo' => $codigo])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['codigo' => self::MSG_JA_USADO])
                ->assertJsonPath('restantes', null);
        }

        $this->assertAuthenticated();
        $this->assertFalse($usuario->refresh()->estaBloqueado());
        $this->assertSame(4, app(ConfirmacaoDeIdentidade::class)->tentativasRestantes($usuario));
        $this->assertSame(1, Activity::query()->where('description', DescricaoAtividade::IdentidadeRecusada->value)->count());
        $this->assertTrue($contexto['rede']->refresh()->exigir_2fa_exportar);
    }

    public function test_recusa_codigo_de_recuperacao(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $recuperacao = $this->ativarDoisFatores($contexto['usuario']);

        foreach ([$recuperacao[0], str_replace('-', '', $recuperacao[1])] as $codigo) {
            $this->alterar('dois_fatores_exportar', ['ativa' => true, 'codigo' => $codigo])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['codigo' => self::MSG_FORMATO]);
        }

        $this->assertEstadoIntacto($contexto['rede']);
        // O codigo de recuperacao continua guardado: a tentativa nao o queimou.
        $this->assertCount(DoisFatoresService::QTD_CODIGOS_RECUPERACAO, $contexto['usuario']->refresh()->two_factor_recovery_codes);
    }

    public function test_recusa_senha_no_lugar_do_codigo(): void
    {
        $contexto = $this->adminComDoisFatores();

        $this->alterar('dois_fatores_exportar', ['ativa' => true, 'codigo' => 'password'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['codigo' => self::MSG_FORMATO]);

        $this->assertEstadoIntacto($contexto['rede']);
    }

    public function test_recusa_formato_invalido(): void
    {
        $contexto = $this->adminComDoisFatores();

        foreach (['12345', '1234567', '12 456', 'abcdef', ''] as $codigo) {
            $this->alterar('dois_fatores_exportar', ['ativa' => true, 'codigo' => $codigo])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['codigo' => self::MSG_FORMATO]);
        }

        $this->assertEstadoIntacto($contexto['rede']);
    }

    public function test_recusa_sem_dizer_se_fica_ativa(): void
    {
        $contexto = $this->adminComDoisFatores();

        foreach ([[], ['ativa' => 'talvez']] as $ativa) {
            $this->alterar('dois_fatores_exportar', $ativa + ['codigo' => $this->codigoAtual($contexto['usuario'])])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['ativa' => 'Informe se a configuração fica ativa ou inativa.']);
        }

        $this->assertEstadoIntacto($contexto['rede']);
    }

    public function test_chave_desconhecida_da_404(): void
    {
        $contexto = $this->adminComDoisFatores();
        $codigo = $this->codigoAtual($contexto['usuario']);

        $this->alterar('inexistente', ['ativa' => true, 'codigo' => $codigo])->assertNotFound();
        // Fora do padrao da rota, nem chega ao controller.
        $this->alterar('Dois-Fatores', ['ativa' => true, 'codigo' => $codigo])->assertNotFound();

        $this->assertEstadoIntacto($contexto['rede']);
        // A 404 vem antes do codigo: ele continua valendo.
        $this->alterar('dois_fatores_exportar', ['ativa' => true, 'codigo' => $codigo])->assertOk();
    }

    public function test_senha_forte_nao_se_altera(): void
    {
        $contexto = $this->adminComDoisFatores();

        $this->alterar('senha_forte', ['ativa' => false, 'codigo' => $this->codigoAtual($contexto['usuario'])])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['configuracao' => self::MSG_SEMPRE_ATIVA]);

        $this->assertEstadoIntacto($contexto['rede']);
    }

    public function test_sexta_tentativa_no_minuto_recebe_429(): void
    {
        $contexto = $this->adminComDoisFatores();
        $errado = $this->codigoErrado($contexto['usuario']);

        // Quatro erros de codigo (o quinto bloquearia a conta) e uma recusa de formato, que nao conta.
        for ($i = 0; $i < 4; $i++) {
            $this->alterar('dois_fatores_exportar', ['ativa' => true, 'codigo' => $errado])->assertUnprocessable();
        }
        $this->alterar('dois_fatores_exportar', ['ativa' => true, 'codigo' => '12'])->assertUnprocessable();

        $this->alterar('dois_fatores_exportar', ['ativa' => true, 'codigo' => $this->codigoAtual($contexto['usuario'])])
            ->assertStatus(429);

        $this->assertEstadoIntacto($contexto['rede']);
    }

    // ── Contador e bloqueio da conta (spec 7.1 e 7.2) ─────────────────────

    public function test_recusa_traz_tentativas_restantes(): void
    {
        $contexto = $this->adminComDoisFatores();
        $errado = $this->codigoErrado($contexto['usuario']);

        $this->alterar('dois_fatores_exportar', ['ativa' => true, 'codigo' => $errado])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['codigo' => self::MSG_INVALIDO])
            ->assertJsonPath('restantes', 4);

        $this->alterar('dois_fatores_exportar', ['ativa' => true, 'codigo' => $errado])
            ->assertJsonPath('restantes', 3);
    }

    public function test_erros_nas_configuracoes_somam_no_contador_da_confirmacao(): void
    {
        $contexto = $this->adminComDoisFatores();
        $usuario = $contexto['usuario'];
        $errado = $this->codigoErrado($usuario);

        // A tela de confirmacao conta os mesmos erros (por conta, nao por sessao).
        for ($i = 0; $i < 2; $i++) {
            $this->post(route('identidade.confirmar.enviar'), ['valor' => $errado])->assertSessionHasErrors('valor');
        }

        foreach ([2, 1] as $restantes) {
            $this->alterar('dois_fatores_exportar', ['ativa' => true, 'codigo' => $errado])
                ->assertUnprocessable()
                ->assertJsonPath('restantes', $restantes);
        }

        $resposta = $this->alterar('dois_fatores_exportar', ['ativa' => true, 'codigo' => $errado]);

        $resposta->assertUnauthorized()
            ->assertJsonPath('encerrada', true)
            ->assertJsonPath('message', app(BloqueioDeConta::class)->mensagem($usuario->refresh()));

        $this->assertGuest();
        $this->assertTrue($usuario->refresh()->estaBloqueado());
        $linha = Atividade::withoutGlobalScopes()
            ->where('description', DescricaoAtividade::ContaBloqueadaPorErrosDeCodigo->value)->first();
        $this->assertNotNull($linha);
        $this->assertSame(OrigemDoBloqueio::Configuracoes->value, $linha->properties['origem']);
        $this->assertEstadoIntacto($contexto['rede']);
    }

    /**
     * A janela das Configuracoes abre dizendo quantas tentativas restam quando o contador da conta
     * ja andou (aqui, no "Confirme que e voce" ou no login): a tela entrega o numero ao JS.
     */
    public function test_tela_entrega_as_tentativas_restantes_a_janela(): void
    {
        $contexto = $this->adminComDoisFatores();
        $errado = $this->codigoErrado($contexto['usuario']);

        $this->get(route('seguranca.configuracoes'))->assertOk()
            ->assertSee('data-restantes="5"', false)
            ->assertSee('data-limite-tentativas="5"', false);

        for ($i = 0; $i < 2; $i++) {
            $this->post(route('identidade.confirmar.enviar'), ['valor' => $errado])->assertSessionHasErrors('valor');
        }

        $this->get(route('seguranca.configuracoes'))->assertOk()
            ->assertSee('data-restantes="3"', false)
            ->assertSee('data-limite-tentativas="5"', false);
    }

    public function test_acerto_zera_o_contador(): void
    {
        $contexto = $this->adminComDoisFatores();
        $errado = $this->codigoErrado($contexto['usuario']);

        for ($i = 0; $i < 3; $i++) {
            $this->alterar('dois_fatores_exportar', ['ativa' => true, 'codigo' => $errado])->assertUnprocessable();
        }
        $this->alterar('dois_fatores_exportar', ['ativa' => true, 'codigo' => $this->codigoAtual($contexto['usuario'])])->assertOk();

        $this->assertSame(5, app(ConfirmacaoDeIdentidade::class)->tentativasRestantes($contexto['usuario']));
    }

    public function test_recusa_de_formato_e_de_alcada_nao_contam(): void
    {
        $contexto = $this->adminComDoisFatores();

        $this->alterar('dois_fatores_exportar', ['ativa' => true, 'codigo' => 'abcdef'])->assertUnprocessable();
        $this->alterar('senha_forte', ['ativa' => false, 'codigo' => $this->codigoAtual($contexto['usuario'])])->assertUnprocessable();

        $this->assertSame(5, app(ConfirmacaoDeIdentidade::class)->tentativasRestantes($contexto['usuario']));
    }

    public function test_sessao_encerrada_responde_401_json(): void
    {
        $contexto = $this->adminComDoisFatores();
        $usuario = $contexto['usuario'];

        // A conta foi bloqueada em outro lugar depois de esta sessao abrir.
        $this->travel(1)->seconds();
        app(BloqueioDeConta::class)->bloquear($usuario, OrigemDoBloqueio::Login);

        $this->alterar('dois_fatores_exportar', ['ativa' => true, 'codigo' => $this->codigoAtual($usuario)])
            ->assertUnauthorized()
            ->assertJsonPath('message', app(BloqueioDeConta::class)->mensagem($usuario->refresh()));

        $this->assertGuest();
        $this->assertEstadoIntacto($contexto['rede']);
    }

    public function test_codigo_com_espaco_muda_a_configuracao(): void
    {
        $contexto = $this->adminComDoisFatores();
        $codigo = $this->codigoAtual($contexto['usuario']);

        $this->alterar('dois_fatores_exportar', ['ativa' => true, 'codigo' => substr($codigo, 0, 3).' '.substr($codigo, 3)])
            ->assertOk();

        $this->assertTrue($contexto['rede']->refresh()->exigir_2fa_exportar);
    }

    // ── Trilha e avisos (spec 8.8) ────────────────────────────────────────

    public function test_mesmo_estado_nao_registra_atividade(): void
    {
        Mail::fake();
        $contexto = $this->criarRede('a');
        $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], PerfilAcesso::ADMIN);
        $this->actingAs($contexto['usuario']);
        $this->ativarDoisFatores($contexto['usuario']);

        $this->alterar('dois_fatores_exportar', ['ativa' => false, 'codigo' => $this->codigoAtual($contexto['usuario'])])
            ->assertOk();

        $this->assertEstadoIntacto($contexto['rede']);
        Mail::assertNothingSent();
    }

    public function test_codigo_errado_so_deixa_a_linha_de_identidade_recusada_e_nao_avisa(): void
    {
        Mail::fake();
        $contexto = $this->criarRede('a');
        $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], PerfilAcesso::ADMIN);
        $this->actingAs($contexto['usuario']);
        $this->ativarDoisFatores($contexto['usuario']);
        $antes = Activity::query()->count();

        $this->alterar('dois_fatores_obrigatorio', ['ativa' => true, 'codigo' => $this->codigoErrado($contexto['usuario'])])
            ->assertUnprocessable();

        // A unica linha nova e a recusa do codigo (mesmo contador da confirmacao); nada de mudanca nem aviso.
        $this->assertSame($antes + 1, Activity::query()->count());
        $this->assertSame(1, Activity::query()->where('description', DescricaoAtividade::IdentidadeRecusada->value)->count());
        $this->assertEstadoIntacto($contexto['rede']);
        Mail::assertNothingSent();
    }

    /**
     * O codigo a cada mudanca substitui a confirmacao de identidade (empilhar as duas pediria o
     * codigo duas vezes) e o limite e por pessoa, num balde so desta rota (spec 8.3).
     */
    public function test_rota_de_mudanca_tem_limite_proprio_e_dispensa_a_confirmacao(): void
    {
        $middlewares = array_map('strval', Route::getRoutes()->getByName('seguranca.configuracoes.alterar')->gatherMiddleware());

        $this->assertContains('throttle:5,1,configuracoes-seguranca', $middlewares);
        $this->assertNotContains('confirmar.identidade', $middlewares);
        $this->assertContains('exigir.2fa', $middlewares);
        $this->assertContains('verificar.rede', $middlewares);
    }

    // ── Isolamento ────────────────────────────────────────────────────────

    public function test_admin_da_rede_a_so_muda_a_rede_a(): void
    {
        Mail::fake();
        $b = $this->criarRede('b');
        $adminB = $b['usuario'];
        $a = $this->criarRede('a');
        $this->actingAs($a['usuario']);
        $this->ativarDoisFatores($a['usuario']);

        $this->alterar('dois_fatores_obrigatorio', ['ativa' => true, 'codigo' => $this->codigoAtual($a['usuario'])])->assertOk();
        $this->liberarProximoCodigo($a['usuario']);
        $this->alterar('dois_fatores_exportar', ['ativa' => true, 'codigo' => $this->codigoAtual($a['usuario'])])->assertOk();

        $this->assertTrue($a['rede']->refresh()->exigir_2fa);
        $this->assertTrue($a['rede']->exigir_2fa_exportar);
        $b['rede']->refresh();
        $this->assertFalse($b['rede']->exigir_2fa);
        $this->assertFalse($b['rede']->exigir_2fa_exportar);
        // Nenhum aviso cruza a rede.
        Mail::assertNotSent(AvisoDeSegurancaMailable::class, fn (AvisoDeSegurancaMailable $m) => $m->hasTo($adminB->email));

        // A tela da rede B continua com a nota dela.
        $this->actingAs($adminB);
        $this->get(route('seguranca.configuracoes'))->assertOk()->assertSee('20 de 100 pontos');
    }

    // ── DoisFatoresService::conferirCodigo ────────────────────────────────

    public function test_conferir_codigo_distingue_valido_invalido_e_ja_usado(): void
    {
        $usuario = $this->criarRede()['usuario'];
        $service = app(DoisFatoresService::class);

        $this->assertSame(ResultadoCodigo::Invalido, $service->conferirCodigo($usuario, '123456'), 'sem 2FA');

        $this->ativarDoisFatores($usuario);
        $codigo = $this->codigoAtual($usuario);

        $this->assertSame(ResultadoCodigo::Invalido, $service->conferirCodigo($usuario, $this->codigoErrado($usuario)));
        $this->assertSame(ResultadoCodigo::Invalido, $service->conferirCodigo($usuario, '12345'));
        $this->assertSame(ResultadoCodigo::Valido, $service->conferirCodigo($usuario, $codigo));
        $this->assertSame(ResultadoCodigo::JaUsado, $service->conferirCodigo($usuario, $codigo));

        // O contrato booleano (login e confirmacao de identidade) continua o mesmo.
        $this->assertFalse($service->verificarCodigo($usuario, $codigo));
        $this->liberarProximoCodigo($usuario);
        $this->assertTrue($service->verificarCodigo($usuario, $codigo));
    }
}
