<?php

declare(strict_types=1);

namespace Hypervel\Ai\Gateway\Concerns;

use Hypervel\Support\Str;

use function array_map;
use function array_pop;
use function array_unique;
use function end;
use function is_array;
use function json_decode;
use function ltrim;
use function preg_match;
use function preg_match_all;
use function preg_replace_callback;
use function rtrim;
use function strlen;
use function strncasecmp;
use function substr;
use function trim;

trait DecodesStructuredOutput
{
    /**
     * Decode a structured output payload, tolerating markdown code fences.
     *
     * @return array<array-key, mixed>
     */
    protected function decodeStructuredOutput(?string $text): array
    {
        $trimmed = trim((string) $text);

        if ($trimmed === '') {
            return [];
        }

        $decoded = json_decode($trimmed, true);

        if (! is_array($decoded)) {
            $decoded = json_decode($this->extractJsonCodeFence($trimmed) ?? '', true);
        }

        if (! is_array($decoded)) {
            $decoded = json_decode($this->escapeQuotesInObjectKeys($this->extractJsonCodeFence($trimmed) ?? $trimmed), true);
        }

        if (! is_array($decoded)) {
            $decoded = $this->decodeUnpairedFence($trimmed);
        }

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Decode a payload whose code fence lost some of its backticks, as a whole or up to its first or last stray run.
     *
     * @return null|array<array-key, mixed>
     */
    private function decodeUnpairedFence(string $text): ?array
    {
        $unfenced = ltrim($text, '`');

        if ($unfenced !== $text && strncasecmp($unfenced, 'json', 4) === 0) {
            $unfenced = substr($unfenced, 4);
        }

        $candidates = [$unfenced, Str::before($unfenced, '``'), Str::beforeLast($unfenced, '``')];

        // Unlike upstream, each candidate also drops its trailing backticks, so a closing fence with a single
        // backtick, or with more backticks than the opening one, does not leave one behind.
        foreach (array_unique(array_map(fn (string $candidate): string => rtrim($candidate, '`'), $candidates)) as $candidate) {
            if (is_array($decoded = json_decode($candidate, true))) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * Escape unescaped double quotes in object keys, where only a quote followed by a colon closes the key.
     */
    private function escapeQuotesInObjectKeys(string $json): string
    {
        $result = '';
        $containers = [];
        $offset = 0;

        while (preg_match('/\G([^"]*)"/', $json, $match, offset: $offset) === 1) {
            $structure = $match[1];

            preg_match_all('/[{}\[\]]/', $structure, $brackets);

            foreach ($brackets[0] as $bracket) {
                if ($bracket === '{' || $bracket === '[') {
                    $containers[] = $bracket;
                } else {
                    array_pop($containers);
                }
            }

            $isKey = end($containers) === '{' && preg_match('/[{,]\s*$/', $structure) === 1;

            $pattern = $isKey
                ? '/\G"((?:\\\.|[^\\\])*?)"(?=\s*:)/s'
                : '/\G"((?:\\\.|[^"\\\])*)"/s';

            if (preg_match($pattern, $json, $string, offset: $offset + strlen($structure)) !== 1) {
                break;
            }

            $contents = $isKey
                ? preg_replace_callback('/\\\.|"/s', fn (array $token): string => $token[0] === '"' ? '\"' : $token[0], $string[1])
                : $string[1];

            $result .= $structure . '"' . $contents . '"';
            $offset += strlen($structure) + strlen($string[0]);
        }

        return $result . substr($json, $offset);
    }

    /**
     * Extract the contents of a markdown code fence from the payload, if present.
     */
    private function extractJsonCodeFence(string $text): ?string
    {
        if (preg_match('/```(?:json)?\s*(.*?)\s*```/si', $text, $matches) === 1) {
            return trim($matches[1]);
        }

        return null;
    }
}
