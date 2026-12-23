{{-- 6.9 Duvidas: <details> abre e fecha sem JavaScript; a primeira vem aberta. --}}
@php
    $duvidas = [
        'Como funciona o teste grátis?' => 'A conta nasce com 15 dias do plano Pro. Quando o teste acaba, ela passa para o plano Grátis sem apagar nada do que você cadastrou.',
        'Preciso instalar alguma coisa?' => 'Não. O Meu Negócio funciona no navegador do computador, do tablet ou do celular. É só entrar com o seu e-mail e a sua senha.',
        'Funciona no celular?' => 'Sim. As telas se ajustam ao aparelho, então dá para consultar a agenda e registrar uma venda pelo celular.',
        'Posso ter mais de uma unidade?' => 'Pode. Uma conta reúne várias unidades: clientes, serviços e produtos são compartilhados, e agenda, caixa e financeiro ficam separados por unidade. Cada unidade tem o seu plano.',
        'Como controlo quem acessa?' => 'O administrador cadastra cada pessoa com um perfil de acesso, que define o que ela vê e pode fazer. Ele também pode exigir o código do celular para entrar, limitar o acesso aos computadores aprovados e desligar o acesso de quem saiu da equipe.',
    ];
    if ($planos->isNotEmpty()) {
        $duvidas['Quantas pessoas podem usar?'] = 'No plano Grátis, até '.$planos[\App\Modules\Tenant\Models\Plano::GRATIS]->max_usuarios.' pessoas por unidade. No Pro, até '.$planos[\App\Modules\Tenant\Models\Plano::PRO]->max_usuarios.'.';
    }
@endphp
<section id="duvidas" class="mx-auto max-w-6xl px-5 py-20 sm:py-24">
    <div class="mx-auto mb-11 max-w-[720px] text-center">
        <span class="mn-rotulo">Dúvidas</span>
        <h2 class="mn-titulo-secao">Perguntas frequentes</h2>
    </div>
    <div class="mx-auto grid max-w-[980px] items-start gap-3.5 md:grid-cols-2">
        @foreach($duvidas as $pergunta => $resposta)
            <details{{ $loop->first ? ' open' : '' }} class="group rounded-3xl border-[1.5px] border-linha bg-white px-5 py-1 open:border-brand-200 open:bg-brand-50/40">
                <summary class="flex min-h-botao cursor-pointer list-none items-center justify-between gap-3 py-3 text-destaque font-bold [&::-webkit-details-marker]:hidden">
                    {{ $pergunta }}
                    <span class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-brand-50 text-xl font-bold text-brand-600 transition group-open:rotate-45" aria-hidden="true">+</span>
                </summary>
                <p class="pb-4 text-base text-ink-soft">{{ $resposta }}</p>
            </details>
        @endforeach
    </div>
</section>
