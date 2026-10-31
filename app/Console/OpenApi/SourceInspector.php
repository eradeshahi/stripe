<?php

namespace App\Console\OpenApi;

use PhpToken;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * Reads what a controller action reveals statically: its own body plus the `$this->...()` helpers it calls.
 * Only literal arrays and class constants are trusted; anything computed is left to resources/openapi.
 */
final class SourceInspector
{
    private const RULES = [
        'accepted', 'alpha', 'alpha_dash', 'alpha_num', 'array', 'between', 'boolean', 'bail', 'date', 'decimal', 'digits',
        'digits_between', 'email', 'filled', 'in', 'integer', 'list', 'max', 'min', 'nullable', 'numeric', 'present', 'prohibited', 'regex',
        'required', 'required_with', 'required_without', 'required_if', 'size', 'sometimes', 'string', 'url', 'uuid',
    ];

    private ReflectionClass $class;

    private string $source;

    public function __construct(string $class, private readonly string $method)
    {
        $this->class = new ReflectionClass($class);
        $this->source = $this->collect($method, []);
    }

    public function returnType(): ?string
    {
        $type = $this->class->getMethod($this->method)->getReturnType();

        return $type instanceof ReflectionNamedType && ! $type->isBuiltin() ? $type->getName() : null;
    }

    public function paginates(): bool
    {
        return str_contains($this->source, 'Page::of(');
    }

    public function returnsList(): bool
    {
        return $this->paginates() || str_contains($this->source, "'object' => 'list'");
    }

    public function searches(): bool
    {
        return str_contains($this->source, "'object' => 'search_result'") || str_contains($this->source, 'Search::result(');
    }

    /** The `object` of a `{id, object, deleted: true}` response, when the action returns one. */
    public function deletedObject(): ?string
    {
        return preg_match("~'object' => '([\w.]+)', 'deleted' => true~", $this->source, $m) ? $m[1] : null;
    }

    /** @return list<string> short class names of the API resources the action builds */
    public function resources(): array
    {
        preg_match_all('~\b([A-Z]\w*Resource)\b(?=::class|::make|::collection|\))~', $this->source, $m);
        preg_match_all('~new ([A-Z]\w*Resource)\(~', $this->source, $n);

        return array_values(array_unique([...$m[1], ...$n[1]]));
    }

    /** @return array{paths: list<string>, list: bool}|null */
    public function expand(): ?array
    {
        if (! preg_match('~Expand::parse\(\$request,\s*(\[[^\]]*\]|self::\w+)\s*(,\s*list:\s*true)?\)~', $this->source, $m)) {
            return null;
        }

        return ['paths' => $this->listValues($m[1]) ?? [], 'list' => isset($m[2])];
    }

    /** @return list<string> */
    public function filters(): array
    {
        preg_match_all('~Page::filter\(\$request,\s*\'([\w\[\].]+)\'\)~', $this->source, $m);

        return array_values(array_unique($m[1]));
    }

    /** @return list<string>|null top-level parameters accepted by rejectUnknown(), when given as literals or constants */
    public function allowed(): ?array
    {
        $list = '(\[(?:[^\[\]]|\[[^\]]*\])*\]|self::\w+)';

        if (preg_match('~rejectUnknown\(\$request,\s*array_diff\('.$list.',\s*'.$list.'\)~', $this->source, $m)) {
            return array_values(array_diff($this->listValues($m[1]) ?? [], $this->listValues($m[2]) ?? []));
        }

        if (preg_match('~rejectUnknown\(\$request,\s*'.$list.'~', $this->source, $m)) {
            return $this->listValues($m[1]);
        }

        return null;
    }

    /**
     * Validation rules written as `'key' => [...rules]`, keyed by the literal key.
     *
     * @return array<string, array{rules: list<string>, in: list<string>, metadata: bool, limits: array<string, list<int|float>>}>
     */
    public function rules(): array
    {
        $tokens = PhpToken::tokenize('<?php '.$this->source);
        $count = count($tokens);
        $rules = [];

        for ($i = 0; $i < $count; $i++) {
            if (! $tokens[$i]->is(T_CONSTANT_ENCAPSED_STRING) || ! $this->isKeyPosition($tokens, $i)) {
                continue;
            }

            $arrow = $this->next($tokens, $i);
            $open = $arrow === null ? null : $this->next($tokens, $arrow);

            if ($arrow === null || ! $tokens[$arrow]->is(T_DOUBLE_ARROW) || $open === null || $tokens[$open]->text !== '[') {
                continue;
            }

            [$parsed, $end] = $this->ruleList($tokens, $open);

            if ($parsed !== null) {
                $rules[$this->literal($tokens[$i]->text)] = $parsed;
                $i = $end;
            }
        }

        return $rules;
    }

