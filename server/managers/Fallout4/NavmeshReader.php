<?php

// NavmeshReader: reads the navigation graph of a Fallout 4 load order straight from its plugin files, offline (no game,
// engine or client). Only navigation records are read: NAVI.NVMI (each navmesh's centre, frame, adjacency and door
// portals), NAVM.NVNM (the winning mesh's frame and edge links) and REFR.XTEL (where a door leads). Every other record is
// skipped by size. The result is the graph Background Life routes on: nodes (navmesh centres), navmesh links and door
// links. It says nothing about passability, locks or walking cost. Rules and limits: README.md.

declare(strict_types=1);

namespace Synth\Managers\Fallout4;

/** One bounded, fail-closed read of an ordered list of Fallout 4 plugin files. */
final class NavmeshReader
{
    /** Status of a read; only `ok` carries a graph. */
    public const STATUSES = ['ok', 'manifest', 'io', 'malformed', 'unsupported', 'limit', 'incomplete'];

    private const MIB = 1048576;
    private const MAX_PLUGINS = 254;
    private const MAX_FILE = 400 * self::MIB;
    private const MAX_INPUT = 1536 * self::MIB;
    private const MAX_STORED = 16 * self::MIB;
    private const MAX_INFLATED = 32 * self::MIB;
    private const INFLATE_STEP = 16384;
    private const MAX_DEPTH = 16;
    private const MAX_RECORDS = 6000000;
    private const MAX_FIELDS = 32000000;
    private const MAX_REFERENCES = 2000000;
    private const MAX_LIST = 4096;
    private const MAX_NODES = 100000;
    private const MAX_EDGES = 400000;
    private const MAX_FRAMES = 20000;
    private const MAX_PORTAL_MESHES = 64;
    // Only these top-level groups can hold navigation records or door references.
    private const GROUPS = ['NAVI', 'CELL', 'WRLD'];
    private const DELETED = 0x20;
    private const LIGHT = 0x200;
    private const COMPRESSED = 0x40000;

    /** @var array<string, bool> canonical plugin name => light, in load order */
    private array $plugins = [];
    /** @var list<array{0: string, 1: bool}> the current file's masters then itself */
    private array $owners = [];
    /** @var array<string, array{frame: string, exterior: bool, owner: string, local: int, centre: array{0: float, 1: float, 2: float}, links: list<string>, doors: list<string>}> */
    private array $info = [];
    /** @var array<string, array{frame: string, links: list<string>}> */
    private array $meshes = [];
    /** @var array<string, string> door reference => destination door reference */
    private array $teleports = [];
    /** @var array<string, true> */
    private array $deleted = [];
    /** @var array<string, true> */
    private array $seen = [];
    private int $remaining = self::MAX_INPUT;
    private int $records = 0;
    private int $fields = 0;
    private int $entries = 0;
    private int $references = 0;

    private function __construct()
    {
    }

    /**
     * Reads the plugin files in load order (masters first; the order decides overrides) and returns the graph, or only a
     * failed status. Every master a file names must come earlier in the list.
     *
     * @param list<string> $paths
     * @return array{status: string, report?: array<string, int>, graph?: array{plugins: list<string>, frames: list<array{0: bool, 1: string, 2: int}>, nodes: list<int>, links: list<int>, doors: list<int>}}
     */
    public static function read(array $paths): array
    {
        $reader = new self();
        try {
            self::require($paths !== [] && count($paths) <= self::MAX_PLUGINS, 'manifest');
            foreach ($paths as $path) {
                $reader->readFile($path);
            }

            return ['status' => 'ok'] + $reader->graph();
        } catch (\DomainException $failure) {
            return ['status' => $failure->getMessage()];
        }
    }

    private static function require(bool $ok, string $status = 'malformed'): void
    {
        if (!$ok) {
            throw new \DomainException($status);
        }
    }

    private static function canonical(string $name): string
    {
        self::require(preg_match('/^[ -9;-~]{1,250}\.(esm|esp|esl)$/Di', $name) === 1 && !str_contains($name, '/')
            && !str_contains($name, '\\'), 'manifest');

        return strtolower($name);
    }

    private static function word(string $data, int $offset, int $width = 4): int
    {
        self::require($offset >= 0 && $offset + $width <= strlen($data));

        return match ($width) {
            1 => ord($data[$offset]),
            2 => unpack('v', $data, $offset)[1],
            default => unpack('V', $data, $offset)[1],
        };
    }

