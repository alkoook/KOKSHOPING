<?php

namespace App\Services;

use DomainException;
use Illuminate\Support\HtmlString;

class Code39Barcode
{
    private const PATTERNS = [
        '0' => 'nnnwwnwnn', '1' => 'wnnwnnnnw', '2' => 'nnwwnnnnw', '3' => 'wnwwnnnnn',
        '4' => 'nnnwwnnnw', '5' => 'wnnwwnnnn', '6' => 'nnwwwnnnn', '7' => 'nnnwnnwnw',
        '8' => 'wnnwnnwnn', '9' => 'nnwwnnwnn', 'A' => 'wnnnnwnnw', 'B' => 'nnwnnwnnw',
        'C' => 'wnwnnwnnn', 'D' => 'nnnnwwnnw', 'E' => 'wnnnwwnnn', 'F' => 'nnwnwwnnn',
        'G' => 'nnnnnwwnw', 'H' => 'wnnnnwwnn', 'I' => 'nnwnnwwnn', 'J' => 'nnnnwwwnn',
        'K' => 'wnnnnnnww', 'L' => 'nnwnnnnww', 'M' => 'wnwnnnnwn', 'N' => 'nnnnwnnww',
        'O' => 'wnnnwnnwn', 'P' => 'nnwnwnnwn', 'Q' => 'nnnnnnwww', 'R' => 'wnnnnwwnn',
        'S' => 'nnwnnnwwn', 'T' => 'nnnnwnwwn', 'U' => 'wwnnnnnnw', 'V' => 'nwwnnnnnw',
        'W' => 'wwwnnnnnn', 'X' => 'nwnnwnnnw', 'Y' => 'wwnnwnnnn', 'Z' => 'nwwnwnnnn',
        '-' => 'nwnnnnwnw', '.' => 'wwnnnnwnn',
        ' ' => 'nwwnnnwnn', '$' => 'nwnwnwnnn', '/' => 'nwnwnnnwn', '+' => 'nwnnnwnwn',
        '%' => 'nnnwnwnwn', '*' => 'nwnnwnwnn',
    ];

    public function svg(string $value): HtmlString
    {
        $value = strtoupper(trim($value));
        if ($value === '' || strlen($value) > 40 || preg_match('/^[A-Z0-9. $\/+%-]+$/', $value) !== 1) {
            throw new DomainException('رقم الطلب لا يدعم ترميز الملصق.');
        }
        $x = 10;
        $rectangles = '';
        foreach (str_split('*'.$value.'*') as $character) {
            foreach (str_split(self::PATTERNS[$character]) as $index => $width) {
                $units = $width === 'w' ? 3 : 1;
                if ($index % 2 === 0) {
                    $rectangles .= '<rect x="'.$x.'" y="0" width="'.$units.'" height="42" />';
                }
                $x += $units;
            }
            $x += 1;
        }
        $width = $x + 10;

        return new HtmlString('<svg role="img" aria-label="رمز الطلب '.e($value).'" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$width.' 42" width="100%" height="42" preserveAspectRatio="none" fill="#000">'.$rectangles.'</svg>');
    }
}
