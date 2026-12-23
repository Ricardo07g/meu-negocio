{{-- Erro do pedido sem pagina propria (400, 405, 413...): mesmo layout; o texto vem de App\Support\PaginaDeErro. --}}
@extends('errors::minimal')

@section('code', (string) $exception->getStatusCode())