    // A form as its owning plugin and local id, so the key survives load-order slot changes.
    private function resolve(int $id): string
    {
        $index = $id >> 24;
        $local = $id & 0xFFFFFF;
        self::require($index < count($this->owners) && $local !== 0, 'manifest');
        [$owner, $light] = $this->owners[$index];
        self::require(!$light || $local <= 0xFFF, 'manifest');

        return $owner . ':' . $local;
    }

    // The 12-byte frame: an opaque word, then a worldspace and its grid cell, or no worldspace and an interior cell.
    private function frame(string $data, int $offset): array
    {
        $space = self::word($data, $offset);
        $world = self::word($data, $offset + 4);
        $cell = self::word($data, $offset + 8);
        $parent = $this->resolve($world !== 0 ? $world : $cell);
        [$owner, $local] = explode(':', $parent);

        return ['frame' => $space . '|' . ($world !== 0 ? 'w' : 'c') . '|' . $parent . '|' . ($world !== 0 ? $cell : 0),
            'exterior' => $world !== 0, 'owner' => $owner, 'local' => (int) $local];
    }

    // A counted list of form references, each $stride bytes with the id at $at. Every list is charged before it is kept.
    private function links(string $data, int &$offset, int $stride, int $at): array
    {
        $count = self::word($data, $offset);
        $offset += 4;
        self::require($count <= self::MAX_LIST && $count <= intdiv(strlen($data) - $offset, $stride)
            && $count <= self::MAX_REFERENCES - $this->references, 'limit');
        $this->references += $count;
        $result = [];
        for ($i = 0; $i < $count; ++$i, $offset += $stride) {
            $result[] = $this->resolve(self::word($data, $offset + $at));
        }

        return $result;
    }

    private static function skipList(string $data, int &$offset, int $stride): void
    {
        $count = self::word($data, $offset);
        $offset += 4;
        self::require($count <= intdiv(strlen($data) - $offset, $stride));
        $offset += $count * $stride;
    }

    private function readInfo(string $data): void
    {
        self::require(++$this->entries <= 2 * self::MAX_NODES, 'limit');
        $id = $this->resolve(self::word($data, 0));
        self::require(count($this->info) < self::MAX_NODES || isset($this->info[$id]), 'limit');
        self::require(!isset($this->seen['i' . $id]));
        $this->seen['i' . $id] = true;
        self::require(strlen($data) >= 24);
        $centre = array_values(unpack('g3', $data, 8));
        foreach ($centre as $axis) {
            self::require(is_finite($axis));
        }
        $offset = 24;
        $first = $this->links($data, $offset, 4, 0);
        $this->links($data, $offset, 4, 0); // The second list has no established traversal meaning.
        $doors = $this->links($data, $offset, 8, 4);
        $extra = self::word($data, $offset, 1);
        ++$offset;
        self::require($extra <= 1, 'unsupported');
        if ($extra === 1) {
            $offset += 24;
            self::skipList($data, $offset, 6);
            self::skipList($data, $offset, 12);
        }
        self::require(strlen($data) - $offset === 12);
        $this->info[$id] = $this->frame($data, $offset) + ['centre' => $centre, 'links' => $first, 'doors' => $doors];
    }

    private function readMesh(string $data): array
    {
        self::require(self::word($data, 0) === 15, 'unsupported');
        $frame = $this->frame($data, 4);
        $offset = 16;
        self::skipList($data, $offset, 12);
        self::skipList($data, $offset, 21);
        $links = $this->links($data, $offset, 11, 4);
        // The remaining geometry is opaque. Reject anything shorter than the observed version 15 minimum.
        self::require(strlen($data) - $offset >= 58, 'unsupported');

        return ['frame' => $frame['frame'], 'links' => $links];
    }

    // Inflates a compressed record body in bounded steps and requires exactly one complete stream of the declared size.
    private function inflate(string $body): string
    {
        $size = self::word($body, 0);
        self::require($size > 0 && $size <= self::MAX_INFLATED && $size <= $this->remaining, 'limit');
        $this->remaining -= $size;
        $context = inflate_init(ZLIB_ENCODING_DEFLATE);
        self::require($context !== false, 'limit');
        $output = '';
        $read = 4;
        $length = strlen($body);
        while ($read < $length) {
            $chunk = @inflate_add($context, substr($body, $read, self::INFLATE_STEP), ZLIB_SYNC_FLUSH);
            self::require($chunk !== false);
            $output .= $chunk;
            self::require(strlen($output) <= $size);
            $read += self::INFLATE_STEP;
            if (inflate_get_status($context) === ZLIB_STREAM_END) {
                break;
            }
        }
        self::require(inflate_get_status($context) === ZLIB_STREAM_END && inflate_get_read_len($context) === $length - 4
            && strlen($output) === $size);

        return $output;
    }

