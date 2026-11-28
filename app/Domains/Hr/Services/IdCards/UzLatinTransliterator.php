<?php

declare(strict_types=1);

namespace App\Domains\Hr\Services\IdCards;

/**
 * O'zbek kirill -> rasmiy lotin transliteratsiyasi (sof, deterministik).
 *
 * Qoidalar: ш->sh, ч->ch, ў->o‘, ғ->g‘ (U+2018), қ->q, ҳ->h, х->x, ё->yo, ю->yu, я->ya,
 * е->ye (so'z boshida / unlidan keyin, aks holda e), э->e, ц->s (unlidan keyin ts),
 * ъ->’ (U+2019), ь->''. Lotin va boshqa belgilar o'zgarishsiz (idempotent).
 * Registr: «Ш...» -> «Sh...», KATTA so'z (>=2 harf) -> «SH».
 */
final class UzLatinTransliterator
{
    private const MAP = [
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'yo',
        'ж' => 'j', 'з' => 'z', 'и' => 'i', 'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm',
        'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u',
        'ф' => 'f', 'х' => 'x', 'ц' => 's', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'sh',
        'ъ' => '’', 'ы' => 'i', 'ь' => '', 'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
        'ў' => 'o‘', 'қ' => 'q', 'ғ' => 'g‘', 'ҳ' => 'h',
    ];

    private const VOWELS = ['а', 'е', 'ё', 'и', 'о', 'у', 'э', 'ю', 'я', 'ы', 'ў'];

    public static function containsCyrillic(?string $text): bool
    {
        return $text !== null && preg_match('/\p{Cyrillic}/u', $text) === 1;
    }

    public static function transliterate(?string $text): ?string
    {
        if ($text === null || $text === '') {
            return $text;
        }

        $parts = preg_split('/([^\p{L}]+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        $out = '';
        foreach ($parts as $part) {
            $out .= preg_match('/^\p{L}/u', $part) === 1 ? self::word($part) : $part;
        }

        return $out;
    }

    private static function word(string $word): string
    {
        $chars = mb_str_split($word);
        $isAllCaps = count($chars) >= 2
            && mb_strtoupper($word) === $word
            && mb_strtolower($word) !== $word;

        $out = '';
        $prev = null; // oldingi harf (kichik)
        foreach ($chars as $i => $char) {
            $lower = mb_strtolower($char);
            $mapped = self::MAP[$lower] ?? null;

            if ($mapped === null) {
                $out .= $char;
                $prev = $lower;

                continue;
            }

            if ($lower === 'е' && ($prev === null || in_array($prev, self::VOWELS, true))) {
                $mapped = 'ye';
            } elseif ($lower === 'ц' && $prev !== null && in_array($prev, self::VOWELS, true)) {
                $mapped = 'ts';
            }

            $isUpper = $lower !== $char;
            if ($isAllCaps) {
                $mapped = mb_strtoupper($mapped);
            } elseif ($i === 0 && $isUpper && $mapped !== '') {
                $mapped = mb_strtoupper(mb_substr($mapped, 0, 1)).mb_substr($mapped, 1);
            }

            $out .= $mapped;
            $prev = $lower;
        }

        return $out;
    }
}
