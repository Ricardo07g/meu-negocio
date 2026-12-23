@extends('layouts.app')

@section('titulo', 'Reagendar - Meu Negócio')
@section('titulo-pagina', 'Reagendar')
@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('agenda.index') }}">Agenda</a></li>
    <li class="breadcrumb-item active">Reagendar</li>
@endsection

@section('content')
    <form action="{{ route('agenda.update', $agendamento) }}" method="POST" data-agenda-edicao>
        @csrf @method('PUT')

        @include('agenda::_form', ['entidade' => $agendamento, 'vendido' => $vendido])

        <x-form-botoes :voltar="route('agenda.index')" />
    </form>
@endsection

@push('js')
<script @nonce>
    // O termino acompanha a tela, e o servidor grava o que ela mostra: mudar o inicio desloca o
    // termino mantendo a duracao; trocar o servico recalcula pela duracao dele.
    (() => {
        const form = document.querySelector('form[data-agenda-edicao]');
        if (!form) return;
        const inicio = form.querySelector('[name=inicio]');
        const fim = form.querySelector('[name=fim]');
        const servico = form.querySelector('[name=servico_id]');
        // datetime-local sem fuso: a conta e em minutos de relogio de parede.
        const minutos = (valor) => {
            const m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/.exec(valor || '');
            return m ? Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5]) / 60000 : null;
        };
        const campo = (total) => new Date(total * 60000).toISOString().slice(0, 16);

        let anterior = minutos(inicio.value);
        inicio.addEventListener('change', () => {
            const novo = minutos(inicio.value);
            const termino = minutos(fim.value);
            if (novo !== null && anterior !== null && termino !== null) {
                fim.value = campo(termino + (novo - anterior));
            }
            anterior = novo;
        });
        servico.addEventListener('change', () => {
            const duracao = Number(servico.selectedOptions[0]?.dataset.duracao);
            const comeco = minutos(inicio.value);
            if (comeco !== null && duracao > 0) {
                fim.value = campo(comeco + duracao);
            }
        });
    })();
</script>
@endpush