    private function record(string $type, int $flags, int $id, string $data): void
    {
        $header = $type === 'TES4';
        $nav = $type === 'NAVI';
        $mesh = $type === 'NAVM';
        $erased = ($flags & self::DELETED) !== 0;
        self::require(!$erased || (!$header && !$nav), 'unsupported');
        self::require(!$header || ($flags & self::COMPRESSED) === 0, 'unsupported');
        self::require(strlen($data) <= self::MAX_STORED, 'limit');
        if (($flags & self::COMPRESSED) !== 0) {
            $data = $this->inflate($data);
        }
        $key = $header ? '' : $this->resolve($id);
        if ($mesh) {
            self::require(count($this->meshes) + count($this->deleted) < self::MAX_NODES || isset($this->meshes[$key])
                || isset($this->deleted[$key]), 'limit');
            self::require(!isset($this->seen['m' . $key]));
            $this->seen['m' . $key] = true;
        }
        $version = false;
        $payload = false;
        $offset = 0;
        $length = strlen($data);
        $large = null;
        while ($offset < $length) {
            self::require(++$this->fields <= self::MAX_FIELDS, 'limit');
            self::require($offset + 6 <= $length);
            $tag = substr($data, $offset, 4);
            $size = $large ?? self::word($data, $offset + 4, 2);
            $offset += 6;
            if ($tag === 'XXXX') {
                self::require($large === null && $size === 4);
                $large = self::word($data, $offset);
                $offset += 4;
                self::require($offset + 6 <= $length && substr($data, $offset, 4) !== 'XXXX'
                    && self::word($data, $offset + 4, 2) === 0);
                continue;
            }
            $large = null;
            self::require($size <= $length - $offset);
            if ($header && $tag === 'HEDR') {
                self::require(!$version && $size === 12);
                $version = true;
            } elseif ($header && $tag === 'MAST') {
                self::require($size >= 2 && $size <= 256 && $data[$offset + $size - 1] === "\0" && count($this->owners) < self::MAX_PLUGINS);
                $name = self::canonical(substr($data, $offset, $size - 1));
                self::require(isset($this->plugins[$name]), 'manifest');
                foreach ($this->owners as [$owner]) {
                    self::require($owner !== $name, 'manifest');
                }
                $this->owners[] = [$name, $this->plugins[$name]];
            } elseif ($nav && $tag === 'NVER') {
                self::require(!$version && $size === 4 && self::word($data, $offset) === 15, 'unsupported');
                $version = true;
            } elseif ($nav && $tag === 'NVMI') {
                self::require($version);
                $this->readInfo(substr($data, $offset, $size));
                $payload = true;
            } elseif ($mesh && $tag === 'NVNM') {
                self::require(!$payload && !$erased);
                $this->meshes[$key] = $this->readMesh(substr($data, $offset, $size));
                unset($this->deleted[$key]);
                $payload = true;
            } elseif ($type === 'REFR' && $tag === 'XTEL') {
                self::require(!$payload && $size === 36, 'unsupported');
                self::require(isset($this->teleports[$key]) || count($this->teleports) < self::MAX_NODES, 'limit');
                $this->teleports[$key] = $this->resolve(self::word($data, $offset));
                $payload = true;
            }
            $offset += $size;
        }
        self::require($large === null);
        if ($header) {
            self::require($version && $id === 0);
        } elseif ($nav) {
            self::require($version && $payload);
        } elseif ($mesh) {
            if ($erased) {
                unset($this->meshes[$key]);
                $this->deleted[$key] = true;
            } else {
                self::require($payload);
            }
        } elseif ($erased || !$payload) {
            unset($this->teleports[$key]);
        }
    }

