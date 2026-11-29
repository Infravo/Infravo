<?php

namespace Database\Seeders;

use App\DocumentAccess;
use App\InvoiceRouting;
use App\Models\InvoiceInboxItem;
use App\Models\User;
use Illuminate\Database\Seeder;

class InvoiceRoutingRuleSeeder extends Seeder
{
    public function run(): void
    {
        InvoiceInboxItem::whereNotNull('document_approval_id')->with('document')->orderByDesc('id')->each(function (InvoiceInboxItem $item): void {
            $document = $item->document;
            $actor = $document === null ? null : User::find($document->reviewer_id);
            if ($document?->status === 'awaiting_approval' && $actor !== null && DocumentAccess::canReview($actor)
                && app(InvoiceRouting::class)->rule($item) === null) {
                app(InvoiceRouting::class)->remember($actor, $item, $document);
            }
        });
    }
}
