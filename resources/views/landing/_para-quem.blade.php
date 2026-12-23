{{-- 6.3 Para quem e. --}}
<section class="mx-auto max-w-6xl px-5 pb-16" aria-labelledby="para-quem-titulo">
    <h2 id="para-quem-titulo" class="mb-4 text-center text-leitura font-semibold text-cinza">Feito para quem atende e vende todo dia</h2>
    <ul class="flex flex-wrap justify-center gap-3">
        @foreach(['cruz' => 'Clínicas de estética e fisioterapia', 'tesoura' => 'Salões e barbearias', 'maos' => 'Massoterapia', 'pessoa' => 'Profissionais autônomos'] as $icone => $rotulo)
            <li class="inline-flex items-center gap-2.5 rounded-full border border-linha bg-white py-2.5 pr-5 pl-2.5 text-leitura font-bold shadow-sm">
                <span class="inline-flex h-9 w-9 items-center justify-center rounded-full bg-brand-50 text-brand-600"><x-landing.icone :nome="$icone" :tamanho="18" /></span>{{ $rotulo }}
            </li>
        @endforeach
    </ul>
</section>
