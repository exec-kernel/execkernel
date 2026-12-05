<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Importer\FlowDsl;

use ExecKernel\Exception\ImporterParseException;

/** Tokenizes the canonical graph DSL. No grammar or graph semantics here. */
final class FlowDslLexer
{
    /** @return list<array{kind:string,value:string,offset:int,end:int,line:int,column:int}> */
    public function tokenize(string $source): array
    {
        $tokens = [];
        $offset = 0;
        $line = 1;
        $column = 1;
        $length = strlen($source);
        while ($offset < $length) {
            $kind = 'symbol';
            $value = '';
            $startLine = $line;
            $startColumn = $column;
            if (preg_match('~\G(?:\s+|//[^\r\n]*|/\*[\s\S]*?\*/)~', $source, $match, 0, $offset) === 1) {
                $raw = $match[0];
                $kind = 'skip';
            } elseif ($source[$offset] === '"') {
                if (preg_match('~\G"(?:[^"\\\\\x00-\x1f]|\\\\.)*"~s', $source, $match, 0, $offset) !== 1) {
                    $this->fail($line, $column, 'unterminated_string');
                }
                $raw = $match[0];
                try {
                    $value = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    $this->fail($line, $column, 'invalid_string_escape');
                }
                $kind = 'string';
            } elseif (preg_match('~\G(?:->|==|!=|>=|<=|[{}\[\],:;=<>])~', $source, $match, 0, $offset) === 1) {
                $raw = $value = $match[0];
            } elseif (preg_match('~\G(?:(?!->|//|/\*)[^\s{}\[\],:;=<>"!])+~', $source, $match, 0, $offset) === 1) {
                $raw = $value = $match[0];
                $kind = 'atom';
            } else {
                $this->fail($line, $column, 'invalid_token');
            }

            $end = $offset + strlen($raw);
            if ($kind !== 'skip') {
                $tokens[] = [
                    'kind' => $kind, 'value' => $value, 'offset' => $offset, 'end' => $end,
                    'line' => $startLine, 'column' => $startColumn,
                ];
            }
            $newlines = substr_count($raw, "\n");
            if ($newlines > 0) {
                $line += $newlines;
                $column = strlen($raw) - (int) strrpos($raw, "\n");
            } else {
                $column += strlen($raw);
            }
            $offset = $end;
        }
        $tokens[] = ['kind' => 'eof', 'value' => '', 'offset' => $length, 'end' => $length, 'line' => $line, 'column' => $column];

        return $tokens;
    }

    private function fail(int $line, int $column, string $reason): never
    {
        throw new ImporterParseException(['format' => 'flowdsl', 'reason' => $reason, 'line' => $line, 'column' => $column]);
    }
}
