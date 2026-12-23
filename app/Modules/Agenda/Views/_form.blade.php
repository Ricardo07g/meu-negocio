@php $entidade = $entidade ?? null; $vendido = $vendido ?? false; @endphp

<div class="card stretch stretch-full">
    <div class="card-header">
        <h5 class="card-title">Reagendar Agendamento</h5>
    </div>
    <div class="card-body">
        @if($vendido)
        <div class="alert alert-warning d-flex align-items-center mb-4" role="note">
            <i class="feather-info me-2"></i>Atendimento já vendido: o serviço e o cliente não mudam pela agenda. Dá para remarcar, trocar o atendente e anotar.
        </div>
        @endif
        <div class="row mb-4">
            <div class="col-md-6">
                <label class="form-label">Cliente <span class="text-danger">*</span></label>
                <select name="cliente_id" @disabled($vendido) class="form-select @error('cliente_id') is-invalid @enderror" required>
                    <option value="">Selecione...</option>
                    @foreach($clientes as $cliente)
                        <option value="{{ $cliente->id }}" {{ old('cliente_id', $entidade?->cliente_id) == $cliente->id ? 'selected' : '' }}>{{ $cliente->nome }}</option>
                    @endforeach
                </select>
                @error('cliente_id') <div class="invalid-feedback">{{ $message }}</div> @enderror
            </div>
            <div class="col-md-6">
                <label class="form-label">Serviço <span class="text-danger">*</span></label>
                <select name="servico_id" @disabled($vendido) class="form-select @error('servico_id') is-invalid @enderror" required>
                    <option value="">Selecione...</option>
                    @foreach($servicos as $servico)
                        <option value="{{ $servico->id }}" data-duracao="{{ $servico->duracao }}" {{ old('servico_id', $entidade?->servico_id) == $servico->id ? 'selected' : '' }}>{{ $servico->nome }}</option>
                    @endforeach
                </select>
                @error('servico_id') <div class="invalid-feedback">{{ $message }}</div> @enderror
            </div>
        </div>
        <div class="row mb-4">
            <div class="col-md-4">
                <label class="form-label">Atendente <span class="text-danger">*</span></label>
                <select name="atendente_id" class="form-select @error('atendente_id') is-invalid @enderror" required>
                    <option value="">Selecione...</option>
                    @foreach($atendentes as $atendente)
                        <option value="{{ $atendente->id }}" {{ old('atendente_id', $entidade?->atendente_id) == $atendente->id ? 'selected' : '' }}>{{ $atendente->nomeNaLista() }}</option>
                    @endforeach
                </select>
                @error('atendente_id') <div class="invalid-feedback">{{ $message }}</div> @enderror
            </div>
            <div class="col-md-4">
                <label class="form-label">Início <span class="text-danger">*</span></label>
                <input type="datetime-local" name="inicio" class="form-control @error('inicio') is-invalid @enderror" value="{{ old('inicio', $entidade?->inicio?->format('Y-m-d\TH:i')) }}" required>
                @error('inicio') <div class="invalid-feedback">{{ $message }}</div> @enderror
            </div>
            <div class="col-md-4">
                <label class="form-label">Fim <small class="text-muted">(vazio: pela duração do serviço)</small></label>
                <input type="datetime-local" name="fim" class="form-control @error('fim') is-invalid @enderror" value="{{ old('fim', $entidade?->fim?->format('Y-m-d\TH:i')) }}">
                @error('fim') <div class="invalid-feedback">{{ $message }}</div> @enderror
            </div>
        </div>
        @can('forcarHorario', \App\Modules\Agenda\Models\Agendamento::class)
        <div class="row mb-4">
            <div class="col-md-12">
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" name="forcar_horario" value="1"
                           id="forcarHorario" {{ old('forcar_horario', $entidade?->fora_expediente) ? 'checked' : '' }}>
                    <label class="form-check-label" for="forcarHorario">
                        Encaixe fora do expediente
                        <span class="d-block fs-12 text-muted">
                            Marque para agendar em horário que a unidade não atende. O atendimento fica sinalizado na agenda.
                        </span>
                    </label>
                </div>
            </div>
        </div>
        @endcan

        <div class="row mb-4">
            <div class="col-md-12">
                <label class="form-label">Observações</label>
                <textarea name="observacoes" class="form-control @error('observacoes') is-invalid @enderror" rows="3" placeholder="Observações sobre este agendamento...">{{ old('observacoes', $entidade?->observacoes) }}</textarea>
                @error('observacoes') <div class="invalid-feedback">{{ $message }}</div> @enderror
            </div>
        </div>
    </div>
</div>