    /** @return list<string> top-level keys of the array a resource's toArray() returns */
    public static function resourceKeys(string $class): array
    {
        $method = new ReflectionMethod($class, 'toArray');
        $tokens = PhpToken::tokenize('<?php '.self::slice($method));
        $keys = [];
        $depth = 0;

        foreach ($tokens as $i => $token) {
            $depth += match ($token->text) {
                '[', '(', '{' => 1, ']', ')', '}' => -1, default => 0
            };

            if ($depth === 2 && $token->is(T_CONSTANT_ENCAPSED_STRING) && ($tokens[$i + 1]->text ?? '') !== ']') {
                $j = $i + 1;
                while (isset($tokens[$j]) && $tokens[$j]->is(T_WHITESPACE)) {
                    $j++;
                }

                if (isset($tokens[$j]) && $tokens[$j]->is(T_DOUBLE_ARROW)) {
                    $keys[] = trim($token->text, '\'"');
                }
            }
        }

        return array_values(array_unique($keys));
    }

    private function collect(string $method, array $seen): string
    {
        if (in_array($method, $seen, true) || ! $this->class->hasMethod($method)) {
            return '';
        }

        $source = self::slice($this->class->getMethod($method));
        $seen[] = $method;

        preg_match_all('~\$this->(\w+)\(~', $source, $m);

        foreach (array_unique($m[1]) as $called) {
            $source .= "\n".$this->collect($called, $seen);
            $seen[] = $called;
        }

        return $source;
    }

    private static function slice(ReflectionMethod $method): string
    {
        $lines = file($method->getFileName());

        return implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
    }

    /** @return list<string>|null */
    private function listValues(string $expression): ?array
    {
        if (preg_match('~^self::(\w+)$~', $expression, $m)) {
            $value = $this->class->getConstant($m[1]);

            return is_array($value) ? array_values(array_filter($value, 'is_string')) : null;
        }

        $values = [];
        preg_match_all('~\.\.\.self::(\w+)|\'([^\']*)\'~', $expression, $m, PREG_SET_ORDER);

        foreach ($m as $match) {
            if ($match[1] !== '') {
                $constant = $this->class->getConstant($match[1]);
                array_push($values, ...(is_array($constant) ? $constant : []));
            } else {
                $values[] = $match[2];
            }
        }

        return $values;
    }

    /** @return array{0: array{rules: list<string>, in: list<string>, metadata: bool, limits: array<string, list<int|float>>}|null, 1: int} */
    private function ruleList(array $tokens, int $open): array
    {
        $depth = 0;
        $rules = [];
        $in = [];
        $metadata = false;

        for ($i = $open; $i < count($tokens); $i++) {
            $text = $tokens[$i]->text;
            $depth += match ($text) {
                '[', '(', '{' => 1, ']', ')', '}' => -1, default => 0
            };

            if ($depth === 0) {
                break;
            }

            if ($depth === 1 && $tokens[$i]->is(T_CONSTANT_ENCAPSED_STRING)) {
                $rules[] = $this->literal($text);
            } elseif ($text === 'in' && ($tokens[$i - 2]->text ?? '') === 'Rule' && preg_match_all("~'([^']*)'~", $this->until($tokens, $i, ')'), $m)) {
                $in = $m[1];
            } elseif ($text === 'Metadata' && ($tokens[$i - 2]->text ?? '') === 'new') {
                $metadata = true;
            }
        }

        $names = array_map(fn (string $rule) => explode(':', $rule)[0], $rules);

        if (! $metadata && $in === [] && array_intersect($names, self::RULES) === []) {
            return [null, $i];
        }

        $limits = [];

        foreach ($rules as $rule) {
            if (str_starts_with($rule, 'in:')) {
                $in = explode(',', substr($rule, 3));
            }

            [$name, $arguments] = explode(':', $rule, 2) + [1 => ''];
            $arguments = explode(',', $arguments);

            if (in_array($name, ['min', 'max', 'size', 'between', 'digits_between'], true) && array_filter($arguments, 'is_numeric') === $arguments) {
                $limits[$name] = array_map(fn (string $value) => $value + 0, $arguments);
            }
        }

        return [['rules' => $names, 'in' => $in, 'metadata' => $metadata, 'limits' => $limits], $i];
    }

    private function until(array $tokens, int $from, string $stop): string
    {
        $text = '';

        for ($i = $from; $i < count($tokens) && $tokens[$i]->text !== $stop; $i++) {
            $text .= $tokens[$i]->text;
        }

        return $text;
    }

    private function isKeyPosition(array $tokens, int $i): bool
    {
        for ($j = $i - 1; $j >= 0 && $tokens[$j]->is(T_WHITESPACE); $j--);

        return $j >= 0 && in_array($tokens[$j]->text, ['[', ','], true);
    }

    private function next(array $tokens, int $i): ?int
    {
        for ($j = $i + 1; $j < count($tokens) && $tokens[$j]->is([T_WHITESPACE, T_COMMENT]); $j++);

        return $j < count($tokens) ? $j : null;
    }

    private function literal(string $text): string
    {
        return stripcslashes(substr($text, 1, -1));
    }
}
