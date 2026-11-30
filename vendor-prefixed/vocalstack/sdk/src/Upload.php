<?php

declare(strict_types=1);

namespace VocalStack\WP\Vendor\VocalStack;

final class Upload
{
    private function __construct(
        public readonly ?string $path,
        public readonly ?string $data,
        public readonly mixed $stream,
        public readonly ?string $name,
    ) {
    }

    public static function path(string $path, ?string $name = null): self
    {
        return new self($path, null, null, $name);
    }

    public static function bytes(string $data, ?string $name = null): self
    {
        return new self(null, $data, null, $name);
    }

    public static function stream(mixed $stream, ?string $name = null): self
    {
        if (!is_resource($stream)) {
            throw new \InvalidArgumentException('Upload::stream: not a stream resource');
        }
        return new self(null, null, $stream, $name);
    }

    public static function from(mixed $file): self
    {
        if ($file instanceof self) {
            return $file;
        }
        if (is_string($file)) {
            return self::path($file);
        }
        if (is_resource($file)) {
            return self::stream($file);
        }
        throw new \InvalidArgumentException('a file is a path, an Upload, or a stream resource');
    }

    public function fileName(?string $override = null, string $default = 'upload'): string
    {
        if ($override !== null && $override !== '') {
            return $override;
        }
        if ($this->name !== null && $this->name !== '') {
            return $this->name;
        }
        if ($this->path !== null) {
            return basename($this->path);
        }
        if ($this->stream !== null) {
            $uri = stream_get_meta_data($this->stream)['uri'] ?? '';
            $base = is_string($uri) ? basename($uri) : '';
            if ($base !== '' && !str_starts_with((string) $uri, 'php://')) {
                return $base;
            }
        }
        return $default;
    }

    public function size(): ?int
    {
        if ($this->data !== null) {
            return strlen($this->data);
        }
        if ($this->path !== null) {
            clearstatcache(true, $this->path);
            $size = @filesize($this->path);
            return $size === false ? null : $size;
        }
        $meta = stream_get_meta_data($this->stream);
        if (!($meta['seekable'] ?? false)) {
            return null;
        }
        $stat = @fstat($this->stream);
        $start = $this->start ?? @ftell($this->stream);
        if ($stat === false || !isset($stat['size']) || $start === false) {
            return null;
        }
        return max(0, (int) $stat['size'] - $start);
    }

    public function chunks(int $chunkBytes = 262144): \Generator
    {
        if ($this->data !== null) {
            for ($off = 0, $n = strlen($this->data); $off < $n; $off += $chunkBytes) {
                yield substr($this->data, $off, $chunkBytes);
            }
            return;
        }
        if ($this->path !== null) {
            $fh = @fopen($this->path, 'rb');
            if ($fh === false) {
                throw new \RuntimeException("cannot open {$this->path}");
            }
            try {
                while (!feof($fh)) {
                    $chunk = fread($fh, $chunkBytes);
                    if ($chunk === false) {
                        throw new \RuntimeException("cannot read {$this->path}");
                    }
                    if ($chunk !== '') {
                        yield $chunk;
                    }
                }
            } finally {
                fclose($fh);
            }
            return;
        }
        $this->rewind();
        while (!feof($this->stream)) {
            $chunk = fread($this->stream, $chunkBytes);
            if ($chunk === false) {
                throw new \RuntimeException('cannot read the upload stream');
            }
            if ($chunk === '') {
                if (feof($this->stream)) {
                    break;
                }
                continue;
            }
            yield $chunk;
        }
    }

    public function chunksFrom(int $offset, int $chunkBytes = 262144): \Generator
    {
        if ($offset < 0) {
            throw new \OutOfRangeException('Upload::chunksFrom: the offset is before the start');
        }
        if ($this->data !== null) {
            for ($off = $offset, $n = strlen($this->data); $off < $n; $off += $chunkBytes) {
                yield substr($this->data, $off, $chunkBytes);
            }
            return;
        }
        if ($this->path !== null) {
            $fh = @fopen($this->path, 'rb');
            if ($fh === false) {
                throw new \RuntimeException("cannot open {$this->path}");
            }
            try {
                if ($offset > 0 && fseek($fh, $offset) !== 0) {
                    throw new \RuntimeException("cannot read {$this->path} from byte {$offset}");
                }
                while (!feof($fh)) {
                    $chunk = fread($fh, $chunkBytes);
                    if ($chunk === false) {
                        throw new \RuntimeException("cannot read {$this->path}");
                    }
                    if ($chunk !== '') {
                        yield $chunk;
                    }
                }
            } finally {
                fclose($fh);
            }
            return;
        }
        $seekable = (bool) (stream_get_meta_data($this->stream)['seekable'] ?? false);
        if (!$seekable && ($offset > 0 || $this->read)) {
            throw new \RuntimeException("the upload stream can be read only once, and byte {$offset} was asked for again");
        }
        $this->read = true;
        $this->rewind();
        if ($seekable && $offset > 0 && fseek($this->stream, ($this->start ?? 0) + $offset) !== 0) {
            throw new \RuntimeException("cannot read the upload stream from byte {$offset}");
        }
        while (!feof($this->stream)) {
            $chunk = fread($this->stream, $chunkBytes);
            if ($chunk === false) {
                throw new \RuntimeException('cannot read the upload stream');
            }
            if ($chunk === '') {
                if (feof($this->stream)) {
                    break;
                }
                continue;
            }
            yield $chunk;
        }
    }

    private bool $read = false;

    public function stamp(): ?array
    {
        if ($this->data !== null) {
            return [strlen($this->data), null];
        }
        if ($this->path !== null) {
            clearstatcache(true, $this->path);
            if (!@is_file($this->path)) {
                return null;
            }
            $size = @filesize($this->path);
            $modified = @filemtime($this->path);
            return $size === false ? null : [$size, $modified === false ? null : $modified];
        }
        if (!(stream_get_meta_data($this->stream)['seekable'] ?? false)) {
            return null;
        }
        $stat = @fstat($this->stream);
        return $stat === false ? null : [(int) $stat['size'], (int) $stat['mtime']];
    }

    public function contents(): string
    {
        $out = '';
        foreach ($this->chunks() as $chunk) {
            $out .= $chunk;
        }
        return $out;
    }

    private ?int $start = null;

    private function rewind(): void
    {
        $meta = stream_get_meta_data($this->stream);
        if (!($meta['seekable'] ?? false)) {
            return;
        }
        if ($this->start === null) {
            $pos = ftell($this->stream);
            $this->start = $pos === false ? 0 : $pos;
        } else {
            fseek($this->stream, $this->start);
        }
    }
}
