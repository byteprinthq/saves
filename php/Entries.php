<?php

declare(strict_types=1);

namespace Saves;

use ZipArchive;

/** What is in an archive, read before anything is unpacked. Refuses what could end up elsewhere, and says where the save lies. */
final class Entries
{
    /** The table of a zip stands at its end; no save has a larger one. */
    private const int TAIL = 24_000_000;

    /** The last words of a zip, which say where its table begins, are much shorter than this. */
    private const int END = 1_000_000;

    private const int MOST = 100_000;

    /** More entries in one folder than the node is asked to list later. */
    private const int FOLDER = 30_000;

    /** @var array<string, true> */
    private array $folders = [];

    /** @var array<string, int> folder => entries in it */
    private array $held = [];

    /** Programs have no place in a save. */
    private const string PROGRAMS = '/\.(jar|class|exe|dll|so|dylib|sh|bat|cmd|ps1|msi|com|scr|vbs|php|py|pl|rb)$/i';

    /** @var array<string, int> path => size, folders are not in it */
    private array $files = [];

    private int $size = 0;

    /** The last file with something in it; when it is there in full, unpacking is done. */
    private ?string $last = null;

    public function __construct(private readonly int $largest) {}

    /** @param callable(callable(string): void): void $pour hands over the archive piece by piece */
    public static function read(string $kind, int $length, callable $pour, int $largest): self
    {
        $entries = new self($largest);
        $kind === 'zip' ? $entries->zip($length, $pour) : $entries->tar($pour);
        if ($entries->files === []) {
            throw new Refused('empty_archive');
        }

        return $entries;
    }

    /** zip, tar.gz or null, by the first bytes and not by the name. */
    public static function kind(string $head): ?string
    {
        return match (true) {
            str_starts_with($head, "PK\x03\x04") => 'zip',
            str_starts_with($head, "\x1f\x8b\x08") => 'tar.gz',
            default => null,
        };
    }

    public function size(): int
    {
        return $this->size;
    }

    /** @return array{0: string, 1: int}|null */
    public function last(): ?array
    {
        return $this->last === null ? null : [$this->last, $this->files[$this->last]];
    }

    /** Programs have no place in a save. */
    public function check(): void
    {
        foreach (array_keys($this->files) as $path) {
            if (preg_match(self::PROGRAMS, (string) $path)) {
                throw new Refused('program', (string) $path);
            }
        }
    }

    private function add(string $name, int $size, bool $folder): void
    {
        if ($name === '' || strlen($name) > 1000 || preg_match('~[\\\\\x00-\x1f\x7f]|^/|^[A-Za-z]:|(^|/)\.\.(/|$)|[^/]{256}~', $name) || ! mb_check_encoding($name, 'UTF-8')) {
            throw new Refused('path', mb_strimwidth(mb_scrub($name), 0, 80, '…'));
        }
        if ($size < 0 || ($this->size += $size) > $this->largest) {
            throw new Refused('too_large');
        }
        $path = implode('/', array_filter(explode('/', $name), fn (string $part): bool => $part !== '' && $part !== '.'));
        if ($path === '') {
            throw_unless($folder, Refused::class, 'path', mb_strimwidth($name, 0, 80, '…'));

            return;
        }
        // A name is a file or a folder, never both, and no file is there twice.
        $clash = isset($this->files[$path]) || (! $folder && isset($this->folders[$path]));
        for ($at = $folder ? $path : Files::parent($path); $at !== ''; $at = Files::parent($at)) {
            $clash = $clash || isset($this->files[$at]);
            if (! isset($this->folders[$at])) {
                $this->folders[$at] = true;
                $this->hold(Files::parent($at));
            }
        }
        throw_if($clash, Refused::class, 'path', mb_strimwidth($name, 0, 80, '…'));
        if ($folder) {
            return;
        }
        $this->hold(Files::parent($path));
        if (count($this->files) >= self::MOST) {
            throw new Refused('too_many');
        }
        $this->files[$path] = $size;
        if ($size > 0) {
            $this->last = $path;
        }
    }

