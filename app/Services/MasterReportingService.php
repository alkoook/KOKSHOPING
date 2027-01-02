<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class MasterReportingService
{
    public function adminUrl(string $branch): ?string
    {
        $url = config('kokshoping.reporting.branches.'.$branch.'.url');

        return in_array($branch, ['branch1', 'branch2'], true) && $this->trustedUrl($branch, $url)
            ? rtrim($url, '/').'/admin/dashboard' : null;
    }

    /** @return array<string, mixed> */
    public function dashboard(string $from, string $to, bool $force = false): array
    {
        $branches = [];
        foreach (['branch1', 'branch2'] as $branch) {
            $branches[$branch] = $this->branch($branch, $from, $to, $force);
        }

        return [
            'branches' => $branches,
            'totals' => $this->totals($branches),
            'from' => $from,
            'to' => $to,
        ];
    }

    /** @return array<string, mixed> */
    private function branch(string $branch, string $from, string $to, bool $force): array
    {
        $key = 'master-report:v1:'.$branch.':'.$from.':'.$to;
        $cached = Cache::get($key);
        $fresh = is_array($cached) && isset($cached['synced_at'])
            && CarbonImmutable::parse($cached['synced_at'])->greaterThan(now()->subSeconds((int) config('kokshoping.reporting.fresh_seconds', 300)));
        if ($fresh && ! $force) {
            return ['state' => 'online', 'snapshot' => $cached['snapshot'], 'synced_at' => $cached['synced_at']];
        }

        $settings = config('kokshoping.reporting.branches.'.$branch);
        $url = is_array($settings) ? ($settings['url'] ?? null) : null;
        $token = is_array($settings) ? ($settings['token'] ?? null) : null;
        if ($this->trustedUrl($branch, $url) && is_string($token) && strlen($token) >= 32) {
            try {
                $response = Http::withToken($token)->acceptJson()->connectTimeout(2)->timeout(10)
                    ->get(rtrim($url, '/').'/internal/master-report', ['from' => $from, 'to' => $to]);
                if ($response->ok()) {
                    $snapshot = $response->json();
                    if ($this->validSnapshot($snapshot, $branch, $from, $to)) {
                        $syncedAt = now()->toIso8601String();
                        Cache::put($key, ['snapshot' => $snapshot, 'synced_at' => $syncedAt], now()->addDays(30));

                        return ['state' => 'online', 'snapshot' => $snapshot, 'synced_at' => $syncedAt];
                    }
                }
                Log::warning('Master report rejected a branch response.', ['branch' => $branch, 'status' => $response->status()]);
            } catch (Throwable $exception) {
                Log::warning('Master report branch unavailable.', ['branch' => $branch, 'exception' => $exception::class]);
            }
        }

        return is_array($cached) && isset($cached['snapshot'], $cached['synced_at'])
            ? ['state' => 'stale', 'snapshot' => $cached['snapshot'], 'synced_at' => $cached['synced_at']]
            : ['state' => 'offline', 'snapshot' => null, 'synced_at' => null];
    }

    private function trustedUrl(string $branch, mixed $url): bool
    {
        if (! is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false
            || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null
            || parse_url($url, PHP_URL_QUERY) !== null || parse_url($url, PHP_URL_FRAGMENT) !== null
            || ! in_array(parse_url($url, PHP_URL_PATH), [null, '', '/'], true)) {
            return false;
        }
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);
        if (app()->isProduction()) {
            return $scheme === 'https' && $host === ($branch === 'branch1' ? 'kokilo-sy.com' : 'branch2.kokilo-sy.com');
        }

        return $scheme === 'https' || ($scheme === 'http' && in_array($host, ['127.0.0.1', 'localhost'], true));
    }

    private function validSnapshot(mixed $snapshot, string $branch, string $from, string $to): bool
    {
        if (! is_array($snapshot) || ($snapshot['installation'] ?? null) !== $branch
            || ($snapshot['from'] ?? null) !== $from || ($snapshot['to'] ?? null) !== $to
            || ! in_array($snapshot['functional_currency'] ?? null, ['USD', 'SYP'], true)) {
            return false;
        }
        try {
            if (CarbonImmutable::parse($snapshot['generated_at'] ?? '')->diffInSeconds(now(), true) > 120) {
                return false;
            }
        } catch (Throwable) {
            return false;
        }
        foreach (['revenue', 'net_profit'] as $field) {
            if (! is_string($snapshot[$field] ?? null) || preg_match('/^-?\d+(?:\.\d{1,4})?$/', $snapshot[$field]) !== 1) {
                return false;
            }
        }
        foreach (['cogs', 'gross_profit', 'expenses'] as $field) {
            if (($snapshot[$field] ?? null) !== null && (! is_string($snapshot[$field])
                || preg_match('/^-?\d+(?:\.\d{1,4})?$/', $snapshot[$field]) !== 1)) {
                return false;
            }
        }

        foreach (['treasury', 'receivables', 'payables'] as $group) {
            if (! is_array($snapshot[$group] ?? null)) {
                return false;
            }
            foreach ($snapshot[$group] as $currency => $amount) {
                if (! in_array($currency, ['USD', 'SYP'], true) || ! $this->decimal($amount)) {
                    return false;
                }
            }
        }
        if (! is_array($snapshot['sales'] ?? null) || ! is_array($snapshot['orders'] ?? null)
            || ! is_array($snapshot['inventory'] ?? null) || ! is_array($snapshot['warnings'] ?? null)) {
            return false;
        }
        foreach ($snapshot['sales'] as $row) {
            if (! is_array($row) || ! in_array($row['currency'] ?? null, ['USD', 'SYP'], true)
                || ! in_array($row['denomination'] ?? null, [null, 'new', 'old', 'unspecified'], true)
                || ! is_int($row['documents'] ?? null) || $row['documents'] < 0 || ! $this->decimal($row['amount'] ?? null)) {
                return false;
            }
        }
        foreach ($snapshot['orders'] as $count) {
            if (! is_int($count) || $count < 0) {
                return false;
            }
        }
        $inventory = $snapshot['inventory'];
        if (! $this->decimal($inventory['quantity'] ?? null) || ! $this->decimal($inventory['reserved'] ?? null)
            || ($inventory['value'] ?? null) !== null && ! $this->decimal($inventory['value'])
            || ($inventory['currency'] ?? null) !== $snapshot['functional_currency']) {
            return false;
        }
        foreach ($snapshot['warnings'] as $warning) {
            if (! is_string($warning) || mb_strlen($warning) > 250) {
                return false;
            }
        }

        return true;
    }

    private function decimal(mixed $value): bool
    {
        return is_string($value) && preg_match('/^-?\d+(?:\.\d{1,4})?$/', $value) === 1;
    }

    /** @param array<string, array<string, mixed>> $branches @return array<string, mixed>|null */
    private function totals(array $branches): ?array
    {
        if (collect($branches)->contains(fn (array $branch): bool => $branch['state'] !== 'online')) {
            return null;
        }
        $snapshots = array_column($branches, 'snapshot');
        $currency = $snapshots[0]['functional_currency'];
        $totals = ['functional_currency' => $currency, 'sales' => [], 'treasury' => [], 'receivables' => [], 'payables' => [], 'orders' => []];
        foreach (['revenue', 'cogs', 'gross_profit', 'expenses', 'net_profit'] as $metric) {
            $totals[$metric] = $snapshots[0]['functional_currency'] === $snapshots[1]['functional_currency']
                && $snapshots[0][$metric] !== null && $snapshots[1][$metric] !== null
                    ? bcadd($snapshots[0][$metric], $snapshots[1][$metric], 4) : null;
        }
        foreach (['treasury', 'receivables', 'payables'] as $metric) {
            foreach ($snapshots as $snapshot) {
                foreach ($snapshot[$metric] as $code => $amount) {
                    if (! in_array($code, ['USD', 'SYP'], true) || ! is_string($amount) || preg_match('/^-?\d+(?:\.\d{1,4})?$/', $amount) !== 1) {
                        return null;
                    }
                    $totals[$metric][$code] = bcadd($totals[$metric][$code] ?? '0.0000', $amount, 4);
                }
            }
        }
        foreach ($snapshots as $snapshot) {
            foreach ($snapshot['orders'] as $status => $count) {
                $totals['orders'][$status] = ($totals['orders'][$status] ?? 0) + (int) $count;
            }
            foreach ($snapshot['sales'] as $row) {
                $key = $row['currency'].':'.($row['denomination'] ?? '-');
                $totals['sales'][$key] ??= ['currency' => $row['currency'], 'denomination' => $row['denomination'], 'documents' => 0, 'amount' => '0.0000'];
                $totals['sales'][$key]['documents'] += (int) $row['documents'];
                $totals['sales'][$key]['amount'] = bcadd($totals['sales'][$key]['amount'], $row['amount'], 4);
            }
        }
        $totals['sales'] = array_values($totals['sales']);
        $totals['inventory'] = [
            'quantity' => bcadd($snapshots[0]['inventory']['quantity'], $snapshots[1]['inventory']['quantity'], 4),
            'reserved' => bcadd($snapshots[0]['inventory']['reserved'], $snapshots[1]['inventory']['reserved'], 4),
            'value' => $snapshots[0]['inventory']['value'] !== null && $snapshots[1]['inventory']['value'] !== null
                && $snapshots[0]['inventory']['currency'] === $snapshots[1]['inventory']['currency']
                    ? bcadd($snapshots[0]['inventory']['value'], $snapshots[1]['inventory']['value'], 4) : null,
            'currency' => $snapshots[0]['inventory']['currency'] === $snapshots[1]['inventory']['currency'] ? $snapshots[0]['inventory']['currency'] : null,
        ];

        return $totals;
    }
}
