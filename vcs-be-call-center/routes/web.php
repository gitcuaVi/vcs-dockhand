<?php

use App\Http\Controllers\RecordingFileController;
use Illuminate\Support\Facades\Route;

// Link nghe lại ghi âm (chỉ tới đây khi file không có trên đĩa, tức kho ghi âm là S3)
Route::get('/uploads/recordings/{filename}', [RecordingFileController::class, 'show'])
    ->where('filename', '[A-Za-z0-9_\-\.]+')
    ->name('recordings.show');
