<?php

declare(strict_types=1);

namespace App\Presentation\Input;

final readonly class JsonNumber
{
    public function __construct(public string $literal) {}

    public function canonical(): string
    {
        // Inputs are JSON numbers. Keep exponent arithmetic exact within the supported range.
        preg_match('/^(-?)([0-9]+)(?:\.([0-9]+))?(?:[eE]([+-]?[0-9]+))?$/D', $this->literal, $parts);
        $fraction = $parts[3] ?? '';
        $exponent = $parts[4] ?? '0';
        if (strlen(ltrim($exponent, '+-0')) > 6) {
            throw new \InvalidArgumentException('number_exponent_out_of_range');
        }

        $digits = ltrim($parts[2].$fraction, '0');
        if ($digits === '') {
            return '0';
        }

        $trimmed = rtrim($digits, '0');
        $power = (int) $exponent - strlen($fraction) + strlen($digits) - strlen($trimmed);

        return $parts[1].$trimmed.($power === 0 ? '' : 'e'.$power);
    }
}
