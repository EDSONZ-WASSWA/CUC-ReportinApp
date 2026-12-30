<?php

use Illuminate\Support\Facades\Route;

// Phase 10 (L266): the owner portal first, so its host's `/` is matched before the one below.
require __DIR__.'/owner.php';

Route::get('/', function () {
    return view('welcome');
});
