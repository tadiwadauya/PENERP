<?php

namespace App\Services\PensionsAdministration\Contributions;

use App\Models\PensionsAdministration\Contributions\ContributionImportBatch;
use App\Models\PensionsAdministration\Contributions\ContributionImportRow;
use App\Models\PensionsAdministration\Contributions\ContributionPeriodMemberStatus;
use App\Models\PensionsAdministration\Updates\Member;
use App\Models\PensionsAdministration\Updates\MemberEmployment;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

class ContributionPostingService
{
    /*
    |--------------------------------------------------------------------------
    | Processing Chunk Size
    |--------------------------------------------------------------------------
    |
    | Rows are read from staging in manageable chunks so that large monthly
    | schedules do not need to be loaded completely into memory.
    |
    */

    private const PROCESS_CHUNK_SIZE = 500;


    /*
    |--------------------------------------------------------------------------
    | SQL Server Insert Chunk Size
    |--------------------------------------------------------------------------
    |
    | SQL Server has a parameter limit per statement.
    |
    | member_contributions contains many columns, therefore bulk inserts are
    | deliberately kept small.
    |
    */

    private const INSERT_CHUNK_SIZE = 25;


    public function __construct(
        private readonly ContributionNewMemberService $newMemberService,
        private readonly ContributionMemberMatcher $memberMatcher
    ) {
    }


    /*
    |--------------------------------------------------------------------------
    | Post Monthly Expected Contributions
    |--------------------------------------------------------------------------
    */

