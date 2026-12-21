<?php

set_error_handler(static function (int $level, string $message, string $file, int $line): never {
    throw new ErrorException($message, 0, $level, $file, $line);
});
ob_start();
require __DIR__ . '/index.php';
if (ob_get_clean() !== '') {
    throw new RuntimeException('Including the compiler produced output');
}

$compiler = new Compiler();
$positive = [
    ['', []],
    [" \t\r\n// comment\n/* second\rline */", []],
    ["goto main\r\nmain:", [0x3f, 5, 0, 0, 0]],
    ["goto skip\ndb 99\nskip: ret", [0x3f, 6, 0, 0, 0, 99, 0x86]],
    ['call here here: ret', [0x2f, 5, 0, 0, 0, 0x86]],
    ['mov %3, -1.25', [0x50, 3, 0x54, 0xc2, 125]],
    ['mov %256, %0', [0x51, 0, 1, 0x50, 0]],
    ["mov %3, here\nhere: ret", [0x50, 3, 0x5f, 7, 0, 0, 0, 0x86]],
    ['mov %1, "A"', [0x50, 1, 0x5b, 7, 0, 0, 0, 65, 0]],
    ['push "AB" ret', [0x0b, 6, 0, 0, 0, 0x86, 65, 66, 0]],
    ["db 0xff, 'AB', -1\ndw 0b100000000\ndd 0x10203040\ndf 1000, 0", [255, 65, 66, 255, 0, 1, 0x40, 0x30, 0x20, 0x10, 3, 1, 0, 0]],
    ["label: ret\ngoto label", [0x86, 0x3f, 0, 0, 0, 0]],
];
foreach ($positive as [$source, $bytes]) {
    if ($compiler->code($source) !== $bytes) {
        throw new RuntimeException('Wrong bytecode for ' . json_encode($source));
    }
}

$negative = [
    ['mov %1', 'Expected exactly two operands for mov on line 1'],
    ['mov %1, 7, 9', 'Expected exactly two operands for mov on line 1'],
    ['mov 3, 7', 'Expected destination register for mov on line 1'],
    ['mov "target", %1', 'Expected destination register for mov on line 1'],
    ["mov target, 7\ntarget: ret", 'Expected destination register for mov on line 1'],
    ["ret\nmov %1\nmov %2, 7", 'Expected exactly two operands for mov on line 2'],
    ['mov %1,', 'Missing operand for mov on line 1'],
    ["// comment\r\n goto absent", 'Undefined label absent on line 2'],
    ["a:\na:", 'Duplicate label a on line 2'],
    ['goto', 'Missing operand'],
    ["db 1,\nret", 'Missing operand'],
    ["mov %\r\n1", 'Expected register number on line 1'],
    ['move %1024', 'Unknown instruction'],
    ['push %1024', 'Register out of range'],
    ['dw 1.5', 'Expected integer'],
    ['dd 0x100000000', 'Integer out of range'],
    ['push 4294967296', 'Decimal exceeds bytecode range'],
    ['push "open', 'Unterminated string'],
    ['/* open', 'Unterminated comment'],
    ['push @', 'Unexpected token'],
];
foreach ($negative as [$source, $diagnostic]) {
    ob_start();
    $result = $compiler->code($source);
    $output = ob_get_clean();
    if ($result !== false || !str_contains($output, $diagnostic)) {
        throw new RuntimeException('Wrong compiler failure for ' . json_encode($source) . ': ' . $output);
    }
}
echo 'BinaryScript compiler: ', count($positive) + count($negative), ' checks passed', PHP_EOL;
