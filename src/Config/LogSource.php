<?php

namespace App\Config;

use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

enum LogSource: string implements TranslatableInterface
{
    case Keypad = 'keypad';
    case Nfc    = 'nfc';
    case Button = 'button';
    case Cloud  = 'cloud';

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return match ($this) {
            self::Keypad  => $translator->trans('log_source.keypad', locale: $locale),
            self::Nfc => $translator->trans('log_source.nfc', locale: $locale),
            self::Button  => $translator->trans('log_source.button', locale: $locale),
            self::Cloud => $translator->trans('log_source.cloud', locale: $locale),
        };
    }
}