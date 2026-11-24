<?php

namespace App\Services\PensionsAdministration\BenefitStatements;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class BenefitStatementInterestService
{
    /**
     * PROVISIONAL RATE CONVENTION: interest_rates.rate_percentage is treated as
     * a nominal ANNUAL percentage and divided by 12. The withdrawal workbook
     * contains distinct monthly percentages. Reconcile with an approved LAPF
     * monthly ROI schedule before relying on the calculated benefits.
     *
     * Contribution timing follows withdrawal workbook Sheet4: the current
     * month's contribution is included before interest is calculated.
     */
    public function calculate(array $employeePrincipalByMonth, Carbon|string $statementDate): array
    {
        $asAt = Carbon::parse($statementDate)->startOfMonth();
        $yearStart = $asAt->copy()->startOfYear();
        $balance = 0.0;
        $principal = 0.0;
        $yearInterest = 0.0;
        $yearRows = [];

        if ($employeePrincipalByMonth === []) {
            return [
                'interest_earned_during_year' => 0.0,
                'accumulated_value_including_interest' => 0.0,
                'total_employee_principal' => 0.0,
                'monthly_breakdown' => [],
                'rate_convention' => 'provisional_nominal_annual_divided_by_12',
            ];
        }

        ksort($employeePrincipalByMonth);
        $firstKey = array_key_first($employeePrincipalByMonth);
        $start = Carbon::createFromFormat('!Y-m', $firstKey)->startOfMonth();
        if ($start->gt($asAt)) {
            throw new RuntimeException('Employee contribution history starts after the statement date.');
        }

        $rates = DB::table('interest_rates')
            ->where('is_active', 1)
            ->orderBy('effective_from')
            ->get(['effective_from', 'effective_to', 'rate_percentage']);

        if ($rates->isEmpty()) {
            throw new RuntimeException('No active LAPF interest rates are configured.');
        }

        for ($month = $start->copy(); $month->lte($asAt); $month->addMonth()) {
            $key = $month->format('Y-m');
            $contribution = (float) ($employeePrincipalByMonth[$key] ?? 0.0);
            $monthEnd = $month->copy()->endOfMonth()->toDateString();
            $rate = $rates->first(function ($row) use ($monthEnd): bool {
                return substr((string) $row->effective_from, 0, 10) <= $monthEnd
                    && ($row->effective_to === null || substr((string) $row->effective_to, 0, 10) >= $monthEnd);
            });
            if (!$rate) {
                throw new RuntimeException('Missing interest rate for '.$key.'. The calculation cannot safely continue.');
            }

            $opening = $balance;
            $monthlyRate = ((float) $rate->rate_percentage / 100.0) / 12.0;
            $interest = ($opening + $contribution) * $monthlyRate;
            $balance = $opening + $contribution + $interest;
            $principal += $contribution;

            if ($month->gte($yearStart)) {
                $yearInterest += $interest;
                $yearRows[] = [
                    'month' => $key,
                    'opening_accumulated_value' => round($opening, 4),
                    'employee_contributions' => round($contribution, 4),
                    'annual_rate_percentage' => (float) $rate->rate_percentage,
                    'monthly_rate_percentage' => round($monthlyRate * 100, 8),
                    'interest_earned' => round($interest, 4),
                    'closing_accumulated_value' => round($balance, 4),
                ];
            }
        }

        return [
            'interest_earned_during_year' => round($yearInterest, 2),
            'accumulated_value_including_interest' => round($balance, 2),
            'total_employee_principal' => round($principal, 2),
            'monthly_breakdown' => $yearRows,
            'rate_convention' => 'provisional_nominal_annual_divided_by_12',
        ];
    }
}
