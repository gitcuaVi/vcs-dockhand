<?php

use App\Http\Controllers\RecordingFileController;
use Illuminate\Support\Facades\Route;

// Link nghe lại ghi âm: file nằm ngoài public/ nên mọi lượt nghe qua link này đều vào controller
Route::get('/uploads/recordings/{filename}', [RecordingFileController::class, 'show'])
    ->where('filename', '[A-Za-z0-9_\-\.]+')
    ->name('recordings.show');
