<?php

namespace App\Models\PensionsAdministration\Contributions;

use App\Models\PensionsAdministration\Updates\Employer;
use App\Models\PensionsAdministration\Updates\Member;
use App\Models\PensionsAdministration\Updates\MemberEmployment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ContributionPeriodMemberStatus extends Model
{
    public const STATUS_CONTRIBUTOR = 'contributor';
    public const STATUS_NIL_CONTRIBUTOR = 'nil_contributor';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_REINSTATEMENT = 'reinstatement';
    public const STATUS_EXITED = 'exited';

    protected $fillable = [
        'contribution_period_id',
        'member_id',
        'employer_id',
        'contribution_status',
        'reason',
        'import_batch_id',
    ];

    public static function rebuildForBatch(ContributionImportBatch $batch): void
    {
        $batch->loadMissing('contributionPeriod');
        $currentPeriod = $batch->contributionPeriod;

        if (!$currentPeriod) {
            throw new RuntimeException('The contribution batch has no valid contribution period.');
        }

        if (in_array($batch->status, ['approved', 'posting', 'posted'], true) || $batch->posted_at) {
            throw new RuntimeException('Contribution statuses cannot be rebuilt for an approved or posted batch.');
        }

        DB::transaction(function () use ($batch, $currentPeriod): void {
            $previousPeriod = ContributionPeriod::query()
                ->where('employer_id', $batch->employer_id)
                ->where('period_date', '<', $currentPeriod->period_date)
                ->orderByDesc('period_date')
                ->first();

            // Presence is independent of validation. An error row still means the
            // identified member appeared on the employer's uploaded schedule.
            $scheduledMemberIds = ContributionImportRow::query()
                ->where('import_batch_id', $batch->id)
                ->whereNotNull('matched_member_id')
                ->pluck('matched_member_id')
                ->map(fn ($id) => (int) $id)
                ->filter()
                ->unique()
                ->values();

            // Only rows without validation errors can be shown as contributors.
            // This is a schedule classification, not proof of financial posting.
            $eligibleMemberIds = ContributionImportRow::query()
                ->where('import_batch_id', $batch->id)
                ->whereIn('validation_status', ['valid', 'warning'])
                ->whereNotNull('matched_member_id')
                ->pluck('matched_member_id')
                ->map(fn ($id) => (int) $id)
                ->filter()
                ->unique()
                ->values();

            $previousContributorIds = collect();
            $previousStatuses = collect();

            if ($previousPeriod) {
                $previousContributorIds = DB::table('member_contributions')
                    ->where('contribution_period_id', $previousPeriod->id)
                    ->where('employer_id', $batch->employer_id)
                    ->whereNotNull('member_id')
                    ->pluck('member_id')
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values();

                $previousStatuses = static::query()
                    ->where('contribution_period_id', $previousPeriod->id)
                    ->where('employer_id', $batch->employer_id)
                    ->whereIn('contribution_status', [
                        self::STATUS_NIL_CONTRIBUTOR,
                        self::STATUS_SUSPENDED,
                    ])
                    ->get(['member_id', 'contribution_status'])
                    ->keyBy(fn (self $status) => (int) $status->member_id);
            }

            // Include current employer relationships so a member who is absent
            // from the schedule is not overlooked merely because last month's
            // contribution or status record is missing.
            $currentEmploymentMemberIds = MemberEmployment::query()
                ->where('employer_id', $batch->employer_id)
                ->where('is_current', true)
                ->pluck('member_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            $activeEmploymentMemberIds = Member::query()
                ->whereIn('id', $currentEmploymentMemberIds)
                ->where('is_active', true)
                ->pluck('id')
                ->map(fn ($id) => (int) $id);

            $candidateIds = $eligibleMemberIds
                ->merge($previousContributorIds)
                ->merge($previousStatuses->keys())
                ->merge($activeEmploymentMemberIds)
                ->map(fn ($id) => (int) $id)
                ->filter()
                ->unique()
                ->values();

            // Do not delete statuses owned by a different import batch.
            $otherBatchStatuses = static::query()
                ->where('contribution_period_id', $currentPeriod->id)
                ->where('employer_id', $batch->employer_id)
                ->where(function ($query) use ($batch) {
                    $query->where('import_batch_id', '<>', $batch->id)
                        ->orWhereNull('import_batch_id');
                })
                ->whereIn('member_id', $candidateIds)
                ->exists();

            if ($otherBatchStatuses) {
                throw new RuntimeException(
                    'Other contribution status records already exist for this period and employer. Review them before rebuilding this batch.'
                );
            }

            static::query()
                ->where('contribution_period_id', $currentPeriod->id)
                ->where('employer_id', $batch->employer_id)
                ->where('import_batch_id', $batch->id)
                ->delete();

            foreach ($candidateIds as $memberId) {
                // A matched error row is present on the schedule, not nil.
                // Do not mark it as a contributor until validation is resolved.
                if ($scheduledMemberIds->contains($memberId) && !$eligibleMemberIds->contains($memberId)) {
                    continue;
                }

                if ($eligibleMemberIds->contains($memberId)) {
                    $previousStatus = $previousStatuses->get($memberId)?->contribution_status;
                    $resumed = in_array($previousStatus, [
                        self::STATUS_NIL_CONTRIBUTOR,
                        self::STATUS_SUSPENDED,
                    ], true);

                    $status = $resumed ? self::STATUS_REINSTATEMENT : self::STATUS_CONTRIBUTOR;
                    $reason = $resumed
                        ? 'Member appears on the current schedule after being classified as a non-contributor in the previous period.'
                        : 'Member appears on the current contribution schedule and passed identity validation.';
                } elseif (!$scheduledMemberIds->contains($memberId)) {
                    $status = self::STATUS_NIL_CONTRIBUTOR;
                    $reason = 'Member is absent from the current contribution schedule. This does not change membership status.';
                } else {
                    continue;
                }

                static::updateOrCreate(
                    [
                        'contribution_period_id' => $currentPeriod->id,
                        'member_id' => $memberId,
                        'employer_id' => $batch->employer_id,
                    ],
                    [
                        'contribution_status' => $status,
                        'reason' => $reason,
                        'import_batch_id' => $batch->id,
                    ]
                );
            }

            $nilCount = static::query()
                ->where('contribution_period_id', $currentPeriod->id)
                ->where('employer_id', $batch->employer_id)
                ->where('import_batch_id', $batch->id)
                ->where('contribution_status', self::STATUS_NIL_CONTRIBUTOR)
                ->count();

            $batch->update(['nil_contributor_rows' => $nilCount]);
        });
    }

    public function contributionPeriod(): BelongsTo
    {
        return $this->belongsTo(ContributionPeriod::class, 'contribution_period_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_id');
    }

    public function employer(): BelongsTo
    {
        return $this->belongsTo(Employer::class, 'employer_id');
    }

    public function importBatch(): BelongsTo
    {
        return $this->belongsTo(ContributionImportBatch::class, 'import_batch_id');
    }
}
