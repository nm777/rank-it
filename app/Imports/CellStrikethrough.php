<?php

namespace App\Imports;

class CellStrikethrough
{
    public const string CROSSED_OUT = '[crossed out] ';

    public const string ALL_CROSSED_OUT = '[all crossed out] ';

    public const string UNCERTAIN = '[uncertain strikethrough] ';

    public static function plain(string $text): string
    {
        return str_replace([self::CROSSED_OUT, self::ALL_CROSSED_OUT, self::UNCERTAIN], '', $text);
    }
}