    // Walks the records and groups of $data between $offset and $end.
    private function walk(string $data, int $offset, int $end, int $depth): void
    {
        self::require($depth <= self::MAX_DEPTH, 'limit');
        while ($offset < $end) {
            self::require(++$this->records <= self::MAX_RECORDS, 'limit');
            self::require($offset + 24 <= $end);
            $tag = substr($data, $offset, 4);
            $size = self::word($data, $offset + 4);
            if ($tag === 'GRUP') {
                self::require($size >= 24 && $size <= $end - $offset);
                $this->walk($data, $offset + 24, $offset + $size, $depth + 1);
                $offset += $size;
                continue;
            }
            self::require($size <= $end - $offset - 24 && $tag !== 'TES4');
            if ($tag === 'NAVI' || $tag === 'NAVM' || $tag === 'REFR') {
                if ($tag === 'NAVM') {
                    self::require(++$this->entries <= 2 * self::MAX_NODES, 'limit');
                }
                $this->record($tag, self::word($data, $offset + 8), self::word($data, $offset + 12), substr($data, $offset + 24, $size));
            }
            $offset += 24 + $size;
        }
    }

    private function readFile(string $path): void
    {
        $name = self::canonical(basename(str_replace('\\', '/', $path)));
        self::require(!isset($this->plugins[$name]), 'manifest');
        $size = @filesize($path);
        self::require(is_int($size), 'io');
        self::require($size >= 24 && $size <= self::MAX_FILE && $size <= $this->remaining, 'limit');
        $this->remaining -= $size;
        $file = @fopen($path, 'rb');
        self::require($file !== false, 'io');
        try {
            $header = fread($file, 24);
            self::require(is_string($header) && strlen($header) === 24 && substr($header, 0, 4) === 'TES4');
            $length = self::word($header, 4);
            $flags = self::word($header, 8);
            self::require($length <= $size - 24);
            $body = $length === 0 ? '' : fread($file, $length);
            self::require(is_string($body) && strlen($body) === $length, 'io');
            $light = ($flags & self::LIGHT) !== 0 || str_ends_with($name, '.esl');
            $this->owners = [];
            $this->seen = [];
            $this->record('TES4', $flags, self::word($header, 12), $body);
            $this->plugins[$name] = $light;
            $this->owners[] = [$name, $light];
            $position = 24 + $length;
            while ($position < $size) {
                $top = fread($file, 24);
                self::require(is_string($top) && strlen($top) === 24 && substr($top, 0, 4) === 'GRUP', 'io');
                $groupSize = self::word($top, 4);
                self::require($groupSize >= 24 && $groupSize <= $size - $position && self::word($top, 12) === 0);
                if (in_array(substr($top, 8, 4), self::GROUPS, true) && $groupSize > 24) {
                    $group = '';
                    while (strlen($group) < $groupSize - 24) {
                        $part = fread($file, min(self::MIB, $groupSize - 24 - strlen($group)));
                        self::require(is_string($part) && $part !== '', 'io');
                        $group .= $part;
                    }
                    $this->walk($group, 0, strlen($group), 1);
                } else {
                    self::require(fseek($file, $groupSize - 24, SEEK_CUR) === 0, 'io');
                }
                $position += $groupSize;
            }
            self::require(ftell($file) === $size && fread($file, 1) === '' && feof($file), 'io');
        } finally {
            fclose($file);
        }
    }

