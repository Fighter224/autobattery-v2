<?php

use App\Support\Systems;
use Illuminate\Support\Facades\Route;

// The start page lists the systems on this computer.
Route::get('/', fn () => view('home', ['systems' => Systems::running()]));

// Each system has its own sign-in page; anything that asks for "the" login page goes to the list of systems.
Route::redirect('/login', '/')->name('login');
