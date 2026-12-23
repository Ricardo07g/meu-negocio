{{-- 6.11 Rodape. So links da propria pagina e do sistema. --}}
<footer class="mx-auto max-w-6xl px-5">
    <div class="flex flex-col justify-between gap-8 border-t border-linha py-10 text-leitura text-ink-soft sm:flex-row">
        <div class="max-w-[320px]">
            <a href="{{ route('home') }}" class="flex items-center gap-2.5 font-display text-destaque font-extrabold text-ink">
                @include('partials.logo-mark', ['size' => 30])
                Meu Negócio
            </a>
            <p class="mt-2.5">Gestão para pequenos negócios que atendem e vendem todo dia.</p>
        </div>
        <div class="flex gap-14">
            <nav aria-label="Produto">
                <h2 class="mb-2.5 text-rotulo font-bold tracking-[0.1em] text-cinza uppercase">Produto</h2>
                <ul class="grid gap-2 font-semibold text-ink">
                    <li><a href="#recursos" class="hover:text-brand-600">Recursos</a></li>
                    <li><a href="#por-dentro" class="hover:text-brand-600">Por dentro</a></li>
                    <li><a href="#controle-de-acesso" class="hover:text-brand-600">Controle de acesso</a></li>
                    @if($planos->isNotEmpty())
                        <li><a href="#planos" class="hover:text-brand-600">Planos</a></li>
                    @endif
                </ul>
            </nav>
            <nav aria-label="Acesso">
                <h2 class="mb-2.5 text-rotulo font-bold tracking-[0.1em] text-cinza uppercase">Acesso</h2>
                <ul class="grid gap-2 font-semibold text-ink">
                    <li><a href="{{ route('login') }}" class="hover:text-brand-600">Entrar</a></li>
                    <li><a href="{{ route('registrar') }}" class="hover:text-brand-600">Criar conta</a></li>
                </ul>
            </nav>
        </div>
    </div>
    <p class="border-t border-linha py-6 text-sm text-cinza">© {{ \App\Support\Relogio::agora()->year }} Meu Negócio</p>
</footer>
