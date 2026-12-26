{{-- Erro do servidor sem pagina propria (502, 504...): mesmo layout, com o texto do 500 (App\Support\PaginaDeErro). --}}
@extends('errors::minimal')

@section('code', (string) $exception->getStatusCode())
