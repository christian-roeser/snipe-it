<?php

namespace App\Services;

use InvalidArgumentException;

final class PrintableTemplateRenderer
{
    /**
     * Render a printable template using conditionals and expressions.
     *
     * @param array<string, mixed> $context
     */
    public function render(string $template, array $context): string
    {
        $template = $this->renderConditionals($template, $context);
        return $this->renderExpressions($template, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function renderConditionals(string $template, array $context): string
    {
        $pattern = '/\{%\s*if\s+(.*?)\s*%\}/s';

        while (preg_match($pattern, $template, $match, PREG_OFFSET_CAPTURE)) {
            $openTagStart = $match[0][1];
            $openTagLength = strlen($match[0][0]);
            $condition = trim($match[1][0]);

            $block = $this->extractConditionalBlock($template, $openTagStart + $openTagLength, $condition);

            if ($block === null) {
                break;
            }

            $replacement = '';

            foreach ($block['branches'] as $branch) {
                if ($branch['condition'] === null || $this->evaluateTruthyExpression($branch['condition'], $context)) {
                    $replacement = $this->render($branch['content'], $context);
                    break;
                }
            }

            $template = substr($template, 0, $openTagStart).$replacement.substr($template, $block['end']);
        }

        return $template;
    }

    /**
     * Replace {{ expression }} placeholders with HTML-escaped evaluated values.
     *
     * The template HTML itself is trusted (admin-authored), but variable
     * values originate from user-controlled asset data and must be escaped
     * to prevent stored XSS.
     *
     * @param array<string, mixed> $context
     */
    private function renderExpressions(string $template, array $context): string
    {
        return preg_replace_callback('/\{\{\s*(.*?)\s*\}\}/s', function (array $matches) use ($context): string {
            try {
                $value = $this->evaluateExpression($matches[1], $context);
            } catch (InvalidArgumentException) {
                return '';
            }

            $stringValue = (is_scalar($value) || $value === null)
                ? (string) $value
                : ((json_encode($value) ?: ''));

            return htmlspecialchars($stringValue, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }, $template) ?? $template;
    }

    /**
     * @param array<string, mixed> $context
     * @return array{branches: array<int, array{condition: ?string, content: string}>, end: int}|null
     */
    private function extractConditionalBlock(string $template, int $cursor, string $firstCondition): ?array
    {
        $pattern = '/\{%\s*(?:(if)\s+(.*?)|(elseif)\s+(.*?)|(else)|(endif))\s*%\}/s';
        $depth = 1;
        $branches = [];
        $currentCondition = $firstCondition;
        $branchStart = $cursor;

        while (preg_match($pattern, $template, $match, PREG_OFFSET_CAPTURE, $cursor)) {
            $tagStart = $match[0][1];
            $tagLength = strlen($match[0][0]);
            $innerIfCondition = $match[2][0] ?? null;
            $innerElseIfCondition = $match[4][0] ?? null;
            $isElse = isset($match[5][0]) && $match[5][0] !== '';
            $isEndIf = isset($match[6][0]) && $match[6][0] !== '';

            if ($innerIfCondition !== null && $innerIfCondition !== '') {
                $depth++;
            } elseif ($isEndIf) {
                $depth--;

                if ($depth === 0) {
                    $branches[] = [
                        'condition' => $currentCondition,
                        'content' => substr($template, $branchStart, $tagStart - $branchStart),
                    ];

                    return [
                        'branches' => $branches,
                        'end' => $tagStart + $tagLength,
                    ];
                }
            } elseif ($depth === 1 && $isElse) {
                $branches[] = [
                    'condition' => $currentCondition,
                    'content' => substr($template, $branchStart, $tagStart - $branchStart),
                ];
                $currentCondition = null;
                $branchStart = $tagStart + $tagLength;
            } elseif ($depth === 1 && $innerElseIfCondition !== null && $innerElseIfCondition !== '') {
                $branches[] = [
                    'condition' => $currentCondition,
                    'content' => substr($template, $branchStart, $tagStart - $branchStart),
                ];
                $currentCondition = trim($innerElseIfCondition);
                $branchStart = $tagStart + $tagLength;
            }

            $cursor = $tagStart + $tagLength;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function evaluateTruthyExpression(string $expression, array $context): bool
    {
        try {
            return (bool) $this->evaluateExpression($expression, $context);
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /**
     * Safely evaluate a template expression without using eval().
     *
     * Uses a recursive descent parser with proper operator precedence.
     *
     * @param array<string, mixed> $context
     */
    private function evaluateExpression(string $expression, array $context): mixed
    {
        $expression = trim($expression);

        if ($expression === '') {
            return '';
        }

        $tokens = $this->tokenizeExpression($expression);
        $this->validateNoFunctionCalls($tokens);

        $pos = 0;
        $result = $this->parseNullCoalescing($tokens, $pos, $context);

        if ($pos < count($tokens)) {
            throw new InvalidArgumentException('Unexpected token in printable expression: '.$tokens[$pos]);
        }

        return $result;
    }

    /**
     * Ensure no function-call patterns (identifier followed by open paren) exist.
     *
     * @param array<int, string> $tokens
     */
    private function validateNoFunctionCalls(array $tokens): void
    {
        foreach ($tokens as $index => $token) {
            if ($this->isIdentifierToken($token)) {
                $next = $this->nextNonWhitespaceToken($tokens, $index + 1);

                if ($next === '(') {
                    throw new InvalidArgumentException('Function calls are not allowed in printable expressions.');
                }
            }
        }
    }

    // ------------------------------------------------------------------
    // Recursive descent parser – operator precedence (low → high):
    //   ??, ternary(?:), ||, &&, ==/!=/===/!==, </>/<=/>= , +/-, *///%,
    //   unary !/-, primary (literals, variables, parentheses)
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $context */
    private function parseNullCoalescing(array $tokens, int &$pos, array $context): mixed
    {
        $left = $this->parseTernary($tokens, $pos, $context);

        while ($pos < count($tokens) && $tokens[$pos] === '??') {
            $pos++;
            $right = $this->parseTernary($tokens, $pos, $context);
            $left = $left ?? $right;
        }

        return $left;
    }

    /** @param array<string, mixed> $context */
    private function parseTernary(array $tokens, int &$pos, array $context): mixed
    {
        $condition = $this->parseOr($tokens, $pos, $context);

        if ($pos < count($tokens) && $tokens[$pos] === '?') {
            $pos++;
            $trueValue = $this->parseNullCoalescing($tokens, $pos, $context);

            if ($pos >= count($tokens) || $tokens[$pos] !== ':') {
                throw new InvalidArgumentException('Expected ":" in ternary expression.');
            }
            $pos++;

            $falseValue = $this->parseNullCoalescing($tokens, $pos, $context);

            return $condition ? $trueValue : $falseValue;
        }

        return $condition;
    }

    /** @param array<string, mixed> $context */
    private function parseOr(array $tokens, int &$pos, array $context): mixed
    {
        $left = $this->parseAnd($tokens, $pos, $context);

        while ($pos < count($tokens) && $tokens[$pos] === '||') {
            $pos++;
            $right = $this->parseAnd($tokens, $pos, $context);
            $left = $left || $right;
        }

        return $left;
    }

    /** @param array<string, mixed> $context */
    private function parseAnd(array $tokens, int &$pos, array $context): mixed
    {
        $left = $this->parseEquality($tokens, $pos, $context);

        while ($pos < count($tokens) && $tokens[$pos] === '&&') {
            $pos++;
            $right = $this->parseEquality($tokens, $pos, $context);
            $left = $left && $right;
        }

        return $left;
    }

    /** @param array<string, mixed> $context */
    private function parseEquality(array $tokens, int &$pos, array $context): mixed
    {
        $left = $this->parseComparison($tokens, $pos, $context);

        while ($pos < count($tokens) && in_array($tokens[$pos], ['==', '!=', '===', '!=='], true)) {
            $op = $tokens[$pos];
            $pos++;
            $right = $this->parseComparison($tokens, $pos, $context);

            $left = match ($op) {
                '==' => $left == $right,
                '!=' => $left != $right,
                '===' => $left === $right,
                '!==' => $left !== $right,
            };
        }

        return $left;
    }

    /** @param array<string, mixed> $context */
    private function parseComparison(array $tokens, int &$pos, array $context): mixed
    {
        $left = $this->parseAdditive($tokens, $pos, $context);

        while ($pos < count($tokens) && in_array($tokens[$pos], ['<', '>', '<=', '>='], true)) {
            $op = $tokens[$pos];
            $pos++;
            $right = $this->parseAdditive($tokens, $pos, $context);

            $left = match ($op) {
                '<' => $left < $right,
                '>' => $left > $right,
                '<=' => $left <= $right,
                '>=' => $left >= $right,
            };
        }

        return $left;
    }

    /** @param array<string, mixed> $context */
    private function parseAdditive(array $tokens, int &$pos, array $context): mixed
    {
        $left = $this->parseMultiplicative($tokens, $pos, $context);

        while ($pos < count($tokens) && in_array($tokens[$pos], ['+', '-'], true)) {
            $op = $tokens[$pos];
            $pos++;
            $right = $this->parseMultiplicative($tokens, $pos, $context);

            $left = match ($op) {
                '+' => $left + $right,
                '-' => $left - $right,
            };
        }

        return $left;
    }

    /** @param array<string, mixed> $context */
    private function parseMultiplicative(array $tokens, int &$pos, array $context): mixed
    {
        $left = $this->parseUnary($tokens, $pos, $context);

        while ($pos < count($tokens) && in_array($tokens[$pos], ['*', '/', '%'], true)) {
            $op = $tokens[$pos];
            $pos++;
            $right = $this->parseUnary($tokens, $pos, $context);

            $left = match ($op) {
                '*' => $left * $right,
                '/' => $right != 0 ? $left / $right : 0,
                '%' => $right != 0 ? $left % $right : 0,
            };
        }

        return $left;
    }

    /** @param array<string, mixed> $context */
    private function parseUnary(array $tokens, int &$pos, array $context): mixed
    {
        if ($pos < count($tokens) && $tokens[$pos] === '!') {
            $pos++;

            return ! $this->parseUnary($tokens, $pos, $context);
        }

        if ($pos < count($tokens) && $tokens[$pos] === '-') {
            $pos++;

            return -$this->parseUnary($tokens, $pos, $context);
        }

        return $this->parsePrimary($tokens, $pos, $context);
    }

    /** @param array<string, mixed> $context */
    private function parsePrimary(array $tokens, int &$pos, array $context): mixed
    {
        if ($pos >= count($tokens)) {
            throw new InvalidArgumentException('Unexpected end of printable expression.');
        }

        $token = $tokens[$pos];

        // Parenthesized sub-expression
        if ($token === '(') {
            $pos++;
            $result = $this->parseNullCoalescing($tokens, $pos, $context);

            if ($pos >= count($tokens) || $tokens[$pos] !== ')') {
                throw new InvalidArgumentException('Missing closing parenthesis in printable expression.');
            }
            $pos++;

            return $result;
        }

        // Boolean / null literals
        if ($token === 'true') {
            $pos++;

            return true;
        }
        if ($token === 'false') {
            $pos++;

            return false;
        }
        if ($token === 'null') {
            $pos++;

            return null;
        }

        // Numeric literal
        if (is_numeric($token)) {
            $pos++;

            return str_contains($token, '.') ? (float) $token : (int) $token;
        }

        // String literal
        if ($this->isStringToken($token)) {
            $pos++;

            return stripslashes(substr($token, 1, -1));
        }

        // Variable identifier – resolve from context via dot-notation
        if ($this->isIdentifierToken($token)) {
            $pos++;

            return data_get($context, $token);
        }

        throw new InvalidArgumentException('Unexpected token in printable expression: '.$token);
    }

    // ------------------------------------------------------------------
    // Tokenizer & helpers
    // ------------------------------------------------------------------

    /**
     * @return array<int, string>
     */
    private function tokenizeExpression(string $expression): array
    {
        $pattern = '/\G\s*(' .
            '(?:"(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\')' .
            '|\?\?|===|!==|==|!=|>=|<=|&&|\|\|' .
            '|[!?:(),+\-*\/%<>]' .
            '|[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)*' .
            '|\d+(?:\.\d+)?' .
            ')/A';

        $tokens = [];
        $offset = 0;
        $length = strlen($expression);

        while ($offset < $length) {
            if (! preg_match($pattern, $expression, $match, 0, $offset)) {
                throw new InvalidArgumentException('Unsupported printable expression syntax near: '.substr($expression, $offset));
            }

            $token = $match[1];
            $tokens[] = $token;
            $offset += strlen($match[0]);
        }

        return $tokens;
    }

    /**
     * @param array<int, string> $tokens
     */
    private function nextNonWhitespaceToken(array $tokens, int $startIndex): ?string
    {
        for ($index = $startIndex; $index < count($tokens); $index++) {
            if ($tokens[$index] !== '') {
                return $tokens[$index];
            }
        }

        return null;
    }

    private function isLiteralToken(string $token): bool
    {
        return in_array($token, ['true', 'false', 'null'], true)
            || is_numeric($token)
            || $this->isStringToken($token);
    }

    private function isOperatorToken(string $token): bool
    {
        return in_array($token, ['??', '===', '!==', '==', '!=', '>=', '<=', '&&', '||', '!', '?', ':', '(', ')', ',', '+', '-', '*', '/', '%', '<', '>'], true);
    }

    private function isIdentifierToken(string $token): bool
    {
        return (bool) preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)*$/', $token);
    }

    private function isStringToken(string $token): bool
    {
        return strlen($token) >= 2
            && ((str_starts_with($token, '"') && str_ends_with($token, '"')) || (str_starts_with($token, '\'') && str_ends_with($token, '\'')));
    }
}
