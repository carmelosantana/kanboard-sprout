<?php
namespace Kanboard\Plugin\Sprout\Test;

use PDOStatement;

/**
 * A statement class that runs a callback once, just before the first statement whose SQL starts with a prefix (or,
 * when the prefix is a /regex/, matches it) executes. Tests use it to land a second request's write between Sprout's
 * check and its own write. It also counts executed statements, for query-count tests.
 */
final class RaceStatement extends PDOStatement
{
    /** @var null|array{0:string,1:callable} */
    public static ?array $next = null;
    public static int $executed = 0;

    protected function __construct() {}

    public function execute(?array $params = null): bool
    {
        self::$executed++;
        if (self::$next !== null && self::matches(self::$next[0], ltrim($this->queryString))) {
            [, $other] = self::$next;
            self::$next = null;
            $other();
        }
        return parent::execute($params);
    }

    private static function matches(string $prefix, string $sql): bool
    {
        return $prefix[0] === '/' ? preg_match($prefix, $sql) === 1 : stripos($sql, $prefix) === 0;
    }
}
