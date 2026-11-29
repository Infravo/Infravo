<?php

namespace App\Models;

use Database\Factories\TaskCommentFactory;
use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerAction;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

class TaskComment extends Model
{
    /** @use HasFactory<TaskCommentFactory> */
    use HasFactory;

    public const int MAX_BODY_LENGTH = 5000;

    public const string FORMAT_PLAIN = 'plain';

    public const string FORMAT_RICH = 'rich';

    protected $attributes = ['body_format' => self::FORMAT_PLAIN];

    protected $fillable = ['body'];

    protected static function booted(): void
    {
        static::saving(function (self $comment): void {
            $comment->body = trim($comment->body ?? '');
            if ($comment->body_format === self::FORMAT_RICH) {
                $comment->body = self::sanitizeRichBody($comment->body);
            }
            $text = $comment->body_format === self::FORMAT_RICH
                ? RichContentRenderer::make($comment->body)->toText()
                : $comment->body;
            $text = trim(preg_replace('/[\x{00a0}\x{200b}-\x{200d}\x{feff}]/u', ' ', $text));

            Validator::make([...$comment->getAttributes(), 'body' => $text], [
                'task_id' => ['required', 'integer', 'exists:tasks,id'],
                'author_id' => ['nullable', 'integer', 'exists:users,id'],
                'author_name' => ['required', 'string', 'max:255'],
                'body' => ['required', 'string', 'max:'.self::MAX_BODY_LENGTH],
                'body_format' => ['required', 'in:'.self::FORMAT_PLAIN.','.self::FORMAT_RICH],
            ], [
                'body.required' => __('Please enter a comment.'),
                'body.string' => __('Please enter a comment as text.'),
                'body.max' => __('The comment may contain at most 5,000 characters.'),
            ])->validate();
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
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 64 64"><rect width="64" height="64" rx="8" fill="#9a3412"/><text x="32" y="33" dy=".35em" text-anchor="middle" fill="#fff7ed" font-family="sans-serif" font-size="23" font-weight="600">'.e($initials).'</text></svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
