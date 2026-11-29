@php($settings = app(\App\ApplicationSettings::class))
{{ $settings->name() }}
==========
@if (! empty($heading))

{{ $heading }}
@endif
@if (! empty($greeting))

{{ $greeting }}
@endif
@foreach ($intro ?? [] as $paragraph)

{{ $paragraph }}
@endforeach
@foreach ($blocks ?? [] as $block)
@if (($block['type'] ?? '') === 'text')

{{ $block['text'] }}
@elseif ($block['type'] === 'card')

{{ $block['title'] }}
@if (! empty($block['subtitle']))
{{ $block['subtitle'] }}
@endif
@if (! empty($block['text']))
{{ $block['text'] }}
@endif
@foreach ($block['rows'] ?? [] as [$label, $value])
- {{ $label }}: {{ $value }}
@endforeach
@elseif ($block['type'] === 'items')
@foreach ($block['items'] as $item)

* {{ $item['title'] }}@if (! empty($item['badge'])) ({{ $item['badge'] }})@endif

@if (! empty($item['meta']))  {{ $item['meta'] }}
@endif
@if (! empty($item['url']))  {{ $item['url'] }}
@endif
@endforeach
@endif
@endforeach
@if (! empty($actionText) && ! empty($actionUrl))

{{ $actionText }}: {{ $actionUrl }}
@endif
@foreach ($outro ?? [] as $paragraph)

{{ $paragraph }}
@endforeach

--
{{ trim(html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], "\n", (string) \App\Mail\MailTemplates::signatureHtml())), ENT_QUOTES | ENT_HTML5)) }}
