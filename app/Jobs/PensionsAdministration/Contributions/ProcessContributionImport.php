<?php

namespace App\Jobs\PensionsAdministration\Contributions;

use App\Models\PensionsAdministration\Contributions\ContributionImportBatch;
use App\Models\PensionsAdministration\Contributions\ContributionPeriodMemberStatus;
use App\Services\PensionsAdministration\Contributions\ContributionImportValidator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;
use Throwable;

class ProcessContributionImport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 1200;

    public function __construct(public int $batchId)
    {
        $this->onQueue('contribution-imports');
    }

    public function handle(ContributionImportValidator $validator): void
    {
        $batch = ContributionImportBatch::query()
            ->with(['employer', 'contributionPeriod'])
            ->findOrFail($this->batchId);

        if ($batch->posted_at || in_array($batch->status, ['approved', 'posting', 'posted'], true)) {
            throw new RuntimeException('An approved or posted contribution batch cannot be processed again.');
        }

        // The validator rejects batches with existing staging records. This is
        // deliberate: revalidation requires a separately controlled procedure.
        $validator->process($batch);
        $batch->refresh();

        if ($batch->status !== 'awaiting_review') {
            throw new RuntimeException('Contribution validation did not complete successfully; monthly statuses were not rebuilt.');
        }

        // The model excludes matched error rows from both contributor and nil
        // classifications. No membership status is changed by this operation.
        ContributionPeriodMemberStatus::rebuildForBatch($batch);

        // rebuildForBatch() maintains nil_contributor_rows on the batch.
    }

    public function failed(?Throwable $exception): void
    {
        $batch = ContributionImportBatch::query()->find($this->batchId);

        if (!$batch) {
            return;
        }

        if (in_array($batch->status, ['validated', 'awaiting_review', 'approved', 'posting', 'posted'], true)) {
            return;
        }

        $batch->update([
            'status' => 'processing_failed',
            'failure_reason' => $exception ? $exception->getMessage() : 'Contribution import processing failed.',
            'completed_at' => now(),
        ]);
    }
}