    /**
     * The graph and a report of it: nodes are the indexed meshes that are not deleted, with their frame (worldspace or
     * interior cell) and centre; links join meshes the index or the winning mesh lists; doors join meshes whose portal doors
     * lead to each other. Each link is one unordered pair of node indexes.
     */
    private function graph(): array
    {
        $nodes = [];
        $frames = [];
        $portals = [];
        $flat = [];
        $exterior = 0;
        foreach ($this->info as $id => $index) {
            if (isset($this->deleted[$id])) {
                continue;
            }
            self::require(isset($this->meshes[$id]) && $this->meshes[$id]['frame'] === $index['frame'], 'incomplete');
            self::require(count($nodes) < self::MAX_NODES, 'limit');
            $frameKey = ($index['exterior'] ? 'w' : 'c') . '|' . $index['owner'] . ':' . $index['local'];
            if (!isset($frames[$frameKey])) {
                self::require(count($frames) < self::MAX_FRAMES, 'limit');
                $frames[$frameKey] = [count($frames), [$index['exterior'], $index['owner'], $index['local']]];
            }
            $nodes[$id] = count($nodes);
            array_push($flat, $frames[$frameKey][0], ...array_map(static fn (float $axis): int => (int) round($axis), $index['centre']));
            $exterior += $index['exterior'] ? 1 : 0;
            foreach ($index['doors'] as $door) {
                self::require(count($portals) < self::MAX_NODES || isset($portals[$door]), 'limit');
                $portals[$door][$id] = true;
                self::require(count($portals[$door]) <= self::MAX_PORTAL_MESHES, 'limit');
            }
        }
        self::require($nodes !== [], 'incomplete');

        $joined = [];
        $add = function (int $a, int $b) use (&$joined): bool {
            if ($a === $b) {
                return false;
            }
            $key = min($a, $b) * self::MAX_NODES + max($a, $b);
            if (isset($joined[$key])) {
                return false;
            }
            self::require(count($joined) < self::MAX_EDGES, 'limit');
            $joined[$key] = true;

            return true;
        };
        $report = ['indexed' => count($this->info), 'live_meshes' => count($this->meshes), 'deleted' => count($this->deleted),
            'nodes' => count($nodes), 'exterior' => $exterior, 'frames' => count($frames), 'teleports' => count($this->teleports)];
        $links = [];
        $meshLinks = 0;
        $dangling = 0;
        foreach (['first' => $this->info, 'combined' => $this->meshes] as $stage => $source) {
            $directed = [];
            foreach ($nodes as $id => $number) {
                foreach ($source[$id]['links'] as $target) {
                    if ($target === $id || isset($this->deleted[$target])) {
                        continue;
                    }
                    // The shipped Far Harbor and Nuka-World meshes have edges to meshes no plugin defines; the game
                    // ignores them, so a mesh edge may dangle (counted and capped below). An index link may not.
                    if ($stage === 'combined') {
                        ++$meshLinks;
                        if (!isset($this->meshes[$target])) {
                            ++$dangling;
                            continue;
                        }
                    }
                    self::require(isset($this->meshes[$target]), 'incomplete');
                    if (isset($nodes[$target])) {
                        self::require(count($directed) < 2 * self::MAX_EDGES, 'limit');
                        $directed[$number * self::MAX_NODES + $nodes[$target]] = [$number, $nodes[$target]];
                    }
                }
            }
            $asymmetric = 0;
            foreach ($directed as [$a, $b]) {
                if ($add($a, $b)) {
                    array_push($links, $a, $b);
                }
                $asymmetric += isset($directed[$b * self::MAX_NODES + $a]) ? 0 : 1;
            }
            $report[$stage . '_edges'] = count($joined);
            $report[$stage . '_asymmetric'] = $asymmetric;
        }
        self::require($dangling <= min(1024, intdiv($meshLinks, 100)), 'incomplete');
        $report['dangling_links'] = $dangling;
        $doors = [];
        $attempts = 0;
        foreach ($portals as $door => $sources) {
            $destinations = isset($this->teleports[$door]) ? ($portals[$this->teleports[$door]] ?? null) : null;
            if ($destinations === null) {
                continue;
            }
            foreach (array_keys($sources) as $from) {
                foreach (array_keys($destinations) as $to) {
                    self::require(++$attempts <= 4 * self::MAX_EDGES, 'limit');
                    if ($add($nodes[$from], $nodes[$to])) {
                        array_push($doors, $nodes[$from], $nodes[$to]);
                    }
                }
            }
        }
        $report['door_edges'] = count($doors) / 2;
        $report['edges'] = count($joined);

        // Connected components over every link, isolated nodes included.
        $parent = range(0, count($nodes) - 1);
        $root = static function (int $node) use (&$parent): int {
            while ($parent[$node] !== $node) {
                $node = $parent[$node] = $parent[$parent[$node]];
            }

            return $node;
        };
        foreach ([$links, $doors] as $pairs) {
            for ($i = 0, $n = count($pairs); $i < $n; $i += 2) {
                $parent[$root($pairs[$i])] = $root($pairs[$i + 1]);
            }
        }
        $sizes = [];
        foreach (array_keys($parent) as $node) {
            $sizes[$root($node)] = ($sizes[$root($node)] ?? 0) + 1;
        }
        $report['components'] = count($sizes);
        $report['largest'] = max($sizes);

        return ['report' => $report, 'graph' => ['plugins' => array_keys($this->plugins),
            'frames' => array_map(static fn (array $frame): array => $frame[1], array_values($frames)),
            'nodes' => $flat, 'links' => $links, 'doors' => $doors]];
    }
}

