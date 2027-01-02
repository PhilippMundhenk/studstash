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
        $sources = [];
        foreach (self::makers($config, $http, $log) as $name => $make) {
            if ($enabled[$name] && ($only === null || $only === $name)) {
                $sources[] = $make();
            }
        }
        return new self($sources, $log, SourceStats::forDataDir($config->dataDir));
    }

    /**
     * The sources that may be asked for one set on the person's click although they are switched
     * off (#225); lego.com is always on and COBI's manuals have their own switch.
     */
    public const OFFERED = ['archive.org', 'brickinstructions.com'];

    /**
     * The sources of OFFERED that are switched off, with the settings key that switches each on
     * (name => key), for the offer on sets without instructions (#225).
     *
     * @param array<string, bool> $enabled as enabled() gives it
     * @return array<string, string>
     */
    public static function offered(array $enabled): array
    {
        $keys = ['archive.org' => 'archive_org', 'brickinstructions.com' => 'brickinstructions'];
        $out = [];
        foreach (self::OFFERED as $name) {
            if (array_key_exists($name, $enabled) && !$enabled[$name]) {
                $out[$name] = $keys[$name];
            }
        }
        return $out;
    }

    /**
     * A chain of one source of OFFERED, also when it is switched off, for one set on the person's
     * click (#225): the same source, client, User-Agent and pauses as when it is on. Null for any
     * other name.
     */
    public static function once(Config $config, HttpClient $http, ?Log $log, string $name): ?self
    {
        $source = self::offeredSource($config, $http, $log, $name);
        return $source === null ? null : new self([$source], $log, SourceStats::forDataDir($config->dataDir));
    }

    /** The source of OFFERED by that name, also when it is switched off (#225); null for any other name. */
    public static function offeredSource(Config $config, HttpClient $http, ?Log $log, string $name): ?Source
    {
        return in_array($name, self::OFFERED, true) ? self::makers($config, $http, $log)[$name]() : null;
    }

    /** @return array<string, \Closure(): Source> every built-in source by name, in the order of NAMES */
    private static function makers(Config $config, HttpClient $http, ?Log $log): array
    {
        return [
            'lego.com' => fn (): Source => new LegoSource($http, $config->legoBaseUrl(), $config->legoLocale()),
            'archive.org' => fn (): Source => new ArchiveOrgSource($http, $config->baseUrl('sources', 'archive_org_base_url')),
            'brickinstructions.com' => fn (): Source => new BrickInstructionsSource(
                $http,
                $config->baseUrl('sources', 'brickinstructions_base_url'),
                $config->httpDelayMs(),
            ),
            // only COBI sets (#62); names and pictures from the shop, manuals only when switched on (#207)
            'cobi.eu' => fn (): Source => new CobiSource(
                $http,
                $config->dataDir,
                $config->baseUrl('sources', 'cobi_base_url'),
                $config->baseUrl('sources', 'cobi_manuals_base_url'),
                $log,
                new CobiShop($http, $config->dataDir, $config->baseUrl('sources', 'cobi_shop_url'), $log),
                (bool) $config->get('sources', 'cobi_manuals'),
            ),
        ];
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
        $unknown = null;
        foreach ($this->sources as $source) {
            // COBI's catalog only knows COBI sets: not asked (nor logged) for any other brand (#62)
            if ($source instanceof CobiSource && $id->brand !== 'cobi') {
                continue;
            }
            try {
                $found = $source->lookup($id);
            } catch (SourceException $e) {
                $tried[] = $source->name() . ': ' . $e->getMessage();
                // a source that answered "not here" (#225) is logged as such, not as an error
                $this->log?->line($id->id(), ($e->unknown() ? '' : 'ERROR: ') . end($tried));
                $this->count($source, $id, $e->unknown() ? 'none' : 'fail');
                $unknown = ($unknown ?? true) && $e->unknown();
                continue;
            }
            $this->count($source, $id, $found->hasInstructions() ? 'ok' : 'none');
            if ($found->hasInstructions()) {
                return $this->winner($found, $name ?? $found->name, $partial, $tried);
            }
            if ($found->name === null && $found->assets === []) {
                // nothing about the set at all is no partial answer (#225)
                $tried[] = $source->name() . ': nothing about the set on the page';
                $this->log?->line($id->id(), end($tried));
                $unknown ??= true;
                continue;
            }
            $name ??= $found->name;
            $tried[] = $source->name() . ': no instructions on the page';
            $this->log?->line($id->id(), end($tried));
            $partial ??= $found;
        }
        if ($partial === null) {
            // every source answered that it does not have the set: UNKNOWN; any failure: not
            throw new SourceException('no source knows this set (' . implode('; ', $tried) . ')', ($unknown ?? false) ? SourceException::UNKNOWN : 0);
        }
        return new SourceResult($name, $partial->pageUrl, $partial->assets, $partial->source, $partial->pictures, [], 0, $tried, $partial->fileNames, [], $partial->optional);
    }

    /**
     * Counts a lookup for the status page's warning (#211): only by a source that serves the set's
     * brand (lego.com refusing a COBI set is no failure of lego.com), and not while COBI's manuals are
     * switched off, because then no COBI lookup can bring instructions (#207).
     */
    private function count(Source $source, SetId $id, string $result): void
    {
        $serves = in_array($source->name(), Recheck::SOURCES[$id->brand] ?? [], true);
        if ($serves && (!($source instanceof CobiSource) || $source->manualsOn())) {
            $this->stats?->record($source->name(), $id->id(), $result);
        }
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
            $found->optional,
        );
    }
}