    public function post(
        ContributionImportBatch $batch,
        int $postedBy
    ): void {
        /*
        |--------------------------------------------------------------------------
        | Reload Batch
        |--------------------------------------------------------------------------
        */

        $batch =
            ContributionImportBatch::query()
                ->with([
                    'contributionPeriod',
                    'employer',
                ])
                ->findOrFail(
                    $batch->id
                );


        /*
        |--------------------------------------------------------------------------
        | Workflow Validation
        |--------------------------------------------------------------------------
        */

        if (
            !in_array(
                $batch->status,
                [
                    'approved',
                    'posting',
                ],
                true
            )
        ) {
            throw new RuntimeException(
                'Only an approved contribution batch can be posted.'
            );
        }


        /*
        |--------------------------------------------------------------------------
        | Prevent Double Posting
        |--------------------------------------------------------------------------
        */

        if (
            $batch->posted_at
            ||
            $batch->status === 'posted'
        ) {
            throw new RuntimeException(
                'This contribution batch has already been posted.'
            );
        }


        /*
        |--------------------------------------------------------------------------
        | Complete Validation Required
        |--------------------------------------------------------------------------
        |
        | Posting is all-or-nothing. Every staging row must be valid. Warning rows
        | must first be explicitly approved and error rows can never be approved.
        |
        */

        $totalRows = ContributionImportRow::query()
            ->where('import_batch_id', $batch->id)
            ->count();

        $validRows = ContributionImportRow::query()
            ->where('import_batch_id', $batch->id)
            ->where('validation_status', 'valid')
            ->count();

        $warningRows = ContributionImportRow::query()
            ->where('import_batch_id', $batch->id)
            ->where('validation_status', 'warning')
            ->count();

        $errorRows = ContributionImportRow::query()
            ->where('import_batch_id', $batch->id)
            ->where('validation_status', 'error')
            ->count();

        if ($totalRows <= 0) {
            throw new RuntimeException(
                'The contribution batch does not contain any rows to post.'
            );
        }

        if ($errorRows > 0) {
            throw new RuntimeException(
                'The contribution batch contains ' . $errorRows . ' validation error(s) and cannot be posted.'
            );
        }

        if ($warningRows > 0) {
            throw new RuntimeException(
                'The contribution batch contains ' . $warningRows . ' warning row(s). Review and approve the warnings before posting.'
            );
        }

        if ($validRows !== $totalRows) {
            throw new RuntimeException(
                'The contribution batch cannot be posted because every row must be valid. Expected '
                . $totalRows . ' valid row(s), but found ' . $validRows . '.'
            );
        }


        /*
        |--------------------------------------------------------------------------
        | Contribution Period
        |--------------------------------------------------------------------------
        */

        $period =
            $batch->contributionPeriod;


        if (!$period) {
            throw new RuntimeException(
                'The contribution batch does not have a valid contribution period.'
            );
        }


        /*
        |--------------------------------------------------------------------------
        | Period Year
        |--------------------------------------------------------------------------
        */

        $periodYear =
            (int) (
                $period->period_year
                ?? 0
            );


        /*
        |--------------------------------------------------------------------------
        | Period Month
        |--------------------------------------------------------------------------
        */

        $periodMonth =
            (int) (
                $period->period_month
                ?? 0
            );


        if (
            $periodYear <= 0
            ||
            $periodMonth < 1
            ||
            $periodMonth > 12
        ) {
            throw new RuntimeException(
                'The contribution period does not contain a valid year and month.'
            );
        }


        /*
        |--------------------------------------------------------------------------
        | Period Date
        |--------------------------------------------------------------------------
        */

        $periodDate =
            $this->resolvePeriodDate(
                periodYear:
                    $periodYear,

                periodMonth:
                    $periodMonth,

                existingPeriodDate:
                    $period->period_date
                    ?? null
            );


        // MC-001: December 2025 is the opening month. Earlier months are exempt.
        // Pre-flight validation provides an immediate, readable error.
        $this->assertPreviousMonthPosted($batch, $periodYear, $periodMonth);

        /*
        |--------------------------------------------------------------------------
        | Due Date
        |--------------------------------------------------------------------------
        */

        $dueDate =
            $this->resolveDueDate(
                batch:
                    $batch,

                period:
                    $period,

                periodDate:
                    $periodDate
            );


        /*
        |--------------------------------------------------------------------------
        | Batch Currency
        |--------------------------------------------------------------------------
        */

        $batchCurrency =
            strtoupper(
                trim(
                    (string) (
                        $batch->currency_code
                        ??
                        'ZWG'
                    )
                )
            );


        if (
            !in_array(
                $batchCurrency,
                [
                    'ZWG',
                    'USD',
                ],
                true
            )
        ) {
            throw new RuntimeException(
                'Unsupported contribution currency: '
                . $batchCurrency
                . '.'
            );
        }


        /*
        |--------------------------------------------------------------------------
        | Contribution Rows
        |--------------------------------------------------------------------------
        */

        $totalRows =
            ContributionImportRow::query()
                ->where(
                    'import_batch_id',
                    $batch->id
                )
                ->count();


        if (
            $totalRows === 0
        ) {
            throw new RuntimeException(
                'There are no contribution rows available for posting.'
            );
        }


        /*
        |--------------------------------------------------------------------------
        | Existing Posted Records
        |--------------------------------------------------------------------------
        |
        | This is an additional safety check before starting.
        |
        */

        $existingPostedRows =
            DB::table(
                'member_contributions'
            )
                ->where(
                    'import_batch_id',
                    $batch->id
                )
                ->count();


        if (
            $existingPostedRows > 0
        ) {
            throw new RuntimeException(
                'Contribution records already exist for this batch. '
                . 'Posting has been stopped to prevent duplicate expected contributions.'
            );
        }


        /*
        |--------------------------------------------------------------------------
        | member_contributions Schema
        |--------------------------------------------------------------------------
        |
        | Read SQL Server metadata ONCE.
        |
        */

        $contributionColumns =
            Schema::getColumnListing(
                'member_contributions'
            );


        $availableColumns =
            array_flip(
                $contributionColumns
            );


        /*
        |--------------------------------------------------------------------------
        | Required member_contributions Columns
        |--------------------------------------------------------------------------
        */

        $requiredColumns = [
            'member_id',
            'employer_id',
            'contribution_period_id',
            'source_system',
            'period_date',
            'period_year',
            'period_month',
            'transaction_type',
        ];


        foreach (
            $requiredColumns
            as $requiredColumn
        ) {
            if (
                !isset(
                    $availableColumns[
                        $requiredColumn
                    ]
                )
            ) {
                throw new RuntimeException(
                    'The member_contributions table does not contain required column: '
                    . $requiredColumn
                    . '.'
                );
            }
        }


        /*
        |--------------------------------------------------------------------------
        | Start Posting
        |--------------------------------------------------------------------------
        */

        $batch->update([
            'status' =>
                'posting',

            'progress_percentage' =>
                5,

            'posted_rows' =>
                0,

            'failure_reason' =>
                null,

            'completed_at' =>
                null,
        ]);


        try {

            /*
            |--------------------------------------------------------------------------
            | Atomic Posting Transaction
            |--------------------------------------------------------------------------
            |
            | Expected contribution posting is financial/member history data.
            |
            | If an error occurs, the complete posting transaction is rolled
            | back instead of leaving a partially posted contribution batch.
            |
            */

            DB::transaction(
                function () use (
                    $batch,
                    $postedBy,
                    $period,
                    $periodYear,
                    $periodMonth,
                    $periodDate,
                    $dueDate,
                    $batchCurrency,
                    $totalRows,
                    $availableColumns
                ): void {

                    /*
                    |--------------------------------------------------------------------------
                    | Lock Batch
                    |--------------------------------------------------------------------------
                    */

                    $lockedBatch =
                        ContributionImportBatch::query()
                            ->with([
                                'contributionPeriod',
                    'employer',
                            ])
                            ->where(
                                'id',
                                $batch->id
                            )
                            ->lockForUpdate()
                            ->firstOrFail();


                    // Serialize posting for this employer. The same employer row is
                    // locked for every currency and contribution month.
                    DB::table('employers')
                        ->where('id', $lockedBatch->employer_id)
                        ->lockForUpdate()
                        ->first();

                    // Recheck under the employer lock to prevent concurrent
                    // posting of later months before earlier months complete.
                    $this->assertPreviousMonthPosted($lockedBatch, $periodYear, $periodMonth);

                    /*
                    |--------------------------------------------------------------------------
                    | Recheck Workflow
                    |--------------------------------------------------------------------------
                    */

                    if (
                        !in_array(
                            $lockedBatch->status,
                            [
                                'approved',
                                'posting',
                            ],
                            true
                        )
                    ) {
                        throw new RuntimeException(
                            'This contribution batch is no longer available for posting.'
                        );
                    }


                    /*
                    |--------------------------------------------------------------------------
                    | Recheck Double Posting
                    |--------------------------------------------------------------------------
                    */

                    if (
                        $lockedBatch->posted_at
                        ||
                        $lockedBatch->status === 'posted'
                    ) {
                        throw new RuntimeException(
                            'This contribution batch has already been posted.'
                        );
                    }


                    /*
                    |--------------------------------------------------------------------------
                    | Financial Records Double Check
                    |--------------------------------------------------------------------------
                    */

                    $alreadyInserted =
                        DB::table(
                            'member_contributions'
                        )
                            ->where(
                                'import_batch_id',
                                $lockedBatch->id
                            )
                            ->exists();


                    if ($alreadyInserted) {
                        throw new RuntimeException(
                            'Contribution records already exist for this batch.'
                        );
                    }


                    /*
                    |--------------------------------------------------------------------------
                    | Posting Counters
                    |--------------------------------------------------------------------------
                    */

                    $postedRows =
                        0;


                    /*
                    |--------------------------------------------------------------------------
                    | Process Contribution Rows
                    |--------------------------------------------------------------------------
                    */

                    ContributionImportRow::query()
                        ->where(
                            'import_batch_id',
                            $lockedBatch->id
                        )
                        ->orderBy(
                            'id'
                        )
                        ->chunkById(
                            self::PROCESS_CHUNK_SIZE,

                            function (
                                $rows
                            ) use (
                                $lockedBatch,
                                $postedBy,
                                $period,
                                $periodYear,
                                $periodMonth,
                                $periodDate,
                                $dueDate,
                                $batchCurrency,
                                $totalRows,
                                $availableColumns,
                                &$postedRows
                            ): void {

                                /*
                                |--------------------------------------------------------------------------
                                | Contribution Insert Payload
                                |--------------------------------------------------------------------------
                                */

                                $insertRows =
                                    [];


                                foreach (
                                    $rows
                                    as $row
                                ) {

                                    /*
                                    |--------------------------------------------------------------------------
                                    | Validation Status
                                    |--------------------------------------------------------------------------
                                    */

                                    if ($row->validation_status !== 'valid') {
                                        throw new RuntimeException('Excel row ' . $row->row_number . ' is not valid for posting.');
                                    }

                                    /*
                                    |--------------------------------------------------------------------------
                                    | Resolve Member
                                    |--------------------------------------------------------------------------
                                    */

                                    $memberId =
                                        $row->matched_member_id;


                                    $identityData = $row->normalized_data ?? [];
                                    if (!is_array($identityData) || !$lockedBatch->employer) {
                                        throw new RuntimeException('Excel row ' . $row->row_number . ': identity data or employer is missing.');
                                    }

                                    if ($row->is_new_member) {
                                        if ($memberId && !$row->member_created) {
                                            throw new RuntimeException('Excel row ' . $row->row_number . ': proposed new member already has an unexpected matched member.');
                                        }
                                        if (!$row->member_created) {
                                            $identityMatch = $this->memberMatcher->match($lockedBatch->employer, $identityData);
                                            if ($identityMatch['conflict'] || $identityMatch['match_type'] !== 'new_member') {
                                                throw new RuntimeException('Excel row ' . $row->row_number . ': new-member identity must be reviewed before posting. ' . ($identityMatch['message'] ?? 'An existing membership may already match.'));
                                            }
                                        } else {
                                            if (!$row->created_member_id || (int) $memberId !== (int) $row->created_member_id) {
                                                throw new RuntimeException('Excel row ' . $row->row_number . ': created-member linkage is inconsistent.');
                                            }
                                            $createdMember = Member::query()->find($memberId);
                                            if (!$createdMember || !MemberEmployment::query()->where('member_id', $memberId)->where('employer_id', $lockedBatch->employer_id)->exists()) {
                                                throw new RuntimeException('Excel row ' . $row->row_number . ': created membership is missing or belongs to another employer.');
                                            }
                                        }
                                    } else {
                                        if (!$memberId) {
                                            throw new RuntimeException('Excel row ' . $row->row_number . ': existing membership is not linked.');
                                        }
                                        $identityMatch = $this->memberMatcher->match($lockedBatch->employer, $identityData);
                                        if ($identityMatch['conflict'] || !$identityMatch['member'] || (int) $identityMatch['member']->id !== (int) $memberId) {
                                            throw new RuntimeException('Excel row ' . $row->row_number . ': stored membership no longer passes identity verification. ' . ($identityMatch['message'] ?? 'Member identifiers differ.'));
                                        }
                                    }

                                    /*
                                    |--------------------------------------------------------------------------
                                    | Proposed New Member
                                    |--------------------------------------------------------------------------
                                    */

                                    if (
                                        !$memberId
                                        &&
                                        $row->is_new_member
                                    ) {
                                        $newMember =
                                            $this
                                                ->newMemberService
                                                ->create(
                                                    $row
                                                );


                                        $memberId =
                                            $newMember->id;


                                        /*
                                        |--------------------------------------------------------------------------
                                        | Refresh Row
                                        |--------------------------------------------------------------------------
                                        |
                                        | ContributionNewMemberService writes the newly generated
                                        | PENERP/PenAd number back into normalized_data.
                                        |
                                        */

                                        $row->refresh();
                                    }


                                    /*
                                    |--------------------------------------------------------------------------
                                    | Member Must Exist
                                    |--------------------------------------------------------------------------
                                    */

                                    if (!$memberId) {
                                        throw new RuntimeException(
                                            'Contribution Excel row '
                                            . $row->row_number
                                            . ' is not linked to a valid member.'
                                        );
                                    }


                                    /*
                                    |--------------------------------------------------------------------------
                                    | Normalized Excel Data
                                    |--------------------------------------------------------------------------
                                    */

                                    $data =
                                        $row->normalized_data
                                        ?? [];


                                    /*
                                    |--------------------------------------------------------------------------
                                    | Member References
                                    |--------------------------------------------------------------------------
                                    */

                                    $penerpMemberNumber =
                                        $this->stringValue(
                                            $data[
                                                'penerp_member_number'
                                            ]
                                            ?? null
                                        );


                                    $penadMemberNumber =
                                        $this->stringValue(
                                            $data[
                                                'penad_member_number'
                                            ]
                                            ??
                                            $data[
                                                'pension_reference_number'
                                            ]
                                            ??
                                            null
                                        );


                                    $storedMember = Member::query()->findOrFail($memberId);
                                    $storedPenad = $this->stringValue($storedMember->penad_member_number);
                                    if (!$storedPenad || preg_match('/^0+(?:\.0+)?$/', $storedPenad)) {
                                        throw new RuntimeException('Excel row ' . $row->row_number . ': membership has no valid PenAd identifier.');
                                    }
                                    $penadMemberNumber = $storedPenad;

                                    $fundworxMemberNumber =
                                        $this->stringValue(
                                            $data[
                                                'fundworx_member_number'
                                            ]
                                            ?? null
                                        );


                                    $staffNumber =
                                        $this->stringValue(
                                            $data[
                                                'staff_number'
                                            ]
                                            ?? null
                                        );


                                    /*
                                    |--------------------------------------------------------------------------
                                    | Scheme Code
                                    |--------------------------------------------------------------------------
                                    */

                                    $schemeCode =
                                        $this->stringValue(
                                            $data[
                                                'scheme_code'
                                            ]
                                            ??
                                            $lockedBatch->scheme_code
                                            ??
                                            $period->scheme_code
                                            ??
                                            null
                                        );


                                    /*
                                    |--------------------------------------------------------------------------
                                    | Payment Flag
                                    |--------------------------------------------------------------------------
                                    */

                                    $paymentFlag =
                                        $this->stringValue(
                                            $data[
                                                'payment_flag'
                                            ]
                                            ?? null
                                        );


                                    /*
                                    |--------------------------------------------------------------------------
                                    | Comments
                                    |--------------------------------------------------------------------------
                                    */

                                    $comments =
                                        $this->stringValue(
                                            $data[
                                                'comments'
                                            ]
                                            ?? null
                                        );


                                    /*
                                    |--------------------------------------------------------------------------
                                    | USD Amounts
                                    |--------------------------------------------------------------------------
                                    |
                                    | Explicit legacy USD fields take precedence.
                                    |
                                    | If this batch is USD and the current template contains
                                    | generic columns such as employee_contribution, those
                                    | generic values are mapped into USD.
                                    |
                                    */

                                    $usdBasicPay =
                                        $this->financialValue(
                                            data:
                                                $data,

                                            specificKey:
                                                'usd_basic_pay',

                                            genericKey:
                                                'basic_pay',

                                            useGeneric:
                                                $batchCurrency === 'USD'
                                        );


                                    $usdEmployeeRate =
                                        $this->financialValue(
                                            data:
                                                $data,

                                            specificKey:
                                                'usd_employee_rate',

                                            genericKey:
                                                'employee_rate',

                                            useGeneric:
                                                $batchCurrency === 'USD'
                                        );


                                    $usdEmployerRate =
                                        $this->financialValue(
                                            data:
                                                $data,

                                            specificKey:
                                                'usd_employer_rate',

                                            genericKey:
                                                'employer_rate',

                                            useGeneric:
                                                $batchCurrency === 'USD'
                                        );


                                    $usdEmployeeContribution =
                                        $this->financialValue(
                                            data:
                                                $data,

                                            specificKey:
                                                'usd_employee_contribution',

                                            genericKey:
                                                'employee_contribution',

                                            useGeneric:
                                                $batchCurrency === 'USD'
                                        );


                                    $usdEmployerContribution =
                                        $this->financialValue(
                                            data:
                                                $data,

                                            specificKey:
                                                'usd_employer_contribution',

                                            genericKey:
                                                'employer_contribution',

                                            useGeneric:
                                                $batchCurrency === 'USD'
                                        );


                                    $usdEmployeeAvc =
                                        $this->financialValue(
                                            data:
                                                $data,

                                            specificKey:
                                                'usd_employee_avc',

                                            genericKey:
                                                'employee_avc',

                                            useGeneric:
                                                $batchCurrency === 'USD'
                                        );


                                    $usdEmployerAvc =
                                        $this->financialValue(
                                            data:
                                                $data,

                                            specificKey:
                                                'usd_employer_avc',

                                            genericKey:
                                                'employer_avc',

                                            useGeneric:
                                                $batchCurrency === 'USD'
                                        );


                                    $usdEmployeeArrear =
                                        $this->financialValue(
                                            data:
                                                $data,

                                            specificKey:
                                                'usd_employee_arrear',

                                            genericKey:
                                                'employee_arrear',

                                            useGeneric:
                                                $batchCurrency === 'USD'
                                        );


                                    $usdEmployerArrear =
                                        $this->financialValue(
                                            data:
                                                $data,

                                            specificKey:
                                                'usd_employer_arrear',

                                            genericKey:
                                                'employer_arrear',

                                            useGeneric:
                                                $batchCurrency === 'USD'
                                        );


                                    $usdEmployeeTransferIn =
                                        $this->financialValue(
                                            data:
                                                $data,

                                            specificKey:
                                                'usd_employee_transfer_in',

                                            genericKey:
                                                'employee_transfer_in',

                                            useGeneric:
                                                $batchCurrency === 'USD'
                                        );


                                    $usdEmployerTransferIn =
                                        $this->financialValue(
                                            data:
                                                $data,

                                            specificKey:
                                                'usd_employer_transfer_in',

                                            genericKey:
                                                'employer_transfer_in',

                                            useGeneric:
                                                $batchCurrency === 'USD'
                                        );


                                    $usdEmployeeLateInterest =
                                        $this->financialValue(
                                            data:
                                                $data,

                                            specificKey:
                                                'usd_employee_late_interest',

                                            genericKey:
                                                'employee_late_interest',

                                            useGeneric:
                                                $batchCurrency === 'USD'
                                        );


                                    $usdEmployerLateInterest =
                                        $this->financialValue(
                                            data:
                                                $data,

                                            specificKey:
                                                'usd_employer_late_interest',

                                            genericKey:
                                                'employer_late_interest',

                                            useGeneric:
                                                $batchCurrency === 'USD'
                                        );


                                    /*
                                    |--------------------------------------------------------------------------
                                    | ZWG Amounts
                                    |--------------------------------------------------------------------------
                                    */

                                    $zwgBasicPay =
                                        $this->financialValue(
                                            data:
                                                $data,

                                            specificKey:
                                                'zwg_basic_pay',

                                            genericKey:
                                                'basic_pay',

                                            useGeneric:
                                                $batchCurrency === 'ZWG'
                                        );


                                    $zwgEmployeeRate =
                                        $this->financialValue(
                                            data:
                                                $data,

                                            specificKey:
                                                'zwg_employee_rate',

                                            genericKey:
                                                'employee_rate',

                                            useGeneric:
                                                $batchCurrency === 'ZWG'
                                        );


                                    $zwgEmployerRate =
                                        $this->financialValue(
                                            data:
                                                $data,

                                            specificKey:
                                                'zwg_employer_rate',

                                            genericKey:
                                                'employer_rate',

                                            useGeneric:
                                                $batchCurrency === 'ZWG'
                                        );


                                    $zwgEmployeeContribution =
                                        $this->financialValue(
                                            data:
                                                $data,

                                            specificKey:
                                                'zwg_employee_contribution',

                                            genericKey:
                                                'employee_contribution',

                                            useGeneric:
                                                $batchCurrency === 'ZWG'
                                        );


                                    $zwgEmployerContribution =
                                        $this->financialValue(
                                            data:
                                                $data,

                                            specificKey:
                                                'zwg_employer_contribution',

                                            genericKey:
                                                'employer_contribution',

                                            useGeneric:
                                                $batchCurrency === 'ZWG'
                                        );


                                    $zwgEmployeeAvc =
                                        $this->financialValue(
                                            data:
                                                $data,

                                            specificKey:
                                                'zwg_employee_avc',

                                            genericKey:
                                                'employee_avc',

                                            useGeneric:
                                                $batchCurrency === 'ZWG'
                                        );


                                    $zwgEmployerAvc =
                                        $this->financialValue(
                                            data:
                                                $data,

                                            specificKey:
                                                'zwg_employer_avc',

                                            genericKey:
                                                'employer_avc',

                                            useGeneric:
                                                $batchCurrency === 'ZWG'
                                        );


                                    $zwgEmployeeArrear =
                                        $this->financialValue(
                                            data:
                                                $data,

                                            specificKey:
                                                'zwg_employee_arrear',

                                            genericKey:
                                                'employee_arrear',

                                            useGeneric:
                                                $batchCurrency === 'ZWG'
                                        );


                                    $zwgEmployerArrear =
                                        $this->financialValue(
                                            data:
                                                $data,

                                            specificKey:
                                                'zwg_employer_arrear',

                                            genericKey:
                                                'employer_arrear',

                                            useGeneric:
                                                $batchCurrency === 'ZWG'
                                        );


                                    $zwgEmployeeTransferIn =
                                        $this->financialValue(
                                            data:
                                                $data,

                                            specificKey:
                                                'zwg_employee_transfer_in',

                                            genericKey:
                                                'employee_transfer_in',

                                            useGeneric:
                                                $batchCurrency === 'ZWG'
                                        );


                                    $zwgEmployerTransferIn =
                                        $this->financialValue(
                                            data:
                                                $data,

                                            specificKey:
                                                'zwg_employer_transfer_in',

                                            genericKey:
                                                'employer_transfer_in',

                                            useGeneric:
                                                $batchCurrency === 'ZWG'
                                        );


                                    $zwgEmployeeLateInterest =
                                        $this->financialValue(
                                            data:
                                                $data,

                                            specificKey:
                                                'zwg_employee_late_interest',

                                            genericKey:
                                                'employee_late_interest',

                                            useGeneric:
                                                $batchCurrency === 'ZWG'
                                        );


                                    $zwgEmployerLateInterest =
                                        $this->financialValue(
                                            data:
                                                $data,

                                            specificKey:
                                                'zwg_employer_late_interest',

                                            genericKey:
                                                'employer_late_interest',

                                            useGeneric:
                                                $batchCurrency === 'ZWG'
                                        );


                                    /*
                                    |--------------------------------------------------------------------------
                                    | Candidate Database Payload
                                    |--------------------------------------------------------------------------
                                    */

                                    $candidatePayload = [

                                        /*
                                        |--------------------------------------------------------------------------
                                        | Relationships
                                        |--------------------------------------------------------------------------
                                        */

                                        'member_id' =>
                                            $memberId,

                                        'employer_id' =>
                                            $lockedBatch->employer_id,

                                        'contribution_period_id' =>
                                            $lockedBatch
                                                ->contribution_period_id,

                                        'import_batch_id' =>
                                            $lockedBatch->id,

                                        'import_row_id' =>
                                            $row->id,


                                        /*
                                        |--------------------------------------------------------------------------
                                        | Source Information
                                        |--------------------------------------------------------------------------
                                        */

                                        'source_row_number' =>
                                            $row->row_number,

                                        'source_system' =>
                                            'PENERP',


                                        /*
                                        |--------------------------------------------------------------------------
                                        | Member References
                                        |--------------------------------------------------------------------------
                                        */

                                        'penerp_member_number' =>
                                            $penerpMemberNumber,

                                        'penad_member_number' =>
                                            $penadMemberNumber,

                                        'fundworx_member_number' =>
                                            $fundworxMemberNumber,

                                        'staff_number' =>
                                            $staffNumber,


                                        /*
                                        |--------------------------------------------------------------------------
                                        | Contribution Period
                                        |--------------------------------------------------------------------------
                                        */

                                        'period_date' =>
                                            $periodDate,

                                        'period_year' =>
                                            $periodYear,

                                        'period_month' =>
                                            $periodMonth,

                                        'due_date' =>
                                            $dueDate,

                                        'scheme_code' =>
                                            $schemeCode,


                                        /*
                                        |--------------------------------------------------------------------------
                                        | Transaction Classification
                                        |--------------------------------------------------------------------------
                                        |
                                        | These are EXPECTED contributions / contributions due.
                                        |
                                        | They are NOT employer cash receipts.
                                        |
                                        */

                                        'transaction_type' =>
                                            'expected',

                                        'payment_flag' =>
                                            $paymentFlag,


                                        /*
                                        |--------------------------------------------------------------------------
                                        | USD
                                        |--------------------------------------------------------------------------
                                        */

                                        'usd_basic_pay' =>
                                            $usdBasicPay,

                                        'usd_employee_rate' =>
                                            $usdEmployeeRate,

                                        'usd_employer_rate' =>
                                            $usdEmployerRate,

                                        'usd_employee_contribution' =>
                                            $usdEmployeeContribution,

                                        'usd_employer_contribution' =>
                                            $usdEmployerContribution,

                                        'usd_employee_avc' =>
                                            $usdEmployeeAvc,

                                        'usd_employer_avc' =>
                                            $usdEmployerAvc,

                                        'usd_employee_arrear' =>
                                            $usdEmployeeArrear,

                                        'usd_employer_arrear' =>
                                            $usdEmployerArrear,

                                        'usd_employee_transfer_in' =>
                                            $usdEmployeeTransferIn,

                                        'usd_employer_transfer_in' =>
                                            $usdEmployerTransferIn,

                                        'usd_employee_late_interest' =>
                                            $usdEmployeeLateInterest,

                                        'usd_employer_late_interest' =>
                                            $usdEmployerLateInterest,


                                        /*
                                        |--------------------------------------------------------------------------
                                        | ZWG
                                        |--------------------------------------------------------------------------
                                        */

                                        'zwg_basic_pay' =>
                                            $zwgBasicPay,

                                        'zwg_employee_rate' =>
                                            $zwgEmployeeRate,

                                        'zwg_employer_rate' =>
                                            $zwgEmployerRate,

                                        'zwg_employee_contribution' =>
                                            $zwgEmployeeContribution,

                                        'zwg_employer_contribution' =>
                                            $zwgEmployerContribution,

                                        'zwg_employee_avc' =>
                                            $zwgEmployeeAvc,

                                        'zwg_employer_avc' =>
                                            $zwgEmployerAvc,

                                        'zwg_employee_arrear' =>
                                            $zwgEmployeeArrear,

                                        'zwg_employer_arrear' =>
                                            $zwgEmployerArrear,

                                        'zwg_employee_transfer_in' =>
                                            $zwgEmployeeTransferIn,

                                        'zwg_employer_transfer_in' =>
                                            $zwgEmployerTransferIn,

                                        'zwg_employee_late_interest' =>
                                            $zwgEmployeeLateInterest,

                                        'zwg_employer_late_interest' =>
                                            $zwgEmployerLateInterest,


                                        /*
                                        |--------------------------------------------------------------------------
                                        | Comments
                                        |--------------------------------------------------------------------------
                                        */

                                        'comments' =>
                                            $comments,


                                        /*
                                        |--------------------------------------------------------------------------
                                        | Posting Audit
                                        |--------------------------------------------------------------------------
                                        */

                                        'posted_by' =>
                                            $postedBy,

                                        'posted_at' =>
                                            now(),

                                        'created_by' =>
                                            $postedBy,

                                        'updated_by' =>
                                            $postedBy,

                                        'created_at' =>
                                            now(),

                                        'updated_at' =>
                                            now(),
                                    ];


                                    /*
                                    |--------------------------------------------------------------------------
                                    | Keep Only Real Database Columns
                                    |--------------------------------------------------------------------------
                                    */

                                    $payload =
                                        array_intersect_key(
                                            $candidatePayload,
                                            $availableColumns
                                        );


                                    /*
                                    |--------------------------------------------------------------------------
                                    | Mandatory Values Safety Check
                                    |--------------------------------------------------------------------------
                                    */

                                    foreach (
                                        [
                                            'member_id',
                                            'employer_id',
                                            'contribution_period_id',
                                            'source_system',
                                            'period_date',
                                            'period_year',
                                            'period_month',
                                            'transaction_type',
                                        ]
                                        as $requiredField
                                    ) {
                                        if (
                                            !array_key_exists(
                                                $requiredField,
                                                $payload
                                            )
                                            ||
                                            $payload[
                                                $requiredField
                                            ]
                                            ===
                                            null
                                        ) {
                                            throw new RuntimeException(
                                                'Required contribution field '
                                                . $requiredField
                                                . ' could not be resolved for Excel row '
                                                . $row->row_number
                                                . '.'
                                            );
                                        }
                                    }


                                    /*
                                    |--------------------------------------------------------------------------
                                    | Add To Bulk Insert
                                    |--------------------------------------------------------------------------
                                    */

                                    $insertRows[] =
                                        $payload;
                                }


                                /*
                                |--------------------------------------------------------------------------
                                | SQL Server Safe Bulk Insert
                                |--------------------------------------------------------------------------
                                */

                                foreach (
                                    array_chunk(
                                        $insertRows,
                                        self::INSERT_CHUNK_SIZE
                                    )
                                    as $insertChunk
                                ) {
                                    DB::table(
                                        'member_contributions'
                                    )->insert(
                                        $insertChunk
                                    );
                                }


                                /*
                                |--------------------------------------------------------------------------
                                | Contribution Period Member Status
                                |--------------------------------------------------------------------------
                                */

                                foreach (
                                    $rows
                                    as $row
                                ) {
                                    $memberId =
                                        $row->matched_member_id
                                        ??
                                        $row->created_member_id;


                                    if (!$memberId) {
                                        continue;
                                    }


                                    ContributionPeriodMemberStatus::updateOrCreate(
                                        [
                                            'contribution_period_id' =>
                                                $lockedBatch
                                                    ->contribution_period_id,

                                            'member_id' =>
                                                $memberId,
                                        ],
                                        [
                                            'employer_id' =>
                                                $lockedBatch
                                                    ->employer_id,

                                            'contribution_status' =>
                                                'contributed',

                                            'reason' =>
                                                'Expected contribution posted from approved monthly contribution schedule.',

                                            'import_batch_id' =>
                                                $lockedBatch->id,
                                        ]
                                    );
                                }


                                /*
                                |--------------------------------------------------------------------------
                                | Posted Row Count
                                |--------------------------------------------------------------------------
                                */

                                $postedRows +=
                                    count(
                                        $insertRows
                                    );


                                /*
                                |--------------------------------------------------------------------------
                                | Posting Progress
                                |--------------------------------------------------------------------------
                                */

                                $rowProgress =
                                    $postedRows
                                    /
                                    max(
                                        1,
                                        $totalRows
                                    );


                                $progressPercentage =
                                    10
                                    +
                                    (
                                        $rowProgress
                                        *
                                        80
                                    );


                                $lockedBatch->update([
                                    'posted_rows' =>
                                        $postedRows,

                                    'progress_percentage' =>
                                        round(
                                            min(
                                                90,
                                                $progressPercentage
                                            ),
                                            2
                                        ),
                                ]);
                            }
                        );


                    /*
                    |--------------------------------------------------------------------------
                    | Verify Complete Batch
                    |--------------------------------------------------------------------------
                    */

                    if (
                        $postedRows !== $totalRows
                    ) {
                        throw new RuntimeException(
                            'Contribution posting stopped before all rows were posted. Expected '
                            . $totalRows
                            . ' row(s), but posted '
                            . $postedRows
                            . ' row(s).'
                        );
                    }


                    /*
                    |--------------------------------------------------------------------------
                    | Finalising
                    |--------------------------------------------------------------------------
                    */

                    $lockedBatch->update([
                        'posted_rows' =>
                            $postedRows,

                        'progress_percentage' =>
                            95,
                    ]);


                    /*
                    |--------------------------------------------------------------------------
                    | Contribution Period
                    |--------------------------------------------------------------------------
                    */

                    $otherOutstandingBatches = ContributionImportBatch::query()
                        ->where('employer_id', $lockedBatch->employer_id)
                        ->where('contribution_period_id', $lockedBatch->contribution_period_id)
                        ->where('id', '!=', $lockedBatch->id)
                        ->where(function ($query) {
                            $query->where('status', '!=', 'posted')->orWhereNull('posted_at');
                        })
                        ->exists();

                    if (!$otherOutstandingBatches && $lockedBatch->contributionPeriod) {
                        $lockedBatch
                            ->contributionPeriod
                            ->update([
                                'status' =>
                                    'posted',

                                'updated_by' =>
                                    $postedBy,
                            ]);
                    }


                    /*
                    |--------------------------------------------------------------------------
                    | Batch Posted
                    |--------------------------------------------------------------------------
                    */

                    $lockedBatch->update([
                        'status' =>
                            'posted',

                        'posted_by' =>
                            $postedBy,

                        'posted_at' =>
                            now(),

                        'posted_rows' =>
                            $postedRows,

                        'progress_percentage' =>
                            100,

                        'failure_reason' =>
                            null,

                        'completed_at' =>
                            now(),
                    ]);
                },
                3
            );

        } catch (Throwable $e) {

            /*
            |--------------------------------------------------------------------------
            | Posting Failed
            |--------------------------------------------------------------------------
            |
            | The contribution transaction is rolled back.
            |
            */

            $batch->refresh();


            $batch->update([
                'status' =>
                    'posting_failed',

                'failure_reason' =>
                    $e->getMessage(),

                'completed_at' =>
                    now(),
            ]);


            throw $e;
        }
    }


