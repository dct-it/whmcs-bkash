<?php

declare(strict_types=1);

namespace WHMCS\Database;

/**
 * In-memory stand-in for WHMCS's Capsule, for unit-check.php only.
 *
 * Knows just the calls the services under test make. Joins are ignored: seed
 * the joined column on the main row instead.
 */
final class Capsule
{
    /** @var array<string,array<int,array<string,mixed>>> */
    public static array $rows = [];

    private array $wheres = [];
    private bool $descending = false;

    private function __construct(private readonly string $table)
    {
    }

    public static function table(string $table): self
    {
        return new self($table);
    }

    public static function raw(string $expression): string
    {
        return $expression;
    }

    public function join(mixed ...$ignored): self
    {
        return $this;
    }

    public function where(string $column, mixed $value): self
    {
        $this->wheres[self::column($column)] = $value;

        return $this;
    }

    public function orderBy(string $column, string $direction = 'asc'): self
    {
        $this->descending = $direction === 'desc';

        return $this;
    }

    public function insertGetId(array $row): int
    {
        $id = count(self::$rows[$this->table] ?? []) + 1;

        self::$rows[$this->table][$id] = $row + ['id' => $id, 'customer_msisdn' => null];

        return $id;
    }

    public function insert(array $row): bool
    {
        return $this->insertGetId($row) > 0;
    }

    public function update(array $values): int
    {
        $matches = $this->matches();

        foreach (array_keys($matches) as $id) {
            self::$rows[$this->table][$id] = $values + self::$rows[$this->table][$id];
        }

        return count($matches);
    }

    public function delete(): int
    {
        $matches = $this->matches();

        self::$rows[$this->table] = array_diff_key(self::$rows[$this->table] ?? [], $matches);

        return count($matches);
    }

    public function first(mixed $columns = null): ?object
    {
        return $this->all()[0] ?? null;
    }

    public function value(string $column): mixed
    {
        return $this->first()?->{self::column($column)} ?? null;
    }

    public function exists(): bool
    {
        return $this->matches() !== [];
    }

    public function sum(mixed $expression): float
    {
        return 0.0;
    }

    public function get(): self
    {
        return $this;
    }

    /** @return array<int,object> */
    public function all(): array
    {
        $rows = array_map(static fn (array $row): object => (object) $row, array_values($this->matches()));

        return $this->descending ? array_reverse($rows) : $rows;
    }

    private function matches(): array
    {
        return array_filter(self::$rows[$this->table] ?? [], function (array $row): bool {
            foreach ($this->wheres as $column => $value) {
                if (($row[$column] ?? null) != $value) {
                    return false;
                }
            }

            return true;
        });
    }

    private static function column(string $name): string
    {
        return substr((string) strrchr('.' . $name, '.'), 1);
    }
}
