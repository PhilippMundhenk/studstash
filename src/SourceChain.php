<?php

declare(strict_types=1);

namespace Studstash;

/**
 * The sources in order: the first that has instructions wins. A source that fails or has only
 * pictures is logged with its reason and the next one is tried. Pictures and the name of an earlier
 * source are kept when a later one brings the instructions. When nobody has instructions the first
 * partial answer (name, pictures) is returned, and when nobody knows the set it is an error.
 */
final class SourceChain implements Source
{
    /** The built-in sources in the order they are tried. */
    public const NAMES = ['lego.com', 'archive.org', 'brickinstructions.com', 'cobi.eu'];

    /**
     * @param list<Source> $sources
     * @param ?SourceStats $stats where every lookup's result is counted (#211)
     */
    public function __construct(private readonly array $sources, private readonly ?Log $log = null, private readonly ?SourceStats $stats = null)
    {
    }

    /** Which sources are switched on (name => bool); lego.com always is. @return array<string, bool> */
    public static function enabled(Config $config): array
    {
        return [
            'lego.com' => true,
            'archive.org' => (bool) $config->get('sources', 'archive_org'),
            'brickinstructions.com' => (bool) $config->get('sources', 'brickinstructions'),
            'cobi.eu' => (bool) $config->get('sources', 'cobi'),
        ];
    }

    /**
     * The chain from the configuration, or only $only (a name from NAMES). Null when $only is not
     * the name of an enabled source: a source that is off in config.json cannot be asked for.
     */
    public static function fromConfig(Config $config, HttpClient $http, ?Log $log = null, ?string $only = null): ?self
    {
        $enabled = self::enabled($config);
        if ($only !== null && !($enabled[$only] ?? false)) {
            return null;
        }
        $all = [
            'lego.com' => fn (): Source => new LegoSource($http, $config->legoBaseUrl(), $config->legoLocale()),
            'archive.org' => fn (): Source => new ArchiveOrgSource($http, $config->baseUrl('sources', 'archive_org_base_url')),
            'brickinstructions.com' => fn (): Source => new BrickInstructionsSource(
                $http,
                $config->baseUrl('sources', 'brickinstructions_base_url'),
                $config->httpDelayMs(),
            ),
            // only COBI sets (#62)
            'cobi.eu' => fn (): Source => new CobiSource(
                $http,
                $config->dataDir,
                $config->baseUrl('sources', 'cobi_base_url'),
                $config->baseUrl('sources', 'cobi_manuals_base_url'),
                $log,
            ),
        ];
        $sources = [];
        foreach ($all as $name => $make) {
            if ($enabled[$name] && ($only === null || $only === $name)) {
                $sources[] = $make();
            }
        }
        return new self($sources, $log, SourceStats::forDataDir($config->dataDir));
    }

    public function name(): string
    {
        return implode(', ', array_map(fn (Source $s): string => $s->name(), $this->sources));
    }

    public function lookup(SetId $id): SourceResult
    {
        $tried = [];
        $name = null;
        $partial = null;
        foreach ($this->sources as $source) {
            // COBI's catalog only knows COBI sets: not asked (nor logged) for any other brand (#62)
            if ($source instanceof CobiSource && $id->brand !== 'cobi') {
                continue;
            }
            try {
                $found = $source->lookup($id);
            } catch (SourceException $e) {
                $tried[] = $source->name() . ': ' . $e->getMessage();
                $this->log?->line($id->id(), 'ERROR: ' . end($tried));
                $this->stats?->record($source->name(), $id->id(), 'fail');
                continue;
            }
            $name ??= $found->name;
            $this->stats?->record($source->name(), $id->id(), $found->hasInstructions() ? 'ok' : 'none');
            if ($found->hasInstructions()) {
                return $this->winner($found, $name, $partial, $tried);
            }
            $tried[] = $source->name() . ': no instructions on the page';
            $this->log?->line($id->id(), end($tried));
            $partial ??= $found;
        }
        if ($partial === null) {
            throw new SourceException('no source knows this set (' . implode('; ', $tried) . ')');
        }
        return new SourceResult($name, $partial->pageUrl, $partial->assets, $partial->source, $partial->pictures, [], 0, $tried, $partial->fileNames);
    }

    /** @param list<string> $tried */
    private function winner(SourceResult $found, ?string $name, ?SourceResult $partial, array $tried): SourceResult
    {
        $pictures = $partial === null ? [] : array_values(array_diff($partial->pictures, $found->assets));
        return new SourceResult(
            $name,
            $found->pageUrl,
            array_merge($found->assets, $pictures),
            $found->source,
            array_merge($found->pictures, $pictures),
            $found->scans,
            $found->delayMs,
            $tried,
            $found->fileNames + ($partial?->fileNames ?? []),
            $found->extras,
        );
    }
}
