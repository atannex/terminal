<?php

use Illuminate\Support\Facades\Route;

// <x-terminal /> inside an ordinary page of an app.
Route::get('/embedded', fn () => view('workbench::embedded'))->middleware('web');
