<x-mail.shell :message="$message ?? null">
{!! Illuminate\Mail\Markdown::parse($slot) !!}

{!! $subcopy ?? '' !!}
</x-mail.shell>
