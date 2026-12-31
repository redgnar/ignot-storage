<?php

declare(strict_types=1);

namespace App\Domain\Access\Document;

use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

/** Decoding keeps the last of two equal keys, so a rule could be lost without a word. */
final class RepeatedKeys
{
    private const string TOKENS = '/"[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+"(?=\s*+(:)?)|[{}\[\],]/s';

    public static function check(string $json): ErrorReport
    {
        if (!json_validate($json)) {
            return ErrorReport::of();
        }

        preg_match_all(self::TOKENS, $json, $tokens, \PREG_SET_ORDER);
        $findings = $path = $seen = [];
        $depth = 0;

        foreach ($tokens as $token) {
            if ($token[0] === '{' || $token[0] === '[') {
                ++$depth;
                $seen[$depth] = [];
                $path[$depth] = 0;
            } elseif ($token[0] === '}' || $token[0] === ']') {
                unset($path[$depth--]);
            } elseif ($token[0] === ',') {
                // Behind a comma of an object comes a key, which takes the place of the number.
                $path[$depth] = (int) $path[$depth] + 1;
            } elseif (isset($token[1])) {
                /** @var string $key */
                $key = json_decode($token[0], flags: \JSON_THROW_ON_ERROR);
                $path[$depth] = $key;

                if (isset($seen[$depth][$key])) {
                    $findings[] = new MappingError(JsonPointer::fromSegments(array_values($path)), 'source.repeated_key', 'It is there more than once.', $key);
                }

                $seen[$depth][$key] = true;
            }
        }

        return ErrorReport::of(...$findings);
    }
}
