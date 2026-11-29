# Translations

- Infravo's interface is available in English (default) and German. Write every user-facing text in English and wrap it in `__('…')` (plurals: `trans_choice`). Add the German translation to `lang/de.json` as `"English text": "Deutscher Text"`, sorted by key, with the same `:placeholders`.
- Use one `__()` call per sentence with placeholders (`__('Cancel by :date', ['date' => $date])`); never concatenate translated fragments.
- Filament static properties cannot call functions: override `getModelLabel()`, `getPluralModelLabel()`, `getNavigationLabel()` or `getTitle()` instead. Navigation groups are English keys that the panel translates.
- Model label constants keep their database keys and English labels; translate them at display time with `App\Locales::labels(...)` or `__($label)`.
- Format dates and numbers with `App\Locales` (`date()`, `dateTime()`, `dateFormat()`, `number()`) and amounts with `App\Eur::format()`. Never hard-code `d.m.Y` or decimal separators.
- English only, without `__()`: log messages, exceptions users never see, console output, API and MCP texts, the server CLI and installer, and audit/activity log descriptions (they are part of the audit hash chain).
- `tests/Feature/TranslationsTest.php` fails when a `__()` key has no German translation or `lang/de.json` contains unused keys.
