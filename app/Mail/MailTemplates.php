<?php

namespace App\Mail;

use App\ApplicationSettings;
use App\Locales;
use App\Models\MailTemplate;
use App\Notifications\DeadlineReminderNotification;
use App\Notifications\DocumentApprovalNotification;
use App\Notifications\ProcurementNotification;
use App\Notifications\SoftwareAdvisoryNotification;
use App\Notifications\SupportTicketNotification;
use Closure;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\HtmlString;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Builds the e-mail notifications and holds their default texts. Changes made in the settings are stored per language in the
 * table mail_templates. Placeholders of the form {{ name }} are replaced when sending.
 */
final class MailTemplates
{
    /** @var array<string, array<string, mixed>> */
    private static array $overrides = [];

    /** @var array<string, string|null> Unsaved global values (signature, footer) for preview and test e-mail */
    private static array $globalOverrides = [];

    /**
     * Labels, descriptions, variable labels, defaults and samples are English source texts; translate them with __() or
     * {@see self::fields()} in the language of the recipient.
     *
     * @return array<string, array{label:string, description:string, notification:class-string, variables:array<string,string>, defaults:array<string,string>, sample:array<string,string>}>
     */
    public static function definitions(): array
    {
        return [
            'support_ticket' => [
                'label' => 'Ticket: update for the requester', 'description' => 'Status changes, replies and notes about a ticket.',
                'notification' => SupportTicketNotification::class,
                'variables' => ['heading' => 'Occasion, e.g. "New reply"', 'ticket' => 'Ticket number', 'subject' => 'Ticket subject'],
                'defaults' => ['subject' => '{{ heading }} · {{ ticket }}', 'greeting' => 'Hello,', 'intro' => '', 'outro' => '', 'button_label' => 'View ticket'],
                'sample' => ['heading' => 'New reply', 'ticket' => 'SUP-000123', 'subject' => 'VPN does not work'],
            ],
            'support_approval' => [
                'label' => 'Ticket: request approval', 'description' => 'Asks the manager to approve a hardware request.',
                'notification' => SupportTicketNotification::class,
                'variables' => ['heading' => 'Occasion', 'ticket' => 'Ticket number', 'subject' => 'Ticket subject'],
                'defaults' => ['subject' => '{{ heading }} · {{ ticket }}', 'greeting' => 'Hello,', 'intro' => '', 'outro' => '', 'button_label' => 'Review request'],
                'sample' => ['heading' => 'Approval required', 'ticket' => 'SUP-000124', 'subject' => 'New notebook for sales'],
            ],
            'procurement' => [
                'label' => 'Procurement', 'description' => 'Status changes and approvals of procurement requests.',
                'notification' => ProcurementNotification::class,
                'variables' => ['heading' => 'Occasion', 'number' => 'Request number', 'title' => 'Request title'],
                'defaults' => ['subject' => '{{ heading }} · {{ number }}', 'greeting' => 'Hello,', 'intro' => '', 'outro' => '', 'button_label' => 'View procurement'],
                'sample' => ['heading' => 'Request approved', 'number' => 'BE-000045', 'title' => '10 monitors, 27 inch'],
            ],
            'document_approval' => [
                'label' => 'Document approval', 'description' => 'Approval requests, reminders and deadlines for quotes and invoices.',
                'notification' => DocumentApprovalNotification::class,
                'variables' => ['heading' => 'Occasion', 'number' => 'Number of the document', 'name' => 'Name of the recipient', 'title' => 'Document title'],
                'defaults' => ['subject' => '{{ heading }} · {{ number }}', 'greeting' => 'Hello {{ name }},', 'intro' => '',
                    'outro' => 'The original and the approval history are available after signing in to {{ application }}.', 'button_label' => 'Review document'],
                'sample' => ['heading' => 'Your approval is needed', 'number' => 'DOK-000012', 'name' => 'Erika Example', 'title' => 'Quote for network components'],
            ],
            'software_advisory' => [
                'label' => 'Vulnerabilities in software', 'description' => 'Summary e-mail to IT about new urgent matches from the BSI advisories.',
                'notification' => SoftwareAdvisoryNotification::class,
                'variables' => ['count' => 'Number of matches'],
                'defaults' => ['subject' => 'New security advisories for software in use ({{ count }})', 'greeting' => 'Hello,',
                    'intro' => 'The BSI warning and information service has published advisories that probably affect software in use:',
                    'outro' => 'Matches are based on the product name. Check whether the installed version is actually affected.', 'button_label' => 'Review matches'],
                'sample' => ['count' => '2'],
            ],
            'deadline_reminder' => [
                'label' => 'Deadline reminder', 'description' => 'Summary e-mail to IT about expiring warranties, licenses and notice periods.',
                'notification' => DeadlineReminderNotification::class,
                'variables' => ['count' => 'Number of deadlines'],
                'defaults' => ['subject' => 'Deadlines are expiring ({{ count }})', 'greeting' => 'Hello,', 'intro' => 'The following deadlines have been reached or are due soon:', 'outro' => '', 'button_label' => 'Go to overview'],
                'sample' => ['count' => '3'],
            ],
        ];
    }

