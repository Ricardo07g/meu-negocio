{{-- 6.1 Cabecalho fixo. No celular: logo, "Entrar" visivel e o menu (ancoras + "Criar conta gratis"). --}}
@php
    $ancoras = ['#recursos' => 'Recursos', '#por-dentro' => 'Por dentro', '#controle-de-acesso' => 'Controle de acesso'];
    if ($planos->isNotEmpty()) {
        $ancoras['#planos'] = 'Planos';
    }
    $ancoras['#duvidas'] = 'Dúvidas';
@endphp
<header data-landing-header class="fixed inset-x-0 top-0 z-50 bg-white/80 backdrop-blur transition-shadow duration-300">
    <nav class="mx-auto flex max-w-6xl items-center justify-between gap-3 px-5 py-3.5" aria-label="Principal">
        <a href="{{ route('home') }}" class="flex shrink-0 items-center gap-2.5">
            @include('partials.logo-mark', ['size' => 36])
            <span class="font-display text-[19px] font-extrabold tracking-tight text-ink">Meu Negócio</span>
        </a>
        <div class="hidden items-center gap-6 lg:flex">
            @foreach($ancoras as $href => $rotulo)
                <a href="{{ $href }}" class="text-leitura font-semibold text-ink-soft transition hover:text-ink">{{ $rotulo }}</a>
            @endforeach
        </div>
        <div class="flex items-center gap-2">
            <a href="{{ route('login') }}" class="mn-pilula mn-pilula-borda h-alvo px-5 text-leitura" data-entrar-cabecalho>Entrar</a>
            <a href="{{ route('registrar') }}" class="mn-pilula mn-pilula-solida hidden h-alvo px-5 text-leitura sm:inline-flex">Criar conta grátis</a>
            <button type="button" data-nav-toggle aria-expanded="false" aria-controls="menu-celular" class="inline-flex h-alvo w-alvo items-center justify-center rounded-full text-ink transition hover:bg-brand-50 lg:hidden">
                <x-landing.icone nome="menu" />
                <span class="sr-only">Abrir o menu</span>
            </button>
        </div>
    </nav>
    <div id="menu-celular" data-mobile-nav class="hidden border-t border-linha bg-white px-5 pb-5 lg:hidden">
        <div class="flex flex-col py-2">
            @foreach($ancoras as $href => $rotulo)
                <a href="{{ $href }}" class="rounded-xl px-3 py-3 text-base font-semibold text-ink transition hover:bg-fundo">{{ $rotulo }}</a>
            @endforeach
        </div>
        <a href="{{ route('registrar') }}" class="mn-pilula mn-pilula-solida h-botao w-full text-base">Criar conta grátis</a>
    </div>
</header>
