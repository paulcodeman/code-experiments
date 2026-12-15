<?php

class Lexer
{
    /** Tokens are [kind, value, source line]. */
    public function load(string $code): array
    {
        $tokens = [];
        $line = 1;
        $length = strlen($code);
        for ($offset = 0; $offset < $length;) {
            $char = $code[$offset];
            if (preg_match('/\G(?:[ \t\f\v]+|\r\n|[\r\n])/A', $code, $m, 0, $offset)) {
                if ($char === "\r" || $char === "\n") {
                    ++$line;
                }
                $offset += strlen($m[0]);
                continue;
            }
            if (preg_match('~\G//[^\r\n]*~A', $code, $m, 0, $offset)) {
                $offset += strlen($m[0]);
                continue;
            }
            if (substr($code, $offset, 2) === '/*') {
                $end = strpos($code, '*/', $offset + 2);
                if ($end === false) {
                    throw new InvalidArgumentException("Unterminated comment on line $line");
                }
                $line += preg_match_all('/\r\n|[\r\n]/', substr($code, $offset, $end + 2 - $offset));
                $offset = $end + 2;
                continue;
            }
            if ($char === '"' || $char === "'") {
                $start = ++$offset;
                while ($offset < $length && $code[$offset] !== $char
                    && $code[$offset] !== "\r" && $code[$offset] !== "\n") {
                    // Preserve escape bytes as in the assembly source.
                    if ($code[$offset] === '\\' && $offset + 1 < $length
                        && $code[$offset + 1] !== "\r" && $code[$offset + 1] !== "\n") {
                        ++$offset;
                    }
                    ++$offset;
                }
                if ($offset === $length || $code[$offset] !== $char) {
                    throw new InvalidArgumentException("Unterminated string on line $line");
                }
                $tokens[] = ['string', substr($code, $start, $offset - $start), $line];
                ++$offset;
                continue;
            }
            if (preg_match('/\G-?(?:0[xX][0-9A-Fa-f]+|0[bB][01]+|[0-9]+(?:\.[0-9]+)?)(?![A-Za-z0-9_.])/A', $code, $m, 0, $offset)) {
                $tokens[] = ['number', $m[0], $line];
                $offset += strlen($m[0]);
                continue;
            }
            if (preg_match('/\G[A-Za-z_][A-Za-z0-9_]*/A', $code, $m, 0, $offset)) {
                $tokens[] = ['identifier', $m[0], $line];
                $offset += strlen($m[0]);
                continue;
            }
            if (str_contains(':,%', $char)) {
                $tokens[] = [$char, $char, $line];
                ++$offset;
                continue;
            }
            throw new InvalidArgumentException("Unexpected token on line $line");
        }
        $tokens[] = ['end', null, $line];
        return $tokens;
    }
}
