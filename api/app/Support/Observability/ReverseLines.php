<?php

namespace App\Support\Observability;

use Generator;

/**
 * Reads a text file's lines from the end (L269.4), a block at a time, so a large day of logs is
 * never loaded into memory. Each line comes with the byte offset where it starts, so a page can
 * go on from there (`$before`).
 */
final class ReverseLines
{
    private const BLOCK = 65536;

    /**
     * @param  int|null  $before  only the lines that start before this offset, which must be a line's
     *                            start (null: the whole file)
     * @return Generator<int, string> offset => line, newest first, without its line break; empty lines skipped
     */
    public static function read(string $path, ?int $before = null, int $block = self::BLOCK): Generator
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return;
        }
        try {
            $size = (int) (fstat($handle)['size'] ?? 0);
            $position = $before === null ? $size : max(0, min($before, $size));
            // The bytes read that belong to a line starting before $position.
            $head = '';
            while ($position > 0) {
                $length = min($block, $position);
                $position -= $length;
                fseek($handle, $position);
                $lines = explode("\n", (string) fread($handle, $length).$head);
                $head = (string) array_shift($lines);
                $offset = $position + strlen($head) + 1;
                $starts = [];
                foreach ($lines as $i => $line) {
                    $starts[$i] = $offset;
                    $offset += strlen($line) + 1;
                }
                for ($i = count($lines) - 1; $i >= 0; $i--) {
                    $line = rtrim($lines[$i], "\r");
                    if ($line !== '') {
                        yield $starts[$i] => $line;
                    }
                }
            }
            $line = rtrim($head, "\r");
            if ($line !== '') {
                yield 0 => $line;
            }
        } finally {
            fclose($handle);
        }
    }
}
