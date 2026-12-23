@php
    $perfilAcesso = $perfilAcesso ?? null;
    $perfilPermissoes = $perfilPermissoes ?? [];
    $isAdmin = $perfilAcesso && $perfilAcesso->rede_id === null;
    // Limite e permissao de aprovar desconto: so o Admin de sistema mexe (ADR-0039/0040).
    $podePoderDesconto = auth()->user()->can('alterarPoderSobreDesconto', \App\Modules\PerfilAcesso\Models\PerfilAcesso::class);
    $aprovarDesconto = \App\Modules\PerfilAcesso\Models\PerfilAcesso::APROVAR_DESCONTO;
@endphp

<div class="card stretch stretch-full">
    <div class="card-header">
        <h5 class="card-title">{{ $perfilAcesso ? 'Editar Perfil de Acesso' : 'Cadastrar Perfil de Acesso' }}</h5>
    </div>
    <div class="card-body">
        <div class="row mb-4">
            <div class="col-md-4">
                <label class="form-label">Nome do Perfil <span class="text-danger">*</span></label>
                <input type="text" name="name" class="form-control @error('name') is-invalid @enderror"
                    value="{{ old('name', $perfilAcesso->name ?? '') }}" required {{ $isAdmin ? 'readonly' : '' }}>
                @error('name') <div class="invalid-feedback">{{ $message }}</div> @enderror
            </div>
            @unless($isAdmin)
                {{-- Limite de desconto (spec 2026-12-22, secao 9): so o Admin de sistema o define. --}}
                <div class="col-md-4">
                    <label class="form-label" for="limite_desconto">Limite de desconto (%)</label>
                    @if($podePoderDesconto)
                        <input type="number" name="limite_desconto" id="limite_desconto" min="0" max="100" step="0.5"
                            class="form-control @error('limite_desconto') is-invalid @enderror"
                            value="{{ old('limite_desconto', $perfilAcesso ? (float) $perfilAcesso->limite_desconto : 0) }}">
                        @error('limite_desconto') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        <small class="text-muted d-block mt-1">Quanto quem tem este perfil pode dar de desconto numa venda sem pedir a ninguém e, com a permissão Aprovação de desconto, aprovar dos outros. 0 = nenhum.</small>
                    @else
                        <input type="text" id="limite_desconto" class="form-control" data-limite-somente-leitura disabled
                            value="{{ $perfilAcesso?->limiteDeDescontoTexto() ?? '0%' }}">
                        <small class="text-muted d-block mt-1"><i class="feather-lock me-1"></i>Só um administrador muda o limite de desconto.</small>
                    @endif
                </div>
            @endunless
        </div>

        <h6 class="fw-bold mb-3">Permissões</h6>

        @php $marcadas = collect(old('permissoes', $perfilPermissoes)); @endphp

        @foreach ($permissoes as $modulo => $info)
            @php
                $totalPerm = $info['permissoes']->count();
                $selecionadas = $info['permissoes']->pluck('name')->intersect($marcadas)->count();
                $algumaSelecionada = $selecionadas > 0;
                $todasSelecionadas = $selecionadas === $totalPerm;
                $collapseId = 'perm-modulo-'.$modulo;
                $travado = $modulo === 'desconto' && ! $podePoderDesconto;
            @endphp

            <div class="card border mb-3">
                <div class="card-header py-2 px-3 bg-light js-collapse-toggle"
                     style="cursor:pointer;"
                     data-collapse-target="#{{ $collapseId }}"
                     aria-expanded="true"
                     aria-controls="{{ $collapseId }}">
                    <div class="d-flex align-items-center justify-content-between w-100">
                        <div class="d-flex align-items-center gap-2">
                            <input class="form-check-input mt-0"
                                   type="checkbox"
                                   id="master-{{ $modulo }}"
                                   data-master-modulo="{{ $modulo }}"
                                   title="Marcar/desmarcar todas as permissões deste módulo"
                                   @checked($todasSelecionadas) @disabled($travado)>
                            <i class="{{ $info['icone'] }} fs-18 text-primary"></i>
                            <span class="fw-semibold">{{ $info['label'] }}</span>
                            <span class="badge bg-soft-primary text-primary ms-2"
                                  data-contador-modulo="{{ $modulo }}">
                                {{ $selecionadas }}/{{ $totalPerm }}
                            </span>
                        </div>
                        <i class="feather-chevron-down fs-14 text-muted js-collapse-chevron"></i>
                    </div>
                </div>
                <div class="collapse show" id="{{ $collapseId }}">
                    <div class="card-body py-3">
                        @if ($info['descricao'])
                            <p class="text-muted fs-12 mb-2">{{ $info['descricao'] }}</p>
                        @endif
                        <div class="row g-2">
                            @foreach ($info['permissoes'] as $perm)
                                <div class="col-md-3 col-sm-6 col-12">
                                    <div class="form-check">
                                        <input type="checkbox"
                                               name="permissoes[]"
                                               value="{{ $perm['name'] }}"
                                               class="form-check-input"
                                               data-modulo="{{ $modulo }}"
                                               @if($perm['name'] === $aprovarDesconto) data-aprovar-desconto @endif
                                               id="perm_{{ $perm['id'] }}"
                                               @checked($travado ? in_array($perm['name'], $perfilPermissoes, true) : $marcadas->contains($perm['name'])) @disabled($travado)>
                                        <label class="form-check-label" for="perm_{{ $perm['id'] }}">
                                            {{ $perm['rotulo'] }}
                                        </label>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                        @if($travado)
                            {{-- Caixa desabilitada nao vai no envio: sem este campo, salvar o perfil tiraria a permissao. --}}
                            @if(in_array($aprovarDesconto, $perfilPermissoes, true))
                                <input type="hidden" name="permissoes[]" value="{{ $aprovarDesconto }}">
                            @endif
                            <small class="text-muted d-block mt-2"><i class="feather-lock me-1"></i>Só um administrador muda quem aprova desconto.</small>
                        @elseif($modulo === 'desconto')
                            <div class="alert alert-warning py-2 px-3 fs-13 mt-3 mb-0" data-aviso-aprova-nada hidden>
                                <i class="feather-alert-triangle me-1"></i>O limite de desconto está em 0%: com ele, este perfil não vai conseguir aprovar nada.
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        @endforeach
    </div>
