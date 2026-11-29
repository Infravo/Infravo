<?php

namespace App;

use App\Models\DocumentApproval;
use App\Models\InvoiceInboxItem;
use App\Models\InvoiceRoutingRule;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InvoiceRouting
{
    public const array CONTEXTS = ['hosting' => 'Web hosting / domains', 'telecom' => 'Telephony / internet',
        'software' => 'Software / cloud subscriptions', 'hardware' => 'Hardware', 'services' => 'IT services', 'general' => 'Other services'];

    public static function supplierKey(?string $name): string
    {
        return hash('sha256', mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name ?? ''))));
    }

    public static function context(InvoiceInboxItem $item): string
    {
        $text = ($item->subject ?? '')."\n".($item->extracted_text ?? '');
        foreach (['hosting' => '/\b(?:web[ -]?hosting|hosting|domains?|vps|webspace)\b/iu',
            'telecom' => '/\b(?:mobilfunk|telefonie|broadband|internetanschluss|dsl|festnetz)\b/iu',
            'software' => '/\b(?:software|saas|microsoft\s*365|office\s*365|claude|lizen[sz]|subscription|cloud[ -]?dienst)\b/iu',
            'hardware' => '/\b(?:notebook|laptop|monitor|drucker|dockingstation|hardware)\b/iu',
            'services' => '/\b(?:wartung|beratung|consulting|it[ -]?support|dienstleistung)\b/iu'] as $context => $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return $context;
            }
        }

        return 'general';
    }

    public function rule(InvoiceInboxItem $item): ?InvoiceRoutingRule
    {
        $name = $item->suggested_data['supplier_name'] ?? null;
        if (! is_string($name) || blank($name)) {
            return null;
        }

        return InvoiceRoutingRule::with(['department.approver.jobTitle', 'approver.jobTitle'])
            ->where('supplier_key', self::supplierKey($name))->where('context', self::context($item))
            ->where('source_currency', $item->suggested_data['source_currency'] ?? 'EUR')->where('active', true)->first();
    }

    /** @return array{rule:InvoiceRoutingRule,department_id:?int,approver_id:int,cost_center:string}|null */
    public function suggest(InvoiceInboxItem $item, ?User $actor = null): ?array
    {
        $rule = $this->rule($item);
        if ($rule === null || ($rule->department_id !== null && ! $rule->department?->active)) {
            return null;
        }
        $approver = $rule->department_id !== null ? $rule->department?->approver : $rule->approver;
        if ($approver === null || ! DocumentAccess::canApprove($approver)
            || in_array($approver->id, array_filter([$actor?->id, $item->uploaded_by_id]), true)) {
            return null;
        }
        if (($item->suggested_data['source_currency'] ?? 'EUR') === 'EUR') {
            try {
                $net = Eur::parse($item->suggested_data['net_eur'] ?? null);
            } catch (ValidationException) {
                return null;
            }
            if ($net === null || ! DocumentAccess::canCover($approver, $net, array_filter([$actor?->id, $item->uploaded_by_id]))) {
                return null;
            }
        }

        return ['rule' => $rule, 'department_id' => $rule->department_id, 'approver_id' => $approver->id,
            'cost_center' => $rule->cost_center];
    }

    public function apply(InvoiceInboxItem $item): void
    {
        DB::transaction(function () use ($item): void {
            $item = InvoiceInboxItem::lockForUpdate()->findOrFail($item->id);
            if ($item->status !== 'review' || $item->document_approval_id !== null) {
                return;
            }
            $suggestion = $this->suggest($item);
            $item->update(['department_id' => $suggestion['department_id'] ?? null,
                'suggested_approver_id' => $suggestion['approver_id'] ?? null, 'routing_rule_id' => $suggestion['rule']->id ?? null]);
        });
    }

    public function remember(User $actor, InvoiceInboxItem $item, DocumentApproval $document): InvoiceRoutingRule
    {
        abort_unless(DocumentAccess::canReview($actor->fresh()) && $document->reviewer_id === $actor->id
            && $document->status === 'awaiting_approval' && $item->document_approval_id === $document->id, 403);
        $match = ['supplier_key' => self::supplierKey($document->supplier_name), 'context' => self::context($item),
            'source_currency' => $document->source_currency];
        $values = ['supplier_name' => $document->supplier_name, 'department_id' => $document->department_id,
            'approver_id' => $document->department_id === null ? $document->approver_id : null,
            'cost_center' => $document->cost_center, 'active' => true];

        return DB::transaction(function () use ($actor, $document, $match, $values): InvoiceRoutingRule {
            $rule = InvoiceRoutingRule::firstOrCreate($match, $values);
            $rule = InvoiceRoutingRule::lockForUpdate()->findOrFail($rule->id);
            if ($rule->last_document_id === $document->id) {
                return $rule;
            }
            $values['active'] = $rule->active;
            $rule->fill($values)->forceFill(['confirmation_count' => $rule->confirmation_count + 1,
                'last_document_id' => $document->id, 'confirmed_by_id' => $actor->id, 'last_confirmed_at' => now()])->save();

            return $rule;
        });
    }
}
