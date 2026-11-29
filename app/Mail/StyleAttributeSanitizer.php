<?php

namespace App\Mail;

use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;

/** Allows simple inline formatting but discards values that load resources or reference scripts. */
class StyleAttributeSanitizer implements AttributeSanitizerInterface
{
    public function getSupportedElements(): ?array
    {
        return null;
    }

    public function getSupportedAttributes(): ?array
    {
        return ['style'];
    }

    public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
    {
        if (preg_match('/url\s*\(|expression|javascript|@import|behavior|binding|[<>\\\\]/i', $value) === 1 || mb_strlen($value) > 400) {
            return null;
        }

        return preg_match('/^[a-z\-]+\s*:\s*[#a-z0-9%.,\s\-()\'"]+(\s*;\s*[a-z\-]+\s*:\s*[#a-z0-9%.,\s\-()\'"]+)*\s*;?$/i', trim($value)) === 1 ? trim($value) : null;
    }
}
