{{-- Erro do pedido sem pagina propria (400, 405, 413...): mesma pagina, em portugues e com saida. --}}
@extends('errors::minimal')

@section('title', __('Request could not be completed'))
@section('code', $exception->getStatusCode())
@section('message', __('Request could not be completed'))
