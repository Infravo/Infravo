@props(['url', 'color' => 'primary', 'align' => 'center'])
<x-mail.button :url="$url" :label="trim(strip_tags((string) $slot))" />
