<?php

namespace App\Services\Advisories;

use App\Models\SecurityAdvisory;
use App\Models\SoftwareAdvisoryMatch;
use App\Models\SoftwareProduct;
use App\Models\User;
use App\Notifications\SoftwareAdvisoryNotification;
use Illuminate\Support\Facades\Notification;
use Throwable;

class AdvisoryMatcher
{
    public const int MIN_SCORE = ProductNameMatching::MIN_SCORE;

    public const int ALERT_WINDOW_DAYS = 3;

    public const string ALERT_ROLE = 'it';

    public function __construct(private AdvisoryEnrichment $enrichment, private AdvisoryTasks $tasks) {}

    /** Exploit data is an extra: an outage of the external sources must not prevent matching and notification. */
    private function enrich(): void
    {
        try {
            $this->enrichment->sync();
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** Matches all software with installations against the stored advisories, creates new matches and notifies IT. */
    public function run(): int
    {
        if (! AdvisoryFeed::isEnabled()) {
            return 0;
        }
        $created = $this->match();
        $this->enrich();
        $this->tasks->create();
        $this->notify();

        return $created;
    }

    public function match(): int
    {
        $catalog = ProductNameMatching::emptyCatalog();
        foreach (SecurityAdvisory::where('published_at', '>=', now()->subDays(AdvisoryFeed::BACKFILL_DAYS))->get(['id', 'product_names']) as $advisory) {
            foreach ($advisory->product_names as $name) {
                ProductNameMatching::add($catalog, $advisory->id, $name);
            }
        }
        if ($catalog['entries'] === []) {
            return 0;
        }
        $created = 0;
        $products = SoftwareProduct::where('is_ignored', false)->whereHas('installations')->get();
        foreach ($products as $product) {
            foreach (ProductNameMatching::best($catalog, $product) as $advisoryId => $hit) {
                $match = SoftwareAdvisoryMatch::where('software_product_id', $product->id)->where('security_advisory_id', $advisoryId)->first();
                if ($match === null) {
                    $match = new SoftwareAdvisoryMatch;
                    $match->forceFill(['software_product_id' => $product->id, 'security_advisory_id' => $advisoryId, 'matched_product_name' => $hit['name'], 'score' => $hit['score'], 'status' => 'open'])->save();
                    $created++;
                } elseif ($match->status === 'open' && $hit['score'] > $match->score) {
                    $match->forceFill(['matched_product_name' => $hit['name'], 'score' => $hit['score']])->save();
                }
            }
        }

        return $created;
    }

    /** Sends a digest e-mail to the IT role for new open matches of recent high-severity advisories. */
    public function notify(): int
    {
        $pending = SoftwareAdvisoryMatch::with(['product', 'advisory', 'vulnerability'])->whereNull('notified_at')->where('status', 'open')
            ->urgentSince(now()->subDays(self::ALERT_WINDOW_DAYS))->get();
        if ($pending->isEmpty()) {
            return 0;
        }
        $recipients = User::whereHas('roles', fn ($query) => $query->where('roles.name', self::ALERT_ROLE)->where('roles.guard_name', 'web'))->get();
        if ($recipients->isEmpty()) {
            return 0;
        }
        $lines = $pending->sortByDesc(fn (SoftwareAdvisoryMatch $match): int => $match->priority())->map(fn (SoftwareAdvisoryMatch $match): array => [
            'software' => $match->product->name, 'reference' => $match->reference(), 'title' => $match->title(),
            'classification' => $match->classification(), 'cves' => array_slice($match->cves(), 0, 5),
            'exploited' => $match->isExploited(), 'epss' => $match->epss(),
        ])->values()->all();
        Notification::send($recipients, new SoftwareAdvisoryNotification($lines));
        SoftwareAdvisoryMatch::whereKey($pending->modelKeys())->update(['notified_at' => now()]);

        return $pending->count();
    }
}
