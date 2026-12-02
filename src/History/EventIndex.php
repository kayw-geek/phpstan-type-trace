<?php

declare(strict_types=1);

namespace Kayw\PhpstanTypeTrace\History;

use Kayw\PhpstanTypeTrace\Collector\ArrayWriteCollector;
use Kayw\PhpstanTypeTrace\Collector\AssignCollector;
use Kayw\PhpstanTypeTrace\Collector\CallResultCollector;
use Kayw\PhpstanTypeTrace\Collector\AssignOpCollector;
use Kayw\PhpstanTypeTrace\Collector\AssignRefCollector;
use Kayw\PhpstanTypeTrace\Collector\AssignVarTagCollector;
use Kayw\PhpstanTypeTrace\Collector\ForeachCollector;
use Kayw\PhpstanTypeTrace\Collector\NarrowingCollector;
use Kayw\PhpstanTypeTrace\Collector\ParamInArrowFunctionCollector;
use Kayw\PhpstanTypeTrace\Collector\ParamInClosureCollector;
use Kayw\PhpstanTypeTrace\Collector\ParamInFunctionCollector;
use Kayw\PhpstanTypeTrace\Collector\ParamInMethodCollector;
use Kayw\PhpstanTypeTrace\Collector\PropertyFetchCollector;
use Kayw\PhpstanTypeTrace\Collector\StaticPropertyFetchCollector;
use Kayw\PhpstanTypeTrace\Collector\TernaryNarrowingCollector;
use Kayw\PhpstanTypeTrace\Collector\VarReadCollector;
use Kayw\PhpstanTypeTrace\Collector\VarTagCollector;
use PhpParser\Node;
use PHPStan\Collectors\Collector;

/**
 * Joins the collectors' raw data into per-variable chains. Shared by the
 * `traceType()` rule (fed by CollectedDataNode) and the CLI's error formatter
 * (fed by AnalysisResult::getCollectedData()), which see the same data shape.
 *
 * @phpstan-type Event array{line:int,pos?:int,functionKey:string,path:string,type:string,origin:string,reason?:string,via?:list<string>,decl?:string}
 * @phpstan-type ChainEvent array{line:int,pos?:int,type:string,origin:string,reason?:string,via?:list<string>,decl?:string}
 * @phpstan-type Chain array{file:string,functionKey:string,path:string,chain:list<ChainEvent>,eventLines:list<int>}
 */
final class EventIndex
{
    /** @var list<class-string<Collector<Node, mixed>>> */
    private const EVENT_COLLECTORS = [
        ParamInFunctionCollector::class,
        ParamInMethodCollector::class,
        ParamInClosureCollector::class,
        ParamInArrowFunctionCollector::class,
        VarReadCollector::class,
        PropertyFetchCollector::class,
        StaticPropertyFetchCollector::class,
        CallResultCollector::class,
        AssignCollector::class,
        AssignOpCollector::class,
        AssignRefCollector::class,
        ArrayWriteCollector::class,
        ForeachCollector::class,
        VarTagCollector::class,
        AssignVarTagCollector::class,
        NarrowingCollector::class,
        TernaryNarrowingCollector::class,
    ];

    /** @var list<class-string> Collectors that emit a list of events per node visit. */
    private const LIST_EMITTING_COLLECTORS = [
        ParamInFunctionCollector::class,
        ParamInMethodCollector::class,
        ParamInClosureCollector::class,
        ParamInArrowFunctionCollector::class,
        ForeachCollector::class,
        NarrowingCollector::class,
        TernaryNarrowingCollector::class,
    ];

    public static function emitsLists(string $collectorClass): bool
    {
        return in_array($collectorClass, self::LIST_EMITTING_COLLECTORS, true);
    }

    /**
     * @param callable(class-string<Collector<Node, mixed>>): array<string, list<mixed>> $collected file => data items, per collector class
     * @return array<string, list<Event>>
     */
    public static function eventsByFile(callable $collected): array
    {
        $eventsByFile = [];
        foreach (self::EVENT_COLLECTORS as $collectorClass) {
            $emitsLists = in_array($collectorClass, self::LIST_EMITTING_COLLECTORS, true);
            foreach ($collected($collectorClass) as $file => $items) {
                foreach ($items as $item) {
                    /** @var list<Event> $events */
                    $events = $emitsLists ? $item : [$item];
                    foreach ($events as $event) {
                        $eventsByFile[$file][] = $event;
                    }
                }
            }
        }
        return $eventsByFile;
    }

    /**
     * One chain per (file, function, variable path).
     *
     * @param array<string, list<Event>> $eventsByFile
     * @return list<Chain>
     */
    public static function chains(array $eventsByFile, ChainBuilder $chainBuilder): array
    {
        $chains = [];
        foreach ($eventsByFile as $file => $events) {
            $byKey = [];
            foreach ($events as $event) {
                $byKey[$event['functionKey'] . "\0" . $event['path']][] = $event;
            }
            foreach ($byKey as $keyEvents) {
                $chain = $chainBuilder->build($keyEvents);
                if ($chain === []) {
                    continue;
                }
                $eventLines = array_values(array_unique(array_map(static fn (array $e): int => $e['line'], $keyEvents)));
                sort($eventLines);
                $chains[] = [
                    'file' => $file,
                    'functionKey' => $keyEvents[0]['functionKey'],
                    'path' => $keyEvents[0]['path'],
                    'chain' => $chain,
                    'eventLines' => $eventLines,
                ];
            }
        }
        return $chains;
    }
}
