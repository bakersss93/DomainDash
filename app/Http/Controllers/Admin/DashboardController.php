<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Domain;
use App\Services\Synergy\SynergyWholesaleClient;
use App\Models\User;
use App\Support\Integrations\Integrations;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index(SynergyWholesaleClient $synergy)
    {
        [$diskTotal, $diskFree, $diskUsed] = $this->diskMetrics();
        [$memTotalKB, $memUsedKB] = $this->memoryMetrics();
        $cpuUsage = $this->cpuUsage();

        $counts = [
            'domains' => DB::table('domains')->count(),
            'clients' => DB::table('clients')->count(),
            'users' => DB::table('users')->count(),
        ];


        $usersWithMfa = User::query()->whereNotNull('two_factor_confirmed_at')->count();
        $usersWithoutMfa = max(0, $counts['users'] - $usersWithMfa);

        $usersWithoutMfaConfigured = User::query()
            ->whereNull('two_factor_confirmed_at')
            ->orderBy('name')
            ->limit(100)
            ->get(['id', 'name', 'email', 'mfa_preference']);

        $integrations = Integrations::all();

        // The registrar being unreachable (or ext-soap missing) must not take the whole dashboard down.
        // With Synergy Wholesale switched off the registrar is not called at all.
        if (! $integrations['synergy']) {
            $balanceResponse = ['status' => 'Disabled'];
        } else {
            try {
                $balanceResponse = $synergy->balanceQuery();
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Dashboard: Synergy balance unavailable', ['message' => $e->getMessage()]);
                $balanceResponse = ['status' => 'Unavailable: ' . $e->getMessage()];
            }
        }
        [$availableBalance, $balanceCurrency, $balanceStatus] = $this->balanceMetrics($balanceResponse);

        $domainsWithoutClient = Domain::query()
            ->whereNull('client_id')
            ->orderBy('name')
            ->limit(100)
            ->get(['id', 'name', 'status', 'expiry_date']);

        $domainsNotSyncedHalo = Domain::query()
            ->where(function ($query) {
                $query->whereNull('halo_asset_id')
                    ->orWhere('halo_asset_id', '');
            })
            ->orderBy('name')
            ->limit(100)
            ->get(['id', 'name', 'client_id', 'status']);

        $domainsNotSyncedItglue = Domain::query()
            ->where(function ($query) {
                $query->whereNull('itglue_id')
                    ->orWhere('itglue_id', '');
            })
            ->orderBy('name')
            ->limit(100)
            ->get(['id', 'name', 'client_id', 'status']);

        return view('admin.dashboard.index', compact(
            'diskTotal',
            'diskFree',
            'diskUsed',
            'memTotalKB',
            'memUsedKB',
            'cpuUsage',
            'counts',
            'availableBalance',
            'balanceCurrency',
            'balanceStatus',
            'domainsWithoutClient',
            'domainsNotSyncedHalo',
            'domainsNotSyncedItglue',
            'usersWithMfa',
            'usersWithoutMfa',
            'usersWithoutMfaConfigured',
            'integrations'
        ));
    }

    private function balanceMetrics(array $balanceResponse): array
    {
        $balanceValue = $balanceResponse['balance']
            ?? $balanceResponse['availableBalance']
            ?? $balanceResponse['accountBalance']
            ?? null;

        $currency = strtoupper((string) ($balanceResponse['currency']
            ?? $balanceResponse['currencyCode']
            ?? 'AUD'));

        $status = $balanceResponse['status']
            ?? $balanceResponse['errorMessage']
            ?? 'Unknown';

        return [$balanceValue, $currency, (string) $status];
    }

    private function diskMetrics(): array
    {
        $diskTotal = disk_total_space('/') ?: 0;
        $diskFree = disk_free_space('/') ?: 0;
        $diskUsed = max(0, $diskTotal - $diskFree);

        return [$diskTotal, $diskFree, $diskUsed];
    }

    private function memoryMetrics(): array
    {
        $meminfo = file_get_contents('/proc/meminfo') ?: '';
        preg_match('/MemTotal:\s+(\d+)/', $meminfo, $memTotalMatch);
        preg_match('/MemAvailable:\s+(\d+)/', $meminfo, $memAvailableMatch);

        $memTotalKB = (int) ($memTotalMatch[1] ?? 0);
        $memAvailKB = (int) ($memAvailableMatch[1] ?? 0);

        return [$memTotalKB, max(0, $memTotalKB - $memAvailKB)];
    }

    private function cpuUsage(): float
    {
        $loads = sys_getloadavg();
        $oneMinuteLoad = is_array($loads) ? (float) ($loads[0] ?? 0) : 0.0;

        $cpuCores = (int) trim((string) shell_exec('nproc 2>/dev/null'));
        if ($cpuCores <= 0) {
            $cpuCores = 1;
        }

        $percent = ($oneMinuteLoad / $cpuCores) * 100;

        return round(max(0, min(100, $percent)), 1);
    }
}
