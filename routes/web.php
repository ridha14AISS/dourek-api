<?php

use Illuminate\Support\Facades\Route;

// خادم «دورك» واجهة API فقط (الواجهة في مستودع dourek-web)؛ الجذر يرد بتعريف قصير
Route::get('/', fn () => response()->json(['name' => 'dourek-api', 'status' => 'ok']));
