<?php

namespace App\Http\Controllers\PensionsAdministration\Updates;

use App\Http\Controllers\Controller;
use App\Models\PensionsAdministration\Updates\Employer;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;
use ZipArchive;

class EmployerMembershipReportController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Employer Membership Summary Page
    |--------------------------------------------------------------------------
    */

    public function index(): View
    {
        $summary = DB::table('members AS m')
            ->whereNull('m.deleted_at')
            ->selectRaw("
                COUNT(*) AS total_members,

                SUM(
                    CASE
                        WHEN LOWER(LTRIM(RTRIM(m.membership_status))) = 'active'
                        THEN 1 ELSE 0
                    END
                ) AS active_members,

                SUM(
                    CASE
                        WHEN LOWER(LTRIM(RTRIM(m.membership_status))) = 'inactive'
                        THEN 1 ELSE 0
                    END
                ) AS inactive_members,

                SUM(
                    CASE
                        WHEN LOWER(LTRIM(RTRIM(m.membership_status))) = 'exited'
                        THEN 1 ELSE 0
                    END
                ) AS exited_members,

                SUM(
                    CASE
                        WHEN LOWER(LTRIM(RTRIM(m.membership_status))) = 'suspended'
                        THEN 1 ELSE 0
                    END
                ) AS suspended_members,

                SUM(
                    CASE
                        WHEN LOWER(LTRIM(RTRIM(m.membership_status))) IN (
                            'waiting approval',
                            'waiting_approval'
                        )
                        THEN 1 ELSE 0
                    END
                ) AS waiting_approval_members,

                SUM(
                    CASE
                        WHEN LOWER(LTRIM(RTRIM(m.membership_status))) = 'deferred'
                        THEN 1 ELSE 0
                    END
                ) AS deferred_members
            ")
            ->first();

        $reportEmployers = DB::table('employers')->select('id', 'name', 'employer_number')->orderBy('name')->get();

        return view(
            'pensions-administration.updates.reports.employer-membership.index',
            [
                'reportEmployers' => $reportEmployers,
                'summary' => [
                    'total_members' => (int) ($summary->total_members ?? 0),
                    'active_members' => (int) ($summary->active_members ?? 0),
                    'inactive_members' => (int) ($summary->inactive_members ?? 0),
                    'exited_members' => (int) ($summary->exited_members ?? 0),
                    'suspended_members' => (int) ($summary->suspended_members ?? 0),
                    'waiting_approval_members' => (int) ($summary->waiting_approval_members ?? 0),
                    'deferred_members' => (int) ($summary->deferred_members ?? 0),
                ],
            ]
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Employer Summary Data
    |--------------------------------------------------------------------------
    */

    public function data(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        if ($request->query('report') === 'monthly') {
            return $this->monthlyEmployerData($request);
        }
        if ($request->query('report') === 'monthly_export') {
            return $this->monthlyExport($request);
        }
        if ($request->query('report') === 'monthly_summary') {
            return $this->monthlySummary($request);
        }

        $draw = max(0, (int) $request->input('draw', 1));
        $start = max(0, (int) $request->input('start', 0));
        $length = (int) $request->input('length', 25);
        $length = ($length >= 1 && $length <= 100) ? $length : 25;
        $search = trim((string) $request->input('search.value', ''));

        // Search and paginate employers before joining the large membership tables.
        $employers = DB::table('employers AS e');
        $recordsTotal = DB::table('employers')->count();
        if ($search !== '') {
            $like = '%' . $search . '%';
            $employers->where(function (Builder $query) use ($like): void {
                $query->where('e.employer_number', 'like', $like)
                    ->orWhere('e.penad_employer_number', 'like', $like)
                    ->orWhere('e.fundworx_employer_number', 'like', $like)
                    ->orWhere('e.name', 'like', $like);
            });
        }
        $recordsFiltered = (clone $employers)->count();

        $orderColumns = [
            'e.employer_number', 'e.penad_employer_number',
            'e.fundworx_employer_number', 'e.name',
        ];
        $orderIndex = (int) $request->input('order.0.column', 3);
        $direction = strtolower((string) $request->input('order.0.dir', 'asc')) === 'desc' ? 'desc' : 'asc';

        // Count sorting requires aggregation across all matching employers. Only
        // perform that more expensive operation when a count column is selected.
        if ($orderIndex >= 4 && $orderIndex <= 10) {
            $countColumns = [
                4 => 'total_members', 5 => 'active_members', 6 => 'inactive_members',
                7 => 'exited_members', 8 => 'suspended_members',
                9 => 'waiting_approval_members', 10 => 'deferred_members',
            ];
            $sortStatus = [
                5 => "= 'active'", 6 => "= 'inactive'", 7 => "= 'exited'",
                8 => "= 'suspended'",
                9 => "IN ('waiting approval', 'waiting_approval')",
                10 => "= 'deferred'",
            ];
            $counts = DB::table('member_employments AS me')
                ->join('members AS m', function ($join): void {
                    $join->on('m.id', '=', 'me.member_id')->whereNull('m.deleted_at');
                })
                ->select('me.employer_id');
            if ($orderIndex === 4) {
                $counts->selectRaw('COUNT(DISTINCT m.id) AS sort_count');
            } else {
                $counts->selectRaw("COUNT(DISTINCT CASE WHEN LOWER(LTRIM(RTRIM(m.membership_status))) {$sortStatus[$orderIndex]} THEN m.id END) AS sort_count");
            }
            $counts->groupBy('me.employer_id');
            $employers->leftJoinSub($counts, 'sc', 'sc.employer_id', '=', 'e.id')
                ->orderByRaw('COALESCE(sc.sort_count, 0) ' . $direction);
        } else {
            $employers->orderBy($orderColumns[$orderIndex] ?? 'e.name', $direction);
        }

        $page = $employers->select([
            'e.id', 'e.employer_number', 'e.penad_employer_number',
            'e.fundworx_employer_number', 'e.name',
        ])->orderBy('e.id')->offset($start)->limit($length)->get();
        $employerIds = $page->pluck('id')->map(fn ($id) => (int) $id)->all();

        $memberCounts = collect();
        if ($employerIds !== []) {
            $memberCounts = DB::table('member_employments AS me')
                ->join('members AS m', function ($join): void {
                    $join->on('m.id', '=', 'me.member_id')->whereNull('m.deleted_at');
                })
                ->whereIn('me.employer_id', $employerIds)
                ->selectRaw("me.employer_id,
                    COUNT(DISTINCT m.id) AS total_members,
                    COUNT(DISTINCT CASE WHEN LOWER(LTRIM(RTRIM(m.membership_status))) = 'active' THEN m.id END) AS active_members,
                    COUNT(DISTINCT CASE WHEN LOWER(LTRIM(RTRIM(m.membership_status))) = 'inactive' THEN m.id END) AS inactive_members,
                    COUNT(DISTINCT CASE WHEN LOWER(LTRIM(RTRIM(m.membership_status))) = 'exited' THEN m.id END) AS exited_members,
                    COUNT(DISTINCT CASE WHEN LOWER(LTRIM(RTRIM(m.membership_status))) = 'suspended' THEN m.id END) AS suspended_members,
                    COUNT(DISTINCT CASE WHEN LOWER(LTRIM(RTRIM(m.membership_status))) IN ('waiting approval', 'waiting_approval') THEN m.id END) AS waiting_approval_members,
                    COUNT(DISTINCT CASE WHEN LOWER(LTRIM(RTRIM(m.membership_status))) = 'deferred' THEN m.id END) AS deferred_members")
                ->groupBy('me.employer_id')->get()->keyBy('employer_id');
        }
        $rows = $page->map(function ($employer) use ($memberCounts) {
            $counts = $memberCounts->get($employer->id);
            foreach (['total_members', 'active_members', 'inactive_members', 'exited_members',
                'suspended_members', 'waiting_approval_members', 'deferred_members'] as $field) {
                $employer->{$field} = (int) ($counts->{$field} ?? 0);
            }
            return $employer;
        });

        $latestPeriods = $this->latestPeriodsForEmployers($employerIds);
        $nilContributorCounts = $this->nilContributorCountsForEmployers($employerIds, $latestPeriods);

        $data = $rows
            ->map(
                function ($row) use (
                    $latestPeriods,
                    $nilContributorCounts
                ): array {
                    $employerId =
                        (int) $row->id;

                    $latestPeriod =
                        $latestPeriods[
                            $employerId
                        ]
                        ??
                        null;

                    $nilCount =
                        $nilContributorCounts[
                            $employerId
                        ]
                        ??
                        0;

                    return [
                        'employer_number' =>
                            e(
                                $row->employer_number
                                ?: '-'
                            ),

                        'penad_employer_number' =>
                            e(
                                $row->penad_employer_number
                                ?: '-'
                            ),

                        'fundworx_employer_number' =>
                            e(
                                $row->fundworx_employer_number
                                ?: '-'
                            ),

                        'employer_name' =>
                            '<strong>'
                            . e($row->name)
                            . '</strong>',

                        'total_members' =>
                            $this->memberCountLink(
                                employerId: $employerId,
                                count: (int) $row->total_members,
                                status: null
                            ),

                        'active_members' =>
                            $this->memberCountLink(
                                employerId: $employerId,
                                count: (int) $row->active_members,
                                status: 'active'
                            ),

                        'inactive_members' =>
                            $this->memberCountLink(
                                employerId: $employerId,
                                count: (int) $row->inactive_members,
                                status: 'inactive'
                            ),

                        'exited_members' =>
                            $this->memberCountLink(
                                employerId: $employerId,
                                count: (int) $row->exited_members,
                                status: 'exited'
                            ),

                        'suspended_members' =>
                            $this->memberCountLink(
                                employerId: $employerId,
                                count: (int) $row->suspended_members,
                                status: 'suspended'
                            ),

                        'waiting_approval_members' =>
                            $this->memberCountLink(
                                employerId: $employerId,
                                count: (int) $row->waiting_approval_members,
                                status: 'waiting_approval'
                            ),

                        'deferred_members' =>
                            $this->memberCountLink(
                                employerId: $employerId,
                                count: (int) $row->deferred_members,
                                status: 'deferred'
                            ),

                        'nil_contributors' =>
                            $this->memberCountLink(
                                employerId: $employerId,
                                count: $nilCount,
                                status: 'nil_contributor'
                            ),

                        'latest_period' =>
                            $latestPeriod
                                ? Carbon::parse(
                                    $latestPeriod
                                )->format('M Y')
                                : '<span class="text-muted">No contributions</span>',

                        'action' =>
                            '<a href="'
                            . e(
                                route(
                                    'pensions-administration.updates.reports.employer-membership.members',
                                    $employerId
                                )
                            )
                            . '" class="btn btn-sm btn-primary">'
                            . '<i class="mdi mdi-account-group-outline me-1"></i>'
                            . 'View Members'
                            . '</a>',
                    ];
                }
            )
            ->values();

        return response()->json([
            'draw' => $draw,
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data' => $data,
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | Employer Members Page
    |--------------------------------------------------------------------------
    */

    public function members(
        Request $request,
        Employer $employer
    ): View {
        $status = trim(
            (string) $request->query(
                'status',
                ''
            )
        );

        $allowedStatuses = [
            '',
            'active',
            'inactive',
            'exited',
            'suspended',
            'waiting_approval',
            'deferred',

            /*
            |--------------------------------------------------------------------------
            | Reporting Classification
            |--------------------------------------------------------------------------
            */

            'nil_contributor',
            'monthly_active',
            'monthly_contributing',
            'monthly_non_contributing',
        ];

        if (
            !in_array(
                $status,
                $allowedStatuses,
                true
            )
        ) {
            $status = '';
        }

        /*
        |--------------------------------------------------------------------------
        | Employer Latest Contribution Period
        |--------------------------------------------------------------------------
        */

        $reportMonth = $this->reportMonth($request);

        $latestContributionPeriod =
            DB::table(
                'member_contributions'
            )
                ->where(
                    'employer_id',
                    $employer->id
                )
                ->max(
                    'period_date'
                );

        return view(
            'pensions-administration.updates.reports.employer-membership.members',
            compact(
                'employer',
                'status',
                'latestContributionPeriod',
                'reportMonth'
            )
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Employer Members Data
    |--------------------------------------------------------------------------
    */

    public function membersData(
        Request $request,
        Employer $employer
    ): JsonResponse {
        $draw =
            (int) $request->input(
                'draw',
                1
            );

        $start =
            max(
                0,
                (int) $request->input(
                    'start',
                    0
                )
            );

        $length =
            (int) $request->input(
                'length',
                25
            );

        if (
            $length < 1
            ||
            $length > 100
        ) {
            $length = 25;
        }

        $status = trim(
            (string) $request->input(
                'membership_status',
                ''
            )
        );

        if (in_array($status, ['monthly_active', 'monthly_contributing', 'monthly_non_contributing'], true)) {
            return $this->monthlyMemberData($request, $employer, $status, $draw, $start, $length);
        }

        /*
        |--------------------------------------------------------------------------
        | Nil Contributors
        |--------------------------------------------------------------------------
        */

        if (
            $status
            ===
            'nil_contributor'
        ) {
            return $this->nilContributorMembersData(
                request: $request,
                employer: $employer,
                draw: $draw,
                start: $start,
                length: $length
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Normal Employer Membership Query
        |--------------------------------------------------------------------------
        */

        $query = DB::table('members AS m')
            ->join(
                'member_employments AS me',
                'me.member_id',
                '=',
                'm.id'
            )
            ->where(
                'me.employer_id',
                $employer->id
            )
            ->whereNull(
                'm.deleted_at'
            );

        /*
        |--------------------------------------------------------------------------
        | Membership Status
        |--------------------------------------------------------------------------
        */

        if ($status !== '') {
            if (
                $status
                ===
                'waiting_approval'
            ) {
                $query->where(
                    function (
                        Builder $query
                    ): void {
                        $query
                            ->whereRaw(
                                "LOWER(LTRIM(RTRIM(m.membership_status))) = ?",
                                [
                                    'waiting approval',
                                ]
                            )
                            ->orWhereRaw(
                                "LOWER(LTRIM(RTRIM(m.membership_status))) = ?",
                                [
                                    'waiting_approval',
                                ]
                            );
                    }
                );
            } else {
                $query->whereRaw(
                    "LOWER(LTRIM(RTRIM(m.membership_status))) = ?",
                    [
                        strtolower(
                            $status
                        ),
                    ]
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Search
        |--------------------------------------------------------------------------
        */

        $search = trim(
            (string) $request->input(
                'search.value',
                ''
            )
        );

        if ($search !== '') {
            $like =
                '%'
                . $search
                . '%';

            $query->where(
                function (Builder $query) use ($like): void {
                    $query
                        ->where(
                            'm.member_number',
                            'like',
                            $like
                        )
                        ->orWhere(
                            'm.penad_member_number',
                            'like',
                            $like
                        )
                        ->orWhere(
                            'm.fundworx_member_number',
                            'like',
                            $like
                        )
                        ->orWhere(
                            'm.surname',
                            'like',
                            $like
                        )
                        ->orWhere(
                            'm.first_names',
                            'like',
                            $like
                        )
                        ->orWhere(
                            'm.other_names',
                            'like',
                            $like
                        )
                        ->orWhere(
                            'm.national_id',
                            'like',
                            $like
                        )
                        ->orWhere(
                            'me.staff_number',
                            'like',
                            $like
                        )
                        ->orWhere(
                            'me.vote_number',
                            'like',
                            $like
                        );
                }
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Unique Member Count
        |--------------------------------------------------------------------------
        */

        $recordsFiltered = DB::query()
            ->fromSub(
                (clone $query)
                    ->select(
                        'm.id'
                    )
                    ->distinct(),
                'member_count'
            )
            ->count();

        /*
        |--------------------------------------------------------------------------
        | One Row Per Member
        |--------------------------------------------------------------------------
        */

        $rows = $query
            ->selectRaw("
                m.id,
                m.member_number,
                m.penad_member_number,
                m.fundworx_member_number,
                m.surname,
                m.first_names,
                m.other_names,
                m.national_id,
                m.date_of_birth,
                m.date_joined_fund,
                m.membership_status,

                MAX(me.staff_number) AS staff_number,
                MAX(me.vote_number) AS vote_number,
                MAX(me.date_joined_employer) AS date_joined_employer,
                MAX(me.employment_status) AS employment_status
            ")
            ->groupBy([
                'm.id',
                'm.member_number',
                'm.penad_member_number',
                'm.fundworx_member_number',
                'm.surname',
                'm.first_names',
                'm.other_names',
                'm.national_id',
                'm.date_of_birth',
                'm.date_joined_fund',
                'm.membership_status',
            ])
            ->orderBy(
                'm.surname'
            )
            ->orderBy(
                'm.first_names'
            )
            ->orderBy(
                'm.id'
            )
            ->offset(
                $start
            )
            ->limit(
                $length
            )
            ->get();

        return response()->json([
            'draw' =>
                $draw,

            'recordsTotal' =>
                $recordsFiltered,

            'recordsFiltered' =>
                $recordsFiltered,

            'data' =>
                $rows
                    ->map(
                        fn ($row) =>
                            $this->formatMemberRow(
                                $row
                            )
                    )
                    ->values(),
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | Nil Contributor Member Listing
    |--------------------------------------------------------------------------
    |
    | A Nil Contributor is:
    |
    | 1. Active
    | 2. Associated with this employer
    | 3. Has no positive statutory contribution in the employer's latest
    |    contribution period.
    |
    | This catches:
    |
    | - no contribution record at all; OR
    | - contribution record exists but employee/employer amounts are 0.0000.
    |
    */

    private function nilContributorMembersData(
        Request $request,
        Employer $employer,
        int $draw,
        int $start,
        int $length
    ): JsonResponse {
        /*
        |--------------------------------------------------------------------------
        | Latest Employer Contribution Period
        |--------------------------------------------------------------------------
        */

        $latestPeriod =
            DB::table(
                'member_contributions'
            )
                ->where(
                    'employer_id',
                    $employer->id
                )
                ->max(
                    'period_date'
                );

        if (!$latestPeriod) {
            return response()->json([
                'draw' =>
                    $draw,

                'recordsTotal' =>
                    0,

                'recordsFiltered' =>
                    0,

                'data' =>
                    [],
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Active Members For Employer
        |--------------------------------------------------------------------------
        */

        $query = DB::table('members AS m')
            ->join(
                'member_employments AS me',
                'me.member_id',
                '=',
                'm.id'
            )
            ->where(
                'me.employer_id',
                $employer->id
            )
            ->whereNull(
                'm.deleted_at'
            )
            ->whereRaw(
                "LOWER(LTRIM(RTRIM(m.membership_status))) = 'active'"
            )

            /*
            |--------------------------------------------------------------------------
            | No Positive Contribution For Latest Period
            |--------------------------------------------------------------------------
            */

            ->whereNotExists(
                function ($subQuery) use (
                    $employer,
                    $latestPeriod
                ): void {
                    $subQuery
                        ->selectRaw('1')
                        ->from(
                            'member_contributions AS mc'
                        )
                        ->whereColumn(
                            'mc.member_id',
                            'm.id'
                        )
                        ->where(
                            'mc.employer_id',
                            $employer->id
                        )
                        ->where('mc.period_date', $latestPeriod)
                        ->whereRaw("
                            (
                                CASE
                                    WHEN mc.source_system = 'historical_migration'
                                        THEN
                                            COALESCE(mc.employee_contribution, 0)
                                            +
                                            COALESCE(mc.employer_contribution, 0)

                                    ELSE
                                            COALESCE(mc.zwg_employee_contribution, 0)
                                            +
                                            COALESCE(mc.zwg_employer_contribution, 0)
                                END
                            ) > 0
                        ");
                }
            );

        /*
        |--------------------------------------------------------------------------
        | Search
        |--------------------------------------------------------------------------
        */

        $search = trim(
            (string) $request->input(
                'search.value',
                ''
            )
        );

        if ($search !== '') {
            $like =
                '%'
                . $search
                . '%';

            $query->where(
                function (Builder $query) use ($like): void {
                    $query
                        ->where(
                            'm.member_number',
                            'like',
                            $like
                        )
                        ->orWhere(
                            'm.penad_member_number',
                            'like',
                            $like
                        )
                        ->orWhere(
                            'm.fundworx_member_number',
                            'like',
                            $like
                        )
                        ->orWhere(
                            'm.surname',
                            'like',
                            $like
                        )
                        ->orWhere(
                            'm.first_names',
                            'like',
                            $like
                        )
                        ->orWhere(
                            'm.other_names',
                            'like',
                            $like
                        )
                        ->orWhere(
                            'm.national_id',
                            'like',
                            $like
                        )
                        ->orWhere(
                            'me.staff_number',
                            'like',
                            $like
                        );
                }
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Unique Count
        |--------------------------------------------------------------------------
        */

        $recordsFiltered = DB::query()
            ->fromSub(
                (clone $query)
                    ->select(
                        'm.id'
                    )
                    ->distinct(),
                'nil_member_count'
            )
            ->count();

        /*
        |--------------------------------------------------------------------------
        | Page
        |--------------------------------------------------------------------------
        */

        $rows = $query
            ->selectRaw("
                m.id,
                m.member_number,
                m.penad_member_number,
                m.fundworx_member_number,
                m.surname,
                m.first_names,
                m.other_names,
                m.national_id,
                m.date_of_birth,
                m.date_joined_fund,
                m.membership_status,

                MAX(me.staff_number) AS staff_number,
                MAX(me.vote_number) AS vote_number,
                MAX(me.date_joined_employer) AS date_joined_employer,
                MAX(me.employment_status) AS employment_status
            ")
            ->groupBy([
                'm.id',
                'm.member_number',
                'm.penad_member_number',
                'm.fundworx_member_number',
                'm.surname',
                'm.first_names',
                'm.other_names',
                'm.national_id',
                'm.date_of_birth',
                'm.date_joined_fund',
                'm.membership_status',
            ])
            ->orderBy(
                'm.surname'
            )
            ->orderBy(
                'm.first_names'
            )
            ->orderBy(
                'm.id'
            )
            ->offset(
                $start
            )
            ->limit(
                $length
            )
            ->get();

        $data = $rows
            ->map(
                function ($row) use (
                    $latestPeriod
                ): array {
                    $formatted =
                        $this->formatMemberRow(
                            $row
                        );

                    $formatted[
                        'contribution_status'
                    ] =
                        '<span class="badge bg-warning text-dark">'
                        . 'Nil Contributor'
                        . '</span>';

                    $formatted[
                        'latest_period'
                    ] =
                        Carbon::parse(
                            $latestPeriod
                        )->format(
                            'M Y'
                        );

                    return $formatted;
                }
            )
            ->values();

        return response()->json([
            'draw' =>
                $draw,

            'recordsTotal' =>
                $recordsFiltered,

            'recordsFiltered' =>
                $recordsFiltered,

            'data' =>
                $data,
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | Latest Period For Employer Page
    |--------------------------------------------------------------------------
    */

    private function latestPeriodsForEmployers(
        array $employerIds
    ): array {
        if (empty($employerIds)) {
            return [];
        }

        return DB::table(
            'member_contributions'
        )
            ->whereIn(
                'employer_id',
                $employerIds
            )
            ->selectRaw("
                employer_id,
                MAX(period_date) AS latest_period
            ")
            ->groupBy(
                'employer_id'
            )
            ->get()
            ->mapWithKeys(
                fn ($row) => [
                    (int) $row->employer_id =>
                        $row->latest_period,
                ]
            )
            ->all();
    }


    /*
    |--------------------------------------------------------------------------
    | Nil Contributor Counts
    |--------------------------------------------------------------------------
    |
    | Counts are calculated only for the employers currently visible
    | on the Employer Membership DataTable page.
    |
    */

    private function nilContributorCountsForEmployers(
        array $employerIds,
        array $latestPeriods
    ): array {
        if (
            empty($employerIds)
            ||
            empty($latestPeriods)
        ) {
            return [];
        }

        $counts = [];

        foreach (
            $employerIds
            as $employerId
        ) {
            $latestPeriod =
                $latestPeriods[
                    $employerId
                ]
                ??
                null;

            if (!$latestPeriod) {
                $counts[
                    $employerId
                ] = 0;

                continue;
            }

            $count = DB::table('members AS m')
                ->join(
                    'member_employments AS me',
                    'me.member_id',
                    '=',
                    'm.id'
                )
                ->where(
                    'me.employer_id',
                    $employerId
                )
                ->whereNull(
                    'm.deleted_at'
                )
                ->whereRaw(
                    "LOWER(LTRIM(RTRIM(m.membership_status))) = 'active'"
                )
                ->whereNotExists(
                    function ($subQuery) use (
                        $employerId,
                        $latestPeriod
                    ): void {
                        $subQuery
                            ->selectRaw('1')
                            ->from(
                                'member_contributions AS mc'
                            )
                            ->whereColumn(
                                'mc.member_id',
                                'm.id'
                            )
                            ->where(
                                'mc.employer_id',
                                $employerId
                            )
                            ->where('mc.period_date', $latestPeriod)
                            ->whereRaw("
                                (
                                    CASE
                                        WHEN mc.source_system = 'historical_migration'
                                            THEN
                                                COALESCE(mc.employee_contribution, 0)
                                                +
                                                COALESCE(mc.employer_contribution, 0)

                                        ELSE
                                            COALESCE(mc.zwg_employee_contribution, 0)
                                            +
                                            COALESCE(mc.zwg_employer_contribution, 0)
                                    END
                                ) > 0
                            ");
                    }
                )
                ->distinct()
                ->count(
                    'm.id'
                );

            $counts[
                $employerId
            ] =
                (int) $count;
        }

        return $counts;
    }



    /* Monthly report: current active memberships, eligible by the selected month. */
    private function reportMonth(Request $request): Carbon
    {
        $month = (string) $request->input('month', now()->format('Y-m'));
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            $month = now()->format('Y-m');
        }
        return Carbon::createFromFormat('!Y-m-d', $month . '-01')->startOfMonth();
    }

    private function monthlyActiveQuery(Carbon $month): Builder
    {
        $end = $month->copy()->endOfMonth()->toDateString();
        return DB::table('member_employments AS me')
            ->join('members AS m', 'm.id', '=', 'me.member_id')
            ->whereNull('m.deleted_at')
            ->whereRaw("LOWER(LTRIM(RTRIM(m.membership_status))) = 'active'")
            ->where('m.date_joined_fund', '<=', $end)
            ->where('me.effective_from', '<=', $end);
    }

    private function monthlyContributionExists(Builder $query, Carbon $month, bool $exists): void
    {
        $method = $exists ? 'whereExists' : 'whereNotExists';
        $start = $month->toDateString();
        $next = $month->copy()->addMonth()->toDateString();
        $query->{$method}(function (Builder $sub) use ($start, $next): void {
            $sub->selectRaw('1')->from('member_contributions AS mc')
                ->whereColumn('mc.member_id', 'm.id')
                ->whereColumn('mc.employer_id', 'me.employer_id')
                ->where('mc.period_date', '>=', $start)
                ->where('mc.period_date', '<', $next)
                ->whereRaw('((COALESCE(mc.employee_contribution, 0) + COALESCE(mc.employer_contribution, 0)) > 0 OR (COALESCE(mc.zwg_employee_contribution, 0) + COALESCE(mc.zwg_employer_contribution, 0)) > 0)');
        });
    }

    /**
     * Build the month once and reuse it for the summary and employer table.
     * Read-only: no membership or contribution data is changed.
     * Only current active memberships eligible by the month are included.
     */
    private function monthlySnapshot(Carbon $month, int $employerId = 0): array
    {
        $key = 'employer_membership_monthly_v3_' . $month->format('Ym') . '_' . $employerId;

        return Cache::remember($key, now()->addMinutes(10), function () use ($month, $employerId): array {
            $end = $month->copy()->endOfMonth()->toDateString();
            $start = $month->toDateString();
            $next = $month->copy()->addMonth()->toDateString();

            // A small active-membership dataset (rather than repeated subqueries
            // against the multi-million-row contributions table).
            $activeQuery = DB::table('member_employments AS me')
                ->join('members AS m', 'm.id', '=', 'me.member_id')
                ->whereNull('m.deleted_at')
                ->whereRaw("LOWER(LTRIM(RTRIM(m.membership_status))) = 'active'")
                ->where('m.date_joined_fund', '<=', $end)
                ->where('me.effective_from', '<=', $end)
                ->select('me.employer_id', 'm.id AS member_id')
                ->distinct();

            if ($employerId > 0) {
                $activeQuery->where('me.employer_id', $employerId);
            }

            $activeRows = $activeQuery->get();
            $byEmployer = [];
            $activePairs = [];
            $fundActive = [];

            foreach ($activeRows as $row) {
                $eid = (int) $row->employer_id;
                $mid = (int) $row->member_id;
                $byEmployer[$eid] ??= ['active_members' => 0, 'contributing_members' => 0];
                $byEmployer[$eid]['active_members']++;
                $activePairs[$eid][$mid] = true;
                $fundActive[$mid] = true;
            }

            // The employer/date/member index supports a bounded month lookup.
            // One query obtains the distinct contributing memberships for the
            // month; no per-member correlated EXISTS checks are needed.
            $contributions = DB::table('employers AS e')
                ->join('member_contributions AS mc', 'mc.employer_id', '=', 'e.id')
                ->where('mc.period_date', '>=', $start)
                ->where('mc.period_date', '<', $next)
                ->whereRaw('((COALESCE(mc.employee_contribution, 0) + COALESCE(mc.employer_contribution, 0)) > 0 OR (COALESCE(mc.zwg_employee_contribution, 0) + COALESCE(mc.zwg_employer_contribution, 0)) > 0)')
                ->select('mc.employer_id', 'mc.member_id')
                ->distinct();

            if ($employerId > 0) {
                $contributions->where('e.id', $employerId);
            }

            $fundContributing = [];
            // Stream distinct rows to avoid holding unnecessary transaction data.
            foreach ($contributions->cursor() as $row) {
                $eid = (int) $row->employer_id;
                $mid = (int) $row->member_id;
                if (!isset($activePairs[$eid][$mid])) {
                    continue;
                }
                $byEmployer[$eid]['contributing_members']++;
                $fundContributing[$mid] = true;
            }

            return [
                'by_employer' => $byEmployer,
                'active_members' => count($fundActive),
                'contributing_members' => count($fundContributing),
            ];
        });
    }

    private function monthlySummary(Request $request): JsonResponse
    {
        $month = $this->reportMonth($request);
        $employerId = max(0, (int) $request->input('employer_id', 0));
        $snapshot = $this->monthlySnapshot($month, $employerId);
        $active = $snapshot['active_members'];
        $contributing = $snapshot['contributing_members'];

        return response()->json([
            'month' => $month->format('Y-m'),
            'active_members' => $active,
            'contributing_members' => $contributing,
            'non_contributing_members' => $active - $contributing,
            'contribution_rate' => $active ? round($contributing * 100 / $active, 2) : 0,
        ]);
    }

    private function monthlyEmployerData(Request $request): JsonResponse
    {
        $month = $this->reportMonth($request);
        $draw = max(0, (int) $request->input('draw', 1));
        $start = max(0, (int) $request->input('start', 0));
        $length = min(100, max(1, (int) $request->input('length', 25)));
        $search = trim((string) $request->input('search.value', ''));
        $employerId = max(0, (int) $request->input('employer_id', 0));

        $employers = DB::table('employers AS e');
        if ($employerId > 0) {
            $employers->where('e.id', $employerId);
        }
        $recordsTotal = (clone $employers)->count();

        if ($search !== '') {
            $like = '%' . $search . '%';
            $employers->where(function (Builder $q) use ($like): void {
                $q->where('e.name', 'like', $like)
                    ->orWhere('e.employer_number', 'like', $like)
                    ->orWhere('e.penad_employer_number', 'like', $like)
                    ->orWhere('e.fundworx_employer_number', 'like', $like);
            });
        }

        $recordsFiltered = (clone $employers)->count();
        $orderColumn = (int) $request->input('order.0.column', 3);
        $orderDirection = strtolower((string) $request->input('order.0.dir', 'asc')) === 'desc' ? 'desc' : 'asc';
        $sortColumns = [0 => 'e.employer_number', 1 => 'e.penad_employer_number', 2 => 'e.fundworx_employer_number', 3 => 'e.name'];
        $page = $employers->select('e.id', 'e.name', 'e.employer_number', 'e.penad_employer_number', 'e.fundworx_employer_number')
            ->orderBy($sortColumns[$orderColumn] ?? 'e.name', $orderDirection)
            ->orderBy('e.id')->offset($start)->limit($length)->get();

        $snapshot = $page->isEmpty() ? ['by_employer' => []] : $this->monthlySnapshot($month, $employerId);
        $counts = $snapshot['by_employer'];
        $rows = $page->map(function ($employer) use ($counts, $month): array {
            $id = (int) $employer->id;
            $active = (int) ($counts[$id]['active_members'] ?? 0);
            $contributing = (int) ($counts[$id]['contributing_members'] ?? 0);
            $nonContributing = $active - $contributing;

            return [
                'employer_number' => e($employer->employer_number ?: '-'),
                'penad_employer_number' => e($employer->penad_employer_number ?: '-'),
                'fundworx_employer_number' => e($employer->fundworx_employer_number ?: '-'),
                'employer_name' => e($employer->name),
                'active_members' => $this->monthlyCountLink($id, $active, 'monthly_active', $month),
                'contributing_members' => $this->monthlyCountLink($id, $contributing, 'monthly_contributing', $month),
                'non_contributing_members' => $this->monthlyCountLink($id, $nonContributing, 'monthly_non_contributing', $month),
                'contribution_rate' => $active ? number_format($contributing * 100 / $active, 2) . '%' : '0.00%',
            ];
        })->values();

        return response()->json(['draw' => $draw, 'recordsTotal' => $recordsTotal, 'recordsFiltered' => $recordsFiltered, 'data' => $rows]);
    }

    /** Export the exact monthly snapshot used by the screen, without DataTable pagination. */
    private function monthlyExport(Request $request): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $request->validate([
            'month' => ['required', 'date_format:Y-m'],
            'employer_id' => ['nullable', 'integer', 'min:1', 'exists:employers,id'],
        ]);

        if (!class_exists(ZipArchive::class)) {
            abort(500, 'PHP ZIP extension is required to export Excel workbooks.');
        }

        $month = $this->reportMonth($request);
        $employerId = max(0, (int) $request->input('employer_id', 0));
        $snapshot = $this->monthlySnapshot($month, $employerId);
        $active = (int) $snapshot['active_members'];
        $contributing = (int) $snapshot['contributing_members'];
        $nonContributing = $active - $contributing;
        $rate = $active ? round($contributing * 100 / $active, 2) : 0;

        $employers = DB::table('employers')
            ->when($employerId > 0, fn (Builder $q) => $q->where('id', $employerId))
            ->select('id', 'employer_number', 'penad_employer_number', 'fundworx_employer_number', 'name')
            ->orderBy('name')->orderBy('id')->get();

        $selectedEmployer = $employerId > 0 ? ($employers->first()->name ?? 'Selected Employer') : 'All Employers';
        $summaryRows = [
            [['Monthly Active and Contributing Membership Statistics', false]],
            [['Reporting Month', false], [$month->format('F Y'), false]],
            [['Employer Selection', false], [$selectedEmployer, false]],
            [['Basis', false], ['Current active status; joined by selected month. Historical status is not reconstructed.', false]],
            [],
            [['Statistic', false], ['Value', false]],
            [['Active Members', false], [$active, true]],
            [['Contributing Members', false], [$contributing, true]],
            [['Non-Contributing Members', false], [$nonContributing, true]],
            [['Contribution Rate (%)', false], [$rate, true]],
        ];

        $employerRows = [[
            ['PENERP Employer No.', false], ['PenAd Employer No.', false],
            ['Fundworx Employer No.', false], ['Employer', false],
            ['Active Members', false], ['Contributing Members', false],
            ['Non-Contributing Members', false], ['Contribution Rate (%)', false],
        ]];

        foreach ($employers as $employer) {
            $counts = $snapshot['by_employer'][(int) $employer->id] ?? [];
            $a = (int) ($counts['active_members'] ?? 0);
            $c = (int) ($counts['contributing_members'] ?? 0);
            $employerRows[] = [
                [(string) ($employer->employer_number ?? ''), false],
                [(string) ($employer->penad_employer_number ?? ''), false],
                [(string) ($employer->fundworx_employer_number ?? ''), false],
                [(string) $employer->name, false],
                [$a, true], [$c, true], [$a - $c, true],
                [$a ? round($c * 100 / $a, 2) : 0, true],
            ];
        }

        $employerRows[] = [
            ['', false], ['', false], ['', false], ['FUND TOTAL', false],
            [$active, true], [$contributing, true], [$nonContributing, true], [$rate, true],
        ];

        $path = tempnam(sys_get_temp_dir(), 'penerp_membership_');
        if ($path === false) {
            abort(500, 'Unable to create the Excel export file.');
        }
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            @unlink($path);
            abort(500, 'Unable to create the Excel workbook.');
        }

        try {
            $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
            $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
            $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Fund Summary" sheetId="1" r:id="rId1"/><sheet name="Employer Statistics" sheetId="2" r:id="rId2"/></sheets></workbook>');
            $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/></Relationships>');
            $zip->addFromString('xl/worksheets/sheet1.xml', $this->monthlyExportSheet($summaryRows));
            $zip->addFromString('xl/worksheets/sheet2.xml', $this->monthlyExportSheet($employerRows));
        } finally {
            $zip->close();
        }

        $filename = 'PENERP_Monthly_Membership_' . $month->format('Y_m') . ($employerId ? '_Employer_' . $employerId : '_All_Employers') . '.xlsx';
        return response()->download($path, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-store, private',
        ])->deleteFileAfterSend(true);
    }

    /** Build a simple Excel worksheet; IDs remain text to preserve leading zeros. */
    private function monthlyExportSheet(array $rows): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $xml .= '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        foreach ($rows as $rowIndex => $cells) {
            $xml .= '<row r="' . ($rowIndex + 1) . '">';
            foreach ($cells as $columnIndex => $cell) {
                [$value, $numeric] = $cell;
                $column = '';
                $number = $columnIndex + 1;
                while ($number > 0) {
                    $number--;
                    $column = chr(65 + ($number % 26)) . $column;
                    $number = intdiv($number, 26);
                }
                $ref = $column . ($rowIndex + 1);
                if ($numeric) {
                    $xml .= '<c r="' . $ref . '"><v>' . (float) $value . '</v></c>';
                } else {
                    $safe = htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                    $xml .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . $safe . '</t></is></c>';
                }
            }
            $xml .= '</row>';
        }
        return $xml . '</sheetData></worksheet>';
    }

    private function monthlyCountLink(int $employerId, int $count, string $status, Carbon $month): string
    {
        if ($count === 0) {
            return '<span class="text-muted">0</span>';
        }
        $url = route('pensions-administration.updates.reports.employer-membership.members', [
            'employer' => $employerId, 'status' => $status, 'month' => $month->format('Y-m'),
        ]);
        return '<a class="fw-semibold text-primary text-decoration-none" href="' . e($url) . '">' . number_format($count) . '</a>';
    }

    private function monthlyMemberData(Request $request, Employer $employer, string $status, int $draw, int $start, int $length): JsonResponse
    {
        $month = $this->reportMonth($request);
        $query = $this->monthlyActiveQuery($month)->where('me.employer_id', $employer->id);
        if ($status !== 'monthly_active') {
            $this->monthlyContributionExists($query, $month, $status === 'monthly_contributing');
        }
        $search = trim((string) $request->input('search.value', ''));
        if ($search !== '') {
            $like = '%' . $search . '%';
            $query->where(function (Builder $q) use ($like): void {
                $q->where('m.member_number', 'like', $like)
                    ->orWhere('m.penad_member_number', 'like', $like)
                    ->orWhere('m.fundworx_member_number', 'like', $like)
                    ->orWhere('m.surname', 'like', $like)
                    ->orWhere('m.first_names', 'like', $like)
                    ->orWhere('m.national_id', 'like', $like)
                    ->orWhere('me.staff_number', 'like', $like);
            });
        }
        $count = (clone $query)->distinct()->count('m.id');
        $rows = $query->selectRaw('m.id, m.member_number, m.penad_member_number, m.fundworx_member_number, m.surname, m.first_names, m.other_names, m.national_id, m.date_of_birth, m.date_joined_fund, m.membership_status, MAX(me.staff_number) AS staff_number, MAX(me.vote_number) AS vote_number, MAX(me.date_joined_employer) AS date_joined_employer, MAX(me.employment_status) AS employment_status')
            ->groupBy('m.id', 'm.member_number', 'm.penad_member_number', 'm.fundworx_member_number', 'm.surname', 'm.first_names', 'm.other_names', 'm.national_id', 'm.date_of_birth', 'm.date_joined_fund', 'm.membership_status')
            ->orderBy('m.surname')->orderBy('m.first_names')->orderBy('m.id')
            ->offset($start)->limit($length)->get();
        $data = $rows->map(function ($row) use ($status, $month): array {
            $result = $this->formatMemberRow($row);
            $result['contribution_status'] = $status === 'monthly_contributing'
                ? '<span class="badge bg-success">Contributing</span>'
                : ($status === 'monthly_non_contributing' ? '<span class="badge bg-warning text-dark">Non-Contributing</span>' : '-');
            $result['latest_period'] = $month->format('M Y');
            return $result;
        })->values();
        return response()->json(['draw' => $draw, 'recordsTotal' => $count, 'recordsFiltered' => $count, 'data' => $data]);
    }

    /*
    |--------------------------------------------------------------------------
    | Format Member Row
    |--------------------------------------------------------------------------
    */

    private function formatMemberRow(
        mixed $row
    ): array {
        $memberName = trim(
            implode(
                ' ',
                array_filter([
                    $row->first_names,
                    $row->other_names,
                    $row->surname,
                ])
            )
        );

        return [
            'member_number' =>
                e(
                    $row->member_number
                    ?: '-'
                ),

            'penad_member_number' =>
                e(
                    $row->penad_member_number
                    ?: '-'
                ),

            'fundworx_member_number' =>
                e(
                    $row->fundworx_member_number
                    ?: '-'
                ),

            'staff_number' =>
                e(
                    $row->staff_number
                    ?: '-'
                ),

            'member' =>
                '<strong>'
                . e(
                    $memberName
                    ?: '-'
                )
                . '</strong>',

            'national_id' =>
                e(
                    $row->national_id
                    ?: '-'
                ),

            'date_of_birth' =>
                $row->date_of_birth
                    ? Carbon::parse(
                        $row->date_of_birth
                    )->format(
                        'd M Y'
                    )
                    : '-',

            'date_joined_fund' =>
                $row->date_joined_fund
                    ? Carbon::parse(
                        $row->date_joined_fund
                    )->format(
                        'd M Y'
                    )
                    : '-',

            'date_joined_employer' =>
                $row->date_joined_employer
                    ? Carbon::parse(
                        $row->date_joined_employer
                    )->format(
                        'd M Y'
                    )
                    : '-',

            'membership_status' =>
                $this->statusBadge(
                    $row->membership_status
                ),

            'employment_status' =>
                e(
                    $row->employment_status
                    ?: '-'
                ),

            'contribution_status' =>
                '-',

            'latest_period' =>
                '-',

            'action' =>
                '<a href="'
                . e(
                    route(
                        'pensions-administration.updates.members.show',
                        $row->id
                    )
                )
                . '" class="btn btn-sm btn-light me-1">'
                . '<i class="mdi mdi-eye-outline"></i>'
                . '</a>'

                . '<a href="'
                . e(
                    route(
                        'pensions-administration.updates.members.edit',
                        $row->id
                    )
                )
                . '" class="btn btn-sm btn-primary">'
                . '<i class="mdi mdi-pencil-outline"></i>'
                . '</a>',
        ];
    }


    /*
    |--------------------------------------------------------------------------
    | Clickable Count
    |--------------------------------------------------------------------------
    */

    private function memberCountLink(
        int $employerId,
        int $count,
        ?string $status
    ): string {
        if ($count <= 0) {
            return '<span class="text-muted">0</span>';
        }

        $parameters = [
            'employer' =>
                $employerId,
        ];

        if ($status !== null) {
            $parameters[
                'status'
            ] =
                $status;
        }

        $url = route(
            'pensions-administration.updates.reports.employer-membership.members',
            $parameters
        );

        $class =
            $status === 'nil_contributor'
                ? 'text-warning'
                : 'text-primary';

        return
            '<a href="'
            . e($url)
            . '" class="fw-semibold '
            . $class
            . ' text-decoration-none">'
            . number_format(
                $count
            )
            . '</a>';
    }


    /*
    |--------------------------------------------------------------------------
    | Membership Status Badge
    |--------------------------------------------------------------------------
    */

    private function statusBadge(
        mixed $status
    ): string {
        $status = strtolower(
            trim(
                (string) $status
            )
        );

        $class =
            match ($status) {
                'active' =>
                    'bg-success',

                'exited' =>
                    'bg-dark',

                'inactive' =>
                    'bg-secondary',

                'suspended' =>
                    'bg-danger',

                'waiting approval',
                'waiting_approval' =>
                    'bg-warning text-dark',

                'deferred' =>
                    'bg-info text-dark',

                default =>
                    'bg-secondary',
            };

        $label =
            match ($status) {
                'waiting_approval' =>
                    'Waiting Approval',

                default =>
                    ucwords(
                        str_replace(
                            '_',
                            ' ',
                            $status
                        )
                    ),
            };

        return
            '<span class="badge '
            . $class
            . '">'
            . e(
                $label
                ?: 'Not Specified'
            )
            . '</span>';
    }
}