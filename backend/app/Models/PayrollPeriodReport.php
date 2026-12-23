<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\HasTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PayrollPeriodReport extends Model
{
    use Auditable;
    use HasFactory;
    use HasTenant;

    public const REPORTABLE_PERIOD_STATUSES = ['approved', 'closed', 'paid'];

    public const MANDATORY_DOCUMENT_TYPES = [
        'inss_guide',
        'inss_payment_proof',
        'payslips_summary_pdf',
        'payroll_sheet',
    ];

    protected $fillable = [
        'tenant_id',
        'payroll_period_id',
        'title',
        'notes',
        'inss_guide_sent',
        'inss_payment_proof_sent',
        'inss_paid',
        'payslips_summary_sent',
        'payroll_sheet_sent',
        'is_summary_complete',
        'submitted_at',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'inss_guide_sent' => 'boolean',
            'inss_payment_proof_sent' => 'boolean',
            'inss_paid' => 'boolean',
            'payslips_summary_sent' => 'boolean',
            'payroll_sheet_sent' => 'boolean',
            'is_summary_complete' => 'boolean',
            'submitted_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(PayrollPeriod::class, 'payroll_period_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(PayrollPeriodReportDocument::class)->orderBy('id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function latestDocumentOfType(string $type): ?PayrollPeriodReportDocument
    {
        if ($this->relationLoaded('documents')) {
            return $this->documents
                ->where('document_type', $type)
                ->sortByDesc('id')
                ->first();
        }

        return $this->documents()
            ->where('document_type', $type)
            ->latest('id')
            ->first();
    }

    public function completeReportDocument(): ?PayrollPeriodReportDocument
    {
        return $this->latestDocumentOfType('complete_report');
    }

    /**
     * @return array<int, string>
     */
    public function includedCompleteReportItems(): array
    {
        $snapshot = $this->period?->totals_snapshot;
        if (! is_array($snapshot)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            (array) ($snapshot['complete_report_items'] ?? []),
            'is_string'
        )));
    }

    /**
     * @return array<string, array{sent: bool, paid: bool}>
     */
    public function notNeededReportFlags(): array
    {
        $snapshot = $this->period?->totals_snapshot;
        if (! is_array($snapshot)) {
            return [];
        }

        $raw = $snapshot['not_needed_report_flags'] ?? [];
        if (! is_array($raw)) {
            return [];
        }

        $normalized = [];
        foreach ($raw as $key => $entry) {
            if (! is_string($key) || ! is_array($entry)) {
                continue;
            }
            $sent = (bool) ($entry['sent'] ?? false);
            $paid = (bool) ($entry['paid'] ?? false);
            if ($sent || $paid) {
                $normalized[$key] = ['sent' => $sent, 'paid' => $paid];
            }
        }

        return $normalized;
    }

    public function isFlagNotNeeded(string $key, string $field = 'sent'): bool
    {
        $flags = $this->notNeededReportFlags();

        return (bool) ($flags[$key][$field] ?? false);
    }

    public function isDocumentNotNeeded(string $type): bool
    {
        return $this->isFlagNotNeeded($type, 'sent');
    }

    public function inssGuideDocument(): ?PayrollPeriodReportDocument
    {
        $direct = $this->latestDocumentOfType('inss_guide');
        if ($direct !== null) {
            return $direct;
        }

        $complete = $this->completeReportDocument();
        if ($complete !== null && (
            in_array('inss_guide', $this->includedCompleteReportItems(), true)
            || $this->inss_guide_sent
        )) {
            return $complete;
        }

        return null;
    }

    public function inssPaymentProofDocument(): ?PayrollPeriodReportDocument
    {
        $direct = $this->latestDocumentOfType('inss_payment_proof');
        if ($direct !== null) {
            return $direct;
        }

        $complete = $this->completeReportDocument();
        if ($complete !== null && (
            in_array('inss_payment_proof', $this->includedCompleteReportItems(), true)
            || $this->inss_payment_proof_sent
            || $this->inss_paid
        )) {
            return $complete;
        }

        return null;
    }

    public function hasInssPaymentProof(): bool
    {
        return $this->inssPaymentProofDocument() !== null;
    }

    /**
     * Summarize attachment, sent, and payment state for each mandatory compliance document.
     *
     * @return array<string, mixed>
     */
    public function mandatoryStatus(): array
    {
        $sentFieldMap = [
            'inss_guide' => 'inss_guide_sent',
            'inss_payment_proof' => 'inss_payment_proof_sent',
            'payslips_summary_pdf' => 'payslips_summary_sent',
            'payroll_sheet' => 'payroll_sheet_sent',
        ];

        $completeDoc = $this->completeReportDocument();
        $includedItems = $this->includedCompleteReportItems();

        $items = [];
        $allAttached = true;
        $allSent = true;

        foreach (self::MANDATORY_DOCUMENT_TYPES as $type) {
            $doc = $this->latestDocumentOfType($type);
            if ($doc === null && $completeDoc !== null && in_array($type, $includedItems, true)) {
                $doc = $completeDoc;
            }
            $sentField = $sentFieldMap[$type];
            $sentNotNeeded = $this->isFlagNotNeeded($type, 'sent');
            $paidNotNeeded = $this->isFlagNotNeeded($type, 'paid');
            $attached = $doc !== null;
            $isSent = ! $sentNotNeeded && (bool) ($this->{$sentField} || ($doc?->is_sent ?? false));
            $isPaid = ! $paidNotNeeded && ($type === 'inss_payment_proof'
                ? (bool) ($this->inss_paid || ($doc?->is_paid ?? false))
                : (bool) ($doc?->is_paid ?? false));

            if (! $attached && ! $sentNotNeeded) {
                $allAttached = false;
            }
            if (! $isSent && ! $sentNotNeeded) {
                $allSent = false;
            }

            $items[$type] = [
                'attached' => $attached,
                'document_id' => $doc?->id,
                'file_name' => $doc?->file_name,
                'is_sent' => $isSent,
                'is_paid' => $isPaid,
                'sent_not_needed' => $sentNotNeeded,
                'paid_not_needed' => $paidNotNeeded,
                'not_needed' => $sentNotNeeded || $paidNotNeeded,
            ];
        }

        $inssPaidNotNeeded = $this->isFlagNotNeeded('inss_payment_proof', 'paid');
        $inssProofNotNeeded = $this->isFlagNotNeeded('inss_payment_proof', 'sent');

        return array_merge($items, [
            'all_mandatory_attached' => $allAttached,
            'all_mandatory_sent' => $allSent,
            'has_inss_payment_proof' => $items['inss_payment_proof']['attached'] || $inssProofNotNeeded,
            'inss_payment_proof_not_needed' => $inssProofNotNeeded,
            'inss_paid' => ! $inssPaidNotNeeded && (bool) ($this->inss_paid || $items['inss_payment_proof']['is_paid']),
            'inss_paid_not_needed' => $inssPaidNotNeeded,
            'is_summary_complete' => (bool) $this->is_summary_complete,
        ]);
    }
}
