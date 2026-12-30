<?php

declare(strict_types=1);

/**
 * LAG membership must be read the way LibreNMS stores it in `ports_stack`:
 * high_port_id = member (stack child), low_port_id = aggregate (stack parent).
 * See Port::stackChildren() and LibreNMS\Modules\PortsStack::mapLagMembers().
 */

namespace App\Models {
    final class FakeQuery
    {
        /** @param list<object> $rows */
        public function __construct(private array $rows) {}
        public function hasAccess(mixed $user): self { return $this; }
        public function where(string $col, mixed $value): self
        {
            return new self(array_values(array_filter($this->rows, static fn (object $r): bool => $r->{$col} == $value)));
        }
        /** @param list<mixed> $values */
        public function whereIn(string $col, array $values): self
        {
            return new self(array_values(array_filter($this->rows, static fn (object $r): bool => in_array($r->{$col}, $values))));
        }
        public function limit(int $n): self { return new self(array_slice($this->rows, 0, $n)); }
        /** @param list<string> $cols */
        public function get(array $cols = []): FakeCollection { return new FakeCollection($this->rows); }
    }

    /** @implements \IteratorAggregate<int,mixed> */
    final class FakeCollection implements \IteratorAggregate
    {
        /** @param list<mixed> $items */
        public function __construct(private array $items) {}
        public function getIterator(): \ArrayIterator { return new \ArrayIterator($this->items); }
        public function count(): int { return count($this->items); }
        public function pluck(string $col): self { return new self(array_map(static fn (object $r): mixed => $r->{$col}, $this->items)); }
        public function filter(callable $fn): self { return new self(array_values(array_filter($this->items, $fn))); }
        public function unique(): self { return new self(array_values(array_unique($this->items))); }
        public function values(): self { return $this; }
        /** @return list<mixed> */
        public function all(): array { return $this->items; }
    }

    final class PortStack
    {
        /** @var list<object> */
        public static array $rows = [];
        public static function query(): FakeQuery { return new FakeQuery(self::$rows); }
    }

    final class Port
    {
        /** @var list<object> */
        public static array $rows = [];
        public static function query(): FakeQuery { return new FakeQuery(self::$rows); }
    }
}

namespace Illuminate\Support\Facades {
    final class Log
    {
        /** @param array<string,mixed> $context */
        public static function warning(string $message, array $context = []): void
        {
            throw new \RuntimeException($message.' '.json_encode($context));
        }
    }
}

namespace {
    use App\Models\Port;
    use App\Models\PortStack;
    use LibreNMS\Plugins\AkvoradoFlow\Services\LagMembers;

    function auth(): object
    {
        return new class { public function user(): ?object { return null; } };
    }

    require __DIR__.'/../src/Services/LagMembers.php';

    $failed = 0;
    $check = static function (bool $ok, string $label) use (&$failed): void {
        echo ($ok ? 'PASS ' : 'FAIL ').$label."\n";
        $failed += $ok ? 0 : 1;
    };
    $port = static fn (int $id, int $index, string $name, string $type): object => (object) [
        'port_id' => $id, 'device_id' => 42, 'ifIndex' => $index, 'ifName' => $name, 'ifType' => $type,
        'ifDescr' => '', 'ifAlias' => '', 'deleted' => 0,
    ];
    $stack = static fn (int $member, int $aggregate, string $status = 'active'): object => (object) [
        'device_id' => 42, 'high_port_id' => $member, 'low_port_id' => $aggregate, 'ifStackStatus' => $status,
    ];

    $lag3 = $port(503, 40000003, '0/3', 'ieee8023adLag');
    $lag4 = $port(504, 40000004, '0/4', 'ieee8023adLag');
    $lag20 = $port(520, 40000020, '0/20', 'ieee8023adLag');
    $vlan = $port(600, 100, 'vlan 100', 'l2vlan');
    $member = $port(23, 1023, '1/1/23', 'ethernetCsmacd');
    Port::$rows = [
        $lag3, $lag4, $lag20, $vlan, $member,
        $port(223, 101023, '2/1/23', 'ethernetCsmacd'),
        $port(24, 1024, '1/1/24', 'ethernetCsmacd'),
        $port(224, 101024, '2/1/24', 'ethernetCsmacd'),
    ];
    PortStack::$rows = [
        $stack(23, 504), $stack(223, 504),
        $stack(24, 503), $stack(224, 503),
        $stack(504, 600), // VLAN interface on top of LAG 4: LAG 4 is the child here
    ];

    $names = static fn (object $p): array => array_column(LagMembers::forPort($p), 'ifName');
    $check($names($lag4) === ['1/1/23', '2/1/23'], 'forPort finds the members of LAG 4');
    $check($names($lag3) === ['1/1/24', '2/1/24'], 'forPort finds the members of LAG 3');
    $check($names($member) === [], 'a member port has no members of its own');
    $check($names($vlan) === [], 'a VLAN interface on top of a LAG is not an aggregate');
    $check($names($lag20) === [], 'a LAG without stored membership stays unknown');

    $map = LagMembers::forDevice((object) ['device_id' => 42], Port::$rows);
    $check(($map['1/1/23']['lagLabel'] ?? '') === 'LAG 4' && ($map['2/1/23']['lagLabel'] ?? '') === 'LAG 4', 'both members map to LAG 4');
    $check(($map['0/4']['isLag'] ?? false) === true && ($map['1/1/23']['isLag'] ?? true) === false, 'the aggregate and its members are told apart');
    $check(($map['1/1/24']['lagLabel'] ?? '') === 'LAG 3', 'a second LAG is kept separate');
    $check(! isset($map['vlan 100']) && ! isset($map['0/20']), 'VLAN interface and unknown LAG are not mapped');

    PortStack::$rows = [$stack(23, 504), $stack(223, 504, 'notInService')];
    $check($names($lag4) === ['1/1/23'], 'a member that dropped out is ignored');

    echo $failed === 0 ? "All v0.36.1 LAG direction tests passed.\n" : "{$failed} failed.\n";
    exit($failed === 0 ? 0 : 1);
}
