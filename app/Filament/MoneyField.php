<?php

namespace App\Filament;

use App\Eur;
use App\Locales;
use Closure;
use Filament\Forms\Components\TextInput;

/**
 * Amount field that accepts a decimal comma or point. Integers in the form state are cents (or the currency's smallest unit), strings
 * are amounts in the main unit ("12.50"). The amount is stored in the main unit as a decimal string.
 */
class MoneyField extends TextInput
{
    /** Invalid input is kept and fails validation instead of being silently rounded or cleared. */
    private const int INVALID_INPUT = -1;

    private const array SYMBOLS = ['EUR' => '€', 'USD' => '$', 'GBP' => '£', 'JPY' => '¥', 'CHF' => 'CHF'];

    private const array WITHOUT_DECIMALS = ['JPY', 'KRW', 'VND', 'CLP', 'ISK', 'UGX', 'PYG', 'XAF', 'XOF'];

    protected string|Closure $currencyCode = 'EUR';

    public function currency(string|Closure $currency): static
    {
        $this->currencyCode = $currency;

        return $this;
    }

    public function getCurrencyCode(): string
    {
        return strtoupper((string) ($this->evaluate($this->currencyCode) ?: 'EUR'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->inputMode('decimal')->maxLength(20)->extraInputAttributes(['class' => 'text-end tabular-nums'])
            ->suffix(fn (): string => self::SYMBOLS[$this->getCurrencyCode()] ?? $this->getCurrencyCode())
            ->formatStateUsing(fn (mixed $state): mixed => $this->displayState($state))
            ->dehydrateStateUsing(fn (mixed $state): ?string => $this->decimalState($state))
            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                $minor = $this->normalizeState($value);
                if ($minor === self::INVALID_INPUT || ($minor !== null && $minor > Eur::MAX_CENTS)) {
                    $fail(__('Please enter an amount without thousands separators and with at most :decimals decimal places.', ['decimals' => $this->decimals()]));
                }
            });
    }

    public function normalizeState(mixed $state): ?int
    {
        if (is_float($state)) {
            $state = (string) $state;
        }
        if (is_int($state)) {
            return $state < 0 ? self::INVALID_INPUT : $state;
        }
        if (! is_string($state)) {
            return $state === null ? null : self::INVALID_INPUT;
        }
        $state = trim($state);
        if ($state === '') {
            return null;
        }
        if (preg_match(Eur::INPUT_PATTERN, $state) !== 1) {
            return self::INVALID_INPUT;
        }
        [$whole, $fraction] = array_pad(explode('.', str_replace(',', '.', $state)), 2, '');
        $decimals = $this->decimals();
        if (strlen($fraction) > $decimals && trim(substr($fraction, $decimals), '0') !== '') {
            return self::INVALID_INPUT;
        }

        return (int) $whole * 10 ** $decimals + ($decimals === 0 ? 0 : (int) str_pad(substr($fraction, 0, $decimals), $decimals, '0'));
    }

    public function decimalState(mixed $state): ?string
    {
        $minor = $this->normalizeState($state);
        if ($minor === null) {
            return null;
        }
        if ($minor === self::INVALID_INPUT) {
            return is_string($state) ? $state : null;
        }
        $decimals = $this->decimals();
        $factor = 10 ** $decimals;

        return intdiv($minor, $factor).'.'.($decimals === 0 ? '00' : str_pad((string) ($minor % $factor), $decimals, '0', STR_PAD_LEFT));
    }

    private function displayState(mixed $state): mixed
    {
        $decimal = $this->decimalState($state);

        return $decimal === null ? $state : str_replace('.', mb_substr(Locales::number(0.5, 1), 1, 1), $decimal);
    }

    private function decimals(): int
    {
        return in_array($this->getCurrencyCode(), self::WITHOUT_DECIMALS, true) ? 0 : 2;
    }
}
