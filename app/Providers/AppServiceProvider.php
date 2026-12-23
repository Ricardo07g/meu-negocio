<?php

declare(strict_types=1);

namespace App\Providers;

use App\Modules\Agenda\Models\Agendamento;
use App\Modules\Agenda\Policies\AgendamentoPolicy;
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auditoria\Policies\AtividadePolicy;
use App\Modules\Auditoria\Support\{RegistroDeAcessos, RegistroDeNegacoes};
use App\Modules\Auth\Support\{PendenciaDoisFatores, ProvedorDeUsuarios};
use App\Modules\Caixa\Models\Caixa;
use App\Modules\Caixa\Policies\CaixaPolicy;
use App\Modules\Cliente\Models\Cliente;
use App\Modules\Cliente\Policies\ClientePolicy;
use App\Modules\Conta\Models\Conta;
use App\Modules\Conta\Policies\ContaPolicy;
use App\Modules\Despesa\Models\{CategoriaDespesa, Despesa};
use App\Modules\Despesa\Policies\{CategoriaDespesaPolicy, DespesaPolicy};
use App\Modules\Estoque\Models\MovimentoEstoque;
use App\Modules\Estoque\Policies\MovimentoEstoquePolicy;
use App\Modules\FormaPagamento\Models\FormaPagamento;
use App\Modules\FormaPagamento\Policies\FormaPagamentoPolicy;
use App\Modules\Ia\Contracts\Ia;
use App\Modules\Ia\Drivers\{FakeIa, GeminiIa, WorkersAiIa};
use App\Modules\Ia\Models\AnaliseIa;
use App\Modules\Ia\Policies\AnaliseIaPolicy;
use App\Modules\Pagamento\Models\Pagamento;
use App\Modules\Pagamento\Policies\PagamentoPolicy;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\PerfilAcesso\Policies\PerfilAcessoPolicy;
use App\Modules\Produto\Models\{CategoriaProduto, Produto};
use App\Modules\Produto\Policies\{CategoriaProdutoPolicy, ProdutoPolicy};
use App\Modules\Seguranca\Configuracoes\CatalogoDeSeguranca;
use App\Modules\Seguranca\Configuracoes\Itens\{ComputadorAutorizado, ConfirmacaoDaRede, DoisFatoresObrigatorio, SenhaForte, TrocaDeSenhaPeriodica};
use App\Modules\Seguranca\Models\AutorizacaoDeComputador;
use App\Modules\Seguranca\Policies\AutorizacaoDeComputadorPolicy;
use App\Modules\Servico\Models\Servico;
use App\Modules\Servico\Policies\ServicoPolicy;
use App\Modules\Tenant\Models\{Empresa, Fatura, Rede};
use App\Modules\Tenant\Policies\{EmpresaPolicy, FaturaPolicy, RedePolicy};
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Usuario\Policies\UsuarioPolicy;
use App\Modules\Venda\Models\{AprovacaoDeDesconto, VendaEtapas, VendaProduto};
use App\Modules\Venda\Policies\{AprovacaoDeDescontoPolicy, VendaEtapasPolicy, VendaProdutoPolicy};
use App\Support\GuardaDeDebug;
use Illuminate\Auth\Events\{Authenticated, Login, Logout, PasswordReset, Verified};
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Mail\Markdown;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\{Auth, Blade, Context, Event, Gate, RateLimiter, Route};
use Illuminate\Support\{ServiceProvider, Str};
use Illuminate\Validation\Rules\Password;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Map Model => Policy. Auto-discovery nao encontra policies em App\Modules\{X}\Policies,
     * por isso o registro e explicito.
     */
    protected array $policies = [
        Agendamento::class => AgendamentoPolicy::class,
        AnaliseIa::class => AnaliseIaPolicy::class,
        AprovacaoDeDesconto::class => AprovacaoDeDescontoPolicy::class,
        Atividade::class => AtividadePolicy::class,
        AutorizacaoDeComputador::class => AutorizacaoDeComputadorPolicy::class,
        Caixa::class => CaixaPolicy::class,
        CategoriaDespesa::class => CategoriaDespesaPolicy::class,
        CategoriaProduto::class => CategoriaProdutoPolicy::class,
        Cliente::class => ClientePolicy::class,
        Conta::class => ContaPolicy::class,
        Despesa::class => DespesaPolicy::class,
        Empresa::class => EmpresaPolicy::class,
        Fatura::class => FaturaPolicy::class,
        FormaPagamento::class => FormaPagamentoPolicy::class,
        MovimentoEstoque::class => MovimentoEstoquePolicy::class,
        Pagamento::class => PagamentoPolicy::class,
        PerfilAcesso::class => PerfilAcessoPolicy::class,
        Produto::class => ProdutoPolicy::class,
        Rede::class => RedePolicy::class,
        Servico::class => ServicoPolicy::class,
        Usuario::class => UsuarioPolicy::class,
        VendaEtapas::class => VendaEtapasPolicy::class,
        VendaProduto::class => VendaProdutoPolicy::class,
    ];

    public function register(): void
    {
        // Catalogo das configuracoes de seguranca da rede: a ordem aqui e a da tela.
        $this->app->singleton(CatalogoDeSeguranca::class, fn ($app): CatalogoDeSeguranca => new CatalogoDeSeguranca([
            new SenhaForte,
            $app->make(DoisFatoresObrigatorio::class),
            $app->make(ConfirmacaoDaRede::class),
            $app->make(TrocaDeSenhaPeriodica::class),
            // Opcional, fora da nota (ADR-0037).
            $app->make(ComputadorAutorizado::class),
        ]));

        // Provedor de IA por config. Trocar de modelo e trocar `IA_DRIVER` — nenhum
        // service, tela ou teste conhece o provedor, so o contrato.
        $this->app->bind(Ia::class, fn (): Ia => match ((string) config('ia.driver')) {
            'gemini' => new GeminiIa,
            'fake' => new FakeIa,
            default => new WorkersAiIa,
        });
    }

    public function boot(): void
    {
        GuardaDeDebug::aplicar($this->app);

        // Regra unica de senha do sistema (registro, redefinicao, Admin e Meu Perfil).
        Password::defaults(fn () => Password::min(10)->letters()->numbers());

        // Provedor Eloquent que nao conta "refazer o hash da mesma senha" como troca (ADR-0034).
        Auth::provider('usuarios', fn ($app, array $config) => new ProvedorDeUsuarios($app['hash'], $config['model']));

        foreach ($this->policies as $model => $policy) {
            Gate::policy($model, $policy);
        }

        Route::resourceVerbs([
            'create' => 'novo',
            'edit' => 'editar',
        ]);

        Paginator::useBootstrapFive();

        // E-mail em Markdown: o que entra por `{{ }}` (nome digitado pelo usuario, por exemplo)
        // tambem nao vira sintaxe Markdown — link, imagem ou HTML ficam como texto.
        Markdown::withSecuredEncoding();

        // `<script @nonce>`: o nonce da CSP desta requisicao (ADR-0023). Todo <script>
        // inline precisa dele, ou o navegador nao executa. Sem CSP ativa, nao emite nada.
        Blade::directive('nonce', fn (): string => '<?php if ($__cspNonce = \Illuminate\Support\Facades\Vite::cspNonce()) { echo \'nonce="\'.e($__cspNonce).\'"\'; } ?>');

        // Ids do tenant em toda linha de log (so ids, nunca e-mail/nome). `Authenticated`
        // dispara no setUser: cobre login, sessao reaproveitada e actingAs.
        Event::listen(Authenticated::class, function (Authenticated $evento): void {
            Context::add('usuario_id', $evento->user->getAuthIdentifier());
            Context::add('rede_id', $evento->user->rede_id ?? null);
        });

        // Sair limpa os ids: o resto da requisicao (e jobs) nao herda o tenant de quem saiu.
        Event::listen(Logout::class, function (): void {
            Context::forget(['usuario_id', 'rede_id', 'empresa_id']);
        });

        // Acessos na trilha de auditoria (log `acessos`). Listener explicito: auto-discovery
        // so ve app/Listeners, nao os modulos.
        Event::listen(Login::class, [RegistroDeAcessos::class, 'entrou']);
        Event::listen(Logout::class, [RegistroDeAcessos::class, 'saiu']);
        Event::listen(PasswordReset::class, [RegistroDeAcessos::class, 'redefiniuASenha']);
        Event::listen(Verified::class, [RegistroDeAcessos::class, 'confirmouOEmail']);

        // Acao negada (403 de Policy/Gate de quem esta logado) na trilha. Callback que devolve
        // null deixa o Handler seguir com a resposta de sempre (ADR-0026). Aqui e nao em
        // bootstrap/app.php: o arquivo conflita com a main.
        $this->app->make(ExceptionHandler::class)->renderable(function (HttpException $e, Request $request): null {
            RegistroDeNegacoes::registrar($e, $request);

            return null;
        });

        // Desafio do 2FA (ADR-0022): 10/min por login pendente + IP e 30/min por IP. So por IP, a
        // 11a pessoa da mesma clinica tomava 429 com o codigo certo quando a rede exige 2FA (todo
        // login passa por aqui). A protecao de verdade e o teto de erros da pendencia
        // (PendenciaDoisFatores); este limite so segura rajada. Sem pendencia, o balde e o do IP.
        RateLimiter::for('dois-fatores', function (Request $request): array {
            $pendente = (new PendenciaDoisFatores($request->session()))->idPendente() ?? '-';

            return [
                Limit::perMinute(10)->by('2fa|'.$pendente.'|'.$request->ip()),
                Limit::perMinute(30)->by('2fa-ip|'.$request->ip()),
            ];
        });

        // Login: 5 tentativas por minuto por PESSOA (e-mail + IP) e 20 por IP. O `throttle:5,1`
        // antigo era so por IP — e compartilhado com registro e recuperacao —, entao a sexta
        // pessoa da mesma clinica (mesmo Wi-Fi) tomava 429 com a senha certa. O teto por IP
        // segura a varredura de muitos e-mails a partir de um endereco.
        // A chave le o e-mail ANTES da validacao: valor que nao e texto (lista) vira vazio em vez de 500.
        RateLimiter::for('login', function (Request $request): array {
            $email = $request->input('email');
            $email = is_string($email) ? Str::transliterate(Str::lower(trim(mb_substr($email, 0, 255)))) : '';

            return [
                Limit::perMinute(5)->by('login|'.$email.'|'.$request->ip()),
                Limit::perMinute(20)->by('login-ip|'.$request->ip()),
            ];
        });
    }
}
