<?php

namespace App\Config;

use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

enum LogType: string implements TranslatableInterface
{
    case Access  = 'access';
    case Command = 'command';

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return match ($this) {
            self::Access  => $translator->trans('log_type.access', locale: $locale),
            self::Command => $translator->trans('log_type.command', locale: $locale),
        };
    }
}