    private function hold(string $folder): void
    {
        $this->held[$folder] = ($this->held[$folder] ?? 0) + 1;
        throw_if($this->held[$folder] > self::FOLDER, Refused::class, 'crowded');
    }

    private function zip(int $length, callable $pour): void
    {
        // The table is all we need first: it is put at its place in a file that is empty before it. Piece by piece, and never in the memory: the queue of a
        // panel with many extensions has little left.
        $here = tempnam(sys_get_temp_dir(), 'saves');
        $parts = [];
        try {
            $file = fopen($here, 'r+b');
            ftruncate($file, $length);
            $from = max(0, $length - self::TAIL);
            $got = 0;
            fseek($file, $from);
            $pour(function (string $more) use ($file, $from, $length, &$got): void {
                $before = $from - $got;
                $got += strlen($more);
                if ($got > $length) {
                    throw new Refused('archive');
                }
                if ($got > $from) {
                    fwrite($file, $before > 0 ? substr($more, $before) : $more);
                }
            });
            if ($got !== $length) {
                throw new Refused('archive');
            }
            fseek($file, max(0, $length - self::END));
            $table = self::table($file, $length, (string) stream_get_contents($file));
            $zip = new ZipArchive;
            if ($table === null || $zip->open($here, ZipArchive::RDONLY) !== true) {
                throw new Refused('archive');
            }
            if ($zip->numFiles > self::MOST) {
                throw new Refused('too_many');
            }
            for ($n = 0; $n < $zip->numFiles; $n++) {
                $entry = $zip->statIndex($n, ZipArchive::FL_ENC_RAW);
                if ($entry === false) {
                    throw new Refused('archive');
                }
                if (($entry['encryption_method'] ?? 0) !== 0) {
                    throw new Refused('locked');
                }
                // Whatever system the zip says it is from: the node makes a link of what has the bits of one.
                if ($zip->getExternalAttributesIndex($n, $system, $how) && ! in_array(($how >> 16) & 0170000, [0, 0100000, 0040000], true)) {
                    throw new Refused('link', mb_strimwidth(mb_scrub($entry['name']), 0, 80, '…'));
                }
                // Only these two ways of packing can be counted here.
                if (! in_array($entry['comp_method'], [0, 8], true)) {
                    throw new Refused('archive');
                }
                $this->add($entry['name'], (int) $entry['size'], str_ends_with($entry['name'], '/'));
                $parts[] = [self::entry($file), $entry['comp_size'], $entry['size'], $entry['comp_method'] === 8];
            }
            $zip->close();
        } finally {
            if (is_resource($file ?? null)) {
                fclose($file);
            }
            @unlink($here);
        }
        $this->count($parts, $table, $pour);
    }

    /** Where the table of a zip begins. @param resource $file */
    private static function table($file, int $length, string $tail): ?int
    {
        $end = strrpos($tail, "PK\x05\x06");
        if ($end === false || strlen($tail) - $end < 22) {
            return null;
        }
        $begin = unpack('V', $tail, $end + 16)[1];
        // Above 4 GB the place stands in a second table.
        if ($begin === 0xFFFFFFFF) {
            $more = $end >= 20 && substr($tail, $end - 20, 4) === "PK\x06\x07" ? unpack('P', $tail, $end - 12)[1] - ($length - strlen($tail)) : -1;
            if ($more < 0 || $more + 56 > strlen($tail) || substr($tail, $more, 4) !== "PK\x06\x06") {
                return null;
            }
            $begin = unpack('P', $tail, $more + 48)[1];
        }
        if ($begin < $length - self::TAIL || $begin >= $length) {
            return null;
        }
        fseek($file, $begin);

        return $begin;
    }

