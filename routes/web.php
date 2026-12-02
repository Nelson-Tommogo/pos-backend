<?php

use Illuminate\Support\Facades\Route;

Route::get('/', fn () => response('Omnipower POS Server is running.', 200)
    ->header('Content-Type', 'text/plain; charset=UTF-8'));
