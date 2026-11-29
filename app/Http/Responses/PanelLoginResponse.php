<?php

namespace App\Http\Responses;

use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Livewire\Features\SupportRedirects\Redirector;

class PanelLoginResponse implements LoginResponse
{
    public function toResponse(mixed $request): RedirectResponse|Redirector
    {
        $panel = Filament::getCurrentPanel();
        $home = $panel->getUrl();
        $intended = session()->pull('url.intended');
        if (is_string($intended)) {
            $destination = parse_url($intended);
            $origin = parse_url($home);
            $path = $destination['path'] ?? '';
            $decodedPath = rawurldecode($path);
            $segments = explode('/', $decodedPath);
            $safePath = ! str_contains($decodedPath, '\\') && ! in_array('.', $segments, true) && ! in_array('..', $segments, true);
            $prefix = '/'.trim($panel->getPath(), '/');
            $sameOrigin = isset($destination['host'])
                ? ($destination['scheme'] ?? null) === ($origin['scheme'] ?? null)
                    && $destination['host'] === ($origin['host'] ?? null)
                    && ($destination['port'] ?? null) === ($origin['port'] ?? null)
                : str_starts_with($intended, '/') && ! str_starts_with($intended, '//');
            if ($sameOrigin && $safePath && ($path === $prefix || str_starts_with($path, $prefix.'/'))) {
                return redirect()->to($intended);
            }
        }

        return redirect()->to($home);
    }
}
