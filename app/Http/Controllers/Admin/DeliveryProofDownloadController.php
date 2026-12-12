<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DeliveryAssignment;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DeliveryProofDownloadController extends Controller
{
    public function __invoke(DeliveryAssignment $assignment): StreamedResponse
    {
        $user = auth()->user();
        abort_unless($user !== null && ($user->can('delivery.confirm') || ($user->can('delivery.view') && $assignment->courier?->user_id === $user->id)), 403);
        abort_unless($assignment->proof_path !== null && str_starts_with($assignment->proof_path, 'private/delivery-proofs/')
            && ! str_contains($assignment->proof_path, '..') && Storage::disk('local')->exists($assignment->proof_path), 404);

        return Storage::disk('local')->download($assignment->proof_path, 'delivery-proof-'.$assignment->id.'.'.pathinfo($assignment->proof_path, PATHINFO_EXTENSION), [
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