    /** Placeholders available in every template: name => English label. */
    public const array GLOBAL_VARIABLES = ['application' => 'Application name', 'organization' => 'Organization name'];

    public static function defaultSignature(): string
    {
        return '<p>'.e(__('Your IT support')).'</p>';
    }

    /**
     * Sample values of a template in the active language, for preview and test e-mail.
     *
     * @return array<string, string>
     */
    public static function sample(string $key): array
    {
        return array_map(fn (string $value): string => (string) __($value), self::definitions()[$key]['sample'] ?? throw new \InvalidArgumentException('Unknown e-mail template.'));
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::definitions());
    }

    /** Creates one row per template and language, so every language can be customized. */
    public static function ensureRows(): void
    {
        $existing = MailTemplate::query()->get(['key', 'locale'])->map(fn (MailTemplate $template): string => $template->key.'|'.$template->locale)->all();
        foreach (self::keys() as $key) {
            foreach (array_keys(Locales::SUPPORTED) as $locale) {
                if (! in_array($key.'|'.$locale, $existing, true)) {
                    (new MailTemplate)->forceFill(['key' => $key, 'locale' => $locale])->save();
                }
            }
        }
    }

    /**
     * Default texts of a template in a language.
     *
     * @return array{subject:string, greeting:string, intro:string, outro:string, button_label:string}
     */
    public static function defaults(string $key, ?string $locale = null): array
    {
        $definition = self::definitions()[$key] ?? throw new \InvalidArgumentException('Unknown e-mail template.');

        return array_map(fn (string $text): string => $text === '' ? '' : (string) __($text, [], $locale ?? Locales::current()), $definition['defaults']);
    }

    /**
     * Effective texts in a language (default: the active one): defaults, overlaid by saved changes for that language and, only for
     * preview and test e-mail, by unsaved input.
     *
     * @return array{subject:string, greeting:string, intro:string, outro:string, button_label:string}
     */
    public static function fields(string $key, ?string $locale = null): array
    {
        $locale ??= Locales::current();
        $fields = self::defaults($key, $locale);
        $stored = MailTemplate::query()->where('key', $key)->where('locale', $locale)->first()?->only(MailTemplate::FIELDS) ?? [];
        foreach ([...$stored, ...(self::$overrides[$key] ?? [])] as $field => $value) {
            if (array_key_exists($field, $fields) && $value !== null) {
                $fields[$field] = (string) $value;
            }
        }

        return $fields;
    }

    /**
     * @template T
     *
     * @param  array<string, mixed>  $fields
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function using(string $key, array $fields, Closure $callback): mixed
    {
        $previous = self::$overrides[$key] ?? null;
        self::$overrides[$key] = $fields;
        try {
            return $callback();
        } finally {
            if ($previous === null) {
                unset(self::$overrides[$key]);
            } else {
                self::$overrides[$key] = $previous;
            }
        }
    }

    /**
     * Builds the message from template, placeholders and content blocks. Text in blocks is escaped when rendered.
     *
     * @param  array<string, string>  $vars
     * @param  list<array<string, mixed>>  $blocks
     */
    public static function compose(string $key, array $vars, string $url, array $blocks = [], ?string $heading = null, ?string $eyebrow = null): MailMessage
    {
        $vars = [...self::globalVars(), ...$vars];
        $fields = self::fields($key);

        return (new MailMessage)->subject(self::fill($fields['subject'], $vars))->greeting(self::fill($fields['greeting'], $vars))
            ->action(self::fill($fields['button_label'], $vars), $url)
            ->view(['mail.branded', 'mail.branded-text'], [
                'heading' => $heading, 'eyebrow' => $eyebrow, 'blocks' => $blocks,
                'intro' => self::paragraphs(self::fill($fields['intro'], $vars)), 'outro' => self::paragraphs(self::fill($fields['outro'], $vars)),
            ]);
    }

    /** Replaces {{ placeholders }}; unknown ones stay. The result is plain text and must be escaped on output. */
    public static function fill(string $text, array $vars): string
    {
        return (string) preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', fn (array $match): string => (string) ($vars[$match[1]] ?? $match[0]), $text);
    }

    /** @return list<string> */
    public static function paragraphs(string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R{2,}/', trim($text)) ?: []), fn (string $paragraph): bool => $paragraph !== ''));
    }

    /** @return array<string, string> */
    public static function globalVars(): array
    {
        $values = app(ApplicationSettings::class)->values();

        return ['application' => app(ApplicationSettings::class)->name(), 'organization' => (string) ($values['organization_name'] ?: app(ApplicationSettings::class)->name())];
    }

    /** Global setting value; unsaved preview input takes precedence. */
    public static function global(string $key): ?string
    {
        return array_key_exists($key, self::$globalOverrides) ? self::$globalOverrides[$key] : app(ApplicationSettings::class)->values()[$key];
    }

    /**
     * @template T
     *
     * @param  array<string, string|null>  $globals
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function usingGlobals(array $globals, Closure $callback): mixed
    {
        $previous = self::$globalOverrides;
        self::$globalOverrides = $globals;
        try {
            return $callback();
        } finally {
            self::$globalOverrides = $previous;
        }
    }

    public static function signatureHtml(): HtmlString
    {
        $signature = trim((string) self::global('mail_signature_html'));

        return new HtmlString(self::sanitizeHtml($signature !== '' ? $signature : self::defaultSignature()));
    }

    /** Allows simple formatting in the signature; scripts, forms and resources from other protocols are removed. */
    public static function sanitizeHtml(string $html): string
    {
        $config = (new HtmlSanitizerConfig)
            ->allowElement('p', ['style'])->allowElement('br')->allowElement('strong', ['style'])->allowElement('b')->allowElement('em')->allowElement('i')->allowElement('u')
            ->allowElement('span', ['style'])->allowElement('div', ['style'])->allowElement('ul')->allowElement('ol')->allowElement('li')->allowElement('hr')
            ->allowElement('h3', ['style'])->allowElement('a', ['href', 'title', 'style'])->allowElement('img', ['src', 'alt', 'width', 'height', 'style'])
            ->allowLinkSchemes(['https', 'http', 'mailto', 'tel'])->allowMediaSchemes(['https'])->allowRelativeLinks(false)->allowRelativeMedias(false)
            ->withAttributeSanitizer(new StyleAttributeSanitizer);

        return (new HtmlSanitizer($config))->sanitize($html);
    }

    /** Preview of the message with sample data; unsaved input overlays the saved texts. */
    public static function sampleMessage(string $key, array $overrides = []): MailMessage
    {
        $class = self::definitions()[$key]['notification'] ?? throw new \InvalidArgumentException('Unknown e-mail template.');

        return self::using($key, $overrides, fn (): MailMessage => $class::sampleMail($key));
    }

    /** Renders the sample message in a language (default: the active one). */
    public static function previewHtml(string $key, array $overrides = [], array $globals = [], ?string $locale = null): string
    {
        try {
            return Locales::using($locale ?? Locales::current(), fn (): string => (string) self::usingGlobals($globals, fn (): string => (string) self::sampleMessage($key, $overrides)->render()));
        } catch (\Throwable $exception) {
            report($exception);

            return '<p style="font-family:Arial,sans-serif">'.e(__('The preview could not be generated.')).'</p>';
        }
    }
}
