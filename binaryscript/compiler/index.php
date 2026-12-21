<?php
require_once __DIR__ . '/lexer.php';
require_once __DIR__ . '/binary.php';

class Compiler
{
    private const FUNCTIONS_ARG = ['push', 'pop', 'call', 'goto', 'exec', 'mov'];
    private const FUNCTIONS = ['push0', 'pop0', 'add', 'dec', 'mul', 'div', 'ret', 'pop1', 'push1'];
    private const DATA = ['dd' => 'push32', 'dw' => 'push16', 'db' => 'push8', 'df' => 'pushfloat'];

    public function code($code)
    {
        try {
            return $this->assemble($code);
        } catch (InvalidArgumentException $error) {
            echo $error->getMessage(), PHP_EOL;
            return false;
        }
    }

    private function assemble(string $code): array
    {
        $tokens = (new Lexer())->load($code);
        $bin = new Binary();
        $labels = $strings = $references = [];
        $cursor = 0;

        while ($tokens[$cursor][0] !== 'end') {
            [$kind, $name, $line] = $tokens[$cursor++];
            if ($kind !== 'identifier') {
                throw new InvalidArgumentException("Expected instruction or label on line $line");
            }
            if ($tokens[$cursor][0] === ':' && $tokens[$cursor][2] === $line) {
                if (isset($labels[$name])) {
                    throw new InvalidArgumentException("Duplicate label $name on line $line");
                }
                $labels[$name] = $bin->position();
                ++$cursor;
                continue;
            }
            if (($opcode = array_search($name, self::FUNCTIONS, true)) !== false) {
                $bin->push8(0x80 | $opcode);
                continue;
            }
            $opcode = array_search($name, self::FUNCTIONS_ARG, true);
            $writer = self::DATA[$name] ?? null;
            if ($opcode === false && $writer === null) {
                throw new InvalidArgumentException("Unknown instruction $name on line $line");
            }

            $more = true;
            $operandCount = 0;
            while ($more) {
                [$kind, $value, $valueLine] = $tokens[$cursor++];
                if ($valueLine !== $line || $kind === 'end') {
                    throw new InvalidArgumentException("Missing operand for $name on line $line");
                }
                if ($writer !== null) {
                    $more = $tokens[$cursor][0] === ',' && $tokens[$cursor][2] === $line;
                    if ($more) {
                        ++$cursor;
                    }
                    if ($kind === 'string') {
                        for ($i = 0; $i < strlen($value); ++$i) {
                            $byte = ord($value[$i]);
                            $bin->$writer($writer === 'pushfloat' ? (string) $byte : $byte);
                        }
                    } elseif ($kind === 'number') {
                        if ($writer === 'pushfloat') {
                            $bin->pushfloat(self::decimal($value, $line));
                        } else {
                            $bin->$writer(self::integer($value, $line));
                        }
                    } else {
                        throw new InvalidArgumentException("Invalid data for $name on line $line");
                    }
                    continue;
                }

                if ($name === 'mov') {
                    if ($operandCount >= 2) {
                        throw new InvalidArgumentException("Expected exactly two operands for mov on line $line");
                    }
                    if ($operandCount === 0 && $kind !== '%') {
                        throw new InvalidArgumentException("Expected destination register for mov on line $line");
                    }
                }
                ++$operandCount;
                $position = $bin->position();
                $bin->push8(0);
                if (($name === 'call' || $name === 'goto') && $kind !== 'identifier') {
                    throw new InvalidArgumentException("Expected label for $name on line $line");
                }
                if ($kind === '%') {
                    [$numberKind, $number, $numberLine] = $tokens[$cursor++];
                    if ($numberKind !== 'number' || $numberLine !== $line) {
                        throw new InvalidArgumentException("Expected register number on line $line");
                    }
                    $number = self::integer($number, $line);
                    if ($number < 0 || $number > 1023) {
                        throw new InvalidArgumentException("Register out of range on line $line");
                    }
                    $operand = $bin->pushauto($number) - 1;
                } elseif ($kind === 'number') {
                    $operand = 4 | $bin->pushfloat(self::decimal($value, $line));
                } elseif ($kind === 'string') {
                    $strings[$bin->position()] = $value;
                    $bin->push32(0);
                    $operand = 11;
                } elseif ($kind === 'identifier') {
                    $references[$bin->position()] = [$value, $line];
                    $bin->push32(0);
                    $operand = 15;
                } else {
                    throw new InvalidArgumentException("Invalid operand for $name on line $line");
                }
                $bin->patch8($position, ($opcode << 4) | $operand);
                $more = $tokens[$cursor][0] === ',' && $tokens[$cursor][2] === $line;
                if ($more) {
                    ++$cursor;
                }
            }
            if ($name === 'mov' && $operandCount !== 2) {
                throw new InvalidArgumentException("Expected exactly two operands for mov on line $line");
            }
        }

        foreach ($references as $address => [$label, $line]) {
            if (!isset($labels[$label])) {
                throw new InvalidArgumentException("Undefined label $label on line $line");
            }
            $bin->patch32($address, $labels[$label]);
        }
        foreach ($strings as $address => $text) {
            $bin->patch32($address, $bin->position());
            $bin->write($text . "\0");
        }
        return $bin->bytes();
    }

    private static function integer(string $value, int $line): int
    {
        if (str_contains($value, '.')) {
            throw new InvalidArgumentException("Expected integer on line $line");
        }
        $negative = str_starts_with($value, '-');
        if ($negative) {
            $value = substr($value, 1);
        }
        $prefix = strtolower(substr($value, 0, 2));
        $number = match ($prefix) {
            '0x' => hexdec(substr($value, 2)),
            '0b' => bindec(substr($value, 2)),
            default => (float) $value,
        };
        if ($number > ($negative ? 0x80000000 : 0xffffffff)) {
            throw new InvalidArgumentException("Integer out of range on line $line");
        }
        return ($negative ? -1 : 1) * (int) $number;
    }

    private static function decimal(string $value, int $line): string
    {
        return str_starts_with(strtolower(ltrim($value, '-')), '0x')
            || str_starts_with(strtolower(ltrim($value, '-')), '0b')
            ? (string) self::integer($value, $line)
            : $value;
    }

    public function lzw_encode($data)
    {
        $dict = array();
        $out = array();
        $phrase = $data[0];
        $code = 0xFF;
        $i = 1;
        $l = strlen($data);

        while ($i < $l) {
            $chr = $data[$i++];

            if (array_key_exists($phrase.$chr, $dict)) {
                $phrase .= $chr;
            } else {
                $out[] = (strlen($phrase) > 1 ? $dict[$phrase] : $phrase[0]);
                ++$code;
                $dict[$phrase.$chr] = chr($code & 0xFF).chr($code >> 8);
                $phrase = $chr;
            }
        }

        $out[] = (strlen($phrase) > 1 ? $dict[$phrase] : $phrase[0]);
        print_r($dict);
        return implode('', $out);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $asm = new Compiler();
    $result = $asm->code("goto main\r\nmain:");
    if ($result === false) {
        exit(1);
    }
    print_r($result);
}
