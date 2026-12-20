<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CustomerFeedbackImage;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class CustomerFeedbackImageController extends Controller
{
    public function __invoke(CustomerFeedbackImage $image): Response
    {
        abort_unless(auth()->user()?->can('feedback.manage'), 403);

        $path = $image->path;
        abort_unless(is_string($path) && str_starts_with($path, 'feedback/') && ! str_contains($path, '..') && ! str_contains($path, '\\'), 404);
        abort_unless(Storage::disk('local')->exists($path), 404);

        $response = response()->file(Storage::disk('local')->path($path));
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
