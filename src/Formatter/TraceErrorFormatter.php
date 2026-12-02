<?php

declare(strict_types=1);

namespace Kayw\PhpstanTypeTrace\Formatter;

use Kayw\PhpstanTypeTrace\History\ChainBuilder;
use Kayw\PhpstanTypeTrace\History\EventIndex;
use PHPStan\Command\AnalysisResult;
use PHPStan\Command\ErrorFormatter\ErrorFormatter;
use PHPStan\Command\Output;

/**
 * `--error-format=typetrace`: the phpstan-trace CLI's transport. Prints every
 * chain built from the collected data plus the run's real errors as one JSON
 * document, so the CLI needs no rule-emitted carrier errors.
 */
final class TraceErrorFormatter implements ErrorFormatter
{
    public function __construct(private readonly ChainBuilder $chainBuilder) {}

    public function formatErrors(AnalysisResult $analysisResult, Output $output): int
    {
        $byCollector = [];
        foreach ($analysisResult->getCollectedData() as $data) {
            $type = $data->getCollectorType();
            $raw = $data->getData();
            // Older 2.x stores one value per CollectedData, newer one list of values per file.
            // A value is an event (has `line`) or, for list-emitting collectors, a list of events.
            $single = EventIndex::emitsLists($type)
                ? $raw === [] || (is_array($raw[0] ?? null) && isset($raw[0]['line']))
                : isset($raw['line']);
            foreach ($single ? [$raw] : $raw as $value) {
                $byCollector[$type][$data->getFilePath()][] = $value;
            }
        }
        $eventsByFile = EventIndex::eventsByFile(static fn (string $class): array => $byCollector[$class] ?? []);

        $errors = [];
        foreach ($analysisResult->getFileSpecificErrors() as $error) {
            $errors[] = [
                'file' => $error->getFilePath(),
                'line' => $error->getLine(),
                'message' => $error->getMessage(),
                'identifier' => $error->getIdentifier(),
            ];
        }

        $output->writeRaw(json_encode([
            'chains' => EventIndex::chains($eventsByFile, $this->chainBuilder),
            'errors' => $errors,
            'internalErrors' => array_map(static fn ($e): string => $e->getMessage(), $analysisResult->getInternalErrorObjects()),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return 0;
    }
}
