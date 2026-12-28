<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Carbon;

/**
 * Clave de elector de la credencial para votar (INE): 18 caracteres, 6 letras, fecha de nacimiento AAMMDD,
 * 2 dígitos de la entidad, H o M y 3 caracteres de homoclave. Si se indica la fecha de nacimiento, debe coincidir.
 */
class ClaveElector implements ValidationRule
{
    public const PATTERN = '/^[A-Z]{6}(\d{2})(\d{2})(\d{2})\d{2}[HM][0-9A-Z]{3}$/';

    public function __construct(private ?string $birthday = null)
    {
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! preg_match(self::PATTERN, $value, $m)) {
            $fail('La clave de elector no es válida: son 18 caracteres y viene en tu INE como "Clave de elector".');

            return;
        }

        if ($this->birthday) {
            try {
                $expected = Carbon::parse($this->birthday)->format('ymd');
            } catch (\Throwable) {
                return;
            }
            if ($m[1].$m[2].$m[3] !== $expected) {
                $fail('La clave de elector no coincide con tu fecha de nacimiento: revísala en tu INE.');
            }
        }
    }
}
