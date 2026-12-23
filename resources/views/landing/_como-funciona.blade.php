{{-- 6.6 Como funciona. --}}
<section id="como-funciona" class="mx-auto max-w-6xl px-5 py-20 sm:py-24">
    <div class="mx-auto mb-12 max-w-[720px] text-center">
        <span class="mn-rotulo">Como funciona</span>
        <h2 class="mn-titulo-secao">Comece em três passos</h2>
    </div>
    <ol class="relative grid gap-10 md:grid-cols-3 md:gap-6 md:mn-passos-linha">
        @foreach([
            ['Crie sua conta', 'Em um minuto. Ela já nasce com exemplos para você explorar sem medo.'],
            ['Cadastre sua equipe', 'Serviços, produtos e as pessoas que atendem, cada uma com o seu perfil de acesso.'],
            ['Atenda e acompanhe', 'Agende, venda e veja o caixa e o financeiro se atualizarem sozinhos.'],
        ] as $i => [$titulo, $texto])
            <li class="mn-reveal relative text-center">
                <span class="inline-flex h-14 w-14 items-center justify-center rounded-full bg-brand-500 font-display text-[22px] font-bold text-white shadow-lg ring-8 shadow-brand-500/30 ring-white">{{ $i + 1 }}</span>
                <h3 class="mt-5 mb-1.5 font-display text-[21px] font-extrabold">{{ $titulo }}</h3>
                <p class="mx-auto max-w-[290px] text-base text-ink-soft">{{ $texto }}</p>
            </li>
        @endforeach
    </ol>
</section>