</div>

<x-form-botoes :voltar="route('perfis-acesso.index')" />

@push('css')
<style>
    /* Chevron acompanha estado de expansao do header. */
    .js-collapse-toggle .js-collapse-chevron {
        transition: transform .2s ease;
    }
    .js-collapse-toggle[aria-expanded="false"] .js-collapse-chevron {
        transform: rotate(-90deg);
    }
</style>
@endpush

@push('js')
<script @nonce>
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.js-collapse-toggle[data-collapse-target]').forEach(function (header) {
        const collapseEl = document.querySelector(header.getAttribute('data-collapse-target'));
        if (! collapseEl) return;

        header.addEventListener('click', function (event) {
            if (event.target.closest('input[data-master-modulo]')) return;
            bootstrap.Collapse.getOrCreateInstance(collapseEl, { toggle: false }).toggle();
        });

        collapseEl.addEventListener('shown.bs.collapse', function () {
            header.setAttribute('aria-expanded', 'true');
        });
        collapseEl.addEventListener('hidden.bs.collapse', function () {
            header.setAttribute('aria-expanded', 'false');
        });
    });

    document.querySelectorAll('input[data-master-modulo]').forEach(function (master) {
        const modulo = master.dataset.masterModulo;
        const filhos = document.querySelectorAll('input[data-modulo="' + modulo + '"]');
        const contador = document.querySelector('[data-contador-modulo="' + modulo + '"]');
        const collapseEl = document.getElementById('perm-modulo-' + modulo);

        function atualizar() {
            const marcadas = Array.from(filhos).filter(function (c) { return c.checked; }).length;
            const total = filhos.length;
            if (contador) contador.textContent = marcadas + '/' + total;
            master.checked = total > 0 && marcadas === total;
            master.indeterminate = marcadas > 0 && marcadas < total;
        }

        function expandirSeColapsado() {
            if (! collapseEl || collapseEl.classList.contains('show')) return;
            // Cria instancia sem auto-toggle e abre programaticamente.
            bootstrap.Collapse.getOrCreateInstance(collapseEl, { toggle: false }).show();
        }

        master.addEventListener('change', function () {
            filhos.forEach(function (c) { c.checked = master.checked; });
            atualizar();
            expandirSeColapsado();
        });

        filhos.forEach(function (c) {
            c.addEventListener('change', atualizar);
        });

        atualizar();
    });

    // "Aprovar" com limite 0%: a pessoa veria os pedidos sumirem, sem poder aprovar nenhum.
    const aprovar = document.querySelector('[data-aprovar-desconto]');
    const limite = document.getElementById('limite_desconto');
    const avisoAprovaNada = document.querySelector('[data-aviso-aprova-nada]');

    if (aprovar && limite && avisoAprovaNada) {
        const avisar = function () {
            avisoAprovaNada.hidden = ! aprovar.checked || (parseFloat(limite.value) || 0) > 0;
        };

        // No document: o "marcar todas" do grupo muda a caixa sem disparar o evento dela.
        document.addEventListener('change', avisar);
        limite.addEventListener('input', avisar);
        avisar();
    }
});
</script>
@endpush
