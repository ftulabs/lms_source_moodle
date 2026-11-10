<?php
namespace local_moopsext\local;

/**
 * Tiny, safe formula language for grade-sheet components (no eval). Pure: grade lookup is
 * injected, so it is unit-testable without Moodle.
 *
 *   number | [Item name] | [Quiz *] (wildcard -> list) | f(args) | a + b - c * d / e | ( ... )
 *   functions: avg(list)    mean, missing counts as 0
 *              avgdone(list) mean of the items the student has a grade in
 *              count(list)  number of items with a grade (e.g. quizzes attempted)
 *              sum, min, max (lists or scalars), round(x[, digits])
 * Item values are on a 0..10 scale. A missing single item is 0 and is reported as missing.
 */
class grade_formula {

    private array $tokens = [];
    private int $pos = 0;
    /** @var callable(string): array list of [name => ?float] matching a pattern */
    private $lookup;
    public array $missing = [];
    public array $used = [];

    public function __construct(callable $lookup) {
        $this->lookup = $lookup;
    }

    public static function tokenize(string $src): array {
        $tokens = [];
        $re = '/\s*(?:(\d+(?:[.,]\d+)?)|(\[[^\]]+\])|([A-Za-z_]+)|([-+*\/(),]))/Au';
        $offset = 0;
        $src = trim($src);
        while ($offset < strlen($src)) {
            if (!preg_match($re, $src, $m, 0, $offset)) {
                throw new \InvalidArgumentException('Cannot read the formula near "' . substr($src, $offset, 20) . '"');
            }
            $offset += strlen($m[0]);
            if (($m[1] ?? '') !== '') {
                $tokens[] = ['num', (float)str_replace(',', '.', $m[1])];
            } else if (($m[2] ?? '') !== '') {
                $tokens[] = ['ref', trim(substr($m[2], 1, -1))];
            } else if (($m[3] ?? '') !== '') {
                $tokens[] = ['fn', strtolower($m[3])];
            } else {
                $tokens[] = ['op', $m[4]];
            }
        }
        return $tokens;
    }

    /** Evaluate for one student. Returns a float (not rounded). */
    public function evaluate(string $src): float {
        $this->tokens = self::tokenize($src);
        $this->pos = 0;
        if (!$this->tokens) {
            throw new \InvalidArgumentException('Empty formula');
        }
        $v = $this->scalar($this->expr());
        if ($this->pos < count($this->tokens)) {
            throw new \InvalidArgumentException('Unexpected "' . $this->tokens[$this->pos][1] . '" in formula');
        }
        return $v;
    }

    private function peek(): ?array {
        return $this->tokens[$this->pos] ?? null;
    }

    private function eat(string $op): bool {
        $t = $this->peek();
        if ($t && $t[0] === 'op' && $t[1] === $op) {
            $this->pos++;
            return true;
        }
        return false;
    }

    private function expr() {
        $v = $this->term();
        while (true) {
            if ($this->eat('+')) {
                $v = $this->scalar($v) + $this->scalar($this->term());
            } else if ($this->eat('-')) {
                $v = $this->scalar($v) - $this->scalar($this->term());
            } else {
                return $v;
            }
        }
    }

    private function term() {
        $v = $this->unary();
        while (true) {
            if ($this->eat('*')) {
                $v = $this->scalar($v) * $this->scalar($this->unary());
            } else if ($this->eat('/')) {
                $d = $this->scalar($this->unary());
                $v = $d == 0 ? 0.0 : $this->scalar($v) / $d;
            } else {
                return $v;
            }
        }
    }

    private function unary() {
        if ($this->eat('-')) {
            return -$this->scalar($this->unary());
        }
        return $this->atom();
    }

    private function atom() {
        $t = $this->peek();
        if (!$t) {
            throw new \InvalidArgumentException('Formula ends too early');
        }
        $this->pos++;
        if ($t[0] === 'num') {
            return $t[1];
        }
        if ($t[0] === 'ref') {
            $found = ($this->lookup)($t[1]);
            if (!$found) {
                throw new \InvalidArgumentException("No grade item matches [{$t[1]}]");
            }
            $this->used += array_fill_keys(array_keys($found), true);
            if (strpos($t[1], '*') !== false) {
                return ['list' => $found];
            }
            $v = reset($found);
            if ($v === null) {
                $this->missing[key($found)] = true;
            }
            return (float)$v;
        }
        if ($t[0] === 'op' && $t[1] === '(') {
            $v = $this->expr();
            if (!$this->eat(')')) {
                throw new \InvalidArgumentException('Missing ")"');
            }
            return $v;
        }
        if ($t[0] === 'fn') {
            if (!$this->eat('(')) {
                throw new \InvalidArgumentException("Expected \"(\" after {$t[1]}");
            }
            $args = [];
            if (!$this->eat(')')) {
                do {
                    $args[] = $this->expr();
                } while ($this->eat(','));
                if (!$this->eat(')')) {
                    throw new \InvalidArgumentException("Missing \")\" after {$t[1]}(...)");
                }
            }
            return $this->call($t[1], $args);
        }
        throw new \InvalidArgumentException('Unexpected "' . $t[1] . '"');
    }

    private function call(string $fn, array $args): float {
        $values = [];
        $tolerant = in_array($fn, ['avgdone', 'count'], true);
        foreach ($args as $a) {
            if (is_array($a)) {
                foreach ($a['list'] as $name => $v) {
                    $values[] = $v;
                    // Missing grades inside avg/sum/min/max count as 0: report them, so a wrong item
                    // mapping (e.g. nobody took "Midterm Real Test") can't pass silently.
                    if ($v === null && !$tolerant) {
                        $this->missing[$name] = true;
                    }
                }
            } else {
                $values[] = $a;
            }
        }
        $present = array_values(array_filter($values, fn($v) => $v !== null));
        $zeroed = array_map(fn($v) => (float)$v, $values);
        switch ($fn) {
            case 'avg':
                return $values ? array_sum($zeroed) / count($values) : 0.0;
            case 'avgdone':
                return $present ? array_sum($present) / count($present) : 0.0;
            case 'count':
                return (float)count($present);
            case 'sum':
                return array_sum($zeroed);
            case 'min':
                return $values ? min($zeroed) : 0.0;
            case 'max':
                return $values ? max($zeroed) : 0.0;
            case 'round':
                return round($zeroed[0] ?? 0.0, (int)($zeroed[1] ?? 1));
            default:
                throw new \InvalidArgumentException("Unknown function {$fn}(). Use avg, avgdone, count, sum, min, max, round.");
        }
    }

    private function scalar($v): float {
        if (is_array($v)) {
            throw new \InvalidArgumentException('A wildcard like [Quiz *] gives several items; wrap it in avg(), count(), sum(), min() or max().');
        }
        return (float)$v;
    }
}
