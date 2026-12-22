<?php

use Illuminate\Support\Facades\Route;


Route::get('/', function () {
    return view('welcome');
});
Route::livewire('/ventas/buscador', 'ventas.buscador-deudas');
