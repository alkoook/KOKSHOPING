<?php

namespace App\Http\Controllers;

use App\Services\MasterReportingService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class MasterDashboardController extends Controller
{
    public function show(Request $request, MasterReportingService $reports): View
    {
        [$from, $to, $period] = $this->range($request);

        return view('master.dashboard', [
            'report' => $reports->dashboard($from, $to),
            'period' => $period,
            'branchUrls' => [
                'branch1' => $reports->adminUrl('branch1'),
                'branch2' => $reports->adminUrl('branch2'),
            ],
        ]);
    }

    public function refresh(Request $request, MasterReportingService $reports): RedirectResponse
    {
        [$from, $to, $period] = $this->range($request);
        $reports->dashboard($from, $to, true);

        return redirect()->route('master.dashboard', ['period' => $period, 'from' => $from, 'to' => $to]);
    }

    /** @return array{string,string,string} */
    private function range(Request $request): array
    {
        $values = $request->validate([
            'period' => ['nullable', 'in:today,yesterday,week,month,custom'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $period = $values['period'] ?? 'today';
        $today = CarbonImmutable::today(config('app.business_timezone'));
        [$from, $to] = match ($period) {
            'yesterday' => [$today->subDay(), $today->subDay()],
            'week' => [$today->startOfWeek(), $today],
            'month' => [$today->startOfMonth(), $today],
            'custom' => [CarbonImmutable::createFromFormat('!Y-m-d', $values['from'] ?? ''), CarbonImmutable::createFromFormat('!Y-m-d', $values['to'] ?? '')],
            default => [$today, $today],
        };
        if (! $from instanceof CarbonImmutable || ! $to instanceof CarbonImmutable || $from->greaterThan($to)
            || $to->greaterThan($today) || $from->diffInDays($to) > 366) {
            abort(422, 'اختر فترة صالحة لا تتجاوز سنة ولا تنتهي في المستقبل.');
        }

        return [$from->toDateString(), $to->toDateString(), $period];
    }
}
