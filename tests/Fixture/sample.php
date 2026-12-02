<?php

declare(strict_types=1);

namespace Kayw\PhpstanTypeTrace\Tests\Fixture;

function lookup(?string $name): string
{
    $name ??= 'guest';
    if ($name === '') {
        $name = null;
    }
    traceType($name, 'before strtolower');
    return strtolower($name ?? '');
}

function widening(): void
{
    $x = 1;
    if (rand() > 0.5) {
        $x = 'two';
    }
    traceType($x);
}

/** @param array<string, ?int> $counts */
function loop(array $counts): void
{
    foreach ($counts as $name => $count) {
        traceType($count);
    }
}

function varTag(): void
{
    /** @var int|null $a */
    $a = json_decode('1');
    /** @var string $b */
    $b = json_decode('"b"');
    /** @var int $a */
    traceType($a);
    traceType($b);
}

final class Box
{
    public function item(): ?\DateTimeImmutable
    {
        return rand() > 0 ? new \DateTimeImmutable() : null;
    }
}

function callResult(Box $box): int
{
    return $box->item()->getTimestamp();
}
