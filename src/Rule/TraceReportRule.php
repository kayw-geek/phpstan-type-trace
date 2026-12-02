<?php

declare(strict_types=1);

namespace Kayw\PhpstanTypeTrace\Rule;

use Kayw\PhpstanTypeTrace\Collector\TraceCallCollector;
use Kayw\PhpstanTypeTrace\History\ChainBuilder;
use Kayw\PhpstanTypeTrace\History\EventIndex;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * @implements Rule<CollectedDataNode>
 */
final class TraceReportRule implements Rule
{
    public function __construct(private readonly ChainBuilder $chainBuilder) {}

    public function getNodeType(): string
    {
        return CollectedDataNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        /** @var array<string, list<array{line:int,functionKey:string,functionLabel:string,path:?string,argType:string,reason:?string}>> $traces */
        $traces = $node->get(TraceCallCollector::class);
        if ($traces === []) {
            return [];
        }

        $eventsByFile = EventIndex::eventsByFile(static fn (string $class): array => $node->get($class));

        $errors = [];
        foreach ($traces as $file => $fileTraces) {
            $fileEvents = $eventsByFile[$file] ?? [];
            foreach ($fileTraces as $trace) {
                $errors[] = $this->buildError($file, $trace, $fileEvents);
            }
        }
        return $errors;
    }

    /**
     * @param array{line:int,functionKey:string,functionLabel:string,path:?string,argType:string,reason:?string} $trace
     * @param list<array{line:int,pos?:int,functionKey:string,path:string,type:string,origin:string,reason?:string,via?:list<string>,decl?:string}> $fileEvents
     */
    private function buildError(string $file, array $trace, array $fileEvents): IdentifierRuleError
    {
        return RuleErrorBuilder::message($this->renderMessage($trace, $fileEvents))
            ->file($file)
            ->line($trace['line'])
            ->identifier('typeTrace.chain')
            ->nonIgnorable()
            ->build();
    }

    /**
     * @param array{line:int,functionKey:string,functionLabel:string,path:?string,argType:string,reason:?string} $trace
     * @param list<array{line:int,pos?:int,functionKey:string,path:string,type:string,origin:string,reason?:string,via?:list<string>,decl?:string}> $fileEvents
     */
    private function renderMessage(array $trace, array $fileEvents): string
    {
        $header = $trace['path'] !== null
            ? sprintf('Type chain for %s in %s', $trace['path'], $trace['functionLabel'])
            : sprintf('Type chain (non-trackable expression) in %s', $trace['functionLabel']);

        if ($trace['reason'] !== null) {
            $header .= ' — ' . $trace['reason'];
        }

        if ($trace['path'] === null) {
            return $header . "\n  L" . $trace['line'] . '  ' . $trace['argType'];
        }

        $relevant = array_filter(
            $fileEvents,
            static fn (array $e): bool =>
                $e['functionKey'] === $trace['functionKey']
                && $e['path'] === $trace['path']
                && $e['line'] <= $trace['line']
        );

        $chain = $this->chainBuilder->build(array_values($relevant));

        if ($chain === []) {
            return $header . "\n  L" . $trace['line'] . '  ' . $trace['argType'] . '  (no prior history)';
        }

        $lines = [$header];
        foreach ($chain as $entry) {
            $viaSuffix = '';
            if (isset($entry['via']) && $entry['via'] !== []) {
                $viaSuffix = '  via ' . implode(', ', $entry['via']);
            }
            if ($entry['origin'] === 'narrow' && isset($entry['reason'])) {
                $lines[] = sprintf('  L%-5d %-10s %s  =>  %s%s', $entry['line'], 'narrow', $entry['reason'], $entry['type'], $viaSuffix);
                continue;
            }
            $suffix = isset($entry['reason']) ? '  (' . $entry['reason'] . ')' : '';
            $declSuffix = isset($entry['decl']) ? '  ' . $entry['decl'] : '';
            $lines[] = sprintf('  L%-5d %-10s %s%s%s%s', $entry['line'], $entry['origin'], $entry['type'], $suffix, $viaSuffix, $declSuffix);
        }
        return implode("\n", $lines);
    }
}
