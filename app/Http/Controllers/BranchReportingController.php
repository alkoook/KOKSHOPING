<?php

namespace App\Http\Controllers;

use App\Services\BranchReportingSnapshotService;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class BranchReportingController extends Controller
{
    public function show(Request $request, BranchReportingSnapshotService $reports): JsonResponse
    {
        $installation = config('kokshoping.installation');
        $token = config('kokshoping.reporting.inbound_token');
        if (! in_array($installation, ['branch1', 'branch2'], true)
            || ! is_string($token) || strlen($token) < 32
            || ! is_string($request->bearerToken()) || ! hash_equals($token, $request->bearerToken())) {
            abort(404);
        }
        $values = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $from = CarbonImmutable::createFromFormat('!Y-m-d', $values['from']);
        $to = CarbonImmutable::createFromFormat('!Y-m-d', $values['to']);
        if ($from === false || $to === false || $from->diffInDays($to) > 366) {
            abort(422, 'الفترة المطلوبة غير صالحة.');
        }
        try {
            return response()->json($reports->snapshot($values['from'], $values['to']))->header('Cache-Control', 'no-store');
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 503)->header('Cache-Control', 'no-store');
        } catch (Throwable $exception) {
            Log::error('Branch report generation failed.', ['installation' => $installation, 'exception' => $exception::class]);

            return response()->json(['message' => 'تعذر إعداد تقرير الفرع حالياً.'], 503)->header('Cache-Control', 'no-store');
        }
    }
}
