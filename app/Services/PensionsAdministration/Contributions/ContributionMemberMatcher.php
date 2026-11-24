<?php

namespace App\Services\PensionsAdministration\Contributions;

use App\Models\PensionsAdministration\Updates\Employer;
use App\Models\PensionsAdministration\Updates\Member;
use App\Models\PensionsAdministration\Updates\MemberEmployment;

class ContributionMemberMatcher
{
    public function match(Employer $employer, array $data): array
    {
        $penadNumber = $this->clean($data['penad_member_number'] ?? null);
        $pensionReference = $this->clean($data['pension_reference_number'] ?? null);
        $penerpNumber = $this->clean($data['penerp_member_number'] ?? null);
        $staffNumber = $this->clean($data['staff_number'] ?? null);
        $nationalId = Member::normalizeNationalId($data['national_id'] ?? null);

        if ($this->isInvalidIdentifier($penadNumber) || $this->isInvalidIdentifier($pensionReference)) {
            return $this->conflict(null, 'PenAd/Pension reference number cannot be zero or an invalid placeholder.');
        }

        if ($penadNumber && $pensionReference && $penadNumber !== $pensionReference) {
            return $this->conflict(null, 'The PenAd Member Number and Pension Reference Number supplied in this row differ. Verify the membership identifiers.');
        }

        $penadNumber ??= $pensionReference;

        if ($this->isInvalidIdentifier($penerpNumber)) {
            return $this->conflict(null, 'PENERP Member Number cannot be zero or an invalid placeholder.');
        }

        $penadMatches = $penadNumber
            ? Member::query()->where('penad_member_number', $penadNumber)->limit(2)->get()
            : collect();

        if ($penadMatches->count() > 1) {
            return $this->conflict(null, 'PenAd Member Number ' . $penadNumber . ' is assigned to more than one membership.');
        }

        $penadMember = $penadMatches->first();

        $staffMatches = $staffNumber
            ? MemberEmployment::query()->with('member')->where('employer_id', $employer->id)
                ->where('staff_number', $staffNumber)->get()
            : collect();

        $staffMemberIds = $staffMatches->pluck('member_id')->map(fn ($id) => (int) $id)->unique()->values();
        if ($staffMemberIds->count() > 1) {
            // A verified PenAd may disambiguate memberships sharing a staff number.
            // Without that exact membership match, allocation must remain blocked.
            if (!$penadMember || !$staffMemberIds->contains((int) $penadMember->id)) {
                return $this->conflict($penadMember, 'Staff number ' . $staffNumber . ' identifies multiple memberships under this employer. A matching PenAd Member Number is required.');
            }
            $staffMember = $penadMember;
        } else {
            $staffMember = $staffMatches->first()?->member;
        }

        // Some legacy schedules repeat the PenAd number in the PENERP column.
        $penerpMember = null;
        if ($penerpNumber && $penerpNumber !== $penadNumber) {
            $penerpMatches = Member::query()->where('member_number', $penerpNumber)->limit(2)->get();
            if ($penerpMatches->count() > 1) {
                return $this->conflict($penadMember, 'PENERP Member Number ' . $penerpNumber . ' is assigned to more than one membership.');
            }
            $penerpMember = $penerpMatches->first();
        }

        if ($penadNumber) {
            if (!$penadMember) {
                if ($staffMember || $penerpMember) {
                    return $this->conflict(null, 'PenAd Member Number ' . $penadNumber . ' is not registered, but another identifier identifies an existing membership. Verify the PenAd number.');
                }

                return $this->newMember();
            }

            if ($staffMember && (int) $staffMember->id !== (int) $penadMember->id) {
                return $this->conflict($penadMember, 'PenAd Member Number ' . $penadNumber . ' and staff number ' . $staffNumber . ' identify different memberships under this employer.');
            }

            if ($penerpMember && (int) $penerpMember->id !== (int) $penadMember->id) {
                return $this->conflict($penadMember, 'PenAd Member Number and PENERP Member Number identify different memberships.');
            }

            if (!MemberEmployment::query()->where('member_id', $penadMember->id)->where('employer_id', $employer->id)->exists()) {
                return $this->conflict($penadMember, 'PenAd Member Number ' . $penadNumber . ' has no employment relationship with the selected employer.');
            }

            if ($this->nationalIdConflicts($penadMember, $nationalId)) {
                return $this->conflict($penadMember, 'National ID differs from the National ID recorded for PenAd Member Number ' . $penadNumber . '.');
            }

            return $this->matched($penadMember, 'penad_number');
        }

        // Option B: a blank PenAd is acceptable only when employer + staff
        // number and National ID independently verify the same membership.
        if ($staffMember) {
            if (!$nationalId) {
                return $this->conflict($staffMember, 'PenAd is blank and National ID is missing. Both staff number and National ID are required for fallback matching.');
            }

            $storedNationalId = $this->storedNationalId($staffMember);
            if (!$storedNationalId || $storedNationalId !== $nationalId) {
                return $this->conflict($staffMember, 'PenAd is blank and the National ID does not agree with the membership identified by employer and staff number.');
            }

            if ($penerpMember && (int) $penerpMember->id !== (int) $staffMember->id) {
                return $this->conflict($staffMember, 'PENERP Member Number identifies a different membership from employer and staff number.');
            }

            if (!$this->clean($staffMember->penad_member_number) || $this->isInvalidIdentifier($this->clean($staffMember->penad_member_number))) {
                return $this->conflict($staffMember, 'The existing membership has no valid PenAd Member Number. Correct the membership record before posting.');
            }

            return $this->matched($staffMember, 'staff_number_national_id');
        }

        if ($penerpMember) {
            return $this->conflict($penerpMember, 'PenAd is blank and the PENERP identifier identifies a member, but employer + staff number + National ID verification has not succeeded.');
        }

        // No existing membership was identified. The validator must still
        // enforce all mandatory fields and duplicate checks for new members.
        return $this->newMember();
    }

    private function nationalIdConflicts(Member $member, ?string $nationalId): bool
    {
        $stored = $this->storedNationalId($member);
        return $nationalId !== null && $stored !== null && $nationalId !== $stored;
    }

    private function storedNationalId(Member $member): ?string
    {
        return Member::normalizeNationalId($member->national_id_normalized ?: $member->national_id);
    }

    private function matched(Member $member, string $matchType): array
    {
        return ['member' => $member, 'match_type' => $matchType, 'conflict' => false, 'message' => null];
    }

    private function newMember(): array
    {
        return ['member' => null, 'match_type' => 'new_member', 'conflict' => false, 'message' => null];
    }

    private function conflict(?Member $member, string $message): array
    {
        return ['member' => $member, 'match_type' => 'conflict', 'conflict' => true, 'message' => $message];
    }

    private function isInvalidIdentifier(?string $value): bool
    {
        return $value !== null && (preg_match('/^0+(?:\.0+)?$/', $value) === 1 || in_array(strtoupper($value), ['N/A', 'NA', 'NULL', '-'], true));
    }

    private function clean(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }
}
