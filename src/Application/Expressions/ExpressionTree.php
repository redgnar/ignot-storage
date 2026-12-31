<?php

declare(strict_types=1);

namespace App\Application\Expressions;

use App\Application\Expressions\Exception\ExpressionNotReadable;
use Symfony\Component\ExpressionLanguage\Lexer;
use Symfony\Component\ExpressionLanguage\Node\Node;
use Symfony\Component\ExpressionLanguage\Parser;
use Symfony\Component\ExpressionLanguage\SyntaxError;

/** Only reads what is written. The tree is never evaluated: whoever asks for it takes the nodes that are allowed there. */
final class ExpressionTree
{
    /** @throws ExpressionNotReadable */
    public static function of(string $expression): Node
    {
        // The lexer would take "\u017c" for "u017c", and a backslash means nothing outside a text.
        preg_match_all('/\\\\(.?)/s', $expression, $escapes);

        if (array_diff($escapes[1], ['\\', '\'', '"', '/', 'b', 'f', 'n', 'r', 't']) !== []) {
            throw new ExpressionNotReadable('In a text, "\\" comes before a quote, another "\\", or one of the letters b, f, n, r, t. Any other character is written as it is.');
        }

        try {
            return new Parser([])->parse(new Lexer()->tokenize($expression), [], Parser::IGNORE_UNKNOWN_VARIABLES | Parser::IGNORE_UNKNOWN_FUNCTIONS);
        } catch (SyntaxError $error) {
            throw new ExpressionNotReadable($error->getMessage(), previous: $error);
        }
    }
}
