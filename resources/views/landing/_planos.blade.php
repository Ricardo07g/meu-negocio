{{--
    6.8 Planos. Preco e pessoas vem da tabela `planos` (a pagina nao desmente o sistema). Sem os dois
    planos, a secao nao aparece (PaginaInicialController).
--}}
@if($planos->isNotEmpty())
    @php
        $gratis = $planos[\App\Modules\Tenant\Models\Plano::GRATIS];
        $pro = $planos[\App\Modules\Tenant\Models\Plano::PRO];
        $preco = fn ($plano) => (float) $plano->preco_por_licenca > 0 ? 'R$ '.number_format((float) $plano->preco_por_licenca, 2, ',', '.') : 'R$ 0';
        $item = 'flex gap-2.5';
    @endphp
    <section id="planos" class="mn-malha py-20 sm:py-24">
        <div class="mx-auto max-w-6xl px-5">
            <div class="mx-auto mb-12 max-w-[720px] text-center">
                <span class="mn-rotulo">Planos</span>
                <h2 class="mn-titulo-secao">Comece grátis. Cresça quando precisar.</h2>
                <p class="mn-lead">Cada unidade tem o seu plano. A conta nasce com 15 dias do Pro para você testar tudo.</p>
            </div>
            <div class="mx-auto grid max-w-[900px] gap-6 md:grid-cols-2">
                <article class="rounded-cartao border-[1.5px] border-linha bg-white p-8">
                    <h3 class="font-display text-2xl font-extrabold">Grátis</h3>
                    <div class="mt-2.5 mb-0.5 font-display text-[44px] font-extrabold">{{ $preco($gratis) }}</div>
                    <p class="mb-5 text-leitura text-ink-soft">Para começar a organizar uma unidade.</p>
                    <ul class="mb-7 grid gap-2.5 text-base">
                        @foreach(['Agenda e vendas', 'Clientes, serviços e produtos', 'Até '.$gratis->max_usuarios.' pessoas usando'] as $linha)
                            <li class="{{ $item }}"><span class="mt-0.5 text-accent"><x-landing.icone nome="check" :tamanho="18" /></span>{{ $linha }}</li>
                        @endforeach
                    </ul>
                    <a href="{{ route('registrar') }}" class="mn-pilula mn-pilula-borda h-botao w-full text-base">Criar conta grátis</a>
                </article>
                <article class="relative rounded-cartao border-2 border-brand-500 bg-white p-8 shadow-2xl shadow-brand-600/15">
                    <span class="absolute -top-3.5 left-8 rounded-full bg-brand-500 px-3 py-1 text-rotulo font-extrabold text-white">Mais completo</span>
                    <h3 class="font-display text-2xl font-extrabold">Pro</h3>
                    <div class="mt-2.5 mb-0.5 font-display text-[44px] font-extrabold">{{ $preco($pro) }} <span class="font-sans text-base font-semibold text-cinza">por unidade, por mês</span></div>
                    <p class="mb-5 text-leitura text-ink-soft">Tudo do Grátis, mais o controle do dinheiro.</p>
                    <ul class="mb-7 grid gap-2.5 text-base">
                        @foreach(['Financeiro: a receber, a pagar e caixa', 'Estoque com baixa automática', 'Análise da carteira por IA', 'Até '.$pro->max_usuarios.' pessoas usando'] as $linha)
                            <li class="{{ $item }}"><span class="mt-0.5 text-accent"><x-landing.icone nome="check" :tamanho="18" /></span>{{ $linha }}</li>
                        @endforeach
                    </ul>
                    <a href="{{ route('registrar') }}" class="mn-pilula mn-pilula-solida h-botao w-full text-base">Testar 15 dias grátis</a>
                </article>
            </div>
        </div>
    </section>
@endif