    /** Where the next entry of the table lies. @param resource $file */
    private static function entry($file): int
    {
        $head = (string) fread($file, 46);
        if (strlen($head) !== 46 || ! str_starts_with($head, "PK\x01\x02")) {
            throw new Refused('archive');
        }
        $one = unpack('Vpacked/Vsize/vname/vextra/vnote', $head, 20);
        $at = unpack('V', $head, 42)[1];
        $rest = $one['name'] + $one['extra'] + $one['note'];
        $extra = $rest === 0 ? '' : substr((string) fread($file, $rest), $one['name'], $one['extra']);
        if ($at !== 0xFFFFFFFF) {
            return $at;
        }
        for ($n = 0; $n + 4 <= strlen($extra); $n += 4 + $part['long']) {
            $part = unpack('vkind/vlong', $extra, $n);
            $skip = $n + 4 + ($one['size'] === 0xFFFFFFFF ? 8 : 0) + ($one['packed'] === 0xFFFFFFFF ? 8 : 0);
            if ($part['kind'] === 1 && $skip + 8 <= min(strlen($extra), $n + 4 + $part['long'])) {
                return unpack('P', $extra, $skip)[1];
            }
        }
        throw new Refused('archive');
    }

    /**
     * The table only claims how large everything is. Here all of it is really unpacked once, without keeping it, and it ends at the first byte too many.
     *
     * @param  list<array{0: int, 1: int, 2: int, 3: bool}>  $parts  place, packed size, size, packed or as it is
     */
    private function count(array $parts, int $table, callable $pour): void
    {
        usort($parts, fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $at = $next = $left = $out = 0;
        $rest = '';
        $inflate = null;
        $pour(function (string $more) use ($parts, $table, &$at, &$next, &$left, &$out, &$rest, &$inflate): void {
            $rest .= $more;
            while (isset($parts[$next])) {
                [$place, $packed, $size, $small] = $parts[$next];
                if ($left === 0) {
                    // Two entries that share the same bytes are a trick to become very large.
                    if ($place < $at) {
                        throw new Refused('archive');
                    }
                    $cut = min($place - $at, strlen($rest));
                    $rest = substr($rest, $cut);
                    $at += $cut;
                    if ($at < $place || strlen($rest) < 30) {
                        return;
                    }
                    if (! str_starts_with($rest, "PK\x03\x04")) {
                        throw new Refused('archive');
                    }
                    $names = unpack('v2', $rest, 26);
                    $head = 30 + $names[1] + $names[2];
                    if (strlen($rest) < $head) {
                        return;
                    }
                    if ($place + $head + $packed > $table || (! $small && $packed !== $size)) {
                        throw new Refused('archive');
                    }
                    $rest = substr($rest, $head);
                    $at += $head;
                    $left = $packed;
                    $out = 0;
                    $inflate = $small ? inflate_init(ZLIB_ENCODING_RAW) : null;
                }
                $cut = min($left, strlen($rest));
                if ($inflate !== null) {
                    // Small bites: a few bytes can become very many.
                    for ($n = 0; $n < $cut; $n += 4096) {
                        $plain = @inflate_add($inflate, substr($rest, $n, min(4096, $cut - $n)));
                        if ($plain === false || ($out += strlen($plain)) > $size) {
                            throw new Refused('archive');
                        }
                    }
                }
                $rest = substr($rest, $cut);
                $at += $cut;
                $left -= $cut;
                if ($left > 0) {
                    return;
                }
                if ($inflate !== null && ($out !== $size || inflate_get_status($inflate) !== ZLIB_STREAM_END)) {
                    throw new Refused('archive');
                }
                $next++;
            }
            $rest = '';
        });
        if ($next < count($parts)) {
            throw new Refused('archive');
        }
    }

    private function tar(callable $pour): void
    {
        $inflate = inflate_init(ZLIB_ENCODING_GZIP);
        $rest = '';
        $skip = $total = $fed = 0;
        $long = null;
        $keep = null;
        $done = $second = false;
        $pour(function (string $more) use ($inflate, &$rest, &$skip, &$total, &$long, &$keep, &$done, &$fed, &$second): void {
            // Small bites: a few bytes of an archive can become very many.
            foreach (str_split($more, 4096) as $bite) {
                if ($done) {
                    return;
                }
                $fed += strlen($bite);
                if (inflate_get_status($inflate) === ZLIB_STREAM_END) {
                    throw new Refused('archive');
                }
                $plain = @inflate_add($inflate, $bite);
                if ($plain === false) {
                    throw new Refused('archive');
                }
                // A second archive behind the first one is read by the node, but not by this. Nobody packs a world like that.
                $second = $second || (inflate_get_status($inflate) === ZLIB_STREAM_END && inflate_get_read_len($inflate) < $fed);
                if (($total += strlen($plain)) > $this->largest + 600_000_000) {
                    throw new Refused('too_large');
                }
                $rest .= $plain;
                while (true) {
                    if ($skip > 0) {
                        $cut = min($skip, strlen($rest));
                        $rest = substr($rest, $cut);
                        $skip -= $cut;
                        if ($skip > 0) {
                            break;
                        }
                    }
                    if ($keep !== null) {
                        if (strlen($rest) < $keep['pages']) {
                            break;
                        }
                        $body = substr($rest, 0, $keep['size']);
                        $rest = substr($rest, $keep['pages']);
                        $long = $keep['type'] === 'L' ? rtrim($body, "\0") : (self::pax($body) ?? $long);
                        $keep = null;
                    }
                    if (strlen($rest) < 512) {
                        break;
                    }
                    $head = substr($rest, 0, 512);
                    $rest = substr($rest, 512);
                    if (trim($head, "\0") === '') {
                        $done = true;

                        return;
                    }
                    ['type' => $type, 'size' => $size, 'name' => $name] = self::head($head);
                    $pages = intdiv($size + 511, 512) * 512;
                    if ($type === 'L' || $type === 'x') {
                        if ($size > 65536) {
                            throw new Refused('archive');
                        }
                        $keep = ['type' => $type, 'size' => $size, 'pages' => $pages];

                        continue;
                    }
                    if ($type === 'g') {
                        // Facts about the whole archive, such as a comment of git. A name in it would count for every file.
                        if ($size > 65536) {
                            throw new Refused('archive');
                        }
                        $skip = $pages;

                        continue;
                    }
                    $name = $long ?? $name;
                    $long = null;
                    if (! in_array($type, ['0', "\0", '5'], true)) {
                        throw new Refused('link', mb_strimwidth(mb_scrub($name), 0, 80, '…'));
                    }
                    $this->add($name, $type === '5' ? 0 : $size, $type === '5' || str_ends_with($name, '/'));
                    $skip = $pages;
                }
            }
        });
        if (! $done && ($second || $skip > 0 || $keep !== null || $rest !== '' || inflate_get_status($inflate) !== ZLIB_STREAM_END)) {
            throw new Refused('archive');
        }
    }

    /** @return array{type: string, size: int, name: string} */
    private static function head(string $head): array
    {
        $sum = (int) octdec(trim(substr($head, 148, 8), " \0"));
        $own = array_sum(unpack('C*', substr_replace($head, '        ', 148, 8)));
        $size = trim(substr($head, 124, 12), " \0");
        // Sizes in another notation are only needed above 8 GB.
        if ($sum !== $own || ! preg_match('/^[0-7]*$/D', $size)) {
            throw new Refused('archive');
        }
        $name = rtrim(substr($head, 0, 100), "\0");
        $front = substr($head, 257, 6) === "ustar\0" ? rtrim(substr($head, 345, 155), "\0") : '';

        return ['type' => $head[156], 'size' => (int) octdec($size), 'name' => $front === '' ? $name : "$front/$name"];
    }

    /** The long name out of "27 path=a/b\n" lines. Another size than the head says is not accepted. */
    private static function pax(string $body): ?string
    {
        $name = null;
        while ($body !== '') {
            if (! preg_match('/^(\d{1,6}) ([^=]+)=/', $body, $part) || (int) $part[1] > strlen($body) || (int) $part[1] < strlen($part[0]) + 1) {
                throw new Refused('archive');
            }
            $value = substr($body, strlen($part[0]), (int) $part[1] - strlen($part[0]) - 1);
            if ($part[2] === 'path') {
                $name = $value;
            } elseif ($part[2] === 'size' || $part[2] === 'linkpath' || str_starts_with($part[2], 'GNU.sparse')) {
                throw new Refused('archive');
            }
            $body = substr($body, (int) $part[1]);
        }

        return $name;
    }
}
