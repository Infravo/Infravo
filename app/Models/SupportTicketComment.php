<?php

namespace App\Models;

use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerAction;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

class SupportTicketComment extends Model
{
    use HasFactory;

    protected $fillable = ['body'];

    protected function casts(): array
    {
        return ['support_ticket_id' => 'integer', 'author_id' => 'integer', 'is_agent' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::saving(function (self $comment): void {
            Validator::make($comment->getAttributes(), ['body' => ['required', 'string', 'max:100000']])->validate();
            $comment->body = self::sanitizeRichBody($comment->body);
            $text = self::plainBody($comment->body);
            Validator::make([...$comment->getAttributes(), 'body' => $text], [
                'support_ticket_id' => ['required', 'integer', 'exists:support_tickets,id'],
                'author_id' => ['required', 'integer', 'exists:users,id'],
                'author_name' => ['required', 'string', 'max:255'],
                'body' => ['required', 'string', 'max:5000'],
            ], ['body.required' => __('Please enter a message.'), 'body.max' => __('The message may contain at most 5,000 characters.')])->validate();
        });
        static::created(function (self $comment): void {
            $ticket = $comment->ticket;
            $ticket->touch();
            activity('support_tickets')->performedOn($ticket)->causedBy($comment->author)->event('comment_added')
                ->withProperties(['comment_id' => $comment->id])->log('Public message added');
            if ($comment->is_agent && $comment->author_id !== $ticket->requester_id) {
                $ticket->notifyRequester('New reply', $comment->author_name.': '.Str::limit(self::plainBody($comment->body), 500));
            }
        });
    }

    public static function sanitizeRichBody(string $html): string
    {
        $config = (new HtmlSanitizerConfig)->defaultAction(HtmlSanitizerAction::Block)->withMaxInputLength(100000);
        foreach (['p', 'br', 'strong', 'b', 'em', 'i', 'ul', 'ol', 'li'] as $element) {
            $config = $config->allowElement($element);
        }
        foreach (['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'template'] as $element) {
            $config = $config->dropElement($element);
        }
        $sanitizer = new HtmlSanitizer($config);
        $html = $sanitizer->sanitize($html);
        if (trim($html) === '') {
            return '<p></p>';
        }

        return $sanitizer->sanitize(RichContentRenderer::make($html)->toHtml());
    }

    public static function plainBody(string $html): string
    {
        return trim(preg_replace('/[\x{00a0}\x{200b}-\x{200d}\x{feff}]/u', ' ', RichContentRenderer::make($html)->toText()));
    }

    public function authorDisplayName(): string
    {
        return $this->author?->name ?? $this->author_name;
    }

    public function authorAvatarUrl(): string
    {
        $words = preg_split('/\s+/u', trim($this->authorDisplayName()));
        $letters = array_values(array_filter(array_map(
            fn (string $word): string => mb_substr(preg_replace('/[^\p{L}\p{N}]/u', '', $word), 0, 1),
            $words,
        )));
        $initials = mb_strtoupper(($letters[0] ?? '?').(count($letters) > 1 ? $letters[array_key_last($letters)] : ''));
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 64 64"><rect width="64" height="64" rx="8" fill="#1d4ed8"/><text x="32" y="33" dy=".35em" text-anchor="middle" fill="#eff6ff" font-family="sans-serif" font-size="23" font-weight="600">'.e($initials).'</text></svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(SupportTicket::class, 'support_ticket_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