    /**
     * MC-001: From January 2026 onward, the immediately preceding month
     * must be completely posted for this employer. December 2025 is the
     * authorised opening period and does not require November 2025.
     *
     * A previous month is complete only if it has at least one batch and
     * every existing batch is posted with a non-null posted_at timestamp.
     * This also prevents an outstanding USD/ZWG batch being overlooked.
     */
    private function assertPreviousMonthPosted(
        ContributionImportBatch $batch,
        int $year,
        int $month
    ): void {
        $current = Carbon::create($year, $month, 1)->startOfMonth();
        if ($current->lessThanOrEqualTo(Carbon::create(2025, 12, 1))) {
            return;
        }

        $previous = $current->copy()->subMonth();
        $previousPeriodIds = DB::table('contribution_periods')
            ->where('period_year', $previous->year)
            ->where('period_month', $previous->month)
            ->pluck('id');

        $previousBatches = ContributionImportBatch::query()
            ->where('employer_id', $batch->employer_id)
            ->whereIn('contribution_period_id', $previousPeriodIds)
            ->get(['id', 'status', 'posted_at', 'currency_code']);

        $employerName = $batch->employer?->name ?? 'Employer ' . $batch->employer_id;
        $previousLabel = $previous->format('F Y');
        $currentLabel = $current->format('F Y');

        if ($previousBatches->isEmpty()) {
            throw new RuntimeException(
                "Cannot post {$currentLabel} for {$employerName}: {$previousLabel} "
                . 'has no contribution batch. Upload, validate, approve and post the previous month first.'
            );
        }

        $outstanding = $previousBatches->filter(
            fn ($previousBatch) => $previousBatch->status !== 'posted' || !$previousBatch->posted_at
        );

        if ($outstanding->isNotEmpty()) {
            $currencies = $outstanding->pluck('currency_code')->filter()->unique()->implode(', ');
            throw new RuntimeException(
                "Cannot post {$currentLabel} for {$employerName}: {$previousLabel} "
                . 'is not fully posted.'
                . ($currencies !== '' ? " Outstanding currency batch(es): {$currencies}." : '')
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Resolve Period Date
    |--------------------------------------------------------------------------
    */

    private function resolvePeriodDate(
        int $periodYear,
        int $periodMonth,
        mixed $existingPeriodDate = null
    ): string {
        if (
            filled(
                $existingPeriodDate
            )
        ) {
            return Carbon::parse(
                $existingPeriodDate
            )->toDateString();
        }


        return Carbon::create(
            $periodYear,
            $periodMonth,
            1
        )
            ->endOfMonth()
            ->toDateString();
    }


    /*
    |--------------------------------------------------------------------------
    | Resolve Due Date
    |--------------------------------------------------------------------------
    */

    private function resolveDueDate(
        ContributionImportBatch $batch,
        object $period,
        string $periodDate
    ): string {
        $dueDate =
            $batch->due_date
            ??
            $period->due_date
            ??
            $periodDate;


        return Carbon::parse(
            $dueDate
        )->toDateString();
    }


    /*
    |--------------------------------------------------------------------------
    | Financial Value
    |--------------------------------------------------------------------------
    |
    | Supports BOTH:
    |
    | New template:
    |
    | employee_contribution
    | employer_contribution
    |
    | and older currency-specific templates:
    |
    | zwg_employee_contribution
    | usd_employee_contribution
    |
    | The explicit currency-specific value takes priority when it contains a
    | value. Otherwise the generic value is used when the batch currency
    | matches.
    |
    */

    private function financialValue(
        array $data,
        string $specificKey,
        string $genericKey,
        bool $useGeneric
    ): ?string {
        /*
        |--------------------------------------------------------------------------
        | Specific Currency Field
        |--------------------------------------------------------------------------
        */

        if (
            array_key_exists(
                $specificKey,
                $data
            )
            &&
            $data[
                $specificKey
            ]
            !==
            null
            &&
            $data[
                $specificKey
            ]
            !==
            ''
        ) {
            return $this->decimalValue($data[$specificKey]);
        }


        /*
        |--------------------------------------------------------------------------
        | Generic Field
        |--------------------------------------------------------------------------
        */

        if (
            $useGeneric
            &&
            array_key_exists(
                $genericKey,
                $data
            )
            &&
            $data[
                $genericKey
            ]
            !==
            null
            &&
            $data[
                $genericKey
            ]
            !==
            ''
        ) {
            return $this->decimalValue($data[$genericKey]);
        }


        return null;
    }

    private function decimalValue(mixed $value): string
    {
        $value = trim((string) $value);
        if (!preg_match('/^-?\d+(?:\.\d{1,4})?$/', $value)) {
            throw new RuntimeException('Invalid financial value or more than four decimal places: ' . $value);
        }
        return $value;
    }


    /*
    |--------------------------------------------------------------------------
    | String Value
    |--------------------------------------------------------------------------
    */

    private function stringValue(
        mixed $value
    ): ?string {
        if (
            $value === null
        ) {
            return null;
        }


        $value =
            trim(
                (string)
                $value
            );


        return $value !== ''
            ? $value
            : null;
    }
}