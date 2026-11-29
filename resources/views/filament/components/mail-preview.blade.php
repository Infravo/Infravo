<div class="infravo-mail-preview" role="region" aria-label="{{ __('E-mail preview') }}">
    <p class="mb-2 text-xs font-medium uppercase tracking-wide text-gray-500">{{ __('Preview with sample data') }}</p>
    <iframe title="{{ __('E-mail preview') }}" sandbox="" srcdoc="{{ $html }}" style="width:100%;height:820px;border:1px solid #e4e4e7;border-radius:8px;background:#f4f4f5;"></iframe>
    <p class="mt-2 text-xs text-gray-500">{{ __('The browser view may differ from Outlook. Use "Send test e-mail to me" to check the result in a real mailbox. The layout is built for Outlook (Classic) with tables and fallbacks.') }}</p>
</div>
